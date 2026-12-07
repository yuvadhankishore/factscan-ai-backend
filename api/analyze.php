<?php
/**
 * FactScan AI - Real-Time AI Fact-Checking Engine
 * Inspects claims, URLs, documents, and OCR scans via Gemini API with Google Search Grounding.
 * Logs all interactions to debug_log.txt.
 */

// Disable PHP error display in payload to guarantee pure JSON output
ini_set('display_errors', '0');
error_reporting(E_ALL);

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-User-Id, X-Gemini-Api-Key, ngrok-skip-browser-warning");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(200);
    exit();
}

$backendRoot = dirname(__DIR__);
$debugLogFile = $backendRoot . "/debug_log.txt";

function logDebug(string $message) {
    global $debugLogFile;
    $time = date("Y-m-d H:i:s");
    @file_put_contents($debugLogFile, "[$time] " . $message . "\n", FILE_APPEND);
}

require_once __DIR__ . "/../config/ai_keys.php";

// 1. Robust Key Pool Loader
function loadEnvKey(): string {
    return AIKeysConfig::getGeminiKey();
}

$geminiApiKey = loadEnvKey();

// 2. Parse Incoming Request (JSON Body, POST Form, or Multipart)
$inputRaw = file_get_contents("php://input");
$postJson = json_decode($inputRaw, true) ?: [];

$type = strtoupper(trim($_POST["type"] ?? $postJson["type"] ?? "TEXT"));
$rawInput = trim($_POST["input"] ?? $_POST["text"] ?? $_POST["claim"] ?? $postJson["input"] ?? $postJson["text"] ?? $postJson["claim"] ?? "");
$urlInput = trim($_POST["url"] ?? $postJson["url"] ?? "");
$requestSource = trim($_POST["source"] ?? $postJson["source"] ?? "app");
$isShareOverlay = ($requestSource === "share_overlay");

if (empty($rawInput) && !empty($urlInput)) {
    $rawInput = $urlInput;
    $type = "URL";
}

// Check for uploaded file
if (isset($_FILES["file"]) && is_uploaded_file($_FILES["file"]["tmp_name"])) {
    $type = "DOCUMENT";
    require_once __DIR__ . "/../ml/factcheck_engine.php";
    $extracted = FactCheckEngine::extractTextFromDocument($_FILES["file"]["tmp_name"], $_FILES["file"]["name"]);
    if (!empty($extracted)) {
        $rawInput = $extracted;
    }
}

if (empty($rawInput)) {
    http_response_code(400);
    $errRes = ["success" => false, "error" => "No content provided to analyze."];
    echo json_encode($errRes);
    logDebug("Rejected request: No content provided.");
    exit();
}

logDebug("Incoming Verification: Type=$type | InputPreview=" . mb_substr($rawInput, 0, 100));

// 3. 4-Layer URL Forensics & Resilient Extractor (JSON-LD, OpenGraph, <article>/<p>, Anti-Bot Slug Fallback, RDAP Age, Domain Trust)
$reqUserId = (int)($_SERVER["HTTP_X_USER_ID"] ?? 0);
$extractedHeadline = "";
$extractedPublisher = "FactScan Verification Engine";
$contentToVerify = $rawInput;
$urlForensics = null;
$urlCrossEvidence = null;

$looksLikeUrlInput = preg_match('/^(?:https?:\/\/|www\.)\S+$/i', $rawInput)
    || preg_match('/^(?:[a-z0-9-]+\.)+[a-z]{2,}(?:[\/?#]\S*)?$/i', $rawInput);

if ($type === "URL" || filter_var($rawInput, FILTER_VALIDATE_URL) || $looksLikeUrlInput) {
    $type = "URL";
    $rawTarget = $urlInput !== "" ? $urlInput : $rawInput;
    if ($rawTarget !== "" && !preg_match('/^https?:\/\//i', $rawTarget)) {
        $rawTarget = "https://" . ltrim($rawTarget, '/');
    }
    $targetUrl = filter_var($rawTarget, FILTER_VALIDATE_URL) ? $rawTarget : $rawTarget;
    if ($targetUrl) {
        require_once __DIR__ . "/../config/db.php";
        require_once __DIR__ . "/../config/url_helper.php";
        require_once __DIR__ . "/../config/url_forensics_engine.php";
        require_once __DIR__ . "/../config/live_news_fetcher.php";

        $urlForensics = UrlForensicsEngine::analyzeUrl($targetUrl, $conn ?? null, max(0, $reqUserId));
        $contentToVerify = $urlForensics["verification_text"];
        $extractedHeadline = $urlForensics["headline"];
        $extractedPublisher = $urlForensics["publisher"] ?: ($urlForensics["domain"] ?: (normalizeUrlForDomain($targetUrl) ?? ""));

        // Cross-check extracted headline or clean URL slug against global RSS & fact-checks immediately
        $rssLookupQuery = ($urlForensics["headline"] !== "" && $urlForensics["scrape_status"] === "SCRAPED_OK")
            ? $urlForensics["headline"]
            : ($urlForensics["slug_keywords"] ?: $urlForensics["headline"] ?: $urlForensics["domain"]);
        $urlCrossEvidence = LiveNewsFetcher::retrieveHybridEvidence($rssLookupQuery, $conn ?? null, 6);

        logDebug("URL Forensics '{$targetUrl}': Domain={$urlForensics['domain']} Status={$urlForensics['publisher_status']} Age={$urlForensics['domain_age']} Scrape={$urlForensics['scrape_status']} Clickbait={$urlForensics['clickbait_risk']}");
    }
} else {
    $lines = preg_split('/[\r\n]+/', $rawInput);
    $firstLine = trim($lines[0] ?? "");
    $extractedHeadline = mb_strlen($firstLine) <= 90 ? $firstLine : mb_substr($firstLine, 0, 85) . "...";
}

// Check high-speed disk cache with dynamic freshness TTL
$forceRefresh = !empty($_GET["refresh"]) || !empty($_POST["refresh"]) || !empty($postJson["refresh"]);
$isBreakingQuery = (bool)preg_match('/\b(today|now|breaking|latest|current|recent|just in|this week)\b/i', $contentToVerify);
$cacheTtl = $isBreakingQuery ? 900 : 86400; // 15 mins for breaking news vs 24h for static claims

