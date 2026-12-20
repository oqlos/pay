<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Pay;

use RuntimeException;

/**
 * Fail-closed payment provider adapters and explicit B2B bank transfer / sandbox handlers.
 */
final class PayProviders
{
    public static function appendReturnParams(string $url, array $params): string
    {
        $sep = str_contains($url, '?') ? '&' : '?';
        return $url . $sep . http_build_query($params);
    }

    private static function curlPost(string $url, string $body, array $headers, ?string $basicAuth = null): array
    {
        if (!extension_loaded('curl')) {
            throw new RuntimeException('Brak rozszerzenia cURL w PHP.', 500);
        }
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Nie można zainicjalizować żądania PSP.', 500);
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($basicAuth !== null) {
            curl_setopt($ch, CURLOPT_USERPWD, $basicAuth);
        }
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $resp === false ? curl_error($ch) : '';
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($resp) ? $resp : '', 'error' => $err];
    }

    public static function startStripeCheckout(array $cfg, array $session): array
    {
        $sk = trim((string)($cfg['providers']['stripe']['secret_key'] ?? ''));
        $pk = trim((string)($cfg['providers']['stripe']['publishable_key'] ?? ''));
        if ($sk === '' || $pk === '') {
            throw new RuntimeException('Bramka Stripe nie jest jeszcze skonfigurowana (brak kluczy w pay.config.php).', 503);
        }
        $base = rtrim((string)$cfg['base_url'], '/');
        $successUrl = self::appendReturnParams((string)$session['return_url'], ['session' => $session['id'], 'state' => 'returned']);
        $cancelUrl = self::appendReturnParams((string)$session['cancel_url'], ['session' => $session['id'], 'state' => 'cancelled']);
        $fields = [
            'mode' => 'payment',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'client_reference_id' => (string)$session['id'],
            'customer_email' => (string)$session['buyer_email'],
            'metadata[oqlos_pay_session]' => (string)$session['id'],
            'metadata[external_order_id]' => (string)$session['external_order_id'],
            'line_items[0][quantity]' => 1,
            'line_items[0][price_data][currency]' => strtolower((string)$session['currency']),
            'line_items[0][price_data][unit_amount]' => (int)$session['gross_minor'],
            'line_items[0][price_data][product_data][name]' => (string)$session['plan_name'],
        ];
        if (!str_starts_with($base, 'https://pay.oqlos.com')) {
            throw new RuntimeException('Stripe Live wymaga bazowego adresu HTTPS pay.oqlos.com.', 503);
        }
        $res = self::curlPost(
            'https://api.stripe.com/v1/checkout/sessions',
            http_build_query($fields),
            ['Content-Type: application/x-www-form-urlencoded'],
            $sk . ':'
        );
        $decoded = json_decode($res['body'], true);
        if ($res['code'] < 200 || $res['code'] >= 300 || !is_array($decoded) || empty($decoded['url']) || empty($decoded['id'])) {
            $errMsg = is_array($decoded['error'] ?? null) ? (string)($decoded['error']['message'] ?? '') : $res['error'];
            throw new RuntimeException('Stripe Checkout odrzucił żądanie: ' . ($errMsg ?: 'HTTP ' . $res['code']), 502);
        }
        return [
            'provider' => 'stripe',
            'provider_session_id' => (string)$decoded['id'],
            'checkout_url' => (string)$decoded['url'],
            'is_live' => !str_starts_with($sk, 'sk_test_'),
        ];
    }

    public static function startP24Checkout(array $cfg, array $session): array
    {
        $p24 = $cfg['providers']['przelewy24'] ?? [];
        $merchantId = (int)($p24['merchant_id'] ?? 0);
        $posId = (int)($p24['pos_id'] ?? 0);
        $crc = trim((string)($p24['crc'] ?? ''));
        $apiKey = trim((string)($p24['api_key'] ?? ''));
        if ($merchantId <= 0 || $posId <= 0 || $crc === '' || $apiKey === '') {
            throw new RuntimeException('Bramka Przelewy24 (BLIK / szybki przelew) nie jest jeszcze skonfigurowana.', 503);
        }
        $sandbox = !empty($p24['sandbox']);
        $apiBase = $sandbox ? 'https://sandbox.przelewy24.pl' : 'https://secure.przelewy24.pl';
        $base = rtrim((string)$cfg['base_url'], '/');
        $signData = [
            'sessionId' => (string)$session['id'],
            'merchantId' => $merchantId,
            'amount' => (int)$session['gross_minor'],
            'currency' => (string)$session['currency'],
            'crc' => $crc,
        ];
        $sign = hash('sha384', (string)json_encode($signData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $payload = [
            'merchantId' => $merchantId,
            'posId' => $posId,
            'sessionId' => (string)$session['id'],
            'amount' => (int)$session['gross_minor'],
            'currency' => (string)$session['currency'],
            'description' => 'OqlOS ' . (string)$session['plan_name'] . ' (' . (string)$session['external_order_id'] . ')',
            'email' => (string)$session['buyer_email'],
            'client' => (string)$session['buyer_name'],
            'country' => (string)($session['buyer_country'] ?: 'PL'),
            'language' => 'pl',
            'urlReturn' => self::appendReturnParams((string)$session['return_url'], ['session' => $session['id'], 'state' => 'returned']),
            'urlStatus' => $base . '/api.php?op=webhook/przelewy24',
            'sign' => $sign,
        ];
        $res = self::curlPost(
            $apiBase . '/api/v1/transaction/register',
            (string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ['Content-Type: application/json'],
            $posId . ':' . $apiKey
        );
        $decoded = json_decode($res['body'], true);
        $token = is_array($decoded['data'] ?? null) ? (string)($decoded['data']['token'] ?? '') : '';
        if ($res['code'] < 200 || $res['code'] >= 300 || $token === '') {
            throw new RuntimeException('Przelewy24 odrzuciło rejestrację transakcji (HTTP ' . $res['code'] . ').', 502);
        }
        return [
            'provider' => 'przelewy24',
            'provider_session_id' => $token,
            'checkout_url' => $apiBase . '/trnRequest/' . rawurlencode($token),
            'is_live' => !$sandbox,
        ];
    }

    public static function startPayuCheckout(array $cfg): array
    {
        $payu = $cfg['providers']['payu'] ?? [];
        if (trim((string)($payu['pos_id'] ?? '')) === ''
            || trim((string)($payu['second_key'] ?? '')) === ''
            || trim((string)($payu['client_id'] ?? '')) === ''
            || trim((string)($payu['client_secret'] ?? '')) === '') {
            throw new RuntimeException('Bramka PayU nie jest jeszcze skonfigurowana (brak poświadczeń POS/OAuth).', 503);
        }
        throw new RuntimeException('PayU POS wymaga aktywacji adaptera produkcyjnego w pay.config.php.', 503);
    }

    public static function startTpayCheckout(array $cfg): array
    {
        $tpay = $cfg['providers']['tpay'] ?? [];
        if (trim((string)($tpay['client_id'] ?? '')) === ''
            || trim((string)($tpay['client_secret'] ?? '')) === '') {
            throw new RuntimeException('Bramka Tpay nie jest jeszcze skonfigurowana (brak client_id / client_secret).', 503);
        }
        throw new RuntimeException('Tpay OpenAPI wymaga aktywacji adaptera produkcyjnego w pay.config.php.', 503);
    }

    public static function startBankTransfer(array $cfg, PayStore $store, array $session, array $consents): array
    {
        $bt = $cfg['providers']['bank_transfer'] ?? [];
        $iban = trim((string)($bt['iban'] ?? ''));
        if (empty($bt['enabled']) && $iban === '') {
            throw new RuntimeException('Płatność przelewem B2B nie jest skonfigurowana.', 503);
        }
        $reference = 'OQL-' . strtoupper(substr((string)$session['external_order_id'], -8)) . '-' . strtoupper(substr((string)$session['id'], 4, 6));
        $updated = $store->markAwaitingTransfer((string)$session['id'], $reference, $consents);
        return [
            'mode' => 'bank_transfer',
            'reference' => $reference,
            'iban' => $iban,
            'swift' => trim((string)($bt['swift'] ?? '')),
            'recipient' => trim((string)($bt['recipient'] ?? (string)($cfg['seller']['name'] ?? 'OqlOS / Softreck'))),
            'bank_name' => trim((string)($bt['bank_name'] ?? '')),
            'session' => $updated,
        ];
    }

    public static function completeSandbox(array $cfg, PayStore $store, array $session, array $consents): array
    {
        if (empty($cfg['providers']['sandbox']['enabled'])) {
            throw new RuntimeException('Tryb testowy Sandbox jest wyłączony na produkcji.', 403);
        }
        $ref = 'SBX-' . strtoupper(bin2hex(random_bytes(5)));
        $eventKey = 'sandbox:' . $session['id'];
        return $store->markPaid(
            (string)$session['id'],
            'sandbox',
            false,
            $ref,
            $eventKey,
            ['source' => 'sandbox_explicit_confirm', 'ref' => $ref],
            $consents
        );
    }
}
