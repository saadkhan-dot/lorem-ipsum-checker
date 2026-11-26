<?php
/**
 * Checker Helper Module - Enhanced
 * Handles fetching page content and detecting Lorem Ipsum patterns.
 * Shares safe HTTP transport, redirect validation, and config with sitemap_helper.php.
 */

require_once __DIR__ . '/sitemap_helper.php';

// ─── USER AGENT POOL ────────────────────────────────────────────────────────

$GLOBALS['_ua_pool'] = [
    // Chrome on Windows
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36',
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
    // Chrome on Mac
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_3_1) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
    // Firefox on Windows
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:124.0) Gecko/20100101 Firefox/124.0',
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:123.0) Gecko/20100101 Firefox/123.0',
    // Firefox on Mac
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 14.4; rv:124.0) Gecko/20100101 Firefox/124.0',
    // Edge on Windows
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36 Edg/123.0.0.0',
    // Safari on Mac
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_3) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.3 Safari/605.1.15',
];

// Track per-domain request counts for politeness throttling
$GLOBALS['_domain_request_count'] = [];
$GLOBALS['_last_request_time']    = [];

// ─── MAIN FETCH FUNCTION ─────────────────────────────────────────────────────

/**
 * Sleep in small slices so pause/cancel/delete checks remain responsive during backoff.
 * Returns false if aborted early by $shouldAbort, true otherwise.
 */
function _interruptibleDelay($seconds, ?callable $shouldAbort = null, ?callable $sleeper = null) {
    $seconds = max(0.0, (float)$seconds);
    if ($seconds <= 0.0) {
        return true;
    }

    if ($sleeper !== null) {
        if ($shouldAbort !== null && $shouldAbort() === 'abort') {
            return false;
        }
        $sleeper($seconds);
        if ($shouldAbort !== null && $shouldAbort() === 'abort') {
            return false;
        }
        return true;
    }

    $remainingUs = (int)round($seconds * 1_000_000);
    $sliceUs = 250_000; // 250ms responsiveness slice
    while ($remainingUs > 0) {
        if ($shouldAbort !== null && $shouldAbort() === 'abort') {
            return false;
        }
        $chunk = min($sliceUs, $remainingUs);
        usleep($chunk);
        $remainingUs -= $chunk;
    }
    return !($shouldAbort !== null && $shouldAbort() === 'abort');
}

/**
 * Determine whether a response represents HTML/text content suitable for checking.
 */
function isHtmlContentType($contentType, $content = '') {
    $ct = strtolower(trim((string)$contentType));
    if ($ct !== '') {
        if (strpos($ct, 'text/html') !== false
            || strpos($ct, 'application/xhtml+xml') !== false
            || strpos($ct, 'text/plain') !== false
        ) {
            return true;
        }
        return false;
    }

    // Check common binary signatures when Content-Type is omitted.
    if (is_string($content) && $content !== '') {
        $magic4 = substr($content, 0, 4);
        if (strpos($content, '%PDF-') === 0
            || $magic4 === "PK\x03\x04"
            || substr($content, 0, 2) === "\x1f\x8b"
            || $magic4 === "\x89PNG"
            || substr($content, 0, 3) === "\xff\xd8\xff"
        ) {
            return false;
        }
    }
    return true;
}

/**
 * Lightweight heuristic detection for JavaScript-only application shells with
 * insufficient server-rendered content. Designed to avoid flagging small valid pages.
 *
 * @return array ['is_js_shell' => bool, 'reason' => ?string, 'visible_text_length' => int]
 */