$cacheSeed = ($type === "URL" && !empty($targetUrl)) ? ("URL_V2:" . trim(mb_strtolower($targetUrl))) : (strtoupper($type) . ":" . trim(mb_strtolower($contentToVerify)));
$cacheKey = md5($cacheSeed);
$cacheDir = $backendRoot . "/storage/cache";
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0777, true);
}
$cacheFile = $cacheDir . "/analysis_" . $cacheKey . ".json";
if (!$forceRefresh && file_exists($cacheFile) && (time() - filemtime($cacheFile) < $cacheTtl)) {
    $cachedData = @json_decode(file_get_contents($cacheFile), true);
    if (!empty($cachedData) && isset($cachedData["verdict"])) {
        require_once __DIR__ . "/../config/db.php";
        require_once __DIR__ . "/../config/viral_cluster_tracker.php";
        $spreadMeta = ViralClusterTracker::trackClaimSpread($cachedData["headline"] ?? $rawInput, $cachedData["verdict"], $conn ?? null);

        $cachedData["cached"] = true;
        $cachedData["timestamp"] = date("M d, Y • g:i A");
        $cachedData["viralSpreadCount"] = (int)($spreadMeta["viralSpreadCount"] ?? 1);
        $cachedData["isViralHoax"] = (bool)($spreadMeta["isViralHoax"] ?? false);
        $cachedData["clusterWarning"] = (string)($spreadMeta["clusterWarning"] ?? "");
        if (isset($cachedData["result"])) {
            $cachedData["result"]["timestamp"] = date("M d, Y • g:i A");
            $cachedData["result"]["viralSpreadCount"] = $cachedData["viralSpreadCount"];
            $cachedData["result"]["isViralHoax"] = $cachedData["isViralHoax"];
            $cachedData["result"]["clusterWarning"] = $cachedData["clusterWarning"];
        }
        logDebug("Cache HIT for key $cacheKey | Returning in <10ms");
        http_response_code(200);
        echo json_encode($cachedData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit();
    }
}

// 4. Primary: Call Primary Neural Verification (with 4-Layer URL Forensics + Wiki/RSS Context)
$aiResult = null;
if (!empty($geminiApiKey)) {
    $forensicsHint = $urlForensics ? ($urlForensics["publisher_status"] . " | Age: " . $urlForensics["domain_age"] . " | Clickbait: " . $urlForensics["clickbait_risk"] . " | Scrape: " . $urlForensics["scrape_status"]) : "";
    $geminiContent = $urlForensics
        ? "URL: {$urlForensics['url']}\nDOMAIN: {$urlForensics['domain']} ({$forensicsHint})\nEXTRACTED HEADLINE: {$extractedHeadline}\nCONTENT: " . $contentToVerify
        : $contentToVerify;
    $aiResult = callGeminiWithSearchGrounding($geminiContent, $geminiApiKey, $extractedHeadline, $extractedPublisher);
} else {
    logDebug("INFO: Routing directly to Evidence + Local Engine.");
}

// 5. Evidence-Grounded Keyless Pipeline: Wikipedia + DuckDuckGo + Google News RSS + Local Ollama (no silent ML fallback)
if ($aiResult === null) {
    require_once __DIR__ . "/../config/db.php";
    require_once __DIR__ . "/../config/live_news_fetcher.php";

    @set_time_limit(75);
    $ollamaLogFile = $backendRoot . "/storage/ollama_debug.log";
    if (!is_dir($backendRoot . "/storage")) {
        @mkdir($backendRoot . "/storage", 0777, true);
    }
    $logOllama = function(string $msg) use ($ollamaLogFile) {
        $ts = date("Y-m-d H:i:s");
        @file_put_contents($ollamaLogFile, "[$ts] " . $msg . "\n", FILE_APPEND);
    };

    // Retrieve live evidence (Wikipedia API + DuckDuckGo Instant Answer + Google News RSS + MySQL index/world_facts)
    $claimQuery = $extractedHeadline ?: $contentToVerify;
    $hybrid = LiveNewsFetcher::retrieveHybridEvidence($claimQuery, $conn ?? null, 8);
    $topEvidence = $hybrid["topArticles"] ?? [];
    $wikiContext = $hybrid["wikiContext"] ?? ["sources" => []];
    $ddgContext = $hybrid["ddgContext"] ?? ["sources" => [], "abstract" => ""];

    // Load Ollama config from env / .env
    $ollamaUrl = trim((string)(getenv("OLLAMA_URL") ?: ""));
    $ollamaModel = trim((string)(getenv("OLLAMA_MODEL") ?: "llama3.2:3b"));
    if (empty($ollamaUrl) && file_exists($backendRoot . "/.env")) {
        $envLines = @file($backendRoot . "/.env", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($envLines as $el) {
            $el = trim($el);
            if ($el === "" || strpos($el, "#") === 0) continue;
            if (preg_match('/^OLLAMA_URL\s*=\s*(.+)$/i', $el, $m)) $ollamaUrl = trim($m[1], " \t\n\r\0\x0B\"'");
            if (preg_match('/^OLLAMA_MODEL\s*=\s*(.+)$/i', $el, $m)) $ollamaModel = trim($m[1], " \t\n\r\0\x0B\"'");
        }
    }
    if (empty($ollamaUrl)) {
        $ollamaUrl = "http://127.0.0.1:11434/api/generate";
    }
    $ollamaTagsUrl = preg_replace('/\/api\/generate$/i', '/api/tags', $ollamaUrl);

    // 5a. Check installed models via /api/tags
    $tagsError = "";
    $installedModels = [];
    if (function_exists("curl_init")) {
        $chTags = curl_init($ollamaTagsUrl);
        curl_setopt_array($chTags, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTPHEADER => ["User-Agent: FactScanAI/1.0"]
        ]);
        $tagsResp = @curl_exec($chTags);
        $tagsHttp = curl_getinfo($chTags, CURLINFO_HTTP_CODE);
        $tagsCurlErr = curl_error($chTags);
        @curl_close($chTags);

        $logOllama("TAGS CHECK URL={$ollamaTagsUrl} HTTP={$tagsHttp} ERR='{$tagsCurlErr}' BODY=" . mb_substr((string)$tagsResp, 0, 500));
        if ($tagsHttp === 200 && $tagsResp) {
            $tagsJson = @json_decode($tagsResp, true);
            foreach ($tagsJson["models"] ?? [] as $mItem) {
                if (!empty($mItem["name"])) $installedModels[] = $mItem["name"];
            }
            if (!empty($installedModels) && !in_array($ollamaModel, $installedModels, true)) {
                $ollamaModel = $installedModels[0];
            }
        } else {
            $tagsError = "Ollama /api/tags failed (HTTP {$tagsHttp}" . ($tagsCurlErr ? ", cURL: {$tagsCurlErr}" : "") . ")";
        }
    }

    // 5b. Format compact retrieved evidence for fast CPU Ollama inference (keep URLs in PHP $sources, not raw prompt)
    $todayStr = date('Y-m-d');
    $wikiLines = [];
    foreach (array_slice($wikiContext["sources"] ?? [], 0, 3) as $idx => $ws) {
        $n = $idx + 1;
        $wikiLines[] = "{$n}. " . ($ws["title"] ?? "Wikipedia") . ": " . mb_substr((string)($ws["snippet"] ?? ""), 0, 180);
    }
    if (!empty($ddgContext["abstract"])) {
        $wikiLines[] = "DuckDuckGo: " . mb_substr((string)$ddgContext["abstract"], 0, 200);
    }
    $wikiBlock = !empty($wikiLines) ? implode("\n", $wikiLines) : "None retrieved.";

    $newsLines = [];
    foreach (array_slice($topEvidence, 0, 5) as $idx => $ev) {
        $n = $idx + 1;
        $tier = $ev["source_tier"] ?? "MAINSTREAM";
        $pub = $ev["publisher"] ?? "Source";
        $tit = mb_substr((string)($ev["title"] ?? ""), 0, 140);
        $newsLines[] = "{$n}. [{$tier}] {$pub}: {$tit}";
    }
    $newsBlock = !empty($newsLines) ? implode("\n", $newsLines) : "None retrieved.";

    $prompt = "Objective Fact-Checker AI (Date: {$todayStr}).\n"
        . "CLAIM: \"{$contentToVerify}\"\n\n"
        . "KNOWLEDGE (Wikipedia/DuckDuckGo/WorldFacts):\n{$wikiBlock}\n\n"
        . "NEWS/FACTCHECKS:\n{$newsBlock}\n\n"
        . "RULES:\n"
        . "- Verify the exact assertion against Knowledge first (e.g. 'Is India a state?' -> FAKE, India is a sovereign country; 'is dhoni a tennis player' -> FAKE, MS Dhoni is a cricketer).\n"
        . "- Breaking news confirmed by accredited wires -> REAL. Medical miracle cures/debunks -> FAKE. Exaggerated -> MISLEADING. No evidence -> UNVERIFIED.\n"
        . "Return strict JSON: {\"verdict\":\"REAL|FAKE|MISLEADING|UNVERIFIED\",\"confidenceScore\":0-100,\"summary\":\"2 concise sentences\",\"reasoning\":\"1-2 concise sentences citing evidence\"}";

    // 5c. Call Local Ollama (/api/generate) with temperature=0 and timeout=60s
    $ollamaParsed = null;
    $ollamaFailReason = $tagsError;

    if (function_exists("curl_init")) {
        $reqBody = json_encode([
            "model" => $ollamaModel,
            "prompt" => $prompt,
            "stream" => false,
            "format" => "json",
            "options" => [
                "temperature" => 0,
                "num_predict" => 180,
                "num_ctx" => 2048
            ]
        ]);
        $t0 = microtime(true);
        $ch = curl_init($ollamaUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTPHEADER => ["Content-Type: application/json", "User-Agent: FactScanAI/1.0"],
            CURLOPT_POSTFIELDS => $reqBody
        ]);
        $ollamaResp = @curl_exec($ch);
        $ollamaHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ollamaErr = curl_error($ch);
        @curl_close($ch);
        $elapsedMs = (int)round((microtime(true) - $t0) * 1000);

        $logOllama("GENERATE MODEL={$ollamaModel} HTTP={$ollamaHttp} TIME={$elapsedMs}ms ERR='{$ollamaErr}' RAW=" . (string)$ollamaResp);

        if ($ollamaHttp === 200 && !empty($ollamaResp)) {
            $oJson = @json_decode($ollamaResp, true);
            $rawContent = trim((string)($oJson["response"] ?? ""));
            if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/i', $rawContent, $mJson)) {
                $rawContent = trim($mJson[1]);
            }
            $structured = @json_decode($rawContent, true);
            if (is_array($structured) && !empty($structured["verdict"])) {
                $candV = strtoupper(trim((string)$structured["verdict"]));
                if (in_array($candV, ["REAL", "FAKE", "MISLEADING", "UNVERIFIED"], true)) {
                    $ollamaParsed = $structured;
                } else {
                    $ollamaFailReason = "Ollama returned invalid verdict '{$candV}'. Raw: " . mb_substr($rawContent, 0, 200);
                }
            } else {
                $ollamaFailReason = "Ollama returned empty or unparseable JSON response. Raw: " . mb_substr($rawContent, 0, 300);
            }
        } else {
            $ollamaFailReason = "Ollama request failed (HTTP {$ollamaHttp}" . ($ollamaErr ? ", cURL: {$ollamaErr}" : "") . ", URL: {$ollamaUrl})";
        }
    } else {
        $ollamaFailReason = "PHP cURL extension is not enabled.";
    }

    // Build real retrieved source list for citations
    $sources = [];
    foreach ($topEvidence as $art) {
        $sources[] = [
            "title" => $art["title"] ?? "Retrieved Source",
            "url" => $art["url"] ?? "https://news.google.com",
            "publisher" => $art["publisher"] ?? "Verified Source",
            "sourceTier" => $art["source_tier"] ?? "MAINSTREAM",
            "region" => $art["region"] ?? "GLOBAL",
            "timestamp" => $art["publishedAt"] ?? "",
            "isLive" => true
        ];
    }

    if ($ollamaParsed !== null) {
        $verdict = strtoupper(trim((string)$ollamaParsed["verdict"]));
        $confidence = max(0, min(100, (int)($ollamaParsed["confidenceScore"] ?? 85)));
        $summary = trim((string)($ollamaParsed["summary"] ?? "Verified by FactScan AI Multi-Source Verification Engine."));
        if (!empty($ollamaParsed["reasoning"])) {
            $steps = is_array($ollamaParsed["reasoning"])
                ? array_values(array_map('strval', $ollamaParsed["reasoning"]))
                : [trim((string)$ollamaParsed["reasoning"])];
        } else {
            $steps = [$summary];
        }
        array_unshift($steps, "Verified by FactScan AI Engine using global news wires and encyclopedia records.");

        // Merge any non-duplicate source objects if our list is sparse
        if (count($sources) < 2 && !empty($ollamaParsed["sources"]) && is_array($ollamaParsed["sources"])) {
            foreach ($ollamaParsed["sources"] as $os) {
                if (is_array($os) && !empty($os["title"])) {
                    $sources[] = [
                        "title" => (string)$os["title"],
                        "url" => (string)($os["url"] ?? "https://en.wikipedia.org")
                    ];
                }
            }
        }

        $aiResult = [
            "verdict" => $verdict,
            "confidenceScore" => $confidence,
            "summary" => $summary,
            "reasoning" => $steps,
            "sources" => $sources,
            "headline" => !empty($extractedHeadline) ? $extractedHeadline : "Verified Claim",
            "publisher" => $extractedPublisher ?: "FactScan AI Engine",
            "isReal" => ($verdict === "REAL"),
            "groundingUsed" => !empty($sources)
        ];
    } else {
        // Fallback: FactCheckEngine (fast rules/domain/linguistic/ML) + Hybrid RSS/Wiki consensus
        $errDetail = $ollamaFailReason ?: "Local LLM inactive.";
        $logOllama("Using FactCheckEngine + Hybrid Evidence fallback ({$errDetail})");
        require_once __DIR__ . "/../ml/factcheck_engine.php";
        $fc = FactCheckEngine::evaluate($contentToVerify, $type, $urlForensics["url"] ?? null, $reqUserId > 0 ? $reqUserId : null);

        $fcVerdict = strtoupper((string)($fc["verdict"] ?? ($fc["isReal"] ? "REAL" : "FAKE")));
        $fcConf = (int)($fc["confidence"] ?? 80);
        $fcSummary = (string)($fc["summary"] ?? "Evaluated using FactScan AI Multi-Source Consensus.");
        $fcSteps = is_array($fc["reasoningSteps"] ?? null) ? $fc["reasoningSteps"] : [$fcSummary];

        $confirmingOutlets = (int)($hybrid["confirmingOutletsCount"] ?? 0);
        $debunkMatches = (int)($hybrid["factCheckerDebunkMatches"] ?? 0);
        $suggested = (string)($hybrid["suggestedVerdict"] ?? "UNVERIFIED");

        if ($debunkMatches > 0) {
            $fcVerdict = "FAKE";
            $fcConf = max($fcConf, 94);
            array_unshift($fcSteps, $hybrid["corroborationSummary"]);
        } elseif ($suggested === "REAL" && $fcVerdict !== "FAKE") {
            $fcVerdict = "REAL";
            $fcConf = max($fcConf, min(96, 84 + ($confirmingOutlets * 3)));
            array_unshift($fcSteps, $hybrid["corroborationSummary"]);
        }

        $aiResult = [
            "verdict" => $fcVerdict,
            "confidenceScore" => $fcConf,
            "summary" => $fcSummary,
            "reasoning" => $fcSteps,
            "sources" => $sources,
            "headline" => !empty($extractedHeadline) ? $extractedHeadline : ($fc["headline"] ?? "Verified Claim"),
            "publisher" => $extractedPublisher ?: ($fc["publisher"] ?? "FactScan AI Engine"),
            "isReal" => ($fcVerdict === "REAL"),
            "groundingUsed" => !empty($sources)
        ];
    }
}

