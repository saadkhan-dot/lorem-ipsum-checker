<?php
/**
 * Sitemap Helper Module
 * Handles URL safety validation, robots.txt discovery, gzip/XML/TXT sitemap parsing,
 * recursive sitemap indexes, RSS/Atom supplementary feeds, crawl fallback, and URL normalization.
 */

// ─── CONFIGURATION & LIMITS ──────────────────────────────────────────────────

/**
 * Load discovery configuration from config.php with hard safety caps.
 */
function loadDiscoveryConfig(?array $override = null) {
    $fileConfig = [];
    $configFile = dirname(__DIR__) . '/config.php';
    if (file_exists($configFile)) {
        $loaded = @include $configFile;
        if (is_array($loaded)) {
            $fileConfig = $loaded;
        }
    }

    if ($override) {
        $fileConfig = array_replace_recursive($fileConfig, $override);
    }

    $crawler = $fileConfig['crawler'] ?? [];
    $sitemap = $fileConfig['sitemap'] ?? [];
    $security = $fileConfig['security'] ?? [];
    $api = $fileConfig['api'] ?? [];

    $defaultCommon = [
        '/sitemap.xml',
        '/sitemap_index.xml',
        '/sitemap-index.xml',
        '/sitemap.txt',
        '/sitemaps/sitemap.xml',
        '/wp-sitemap.xml',
        '/sitemap1.xml',
        '/sitemap.xml.gz',
    ];

    $configuredLocations = is_array($sitemap['common_locations'] ?? null)
        ? $sitemap['common_locations']
        : $defaultCommon;

    $mergedLocations = [];
    foreach (array_merge($configuredLocations, $defaultCommon) as $loc) {
        if (is_string($loc) && trim($loc) !== '') {
            $clean = '/' . ltrim(trim($loc), '/');
            $mergedLocations[$clean] = $clean;
        }
        if (count($mergedLocations) >= 12) {
            break;
        }
    }

    return [
        'user_agent' => (string)($api['user_agent'] ?? 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'),
        'timeout' => max(3, min((int)($crawler['timeout'] ?? 30), 60)),
        'follow_redirects' => array_key_exists('follow_redirects', $crawler) ? (bool)$crawler['follow_redirects'] : true,
        'verify_ssl' => array_key_exists('verify_ssl', $crawler) ? (bool)$crawler['verify_ssl'] : true,
        'max_retries' => max(1, min((int)($crawler['max_retries'] ?? 3), 5)),
        'retry_delay' => max(0, min((int)($crawler['retry_delay'] ?? 2), 10)),
        'max_retry_after' => max(1, min((int)($crawler['max_retry_after'] ?? 15), 30)),
        'max_redirects' => max(0, min((int)($crawler['max_redirects'] ?? 5), 10)),
        'js_shell_min_text_length' => max(10, min((int)($crawler['js_shell_min_text_length'] ?? 40), 200)),
        'concurrency' => max(1, min((int)($crawler['concurrency'] ?? 5), 10)),
        'per_host_concurrency' => max(1, min((int)($crawler['per_host_concurrency'] ?? 2), 3)),
        'scheduler_poll_ms' => max(10, min((int)($crawler['scheduler_poll_ms'] ?? 50), 500)),
        'crawl_max_urls' => max(1, min((int)($crawler['max_urls'] ?? 100), 1000)),
        'crawl_max_depth' => max(0, min((int)($crawler['max_depth'] ?? 2), 10)),
        'crawl_max_query_params' => max(1, min((int)($crawler['max_query_params'] ?? 4), 10)),
        'crawl_max_query_variants' => max(1, min((int)($crawler['max_query_variants'] ?? 5), 25)),
        'crawl_max_pagination_page' => max(1, min((int)($crawler['max_pagination_page'] ?? 15), 50)),
        'max_urls' => max(1, min((int)($sitemap['max_urls'] ?? 500), 5000)),
        'max_sitemap_size' => max(1024, min((int)($sitemap['max_size'] ?? (10 * 1024 * 1024)), 15 * 1024 * 1024)),
        'max_sitemap_depth' => max(1, min((int)($sitemap['max_depth'] ?? 5), 10)),
        'max_sitemaps' => max(1, min((int)($sitemap['max_sitemaps'] ?? 50), 100)),
        'max_feed_entries' => max(1, min((int)($sitemap['max_feed_entries'] ?? 100), 500)),
        'min_discovery_urls' => max(1, min((int)($sitemap['min_discovery_urls'] ?? 5), 50)),
        'common_locations' => array_values($mergedLocations),
        'allowed_domains' => array_values(array_filter(array_map('strtolower', (array)($security['allowed_domains'] ?? [])))),
        'blocked_domains' => array_values(array_filter(array_map('strtolower', (array)($security['blocked_domains'] ?? [])))),
    ];
}

// ─── URL SAFETY & SCOPE VALIDATION ───────────────────────────────────────────

/**
 * Determine whether an IP address is private, loopback, link-local, multicast, or reserved.
 */
function isPrivateOrRestrictedIp($ip) {
    if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP)) {
        return true;
    }

    // Unwrap IPv4-mapped IPv6 addresses (e.g. ::ffff:127.0.0.1).
    if (stripos($ip, '::ffff:') === 0) {
        $mapped = substr($ip, 7);
        if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = $mapped;
        }
    }

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return true;
    }

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $long = ip2long($ip);
        if ($long === false) {
            return true;
        }
        $extraRestrictedCidrs = [
            ['0.0.0.0', 8],       // "This" network
            ['100.64.0.0', 10],   // Carrier-grade NAT (RFC 6598)
            ['127.0.0.0', 8],     // Loopback
            ['169.254.0.0', 16],  // Link-local / cloud metadata
            ['192.0.0.0', 24],    // IETF protocol assignments
            ['192.0.2.0', 24],    // TEST-NET-1
            ['198.18.0.0', 15],   // Benchmarking
            ['198.51.100.0', 24], // TEST-NET-2
            ['203.0.113.0', 24],  // TEST-NET-3
            ['224.0.0.0', 4],     // Multicast
            ['240.0.0.0', 4],     // Reserved / Broadcast
        ];
        foreach ($extraRestrictedCidrs as [$net, $mask]) {
            $netLong = ip2long($net);
            $maskLong = -1 << (32 - $mask);
            if (($long & $maskLong) === ($netLong & $maskLong)) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Resolve hostnames to IPv4/IPv6 addresses for SSRF validation.
 * Supports an injectable 'ip_resolver' callable in $options for deterministic tests.
 */
function _resolveHostIps($host, array $options = []) {
    if (isset($options['ip_resolver']) && is_callable($options['ip_resolver'])) {
        return (array)$options['ip_resolver']($host);
    }

    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return [$host];
    }

    $ips = [];
    if (function_exists('dns_get_record')) {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (!empty($rec['ip'])) {
                    $ips[] = $rec['ip'];
                } elseif (!empty($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
    }

    if (empty($ips)) {
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
    }

    return array_values(array_unique($ips));
}

/**
 * Extract normalized host+port authority for scope comparison.
 */
function getUrlHostScopeKey($url) {
    $parts = @parse_url((string)$url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
        return null;
    }
    $scheme = strtolower($parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return null;
    }
    $host = strtolower(trim($parts['host'], '[]'));
    $port = $parts['port'] ?? null;
    if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
        $port = null;
    }
    return $host . ($port ? ':' . $port : '');
}

/**
 * Check whether $candidateUrl belongs to the same allowed host scope as $baseUrl.
 */
function isUrlInScope($candidateUrl, $baseUrl) {
    $baseKey = getUrlHostScopeKey($baseUrl);
    $candKey = getUrlHostScopeKey($candidateUrl);
    return $baseKey !== null && $candKey !== null && $baseKey === $candKey;
}

/**
 * Determine whether a redirect from $originalUrl to $candidateUrl is eligible
 * to establish a canonical entry URL.
 *
 * Permits:
 * - Same-host redirects (e.g. path canonicalization or http -> https)
 * - www <-> apex redirects for the same domain (e.g. www.example.com <-> example.com)
 *
 * Rejects:
 * - HTTPS -> HTTP scheme downgrades
 * - Port changes
 * - Arbitrary subdomains or unrelated external domains
 * - IP-address host mismatches
 */
function isCanonicalEntryRedirectEligible($originalUrl, $candidateUrl) {
    $orig = @parse_url((string)$originalUrl);
    $cand = @parse_url((string)$candidateUrl);
    if (!$orig || !$cand || empty($orig['scheme']) || empty($cand['scheme']) || empty($orig['host']) || empty($cand['host'])) {
        return false;
    }

    $origScheme = strtolower($orig['scheme']);
    $candScheme = strtolower($cand['scheme']);
    if (!in_array($origScheme, ['http', 'https'], true) || !in_array($candScheme, ['http', 'https'], true)) {
        return false;
    }
    // Disallow insecure HTTPS -> HTTP downgrade.
    if ($origScheme === 'https' && $candScheme === 'http') {
        return false;
    }

    $origPort = $orig['port'] ?? null;
    if (($origScheme === 'http' && $origPort === 80) || ($origScheme === 'https' && $origPort === 443)) {
        $origPort = null;
    }
    $candPort = $cand['port'] ?? null;
    if (($candScheme === 'http' && $candPort === 80) || ($candScheme === 'https' && $candPort === 443)) {
        $candPort = null;
    }
    if ($origPort !== $candPort) {
        return false;
    }

    $origHost = strtolower(trim($orig['host'], '[]'));
    $candHost = strtolower(trim($cand['host'], '[]'));
    if ($origHost === $candHost) {
        return true;
    }

    if (filter_var($origHost, FILTER_VALIDATE_IP) !== false || filter_var($candHost, FILTER_VALIDATE_IP) !== false) {
        return false;
    }

    $origApex = (strpos($origHost, 'www.') === 0) ? substr($origHost, 4) : $origHost;
    $candApex = (strpos($candHost, 'www.') === 0) ? substr($candHost, 4) : $candHost;
    if ($origApex === '' || strpos($origApex, '.') === false) {
        return false;
    }

    return $origApex === $candApex;
}

/**
 * Check whether a URL points to a known non-HTML/non-XML binary asset.
 */
function isBinaryAssetUrl($url, $allowGzip = false) {
    $path = strtolower((string)(parse_url((string)$url, PHP_URL_PATH) ?? ''));
    if ($path === '') {
        return false;
    }
    if ($allowGzip && substr($path, -7) === '.xml.gz') {
        return false;
    }
    $binaryExts = [
        'zip', 'tar', 'gz', 'tgz', 'rar', '7z', 'bz2', 'xz',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'bmp', 'avif',
        'mp3', 'wav', 'ogg', 'mp4', 'webm', 'avi', 'mov',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
        'exe', 'dmg', 'iso', 'bin', 'apk',
        'css', 'js', 'map',
    ];
    $ext = pathinfo($path, PATHINFO_EXTENSION);
    return $ext !== '' && in_array($ext, $binaryExts, true);
}

/**
 * Validate a remote HTTP(S) URL for SSRF safety, allowed/blocked domains, and optional scope.
 *
 * @return array ['ok' => bool, 'url' => ?string, 'error' => ?string]
 */
function validateSafeRemoteUrl($url, array $options = []) {
    $normalized = normalizeUrl($url, $options['base_url'] ?? $url);
    if (!$normalized) {
        return ['ok' => false, 'url' => null, 'error' => 'Invalid or unsupported URL'];
    }

    $parts = parse_url($normalized);
    $host = strtolower(trim($parts['host'] ?? '', '[]'));
    if ($host === '') {
        return ['ok' => false, 'url' => null, 'error' => 'Missing URL host'];
    }

    // Reject local/internal hostnames explicitly.
    if ($host === 'localhost'
        || substr($host, -10) === '.localhost'
        || substr($host, -6) === '.local'
        || substr($host, -9) === '.internal'
    ) {
        return ['ok' => false, 'url' => null, 'error' => 'Restricted local hostname'];
    }

    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $blocked = $cfg['blocked_domains'] ?? [];
    foreach ($blocked as $b) {
        if ($b !== '' && ($host === $b || substr($host, -strlen('.' . $b)) === '.' . $b)) {
            return ['ok' => false, 'url' => null, 'error' => 'Domain is blocked by security policy'];
        }
    }

    $allowed = $cfg['allowed_domains'] ?? [];
    if (!empty($allowed)) {
        $matched = false;
        foreach ($allowed as $a) {
            if ($a !== '' && ($host === $a || substr($host, -strlen('.' . $a)) === '.' . $a)) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            return ['ok' => false, 'url' => null, 'error' => 'Domain is not in allowed_domains'];
        }
    }

    if (!empty($options['canonical_scope_base_url'])) {
        if (!isCanonicalEntryRedirectEligible($options['canonical_scope_base_url'], $normalized)) {
            return ['ok' => false, 'url' => null, 'error' => 'Redirect target is outside canonical entry scope'];
        }
    } elseif (!empty($options['scope_base_url']) && !isUrlInScope($normalized, $options['scope_base_url'])) {
        return ['ok' => false, 'url' => null, 'error' => 'URL is outside allowed target scope'];
    }

    // Validate IP literal or DNS resolution unless explicitly skipped for offline syntactic check.
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        if (isPrivateOrRestrictedIp($host)) {
            return ['ok' => false, 'url' => null, 'error' => 'Restricted IP address'];
        }
    } elseif (empty($options['skip_dns'])) {
        $ips = _resolveHostIps($host, $options);
        if (empty($ips)) {
            return ['ok' => false, 'url' => null, 'error' => 'Failed to resolve host IP'];
        }
        foreach ($ips as $ip) {
            if (isPrivateOrRestrictedIp($ip)) {
                return ['ok' => false, 'url' => null, 'error' => 'Host resolves to restricted IP address'];
            }
        }
    }

    return ['ok' => true, 'url' => $normalized, 'error' => null];
}

