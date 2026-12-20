<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('OQLOS_PAY_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/oqlos-pay-app/lib')
    ? dirname(__DIR__) . '/oqlos-pay-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/PayConfig.php';
require_once $libDir . '/PayAuth.php';

use Oqlos\Pay\PayAuth;
use Oqlos\Pay\PayConfig;

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

try {
    $cfg = PayConfig::load();
    $sid = PayAuth::handleCallback($cfg, $_GET);
    $dest = $sid !== '' ? '/?session=' . rawurlencode($sid) : '/';
    header('Location: ' . $dest, true, 302);
    exit;
} catch (\Throwable $e) {
    $code = $e->getCode();
    http_response_code((is_int($code) && $code >= 400 && $code < 600) ? $code : 403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="pl"><meta charset="utf-8"><title>Błąd logowania</title>'
        . '<body style="font-family:sans-serif;background:#060a13;color:#e2e8f0;padding:40px">'
        . '<h2>Błąd logowania PersonAuth (pay.oqlos.com)</h2><p>'
        . htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '</p><p><a style="color:#38bdf8" href="/">Spróbuj ponownie</a></p></body></html>';
}
