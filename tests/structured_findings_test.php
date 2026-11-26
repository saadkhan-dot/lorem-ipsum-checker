<?php
/**
 * Targeted tests for Structured Findings & Context Extraction (Phase 4, Checkpoint 1).
 */

require_once __DIR__ . '/../includes/storage_helper.php';
require_once __DIR__ . '/../includes/checker_helper.php';

$results = [];
function assertTest($name, $cond, $detail = '') {
    global $results;
    $results[] = [$name, (bool)$cond, $detail];
}

// ── 1. Single Lorem Ipsum Detection & Exact Match + Title + URL ──────────────

$htmlSingle = '<!doctype html><html><head><title>Pricing &amp; Plans</title></head><body>'
    . '<p>Choose your tier below. Lorem Ipsum is placeholder text here.</p>'
    . '</body></html>';
$single = detectLoremIpsum($htmlSingle, 'https://example.com/pricing');

assertTest('1. Single detection: found=true, count=1, title decoded', $single['found'] === true && $single['count'] === 1 && $single['page_title'] === 'Pricing & Plans');
assertTest('1. Single detection: 1 finding with exact matched_text and url', count($single['findings']) === 1
    && $single['findings'][0]['matched_text'] === 'Lorem Ipsum'
    && $single['findings'][0]['url'] === 'https://example.com/pricing'
    && $single['findings'][0]['category'] === 'lorem_ipsum'
    && $single['findings'][0]['occurrence_index'] === 1
    && $single['findings'][0]['same_text_index'] === 1
    && !empty($single['findings'][0]['id']),
    json_encode($single['findings'])
);
assertTest('1. Single detection: context includes before and after text',
    count($single['findings']) === 1
    && isset($single['findings'][0])
    && strpos($single['findings'][0]['context_before'], 'Choose your tier below.') !== false
    && strpos($single['findings'][0]['context_after'], 'is placeholder text here.') !== false
    && strpos($single['findings'][0]['context'], 'Lorem Ipsum') !== false,
    json_encode($single['findings'][0] ?? null)
);

// ── 2. Multiple Occurrences & Repeated Identical Text ────────────────────────

$htmlRepeated = '<html><head><title>Home</title></head><body>'
    . '<section>First section: Lorem ipsum starter.</section>'
    . '<section>Second section: lorem ipsum middle.</section>'
    . '<section>Third section: Lorem ipsum footer.</section>'
    . '</body></html>';
$rep = detectLoremIpsum($htmlRepeated, 'https://example.com/');
assertTest('2. Repeated identical text: 3 separate findings preserved with distinct positions & same_text_index 1..3',
    $rep['count'] === 3
    && count($rep['findings']) === 3
    && $rep['findings'][0]['occurrence_index'] === 1
    && $rep['findings'][1]['occurrence_index'] === 2
    && $rep['findings'][2]['occurrence_index'] === 3
    && $rep['findings'][0]['same_text_index'] === 1
    && $rep['findings'][1]['same_text_index'] === 2
    && $rep['findings'][2]['same_text_index'] === 3
    && $rep['findings'][0]['position'] < $rep['findings'][1]['position']
    && $rep['findings'][1]['position'] < $rep['findings'][2]['position']
    && count(array_unique(array_column($rep['findings'], 'id'))) === 3,
    json_encode($rep['findings'])
);

// ── 3. Different Lorem Ipsum Variants ────────────────────────────────────────

$htmlVariants = '<html><body>'
    . '<p>Intro dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor incididunt.</p>'
    . '<p>More: ut labore et dolore magna aliqua. Nulla pariatur.</p>'
    . '</body></html>';
$vars = detectLoremIpsum($htmlVariants, 'https://example.com/variants');
$cats = array_column($vars['findings'], 'category');
assertTest('3. Different variants: multiple categories captured in document order',
    $vars['found'] === true
    && $vars['count'] === count($vars['findings'])
    && in_array('dolor_sit_amet', $cats, true)
    && in_array('consectetur_adipiscing', $cats, true)
    && in_array('sed_do_eiusmod', $cats, true)
    && in_array('tempor_incididunt', $cats, true)
    && in_array('ut_labore_et_dolore', $cats, true)
    && in_array('magna_aliqua', $cats, true)
    && in_array('nulla_pariatur', $cats, true),
    json_encode($cats)
);

