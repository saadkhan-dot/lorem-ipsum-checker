<?php
/**
 * Targeted tests for Crawl Fallback & Fetch Reliability (Phase 2, Checkpoint 2).
 * Uses mocked HTTP responses and injectable sleepers/resolvers for deterministic testing.
 */

require_once __DIR__ . '/../includes/checker_helper.php';

if (!function_exists('logMessage')) {
    function logMessage($projectId, $level, $message) {
        // Silent test logger
    }
}

$results = [];
function assertTest($name, $cond, $detail = '') {
    global $results;
    $results[] = [$name, (bool)$cond, $detail];
}

function testIpResolver($host) {
    return ['93.184.216.34'];
}

function makeConfig(array $crawlerOverrides = []) {
    return loadDiscoveryConfig([
        'crawler' => array_merge([
            'max_urls' => 50,
            'max_depth' => 2,
            'timeout' => 10,
            'max_retries' => 3,
            'retry_delay' => 2,
            'max_retry_after' => 15,
            'max_redirects' => 5,
            'js_shell_min_text_length' => 40,
        ], $crawlerOverrides),
    ]);
}

// ── 1. Crawler BFS Scope, Deduplication, Depth, and Page-Count Limits ────────

$crawlRoutes = [
    'https://example.com/' => [
        'ok' => true, 'code' => 200, 'content_type' => 'text/html',
        'content' => '<html><body>
            <a href="/d1-a">A</a>
            <a href="/d1-a#section">A dup</a>
            <a href="/d1-b?utm_source=x">B</a>
            <a href="https://external.org/out">External</a>
            <a href="">Empty</a>
            <a href="#">Hash</a>
            <a href="javascript:void(0)">JS</a>
            <a href="mailto:hi@example.com">Mail</a>
            <a href="/brochure.pdf">PDF</a>
            <a href="/extless-binary">Extless Binary</a>
        </body></html>',
    ],
    'https://example.com/d1-a' => [
        'ok' => true, 'code' => 200, 'content_type' => 'text/html',
        'content' => '<html><body><a href="/d2-a">D2</a></body></html>',
    ],
    'https://example.com/d1-b' => [
        'ok' => true, 'code' => 200, 'content_type' => 'text/html',
        'content' => '<html><body>D1 B</body></html>',
    ],
    'https://example.com/d2-a' => [
        'ok' => true, 'code' => 200, 'content_type' => 'text/html',
        'content' => '<html><body><a href="/d3-too-deep">D3</a></body></html>',
    ],
    'https://example.com/d3-too-deep' => [
        'ok' => true, 'code' => 200, 'content_type' => 'text/html',
        'content' => '<html><body>Too deep</body></html>',
    ],
    'https://example.com/extless-binary' => [
        'ok' => true, 'code' => 200, 'content_type' => 'application/pdf',
        'content' => '%PDF-1.4 fake pdf',
    ],
];

$crawlFetched = [];
$crawled = crawlToGenerateSitemap('c_bfs', 'https://example.com/', 10, [
    'max_depth' => 2,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(),
    'fetcher' => function ($url) use ($crawlRoutes, &$crawlFetched) {
        $crawlFetched[] = $url;
        return $crawlRoutes[$url] ?? ['ok' => false, 'code' => 404, 'content' => null, 'content_type' => 'text/html'];
    },
]);

assertTest(
    'Crawler: BFS enforces scope, dedup, depth=2, malformed links, and non-HTML/binary exclusion',
    $crawled === [
        'https://example.com/',
        'https://example.com/d1-a',
        'https://example.com/d1-b',
        'https://example.com/d2-a',
    ] && !in_array('https://example.com/d3-too-deep', $crawled, true)
      && !in_array('https://example.com/brochure.pdf', $crawlFetched, true),
    json_encode($crawled)
);