function detectJsRenderedShell($html, array $options = []) {
    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $minTextLen = (int)($options['js_shell_min_text_length'] ?? ($cfg['js_shell_min_text_length'] ?? 40));

    $raw = (string)$html;
    $hasEmptyMount = (bool)preg_match(
        '/<(?:div|main|section)\b[^>]*\b(?:id|data-app)\s*=\s*["\']?(?:root|app|__next|__nuxt|svelte|mount)["\']?[^>]*>\s*<\/(?:div|main|section)>/i',
        $raw
    ) || (bool)preg_match('/<app-root\b[^>]*>\s*<\/app-root>/i', $raw);

    $hasJsNoscript = (bool)preg_match(
        '/<noscript\b[^>]*>.*?(?:enable\s+javascript|javascript\s+is\s+required|turn\s+on\s+javascript|requires\s+javascript).*?<\/noscript>/is',
        $raw
    );

    $scriptCount = preg_match_all('/<script\b/i', $raw);

    // Extract <body> when present so <title> metadata does not mask an empty body.
    $scope = $raw;
    if (preg_match('/<body\b[^>]*>(.*)<\/body>/is', $raw, $bodyMatch)) {
        $scope = $bodyMatch[1];
    }

    $stripped = preg_replace('/<!--.*?-->/s', ' ', $scope);
    $stripped = preg_replace('/<(script|style|noscript|template)\b[^>]*>.*?<\/\1>/is', ' ', $stripped);
    $visible = html_entity_decode(strip_tags((string)$stripped), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $visible = trim((string)preg_replace('/\s+/u', ' ', $visible));
    $visibleLen = function_exists('mb_strlen') ? mb_strlen($visible, 'UTF-8') : strlen($visible);

    if ($scriptCount === 0 && !$hasEmptyMount && !$hasJsNoscript) {
        return ['is_js_shell' => false, 'reason' => null, 'visible_text_length' => $visibleLen];
    }

    if ($hasEmptyMount && $scriptCount >= 1 && $visibleLen < $minTextLen) {
        return [
            'is_js_shell' => true,
            'reason' => 'Empty SPA root container with minimal server-rendered text',
            'visible_text_length' => $visibleLen,
        ];
    }

    if ($hasJsNoscript && $scriptCount >= 1 && $visibleLen < ($minTextLen * 2)) {
        return [
            'is_js_shell' => true,
            'reason' => 'JavaScript-required noscript notice with minimal visible content',
            'visible_text_length' => $visibleLen,
        ];
    }

    if ($scriptCount >= 1 && $visibleLen === 0) {
        return [
            'is_js_shell' => true,
            'reason' => 'Script tags present with zero visible body text',
            'visible_text_length' => 0,
        ];
    }

    return ['is_js_shell' => false, 'reason' => null, 'visible_text_length' => $visibleLen];
}

/**
 * Classify a finalized HTTP response into either a retry instruction or a final page result.
 * Shared by both sequential fetchPageContent() and concurrent fetchPagesConcurrent().
 *
 * @return array ['action' => 'retry', 'delay' => float] | ['action' => 'done', 'result' => array]
 */
function _classifyFetchedHttpResponse($url, array $res, int $attempt, int $maxRetries, array $cfg, array $options = []) {
    $baseDelay = (float)($options['retry_delay'] ?? ($cfg['retry_delay'] ?? 2));
    $maxRetryAfter = (int)($options['max_retry_after'] ?? ($cfg['max_retry_after'] ?? 15));

    $errType = $res['error_type'] ?? null;
    $httpCode = (int)($res['code'] ?? 0);
    $content = $res['content'] ?? null;
    $contentType = (string)($res['content_type'] ?? '');

    // Non-retryable transport/safety errors
    if (in_array($errType, ['unsafe_url', 'redirect_loop', 'too_many_redirects', 'size_exceeded'], true)) {
        return [
            'action' => 'done',
            'result' => [
                'error' => $res['error'] ?? 'Request blocked or exceeded limits',
                'error_type' => $errType,
                'code' => $httpCode,
            ],
        ];
    }

    // Transient cURL / timeout / DNS errors -> bounded retry
    if (in_array($errType, ['timeout', 'curl_error'], true)) {
        if ($attempt < $maxRetries) {
            return [
                'action' => 'retry',
                'delay' => (float)min(max(1, $baseDelay * $attempt), $maxRetryAfter),
            ];
        }
        return [
            'action' => 'done',
            'result' => ['error' => $res['error'], 'error_type' => $errType, 'code' => $httpCode],
        ];
    }

    // Cloudflare / WAF detection (non-retryable for challenge pages to avoid stalling scans)
    $cfResult = _detectProtection($content, $httpCode, $url);
    if ($cfResult !== null) {
        return ['action' => 'done', 'result' => $cfResult];
    }

    // HTTP 429 Rate Limited -> honor bounded Retry-After
    if ($httpCode === 429) {
        if ($attempt < $maxRetries) {
            $delay = $res['retry_after'] !== null
                ? max(1, min((int)$res['retry_after'], $maxRetryAfter))
                : min(max(1, 5 * $attempt), $maxRetryAfter);
            return ['action' => 'retry', 'delay' => (float)$delay];
        }
        return [
            'action' => 'done',
            'result' => [
                'error' => 'HTTP 429 - Rate Limited (Too Many Requests)',
                'error_type' => 'rate_limited',
                'code' => 429,
            ],
        ];
    }

    // HTTP 403 -> non-retryable (distinguish IP ban vs plain forbidden)
    if ($httpCode === 403) {
        if (_looksLikeIpBan($content, $httpCode)) {
            return [
                'action' => 'done',
                'result' => [
                    'error' => 'HTTP 403 - IP Banned or Access Denied',
                    'error_type' => 'ip_banned',
                    'code' => 403,
                ],
            ];
        }
        return [
            'action' => 'done',
            'result' => ['error' => 'HTTP 403 - Forbidden', 'error_type' => 'http_error', 'code' => 403],
        ];
    }

    // HTTP 408 Request Timeout -> transient, retryable
    if ($httpCode === 408) {
        if ($attempt < $maxRetries) {
            return [
                'action' => 'retry',
                'delay' => (float)min(max(1, $baseDelay * $attempt), $maxRetryAfter),
            ];
        }
        return [
            'action' => 'done',
            'result' => ['error' => 'HTTP 408 - Request Timeout', 'error_type' => 'timeout', 'code' => 408],
        ];
    }

    // 5xx Server Errors -> transient, retryable (respect Retry-After on 503)
    if ($httpCode >= 500) {
        if ($attempt < $maxRetries) {
            $delay = ($httpCode === 503 && $res['retry_after'] !== null)
                ? max(1, min((int)$res['retry_after'], $maxRetryAfter))
                : min(max(1, $baseDelay * (2 ** ($attempt - 1))), $maxRetryAfter);
            return ['action' => 'retry', 'delay' => (float)$delay];
        }
        return [
            'action' => 'done',
            'result' => ['error' => "HTTP {$httpCode} - Server Error", 'error_type' => 'http_error', 'code' => $httpCode],
        ];
    }

    // Other 4xx -> permanent client error, do not retry
    if ($httpCode >= 400) {
        return [
            'action' => 'done',
            'result' => ['error' => "HTTP {$httpCode}", 'error_type' => 'http_error', 'code' => $httpCode],
        ];
    }

    // 2xx Empty response -> retry once if possible, then report empty_response
    if (!is_string($content) || trim($content) === '') {
        if ($attempt < $maxRetries) {
            return [
                'action' => 'retry',
                'delay' => (float)min(max(1, $baseDelay), $maxRetryAfter),
            ];
        }
        return [
            'action' => 'done',
            'result' => [
                'error' => "HTTP {$httpCode} - Empty response body",
                'error_type' => 'empty_response',
                'code' => $httpCode,
            ],
        ];
    }

    // Non-HTML content -> skip safely without running Lorem detection or marking clean
    if (!isHtmlContentType($contentType, $content)) {
        return [
            'action' => 'done',
            'result' => [
                'skipped' => true,
                'skip_reason' => 'Skipped non-HTML content' . ($contentType !== '' ? " ({$contentType})" : ''),
                'code' => $httpCode,
                'content_type' => $contentType,
            ],
        ];
    }

    // Check for JavaScript-only empty application shell
    $jsShell = detectJsRenderedShell($content, $options);
    if ($jsShell['is_js_shell']) {
        return [
            'action' => 'done',
            'result' => [
                'content' => $content,
                'code' => $httpCode,
                'content_type' => $contentType,
                'js_shell' => true,
                'js_shell_reason' => $jsShell['reason'],
            ],
        ];
    }

    return [
        'action' => 'done',
        'result' => [
            'content' => $content,
            'code' => $httpCode,
            'content_type' => $contentType,
        ],
    ];
}

/**
 * Fetch a single page reliably with SSRF/redirect protection, bounded retries,
 * Retry-After support, interruptible delays, and JS-shell/non-HTML classification.
 */
function fetchPageContent($url, $maxRetries = null, array $options = []) {
    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $options['config'] = $cfg;

    $maxRetries = $maxRetries !== null
        ? max(1, min((int)$maxRetries, 5))
        : (int)($cfg['max_retries'] ?? 3);
    $shouldAbort = $options['should_abort'] ?? null;
    $sleeper = $options['sleeper'] ?? null;

    $domain = parse_url((string)$url, PHP_URL_HOST) ?: '';

    for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
        if (is_callable($shouldAbort) && $shouldAbort() === 'abort') {
            return ['error' => 'Scan stopped or aborted', 'error_type' => 'aborted'];
        }

        if (!_applyPolitenessDelay($domain, $attempt, $options)) {
            return ['error' => 'Scan stopped or aborted', 'error_type' => 'aborted'];
        }

        $ua = _pickUserAgent($domain, $attempt);
        $headers = _buildHeaders($ua, $url);

        $res = _executeSafeHttpRequest($url, array_merge($options, [
            'user_agent' => $ua,
            'headers' => $headers,
            'cookies' => true,
            'encoding' => 'gzip, deflate, br',
            'max_bytes' => (int)($options['max_bytes'] ?? $cfg['max_sitemap_size']),
        ]));

        $GLOBALS['_domain_request_count'][$domain] =
            ($GLOBALS['_domain_request_count'][$domain] ?? 0) + 1;
        $GLOBALS['_last_request_time'][$domain] = microtime(true);

        $decision = _classifyFetchedHttpResponse($url, $res, $attempt, $maxRetries, $cfg, $options);
        if ($decision['action'] === 'done') {
            return $decision['result'];
        }

        if (!_interruptibleDelay($decision['delay'], $shouldAbort, $sleeper)) {
            return ['error' => 'Scan stopped or aborted', 'error_type' => 'aborted'];
        }
    }

    return ['error' => 'Max retries exceeded', 'error_type' => 'http_error'];
}

/**
 * Stable lookup key for a cURL handle across PHP 7 (resource) and PHP 8+ (CurlHandle object).
 */
function _curlHandleKey($ch) {
    return is_object($ch) ? spl_object_id($ch) : (int)$ch;
}

