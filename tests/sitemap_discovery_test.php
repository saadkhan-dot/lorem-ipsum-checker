<?php
/**
 * Targeted tests for Sitemap Discovery & URL Source Improvements (Phase 2, Checkpoint 1).
 * Uses mocked HTTP fixtures and injectable DNS resolvers for deterministic offline testing.
 */

require_once __DIR__ . '/../includes/sitemap_helper.php';

// Minimal logMessage stub for isolated sitemap_helper testing
$GLOBALS['_test_logs'] = [];
if (!function_exists('logMessage')) {
    function logMessage($projectId, $level, $message) {
        $GLOBALS['_test_logs'][] = [$projectId, $level, $message];
    }
}

$results = [];
function assertTest($name, $cond, $detail = '') {
    global $results;
    $results[] = [$name, (bool)$cond, $detail];
}

function publicIpResolver($host) {
    return ['93.184.216.34']; // example.com public IP
}

function makeMockFetcher(array $routes, &$requestLog = null) {
    if ($requestLog === null) {
        $requestLog = [];
    }
    return function ($url, $options) use ($routes, &$requestLog) {
        $requestLog[] = $url;
        if (!isset($routes[$url])) {
            return ['ok' => false, 'code' => 404, 'content' => null, 'content_type' => 'text/plain', 'error' => 'HTTP 404'];
        }
        return $routes[$url];
    };
}

function baseOpts(array $routes, &$requestLog = null, array $extra = []) {
    return array_merge([
        'ip_resolver' => 'publicIpResolver',
        'fetcher' => makeMockFetcher($routes, $requestLog),
        'config' => loadDiscoveryConfig([
            'sitemap' => [
                'max_size' => 1024 * 1024,
                'max_urls' => 50,
                'max_depth' => 4,
                'max_sitemaps' => 20,
                'max_feed_entries' => 10,
                'min_discovery_urls' => 5,
            ],
            'crawler' => [
                'max_urls' => 20,
                'max_depth' => 2,
            ],
        ]),
    ], $extra);
}

// ── 1. URL Safety & SSRF Validation ──────────────────────────────────────────

assertTest('Safety: public IP allowed', isPrivateOrRestrictedIp('93.184.216.34') === false);
assertTest('Safety: 127.0.0.1 rejected', isPrivateOrRestrictedIp('127.0.0.1') === true);
assertTest('Safety: 10.0.0.1 rejected', isPrivateOrRestrictedIp('10.0.0.1') === true);
assertTest('Safety: 172.16.0.5 rejected', isPrivateOrRestrictedIp('172.16.0.5') === true);
assertTest('Safety: 192.168.1.1 rejected', isPrivateOrRestrictedIp('192.168.1.1') === true);
assertTest('Safety: 169.254.169.254 rejected', isPrivateOrRestrictedIp('169.254.169.254') === true);
assertTest('Safety: 100.64.0.1 rejected', isPrivateOrRestrictedIp('100.64.0.1') === true);
assertTest('Safety: ::1 rejected', isPrivateOrRestrictedIp('::1') === true);
assertTest('Safety: ::ffff:127.0.0.1 rejected', isPrivateOrRestrictedIp('::ffff:127.0.0.1') === true);

assertTest('Safety: localhost rejected', validateSafeRemoteUrl('http://localhost/sitemap.xml', ['skip_dns' => true])['ok'] === false);
assertTest('Safety: ftp scheme rejected', validateSafeRemoteUrl('ftp://example.com/sitemap.xml', ['skip_dns' => true])['ok'] === false);
assertTest('Safety: file scheme rejected', validateSafeRemoteUrl('file:///etc/passwd', ['skip_dns' => true])['ok'] === false);
assertTest('Safety: DNS resolving to 127.0.0.1 rejected', validateSafeRemoteUrl('https://rebind.example/sitemap.xml', [
    'ip_resolver' => function () { return ['127.0.0.1']; },
])['ok'] === false);
assertTest('Safety: cross-domain scope rejected', validateSafeRemoteUrl('https://evil.com/sitemap.xml', [
    'ip_resolver' => 'publicIpResolver',
    'scope_base_url' => 'https://example.com/',
])['ok'] === false);

