<?php
/**
 * Targeted tests for Bounded Concurrent Page Fetching (Phase 3, Checkpoint 1).
 * Covers global/per-host bounds, config clamping, deduplication, out-of-order completion,
 * non-blocking retry queues, pause/resume/cancel handling, handle cleanup, and serialized persistence.
 */

require_once __DIR__ . '/../includes/storage_helper.php';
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

function baseConcOpts(array $extra = []) {
    return array_merge([
        'ip_resolver' => 'testIpResolver',
        'skip_politeness' => true,
        'scheduler_poll_ms' => 10,
        'retry_delay_scale' => 0.02, // 2s -> 40ms in unit tests
    ], $extra);
}

// ── 1. Concurrency Config Bounds Clamping ────────────────────────────────────

$cfgOver = loadDiscoveryConfig([
    'crawler' => ['concurrency' => 99, 'per_host_concurrency' => 50, 'scheduler_poll_ms' => 1],
]);
$cfgUnder = loadDiscoveryConfig([
    'crawler' => ['concurrency' => 0, 'per_host_concurrency' => -5, 'scheduler_poll_ms' => 9999],
]);
assertTest(
    'Config bounds: concurrency clamped [1..10], per_host_concurrency clamped [1..3], poll clamped [10..500]',
    $cfgOver['concurrency'] === 10
    && $cfgOver['per_host_concurrency'] === 3
    && $cfgOver['scheduler_poll_ms'] === 10
    && $cfgUnder['concurrency'] === 1
    && $cfgUnder['per_host_concurrency'] === 1
    && $cfgUnder['scheduler_poll_ms'] === 500
);

// ── 2. Global Concurrency Limit & Multi-Host Scheduling ──────────────────────

$multiHostUrls = [
    'https://h1.example/p1', 'https://h2.example/p1', 'https://h3.example/p1',
    'https://h4.example/p1', 'https://h5.example/p1', 'https://h6.example/p1',
];
$resGlobal = fetchPagesConcurrent($multiHostUrls, baseConcOpts([
    'concurrency' => 3,
    'per_host_concurrency' => 2,
    'async_fetcher' => function ($url) {
        return ['code' => 200, 'content_type' => 'text/html', 'content' => '<html><body><p>Clean page text here.</p></body></html>', 'delay_ms' => 45];
    },
]));
assertTest(
    'Global limit: 6 hosts with concurrency=3 caps peak_active at 3 (and > 1)',
    $resGlobal['aborted'] === false
    && $resGlobal['stats']['completed_urls'] === 6
    && $resGlobal['stats']['peak_active'] === 3,
    json_encode($resGlobal['stats'])
);

// ── 3. Per-Host Concurrency Limit & Non-Blocking Multi-Host Progress ─────────

$sameHostUrls = [
    'https://single.example/1',
    'https://single.example/2',
    'https://single.example/3',
    'https://single.example/4',
    'https://other.example/1',
];
$completionOrderHost = [];
$resPerHost = fetchPagesConcurrent($sameHostUrls, baseConcOpts([
    'concurrency' => 5,
    'per_host_concurrency' => 2,
    'async_fetcher' => function ($url) {
        $delay = strpos($url, 'other.example') !== false ? 15 : 40;
        return ['code' => 200, 'content_type' => 'text/html', 'content' => '<html><body><p>Valid content.</p></body></html>', 'delay_ms' => $delay];
    },
    'on_result' => function ($url) use (&$completionOrderHost) {
        $completionOrderHost[] = $url;
    },
]));
assertTest(
    'Per-host limit: single.example capped at 2 while other.example runs concurrently and finishes first',
    ($resPerHost['stats']['peak_per_host']['single.example'] ?? 0) === 2
    && ($resPerHost['stats']['peak_active'] ?? 0) === 3
    && $completionOrderHost[0] === 'https://other.example/1',
    json_encode(['stats' => $resPerHost['stats'], 'order' => $completionOrderHost])
);