// ─── SAFE HTTP TRANSPORT & DISCOVERY FETCHER ──────────────────────────────────

/**
 * Parse an HTTP Retry-After header (delta-seconds or HTTP-date) into non-negative seconds.
 */
function parseRetryAfterHeader($value, ?int $now = null) {
    $value = trim((string)$value);
    if ($value === '') {
        return null;
    }
    if (ctype_digit($value)) {
        return max(0, (int)$value);
    }
    $ts = strtotime($value);
    if ($ts !== false) {
        $nowTs = $now ?? time();
        return max(0, $ts - $nowTs);
    }
    return null;
}

/**
 * Prepare a validated cURL handle and per-hop transfer state for a single HTTP hop.
 * Reused by both sequential _executeSafeHttpRequest() and concurrent curl_multi fetching.
 *
 * @return array ['ok' => bool, 'url' => string, 'ch' => ?CurlHandle, 'state' => ?stdClass, 'error_type' => ?string, 'error' => ?string]
 */
function _prepareSafeHttpHop($url, array $options = []) {
    $safe = validateSafeRemoteUrl($url, $options);
    if (!$safe['ok']) {
        return [
            'ok' => false,
            'url' => (string)$url,
            'ch' => null,
            'state' => null,
            'error_type' => 'unsafe_url',
            'error' => $safe['error'],
        ];
    }

    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $maxBytes = (int)($options['max_bytes'] ?? $cfg['max_sitemap_size']);
    $timeout = (int)($options['timeout'] ?? $cfg['timeout']);
    $userAgent = (string)($options['user_agent'] ?? $cfg['user_agent']);
    $headers = is_array($options['headers'] ?? null) ? $options['headers'] : [];
    $useCookies = !empty($options['cookies']);

    $state = new stdClass();
    $state->url = $safe['url'];
    $state->body = '';
    $state->sizeExceeded = false;
    $state->locationHeader = null;
    $state->retryAfter = null;

    $ch = curl_init();
    $curlOpts = [
        CURLOPT_URL => $safe['url'],
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
        CURLOPT_SSL_VERIFYPEER => !empty($cfg['verify_ssl']),
        CURLOPT_SSL_VERIFYHOST => !empty($cfg['verify_ssl']) ? 2 : 0,
        CURLOPT_USERAGENT => $userAgent,
        CURLOPT_ENCODING => $options['encoding'] ?? '',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use ($state) {
            $len = strlen($headerLine);
            $parts = explode(':', $headerLine, 2);
            if (count($parts) === 2) {
                $name = strtolower(trim($parts[0]));
                $val = trim($parts[1]);
                if ($name === 'location') {
                    $state->locationHeader = $val;
                } elseif ($name === 'retry-after') {
                    $state->retryAfter = parseRetryAfterHeader($val);
                }
            }
            return $len;
        },
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use ($state, $maxBytes) {
            $chunkLen = strlen($chunk);
            if (strlen($state->body) + $chunkLen > $maxBytes) {
                $state->sizeExceeded = true;
                return 0;
            }
            $state->body .= $chunk;
            return $chunkLen;
        },
    ];

    if (!empty($headers)) {
        $curlOpts[CURLOPT_HTTPHEADER] = $headers;
    }
    if ($useCookies) {
        $curlOpts[CURLOPT_COOKIEFILE] = '';
        $curlOpts[CURLOPT_COOKIEJAR] = '';
    }
    curl_setopt_array($ch, $curlOpts);

    return [
        'ok' => true,
        'url' => $safe['url'],
        'ch' => $ch,
        'state' => $state,
        'error_type' => null,
        'error' => null,
    ];
}

/**
 * Finalize a completed single HTTP hop (sequential or multi-handle) and classify redirects/errors.
 */
