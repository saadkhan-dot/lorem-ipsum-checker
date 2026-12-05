<?php
/**
 * Storage Helper Module
 * Centralizes safe JSON file operations with flock() locking and atomic writes.
 */

/**
 * Default JSON encoding flags preserving existing formatting.
 */
define('STORAGE_JSON_FLAGS', JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

/**
 * Resolve the persistent application data directory from APP_DATA_DIR or default to ./data.
 */
function resolveAppDataDir(?string $defaultBaseDir = null): string {
    $envVal = getenv('APP_DATA_DIR');
    if ($envVal === false || trim((string)$envVal) === '') {
        $envVal = $_ENV['APP_DATA_DIR'] ?? $_SERVER['APP_DATA_DIR'] ?? '';
    }
    $envVal = trim((string)$envVal);
    if ($envVal !== '') {
        return rtrim($envVal, "/\\");
    }
    $base = $defaultBaseDir !== null ? rtrim($defaultBaseDir, "/\\") : dirname(__DIR__);
    return $base . '/data';
}

/**
 * Define data directory constants (DATA_DIR, PROJECTS_DIR, LOGS_DIR, SITEMAPS_DIR, LOCK_DIR)
 * and ensure all required subdirectories exist.
 */
function initAppDataDirectories(?string $defaultBaseDir = null): void {
    if (!defined('DATA_DIR')) define('DATA_DIR', resolveAppDataDir($defaultBaseDir));
    if (!defined('PROJECTS_DIR')) define('PROJECTS_DIR', DATA_DIR . '/projects');
    if (!defined('LOGS_DIR')) define('LOGS_DIR', DATA_DIR . '/logs');
    if (!defined('SITEMAPS_DIR')) define('SITEMAPS_DIR', DATA_DIR . '/sitemaps');
    if (!defined('LOCK_DIR')) define('LOCK_DIR', DATA_DIR . '/locks');

    foreach ([DATA_DIR, PROJECTS_DIR, LOGS_DIR, SITEMAPS_DIR, LOCK_DIR] as $dir) {
        if (!file_exists($dir)) {
            @mkdir($dir, 0755, true);
        }
    }
}

/**
 * Worker lifecycle constants.
 */
if (!defined('WORKER_HEARTBEAT_INTERVAL')) {
    define('WORKER_HEARTBEAT_INTERVAL', 10); // seconds between project.json heartbeat writes
}
if (!defined('WORKER_STALE_THRESHOLD')) {
    define('WORKER_STALE_THRESHOLD', 120); // seconds without heartbeat before dead worker recovery
}
if (!defined('ACTIVE_SCAN_STATUSES')) {
    define('ACTIVE_SCAN_STATUSES', [
        'initializing',
        'detecting_sitemap',
        'generating_sitemap',
        'extracting',
        'checking',
        'paused',
    ]);
}

/**
 * Log an internal storage error using the provided logger callback or error_log().
 */
function _storageLog($level, $message, ?callable $logger = null) {
    if ($logger !== null) {
        $logger($level, $message);
        return;
    }
    error_log("[storage_helper] [{$level}] {$message}");
}

/**
 * Resolve the lock file path for a JSON file.
 * Pass '' (empty string) to skip locking; pass null to default to "<filePath>.lock".
 */
function _storageResolveLockPath($filePath, $lockPath) {
    if ($lockPath === '') {
        return '';
    }
    if ($lockPath !== null) {
        return $lockPath;
    }
    return $filePath . '.lock';
}

/**
 * Execute a callback while holding a shared or exclusive flock() on $lockPath.
 * Guarantees lock release in finally even if the callback throws.
 *
 * @return array ['ok' => bool, 'result' => mixed, 'error' => ?string]
 */
function storageWithLock($lockPath, $lockType, callable $callback, ?callable $logger = null) {
    if ($lockPath === '') {
        return ['ok' => true, 'result' => $callback(), 'error' => null];
    }

    $lockDir = dirname($lockPath);
    if (!is_dir($lockDir) && !@mkdir($lockDir, 0755, true) && !is_dir($lockDir)) {
        $err = "Failed to create lock directory for " . basename($lockPath);
        _storageLog('ERROR', $err, $logger);
        return ['ok' => false, 'result' => null, 'error' => $err];
    }

    $lockHandle = @fopen($lockPath, 'c');
    if ($lockHandle === false) {
        $err = "Failed to open lock file: " . basename($lockPath);
        _storageLog('ERROR', $err, $logger);
        return ['ok' => false, 'result' => null, 'error' => $err];
    }

    if (!@flock($lockHandle, $lockType)) {
        @fclose($lockHandle);
        $err = "Failed to acquire file lock: " . basename($lockPath);
        _storageLog('ERROR', $err, $logger);
        return ['ok' => false, 'result' => null, 'error' => $err];
    }

    try {
        $result = $callback();
        return ['ok' => true, 'result' => $result, 'error' => null];
    } finally {
        @flock($lockHandle, LOCK_UN);
        @fclose($lockHandle);
    }
}

/**
 * Read and decode a JSON file without acquiring a lock (caller must hold lock if needed).
 *
 * @return array ['ok' => bool, 'exists' => bool, 'status' => string, 'data' => ?array, 'error' => ?string]
 */
function _storageReadJsonUnlocked($filePath, ?callable $logger = null) {
    clearstatcache(true, $filePath);

    if (!file_exists($filePath)) {
        return [
            'ok' => false,
            'exists' => false,
            'status' => 'missing',
            'data' => null,
            'error' => null,
        ];
    }

    $raw = @file_get_contents($filePath);
    if ($raw === false) {
        $err = "Failed to read JSON file: " . basename($filePath);
        _storageLog('ERROR', $err, $logger);
        return [
            'ok' => false,
            'exists' => true,
            'status' => 'read_error',
            'data' => null,
            'error' => $err,
        ];
    }

    if (trim($raw) === '') {
        $err = "JSON file is empty: " . basename($filePath);
        _storageLog('ERROR', $err, $logger);
        return [
            'ok' => false,
            'exists' => true,
            'status' => 'empty',
            'data' => null,
            'error' => $err,
        ];
    }

    $decoded = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        $reason = json_last_error() !== JSON_ERROR_NONE
            ? json_last_error_msg()
            : 'Expected JSON object or array';
        $err = "Invalid JSON in " . basename($filePath) . ": {$reason}";
        _storageLog('ERROR', $err, $logger);
        return [
            'ok' => false,
            'exists' => true,
            'status' => 'invalid_json',
            'data' => null,
            'error' => $err,
        ];
    }

    return [
        'ok' => true,
        'exists' => true,
        'status' => 'ok',
        'data' => $decoded,
        'error' => null,
    ];
}

