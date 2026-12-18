<?php
/**
 * FactScan AI - Hybrid Global News, Fact-Check & Knowledge Retrieval Engine
 * Searches local MySQL global_news_index + world_facts + live multi-edition Google News RSS (en-IN & en-US)
 * + keyless Wikipedia Search API with zero paid API keys.
 */

class LiveNewsFetcher {

    private static function getAccreditedWireNames(): array {
        return [
            'reuters', 'associated press', 'ap news', 'ap', 'bbc', 'who',
            'world health organization', 'pib', 'press information bureau',
            'al jazeera', 'dw', 'deutsche welle', 'france 24', 'sky news',
            'the guardian', 'npr', 'the hindu', 'ndtv', 'indian express',
            'afp', 'bloomberg', 'nasa', 'isro', 'nytimes', 'washington post',
            'wsj', 'financial times', 'cnbc', 'ptinews', 'ani'
        ];
    }

    private static function getFactCheckerNames(): array {
        return [
            'snopes', 'altnews', 'alt news', 'politifact', 'boomlive', 'boom',
            'factcheck', 'fact check', 'vishvas news', 'logically facts',
            'afp fact check', 'reuters fact check', 'lead stories', 'full fact'
        ];
    }

    private static function getDebunkTerms(): array {
        return ['debunked', 'debunk', 'fake', 'false', 'hoax', 'misleading', 'fabricated', 'fact check:', 'no evidence', 'pants on fire', 'altered', 'satire', 'scam'];
    }

    /**
     * Searches live US news wire repositories (backwards-compatible wrapper).
     */
    public static function fetchLiveWireNews(string $query, int $maxResults = 5): array {
        return self::fetchGoogleNewsEdition($query, 'US', 'en-US', $maxResults);
    }

    /**
     * Fetches live multi-edition Google News RSS concurrently (en-IN + en-US).
     */
    public static function fetchMultiEditionRss(string $query, int $maxPerEdition = 5): array {
        $cleanQuery = self::extractSearchKeywords($query);
        if ($cleanQuery === '') return [];

        $cacheDir = dirname(__DIR__) . "/storage/cache";
        if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);
        $cacheFile = $cacheDir . "/rss_multi_" . md5(mb_strtolower($cleanQuery) . "_" . $maxPerEdition) . ".json";
        if (file_exists($cacheFile) && (time() - filemtime($cacheFile) < 300)) {
            $cached = @json_decode(file_get_contents($cacheFile), true);
            if (is_array($cached)) return $cached;
        }

        $editions = [
            ['region' => 'US', 'hl' => 'en-US', 'gl' => 'US', 'ceid' => 'US:en'],
            ['region' => 'IN', 'hl' => 'en-IN', 'gl' => 'IN', 'ceid' => 'IN:en']
        ];

