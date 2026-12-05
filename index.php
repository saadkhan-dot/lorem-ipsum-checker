<?php
/**
 * Authenticated entrypoint serving index.html behind fail-closed Basic Auth.
 */
require_once __DIR__ . '/includes/auth_helper.php';
requireHttpBasicAuth(false);

header('Content-Type: text/html; charset=UTF-8');
readfile(__DIR__ . '/index.html');