// ── 4. URL Deduplication & No Simultaneous Duplicate Active Attempts ─────────

$dupUrls = [
    'https://dup.example/page',
    'https://DUP.example/page#section',
    'https://dup.example/page?utm_source=ad',
    'https://dup.example/other',
];
$seenStarts = [];
$resDup = fetchPagesConcurrent($dupUrls, baseConcOpts([
    'async_fetcher' => function ($url) use (&$seenStarts) {
        $seenStarts[] = $url;
        return ['code' => 200, 'content_type' => 'text/html', 'content' => '<html><body><p>Page text.</p></body></html>', 'delay_ms' => 15];
    },
]));
assertTest(
    'Deduplication: fragment/casing/utm variants deduplicated to 2 unique fetches',
    $resDup['stats']['total_urls'] === 2
    && $resDup['stats']['completed_urls'] === 2
    && count($seenStarts) === 2,
    json_encode($seenStarts)
);

// ── 5. Out-of-Order Completion & Accurate URL-to-Result Association ──────────

$oooUrls = [
    'https://ooo.example/slow-lorem',
    'https://ooo.example/fast-clean',
    'https://ooo.example/mid-404',
];
$oooCompletionOrder = [];
$resOoo = fetchPagesConcurrent($oooUrls, baseConcOpts([
    'concurrency' => 3,
    'per_host_concurrency' => 3,
    'async_fetcher' => function ($url) {
        if ($url === 'https://ooo.example/slow-lorem') {
            return ['code' => 200, 'content_type' => 'text/html', 'content' => '<html><body><p>Lorem ipsum dolor sit amet</p></body></html>', 'delay_ms' => 80];
        }
        if ($url === 'https://ooo.example/mid-404') {
            return ['code' => 404, 'content' => 'Not Found', 'delay_ms' => 35];
        }
        return ['code' => 200, 'content_type' => 'text/html', 'content' => '<html><body><p>Clean normal content.</p></body></html>', 'delay_ms' => 10];
    },
    'on_result' => function ($url) use (&$oooCompletionOrder) {
        $oooCompletionOrder[] = $url;
    },
]));
assertTest(
    'Out-of-order completion: fast finishes first, slow finishes last, yet every URL matches its exact payload in deterministic order',
    $oooCompletionOrder === [
        'https://ooo.example/fast-clean',
        'https://ooo.example/mid-404',
        'https://ooo.example/slow-lorem',
    ]
    && $resOoo['results'][0]['url'] === 'https://ooo.example/slow-lorem'
    && detectLoremIpsum($resOoo['results'][0]['result']['content'])['found'] === true
    && $resOoo['results'][1]['url'] === 'https://ooo.example/fast-clean'
    && detectLoremIpsum($resOoo['results'][1]['result']['content'])['found'] === false
    && $resOoo['results'][2]['url'] === 'https://ooo.example/mid-404'
    && ($resOoo['results'][2]['result']['code'] ?? 0) === 404,
    json_encode($oooCompletionOrder)
);

// ── 6. Non-Blocking Delayed Retry Queue & Retry Concurrency Bounds ───────────

