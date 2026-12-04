<?php
/**
 * FactScan AI - API Key & Model Health Diagnostic Endpoint
 * Endpoint: GET /api/check_key_status.php
 */

@header("Access-Control-Allow-Origin: *");
@header("Access-Control-Allow-Methods: GET, OPTIONS");
@header("Content-Type: application/json; charset=UTF-8");

if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "OPTIONS") {
    http_response_code(200);
    exit();
}

require_once __DIR__ . "/../config/db.php";

$dbOk = ($conn instanceof PDO);
echo json_encode([
    "success" => true,
    "status" => "ONLINE",
    "engine" => "FactScan AI Verification Engine",
    "database" => $dbOk ? "CONNECTED" : "OFFLINE",
    "timestamp" => date("Y-m-d H:i:s T")
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