// ── 2. robots.txt Discovery ──────────────────────────────────────────────────

$robotsLog = [];
$robotsRoutes = [
    'https://example.com/robots.txt' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'text/plain',
        'content' => implode("\n", [
            "User-agent: *",
            "Disallow: /admin",
            "Sitemap: https://example.com/custom-sitemap-1.xml",
            "sitemap: https://example.com/custom-sitemap-2.xml # inline comment",
            "Sitemap: https://example.com/custom-sitemap-1.xml", // duplicate
            "Sitemap: http://127.0.0.1/internal.xml",           // SSRF IP
            "Sitemap: https://other-domain.com/evil.xml",       // cross-domain
            "Sitemap: javascript:alert(1)",                     // invalid scheme
        ]),
    ],
];
$robotsFound = discoverSitemapsFromRobotsTxt('p_robots', 'https://example.com/', baseOpts($robotsRoutes, $robotsLog));
assertTest(
    'robots.txt: extracts multiple valid unique sitemaps and filters invalid/SSRF/cross-domain',
    $robotsFound === ['https://example.com/custom-sitemap-1.xml', 'https://example.com/custom-sitemap-2.xml'],
    json_encode($robotsFound)
);

// Missing robots.txt does not fail discovery; falls back to common sitemap
$missingRobotsLog = [];
$missingRobotsRoutes = [
    'https://example.com/sitemap.xml' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'application/xml',
        'content' => '<?xml version="1.0"?><urlset><url><loc>https://example.com/about</loc></url></urlset>',
    ],
];
$discoveredAfterMissingRobots = discoverSitemap('p_missing_robots', 'https://example.com/', baseOpts($missingRobotsRoutes, $missingRobotsLog));
assertTest(
    'robots.txt: missing robots.txt falls back cleanly to sitemap.xml',
    $discoveredAfterMissingRobots === ['https://example.com/about']
);

// Inaccessible/malformed HTML robots.txt handled gracefully
$htmlRobotsRoutes = [
    'https://example.com/robots.txt' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'text/html',
        'content' => '<!doctype html><html><body>Sitemap: https://example.com/fake.xml</body></html>',
    ],
];
$htmlRobots = discoverSitemapsFromRobotsTxt('p_html_robots', 'https://example.com/', baseOpts($htmlRobotsRoutes));
assertTest('robots.txt: HTML response ignored safely', $htmlRobots === []);

// ── 3. Common Sitemap Location Fallback ──────────────────────────────────────

// Alternate path (/sitemaps/sitemap.xml) + HTML soft-404 on /sitemap.xml rejected
$fallbackLog = [];
$fallbackRoutes = [
    'https://example.com/sitemap.xml' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'text/html',
        'content' => '<html><body>Not found <urlset> fake</body></html>',
    ],
    'https://example.com/sitemaps/sitemap.xml' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'application/xml',
        'content' => '<?xml version="1.0"?><urlset><url><loc>https://example.com/alt-page</loc></url></urlset>',
    ],
    'https://example.com/wp-sitemap.xml' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'application/xml',
        'content' => '<?xml version="1.0"?><urlset><url><loc>https://example.com/should-not-fetch</loc></url></urlset>',
    ],
];
$fallbackUrls = discoverSitemap('p_fallback', 'https://example.com/', baseOpts($fallbackRoutes, $fallbackLog));
assertTest(
    'Common fallback: ignores HTML at /sitemap.xml, finds /sitemaps/sitemap.xml, stops before /wp-sitemap.xml',
    $fallbackUrls === ['https://example.com/alt-page'] && !in_array('https://example.com/wp-sitemap.xml', $fallbackLog, true),
    json_encode($fallbackLog)
);

// /sitemap.txt support
$txtRoutes = [
    'https://example.com/sitemap.txt' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'text/plain',
        'content' => "https://example.com/p1\nhttps://example.com/p2\nhttps://external.com/bad\n",
    ],
];
$txtUrls = discoverSitemap('p_txt', 'https://example.com/', baseOpts($txtRoutes));
assertTest(
    'Common fallback: /sitemap.txt parsed and cross-domain URL filtered',
    $txtUrls === ['https://example.com/p1', 'https://example.com/p2'],
    json_encode($txtUrls)
);