// ── 4. Context Length Bounds ─────────────────────────────────────────────────

$longPrefix = str_repeat('AlphaBeta ', 30);
$longSuffix = str_repeat('GammaDelta ', 30);
// A space is added between "Lorem ipsum" and $longSuffix so that word-boundary
// anchors (\b) in the detection pattern correctly match after "ipsum" (which
// requires a non-word character to follow).
$htmlLong = "<html><body><p>{$longPrefix}Lorem ipsum {$longSuffix}</p></body></html>";
$bounded = detectLoremIpsum($htmlLong, 'https://example.com/long', ['max_context_chars' => 50]);
$bf = $bounded['findings'][0] ?? null;
assertTest('4. Context length bounded <= max_context_chars (50) for before and after',
    $bounded['found'] === true
    && count($bounded['findings']) > 0
    && is_array($bf)
    && mb_strlen($bf['context_before'], 'UTF-8') <= 50
    && mb_strlen($bf['context_after'], 'UTF-8') <= 50
    && mb_strlen($bf['context'], 'UTF-8') <= 120,
    json_encode($bf)
);

// ── 5. Text Near Beginning and End of Page Content ───────────────────────────

$edgeStart = detectLoremIpsum('Lorem ipsum at start', 'https://example.com/start');
$edgeEnd = detectLoremIpsum('At the very end: dolor sit amet', 'https://example.com/end');
assertTest('5. Beginning edge: context_before empty, context_after captured',
    count($edgeStart['findings']) > 0
    && isset($edgeStart['findings'][0])
    && $edgeStart['findings'][0]['context_before'] === ''
    && $edgeStart['findings'][0]['context_after'] === 'at start'
    && $edgeStart['findings'][0]['context'] === 'Lorem ipsum at start'
);
assertTest('5. Ending edge: context_after empty, context_before captured',
    count($edgeEnd['findings']) > 0
    && isset($edgeEnd['findings'][0])
    && $edgeEnd['findings'][0]['context_after'] === ''
    && $edgeEnd['findings'][0]['context_before'] === 'At the very end:'
    && $edgeEnd['findings'][0]['context'] === 'At the very end: dolor sit amet'
);

// ── 6. Unicode and Multibyte Text Safety ─────────────────────────────────────

$unicodePad = str_repeat('日本語テスト éàü — 🚀 ', 20);
$htmlUni = "<html><head><title>Café — 日本語</title></head><body><p>{$unicodePad}Lorem ipsum{$unicodePad}</p></body></html>";
$uni = detectLoremIpsum($htmlUni, 'https://example.com/uni');
$uf = $uni['findings'][0] ?? null;
assertTest('6. Unicode multibyte: valid UTF-8 preserved in title, before, after, and JSON-encodable',
    count($uni['findings']) > 0
    && is_array($uf)
    && mb_check_encoding($uf['context_before'], 'UTF-8')
    && mb_check_encoding($uf['context_after'], 'UTF-8')
    && mb_check_encoding($uf['context'], 'UTF-8')
    && $uf['page_title'] === 'Café — 日本語'
    && json_encode($uni) !== false,
    json_encode($uf, JSON_UNESCAPED_UNICODE)
);

// ── 7. HTML Entities & Whitespace Normalization + Exact Match Unaltered ──────
//
// After CP6: detectLoremIpsum() runs on extractVisibleBodyText() output, which collapses
// all whitespace to single spaces. So matched_text is now "Lorem ipsum" (not "Lorem\n   ipsum").
// The context_before and context_after are also derived from the extracted plain text.
//
// Note on &lt;tag&gt;: extractVisibleBodyText() decodes HTML entities (step 6) AFTER
// strip_tags() (step 5), so entity-encoded angle brackets become real < > after decoding,
// then _cleanContextHtmlSlice() strips those as tags. The net result: &lt;tag&gt; in source
// text does not appear in context (consistent with stripping real HTML tags). This edge case
// does not affect Lorem Ipsum detection accuracy.