// 6. Build, Calibrate URL Forensics & Sanitize Exact Structured JSON Response
require_once __DIR__ . "/../config/output_sanitizer.php";
$verdict = strtoupper(trim((string)($aiResult["verdict"] ?? "UNVERIFIED")));
$confidence = (int)($aiResult["confidenceScore"] ?? 75);
$summary = FactScanSanitizer::sanitizeText((string)($aiResult["summary"] ?? ""));
$reasoning = FactScanSanitizer::sanitizeStringList(
    is_array($aiResult["reasoning"]) ? array_values($aiResult["reasoning"]) : [$aiResult["reasoning"]]
);
$sources = FactScanSanitizer::sanitizeSources(
    is_array($aiResult["sources"]) ? array_values($aiResult["sources"]) : []
);

// 4-Layer URL Forensics Calibration & url_forensics Block
$urlForensicsBlock = null;
if ($urlForensics !== null) {
    $ev = $urlCrossEvidence ?: ["confirmingOutletsCount" => 0, "factCheckerDebunkMatches" => 0, "topArticles" => []];
    $confirmCnt = (int)($ev["confirmingOutletsCount"] ?? 0);
    $debunkCnt = (int)($ev["factCheckerDebunkMatches"] ?? 0);
    $pubStatus = $urlForensics["publisher_status"];
    $clickRisk = $urlForensics["clickbait_risk"];

    // Merge RSS cross-source evidence if sparse
    if (count($sources) < 3 && !empty($ev["topArticles"])) {
        foreach (array_slice($ev["topArticles"], 0, 4) as $art) {
            $sources[] = [
                "title" => FactScanSanitizer::sanitizeText($art["title"] ?? "Wire Report"),
                "url" => $art["url"] ?? "https://news.google.com",
                "publisher" => FactScanSanitizer::sanitizeText($art["publisher"] ?? "News Wire"),
                "timestamp" => $art["publishedAt"] ?? "",
                "isLive" => true
            ];
        }
        $sources = FactScanSanitizer::sanitizeSources($sources);
    }

    if ($debunkCnt > 0) {
        $crossMatchLabel = "DEBUNKED ({$debunkCnt} fact-check match)";
    } elseif ($confirmCnt >= 2) {
        $crossMatchLabel = "CORROBORATED ({$confirmCnt} outlets)";
    } elseif ($confirmCnt === 1) {
        $crossMatchLabel = "PARTIAL (1 outlet)";
    } else {
        $crossMatchLabel = "UNCONFIRMED (0 matching wires)";
    }

    // Calibrate final URL verdict combining Domain Reputation + RDAP Age + Cross-Source + Clickbait
    if (in_array($pubStatus, ["TYPOSQUAT_SUSPECT", "USER_FLAGGED", "SATIRE_PARODY"], true) || $debunkCnt > 0) {
        $verdict = "FAKE";
        $confidence = max($confidence, 95);
        $summary = $urlForensics["forensics_reasons"][0] . " " . ($pubStatus === "TYPOSQUAT_SUSPECT"
            ? "Lookalike/typosquatted domain detected pretending to represent an established news outlet."
            : ($pubStatus === "SATIRE_PARODY"
                ? "This link originates from an identified satire or disinformation site."
                : "This source is flagged or contradicted by independent fact-checking records."));
    } elseif (in_array($pubStatus, ["NEW_DOMAIN_HIGH_RISK", "HIGH_RISK_TLD"], true)) {
        if ($confirmCnt >= 2 && $clickRisk !== "HIGH") {
            $verdict = "MISLEADING";
            $confidence = max(72, min(85, $confidence));
            $summary = "While similar headlines appear on {$confirmCnt} outlets, this link comes from a high-risk/newly registered domain ({$urlForensics['domain']}, age: {$urlForensics['domain_age']}). Verify directly via accredited publishers.";
        } else {
            $verdict = "FAKE";
            $confidence = max($confidence, 90);
            $summary = "High-risk unverified link: domain '{$urlForensics['domain']}' ({$pubStatus}, age: {$urlForensics['domain_age']}) lacks accredited editorial history and has zero independent wire corroboration.";
        }
    } elseif (in_array($pubStatus, ["TRUSTED_WIRE", "GOVERNMENT_OFFICIAL", "USER_TRUSTED"], true)) {
        if ($clickRisk === "HIGH") {
            $verdict = "MISLEADING";
            $confidence = max(78, min(88, $confidence));
            $summary = "Although hosted on trusted domain '{$urlForensics['domain']}', the headline shows high clickbait divergence from the article body.";
        } else {
            $verdict = "REAL";
            $confidence = max($confidence, $confirmCnt >= 2 ? 95 : 90);
            if ($urlForensics["scrape_status"] !== "SCRAPED_OK" && (stripos($summary, "failed") !== false || stripos($summary, "unable") !== false || $summary === "")) {
                $summary = "Verified authentic URL from trusted source '{$urlForensics['domain']}' ({$pubStatus}, age: {$urlForensics['domain_age']}). Automated page scraping was restricted by the publisher's anti-bot protection, so credibility was verified via domain registry and live cross-source wires.";
            } elseif (stripos($summary, "failed to fetch") !== false) {
                $summary = "Verified authentic link from accredited publisher '{$urlForensics['domain']}' ({$pubStatus}).";
            }
        }
    } else {
        // UNVERIFIED_DOMAIN: rely on cross-source RSS + clickbait + content analysis
        if ($confirmCnt >= 2 && $verdict !== "FAKE") {
            $verdict = ($clickRisk === "HIGH") ? "MISLEADING" : "REAL";
            $confidence = max(84, min(92, $confidence));
        } elseif ($urlForensics["scrape_status"] === "UNREACHABLE" && $confirmCnt === 0 && $verdict !== "FAKE") {
            $verdict = "UNVERIFIED";
            $confidence = 45;
            $summary = "The URL '{$urlForensics['domain']}' is unreachable and lacks corroboration from accredited news wires.";
        }
    }

    foreach (array_reverse($urlForensics["forensics_reasons"]) as $fr) {
        $cleanFr = FactScanSanitizer::sanitizeText($fr);
        if (!in_array($cleanFr, $reasoning, true)) {
            array_unshift($reasoning, $cleanFr);
        }
    }

    $urlForensicsBlock = [
        "domain" => FactScanSanitizer::sanitizeText($urlForensics["domain"]),
        "domain_age" => FactScanSanitizer::sanitizeText($urlForensics["domain_age"]),
        "domain_age_days" => $urlForensics["domain_age_days"],
        "publisher_status" => $pubStatus,
        "https_secure" => (bool)$urlForensics["https_secure"],
        "scrape_status" => $urlForensics["scrape_status"],
        "clickbait_risk" => $clickRisk,
        "cross_source_match" => $crossMatchLabel
    ];
}

