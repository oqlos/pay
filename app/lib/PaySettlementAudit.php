<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Pay;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Pure sandbox marketplace settlement audit and fee/refund qualification helper.
 *
 * Performs zero network calls, zero live charges, and claims zero custody of
 * third-party funds. Emits advisory-only deterministic receipts bound to a
 * specific contract digest and validity window.
 */
final class PaySettlementAudit
{
    public const SCHEMA_V1 = 'oqlos.pay/marketplace-settlement-audit/v1';
    public const REFUND_SCHEMA_V1 = 'oqlos.pay/marketplace-refund-model/v1';

    private const ALLOWED_CURRENCIES = ['PLN', 'EUR', 'USD'];
    private const ALLOWED_REFUND_RULES = ['psp_fee_non_refundable', 'pro_rata_full'];

    /**
     * Validate and build a deterministic non-authoritative sandbox split quote.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function buildSandboxQuote(array $input): array
    {
        if (($input['sandbox_only'] ?? null) !== true) {
            throw new InvalidArgumentException('LIVE_FUNDS_FORBIDDEN: sandbox_only must be strictly true.');
        }
        if (($input['custody_claimed'] ?? null) !== false) {
            throw new InvalidArgumentException('CUSTODY_FORBIDDEN: custody_claimed must be strictly false.');
        }
        if (($input['customer_acceptance_explicit'] ?? null) !== true) {
            throw new InvalidArgumentException('EXPLICIT_ACCEPTANCE_REQUIRED: customer acceptance must be explicit.');
        }
        if (($input['marketing_consent_separate'] ?? null) !== true) {
            throw new InvalidArgumentException('MARKETING_CONSENT_COUPLED: marketing consent must remain separate.');
        }

        $contractRef = self::requireNonEmptyString($input['contract_ref'] ?? null, 'INVALID_CONTRACT_REF');
        $offerRef = self::requireNonEmptyString($input['offer_ref'] ?? null, 'INVALID_OFFER_REF');
        $revision = $input['contract_revision'] ?? null;
        if (!is_int($revision) || $revision < 1) {
            throw new InvalidArgumentException('INVALID_CONTRACT_REVISION: contract_revision must be int >= 1.');
        }
        $contractSha = $input['contract_sha256'] ?? null;
        if (!is_string($contractSha) || preg_match('/^[0-9a-f]{64}$/', $contractSha) !== 1) {
            throw new InvalidArgumentException('INVALID_CONTRACT_DIGEST: contract_sha256 must be 64 lowercase hex.');
        }

        $effectiveFromRaw = $input['effective_from'] ?? null;
        $effectiveUntilRaw = $input['effective_until'] ?? null;
        $effectiveFrom = self::parseUtcIso($effectiveFromRaw);
        $effectiveUntil = self::parseUtcIso($effectiveUntilRaw);
        if ($effectiveFrom >= $effectiveUntil) {
            throw new InvalidArgumentException('INVALID_VALIDITY_WINDOW: effective_from must precede effective_until.');
        }

        $currency = $input['currency'] ?? null;
        if (!is_string($currency) || !in_array($currency, self::ALLOWED_CURRENCIES, true)) {
            throw new InvalidArgumentException('INVALID_CURRENCY: unsupported currency.');
        }

        $grossMinor = $input['gross_minor'] ?? null;
        $platformFeeMinor = $input['platform_fee_minor'] ?? null;
        $pspFeeMinor = $input['psp_fee_minor'] ?? null;
        if (!is_int($grossMinor) || $grossMinor <= 0) {
            throw new InvalidArgumentException('INVALID_AMOUNT: gross_minor must be int > 0.');
        }
        if (!is_int($platformFeeMinor) || $platformFeeMinor < 0) {
            throw new InvalidArgumentException('INVALID_AMOUNT: platform_fee_minor must be int >= 0.');
        }
        if (!is_int($pspFeeMinor) || $pspFeeMinor < 0) {
            throw new InvalidArgumentException('INVALID_AMOUNT: psp_fee_minor must be int >= 0.');
        }

        $rawSplits = $input['provider_splits'] ?? null;
        if (!is_array($rawSplits) || $rawSplits === []) {
            throw new InvalidArgumentException('INVALID_SPLITS: provider_splits must be a non-empty array.');
        }
        $splits = [];
        $seenProviders = [];
        $splitSum = 0;
        foreach ($rawSplits as $entry) {
            if (!is_array($entry)) {
                throw new InvalidArgumentException('INVALID_SPLITS: each split entry must be an array.');
            }
            $providerId = self::requireNonEmptyString($entry['provider_id'] ?? null, 'INVALID_SPLITS');
            $shareMinor = $entry['share_minor'] ?? null;
            if (isset($seenProviders[$providerId])) {
                throw new InvalidArgumentException('INVALID_SPLITS: duplicate provider_id.');
            }
            if (!is_int($shareMinor) || $shareMinor <= 0) {
                throw new InvalidArgumentException('INVALID_SPLITS: share_minor must be int > 0.');
            }
            $seenProviders[$providerId] = true;
            $splitSum += $shareMinor;
            $splits[] = ['provider_id' => $providerId, 'share_minor' => $shareMinor];
        }
        usort($splits, static fn(array $a, array $b): int => strcmp($a['provider_id'], $b['provider_id']));

        if (($platformFeeMinor + $pspFeeMinor + $splitSum) !== $grossMinor) {
            throw new InvalidArgumentException('SPLIT_SUM_MISMATCH: fees + provider_splits must equal gross_minor.');
        }

        $buyerCountry = is_string($input['buyer_country'] ?? null) ? $input['buyer_country'] : 'PL';
        $buyerVatId = is_string($input['buyer_vat_id'] ?? null) ? $input['buyer_vat_id'] : '';
        $route = PayConfig::geoRouteFor($buyerCountry, 'payment', $currency, $buyerVatId);

        $body = [
            'schema' => self::SCHEMA_V1,
            'contract_ref' => $contractRef,
            'offer_ref' => $offerRef,
            'contract_revision' => $revision,
            'contract_sha256' => $contractSha,
            'effective_from' => (string)$effectiveFromRaw,
            'effective_until' => (string)$effectiveUntilRaw,
            'currency' => $currency,
            'gross_minor' => $grossMinor,
            'platform_fee_minor' => $platformFeeMinor,
            'psp_fee_minor' => $pspFeeMinor,
            'provider_splits' => $splits,
            'geo_route' => [
                'region' => $route['region'],
                'vat_bps' => $route['vat_bps'],
                'provider_order' => $route['provider_order'],
            ],
            'customer_acceptance_explicit' => true,
            'marketing_consent_separate' => true,
            'sandbox_only' => true,
            'custody_claimed' => false,
            'funds_held_by' => 'licensed_psp_only',
            'authority' => 'advisory_only',
            'execution_allowed' => false,
            'auto_charge' => false,
            'production_gate' => 'HOLD',
        ];

        $body['receipt_digest'] = self::canonicalSha256($body);
        return $body;
    }

    /**
     * Model a deterministic partial or full refund with exact minor-unit conservation.
     *
     * @param array<string, mixed> $quote
     * @return array<string, mixed>
     */
    public static function modelRefund(
        array $quote,
        int $refundMinor,
        string $feeRefundRule = 'psp_fee_non_refundable'
    ): array {
        if (($quote['schema'] ?? null) !== self::SCHEMA_V1) {
            throw new InvalidArgumentException('INVALID_QUOTE: unexpected quote schema.');
        }
        if (($quote['sandbox_only'] ?? null) !== true) {
            throw new InvalidArgumentException('LIVE_FUNDS_FORBIDDEN: quote must be sandbox_only.');
        }
        if (($quote['custody_claimed'] ?? null) !== false) {
            throw new InvalidArgumentException('CUSTODY_FORBIDDEN: quote cannot claim custody.');
        }
        if (!in_array($feeRefundRule, self::ALLOWED_REFUND_RULES, true)) {
            throw new InvalidArgumentException('INVALID_REFUND_RULE: unsupported fee refund rule.');
        }
        $grossMinor = (int)$quote['gross_minor'];
        if ($refundMinor <= 0 || $refundMinor > $grossMinor) {
            throw new InvalidArgumentException('REFUND_EXCEEDS_GROSS: refundMinor must be in 1..gross_minor.');
        }

        $pspFeeMinor = (int)$quote['psp_fee_minor'];
        $platformFeeMinor = (int)$quote['platform_fee_minor'];
        $weights = ['__platform_fee__' => $platformFeeMinor];
        if ($feeRefundRule === 'pro_rata_full') {
            $weights['__psp_fee__'] = $pspFeeMinor;
        }
        foreach ($quote['provider_splits'] as $split) {
            $weights[(string)$split['provider_id']] = (int)$split['share_minor'];
        }

        $allocated = self::allocateProRata($weights, $refundMinor);
        $pspFeeRefund = $feeRefundRule === 'pro_rata_full' ? ($allocated['__psp_fee__'] ?? 0) : 0;
        $platformDebit = $allocated['__platform_fee__'] ?? 0;
        $providerClawbacks = [];
        foreach ($quote['provider_splits'] as $split) {
            $pid = (string)$split['provider_id'];
            $providerClawbacks[] = ['provider_id' => $pid, 'clawback_minor' => $allocated[$pid] ?? 0];
        }

        $body = [
            'schema' => self::REFUND_SCHEMA_V1,
            'quote_receipt_digest' => (string)$quote['receipt_digest'],
            'currency' => (string)$quote['currency'],
            'fee_refund_rule' => $feeRefundRule,
            'customer_refund_minor' => $refundMinor,
            'platform_fee_debit_minor' => $platformDebit,
            'psp_fee_refund_minor' => $pspFeeRefund,
            'psp_fee_retained_by_psp_minor' => $pspFeeMinor - $pspFeeRefund,
            'provider_clawbacks' => $providerClawbacks,
            'sandbox_only' => true,
            'custody_claimed' => false,
            'funds_held_by' => 'licensed_psp_only',
            'authority' => 'advisory_only',
            'execution_allowed' => false,
            'auto_charge' => false,
            'production_gate' => 'HOLD',
        ];
        $body['refund_digest'] = self::canonicalSha256($body);
        return $body;
    }