function _finalizeSafeHttpHop($ch, $state, $curlErr, array $options = []) {
    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $followRedirects = array_key_exists('follow_redirects', $options)
        ? (bool)$options['follow_redirects']
        : (bool)$cfg['follow_redirects'];

    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = strtolower((string)(curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?? ''));
    if ($curlErr === '') {
        $curlErr = curl_error($ch);
    }
    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    }

    $currentUrl = $state->url;
    if ($state->sizeExceeded) {
        return [
            'ok' => false,
            'code' => $httpCode,
            'content' => null,
            'content_type' => $contentType,
            'retry_after' => $state->retryAfter,
            'effective_url' => $currentUrl,
            'error_type' => 'size_exceeded',
            'error' => 'Response exceeds maximum allowed size',
        ];
    }

    if ($curlErr !== '') {
        $errType = (stripos($curlErr, 'timed out') !== false || stripos($curlErr, 'timeout') !== false)
            ? 'timeout'
            : 'curl_error';
        return [
            'ok' => false,
            'code' => $httpCode,
            'content' => null,
            'content_type' => $contentType,
            'retry_after' => $state->retryAfter,
            'effective_url' => $currentUrl,
            'error_type' => $errType,
            'error' => "cURL error: {$curlErr}",
        ];
    }

    if ($followRedirects && in_array($httpCode, [301, 302, 303, 307, 308], true) && $state->locationHeader !== null && $state->locationHeader !== '') {
        $nextUrl = normalizeUrl($state->locationHeader, $currentUrl);
        if (!$nextUrl) {
            return [
                'ok' => false,
                'code' => $httpCode,
                'content' => null,
                'content_type' => $contentType,
                'retry_after' => $state->retryAfter,
                'effective_url' => $currentUrl,
                'error_type' => 'http_error',
                'error' => 'Invalid redirect location',
            ];
        }
        return [
            'ok' => false,
            'redirect_next' => $nextUrl,
            'code' => $httpCode,
            'content' => null,
            'content_type' => $contentType,
            'retry_after' => $state->retryAfter,
            'effective_url' => $currentUrl,
            'error_type' => null,
            'error' => null,
        ];
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        return [
            'ok' => false,
            'code' => $httpCode,
            'content' => $state->body !== '' ? $state->body : null,
            'content_type' => $contentType,
            'retry_after' => $state->retryAfter,
            'effective_url' => $currentUrl,
            'error_type' => 'http_error',
            'error' => "HTTP {$httpCode}",
        ];
    }

    return [
        'ok' => true,
        'code' => $httpCode,
        'content' => $state->body,
        'content_type' => $contentType,
        'retry_after' => $state->retryAfter,
        'effective_url' => $currentUrl,
        'error_type' => null,
        'error' => null,
    ];
}

/**
 * Shared safe HTTP transport used by sitemap discovery, crawl fallback, and page checking.
 * - Validates initial URL and every redirect target against SSRF/IP/scope rules
 * - Detects redirect loops and enforces max redirect hop limit
 * - Streams body with a hard byte limit
 * - Captures status code, Content-Type, Retry-After, and response body (even on 4xx/5xx)
 * - Supports a mock 'fetcher' callback in $options for deterministic offline testing
 *
 * @return array [
 *   'ok' => bool, 'code' => int, 'content' => ?string, 'content_type' => string,
 *   'retry_after' => ?int, 'effective_url' => string, 'error_type' => ?string, 'error' => ?string
 * ]
 */
function _executeSafeHttpRequest($url, array $options = []) {
    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $maxBytes = (int)($options['max_bytes'] ?? $cfg['max_sitemap_size']);
    $followRedirects = array_key_exists('follow_redirects', $options)
        ? (bool)$options['follow_redirects']
        : (bool)$cfg['follow_redirects'];
    $maxRedirects = (int)($options['max_redirects'] ?? ($cfg['max_redirects'] ?? 5));

    $visitedUrls = [];
    $currentUrl = $url;

    for ($hop = 0; $hop <= $maxRedirects; $hop++) {
        if (isset($options['fetcher']) && is_callable($options['fetcher'])) {
            $safe = validateSafeRemoteUrl($currentUrl, $options);
            if (!$safe['ok']) {
                return [
                    'ok' => false, 'code' => 0, 'content' => null, 'content_type' => '',
                    'retry_after' => null, 'effective_url' => (string)$currentUrl,
                    'error_type' => 'unsafe_url', 'error' => $safe['error'],
                ];
            }
            $currentUrl = $safe['url'];
            if (isset($visitedUrls[$currentUrl])) {
                return [
                    'ok' => false, 'code' => 0, 'content' => null, 'content_type' => '',
                    'retry_after' => null, 'effective_url' => $currentUrl,
                    'error_type' => 'redirect_loop', 'error' => 'Redirect loop detected',
                ];
            }
            $visitedUrls[$currentUrl] = true;

            $mock = $options['fetcher']($currentUrl, $options);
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
                $errType = (stripos($curlErr, 'timed out') !== false || stripos($curlErr, 'timeout') !== false) ? 'timeout' : 'curl_error';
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
                $currentUrl = $nextUrl;
                continue;
            }
            if ($httpCode < 200 || $httpCode >= 300) {
                return [
                    'ok' => false, 'code' => $httpCode, 'content' => is_string($rawBody) && $rawBody !== '' ? $rawBody : null,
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

        $normCheck = validateSafeRemoteUrl($currentUrl, $options);
        if (!$normCheck['ok']) {
            return [
                'ok' => false, 'code' => 0, 'content' => null, 'content_type' => '',
                'retry_after' => null, 'effective_url' => (string)$currentUrl,
                'error_type' => 'unsafe_url', 'error' => $normCheck['error'],
            ];
        }
        $currentUrl = $normCheck['url'];
        if (isset($visitedUrls[$currentUrl])) {
            return [
                'ok' => false, 'code' => 0, 'content' => null, 'content_type' => '',
                'retry_after' => null, 'effective_url' => $currentUrl,
                'error_type' => 'redirect_loop', 'error' => 'Redirect loop detected',
            ];
        }
        $visitedUrls[$currentUrl] = true;

        $prep = _prepareSafeHttpHop($currentUrl, $options);
        if (!$prep['ok']) {
            return [
                'ok' => false, 'code' => 0, 'content' => null, 'content_type' => '',
                'retry_after' => null, 'effective_url' => $currentUrl,
                'error_type' => $prep['error_type'], 'error' => $prep['error'],
            ];
        }

        $ch = $prep['ch'];
        $state = $prep['state'];
        curl_exec($ch);
        $curlErr = curl_error($ch);
        $hopRes = _finalizeSafeHttpHop($ch, $state, $curlErr, $options);

        if (!empty($hopRes['redirect_next'])) {
            $currentUrl = $hopRes['redirect_next'];
            continue;
        }
        return $hopRes;
    }

    return [
        'ok' => false,
        'code' => 0,
        'content' => null,
        'content_type' => '',
        'retry_after' => null,
        'effective_url' => $currentUrl,
        'error_type' => 'too_many_redirects',
        'error' => 'Too many redirects',
    ];
}

/**
 * Fetch a discovery resource (robots.txt, sitemap, feed, or HTML page) safely.
 * Returns content only on 2xx success.
 *
 * @return array ['ok' => bool, 'code' => int, 'content' => ?string, 'content_type' => string, 'effective_url' => string, 'error' => ?string]
 */
function fetchDiscoveryResource($url, array $options = []) {
    $res = _executeSafeHttpRequest($url, $options);
    return [
        'ok' => $res['ok'],
        'code' => $res['code'],
        'content' => $res['ok'] ? $res['content'] : null,
        'content_type' => $res['content_type'],
        'effective_url' => $res['effective_url'],
        'error' => $res['error'],
    ];
}

// ─── GZIP & CONTENT HELPERS ──────────────────────────────────────────────────

/**
 * Decode gzip-compressed sitemap content safely with decompression-bomb protection.
 *
 * @return array ['ok' => bool, 'content' => ?string, 'compressed' => bool, 'error' => ?string]
 */
function decodeSitemapPayload($content, $url = '', $contentType = '', $maxUncompressedBytes = 10485760) {
    if (!is_string($content) || $content === '') {
        return ['ok' => false, 'content' => null, 'compressed' => false, 'error' => 'Empty sitemap content'];
    }

    $hasGzipMagic = (strlen($content) >= 2 && substr($content, 0, 2) === "\x1f\x8b");
    $urlLower = strtolower((string)parse_url((string)$url, PHP_URL_PATH));
    $ctLower = strtolower((string)$contentType);
    $expectsGzip = $hasGzipMagic
        || substr($urlLower, -3) === '.gz'
        || strpos($ctLower, 'gzip') !== false;

    if (!$expectsGzip) {
        return ['ok' => true, 'content' => $content, 'compressed' => false, 'error' => null];
    }

    // If server/curl already transparently decoded .xml.gz into plain XML/text, accept it.
    if (!$hasGzipMagic) {
        $trimmed = ltrim($content);
        if (strpos($trimmed, '<?xml') === 0 || strpos($trimmed, '<urlset') !== false || strpos($trimmed, '<sitemapindex') !== false) {
            return ['ok' => true, 'content' => $content, 'compressed' => false, 'error' => null];
        }
        return ['ok' => false, 'content' => null, 'compressed' => true, 'error' => 'Invalid gzip header'];
    }

    if (!function_exists('gzdecode')) {
        return ['ok' => false, 'content' => null, 'compressed' => true, 'error' => 'zlib extension unavailable for gzip decompression'];
    }

    // Decode with a hard +1 byte cap so oversized/bomb payloads fail without allocating unbounded memory.
    $decoded = @gzdecode($content, $maxUncompressedBytes + 1);
    if ($decoded === false) {
        return ['ok' => false, 'content' => null, 'compressed' => true, 'error' => 'Failed to decompress gzip sitemap (corrupt or oversized)'];
    }

    if (strlen($decoded) > $maxUncompressedBytes) {
        unset($decoded);
        return ['ok' => false, 'content' => null, 'compressed' => true, 'error' => 'Decompressed sitemap exceeds maximum allowed size'];
    }

    if (trim($decoded) === '') {
        return ['ok' => false, 'content' => null, 'compressed' => true, 'error' => 'Decompressed sitemap is empty'];
    }

    return ['ok' => true, 'content' => $decoded, 'compressed' => true, 'error' => null];
}

/**
 * Determine if a response looks like an HTML document rather than XML/TXT sitemap data.
 */
function _looksLikeHtmlResponse($content, $contentType = '') {
    $ctLower = strtolower((string)$contentType);
    if (strpos($ctLower, 'text/html') !== false || strpos($ctLower, 'application/xhtml+xml') !== false) {
        return true;
    }
    $head = strtolower(ltrim(substr((string)$content, 0, 512)));
    return strpos($head, '<!doctype html') === 0 || strpos($head, '<html') === 0;
}

/**
 * Parse a plain-text sitemap (/sitemap.txt) into validated in-scope URLs.
 */
function parseTextSitemap($content, $sitemapUrl, $baseUrl, array $options = []) {
    if (!is_string($content) || trim($content) === '' || _looksLikeHtmlResponse($content)) {
        return [];
    }
    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $maxUrls = (int)($options['max_urls'] ?? $cfg['max_urls']);

    $urls = [];
    $lines = preg_split('/\r\n|\r|\n/', $content);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) {
            continue;
        }
        $candidate = normalizeUrl($line, $sitemapUrl);
        if (!$candidate || !isUrlInScope($candidate, $baseUrl) || isBinaryAssetUrl($candidate)) {
            continue;
        }
        $urls[$candidate] = $candidate;
        if (count($urls) >= $maxUrls) {
            break;
        }
    }
    return array_values($urls);
}