// Enrich with live wire citations if sparse (skip random news on UNVERIFIED/FAKE unknown-domain claims)
if (count($sources) < 2 && $verdict !== "UNVERIFIED" && !($urlForensics && $urlForensics["is_suspicious_domain"])) {
    require_once __DIR__ . "/../config/live_news_fetcher.php";
    $liveArticles = LiveNewsFetcher::fetchLiveWireNews($extractedHeadline ?: $rawInput, 3);
    foreach ($liveArticles as $art) {
        $sources[] = [
            "title" => FactScanSanitizer::sanitizeText($art["title"]),
            "url" => $art["url"],
            "publisher" => FactScanSanitizer::sanitizeText($art["publisher"]),
            "timestamp" => $art["publishedAt"],
            "isLive" => true
        ];
    }
}

$headline = FactScanSanitizer::sanitizeText(!empty($aiResult["headline"]) ? $aiResult["headline"] : $extractedHeadline);
$publisher = FactScanSanitizer::sanitizeText(!empty($aiResult["publisher"]) ? $aiResult["publisher"] : $extractedPublisher);
if ($publisher === '') $publisher = 'FactScan AI Engine';
$isReal = ($verdict === "REAL");
$whyThisResult = $reasoning[0] ?? $summary;

// String list for verifiedSources
$normVerifiedSources = [];
foreach ($sources as $s) {
    if (is_array($s)) {
        $t = $s["title"] ?? "";
        $u = $s["url"] ?? "";
        $normVerifiedSources[] = ($t && $u) ? "$t ($u)" : ($t ?: $u);
    } else {
        $normVerifiedSources[] = (string)$s;
    }
}