/**
 * Atomically write JSON data to $filePath using a temp file in the same directory and rename().
 * Caller must hold an exclusive lock if shared across processes.
 *
 * @return array ['ok' => bool, 'error' => ?string]
 */
function _storageWriteJsonUnlocked($filePath, $data, $flags = STORAGE_JSON_FLAGS, ?callable $logger = null, ?callable $writeFn = null, ?callable $renameFn = null) {
    $encoded = @json_encode($data, $flags);
    if ($encoded === false) {
        $err = "JSON encoding failed for " . basename($filePath) . ": " . json_last_error_msg();
        _storageLog('ERROR', $err, $logger);
        return ['ok' => false, 'error' => $err];
    }

    $dir = dirname($filePath);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        $err = "Failed to create directory for " . basename($filePath);
        _storageLog('ERROR', $err, $logger);
        return ['ok' => false, 'error' => $err];
    }

    try {
        $suffix = bin2hex(random_bytes(6));
    } catch (Exception $e) {
        $suffix = uniqid('', true);
    }

    // Use a non-.json temp name in the same directory so glob('*.json') ignores in-flight writes.
    $tmpFile = $dir . '/.' . basename($filePath) . '.tmp.' . getmypid() . '.' . $suffix;
    $fp = @fopen($tmpFile, 'xb');
    if ($fp === false) {
        $err = "Failed to create temporary file for " . basename($filePath);
        _storageLog('ERROR', $err, $logger);
        return ['ok' => false, 'error' => $err];
    }

    $writtenOk = false;
    try {
        if ($writeFn !== null) {
            $writtenOk = (bool)$writeFn($fp, $encoded, $tmpFile);
        } else {
            $totalBytes = strlen($encoded);
            $bytesWritten = 0;
            while ($bytesWritten < $totalBytes) {
                $chunk = @fwrite($fp, substr($encoded, $bytesWritten));
                if ($chunk === false || $chunk === 0) {
                    break;
                }
                $bytesWritten += $chunk;
            }
            $writtenOk = ($bytesWritten === $totalBytes);
        }

        if (!$writtenOk) {
            $err = "Incomplete write to temporary file for " . basename($filePath);
            _storageLog('ERROR', $err, $logger);
            return ['ok' => false, 'error' => $err];
        }

        if (!@fflush($fp)) {
            $err = "Failed to flush temporary file for " . basename($filePath);
            _storageLog('ERROR', $err, $logger);
            return ['ok' => false, 'error' => $err];
        }

        if (function_exists('fsync')) {
            @fsync($fp);
        }
    } finally {
        @fclose($fp);
        if (!$writtenOk && file_exists($tmpFile)) {
            @unlink($tmpFile);
        }
    }

    $targetPerms = file_exists($filePath) ? (@fileperms($filePath) & 0777) : 0644;
    if ($targetPerms) {
        @chmod($tmpFile, $targetPerms);
    }

    $renamed = $renameFn !== null
        ? (bool)$renameFn($tmpFile, $filePath)
        : @rename($tmpFile, $filePath);

    if (!$renamed) {
        if (file_exists($tmpFile)) {
            @unlink($tmpFile);
        }
        $err = "Atomic rename failed for " . basename($filePath);
        _storageLog('ERROR', $err, $logger);
        return ['ok' => false, 'error' => $err];
    }

    return ['ok' => true, 'error' => null];
}