// ─── ROBOTS.TXT DISCOVERY ────────────────────────────────────────────────────

/**
 * Discover and validate sitemap URLs declared in the target origin's robots.txt.
 */
function discoverSitemapsFromRobotsTxt($projectId, $baseUrl, array $options = []) {
    $baseUrl = normalizeUrl($baseUrl, $baseUrl);
    if (!$baseUrl) {
        return [];
    }

    $parts = parse_url($baseUrl);
    $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $robotsUrl = $origin . '/robots.txt';

    $safeRobots = validateSafeRemoteUrl($robotsUrl, $options);
    if (!$safeRobots['ok']) {
        logMessage($projectId, 'WARNING', "Skipping unsafe robots.txt URL: " . $safeRobots['error']);
        return [];
    }

    logMessage($projectId, 'INFO', "Checking robots.txt: {$robotsUrl}");
    $fetchOpts = $options;
    $fetchOpts['max_bytes'] = min((int)($options['max_bytes'] ?? 524288), 524288);
    $res = fetchDiscoveryResource($robotsUrl, $fetchOpts);
    if (!$res['ok'] || !is_string($res['content']) || trim($res['content']) === '') {
        logMessage($projectId, 'INFO', "robots.txt unavailable or empty ({$res['error']})");
        return [];
    }

    if (_looksLikeHtmlResponse($res['content'], $res['content_type'])) {
        logMessage($projectId, 'INFO', "Ignoring HTML response at robots.txt");
        return [];
    }

    $sitemaps = [];
    $lines = preg_split('/\r\n|\r|\n/', $res['content']);
    foreach ($lines as $line) {
        // Strip UTF-8 BOM and comments.
        $line = preg_replace('/^\xEF\xBB\xBF/', '', $line);
        $line = trim(preg_replace('/\s+#.*$/', '', $line));
        if ($line === '') {
            continue;
        }

        if (preg_match('/^sitemap\s*:\s*(\S+)/i', $line, $m)) {
            $rawLoc = trim($m[1]);
            $candidate = normalizeUrl($rawLoc, $robotsUrl);
            if (!$candidate) {
                logMessage($projectId, 'WARNING', "Ignoring invalid sitemap directive in robots.txt: {$rawLoc}");
                continue;
            }
            $safe = validateSafeRemoteUrl($candidate, array_merge($options, ['scope_base_url' => $baseUrl]));
            if (!$safe['ok']) {
                logMessage($projectId, 'WARNING', "Ignoring unsafe/out-of-scope sitemap in robots.txt ({$candidate}): {$safe['error']}");
                continue;
            }
            $sitemaps[$safe['url']] = $safe['url'];
        }
    }

    if (!empty($sitemaps)) {
        logMessage($projectId, 'SUCCESS', "Found " . count($sitemaps) . " sitemap directive(s) in robots.txt");
    }

    return array_values($sitemaps);
}

// ─── SITEMAP PARSING & DISCOVERY ─────────────────────────────────────────────

/**
 * Parse a fetched sitemap response (XML, gzipped XML, or plain-text) into URLs.
 */
function _parseFetchedSitemap($projectId, array $fetchRes, $sitemapUrl, $baseUrl, &$visitedSitemaps, array $options = []) {
    if (!$fetchRes['ok'] || !is_string($fetchRes['content'])) {
        return [];
    }

    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $decoded = decodeSitemapPayload(
        $fetchRes['content'],
        $sitemapUrl,
        $fetchRes['content_type'],
        $cfg['max_sitemap_size']
    );
    if (!$decoded['ok']) {
        logMessage($projectId, 'WARNING', "Skipping sitemap {$sitemapUrl}: {$decoded['error']}");
        return [];
    }

    $body = $decoded['content'];
    if (_looksLikeHtmlResponse($body, $decoded['compressed'] ? '' : $fetchRes['content_type'])) {
        return [];
    }

    $isXml = (stripos($body, '<urlset') !== false || stripos($body, '<sitemapindex') !== false);
    if ($isXml) {
        return parseSitemapRecursive($projectId, $body, $sitemapUrl, $visitedSitemaps, array_merge($options, ['scope_base_url' => $baseUrl]), 0);
    }

    $pathLower = strtolower((string)(parse_url($sitemapUrl, PHP_URL_PATH) ?? ''));
    if (substr($pathLower, -4) === '.txt' || strpos($fetchRes['content_type'], 'text/plain') !== false) {
        return parseTextSitemap($body, $sitemapUrl, $baseUrl, $options);
    }

    return [];
}

/**
 * Discover URLs from sitemaps (custom sitemap_url, direct sitemap URL, robots.txt, and common locations).
 * Preserves existing function signature and supports recursive/gzip/TXT sitemaps.
 */
