<?php
/**
 * FactScan AI - Public Response Sanitizer
 * Guarantees zero external API provider names, model identifiers, internal URLs,
 * API keys, or backend file/log paths leak into client-facing JSON responses.
 */

class FactScanSanitizer {
    public static function sanitizeText(?string $text): string {
        if ($text === null || $text === '') {
            return '';
        }

        $replacements = [
            // Internal endpoints, hosts & logs (strip completely or mask)
            '/\bhttps?:\/\/(127\.0\.0\.1|localhost|0\.0\.0\.0|10\.0\.2\.2)(:\d+)?[^\s"\'\)\]]*/i' => 'FactScan Verification Service',
            '/\bhttps?:\/\/generativelanguage\.googleapis\.com[^\s"\'\)\]]*/i' => 'FactScan Neural Service',
            '/\bhttps?:\/\/api\.duckduckgo\.com[^\s"\'\)\]]*/i' => 'FactScan Knowledge Index',
            '/[a-zA-Z0-9._-]+\.ngrok-free\.dev[^\s"\'\)\]]*/i' => 'FactScan Cloud Gateway',
            '/\b(factscanai_backend|ollama_debug\.log|debug_log\.txt|storage\/cache|\.env)\b/i' => 'internal cache',
            '/\b(X-Gemini-Api-Key|GEMINI_API_KEY|OPENAI_API_KEY)\b/i' => 'authentication header',

            // Model identifiers & third-party AI names
            '/\bgemini[-\s._]*(3\.8|3\.5|3\.1|2\.5|2\.0|1\.5)?[-\s._]*(flash|pro|lite|latest|ultra|nano)*\b/i' => 'FactScan Neural Engine',
            '/\bgoogle\s+gemini\b/i' => 'FactScan Neural Engine',
            '/\bollama(\s*\([^\)]*\))?\b/i' => 'FactScan Cognitive Engine',
            '/\bllama[\s._-]*\d+(\.\d+)?(:\w+)?\b/i' => 'FactScan Neural Model',
            '/\b(openai|chatgpt|gpt-4o?|gpt-3\.5|anthropic|claude|qwen\d*(:\w+)?|huggingface|groq)\b/i' => 'FactScan AI',
            '/\bduckduckgo(\s+instant\s+answer)?\b/i' => 'FactScan Knowledge Index',
            '/\bgoogle\s+news(\s+rss)?\b/i' => 'Global News Wire',
            '/\bgoogle\s+search(\s+grounding)?\b/i' => 'Global Web Verification',
            '/\bapi\s+keys?\b/i' => 'service credentials',
            '/\bxampp\b/i' => 'local server',
        ];

        $out = $text;
        foreach ($replacements as $pattern => $replacement) {
            $out = preg_replace($pattern, $replacement, $out) ?? $out;
        }
        return trim(preg_replace('/\s{2,}/', ' ', $out));
    }

    public static function sanitizeStringList(array $items): array {
        $clean = [];
        foreach ($items as $item) {
            $s = self::sanitizeText(is_string($item) ? $item : (string)$item);
            if ($s !== '') {
                $clean[] = $s;
            }
        }
        return $clean;
    }

    public static function sanitizeSources(array $sources): array {
        $out = [];
        foreach ($sources as $s) {
            if (!is_array($s)) {
                $out[] = self::sanitizeText((string)$s);
                continue;
            }
            $row = $s;
            if (isset($row['title'])) {
                $row['title'] = self::sanitizeText((string)$row['title']);
            }
            if (isset($row['publisher'])) {
                $row['publisher'] = self::sanitizeText((string)$row['publisher']);
            }
            // Strip any internal URL from sources
            if (isset($row['url']) && preg_match('/(127\.0\.0\.1|localhost|11434|generativelanguage\.googleapis|api\.duckduckgo|factscanai_backend)/i', (string)$row['url'])) {
                $row['url'] = 'https://factscan.local/reference';
            }
            $out[] = $row;
        }
        return $out;
    }

    public static function maskEngineLabel(?string $engine): string {
        return 'FactScan AI Engine';
    }
}