// Deduplication of common locations & no duplicate requests
$dupLocLog = [];
$dupLocOpts = baseOpts([], $dupLocLog, [
    'config' => loadDiscoveryConfig([
        'sitemap' => [
            'common_locations' => ['/sitemap.xml', '/sitemap.xml', 'sitemap.xml'],
        ],
    ]),
]);
discoverSitemap('p_duploc', 'https://example.com/', $dupLocOpts);
$sitemapXmlFetchCount = count(array_filter($dupLocLog, function ($u) { return $u === 'https://example.com/sitemap.xml'; }));
assertTest('Common fallback: each location requested at most once', $sitemapXmlFetchCount === 1, "count={$sitemapXmlFetchCount}");

// ── 4. Gzip Sitemap Support ──────────────────────────────────────────────────

$validXml = '<?xml version="1.0"?><urlset><url><loc>https://example.com/gz-page-1</loc></url><url><loc>https://example.com/gz-page-2</loc></url></urlset>';
$validGz = gzencode($validXml);

$decValid = decodeSitemapPayload($validGz, 'https://example.com/sitemap.xml.gz', 'application/x-gzip', 1024 * 1024);
assertTest('Gzip: valid compressed sitemap decoded', $decValid['ok'] === true && $decValid['compressed'] === true && strpos($decValid['content'], 'gz-page-1') !== false);

$decInvalid = decodeSitemapPayload('not-valid-gzip-bytes', 'https://example.com/sitemap.xml.gz', 'application/gzip', 1024 * 1024);
assertTest('Gzip: invalid gzip bytes rejected cleanly', $decInvalid['ok'] === false);

$decEmpty = decodeSitemapPayload('', 'https://example.com/sitemap.xml.gz', 'application/gzip', 1024 * 1024);
assertTest('Gzip: empty content rejected cleanly', $decEmpty['ok'] === false);

$hugeXml = '<?xml version="1.0"?><urlset>' . str_repeat('<url><loc>https://example.com/page</loc></url>', 2000) . '</urlset>';
$hugeGz = gzencode($hugeXml);
$decBomb = decodeSitemapPayload($hugeGz, 'https://example.com/bomb.xml.gz', 'application/gzip', 1024); // 1KB cap
assertTest('Gzip: oversized decompressed content rejected (decompression bomb guard)', $decBomb['ok'] === false, json_encode($decBomb));

// End-to-end compressed child sitemap inside sitemap index
$gzIndexRoutes = [
    'https://example.com/sitemap.xml' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'application/xml',
        'content' => '<?xml version="1.0"?><sitemapindex><sitemap><loc>https://example.com/child.xml.gz</loc></sitemap></sitemapindex>',
    ],
    'https://example.com/child.xml.gz' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'application/x-gzip',
        'content' => $validGz,
    ],
];
$gzIndexUrls = discoverSitemap('p_gz_idx', 'https://example.com/', baseOpts($gzIndexRoutes));
assertTest(
    'Gzip: sitemap index with .xml.gz child sitemap parsed',
    $gzIndexUrls === ['https://example.com/gz-page-1', 'https://example.com/gz-page-2'],
    json_encode($gzIndexUrls)
);

// ── 5. Recursive Sitemap Index Parsing ───────────────────────────────────────