        $mh = curl_multi_init();
        $handles = [];
        foreach ($editions as $idx => $ed) {
            $url = "https://news.google.com/rss/search?q=" . urlencode($cleanQuery) . "&hl={$ed['hl']}&gl={$ed['gl']}&ceid={$ed['ceid']}";
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_ENCODING => "",
                CURLOPT_USERAGENT => "FactScanAI/1.0",
                CURLOPT_TIMEOUT => 4,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$idx] = $ch;
        }

        $active = null;
        do {
            $mrc = curl_multi_exec($mh, $active);
            if ($active) curl_multi_select($mh, 0.15);
        } while ($active && $mrc === CURLM_OK);

        $merged = [];
        $seenTitles = [];
        foreach ($handles as $idx => $ch) {
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $xml = ($httpCode === 200) ? curl_multi_getcontent($ch) : '';
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);

            if ($xml) {
                $parsed = self::parseRssFeed($xml, $maxPerEdition);
                foreach ($parsed as $art) {
                    $key = mb_strtolower($art['title']);
                    if (isset($seenTitles[$key])) continue;
                    $seenTitles[$key] = true;
                    $art['region'] = $editions[$idx]['region'];
                    $art['source_tier'] = self::inferSourceTier($art['publisher'], $art['title']);
                    $merged[] = $art;
                }
            }
        }
        curl_multi_close($mh);

        @file_put_contents($cacheFile, json_encode($merged, JSON_UNESCAPED_UNICODE));
        return $merged;
    }

    private static function fetchGoogleNewsEdition(string $query, string $region, string $hl, int $maxResults): array {
        $cleanQuery = self::extractSearchKeywords($query);
        if (empty($cleanQuery)) return [];

        $cacheDir = dirname(__DIR__) . "/storage/cache";
        if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);
        $cacheFile = $cacheDir . "/rss_{$region}_" . md5(mb_strtolower($cleanQuery) . "_" . $maxResults) . ".json";
        if (file_exists($cacheFile) && (time() - filemtime($cacheFile) < 300)) {
            $cached = @json_decode(file_get_contents($cacheFile), true);
            if (is_array($cached)) return $cached;
        }

        $ceid = strtoupper(explode('-', $hl)[1] ?? $region) . ':en';
        $rssUrl = "https://news.google.com/rss/search?q=" . urlencode($cleanQuery) . "&hl={$hl}&gl={$region}&ceid={$ceid}";
        $ch = curl_init($rssUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_ENCODING => "",
            CURLOPT_USERAGENT => "FactScanAI/1.0",
            CURLOPT_TIMEOUT => 4,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4
        ]);
        $xmlString = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || empty($xmlString)) return [];
        $parsed = self::parseRssFeed($xmlString, $maxResults);
        foreach ($parsed as &$p) {
            $p['region'] = $region;
            $p['source_tier'] = self::inferSourceTier($p['publisher'], $p['title']);
        }
        @file_put_contents($cacheFile, json_encode($parsed, JSON_UNESCAPED_UNICODE));
        return $parsed;
    }

    private static function parseRssFeed(string $xmlString, int $maxResults): array {
        $results = [];
        $prev = libxml_use_internal_errors(true);
        $xml = @simplexml_load_string($xmlString);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($xml === false || !isset($xml->channel->item)) {
            return [];
        }

        foreach ($xml->channel->item as $item) {
            $title = html_entity_decode((string)$item->title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $link = (string)$item->link;
            $pubDate = (string)$item->pubDate;
            $desc = isset($item->description) ? trim(strip_tags(html_entity_decode((string)$item->description, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) : '';
            $source = isset($item->source) ? (string)$item->source : "";

            if (empty($source) && strpos($title, " - ") !== false) {
                $parts = explode(" - ", $title);
                $source = array_pop($parts);
                $title = implode(" - ", $parts);
            }

            $results[] = [
                "title" => trim($title),
                "summary" => mb_substr($desc ?: trim($title), 0, 350),
                "url" => trim($link),
                "publisher" => trim($source) ?: "Accredited Wire",
                "publishedAt" => trim($pubDate),
                "isRecent" => true
            ];

            if (count($results) >= $maxResults) break;
        }

        return $results;
    }

    /**
     * Searches local MySQL global_news_index via FULLTEXT (+ LIKE fallback) and syncs on-demand if stale > 15 mins.
     */
    public static function searchGlobalNewsIndex(string $claim, ?PDO $conn, int $limit = 8): array {
        if (!$conn) return [];
        $syncFile = dirname(__DIR__) . "/cron/sync_global_feeds.php";
        if (file_exists($syncFile)) {
            require_once $syncFile;
            if (class_exists('GlobalFeedSync')) {
                GlobalFeedSync::syncIfStale($conn, 900);
            }
        }

        $keywords = self::extractSearchKeywords($claim);
        if ($keywords === '') return [];

        $rows = [];
        try {
            $stmt = $conn->prepare(
                "SELECT id, title, summary, source_name, source_tier, region, url, published_at,
                        MATCH(title, summary) AGAINST (? IN NATURAL LANGUAGE MODE) AS relevance
                 FROM global_news_index
                 WHERE MATCH(title, summary) AGAINST (? IN NATURAL LANGUAGE MODE)
                 ORDER BY relevance DESC, published_at DESC
                 LIMIT ?"
            );
            $stmt->execute([$keywords, $keywords, $limit]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            $rows = [];
        }

        // Keyword LIKE fallback if FULLTEXT returned < 2 matches
        if (count($rows) < 2) {
            $tokens = array_slice(self::tokenizeForJaccard($keywords), 0, 4);
            if (!empty($tokens)) {
                $conds = [];
                $params = [];
                foreach ($tokens as $tok) {
                    $conds[] = "(title LIKE ? OR summary LIKE ?)";
                    $params[] = "%{$tok}%";
                    $params[] = "%{$tok}%";
                }
                try {
                    $sql = "SELECT id, title, summary, source_name, source_tier, region, url, published_at, 0.5 AS relevance
                            FROM global_news_index
                            WHERE " . implode(" OR ", $conds) . "
                            ORDER BY published_at DESC
                            LIMIT " . (int)$limit;
                    $stmt2 = $conn->prepare($sql);
                    $stmt2->execute($params);
                    $extra = $stmt2->fetchAll(PDO::FETCH_ASSOC) ?: [];
                    $seen = [];
                    foreach ($rows as $r) $seen[$r['id']] = true;
                    foreach ($extra as $er) {
                        if (!isset($seen[$er['id']])) $rows[] = $er;
                    }
                } catch (Throwable $e) {}
            }
        }

        $results = [];
        foreach (array_slice($rows, 0, $limit) as $r) {
            $results[] = [
                "title" => $r['title'],
                "summary" => $r['summary'],
                "url" => $r['url'],
                "publisher" => $r['source_name'],
                "source_tier" => $r['source_tier'],
                "region" => $r['region'],
                "publishedAt" => (string)$r['published_at'],
                "origin" => "GLOBAL_INDEX",
                "isRecent" => true
            ];
        }
        return $results;
    }

    /**
     * Searches local MySQL world_facts table for geography, science, and public figure knowledge.
     */
    public static function searchWorldFacts(string $claim, ?PDO $conn, int $limit = 3): array {
        if (!$conn) return [];
        $keywords = self::extractSearchKeywords($claim);
        if ($keywords === '') return [];

        $rows = [];
        try {
            $stmt = $conn->prepare(
                "SELECT subject, predicate, fact_text, category, source_url,
                        MATCH(subject, fact_text) AGAINST (? IN NATURAL LANGUAGE MODE) AS relevance
                 FROM world_facts
                 WHERE is_verified = 1
                   AND MATCH(subject, fact_text) AGAINST (? IN NATURAL LANGUAGE MODE)
                 ORDER BY relevance DESC
                 LIMIT ?"
            );
            $stmt->execute([$keywords, $keywords, $limit]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            $rows = [];
        }

        if (empty($rows)) {
            $tokens = array_slice(self::tokenizeForJaccard($claim), 0, 3);
            if (!empty($tokens)) {
                $conds = [];
                $params = [];
                foreach ($tokens as $tok) {
                    $conds[] = "(subject LIKE ? OR fact_text LIKE ?)";
                    $params[] = "%{$tok}%";
                    $params[] = "%{$tok}%";
                }
                try {
                    $sql = "SELECT subject, predicate, fact_text, category, source_url, 0.5 AS relevance
                            FROM world_facts
                            WHERE is_verified = 1 AND (" . implode(" OR ", $conds) . ")
                            LIMIT " . (int)$limit;
                    $stmt2 = $conn->prepare($sql);
                    $stmt2->execute($params);
                    $rows = $stmt2->fetchAll(PDO::FETCH_ASSOC) ?: [];
                } catch (Throwable $e) {}
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                "title" => "World Fact ({$r['category']}): {$r['subject']}",
                "summary" => $r['fact_text'],
                "url" => $r['source_url'],
                "publisher" => "FactScan World Knowledge Registry",
                "source_tier" => "WORLD_FACT",
                "region" => "GLOBAL",
                "publishedAt" => "Verified Reference",
                "origin" => "WORLD_FACTS_DB",
                "isRecent" => false
            ];
        }
        return $out;
    }

    /**
     * Prefetches RSS (US+IN), Wikipedia, and DuckDuckGo evidence in ONE concurrent curl_multi batch
     * so hybrid retrieval takes <= ~3s total instead of sequential 8-20s network waits.
     */
    private static function prefetchExternalEvidence(string $claim, int $maxPerEdition = 5): void {
        if (!function_exists('curl_multi_init')) return;
        $keywords = self::extractSearchKeywords($claim);
        if ($keywords === '') return;

        $cacheDir = dirname(__DIR__) . "/storage/cache";
        if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);

        $kwHash = md5(mb_strtolower($keywords));
        $rssCacheFile = $cacheDir . "/rss_multi_" . md5(mb_strtolower($keywords) . "_" . $maxPerEdition) . ".json";
        $wikiCacheFile = $cacheDir . "/wiki_" . $kwHash . ".json";
        $ddgCacheFile = $cacheDir . "/ddg_" . $kwHash . ".json";

        $now = time();
        $needRss = !(file_exists($rssCacheFile) && ($now - filemtime($rssCacheFile) < 300));
        $needWiki = !(file_exists($wikiCacheFile) && ($now - filemtime($wikiCacheFile) < 300));
        $needDdg = !(file_exists($ddgCacheFile) && ($now - filemtime($ddgCacheFile) < 300));

        if (!$needRss && !$needWiki && !$needDdg) {
            return;
        }

        $kwTokens = self::tokenizeForJaccard($keywords);
        $entityKw = $kwTokens[0] ?? '';
        $hasSeparateEntity = ($entityKw !== '' && count($kwTokens) >= 2 && mb_strtolower($entityKw) !== mb_strtolower($keywords));

        $urls = [];
        if ($needRss) {
            $urls['rss_us'] = "https://news.google.com/rss/search?q=" . urlencode($keywords) . "&hl=en-US&gl=US&ceid=US:en";
            $urls['rss_in'] = "https://news.google.com/rss/search?q=" . urlencode($keywords) . "&hl=en-IN&gl=IN&ceid=IN:en";
        }
        if ($needWiki) {
            $urls['wiki_main'] = "https://en.wikipedia.org/w/api.php?action=query&list=search&srsearch=" . urlencode($keywords) . "&utf8=1&format=json&srlimit=3";
            if ($hasSeparateEntity) {
                $urls['wiki_ent'] = "https://en.wikipedia.org/w/api.php?action=query&list=search&srsearch=" . urlencode($entityKw) . "&utf8=1&format=json&srlimit=2";
            }
        }
        if ($needDdg) {
            $urls['ddg_main'] = "https://api.duckduckgo.com/?q=" . urlencode($keywords) . "&format=json&no_html=1&skip_disambig=1";
            if ($hasSeparateEntity) {
                $urls['ddg_ent'] = "https://api.duckduckgo.com/?q=" . urlencode($entityKw) . "&format=json&no_html=1&skip_disambig=1";
            }
        }

        $mh = curl_multi_init();
        $handles = [];
        foreach ($urls as $key => $url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_ENCODING => "",
                CURLOPT_USERAGENT => "FactScanAI/1.0 (https://localhost)",
                CURLOPT_TIMEOUT => 3,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$key] = $ch;
        }

        $active = null;
        do {
            $mrc = curl_multi_exec($mh, $active);
            if ($active) curl_multi_select($mh, 0.1);
        } while ($active && $mrc === CURLM_OK);

        $responses = [];
        foreach ($handles as $key => $ch) {
            $responses[$key] = [
                'code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
                'body' => (string)curl_multi_getcontent($ch),
            ];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);

        if ($needRss) {
            $merged = [];
            $seenTitles = [];
            foreach (['rss_us' => 'US', 'rss_in' => 'IN'] as $rKey => $region) {
                $r = $responses[$rKey] ?? ['code' => 0, 'body' => ''];
                if ($r['code'] === 200 && $r['body'] !== '') {
                    foreach (self::parseRssFeed($r['body'], $maxPerEdition) as $art) {
                        $tKey = mb_strtolower($art['title']);
                        if (isset($seenTitles[$tKey])) continue;
                        $seenTitles[$tKey] = true;
                        $art['region'] = $region;
                        $art['source_tier'] = self::inferSourceTier($art['publisher'], $art['title']);
                        $merged[] = $art;
                    }
                }
            }
            @file_put_contents($rssCacheFile, json_encode($merged, JSON_UNESCAPED_UNICODE));
        }

        if ($needWiki) {
            $wMain = $responses['wiki_main'] ?? ['code' => 0, 'body' => ''];
            $wEnt = $responses['wiki_ent'] ?? ['code' => 0, 'body' => ''];
            $decodedFirst = ($wMain['code'] === 200 && $wMain['body'] !== '') ? @json_decode($wMain['body'], true) : null;
            $rawWikiJson = ($wMain['code'] === 200 && $wMain['body'] !== '') ? $wMain['body'] : null;
            $wikiCode = $wMain['code'];

            if ($wEnt['code'] === 200 && $wEnt['body'] !== '') {
                $entData = @json_decode($wEnt['body'], true);
                if (!empty($entData["query"]["search"])) {
                    $origItems = $decodedFirst["query"]["search"] ?? [];
                    $mergedItems = array_merge($entData["query"]["search"], $origItems);
                    if (!is_array($decodedFirst)) $decodedFirst = ["query" => []];
                    $decodedFirst["query"]["search"] = array_slice($mergedItems, 0, 3);
                    $rawWikiJson = json_encode($decodedFirst);
                    $wikiCode = 200;
                }
            }
            if ($wikiCode === 200 && $rawWikiJson) {
                @file_put_contents($wikiCacheFile, $rawWikiJson);
            }
        }

        if ($needDdg) {
            $ddgSources = [];
            $ddgAbstract = "";
            foreach (['ddg_main' => $keywords, 'ddg_ent' => $entityKw] as $dKey => $dQuery) {
                $dResp = $responses[$dKey] ?? ['code' => 0, 'body' => ''];
                if ($dResp['code'] >= 200 && $dResp['code'] < 400 && $dResp['body'] !== '') {
                    if (self::extractDuckDuckGoFromJson($dResp['body'], $dQuery, $ddgSources, $ddgAbstract)) {
                        break;
                    }
                }
            }
            @file_put_contents($ddgCacheFile, json_encode(["sources" => $ddgSources, "abstract" => $ddgAbstract], JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * Hybrid Real-Time + Indexed Retrieval:
     * Merges global_news_index + live en-IN/en-US Google News RSS + world_facts + Wikipedia context
     * into the top N ranked evidence items with consensus signals.
     */
    public static function retrieveHybridEvidence(string $claim, ?PDO $conn = null, int $maxTotal = 8): array {
        self::prefetchExternalEvidence($claim, 5);
        $indexedArticles = self::searchGlobalNewsIndex($claim, $conn, 8);
        $liveRssArticles = self::fetchMultiEditionRss($claim, 5);
        $worldFacts = self::searchWorldFacts($claim, $conn, 3);
        $wikiContext = self::fetchWikipediaContext($claim);
        $ddgContext = self::fetchDuckDuckGoInstantAnswer($claim);

        $candidates = array_merge($indexedArticles, $liveRssArticles, $worldFacts);
        if (!empty($ddgContext['sources'])) {
            foreach ($ddgContext['sources'] as $ds) {
                $candidates[] = $ds + [
                    "summary" => $ds['snippet'] ?? "",
                    "source_tier" => "WORLD_FACT",
                    "region" => "GLOBAL",
                    "publishedAt" => "Reference Knowledge",
                    "origin" => "KNOWLEDGE_INDEX"
                ];
            }
        }
        if (!empty($wikiContext['sources'])) {
            foreach ($wikiContext['sources'] as $ws) {
                $candidates[] = $ws + [
                    "summary" => !empty($ws['snippet']) ? $ws['snippet'] : $wikiContext['summary'],
                    "source_tier" => "WORLD_FACT",
                    "region" => "GLOBAL",
                    "publishedAt" => "Wikipedia Encyclopedia",
                    "origin" => "WIKIPEDIA"
                ];
            }
        }

        $claimTokens = self::tokenizeForJaccard($claim);
        $factCheckers = self::getFactCheckerNames();
        $accreditedWires = self::getAccreditedWireNames();
        $debunkTerms = self::getDebunkTerms();

        $scored = [];
        $seen = [];
        $confirmingPublishers = [];
        $factCheckerDebunkMatches = 0;
        $worldFactBestOverlap = 0.0;
        $bestMatchScore = 0.0;

        foreach ($candidates as $item) {
            $title = (string)($item['title'] ?? '');
            $summary = (string)($item['summary'] ?? $title);
            $publisher = (string)($item['publisher'] ?? 'Accredited Source');
            $tier = strtoupper((string)($item['source_tier'] ?? self::inferSourceTier($publisher, $title)));
            $normKey = md5(mb_strtolower(trim($title)));
            if ($title === '' || isset($seen[$normKey])) continue;
            $seen[$normKey] = true;

            $combinedText = $title . " " . $summary;
            $itemTokens = self::tokenizeForJaccard($combinedText);
            $intersectCount = count(array_intersect($claimTokens, $itemTokens));
            $jaccard = self::jaccardSimilarity($claimTokens, $itemTokens);
            $coverage = !empty($claimTokens) ? ($intersectCount / count($claimTokens)) : 0.0;
            $matchScore = max($jaccard, $coverage * 0.78);
            $hasStrongTokenOverlap = ($intersectCount >= 2 || count($claimTokens) <= 1 || $coverage >= 0.45);

            $titleLower = mb_strtolower($title);
            $pubLower = mb_strtolower($publisher);
            $combinedLower = mb_strtolower($combinedText);

            $isFactChecker = ($tier === 'FACTCHECK');
            if (!$isFactChecker) {
                foreach ($factCheckers as $fc) {
                    if (strpos($pubLower, $fc) !== false || strpos($titleLower, $fc) !== false) {
                        $isFactChecker = true;
                        $tier = 'FACTCHECK';
                        break;
                    }
                }
            }

            $hasDebunkTerm = false;
            foreach ($debunkTerms as $dt) {
                if (strpos($combinedLower, $dt) !== false) {
                    $hasDebunkTerm = true;
                    break;
                }
            }

            $isWireOrMainstream = ($tier === 'WIRE' || $tier === 'MAINSTREAM');
            if (!$isWireOrMainstream && $tier !== 'WORLD_FACT' && $tier !== 'FACTCHECK') {
                foreach ($accreditedWires as $aw) {
                    if (strpos($pubLower, $aw) !== false || strpos($titleLower, $aw) !== false) {
                        $isWireOrMainstream = true;
                        $tier = 'WIRE';
                        break;
                    }
                }
            }

            $role = 'CONTEXT';
            if ($isFactChecker && $hasDebunkTerm && $hasStrongTokenOverlap && $matchScore >= 0.16) {
                $role = 'FACT_CHECK_DEBUNK';
                $factCheckerDebunkMatches++;
            } elseif ($tier === 'WORLD_FACT' && $hasStrongTokenOverlap && $matchScore >= 0.22) {
                $role = 'WORLD_FACT_MATCH';
                if ($matchScore > $worldFactBestOverlap) $worldFactBestOverlap = $matchScore;
            } elseif ($isWireOrMainstream && $hasStrongTokenOverlap && ($matchScore >= 0.22 || ($tier === 'WIRE' && $matchScore >= 0.16)) && !$hasDebunkTerm) {
                $role = ($tier === 'WIRE') ? 'ACCREDITED_WIRE' : 'MAINSTREAM_NEWS';
                $pubNorm = preg_replace('/[^a-z0-9]/', '', $pubLower);
                if ($pubNorm !== '') {
                    $confirmingPublishers[$pubNorm] = $publisher;
                }
            }

            if ($hasStrongTokenOverlap && $matchScore > $bestMatchScore) {
                $bestMatchScore = $matchScore;
            }

            $tierPriority = ($role === 'FACT_CHECK_DEBUNK') ? 0.35 : (($tier === 'WIRE' || $tier === 'WORLD_FACT') ? 0.15 : 0.05);
            $rankScore = $matchScore + $tierPriority;

            // Skip unrelated single-word or negligible-overlap articles
            if ($role === 'CONTEXT' && ($matchScore < 0.18 || (count($claimTokens) >= 3 && $intersectCount < 2))) {
                continue;
            }

            $item['source_tier'] = $tier;
            $item['matchScore'] = round($matchScore, 3);
            $item['rankScore'] = round($rankScore, 4);
            $item['role'] = $role;
            $scored[] = $item;
        }

        usort($scored, fn($a, $b) => ($b['rankScore'] <=> $a['rankScore']));
        $topEvidence = array_slice($scored, 0, $maxTotal);
        $distinctConfirmingCount = count($confirmingPublishers);

        $suggestedVerdict = 'UNVERIFIED';
        $corroborationSummary = "Hybrid retrieval inspected " . count($scored) . " global index, RSS, and world knowledge entries.";

        if ($factCheckerDebunkMatches > 0 || !empty($wikiContext['isMythOrHoax'])) {
            $suggestedVerdict = 'FAKE';
            $corroborationSummary = "Debunk alert: Fact-checking archives / knowledge checks refuted this claim ({$factCheckerDebunkMatches} debunk report(s)).";
        } elseif ($distinctConfirmingCount >= 2) {
            $suggestedVerdict = 'REAL';
            $pubList = implode(", ", array_slice(array_values($confirmingPublishers), 0, 4));
            $corroborationSummary = "Confirmed by {$distinctConfirmingCount} independent global/mainstream news outlets ({$pubList}; overlap " . round($bestMatchScore * 100) . "%).";
        } elseif ($worldFactBestOverlap >= 0.30 || (!empty($wikiContext['matched']) && empty($wikiContext['isMythOrHoax']) && $wikiContext['overlap'] >= 0.25)) {
            $suggestedVerdict = 'REAL';
            $corroborationSummary = "General knowledge verification matched authoritative world facts / Wikipedia (" . round(max($worldFactBestOverlap, $wikiContext['overlap']) * 100) . "% overlap).";
        } else {
            $corroborationSummary = "Zero confirming consensus: retrieved " . count($topEvidence) . " articles/facts (confirming outlets: {$distinctConfirmingCount}, max overlap: " . round($bestMatchScore * 100) . "%).";
        }

        return [
            "topArticles" => $topEvidence,
            "indexedCount" => count($indexedArticles),
            "liveRssCount" => count($liveRssArticles),
            "worldFactsCount" => count($worldFacts),
            "confirmingOutletsCount" => $distinctConfirmingCount,
            "confirmingOutlets" => array_values($confirmingPublishers),
            "factCheckerDebunkMatches" => $factCheckerDebunkMatches,
            "worldFactBestOverlap" => round($worldFactBestOverlap, 3),
            "wikiContext" => $wikiContext,
            "ddgContext" => $ddgContext,
            "bestMatchScore" => round($bestMatchScore, 3),
            "suggestedVerdict" => $suggestedVerdict,
            "corroborationSummary" => $corroborationSummary
        ];
    }

    /**
     * Backwards-compatible keyless live Google News RSS cross-check.
     */
    public static function crossCheckClaimWithRss(string $claim, int $maxResults = 5): array {
        $articles = self::fetchMultiEditionRss($claim, $maxResults);
        $claimTokens = self::tokenizeForJaccard($claim);

        $accreditedWires = self::getAccreditedWireNames();
        $factCheckers = self::getFactCheckerNames();
        $debunkTerms = self::getDebunkTerms();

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
                if ($isAccredited) $accreditedMatches++;
                $matchedSources[] = $art + ['jaccard' => round($matchScore, 3), 'role' => $isAccredited ? 'ACCREDITED_WIRE' : 'RSS_MATCH'];
            }
        }

        if (empty($matchedSources) && !empty($articles)) {
            foreach (array_slice($articles, 0, 3) as $art) {
                $matchedSources[] = $art + ['jaccard' => 0.0, 'role' => 'CONTEXT_RSS'];
            }
        }

        $overrideVerdict = null;
        $confidenceDelta = 0;
        $corroborationSummary = "Checked live Google News RSS (" . count($articles) . " headlines across IN/US, max overlap " . round($bestJaccard * 100) . "%).";

        if ($factCheckerDebunkMatches > 0) {
            $overrideVerdict = "FAKE";
            $confidenceDelta = 12;
            $corroborationSummary = "Live RSS cross-check found {$factCheckerDebunkMatches} fact-checking debunk report(s) matching this claim.";
        } elseif ($accreditedMatches >= 2 || ($accreditedMatches >= 1 && $bestJaccard >= 0.30)) {
            $overrideVerdict = "REAL";
            $confidenceDelta = min(15, 6 + ($accreditedMatches * 4));
            $corroborationSummary = "Live RSS cross-check corroborated by {$accreditedMatches} accredited wire source(s) (overlap " . round($bestJaccard * 100) . "%).";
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

    public static function extractSearchKeywords(string $text): string {
        $clean = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text);
        $clean = trim(preg_replace('/\s+/', ' ', $clean));
        $words = preg_split('/\s+/', $clean) ?: [];
        if (empty($words)) return '';

        $stopWords = [
            'the', 'is', 'are', 'was', 'were', 'do', 'does', 'did', 'can', 'could', 'will', 'would', 'should',
            'has', 'have', 'had', 'am', 'be', 'been', 'being', 'at', 'which', 'on', 'a', 'an', 'and', 'or', 'in',
            'of', 'for', 'as', 'that', 'this', 'to', 'from', 'with', 'by', 'what', 'who', 'whom', 'when', 'where',
            'why', 'how', 'recently', 'today', 'currently', 'true', 'false', 'claim', 'fake', 'real', 'news',
            'viral', 'check', 'verify', 'about'
        ];
        $filtered = array_values(array_filter($words, function($w) use ($stopWords) {
            $lw = mb_strtolower($w);
            return (mb_strlen($w) >= 2 || is_numeric($w)) && !in_array($lw, $stopWords, true);
        }));

        if (empty($filtered)) {
            return implode(' ', array_slice($words, 0, 7));
        }

        return implode(' ', array_slice($filtered, 0, 7));
    }

    private static function inferSourceTier(string $publisher, string $title = ''): string {
        $p = mb_strtolower($publisher . ' ' . $title);
        foreach (self::getFactCheckerNames() as $fc) {
            if (strpos($p, $fc) !== false) return 'FACTCHECK';
        }
        foreach (self::getAccreditedWireNames() as $aw) {
            if (strpos($p, $aw) !== false) return 'WIRE';
        }
        return 'MAINSTREAM';
    }

    private static function tokenizeForJaccard(string $text): array {
        $clean = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower($text));
        $words = preg_split('/\s+/', trim($clean)) ?: [];
        $stopWords = [
            'the', 'is', 'at', 'which', 'on', 'a', 'an', 'and', 'or', 'in', 'that', 'this',
            'to', 'from', 'with', 'by', 'for', 'of', 'as', 'are', 'was', 'were', 'be', 'been',
            'has', 'have', 'had', 'did', 'does', 'can', 'could', 'will', 'would', 'should',
            'it', 'its', 'new', 'says', 'said', 'over', 'after', 'into', 'about', 'recently'
        ];
        $tokens = [];
        foreach ($words as $w) {
            if ((mb_strlen($w) >= 3 || is_numeric($w) || preg_match('/^\d+[a-z]+$/', $w)) && !in_array($w, $stopWords, true)) {
                $tokens[$w] = true;
            }
        }
        return array_keys($tokens);
    }

    private static function jaccardSimilarity(array $a, array $b): float {
        if (empty($a) || empty($b)) return 0.0;
        $inter = count(array_intersect($a, $b));
        if ($inter === 0) return 0.0;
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
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_USERAGENT => "FactScanAI/1.0 (https://localhost)",
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false
            ]);
            $rawJson = @curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            @curl_close($ch);

            // Also look up core entity if multi-word claim query didn't start with full context (e.g. "dhoni tennis player" -> "dhoni")
            $kwTokens = self::tokenizeForJaccard($keywords);
            $decodedFirst = $rawJson ? @json_decode($rawJson, true) : null;
            if ((empty($decodedFirst["query"]["search"]) || count($kwTokens) >= 2) && !empty($kwTokens[0])) {
                $entityUrl = "https://en.wikipedia.org/w/api.php?action=query&list=search&srsearch=" . urlencode($kwTokens[0]) . "&utf8=1&format=json&srlimit=2";
                $chE = curl_init($entityUrl);
                curl_setopt_array($chE, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 4,
                    CURLOPT_CONNECTTIMEOUT => 2,
                    CURLOPT_USERAGENT => "FactScanAI/1.0 (https://localhost)",
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => false
                ]);
                $entJson = @curl_exec($chE);
                $entCode = curl_getinfo($chE, CURLINFO_HTTP_CODE);
                @curl_close($chE);
                if ($entCode === 200 && $entJson) {
                    $entData = @json_decode($entJson, true);
                    if (!empty($entData["query"]["search"])) {
                        $origItems = $decodedFirst["query"]["search"] ?? [];
                        $mergedItems = array_merge($entData["query"]["search"], $origItems);
                        $decodedFirst["query"]["search"] = array_slice($mergedItems, 0, 3);
                        $rawJson = json_encode($decodedFirst);
                        $code = 200;
                    }
                }
            }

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
            $snippet = preg_replace('/\s+/', ' ', html_entity_decode(trim(strip_tags((string)($item["snippet"] ?? ""))), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $combined = $title . " " . $snippet;
            $itemTokens = self::tokenizeForJaccard($combined);
            $jaccard = self::jaccardSimilarity($claimTokens, $itemTokens);
            $coverage = !empty($claimTokens) ? (count(array_intersect($claimTokens, $itemTokens)) / count($claimTokens)) : 0.0;
            $overlap = max($jaccard, $coverage * 0.78);
            if ($overlap > $bestOverlap) {
                $bestOverlap = $overlap;
                $topTitle = $title;
            }
            if (preg_match('/\b(hoax|pseudoscience|conspiracy theory|misconception|urban legend|debunked|quackery|scientifically unfounded)\b/i', $combined)) {
                $isMythOrHoax = true;
            }
            $sources[] = [
                "title" => "Wikipedia: " . $title,
                "snippet" => $snippet,
                "url" => "https://en.wikipedia.org/wiki/" . rawurlencode(str_replace(' ', '_', $title)),
                "publisher" => "Wikipedia",
                "isLive" => true
            ];
        }

        $leadExtract = ($topTitle !== '') ? self::fetchWikipediaLeadExtract($topTitle) : '';
        if ($leadExtract !== '' && !empty($sources)) {
            $sources[0]['snippet'] = $leadExtract;
            if (preg_match('/\b(hoax|pseudoscience|conspiracy theory|misconception|urban legend|debunked|quackery|scientifically unfounded)\b/i', $leadExtract)) {
                $isMythOrHoax = true;
            }
        }

        $matched = ($bestOverlap >= 0.18);
        $summary = $isMythOrHoax
            ? "Wikipedia knowledge check flagged related topics as a documented misconception/hoax ({$topTitle})."
            : ($matched
                ? "Wikipedia knowledge check found matching encyclopedic context: \"{$topTitle}\" (" . round($bestOverlap * 100) . "% overlap)."
                : "Wikipedia check found no direct encyclopedic match.");

        return [
            "matched" => $matched,
            "isMythOrHoax" => $isMythOrHoax,
            "overlap" => round($bestOverlap, 3),
            "sources" => array_slice($sources, 0, 3),
            "summary" => $summary,
            "extract" => $leadExtract
        ];
    }

    private static function fetchWikipediaLeadExtract(string $pageTitle): string {
        $cacheDir = dirname(__DIR__) . "/storage/cache";
        if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);
        $extCache = $cacheDir . "/wiki_ext_" . md5(mb_strtolower($pageTitle)) . ".txt";
        if (file_exists($extCache) && (time() - filemtime($extCache) < 600)) {
            return trim((string)@file_get_contents($extCache));
        }

        $url = "https://en.wikipedia.org/w/api.php?action=query&prop=extracts&exintro=1&explaintext=1&exsentences=3&redirects=1&titles=" . urlencode($pageTitle) . "&format=json";
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_USERAGENT => "FactScanAI/1.0 (https://localhost)",
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        ]);
        $raw = @curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        @curl_close($ch);

        $extract = '';
        if ($code === 200 && $raw) {
            $data = @json_decode($raw, true);
            $pages = $data['query']['pages'] ?? [];
            foreach ($pages as $p) {
                if (!empty($p['extract'])) {
                    $extract = trim(preg_replace('/\s+/', ' ', (string)$p['extract']));
                    break;
                }
            }
        }
        @file_put_contents($extCache, $extract);
        return $extract;
    }

    /**
     * Keyless DuckDuckGo Instant Answer API (Windows XAMPP SSL-safe + 5-min file cache).
     */
    private static function extractDuckDuckGoFromJson(string $raw, string $q, array &$sources, string &$abstractSummary): bool {
        $d = @json_decode($raw, true);
        if (!is_array($d)) return false;

        $abs = trim((string)($d["AbstractText"] ?? $d["Answer"] ?? ""));
        $heading = trim((string)($d["Heading"] ?? $q));
        $absUrl = trim((string)($d["AbstractURL"] ?? "https://duckduckgo.com/?q=" . urlencode($q)));
        if ($abs !== "") {
            $abstractSummary = $abs;
            $sources[] = [
                "title" => "Knowledge Reference: " . $heading,
                "snippet" => mb_substr($abs, 0, 260),
                "url" => $absUrl,
                "publisher" => "FactScan Knowledge Index",
                "isLive" => true
            ];
            return true;
        }
        if (!empty($d["RelatedTopics"][0]["Text"])) {
            $rt = trim((string)$d["RelatedTopics"][0]["Text"]);
            $rtUrl = trim((string)($d["RelatedTopics"][0]["FirstURL"] ?? $absUrl));
            $sources[] = [
                "title" => "Knowledge Reference: " . $heading,
                "snippet" => mb_substr($rt, 0, 240),
                "url" => $rtUrl,
                "publisher" => "FactScan Knowledge Index",
                "isLive" => true
            ];
            $abstractSummary = $rt;
            return true;
        }
        return false;
    }

    public static function fetchDuckDuckGoInstantAnswer(string $claim): array {
        $keywords = self::extractSearchKeywords($claim);
        if ($keywords === '') {
            return ["sources" => [], "abstract" => ""];
        }

        $cacheDir = dirname(__DIR__) . "/storage/cache";
        if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);
        $ddgCacheFile = $cacheDir . "/ddg_" . md5(mb_strtolower($keywords)) . ".json";
        if (file_exists($ddgCacheFile) && (time() - filemtime($ddgCacheFile) < 300)) {
            $cachedDdg = @json_decode((string)@file_get_contents($ddgCacheFile), true);
            if (is_array($cachedDdg) && isset($cachedDdg["sources"], $cachedDdg["abstract"])) {
                return $cachedDdg;
            }
        }

        $tokens = self::tokenizeForJaccard($keywords);
        $queries = array_values(array_unique(array_filter([$keywords, $tokens[0] ?? ''])));
        $sources = [];
        $abstractSummary = "";

        foreach ($queries as $q) {
            $url = "https://api.duckduckgo.com/?q=" . urlencode($q) . "&format=json&no_html=1&skip_disambig=1";
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 3,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                CURLOPT_USERAGENT => "FactScanAI/1.0 (https://localhost)",
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false
            ]);
            $raw = @curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            @curl_close($ch);
            if ($code >= 200 && $code < 400 && $raw) {
                if (self::extractDuckDuckGoFromJson($raw, $q, $sources, $abstractSummary)) {
                    break;
                }
            }
        }

        $result = ["sources" => $sources, "abstract" => $abstractSummary];
        @file_put_contents($ddgCacheFile, json_encode($result, JSON_UNESCAPED_UNICODE));
        return $result;
    }
}