$retryUrls = [
    'https://retry.example/flaky',
    'https://retry.example/healthy-fast',
    'https://retry.example/healthy-2',
];
$retryOrder = [];
$activeSnapshotOverlap = false;
$activeForUrl = [];
$resRetry = fetchPagesConcurrent($retryUrls, baseConcOpts([
    'concurrency' => 3,
    'per_host_concurrency' => 2,
    'max_retries' => 3,
    'retry_delay' => 3,
    'retry_delay_scale' => 0.03, // 90ms delayed retry
    'async_fetcher' => function ($url, $attempt) use (&$activeForUrl, &$activeSnapshotOverlap) {
        if (!empty($activeForUrl[$url])) {
            $activeSnapshotOverlap = true;
        }
        $activeForUrl[$url] = true;
        if ($url === 'https://retry.example/flaky' && $attempt === 1) {
            return ['code' => 503, 'content' => 'Busy', 'delay_ms' => 10];
        }
        return ['code' => 200, 'content_type' => 'text/html', 'content' => '<html><body><p>OK page.</p></body></html>', 'delay_ms' => 15];
    },
    'on_tick' => function ($stats, $handles) use (&$activeForUrl) {
        $present = [];
        foreach ($handles as $h) {
            $present[$h['url']] = true;
        }
        foreach (array_keys($activeForUrl) as $u) {
            if (!isset($present[$u])) {
                unset($activeForUrl[$u]);
            }
        }
    },
    'on_result' => function ($url) use (&$retryOrder) {
        $retryOrder[] = $url;
    },
]));
assertTest(
    'Retries: non-blocking retry lets healthy URLs finish first, counts completed_urls=3 and retry_attempts=1, respects per_host<=2, and never overlaps same URL',
    $retryOrder[0] !== 'https://retry.example/flaky'
    && $retryOrder[count($retryOrder) - 1] === 'https://retry.example/flaky'
    && $resRetry['stats']['completed_urls'] === 3
    && $resRetry['stats']['retry_attempts'] === 1
    && ($resRetry['stats']['peak_per_host']['retry.example'] ?? 0) <= 2
    && $activeSnapshotOverlap === false,
    json_encode(['order' => $retryOrder, 'stats' => $resRetry['stats']])
);

// ── 7. Pause & Resume During Active Requests ─────────────────────────────────

$pauseUrls = [
    'https://pause.example/1',
    'https://pause.example/2',
    'https://pause.example/3',
    'https://pause.example/4',
];
$pauseState = 'ok';
$pauseCompletedBeforeWait = 0;
$pauseWaitCalled = false;
$startedWhilePaused = 0;

$resPause = fetchPagesConcurrent($pauseUrls, baseConcOpts([
    'concurrency' => 2,
    'per_host_concurrency' => 2,
    'lifecycle_check' => function () use (&$pauseState) {
        return $pauseState;
    },
    'on_tick' => function ($stats) use (&$pauseState, &$pauseWaitCalled) {
        // Trigger external pause once batch 1 (2 active requests) is in flight
        if (!$pauseWaitCalled && $stats['active_requests'] === 2 && $stats['completed_urls'] === 0) {
            $pauseState = 'paused';
        }
    },
    'on_pause_wait' => function ($stats) use (&$pauseState, &$pauseWaitCalled, &$pauseCompletedBeforeWait) {
        $pauseWaitCalled = true;
        $pauseCompletedBeforeWait = $stats['completed_urls'];
        // Resume after pause wait
        $pauseState = 'ok';
        return 'resume';
    },
    'async_fetcher' => function ($url) use (&$pauseState, &$startedWhilePaused) {
        if ($pauseState === 'paused') {
            $startedWhilePaused++;
        }
        return ['code' => 200, 'content_type' => 'text/html', 'content' => '<html><body><p>Done.</p></body></html>', 'delay_ms' => 20];
    },
]));
assertTest(
    'Pause & resume: drains active batch, pauses before starting remaining URLs, starts 0 while paused, resumes and finishes all 4',
    $pauseWaitCalled === true
    && $pauseCompletedBeforeWait === 2
    && $startedWhilePaused === 0
    && $resPause['aborted'] === false
    && $resPause['stats']['completed_urls'] === 4,
    json_encode(['beforeWait' => $pauseCompletedBeforeWait, 'duringPause' => $startedWhilePaused, 'stats' => $resPause['stats']])
);

// ── 8. Cancel During Active Requests & No Retries After Cancellation ─────────

