<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Pay;

use PDO;
use RuntimeException;

/**
 * SQLite WAL persistence for OqlOS Pay checkout sessions, payment events, and outbox deliveries.
 */
final class PayStore
{
    private PDO $pdo;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new RuntimeException('Nie można utworzyć katalogu bazy płatności.', 500);
            }
        }
        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL;');
        $this->pdo->exec('PRAGMA synchronous = NORMAL;');
        $this->pdo->exec('PRAGMA foreign_keys = ON;');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS checkout_sessions (
    id TEXT PRIMARY KEY,
    merchant_id TEXT NOT NULL,
    external_order_id TEXT NOT NULL,
    plan_id TEXT NOT NULL,
    plan_name TEXT NOT NULL,
    tenant_slug TEXT NOT NULL DEFAULT '',
    currency TEXT NOT NULL,
    amount_minor INTEGER NOT NULL,
    vat_minor INTEGER NOT NULL,
    gross_minor INTEGER NOT NULL,
    buyer_email TEXT NOT NULL,
    buyer_name TEXT NOT NULL,
    buyer_nip TEXT NOT NULL DEFAULT '',
    buyer_address TEXT NOT NULL DEFAULT '',
    buyer_country TEXT NOT NULL DEFAULT 'PL',
    status TEXT NOT NULL DEFAULT 'open',
    provider TEXT NOT NULL DEFAULT '',
    is_live INTEGER NOT NULL DEFAULT 0,
    provider_session_id TEXT NOT NULL DEFAULT '',
    provider_checkout_url TEXT NOT NULL DEFAULT '',
    payment_reference TEXT NOT NULL DEFAULT '',
    receipt_sha256 TEXT NOT NULL DEFAULT '',
    return_url TEXT NOT NULL,
    cancel_url TEXT NOT NULL,
    webhook_url TEXT NOT NULL,
    mode TEXT NOT NULL DEFAULT 'payment',
    billing_interval TEXT NOT NULL DEFAULT 'one_time',
    geo_route_json TEXT NOT NULL DEFAULT '{}',
    consents_json TEXT NOT NULL DEFAULT '{}',
    expires_at INTEGER NOT NULL,
    paid_at TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE(merchant_id, external_order_id)
);