// Max URL cap
$cappedCrawl = crawlToGenerateSitemap('c_cap', 'https://example.com/', 2, [
    'max_depth' => 2,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(),
    'fetcher' => function ($url) use ($crawlRoutes) {
        return $crawlRoutes[$url] ?? ['ok' => false, 'code' => 404, 'content' => null, 'content_type' => 'text/html'];
    },
]);
assertTest('Crawler: max_urls limit enforced', count($cappedCrawl) === 2, json_encode($cappedCrawl));

// ── 2. Crawler Trap Protection ───────────────────────────────────────────────

$trapLinksHtml = '<html><body>'
    . '<a href="/2026/11/26/valid-blog-post">Valid Blog Post</a>'
    . '<a href="/product?id=1">P1</a><a href="/product?id=2">P2</a><a href="/product?id=3">P3</a>'
    . '<a href="/product?id=4">P4</a><a href="/product?id=5">P5</a><a href="/product?id=6">P6 cap</a>'
    . '<a href="/calendar/2026/11">Cal Trap</a>'
    . '<a href="/page/2">Page 2 ok</a><a href="/page/99">Page 99 trap</a>'
    . '<a href="/post?replytocom=42">Reply trap</a>'
    . '<a href="/a/a/a/loop">Repeated segment</a>'
    . '<a href="/filter?a=1&b=2&c=3&d=4&e=5">Too many params</a>'
    . '</body></html>';

$trapUrls = crawlToGenerateSitemap('c_traps', 'https://example.com/', 50, [
    'max_depth' => 1,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(),
    'fetcher' => function ($url) use ($trapLinksHtml) {
        if ($url === 'https://example.com/') {
            return ['ok' => true, 'code' => 200, 'content_type' => 'text/html', 'content' => $trapLinksHtml];
        }
        return ['ok' => true, 'code' => 200, 'content_type' => 'text/html', 'content' => '<html><body>OK</body></html>'];
    },
]);

assertTest(
    'Crawler traps: blocks calendar, deep pagination, replytocom, repeated segments, >4 params, >5 query variants while keeping valid posts/pages',
    in_array('https://example.com/2026/11/26/valid-blog-post', $trapUrls, true)
    && in_array('https://example.com/page/2', $trapUrls, true)
    && in_array('https://example.com/product?id=1', $trapUrls, true)
    && in_array('https://example.com/product?id=5', $trapUrls, true)
    && !in_array('https://example.com/product?id=6', $trapUrls, true)
    && !in_array('https://example.com/calendar/2026/11', $trapUrls, true)
    && !in_array('https://example.com/page/99', $trapUrls, true)
    && !in_array('https://example.com/post?replytocom=42', $trapUrls, true)
    && !in_array('https://example.com/a/a/a/loop', $trapUrls, true)
    && !in_array('https://example.com/filter?a=1&b=2&c=3&d=4&e=5', $trapUrls, true),
    json_encode($trapUrls)
);

// ── 3. Retry Behavior: Transient vs Permanent Failures ───────────────────────

// 3a. Transient 502 -> 503 -> 200 succeeds on attempt 3
$attempts5xx = 0;
$sleeps5xx = [];
$resTransient = fetchPageContent('https://example.com/flaky', 3, [
    'skip_politeness' => true,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(['retry_delay' => 2]),
    'sleeper' => function ($s) use (&$sleeps5xx) { $sleeps5xx[] = (int)round($s); },
    'fetcher' => function () use (&$attempts5xx) {
        $attempts5xx++;
        if ($attempts5xx === 1) return ['code' => 502, 'content' => 'Bad Gateway'];
        if ($attempts5xx === 2) return ['code' => 503, 'content' => 'Unavailable', 'retry_after' => 4];
        return ['code' => 200, 'content_type' => 'text/html', 'content' => '<html><body><p>Recovered page content with plenty of text.</p></body></html>'];
    },
]);
assertTest(
    'Fetch: transient 502/503 retries and succeeds on attempt 3 honoring 503 Retry-After=4',
    $attempts5xx === 3 && isset($resTransient['content']) && $sleeps5xx === [2, 4],
    json_encode(['attempts' => $attempts5xx, 'sleeps' => $sleeps5xx])
);