function discoverSitemap($projectId, $baseUrl, array $options = []) {
    logMessage($projectId, 'INFO', "Starting sitemap discovery for: {$baseUrl}");
    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $options['config'] = $cfg;

    $baseUrl = normalizeUrl($baseUrl, $baseUrl);
    if (!$baseUrl) {
        return [];
    }

    $safeBase = validateSafeRemoteUrl($baseUrl, $options);
    if (!$safeBase['ok']) {
        logMessage($projectId, 'ERROR', "Unsafe target URL rejected: {$safeBase['error']}");
        return [];
    }

    $parsedUrl = parse_url($baseUrl);
    $domainUrl = $parsedUrl['scheme'] . '://' . $parsedUrl['host'];
    if (isset($parsedUrl['port'])) {
        $domainUrl .= ':' . $parsedUrl['port'];
    }

    $visitedSitemaps = [];
    $attemptedLocations = [];
    $collected = [];
    $maxUrls = (int)($options['max_urls'] ?? $cfg['max_urls']);

    $trySitemapUrl = function ($candidateUrl) use (
        $projectId,
        $baseUrl,
        &$visitedSitemaps,
        &$attemptedLocations,
        &$collected,
        $options,
        $maxUrls
    ) {
        $norm = normalizeUrl($candidateUrl, $baseUrl);
        if (!$norm || isset($attemptedLocations[$norm])) {
            return false;
        }
        $attemptedLocations[$norm] = true;

        $safe = validateSafeRemoteUrl($norm, array_merge($options, ['scope_base_url' => $baseUrl]));
        if (!$safe['ok']) {
            logMessage($projectId, 'WARNING', "Skipping unsafe sitemap location {$norm}: {$safe['error']}");
            return false;
        }

        logMessage($projectId, 'INFO', "Checking sitemap location: {$norm}");
        $res = fetchDiscoveryResource($norm, $options);
        if (!$res['ok']) {
            return false;
        }

        $parsed = _parseFetchedSitemap($projectId, $res, $norm, $baseUrl, $visitedSitemaps, $options);
        if (empty($parsed)) {
            return false;
        }

        logMessage($projectId, 'SUCCESS', "Valid sitemap found at: {$norm} (" . count($parsed) . " URLs)");
        foreach ($parsed as $u) {
            $collected[$u] = $u;
            if (count($collected) >= $maxUrls) {
                break;
            }
        }
        return true;
    };

    // 1. Explicit project sitemap_url (if provided) and direct sitemap URL if baseUrl itself is a sitemap.
    if (!empty($options['sitemap_url'])) {
        $trySitemapUrl($options['sitemap_url']);
    }

    $basePathLower = strtolower((string)(parse_url($baseUrl, PHP_URL_PATH) ?? ''));
    $looksLikeDirectSitemap = (bool)preg_match('/\.(xml|xml\.gz|txt)$/i', $basePathLower)
        || strpos($basePathLower, 'sitemap') !== false;
    if (empty($collected) && $looksLikeDirectSitemap) {
        $trySitemapUrl($baseUrl);
    }

    // 2. Discover sitemaps via robots.txt declarations when no explicit/direct sitemap succeeded.
    if (empty($collected)) {
        $robotsSitemaps = discoverSitemapsFromRobotsTxt($projectId, $baseUrl, $options);
        foreach ($robotsSitemaps as $rs) {
            $trySitemapUrl($rs);
            if (count($collected) >= $maxUrls) {
                break;
            }
        }
    }

    // 3. Fallback to common sitemap locations only when no sitemap URLs have been found yet.
    if (empty($collected)) {
        foreach ($cfg['common_locations'] as $path) {
            $candidate = $domainUrl . $path;
            if ($trySitemapUrl($candidate)) {
                break; // Stop checking remaining fallback locations once a valid sitemap succeeds.
            }
        }
    }

    return array_values($collected);
}

/**
 * Recursive sitemap parser supporting sitemap indexes, nested indexes, cycle detection,
 * depth/count caps, gzipped child sitemaps, and fault-tolerant child fetching.
 */
function parseSitemapRecursive($projectId, $xmlContent, $sitemapUrl, &$visitedSitemaps = [], array $options = [], $depth = 0) {
    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $options['config'] = $cfg;

    $maxDepth = (int)($options['max_sitemap_depth'] ?? $cfg['max_sitemap_depth']);
    $maxSitemaps = (int)($options['max_sitemaps'] ?? $cfg['max_sitemaps']);
    $maxUrls = (int)($options['max_urls'] ?? $cfg['max_urls']);
    $scopeBase = $options['scope_base_url'] ?? $sitemapUrl;

    if ($depth > $maxDepth) {
        logMessage($projectId, 'WARNING', "Max sitemap recursion depth ({$maxDepth}) reached at: {$sitemapUrl}");
        return [];
    }

    $sitemapUrl = normalizeUrl($sitemapUrl, $sitemapUrl);
    if (!$sitemapUrl || isset($visitedSitemaps[$sitemapUrl])) {
        return [];
    }
    if (count($visitedSitemaps) >= $maxSitemaps) {
        logMessage($projectId, 'WARNING', "Max sitemap count ({$maxSitemaps}) reached");
        return [];
    }
    $visitedSitemaps[$sitemapUrl] = true;

    // Support compressed XML content passed directly to parseSitemapRecursive().
    $decoded = decodeSitemapPayload($xmlContent, $sitemapUrl, '', $cfg['max_sitemap_size']);
    if (!$decoded['ok']) {
        logMessage($projectId, 'WARNING', "Failed decoding sitemap {$sitemapUrl}: {$decoded['error']}");
        return [];
    }
    $xmlContent = $decoded['content'];

    $urls = [];
    try {
        $prevErrors = libxml_use_internal_errors(true);
        $xml = @simplexml_load_string($xmlContent, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);

        if (!$xml) {
            return [];
        }

        $rootName = strtolower($xml->getName());
        $sitemapNodes = isset($xml->sitemap)
            ? $xml->sitemap
            : ($rootName === 'sitemapindex' ? $xml->xpath("/*[local-name()='sitemapindex']/*[local-name()='sitemap']") : []);
        $urlNodes = isset($xml->url)
            ? $xml->url
            : ($rootName === 'urlset' ? $xml->xpath("/*[local-name()='urlset']/*[local-name()='url']") : []);

        if ($rootName === 'sitemapindex' || !empty($sitemapNodes)) {
            logMessage($projectId, 'INFO', "Parsing sitemap index (depth {$depth}): {$sitemapUrl}");
            foreach ($sitemapNodes as $s) {
                if (count($visitedSitemaps) >= $maxSitemaps || count($urls) >= $maxUrls) {
                    break;
                }
                $rawLoc = (string)($s->loc ?? '');
                if ($rawLoc === '') {
                    $locNodes = $s->xpath("./*[local-name()='loc']");
                    if (!empty($locNodes)) {
                        $rawLoc = (string)$locNodes[0];
                    }
                }
                $childUrl = normalizeUrl($rawLoc, $sitemapUrl);
                if (!$childUrl || isset($visitedSitemaps[$childUrl])) {
                    continue;
                }
                $safeChild = validateSafeRemoteUrl($childUrl, array_merge($options, ['scope_base_url' => $scopeBase]));
                if (!$safeChild['ok']) {
                    logMessage($projectId, 'WARNING', "Skipping unsafe/out-of-scope child sitemap {$childUrl}: {$safeChild['error']}");
                    continue;
                }

                $childRes = fetchDiscoveryResource($childUrl, $options);
                if (!$childRes['ok'] || !is_string($childRes['content'])) {
                    logMessage($projectId, 'WARNING', "Failed to fetch child sitemap {$childUrl}: " . ($childRes['error'] ?? 'Unknown error'));
                    continue; // Preserve URLs from other working children.
                }

                $childDecoded = decodeSitemapPayload(
                    $childRes['content'],
                    $childUrl,
                    $childRes['content_type'],
                    $cfg['max_sitemap_size']
                );
                if (!$childDecoded['ok']) {
                    logMessage($projectId, 'WARNING', "Invalid child sitemap {$childUrl}: {$childDecoded['error']}");
                    continue;
                }

                $childUrls = parseSitemapRecursive(
                    $projectId,
                    $childDecoded['content'],
                    $childUrl,
                    $visitedSitemaps,
                    $options,
                    $depth + 1
                );
                foreach ($childUrls as $cu) {
                    $urls[$cu] = $cu;
                    if (count($urls) >= $maxUrls) {
                        break;
                    }
                }
            }
        } elseif ($rootName === 'urlset' || !empty($urlNodes)) {
            foreach ($urlNodes as $u) {
                $rawLoc = (string)($u->loc ?? '');
                if ($rawLoc === '') {
                    $locNodes = $u->xpath("./*[local-name()='loc']");
                    if (!empty($locNodes)) {
                        $rawLoc = (string)$locNodes[0];
                    }
                }
                $candidate = normalizeUrl($rawLoc, $sitemapUrl);
                if (!$candidate) {
                    continue;
                }
                if (!isUrlInScope($candidate, $scopeBase) || isBinaryAssetUrl($candidate)) {
                    continue;
                }
                $urls[$candidate] = $candidate;
                if (count($urls) >= $maxUrls) {
                    break;
                }
            }
        }
    } catch (Exception $e) {
        logMessage($projectId, 'ERROR', "Error parsing XML from {$sitemapUrl}: " . $e->getMessage());
    }

    return array_values($urls);
}

// ─── RSS & ATOM FEED DISCOVERY ───────────────────────────────────────────────

/**
 * Parse an RSS 2.0, RSS 1.0/RDF, or Atom XML feed into validated in-scope page URLs.
 */