/**
 * Safely read a JSON file under a shared flock() and return structured status + data.
 *
 * @return array ['ok' => bool, 'exists' => bool, 'status' => string, 'data' => ?array, 'error' => ?string]
 */
function storageReadJsonResult($filePath, $lockPath = null, ?callable $logger = null) {
    $resolvedLock = _storageResolveLockPath($filePath, $lockPath);
    if ($resolvedLock !== '' && !file_exists($filePath) && !file_exists($resolvedLock)) {
        return [
            'ok' => false,
            'exists' => false,
            'status' => 'missing',
            'data' => null,
            'error' => null,
        ];
    }

    $locked = storageWithLock($resolvedLock, LOCK_SH, function () use ($filePath, $logger) {
        return _storageReadJsonUnlocked($filePath, $logger);
    }, $logger);

    if (!$locked['ok']) {
        return [
            'ok' => false,
            'exists' => file_exists($filePath),
            'status' => 'lock_error',
            'data' => null,
            'error' => $locked['error'],
        ];
    }

    return $locked['result'];
}

/**
 * Convenience wrapper returning decoded array on success or null on missing/error.
 */
function storageReadJson($filePath, $lockPath = null, ?callable $logger = null) {
    $res = storageReadJsonResult($filePath, $lockPath, $logger);
    return $res['ok'] ? $res['data'] : null;
}

/**
 * Safely write JSON data under an exclusive flock() with atomic temp-file replacement.
 */
function storageWriteJson($filePath, $data, $lockPath = null, $flags = STORAGE_JSON_FLAGS, ?callable $logger = null, array $hooks = []) {
    $resolvedLock = _storageResolveLockPath($filePath, $lockPath);
    $writeFn = $hooks['write_fn'] ?? null;
    $renameFn = $hooks['rename_fn'] ?? null;

    $locked = storageWithLock($resolvedLock, LOCK_EX, function () use ($filePath, $data, $flags, $logger, $writeFn, $renameFn) {
        return _storageWriteJsonUnlocked($filePath, $data, $flags, $logger, $writeFn, $renameFn);
    }, $logger);

    if (!$locked['ok']) {
        return false;
    }

    return $locked['result']['ok'];
}

/**
 * Perform an atomic read-modify-write on a JSON file while holding LOCK_EX across the entire cycle.
 * Never overwrites valid or corrupted data if reading fails.
 *
 * Mutator signature: function(?array $currentData, ?string &$abortReason): ?array
 * - Return modified array to persist.
 * - Return null with $abortReason === null for a clean no-op (no write).
 * - Return null with $abortReason !== null to abort with status 'aborted'.
 *
 * @return array ['ok' => bool, 'changed' => bool, 'status' => string, 'data' => ?array, 'error' => ?string]
 */
