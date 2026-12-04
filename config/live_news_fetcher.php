<?php
/**
 * FactScan AI - Live News & Wire Fetcher
 * Fetches real-time breaking news wire reports and articles to ground AI analysis
 * in current 2026 public developments, bypassing LLM static training cutoffs.
 */

class LiveNewsFetcher {

    /**
     * Searches live news wire repositories for a given claim or entity
     */
    public static function fetchLiveWireNews(string $query, int $maxResults = 5): array {
        $cleanQuery = self::extractSearchKeywords($query);
        if (empty($cleanQuery)) return [];

        $cacheDir = dirname(__DIR__) . "/storage/cache";
        if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);
        $cacheFile = $cacheDir . "/rss_" . md5(mb_strtolower($cleanQuery) . "_" . $maxResults) . ".json";
        if (file_exists($cacheFile) && (time() - filemtime($cacheFile) < 300)) {
            $cached = @json_decode(file_get_contents($cacheFile), true);
            if (is_array($cached)) return $cached;
        }

        $rssUrl = "https://news.google.com/rss/search?q=" . urlencode($cleanQuery) . "&hl=en-US&gl=US&ceid=US:en";

        $ch = curl_init($rssUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_ENCODING, "");
        curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36");
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);

        $xmlString = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || empty($xmlString)) {
            return [];
        }

        $parsed = self::parseRssFeed($xmlString, $maxResults);
        @file_put_contents($cacheFile, json_encode($parsed, JSON_UNESCAPED_UNICODE));
        return $parsed;
    }

    private static function parseRssFeed(string $xmlString, int $maxResults): array {
        $results = [];
        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlString);

        if ($xml === false || !isset($xml->channel->item)) {
            return [];
        }

        foreach ($xml->channel->item as $item) {
            $title = (string)$item->title;
            $link = (string)$item->link;
            $pubDate = (string)$item->pubDate;
            $source = isset($item->source) ? (string)$item->source : "";

            // Extract publisher from title if not separate
            if (empty($source) && strpos($title, " - ") !== false) {
                $parts = explode(" - ", $title);
                $source = array_pop($parts);
                $title = implode(" - ", $parts);
            }

            $results[] = [
                "title" => trim($title),
                "url" => trim($link),
                "publisher" => trim($source) ?: "Accredited Wire",
                "publishedAt" => trim($pubDate),
                "isRecent" => true
            ];

            if (count($results) >= $maxResults) break;
        }

        return $results;
    }

    private static function extractSearchKeywords(string $text): string {
        $clean = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text);
        $clean = trim(preg_replace('/\s+/', ' ', $clean));

        // If short, return directly
        $words = explode(' ', $clean);
        if (count($words) <= 7) {
            return implode(' ', $words);
        }

        // Filter out stop words for a concise wire query
        $stopWords = ['the', 'is', 'at', 'which', 'on', 'a', 'an', 'and', 'or', 'in', 'that', 'this', 'to', 'from', 'with', 'by', 'claim', 'fake', 'real', 'news', 'viral'];
        $filtered = array_filter($words, function($w) use ($stopWords) {
            return mb_strlen($w) >= 3 && !in_array(mb_strtolower($w), $stopWords);
        });

        return implode(' ', array_slice($filtered, 0, 6));
    }

    /**
     * Keyless live news cross-checking using Google News RSS + Jaccard keyword overlap.
     * - Boosts REAL confidence when multiple accredited wires (Reuters, AP, BBC, WHO, PIB) corroborate.
     * - Flags FAKE when fact-checking outlets (Snopes, AltNews, PolitiFact, BoomLive) report debunk terms.
     */
    public static function crossCheckClaimWithRss(string $claim, int $maxResults = 5): array {
        $articles = self::fetchLiveWireNews($claim, $maxResults);
        $claimTokens = self::tokenizeForJaccard($claim);

        $accreditedWires = [
            'reuters', 'associated press', 'ap news', 'ap', 'bbc', 'who',
            'world health organization', 'pib', 'press information bureau',
            'the hindu', 'ndtv', 'indian express', 'afp', 'bloomberg', 'npr'
        ];
        $factCheckers = [
            'snopes', 'altnews', 'alt news', 'politifact', 'boomlive', 'boom',
            'factcheck', 'fact check', 'vishvas news', 'logically facts', 'afp fact check'
        ];
        $debunkTerms = ['debunked', 'debunk', 'fake', 'false', 'hoax', 'misleading', 'fabricated', 'fact check:', 'no evidence'];

        $matchedSources = [];
        $accreditedMatches = 0;
        $factCheckerDebunkMatches = 0;
        $bestJaccard = 0.0;

        foreach ($articles as $art) {
            $title = (string)($art['title'] ?? '');
            $publisher = (string)($art['publisher'] ?? '');
            $titleLower = mb_strtolower($title);
            $pubLower = mb_strtolower($publisher);

            $headlineTokens = self::tokenizeForJaccard($title);
            $jaccard = self::jaccardSimilarity($claimTokens, $headlineTokens);
            $coverage = !empty($claimTokens)
                ? (count(array_intersect($claimTokens, $headlineTokens)) / count($claimTokens))
                : 0.0;
            $matchScore = max($jaccard, $coverage * 0.75);
            if ($matchScore > $bestJaccard) {
                $bestJaccard = $matchScore;
            }

            $isFactChecker = false;
            foreach ($factCheckers as $fc) {
                if (strpos($pubLower, $fc) !== false || strpos($titleLower, $fc) !== false) {
                    $isFactChecker = true;
                    break;
                }
            }

            $hasDebunkTerm = false;
            foreach ($debunkTerms as $dt) {
                if (strpos($titleLower, $dt) !== false) {
                    $hasDebunkTerm = true;
                    break;
                }
            }

            $isAccredited = false;
            foreach ($accreditedWires as $aw) {
                if (strpos($pubLower, $aw) !== false || strpos($titleLower, $aw) !== false) {
                    $isAccredited = true;
                    break;
                }
            }

            if ($isFactChecker && $hasDebunkTerm && $matchScore >= 0.12) {
                $factCheckerDebunkMatches++;
                $matchedSources[] = $art + ['jaccard' => round($matchScore, 3), 'role' => 'FACT_CHECK_DEBUNK'];
            } elseif ($matchScore >= 0.22 || ($isAccredited && $matchScore >= 0.15)) {
                if ($isAccredited) {
                    $accreditedMatches++;
                }
                $matchedSources[] = $art + ['jaccard' => round($matchScore, 3), 'role' => $isAccredited ? 'ACCREDITED_WIRE' : 'RSS_MATCH'];
            }
        }

        // Fallback: include top live articles as contextual sources if none met threshold
        if (empty($matchedSources) && !empty($articles)) {
            foreach (array_slice($articles, 0, 3) as $art) {
                $matchedSources[] = $art + ['jaccard' => 0.0, 'role' => 'CONTEXT_RSS'];
            }
        }

        $overrideVerdict = null;
        $confidenceDelta = 0;
        $corroborationSummary = "Checked live Google News RSS (" . count($articles) . " headlines, max keyword overlap " . round($bestJaccard * 100) . "%).";

        if ($factCheckerDebunkMatches > 0) {
            $overrideVerdict = "FAKE";
            $confidenceDelta = 12;
            $corroborationSummary = "Live RSS cross-check found {$factCheckerDebunkMatches} fact-checking debunk report(s) matching this claim.";
        } elseif ($accreditedMatches >= 2 || ($accreditedMatches >= 1 && $bestJaccard >= 0.30)) {
            $overrideVerdict = "REAL";
            $confidenceDelta = min(15, 6 + ($accreditedMatches * 4));
            $corroborationSummary = "Live RSS cross-check corroborated by {$accreditedMatches} accredited wire source(s) (keyword overlap " . round($bestJaccard * 100) . "%).";
        }

        return [
            "articlesChecked" => count($articles),
            "accreditedMatches" => $accreditedMatches,
            "factCheckerDebunkMatches" => $factCheckerDebunkMatches,
            "bestJaccard" => round($bestJaccard, 3),
            "overrideVerdict" => $overrideVerdict,
            "confidenceDelta" => $confidenceDelta,
            "corroborationSummary" => $corroborationSummary,
            "matchedSources" => $matchedSources
        ];
    }

    private static function tokenizeForJaccard(string $text): array {
        $clean = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower($text));
        $words = preg_split('/\s+/', trim($clean)) ?: [];
        $stopWords = [
            'the', 'is', 'at', 'which', 'on', 'a', 'an', 'and', 'or', 'in', 'that', 'this',
            'to', 'from', 'with', 'by', 'for', 'of', 'as', 'are', 'was', 'were', 'be', 'been',
            'has', 'have', 'had', 'it', 'its', 'new', 'says', 'said', 'over', 'after', 'into'
        ];
        $tokens = [];
        foreach ($words as $w) {
            if (mb_strlen($w) >= 3 && !in_array($w, $stopWords, true)) {
                $tokens[$w] = true;
            }
        }
        return array_keys($tokens);
    }

    private static function jaccardSimilarity(array $a, array $b): float {
        if (empty($a) || empty($b)) {
            return 0.0;
        }
        $inter = count(array_intersect($a, $b));
        if ($inter === 0) {
            return 0.0;
        }
        $union = count(array_unique(array_merge($a, $b)));
        return $union > 0 ? ($inter / $union) : 0.0;
    }

    /**
     * Keyless Wikipedia Knowledge Grounding (zero API key, cached 5 minutes).
     */
    public static function fetchWikipediaContext(string $claim): array {
        $keywords = self::extractSearchKeywords($claim);
        if ($keywords === '') {
            return ["matched" => false, "isMythOrHoax" => false, "overlap" => 0.0, "sources" => [], "summary" => ""];
        }

        $cacheDir = dirname(__DIR__) . "/storage/cache";
        if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);
        $cacheFile = $cacheDir . "/wiki_" . md5(mb_strtolower($keywords)) . ".json";

        $rawJson = null;
        if (file_exists($cacheFile) && (time() - filemtime($cacheFile) < 300)) {
            $rawJson = @file_get_contents($cacheFile);
        } else {
            $url = "https://en.wikipedia.org/w/api.php?action=query&list=search&srsearch=" . urlencode($keywords) . "&utf8=1&format=json&srlimit=3";
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 2,
                CURLOPT_CONNECTTIMEOUT => 1,
                CURLOPT_USERAGENT => "FactScanAI-Keyless/1.0 (local verification)",
                CURLOPT_SSL_VERIFYPEER => false
            ]);
            $rawJson = @curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            @curl_close($ch);
            if ($code === 200 && $rawJson) {
                @file_put_contents($cacheFile, $rawJson);
            } else {
                $rawJson = null;
            }
        }

        if (!$rawJson) {
            return ["matched" => false, "isMythOrHoax" => false, "overlap" => 0.0, "sources" => [], "summary" => ""];
        }

        $data = @json_decode($rawJson, true);
        $items = $data["query"]["search"] ?? [];
        if (empty($items)) {
            return ["matched" => false, "isMythOrHoax" => false, "overlap" => 0.0, "sources" => [], "summary" => ""];
        }

        $claimTokens = self::tokenizeForJaccard($claim);
        $bestOverlap = 0.0;
        $isMythOrHoax = false;
        $sources = [];
        $topTitle = "";

        foreach ($items as $item) {
            $title = (string)($item["title"] ?? "");
            $snippet = strip_tags((string)($item["snippet"] ?? ""));
            $combined = $title . " " . $snippet;
            $overlap = self::jaccardSimilarity($claimTokens, self::tokenizeForJaccard($combined));
            if ($overlap > $bestOverlap) {
                $bestOverlap = $overlap;
                $topTitle = $title;
            }
            if (preg_match('/\b(hoax|pseudoscience|conspiracy theory|misconception|urban legend|debunked|quackery|scientifically unfounded)\b/i', $combined)) {
                $isMythOrHoax = true;
            }
            $sources[] = [
                "title" => "Wikipedia: " . $title,
                "url" => "https://en.wikipedia.org/wiki/" . rawurlencode(str_replace(' ', '_', $title)),
                "publisher" => "Wikipedia",
                "isLive" => true
            ];
        }

        $matched = ($bestOverlap >= 0.15);
        $summary = $isMythOrHoax
            ? "Wikipedia knowledge check flagged related topics as a documented misconception/hoax ({$topTitle})."
            : ($matched
                ? "Wikipedia knowledge check found matching encyclopedic context: \"{$topTitle}\" (" . round($bestOverlap * 100) . "% overlap)."
                : "Wikipedia check found no direct encyclopedic match.");

        return [
            "matched" => $matched,
            "isMythOrHoax" => $isMythOrHoax,
            "overlap" => round($bestOverlap, 3),
            "sources" => array_slice($sources, 0, 2),
            "summary" => $summary
        ];
    }
}
