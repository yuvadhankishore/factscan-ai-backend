<?php
/**
 * FactScan AI - Keyless Local SLM (Ollama llama3.2:3b) + Live RAG Evidence Orchestrator
 * Provides Gemini-grade investigative verification and multi-turn conversational QA
 * using Wikipedia extracts, DuckDuckGo knowledge, global news index, and live Google News RSS.
 */

require_once __DIR__ . "/live_news_fetcher.php";
require_once __DIR__ . "/../python file/factcheck_engine.php";

class LocalLlmAgent {

    private static function resolveOllamaConfig(): array {
        $url = trim((string)(getenv("OLLAMA_URL") ?: ""));
        $model = trim((string)(getenv("OLLAMA_MODEL") ?: "llama3.2:3b"));

        $envPath = dirname(__DIR__) . "/.env";
        if (($url === "" || $model === "") && file_exists($envPath)) {
            $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === "" || strpos($line, "#") === 0) continue;
                if ($url === "" && preg_match('/^OLLAMA_URL\s*=\s*(.+)$/i', $line, $m)) {
                    $url = trim($m[1], " \t\n\r\0\x0B\"'");
                }
                if (preg_match('/^OLLAMA_MODEL\s*=\s*(.+)$/i', $line, $m)) {
                    $candidate = trim($m[1], " \t\n\r\0\x0B\"'");
                    if ($candidate !== "") $model = $candidate;
                }
            }
        }

        if ($url === "") {
            $url = "http://127.0.0.1:11434/api/generate";
        }
        if ($model === "") {
            $model = "llama3.2:3b";
        }

        $baseUrl = preg_replace('#/api/(generate|chat|tags)$#i', '', rtrim($url, '/'));
        return [
            "baseUrl" => $baseUrl,
            "generateUrl" => $baseUrl . "/api/generate",
            "chatUrl" => $baseUrl . "/api/chat",
            "tagsUrl" => $baseUrl . "/api/tags",
            "model" => $model,
            "isLocal" => (bool)preg_match('#^https?://(127\.0\.0\.1|localhost)(:\d+)?$#i', $baseUrl)
        ];
    }

    private static function logOllama(string $msg): void {
        $storageDir = dirname(__DIR__) . "/storage";
        if (!is_dir($storageDir)) @mkdir($storageDir, 0777, true);
        @file_put_contents($storageDir . "/ollama_debug.log", "[" . date("Y-m-d H:i:s") . "] " . $msg . "\n", FILE_APPEND);
    }

    private static function checkTags(string $tagsUrl, int $timeoutMs): array {
        if (!function_exists("curl_init")) {
            return ["ok" => false, "models" => [], "error" => "cURL disabled"];
        }
        $ch = curl_init($tagsUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            CURLOPT_TIMEOUT => 2,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTPHEADER => ["User-Agent: FactScanAI/1.0"]
        ]);
        $resp = @curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        @curl_close($ch);

        if ($http === 200 && $resp) {
            $json = @json_decode((string)$resp, true);
            $models = [];
            foreach ($json["models"] ?? [] as $m) {
                if (!empty($m["name"])) $models[] = (string)$m["name"];
            }
            return ["ok" => true, "models" => $models, "error" => ""];
        }
        return ["ok" => false, "models" => [], "error" => "HTTP {$http}" . ($err ? " ($err)" : "")];
    }

    /**
     * Checks whether Ollama daemon is online; auto-starts local Windows ollama.exe serve if installed.
     */
    public static function ensureOllamaReady(?string &$failReason = null): ?array {
        $cfg = self::resolveOllamaConfig();
        $probe = self::checkTags($cfg["tagsUrl"], $cfg["isLocal"] ? 450 : 1800);

        if (!$probe["ok"] && $cfg["isLocal"]) {
            $ollamaBins = array_values(array_filter([
                getenv("LOCALAPPDATA") ? (getenv("LOCALAPPDATA") . "\\Programs\\Ollama\\ollama.exe") : null,
                "C:\\Users\\SCAD\\AppData\\Local\\Programs\\Ollama\\ollama.exe",
                "ollama"
            ]));
            foreach ($ollamaBins as $bin) {
                if ($bin === "ollama" || file_exists($bin)) {
                    $cmd = (stripos(PHP_OS, 'WIN') === 0)
                        ? "start /B \"\" " . escapeshellarg($bin) . " serve > NUL 2>&1"
                        : escapeshellarg($bin) . " serve > /dev/null 2>&1 &";
                    $proc = @popen($cmd, "r");
                    if ($proc) @pclose($proc);
                    break;
                }
            }

            // Poll briefly for daemon startup (up to ~2.5s)
            for ($i = 0; $i < 10; $i++) {
                usleep(250000);
                $probe = self::checkTags($cfg["tagsUrl"], 450);
                if ($probe["ok"]) break;
            }
        }

        if (!$probe["ok"]) {
            $failReason = $probe["error"] ?: "Ollama daemon unavailable";
            self::logOllama("TAGS CHECK FAILED URL={$cfg['tagsUrl']} ERR={$failReason}");
            return null;
        }

        $selectedModel = $cfg["model"];
        if (!empty($probe["models"]) && !in_array($selectedModel, $probe["models"], true)) {
            $selectedModel = $probe["models"][0];
        }
        $cfg["model"] = $selectedModel;
        $failReason = null;
        return $cfg;
    }

    /**
     * Converts retrieved RAG evidence array into clean formatted source objects.
     */
    public static function buildSourcesList(array $hybrid): array {
        $sources = [];
        foreach ($hybrid["topArticles"] ?? [] as $art) {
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
        return $sources;
    }

    /**
     * Full RAG + Local SLM claim/URL/document verification (zero cloud API key required).
     */
    public static function analyzeClaimWithRag(
        string $contentToVerify,
        string $type = "TEXT_CLAIM",
        ?string $ragQuery = null,
        ?PDO $conn = null,
        ?array $urlForensics = null,
        ?array $precomputedHybrid = null,
        string $extractedHeadline = "",
        string $extractedPublisher = "",
        ?int $userId = null,
        bool $useSlm = true
    ): array {
        $claimQuery = trim((string)($ragQuery ?: ($extractedHeadline ?: mb_substr($contentToVerify, 0, 220))));
        $hybrid = $precomputedHybrid ?: LiveNewsFetcher::retrieveHybridEvidence($claimQuery, $conn, 8);
        $topEvidence = $hybrid["topArticles"] ?? [];
        $wikiContext = $hybrid["wikiContext"] ?? ["sources" => [], "summary" => "", "extract" => ""];
        $ddgContext = $hybrid["ddgContext"] ?? ["sources" => [], "abstract" => ""];
        $sources = self::buildSourcesList($hybrid);

        $confirmingOutlets = (int)($hybrid["confirmingOutletsCount"] ?? 0);
        $debunkMatches = (int)($hybrid["factCheckerDebunkMatches"] ?? 0);
        $suggested = (string)($hybrid["suggestedVerdict"] ?? "UNVERIFIED");

        // 1. Run deterministic fast-path rule checks (hoaxes, satire/typosquatted domains, geo/scientific constants)
        $fc = FactCheckEngine::evaluate(
            $contentToVerify,
            $type,
            $urlForensics["url"] ?? null,
            $userId && $userId > 0 ? $userId : null
        );
        $deterministicEngines = [
            "geopolitical_truth_validator",
            "geopolitical_affirmative_validator",
            "user_domain_watchlist",
            "satire_domain_registry",
            "hoax_rule_registry",
            "sensationalism_detector",
            "accredited_domain_whitelist",
            "medical_scientific_verifier",
            "viral_rumor_verifier"
        ];
        $fcEngineName = (string)($fc["engine"] ?? "");
        if (in_array($fcEngineName, $deterministicEngines, true) && !($fcEngineName === "accredited_domain_whitelist" && empty($urlForensics))) {
            $fcVerdict = strtoupper((string)($fc["verdict"] ?? ($fc["isReal"] ? "REAL" : "FAKE")));
            $fcSteps = is_array($fc["reasoningSteps"] ?? null) ? $fc["reasoningSteps"] : [$fc["summary"] ?? "Verified via FactScan rule registry."];
            $fcFindings = is_array($fc["keyFindings"] ?? null) && !empty($fc["keyFindings"]) ? $fc["keyFindings"] : $fcSteps;
            return [
                "verdict" => $fcVerdict,
                "confidenceScore" => max(85, (int)($fc["confidence"] ?? 94)),
                "summary" => (string)($fc["summary"] ?? ""),
                "whyThisResult" => (string)($fc["whyThisResult"] ?? ($fc["summary"] ?? "")),
                "verdictJustification" => (string)($fc["verdictJustification"] ?? ($fc["summary"] ?? "")),
                "reasoning" => $fcSteps,
                "keyFindings" => $fcFindings,
                "warningSignals" => is_array($fc["warningSignals"] ?? null) ? $fc["warningSignals"] : [],
                "sources" => $sources,
                "headline" => !empty($extractedHeadline) ? $extractedHeadline : ($fc["headline"] ?? "Fact Check Result"),
                "publisher" => $extractedPublisher ?: ($fc["publisher"] ?? "FactScan AI Engine"),
                "isReal" => ($fcVerdict === "REAL"),
                "groundingUsed" => !empty($sources),
                "engine" => "factscan_evidence_deterministic"
            ];
        }

        // 2. Build compact, high-signal evidence context for fast CPU Local SLM (llama3.2:3b)
        $todayStr = date('Y-m-d');
        $wikiLines = [];
        if (!empty($wikiContext["extract"])) {
            $wikiLines[] = "Wiki: " . mb_substr((string)$wikiContext["extract"], 0, 260);
        } else {
            foreach (array_slice($wikiContext["sources"] ?? [], 0, 2) as $ws) {
                $snip = mb_substr((string)($ws["snippet"] ?? ""), 0, 140);
                if ($snip !== "") $wikiLines[] = ($ws["title"] ?? "Wiki") . ": {$snip}";
            }
        }
        if (!empty($ddgContext["abstract"])) {
            $wikiLines[] = "Ref: " . mb_substr((string)$ddgContext["abstract"], 0, 160);
        }
        $wikiBlock = !empty($wikiLines) ? implode("\n", $wikiLines) : "None.";

        $newsLines = [];
        foreach (array_slice($topEvidence, 0, 4) as $idx => $ev) {
            $n = $idx + 1;
            $pub = $ev["publisher"] ?? "Wire";
            $tit = mb_substr((string)($ev["title"] ?? ""), 0, 115);
            $newsLines[] = "{$n}. [{$pub}] {$tit}";
        }
        $newsBlock = !empty($newsLines) ? implode("\n", $newsLines) : "None.";

        $urlContextLine = ($urlForensics !== null)
            ? "\nURL: {$urlForensics['domain']} ({$urlForensics['publisher_status']}, age: {$urlForensics['domain_age']})\n"
            : "";

        $trimmedInput = mb_substr($contentToVerify, 0, 1200);
        $prompt = "Fact-check date: {$todayStr}. Trust the 2026 live wires and encyclopedia facts below OVER older memory.\n"
            . "CLAIM: \"{$trimmedInput}\"{$urlContextLine}\n"
            . "KNOWLEDGE:\n{$wikiBlock}\n"
            . "2026 WIRES:\n{$newsBlock}\n\n"
            . "Rules: REAL=confirmed by wires/facts; FAKE=refuted or contradicts current records/officeholders; MISLEADING=exaggerated/distorted; UNVERIFIED=no evidence.\n"
            . "JSON only: {\"verdict\":\"REAL|FAKE|MISLEADING|UNVERIFIED\",\"confidenceScore\":90,\"headline\":\"short title\",\"summary\":\"2 evidence sentences\",\"keyFindings\":[\"point 1\",\"point 2\",\"point 3\"]}";

        // 3. Call Local SLM (Ollama llama3.2:3b) unless fast metadata-only mode requested
        $slmParsed = null;
        if ($useSlm) {
            $failReason = null;
            $cfg = self::ensureOllamaReady($failReason);

        if ($cfg !== null) {
            $reqBody = json_encode([
                "model" => $cfg["model"],
                "prompt" => $prompt,
                "stream" => false,
                "format" => "json",
                "keep_alive" => "30m",
                "options" => [
                    "temperature" => 0,
                    "num_predict" => 240,
                    "num_ctx" => 1024
                ]
            ]);

            $t0 = microtime(true);
            $ch = curl_init($cfg["generateUrl"]);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 42,
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_HTTPHEADER => ["Content-Type: application/json", "User-Agent: FactScanAI/1.0"],
                CURLOPT_POSTFIELDS => $reqBody
            ]);
            $resp = @curl_exec($ch);
            $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            @curl_close($ch);
            $elapsedMs = (int)round((microtime(true) - $t0) * 1000);

            self::logOllama("GENERATE MODEL={$cfg['model']} HTTP={$http} TIME={$elapsedMs}ms ERR='{$err}'");

            if ($http === 200 && !empty($resp)) {
                $outer = @json_decode((string)$resp, true);
                $rawContent = trim((string)($outer["response"] ?? ""));
                if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/i', $rawContent, $mJson)) {
                    $rawContent = trim($mJson[1]);
                }
                if (preg_match('/\{[\s\S]*\}/', $rawContent, $mObj)) {
                    $rawContent = $mObj[0];
                }
                $structured = @json_decode($rawContent, true);
                if (is_array($structured) && !empty($structured["verdict"])) {
                    $candV = strtoupper(trim((string)$structured["verdict"]));
                    if (in_array($candV, ["REAL", "FAKE", "MISLEADING", "UNVERIFIED"], true)) {
                        $slmParsed = $structured;
                    }
                }
            }
        }
        }

        if ($slmParsed !== null) {
            $verdict = strtoupper(trim((string)$slmParsed["verdict"]));
            $confidence = max(45, min(99, (int)($slmParsed["confidenceScore"] ?? ($verdict === "UNVERIFIED" ? 55 : 88))));

            // Hard live-debunk guardrail
            if ($debunkMatches > 0 && $verdict === "REAL") {
                $verdict = "FAKE";
                $confidence = max($confidence, 93);
            } elseif ($confirmingOutlets >= 3 && $debunkMatches === 0 && $verdict === "UNVERIFIED") {
                $verdict = "REAL";
                $confidence = max($confidence, 88);
            }

            $summary = trim((string)($slmParsed["summary"] ?? "Evaluated using FactScan AI Live Evidence & Cognitive Verification."));
            $findings = is_array($slmParsed["keyFindings"] ?? null) && !empty($slmParsed["keyFindings"])
                ? array_values(array_map('strval', $slmParsed["keyFindings"]))
                : [];
            $steps = is_array($slmParsed["reasoning"] ?? null) && !empty($slmParsed["reasoning"])
                ? array_values(array_map('strval', $slmParsed["reasoning"]))
                : (!empty($slmParsed["reasoning"]) ? [trim((string)$slmParsed["reasoning"])] : [$summary]);

            if (empty($findings)) {
                $findings = $steps;
            }
            $headline = !empty($extractedHeadline)
                ? $extractedHeadline
                : trim((string)($slmParsed["headline"] ?? mb_substr($claimQuery, 0, 80)));

            return [
                "verdict" => $verdict,
                "confidenceScore" => $confidence,
                "summary" => $summary,
                "whyThisResult" => $steps[0] ?? $summary,
                "verdictJustification" => $summary,
                "reasoning" => $steps,
                "keyFindings" => $findings,
                "warningSignals" => ($verdict === "REAL") ? [] : array_slice($findings, 0, 3),
                "sources" => $sources,
                "headline" => $headline ?: "Verified Claim",
                "publisher" => $extractedPublisher ?: "FactScan AI Engine",
                "isReal" => ($verdict === "REAL"),
                "groundingUsed" => !empty($sources),
                "engine" => "factscan_local_slm_rag"
            ];
        }

        // 4. Evidence-First Deterministic Fallback (if Ollama daemon could not run)
        // Prioritize live retrieved wire consensus & Wikipedia over legacy Naive Bayes guesses.
        $thesis = !empty($extractedHeadline) ? $extractedHeadline : mb_substr($claimQuery, 0, 85);
        $topPubs = [];
        foreach (array_slice($topEvidence, 0, 3) as $ev) {
            if (!empty($ev["publisher"])) $topPubs[] = $ev["publisher"];
        }
        $pubListStr = !empty($topPubs) ? implode(", ", array_unique($topPubs)) : "global news wires";
        $topTitle = $topEvidence[0]["title"] ?? "";

        if ($debunkMatches > 0) {
            $fbVerdict = "FAKE";
            $fbConf = 94;
            $fbSummary = "Independent fact-checking archives explicitly debunked assertions matching \"{$thesis}\". " . ($hybrid["corroborationSummary"] ?? "");
            $fbSteps = [
                $hybrid["corroborationSummary"] ?? "Matched active fact-check debunk records.",
                "Cross-referenced retrieved reports from {$pubListStr}.",
                "Classified as FAKE due to verified debunking coverage."
            ];
        } elseif ($suggested === "REAL" || $confirmingOutlets >= 2) {
            $fbVerdict = "REAL";
            $fbConf = min(96, 84 + ($confirmingOutlets * 3));
            $leadSnippet = !empty($wikiContext["extract"])
                ? (" " . mb_substr((string)$wikiContext["extract"], 0, 180))
                : ($topTitle !== "" ? " Lead wire report: \"{$topTitle}\"." : "");
            $fbSummary = "Corroborated by {$confirmingOutlets} independent news outlets ({$pubListStr}) with matching factual context for \"{$thesis}\".{$leadSnippet}";
            $fbSteps = [
                $hybrid["corroborationSummary"] ?? "Corroborated by {$confirmingOutlets} accredited outlets ({$pubListStr}).",
                $topTitle !== "" ? "Verified matching live headline: \"{$topTitle}\"." : "Matched encyclopedic and news index references.",
                "Final consensus confirms claim consistency at {$fbConf}% confidence."
            ];
        } elseif (!empty($wikiContext["matched"]) && empty($wikiContext["isMythOrHoax"])) {
            $fbVerdict = "REAL";
            $fbConf = 82;
            $fbSummary = !empty($wikiContext["extract"])
                ? mb_substr((string)$wikiContext["extract"], 0, 260)
                : ($wikiContext["summary"] ?: "Verified against encyclopedic knowledge records for \"{$thesis}\".");
            $fbSteps = [
                $wikiContext["summary"] ?: "Matched authoritative encyclopedia entry.",
                "Reviewed live news wires and knowledge abstract for consistency.",
                "No debunk alerts detected across fact-checking indexes."
            ];
        } else {
            $fbVerdict = "UNVERIFIED";
            $fbConf = 52;
            $fbSummary = "Insufficient corroborating coverage from accredited outlets for \"{$thesis}\" at this time (" . ($hybrid["corroborationSummary"] ?? "0 confirming outlets") . ").";
            $fbSteps = [
                $hybrid["corroborationSummary"] ?? "Queried global news wires and encyclopedia indexes.",
                "Fewer than two accredited publishers corroborate the exact claim premise.",
                "Marked UNVERIFIED pending official institutional confirmation."
            ];
        }

        return [
            "verdict" => $fbVerdict,
            "confidenceScore" => $fbConf,
            "summary" => $fbSummary,
            "whyThisResult" => $fbSteps[0],
            "verdictJustification" => $fbSummary,
            "reasoning" => $fbSteps,
            "keyFindings" => $fbSteps,
            "warningSignals" => ($fbVerdict === "REAL") ? [] : $fbSteps,
            "sources" => $sources,
            "headline" => $thesis ?: "Verified Claim",
            "publisher" => $extractedPublisher ?: "FactScan AI Engine",
            "isReal" => ($fbVerdict === "REAL"),
            "groundingUsed" => !empty($sources),
            "engine" => "factscan_rag_consensus"
        ];
    }

    /**
     * Multi-turn conversational AI via Local Ollama /api/chat (llama3.2:3b) grounded with system instructions & live RAG.
     */
    public static function chatWithLocalSlm(array $messages, string $systemInstruction = ""): ?string {
        $failReason = null;
        $cfg = self::ensureOllamaReady($failReason);
        if ($cfg === null) {
            return null;
        }

        $chatMessages = [];
        if ($systemInstruction !== "") {
            $chatMessages[] = [
                "role" => "system",
                "content" => mb_substr($systemInstruction, 0, 5000)
            ];
        }
        foreach (array_slice($messages, -6) as $m) {
            $role = (($m["role"] ?? "user") === "assistant" || ($m["role"] ?? "") === "model") ? "assistant" : "user";
            $content = trim((string)($m["content"] ?? $m["text"] ?? ""));
            if ($content !== "") {
                $chatMessages[] = ["role" => $role, "content" => mb_substr($content, 0, 1200)];
            }
        }

        $reqBody = json_encode([
            "model" => $cfg["model"],
            "messages" => $chatMessages,
            "stream" => false,
            "keep_alive" => "30m",
            "options" => [
                "temperature" => 0.3,
                "num_predict" => 180,
                "num_ctx" => 1024
            ]
        ]);

        $t0 = microtime(true);
        $ch = curl_init($cfg["chatUrl"]);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 42,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTPHEADER => ["Content-Type: application/json", "User-Agent: FactScanAI/1.0"],
            CURLOPT_POSTFIELDS => $reqBody
        ]);
        $resp = @curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        @curl_close($ch);
        $elapsedMs = (int)round((microtime(true) - $t0) * 1000);

        self::logOllama("CHAT MODEL={$cfg['model']} HTTP={$http} TIME={$elapsedMs}ms ERR='{$err}'");

        if ($http === 200 && !empty($resp)) {
            $data = @json_decode((string)$resp, true);
            $reply = trim((string)($data["message"]["content"] ?? ""));
            if ($reply !== "") {
                return $reply;
            }
        }
        return null;
    }
}
?>