// 3b. Permanent failures (404, 403, 401, Cloudflare challenge) do NOT retry
foreach ([404, 401, 403] as $permCode) {
    $permAttempts = 0;
    $permRes = fetchPageContent("https://example.com/perm-{$permCode}", 3, [
        'skip_politeness' => true,
        'ip_resolver' => 'testIpResolver',
        'config' => makeConfig(),
        'sleeper' => function () {},
        'fetcher' => function () use (&$permAttempts, $permCode) {
            $permAttempts++;
            return ['code' => $permCode, 'content' => 'Forbidden or Missing'];
        },
    ]);
    assertTest(
        "Fetch: HTTP {$permCode} does not retry (attempts=1)",
        $permAttempts === 1 && isset($permRes['error']) && ($permRes['code'] ?? 0) === $permCode,
        "attempts={$permAttempts}"
    );
}

$cfAttempts = 0;
$cfRes = fetchPageContent('https://example.com/cf-gated', 3, [
    'skip_politeness' => true,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(),
    'sleeper' => function () {},
    'fetcher' => function () use (&$cfAttempts) {
        $cfAttempts++;
        return ['code' => 403, 'content' => '<title>Attention Required! | Cloudflare</title>cf-turnstile'];
    },
]);
assertTest(
    'Fetch: Cloudflare challenge fails immediately without wasteful retries',
    $cfAttempts === 1 && ($cfRes['error_type'] ?? null) === 'cloudflare_blocked'
);

// 3c. HTTP 429 bounded Retry-After (huge Retry-After=3600 clamped to max_retry_after=15)
$rlAttempts = 0;
$rlSleeps = [];
$rlRes = fetchPageContent('https://example.com/rate-limit', 3, [
    'skip_politeness' => true,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(['max_retry_after' => 15]),
    'sleeper' => function ($s) use (&$rlSleeps) { $rlSleeps[] = (int)round($s); },
    'fetcher' => function () use (&$rlAttempts) {
        $rlAttempts++;
        return ['code' => 429, 'retry_after' => 3600, 'content' => 'Too Many Requests'];
    },
]);
assertTest(
    'Fetch: 429 clamps Retry-After=3600 to max_retry_after=15 across bounded retries',
    $rlAttempts === 3 && ($rlRes['error_type'] ?? null) === 'rate_limited' && $rlSleeps === [15, 15],
    json_encode(['sleeps' => $rlSleeps, 'res' => $rlRes])
);

// 3d. Timeout and connection failures exhaust retries cleanly
$toAttempts = 0;
$toRes = fetchPageContent('https://example.com/slow', 2, [
    'skip_politeness' => true,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(),
    'sleeper' => function () {},
    'fetcher' => function () use (&$toAttempts) {
        $toAttempts++;
        return ['curl_error' => 'Operation timed out after 10000 milliseconds'];
    },
]);
assertTest('Fetch: timeout retries 2 times and classifies error_type=timeout', $toAttempts === 2 && ($toRes['error_type'] ?? null) === 'timeout');

$connAttempts = 0;
$connRes = fetchPageContent('https://example.com/down', 2, [
    'skip_politeness' => true,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(),
    'sleeper' => function () {},
    'fetcher' => function () use (&$connAttempts) {
        $connAttempts++;
        return ['curl_error' => 'Could not resolve host: example.com'];
    },
]);
assertTest('Fetch: connection/DNS failure retries and classifies error_type=curl_error', $connAttempts === 2 && ($connRes['error_type'] ?? null) === 'curl_error');

// ── 4. Redirect Safety, Loops, and Max Hops ──────────────────────────────────

