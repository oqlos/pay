<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Pay;

/**
 * Runtime configuration and fail-closed PSP readiness check for pay.oqlos.com.
 */
final class PayConfig
{
    public const DEFAULT_CONFIG_FILE = '/var/www/vhosts/oqlos.com/oqlos-pay-private/pay.config.php';
    public const DEFAULT_DB_FILE = '/var/www/vhosts/oqlos.com/oqlos-pay-private/pay.sqlite';

    public static function load(): array
    {
        $cfgFile = getenv('OQLOS_PAY_CONFIG') ?: self::DEFAULT_CONFIG_FILE;
        $loaded = is_file($cfgFile) ? require $cfgFile : [];
        if (!is_array($loaded)) {
            $loaded = [];
        }

        $defaults = [
            'base_url' => 'https://pay.oqlos.com',
            'db_path' => getenv('OQLOS_PAY_DB') ?: self::DEFAULT_DB_FILE,
            'allow_loopback_urls' => getenv('OQLOS_PAY_ALLOW_LOOPBACK') === '1',
            'personauth' => [
                'issuer' => 'https://personauth.com',
                'client_id' => 'pay-oqlos-com',
                'redirect_uri' => 'https://pay.oqlos.com/auth-callback.php',
            ],
            'seller' => [
                'name' => 'OqlOS / Softreck',
                'nip' => '',
                'email' => 'billing@oqlos.com',
                'country' => 'PL',
            ],
            'merchants' => [
                'user-oqlos-com' => [
                    'secret' => '',
                    'webhook_url' => 'https://user.oqlos.com/api.php?op=pay/webhook',
                    'allowed_return_hosts' => ['user.oqlos.com', 'oqlos.com', 'pay.oqlos.com'],
                ],
            ],
            'providers' => [
                'stripe' => [
                    'secret_key' => '',
                    'publishable_key' => '',
                    'webhook_secret' => '',
                ],
                'przelewy24' => [
                    'merchant_id' => '',
                    'pos_id' => '',
                    'crc' => '',
                    'api_key' => '',
                    'sandbox' => false,
                ],
                'payu' => [
                    'pos_id' => '',
                    'second_key' => '',
                    'client_id' => '',
                    'client_secret' => '',
                    'sandbox' => false,
                ],
                'tpay' => [
                    'client_id' => '',
                    'client_secret' => '',
                    'security_code' => '',
                    'sandbox' => false,
                ],
                'bank_transfer' => [
                    'enabled' => false,
                    'iban' => '',
                    'swift' => '',
                    'recipient' => 'OqlOS / Softreck',
                    'bank_name' => '',
                ],
                'sandbox' => [
                    'enabled' => false,
                ],
            ],
        ];

        $merged = array_replace_recursive($defaults, $loaded);
        if (getenv('OQLOS_PAY_DB')) {
            $merged['db_path'] = (string)getenv('OQLOS_PAY_DB');
        }
        return $merged;
    }

    public static function geoRouteFor(string $country, string $mode = 'payment', string $currency = 'PLN', string $nip = ''): array
    {
        $c = strtoupper(trim($country)) ?: 'PL';
        $euCountries = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PT', 'RO', 'SE', 'SI', 'SK'];
        if ($c === 'PL') {
            return [
                'region' => 'PL',
                'vat_bps' => 2300,
                'currency' => $currency ?: 'PLN',
                'provider_order' => ['przelewy24', 'tpay', 'payu', 'stripe', 'bank_transfer'],
                'billing_entity' => ['legal_name' => 'OqlOS / prototypowanie.pl (PL 23% VAT)'],
            ];
        }
        if (in_array($c, $euCountries, true)) {
            $reverseCharge = trim($nip) !== '';
            return [
                'region' => 'EU',
                'vat_bps' => $reverseCharge ? 0 : 2300,
                'currency' => $currency ?: 'EUR',
                'provider_order' => ['stripe', 'bank_transfer', 'przelewy24', 'payu'],
                'billing_entity' => ['legal_name' => $reverseCharge ? 'OqlOS EU B2B Reverse Charge (0% VAT)' : 'OqlOS EU (23% VAT)'],
            ];
        }
        return [
            'region' => 'GLOBAL',
            'vat_bps' => 0,
            'currency' => $currency ?: 'USD',
            'provider_order' => ['stripe', 'bank_transfer'],
            'billing_entity' => ['legal_name' => 'OqlOS Export (0% VAT)'],
        ];
    }