$recLog = [];
$recRoutes = [
    'https://example.com/sitemap_index.xml' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'application/xml',
        'content' => '<?xml version="1.0"?><sitemapindex>
            <sitemap><loc>https://example.com/nested_index.xml</loc></sitemap>
            <sitemap><loc>https://example.com/broken_child.xml</loc></sitemap>
            <sitemap><loc>https://example.com/child_a.xml</loc></sitemap>
            <sitemap><loc>https://example.com/child_a.xml</loc></sitemap>
        </sitemapindex>',
    ],
    'https://example.com/nested_index.xml' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'application/xml',
        'content' => '<?xml version="1.0"?><sitemapindex>
            <sitemap><loc>https://example.com/sitemap_index.xml</loc></sitemap>
            <sitemap><loc>https://example.com/child_b.xml</loc></sitemap>
        </sitemapindex>',
    ],
    'https://example.com/child_a.xml' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'application/xml',
        'content' => '<?xml version="1.0"?><urlset><url><loc>https://example.com/a1</loc></url><url><loc>https://evil.com/x</loc></url></urlset>',
    ],
    'https://example.com/child_b.xml' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'application/xml',
        'content' => '<?xml version="1.0"?><urlset><url><loc>https://example.com/b1</loc></url><url><loc>https://example.com/a1</loc></url></urlset>',
    ],
];
$recUrls = discoverSitemap('p_rec', 'https://example.com/', baseOpts($recRoutes, $recLog));
$childAFetches = count(array_filter($recLog, function ($u) { return $u === 'https://example.com/child_a.xml'; }));
assertTest(
    'Recursive: nested indexes, cycle guard, failing child preservation, duplicate child dedup',
    $recUrls === ['https://example.com/b1', 'https://example.com/a1'] && $childAFetches === 1,
    json_encode($recUrls) . ' fetches=' . $childAFetches
);

// ── 6. RSS & Atom Feed Parsing ───────────────────────────────────────────────

$rssXml = '<?xml version="1.0"?><rss version="2.0"><channel>
    <item><link>https://example.com/blog/post-1?utm_source=rss</link></item>
    <item><link>https://example.com/blog/post-1</link></item>
    <item><link>https://external.org/offsite</link></item>
    <item><link>https://example.com/blog/post-2</link></item>
    <item><link>https://example.com/blog/post-3</link></item>
</channel></rss>';
$rssUrls = parseFeedUrls($rssXml, 'https://example.com/feed', 'https://example.com/', [
    'max_feed_entries' => 4,
]);
assertTest(
    'RSS: extracts normalized in-scope URLs, deduplicates, filters external, enforces entry limit',
    $rssUrls === ['https://example.com/blog/post-1', 'https://example.com/blog/post-2'],
    json_encode($rssUrls)
);

$atomXml = '<?xml version="1.0" encoding="UTF-8"?>
<feed xmlns="http://www.w3.org/2005/Atom">
    <entry><link rel="self" href="https://example.com/self-only"/><link rel="alternate" href="https://example.com/atom-1"/></entry>
    <entry><link href="https://example.com/atom-2"/></entry>
    <entry><link href="https://outside.net/bad"/></entry>
</feed>';
$atomUrls = parseFeedUrls($atomXml, 'https://example.com/atom.xml', 'https://example.com/');
assertTest(
    'Atom: extracts alternate links, skips external URLs',
    $atomUrls === ['https://example.com/atom-1', 'https://example.com/atom-2'],
    json_encode($atomUrls)
);

assertTest('Feed: malformed XML handled gracefully', parseFeedUrls('<rss><broken', 'https://example.com/feed', 'https://example.com/') === []);

// ── 7. Full Integrated Discovery Pipeline ────────────────────────────────────

// 7a. No sitemap -> supplementary RSS + crawl fallback combined & deduplicated, binary skipped
$intRoutes = [
    'https://example.com/' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'text/html',
        'content' => '<!doctype html><html><head>
            <link rel="alternate" type="application/rss+xml" href="/custom-feed.xml">
            </head><body>
            <a href="/about">About</a>
            <a href="/blog/post-1">Post 1</a>
            <a href="/files/archive.zip">Zip</a>
            <a href="https://other.com/out">External</a>
            </body></html>',
    ],
    'https://example.com/about' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'text/html',
        'content' => '<html><body><a href="/contact">Contact</a></body></html>',
    ],
    'https://example.com/contact' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'text/html',
        'content' => '<html><body>Contact</body></html>',
    ],
    'https://example.com/blog/post-1' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'text/html',
        'content' => '<html><body>Post 1</body></html>',
    ],
    'https://example.com/custom-feed.xml' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'application/rss+xml',
        'content' => '<?xml version="1.0"?><rss version="2.0"><channel>
            <item><link>https://example.com/blog/post-1#top</link></item>
            <item><link>https://example.com/blog/post-2</link></item>
        </channel></rss>',
    ],
];
$crawlTriggered = false;
$intRes = discoverWebsiteUrls('p_int', 'https://example.com/', baseOpts($intRoutes, $dummyLog, [
    'on_crawl_start' => function () use (&$crawlTriggered) {
        $crawlTriggered = true;
    },
]));
$expectedInt = [
    'https://example.com/blog/post-1',
    'https://example.com/blog/post-2',
    'https://example.com/',
    'https://example.com/about',
    'https://example.com/contact',
];
assertTest(
    'Integration: feeds + crawl fallback combined & deduplicated, binary/external excluded, sitemap_generated=true',
    $crawlTriggered === true
    && $intRes['sitemap_used'] === false
    && $intRes['sitemap_generated'] === true
    && $intRes['urls'] === $expectedInt,
    json_encode($intRes)
);