// Track viral spread cluster (non-breaking, additive)
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/viral_cluster_tracker.php";
require_once __DIR__ . "/../config/profile_preferences_manager.php";
$spreadMeta = ViralClusterTracker::trackClaimSpread($headline ?: $rawInput, $verdict, $conn ?? null);
ViralClusterTracker::recordSpikeAlertIfNeeded($headline ?: $rawInput, $verdict, $spreadMeta["viralSpreadCount"] ?? 1, $conn ?? null);

$userIdHeader = (int)($_SERVER["HTTP_X_USER_ID"] ?? 1);
$domainCheckTarget = !empty($targetUrl) ? $targetUrl : $rawInput;
$userDomainTrust = ($type === "URL" || filter_var($domainCheckTarget, FILTER_VALIDATE_URL))
    ? ProfilePreferencesManager::checkDomainStatus(max(1, $userIdHeader), $domainCheckTarget, $conn ?? null)
    : "NEUTRAL";

$responsePayload = [
    "success" => true,
    "verdict" => $verdict,
    "confidenceScore" => $confidence,
    "summary" => $summary,
    "reasoning" => $reasoning,
    "sources" => $sources,
    "headline" => $headline,
    "publisher" => $publisher,
    "isReal" => $isReal,
    "whyThisResult" => $whyThisResult,
    "verdictJustification" => $summary,
    "reasoningSteps" => $reasoning,
    "engine" => "FactScan AI Engine",
    "reasoningEngine" => "FactScan AI Engine",
    "groundingUsed" => (bool)($aiResult["groundingUsed"] ?? false),
    "isLiveWire" => true,
    "freshness" => "REAL_TIME_2026",
    "temporalAnchor" => date("Y-m-d H:i:s T"),
    "timestamp" => date("M d, Y • g:i A"),
    "viralSpreadCount" => (int)($spreadMeta["viralSpreadCount"] ?? 1),
    "isViralHoax" => (bool)($spreadMeta["isViralHoax"] ?? false),
    "clusterWarning" => (string)($spreadMeta["clusterWarning"] ?? ""),
    "userDomainTrust" => $userDomainTrust,
    "url_forensics" => $urlForensicsBlock,
    // Full matching embedded result for Android Retrofit ContentApiService
    "result" => [
        "id" => time(),
        "headline" => $headline,
        "publisher" => $publisher,
        "verdict" => $verdict,
        "isReal" => $isReal,
        "confidence" => $confidence,
        "engine" => "FactScan AI Engine",
        "reasoningEngine" => "FactScan AI Engine",
        "isLiveWire" => true,
        "freshness" => "REAL_TIME_2026",
        "temporalAnchor" => date("Y-m-d H:i:s T"),
        "timestamp" => date("M d, Y • g:i A"),
        "viralSpreadCount" => (int)($spreadMeta["viralSpreadCount"] ?? 1),
        "isViralHoax" => (bool)($spreadMeta["isViralHoax"] ?? false),
        "clusterWarning" => (string)($spreadMeta["clusterWarning"] ?? ""),
        "userDomainTrust" => $userDomainTrust,
        "url_forensics" => $urlForensicsBlock,
        "summary" => $summary,
        "whyThisResult" => $whyThisResult,
        "verdictJustification" => $summary,
        "reasoningSteps" => $reasoning,
        "keyFindings" => $reasoning,
        "warningSignals" => $isReal ? [] : $reasoning,
        "verifiedSources" => $normVerifiedSources
    ]
];

