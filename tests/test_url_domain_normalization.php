<?php
/**
 * FactScan AI - CLI Verification for normalizeUrlForDomain() & URL Check Pipeline
 * Run with: C:\xampp\php\php.exe tests/test_url_domain_normalization.php
 */

require_once __DIR__ . "/../config/url_helper.php";
require_once __DIR__ . "/../config/profile_preferences_manager.php";
require_once __DIR__ . "/../config/url_forensics_engine.php";
require_once __DIR__ . "/../python file/factcheck_engine.php";

$passed = 0;
$failed = 0;

function assertEqual($actual, $expected, string $label): void {
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        $actualStr = var_export($actual, true);
        $expectedStr = var_export($expected, true);
        fwrite(STDERR, "[FAIL] {$label} -> expected {$expectedStr}, got {$actualStr}\n");
    }
}

function assertTrue(bool $condition, string $label): void {
    assertEqual($condition, true, $label);
}

// 1. Core normalizeUrlForDomain() cases from user specification
assertEqual(normalizeUrlForDomain("https://www.thehindu.com/news"), "thehindu.com", "HTTPS + www + path");
assertEqual(normalizeUrlForDomain("http://thehindu.com/news"), "thehindu.com", "HTTP + apex + path");
assertEqual(normalizeUrlForDomain("www.thehindu.com"), "thehindu.com", "Scheme-less www host");
assertEqual(normalizeUrlForDomain("thehindu.com/news"), "thehindu.com", "Scheme-less apex + path");
assertEqual(
    normalizeUrlForDomain("  HTTPS://WWW.TheHindu.com:443/news/national  "),
    "thehindu.com",
    "Whitespace + uppercase + port + deep path"
);
assertEqual(normalizeUrlForDomain(""), null, "Empty input returns null");
assertEqual(normalizeUrlForDomain("   "), null, "Whitespace-only input returns null");
assertEqual(UrlHelper::normalizeUrlForDomain("www.thehindu.com"), "thehindu.com", "Static UrlHelper::normalizeUrlForDomain");

// 2. ProfilePreferencesManager watchlist normalization
assertEqual(
    ProfilePreferencesManager::normalizeDomain("www.thehindu.com/news"),
    "thehindu.com",
    "ProfilePreferencesManager strips www and path"
);
assertEqual(
    ProfilePreferencesManager::normalizeDomain("https://THEHINDU.com:443/sport"),
    "thehindu.com",
    "ProfilePreferencesManager handles uppercase, port, and scheme"
);

// 3. UrlForensicsEngine URL check pipeline without scheme
$forensics = UrlForensicsEngine::analyzeUrl("www.thehindu.com", null, 0);
assertEqual($forensics["domain"] ?? null, "thehindu.com", "UrlForensicsEngine resolves scheme-less www host to thehindu.com");
assertEqual($forensics["publisher_status"] ?? null, "TRUSTED_WIRE", "UrlForensicsEngine matches authoritative publisher status");

// 4. FactCheckEngine evaluation with scheme-less URL
$evalResult = FactCheckEngine::evaluate("Verified national update", "URL", "www.thehindu.com");
assertTrue(is_array($evalResult) && !empty($evalResult["verdict"] ?? ""), "FactCheckEngine evaluates scheme-less URL cleanly");

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