CREATE TABLE IF NOT EXISTS payment_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_key TEXT NOT NULL UNIQUE,
    session_id TEXT NOT NULL,
    provider TEXT NOT NULL,
    event_type TEXT NOT NULL,
    payload_json TEXT NOT NULL,
    signature_valid INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    FOREIGN KEY(session_id) REFERENCES checkout_sessions(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS outbox_deliveries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id TEXT NOT NULL,
    target_url TEXT NOT NULL,
    event_type TEXT NOT NULL,
    payload_json TEXT NOT NULL,
    signature TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    last_http_code INTEGER NOT NULL DEFAULT 0,
    delivered_at TEXT NOT NULL DEFAULT '',
    last_error TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    FOREIGN KEY(session_id) REFERENCES checkout_sessions(id) ON DELETE CASCADE
);
SQL);
    }

    public static function validateUrlHost(string $url, array $allowedHosts, bool $allowLoopback): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower((string)$parts['scheme']);
        $host = strtolower((string)$parts['host']);
        $isLoopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if ($isLoopback && $allowLoopback && in_array($scheme, ['http', 'https'], true)) {
            return true;
        }
        if ($scheme !== 'https') {
            return false;
        }
        return in_array($host, array_map('strtolower', $allowedHosts), true);
    }

    public function createSession(array $input, array $merchant, bool $allowLoopback): array
    {
        $merchantId = trim((string)($input['merchant_id'] ?? ''));
        $extOrderId = trim((string)($input['external_order_id'] ?? ''));
        $planId = trim((string)($input['plan_id'] ?? ''));
        $planName = trim((string)($input['plan_name'] ?? ''));
        $currency = strtoupper(trim((string)($input['currency'] ?? 'PLN')));
        $amountMinor = (int)($input['amount_minor'] ?? -1);
        $vatMinor = (int)($input['vat_minor'] ?? -1);
        $grossMinor = (int)($input['gross_minor'] ?? -1);
        $buyerEmail = strtolower(trim((string)($input['buyer_email'] ?? '')));
        $buyerName = trim((string)($input['buyer_name'] ?? ''));
        $buyerNip = trim((string)($input['buyer_nip'] ?? ''));
        $buyerAddress = trim((string)($input['buyer_address'] ?? ''));
        $buyerCountry = strtoupper(trim((string)($input['buyer_country'] ?? 'PL')));
        $tenantSlug = trim((string)($input['tenant_slug'] ?? ''));
        $returnUrl = trim((string)($input['return_url'] ?? ''));
        $cancelUrl = trim((string)($input['cancel_url'] ?? ''));
        $webhookUrl = trim((string)($input['webhook_url'] ?? ($merchant['webhook_url'] ?? '')));

        if ($merchantId === '' || !preg_match('/^[a-z0-9._-]{2,64}$/i', $extOrderId)) {
            throw new RuntimeException('Nieprawidłowy identyfikator zamówienia.', 422);
        }
        if ($planId === '' || $planName === '' || !in_array($currency, ['PLN', 'EUR', 'USD'], true)) {
            throw new RuntimeException('Nieprawidłowy plan lub waluta.', 422);
        }
        if ($amountMinor < 0 || $vatMinor < 0 || $grossMinor <= 0 || ($amountMinor + $vatMinor) !== $grossMinor) {
            throw new RuntimeException('Niespójne kwoty zamówienia (netto + VAT != brutto).', 422);
        }
        if (!filter_var($buyerEmail, FILTER_VALIDATE_EMAIL) || $buyerName === '') {
            throw new RuntimeException('Wymagane poprawne dane nabywcy i adres e-mail.', 422);
        }
        $allowedHosts = (array)($merchant['allowed_return_hosts'] ?? []);
        if (!self::validateUrlHost($returnUrl, $allowedHosts, $allowLoopback)
            || !self::validateUrlHost($cancelUrl, $allowedHosts, $allowLoopback)
            || !self::validateUrlHost($webhookUrl, $allowedHosts, $allowLoopback)) {
            throw new RuntimeException('Niedozwolony host return_url / cancel_url / webhook_url.', 422);
        }

        $existing = $this->findByExternalOrder($merchantId, $extOrderId);
        if ($existing !== null) {
            if ((int)$existing['gross_minor'] !== $grossMinor || (string)$existing['currency'] !== $currency) {
                throw new RuntimeException('Istniejąca sesja płatności ma inną kwotę lub walutę.', 409);
            }
            return $existing;
        }

        $id = 'pay_' . bin2hex(random_bytes(14));
        $now = gmdate('c');
        $expiresAt = time() + 3600;
        $rawMode = (string)($input['mode'] ?? 'payment');
        $mode = in_array($rawMode, ['payment', 'subscription'], true) ? $rawMode : 'payment';
        $rawInterval = (string)($input['billing_interval'] ?? ($mode === 'subscription' ? 'month' : 'one_time'));
        $interval = in_array($rawInterval, ['one_time', 'month', 'year'], true)
            ? $rawInterval
            : ($mode === 'subscription' ? 'month' : 'one_time');
        $geoRoute = is_array($input['geo_route'] ?? null)
            ? $input['geo_route']
            : PayConfig::geoRouteFor($buyerCountry ?: 'PL', $mode, $currency, $buyerNip);
        $geoRouteJson = json_encode($geoRoute, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';

        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO checkout_sessions (
    id, merchant_id, external_order_id, plan_id, plan_name, tenant_slug,
    currency, amount_minor, vat_minor, gross_minor,
    buyer_email, buyer_name, buyer_nip, buyer_address, buyer_country,
    status, return_url, cancel_url, webhook_url, mode, billing_interval, geo_route_json, expires_at, created_at, updated_at
) VALUES (
    :id, :merchant_id, :external_order_id, :plan_id, :plan_name, :tenant_slug,
    :currency, :amount_minor, :vat_minor, :gross_minor,
    :buyer_email, :buyer_name, :buyer_nip, :buyer_address, :buyer_country,
    'open', :return_url, :cancel_url, :webhook_url, :mode, :ival, :rjson, :expires_at, :created_at, :updated_at
)
SQL);
        $stmt->execute([
            ':id' => $id,
            ':merchant_id' => $merchantId,
            ':external_order_id' => $extOrderId,
            ':plan_id' => $planId,
            ':plan_name' => $planName,
            ':tenant_slug' => $tenantSlug,
            ':currency' => $currency,
            ':amount_minor' => $amountMinor,
            ':vat_minor' => $vatMinor,
            ':gross_minor' => $grossMinor,
            ':buyer_email' => $buyerEmail,
            ':buyer_name' => $buyerName,
            ':buyer_nip' => $buyerNip,
            ':buyer_address' => $buyerAddress,
            ':buyer_country' => $buyerCountry,
            ':return_url' => $returnUrl,
            ':cancel_url' => $cancelUrl,
            ':webhook_url' => $webhookUrl,
            ':mode' => $mode,
            ':ival' => $interval,
            ':rjson' => $geoRouteJson,
            ':expires_at' => $expiresAt,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);

        return $this->getSession($id) ?? throw new RuntimeException('Nie udało się odczytać sesji płatności.', 500);
    }

    public function listSessionsByEmail(string $email): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM checkout_sessions WHERE lower(buyer_email) = lower(:email) ORDER BY created_at DESC LIMIT 50');
        $stmt->execute([':email' => strtolower(trim($email))]);
        return $stmt->fetchAll() ?: [];
    }

    public function findByExternalOrder(string $merchantId, string $externalOrderId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM checkout_sessions WHERE merchant_id = :m AND external_order_id = :o LIMIT 1');
        $stmt->execute([':m' => $merchantId, ':o' => $externalOrderId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function getSession(string $id): ?array
    {
        if (!preg_match('/^pay_[a-f0-9]{20,40}$/', $id)) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM checkout_sessions WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function findByProviderSessionId(string $provider, string $providerSessionId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM checkout_sessions WHERE provider = :p AND provider_session_id = :ps LIMIT 1');
        $stmt->execute([':p' => $provider, ':ps' => $providerSessionId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function markAwaitingTransfer(string $sessionId, string $reference, array $consents): array
    {
        $now = gmdate('c');
        $consentsJson = json_encode($consents, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $stmt = $this->pdo->prepare(<<<SQL
UPDATE checkout_sessions
SET status = 'awaiting_transfer',
    provider = 'bank_transfer',
    is_live = 0,
    payment_reference = :ref,
    consents_json = :consents,
    updated_at = :now
WHERE id = :id AND status IN ('open', 'pending_psp', 'awaiting_transfer')
SQL);
        $stmt->execute([
            ':ref' => $reference,
            ':consents' => $consentsJson,
            ':now' => $now,
            ':id' => $sessionId,
        ]);
        return $this->getSession($sessionId) ?? throw new RuntimeException('Sesja nie istnieje.', 404);
    }

    public function markProviderRedirect(string $sessionId, string $provider, string $providerSessionId, string $checkoutUrl, array $consents): array
    {
        $now = gmdate('c');
        $consentsJson = json_encode($consents, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $stmt = $this->pdo->prepare(<<<SQL
UPDATE checkout_sessions
SET status = 'pending_psp',
    provider = :provider,
    provider_session_id = :psid,
    provider_checkout_url = :curl,
    consents_json = :consents,
    updated_at = :now
WHERE id = :id AND status IN ('open', 'pending_psp')
SQL);
        $stmt->execute([
            ':provider' => $provider,
            ':psid' => $providerSessionId,
            ':curl' => $checkoutUrl,
            ':consents' => $consentsJson,
            ':now' => $now,
            ':id' => $sessionId,
        ]);
        return $this->getSession($sessionId) ?? throw new RuntimeException('Sesja nie istnieje.', 404);
    }

    public function markPaid(
        string $sessionId,
        string $provider,
        bool $isLive,
        string $paymentReference,
        string $eventKey,
        array $eventPayload,
        array $consents = []
    ): array {
        $this->pdo->beginTransaction();
        try {
            $session = $this->getSession($sessionId);
            if ($session === null) {
                throw new RuntimeException('Nie znaleziono sesji płatności.', 404);
            }
            $dup = $this->pdo->prepare('SELECT id FROM payment_events WHERE event_key = :k LIMIT 1');
            $dup->execute([':k' => $eventKey]);
            if ($dup->fetch() !== false && (string)$session['status'] === 'paid') {
                $this->pdo->commit();
                return $session;
            }
            if ((string)$session['status'] === 'paid' && (string)$session['payment_reference'] === $paymentReference) {
                $this->pdo->commit();
                return $session;
            }

            $now = gmdate('c');
            $receiptMaterial = [
                'session_id' => $session['id'],
                'merchant_id' => $session['merchant_id'],
                'external_order_id' => $session['external_order_id'],
                'currency' => $session['currency'],
                'gross_minor' => (int)$session['gross_minor'],
                'provider' => $provider,
                'is_live' => $isLive ? 1 : 0,
                'payment_reference' => $paymentReference,
                'paid_at' => $now,
            ];
            $receiptSha = hash('sha256', (string)json_encode($receiptMaterial, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $consentsJson = $consents !== []
                ? (json_encode($consents, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}')
                : (string)$session['consents_json'];

            $up = $this->pdo->prepare(<<<SQL
UPDATE checkout_sessions
SET status = 'paid',
    provider = :provider,
    is_live = :is_live,
    payment_reference = :ref,
    receipt_sha256 = :sha,
    consents_json = :consents,
    paid_at = :paid_at,
    updated_at = :now
WHERE id = :id AND status IN ('open', 'pending_psp', 'awaiting_transfer')
SQL);
            $up->execute([
                ':provider' => $provider,
                ':is_live' => $isLive ? 1 : 0,
                ':ref' => $paymentReference,
                ':sha' => $receiptSha,
                ':consents' => $consentsJson,
                ':paid_at' => $now,
                ':now' => $now,
                ':id' => $sessionId,
            ]);

            $ev = $this->pdo->prepare(<<<SQL
INSERT OR IGNORE INTO payment_events (event_key, session_id, provider, event_type, payload_json, signature_valid, created_at)
VALUES (:k, :sid, :p, 'payment.paid', :payload, 1, :now)
SQL);
            $ev->execute([
                ':k' => $eventKey,
                ':sid' => $sessionId,
                ':p' => $provider,
                ':payload' => json_encode($eventPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
                ':now' => $now,
            ]);

            $this->pdo->commit();
            return $this->getSession($sessionId) ?? throw new RuntimeException('Błąd zapisu płatności.', 500);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function recordOutbox(
        string $sessionId,
        string $targetUrl,
        string $eventType,
        string $payloadJson,
        string $signature,
        int $httpCode,
        bool $delivered,
        string $error = ''
    ): void {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO outbox_deliveries (
    session_id, target_url, event_type, payload_json, signature, attempts, last_http_code, delivered_at, last_error, created_at
) VALUES (
    :sid, :url, :ev, :payload, :sig, 1, :code, :deliv, :err, :now
)
SQL);
        $stmt->execute([
            ':sid' => $sessionId,
            ':url' => $targetUrl,
            ':ev' => $eventType,
            ':payload' => $payloadJson,
            ':sig' => $signature,
            ':code' => $httpCode,
            ':deliv' => $delivered ? $now : '',
            ':err' => $error,
            ':now' => $now,
        ]);
    }
}
