<?php
/**
 * FactScan AI - Global Multi-Source RSS & Fact-Check Harvester
 * Fetches & deduplicates keyless XML/RDF/Atom feeds into MySQL global_news_index.
 * Run via CLI (`php cron/sync_global_feeds.php`), HTTP, or on-demand if stale > 15 mins.
 */

class GlobalFeedSync {
    private const STALE_SECONDS = 900; // 15 minutes

    public static function getFeedRegistry(): array {
        return [
            // Global Accredited Wires
            ["source" => "BBC World",         "tier" => "WIRE",       "region" => "GLOBAL", "url" => "https://feeds.bbci.co.uk/news/world/rss.xml"],
            ["source" => "Reuters World",     "tier" => "WIRE",       "region" => "GLOBAL", "url" => "https://news.google.com/rss/search?q=site:reuters.com+world&hl=en-US&gl=US&ceid=US:en"],
            ["source" => "AP News",           "tier" => "WIRE",       "region" => "GLOBAL", "url" => "https://news.google.com/rss/search?q=%22Associated+Press%22&hl=en-US&gl=US&ceid=US:en"],
            ["source" => "Al Jazeera",        "tier" => "WIRE",       "region" => "GLOBAL", "url" => "https://www.aljazeera.com/xml/rss/all.xml"],
            ["source" => "DW News",           "tier" => "WIRE",       "region" => "GLOBAL", "url" => "https://rss.dw.com/rdf/rss-en-top"],
            ["source" => "France 24",         "tier" => "WIRE",       "region" => "GLOBAL", "url" => "https://www.france24.com/en/rss"],
            ["source" => "Sky News World",    "tier" => "WIRE",       "region" => "GLOBAL", "url" => "https://feeds.skynews.com/feeds/rss/world.xml"],
            ["source" => "NPR",               "tier" => "WIRE",       "region" => "US",     "url" => "https://feeds.npr.org/1004/rss.xml"],
            ["source" => "The Guardian World","tier" => "WIRE",       "region" => "GLOBAL", "url" => "https://www.theguardian.com/world/rss"],

            // Regional & Topic Feeds
            ["source" => "Google News IN",    "tier" => "MAINSTREAM", "region" => "IN",     "url" => "https://news.google.com/rss?hl=en-IN&gl=IN&ceid=IN:en"],
            ["source" => "Google News US",    "tier" => "MAINSTREAM", "region" => "US",     "url" => "https://news.google.com/rss?hl=en-US&gl=US&ceid=US:en"],
            ["source" => "BBC Science",       "tier" => "WIRE",       "region" => "SCIENCE","url" => "https://feeds.bbci.co.uk/news/science_and_environment/rss.xml"],
            ["source" => "BBC Health",        "tier" => "WIRE",       "region" => "HEALTH", "url" => "https://feeds.bbci.co.uk/news/health/rss.xml"],
            ["source" => "BBC Sport",         "tier" => "WIRE",       "region" => "SPORTS", "url" => "https://feeds.bbci.co.uk/sport/rss.xml"],
            ["source" => "PIB India",         "tier" => "WIRE",       "region" => "IN",     "url" => "https://pib.gov.in/RssMain.aspx?ModId=6&Lang=1&Regid=3"],

            // Fact-Checking Feeds
            ["source" => "Snopes",            "tier" => "FACTCHECK",  "region" => "GLOBAL", "url" => "https://www.snopes.com/feed/"],
            ["source" => "PolitiFact",        "tier" => "FACTCHECK",  "region" => "US",     "url" => "https://www.politifact.com/rss/factchecks/"],
            ["source" => "AltNews",           "tier" => "FACTCHECK",  "region" => "IN",     "url" => "https://www.altnews.in/feed/"],
            ["source" => "BoomLive",          "tier" => "FACTCHECK",  "region" => "IN",     "url" => "https://www.boomlive.in/feed"]
        ];
    }

