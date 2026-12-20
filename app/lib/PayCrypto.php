<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Pay;

use RuntimeException;

/**
 * Cryptographic helpers for merchant HMAC signatures, PSP webhook verification, and outbox delivery.
 */
final class PayCrypto
{
    public static function signMerchantPayload(string $timestamp, string $rawBody, string $secret): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    }

    public static function verifyMerchantRequest(array $cfg, string $rawBody): array
    {
        $merchantId = trim((string)($_SERVER['HTTP_X_MERCHANT_ID'] ?? ($_SERVER['HTTP_X_OQLOS_PAY_MERCHANT'] ?? '')));
        $ts = trim((string)($_SERVER['HTTP_X_PAY_TIMESTAMP'] ?? ($_SERVER['HTTP_X_OQLOS_PAY_TIMESTAMP'] ?? '')));
        $sig = strtolower(trim((string)($_SERVER['HTTP_X_PAY_SIGNATURE'] ?? ($_SERVER['HTTP_X_OQLOS_PAY_SIGNATURE'] ?? ''))));

        if ($merchantId === '' || $ts === '' || $sig === '' || !ctype_digit($ts)) {
            throw new RuntimeException('Brak wymaganych nagłówków HMAC merchanta.', 401);
        }
        $merchant = $cfg['merchants'][$merchantId] ?? null;
        if (!is_array($merchant) || trim((string)($merchant['secret'] ?? '')) === '') {
            throw new RuntimeException('Nieznany lub nieskonfigurowany merchant.', 403);
        }
        if (abs(time() - (int)$ts) > 300) {
            throw new RuntimeException('Wygasły znacznik czasu żądania HMAC.', 401);
        }
        $expected = self::signMerchantPayload($ts, $rawBody, (string)$merchant['secret']);
        if (!hash_equals($expected, $sig)) {
            throw new RuntimeException('Nieprawidłowy podpis HMAC żądania.', 403);
        }
        $merchant['id'] = $merchantId;
        return $merchant;
    }

    public static function verifyStripeSignature(string $rawBody, string $sigHeader, string $webhookSecret): array
    {
        if ($webhookSecret === '' || $sigHeader === '') {
            throw new RuntimeException('Brak sekretu lub nagłówka Stripe-Signature.', 401);
        }
        $t = '';
        $v1s = [];
        foreach (explode(',', $sigHeader) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) === 2) {
                if ($kv[0] === 't') {
                    $t = $kv[1];
                } elseif ($kv[0] === 'v1') {
                    $v1s[] = strtolower($kv[1]);
                }
            }
        }
        if ($t === '' || !ctype_digit($t) || abs(time() - (int)$t) > 300 || $v1s === []) {
            throw new RuntimeException('Nieprawidłowy znacznik czasu lub podpis Stripe.', 403);
        }
        $expected = hash_hmac('sha256', $t . '.' . $rawBody, $webhookSecret);
        $valid = false;
        foreach ($v1s as $cand) {
            if (hash_equals($expected, $cand)) {
                $valid = true;
                break;
            }
        }
        if (!$valid) {
            throw new RuntimeException('Błędny podpis HMAC Stripe webhooka.', 403);
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            throw new RuntimeException('Nieprawidłowy JSON Stripe webhooka.', 400);
        }
        return $event;
    }

    public static function verifyP24Signature(array $payload, array $cfg): bool
    {
        $p24 = $cfg['providers']['przelewy24'] ?? [];
        $crc = (string)($p24['crc'] ?? '');
        $merchantId = (int)($p24['merchant_id'] ?? 0);
        $posId = (int)($p24['pos_id'] ?? 0);
        if ($crc === '' || $merchantId <= 0 || $posId <= 0) {
            return false;
        }
        $signData = [
            'merchantId' => $merchantId,
            'posId' => $posId,
            'sessionId' => (string)($payload['sessionId'] ?? ''),
            'amount' => (int)($payload['amount'] ?? 0),
            'originAmount' => (int)($payload['originAmount'] ?? ($payload['amount'] ?? 0)),
            'currency' => (string)($payload['currency'] ?? 'PLN'),
            'orderId' => (int)($payload['orderId'] ?? 0),
            'methodId' => (int)($payload['methodId'] ?? 0),
            'statement' => (string)($payload['statement'] ?? ''),
            'crc' => $crc,
        ];
        $expected = hash('sha384', (string)json_encode($signData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $got = strtolower(trim((string)($payload['sign'] ?? '')));
        return $got !== '' && hash_equals($expected, $got);
    }

    public static function verifyPayuSignature(string $rawBody, string $header, string $secondKey): bool
    {
        if ($secondKey === '' || $header === '') {
            return false;
        }
        $sig = '';
        foreach (explode(';', $header) as $kv) {
            $pair = explode('=', trim($kv), 2);
            if (count($pair) === 2 && $pair[0] === 'signature') {
                $sig = strtolower($pair[1]);
            }
        }
        if ($sig === '') {
            return false;
        }
        return hash_equals(hash('md5', $rawBody . $secondKey), $sig);
    }

    public static function sessionPublicView(array $session): array
    {
        return [
            'id' => $session['id'],
            'merchant_id' => $session['merchant_id'],
            'external_order_id' => $session['external_order_id'],
            'plan_id' => $session['plan_id'],
            'plan_name' => $session['plan_name'],
            'tenant_slug' => $session['tenant_slug'],
            'currency' => $session['currency'],
            'amount_minor' => (int)$session['amount_minor'],
            'vat_minor' => (int)$session['vat_minor'],
            'gross_minor' => (int)$session['gross_minor'],
            'buyer_email' => $session['buyer_email'],
            'buyer_name' => $session['buyer_name'],
            'buyer_nip' => $session['buyer_nip'],
            'buyer_country' => $session['buyer_country'],
            'status' => $session['status'],
            'provider' => $session['provider'],
            'is_live' => ((int)$session['is_live']) === 1,
            'payment_reference' => $session['payment_reference'],
            'receipt_sha256' => $session['receipt_sha256'],
            'return_url' => $session['return_url'],
            'cancel_url' => $session['cancel_url'],
            'mode' => $session['mode'] ?? 'payment',
            'billing_interval' => $session['billing_interval'] ?? 'one_time',
            'paid_at' => $session['paid_at'],
            'created_at' => $session['created_at'],
            'updated_at' => $session['updated_at'],
        ];
    }

    public static function dispatchMerchantWebhook(array $cfg, PayStore $store, array $session, string $eventType = 'payment.paid'): array
    {
        $merchantId = (string)$session['merchant_id'];
        $merchant = $cfg['merchants'][$merchantId] ?? [];
        $secret = (string)($merchant['secret'] ?? '');
        $url = (string)($session['webhook_url'] ?: ($merchant['webhook_url'] ?? ''));
        if ($secret === '' || $url === '') {
            return ['delivered' => false, 'http_code' => 0, 'error' => 'Merchant secret/webhook_url missing'];
        }
        $payload = json_encode([
            'schema' => 'oqlos.pay.webhook/v1',
            'event' => $eventType,
            'session' => self::sessionPublicView($session),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($payload)) {
            return ['delivered' => false, 'http_code' => 0, 'error' => 'JSON encode failure'];
        }
        $ts = (string)time();
        $sig = self::signMerchantPayload($ts, $payload, $secret);
        $allowLoopback = !empty($cfg['allow_loopback_urls']);
        $parts = parse_url($url);
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if (!extension_loaded('curl')) {
            $store->recordOutbox((string)$session['id'], $url, $eventType, $payload, $sig, 0, false, 'cURL extension missing');
            return ['delivered' => false, 'http_code' => 0, 'error' => 'cURL missing'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['delivered' => false, 'http_code' => 0, 'error' => 'curl_init failed'];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS => ($isLoopback && $allowLoopback) ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => ($isLoopback && $allowLoopback) ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !($isLoopback && $allowLoopback),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=utf-8',
                'X-Oqlos-Pay-Event: ' . $eventType,
                'X-Oqlos-Pay-Timestamp: ' . $ts,
                'X-Oqlos-Pay-Signature: ' . $sig,
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $resp === false ? curl_error($ch) : '';
        curl_close($ch);
        $ok = ($code >= 200 && $code < 300);
        $store->recordOutbox((string)$session['id'], $url, $eventType, $payload, $sig, $code, $ok, $err);
        return ['delivered' => $ok, 'http_code' => $code, 'error' => $err];
    }
}