$htmlWs = "<html><body><p>Before &amp; &quot;quoted&quot;   text:\n\tLorem\n   ipsum\t  after &lt;tag&gt;   end.</p></body></html>";
$ws = detectLoremIpsum($htmlWs, 'https://example.com/ws');
$wf = $ws['findings'][0] ?? null;
assertTest('7. Whitespace & entities: matched_text whitespace-collapsed (visible text), normalized_text & context normalized and decoded',
    count($ws['findings']) > 0
    && is_array($wf)
    && $wf['matched_text'] === 'Lorem ipsum'
    && $wf['normalized_text'] === 'Lorem ipsum'
    && strpos($wf['context_before'], 'Before & "quoted" text:') !== false
    && strpos($wf['context_after'], 'after') !== false
    && strpos($wf['context_after'], 'end.') !== false,
    json_encode($wf)
);

// ── 8. No Detections ─────────────────────────────────────────────────────────

$clean = detectLoremIpsum('<html><head><title>Real Page</title></head><body><p>Authentic product description.</p></body></html>', 'https://example.com/clean');
assertTest('8. Clean page: found=false, count=0, details="", findings=[]',
    $clean['found'] === false
    && $clean['count'] === 0
    && $clean['details'] === ''
    && $clean['findings'] === []
);

// ── 9. Legacy Compatibility & API Delivery Compatibility ─────────────────────

$legacyProjectPath = __DIR__ . '/../data/projects/project_6b016e60d9cb4_1795255904.json';
$legacyRaw = json_decode((string)file_get_contents($legacyProjectPath), true);
assertTest('9. Legacy saved project JSON remains valid and readable without findings field',
    is_array($legacyRaw)
    && ($legacyRaw['status'] ?? null) === 'completed'
    && ($legacyRaw['results'][0]['status'] ?? null) === 'lorem_found'
    && ($legacyRaw['results'][0]['occurrences'] ?? 0) === 47
    && !isset($legacyRaw['results'][0]['findings'])
);

// Verify buildCheckedPageEntry-compatible result JSON serialization & findings cap
$capHtml = '<html><body>' . str_repeat('<p>Lorem ipsum dolor sit amet.</p>', 8) . '</body></html>';
$capped = detectLoremIpsum($capHtml, 'https://example.com/cap', ['max_findings' => 5]);
assertTest('9. Findings cap keeps total count accurate while bounding stored findings array',
    $capped['count'] === 16
    && count($capped['findings']) === 5
    && $capped['findings_truncated'] === true
    && json_encode($capped) !== false
);

// ═══════════════════════════════════════════════════════════════════════════════
// CP6 — Visible Text Extraction & Detection Accuracy Tests
// ═══════════════════════════════════════════════════════════════════════════════

// ── 10. Visible body content is detected ──────────────────────────────────────

$bodyHtml = '<html><head><title>Test</title></head><body><h1>Lorem Ipsum</h1></body></html>';
$bodyResult = detectLoremIpsum($bodyHtml, 'https://example.com/body');
assertTest('10. Visible body <h1>: detected (lorem_ipsum found)',
    $bodyResult['found'] === true && $bodyResult['count'] === 1
    && $bodyResult['findings'][0]['matched_text'] === 'Lorem Ipsum',
    json_encode($bodyResult['findings'])
);

$paraHtml = '<html><body><p>Lorem ipsum dolor sit amet, consectetur adipiscing elit.</p></body></html>';
$paraResult = detectLoremIpsum($paraHtml, 'https://example.com/para');
assertTest('10. Visible body <p>: lorem_ipsum + dolor_sit_amet + consectetur_adipiscing detected',
    $paraResult['found'] === true
    && in_array('lorem_ipsum', array_column($paraResult['findings'], 'category'), true)
    && in_array('dolor_sit_amet', array_column($paraResult['findings'], 'category'), true)
    && in_array('consectetur_adipiscing', array_column($paraResult['findings'], 'category'), true),
    json_encode(array_column($paraResult['findings'], 'category'))
);