function storageUpdateJson($filePath, callable $mutator, $lockPath = null, array $options = []) {
    $resolvedLock = _storageResolveLockPath($filePath, $lockPath);
    $createIfMissing = !empty($options['create_if_missing']);
    $flags = $options['flags'] ?? STORAGE_JSON_FLAGS;
    $logger = $options['logger'] ?? null;
    $writeFn = $options['write_fn'] ?? null;
    $renameFn = $options['rename_fn'] ?? null;

    $locked = storageWithLock($resolvedLock, LOCK_EX, function () use ($filePath, $mutator, $createIfMissing, $flags, $logger, $writeFn, $renameFn) {
        $read = _storageReadJsonUnlocked($filePath, $logger);

        if ($read['status'] === 'missing') {
            if (!$createIfMissing) {
                return [
                    'ok' => false,
                    'changed' => false,
                    'status' => 'missing',
                    'data' => null,
                    'error' => 'File not found',
                ];
            }
            $current = null;
        } elseif (!$read['ok']) {
            // Do not overwrite invalid/empty/unreadable JSON with fallback data.
            return [
                'ok' => false,
                'changed' => false,
                'status' => $read['status'],
                'data' => null,
                'error' => $read['error'],
            ];
        } else {
            $current = $read['data'];
        }

        $abortReason = null;
        $updated = $mutator($current, $abortReason);

        if ($abortReason !== null) {
            return [
                'ok' => false,
                'changed' => false,
                'status' => 'aborted',
                'data' => $current,
                'error' => $abortReason,
            ];
        }

        if ($updated === null) {
            return [
                'ok' => true,
                'changed' => false,
                'status' => 'unchanged',
                'data' => $current,
                'error' => null,
            ];
        }

        $write = _storageWriteJsonUnlocked($filePath, $updated, $flags, $logger, $writeFn, $renameFn);
        if (!$write['ok']) {
            return [
                'ok' => false,
                'changed' => false,
                'status' => 'write_error',
                'data' => $current,
                'error' => $write['error'],
            ];
        }

        return [
            'ok' => true,
            'changed' => true,
            'status' => 'ok',
            'data' => $updated,
            'error' => null,
        ];
    }, $logger);

    if (!$locked['ok']) {
        return [
            'ok' => false,
            'changed' => false,
            'status' => 'lock_error',
            'data' => null,
            'error' => $locked['error'],
        ];
    }

    return $locked['result'];
}

// ─── PROJECT STORAGE HELPERS ─────────────────────────────────────────────────

/**
 * Validate a project ID strictly before using it in any filesystem path or lock name.
 * Accepts alphanumeric characters, underscores, and hyphens (1-128 chars), starting alphanumeric.
 */
function isValidProjectId($projectId) {
    return is_string($projectId)
        && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,127}$/', $projectId) === 1;
}

/**
 * Validate a plain basename (no directory separators, traversal, or control chars).
 */
function storageIsSafeFilename($filename) {
    return is_string($filename)
        && $filename !== ''
        && basename($filename) === $filename
        && strpos($filename, '..') === false
        && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,200}$/', $filename) === 1;
}

/**
 * Verify that $candidatePath resolves inside $baseDir.
 */
function storagePathWithinDir($baseDir, $candidatePath) {
    $realBase = realpath($baseDir);
    if ($realBase === false) {
        return false;
    }
    $parentReal = realpath(dirname($candidatePath));
    if ($parentReal === false) {
        return false;
    }
    $prefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    return $parentReal === $realBase || strpos($parentReal . DIRECTORY_SEPARATOR, $prefix) === 0;
}

/**
 * Build a logger callback routing project storage errors to logMessage() when available.
 */
function projectStorageLogger($projectId) {
    if (!isValidProjectId($projectId) || !function_exists('logMessage')) {
        return null;
    }
    return function ($level, $message) use ($projectId) {
        logMessage($projectId, $level, $message);
    };
}

/**
 * Resolve project JSON path using PROJECTS_DIR.
 */
function projectFilePath($projectId) {
    if (!isValidProjectId($projectId)) {
        throw new InvalidArgumentException('Invalid project ID');
    }
    return PROJECTS_DIR . '/' . $projectId . '.json';
}

/**
 * Resolve project data lock path using LOCK_DIR.
 */
function projectLockPath($projectId) {
    if (!isValidProjectId($projectId)) {
        throw new InvalidArgumentException('Invalid project ID');
    }
    return LOCK_DIR . '/' . $projectId . '.lock';
}

/**
 * Resolve dedicated worker execution lock path using LOCK_DIR.
 */
function projectWorkerLockPath($projectId) {
    if (!isValidProjectId($projectId)) {
        throw new InvalidArgumentException('Invalid project ID');
    }
    return LOCK_DIR . '/' . $projectId . '.worker.lock';
}

/**
 * Resolve project log path using LOGS_DIR.
 */
function projectLogPath($projectId) {
    if (!isValidProjectId($projectId)) {
        throw new InvalidArgumentException('Invalid project ID');
    }
    return LOGS_DIR . '/' . $projectId . '.log';
}

/**
 * Resolve worker stdout/stderr log path using LOGS_DIR.
 */
function projectWorkerLogPath($projectId) {
    if (!isValidProjectId($projectId)) {
        throw new InvalidArgumentException('Invalid project ID');
    }
    return LOGS_DIR . '/' . $projectId . '_worker.log';
}

/**
 * Resolve discovered URLs JSON path using SITEMAPS_DIR.
 */