// 7b. Sufficient sitemap (>= min_discovery_urls) skips feed & crawl overhead
$fullSitemapLog = [];
$fullSitemapRoutes = [
    'https://example.com/robots.txt' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'text/plain',
        'content' => "Sitemap: https://example.com/main-sitemap.xml\n",
    ],
    'https://example.com/main-sitemap.xml' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'application/xml',
        'content' => '<?xml version="1.0"?><urlset>
            <url><loc>https://example.com/1</loc></url>
            <url><loc>https://example.com/2</loc></url>
            <url><loc>https://example.com/3</loc></url>
            <url><loc>https://example.com/4</loc></url>
            <url><loc>https://example.com/5</loc></url>
        </urlset>',
    ],
];
$fullRes = discoverWebsiteUrls('p_full', 'https://example.com/', baseOpts($fullSitemapRoutes, $fullSitemapLog));
assertTest(
    'Integration: sufficient sitemap skips feed and crawl requests',
    $fullRes['sitemap_used'] === true
    && $fullRes['sitemap_generated'] === false
    && count($fullRes['urls']) === 5
    // Checkpoint 10: 1 initial canonical entry check + 2 sitemap requests (robots.txt + sitemap.xml); no feed/crawl requests.
    && count($fullSitemapLog) === 3
    && !in_array('https://example.com/feed', $fullSitemapLog, true),
    json_encode($fullSitemapLog)
);

// 7c. Custom project sitemap_url option honored & max_urls cap enforced
$customSitemapRes = discoverWebsiteUrls('p_custom_sm', 'https://example.com/', baseOpts([
    'https://example.com/special/map.xml' => [
        'ok' => true,
        'code' => 200,
        'content_type' => 'application/xml',
        'content' => '<?xml version="1.0"?><urlset>'
            . '<url><loc>https://example.com/s1</loc></url>'
            . '<url><loc>https://example.com/s2</loc></url>'
            . '<url><loc>https://example.com/s3</loc></url>'
            . '<url><loc>https://example.com/s4</loc></url>'
            . '<url><loc>https://example.com/s5</loc></url>'
            . '<url><loc>https://example.com/s6</loc></url>'
            . '</urlset>',
    ],
], $customLog, [
    'sitemap_url' => 'https://example.com/special/map.xml',
    'max_urls' => 5,
]));
assertTest(
    'Integration: explicit project sitemap_url used and max_urls cap enforced',
    $customSitemapRes['sitemap_used'] === true && count($customSitemapRes['urls']) === 5,
    json_encode($customSitemapRes)
);

// ── 8. Checkpoint 10: Safe Canonical Entry URL Resolution Tests ──────────────