// Inline elements: <strong> and <em> split "Lorem" and "ipsum" but block replacement with
// a space ensures they are joined in extracted text.
$inlineHtml = '<html><body><p><strong>Lorem</strong> <em>ipsum</em> dolor sit amet</p></body></html>';
$inlineResult = detectLoremIpsum($inlineHtml, 'https://example.com/inline');
assertTest('10. Inline elements (<strong>/<em>): lorem_ipsum detected across inline boundaries',
    $inlineResult['found'] === true
    && in_array('lorem_ipsum', array_column($inlineResult['findings'], 'category'), true),
    json_encode($inlineResult['findings'])
);

// <br> between words must become a space so "Lorem<br/>ipsum" is not merged into "Loremipsum".
$brHtml = '<html><body><p>Lorem<br/>ipsum dolor sit amet</p></body></html>';
$brResult = detectLoremIpsum($brHtml, 'https://example.com/br');
assertTest('10. <br> between words: lorem_ipsum detected across <br> boundary',
    $brResult['found'] === true
    && in_array('lorem_ipsum', array_column($brResult['findings'], 'category'), true),
    json_encode($brResult['findings'])
);

// ── 11. Excluded content produces 0 findings ──────────────────────────────────

$titleOnly = '<html><head><title>Lorem Ipsum</title></head><body><p>Genuine text.</p></body></html>';
$titleResult = detectLoremIpsum($titleOnly, 'https://example.com/title-only');
assertTest('11. <title> only: 0 findings (lorem_ipsum in <title> not detected)',
    $titleResult['found'] === false && $titleResult['count'] === 0 && $titleResult['findings'] === [],
    json_encode($titleResult)
);

$metaOnly = '<html><head><meta name="keywords" content="lorem ipsum"></head><body><p>Real text.</p></body></html>';
$metaResult = detectLoremIpsum($metaOnly, 'https://example.com/meta-only');
assertTest('11. <meta> attribute only: 0 findings (lorem ipsum in attribute not detected)',
    $metaResult['found'] === false && $metaResult['count'] === 0,
    json_encode($metaResult)
);

$commentOnly = '<html><body><!-- Lorem ipsum dolor sit amet --><p>Real text.</p></body></html>';
$commentResult = detectLoremIpsum($commentOnly, 'https://example.com/comment-only');
assertTest('11. HTML comment only: 0 findings (lorem ipsum inside <!-- --> not detected)',
    $commentResult['found'] === false && $commentResult['count'] === 0,
    json_encode($commentResult)
);

$scriptOnly = '<html><body><script>var x = "Lorem ipsum dolor sit amet";</script><p>Real.</p></body></html>';
$scriptResult = detectLoremIpsum($scriptOnly, 'https://example.com/script-only');
assertTest('11. <script> block only: 0 findings (lorem ipsum in JS string not detected)',
    $scriptResult['found'] === false && $scriptResult['count'] === 0,
    json_encode($scriptResult)
);

$styleOnly = '<html><body><style>.a::before { content: "lorem ipsum"; }</style><p>Real.</p></body></html>';
$styleResult = detectLoremIpsum($styleOnly, 'https://example.com/style-only');
assertTest('11. <style> block only: 0 findings (lorem ipsum in CSS not detected)',
    $styleResult['found'] === false && $styleResult['count'] === 0,
    json_encode($styleResult)
);

$noscriptOnly = '<html><body><noscript>Lorem ipsum</noscript><p>Real.</p></body></html>';
$noscriptResult = detectLoremIpsum($noscriptOnly, 'https://example.com/noscript-only');
assertTest('11. <noscript> block only: 0 findings (lorem ipsum in <noscript> not detected)',
    $noscriptResult['found'] === false && $noscriptResult['count'] === 0,
    json_encode($noscriptResult)
);

$templateOnly = '<html><body><template>Lorem ipsum</template><p>Real.</p></body></html>';
$templateResult = detectLoremIpsum($templateOnly, 'https://example.com/template-only');
assertTest('11. <template> block only: 0 findings (lorem ipsum in <template> not detected)',
    $templateResult['found'] === false && $templateResult['count'] === 0,
    json_encode($templateResult)
);