function projectUrlsPath($projectId) {
    if (!isValidProjectId($projectId)) {
        throw new InvalidArgumentException('Invalid project ID');
    }
    return SITEMAPS_DIR . '/' . $projectId . '_urls.json';
}

/**
 * Resolve generated sitemap XML path using SITEMAPS_DIR.
 */
function projectSitemapPath($projectId) {
    if (!isValidProjectId($projectId)) {
        throw new InvalidArgumentException('Invalid project ID');
    }
    return SITEMAPS_DIR . '/' . $projectId . '_sitemap.xml';
}

/**
 * Load project JSON with full status metadata.
 */
function loadProjectResult($projectId) {
    if (!isValidProjectId($projectId)) {
        return [
            'ok' => false,
            'exists' => false,
            'status' => 'invalid_id',
            'data' => null,
            'error' => 'Invalid project ID',
        ];
    }
    return storageReadJsonResult(
        projectFilePath($projectId),
        projectLockPath($projectId),
        projectStorageLogger($projectId)
    );
}

/**
 * Load project data (backward-compatible helper returning ?array).
 */
function loadProject($projectId) {
    $res = loadProjectResult($projectId);
    return $res['ok'] ? $res['data'] : null;
}

/**
 * Save project data atomically with exclusive file locking.
 */
function saveProject($projectId, $data) {
    if (!isValidProjectId($projectId)) {
        return false;
    }
    return storageWriteJson(
        projectFilePath($projectId),
        $data,
        projectLockPath($projectId),
        STORAGE_JSON_FLAGS,
        projectStorageLogger($projectId)
    );
}

/**
 * Atomically read, mutate, and save project data under a single LOCK_EX lock.
 */
function updateProject($projectId, callable $mutator, array $options = []) {
    if (!isValidProjectId($projectId)) {
        return [
            'ok' => false,
            'changed' => false,
            'status' => 'invalid_id',
            'data' => null,
            'error' => 'Invalid project ID',
        ];
    }
    if (!isset($options['logger'])) {
        $options['logger'] = projectStorageLogger($projectId);
    }
    return storageUpdateJson(
        projectFilePath($projectId),
        $mutator,
        projectLockPath($projectId),
        $options
    );
}

// ─── WORKER EXECUTION LOCK, HEARTBEAT & STALE RECOVERY ───────────────────────

/**
 * Acquire an exclusive non-blocking worker execution lock for a project.
 * Kept open for the entire lifetime of the worker process (or deletion operation).
 *
 * @return array ['ok' => bool, 'busy' => bool, 'handle' => resource|null, 'path' => ?string, 'error' => ?string]
 */
function acquireWorkerLock($projectId, ?callable $logger = null) {
    if (!isValidProjectId($projectId)) {
        return [
            'ok' => false,
            'busy' => false,
            'handle' => null,
            'path' => null,
            'error' => 'Invalid project ID',
        ];
    }

    $lockPath = projectWorkerLockPath($projectId);
    $lockDir = dirname($lockPath);
    if (!is_dir($lockDir) && !@mkdir($lockDir, 0755, true) && !is_dir($lockDir)) {
        $err = 'Failed to create worker lock directory';
        _storageLog('ERROR', $err, $logger);
        return ['ok' => false, 'busy' => false, 'handle' => null, 'path' => $lockPath, 'error' => $err];
    }

    $fp = @fopen($lockPath, 'c+');
    if ($fp === false) {
        $err = 'Failed to open worker lock file: ' . basename($lockPath);
        _storageLog('ERROR', $err, $logger);
        return ['ok' => false, 'busy' => false, 'handle' => null, 'path' => $lockPath, 'error' => $err];
    }

    if (!@flock($fp, LOCK_EX | LOCK_NB)) {
        @fclose($fp);
        return [
            'ok' => false,
            'busy' => true,
            'handle' => null,
            'path' => $lockPath,
            'error' => 'Worker lock already held by another process',
        ];
    }

    $meta = json_encode([
        'pid' => getmypid(),
        'project_id' => $projectId,
        'acquired_at' => date('Y-m-d H:i:s'),
    ], JSON_UNESCAPED_SLASHES);

    if ($meta !== false) {
        @ftruncate($fp, 0);
        @rewind($fp);
        @fwrite($fp, $meta);
        @fflush($fp);
    }

    return [
        'ok' => true,
        'busy' => false,
        'handle' => $fp,
        'path' => $lockPath,
        'error' => null,
    ];
}

/**
 * Release a previously acquired worker execution lock cleanly and idempotently.
 * Does NOT unlink the lock file inode to preserve stable flock() semantics.
 */
