<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Pay;

use RuntimeException;

/**
 * Mandatory PersonAuth OIDC + PKCE S256 login gate and session ownership guard for pay.oqlos.com.
 */
final class PayAuth
{
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('oqlos_pay_sid');
        session_set_cookie_params([
            'lifetime' => 3600,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        if (empty($_SESSION['pay_csrf']) || !is_string($_SESSION['pay_csrf'])) {
            $_SESSION['pay_csrf'] = bin2hex(random_bytes(24));
        }
    }

    public static function csrfToken(): string
    {
        self::startSession();
        return (string)$_SESSION['pay_csrf'];
    }

    public static function actor(array $cfg): ?array
    {
        if (PHP_SAPI === 'cli-server' && !empty($cfg['allow_loopback_urls'])) {
            $testEmail = getenv('OQLOS_PAY_TEST_ACTOR_EMAIL');
            if (is_string($testEmail) && filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
                self::startSession();
                return [
                    'sub' => 'pa_test_' . substr(hash('sha256', strtolower(trim($testEmail))), 0, 16),
                    'email' => strtolower(trim($testEmail)),
                    'exp' => time() + 3600,
                ];
            }
        }
        self::startSession();
        $user = $_SESSION['pay_user'] ?? null;
        if (!is_array($user) || empty($user['sub']) || empty($user['email']) || ((int)($user['exp'] ?? 0)) < time()) {
            unset($_SESSION['pay_user']);
            return null;
        }
        return $user;
    }

    public static function requireUser(array $cfg): array
    {
        $actor = self::actor($cfg);
        if ($actor === null) {
            throw new RuntimeException('Portal płatności wymaga zalogowania przez PersonAuth.', 401);
        }
        return $actor;
    }

    public static function assertSessionOwner(array $actor, array $session): void
    {
        $actorEmail = strtolower(trim((string)($actor['email'] ?? '')));
        $buyerEmail = strtolower(trim((string)($session['buyer_email'] ?? '')));
        if ($actorEmail === '' || $buyerEmail === '' || !hash_equals($buyerEmail, $actorEmail)) {
            throw new RuntimeException('Brak dostępu: sesja płatności należy do innego zalogowanego konta.', 403);
        }
    }

    public static function requireCsrf(): void
    {
        self::startSession();
        if (($_SERVER['HTTP_X_OQLOS_PAY'] ?? '') !== '1') {
            throw new RuntimeException('Brak wymaganego nagłówka X-Oqlos-Pay: 1.', 403);
        }
        $sent = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
        $expected = (string)($_SESSION['pay_csrf'] ?? '');
        if ($sent === '' || $expected === '' || !hash_equals($expected, $sent)) {
            throw new RuntimeException('Nieprawidłowy token CSRF.', 403);
        }
    }

    private static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function fetchJson(string $url, string $issuer, ?array $form = null, ?string $bearer = null): array
    {
        if (!str_starts_with($url, $issuer . '/') || !extension_loaded('curl')) {
            throw new RuntimeException('Błąd konfiguracji klienta PersonAuth.', 503);
        }
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Nie można zainicjalizować cURL.', 503);
        }
        $headers = ['Accept: application/json'];
        if ($bearer !== null) {
            $headers[] = 'Authorization: Bearer ' . $bearer;
        }
        curl_setopt_array($ch, [
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($form !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($body) || !in_array($code, [200, 204], true)) {
            throw new RuntimeException('Dostawca PersonAuth zwrócił błąd HTTP ' . $code . '.', 502);
        }
        if ($url === $issuer . '/oauth/revoke') {
            return [];
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Nieprawidłowy JSON z PersonAuth.', 502);
        }
        return $decoded;
    }

    public static function beginLogin(array $cfg, string $returnSession = ''): never
    {
        self::startSession();
        $pa = $cfg['personauth'] ?? [];
        $issuer = rtrim((string)($pa['issuer'] ?? 'https://personauth.com'), '/');
        $clientId = (string)($pa['client_id'] ?? 'pay-oqlos-com');
        $redirectUri = (string)($pa['redirect_uri'] ?? 'https://pay.oqlos.com/auth-callback.php');
        $meta = self::fetchJson($issuer . '/.well-known/openid-configuration', $issuer);
        if (($meta['issuer'] ?? '') !== $issuer) {
            throw new RuntimeException('Niezgodny issuer PersonAuth.', 502);
        }
        $state = self::b64url(random_bytes(32));
        $verifier = self::b64url(random_bytes(48));
        $cleanSession = preg_match('/^pay_[a-f0-9]{20,40}$/', $returnSession) === 1 ? $returnSession : '';
        $_SESSION['oauth_flow'] = [
            'state' => $state,
            'verifier' => $verifier,
            'session' => $cleanSession,
            'exp' => time() + 300,
        ];
        $authUrl = $issuer . '/oauth/authorize?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email',
            'state' => $state,
            'code_challenge' => self::b64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ]);
        header('Cache-Control: no-store');
        header('Location: ' . $authUrl, true, 302);
        exit;
    }