function parseFeedUrls($xmlContent, $feedUrl, $baseUrl, array $options = []) {
    if (!is_string($xmlContent) || trim($xmlContent) === '' || _looksLikeHtmlResponse($xmlContent)) {
        return [];
    }

    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $maxEntries = (int)($options['max_feed_entries'] ?? $cfg['max_feed_entries']);

    $prevErrors = libxml_use_internal_errors(true);
    $xml = @simplexml_load_string($xmlContent, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
    libxml_clear_errors();
    libxml_use_internal_errors($prevErrors);

    if (!$xml) {
        return [];
    }

    $root = strtolower($xml->getName());
    $candidates = [];

    if ($root === 'rss' && isset($xml->channel->item)) {
        foreach ($xml->channel->item as $item) {
            $link = trim((string)($item->link ?? ''));
            if ($link !== '') {
                $candidates[] = $link;
            }
            if (count($candidates) >= $maxEntries) {
                break;
            }
        }
    } elseif ($root === 'rdf' || isset($xml->item)) {
        // Handle RSS 1.0 / RDF with default namespace.
        $items = $xml->xpath("/*[local-name()='RDF']/*[local-name()='item']/*[local-name()='link']");
        if (is_array($items)) {
            foreach ($items as $linkNode) {
                $link = trim((string)$linkNode);
                if ($link !== '') {
                    $candidates[] = $link;
                }
                if (count($candidates) >= $maxEntries) {
                    break;
                }
            }
        }
    } elseif ($root === 'feed') {
        $entries = $xml->xpath("/*[local-name()='feed']/*[local-name()='entry']");
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                $links = $entry->xpath("./*[local-name()='link']");
                $chosen = null;
                if (is_array($links)) {
                    foreach ($links as $l) {
                        $attrs = $l->attributes();
                        $rel = strtolower((string)($attrs['rel'] ?? 'alternate'));
                        $href = trim((string)($attrs['href'] ?? ''));
                        if ($href !== '' && ($rel === 'alternate' || $rel === '')) {
                            $chosen = $href;
                            break;
                        }
                        if ($chosen === null && $href !== '') {
                            $chosen = $href;
                        }
                    }
                }
                if ($chosen !== null) {
                    $candidates[] = $chosen;
                }
                if (count($candidates) >= $maxEntries) {
                    break;
                }
            }
        }
    }

    $urls = [];
    foreach ($candidates as $raw) {
        $norm = normalizeUrl($raw, $feedUrl);
        if (!$norm) {
            continue;
        }
        if (!isUrlInScope($norm, $baseUrl) || isBinaryAssetUrl($norm)) {
            continue;
        }
        $urls[$norm] = $norm;
    }

    return array_values($urls);
}

/**
 * Extract RSS/Atom <link rel="alternate"> URLs from an HTML document.
 */
function extractFeedLinksFromHtml($html, $pageUrl, $baseUrl) {
    if (!is_string($html) || trim($html) === '') {
        return [];
    }
    $links = [];
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    foreach ($dom->getElementsByTagName('link') as $node) {
        $rel = strtolower(trim($node->getAttribute('rel')));
        $type = strtolower(trim($node->getAttribute('type')));
        $href = trim($node->getAttribute('href'));
        if ($href === '') {
            continue;
        }
        $isAlt = in_array('alternate', preg_split('/\s+/', $rel), true);
        $isFeedType = strpos($type, 'rss+xml') !== false || strpos($type, 'atom+xml') !== false;
        if ($isAlt && $isFeedType) {
            $norm = normalizeUrl($href, $pageUrl);
            if ($norm && isUrlInScope($norm, $baseUrl) && !isBinaryAssetUrl($norm)) {
                $links[$norm] = $norm;
            }
        }
    }
    return array_values($links);
}

/**
 * Supplementary RSS/Atom feed discovery.
 */
function discoverUrlsFromFeeds($projectId, $baseUrl, array $options = []) {
    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $options['config'] = $cfg;

    $baseUrl = normalizeUrl($baseUrl, $baseUrl);
    if (!$baseUrl) {
        return [];
    }

    $parts = parse_url($baseUrl);
    $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

    $feedCandidates = [];
    if (!empty($options['homepage_html'])) {
        foreach (extractFeedLinksFromHtml($options['homepage_html'], $baseUrl, $baseUrl) as $fl) {
            $feedCandidates[$fl] = $fl;
        }
    }

    foreach (['/feed', '/rss.xml', '/atom.xml', '/feed.xml'] as $path) {
        $u = normalizeUrl($origin . $path, $baseUrl);
        if ($u) {
            $feedCandidates[$u] = $u;
        }
    }

    $urls = [];
    $maxUrls = (int)($options['max_urls'] ?? $cfg['max_urls']);

    foreach (array_slice(array_values($feedCandidates), 0, 6) as $feedUrl) {
        $safe = validateSafeRemoteUrl($feedUrl, array_merge($options, ['scope_base_url' => $baseUrl]));
        if (!$safe['ok']) {
            continue;
        }
        logMessage($projectId, 'INFO', "Checking feed: {$feedUrl}");
        $res = fetchDiscoveryResource($feedUrl, array_merge($options, ['max_bytes' => min($cfg['max_sitemap_size'], 2 * 1024 * 1024)]));
        if (!$res['ok'] || !is_string($res['content'])) {
            continue;
        }
        $feedUrls = parseFeedUrls($res['content'], $feedUrl, $baseUrl, $options);
        if (!empty($feedUrls)) {
            logMessage($projectId, 'SUCCESS', "Extracted " . count($feedUrls) . " URLs from feed: {$feedUrl}");
            foreach ($feedUrls as $fu) {
                $urls[$fu] = $fu;
                if (count($urls) >= $maxUrls) {
                    break 2;
                }
            }
        }
    }

    return array_values($urls);
}

// ─── FALLBACK INTERNAL-LINK CRAWLER ──────────────────────────────────────────

/**
 * Detect common crawler traps (infinite query variants, deep pagination, calendar loops,
 * repeated path segments, and stateful action params) without filtering ordinary pages.
 */
function isLikelyCrawlerTrapUrl($url, array &$pathQueryCounts = [], array $cfg = []) {
    $parts = @parse_url((string)$url);
    if (!$parts || empty($parts['host'])) {
        return true;
    }

    $path = $parts['path'] ?? '/';
    $segments = array_values(array_filter(explode('/', $path), function ($s) {
        return $s !== '';
    }));

    // Excessive path depth or 3+ identical consecutive segments (/foo/foo/foo).
    if (count($segments) > 10) {
        return true;
    }
    if (preg_match('#/([^/]+)/\1/\1(?:/|$)#i', $path)) {
        return true;
    }

    // Calendar date-navigation path traps (/calendar/2026/11/...).
    if (preg_match('#/(?:calendar|events/month|events/day)/\d{4}(?:/\d{1,2})?(?:/\d{1,2})?#i', $path)) {
        return true;
    }

    // Deep pagination traps (/page/16+ or ?page=16+).
    $maxPage = (int)($cfg['crawl_max_pagination_page'] ?? 15);
    if (preg_match('#/page/(\d+)/?$#i', $path, $m) && (int)$m[1] > $maxPage) {
        return true;
    }

    $query = $parts['query'] ?? '';
    if ($query === '') {
        return false;
    }

    parse_str($query, $params);
    $maxParams = (int)($cfg['crawl_max_query_params'] ?? 4);
    if (count($params) > $maxParams) {
        return true;
    }

    $trapKeys = [
        'replytocom', 'add-to-cart', 'remove_item', 'ical', 'outlook-ical',
        'tribe-bar-date', 'sessionid', 'phpsessid', 'jsessionid', 'sid',
        'share', 'like_comment', 'cal_month', 'cal_year',
    ];
    foreach ($params as $key => $val) {
        $lk = strtolower((string)$key);
        if (in_array($lk, $trapKeys, true)) {
            return true;
        }
        if (in_array($lk, ['page', 'paged', 'p'], true) && is_numeric($val) && (int)$val > $maxPage) {
            return true;
        }
        if (in_array($lk, ['year', 'month', 'day', 'monthnum'], true)
            && preg_match('#/(?:calendar|events|archive)#i', $path)
        ) {
            return true;
        }
    }

    $basePathKey = strtolower(($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? '')) . $path;
    $maxVariants = (int)($cfg['crawl_max_query_variants'] ?? 5);
    $currentCount = $pathQueryCounts[$basePathKey] ?? 0;
    if ($currentCount >= $maxVariants) {
        return true;
    }
    $pathQueryCounts[$basePathKey] = $currentCount + 1;

    return false;
}

/**
 * Fallback crawler to generate sitemap URLs using BFS with depth and URL limits.
 * Uses canonical URL keys, scope checks, SSRF safety checks, crawler-trap protection,
 * and binary/non-HTML filtering.
 */