function releaseWorkerLock(&$lockState) {
    if (!is_array($lockState) || empty($lockState['handle']) || !is_resource($lockState['handle'])) {
        return;
    }

    $fp = $lockState['handle'];
    $lockState['handle'] = null;

    @ftruncate($fp, 0);
    @fflush($fp);
    @flock($fp, LOCK_UN);
    @fclose($fp);
}

/**
 * Check whether an active process currently holds the worker execution lock.
 * Non-blocking and does not create a lock file if none exists yet.
 */
function isWorkerLockHeld($projectId) {
    if (!isValidProjectId($projectId)) {
        return false;
    }

    $lockPath = projectWorkerLockPath($projectId);
    if (!file_exists($lockPath)) {
        return false;
    }

    $fp = @fopen($lockPath, 'c');
    if ($fp === false) {
        return false;
    }

    $acquired = @flock($fp, LOCK_EX | LOCK_NB);
    if ($acquired) {
        @flock($fp, LOCK_UN);
        @fclose($fp);
        return false;
    }

    @fclose($fp);
    return true;
}

/**
 * Record an active worker heartbeat timestamp without clobbering status or progress.
 */
function updateWorkerHeartbeat($projectId, ?string $timestamp = null, ?int $pid = null) {
    if (!isValidProjectId($projectId)) {
        return [
            'ok' => false,
            'changed' => false,
            'status' => 'invalid_id',
            'data' => null,
            'error' => 'Invalid project ID',
        ];
    }

    $nowStr = $timestamp ?? date('Y-m-d H:i:s');
    $workerPid = $pid ?? getmypid();

    return updateProject($projectId, function ($project) use ($nowStr, $workerPid) {
        $status = $project['status'] ?? null;
        if (in_array($status, ['completed', 'failed', 'deleted'], true)) {
            return null;
        }
        $project['heartbeat_at'] = $nowStr;
        $project['worker_pid'] = $workerPid;
        $project['updated_at'] = $nowStr;
        return $project;
    });
}

/**
 * Resolve the last known activity timestamp (Unix epoch) for stale worker detection.
 */
function getProjectLastActivityTimestamp(array $project) {
    $candidates = [
        $project['heartbeat_at'] ?? null,
        $project['updated_at'] ?? null,
        $project['created_at'] ?? null,
    ];
    foreach ($candidates as $raw) {
        if (is_string($raw) && $raw !== '') {
            $ts = strtotime($raw);
            if ($ts !== false) {
                return $ts;
            }
        }
    }
    return null;
}

/**
 * Detect and idempotently recover a crashed/stale scan whose worker stopped updating
 * and no longer holds the worker execution lock.
 *
 * @return array ['recovered' => bool, 'status' => ?string, 'reason' => string, 'project' => ?array]
 */
function recoverStaleProjectIfNeeded($projectId, $staleThreshold = WORKER_STALE_THRESHOLD, ?int $nowTs = null) {
    if (!isValidProjectId($projectId)) {
        return ['recovered' => false, 'status' => 'invalid_id', 'reason' => 'invalid_id', 'project' => null];
    }

    $res = loadProjectResult($projectId);
    if (!$res['ok']) {
        return ['recovered' => false, 'status' => $res['status'], 'reason' => $res['status'], 'project' => null];
    }

    $project = $res['data'];
    $status = $project['status'] ?? null;
    if (!in_array($status, ACTIVE_SCAN_STATUSES, true)) {
        return ['recovered' => false, 'status' => $status, 'reason' => 'not_active', 'project' => $project];
    }

    $now = $nowTs ?? time();
    $lastTs = getProjectLastActivityTimestamp($project);
    if ($lastTs !== null && ($now - $lastTs) < $staleThreshold) {
        return ['recovered' => false, 'status' => $status, 'reason' => 'heartbeat_fresh', 'project' => $project];
    }

    // Verify worker liveness via execution lock before attempting recovery.
    if (isWorkerLockHeld($projectId)) {
        return ['recovered' => false, 'status' => $status, 'reason' => 'worker_alive', 'project' => $project];
    }

    $workerLock = acquireWorkerLock($projectId, projectStorageLogger($projectId));
    if (!$workerLock['ok']) {
        return ['recovered' => false, 'status' => $status, 'reason' => 'worker_alive', 'project' => $project];
    }

    $recoveredPrevStatus = null;
    $recoveredLastSeen = null;

    try {
        $update = updateProject($projectId, function ($current, &$abortReason) use ($staleThreshold, $now, &$recoveredPrevStatus, &$recoveredLastSeen) {
            $curStatus = $current['status'] ?? null;
            if (!in_array($curStatus, ACTIVE_SCAN_STATUSES, true)) {
                $abortReason = 'not_active';
                return null;
            }

            $curLastTs = getProjectLastActivityTimestamp($current);
            if ($curLastTs !== null && ($now - $curLastTs) < $staleThreshold) {
                $abortReason = 'heartbeat_fresh';
                return null;
            }

            $recoveredPrevStatus = $curStatus;
            $recoveredLastSeen = $current['heartbeat_at'] ?? $current['updated_at'] ?? $current['created_at'] ?? 'unknown';
            $nowStr = date('Y-m-d H:i:s', $now);

            $current['status'] = 'failed';
            $current['error'] = "Scan interrupted: worker stopped responding (last activity {$recoveredLastSeen}, previous status: {$recoveredPrevStatus}). You can start a new scan.";
            $current['recovered_at'] = $nowStr;
            $current['updated_at'] = $nowStr;
            return $current;
        });
    } finally {
        releaseWorkerLock($workerLock);
    }

    if ($update['ok'] && !empty($update['changed'])) {
        _storageLog(
            'WARNING',
            "Recovered stale scan from '{$recoveredPrevStatus}' to 'failed' (last activity: {$recoveredLastSeen})",
            projectStorageLogger($projectId)
        );
        return [
            'recovered' => true,
            'status' => 'failed',
            'reason' => 'recovered',
            'project' => $update['data'],
        ];
    }

    return [
        'recovered' => false,
        'status' => $update['data']['status'] ?? $status,
        'reason' => $update['error'] ?? 'already_handled',
        'project' => $update['data'] ?? $project,
    ];
}