$inputAttrOnly = '<html><body><input type="text" value="Lorem Ipsum"><p>Real.</p></body></html>';
$inputResult = detectLoremIpsum($inputAttrOnly, 'https://example.com/input-attr-only');
assertTest('11. <input value="..."> attribute only: 0 findings (lorem ipsum in HTML attribute not detected)',
    $inputResult['found'] === false && $inputResult['count'] === 0,
    json_encode($inputResult)
);

// ── 12. Word-boundary false positive prevention ────────────────────────────────

// "dolorem ipsum" must NOT match the lorem_ipsum pattern (old code matched this).
$doloremHtml = '<html><body><p>Neque porro quisquam est qui dolorem ipsum quia dolor sit amet.</p></body></html>';
$doloremResult = detectLoremIpsum($doloremHtml, 'https://example.com/dolorem');
$doloremCats = array_column($doloremResult['findings'], 'category');
assertTest('12. "dolorem ipsum" does NOT match lorem_ipsum pattern (word boundary fix)',
    !in_array('lorem_ipsum', $doloremCats, true),
    json_encode($doloremResult['findings'])
);
// But dolor_sit_amet pattern at the end of the sentence should still match.
assertTest('12. "dolor sit amet" at end of sentence still detected with word boundary',
    in_array('dolor_sit_amet', $doloremCats, true),
    json_encode($doloremCats)
);

// Adjacent punctuation must not block detection (regex uses \b, punctuation is a boundary).
$punctHtml = '<html><body><p>Content: lorem ipsum. Done.</p></body></html>';
$punctResult = detectLoremIpsum($punctHtml, 'https://example.com/punct');
assertTest('12. "lorem ipsum." (trailing period): lorem_ipsum still detected',
    $punctResult['found'] === true
    && in_array('lorem_ipsum', array_column($punctResult['findings'], 'category'), true),
    json_encode($punctResult['findings'])
);

// ── 13. page_title still extracted from raw HTML <title> tag ──────────────────

$titleCheckHtml = '<html><head><title>Pricing &amp; Plans</title></head><body><p>Lorem ipsum content here.</p></body></html>';
$titleCheckResult = detectLoremIpsum($titleCheckHtml, 'https://example.com/title-check');
assertTest('13. page_title extracted from <title> tag in raw HTML (not from body text)',
    $titleCheckResult['page_title'] === 'Pricing & Plans'
    && $titleCheckResult['found'] === true,
    json_encode(['page_title' => $titleCheckResult['page_title'], 'found' => $titleCheckResult['found']])
);

// ── 14. All 12 patterns still detected in body <p> context ───────────────────

$allPatternsHtml = '<html><body>'
    . '<p>Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor incididunt</p>'
    . '<p>ut labore et dolore magna aliqua. Ut enim ad minim quis nostrud exercitation</p>'
    . '<p>duis aute irure excepteur sint occaecat nulla pariatur.</p>'
    . '</body></html>';
$allResult = detectLoremIpsum($allPatternsHtml, 'https://example.com/all-patterns');
$allCats = array_column($allResult['findings'], 'category');
$expectedCats = [
    'lorem_ipsum', 'dolor_sit_amet', 'consectetur_adipiscing', 'sed_do_eiusmod',
    'tempor_incididunt', 'ut_labore_et_dolore', 'magna_aliqua', 'ut_enim_ad_minim',
    'quis_nostrud', 'duis_aute_irure', 'excepteur_sint', 'nulla_pariatur',
];
$missingCats = array_diff($expectedCats, $allCats);
assertTest('14. All 12 Lorem Ipsum patterns detected in body <p> content',
    empty($missingCats),
    'Missing: ' . implode(', ', $missingCats) . ' | Found: ' . implode(', ', $allCats)
);

// ── 15. findings_truncated still triggers correctly ──────────────────────────

$capHtml2 = '<html><body>' . str_repeat('<p>Lorem ipsum dolor sit amet.</p>', 8) . '</body></html>';
$capped2 = detectLoremIpsum($capHtml2, 'https://example.com/cap2', ['max_findings' => 3]);
assertTest('15. findings_truncated triggers at max_findings=3; total count still accurate',
    count($capped2['findings']) === 3
    && $capped2['findings_truncated'] === true
    && $capped2['count'] > 3,
    json_encode(['count' => $capped2['count'], 'findings_count' => count($capped2['findings']), 'truncated' => $capped2['findings_truncated']])
);

