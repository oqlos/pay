<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('OQLOS_PAY_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/oqlos-pay-app/lib')
    ? dirname(__DIR__) . '/oqlos-pay-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/PayConfig.php';
require_once $libDir . '/PayAuth.php';
require_once $libDir . '/PayStore.php';
require_once $libDir . '/PayCrypto.php';
require_once $libDir . '/PayProviders.php';

use Oqlos\Pay\PayAuth;
use Oqlos\Pay\PayConfig;
use Oqlos\Pay\PayCrypto;
use Oqlos\Pay\PayProviders;
use Oqlos\Pay\PayStore;

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$sendJson = static function (int $status, array $payload): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

try {
    $op = (string)($_GET['op'] ?? '');
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $cfg = PayConfig::load();

    if ($op === 'healthz' && $method === 'GET') {
        $sendJson(200, ['ok' => true, 'service' => 'oqlos-pay', 'schema' => 'oqlos.pay/v1']);
    }

    if ($op === 'openapi' && $method === 'GET') {
        $sendJson(200, [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'OqlOS Pay Gateway API',
                'version' => '1.0.0',
                'description' => 'Hosted checkout, HMAC merchant API, and fail-closed PSP gateway for pay.oqlos.com.',
            ],
            'servers' => [['url' => 'https://pay.oqlos.com']],
            'paths' => [
                '/api.php?op=healthz' => ['get' => ['summary' => 'Health check']],
                '/api.php?op=providers' => ['get' => ['summary' => 'Provider readiness (PersonAuth required)']],
                '/api.php?op=sessions/create' => ['post' => ['summary' => 'Create checkout session (HMAC merchant auth)']],
                '/api.php?op=sessions/status' => ['get' => ['summary' => 'Fetch checkout session status (HMAC merchant auth)']],
                '/api.php?op=checkout/start' => ['post' => ['summary' => 'Start selected payment method (PersonAuth + CSRF)']],
                '/api.php?op=checkout/sandbox-complete' => ['post' => ['summary' => 'Complete sandbox test payment (PersonAuth + CSRF)']],
                '/api.php?op=webhook/stripe' => ['post' => ['summary' => 'Stripe signed webhook']],
                '/api.php?op=webhook/przelewy24' => ['post' => ['summary' => 'Przelewy24 SHA-384 webhook']],
            ],
        ]);
    }

    if ($op === 'auth/login' && $method === 'GET') {
        $sid = trim((string)($_GET['session'] ?? ''));
        PayAuth::beginLogin($cfg, $sid);
    }

    if ($op === 'auth/logout' && $method === 'POST') {
        PayAuth::requireCsrf();
        PayAuth::logout();
        $sendJson(200, ['ok' => true]);
    }

    if ($op === 'session' && $method === 'GET') {
        $actor = PayAuth::actor($cfg);
        $sendJson(200, [
            'ok' => true,
            'authenticated' => $actor !== null,
            'email' => $actor['email'] ?? null,
            'csrf' => PayAuth::csrfToken(),
        ]);
    }

    if ($op === 'sessions/create') {
        if ($method !== 'POST') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda POST.']);
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, 131072);
        $merchant = PayCrypto::verifyMerchantRequest($cfg, $raw);
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        $body['merchant_id'] = (string)$merchant['id'];
        $store = new PayStore((string)$cfg['db_path']);
        $session = $store->createSession($body, $merchant, !empty($cfg['allow_loopback_urls']));
        $base = rtrim((string)$cfg['base_url'], '/');
        $sendJson(200, [
            'ok' => true,
            'checkout_url' => $base . '/?session=' . rawurlencode((string)$session['id']),
            'session' => PayCrypto::sessionPublicView($session),
        ]);
    }

    if ($op === 'sessions/status' && $method === 'GET') {
        $sid = trim((string)($_GET['id'] ?? ($_GET['session'] ?? '')));
        if ($sid === '') {
            $sendJson(400, ['ok' => false, 'error' => 'Brak parametru id.']);
        }
        $merchant = PayCrypto::verifyMerchantRequest($cfg, 'GET:' . $sid);
        $store = new PayStore((string)$cfg['db_path']);
        $session = $store->getSession($sid);
        if ($session === null || (string)$session['merchant_id'] !== (string)$merchant['id']) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono sesji płatności.']);
        }
        $sendJson(200, ['ok' => true, 'session' => PayCrypto::sessionPublicView($session)]);
    }

    if ($op === 'webhook/stripe') {
        if ($method !== 'POST') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda POST.']);
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, 262144);
        $whSecret = trim((string)($cfg['providers']['stripe']['webhook_secret'] ?? ''));
        $sigHeader = trim((string)($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''));
        $event = PayCrypto::verifyStripeSignature($raw, $sigHeader, $whSecret);
        $type = (string)($event['type'] ?? '');
        $store = new PayStore((string)$cfg['db_path']);
        if (in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            $obj = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
            $sid = (string)($obj['client_reference_id'] ?? ($obj['metadata']['oqlos_pay_session'] ?? ''));
            if ($sid === '' && !empty($obj['id'])) {
                $found = $store->findByProviderSessionId('stripe', (string)$obj['id']);
                $sid = $found ? (string)$found['id'] : '';
            }
            if ($sid === '') {
                $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono sesji dla webhooka Stripe.']);
            }
            $isLive = !empty($event['livemode']);
            $ref = (string)($obj['payment_intent'] ?? ($obj['id'] ?? 'stripe'));
            $evId = 'stripe:' . (string)($event['id'] ?? hash('sha256', $raw));
            $paid = $store->markPaid($sid, 'stripe', $isLive, $ref, $evId, $event);
            $outbox = PayCrypto::dispatchMerchantWebhook($cfg, $store, $paid, 'payment.paid');
            $sendJson(200, ['ok' => true, 'session' => PayCrypto::sessionPublicView($paid), 'outbox' => $outbox]);
        }
        $sendJson(200, ['ok' => true, 'ignored_event' => $type]);
    }

    if ($op === 'webhook/przelewy24') {
        if ($method !== 'POST') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda POST.']);
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, 131072);
        $payload = json_decode($raw, true);
        if (!is_array($payload) || !PayCrypto::verifyP24Signature($payload, $cfg)) {
            $sendJson(403, ['ok' => false, 'error' => 'Nieprawidłowy podpis Przelewy24.']);
        }
        $sid = (string)($payload['sessionId'] ?? '');
        $store = new PayStore((string)$cfg['db_path']);
        $session = $store->getSession($sid);
        if ($session === null) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono sesji dla Przelewy24.']);
        }
        $isLive = empty($cfg['providers']['przelewy24']['sandbox']);
        $ref = 'P24-' . (string)($payload['orderId'] ?? $sid);
        $evId = 'p24:' . (string)($payload['orderId'] ?? hash('sha256', $raw));
        $paid = $store->markPaid($sid, 'przelewy24', $isLive, $ref, $evId, $payload);
        $outbox = PayCrypto::dispatchMerchantWebhook($cfg, $store, $paid, 'payment.paid');
        $sendJson(200, ['ok' => true, 'session' => PayCrypto::sessionPublicView($paid), 'outbox' => $outbox]);
    }

    // Authenticated PersonAuth routes below.
    $actor = PayAuth::requireUser($cfg);
    $store = new PayStore((string)$cfg['db_path']);

    if ($op === 'providers' && $method === 'GET') {
        $sendJson(200, ['ok' => true, 'providers' => PayConfig::providerStatuses($cfg)]);
    }

    if ($op === 'my-sessions' && $method === 'GET') {
        $rows = array_map([PayCrypto::class, 'sessionPublicView'], $store->listSessionsByEmail((string)$actor['email']));
        $sendJson(200, ['ok' => true, 'items' => $rows]);
    }

    if ($op === 'checkout/start' && $method === 'POST') {
        PayAuth::requireCsrf();
        $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        $sid = trim((string)($body['session_id'] ?? ''));
        $provider = trim((string)($body['provider'] ?? ''));
        if (empty($body['consent_terms']) || empty($body['consent_digital'])) {
            $sendJson(422, ['ok' => false, 'error' => 'Wymagana akceptacja regulaminu oraz zgody na dostarczenie cyfrowe.']);
        }
        $session = $store->getSession($sid);
        if ($session === null) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono sesji płatności.']);
        }
        PayAuth::assertSessionOwner($actor, $session);
        if ((string)$session['status'] === 'paid') {
            $sendJson(200, ['ok' => true, 'session' => PayCrypto::sessionPublicView($session)]);
        }

        $consents = [
            'terms' => true,
            'digital_delivery' => true,
            'actor_email' => $actor['email'],
            'accepted_at' => gmdate('c'),
        ];

        if ($provider === 'bank_transfer') {
            $bt = PayProviders::startBankTransfer($cfg, $store, $session, $consents);
            $sendJson(200, [
                'ok' => true,
                'mode' => 'bank_transfer',
                'reference' => $bt['reference'],
                'session' => PayCrypto::sessionPublicView($bt['session']),
            ]);
        }
        if ($provider === 'stripe') {
            $res = PayProviders::startStripeCheckout($cfg, $session);
            $updated = $store->markProviderRedirect($sid, 'stripe', $res['provider_session_id'], $res['checkout_url'], $consents);
            $sendJson(200, ['ok' => true, 'checkout_url' => $res['checkout_url'], 'session' => PayCrypto::sessionPublicView($updated)]);
        }
        if ($provider === 'przelewy24') {
            $res = PayProviders::startP24Checkout($cfg, $session);
            $updated = $store->markProviderRedirect($sid, 'przelewy24', $res['provider_session_id'], $res['checkout_url'], $consents);
            $sendJson(200, ['ok' => true, 'checkout_url' => $res['checkout_url'], 'session' => PayCrypto::sessionPublicView($updated)]);
        }
        if ($provider === 'payu') {
            PayProviders::startPayuCheckout($cfg);
        }
        if ($provider === 'tpay') {
            PayProviders::startTpayCheckout($cfg);
        }
        $sendJson(422, ['ok' => false, 'error' => 'Nieznana metoda płatności.']);
    }

    if ($op === 'checkout/sandbox-complete' && $method === 'POST') {
        PayAuth::requireCsrf();
        $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        $sid = trim((string)($body['session_id'] ?? ''));
        if (empty($body['consent_terms']) || empty($body['consent_digital'])) {
            $sendJson(422, ['ok' => false, 'error' => 'Wymagana akceptacja regulaminu oraz zgody cyfrowej.']);
        }
        $session = $store->getSession($sid);
        if ($session === null) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono sesji płatności.']);
        }
        PayAuth::assertSessionOwner($actor, $session);
        $consents = [
            'terms' => true,
            'digital_delivery' => true,
            'actor_email' => $actor['email'],
            'accepted_at' => gmdate('c'),
        ];
        $paid = PayProviders::completeSandbox($cfg, $store, $session, $consents);
        $outbox = PayCrypto::dispatchMerchantWebhook($cfg, $store, $paid, 'payment.paid');
        $sendJson(200, [
            'ok' => true,
            'session' => PayCrypto::sessionPublicView($paid),
            'outbox' => $outbox,
        ]);
    }

    $sendJson(404, ['ok' => false, 'error' => 'Nieznana operacja API.']);
} catch (\Throwable $e) {
    $code = $e->getCode();
    $status = (is_int($code) && $code >= 400 && $code < 600) ? $code : 500;
    $sendJson($status, ['ok' => false, 'error' => $e->getMessage()]);
}