/**
 * Fetch discovered pages concurrently using bounded PHP curl_multi handles.
 * - Enforces strictly bounded global (default 5, max 10) and per-host (default 2, max 3) limits
 * - Uses a non-blocking delayed retry queue so retries for one URL never stall other URLs
 * - Validates every URL and redirect hop through shared SSRF/safety helpers
 * - Responds promptly to pause, resume, cancel, and deletion lifecycle checks
 * - Returns finalized results without holding any storage locks during network I/O
 *
 * @return array ['aborted' => bool, 'results' => array<string, array>, 'stats' => array]
 */
function fetchPagesConcurrent(array $urls, array $options = []) {
    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $options['config'] = $cfg;

    $globalLimit = max(1, min((int)($options['concurrency'] ?? ($cfg['concurrency'] ?? 5)), 10));
    $perHostLimit = max(1, min((int)($options['per_host_concurrency'] ?? ($cfg['per_host_concurrency'] ?? 2)), 3));
    $maxRetries = max(1, min((int)($options['max_retries'] ?? ($cfg['max_retries'] ?? 3)), 5));
    $maxRedirects = max(0, min((int)($options['max_redirects'] ?? ($cfg['max_redirects'] ?? 5)), 10));
    $followRedirects = array_key_exists('follow_redirects', $options)
        ? (bool)$options['follow_redirects']
        : (bool)$cfg['follow_redirects'];
    $pollMs = max(10, min((int)($options['scheduler_poll_ms'] ?? ($cfg['scheduler_poll_ms'] ?? 50)), 500));
    $delayScale = isset($options['retry_delay_scale']) ? max(0.0, (float)$options['retry_delay_scale']) : 1.0;

    $lifecycleCheck = $options['lifecycle_check'] ?? null;
    $onPauseWait = $options['on_pause_wait'] ?? null;
    $onResult = $options['on_result'] ?? null;
    $onTick = $options['on_tick'] ?? null;

    // Canonicalize and deduplicate pending URLs so the same URL is never scheduled twice.
    $jobs = [];
    $pendingQueue = [];
    $idx = 0;
    foreach ($urls as $rawUrl) {
        $canonical = normalizeUrl((string)$rawUrl, (string)$rawUrl) ?: trim((string)$rawUrl);
        if ($canonical === '' || isset($jobs[$canonical])) {
            continue;
        }
        $host = strtolower((string)(parse_url($canonical, PHP_URL_HOST) ?? ''));
        $jobs[$canonical] = [
            'index' => $idx++,
            'url' => $canonical,
            'host' => $host,
            'attempt' => 0,
            'redirect_hops' => 0,
            'visited_urls' => [],
            'current_url' => $canonical,
            'in_redirect' => false,
            'next_run_at' => 0.0,
            'finalized' => false,
        ];
        $pendingQueue[] = $canonical;
    }

    $stats = [
        'total_urls' => count($jobs),
        'completed_urls' => 0,
        'active_requests' => 0,
        'retry_attempts' => 0,
        'peak_active' => 0,
        'peak_per_host' => [],
    ];

    $orderedResults = [];
    if (empty($jobs)) {
        return ['aborted' => false, 'results' => $orderedResults, 'stats' => $stats];
    }

    $isMockTransport = (isset($options['async_fetcher']) && is_callable($options['async_fetcher']))
        || (isset($options['fetcher']) && is_callable($options['fetcher']));

    $retryQueue = [];
    $activeHandles = [];
    $activeUrls = [];
    $hostActive = [];
    $aborted = false;

    $finalizeJob = function ($url, array $result) use (
        &$jobs,
        &$orderedResults,
        &$stats,
        &$activeHandles,
        $onResult
    ) {
        if ($jobs[$url]['finalized']) {
            return;
        }
        $jobs[$url]['finalized'] = true;
        $stats['completed_urls']++;
        $stats['active_requests'] = count($activeHandles);
        $orderedResults[$jobs[$url]['index']] = ['url' => $url, 'result' => $result];
        if (is_callable($onResult)) {
            $onResult($url, $result, $stats);
        }
    };

    $scheduleRetryOrRedirect = function ($url, float $delaySeconds, bool $isRedirectHop, ?string $nextUrl = null) use (
        &$jobs,
        &$retryQueue,
        $delayScale
    ) {
        if ($isRedirectHop) {
            $jobs[$url]['in_redirect'] = true;
            $jobs[$url]['current_url'] = $nextUrl;
            $jobs[$url]['next_run_at'] = 0.0;
        } else {
            $jobs[$url]['in_redirect'] = false;
            $jobs[$url]['current_url'] = $url;
            $jobs[$url]['redirect_hops'] = 0;
            $jobs[$url]['visited_urls'] = [];
            $jobs[$url]['next_run_at'] = microtime(true) + ($delaySeconds * $delayScale);
        }
        $retryQueue[] = $url;
    };

    $processCompletedHop = function ($url, array $hopRes) use (
        &$jobs,
        $maxRetries,
        $maxRedirects,
        $followRedirects,
        $cfg,
        $options,
        $finalizeJob,
        $scheduleRetryOrRedirect
    ) {
        if (!empty($hopRes['redirect_next'])) {
            $nextUrl = $hopRes['redirect_next'];
            $jobs[$url]['redirect_hops']++;
            if (!$followRedirects || $jobs[$url]['redirect_hops'] > $maxRedirects) {
                $finalizeJob($url, [
                    'error' => 'Too many redirects',
                    'error_type' => 'too_many_redirects',
                    'code' => (int)($hopRes['code'] ?? 0),
                ]);
                return;
            }
            if (isset($jobs[$url]['visited_urls'][$nextUrl])) {
                $finalizeJob($url, [
                    'error' => 'Redirect loop detected',
                    'error_type' => 'redirect_loop',
                    'code' => (int)($hopRes['code'] ?? 0),
                ]);
                return;
            }
            $scheduleRetryOrRedirect($url, 0.0, true, $nextUrl);
            return;
        }

        $decision = _classifyFetchedHttpResponse($url, $hopRes, $jobs[$url]['attempt'], $maxRetries, $cfg, $options);
        if ($decision['action'] === 'done') {
            $finalizeJob($url, $decision['result']);
            return;
        }

        $scheduleRetryOrRedirect($url, (float)$decision['delay'], false);
    };

    $mh = $isMockTransport ? null : curl_multi_init();
    $mockSeq = 0;

    try {
        while (
            (!$aborted)
            && ($stats['completed_urls'] < $stats['total_urls'])
        ) {
            $lifecycle = is_callable($lifecycleCheck) ? $lifecycleCheck() : 'ok';

            if ($lifecycle === 'abort') {
                $aborted = true;
                break;
            }

            $isPaused = ($lifecycle === 'paused');

            // When paused with 0 active requests, wait until resumed or aborted without starting new fetches.
            if ($isPaused && empty($activeHandles)) {
                if (is_callable($onPauseWait)) {
                    $waitOutcome = $onPauseWait($stats);
                    if ($waitOutcome === 'abort') {
                        $aborted = true;
                        break;
                    }
                    continue;
                }
                usleep($pollMs * 1000);
                continue;
            }

            $now = microtime(true);

            // Schedule ready retries first, then pending URLs, strictly respecting global & per-host bounds.
            if (!$isPaused && count($activeHandles) < $globalLimit) {
                $nextRetryQueue = [];
                foreach ($retryQueue as $rUrl) {
                    if ($jobs[$rUrl]['finalized']) {
                        continue;
                    }
                    if (
                        count($activeHandles) >= $globalLimit
                        || isset($activeUrls[$rUrl])
                        || $jobs[$rUrl]['next_run_at'] > $now
                    ) {
                        $nextRetryQueue[] = $rUrl;
                        continue;
                    }

                    $rHost = $jobs[$rUrl]['host'];
                    if (($hostActive[$rHost] ?? 0) >= $perHostLimit) {
                        $nextRetryQueue[] = $rUrl;
                        continue;
                    }

                    // Start retry attempt or next redirect hop.
                    if (!$jobs[$rUrl]['in_redirect']) {
                        $jobs[$rUrl]['attempt']++;
                        $jobs[$rUrl]['visited_urls'] = [];
                        $jobs[$rUrl]['redirect_hops'] = 0;
                        if ($jobs[$rUrl]['attempt'] > 1) {
                            $stats['retry_attempts']++;
                        }
                    }

                    $targetUrl = $jobs[$rUrl]['current_url'];
                    $safeHop = validateSafeRemoteUrl($targetUrl, $options);
                    if (!$safeHop['ok']) {
                        $finalizeJob($rUrl, ['error' => $safeHop['error'], 'error_type' => 'unsafe_url', 'code' => 0]);
                        continue;
                    }
                    $targetUrl = $safeHop['url'];
                    if (isset($jobs[$rUrl]['visited_urls'][$targetUrl])) {
                        $finalizeJob($rUrl, ['error' => 'Redirect loop detected', 'error_type' => 'redirect_loop', 'code' => 0]);
                        continue;
                    }
                    $jobs[$rUrl]['visited_urls'][$targetUrl] = true;

                    $ua = _pickUserAgent($rHost, max(1, $jobs[$rUrl]['attempt']));
                    $headers = _buildHeaders($ua, $targetUrl);
                    $hopOpts = array_merge($options, [
                        'user_agent' => $ua,
                        'headers' => $headers,
                        'cookies' => true,
                        'encoding' => 'gzip, deflate, br',
                        'max_bytes' => (int)($options['max_bytes'] ?? $cfg['max_sitemap_size']),
                    ]);

                    if ($isMockTransport) {
                        $mockData = isset($options['async_fetcher'])
                            ? $options['async_fetcher']($targetUrl, $jobs[$rUrl]['attempt'], $rUrl, $hopOpts)
                            : $options['fetcher']($targetUrl, $hopOpts);
                        $delayMs = is_array($mockData) ? max(0, (int)($mockData['delay_ms'] ?? 0)) : 0;
                        $key = 'mock_' . (++$mockSeq);
                        $activeHandles[$key] = [
                            'url' => $rUrl,
                            'hop_url' => $targetUrl,
                            'mock' => $mockData,
                            'complete_at' => $now + ($delayMs / 1000.0),
                        ];
                    } else {
                        $prep = _prepareSafeHttpHop($targetUrl, $hopOpts);
                        if (!$prep['ok']) {
                            $finalizeJob($rUrl, ['error' => $prep['error'], 'error_type' => $prep['error_type'], 'code' => 0]);
                            continue;
                        }
                        curl_multi_add_handle($mh, $prep['ch']);
                        $key = _curlHandleKey($prep['ch']);
                        $activeHandles[$key] = [
                            'url' => $rUrl,
                            'ch' => $prep['ch'],
                            'state' => $prep['state'],
                            'hop_opts' => $hopOpts,
                        ];
                    }

                    $activeUrls[$rUrl] = true;
                    $hostActive[$rHost] = ($hostActive[$rHost] ?? 0) + 1;
                    $stats['active_requests'] = count($activeHandles);
                    if ($stats['active_requests'] > $stats['peak_active']) {
                        $stats['peak_active'] = $stats['active_requests'];
                    }
                    if ($hostActive[$rHost] > ($stats['peak_per_host'][$rHost] ?? 0)) {
                        $stats['peak_per_host'][$rHost] = $hostActive[$rHost];
                    }
                }
                $retryQueue = $nextRetryQueue;

                // Fill any remaining capacity from pendingQueue (skipping hosts currently at perHostLimit).
                if (!empty($pendingQueue) && count($activeHandles) < $globalLimit) {
                    $deferredPending = [];
                    while (!empty($pendingQueue)) {
                        if (count($activeHandles) >= $globalLimit) {
                            $deferredPending = array_merge($deferredPending, $pendingQueue);
                            break;
                        }
                        $pUrl = array_shift($pendingQueue);
                        if ($jobs[$pUrl]['finalized'] || isset($activeUrls[$pUrl])) {
                            continue;
                        }
                        $pHost = $jobs[$pUrl]['host'];
                        if (($hostActive[$pHost] ?? 0) >= $perHostLimit) {
                            $deferredPending[] = $pUrl;
                            continue;
                        }

                        $jobs[$pUrl]['attempt'] = 1;
                        $jobs[$pUrl]['in_redirect'] = false;
                        $jobs[$pUrl]['redirect_hops'] = 0;
                        $jobs[$pUrl]['visited_urls'] = [];
                        $jobs[$pUrl]['current_url'] = $pUrl;

                        $safeHop = validateSafeRemoteUrl($pUrl, $options);
                        if (!$safeHop['ok']) {
                            $finalizeJob($pUrl, ['error' => $safeHop['error'], 'error_type' => 'unsafe_url', 'code' => 0]);
                            continue;
                        }
                        $targetUrl = $safeHop['url'];
                        $jobs[$pUrl]['visited_urls'][$targetUrl] = true;

                        $ua = _pickUserAgent($pHost, 1);
                        $headers = _buildHeaders($ua, $targetUrl);
                        $hopOpts = array_merge($options, [
                            'user_agent' => $ua,
                            'headers' => $headers,
                            'cookies' => true,
                            'encoding' => 'gzip, deflate, br',
                            'max_bytes' => (int)($options['max_bytes'] ?? $cfg['max_sitemap_size']),
                        ]);

                        if ($isMockTransport) {
                            $mockData = isset($options['async_fetcher'])
                                ? $options['async_fetcher']($targetUrl, 1, $pUrl, $hopOpts)
                                : $options['fetcher']($targetUrl, $hopOpts);
                            $delayMs = is_array($mockData) ? max(0, (int)($mockData['delay_ms'] ?? 0)) : 0;
                            $key = 'mock_' . (++$mockSeq);
                            $activeHandles[$key] = [
                                'url' => $pUrl,
                                'hop_url' => $targetUrl,
                                'mock' => $mockData,
                                'complete_at' => $now + ($delayMs / 1000.0),
                            ];
                        } else {
                            $prep = _prepareSafeHttpHop($targetUrl, $hopOpts);
                            if (!$prep['ok']) {
                                $finalizeJob($pUrl, ['error' => $prep['error'], 'error_type' => $prep['error_type'], 'code' => 0]);
                                continue;
                            }
                            curl_multi_add_handle($mh, $prep['ch']);
                            $key = _curlHandleKey($prep['ch']);
                            $activeHandles[$key] = [
                                'url' => $pUrl,
                                'ch' => $prep['ch'],
                                'state' => $prep['state'],
                                'hop_opts' => $hopOpts,
                            ];
                        }

                        $activeUrls[$pUrl] = true;
                        $hostActive[$pHost] = ($hostActive[$pHost] ?? 0) + 1;
                        $stats['active_requests'] = count($activeHandles);
                        if ($stats['active_requests'] > $stats['peak_active']) {
                            $stats['peak_active'] = $stats['active_requests'];
                        }
                        if ($hostActive[$pHost] > ($stats['peak_per_host'][$pHost] ?? 0)) {
                            $stats['peak_per_host'][$pHost] = $hostActive[$pHost];
                        }
                    }
                    $pendingQueue = $deferredPending;
                }
            }

            if (is_callable($onTick)) {
                $onTick($stats, $activeHandles);
            }

            if ($stats['completed_urls'] >= $stats['total_urls']) {
                break;
            }

            // Drive active transfers (mock async or real curl_multi).
            if ($isMockTransport) {
                $now = microtime(true);
                $completedAny = false;
                foreach ($activeHandles as $key => $entry) {
                    if ($now >= $entry['complete_at']) {
                        $completedAny = true;
                        $u = $entry['url'];
                        $h = $jobs[$u]['host'];
                        unset($activeHandles[$key], $activeUrls[$u]);
                        $hostActive[$h] = max(0, ($hostActive[$h] ?? 1) - 1);
                        $stats['active_requests'] = count($activeHandles);

                        $mock = $entry['mock'];
                        $hopRes = _mockResponseToHopResult($entry['hop_url'], $mock, $options, $cfg);
                        $processCompletedHop($u, $hopRes);
                    }
                }
                if (!$completedAny && (!empty($activeHandles) || !empty($retryQueue))) {
                    usleep(min($pollMs, 15) * 1000);
                }
            } else {
                $running = 0;
                if (!empty($activeHandles)) {
                    do {
                        $mrc = curl_multi_exec($mh, $running);
                    } while ($mrc === CURLM_CALL_MULTI_PERFORM);

                    while ($info = curl_multi_info_read($mh)) {
                        if ($info['msg'] === CURLMSG_DONE) {
                            $ch = $info['handle'];
                            $key = _curlHandleKey($ch);
                            if (isset($activeHandles[$key])) {
                                $entry = $activeHandles[$key];
                                $u = $entry['url'];
                                $h = $jobs[$u]['host'];
                                unset($activeHandles[$key], $activeUrls[$u]);
                                $hostActive[$h] = max(0, ($hostActive[$h] ?? 1) - 1);
                                $stats['active_requests'] = count($activeHandles);

                                curl_multi_remove_handle($mh, $ch);
                                $curlErr = ($info['result'] !== CURLE_OK) ? curl_strerror($info['result']) : '';
                                $hopRes = _finalizeSafeHttpHop($ch, $entry['state'], $curlErr, $entry['hop_opts']);
                                $processCompletedHop($u, $hopRes);
                            }
                        }
                    }

                    if ($running > 0) {
                        $rc = curl_multi_select($mh, $pollMs / 1000.0);
                        if ($rc === -1) {
                            usleep(10000);
                        }
                    }
                } elseif (!empty($retryQueue)) {
                    usleep($pollMs * 1000);
                }
            }
        }
    } finally {
        // Ensure every remaining cURL handle and multi-handle is cleanly removed and closed.
        if (!$isMockTransport && $mh !== null) {
            foreach ($activeHandles as $entry) {
                if (!empty($entry['ch'])) {
                    @curl_multi_remove_handle($mh, $entry['ch']);
                    if (PHP_VERSION_ID < 80000) {
                        @curl_close($entry['ch']);
                    }
                }
            }
            @curl_multi_close($mh);
        }
        $activeHandles = [];
        $activeUrls = [];
        $stats['active_requests'] = 0;
    }

    ksort($orderedResults);
    return [
        'aborted' => $aborted,
        'results' => array_values($orderedResults),
        'stats' => $stats,
    ];
}

