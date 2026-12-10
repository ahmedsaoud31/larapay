<?php

namespace Larapay\Services;

class PaymentCurrencyResolverService
{
    public const DEFAULT_XPAY_CURRENCIES = [
        'EGP', 'USD', 'EUR', 'GBP', 'AED', 'AUD', 'BHD',
        'CAD', 'CNY', 'JOD', 'KWD', 'OMR', 'QAR', 'SAR',
    ];

    public const DEFAULT_KASHIER_CURRENCIES = [
        'EGP', 'USD', 'EUR', 'GBP',
    ];

    public const DEFAULT_PAYPAL_CURRENCIES = [
        'USD',
    ];

    public const DEFAULT_TAB_CURRENCIES = [
        'USD',
    ];

    public const CONFIGURABLE_CURRENCIES = [
        'EGP', 'USD', 'EUR', 'GBP', 'AED', 'AUD', 'BHD',
        'CAD', 'CNY', 'JOD', 'KWD', 'OMR', 'QAR', 'SAR',
        'CHF', 'JPY', 'TRY', 'SEK', 'NOK', 'DKK', 'PLN', 'INR',
    ];

    public const ZERO_DECIMAL_CURRENCIES  = ['JPY', 'KRW', 'VND'];
    public const THREE_DECIMAL_CURRENCIES = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];

    /**
     * Resolve ISO-4217 decimal precision for a given currency code.
     */
    public function getDecimalsForCurrency(string $currencyCode): int
    {
        $code = strtoupper(trim($currencyCode));

        if (in_array($code, self::ZERO_DECIMAL_CURRENCIES, true)) {
            return 0;
        }

        if (in_array($code, self::THREE_DECIMAL_CURRENCIES, true)) {
            return 3;
        }

        return 2;
    }

    /**
     * Convert a decimal amount into integer minor units using ISO-4217 precision.
     */
    public function toMinorUnits(float $amount, string $currencyCode): int
    {
        $factor = 10 ** $this->getDecimalsForCurrency($currencyCode);

        return (int) round($amount * $factor);
    }

    /**
     * Convert integer minor units back to decimal using ISO-4217 precision.
     */
    public function fromMinorUnits(int $minorUnits, string $currencyCode): float
    {
        $decimals = $this->getDecimalsForCurrency($currencyCode);
        $factor   = 10 ** $decimals;

        return round($minorUnits / $factor, $decimals);
    }

    /**
     * Format a decimal amount string with exact ISO-4217 fractional digits.
     */
    public function formatDecimal(float $amount, string $currencyCode): string
    {
        $decimals = $this->getDecimalsForCurrency($currencyCode);

        return number_format(round($amount, $decimals), $decimals, '.', '');
    }

    /**
     * Round a converted or base amount using the storefront ceiling display rule.
     */
    public function roundDisplayedAmount(float $amount): float
    {
        $amount = max(0.0, $amount);
        if ($amount <= 0.0) {
            return 0.0;
        }

        return (float) ceil(round($amount, 4));
    }

    /**
     * Default supported currency codes for a gateway.
     *
     * @return array<int, string>
     */
    public function getDefaultCurrenciesForGateway(string $gateway): array
    {
        return match (strtolower(trim($gateway))) {
            'xpay'    => self::DEFAULT_XPAY_CURRENCIES,
            'kashier' => self::DEFAULT_KASHIER_CURRENCIES,
            'paypal'  => self::DEFAULT_PAYPAL_CURRENCIES,
            'tab'     => self::DEFAULT_TAB_CURRENCIES,
            default   => ['USD'],
        };
    }

    /**
     * Resolve configured supported uppercase currency codes for a gateway.
     *
     * @param  array<int, string>|string|null  $override
     * @return array<int, string>
     */
    public function getSupportedCurrencies(string $gateway, array|string|null $override = null): array
    {
        $gateway  = strtolower(trim($gateway));
        $defaults = $this->getDefaultCurrenciesForGateway($gateway);

        $raw = $override ?? config("larapay.{$gateway}.supported_currencies");
        if ($raw === null || $raw === '' || $raw === []) {
            return $defaults;
        }

        $decoded = null;
        if (is_string($raw)) {
            $trimmed = trim($raw);
            $decoded = str_starts_with($trimmed, '[')
                ? json_decode($trimmed, true)
                : array_map('trim', explode(',', $trimmed));
        } elseif (is_array($raw)) {
            $decoded = $raw;
        }

        if (! is_array($decoded) || empty($decoded)) {
            return $defaults;
        }

        $clean = array_values(array_unique(array_filter(array_map(
            fn ($c) => strtoupper(trim((string) $c)),
            $decoded
        ))));

        return ! empty($clean) ? $clean : $defaults;
    }

    /**
     * Determine whether a currency code is supported for a given gateway.
     *
     * @param  array<int, string>|string|null  $override
     */
    public function isCurrencySupported(string $gateway, string $currencyCode, array|string|null $override = null): bool
    {
        $code = strtoupper(trim($currencyCode));
        if ($code === '') {
            return false;
        }

        return in_array($code, $this->getSupportedCurrencies($gateway, $override), true);
    }

    /**
     * Build a map of supported currency lists for all online gateways.
     *
     * @return array<string, array<int, string>>
     */
    public function getGatewayCurrencyMatrix(): array
    {
        return [
            'xpay'    => $this->getSupportedCurrencies('xpay'),
            'kashier' => $this->getSupportedCurrencies('kashier'),
            'paypal'  => $this->getSupportedCurrencies('paypal'),
            'tab'     => $this->getSupportedCurrencies('tab'),
        ];
    }

    /**
     * Generic currency & amount resolver for any gateway and base amount.
     *
     * @param  array<int, string>|string|null  $supportedOverride
     * @return array{
     *   gateway: string,
     *   usd_amount: float,
     *   requested_currency: string,
     *   charge_currency: string,
     *   charge_amount: float,
     *   exchange_rate: float,
     *   decimals: int,
     *   fallback_to_usd: bool,
     *   is_supported: bool
     * }
     */
    public function resolveGenericAmount(
        string $gateway,
        float $baseAmount,
        string $preferredCurrency = 'USD',
        ?float $exchangeRate = null,
        bool $roundToCeiling = true,
        string $fallbackCurrency = 'USD',
        array|string|null $supportedOverride = null
    ): array {
        $gateway          = strtolower(trim($gateway));
        $baseAmount       = round(max(0.0, $baseAmount), 2);
        $targetCode       = strtoupper(trim($preferredCurrency)) ?: $fallbackCurrency;
        $fallbackCurrency = strtoupper(trim($fallbackCurrency)) ?: 'USD';

        if ($targetCode === $fallbackCurrency) {
            $decimals = $this->getDecimalsForCurrency($fallbackCurrency);
            $charge   = $roundToCeiling ? $this->roundDisplayedAmount($baseAmount) : round($baseAmount, $decimals);

            return [
                'gateway'            => $gateway,
                'usd_amount'         => $baseAmount,
                'requested_currency' => $fallbackCurrency,
                'charge_currency'    => $fallbackCurrency,
                'charge_amount'      => $charge,
                'exchange_rate'      => 1.0,
                'decimals'           => $decimals,
                'fallback_to_usd'    => false,
                'is_supported'       => true,
            ];
        }

        $isSupported = $this->isCurrencySupported($gateway, $targetCode, $supportedOverride);
        if ($isSupported && $exchangeRate !== null && $exchangeRate > 0) {
            $decimals = $this->getDecimalsForCurrency($targetCode);
            $raw      = $baseAmount * $exchangeRate;
            $charge   = $roundToCeiling ? $this->roundDisplayedAmount($raw) : round($raw, $decimals);

            return [
                'gateway'            => $gateway,
                'usd_amount'         => $baseAmount,
                'requested_currency' => $targetCode,
                'charge_currency'    => $targetCode,
                'charge_amount'      => $charge,
                'exchange_rate'      => round($exchangeRate, 6),
                'decimals'           => $decimals,
                'fallback_to_usd'    => false,
                'is_supported'       => true,
            ];
        }

        $fallbackDecimals = $this->getDecimalsForCurrency($fallbackCurrency);
        $fallbackCharge   = $roundToCeiling
            ? $this->roundDisplayedAmount($baseAmount)
            : round($baseAmount, $fallbackDecimals);

        return [
            'gateway'            => $gateway,
            'usd_amount'         => $baseAmount,
            'requested_currency' => $targetCode,
            'charge_currency'    => $fallbackCurrency,
            'charge_amount'      => $fallbackCharge,
            'exchange_rate'      => 1.0,
            'decimals'           => $fallbackDecimals,
            'fallback_to_usd'    => true,
            'is_supported'       => false,
        ];
    }
}
