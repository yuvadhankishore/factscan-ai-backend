<?php
/**
 * Shared authentication resolution & verification_history persistence helpers.
 * Ensures Web and Android verifications write identical history rows for the same user ID.
 */

if (!function_exists('factscanResolveAuthenticatedUserId')) {
    function factscanResolveAuthenticatedUserId(?array $body = null): int
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start();
        }

        $candidates = [
            $_SESSION['user_id'] ?? null,
            $_SERVER['HTTP_X_USER_ID'] ?? null,
            $_GET['user_id'] ?? null,
            $_GET['id'] ?? null,
            is_array($body) ? ($body['user_id'] ?? null) : null,
            $_POST['user_id'] ?? null,
        ];

        if (function_exists('getallheaders')) {
            $headers = @getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $k => $v) {
                    if (strcasecmp((string)$k, 'X-User-Id') === 0) {
                        $candidates[] = $v;
                        break;
                    }
                }
            }
        }

        foreach ($candidates as $candidate) {
            $uid = filter_var($candidate, FILTER_VALIDATE_INT);
            if ($uid !== false && (int)$uid > 0) {
                return (int)$uid;
            }
        }

        return 0;
    }
}

if (!function_exists('factscanPersistVerificationHistory')) {
    function factscanPersistVerificationHistory(
        ?PDO $conn,
        int $userId,
        array $record,
        ?string $backendRoot = null
    ): ?int {
        if (!$conn || $userId <= 0) {
            return null;
        }

        try {
            $stmtSet = $conn->prepare("SELECT auto_save_history FROM user_settings WHERE user_id = :uid LIMIT 1");
            $stmtSet->execute([':uid' => $userId]);
            $settings = $stmtSet->fetch(PDO::FETCH_ASSOC);
            if ($settings && !(bool)$settings['auto_save_history']) {
                return null;
            }

            $rawType = strtoupper(trim((string)($record['input_type'] ?? 'TEXT_CLAIM')));
            $dbInputType = match ($rawType) {
                'URL' => 'URL',
                'DOCUMENT', 'DOCUMENT_UPLOAD', 'FILE', 'PDF', 'DOCX', 'IMAGE', 'AUDIO', 'VIDEO' => 'DOCUMENT_UPLOAD',
                default => 'TEXT_CLAIM',
            };

            $claimInput = trim((string)($record['claim_input'] ?? ''));
            $headline = trim((string)($record['headline'] ?? ''));
            if ($headline === '') {
                $headline = mb_substr(preg_replace('/\s+/', ' ', $claimInput) ?: 'FactScan Claim', 0, 140, 'UTF-8');
            }
            if ($claimInput === '') {
                $claimInput = $headline;
            }

            $publisher = trim((string)($record['publisher'] ?? 'FactScan AI'));
            if ($publisher === '') {
                $publisher = 'FactScan AI';
            }

            $isReal = !empty($record['is_real']) ? 1 : 0;
            $confidence = max(0, min(100, (int)($record['confidence'] ?? 80)));
            $summary = trim((string)($record['summary'] ?? ''));
            if ($summary === '') {
                $summary = 'Verification completed via FactScan AI.';
            }

            $signalsVal = $record['warning_signals'] ?? [];
            $signalsJson = is_string($signalsVal)
                ? $signalsVal
                : json_encode(array_values((array)$signalsVal), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $sourcesVal = $record['verified_sources'] ?? [];
            $sourcesJson = is_string($sourcesVal)
                ? $sourcesVal
                : json_encode(array_values((array)$sourcesVal), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $rawEngine = $record['raw_gemini_response'] ?? 'FactScan AI Engine';
            $rawGeminiJson = is_string($rawEngine)
                ? $rawEngine
                : json_encode($rawEngine, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $headlineShort = mb_substr($headline, 0, 250, 'UTF-8');

            // Guard against accidental immediate duplicates (e.g. double click / retry)
            $stmtDup = $conn->prepare("
                SELECT id FROM verification_history
                WHERE user_id = :uid AND headline = :headline
                  AND created_at >= (NOW() - INTERVAL 3 MINUTE)
                ORDER BY id DESC LIMIT 1
            ");
            $stmtDup->execute([
                ':uid' => $userId,
                ':headline' => $headlineShort,
            ]);
            if ($existingId = $stmtDup->fetchColumn()) {
                return (int)$existingId;
            }

            $stmtIns = $conn->prepare("
                INSERT INTO verification_history (
                    user_id, input_type, claim_input, headline, publisher,
                    is_real, confidence, summary, warning_signals, verified_sources,
                    raw_gemini_response
                ) VALUES (
                    :user_id, :input_type, :claim_input, :headline, :publisher,
                    :is_real, :confidence, :summary, :warning_signals, :verified_sources,
                    :raw_gemini_response
                )
            ");
            $stmtIns->execute([
                ':user_id' => $userId,
                ':input_type' => $dbInputType,
                ':claim_input' => mb_substr($claimInput, 0, 5000, 'UTF-8'),
                ':headline' => $headlineShort,
                ':publisher' => mb_substr($publisher, 0, 95, 'UTF-8'),
                ':is_real' => $isReal,
                ':confidence' => $confidence,
                ':summary' => mb_substr($summary, 0, 5000, 'UTF-8'),
                ':warning_signals' => $signalsJson ?: '[]',
                ':verified_sources' => $sourcesJson ?: '[]',
                ':raw_gemini_response' => $rawGeminiJson ?: 'FactScan AI Engine',
            ]);

            $newId = (int)$conn->lastInsertId();
            factscanInvalidatePersonalAnalysisCache($userId, $backendRoot);

            return $newId;
        } catch (Throwable $e) {
            error_log("factscanPersistVerificationHistory error: " . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('factscanInvalidatePersonalAnalysisCache')) {
    function factscanInvalidatePersonalAnalysisCache(int $userId, ?string $backendRoot = null): void
    {
        if ($userId <= 0) {
            return;
        }
        $rootDir = $backendRoot ?: dirname(__DIR__);
        $cacheDir = $rootDir . '/storage/cache';
        @unlink($cacheDir . "/personal_analysis_{$userId}_week.json");
        @unlink($cacheDir . "/personal_analysis_{$userId}_month.json");
    }
}