// 8a. www -> apex canonical redirect + sitemap index with apex child URLs
$wwwToApexLog = [];
$wwwToApexRes = discoverWebsiteUrls('p_w2a', 'https://www.stelatest.com/', baseOpts([
    'https://www.stelatest.com/' => [
        'ok' => true, 'code' => 301, 'content_type' => 'text/html',
        'location' => 'https://stelatest.com/',
    ],
    'https://stelatest.com/' => [
        'ok' => true, 'code' => 200, 'content_type' => 'text/html',
        'content' => '<html><body><a href="/about">About</a></body></html>',
    ],
    'https://stelatest.com/robots.txt' => [
        'ok' => true, 'code' => 200, 'content_type' => 'text/plain',
        'content' => "Sitemap: https://stelatest.com/sitemap_index.xml\n",
    ],
    'https://stelatest.com/sitemap_index.xml' => [
        'ok' => true, 'code' => 200, 'content_type' => 'application/xml',
        'content' => '<?xml version="1.0"?><sitemapindex><sitemap><loc>https://stelatest.com/post-sitemap.xml</loc></sitemap></sitemapindex>',
    ],
    'https://stelatest.com/post-sitemap.xml' => [
        'ok' => true, 'code' => 200, 'content_type' => 'application/xml',
        'content' => '<?xml version="1.0"?><urlset>'
            . '<url><loc>https://stelatest.com/p1</loc></url>'
            . '<url><loc>https://stelatest.com/p2</loc></url>'
            . '<url><loc>https://stelatest.com/p3</loc></url>'
            . '<url><loc>https://stelatest.com/p4</loc></url>'
            . '<url><loc>https://stelatest.com/p5</loc></url>'
            . '<url><loc>https://evil-outside.com/spam</loc></url>'
            . '</urlset>',
    ],
], $wwwToApexLog));
assertTest(
    'Canonical www -> apex: resolves canonical_url, parses apex child sitemap, rejects unrelated external URL',
    ($wwwToApexRes['canonical_url'] ?? null) === 'https://stelatest.com/'
    && $wwwToApexRes['sitemap_used'] === true
    && count($wwwToApexRes['urls']) === 5
    && !in_array('https://evil-outside.com/spam', $wwwToApexRes['urls'], true),
    json_encode($wwwToApexRes)
);

// 8b. apex -> www canonical redirect + fallback crawl reuses homepage response without duplicate fetch
$apexToWwwLog = [];
$apexToWwwRes = discoverWebsiteUrls('p_a2w', 'https://apextest.com/', baseOpts([
    'https://apextest.com/' => [
        'ok' => true, 'code' => 301, 'content_type' => 'text/html',
        'location' => 'https://www.apextest.com/',
    ],
    'https://www.apextest.com/' => [
        'ok' => true, 'code' => 200, 'content_type' => 'text/html',
        'content' => '<html><body><a href="/pricing">Pricing</a><a href="https://other-domain.com/out">Out</a></body></html>',
    ],
    'https://www.apextest.com/pricing' => [
        'ok' => true, 'code' => 200, 'content_type' => 'text/html',
        'content' => '<html><body><h1>Pricing</h1></body></html>',
    ],
], $apexToWwwLog));
$homepageFetches = array_values(array_filter($apexToWwwLog, function ($u) {
    return $u === 'https://www.apextest.com/';
}));
assertTest(
    'Canonical apex -> www: fallback crawl uses canonical URL, queues pages, rejects unrelated host, and reuses homepage response',
    ($apexToWwwRes['canonical_url'] ?? null) === 'https://www.apextest.com/'
    && $apexToWwwRes['sitemap_generated'] === true
    && in_array('https://www.apextest.com/', $apexToWwwRes['urls'], true)
    && in_array('https://www.apextest.com/pricing', $apexToWwwRes['urls'], true)
    && !in_array('https://other-domain.com/out', $apexToWwwRes['urls'], true)
    && count($homepageFetches) === 1,
    json_encode(['res' => $apexToWwwRes, 'log' => $apexToWwwLog])
);

// 8c. No redirect & same-host path redirect
$samePathRes = discoverWebsiteUrls('p_path', 'https://pathtest.com/', baseOpts([
    'https://pathtest.com/' => [
        'ok' => true, 'code' => 302, 'content_type' => 'text/html',
        'location' => 'https://pathtest.com/en/',
    ],
    'https://pathtest.com/en/' => [
        'ok' => true, 'code' => 200, 'content_type' => 'text/html',
        'content' => '<html><body><a href="/en/contact">Contact</a></body></html>',
    ],
    'https://pathtest.com/en/contact' => [
        'ok' => true, 'code' => 200, 'content_type' => 'text/html',
        'content' => '<html><body>Contact</body></html>',
    ],
], $pathLog));
assertTest(
    'Canonical same-host path redirect: resolves to /en/ and crawls /en/contact',
    ($samePathRes['canonical_url'] ?? null) === 'https://pathtest.com/en/'
    && in_array('https://pathtest.com/en/', $samePathRes['urls'], true)
    && in_array('https://pathtest.com/en/contact', $samePathRes['urls'], true),
    json_encode($samePathRes)
);