/**
 * Safely delete a project and its non-lock artifacts while holding the worker
 * execution lock and project data lock so deletion cannot race with active workers
 * or worker startup.
 *
 * @return array ['ok' => bool, 'code' => int, 'error' => ?string]
 */
function deleteProjectSafely($projectId, $staleThreshold = WORKER_STALE_THRESHOLD) {
    if (!isValidProjectId($projectId)) {
        return ['ok' => false, 'code' => 400, 'error' => 'Invalid project ID'];
    }

    // Attempt stale recovery first so crashed scans can be cleaned up safely.
    recoverStaleProjectIfNeeded($projectId, $staleThreshold);

    // Coordinate with worker ownership / startup via non-blocking worker lock.
    $workerLock = acquireWorkerLock($projectId);
    if (!$workerLock['ok']) {
        if (!empty($workerLock['busy'])) {
            return ['ok' => false, 'code' => 409, 'error' => 'Cannot delete project while a scan worker is active'];
        }
        return ['ok' => false, 'code' => 500, 'error' => 'Failed to coordinate project deletion'];
    }

    try {
        $dataLockRes = storageWithLock(projectLockPath($projectId), LOCK_EX, function () use ($projectId) {
            $projectFile = projectFilePath($projectId);
            if (!file_exists($projectFile)) {
                return ['ok' => false, 'code' => 404, 'error' => 'Project not found'];
            }

            $existing = _storageReadJsonUnlocked($projectFile);
            $outputSitemap = ($existing['ok'] && isset($existing['data']['output_sitemap']))
                ? $existing['data']['output_sitemap']
                : null;

            // Remove project data and scan artifacts; keep lock files intact to avoid inode races.
            $targets = [
                [PROJECTS_DIR, $projectFile],
                [LOGS_DIR, projectLogPath($projectId)],
                [LOGS_DIR, projectWorkerLogPath($projectId)],
                [SITEMAPS_DIR, projectUrlsPath($projectId)],
                [SITEMAPS_DIR, projectSitemapPath($projectId)],
            ];

            if (is_string($outputSitemap) && storageIsSafeFilename($outputSitemap)) {
                $targets[] = [SITEMAPS_DIR, SITEMAPS_DIR . '/' . $outputSitemap];
            }

            foreach ($targets as [$baseDir, $path]) {
                if (file_exists($path) && storagePathWithinDir($baseDir, $path)) {
                    @unlink($path);
                }
            }

            return ['ok' => true, 'code' => 200, 'error' => null];
        });

        if (!$dataLockRes['ok']) {
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to lock project for deletion'];
        }

        return $dataLockRes['result'];
    } finally {
        releaseWorkerLock($workerLock);
    }
}

/**
 * Synchronized duplicate-scan check and project creation under scan_start.lock.
 * Prevents two concurrent scan-start requests for the same project ID or target URL
 * from both creating active scans/workers.
 *
 * @return array ['ok' => bool, 'code' => int, 'project_id' => ?string, 'project' => ?array, 'error' => ?string]
 */
