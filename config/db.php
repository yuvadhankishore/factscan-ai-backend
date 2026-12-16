<?php
$host = getenv('FACTSCAN_DB_HOST') ?: "localhost";
$port = getenv('FACTSCAN_DB_PORT') ?: "3306";
$dbname = getenv('FACTSCAN_DB_NAME') ?: "factscanai";
$username = getenv('FACTSCAN_DB_USER') ?: "root";
$password = getenv('FACTSCAN_DB_PASS');
if ($password === false) {
    $password = "";
}

$conn = null;
try {
    $conn = new PDO(
        "mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4",
        $username,
        $password
    );

    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $conn->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
} catch (PDOException $e) {
    error_log("Database connection failed: " . $e->getMessage());
    $conn = null;
}