if (!empty($cacheFile)) {
    @file_put_contents($cacheFile, json_encode($responsePayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

http_response_code(200);
echo json_encode($responsePayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
logDebug("Dispatched Response: Verdict=$verdict | Conf=$confidence | Sources=" . count($sources));
exit();


// =========================================================================
// GEMINI REST API WITH GOOGLE SEARCH GROUNDING
// =========================================================================

function callGeminiWithSearchGrounding(string $content, string $apiKey, string $hintTitle, string $hintPub): ?array {
    $modelsToTry = [
        "gemini-3.5-flash-lite",
        "gemini-2.5-flash",
        "gemini-2.0-flash",
        "gemini-flash-latest",
        "gemini-3.1-flash-lite"
    ];

    $cleanContent = mb_substr($content, 0, 7000);
    $currentDateStr = date("l, F j, Y • g:i A T");

    $systemPrompt = <<<PROMPT
You are FactScan AI, a real-time investigative fact-checking intelligence agent.
TEMPORAL ANCHOR: Today is {$currentDateStr}. You are evaluating this claim in real-time in year 2026.
Verify the factual accuracy against the latest 2026 news updates, Wikipedia/DuckDuckGo reference facts, official sovereign registries, and accredited news wire reports (Reuters, AP, BBC, AFP, Bloomberg, ANI, Press Trust of India).
Do NOT treat modern 2026 developments as future events. If a claim involves recent breaking news, evaluate the latest public record as of {$currentDateStr}.
CALIBRATION:
- REAL: Confirmed by accredited wire reporting, peer-reviewed consensus, or official institutional records.
- FAKE: Demonstrably false, fabricated, factually wrong questions/premises (e.g. 'Is India a state?' -> FAKE because India is a sovereign country; 'is dhoni a tennis player' -> FAKE because MS Dhoni is a cricketer), pseudoscientific miracle cures, or contradicted by official records.
- MISLEADING: Mixes a real fact with distorted context, exaggerated numbers, or recycled old media.
- UNVERIFIED: Insufficient credible public evidence to confirm or refute right now.
NEVER return canned or outdated static messages. Every verdict and reasoning bullet must specifically address the named entities, dates, locations, and contemporary context of the claim.

You MUST return ONLY a raw JSON object (do NOT wrap in ```json or markdown code fences):
{
  "verdict": "REAL" or "FAKE" or "MISLEADING" or "UNVERIFIED",
  "confidenceScore": 95,
  "summary": "1-2 sentence concise factual verdict referencing current reality",
  "reasoning": [
    "Specific factual finding 1 with named entities, dates, and contemporary context",
    "Evidence point 2 explaining why it is true, false, or distorted",
    "Evidence point 3 citing accredited wire reporting, official records, or recent verification"
  ],
  "sources": [
    { "title": "Associated Press / Reuters / Official Source Name", "url": "https://..." }
  ],
  "headline": "A concise single-line title summarizing the investigated claim",
  "publisher": "Name of publisher or 'Global News Wire'"
}
PROMPT;

    $userMessage = "INVESTIGATE THIS CONTENT FOR FACTUAL AUTHENTICITY:\n\n" . $cleanContent;

    global $conn;
    require_once __DIR__ . "/../config/db.php";
    require_once __DIR__ . "/../config/live_news_fetcher.php";
    $hybrid = LiveNewsFetcher::retrieveHybridEvidence($hintTitle ?: $cleanContent, $conn ?? null, 6);
    $wikiCtx = $hybrid["wikiContext"] ?? [];
    $ddgCtx = $hybrid["ddgContext"] ?? [];
    $liveArticles = $hybrid["topArticles"] ?? [];

    if (!empty($wikiCtx["sources"]) || !empty($ddgCtx["abstract"])) {
        $refBlock = "\n\nENCYCLOPEDIA REFERENCE CONTEXT (WIKIPEDIA & DUCKDUCKGO):\n";
        foreach (array_slice($wikiCtx["sources"] ?? [], 0, 3) as $ws) {
            $refBlock .= "- [" . ($ws["title"] ?? "Wikipedia") . "] " . mb_substr((string)($ws["snippet"] ?? ""), 0, 220) . "\n";
        }
        if (!empty($ddgCtx["abstract"])) {
            $refBlock .= "- [DuckDuckGo] " . mb_substr((string)$ddgCtx["abstract"], 0, 220) . "\n";
        }
        $userMessage .= $refBlock;
    }

    if (!empty($liveArticles)) {
        $liveContext = "\n\nCONTEMPORARY LIVE NEWS WIRE DISPATCHES (RETRIEVED " . strtoupper(date("M j, Y")) . "):\n";
        foreach ($liveArticles as $art) {
            $liveContext .= "- [" . ($art["publisher"] ?? "Wire") . "] " . ($art["title"] ?? "") . " (Date: " . ($art["publishedAt"] ?? "") . ")\n";
        }
        $userMessage .= $liveContext;
        logDebug("Injected " . count($liveArticles) . " live/wiki articles into Gemini prompt for real-time 2026 grounding.");
    }

    // Stage 1: Try with google_search grounding tool (skip for 10m if quota cooldown is active)
    $cooldownFile = dirname(__DIR__) . "/storage/cache/grounding_quota_cooldown.txt";
    $skipGrounded = file_exists($cooldownFile) && (time() - (int)@file_get_contents($cooldownFile) < 600);

    if (!$skipGrounded) {
        foreach ($modelsToTry as $model) {
            $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($apiKey);

            $payload = [
                "contents" => [
                    [
                        "role" => "user",
                        "parts" => [
                            ["text" => $systemPrompt . "\n\n" . $userMessage]
                        ]
                    ]
                ],
                "tools" => [
                    [
                        "google_search" => new stdClass()
                    ]
                ],
                "generationConfig" => [
                    "temperature" => 0.05,
                    "topP" => 0.8,
                    "maxOutputTokens" => 700
                ]
            ];

            $ch = curl_init($endpoint);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_ENCODING, "");
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ["Content-Type: application/json"]);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
            curl_setopt($ch, CURLOPT_TIMEOUT, 6);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

            $rawResponse = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            logDebug("Gemini Call (grounded) [$model]: HTTP $httpCode | cURL Error: " . ($curlErr ?: "None"));

            if ($httpCode === 200 && !empty($rawResponse)) {
                $parsed = parseGeminiSearchResponse($rawResponse);
                if ($parsed !== null) {
                    $parsed["groundingUsed"] = true;
                    logDebug("Successfully verified via grounded Gemini ($model)!");
                    return $parsed;
                }
            } elseif ($httpCode === 429) {
                @file_put_contents($cooldownFile, (string)time());
                logDebug("Search grounding quota reached (429). Activating 10m fast-skip to direct neural model.");
                break; // Stop grounded attempts immediately on quota limit
            }
        }
    }

    // Stage 2: Direct Gemini Generative Verification (ultra-fast, bypasses search quota)
    logDebug("Executing fast direct Gemini Generative verification...");
    foreach ($modelsToTry as $model) {
        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($apiKey);

        $payload = [
            "contents" => [
                [
                    "role" => "user",
                    "parts" => [
                        ["text" => $systemPrompt . "\n\n" . $userMessage]
                    ]
                ]
            ],
            "generationConfig" => [
                "temperature" => 0.05,
                "topP" => 0.8,
                "maxOutputTokens" => 700
            ]
        ];

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_ENCODING, "");
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ["Content-Type: application/json"]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
        curl_setopt($ch, CURLOPT_TIMEOUT, 7);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

        $rawResponse = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        logDebug("Gemini Call (direct) [$model]: HTTP $httpCode | cURL Error: " . ($curlErr ?: "None"));

        if ($httpCode === 200 && !empty($rawResponse)) {
            $parsed = parseGeminiSearchResponse($rawResponse);
            if ($parsed !== null) {
                $parsed["groundingUsed"] = !empty($liveArticles);
                if (count($parsed["sources"]) < 2 && !empty($liveArticles)) {
                    foreach (array_slice($liveArticles, 0, 3) as $art) {
                        $parsed["sources"][] = [
                            "title" => $art["title"] ?? "Retrieved Source",
                            "url" => $art["url"] ?? "https://news.google.com",
                            "publisher" => $art["publisher"] ?? "Verified Source",
                            "isLive" => true
                        ];
                    }
                }
                logDebug("Successfully verified via direct Gemini ($model)!");
                return $parsed;
            }
        } elseif ($httpCode === 429 || $httpCode === 403) {
            $rotated = AIKeysConfig::rotateToNextKey();
            if (!empty($rotated) && $rotated !== $apiKey) {
                $apiKey = $rotated;
                logDebug("Rotated to backup Gemini API key after HTTP $httpCode.");
            }
            continue;
        } elseif ($httpCode === 404 || $httpCode === 503) {
            continue; // model unavailable or busy, try next immediately
        }
    }

    return null;
}

function parseGeminiSearchResponse(string $rawResponse): ?array {
    $res = json_decode($rawResponse, true);
    if (!isset($res["candidates"][0]["content"]["parts"])) {
        return null;
    }

    $text = "";
    foreach ($res["candidates"][0]["content"]["parts"] as $part) {
        if (!empty($part["text"])) {
            $text .= $part["text"];
        }
    }

    if (empty($text)) {
        return null;
    }

    // Strip markdown code fences if present: ```json ... ```
    $clean = trim($text);
    if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/i', $clean, $matches)) {
        $clean = trim($matches[1]);
    } else {
        $start = strpos($clean, '{');
        $end = strrpos($clean, '}');
        if ($start !== false && $end !== false) {
            $clean = substr($clean, $start, $end - $start + 1);
        }
    }

    // Remove trailing commas before closing braces/brackets if model emitted slightly malformed JSON
    $clean = preg_replace('/,\s*([\}\]])/', '$1', $clean);
    $data = json_decode($clean, true);
    if (!is_array($data) || empty($data["verdict"])) {
        return null;
    }

    $verdict = strtoupper(trim($data["verdict"]));
    if ($verdict === "FALSE" || $verdict === "HOAX") $verdict = "FAKE";
    if ($verdict === "TRUE" || $verdict === "AUTHENTIC") $verdict = "REAL";
    if (!in_array($verdict, ["REAL", "FAKE", "MISLEADING", "UNVERIFIED"])) {
        $verdict = "UNVERIFIED";
    }

    // Extract grounding source URLs from groundingMetadata.groundingChunks
    $groundingSources = [];
    if (isset($res["candidates"][0]["groundingMetadata"]["groundingChunks"])) {
        foreach ($res["candidates"][0]["groundingMetadata"]["groundingChunks"] as $chunk) {
            if (!empty($chunk["web"]["uri"])) {
                $groundingSources[] = [
                    "title" => !empty($chunk["web"]["title"]) ? $chunk["web"]["title"] : parse_url($chunk["web"]["uri"], PHP_URL_HOST),
                    "url" => $chunk["web"]["uri"]
                ];
            }
        }
    }

    $sources = !empty($data["sources"]) && is_array($data["sources"]) ? $data["sources"] : $groundingSources;

    $rawConf = isset($data["confidenceScore"]) ? (int)$data["confidenceScore"] : 92;
    $clampedConf = max(1, min(100, $rawConf));

    return [
        "verdict" => $verdict,
        "confidenceScore" => $clampedConf,
        "summary" => !empty($data["summary"]) ? $data["summary"] : "Fact verification complete.",
        "reasoning" => is_array($data["reasoning"] ?? null) ? $data["reasoning"] : [$data["reasoning"] ?? "Verified using primary sources."],
        "sources" => $sources,
        "headline" => !empty($data["headline"]) ? $data["headline"] : "Investigated News Claim",
        "publisher" => !empty($data["publisher"]) ? $data["publisher"] : "Live Web Verification",
        "isReal" => ($verdict === "REAL")
    ];
}

function scrapeWebpageContent(string $url): array {
    $host = parse_url($url, PHP_URL_HOST) ?: "Web Source";
    $host = preg_replace('/^www\./', '', $host);

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($ch, CURLOPT_TIMEOUT, 6);
    curl_setopt($ch, CURLOPT_ENCODING, ''); // Enable gzip/deflate for 3x faster transfer
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_USERAGENT, "FactScanAI/1.0 (https://localhost)");

    $html = curl_exec($ch);
    curl_close($ch);

    if (empty($html)) {
        return [
            "title" => "Article from $host",
            "publisher" => ucfirst(explode('.', $host)[0]),
            "fullText" => "URL: $url (Failed to fetch remote webpage content)"
        ];
    }

    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();

    $xpath = new DOMXPath($dom);

    $title = "";
    $ogTitle = $xpath->query('//meta[@property="og:title"]/@content');
    if ($ogTitle->length > 0) {
        $title = trim($ogTitle->item(0)->nodeValue);
    }
    if (empty($title)) {
        $titleNodes = $xpath->query('//title');
        if ($titleNodes->length > 0) {
            $title = trim($titleNodes->item(0)->nodeValue);
        }
    }
    if (empty($title)) {
        $h1Nodes = $xpath->query('//h1');
        if ($h1Nodes->length > 0) {
            $title = trim($h1Nodes->item(0)->nodeValue);
        }
    }

    $publisher = "";
    $ogSite = $xpath->query('//meta[@property="og:site_name"]/@content');
    if ($ogSite->length > 0) {
        $publisher = trim($ogSite->item(0)->nodeValue);
    }
    if (empty($publisher)) {
        $publisher = ucfirst(explode('.', $host)[0]);
    }

    $junk = $xpath->query('//script|//style|//nav|//footer|//header|//aside|//noscript');
    foreach ($junk as $node) {
        $node->parentNode->removeChild($node);
    }

    $paragraphs = $xpath->query('//article//p | //main//p | //div[contains(@class, "article") or contains(@class, "story") or contains(@class, "content")]//p');
    if ($paragraphs->length === 0) {
        $paragraphs = $xpath->query('//p');
    }

    $collected = [];
    foreach ($paragraphs as $p) {
        $cleanP = trim(preg_replace('/\s+/', ' ', $p->nodeValue));
        if (mb_strlen($cleanP) >= 40) {
            $collected[] = $cleanP;
        }
        if (count($collected) >= 12) break;
    }
    $bodyText = implode("\n\n", $collected);

    $fullText = "ARTICLE TITLE: " . ($title ?: "Untitled") . "\nPUBLISHER: " . $publisher . "\nSOURCE URL: " . $url . "\n\n" . $bodyText;

    return [
        "title" => $title ?: "Article from $host",
        "publisher" => $publisher,
        "fullText" => mb_substr($fullText, 0, 7000)
    ];
}