function crawlToGenerateSitemap($projectId, $startUrl, $maxUrls = null, array $options = []) {
    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $options['config'] = $cfg;

    $maxUrls = $maxUrls !== null
        ? max(1, min((int)$maxUrls, 2000))
        : $cfg['crawl_max_urls'];
    $maxDepth = array_key_exists('max_depth', $options)
        ? max(0, min((int)$options['max_depth'], 10))
        : $cfg['crawl_max_depth'];

    $startUrl = normalizeUrl($startUrl, $startUrl);
    if (!$startUrl) {
        return [];
    }

    $safeStart = validateSafeRemoteUrl($startUrl, $options);
    if (!$safeStart['ok']) {
        logMessage($projectId, 'ERROR', "Crawl rejected unsafe start URL: {$safeStart['error']}");
        return [];
    }

    logMessage($projectId, 'INFO', "Starting fallback crawl (Max: {$maxUrls} URLs, Max depth: {$maxDepth})");

    $urls = [];
    $visited = [];
    $queued = [$startUrl => true];
    $queue = [[$startUrl, 0]];
    $pathQueryCounts = [];
    $shouldAbort = $options['should_abort'] ?? null;

    while (!empty($queue) && count($urls) < $maxUrls) {
        if (is_callable($shouldAbort) && $shouldAbort() === 'abort') {
            logMessage($projectId, 'WARNING', "Crawl aborted due to scan stop/deletion");
            break;
        }

        [$currentUrl, $depth] = array_shift($queue);
        $currentKey = normalizeUrl($currentUrl, $currentUrl);
        if (!$currentKey || isset($visited[$currentKey]) || isBinaryAssetUrl($currentKey)) {
            continue;
        }
        unset($queued[$currentKey]);
        $visited[$currentKey] = true;

        logMessage($projectId, 'INFO', "Crawling (depth {$depth}): {$currentKey}");
        if ($depth === 0
            && $currentKey === $startUrl
            && !empty($options['initial_homepage_response'])
            && is_array($options['initial_homepage_response'])
            && !empty($options['initial_homepage_response']['ok'])
            && is_string($options['initial_homepage_response']['content'] ?? null)
            && ($options['initial_homepage_response']['effective_url'] ?? '') === $startUrl
        ) {
            $res = $options['initial_homepage_response'];
        } else {
            $res = fetchDiscoveryResource($currentKey, array_merge($options, ['scope_base_url' => $startUrl]));
        }
        if (!$res['ok'] || !is_string($res['content'])) {
            continue;
        }

        // Skip non-HTML responses (e.g., PDF/ZIP served from extensionless URLs) when Content-Type is explicit.
        if ($res['content_type'] !== ''
            && strpos($res['content_type'], 'text/html') === false
            && strpos($res['content_type'], 'application/xhtml+xml') === false
        ) {
            continue;
        }

        $urls[$currentKey] = $currentKey;

        if ($depth >= $maxDepth || trim($res['content']) === '') {
            continue;
        }

        $prevErrors = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        @$dom->loadHTML($res['content']);
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);

        foreach ($dom->getElementsByTagName('a') as $anchor) {
            $rawHref = trim($anchor->getAttribute('href'));
            if ($rawHref === '' || $rawHref === '#') {
                continue;
            }
            $absoluteLink = normalizeUrl($rawHref, $currentKey);
            if (!$absoluteLink) {
                continue;
            }
            if (!isUrlInScope($absoluteLink, $startUrl) || isBinaryAssetUrl($absoluteLink)) {
                continue;
            }
            if (isset($visited[$absoluteLink]) || isset($queued[$absoluteLink])) {
                continue;
            }
            if (isLikelyCrawlerTrapUrl($absoluteLink, $pathQueryCounts, $cfg)) {
                continue;
            }
            $queued[$absoluteLink] = true;
            $queue[] = [$absoluteLink, $depth + 1];
        }

        if (count($urls) > 0 && count($urls) % 10 === 0) {
            logMessage($projectId, 'INFO', "Crawl progress: " . count($urls) . " URLs found...");
        }
    }

    return array_values($urls);
}

// ─── UNIFIED DISCOVERY PIPELINE ──────────────────────────────────────────────

/**
 * Safely resolve the canonical entry URL for a submitted website URL.
 *
 * Follows legitimate canonical redirects (www <-> apex, same-host path, http -> https)
 * while enforcing SSRF, IP/DNS, port, and redirect-loop protections on every hop.
 *
 * @return array ['ok' => bool, 'canonical_url' => string, 'response' => ?array, 'rejected_unsafe_redirect' => bool, 'error' => ?string]
 */
function resolveCanonicalEntryUrl($projectId, $entryUrl, array $options = []) {
    $res = _executeSafeHttpRequest($entryUrl, array_merge($options, [
        'scope_base_url' => null,
        'canonical_scope_base_url' => $entryUrl,
    ]));

    if (!empty($res['ok'])) {
        $effective = normalizeUrl($res['effective_url'] ?? $entryUrl, $entryUrl);
        if ($effective && isCanonicalEntryRedirectEligible($entryUrl, $effective)) {
            if ($effective !== $entryUrl) {
                logMessage($projectId, 'INFO', "Resolved canonical entry URL: {$entryUrl} -> {$effective}");
            }
            return [
                'ok' => true,
                'canonical_url' => $effective,
                'response' => [
                    'ok' => true,
                    'code' => $res['code'],
                    'content' => $res['content'],
                    'content_type' => $res['content_type'],
                    'effective_url' => $effective,
                    'error' => null,
                ],
                'rejected_unsafe_redirect' => false,
                'error' => null,
            ];
        }
        return [
            'ok' => false,
            'canonical_url' => $entryUrl,
            'response' => null,
            'rejected_unsafe_redirect' => true,
            'error' => 'Redirect target is outside canonical entry scope',
        ];
    }

    $errType = $res['error_type'] ?? null;
    $errMsg = (string)($res['error'] ?? '');
    $isUnsafeRedirect = in_array($errType, ['unsafe_url', 'redirect_loop', 'too_many_redirects'], true)
        || strpos($errMsg, 'Invalid redirect') !== false;

    if ($isUnsafeRedirect) {
        return [
            'ok' => false,
            'canonical_url' => $entryUrl,
            'response' => null,
            'rejected_unsafe_redirect' => true,
            'error' => $errMsg !== '' ? $errMsg : 'Unsafe or invalid redirect',
        ];
    }

    return [
        'ok' => false,
        'canonical_url' => $entryUrl,
        'response' => null,
        'rejected_unsafe_redirect' => false,
        'error' => $errMsg !== '' ? $errMsg : null,
    ];
}

/**
 * Orchestrate full URL discovery across:
 * 1. Safe canonical entry URL resolution (www <-> apex, http -> https, same-host redirects)
 * 2. Sitemap discovery (custom sitemap_url, direct sitemap URL, robots.txt, common locations, recursive/gzip/TXT)
 * 3. Supplementary RSS/Atom feed discovery when coverage is insufficient
 * 4. Internal-link crawl fallback when no sitemap succeeded or coverage remains insufficient
 *
 * @return array ['urls' => string[], 'canonical_url' => ?string, 'sitemap_used' => bool, 'sitemap_generated' => bool, 'sources' => array]
 */