    public static function handleCallback(array $cfg, array $query): string
    {
        self::startSession();
        $pa = $cfg['personauth'] ?? [];
        $issuer = rtrim((string)($pa['issuer'] ?? 'https://personauth.com'), '/');
        $clientId = (string)($pa['client_id'] ?? 'pay-oqlos-com');
        $redirectUri = (string)($pa['redirect_uri'] ?? 'https://pay.oqlos.com/auth-callback.php');
        $flow = $_SESSION['oauth_flow'] ?? null;
        unset($_SESSION['oauth_flow']);
        if (!is_array($flow) || ((int)($flow['exp'] ?? 0)) < time()) {
            throw new RuntimeException('Sesja logowania wygasła. Spróbuj ponownie.', 403);
        }
        $state = (string)($query['state'] ?? '');
        if ($state === '' || !hash_equals((string)$flow['state'], $state)) {
            throw new RuntimeException('Nieprawidłowy parametr state.', 403);
        }
        if (!empty($query['error'])) {
            throw new RuntimeException('Logowanie przerwane: ' . (string)$query['error'], 403);
        }
        $code = (string)($query['code'] ?? '');
        $iss = (string)($query['iss'] ?? $issuer);
        if ($code === '' || strlen($code) > 2048 || $iss !== $issuer) {
            throw new RuntimeException('Nieprawidłowy kod autoryzacji.', 403);
        }

        $tokenResp = self::fetchJson($issuer . '/oauth/token', $issuer, [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => (string)$flow['verifier'],
        ]);
        $accessToken = (string)($tokenResp['access_token'] ?? '');
        if ($accessToken === '') {
            throw new RuntimeException('Brak tokenu dostępu z PersonAuth.', 502);
        }
        try {
            $info = self::fetchJson($issuer . '/oauth/userinfo', $issuer, null, $accessToken);
            $email = strtolower(trim((string)($info['email'] ?? '')));
            if (($info['iss'] ?? '') !== $issuer
                || ($info['client_id'] ?? '') !== $clientId
                || ($info['email_verified'] ?? false) !== true
                || $email === ''
                || empty($info['sub'])) {
                throw new RuntimeException('Konto PersonAuth nie ma zweryfikowanego adresu e-mail.', 403);
            }
            session_regenerate_id(true);
            $_SESSION['pay_user'] = [
                'sub' => (string)$info['sub'],
                'email' => $email,
                'exp' => time() + 3600,
            ];
            $_SESSION['pay_csrf'] = bin2hex(random_bytes(24));
        } finally {
            try {
                self::fetchJson($issuer . '/oauth/revoke', $issuer, ['client_id' => $clientId, 'token' => $accessToken]);
            } catch (\Throwable) {
            }
        }
        return (string)($flow['session'] ?? '');
    }

    public static function logout(): void
    {
        self::startSession();
        unset($_SESSION['pay_user'], $_SESSION['oauth_flow']);
        $_SESSION['pay_csrf'] = bin2hex(random_bytes(24));
    }
}