/**
 * Convert a mock fetcher payload into the normalized _finalizeSafeHttpHop() shape.
 */
function _mockResponseToHopResult($currentUrl, $mock, array $options, array $cfg) {
    $maxBytes = (int)($options['max_bytes'] ?? $cfg['max_sitemap_size']);
    $followRedirects = array_key_exists('follow_redirects', $options)
        ? (bool)$options['follow_redirects']
        : (bool)$cfg['follow_redirects'];

    if (!is_array($mock)) {
        return [
            'ok' => false, 'code' => 0, 'content' => null, 'content_type' => '',
            'retry_after' => null, 'effective_url' => $currentUrl,
            'error_type' => 'curl_error', 'error' => 'Resource unavailable',
        ];
    }

    $curlErr = (string)($mock['curl_error'] ?? '');
    $httpCode = (int)($mock['code'] ?? 200);
    $contentType = strtolower((string)($mock['content_type'] ?? ''));
    $locationHeader = isset($mock['location']) ? trim((string)$mock['location']) : null;
    $retryAfter = null;
    if (isset($mock['retry_after'])) {
        $retryAfter = is_int($mock['retry_after'])
            ? $mock['retry_after']
            : parseRetryAfterHeader($mock['retry_after']);
    }
    $rawBody = $mock['content'] ?? null;
    if (is_string($rawBody) && strlen($rawBody) > $maxBytes) {
        return [
            'ok' => false, 'code' => $httpCode, 'content' => null, 'content_type' => $contentType,
            'retry_after' => $retryAfter, 'effective_url' => $currentUrl,
            'error_type' => 'size_exceeded', 'error' => 'Response exceeds maximum allowed size',
        ];
    }
    if ($curlErr !== '') {
        $errType = (stripos($curlErr, 'timed out') !== false || stripos($curlErr, 'timeout') !== false)
            ? 'timeout'
            : 'curl_error';
        return [
            'ok' => false, 'code' => $httpCode, 'content' => null, 'content_type' => $contentType,
            'retry_after' => $retryAfter, 'effective_url' => $currentUrl,
            'error_type' => $errType, 'error' => "cURL error: {$curlErr}",
        ];
    }
    if ($followRedirects && in_array($httpCode, [301, 302, 303, 307, 308], true) && $locationHeader !== null && $locationHeader !== '') {
        $nextUrl = normalizeUrl($locationHeader, $currentUrl);
        if (!$nextUrl) {
            return [
                'ok' => false, 'code' => $httpCode, 'content' => null, 'content_type' => $contentType,
                'retry_after' => $retryAfter, 'effective_url' => $currentUrl,
                'error_type' => 'http_error', 'error' => 'Invalid redirect location',
            ];
        }
        return [
            'ok' => false, 'redirect_next' => $nextUrl, 'code' => $httpCode, 'content' => null,
            'content_type' => $contentType, 'retry_after' => $retryAfter, 'effective_url' => $currentUrl,
            'error_type' => null, 'error' => null,
        ];
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        return [
            'ok' => false, 'code' => $httpCode,
            'content' => is_string($rawBody) && $rawBody !== '' ? $rawBody : null,
            'content_type' => $contentType, 'retry_after' => $retryAfter, 'effective_url' => $currentUrl,
            'error_type' => 'http_error', 'error' => "HTTP {$httpCode}",
        ];
    }
    return [
        'ok' => true, 'code' => $httpCode, 'content' => (string)($rawBody ?? ''),
        'content_type' => $contentType, 'retry_after' => $retryAfter, 'effective_url' => $currentUrl,
        'error_type' => null, 'error' => null,
    ];
}


