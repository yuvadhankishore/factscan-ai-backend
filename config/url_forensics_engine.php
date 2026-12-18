<?php
/**
 * FactScan AI - 4-Layer URL Forensics & Credibility Prediction Engine
 * Layer 1: Resilient Article Extraction (JSON-LD NewsArticle, OpenGraph, <article>/<p>)
 * Layer 2: Anti-Bot / 403 Slug Fallback (never passes raw error HTML to ML)
 * Layer 3: Domain Reputation, User Watchlist, Typosquatting & Keyless RDAP Age Check
 * Layer 4: Headline vs Body Consistency (Clickbait Risk)
 */

require_once __DIR__ . "/url_helper.php";

class UrlForensicsEngine {

    private static function getTrustedDomains(): array {
        return [
            "reuters.com", "apnews.com", "bbc.com", "bbc.co.uk", "thehindu.com",
            "ndtv.com", "pib.gov.in", "indianexpress.com", "hindustantimes.com",
            "timesofindia.indiatimes.com", "aljazeera.com", "dw.com", "france24.com",
            "news.sky.com", "sky.com", "npr.org", "theguardian.com", "nytimes.com",
            "washingtonpost.com", "bloomberg.com", "wsj.com", "who.int", "nasa.gov",
            "isro.gov.in", "rbi.org.in", "nature.com", "science.org", "scientificamerican.com",
            "snopes.com", "politifact.com", "altnews.in", "boomlive.in", "factcheck.org",
            "afp.com", "espn.com", "espncricinfo.com", "cbc.ca", "abcnews.go.com", "cnn.com",
            "en.wikipedia.org", "wikipedia.org", "un.org", "cdc.gov", "nih.gov"
        ];
    }

    private static function getSatireDomains(): array {
        return [
            "theonion.com", "babylonbee.com", "worldnewsdailyreport.com", "infowars.com",
            "dailybuzzlive.com", "newspunch.com", "naturalnews.com", "beforeitsnews.com",
            "fakingnews.firstpost.com", "clickhole.com"
        ];
    }

    private static function getHighRiskTlds(): array {
        return ["xyz", "top", "click", "tk", "ml", "ga", "cf", "gq", "buzz", "work", "icu", "vip", "loan", "win", "cfd", "sbs", "info"];
    }

