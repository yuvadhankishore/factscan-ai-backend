<?php
ini_set('display_errors', '0');
error_reporting(0);
if (ob_get_level() === 0) {
    ob_start();
}

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-User-Id");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(204);
    exit;
}

require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/history_persistence.php";
require_once __DIR__ . "/../config/multi_source_bridge.php";
require_once __DIR__ . "/../config/ai_bridge.php";

$rawInput = file_get_contents("php://input");
$data = json_decode($rawInput, true);
if (!is_array($data)) {
    $data = $_POST;
}

$userId = factscanResolveAuthenticatedUserId($data);

$claim = "";
$maxSources = 6;

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $claim = trim($data["claim"] ?? $data["text"] ?? $data["input"] ?? $_POST["claim"] ?? "");
    if (!empty($data["maxSources"])) {
        $maxSources = (int)$data["maxSources"];
    }
} else {
    $claim = trim($_GET["claim"] ?? $_GET["q"] ?? "");
    if (!empty($_GET["maxSources"])) {
        $maxSources = (int)$_GET["maxSources"];
    }
}

if (empty($claim)) {
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "Please provide a 'claim' or 'text' parameter to cross-reference across global sources."
    ]);
    exit;
}

try {
    $crossCheckResult = MultiSourceBridge::crossCheck($claim, $maxSources);
    $pred = null;
    $entityAudit = null;
    if (class_exists("PythonAiBridge")) {
        $pred = PythonAiBridge::predict($claim);
        if ($pred && in_array($pred["engine"] ?? "", ["geopolitical_entity_verifier", "entity_fact_checker"])) {
            $entityAudit = [
                "isContradiction" => true,
                "engine" => $pred["engine"],
                "summary" => $pred["summary"],
                "headline" => $pred["headline"]
            ];
        }
    }

    $consensus = $crossCheckResult["consensus"] ?? [
        "consensusScore" => 75.0,
        "corroboratingCount" => 1,
        "refutingCount" => 0,
        "neutralCount" => 1,
        "consensusVerdict" => "MODERATE_GLOBAL_CONSENSUS",
        "summary" => "Cross-source corroboration completed."
    ];
    $crossArticles = $crossCheckResult["sources"] ?? [];

    $consensusScore = (int)round((float)($consensus["consensusScore"] ?? 75));
    $consensusVerdict = strtoupper((string)($consensus["consensusVerdict"] ?? ""));
    $isConsensusReal = $entityAudit === null && (
        str_contains($consensusVerdict, "REAL") ||
        str_contains($consensusVerdict, "VERIFIED") ||
        str_contains($consensusVerdict, "CORROBORATED") ||
        $consensusScore >= 60
    );
    $whyResult = $pred["whyThisResult"] ?? ($consensus["summary"] ?? "Multi-source consensus evaluated.");
    $verdictJust = $pred["verdictJustification"] ?? ($consensus["summary"] ?? "Consensus synthesis complete.");

    $formattedSources = [];
    foreach (array_slice($crossArticles, 0, 5) as $art) {
        if (!is_array($art)) continue;
        $srcTitle = trim((string)($art["publisher"] ?? $art["source"] ?? $art["title"] ?? ""));
        $srcUrl = trim((string)($art["url"] ?? $art["link"] ?? ""));
        if ($srcTitle !== "" && $srcUrl !== "") {
            $formattedSources[] = "$srcTitle ($srcUrl)";
        } elseif ($srcUrl !== "") {
            $formattedSources[] = $srcUrl;
        } elseif ($srcTitle !== "") {
            $formattedSources[] = $srcTitle;
        }
    }

    $savedHistoryId = null;
    if ($userId > 0 && isset($conn) && $conn instanceof PDO) {
        $savedHistoryId = factscanPersistVerificationHistory($conn, $userId, [
            "input_type" => "TEXT_CLAIM",
            "claim_input" => $claim,
            "headline" => $entityAudit["headline"] ?? mb_substr($claim, 0, 140, "UTF-8"),
            "publisher" => "Multi-Source Consensus",
            "is_real" => $isConsensusReal ? 1 : 0,
            "confidence" => $entityAudit !== null ? (int)($pred["confidence"] ?? 92) : max(50, min(98, $consensusScore)),
            "summary" => $whyResult,
            "warning_signals" => $entityAudit !== null ? [($entityAudit["summary"] ?? "Entity contradiction detected")] : [],
            "verified_sources" => $formattedSources,
            "raw_gemini_response" => [
                "whyThisResult" => $whyResult,
                "verdictJustification" => $verdictJust,
                "reasoningSteps" => [$verdictJust],
                "engine" => $pred["engine"] ?? "multi_source_consensus",
            ],
        ], dirname(__DIR__));
    }

    http_response_code(200);
    echo json_encode([
        "success" => true,
        "timestamp" => date("c"),
        "claim" => $claim,
        "verificationId" => $savedHistoryId,
        "entityFactAudit" => $entityAudit,
        "whyThisResult" => $whyResult,
        "verdictJustification" => $verdictJust,
        "multiSourceConsensus" => $consensus,
        "crossSourceArticles" => $crossArticles,
        "articleCount" => count($crossArticles)
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Error executing cross-source check: " . $e->getMessage()
    ]);
}
?>