// ─── PROTECTION DETECTION ────────────────────────────────────────────────────

/**
 * Returns an error array if Cloudflare or similar bot-protection is detected,
 * otherwise returns null (meaning: proceed normally).
 */
function _detectProtection($content, $httpCode, $url) {

    // ── Cloudflare specific indicators ────────────────────────────────────
    $cfSignals = [
        // JS challenge page
        'cf-browser-verification',
        'cf_clearance',
        'ray id',
        'cloudflare ray id',
        '__cf_bm',
        'cf-challenge',
        // Turnstile CAPTCHA
        'challenges.cloudflare.com',
        'cf-turnstile',
        // Interstitial markers
        'attention required! | cloudflare',
        'sorry, you have been blocked',
        'enable cookies and reload the page',
        'checking your browser',
        // Error page title patterns
        '<title>cloudflare',
        'access denied | cloudflare',
    ];

    // ── Generic WAF / bot-protection indicators ───────────────────────────
    $genericSignals = [
        'distil_ident',          // Distil Networks
        'datadome',              // DataDome
        'px-captcha',            // PerimeterX
        '_pxhd',
        'imperva',               // Imperva Incapsula
        'incap_ses',
        'visid_incap',
        'sucuri/cloudproxy',     // Sucuri
        'blocked by',
        'bot protection',
        'human verification',
        'ddos protection by',
    ];

    $contentLower = strtolower($content ?? '');

    // Cloudflare 403/503 with CF signals
    if (in_array($httpCode, [403, 503, 429])) {
        foreach ($cfSignals as $signal) {
            if (strpos($contentLower, $signal) !== false) {
                return [
                    'error'      => 'CLOUDFLARE PROTECTION - Bot challenge detected (HTTP ' . $httpCode . ')',
                    'error_type' => 'cloudflare_blocked',
                    'code'       => $httpCode,
                ];
            }
        }
    }

    // Cloudflare JS challenge can also return 200 with a challenge body
    if ($httpCode === 200) {
        $cfJsSignals = [
            'cf-browser-verification',
            'challenges.cloudflare.com/turnstile',
            '__cf_bm',
            'cf-challenge',
            // Classic JS challenge meta-refresh + hidden form
            'jschl_vc',
            'jschl_answer',
        ];
        foreach ($cfJsSignals as $signal) {
            if (strpos($contentLower, $signal) !== false) {
                return [
                    'error'      => 'CLOUDFLARE PROTECTION - JavaScript challenge (HTTP 200 with JS challenge body)',
                    'error_type' => 'cloudflare_blocked',
                    'code'       => $httpCode,
                ];
            }
        }
    }

    // Generic WAF at any HTTP code
    foreach ($genericSignals as $signal) {
        if (strpos($contentLower, $signal) !== false) {
            return [
                'error'      => 'BOT PROTECTION - Access blocked by security layer (' . strtoupper($signal) . ')',
                'error_type' => 'cloudflare_blocked', // grouped under same bucket for UI
                'code'       => $httpCode,
            ];
        }
    }

    return null; // No protection detected
}