// 8d. Redirect loop, excessive chain, and invalid redirect destination rejected
$loopRes = discoverWebsiteUrls('p_loop', 'https://www.looptest.com/', baseOpts([
    'https://www.looptest.com/' => ['ok' => true, 'code' => 301, 'content_type' => 'text/html', 'location' => 'https://looptest.com/'],
    'https://looptest.com/' => ['ok' => true, 'code' => 302, 'content_type' => 'text/html', 'location' => 'https://www.looptest.com/'],
], $loopLog));
assertTest('Canonical security: redirect loop rejected cleanly', empty($loopRes['urls']) && $loopRes['canonical_url'] === null);

$chainRes = discoverWebsiteUrls('p_chain', 'https://www.chaintest.com/', baseOpts([
    'https://www.chaintest.com/' => ['ok' => true, 'code' => 301, 'content_type' => 'text/html', 'location' => 'https://chaintest.com/1'],
    'https://chaintest.com/1' => ['ok' => true, 'code' => 301, 'content_type' => 'text/html', 'location' => 'https://chaintest.com/2'],
    'https://chaintest.com/2' => ['ok' => true, 'code' => 301, 'content_type' => 'text/html', 'location' => 'https://chaintest.com/3'],
    'https://chaintest.com/3' => ['ok' => true, 'code' => 200, 'content_type' => 'text/html', 'content' => 'ok'],
], $chainLog, ['max_redirects' => 2]));
assertTest('Canonical security: excessive redirect chain rejected at max_redirects=2', empty($chainRes['urls']) && $chainRes['canonical_url'] === null);

$invalidRedirRes = discoverWebsiteUrls('p_invredir', 'https://www.invredir.com/', baseOpts([
    'https://www.invredir.com/' => ['ok' => true, 'code' => 301, 'content_type' => 'text/html', 'location' => 'javascript:alert(1)'],
], $invLog));
assertTest('Canonical security: invalid redirect location rejected', empty($invalidRedirRes['urls']) && $invalidRedirRes['canonical_url'] === null);

// 8e. Security: unsafe redirect targets must be rejected before fetching target
$unsafeTargets = [
    'unrelated external host' => 'https://unrelated-evil.com/',
    'localhost' => 'https://localhost/',
    'private IPv4' => 'https://10.0.0.5/',
    'private IPv6' => 'https://[fc00::1]/',
    'link-local IPv4' => 'https://169.254.169.254/latest/meta-data/',
    'unsafe/different port' => 'https://stelatest.com:8443/',
    'HTTPS -> HTTP downgrade' => 'http://stelatest.com/',
];
foreach ($unsafeTargets as $label => $badTarget) {
    $secLog = [];
    $secRes = discoverWebsiteUrls('p_sec_' . md5($label), 'https://www.stelatest.com/', baseOpts([
        'https://www.stelatest.com/' => [
            'ok' => true, 'code' => 301, 'content_type' => 'text/html',
            'location' => $badTarget,
        ],
        $badTarget => [
            'ok' => true, 'code' => 200, 'content_type' => 'text/html',
            'content' => '<html><body>SHOULD_NOT_BE_FETCHED</body></html>',
        ],
    ], $secLog));
    assertTest(
        "Canonical security: rejects redirect to {$label} without fetching target",
        empty($secRes['urls']) && $secRes['canonical_url'] === null && !in_array($badTarget, $secLog, true),
        json_encode(['res' => $secRes, 'log' => $secLog])
    );
}

$failed = 0;
foreach ($results as [$name, $ok, $detail]) {
    echo ($ok ? 'PASS' : 'FAIL') . " - {$name}" . ($detail ? " ({$detail})" : '') . "\n";
    if (!$ok) $failed++;
}
echo "\n" . count($results) . " tests; {$failed} failed.\n";
exit($failed ? 1 : 0);