    public static function providerStatuses(array $cfg): array
    {
        $p = $cfg['providers'] ?? [];

        $stripeReady = trim((string)($p['stripe']['secret_key'] ?? '')) !== ''
            && trim((string)($p['stripe']['publishable_key'] ?? '')) !== '';
        $p24Ready = trim((string)($p['przelewy24']['merchant_id'] ?? '')) !== ''
            && trim((string)($p['przelewy24']['pos_id'] ?? '')) !== ''
            && trim((string)($p['przelewy24']['crc'] ?? '')) !== ''
            && trim((string)($p['przelewy24']['api_key'] ?? '')) !== '';
        $payuReady = trim((string)($p['payu']['pos_id'] ?? '')) !== ''
            && trim((string)($p['payu']['second_key'] ?? '')) !== ''
            && trim((string)($p['payu']['client_id'] ?? '')) !== ''
            && trim((string)($p['payu']['client_secret'] ?? '')) !== '';
        $tpayReady = trim((string)($p['tpay']['client_id'] ?? '')) !== ''
            && trim((string)($p['tpay']['client_secret'] ?? '')) !== '';
        $bankReady = !empty($p['bank_transfer']['enabled']) || trim((string)($p['bank_transfer']['iban'] ?? '')) !== '';
        $sandboxReady = !empty($p['sandbox']['enabled']);

        return [
            [
                'id' => 'stripe',
                'label' => 'Karta / Apple Pay / Google Pay (Stripe)',
                'enabled' => $stripeReady,
                'mode' => $stripeReady ? (str_starts_with((string)($p['stripe']['secret_key'] ?? ''), 'sk_test_') ? 'sandbox' : 'live') : 'unconfigured',
                'description' => $stripeReady ? 'Stripe Checkout + podpisany webhook Stripe-Signature.' : 'Brak kluczy Stripe w pay.config.php (fail-closed).',
            ],
            [
                'id' => 'przelewy24',
                'label' => 'BLIK / Szybki przelew (Przelewy24)',
                'enabled' => $p24Ready,
                'mode' => $p24Ready ? (!empty($p['przelewy24']['sandbox']) ? 'sandbox' : 'live') : 'unconfigured',
                'description' => $p24Ready ? 'Przelewy24 REST API v1 + SHA-384 sign.' : 'Brak poświadczeń Przelewy24 w pay.config.php (fail-closed).',
            ],
            [
                'id' => 'payu',
                'label' => 'PayU (BLIK / Przelew)',
                'enabled' => $payuReady,
                'mode' => $payuReady ? (!empty($p['payu']['sandbox']) ? 'sandbox' : 'live') : 'unconfigured',
                'description' => $payuReady ? 'PayU OAuth + OpenPayu-Signature.' : 'Brak poświadczeń PayU w pay.config.php (fail-closed).',
            ],
            [
                'id' => 'tpay',
                'label' => 'Tpay (BLIK / Przelew online)',
                'enabled' => $tpayReady,
                'mode' => $tpayReady ? (!empty($p['tpay']['sandbox']) ? 'sandbox' : 'live') : 'unconfigured',
                'description' => $tpayReady ? 'Tpay OpenAPI + JWS webhook.' : 'Brak poświadczeń Tpay w pay.config.php (fail-closed).',
            ],
            [
                'id' => 'bank_transfer',
                'label' => 'Przelew B2B / Faktura Proforma (SEPA / PLN)',
                'enabled' => $bankReady,
                'mode' => $bankReady ? 'manual' : 'unconfigured',
                'description' => $bankReady ? 'Generuje referencję przelewu B2B OQL-* i oczekuje na zaksięgowanie.' : 'Przelew B2B nieaktywny w pay.config.php.',
            ],
            [
                'id' => 'sandbox',
                'label' => 'Symulacja testowa (Sandbox — bez obciążenia)',
                'enabled' => $sandboxReady,
                'mode' => $sandboxReady ? 'sandbox' : 'unconfigured',
                'description' => $sandboxReady ? 'Wyłącznie do testów end-to-end HMAC + prowizjonowania licencji (is_live=false).' : 'Sandbox wyłączony w konfiguracji.',
            ],
        ];
    }
}