/**
 * Heuristic: does a 403 look like an IP-level ban vs a simple forbidden?
 */
function _looksLikeIpBan($content, $httpCode) {
    $signals = ['your ip', 'ip address', 'ip has been', 'ip was blocked', 'banned', 'blacklisted', 'access denied'];
    $lower   = strtolower($content ?? '');
    foreach ($signals as $s) {
        if (strpos($lower, $s) !== false) return true;
    }
    return false;
}


// ─── REQUEST FINGERPRINTING HELPERS ──────────────────────────────────────────

/**
 * Pick a user agent — rotate on each attempt.
 */
function _pickUserAgent($domain, $attempt) {
    $pool  = $GLOBALS['_ua_pool'];
    // Use domain hash + attempt to rotate without pure randomness (more consistent per domain)
    $index = (crc32($domain) + $attempt) % count($pool);
    return $pool[abs($index)];
}

/**
 * Build realistic browser-like HTTP headers.
 */
function _buildHeaders($ua, $url) {
    $isFirefox = strpos($ua, 'Firefox') !== false;
    $isSafari  = strpos($ua, 'Safari') !== false && strpos($ua, 'Chrome') === false;

    $acceptHeader = $isFirefox
        ? 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8'
        : 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7';

    $parsed  = parse_url($url);
    $referer = $parsed['scheme'] . '://' . $parsed['host'] . '/';

    $headers = [
        'Accept: '                    . $acceptHeader,
        'Accept-Language: en-US,en;q=0.9',
        'Accept-Encoding: gzip, deflate, br',
        'Connection: keep-alive',
        'Upgrade-Insecure-Requests: 1',
        'Sec-Fetch-Dest: document',
        'Sec-Fetch-Mode: navigate',
        'Sec-Fetch-Site: none',
        'Sec-Fetch-User: ?1',
        'Cache-Control: max-age=0',
    ];

    // Chrome/Edge add Sec-CH-UA headers matching OS in User-Agent
    if (!$isFirefox && !$isSafari) {
        $platform = (strpos($ua, 'Macintosh') !== false) ? '"macOS"' : '"Windows"';
        $headers[] = 'Sec-CH-UA: "Chromium";v="123", "Not:A-Brand";v="8"';
        $headers[] = 'Sec-CH-UA-Mobile: ?0';
        $headers[] = 'Sec-CH-UA-Platform: ' . $platform;
    }

    return $headers;
}

/**
 * Enforce per-domain politeness delay to reduce IP-ban risk.
 * Uses interruptible sleep slices so pause/cancel checks remain responsive.
 */
function _applyPolitenessDelay($domain, $attempt, array $options = []) {
    if (!empty($options['skip_politeness'])) {
        return true;
    }

    $last   = $GLOBALS['_last_request_time'][$domain]  ?? 0;
    $count  = $GLOBALS['_domain_request_count'][$domain] ?? 0;
    $now    = microtime(true);
    $elapsed = $now - $last;

    // Minimum gap: 0.8s–2s jitter between requests to same domain
    $minGap = 0.8 + (mt_rand(0, 120) / 100); // 0.8s – 2.0s

    // After every 20 requests to same domain, add a longer pause (anti-ban)
    if ($count > 0 && $count % 20 === 0) {
        $minGap += mt_rand(3, 8); // extra 3–8s cooldown every 20 requests
    }

    if ($elapsed < $minGap) {
        $waitSec = $minGap - $elapsed;
        return _interruptibleDelay(
            $waitSec,
            $options['should_abort'] ?? null,
            $options['sleeper'] ?? null
        );
    }
    return true;
}


// ─── LOREM IPSUM DETECTION & CONTEXT EXTRACTION ──────────────────────────────

/**
 * Ensure a string is valid UTF-8 for safe JSON encoding without altering valid UTF-8 text.
 */
function _ensureUtf8String($text) {
    $text = (string)$text;
    if ($text === '') {
        return '';
    }
    if (function_exists('mb_check_encoding') && mb_check_encoding($text, 'UTF-8')) {
        return $text;
    }
    if (function_exists('mb_convert_encoding')) {
        return (string)mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
        if ($converted !== false) {
            return $converted;
        }
    }
    return $text;
}

/**
 * Extract and normalize the HTML <title> text if present.
 */
function extractHtmlPageTitle($html) {
    if (!is_string($html) || $html === '') {
        return null;
    }
    if (!preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $html, $m)) {
        return null;
    }
    $title = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $title = _ensureUtf8String($title);
    $title = trim((string)preg_replace('/\s+/u', ' ', $title));
    if ($title === '') {
        return null;
    }
    return function_exists('mb_substr') ? mb_substr($title, 0, 200, 'UTF-8') : substr($title, 0, 200);
}

