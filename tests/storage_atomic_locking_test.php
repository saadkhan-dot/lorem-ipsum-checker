<?php
/**
 * Targeted tests for atomic JSON operations and file locking (Phase 1, Checkpoint 1).
 * Includes real multi-process concurrency tests via separate PHP CLI processes.
 */

require_once __DIR__ . '/../includes/storage_helper.php';

// Child worker mode for multi-process tests
if (isset($argv[1]) && $argv[1] === '--child-increment') {
    $file = $argv[2];
    $lock = $argv[3];
    $iterations = (int)$argv[4];
    $key = $argv[5];

    for ($i = 0; $i < $iterations; $i++) {
        $res = storageUpdateJson($file, function ($data) use ($key) {
            $data['total'] = ($data['total'] ?? 0) + 1;
            $data[$key] = ($data[$key] ?? 0) + 1;
            // Small delay inside critical section to maximize contention
            usleep(2000);
            return $data;
        }, $lock);
        if (!$res['ok']) {
            fwrite(STDERR, "Child increment failed: " . ($res['error'] ?? 'unknown') . "\n");
            exit(1);
        }
    }
    exit(0);
}

if (isset($argv[1]) && $argv[1] === '--child-hold-lock') {
    $lock = $argv[2];
    $readyFile = $argv[3];
    $holdMs = (int)$argv[4];

    storageWithLock($lock, LOCK_EX, function () use ($readyFile, $holdMs) {
        file_put_contents($readyFile, 'locked');
        usleep($holdMs * 1000);
    });
    exit(0);
}

if (isset($argv[1]) && $argv[1] === '--child-rmw-field') {
    $file = $argv[2];
    $lock = $argv[3];
    $mode = $argv[4];

    if ($mode === 'pause') {
        usleep(10000);
        $res = storageUpdateJson($file, function ($data) {
            $data['status'] = 'paused';
            return $data;
        }, $lock);
        exit($res['ok'] ? 0 : 1);
    }

    if ($mode === 'progress') {
        for ($i = 1; $i <= 10; $i++) {
            $res = storageUpdateJson($file, function ($data) use ($i) {
                $data['progress']['processed'] = $i;
                usleep(4000);
                return $data;
            }, $lock);
            if (!$res['ok']) {
                exit(1);
            }
        }
        exit(0);
    }
    exit(1);
}

// ─── TEST HARNESS ────────────────────────────────────────────────────────────

$tmpDir = sys_get_temp_dir() . '/lorem_storage_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0755, true);

$results = [];
function assertTest($name, $condition, $detail = '') {
    global $results;
    $results[] = [$name, (bool)$condition, $detail];
}

