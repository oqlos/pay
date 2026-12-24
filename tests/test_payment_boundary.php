<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/PayConfig.php';
require_once dirname(__DIR__) . '/app/lib/PayStore.php';

use Oqlos\Pay\PayStore;

function assertBoundary(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$ssotPath = $root . '/ssot/project.ssot.json';
$ssotRaw = (string)file_get_contents($ssotPath);
$ssot = json_decode($ssotRaw, true, 512, JSON_THROW_ON_ERROR);

// 1. Pinned HOME & responsibility owner in SSOT (INV-07)
assertBoundary(($ssot['id'] ?? '') === 'oqlos.pay', 'SSOT id is oqlos.pay');
assertBoundary(($ssot['placement']['home'] ?? '') === 'subactor', 'HOME placement is subactor');
assertBoundary(($ssot['placement']['runtimeOwner'] ?? '') === 'subactor', 'runtimeOwner is subactor');
assertBoundary(($ssot['owners'][0]['id'] ?? '') === 'github:oqlos/pay', 'owner repository is github:oqlos/pay');

$tmp = sys_get_temp_dir() . '/oqlos-pay-boundary-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
try {
    $store = new PayStore($tmp . '/pay.sqlite');
    $merchant = [
        'secret' => 'synthetic_boundary_secret',
        'webhook_url' => 'https://user.oqlos.com/webhook',
        'allowed_return_hosts' => ['user.oqlos.com'],
    ];

    // 2. Order creation is distinct from payment confirmation (not paid yet, no consent capture)
    $session = $store->createSession([
        'merchant_id' => 'user-oqlos-com',
        'external_order_id' => 'ORD-INV-07',
        'plan_id' => 'oqlos-operator-seat',
        'plan_name' => 'OqlOS Operator Seat',
        'currency' => 'PLN',
        'amount_minor' => 10000,
        'vat_minor' => 2300,
        'gross_minor' => 12300,
        'buyer_email' => 'buyer@example.com',
        'buyer_name' => 'Boundary Buyer',
        'return_url' => 'https://user.oqlos.com/return',
        'cancel_url' => 'https://user.oqlos.com/cancel',
    ], $merchant, false);

    assertBoundary(($session['status'] ?? '') !== 'paid', 'order creation does not mark session paid');
    assertBoundary(empty($session['paid_at']), 'order creation has no paid_at timestamp');
    assertBoundary(empty($session['consent_capture_id']), 'no separate consent capture artifact is created');

    echo "PASS oqlos/pay INV-07 HOME/owner SSOT & order-vs-payment boundary verified\n";
} finally {
    @unlink($tmp . '/pay.sqlite-shm');
    @unlink($tmp . '/pay.sqlite-wal');
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}