/**
 * Extract visible body text along with byte-offset block boundaries.
 *
 * Splits visible text on block-level and void HTML elements so that context
 * extraction in detectLoremIpsum() can stay within the match's logical block
 * (e.g., <p>, <h1>-<h6>, <li>, <td>) instead of leaking across headings,
 * navigation bars, or adjacent paragraphs.
 *
 * @param  string $html Raw HTML fetched from a page.
 * @return array{text: string, blocks: array<int, array{start: int, end: int}>}
 */
function _extractVisibleBodyWithBlocks(string $html): array {
    // 1. Extract <body> content; fall back to full HTML when no body tag present.
    if (preg_match('/<body\b[^>]*>(.*)<\/body>/is', $html, $bodyMatch)) {
        $text = $bodyMatch[1];
    } else {
        $text = $html;
    }

    // 2. Remove non-visible block content (with their inner contents).
    $text = (string)preg_replace('/<(script|style|noscript|template)\b[^>]*>.*?<\/\1>/is', ' ', $text);

    // 3. Remove HTML comments.
    $text = (string)preg_replace('/<!--.*?-->/s', ' ', $text);

    // Ensure no literal ASCII record separator interferes with block splitting.
    $text = str_replace("\x1E", ' ', $text);

    // 4. Replace block-level and void elements with a sentinel so words remain
    //    separated and block boundaries can be tracked accurately.
    $blockElements = 'address|article|aside|blockquote|br|button|caption|col|colgroup|dd|details|'
        . 'dialog|div|dl|dt|fieldset|figcaption|figure|footer|form|h[1-6]|header|'
        . 'hr|label|legend|li|main|nav|ol|optgroup|option|p|pre|section|select|summary|'
        . 'table|tbody|td|textarea|tfoot|th|thead|tr|ul';
    $text = (string)preg_replace('/<\/?\s*(?:' . $blockElements . ')\b[^>]*>/i', "\x1E", $text);

    // 5. Strip all remaining tags (inline elements: <a>, <strong>, <em>, <span>, etc.),
    //    preserving their text content. Attributes (including value="...") are discarded.
    $text = strip_tags($text);

    // 6. Decode HTML entities.
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    // 7. Split by block sentinel, normalize whitespace per block, and record byte offsets
    //    in the joined visible-text string.
    $rawSegments = explode("\x1E", $text);
    $cleanBlocks = [];
    foreach ($rawSegments as $seg) {
        $norm = trim((string)preg_replace('/\s+/', ' ', $seg));
        if ($norm !== '') {
            $cleanBlocks[] = $norm;
        }
    }

    if (empty($cleanBlocks)) {
        return ['text' => '', 'blocks' => []];
    }

    $joined = '';
    $blocks = [];
    foreach ($cleanBlocks as $idx => $blockText) {
        if ($idx > 0) {
            $joined .= ' ';
        }
        $start = strlen($joined);
        $joined .= $blockText;
        $end = strlen($joined);
        $blocks[] = ['start' => $start, 'end' => $end];
    }

    return ['text' => $joined, 'blocks' => $blocks];
}

/**
 * Extract only the visible body text from an HTML document for Lorem Ipsum detection.
 *
 * Result is a deterministic ASCII-safe plain-text string suitable for regex pattern matching.
 * Offsets returned by preg_match_all on this string refer to byte positions in this string.
 *
 * @param  string $html  Raw HTML fetched from a page.
 * @return string        Visible body plain text, possibly empty when page has no visible content.
 */
function extractVisibleBodyText(string $html): string {
    return _extractVisibleBodyWithBlocks($html)['text'];
}

/**
 * Clean a raw HTML slice into normalized plain text for context snippets.
 */