    /**
     * Exact largest-remainder integer allocation conserving $total.
     *
     * @param array<string, int> $weights
     * @return array<string, int>
     */
    private static function allocateProRata(array $weights, int $total): array
    {
        $weightSum = array_sum($weights);
        if ($weightSum <= 0) {
            throw new InvalidArgumentException('INVALID_ALLOCATION_WEIGHTS: sum must be > 0.');
        }

        $result = [];
        $remainders = [];
        $assigned = 0;
        foreach ($weights as $key => $w) {
            $numerator = $total * $w;
            $base = intdiv($numerator, $weightSum);
            $rem = $numerator % $weightSum;
            $result[$key] = $base;
            $remainders[] = ['key' => $key, 'rem' => $rem];
            $assigned += $base;
        }

        $leftover = $total - $assigned;
        usort($remainders, static function (array $a, array $b): int {
            if ($b['rem'] !== $a['rem']) {
                return $b['rem'] <=> $a['rem'];
            }
            return strcmp($a['key'], $b['key']);
        });
        for ($i = 0; $i < $leftover; $i++) {
            $k = $remainders[$i]['key'];
            $result[$k] += 1;
        }
        return $result;
    }

    private static function requireNonEmptyString(mixed $value, string $code): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("{$code}: expected non-empty string.");
        }
        return trim($value);
    }

    private static function parseUtcIso(mixed $value): DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value) !== 1) {
            throw new InvalidArgumentException('INVALID_VALIDITY_WINDOW: timestamp must be YYYY-MM-DDTHH:MM:SSZ.');
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));
        if (!$dt instanceof DateTimeImmutable || $dt->format('Y-m-d\TH:i:s\Z') !== $value) {
            throw new InvalidArgumentException('INVALID_VALIDITY_WINDOW: invalid calendar timestamp.');
        }
        return $dt;
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function canonicalSha256(array $value): string
    {
        $sorted = self::sortRecursive($value);
        $json = json_encode($sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return hash('sha256', $json);
    }

    private static function sortRecursive(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map([self::class, 'sortRecursive'], $value);
        }
        ksort($value);
        foreach ($value as $k => $v) {
            $value[$k] = self::sortRecursive($v);
        }
        return $value;
    }
}