// ── 16. extractVisibleBodyText unit tests ─────────────────────────────────────

$evbt = 'extractVisibleBodyText';

assertTest('16. extractVisibleBodyText: returns empty string for empty input',
    $evbt('') === ''
);
assertTest('16. extractVisibleBodyText: plain text passthrough (no tags)',
    $evbt('Hello world') === 'Hello world'
);
assertTest('16. extractVisibleBodyText: extracts body content only',
    strpos($evbt('<html><head><title>T</title></head><body><p>Visible</p></body></html>'), 'Visible') !== false
    && strpos($evbt('<html><head><title>T</title></head><body><p>Visible</p></body></html>'), 'T') === false
);
assertTest('16. extractVisibleBodyText: removes <script> blocks',
    strpos($evbt('<html><body><script>var x="lorem ipsum"</script><p>Real</p></body></html>'), 'lorem') === false
    && strpos($evbt('<html><body><script>var x="lorem ipsum"</script><p>Real</p></body></html>'), 'Real') !== false
);
assertTest('16. extractVisibleBodyText: removes <style> blocks',
    strpos($evbt('<html><body><style>.a{content:"lorem ipsum"}</style><p>Real</p></body></html>'), 'lorem') === false
);
assertTest('16. extractVisibleBodyText: removes HTML comments',
    strpos($evbt('<html><body><!-- hidden text --><p>Shown</p></body></html>'), 'hidden') === false
    && strpos($evbt('<html><body><!-- hidden text --><p>Shown</p></body></html>'), 'Shown') !== false
);
assertTest('16. extractVisibleBodyText: decodes HTML entities',
    strpos($evbt('<html><body><p>Tom &amp; Jerry</p></body></html>'), 'Tom & Jerry') !== false
);
assertTest('16. extractVisibleBodyText: collapses whitespace',
    $evbt('<html><body><p>Hello   world</p></body></html>') === 'Hello world'
);
assertTest('16. extractVisibleBodyText: preserves word boundaries across <br>',
    strpos($evbt('<html><body><p>Lorem<br/>ipsum</p></body></html>'), 'Lorem ipsum') !== false
);
assertTest('16. extractVisibleBodyText: strips HTML attributes (including value=)',
    strpos($evbt('<html><body><input value="hidden text"><p>Real</p></body></html>'), 'hidden') === false
    && strpos($evbt('<html><body><input value="hidden text"><p>Real</p></body></html>'), 'Real') !== false
);

// ═══════════════════════════════════════════════════════════════════════════════
// CP9 — Block-Aware Context Extraction Tests
// ═══════════════════════════════════════════════════════════════════════════════

// 17.1 Match inside a paragraph uses paragraph-local context (no leak from nav/heading/footer)
$blockParaHtml = '<html><body>'
    . '<nav><a href="/">Home</a> <a href="/about">About</a></nav>'
    . '<h2>Section Heading</h2>'
    . '<p>Introductory sentence: Lorem ipsum placeholder copy in body.</p>'
    . '<footer>Copyright Footer</footer>'
    . '</body></html>';
$bp = detectLoremIpsum($blockParaHtml, 'https://example.com/block-para');
$bpf = $bp['findings'][0] ?? null;
assertTest('17. Paragraph match uses paragraph-local context without heading/nav/footer leakage',
    count($bp['findings']) === 1
    && is_array($bpf)
    && $bpf['matched_text'] === 'Lorem ipsum'
    && $bpf['context_before'] === 'Introductory sentence:'
    && $bpf['context_after'] === 'placeholder copy in body.'
    && strpos($bpf['context'], 'Section Heading') === false
    && strpos($bpf['context'], 'Home') === false
    && strpos($bpf['context'], 'Copyright Footer') === false,
    json_encode($bpf)
);

// 17.2 Match inside a heading uses heading-local context
$blockHeadHtml = '<html><body>'
    . '<p>Preceding paragraph text.</p>'
    . '<h2>What is Lorem Ipsum today?</h2>'
    . '<p>Following paragraph text.</p>'
    . '</body></html>';