$cancelUrls = [
    'https://cancel.example/1',
    'https://cancel.example/2',
    'https://cancel.example/3',
    'https://cancel.example/4',
];
$cancelState = 'ok';
$cancelFetchCalls = 0;
$resCancel = fetchPagesConcurrent($cancelUrls, baseConcOpts([
    'concurrency' => 2,
    'per_host_concurrency' => 2,
    'lifecycle_check' => function () use (&$cancelState) {
        return $cancelState;
    },
    'async_fetcher' => function ($url) use (&$cancelState, &$cancelFetchCalls) {
        $cancelFetchCalls++;
        $cancelState = 'abort';
        return ['code' => 503, 'content' => 'Unavailable', 'delay_ms' => 20];
    },
]));
assertTest(
    'Cancel: aborts immediately, releases active slots, schedules 0 retries and 0 pending URLs after cancel',
    $resCancel['aborted'] === true
    && $cancelFetchCalls <= 2
    && $resCancel['stats']['retry_attempts'] === 0
    && $resCancel['stats']['active_requests'] === 0,
    json_encode(['calls' => $cancelFetchCalls, 'stats' => $resCancel['stats']])
);

// ── 9. Real curl_multi Cleanup on Safety-Blocked & Redirect-Loop URLs ────────

$realMultiRes = fetchPagesConcurrent([
    'http://127.0.0.1/blocked-local',
    'http://169.254.169.254/latest/meta-data/',
    'ftp://example.com/bad-scheme',
], [
    'concurrency' => 3,
    'per_host_concurrency' => 2,
]);
assertTest(
    'Real curl_multi path: blocks unsafe URLs cleanly and frees handles with active_requests=0',
    $realMultiRes['aborted'] === false
    && $realMultiRes['stats']['completed_urls'] === 3
    && $realMultiRes['stats']['active_requests'] === 0
    && ($realMultiRes['results'][0]['result']['error_type'] ?? null) === 'unsafe_url'
    && ($realMultiRes['results'][1]['result']['error_type'] ?? null) === 'unsafe_url'
    && ($realMultiRes['results'][2]['result']['error_type'] ?? null) === 'unsafe_url',
    json_encode($realMultiRes)
);

// ── 10. Redirect Handling Inside Concurrent Scheduler ────────────────────────

$redirConcRes = fetchPagesConcurrent([
    'https://redir.example/start',
    'https://redir.example/loop-a',
], baseConcOpts([
    'concurrency' => 2,
    'per_host_concurrency' => 2,
    'async_fetcher' => function ($url) {
        if ($url === 'https://redir.example/start') return ['code' => 301, 'location' => 'https://redir.example/final', 'delay_ms' => 10];
        if ($url === 'https://redir.example/final') return ['code' => 200, 'content_type' => 'text/html', 'content' => '<html><body><p>Final destination</p></body></html>', 'delay_ms' => 10];
        if ($url === 'https://redir.example/loop-a') return ['code' => 302, 'location' => 'https://redir.example/loop-b', 'delay_ms' => 10];
        return ['code' => 302, 'location' => 'https://redir.example/loop-a', 'delay_ms' => 10];
    },
]));
assertTest(
    'Concurrent redirects: follows valid 301 to final content and detects loop-a->loop-b->loop-a',
    ($redirConcRes['results'][0]['result']['code'] ?? 0) === 200
    && strpos($redirConcRes['results'][0]['result']['content'] ?? '', 'Final destination') !== false
    && ($redirConcRes['results'][1]['result']['error_type'] ?? null) === 'redirect_loop',
    json_encode($redirConcRes['results'])
);

// ── 11. Serialized Result & Progress Persistence Integration ─────────────────

$tmpBase = sys_get_temp_dir() . '/lorem_p3_persist_' . getmypid() . '_' . bin2hex(random_bytes(4));
define('DATA_DIR', $tmpBase);
define('PROJECTS_DIR', DATA_DIR . '/projects');
define('LOGS_DIR', DATA_DIR . '/logs');
define('SITEMAPS_DIR', DATA_DIR . '/sitemaps');
define('LOCK_DIR', DATA_DIR . '/locks');
foreach ([DATA_DIR, PROJECTS_DIR, LOGS_DIR, SITEMAPS_DIR, LOCK_DIR] as $d) {
    mkdir($d, 0755, true);
}