// 4a. Redirect loop A -> B -> A
$loopAttempts = 0;
$loopRes = fetchPageContent('https://example.com/a', 3, [
    'skip_politeness' => true,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(),
    'fetcher' => function ($url) use (&$loopAttempts) {
        $loopAttempts++;
        if ($url === 'https://example.com/a') return ['code' => 302, 'location' => 'https://example.com/b'];
        return ['code' => 302, 'location' => 'https://example.com/a'];
    },
]);
assertTest('Redirect: loop A->B->A detected immediately without retrying', $loopAttempts === 2 && ($loopRes['error_type'] ?? null) === 'redirect_loop');

// 4b. Redirect to private/loopback IP blocked
$ssrfRedirRes = fetchPageContent('https://example.com/redir-internal', 3, [
    'skip_politeness' => true,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(),
    'fetcher' => function ($url) {
        return ['code' => 302, 'location' => 'http://127.0.0.1/admin'];
    },
]);
assertTest('Redirect: SSRF redirect to 127.0.0.1 blocked cleanly', ($ssrfRedirRes['error_type'] ?? null) === 'unsafe_url', json_encode($ssrfRedirRes));

// 4c. Excessive redirects > max_redirects
$hopCount = 0;
$maxRedirRes = fetchPageContent('https://example.com/hop-0', 3, [
    'skip_politeness' => true,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(['max_redirects' => 2]),
    'fetcher' => function ($url) use (&$hopCount) {
        $hopCount++;
        return ['code' => 302, 'location' => "https://example.com/hop-{$hopCount}"];
    },
]);
assertTest('Redirect: excessive hops stopped at max_redirects=2', ($maxRedirRes['error_type'] ?? null) === 'too_many_redirects');

// ── 5. Empty Responses, Non-HTML, and JS-Shell Detection ─────────────────────

$emptyRes = fetchPageContent('https://example.com/empty', 2, [
    'skip_politeness' => true,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(),
    'sleeper' => function () {},
    'fetcher' => function () {
        return ['code' => 200, 'content_type' => 'text/html', 'content' => "   \n  "];
    },
]);
assertTest('Empty response: HTTP 200 empty body returns empty_response error', ($emptyRes['error_type'] ?? null) === 'empty_response');

$pdfRes = fetchPageContent('https://example.com/download', 2, [
    'skip_politeness' => true,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(),
    'fetcher' => function () {
        return ['code' => 200, 'content_type' => 'application/pdf', 'content' => '%PDF-1.5 ...'];
    },
]);
assertTest('Non-HTML: PDF content-type is skipped cleanly', !empty($pdfRes['skipped']) && !isset($pdfRes['error']));

// JS-rendered SPA shells
$reactShell = '<!doctype html><html><head><title>React App</title></head><body><div id="root"></div><script type="module" src="/assets/app.js"></script></body></html>';
$noscriptShell = '<!doctype html><html><head><title>Portal</title></head><body><noscript>You need to enable JavaScript to run this app.</noscript><div id="app"></div><script src="/main.js"></script></body></html>';
$scriptEmptyBody = '<html><head><title>App</title></head><body><!-- boot --><script src="/bundle.js"></script></body></html>';

assertTest('JS-shell: React empty #root + script detected', detectJsRenderedShell($reactShell)['is_js_shell'] === true);
assertTest('JS-shell: noscript JS-required + script detected', detectJsRenderedShell($noscriptShell)['is_js_shell'] === true);
assertTest('JS-shell: zero visible body text + script detected', detectJsRenderedShell($scriptEmptyBody)['is_js_shell'] === true);

$jsFetchRes = fetchPageContent('https://example.com/spa', 2, [
    'skip_politeness' => true,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(),
    'fetcher' => function () use ($reactShell) {
        return ['code' => 200, 'content_type' => 'text/html', 'content' => $reactShell];
    },
]);
assertTest('Fetch: classifies SPA shell with js_shell=true without error', !empty($jsFetchRes['js_shell']) && !isset($jsFetchRes['error']));