$bh = detectLoremIpsum($blockHeadHtml, 'https://example.com/block-head');
$bhf = $bh['findings'][0] ?? null;
assertTest('17. Heading match uses heading-local context only',
    count($bh['findings']) === 1
    && is_array($bhf)
    && $bhf['matched_text'] === 'Lorem Ipsum'
    && $bhf['context_before'] === 'What is'
    && $bhf['context_after'] === 'today?'
    && strpos($bhf['context'], 'Preceding') === false
    && strpos($bhf['context'], 'Following') === false,
    json_encode($bhf)
);

// 17.3 Match at the start and end of a block (no leakage across adjacent blocks)
$blockEdgesHtml = '<html><body>'
    . '<p>Previous block ends here.</p>'
    . '<h1>Lorem Ipsum</h1>'
    . '<p>Next block starts here. Ends with dolor sit amet</p>'
    . '<div>Trailing div text.</div>'
    . '</body></html>';
$be = detectLoremIpsum($blockEdgesHtml, 'https://example.com/block-edges');
$bef0 = $be['findings'][0] ?? null;
$bef1 = $be['findings'][1] ?? null;
assertTest('17. Isolated <h1> match has empty context_before and context_after (no block leakage)',
    count($be['findings']) === 2
    && is_array($bef0)
    && $bef0['matched_text'] === 'Lorem Ipsum'
    && $bef0['context_before'] === ''
    && $bef0['context_after'] === ''
    && $bef0['context'] === 'Lorem Ipsum',
    json_encode($bef0)
);
assertTest('17. Match at end of <p> does not pull trailing <div> into context_after',
    is_array($bef1)
    && $bef1['matched_text'] === 'dolor sit amet'
    && $bef1['context_before'] === 'Next block starts here. Ends with'
    && $bef1['context_after'] === ''
    && strpos($bef1['context'], 'Trailing div') === false,
    json_encode($bef1)
);

// 17.4 Multiple identical matches in different paragraphs receive distinct paragraph-local context
$multiParaHtml = '<html><body>'
    . '<p>Alpha paragraph uses Lorem ipsum for hero copy.</p>'
    . '<p>Beta paragraph uses Lorem ipsum for pricing notes.</p>'
    . '</body></html>';
$mp = detectLoremIpsum($multiParaHtml, 'https://example.com/multi-para');
assertTest('17. Identical matches in separate paragraphs receive distinct paragraph-local context',
    count($mp['findings']) === 2
    && $mp['findings'][0]['context_before'] === 'Alpha paragraph uses'
    && $mp['findings'][0]['context_after'] === 'for hero copy.'
    && $mp['findings'][1]['context_before'] === 'Beta paragraph uses'
    && $mp['findings'][1]['context_after'] === 'for pricing notes.',
    json_encode($mp['findings'])
);

// 17.5 Punctuation adjacent to target & Unicode context within block
$punctUniHtml = '<html><body>'
    . '<div>Unrelated nav</div>'
    . '<p>Café résumé: \'Lorem ipsum\' — 日本語テスト.</p>'
    . '<div>Unrelated footer</div>'
    . '</body></html>';
$pu = detectLoremIpsum($punctUniHtml, 'https://example.com/punct-uni');
$puf = $pu['findings'][0] ?? null;
assertTest('17. Punctuation-adjacent & Unicode context stays within block and valid UTF-8',
    count($pu['findings']) === 1
    && is_array($puf)
    && $puf['matched_text'] === 'Lorem ipsum'
    && $puf['context_before'] === "Café résumé: '"
    && $puf['context_after'] === "' — 日本語テスト."
    && mb_check_encoding($puf['context'], 'UTF-8')
    && strpos($puf['context'], 'Unrelated') === false,
    json_encode($puf, JSON_UNESCAPED_UNICODE)
);

$failed = 0;
foreach ($results as [$name, $ok, $detail]) {
    echo ($ok ? 'PASS' : 'FAIL') . " - {$name}" . ($detail ? " ({$detail})" : '') . "\n";
    if (!$ok) $failed++;
}
echo "\n" . count($results) . " tests; {$failed} failed.\n";
exit($failed ? 1 : 0);