function createProjectIfNoDuplicate(
    $websiteUrl,
    $projectName,
    $sitemapUrl = null,
    $useSitemap = true,
    $requestedProjectId = null,
    ?callable $urlNormalizer = null
) {
    if ($requestedProjectId !== null && !isValidProjectId($requestedProjectId)) {
        return ['ok' => false, 'code' => 400, 'project_id' => null, 'project' => null, 'error' => 'Invalid project ID'];
    }

    $startLockPath = LOCK_DIR . '/scan_start.lock';
    $locked = storageWithLock($startLockPath, LOCK_EX, function () use (
        $websiteUrl,
        $projectName,
        $sitemapUrl,
        $useSitemap,
        $requestedProjectId,
        $urlNormalizer
    ) {
        if ($requestedProjectId !== null) {
            recoverStaleProjectIfNeeded($requestedProjectId);
            $existingRes = loadProjectResult($requestedProjectId);
            if ($existingRes['ok']) {
                $existingStatus = $existingRes['data']['status'] ?? null;
                if (in_array($existingStatus, ACTIVE_SCAN_STATUSES, true) || isWorkerLockHeld($requestedProjectId)) {
                    return [
                        'ok' => false,
                        'code' => 409,
                        'project_id' => null,
                        'project' => null,
                        'error' => 'An active scan already exists for this project',
                    ];
                }
            } elseif ($existingRes['status'] !== 'missing') {
                return [
                    'ok' => false,
                    'code' => 500,
                    'project_id' => null,
                    'project' => null,
                    'error' => 'Existing project state cannot be read safely',
                ];
            }
            $projectId = $requestedProjectId;
        } else {
            $projectId = 'project_' . uniqid() . '_' . time();
        }

        $targetKey = $urlNormalizer ? ($urlNormalizer($websiteUrl) ?: $websiteUrl) : $websiteUrl;
        $files = glob(PROJECTS_DIR . '/*.json');
        if ($files) {
            foreach ($files as $file) {
                $existingId = basename($file, '.json');
                if (!isValidProjectId($existingId)) {
                    continue;
                }
                $existing = loadProject($existingId);
                if (!is_array($existing)) {
                    continue;
                }
                $existingStatus = $existing['status'] ?? null;
                if (!in_array($existingStatus, ACTIVE_SCAN_STATUSES, true) && !isWorkerLockHeld($existingId)) {
                    continue;
                }

                $existingUrl = $existing['website_url'] ?? '';
                $existingKey = $urlNormalizer ? ($urlNormalizer($existingUrl) ?: $existingUrl) : $existingUrl;
                if ($existingKey === $targetKey) {
                    recoverStaleProjectIfNeeded($existingId);
                    $rechecked = loadProject($existingId);
                    $stillActive = is_array($rechecked)
                        && in_array($rechecked['status'] ?? null, ACTIVE_SCAN_STATUSES, true);
                    if ($stillActive || isWorkerLockHeld($existingId)) {
                        return [
                            'ok' => false,
                            'code' => 409,
                            'project_id' => null,
                            'project' => null,
                            'error' => 'An active scan already exists for this website',
                        ];
                    }
                }
            }
        }

        $now = date('Y-m-d H:i:s');
        $project = [
            'id' => $projectId,
            'project_name' => $projectName,
            'website_url' => $websiteUrl,
            'sitemap_url' => $sitemapUrl,
            'use_sitemap' => $useSitemap,
            'status' => 'initializing',
            'created_at' => $now,
            'updated_at' => $now,
            'heartbeat_at' => null,
            'worker_pid' => null,
            'progress' => [
                'total_urls' => 0,
                'processed' => 0,
                'clean' => 0,
                'lorem_found' => 0,
                'errors' => 0,
                'percentage' => 0,
            ],
            'results' => [],
            'sitemap_used' => false,
            'sitemap_generated' => false,
        ];

        if (!saveProject($projectId, $project)) {
            return [
                'ok' => false,
                'code' => 500,
                'project_id' => null,
                'project' => null,
                'error' => 'Failed to save project data',
            ];
        }

        return [
            'ok' => true,
            'code' => 200,
            'project_id' => $projectId,
            'project' => $project,
            'error' => null,
        ];
    });

    if (!$locked['ok']) {
        return [
            'ok' => false,
            'code' => 500,
            'project_id' => null,
            'project' => null,
            'error' => 'Failed to acquire scan start lock',
        ];
    }

    return $locked['result'];
}