    public static function ensureCacheTable(?PDO $conn): void {
        if (!$conn) return;
        try {
            $conn->exec("CREATE TABLE IF NOT EXISTS domain_reputation_cache (
                domain VARCHAR(255) NOT NULL PRIMARY KEY,
                registration_date DATETIME NULL,
                domain_age_days INT NULL,
                registrar VARCHAR(255) NULL,
                risk_flag VARCHAR(64) NOT NULL DEFAULT 'UNKNOWN',
                raw_status VARCHAR(64) NOT NULL DEFAULT 'OK',
                cached_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_drc_risk (risk_flag),
                INDEX idx_drc_cached (cached_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            error_log("domain_reputation_cache creation skipped: " . $e->getMessage());
        }
    }

    /**
     * Full 4-layer inspection for any submitted URL.
     */
    public static function analyzeUrl(string $url, ?PDO $conn = null, int $userId = 0): array {
        $rawInputUrl = trim($url);
        $host = normalizeUrlForDomain($rawInputUrl) ?? "";
        $url = $rawInputUrl;
        if ($url !== "" && !preg_match('/^https?:\/\//i', $url)) {
            $url = "https://" . ltrim($url, '/');
        }
        $parsed = @parse_url($url) ?: [];
        $scheme = strtolower((string)($parsed["scheme"] ?? "http"));
        $httpsSecure = ($scheme === "https");
        if ($host === "" && !empty($parsed["host"])) {
            $host = strtolower(preg_replace('/^www\./i', '', (string)$parsed["host"]));
        }
        $rootDomain = self::extractRootDomain($host);

        // Layer 1 & 2: Resilient Article Scrape with Anti-Bot Protection
        $scrape = self::resilientFetchAndExtract($url, $host);
        $slugQuery = self::extractSlugKeywords($url);

        // Clean verification query (NEVER use error HTML; prefer real headline or URL slug)
        $cleanHeadline = $scrape["headline"];
        $verificationText = ($scrape["scrape_status"] === "SCRAPED_OK" && mb_strlen($scrape["bodyText"]) >= 150)
            ? trim($cleanHeadline . "\n" . $scrape["bodyText"])
            : trim(($cleanHeadline !== "" ? $cleanHeadline : $slugQuery));

        if ($verificationText === "") {
            $verificationText = $slugQuery ?: $host ?: $url;
        }

        // Layer 3a: Domain Reputation, User Watchlist & Typosquatting Check
        $domainAudit = self::evaluateDomainReputation($url, $host, $rootDomain, $conn, $userId);

        // Layer 3b: Keyless RDAP Domain Age Check (4s timeout + MySQL cached)
        $rdap = self::checkRdapDomainAge($rootDomain, $conn);
        $ageDays = $rdap["domain_age_days"];
        $domainAgeLabel = self::formatDomainAge($ageDays);

        $publisherStatus = $domainAudit["publisher_status"];
        $isNewHighRiskDomain = ($ageDays !== null && $ageDays < 90);
        if ($isNewHighRiskDomain && !in_array($publisherStatus, ["TRUSTED_WIRE", "GOVERNMENT_OFFICIAL", "USER_TRUSTED", "TYPOSQUAT_SUSPECT", "USER_FLAGGED", "SATIRE_PARODY"], true)) {
            $publisherStatus = "NEW_DOMAIN_HIGH_RISK";
        }

        // Layer 4: Headline vs Body Clickbait Consistency (skip for publisher homepages / section portals)
        $urlPath = trim((string)(parse_url($url, PHP_URL_PATH) ?: ''), '/');
        $isPortalHomepage = ($urlPath === '' || (strpos($urlPath, '/') === false && strlen($urlPath) < 16));
        if ($isPortalHomepage && in_array($publisherStatus, ["TRUSTED_WIRE", "GOVERNMENT_OFFICIAL", "USER_TRUSTED"], true)) {
            $clickbait = ["clickbait_risk" => "LOW", "overlap" => 1.0];
        } else {
            $clickbait = self::evaluateHeadlineBodyConsistency(
                $cleanHeadline ?: $slugQuery,
                $scrape["bodyText"],
                $scrape["scrape_status"]
            );
        }

        $forensicsReasons = [];
        if ($domainAudit["is_trusted"]) {
            $forensicsReasons[] = "Domain '{$host}' verified as {$publisherStatus}.";
        } elseif ($publisherStatus === "TYPOSQUAT_SUSPECT") {
            $forensicsReasons[] = "Warning: Domain '{$host}' closely mimics trusted outlet '{$domainAudit['mimicked_domain']}' (potential typosquatting).";
        } elseif ($publisherStatus === "USER_FLAGGED") {
            $forensicsReasons[] = "Domain '{$host}' is flagged on your personal untrusted watchlist.";
        } elseif ($publisherStatus === "SATIRE_PARODY") {
            $forensicsReasons[] = "Domain '{$host}' is listed as a satire or disinformation site.";
        } elseif ($publisherStatus === "NEW_DOMAIN_HIGH_RISK") {
            $forensicsReasons[] = "High Risk: Domain registered recently ({$domainAgeLabel}), lacking established editorial history.";
        } elseif ($publisherStatus === "HIGH_RISK_TLD") {
            $forensicsReasons[] = "Caution: Domain uses a high-risk/spam top-level extension.";
        } else {
            $forensicsReasons[] = "Domain '{$host}' is not on the accredited global wire registry.";
        }

        if ($scrape["scrape_status"] !== "SCRAPED_OK") {
            $forensicsReasons[] = "Direct fetch blocked/limited ({$scrape['scrape_status']}, HTTP {$scrape['http_code']}); switched safely to URL-slug & cross-source wire verification.";
        }
        if ($clickbait["clickbait_risk"] === "HIGH") {
            $forensicsReasons[] = "Clickbait Warning: Headline deviates sharply from article body content (" . round($clickbait["overlap"] * 100) . "% overlap).";
        }

        return [
            "url" => $url,
            "domain" => $host ?: $rootDomain,
            "root_domain" => $rootDomain,
            "https_secure" => $httpsSecure,
            "publisher_status" => $publisherStatus,
            "is_trusted_domain" => $domainAudit["is_trusted"],
            "is_suspicious_domain" => ($publisherStatus === "TYPOSQUAT_SUSPECT" || $publisherStatus === "USER_FLAGGED" || $publisherStatus === "SATIRE_PARODY" || $publisherStatus === "NEW_DOMAIN_HIGH_RISK" || $publisherStatus === "HIGH_RISK_TLD"),
            "mimicked_domain" => $domainAudit["mimicked_domain"],
            "domain_age" => $domainAgeLabel,
            "domain_age_days" => $ageDays,
            "registrar" => $rdap["registrar"],
            "scrape_status" => $scrape["scrape_status"],
            "http_code" => $scrape["http_code"],
            "headline" => $cleanHeadline ?: ucwords($slugQuery),
            "author" => $scrape["author"],
            "publish_date" => $scrape["publishDate"],
            "publisher" => $scrape["publisher"] ?: ($host ?: "Web Source"),
            "body_text" => $scrape["bodyText"],
            "slug_keywords" => $slugQuery,
            "verification_text" => $verificationText,
            "clickbait_risk" => $clickbait["clickbait_risk"],
            "headline_body_overlap" => $clickbait["overlap"],
            "forensics_reasons" => $forensicsReasons
        ];
    }

    private static function resilientFetchAndExtract(string $url, string $host): array {
        $empty = [
            "http_code" => 0,
            "scrape_status" => "UNREACHABLE",
            "headline" => "",
            "author" => "",
            "publishDate" => "",
            "publisher" => "",
            "bodyText" => ""
        ];

        if (!function_exists("curl_init") || !filter_var($url, FILTER_VALIDATE_URL)) {
            return $empty;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_ENCODING => "",
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTPHEADER => [
                "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8",
                "Accept-Language: en-US,en;q=0.9",
                "Cache-Control: no-cache",
                "Upgrade-Insecure-Requests: 1"
            ],
            CURLOPT_USERAGENT => "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36"
        ]);

        $html = @curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        @curl_close($ch);

        if ($httpCode === 403 || $httpCode === 429 || $httpCode === 503 || $httpCode === 401) {
            return [
                "http_code" => $httpCode,
                "scrape_status" => "BLOCKED_ANTI_BOT",
                "headline" => "",
                "author" => "",
                "publishDate" => "",
                "publisher" => $host,
                "bodyText" => ""
            ];
        }

        if ($httpCode < 200 || $httpCode >= 400 || empty($html)) {
            return [
                "http_code" => $httpCode,
                "scrape_status" => ($httpCode === 0 ? "UNREACHABLE" : "HTTP_ERROR_{$httpCode}"),
                "headline" => "",
                "author" => "",
                "publishDate" => "",
                "publisher" => $host,
                "bodyText" => ""
            ];
        }

        // Detect Cloudflare / Bot-wall HTML pages that return HTTP 200
        $lowerHead = strtolower(substr($html, 0, 4000));
        if (strpos($lowerHead, "cf-browser-verification") !== false ||
            strpos($lowerHead, "just a moment...") !== false ||
            strpos($lowerHead, "enable javascript and cookies to continue") !== false ||
            strpos($lowerHead, "access to this page has been denied") !== false) {
            return [
                "http_code" => $httpCode,
                "scrape_status" => "BLOCKED_ANTI_BOT",
                "headline" => "",
                "author" => "",
                "publishDate" => "",
                "publisher" => $host,
                "bodyText" => ""
            ];
        }

        $prev = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $xpath = new DOMXPath($dom);

        // 1. JSON-LD (NewsArticle / Article)
        $ldHeadline = "";
        $ldAuthor = "";
        $ldDate = "";
        $ldPublisher = "";
        $ldBody = "";

        $ldScripts = $xpath->query('//script[@type="application/ld+json"]');
        if ($ldScripts) {
            foreach ($ldScripts as $sc) {
                $json = @json_decode(trim($sc->nodeValue), true);
                if (!is_array($json)) continue;
                $nodes = isset($json["@graph"]) && is_array($json["@graph"]) ? $json["@graph"] : [$json];
                foreach ($nodes as $node) {
                    if (!is_array($node)) continue;
                    $t = $node["@type"] ?? "";
                    $types = is_array($t) ? $t : [$t];
                    foreach ($types as $tv) {
                        if (in_array((string)$tv, ["NewsArticle", "Article", "ReportageNewsArticle", "BlogPosting", "WebPage"], true)) {
                            if (empty($ldHeadline) && !empty($node["headline"])) $ldHeadline = trim((string)$node["headline"]);
                            if (empty($ldBody) && !empty($node["articleBody"])) $ldBody = trim((string)$node["articleBody"]);
                            if (empty($ldBody) && !empty($node["description"])) $ldBody = trim((string)$node["description"]);
                            if (empty($ldDate) && !empty($node["datePublished"])) $ldDate = trim((string)$node["datePublished"]);
                            if (empty($ldAuthor) && !empty($node["author"])) {
                                $a = $node["author"];
                                if (is_string($a)) $ldAuthor = trim($a);
                                elseif (isset($a["name"])) $ldAuthor = trim((string)$a["name"]);
                                elseif (isset($a[0]["name"])) $ldAuthor = trim((string)$a[0]["name"]);
                            }
                            if (empty($ldPublisher) && !empty($node["publisher"]["name"])) {
                                $ldPublisher = trim((string)$node["publisher"]["name"]);
                            }
                        }
                    }
                }
            }
        }

        // 2. OpenGraph & Meta Tags
        $ogTitle = self::queryFirstAttr($xpath, '//meta[@property="og:title"]/@content')
            ?: self::queryFirstAttr($xpath, '//meta[@name="twitter:title"]/@content')
            ?: self::queryFirstText($xpath, '//title')
            ?: self::queryFirstText($xpath, '//h1');
        $ogDesc = self::queryFirstAttr($xpath, '//meta[@property="og:description"]/@content')
            ?: self::queryFirstAttr($xpath, '//meta[@name="description"]/@content');
        $ogSite = self::queryFirstAttr($xpath, '//meta[@property="og:site_name"]/@content');
        $metaAuthor = self::queryFirstAttr($xpath, '//meta[@name="author"]/@content')
            ?: self::queryFirstAttr($xpath, '//meta[@property="article:author"]/@content');
        $metaDate = self::queryFirstAttr($xpath, '//meta[@property="article:published_time"]/@content')
            ?: self::queryFirstAttr($xpath, '//meta[@name="publish_date"]/@content');

        // Strip junk nodes before extracting <article>/<p>
        $junk = $xpath->query('//script|//style|//nav|//footer|//header|//aside|//noscript|//form|//svg');
        if ($junk) {
            foreach ($junk as $node) {
                if ($node->parentNode) {
                    $node->parentNode->removeChild($node);
                }
            }
        }

        $paragraphs = $xpath->query('//article//p | //main//p | //div[contains(@class, "article") or contains(@class, "story") or contains(@class, "content")]//p');
        if (!$paragraphs || $paragraphs->length === 0) {
            $paragraphs = $xpath->query('//p');
        }

        $collected = [];
        if ($paragraphs) {
            foreach ($paragraphs as $p) {
                $cleanP = trim(preg_replace('/\s+/', ' ', (string)$p->nodeValue));
                if (mb_strlen($cleanP) >= 35 && !preg_match('/^(cookie|subscribe|sign up|all rights reserved|follow us)/i', $cleanP)) {
                    $collected[] = $cleanP;
                }
                if (count($collected) >= 14) break;
            }
        }

        $domBody = trim(implode("\n\n", $collected));
        $bodyText = mb_strlen($domBody) >= 150 ? $domBody : ($ldBody ?: ($ogDesc ?: ""));
        $bodyText = trim(preg_replace('/\s+/', ' ', strip_tags($bodyText)));

        $headline = trim(html_entity_decode($ldHeadline ?: $ogTitle, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        // Guard against error titles like "403 Forbidden" / "Access Denied"
        if (preg_match('/^(403|404|503|access denied|just a moment|attention required|robot check)/i', $headline)) {
            $headline = "";
            $bodyText = "";
            return [
                "http_code" => $httpCode,
                "scrape_status" => "BLOCKED_ANTI_BOT",
                "headline" => "",
                "author" => "",
                "publishDate" => "",
                "publisher" => $host,
                "bodyText" => ""
            ];
        }

        $scrapeStatus = (mb_strlen($bodyText) >= 150) ? "SCRAPED_OK" : "LOW_CONTENT_SLUG_FALLBACK";

        return [
            "http_code" => $httpCode,
            "scrape_status" => $scrapeStatus,
            "headline" => $headline,
            "author" => trim($ldAuthor ?: $metaAuthor),
            "publishDate" => trim($ldDate ?: $metaDate),
            "publisher" => trim($ldPublisher ?: $ogSite ?: $host),
            "bodyText" => mb_substr($bodyText, 0, 5000)
        ];
    }

    private static function queryFirstAttr(DOMXPath $xpath, string $query): string {
        $nodes = $xpath->query($query);
        return ($nodes && $nodes->length > 0) ? trim((string)$nodes->item(0)->nodeValue) : "";
    }

    private static function queryFirstText(DOMXPath $xpath, string $query): string {
        $nodes = $xpath->query($query);
        return ($nodes && $nodes->length > 0) ? trim(preg_replace('/\s+/', ' ', (string)$nodes->item(0)->nodeValue)) : "";
    }

    public static function extractSlugKeywords(string $url): string {
        $normalized = trim($url);
        if ($normalized !== "" && !preg_match('#^https?://#i', $normalized)) {
            $normalized = "http://" . ltrim($normalized, '/');
        }
        $path = (string)(@parse_url($normalized, PHP_URL_PATH) ?: "");
        if ($path === "" || $path === "/") {
            return "";
        }
        $clean = preg_replace('/\.(html?|php|aspx?|jsp)$/i', '', $path);
        // Remove numeric article IDs & date segments
        $segments = array_filter(explode('/', $clean), function($seg) {
            if ($seg === '' || preg_match('/^\d+$/', $seg) || preg_match('/^[a-f0-9]{12,}$/i', $seg)) {
                return false;
            }
            return mb_strlen($seg) >= 3;
        });
        $joined = implode(' ', $segments);
        $joined = preg_replace('/[-_]+/', ' ', $joined);
        // Strip trailing short numeric IDs
        $joined = preg_replace('/\b\d{6,}\b/', ' ', $joined);
        $words = preg_split('/\s+/', trim($joined)) ?: [];
        $noise = ['news', 'world', 'article', 'articles', 'story', 'stories', 'india', 'live', 'videos', 'html', 'amp'];
        $filtered = array_filter($words, fn($w) => mb_strlen($w) >= 3 && !in_array(strtolower($w), $noise, true));
        return implode(' ', array_slice($filtered ?: $words, 0, 10));
    }

    private static function extractRootDomain(string $host): string {
        $host = strtolower(trim($host, '.'));
        if ($host === '') return '';
        $parts = explode('.', $host);
        $cnt = count($parts);
        if ($cnt <= 2) return $host;
        $multiTlds = ['co.uk', 'gov.in', 'nic.in', 'ac.in', 'org.in', 'net.in', 'com.au', 'co.in', 'org.uk', 'co.jp'];
        $lastTwo = $parts[$cnt - 2] . '.' . $parts[$cnt - 1];
        if (in_array($lastTwo, $multiTlds, true) && $cnt >= 3) {
            return $parts[$cnt - 3] . '.' . $lastTwo;
        }
        return $lastTwo;
    }

    private static function evaluateDomainReputation(string $url, string $host, string $rootDomain, ?PDO $conn, int $userId): array {
        $watchlistStatus = "NEUTRAL";
        if ($userId > 0) {
            $prefFile = __DIR__ . "/profile_preferences_manager.php";
            if (file_exists($prefFile)) {
                require_once $prefFile;
                if (class_exists("ProfilePreferencesManager")) {
                    $watchlistStatus = ProfilePreferencesManager::checkDomainStatus($userId, $url, $conn);
                }
            }
        }

        if ($watchlistStatus === "USER_FLAGGED") {
            return ["publisher_status" => "USER_FLAGGED", "is_trusted" => false, "mimicked_domain" => null];
        }
        if ($watchlistStatus === "USER_TRUSTED") {
            return ["publisher_status" => "USER_TRUSTED", "is_trusted" => true, "mimicked_domain" => null];
        }

        if (preg_match('/\.(gov|edu|gov\.in|nic\.in|ac\.in|int|mil)$/i', $host)) {
            return ["publisher_status" => "GOVERNMENT_OFFICIAL", "is_trusted" => true, "mimicked_domain" => null];
        }

        $trusted = self::getTrustedDomains();
        foreach ($trusted as $td) {
            if ($host === $td || $rootDomain === $td || substr($host, -strlen('.' . $td)) === '.' . $td) {
                return ["publisher_status" => "TRUSTED_WIRE", "is_trusted" => true, "mimicked_domain" => null];
            }
        }

        foreach (self::getSatireDomains() as $sd) {
            if ($host === $sd || $rootDomain === $sd || substr($host, -strlen('.' . $sd)) === '.' . $sd) {
                return ["publisher_status" => "SATIRE_PARODY", "is_trusted" => false, "mimicked_domain" => null];
            }
        }

        // Typosquatting & brand-lookalike check via Levenshtein distance on domain label
        $hostParts = explode('.', $rootDomain);
        $hostLabel = $hostParts[0] ?? $rootDomain;
        $hostTld = end($hostParts);
        $isHighRiskTld = in_array($hostTld, self::getHighRiskTlds(), true);

        foreach ($trusted as $td) {
            $tdRoot = self::extractRootDomain($td);
            $tdLabel = explode('.', $tdRoot)[0] ?? '';
            if ($tdLabel === '' || $rootDomain === $tdRoot) continue;

            // Direct character typo / homoglyph lookalike on brands >= 4 chars (e.g. reutrs.com, ndtvv.com)
            if (strlen($tdLabel) >= 4 && strlen($hostLabel) >= 3) {
                $dist = levenshtein($hostLabel, $tdLabel);
                if ($dist >= 1 && $dist <= 2) {
                    return ["publisher_status" => "TYPOSQUAT_SUSPECT", "is_trusted" => false, "mimicked_domain" => $tdRoot];
                }
            }
            // Brand spoofing suffix/prefix (e.g. bbc-breaking-news-alert.xyz, reuters-live.top)
            if (strlen($tdLabel) >= 3 && strlen($hostLabel) > strlen($tdLabel) &&
                (strpos($hostLabel, $tdLabel . '-') === 0 || strpos($hostLabel, '-' . $tdLabel) !== false ||
                 ($isHighRiskTld && strpos($hostLabel, $tdLabel) !== false))) {
                return ["publisher_status" => "TYPOSQUAT_SUSPECT", "is_trusted" => false, "mimicked_domain" => $tdRoot];
            }
        }

        if ($isHighRiskTld) {
            return ["publisher_status" => "HIGH_RISK_TLD", "is_trusted" => false, "mimicked_domain" => null];
        }

        return ["publisher_status" => "UNVERIFIED_DOMAIN", "is_trusted" => false, "mimicked_domain" => null];
    }

    private static function checkRdapDomainAge(string $rootDomain, ?PDO $conn): array {
        $empty = ["domain_age_days" => null, "registrar" => null, "raw_status" => "UNAVAILABLE"];
        if ($rootDomain === '' || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $rootDomain)) {
            return $empty;
        }

        self::ensureCacheTable($conn);

        // 1. Check 7-day MySQL cache
        if ($conn) {
            try {
                $stmt = $conn->prepare("SELECT registration_date, domain_age_days, registrar, raw_status FROM domain_reputation_cache WHERE domain = ? AND cached_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) LIMIT 1");
                $stmt->execute([$rootDomain]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    return [
                        "domain_age_days" => $row["domain_age_days"] !== null ? (int)$row["domain_age_days"] : null,
                        "registrar" => $row["registrar"],
                        "raw_status" => $row["raw_status"]
                    ];
                }
            } catch (Throwable $e) {}
        }

        if (!function_exists("curl_init")) {
            return $empty;
        }

        // 2. Query public keyless RDAP (https://rdap.org/domain/{root_domain}) with 4s timeout
        $rdapUrl = "https://rdap.org/domain/" . rawurlencode($rootDomain);
        $ch = curl_init($rdapUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 4,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT => "FactScanAI/1.0",
            CURLOPT_HTTPHEADER => ["Accept: application/rdap+json, application/json"]
        ]);
        $resp = @curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        @curl_close($ch);

        $regDate = null;
        $ageDays = null;
        $registrar = null;
        $statusStr = ($httpCode === 200 && $resp) ? "RDAP_OK" : "RDAP_HTTP_{$httpCode}";

        if ($httpCode === 200 && $resp) {
            $json = @json_decode($resp, true);
            if (is_array($json)) {
                foreach ($json["events"] ?? [] as $ev) {
                    if (isset($ev["eventAction"], $ev["eventDate"]) && strtolower((string)$ev["eventAction"]) === "registration") {
                        $ts = @strtotime((string)$ev["eventDate"]);
                        if ($ts && $ts > 0) {
                            $regDate = date("Y-m-d H:i:s", $ts);
                            $ageDays = max(0, (int)floor((time() - $ts) / 86400));
                            break;
                        }
                    }
                }
                foreach ($json["entities"] ?? [] as $ent) {
                    if (in_array("registrar", $ent["roles"] ?? [], true) && !empty($ent["vcardArray"][1])) {
                        foreach ($ent["vcardArray"][1] as $vrow) {
                            if (($vrow[0] ?? "") === "fn" && !empty($vrow[3])) {
                                $registrar = trim((string)$vrow[3]);
                                break 2;
                            }
                        }
                    }
                }
            }
        }

        // Cache RDAP lookup in MySQL
        if ($conn) {
            try {
                $riskFlag = ($ageDays !== null && $ageDays < 90) ? "NEW_DOMAIN_HIGH_RISK" : ($ageDays !== null ? "ESTABLISHED" : "UNKNOWN");
                $stmtUp = $conn->prepare(
                    "INSERT INTO domain_reputation_cache (domain, registration_date, domain_age_days, registrar, risk_flag, raw_status)
                     VALUES (?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE registration_date=VALUES(registration_date), domain_age_days=VALUES(domain_age_days), registrar=VALUES(registrar), risk_flag=VALUES(risk_flag), raw_status=VALUES(raw_status), cached_at=CURRENT_TIMESTAMP"
                );
                $stmtUp->execute([$rootDomain, $regDate, $ageDays, $registrar, $riskFlag, $statusStr]);
            } catch (Throwable $e) {}
        }

        return ["domain_age_days" => $ageDays, "registrar" => $registrar, "raw_status" => $statusStr];
    }

    private static function formatDomainAge(?int $ageDays): string {
        if ($ageDays === null) {
            return "Unavailable";
        }
        if ($ageDays < 30) {
            return "{$ageDays} days (Newly Registered)";
        }
        if ($ageDays < 90) {
            return "{$ageDays} days (Under 90 Days)";
        }
        if ($ageDays < 365) {
            $months = max(1, (int)round($ageDays / 30));
            return "{$months} months ({$ageDays} days)";
        }
        $years = round($ageDays / 365.25, 1);
        return "{$years} years";
    }

    private static function evaluateHeadlineBodyConsistency(string $headline, string $bodyText, string $scrapeStatus): array {
        $sensational = (bool)preg_match('/\b(shocking|you won\'t believe|miracle|overnight|doctors hate|share before deleted|breaking secret)\b|!{2,}/i', $headline);
        if ($scrapeStatus !== "SCRAPED_OK" || mb_strlen($bodyText) < 150 || trim($headline) === "") {
            return ["clickbait_risk" => $sensational ? "MEDIUM" : "LOW", "overlap" => 1.0];
        }

        $stop = ['the', 'is', 'at', 'which', 'on', 'a', 'an', 'and', 'or', 'in', 'that', 'this', 'to', 'from', 'with', 'by', 'for', 'of', 'as', 'are', 'was', 'has', 'have', 'says', 'said', 'over', 'after', 'into', 'how', 'why', 'what'];
        $tok = function(string $t) use ($stop): array {
            $c = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower($t));
            $parts = preg_split('/\s+/', trim($c)) ?: [];
            $out = [];
            foreach ($parts as $w) {
                if (mb_strlen($w) >= 3 && !in_array($w, $stop, true)) {
                    $out[$w] = true;
                }
            }
            return array_keys($out);
        };

        $hTok = $tok($headline);
        $bTok = $tok(mb_substr($bodyText, 0, 2000));
        if (empty($hTok) || empty($bTok)) {
            return ["clickbait_risk" => $sensational ? "MEDIUM" : "LOW", "overlap" => 1.0];
        }

        $matched = count(array_intersect($hTok, $bTok));
        $overlap = $matched / count($hTok);

        if ($overlap < 0.25 || ($sensational && $overlap < 0.45)) {
            return ["clickbait_risk" => "HIGH", "overlap" => round($overlap, 3)];
        }
        if ($overlap < 0.45 || $sensational) {
            return ["clickbait_risk" => "MEDIUM", "overlap" => round($overlap, 3)];
        }
        return ["clickbait_risk" => "LOW", "overlap" => round($overlap, 3)];
    }
}