    public static function ensureTables(?PDO $conn): void {
        if (!$conn) return;
        try {
            $conn->exec("CREATE TABLE IF NOT EXISTS global_news_index (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(500) NOT NULL,
                summary TEXT NOT NULL,
                source_name VARCHAR(150) NOT NULL,
                source_tier ENUM('WIRE', 'FACTCHECK', 'MAINSTREAM') NOT NULL DEFAULT 'MAINSTREAM',
                region VARCHAR(40) NOT NULL DEFAULT 'GLOBAL',
                url VARCHAR(1000) NOT NULL,
                published_at DATETIME NULL,
                claim_hash CHAR(32) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_claim_hash (claim_hash),
                INDEX idx_source_tier (source_tier),
                INDEX idx_region (region),
                INDEX idx_published_at (published_at),
                FULLTEXT KEY ft_title_summary (title, summary)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            error_log("GlobalFeedSync ensureTables warning: " . $e->getMessage());
        }
    }

    public static function syncIfStale(?PDO $conn, int $maxAgeSeconds = self::STALE_SECONDS): ?array {
        if (!$conn) return null;
        $metaFile = dirname(__DIR__) . "/storage/cache/global_sync_meta.json";
        if (file_exists($metaFile)) {
            $meta = @json_decode(file_get_contents($metaFile), true);
            $lastRun = (int)($meta["last_sync_ts"] ?? 0);
            if ($lastRun > 0 && (time() - $lastRun) < $maxAgeSeconds) {
                return null; // Fresh enough
            }
        }
        return self::syncAll($conn, false);
    }

    public static function syncAll(?PDO $conn, bool $force = true): array {
        $started = microtime(true);
        if (!$conn) {
            return ["success" => false, "error" => "Database connection unavailable"];
        }
        self::ensureTables($conn);

        $cacheDir = dirname(__DIR__) . "/storage/cache";
        if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);
        $lockFile = $cacheDir . "/global_sync.lock";
        $metaFile = $cacheDir . "/global_sync_meta.json";

        if (!$force && file_exists($lockFile) && (time() - filemtime($lockFile) < 60)) {
            return ["success" => true, "skipped" => "Sync already in progress"];
        }
        @file_put_contents($lockFile, (string)time());

        $feeds = self::getFeedRegistry();
        $rawResponses = self::fetchFeedsConcurrently($feeds);

        $stmt = $conn->prepare(
            "INSERT IGNORE INTO global_news_index
                (title, summary, source_name, source_tier, region, url, published_at, claim_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );

        $feedsSucceeded = 0;
        $feedsFailed = [];
        $totalParsed = 0;
        $totalInserted = 0;

        foreach ($feeds as $idx => $feed) {
            $xmlRaw = $rawResponses[$idx] ?? "";
            if ($xmlRaw === "") {
                $feedsFailed[] = $feed["source"];
                continue;
            }
            $items = self::parseFeedXml($xmlRaw, $feed["source"]);
            if (empty($items)) {
                $feedsFailed[] = $feed["source"];
                continue;
            }
            $feedsSucceeded++;
            foreach ($items as $item) {
                $totalParsed++;
                $title = mb_substr(trim($item["title"]), 0, 495);
                if ($title === "") continue;
                $url = mb_substr(trim($item["url"]), 0, 995);
                $summary = mb_substr(trim($item["summary"] ?: $title), 0, 2000);
                $sourceName = mb_substr(trim($item["sourceName"] ?: $feed["source"]), 0, 145);
                $pubDate = $item["publishedAt"];
                $hash = md5(mb_strtolower($title) . "|" . mb_strtolower(preg_replace('/\?.*$/', '', $url)));

                try {
                    $stmt->execute([
                        $title,
                        $summary,
                        $sourceName,
                        $feed["tier"],
                        $feed["region"],
                        $url,
                        $pubDate,
                        $hash
                    ]);
                    $totalInserted += $stmt->rowCount();
                } catch (Throwable $e) {
                    // Ignore duplicate/constraint race
                }
            }
        }

        // Prune very old rows > 30 days to keep index fast
        try {
            $conn->exec("DELETE FROM global_news_index WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
        } catch (Throwable $e) {}

        $durationMs = (int)round((microtime(true) - $started) * 1000);
        $result = [
            "success" => true,
            "feedsTotal" => count($feeds),
            "feedsSucceeded" => $feedsSucceeded,
            "feedsFailed" => $feedsFailed,
            "itemsParsed" => $totalParsed,
            "newInserted" => $totalInserted,
            "durationMs" => $durationMs,
            "syncedAt" => date("Y-m-d H:i:s")
        ];

        @file_put_contents($metaFile, json_encode(["last_sync_ts" => time(), "last_result" => $result], JSON_PRETTY_PRINT));
        @unlink($lockFile);
        return $result;
    }

    private static function fetchFeedsConcurrently(array $feeds): array {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($feeds as $idx => $feed) {
            $ch = curl_init($feed["url"]);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 4,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 6,
                CURLOPT_ENCODING => "",
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_USERAGENT => "FactScanAI/1.0 (GlobalRSSHarvester)"
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$idx] = $ch;
        }

        $active = null;
        do {
            $mrc = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 0.2);
            }
        } while ($active && $mrc === CURLM_OK);