function _cleanContextHtmlSlice($rawSlice, $isBefore) {
    $slice = _ensureUtf8String($rawSlice);

    if ($isBefore) {
        // Drop any partial leading UTF-8 continuation bytes if substr cut mid-character.
        $slice = (string)preg_replace('/^[\x80-\xBF]+/', '', $slice);
        // If slice begins inside an open tag before '<', drop up to first '>'.
        $gtPos = strpos($slice, '>');
        $ltPos = strpos($slice, '<');
        if ($gtPos !== false && ($ltPos === false || $gtPos < $ltPos)) {
            $slice = substr($slice, $gtPos + 1);
        }
    } else {
        // Drop incomplete trailing HTML tag if slice ended inside a tag.
        $slice = (string)preg_replace('/<[^<>]*$/', ' ', $slice);
    }

    $slice = (string)preg_replace('/<!--.*?-->/s', ' ', $slice);
    $slice = (string)preg_replace('/<(script|style|noscript|template)\b[^>]*>.*?<\/\1>/is', ' ', $slice);
    $slice = strip_tags(str_replace('<', ' <', $slice));
    $slice = html_entity_decode($slice, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $slice = _ensureUtf8String($slice);

    $hadLeadingSpace = (bool)preg_match('/^\s/u', $slice);
    $hadTrailingSpace = (bool)preg_match('/\s$/u', $slice);
    $collapsed = trim((string)preg_replace('/\s+/u', ' ', $slice));

    return [
        'text' => $collapsed,
        'had_leading_space' => $hadLeadingSpace,
        'had_trailing_space' => $hadTrailingSpace,
    ];
}

/**
 * Extract bounded, multibyte-safe surrounding context around a match offset,
 * optionally constrained to a single logical block [blockStart, blockEnd].
 */
function _extractBoundedMatchContext($html, int $byteOffset, int $matchLen, string $exactMatch, int $maxContextChars = 60, ?int $blockStart = null, ?int $blockEnd = null) {
    $windowBytes = 400;
    $minBefore = $blockStart !== null ? max(0, $blockStart) : 0;
    $beforeStart = max($minBefore, $byteOffset - $windowBytes);
    $beforeLen = $byteOffset - $beforeStart;
    $rawBefore = $beforeLen > 0 ? substr($html, $beforeStart, $beforeLen) : '';

    $afterStart = $byteOffset + $matchLen;
    $afterBytes = $windowBytes;
    if ($blockEnd !== null) {
        $afterBytes = min($windowBytes, max(0, $blockEnd - $afterStart));
    }
    $rawAfter = $afterBytes > 0 ? substr($html, $afterStart, $afterBytes) : '';
    if ($rawAfter === false) {
        $rawAfter = '';
    }
    if (function_exists('mb_strcut')) {
        $rawAfter = mb_strcut($rawAfter, 0, $windowBytes, 'UTF-8');
    }

    $beforeClean = _cleanContextHtmlSlice($rawBefore, true);
    $afterClean = _cleanContextHtmlSlice($rawAfter, false);

    $beforeText = $beforeClean['text'];
    $afterText = $afterClean['text'];

    $lenFn = function_exists('mb_strlen')
        ? function ($s) { return mb_strlen($s, 'UTF-8'); }
        : 'strlen';
    $subFn = function_exists('mb_substr')
        ? function ($s, $start, $len = null) { return mb_substr($s, $start, $len, 'UTF-8'); }
        : function ($s, $start, $len = null) { return $len === null ? substr($s, $start) : substr($s, $start, $len); };

    $truncatedBefore = false;
    if ($lenFn($beforeText) > $maxContextChars) {
        $beforeText = ltrim($subFn($beforeText, -$maxContextChars, null));
        $truncatedBefore = true;
    }

    $truncatedAfter = false;
    if ($lenFn($afterText) > $maxContextChars) {
        $afterText = rtrim($subFn($afterText, 0, $maxContextChars));
        $truncatedAfter = true;
    }

    $displayMatch = trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(_ensureUtf8String($exactMatch), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    $context = '';
    if ($beforeText !== '') {
        $context .= ($truncatedBefore ? '…' : '') . $beforeText;
        if ($beforeClean['had_trailing_space'] || preg_match('/[A-Za-z0-9]$/u', $beforeText)) {
            $context .= ' ';
        }
    }
    $context .= $displayMatch;
    if ($afterText !== '') {
        if ($afterClean['had_leading_space'] || preg_match('/^[A-Za-z0-9]/u', $afterText)) {
            $context .= ' ';
        }
        $context .= $afterText . ($truncatedAfter ? '…' : '');
    }

    return [
        'normalized_text' => $displayMatch,
        'context_before' => $beforeText,
        'context_after' => $afterText,
        'context' => $context,
    ];
}

/**
 * Detect Lorem Ipsum in HTML content and extract structured finding occurrences with context.
 *
 * Detection now operates on visible body text only (extracted via extractVisibleBodyText()),
 * eliminating false positives from <title>, <meta>, <script>, <style>, HTML comments,
 * <noscript>, <template>, and HTML attribute values.
 *
 * Word-boundary anchors (\b) prevent substring matches such as "dolorem ipsum" triggering
 * the lorem_ipsum pattern.
 *
 * The page_title is still extracted from the raw HTML <title> tag (correct behavior).
 * All finding offsets and context refer to the extracted visible text, not raw HTML bytes.
 *
 * Preserves the existing found/count/details/findings/findings_truncated return keys.
 */
function detectLoremIpsum($html, $url = '', array $options = []) {
    // Word-boundary anchors added before the first and after the last token of each pattern
    // to prevent false positives from substring matches (e.g. "dolorem ipsum" ≠ "lorem ipsum").
    // \b is PCRE ASCII word-boundary; safe here because all Lorem Ipsum patterns are ASCII.
    $patterns = [
        'lorem_ipsum'            => '/\blorem\s+ipsum\b/i',
        'dolor_sit_amet'         => '/\bdolor\s+sit\s+amet\b/i',
        'consectetur_adipiscing' => '/\bconsectetur\s+adipiscing\b/i',
        'sed_do_eiusmod'         => '/\belit[,.]?\s+sed\s+do\s+eiusmod\b/i',
        'tempor_incididunt'      => '/\btempor\s+incididunt\b/i',
        'ut_labore_et_dolore'    => '/\but\s+labore\s+et\s+dolore\b/i',
        'magna_aliqua'           => '/\bmagna\s+aliqua\b/i',
        'ut_enim_ad_minim'       => '/\but\s+enim\s+ad\s+minim\b/i',
        'quis_nostrud'           => '/\bquis\s+nostrud\s+exercitation\b/i',
        'duis_aute_irure'        => '/\bduis\s+aute\s+irure\b/i',
        'excepteur_sint'         => '/\bexcepteur\s+sint\s+occaecat\b/i',
        'nulla_pariatur'         => '/\bnulla\s+pariatur\b/i',
    ];

    $maxContextChars = max(20, min((int)($options['max_context_chars'] ?? 60), 160));
    $maxFindings = max(1, min((int)($options['max_findings'] ?? 100), 500));

    // Extract page title from raw HTML before transforming the content.
    // <title> is intentionally excluded from detection but its value is still surfaced.
    $pageTitle = null;

    // Extract visible body text and logical block boundaries for detection and context.
    // All pattern matching operates on the plain-text string; context extraction is
    // bounded to the match's logical block so unrelated headings/nav/paragraphs do not leak.
    $extracted = _extractVisibleBodyWithBlocks((string)$html);
    $visibleText = $extracted['text'];
    $blocks = $extracted['blocks'];

    $foundCount = 0;
    $details    = [];
    $rawMatches = [];

    foreach ($patterns as $category => $pattern) {
        if (preg_match_all($pattern, $visibleText, $matches, PREG_OFFSET_CAPTURE)) {
            $count       = count($matches[0]);
            $foundCount += $count;
            $details[]   = trim($matches[0][0][0]) . " ({$count}x)";

            foreach ($matches[0] as $match) {
                $rawMatches[] = [
                    'category' => $category,
                    'matched' => (string)$match[0],
                    'offset' => (int)$match[1],
                ];
            }
        }
    }

    if ($foundCount > 0) {
        $pageTitle = extractHtmlPageTitle($html);
    }

    $findings = [];
    $findingsTruncated = false;

    if (!empty($rawMatches)) {
        // Order findings by document position, breaking ties deterministically by category.
        usort($rawMatches, function ($a, $b) {
            if ($a['offset'] === $b['offset']) {
                return strcmp($a['category'], $b['category']);
            }
            return $a['offset'] <=> $b['offset'];
        });

        $sameTextCounts = [];
        $occIndex = 0;
        $blockIdx = 0;
        $blockCount = count($blocks);
        foreach ($rawMatches as $rm) {
            $occIndex++;
            if (count($findings) >= $maxFindings) {
                $findingsTruncated = true;
                break;
            }

            $matchStart = $rm['offset'];
            $matchLen = strlen($rm['matched']);
            $matchLastByte = $matchStart + max(0, $matchLen - 1);

            while ($blockIdx < $blockCount && $blocks[$blockIdx]['end'] <= $matchStart) {
                $blockIdx++;
            }
            $blockStart = null;
            $blockEnd = null;
            if ($blockIdx < $blockCount && $blocks[$blockIdx]['start'] <= $matchStart) {
                $blockStart = $blocks[$blockIdx]['start'];
                $endIdx = $blockIdx;
                while ($endIdx < $blockCount && $blocks[$endIdx]['end'] <= $matchLastByte) {
                    $endIdx++;
                }
                if ($endIdx < $blockCount && $blocks[$endIdx]['start'] <= $matchLastByte) {
                    $blockEnd = $blocks[$endIdx]['end'];
                } else {
                    $blockEnd = $blocks[$blockIdx]['end'];
                }
            }

            $exactMatch = _ensureUtf8String($rm['matched']);
            // Context is extracted from $visibleText within [blockStart, blockEnd].
            $ctx = _extractBoundedMatchContext(
                $visibleText,
                $matchStart,
                $matchLen,
                $exactMatch,
                $maxContextChars,
                $blockStart,
                $blockEnd
            );

            $normKey = function_exists('mb_strtolower')
                ? mb_strtolower($ctx['normalized_text'], 'UTF-8')
                : strtolower($ctx['normalized_text']);
            $sameTextCounts[$normKey] = ($sameTextCounts[$normKey] ?? 0) + 1;

            $findings[] = [
                'id' => substr(sha1((string)$url . '|' . $rm['category'] . '|' . $rm['offset'] . '|' . $occIndex), 0, 12),
                'matched_text' => $exactMatch,
                'normalized_text' => $ctx['normalized_text'],
                'category' => $rm['category'],
                'occurrence_index' => $occIndex,
                'same_text_index' => $sameTextCounts[$normKey],
                'position' => $rm['offset'],
                'context_before' => $ctx['context_before'],
                'context_after' => $ctx['context_after'],
                'context' => $ctx['context'],
                'url' => (string)$url,
                'page_title' => $pageTitle,
            ];
        }
    }

    return [
        'found'              => $foundCount > 0,
        'count'              => $foundCount,
        'details'            => implode(', ', $details),
        'page_title'         => $pageTitle,
        'findings'           => $findings,
        'findings_truncated' => $findingsTruncated,
    ];
}