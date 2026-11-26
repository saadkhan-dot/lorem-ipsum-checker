<?php
/**
 * Targeted tests for Worker & Scan Lifecycle Protection (Phase 1, Checkpoint 2).
 * Uses separate PHP CLI processes for concurrency, lock-holding, crash/kill,
 * duplicate scan prevention, heartbeat, stale recovery, and deletion safety.
 */

$childBaseDir = $argv[2] ?? null;
if (isset($argv[1]) && strpos($argv[1], '--child-') === 0 && $childBaseDir) {
    define('DATA_DIR', $childBaseDir);
    define('PROJECTS_DIR', DATA_DIR . '/projects');
    define('LOGS_DIR', DATA_DIR . '/logs');
    define('SITEMAPS_DIR', DATA_DIR . '/sitemaps');
    define('LOCK_DIR', DATA_DIR . '/locks');
}

require_once __DIR__ . '/../includes/storage_helper.php';
require_once __DIR__ . '/../includes/sitemap_helper.php';

// ─── CHILD PROCESS MODES ─────────────────────────────────────────────────────

if (isset($argv[1]) && $argv[1] === '--child-worker-lock') {
    $projectId = $argv[3];
    $readyFile = $argv[4];
    $holdMs = (int)$argv[5];
    $mode = $argv[6] ?? 'normal';

    $lock = acquireWorkerLock($projectId);
    if (!$lock['ok']) {
        fwrite(STDOUT, "BUSY\n");
        exit(2);
    }

    if ($mode === 'exception') {
        file_put_contents($readyFile, 'locked');
        try {
            throw new RuntimeException('Simulated worker crash via exception');
        } finally {
            releaseWorkerLock($lock);
        }
    }

    register_shutdown_function(function () use (&$lock) {
        releaseWorkerLock($lock);
    });

    file_put_contents($readyFile, (string)getmypid());
    usleep($holdMs * 1000);
    releaseWorkerLock($lock);
    fwrite(STDOUT, "OWNED\n");
    exit(0);
}

if (isset($argv[1]) && $argv[1] === '--child-start-scan') {
    $websiteUrl = $argv[3];
    $requestedId = $argv[4] === '__NONE__' ? null : $argv[4];
    $res = createProjectIfNoDuplicate(
        $websiteUrl,
        'Concurrent Test',
        null,
        true,
        $requestedId,
        function ($u) { return normalizeUrl($u, $u); }
    );
    fwrite(STDOUT, json_encode($res) . "\n");
    exit($res['ok'] ? 0 : 1);
}

if (isset($argv[1]) && $argv[1] === '--child-heartbeat-vs-progress') {
    $projectId = $argv[3];
    $role = $argv[4];

    if ($role === 'heartbeat') {
        for ($i = 0; $i < 10; $i++) {
            $ts = date('Y-m-d H:i:s', 1800000000 + $i);
            $r = updateWorkerHeartbeat($projectId, $ts, getmypid());
            if (!$r['ok']) exit(1);
            usleep(4000);
        }
        exit(0);
    }

    if ($role === 'progress') {
        for ($i = 1; $i <= 10; $i++) {
            $r = updateProject($projectId, function ($proj) use ($i) {
                $proj['progress']['processed'] = $i;
                usleep(4000);
                return $proj;
            });
            if (!$r['ok']) exit(1);
        }
        exit(0);
    }
    exit(1);
}

// ─── MAIN TEST HARNESS ───────────────────────────────────────────────────────

$tmpBase = sys_get_temp_dir() . '/lorem_cp2_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
define('DATA_DIR', $tmpBase);
define('PROJECTS_DIR', DATA_DIR . '/projects');
define('LOGS_DIR', DATA_DIR . '/logs');
define('SITEMAPS_DIR', DATA_DIR . '/sitemaps');
define('LOCK_DIR', DATA_DIR . '/locks');

foreach ([DATA_DIR, PROJECTS_DIR, LOGS_DIR, SITEMAPS_DIR, LOCK_DIR] as $d) {
    mkdir($d, 0755, true);
}

$results = [];
function assertTest($name, $cond, $detail = '') {
    global $results;
    $results[] = [$name, (bool)$cond, $detail];
}