try {
    $pid = 'project_p3_persist';
    saveProject($pid, [
        'id' => $pid,
        'status' => 'checking',
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
        'progress' => ['total_urls' => 3, 'processed' => 0],
        'results' => [],
    ]);

    $pCounters = ['clean' => 0, 'lorem_found' => 0, 'errors' => 0, 'cf_blocked' => 0, 'js_rendered' => 0, 'skipped' => 0];
    $pResultsByUrl = [];
    $persistUrls = ['https://p.example/1', 'https://p.example/2', 'https://p.example/3'];

    $pRes = fetchPagesConcurrent($persistUrls, baseConcOpts([
        'concurrency' => 3,
        'per_host_concurrency' => 3,
        'async_fetcher' => function ($url) {
            if ($url === 'https://p.example/1') return ['code' => 200, 'content_type' => 'text/html', 'content' => '<html><body><p>Lorem ipsum dolor sit amet</p></body></html>', 'delay_ms' => 25];
            if ($url === 'https://p.example/2') return ['code' => 404, 'content' => 'Missing', 'delay_ms' => 10];
            return ['code' => 200, 'content_type' => 'text/html', 'content' => '<html><body><p>Normal clean text</p></body></html>', 'delay_ms' => 15];
        },
        'on_result' => function ($url, $fetchResult, $stats) use ($pid, &$pCounters, &$pResultsByUrl) {
            $status = 'clean';
            $details = 'Clean';
            $occ = 0;
            if (isset($fetchResult['error'])) {
                $status = 'error';
                $details = $fetchResult['error'];
                $pCounters['errors']++;
            } else {
                $ld = detectLoremIpsum($fetchResult['content']);
                if ($ld['found']) {
                    $status = 'lorem_found';
                    $details = $ld['details'];
                    $occ = $ld['count'];
                    $pCounters['lorem_found']++;
                } else {
                    $pCounters['clean']++;
                }
            }
            $pResultsByUrl[$url] = ['url' => $url, 'status' => $status, 'details' => $details, 'occurrences' => $occ];
            updateProject($pid, function ($proj) use ($stats, $pCounters) {
                $proj['progress'] = [
                    'total_urls' => $stats['total_urls'],
                    'processed' => $stats['completed_urls'],
                    'clean' => $pCounters['clean'],
                    'lorem_found' => $pCounters['lorem_found'],
                    'errors' => $pCounters['errors'],
                    'percentage' => round(($stats['completed_urls'] / $stats['total_urls']) * 100, 2),
                ];
                return $proj;
            });
        },
    ]));

    $finalOrdered = [];
    foreach ($persistUrls as $u) {
        $finalOrdered[] = $pResultsByUrl[$u];
    }
    updateProject($pid, function ($proj) use ($finalOrdered) {
        $proj['results'] = $finalOrdered;
        $proj['status'] = 'completed';
        return $proj;
    });

    $saved = loadProject($pid);
    assertTest(
        'Persistence: serialized project.json writes preserve exact counts and 3 ordered results',
        ($saved['status'] ?? null) === 'completed'
        && ($saved['progress']['processed'] ?? 0) === 3
        && ($saved['progress']['lorem_found'] ?? 0) === 1
        && ($saved['progress']['errors'] ?? 0) === 1
        && ($saved['progress']['clean'] ?? 0) === 1
        && count($saved['results'] ?? []) === 3,
        json_encode($saved)
    );
} finally {
    if (is_dir($tmpBase)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpBase, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getRealPath()) : @unlink($f->getRealPath());
        }
        @rmdir($tmpBase);
    }
}

$failed = 0;
foreach ($results as [$name, $ok, $detail]) {
    echo ($ok ? 'PASS' : 'FAIL') . " - {$name}" . ($detail ? " ({$detail})" : '') . "\n";
    if (!$ok) $failed++;
}
echo "\n" . count($results) . " tests; {$failed} failed.\n";
exit($failed ? 1 : 0);