        $results = [];
        foreach ($handles as $idx => $ch) {
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $body = ($code >= 200 && $code < 400) ? curl_multi_getcontent($ch) : "";
            $results[$idx] = is_string($body) ? $body : "";
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $results;
    }

    private static function parseFeedXml(string $xmlRaw, string $defaultSource): array {
        $prev = libxml_use_internal_errors(true);
        $xml = @simplexml_load_string($xmlRaw, "SimpleXMLElement", LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$xml) return [];

        $items = [];
        $pushItem = function(string $title, string $summary, string $url, string $pubRaw, string $source) use (&$items, $defaultSource) {
            $titleClean = html_entity_decode(trim(strip_tags($title)), ENT_QUOTES | ENT_HTML5, "UTF-8");
            if ($titleClean === "") return;
            $sourceClean = trim(strip_tags($source));
            if ($sourceClean === "" && strpos($titleClean, " - ") !== false) {
                $parts = explode(" - ", $titleClean);
                $sourceClean = trim((string)array_pop($parts));
                $titleClean = trim(implode(" - ", $parts));
            }
            $summaryClean = preg_replace('/\s+/', ' ', html_entity_decode(trim(strip_tags($summary)), ENT_QUOTES | ENT_HTML5, "UTF-8"));
            $ts = $pubRaw ? @strtotime($pubRaw) : false;
            $pubFormatted = $ts ? date("Y-m-d H:i:s", $ts) : date("Y-m-d H:i:s");

            $items[] = [
                "title" => $titleClean,
                "summary" => $summaryClean ?: $titleClean,
                "url" => trim($url),
                "publishedAt" => $pubFormatted,
                "sourceName" => $sourceClean ?: $defaultSource
            ];
        };

        // 1. Standard RSS 2.0 (<rss><channel><item>)
        if (isset($xml->channel->item)) {
            foreach ($xml->channel->item as $it) {
                $src = isset($it->source) ? (string)$it->source : "";
                $desc = isset($it->description) ? (string)$it->description : "";
                $pushItem((string)$it->title, $desc, (string)$it->link, (string)$it->pubDate, $src);
                if (count($items) >= 25) break;
            }
            return $items;
        }

        // 2. RDF / RSS 1.0 (<rdf:RDF><item>) e.g. DW News
        $namespaces = $xml->getNamespaces(true);
        if (isset($xml->item)) {
            $dcNs = $namespaces["dc"] ?? "http://purl.org/dc/elements/1.1/";
            foreach ($xml->item as $it) {
                $dc = $it->children($dcNs);
                $pub = isset($dc->date) ? (string)$dc->date : "";
                $pushItem((string)$it->title, (string)$it->description, (string)$it->link, $pub, $defaultSource);
                if (count($items) >= 25) break;
            }
            return $items;
        }

        // 3. Atom (<feed><entry>)
        if (isset($xml->entry)) {
            foreach ($xml->entry as $entry) {
                $link = "";
                if (isset($entry->link["href"])) {
                    $link = (string)$entry->link["href"];
                } elseif (isset($entry->link)) {
                    $link = (string)$entry->link;
                }
                $summary = isset($entry->summary) ? (string)$entry->summary : ((string)($entry->content ?? ""));
                $pub = isset($entry->updated) ? (string)$entry->updated : ((string)($entry->published ?? ""));
                $pushItem((string)$entry->title, $summary, $link, $pub, $defaultSource);
                if (count($items) >= 25) break;
            }
        }

        return $items;
    }
}

// Run directly when called via CLI or HTTP
if (realpath(__FILE__) === realpath($_SERVER["SCRIPT_FILENAME"] ?? "")) {
    require_once __DIR__ . "/../config/db.php";
    $force = true;
    $summary = GlobalFeedSync::syncAll($conn ?? null, $force);
    if (php_sapi_name() !== "cli") {
        header("Content-Type: application/json; charset=UTF-8");
    }
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}