function cleanupDir($dir) {
    if (!is_dir($dir)) return;
    foreach (scandir($dir) as $item) {
        if ($item === '.' || $item === '..') continue;
        $p = $dir . '/' . $item;
        if (is_dir($p)) cleanupDir($p);
        else @unlink($p);
    }
    @rmdir($dir);
}

function waitForFile($path, $timeoutSec = 3.0) {
    $deadline = microtime(true) + $timeoutSec;
    while (!file_exists($path) && microtime(true) < $deadline) {
        usleep(10000);
    }
    return file_exists($path);
}

try {
    // ── 1. Project ID Validation ─────────────────────────────────────────────
    $validIds = [
        'project_6b016e60d9cb4_1795255904',
        'project_6b017f6239841_1795260258',
        'test_project',
        'proj-123_ABC',
    ];
    foreach ($validIds as $vid) {
        assertTest("1. Valid project ID accepted: {$vid}", isValidProjectId($vid) === true);
    }

    $invalidIds = [
        '',
        '../secret',
        '..\\secret',
        'foo/bar',
        'foo\\bar',
        'project.json',
        '.hidden',
        '..',
        '.',
        'proj id',
        'proj;rm',
        "proj\0id",
        str_repeat('a', 130),
    ];
    foreach ($invalidIds as $idx => $iid) {
        $label = str_replace(["\0", '\\'], ['\\0', '\\\\'], $iid);
        assertTest("1. Invalid project ID rejected #{$idx} ('{$label}')", isValidProjectId($iid) === false && loadProjectResult($iid)['status'] === 'invalid_id');
    }

    // Verify API-level rejection on traversal ID via separate PHP process
    $apiCmd = sprintf(
        '%s -r %s',
        escapeshellarg(PHP_BINARY),
        escapeshellarg('$_SERVER["REQUEST_METHOD"]="GET"; $_GET=["action"=>"status","project_id"=>"../etc/passwd"]; require ' . var_export(__DIR__ . '/../api.php', true) . ';')
    );
    $apiOut = shell_exec($apiCmd);
    $apiDecoded = json_decode((string)$apiOut, true);
    assertTest('1. api.php rejects traversal project_id with Invalid project ID', ($apiDecoded['success'] ?? true) === false && ($apiDecoded['error'] ?? '') === 'Invalid project ID', (string)$apiOut);

    // ── 2. Worker Execution Lock ─────────────────────────────────────────────
    $wlProj = 'project_wlock_1';
    $ready1 = $tmpBase . '/wl1.ready';
    $p1 = proc_open([PHP_BINARY, __FILE__, '--child-worker-lock', $tmpBase, $wlProj, $ready1, '500', 'normal'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
    assertTest('2. First worker acquired lock', waitForFile($ready1));
    assertTest('2. isWorkerLockHeld() reports true while worker runs', isWorkerLockHeld($wlProj) === true);

    // Second worker tries to acquire same lock while first holds it
    $ready2 = $tmpBase . '/wl2.ready';
    $p2 = proc_open([PHP_BINARY, __FILE__, '--child-worker-lock', $tmpBase, $wlProj, $ready2, '100', 'normal'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
    $out2 = stream_get_contents($pipes2[1]);
    $exit2 = proc_close($p2);
    $out1 = stream_get_contents($pipes1[1]);
    $exit1 = proc_close($p1);

    assertTest('2. Second concurrent worker rejected with BUSY (exit 2)', $exit2 === 2 && trim($out2) === 'BUSY');
    assertTest('2. First worker completed normally (exit 0)', $exit1 === 0 && trim($out1) === 'OWNED');
    assertTest('2. Worker lock released after normal exit', isWorkerLockHeld($wlProj) === false);

    // Real worker.php exits safely without modifying active scan when lock is held
    $realProj = 'project_real_worker_lock';
    saveProject($realProj, [
        'id' => $realProj,
        'project_name' => 'Real Lock Test',
        'website_url' => 'https://example.com/',
        'status' => 'checking',
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
        'progress' => ['total_urls' => 1, 'processed' => 0],
        'results' => [],
    ]);
    $holderLock = acquireWorkerLock($realProj);
    $realWorkerCmd = sprintf(
        '%s -r %s %s',
        escapeshellarg(PHP_BINARY),
        escapeshellarg('define("DATA_DIR", ' . var_export($tmpBase, true) . '); define("PROJECTS_DIR", DATA_DIR."/projects"); define("LOGS_DIR", DATA_DIR."/logs"); define("SITEMAPS_DIR", DATA_DIR."/sitemaps"); define("LOCK_DIR", DATA_DIR."/locks"); $argv=[ "worker.php", ' . var_export($realProj, true) . ' ]; require ' . var_export(__DIR__ . '/../worker.php', true) . ';'),
        ''
    );
    exec($realWorkerCmd, $rwOut, $rwCode);
    $afterDupWorker = loadProject($realProj);
    releaseWorkerLock($holderLock);
    assertTest('2. Duplicate real worker.php exits 0 without touching active project', $rwCode === 0 && ($afterDupWorker['status'] ?? null) === 'checking');

    // Lock release on exception
    $exProj = 'project_wlock_ex';
    $readyEx = $tmpBase . '/wlex.ready';
    $pEx = proc_open([PHP_BINARY, __FILE__, '--child-worker-lock', $tmpBase, $exProj, $readyEx, '100', 'exception'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesEx);
    waitForFile($readyEx);
    $exitEx = proc_close($pEx);
    assertTest('2. Lock released when worker throws uncaught exception', $exitEx !== 0 && isWorkerLockHeld($exProj) === false);

    // Lock release on SIGKILL (process termination)
    if (function_exists('proc_terminate')) {
        $killProj = 'project_wlock_kill';
        $readyKill = $tmpBase . '/wlkill.ready';
        $pKill = proc_open([PHP_BINARY, __FILE__, '--child-worker-lock', $tmpBase, $killProj, $readyKill, '5000', 'normal'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesKill);
        waitForFile($readyKill);
        assertTest('2. Worker holds lock before termination', isWorkerLockHeld($killProj) === true);
        proc_terminate($pKill, 9);
        proc_close($pKill);
        assertTest('2. OS releases flock automatically after SIGKILL', isWorkerLockHeld($killProj) === false);
    }

    // ── 3. Duplicate Scan Prevention ─────────────────────────────────────────
    $dupProjId = 'project_dup_concurrent';
    $s1 = proc_open([PHP_BINARY, __FILE__, '--child-start-scan', $tmpBase, 'https://example.com/landing', $dupProjId], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $sp1);
    $s2 = proc_open([PHP_BINARY, __FILE__, '--child-start-scan', $tmpBase, 'https://EXAMPLE.com/landing#top', $dupProjId], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $sp2);
    $so1 = json_decode(trim((string)stream_get_contents($sp1[1])), true);
    $so2 = json_decode(trim((string)stream_get_contents($sp2[1])), true);
    $se1 = proc_close($s1);
    $se2 = proc_close($s2);
    $successCount = (($so1['ok'] ?? false) ? 1 : 0) + (($so2['ok'] ?? false) ? 1 : 0);
    $conflictCount = ((($so1['code'] ?? 0) === 409) ? 1 : 0) + ((($so2['code'] ?? 0) === 409) ? 1 : 0);
    assertTest('3. Two concurrent start requests for same project ID allow only one', $successCount === 1 && $conflictCount === 1, json_encode([$so1, $so2]));

    // Concurrent URL-level duplicate prevention (different generated project IDs, same normalized URL)
    $u1 = proc_open([PHP_BINARY, __FILE__, '--child-start-scan', $tmpBase, 'https://dup-site.example/path?utm_source=a', '__NONE__'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $up1);
    $u2 = proc_open([PHP_BINARY, __FILE__, '--child-start-scan', $tmpBase, 'https://DUP-SITE.example/path#frag', '__NONE__'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $up2);
    $uo1 = json_decode(trim((string)stream_get_contents($up1[1])), true);
    $uo2 = json_decode(trim((string)stream_get_contents($up2[1])), true);
    proc_close($u1);
    proc_close($u2);
    $uSuccess = (($uo1['ok'] ?? false) ? 1 : 0) + (($uo2['ok'] ?? false) ? 1 : 0);
    $uConflict = ((($uo1['code'] ?? 0) === 409) ? 1 : 0) + ((($uo2['code'] ?? 0) === 409) ? 1 : 0);
    assertTest('3. Two concurrent start requests for same normalized URL allow only one', $uSuccess === 1 && $uConflict === 1, json_encode([$uo1, $uo2]));

    // Completed scan allows starting a new scan for same URL
    updateProject($dupProjId, function ($p) {
        $p['status'] = 'completed';
        return $p;
    });
    $afterComplete = createProjectIfNoDuplicate('https://example.com/landing', 'Re-scan', null, true, $dupProjId);
    assertTest('3. Completed scan can be restarted cleanly', $afterComplete['ok'] === true && $afterComplete['code'] === 200);

    // ── 4. Heartbeat & Concurrent Progress Updates ───────────────────────────
    $hbProj = 'project_hb_race';
    saveProject($hbProj, [
        'id' => $hbProj,
        'project_name' => 'HB Test',
        'website_url' => 'https://hb.example/',
        'status' => 'checking',
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
        'heartbeat_at' => null,
        'progress' => ['total_urls' => 10, 'processed' => 0],
        'results' => [],
    ]);
    $phb = proc_open([PHP_BINARY, __FILE__, '--child-heartbeat-vs-progress', $tmpBase, $hbProj, 'heartbeat'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $hbPipes);
    $ppr = proc_open([PHP_BINARY, __FILE__, '--child-heartbeat-vs-progress', $tmpBase, $hbProj, 'progress'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $prPipes);
    $ehb = proc_close($phb);
    $epr = proc_close($ppr);
    $hbFinal = loadProject($hbProj);
    assertTest(
        '4. Concurrent heartbeat and progress updates preserve both',
        $ehb === 0 && $epr === 0
        && ($hbFinal['progress']['processed'] ?? null) === 10
        && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)($hbFinal['heartbeat_at'] ?? '')) === 1,
        json_encode($hbFinal['progress'] ?? null) . ' hb=' . ($hbFinal['heartbeat_at'] ?? 'null')
    );

    // ── 5. Stale Worker Detection & Recovery ─────────────────────────────────
    $now = 1800001000;

    // 5a. Healthy worker with fresh heartbeat -> NOT recovered
    $freshProj = 'project_fresh_hb';
    saveProject($freshProj, [
        'id' => $freshProj,
        'status' => 'checking',
        'created_at' => date('Y-m-d H:i:s', $now - 30),
        'updated_at' => date('Y-m-d H:i:s', $now - 30),
        'heartbeat_at' => date('Y-m-d H:i:s', $now - 30),
        'progress' => ['processed' => 2, 'total_urls' => 10],
    ]);
    $freshRec = recoverStaleProjectIfNeeded($freshProj, 120, $now);
    assertTest('5a. Healthy fresh heartbeat is not recovered', $freshRec['recovered'] === false && $freshRec['reason'] === 'heartbeat_fresh');

    // 5b. Slow worker with old heartbeat BUT holding worker lock -> NOT recovered
    $aliveSlowProj = 'project_alive_slow';
    saveProject($aliveSlowProj, [
        'id' => $aliveSlowProj,
        'status' => 'checking',
        'created_at' => date('Y-m-d H:i:s', $now - 300),
        'updated_at' => date('Y-m-d H:i:s', $now - 300),
        'heartbeat_at' => date('Y-m-d H:i:s', $now - 300),
        'progress' => ['processed' => 4, 'total_urls' => 10],
    ]);
    $slowReady = $tmpBase . '/slow.ready';
    $pSlow = proc_open([PHP_BINARY, __FILE__, '--child-worker-lock', $tmpBase, $aliveSlowProj, $slowReady, '500', 'normal'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $slowPipes);
    waitForFile($slowReady);
    $slowRec = recoverStaleProjectIfNeeded($aliveSlowProj, 120, $now);
    proc_close($pSlow);
    assertTest('5b. Worker holding execution lock is NOT marked dead despite old heartbeat', $slowRec['recovered'] === false && $slowRec['reason'] === 'worker_alive' && loadProject($aliveSlowProj)['status'] === 'checking');

    // 5c. Crashed worker (old heartbeat AND no worker lock) -> recovered cleanly & idempotently
    $staleProj = 'project_crashed_stale';
    saveProject($staleProj, [
        'id' => $staleProj,
        'website_url' => 'https://crashed.example/',
        'status' => 'checking',
        'created_at' => date('Y-m-d H:i:s', $now - 500),
        'updated_at' => date('Y-m-d H:i:s', $now - 300),
        'heartbeat_at' => date('Y-m-d H:i:s', $now - 300),
        'progress' => ['processed' => 7, 'total_urls' => 20],
        'results' => [['url' => 'https://crashed.example/', 'status' => 'clean']],
    ]);
    $rec1 = recoverStaleProjectIfNeeded($staleProj, 120, $now);
    $rec2 = recoverStaleProjectIfNeeded($staleProj, 120, $now);
    $staleLoaded = loadProject($staleProj);
    assertTest(
        '5c. Stale scan recovered to failed preserving partial progress/results',
        $rec1['recovered'] === true
        && ($staleLoaded['status'] ?? null) === 'failed'
        && ($staleLoaded['progress']['processed'] ?? null) === 7
        && count($staleLoaded['results'] ?? []) === 1
        && !empty($staleLoaded['error'])
    );
    assertTest('5c. Repeated stale recovery is idempotent', $rec2['recovered'] === false && ($staleLoaded['status'] ?? null) === 'failed');

    // Crashed scan no longer blocks restarting same website URL
    $restartAfterStale = createProjectIfNoDuplicate('https://crashed.example/', 'Restart', null, true);
    assertTest('5c. Restarting after stale recovery succeeds', $restartAfterStale['ok'] === true);

    // ── 6. Deletion Safety ───────────────────────────────────────────────────
    $delProj = 'project_del_safety';
    saveProject($delProj, [
        'id' => $delProj,
        'status' => 'checking',
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
        'heartbeat_at' => date('Y-m-d H:i:s'),
        'output_sitemap' => $delProj . '_sitemap.xml',
    ]);
    file_put_contents(projectLogPath($delProj), "sample log\n");
    file_put_contents(projectWorkerLogPath($delProj), "worker stdout\n");
    file_put_contents(projectUrlsPath($delProj), "[]\n");
    file_put_contents(projectSitemapPath($delProj), "<urlset/>\n");

    $delReady = $tmpBase . '/del.ready';
    $pDel = proc_open([PHP_BINARY, __FILE__, '--child-worker-lock', $tmpBase, $delProj, $delReady, '450', 'normal'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $delPipes);
    waitForFile($delReady);
    $delWhileActive = deleteProjectSafely($delProj);
    assertTest('6. Deletion rejected with 409 while worker holds execution lock', $delWhileActive['ok'] === false && $delWhileActive['code'] === 409 && file_exists(projectFilePath($delProj)));

    proc_close($pDel);
    $delAfterExit = deleteProjectSafely($delProj);
    assertTest(
        '6. Deletion succeeds after worker exits and cleans associated files',
        $delAfterExit['ok'] === true
        && !file_exists(projectFilePath($delProj))
        && !file_exists(projectLogPath($delProj))
        && !file_exists(projectWorkerLogPath($delProj))
        && !file_exists(projectUrlsPath($delProj))
        && !file_exists(projectSitemapPath($delProj))
    );

    // Late update/worker cannot resurrect deleted project
    $lateUpdate = updateProject($delProj, function ($p) {
        $p['status'] = 'completed';
        return $p;
    });
    assertTest('6. Worker/update after deletion cannot recreate project file', $lateUpdate['ok'] === false && $lateUpdate['status'] === 'missing' && !file_exists(projectFilePath($delProj)));

} finally {
    cleanupDir($tmpBase);
}

$failed = 0;
foreach ($results as [$name, $ok, $detail]) {
    echo ($ok ? 'PASS' : 'FAIL') . " - {$name}" . ($detail ? " ({$detail})" : '') . "\n";
    if (!$ok) $failed++;
}
echo "\n" . count($results) . " tests; {$failed} failed.\n";
exit($failed ? 1 : 0);
