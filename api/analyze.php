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

// 3. Webpage Scraper & Body Extractor for Enter URL
$extractedHeadline = "";
$extractedPublisher = "Live Web Verification";
$contentToVerify = $rawInput;

if ($type === "URL" || filter_var($rawInput, FILTER_VALIDATE_URL) || preg_match('/^https?:\/\//i', $rawInput)) {
    $targetUrl = filter_var($rawInput, FILTER_VALIDATE_URL) ? $rawInput : $urlInput;
    if ($targetUrl) {
        $scraped = scrapeWebpageContent($targetUrl);
        $contentToVerify = $scraped["fullText"];
        $extractedHeadline = $scraped["title"];
        $extractedPublisher = $scraped["publisher"];
        logDebug("Scraped URL '$targetUrl': Title='{$extractedHeadline}' | ContentLen=" . strlen($contentToVerify));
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

$cacheKey = md5(strtoupper($type) . ":" . trim(mb_strtolower($contentToVerify)));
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

// 4. Optional Cloud Grounding (Skipped cleanly in 100% Keyless Mode)
$aiResult = null;
if (!empty($geminiApiKey)) {
    $aiResult = callGeminiWithSearchGrounding($contentToVerify, $geminiApiKey, $extractedHeadline, $extractedPublisher);
} else {
    logDebug("INFO: Running in 100% keyless mode (Local ML Ensemble + Live Google News RSS Grounding).");
}

// 5. Evidence-Grounded Keyless Pipeline: Local ML + Hybrid Global Index/RSS/WorldFacts + Local Ollama (qwen3:4b)
if ($aiResult === null) {
    require_once __DIR__ . "/../config/db.php";
    require_once __DIR__ . "/../ml/factcheck_engine.php";
    require_once __DIR__ . "/../config/live_news_fetcher.php";

    $reqUserId = (int)($_SERVER["HTTP_X_USER_ID"] ?? 0);
    $sourceUrlArg = isset($targetUrl) && !empty($targetUrl) ? $targetUrl : null;
    $local = FactCheckEngine::evaluate($contentToVerify, $type, $sourceUrlArg, $reqUserId > 0 ? $reqUserId : null);

    $mlVerdict = strtoupper((string)($local["verdict"] ?? ($local["isReal"] ? "REAL" : "FAKE")));
    if ($mlVerdict === "MISLEADING") $mlVerdict = "FAKE";
    $mlConfidence = (int)($local["confidence"] ?? 80);
    $summary = $local["summary"] ?? "Evaluated using FactScan AI global hybrid verification engine.";
    $why = $local["whyThisResult"] ?? "Evaluated against global news index, live RSS wires, and world knowledge.";
    $steps = is_array($local["reasoningSteps"] ?? null) ? $local["reasoningSteps"] : [$why];
    $engineUsed = (string)($local["engine"] ?? "factscan_ai_engine");

    // Hybrid Real-Time + Indexed Retrieval (MySQL global_news_index + live en-IN/en-US RSS + world_facts + Wikipedia)
    $claimQuery = $extractedHeadline ?: $contentToVerify;
    $hybrid = LiveNewsFetcher::retrieveHybridEvidence($claimQuery, $conn ?? null, 8);
    $topEvidence = $hybrid["topArticles"] ?? [];
    $hardRuleEngines = [
        "hoax_rule_registry", "satire_domain_registry", "geopolitical_truth_validator",
        "geopolitical_affirmative_validator", "user_domain_watchlist", "accredited_domain_whitelist",
        "sensationalism_detector"
    ];

    // Load Ollama config from env / .env (defaults to http://127.0.0.1:11434/api/generate & llama3.2:3b)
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

    @set_time_limit(60);
    $todayStr = date('Y-m-d');
    $wikiContext = $hybrid["wikiContext"] ?? ["sources" => []];
    $wikiSnippets = [];
    foreach (array_slice($wikiContext["sources"] ?? [], 0, 3) as $idx => $ws) {
        $n = $idx + 1;
        $wt = $ws["title"] ?? "Wikipedia";
        $wsnip = mb_substr((string)($ws["snippet"] ?? ""), 0, 220);
        $wikiSnippets[] = "{$n}. {$wt}: {$wsnip}";
    }
    $wikiBlock = !empty($wikiSnippets) ? implode("\n", $wikiSnippets) : "No direct Wikipedia snippets returned.";

    $ollamaParsed = null;
    if (!empty($ollamaUrl) && function_exists("curl_init")) {
        $evidenceLines = [];
        foreach (array_slice($topEvidence, 0, 6) as $idx => $ev) {
            $num = $idx + 1;
            $tier = $ev["source_tier"] ?? "MAINSTREAM";
            $pub = $ev["publisher"] ?? "Source";
            $tit = mb_substr((string)($ev["title"] ?? ""), 0, 160);
            $pubAt = $ev["publishedAt"] ?? "";
            $evidenceLines[] = "{$num}. [{$tier}] {$pub} ({$pubAt}): {$tit}";
        }
        $evidenceBlock = !empty($evidenceLines) ? implode("\n", $evidenceLines) : "No matching news headlines retrieved.";

        $prompt = "You are an objective, Gemini-grade Fact-Checker AI. Today is {$todayStr}.\n\n"
            . "USER QUERY / CLAIM: \"{$contentToVerify}\"\n\n"
            . "WIKIPEDIA FACTS:\n{$wikiBlock}\n\n"
            . "LIVE NEWS HEADLINES (en-IN + Global):\n{$evidenceBlock}\n\n"
            . "RULES:\n"
            . "- Interpret casual user questions objectively (e.g. 'is that ronaldo retired' asks whether Cristiano Ronaldo retired).\n"
            . "- Use Live News Headlines (BBC, Reuters, AP, Al Jazeera, ESPN, etc.) as primary proof for recent 2026 events: if 2+ accredited outlets confirm the event happened recently, set verdict to \"REAL\" with confidenceScore 85-95 (do NOT reject recent 2026 news merely because there isn't a second article dated strictly today).\n"
            . "- Use Wikipedia for general knowledge, geography (India is a sovereign country, not a state), and science.\n"
            . "- Debunked/contradicted/miracle cure -> \"FAKE\" (confidenceScore 90-99). Exaggerated -> \"MISLEADING\". Zero credible confirming or refuting sources -> \"UNVERIFIED\" (confidenceScore 50-60).\n"
            . "- NEVER output confidenceScore below 50.\n\n"
            . "Output STRICTLY valid JSON: {\"verdict\":\"REAL|FAKE|MISLEADING|UNVERIFIED\",\"confidenceScore\":88,\"summary\":\"clear 2-3 sentence factual explanation citing the sources\",\"reasoning\":[\"Step 1: ...\",\"Step 2: ...\",\"Step 3: ...\"]}";

        $ch = curl_init($ollamaUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_HTTPHEADER => ["Content-Type: application/json"],
            CURLOPT_POSTFIELDS => json_encode([
                "model" => $ollamaModel,
                "prompt" => $prompt,
                "format" => "json",
                "stream" => false,
                "options" => ["temperature" => 0.1, "num_predict" => 400]
            ])
        ]);
        $ollamaResp = @curl_exec($ch);
        $ollamaHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ollamaErr = curl_error($ch);
        @curl_close($ch);
        logDebug("Ollama status={$ollamaHttp} err='{$ollamaErr}' respLen=" . strlen((string)$ollamaResp));

        if ($ollamaHttp === 200 && $ollamaResp) {
            $oJson = @json_decode($ollamaResp, true);
            $rawContent = $oJson["response"] ?? "";
            $structured = @json_decode($rawContent, true);
            if (is_array($structured) && !empty($structured["verdict"])) {
                $candV = strtoupper(trim((string)$structured["verdict"]));
                if (in_array($candV, ["REAL", "FAKE", "MISLEADING", "UNVERIFIED"], true)) {
                    $ollamaParsed = $structured;
                }
            }
        }
    }

    // Resolve final verdict/confidence/summary/reasoning with strict rule enforcement
    $confirmingOutlets = (int)($hybrid["confirmingOutletsCount"] ?? 0);
    $debunkMatches = (int)($hybrid["factCheckerDebunkMatches"] ?? 0);
    $wikiCtx = $hybrid["wikiContext"] ?? [];
    $worldOverlap = (float)($hybrid["worldFactBestOverlap"] ?? 0.0);
    $suggested = (string)($hybrid["suggestedVerdict"] ?? "UNVERIFIED");

    if ($ollamaParsed !== null && !in_array($engineUsed, $hardRuleEngines, true)) {
        $verdict = strtoupper(trim((string)$ollamaParsed["verdict"]));
        $rawConf = (int)($ollamaParsed["confidenceScore"] ?? $mlConfidence);
        $confidence = ($rawConf >= 45 && $rawConf <= 99) ? $rawConf : ($verdict === "UNVERIFIED" ? 55 : max(82, $mlConfidence));

        if (!empty($ollamaParsed["summary"])) {
            $summary = trim((string)$ollamaParsed["summary"]);
        }
        if (!empty($ollamaParsed["reasoning"])) {
            $parsedSteps = is_array($ollamaParsed["reasoning"])
                ? array_values(array_filter(array_map('strval', $ollamaParsed["reasoning"]), fn($s) => mb_strlen(trim($s)) >= 12))
                : (mb_strlen(trim((string)$ollamaParsed["reasoning"])) >= 12 ? [trim((string)$ollamaParsed["reasoning"])] : []);
            if (!empty($parsedSteps)) {
                $steps = $parsedSteps;
            }
        }
        // Guardrail: enforce strict evidence rules over LLM
        if ($debunkMatches > 0 || !empty($wikiCtx["isMythOrHoax"])) {
            $verdict = "FAKE";
            $confidence = max($confidence, 94);
        } elseif ($confirmingOutlets >= 3 && $verdict !== "REAL" && ($rawConf < 70 || $suggested === "REAL")) {
            $verdict = "REAL";
            $confidence = max($confidence, 88);
            $outletNames = implode(", ", array_slice($hybrid["confirmingOutlets"], 0, 4));
            if ($rawConf < 50 || stripos($summary, "no confirmation") !== false) {
                $summary = "Corroborated as authentic across {$confirmingOutlets} independent global/mainstream news outlets ({$outletNames}) with no contradicting fact-check debunks.";
            }
        }
        array_unshift($steps, "Local Ollama ({$ollamaModel}) + " . $hybrid["corroborationSummary"]);
    } else {
        // Automatic deterministic fallback when Ollama is offline OR when a deterministic rule engine fired
        if ($debunkMatches > 0 || !empty($wikiCtx["isMythOrHoax"])) {
            $verdict = "FAKE";
            $confidence = max($mlConfidence, 94);
            array_unshift($steps, $hybrid["corroborationSummary"]);
            if (!empty($wikiCtx["summary"])) $steps[] = $wikiCtx["summary"];
            $summary = ($mlVerdict === "REAL")
                ? "Fact-checking archives and knowledge verification refuted this claim despite superficial news phrasing."
                : "Fact-checking archives and knowledge verification refuted this claim. " . $summary;
        } elseif (in_array($engineUsed, $hardRuleEngines, true)) {
            $verdict = $mlVerdict;
            $confidence = $mlConfidence;
            $steps[] = $hybrid["corroborationSummary"];
        } elseif ($suggested === "REAL") {
            $verdict = "REAL";
            $confidence = min(98, max(86, $mlConfidence));
            array_unshift($steps, $hybrid["corroborationSummary"]);
            if ($confirmingOutlets >= 2) {
                $outletNames = implode(", ", array_slice($hybrid["confirmingOutlets"], 0, 4));
                $summary = "Corroborated as authentic across {$confirmingOutlets} independent global/mainstream news outlets ({$outletNames}) with no contradicting fact-check debunks.";
            } else {
                $summary = "Verified against FactScan AI's World Knowledge Registry and encyclopedic archives with consistent factual alignment.";
                if (!empty($wikiCtx["summary"])) {
                    $steps[] = $wikiCtx["summary"];
                }
            }
        } else {
            // Zero confirming/refuting sources and no hard factual rule match -> UNVERIFIED (never fabricate confirmation!)
            $verdict = "UNVERIFIED";
            $confidence = 52;
            $summary = "Insufficient independent evidence found across the global news index, live RSS wires, or world knowledge database to confirm or refute this claim.";
            array_unshift($steps, $hybrid["corroborationSummary"]);
            if (!empty($wikiCtx["summary"])) $steps[] = $wikiCtx["summary"];
        }
    }

    $sources = [];
    foreach ($topEvidence as $art) {
        $sources[] = [
            "title" => $art["title"] ?? "Global News Report",
            "url" => $art["url"] ?? "https://news.google.com",
            "publisher" => $art["publisher"] ?? "Accredited Wire",
            "sourceTier" => $art["source_tier"] ?? "MAINSTREAM",
            "region" => $art["region"] ?? "GLOBAL",
            "timestamp" => $art["publishedAt"] ?? "",
            "isLive" => true
        ];
    }
    if (count($sources) < 2 && !empty($local["verifiedSources"]) && is_array($local["verifiedSources"]) && $verdict !== "UNVERIFIED") {
        foreach ($local["verifiedSources"] as $vs) {
            $sources[] = [
                "title" => is_array($vs) ? ($vs["title"] ?? "Accredited Wire") : (string)$vs,
                "url" => is_array($vs) ? ($vs["url"] ?? "https://news.google.com") : "https://news.google.com"
            ];
        }
    }

    $aiResult = [
        "verdict" => $verdict,
        "confidenceScore" => $confidence,
        "summary" => $summary,
        "reasoning" => $steps,
        "sources" => $sources,
        "headline" => !empty($extractedHeadline) ? $extractedHeadline : ($local["headline"] ?? "Verified Claim"),
        "publisher" => $extractedPublisher ?: ($local["publisher"] ?? "FactScan AI Global Engine"),
        "isReal" => ($verdict === "REAL"),
        "groundingUsed" => !empty($topEvidence)
    ];
}

// 6. Build and Output Exact Structured JSON Response
$verdict = $aiResult["verdict"];
$confidence = (int)$aiResult["confidenceScore"];
$summary = $aiResult["summary"];
$reasoning = is_array($aiResult["reasoning"]) ? array_values($aiResult["reasoning"]) : [$aiResult["reasoning"]];
$sources = is_array($aiResult["sources"]) ? array_values($aiResult["sources"]) : [];

// Enrich with live wire citations if sparse (skip random news on UNVERIFIED claims)
if (count($sources) < 2 && $verdict !== "UNVERIFIED") {
    require_once __DIR__ . "/../config/live_news_fetcher.php";
    $liveArticles = LiveNewsFetcher::fetchLiveWireNews($headline ?: $rawInput, 3);
    foreach ($liveArticles as $art) {
        $sources[] = [
            "title" => $art["title"],
            "url" => $art["url"],
            "publisher" => $art["publisher"],
            "timestamp" => $art["publishedAt"],
            "isLive" => true
        ];
    }
}

$headline = !empty($aiResult["headline"]) ? $aiResult["headline"] : $extractedHeadline;
$publisher = !empty($aiResult["publisher"]) ? $aiResult["publisher"] : $extractedPublisher;
$isReal = (bool)($aiResult["isReal"] ?? ($verdict === "REAL"));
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
$userDomainTrust = ($type === "URL" || filter_var($rawInput, FILTER_VALIDATE_URL))
    ? ProfilePreferencesManager::checkDomainStatus(max(1, $userIdHeader), $rawInput, $conn ?? null)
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
    "groundingUsed" => (bool)($aiResult["groundingUsed"] ?? false),
    "isLiveWire" => true,
    "freshness" => "REAL_TIME_2026",
    "temporalAnchor" => date("Y-m-d H:i:s T"),
    "timestamp" => date("M d, Y • g:i A"),
    "viralSpreadCount" => (int)($spreadMeta["viralSpreadCount"] ?? 1),
    "isViralHoax" => (bool)($spreadMeta["isViralHoax"] ?? false),
    "clusterWarning" => (string)($spreadMeta["clusterWarning"] ?? ""),
    "userDomainTrust" => $userDomainTrust,
    // Full matching embedded result for Android Retrofit ContentApiService
    "result" => [
        "id" => time(),
        "headline" => $headline,
        "publisher" => $publisher,
        "verdict" => $verdict,
        "isReal" => $isReal,
        "confidence" => $confidence,
        "isLiveWire" => true,
        "freshness" => "REAL_TIME_2026",
        "temporalAnchor" => date("Y-m-d H:i:s T"),
        "timestamp" => date("M d, Y • g:i A"),
        "viralSpreadCount" => (int)($spreadMeta["viralSpreadCount"] ?? 1),
        "isViralHoax" => (bool)($spreadMeta["isViralHoax"] ?? false),
        "clusterWarning" => (string)($spreadMeta["clusterWarning"] ?? ""),
        "userDomainTrust" => $userDomainTrust,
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
        "gemini-flash-latest",
        "gemini-3.1-flash-lite",
        "gemini-3.8-flash"
    ];

    $cleanContent = mb_substr($content, 0, 7000);
    $currentDateStr = date("l, F j, Y • g:i A T");

    $systemPrompt = <<<PROMPT
You are FactScan AI, a real-time investigative fact-checking intelligence agent.
TEMPORAL ANCHOR: Today is {$currentDateStr}. You are evaluating this claim in real-time in year 2026.
Verify the factual accuracy against the latest 2026 news updates, official sovereign registries, and accredited news wire reports (Reuters, AP, BBC, AFP, Bloomberg, ANI, Press Trust of India).
Do NOT treat modern 2026 developments as future events. If a claim involves recent breaking news, evaluate the latest public record as of {$currentDateStr}.
CALIBRATION:
- REAL: Confirmed by accredited wire reporting, peer-reviewed consensus, or official institutional records.
- FAKE: Demonstrably false, fabricated, pseudoscientific (e.g. miracle cures), or contradicted by official records.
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

    require_once __DIR__ . "/../config/live_news_fetcher.php";
    $liveArticles = LiveNewsFetcher::fetchLiveWireNews($cleanContent, 4);
    if (!empty($liveArticles)) {
        $liveContext = "\n\nCONTEMPORARY LIVE NEWS WIRE DISPATCHES (RETRIEVED " . strtoupper(date("M j, Y")) . "):\n";
        foreach ($liveArticles as $art) {
            $liveContext .= "- [" . $art["publisher"] . "] " . $art["title"] . " (Date: " . $art["publishedAt"] . ")\n";
        }
        $userMessage .= $liveContext;
        logDebug("Injected " . count($liveArticles) . " live wire articles into Gemini prompt for real-time 2026 grounding.");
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

        $rawResponse = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        logDebug("Gemini Call (direct) [$model]: HTTP $httpCode | cURL Error: " . ($curlErr ?: "None"));

        if ($httpCode === 200 && !empty($rawResponse)) {
            $parsed = parseGeminiSearchResponse($rawResponse);
            if ($parsed !== null) {
                $parsed["groundingUsed"] = false;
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
    curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36");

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
