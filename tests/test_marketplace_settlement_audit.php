<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/PayConfig.php';
require_once dirname(__DIR__) . '/app/lib/PayStore.php';
require_once dirname(__DIR__) . '/app/lib/PaySettlementAudit.php';

use Oqlos\Pay\PaySettlementAudit;
use Oqlos\Pay\PayStore;

function assertAudit(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

function assertThrowsCode(callable $fn, string $expectedCode, string $label): void
{
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        assertAudit(str_starts_with($e->getMessage(), $expectedCode . ':'), "{$label} expected {$expectedCode}, got: {$e->getMessage()}");
        return;
    }
    assertAudit(false, "{$label} did not throw {$expectedCode}");
}

$baseInput = [
    'sandbox_only' => true,
    'custody_claimed' => false,
    'customer_acceptance_explicit' => true,
    'marketing_consent_separate' => true,
    'contract_ref' => 'urn:fabless:contract:kitchen-pilot:v1',
    'offer_ref' => 'urn:fabless:offer:trial:v1',
    'contract_revision' => 1,
    'contract_sha256' => str_repeat('a', 64),
    'effective_from' => '2027-01-01T00:00:00Z',
    'effective_until' => '2027-04-01T00:00:00Z',
    'currency' => 'PLN',
    'gross_minor' => 10000,
    'platform_fee_minor' => 500,
    'psp_fee_minor' => 250,
    'provider_splits' => [
        ['provider_id' => 'provider-b', 'share_minor' => 3250],
        ['provider_id' => 'provider-a', 'share_minor' => 6000],
    ],
    'buyer_country' => 'PL',
];

// 1. Valid multi-provider sandbox split quote + determinism across provider order
$q1 = PaySettlementAudit::buildSandboxQuote($baseInput);
$reordered = $baseInput;
$reordered['provider_splits'] = array_reverse($baseInput['provider_splits']);
$q2 = PaySettlementAudit::buildSandboxQuote($reordered);

assertAudit($q1['schema'] === PaySettlementAudit::SCHEMA_V1, 'quote schema');
assertAudit($q1['sandbox_only'] === true, 'sandbox_only true');
assertAudit($q1['custody_claimed'] === false, 'custody_claimed false');
assertAudit($q1['funds_held_by'] === 'licensed_psp_only', 'licensed_psp_only');
assertAudit($q1['authority'] === 'advisory_only', 'advisory_only');
assertAudit($q1['execution_allowed'] === false, 'execution_allowed false');
assertAudit($q1['auto_charge'] === false, 'auto_charge false');
assertAudit($q1['production_gate'] === 'HOLD', 'production_gate HOLD');
assertAudit(preg_match('/^[0-9a-f]{64}$/', (string)$q1['receipt_digest']) === 1, '64-hex receipt_digest');
assertAudit($q1['receipt_digest'] === $q2['receipt_digest'], 'canonical digest ignores split order');
assertAudit($q1['geo_route']['region'] === 'PL' && $q1['geo_route']['vat_bps'] === 2300, 'geo_route reused PayConfig');

// 2. Partial and full refund conservation under both rules
$rPartialNonRef = PaySettlementAudit::modelRefund($q1, 3333, 'psp_fee_non_refundable');
$clawSum1 = array_sum(array_column($rPartialNonRef['provider_clawbacks'], 'clawback_minor'));
assertAudit($rPartialNonRef['psp_fee_refund_minor'] === 0, 'psp_fee_non_refundable keeps PSP fee refund at 0');
assertAudit($rPartialNonRef['psp_fee_retained_by_psp_minor'] === 250, 'PSP fee retained reported');
assertAudit(($rPartialNonRef['platform_fee_debit_minor'] + $clawSum1) === 3333, 'partial non-refundable refund conserved');
assertAudit($rPartialNonRef['sandbox_only'] === true && $rPartialNonRef['production_gate'] === 'HOLD', 'refund non-authoritative');

$rPartialFull = PaySettlementAudit::modelRefund($q1, 3333, 'pro_rata_full');
$clawSum2 = array_sum(array_column($rPartialFull['provider_clawbacks'], 'clawback_minor'));
assertAudit(($rPartialFull['psp_fee_refund_minor'] + $rPartialFull['platform_fee_debit_minor'] + $clawSum2) === 3333, 'partial pro_rata_full refund conserved');

$rFull = PaySettlementAudit::modelRefund($q1, 10000, 'pro_rata_full');
$clawSumFull = array_sum(array_column($rFull['provider_clawbacks'], 'clawback_minor'));
assertAudit($rFull['psp_fee_refund_minor'] === 250 && $rFull['platform_fee_debit_minor'] === 500 && $clawSumFull === 9250, 'full refund exact');

assertThrowsCode(static fn() => PaySettlementAudit::modelRefund($q1, 10001), 'REFUND_EXCEEDS_GROSS', 'refund > gross');

// 3. Fail-closed rejections
$badCases = [
    ['sandbox_only' => false, '_code' => 'LIVE_FUNDS_FORBIDDEN'],
    ['custody_claimed' => true, '_code' => 'CUSTODY_FORBIDDEN'],
    ['customer_acceptance_explicit' => false, '_code' => 'EXPLICIT_ACCEPTANCE_REQUIRED'],
    ['marketing_consent_separate' => false, '_code' => 'MARKETING_CONSENT_COUPLED'],
    ['contract_sha256' => 'not-a-digest', '_code' => 'INVALID_CONTRACT_DIGEST'],
    ['effective_until' => '2026-12-31T00:00:00Z', '_code' => 'INVALID_VALIDITY_WINDOW'],
    ['platform_fee_minor' => 501, '_code' => 'SPLIT_SUM_MISMATCH'],
];
foreach ($badCases as $case) {
    $expected = $case['_code'];
    unset($case['_code']);
    $input = array_merge($baseInput, $case);
    assertThrowsCode(static fn() => PaySettlementAudit::buildSandboxQuote($input), $expected, $expected);
}

// 4. Verify PayStore sandbox session remains unpaid and idempotent alongside audit quote
$tmp = sys_get_temp_dir() . '/oqlos-pay-audit-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
try {
    $store = new PayStore($tmp . '/pay.sqlite');
    $merchant = [
        'secret' => 'synthetic_audit_secret',
        'webhook_url' => 'https://user.oqlos.com/webhook',
        'allowed_return_hosts' => ['user.oqlos.com'],
    ];
    $payload = [
        'merchant_id' => 'user-oqlos-com',
        'external_order_id' => 'ORD-AUDIT-001',
        'plan_id' => 'fabless-kitchen-pilot',
        'plan_name' => 'Fabless Kitchen Pilot (Synthetic)',
        'currency' => 'PLN',
        'amount_minor' => 8130,
        'vat_minor' => 1870,
        'gross_minor' => 10000,
        'buyer_email' => 'buyer@example.com',
        'buyer_name' => 'Synthetic Buyer',
        'return_url' => 'https://user.oqlos.com/return',
        'cancel_url' => 'https://user.oqlos.com/cancel',
    ];
    $s1 = $store->createSession($payload, $merchant, false);
    $s2 = $store->createSession($payload, $merchant, false);
    assertAudit(($s1['id'] ?? '') === ($s2['id'] ?? ''), 'PayStore idempotent session creation');
    assertAudit(($s1['status'] ?? '') !== 'paid', 'PayStore session stays unpaid');
} finally {
    @unlink($tmp . '/pay.sqlite-shm');
    @unlink($tmp . '/pay.sqlite-wal');
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}

echo "PASS oqlos/pay sandbox marketplace settlement audit, split/refund conservation, and fail-closed guards verified\n";
