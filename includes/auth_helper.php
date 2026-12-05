<?php
/**
 * HTTP Basic Authentication Helper (Fail-Closed).
 *
 * Requires APP_USERNAME and APP_PASSWORD environment variables to be set.
 * Fails closed with HTTP 503 if credentials are not configured.
 */

function _readAuthEnvVar(string $name): string {
    $val = getenv($name);
    if ($val === false || $val === '') {
        $val = $_ENV[$name] ?? $_SERVER[$name] ?? '';
    }
    return (string)$val;
}

function _extractBasicAuthCredentials(): array {
    if (isset($_SERVER['PHP_AUTH_USER'])) {
        return [
            (string)$_SERVER['PHP_AUTH_USER'],
            (string)($_SERVER['PHP_AUTH_PW'] ?? ''),
        ];
    }

    $header = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';
    if (stripos($header, 'Basic ') === 0) {
        $decoded = base64_decode(substr($header, 6), true);
        if ($decoded !== false && strpos($decoded, ':') !== false) {
            [$u, $p] = explode(':', $decoded, 2);
            return [$u, $p];
        }
    }

    return [null, null];
}

/**
 * Enforce HTTP Basic Auth for web requests.
 *
 * @param bool $jsonError True for API JSON error responses, false for HTML responses.
 */
function requireHttpBasicAuth(bool $jsonError = false): void {
    if (PHP_SAPI === 'cli') {
        return;
    }

    $expectedUser = trim(_readAuthEnvVar('APP_USERNAME'));
    $expectedPass = _readAuthEnvVar('APP_PASSWORD');

    // Fail closed if credentials are missing or empty.
    if ($expectedUser === '' || $expectedPass === '') {
        http_response_code(503);
        if ($jsonError) {
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'error' => 'Service unavailable: authentication credentials are not configured.',
            ]);
        } else {
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Service unavailable: authentication credentials are not configured.';
        }
        exit;
    }

    [$providedUser, $providedPass] = _extractBasicAuthCredentials();
    $valid = $providedUser !== null
        && $providedPass !== null
        && hash_equals($expectedUser, $providedUser)
        && hash_equals($expectedPass, $providedPass);

    if (!$valid) {
        header('WWW-Authenticate: Basic realm="Lorem Ipsum Checker"');
        http_response_code(401);
        if ($jsonError) {
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'error' => 'Authentication required.',
            ]);
        } else {
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Authentication required.';
        }
        exit;
    }
}