function discoverWebsiteUrls($projectId, $websiteUrl, array $options = []) {
    $cfg = $options['config'] ?? loadDiscoveryConfig();
    $options['config'] = $cfg;

    $baseUrl = normalizeUrl($websiteUrl, $websiteUrl);
    if (!$baseUrl) {
        return ['urls' => [], 'canonical_url' => null, 'sitemap_used' => false, 'sitemap_generated' => false, 'sources' => ['sitemap' => 0, 'feeds' => 0, 'crawl' => 0]];
    }

    $safeBase = validateSafeRemoteUrl($baseUrl, $options);
    if (!$safeBase['ok']) {
        logMessage($projectId, 'ERROR', "Target URL blocked by safety validation: {$safeBase['error']}");
        return ['urls' => [], 'canonical_url' => null, 'sitemap_used' => false, 'sitemap_generated' => false, 'sources' => ['sitemap' => 0, 'feeds' => 0, 'crawl' => 0]];
    }

    // Resolve canonical entry URL safely before sitemap discovery and crawl fallback.
    $canonicalRes = resolveCanonicalEntryUrl($projectId, $baseUrl, $options);
    if (!empty($canonicalRes['rejected_unsafe_redirect'])) {
        logMessage($projectId, 'ERROR', "Canonical entry redirect rejected: {$canonicalRes['error']}");
        return ['urls' => [], 'canonical_url' => null, 'sitemap_used' => false, 'sitemap_generated' => false, 'sources' => ['sitemap' => 0, 'feeds' => 0, 'crawl' => 0]];
    }
    $baseUrl = $canonicalRes['canonical_url'];
    $initialHomepageResponse = $canonicalRes['response'];

    $maxUrls = (int)($options['max_urls'] ?? $cfg['max_urls']);
    $minCoverage = (int)($options['min_discovery_urls'] ?? $cfg['min_discovery_urls']);
    $useSitemap = array_key_exists('use_sitemap', $options) ? (bool)$options['use_sitemap'] : true;

    $collected = [];
    $sitemapUrls = [];
    $feedUrls = [];
    $crawlUrls = [];

    if ($useSitemap) {
        $sitemapUrls = discoverSitemap($projectId, $baseUrl, $options);
        foreach ($sitemapUrls as $u) {
            $collected[$u] = $u;
            if (count($collected) >= $maxUrls) {
                break;
            }
        }
    }

    $sitemapUsed = !empty($sitemapUrls);
    $sitemapGenerated = false;

    // Reuse initial homepage HTML if already fetched during canonical resolution, otherwise fetch once.
    $homepageHtml = null;
    if ((!$sitemapUsed || count($collected) < $minCoverage) && count($collected) < $maxUrls) {
        $homeRes = $initialHomepageResponse;
        if (!is_array($homeRes) || empty($homeRes['ok'])) {
            $homeRes = fetchDiscoveryResource($baseUrl, array_merge($options, ['scope_base_url' => $baseUrl]));
            if ($homeRes['ok']) {
                $initialHomepageResponse = $homeRes;
            }
        }
        if (is_array($homeRes) && !empty($homeRes['ok']) && is_string($homeRes['content']) && _looksLikeHtmlResponse($homeRes['content'], $homeRes['content_type'])) {
            $homepageHtml = $homeRes['content'];
        }

        // Supplementary RSS/Atom discovery (never replaces sitemap or crawl fallback alone).
        $feedOpts = $options;
        if ($homepageHtml !== null) {
            $feedOpts['homepage_html'] = $homepageHtml;
        }
        $feedUrls = discoverUrlsFromFeeds($projectId, $baseUrl, $feedOpts);
        foreach ($feedUrls as $fu) {
            $collected[$fu] = $fu;
            if (count($collected) >= $maxUrls) {
                break;
            }
        }
    }

    // Trigger internal-link crawl fallback when no valid sitemap was found or coverage is still insufficient.
    if ((!$sitemapUsed || count($collected) < $minCoverage) && count($collected) < $maxUrls) {
        if (!$sitemapUsed) {
            logMessage($projectId, 'WARNING', "No sitemap found. Falling back to website crawling...");
        } else {
            logMessage($projectId, 'INFO', "Sitemap/feed coverage (" . count($collected) . " URLs) below threshold ({$minCoverage}). Supplementing via crawl...");
        }

        if (isset($options['on_crawl_start']) && is_callable($options['on_crawl_start'])) {
            $options['on_crawl_start']();
        }

        $crawlOpts = $options;
        if (is_array($initialHomepageResponse) && !empty($initialHomepageResponse['ok'])) {
            $crawlOpts['initial_homepage_response'] = $initialHomepageResponse;
        }
        $crawlUrls = crawlToGenerateSitemap($projectId, $baseUrl, null, $crawlOpts);
        foreach ($crawlUrls as $cu) {
            $collected[$cu] = $cu;
            if (count($collected) >= $maxUrls) {
                break;
            }
        }
        if (!$sitemapUsed && !empty($crawlUrls)) {
            $sitemapGenerated = true;
        }
    }

    $finalUrls = array_slice(normalizeAndDeduplicateUrls(array_values($collected), $baseUrl), 0, $maxUrls);

    return [
        'urls' => $finalUrls,
        'canonical_url' => $baseUrl,
        'sitemap_used' => $sitemapUsed,
        'sitemap_generated' => $sitemapGenerated,
        'sources' => [
            'sitemap' => count($sitemapUrls),
            'feeds' => count($feedUrls),
            'crawl' => count($crawlUrls),
        ],
    ];
}

// ─── SITEMAP OUTPUT & NORMALIZATION ──────────────────────────────────────────

/**
 * Save URLs as a standard XML sitemap
 */
function saveAsStandardSitemap($urls, $filePath) {
    $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"></urlset>');
    foreach ($urls as $url) {
        $urlNode = $xml->addChild('url');
        $urlNode->addChild('loc', htmlspecialchars($url));
        $urlNode->addChild('lastmod', date('c'));
        $urlNode->addChild('changefreq', 'weekly');
        $urlNode->addChild('priority', '0.5');
    }
    return $xml->asXML($filePath);
}

/**
 * Canonicalize a URL list and return unique URLs in first-seen order.
 */
function normalizeAndDeduplicateUrls($urls, $baseUrl) {
    $unique = [];
    foreach ((array)$urls as $url) {
        $canonical = normalizeUrl($url, $baseUrl);
        if ($canonical) $unique[$canonical] = $canonical;
    }
    return array_values($unique);
}

/**
 * Normalize an absolute or relative HTTP(S) URL for discovery/deduplication.
 * Path case and trailing slashes are preserved because they can be meaningful.
 */
function normalizeUrl($relativeUrl, $baseUrl, $scheme = null, $baseDomain = null) {
    $relativeUrl = trim((string)$relativeUrl);
    if ($relativeUrl === '' || $relativeUrl === '#') return null;

    // Reject non-web schemes (including javascript:, data:, file:, mailto:).
    if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $relativeUrl) &&
        !preg_match('/^https?:\/\//i', $relativeUrl)) return null;

    $base = parse_url($baseUrl);
    if (!$base || empty($base['scheme']) || empty($base['host'])) return null;
    $baseScheme = strtolower($base['scheme']);
    if (!in_array($baseScheme, ['http', 'https'], true)) return null;

    // Handle protocol-relative URLs.
    if (strpos($relativeUrl, '//') === 0) $relativeUrl = $baseScheme . ':' . $relativeUrl;

    // Absolute URL or relative URL resolution.
    if (preg_match('/^https?:\/\//i', $relativeUrl)) {
        $parts = parse_url($relativeUrl);
    } else {
        $ref = parse_url($relativeUrl);
        if ($ref === false) return null;
        $parts = $base;
        if (isset($ref['scheme'])) {
            $parts = $ref;
        } elseif (isset($ref['host'])) {
            $parts = $ref;
        } else {
            if (isset($ref['query']) && !isset($ref['path']) && ($ref['path'] ?? '') === '') {
                $parts['query'] = $ref['query'];
            } else {
                $refPath = $ref['path'] ?? '';
                if ($refPath === '') {
                    $parts['path'] = $base['path'] ?? '/';
                    if (!isset($ref['query'])) $parts['query'] = $base['query'] ?? null;
                } elseif (substr($refPath, 0, 1) === '/') {
                    $parts['path'] = $refPath;
                } else {
                    $basePath = $base['path'] ?? '/';
                    $dir = substr($basePath, 0, strrpos($basePath, '/') + 1);
                    $parts['path'] = $dir . $refPath;
                }
                if (isset($ref['query'])) $parts['query'] = $ref['query'];
            }
            $parts['fragment'] = $ref['fragment'] ?? null;
        }
    }

    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) return null;
    $scheme = strtolower($parts['scheme']);
    $host = strtolower($parts['host']);
    if (!in_array($scheme, ['http', 'https'], true)) return null;
    if (isset($parts['user']) || isset($parts['pass'])) return null;

    $port = $parts['port'] ?? null;
    if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) $port = null;
    $authority = $host . ($port ? ':' . $port : '');

    $path = $parts['path'] ?? '/';
    if ($path === '') $path = '/';
    // Remove dot segments without collapsing meaningful trailing slash.
    $segments = explode('/', $path);
    $normalized = [];
    foreach ($segments as $segment) {
        if ($segment === '.' ) continue;
        if ($segment === '..') { if (count($normalized) > 1) array_pop($normalized); continue; }
        $normalized[] = $segment;
    }
    $path = implode('/', $normalized);
    if ($path === '') $path = '/';
    if (substr($path, 0, 1) !== '/') $path = '/' . $path;

    $query = $parts['query'] ?? '';
    if ($query !== '') {
        $pairs = explode('&', $query);
        $kept = [];
        foreach ($pairs as $pair) {
            $name = rawurldecode(explode('=', $pair, 2)[0]);
            $lowerName = strtolower($name);
            if (strpos($lowerName, 'utm_') === 0 ||
                in_array($lowerName, ['fbclid','gclid','dclid','msclkid','yclid','mc_cid','mc_eid','igshid','ref_src','ref_url'], true)) continue;
            $kept[] = $pair;
        }
        // Sort only when parameter names are unique; duplicate-name order can be meaningful.
        $names = array_map(function($pair) { return rawurldecode(explode('=', $pair, 2)[0]); }, $kept);
        if (count($names) === count(array_unique($names))) sort($kept, SORT_STRING);
        $query = implode('&', $kept);
    }

    return $scheme . '://' . $authority . $path . ($query !== '' ? '?' . $query : '');
}

/**
 * Backward-compatible raw content fetcher wrapping fetchDiscoveryResource().
 */
function fetchRawContent($url, array $options = []) {
    $res = fetchDiscoveryResource($url, $options);
    return $res['ok'] ? $res['content'] : false;
}