function cleanupDir($dir) {
    if (!is_dir($dir)) return;
    $items = scandir($dir);
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            @chmod($path, 0755);
            cleanupDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

try {
    // 1. Normal JSON read and write
    $normalFile = $tmpDir . '/normal.json';
    $normalLock = $tmpDir . '/normal.lock';
    $payload = [
        'id' => 'project_test_1',
        'url' => 'https://example.com/a/b',
        'progress' => ['processed' => 3, 'total_urls' => 10],
    ];
    $wrote = storageWriteJson($normalFile, $payload, $normalLock);
    $read = storageReadJson($normalFile, $normalLock);
    assertTest('1. Normal JSON write succeeds', $wrote === true);
    assertTest('1. Normal JSON read matches written payload', $read === $payload);

    // 2. Missing JSON file handling
    $missingFile = $tmpDir . '/does_not_exist.json';
    $missingLock = $tmpDir . '/missing.lock';
    $missingRes = storageReadJsonResult($missingFile, $missingLock);
    $missingSimple = storageReadJson($missingFile, $missingLock);
    $missingUpdate = storageUpdateJson($missingFile, function ($d) {
        return ['should_not_exist' => true];
    }, $missingLock);
    assertTest('2. Missing file returns status=missing', $missingRes['ok'] === false && $missingRes['status'] === 'missing' && $missingRes['exists'] === false);
    assertTest('2. Missing file convenience read returns null', $missingSimple === null);
    assertTest('2. Update on missing file without create_if_missing does not create file', $missingUpdate['ok'] === false && !file_exists($missingFile));

    // 3. Invalid & empty JSON handling (must not overwrite)
    $invalidFile = $tmpDir . '/invalid.json';
    $invalidLock = $tmpDir . '/invalid.lock';
    $corruptContent = '{"id": "broken", "progress": ';
    file_put_contents($invalidFile, $corruptContent);
    $logs = [];
    $logger = function ($lvl, $msg) use (&$logs) {
        $logs[] = [$lvl, $msg];
    };
    $invalidRead = storageReadJsonResult($invalidFile, $invalidLock, $logger);
    $invalidUpdate = storageUpdateJson($invalidFile, function ($d) {
        return ['overwritten' => true];
    }, $invalidLock, ['logger' => $logger]);
    assertTest('3. Invalid JSON detected cleanly', $invalidRead['ok'] === false && $invalidRead['status'] === 'invalid_json');
    assertTest('3. Update refuses to overwrite invalid JSON', $invalidUpdate['ok'] === false && file_get_contents($invalidFile) === $corruptContent);
    assertTest('3. Invalid JSON failure was logged', count($logs) >= 2 && $logs[0][0] === 'ERROR');

    $emptyFile = $tmpDir . '/empty.json';
    file_put_contents($emptyFile, "   \n");
    $emptyRead = storageReadJsonResult($emptyFile, $tmpDir . '/empty.lock', $logger);
    assertTest('3. Empty JSON file detected cleanly', $emptyRead['ok'] === false && $emptyRead['status'] === 'empty');

    // 4. Atomic write behavior (no leftover temp files, glob('*.json') clean)
    $atomicDir = $tmpDir . '/atomic';
    mkdir($atomicDir, 0755, true);
    $atomicFile = $atomicDir . '/proj.json';
    storageWriteJson($atomicFile, ['step' => 1], $tmpDir . '/atomic.lock');
    storageWriteJson($atomicFile, ['step' => 2], $tmpDir . '/atomic.lock');
    $dirEntries = array_values(array_diff(scandir($atomicDir), ['.', '..']));
    assertTest('4. Atomic write leaves only target file (no leftover temp files)', $dirEntries === ['proj.json']);
    assertTest('4. Atomic write updates content completely', storageReadJson($atomicFile, $tmpDir . '/atomic.lock') === ['step' => 2]);

    // 5. Lock acquisition and release (cross-process lock contention + exception safety)
    $lockTestFile = $tmpDir . '/lock_test.lock';
    $readyFile = $tmpDir . '/lock_ready.flag';
    $cmd = [PHP_BINARY, __FILE__, '--child-hold-lock', $lockTestFile, $readyFile, '400'];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $deadline = microtime(true) + 3.0;
    while (!file_exists($readyFile) && microtime(true) < $deadline) {
        usleep(10000);
    }
    $probeFp = fopen($lockTestFile, 'c');
    $acquiredWhileHeld = flock($probeFp, LOCK_EX | LOCK_NB);
    if ($acquiredWhileHeld) {
        flock($probeFp, LOCK_UN);
    }
    fclose($probeFp);
    $childExit = proc_close($proc);

    // After child completes, lock must be released
    $probeFp2 = fopen($lockTestFile, 'c');
    $acquiredAfterExit = flock($probeFp2, LOCK_EX | LOCK_NB);
    if ($acquiredAfterExit) {
        flock($probeFp2, LOCK_UN);
    }
    fclose($probeFp2);

    // Exception inside storageWithLock must still release lock
    $threw = false;
    try {
        storageWithLock($lockTestFile, LOCK_EX, function () {
            throw new RuntimeException('Simulated callback exception');
        });
    } catch (RuntimeException $e) {
        $threw = true;
    }
    $probeFp3 = fopen($lockTestFile, 'c');
    $acquiredAfterException = flock($probeFp3, LOCK_EX | LOCK_NB);
    if ($acquiredAfterException) {
        flock($probeFp3, LOCK_UN);
    }
    fclose($probeFp3);

    assertTest('5. Lock blocks concurrent exclusive acquisition while held', $childExit === 0 && $acquiredWhileHeld === false);
    assertTest('5. Lock is released after holder finishes', $acquiredAfterExit === true);
    assertTest('5. Lock is released even when callback throws', $threw === true && $acquiredAfterException === true);

    // 6a. Two concurrent PHP processes doing read-modify-write increments (must lose 0 updates)
    $concFile = $tmpDir . '/concurrent.json';
    $concLock = $tmpDir . '/concurrent.lock';
    storageWriteJson($concFile, ['total' => 0, 'p1' => 0, 'p2' => 0], $concLock);

    $p1 = proc_open([PHP_BINARY, __FILE__, '--child-increment', $concFile, $concLock, '25', 'p1'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
    $p2 = proc_open([PHP_BINARY, __FILE__, '--child-increment', $concFile, $concLock, '25', 'p2'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
    $e1 = proc_close($p1);
    $e2 = proc_close($p2);
    $finalConc = storageReadJson($concFile, $concLock);
    assertTest(
        '6a. Two concurrent processes perform 25 RMW updates each without lost updates',
        $e1 === 0 && $e2 === 0 && $finalConc === ['total' => 50, 'p1' => 25, 'p2' => 25],
        'Got: ' . json_encode($finalConc)
    );

    // 6b. Concurrent pause status update vs worker progress updates
    $statusFile = $tmpDir . '/status_race.json';
    $statusLock = $tmpDir . '/status_race.lock';
    storageWriteJson($statusFile, ['status' => 'checking', 'progress' => ['processed' => 0]], $statusLock);
    $pw = proc_open([PHP_BINARY, __FILE__, '--child-rmw-field', $statusFile, $statusLock, 'progress'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pwPipes);
    $pp = proc_open([PHP_BINARY, __FILE__, '--child-rmw-field', $statusFile, $statusLock, 'pause'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $ppPipes);
    $ew = proc_close($pw);
    $ep = proc_close($pp);
    $finalRace = storageReadJson($statusFile, $statusLock);
    assertTest(
        '6b. Concurrent progress and pause RMW preserve both status=paused and processed=10',
        $ew === 0 && $ep === 0 && ($finalRace['status'] ?? null) === 'paused' && ($finalRace['progress']['processed'] ?? null) === 10,
        'Got: ' . json_encode($finalRace)
    );

    // 7. Failure during encoding, writing, or renaming does not corrupt original file
    $failDir = $tmpDir . '/fail_dir';
    mkdir($failDir, 0755, true);
    $failFile = $failDir . '/orig.json';
    $failLock = $tmpDir . '/fail.lock';
    $origData = ['intact' => true, 'version' => 1];
    storageWriteJson($failFile, $origData, $failLock);
    $origBytes = file_get_contents($failFile);

    // 7a. JSON encode failure (NAN)
    $failEncode = storageWriteJson($failFile, ['bad' => NAN], $failLock, STORAGE_JSON_FLAGS, $logger);
    assertTest('7a. JSON encode failure leaves original file intact', $failEncode === false && file_get_contents($failFile) === $origBytes);

    // 7b. Mid-write failure hook
    $failWrite = storageWriteJson($failFile, ['intact' => false], $failLock, STORAGE_JSON_FLAGS, $logger, [
        'write_fn' => function ($fp, $encoded) {
            fwrite($fp, substr($encoded, 0, 5));
            return false; // simulate disk full / interrupted write
        },
    ]);
    $leftoversAfterWrite = array_values(array_diff(scandir($failDir), ['.', '..']));
    assertTest('7b. Write failure leaves original file intact and cleans temp file', $failWrite === false && file_get_contents($failFile) === $origBytes && $leftoversAfterWrite === ['orig.json']);

    // 7c. Rename failure hook
    $failRename = storageWriteJson($failFile, ['intact' => false], $failLock, STORAGE_JSON_FLAGS, $logger, [
        'rename_fn' => function ($src, $dst) {
            return false;
        },
    ]);
    $leftoversAfterRename = array_values(array_diff(scandir($failDir), ['.', '..']));
    assertTest('7c. Rename failure leaves original file intact and cleans temp file', $failRename === false && file_get_contents($failFile) === $origBytes && $leftoversAfterRename === ['orig.json']);

    // 7d. Real OS read-only directory failure
    chmod($failDir, 0555);
    $failPerm = storageWriteJson($failFile, ['intact' => false], $failLock, STORAGE_JSON_FLAGS, $logger);
    chmod($failDir, 0755);
    assertTest('7d. Non-writable directory write failure preserves original file', $failPerm === false && file_get_contents($failFile) === $origBytes);

} finally {
    cleanupDir($tmpDir);
}

$failed = 0;
foreach ($results as [$name, $passed, $detail]) {
    echo ($passed ? 'PASS' : 'FAIL') . " - {$name}" . ($detail ? " ({$detail})" : '') . "\n";
    if (!$passed) $failed++;
}
echo "\n" . count($results) . " tests; {$failed} failed.\n";
exit($failed ? 1 : 0);
