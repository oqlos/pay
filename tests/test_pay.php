<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/PayConfig.php';
require_once dirname(__DIR__) . '/app/lib/PayAuth.php';
require_once dirname(__DIR__) . '/app/lib/PayStore.php';
require_once dirname(__DIR__) . '/app/lib/PayCrypto.php';
require_once dirname(__DIR__) . '/app/lib/PayProviders.php';
require_once dirname(__DIR__) . '/app/lib/PayRenderer.php';

use Oqlos\Pay\PayConfig;
use Oqlos\Pay\PayCrypto;
use Oqlos\Pay\PayProviders;
use Oqlos\Pay\PayStore;

function assertPay(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$tmp = sys_get_temp_dir() . '/oqlos-pay-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
$hookProc = null;
$payProc = null;

try {
    $secret = 'test_merchant_secret_' . bin2hex(random_bytes(8));
    $stripeWhSecret = 'whsec_test_' . bin2hex(random_bytes(8));
    $cfgFile = $tmp . '/pay.config.php';
    $dbFile = $tmp . '/pay.sqlite';
    $webhookCaptureFile = $tmp . '/captured_webhook.json';

    $hookRouter = $tmp . '/hook_receiver.php';
    file_put_contents($hookRouter, '<?php
$raw = (string)file_get_contents("php://input");
file_put_contents(' . var_export($webhookCaptureFile, true) . ', json_encode([
    "ts" => $_SERVER["HTTP_X_OQLOS_PAY_TIMESTAMP"] ?? "",
    "sig" => $_SERVER["HTTP_X_OQLOS_PAY_SIGNATURE"] ?? "",
    "ev" => $_SERVER["HTTP_X_OQLOS_PAY_EVENT"] ?? "",
    "raw" => $raw,
]));
header("Content-Type: application/json");
echo json_encode(["ok" => true]);
');

    $hookPort = 18995;
    $payPort = 18996;

    file_put_contents($cfgFile, "<?php\nreturn " . var_export([
        'base_url' => "http://127.0.0.1:{$payPort}",
        'db_path' => $dbFile,
        'allow_loopback_urls' => true,
        'personauth' => [
            'issuer' => 'https://personauth.com',
            'client_id' => 'pay-oqlos-com',
            'redirect_uri' => 'https://pay.oqlos.com/auth-callback.php',
        ],
        'seller' => ['name' => 'OqlOS Test Seller', 'email' => 'billing@oqlos.com'],
        'merchants' => [
            'user-oqlos-com' => [
                'secret' => $secret,
                'webhook_url' => "http://127.0.0.1:{$hookPort}/webhook",
                'allowed_return_hosts' => ['127.0.0.1'],
            ],
        ],
        'providers' => [
            'stripe' => ['secret_key' => '', 'publishable_key' => '', 'webhook_secret' => $stripeWhSecret],
            'bank_transfer' => ['enabled' => true, 'iban' => 'PL00111122223333444455556666'],
            'sandbox' => ['enabled' => true],
        ],
    ], true) . ";\n");

    putenv("OQLOS_PAY_CONFIG={$cfgFile}");
    putenv("OQLOS_PAY_DB={$dbFile}");
    putenv('OQLOS_PAY_ALLOW_LOOPBACK=1');

    $cfg = PayConfig::load();
    $store = new PayStore($dbFile);

    // 1. Geo-routing defaults (PL / DE / US)
    $pl = PayConfig::geoRouteFor('PL', 'payment', 'PLN');
    $de = PayConfig::geoRouteFor('DE', 'subscription', 'EUR', 'DE123456789');
    $us = PayConfig::geoRouteFor('US', 'payment', 'USD');
    assertPay($pl['region'] === 'PL' && $pl['vat_bps'] === 2300 && $pl['provider_order'][0] === 'przelewy24', 'PL geo route');
    assertPay($de['region'] === 'EU' && $de['vat_bps'] === 0 && $de['provider_order'][0] === 'stripe', 'DE VAT-UE reverse charge');
    assertPay($us['region'] === 'GLOBAL' && $us['vat_bps'] === 0, 'US export 0% VAT');

    // 2. Session creation & idempotency
    $s1 = $store->createSession([
        'merchant_id' => 'user-oqlos-com',
        'external_order_id' => 'ORD-2026-0001',
        'plan_id' => 'oqlos-operator-seat',
        'plan_name' => 'OqlOS Operator Seat',
        'tenant_slug' => 'acme-robot',
        'currency' => 'PLN',
        'amount_minor' => 24900,
        'vat_minor' => 5727,
        'gross_minor' => 30627,
        'buyer_email' => 'buyer@example.com',
        'buyer_name' => 'Acme Robotics Sp. z o.o.',
        'buyer_nip' => '5250001009',
        'buyer_country' => 'PL',
        'return_url' => "http://127.0.0.1:{$hookPort}/return",
        'cancel_url' => "http://127.0.0.1:{$hookPort}/cancel",
    ], $cfg['merchants']['user-oqlos-com'], true);
    $s2 = $store->createSession([
        'merchant_id' => 'user-oqlos-com',
        'external_order_id' => 'ORD-2026-0001',
        'plan_id' => 'oqlos-operator-seat',
        'plan_name' => 'OqlOS Operator Seat',
        'currency' => 'PLN',
        'amount_minor' => 24900,
        'vat_minor' => 5727,
        'gross_minor' => 30627,
        'buyer_email' => 'buyer@example.com',
        'buyer_name' => 'Acme Robotics Sp. z o.o.',
        'return_url' => "http://127.0.0.1:{$hookPort}/return",
        'cancel_url' => "http://127.0.0.1:{$hookPort}/cancel",
    ], $cfg['merchants']['user-oqlos-com'], true);
    assertPay($s1['id'] === $s2['id'] && str_starts_with($s1['id'], 'pay_'), 'idempotent session create');

    // 3. Bank transfer OQL- reference
    $bt = PayProviders::startBankTransfer($cfg, $store, $s1, ['terms' => true, 'digital_delivery' => true]);
    assertPay(str_starts_with($bt['reference'], 'OQL-'), 'bank transfer uses OQL- prefix');

    // 4. Live PSP fail-closed when keys empty
    $threwStripe = false;
    try {
        PayProviders::startStripeCheckout($cfg, $s1);
    } catch (\RuntimeException $e) {
        $threwStripe = ($e->getCode() === 503);
    }
    assertPay($threwStripe, 'Stripe must fail-closed with 503 when keys empty');

    $threwP24 = false;
    try {
        PayProviders::startP24Checkout($cfg, $s1);
    } catch (\RuntimeException $e) {
        $threwP24 = ($e->getCode() === 503);
    }
    assertPay($threwP24, 'P24 must fail-closed with 503 when credentials empty');

    // 5. HTTP server end-to-end: healthz, unauth CSP gate, signed merchant create/status, Stripe webhook + HMAC outbox
    $libDir = dirname(__DIR__) . '/app/lib';
    $docRoot = dirname(__DIR__) . '/app/public';
    $hookProc = proc_open("php -S 127.0.0.1:{$hookPort} " . escapeshellarg($hookRouter), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $hookPipes);
    $env = [
        'OQLOS_PAY_CONFIG' => $cfgFile,
        'OQLOS_PAY_DB' => $dbFile,
        'OQLOS_PAY_LIB_DIR' => $libDir,
        'OQLOS_PAY_ALLOW_LOOPBACK' => '1',
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $payProc = proc_open("php -S 127.0.0.1:{$payPort} -t " . escapeshellarg($docRoot), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $payPipes, null, $env);

    usleep(350000);

    // Healthz
    $hz = json_decode((string)file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=healthz"), true);
    assertPay(($hz['ok'] ?? false) === true && ($hz['service'] ?? '') === 'oqlos-pay', 'HTTP healthz ok');

    // Unauthenticated / returns PersonAuth gate + CSP + security headers; unauthenticated session & API return 401
    $ctx = stream_context_create(['http' => ['ignore_errors' => true]]);
    $indexBody = (string)file_get_contents("http://127.0.0.1:{$payPort}/", false, $ctx);
    $hdrs = strtolower(implode("\n", $http_response_header ?? []));
    assertPay(str_contains($hdrs, '200'), 'unauthenticated root renders PersonAuth login gate with 200');
    assertPay(str_contains($hdrs, 'content-security-policy:'), 'index emits CSP header');
    assertPay(str_contains($hdrs, 'x-frame-options: deny'), 'index emits X-Frame-Options: DENY');
    assertPay(str_contains($indexBody, 'PersonAuth'), 'root page prompts PersonAuth login');

    @file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=my-sessions", false, $ctx);
    $apiHdrs = strtolower(implode("\n", $http_response_header ?? []));
    assertPay(str_contains($apiHdrs, '401'), 'unauthenticated API returns 401');

    // Signed merchant sessions/create via HTTP (matching user PayClient headers)
    $createPayload = json_encode([
        'external_order_id' => 'ORD-2026-HTTP',
        'plan_id' => 'oqlos-hardware-rig',
        'plan_name' => 'OqlOS Hardware Rig',
        'currency' => 'PLN',
        'amount_minor' => 199000,
        'vat_minor' => 45770,
        'gross_minor' => 244770,
        'buyer_email' => 'http-buyer@example.com',
        'buyer_name' => 'HTTP Test Buyer',
        'return_url' => "http://127.0.0.1:{$hookPort}/return",
        'cancel_url' => "http://127.0.0.1:{$hookPort}/cancel",
    ], JSON_UNESCAPED_SLASHES);
    $ts = (string)time();
    $sig = PayCrypto::signMerchantPayload($ts, (string)$createPayload, $secret);
    $createCtx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nX-Merchant-Id: user-oqlos-com\r\nX-Pay-Timestamp: {$ts}\r\nX-Pay-Signature: {$sig}\r\n",
            'content' => $createPayload,
            'ignore_errors' => true,
        ],
    ]);
    $created = json_decode((string)file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=sessions/create", false, $createCtx), true);
    assertPay(($created['ok'] ?? false) === true && !empty($created['checkout_url']) && !empty($created['session']['id']), 'HTTP signed sessions/create ok');
    $httpSid = (string)$created['session']['id'];

    // Signed sessions/status
    $stTs = (string)time();
    $stSig = PayCrypto::signMerchantPayload($stTs, 'GET:' . $httpSid, $secret);
    $stCtx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "X-Merchant-Id: user-oqlos-com\r\nX-Pay-Timestamp: {$stTs}\r\nX-Pay-Signature: {$stSig}\r\n",
            'ignore_errors' => true,
        ],
    ]);
    $statusRes = json_decode((string)file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=sessions/status&id=" . rawurlencode($httpSid), false, $stCtx), true);
    assertPay(($statusRes['ok'] ?? false) === true && ($statusRes['session']['id'] ?? '') === $httpSid, 'HTTP signed sessions/status ok');

    // Signed Stripe webhook -> marks paid + delivers X-Oqlos-Pay-* HMAC webhook to hook_receiver
    $stripeEvent = json_encode([
        'id' => 'evt_test_oqlos_1',
        'type' => 'checkout.session.completed',
        'livemode' => false,
        'data' => [
            'object' => [
                'id' => 'cs_test_oqlos_1',
                'client_reference_id' => $httpSid,
                'payment_intent' => 'pi_test_oqlos_1',
            ],
        ],
    ], JSON_UNESCAPED_SLASHES);
    $sTs = (string)time();
    $sSig = hash_hmac('sha256', $sTs . '.' . $stripeEvent, $stripeWhSecret);
    $whCtx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nStripe-Signature: t={$sTs},v1={$sSig}\r\n",
            'content' => $stripeEvent,
            'ignore_errors' => true,
        ],
    ]);
    $whRes = json_decode((string)file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=webhook/stripe", false, $whCtx), true);
    assertPay(($whRes['ok'] ?? false) === true && ($whRes['session']['status'] ?? '') === 'paid', 'Stripe webhook marks paid');
    assertPay(($whRes['outbox']['delivered'] ?? false) === true, 'Outbox webhook delivered');

    $captured = json_decode((string)file_get_contents($webhookCaptureFile), true);
    assertPay(is_array($captured) && ($captured['ev'] ?? '') === 'payment.paid', 'Outbox captured X-Oqlos-Pay-Event');
    $expectedOutSig = PayCrypto::signMerchantPayload((string)$captured['ts'], (string)$captured['raw'], $secret);
    assertPay(hash_equals($expectedOutSig, (string)$captured['sig']), 'Outbox X-Oqlos-Pay-Signature matches PayClient contract');

    echo "PASS oqlos-pay store, fail-closed PSPs, HMAC merchant API, CSP headers, Stripe webhook, and X-Oqlos-Pay outbox\n";

    $auditRc = 0;
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/test_marketplace_settlement_audit.php'), $auditRc);
    assertPay($auditRc === 0, 'test_marketplace_settlement_audit.php passed');
} finally {
    if (is_resource($payProc)) {
        proc_terminate($payProc);
        proc_close($payProc);
    }
    if (is_resource($hookProc)) {
        proc_terminate($hookProc);
        proc_close($hookProc);
    }
    @unlink($tmp . '/pay.sqlite-shm');
    @unlink($tmp . '/pay.sqlite-wal');
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}
