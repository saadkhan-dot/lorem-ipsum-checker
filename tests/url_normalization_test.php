<?php
require_once __DIR__ . '/../includes/sitemap_helper.php';

$tests = [
    ['fragment removed', normalizeUrl('https://example.com/page#section', 'https://example.com/') === 'https://example.com/page'],
    ['host casing normalized', normalizeUrl('https://EXAMPLE.COM/Page', 'https://example.com/') === 'https://example.com/Page'],
    ['default https port removed', normalizeUrl('https://example.com:443/page', 'https://example.com/') === 'https://example.com/page'],
    ['default http port removed', normalizeUrl('http://example.com:80/page', 'http://example.com/') === 'http://example.com/page'],
    ['nondefault port retained', normalizeUrl('https://example.com:8443/page', 'https://example.com/') === 'https://example.com:8443/page'],
    ['utm parameter removed', normalizeUrl('https://example.com/page?utm_source=test', 'https://example.com/') === 'https://example.com/page'],
    ['fbclid removed', normalizeUrl('https://example.com/page?fbclid=123', 'https://example.com/') === 'https://example.com/page'],
    ['functional query retained', normalizeUrl('https://example.com/product?id=1', 'https://example.com/') === 'https://example.com/product?id=1'],
    ['functional query values distinct', normalizeUrl('https://example.com/product?id=1', 'https://example.com/') !== normalizeUrl('https://example.com/product?id=2', 'https://example.com/')],
    ['query keys sorted', normalizeUrl('https://example.com/page?b=2&a=1', 'https://example.com/') === normalizeUrl('https://example.com/page?a=1&b=2', 'https://example.com/')],
    ['root relative resolved', normalizeUrl('/about', 'https://example.com/dir/page') === 'https://example.com/about'],
    ['relative resolved', normalizeUrl('contact', 'https://example.com/dir/page') === 'https://example.com/dir/contact'],
    ['parent relative resolved', normalizeUrl('../services', 'https://example.com/dir/page') === 'https://example.com/services'],
    ['fragment only points to same page', normalizeUrl('#team', 'https://example.com/dir/page?x=1') === 'https://example.com/dir/page?x=1'],
    ['javascript rejected', normalizeUrl('javascript:alert(1)', 'https://example.com/') === null],
    ['mailto rejected', normalizeUrl('mailto:test@example.com', 'https://example.com/') === null],
    ['malformed rejected', normalizeUrl('http://', 'https://example.com/') === null],
    ['discovery deduplicates fragment/tracking variants', count(normalizeAndDeduplicateUrls([
        'https://example.com/page#section',
        'https://EXAMPLE.com/page#footer',
        'https://example.com/page?utm_source=ad'
    ], 'https://example.com/')) === 1],
    ['functional query URLs remain separate in deduplication', count(normalizeAndDeduplicateUrls([
        'https://example.com/product?id=1',
        'https://example.com/product?id=2'
    ], 'https://example.com/')) === 2],
    ['trailing slash preserved', normalizeUrl('/page/', 'https://example.com/') !== normalizeUrl('/page', 'https://example.com/')],
    ['duplicate parameter order preserved', normalizeUrl('https://example.com/?a=1&a=2', 'https://example.com/') === 'https://example.com/?a=1&a=2'],
];

$failed = 0;
foreach ($tests as [$name, $passed]) {
    echo ($passed ? "PASS" : "FAIL") . " - {$name}\n";
    if (!$passed) $failed++;
}
echo "\n" . count($tests) . " tests; {$failed} failed.\n";
exit($failed ? 1 : 0);