// Small legitimate HTML pages must NOT be falsely flagged
$smallStatic = '<html><body><p>Coming soon.</p></body></html>';
$smallWithAnalytics = '<html><body><h1>Contact Us</h1><p>Call 555-0199 or email support@example.com.</p><script src="/ga.js"></script></body></html>';
$ssrNextPage = '<html><body><div id="__next"><h1>Acme Docs</h1><p>Server rendered documentation overview for our users.</p></div><script src="/_next/static/chunk.js"></script></body></html>';

assertTest('Small valid HTML: tiny static page without scripts NOT flagged', detectJsRenderedShell($smallStatic)['is_js_shell'] === false);
assertTest('Small valid HTML: small page with analytics script NOT flagged', detectJsRenderedShell($smallWithAnalytics)['is_js_shell'] === false);
assertTest('Small valid HTML: Next.js SSR page with content NOT flagged', detectJsRenderedShell($ssrNextPage)['is_js_shell'] === false);

// ── 6. Pause / Cancel Responsiveness During Retry Delays ─────────────────────

$abortCheckCount = 0;
$startTs = microtime(true);
$abortRes = fetchPageContent('https://example.com/abort-retry', 3, [
    'skip_politeness' => true,
    'ip_resolver' => 'testIpResolver',
    'config' => makeConfig(['retry_delay' => 10, 'max_retry_after' => 20]),
    'should_abort' => function () use (&$abortCheckCount) {
        $abortCheckCount++;
        // Abort immediately after first attempt fails and enters delay slice
        return $abortCheckCount >= 2 ? 'abort' : 'ok';
    },
    'fetcher' => function () {
        return ['code' => 503, 'content' => 'Unavailable'];
    },
]);
$elapsed = microtime(true) - $startTs;
assertTest(
    'Abort responsiveness: retry delay aborts immediately (< 0.5s) when pause/cancel triggers',
    ($abortRes['error_type'] ?? null) === 'aborted' && $elapsed < 0.5,
    sprintf('elapsed=%.3fs, type=%s', $elapsed, $abortRes['error_type'] ?? 'none')
);

// ── 7. Continuing Remaining URLs When Individual Pages Fail ──────────────────

$batchUrls = [
    'https://example.com/broken-404',
    'https://example.com/good-clean',
    'https://example.com/good-lorem',
];
$batchOutcomes = [];
foreach ($batchUrls as $u) {
    $r = fetchPageContent($u, 2, [
        'skip_politeness' => true,
        'ip_resolver' => 'testIpResolver',
        'config' => makeConfig(),
        'fetcher' => function ($url) {
            if ($url === 'https://example.com/broken-404') return ['code' => 404, 'content' => 'Not found'];
            if ($url === 'https://example.com/good-clean') return ['code' => 200, 'content_type' => 'text/html', 'content' => '<html><body><p>Real product copy here.</p></body></html>'];
            return ['code' => 200, 'content_type' => 'text/html', 'content' => '<html><body><p>Lorem ipsum dolor sit amet</p></body></html>'];
        },
    ]);
    $batchOutcomes[$u] = isset($r['error']) ? 'error' : (detectLoremIpsum($r['content'])['found'] ? 'lorem' : 'clean');
}
assertTest(
    'Worker resilience: continues checking remaining pages after individual 404 failure',
    $batchOutcomes === [
        'https://example.com/broken-404' => 'error',
        'https://example.com/good-clean' => 'clean',
        'https://example.com/good-lorem' => 'lorem',
    ],
    json_encode($batchOutcomes)
);

$failed = 0;
foreach ($results as [$name, $ok, $detail]) {
    echo ($ok ? 'PASS' : 'FAIL') . " - {$name}" . ($detail ? " ({$detail})" : '') . "\n";
    if (!$ok) $failed++;
}
echo "\n" . count($results) . " tests; {$failed} failed.\n";
exit($failed ? 1 : 0);
