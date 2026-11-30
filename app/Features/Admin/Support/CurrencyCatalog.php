<?php

namespace App\Features\Admin\Support;

use App\Application\Money\CurrencyMinorUnits;
use App\Models\Country;
use App\Models\SocialHandle;

/**
 * The currency picker used by admin forms.
 *
 * There is no `currencies` table, so the list is assembled from what the
 * platform actually knows about: the default currencies configured on
 * countries, the currencies already stored on social handles, the currencies
 * with a non-default minor-unit precision, and a short fallback of common ISO
 * codes. Every entry is a three-letter ISO code because the relevant columns
 * are CHAR(3).
 */
final class CurrencyCatalog
{
    private const NAMES = [
        'AED' => 'UAE Dirham', 'AUD' => 'Australian Dollar', 'BWP' => 'Botswana Pula',
        'BRL' => 'Brazilian Real', 'CAD' => 'Canadian Dollar', 'CHF' => 'Swiss Franc',
        'CNY' => 'Chinese Yuan', 'EGP' => 'Egyptian Pound', 'EUR' => 'Euro',
        'GBP' => 'British Pound', 'GHS' => 'Ghanaian Cedi', 'INR' => 'Indian Rupee',
        'JPY' => 'Japanese Yen', 'KES' => 'Kenyan Shilling', 'MAD' => 'Moroccan Dirham',
        'MWK' => 'Malawian Kwacha', 'MXN' => 'Mexican Peso', 'NGN' => 'Nigerian Naira',
        'RWF' => 'Rwandan Franc', 'SAR' => 'Saudi Riyal', 'TND' => 'Tunisian Dinar',
        'TRY' => 'Turkish Lira', 'TZS' => 'Tanzanian Shilling', 'UGX' => 'Ugandan Shilling',
        'USD' => 'US Dollar', 'XAF' => 'Central African CFA Franc', 'XOF' => 'West African CFA Franc',
        'ZAR' => 'South African Rand', 'ZMW' => 'Zambian Kwacha',
    ];

    private const SYMBOLS = [
        'AED' => 'د.إ', 'AUD' => 'A$', 'BWP' => 'P', 'BRL' => 'R$', 'CAD' => 'C$',
        'CHF' => 'Fr', 'CNY' => '¥', 'EGP' => 'E£', 'EUR' => '€', 'GBP' => '£',
        'GHS' => '₵', 'INR' => '₹', 'JPY' => '¥', 'KES' => 'KSh', 'MAD' => 'DH',
        'MWK' => 'MK', 'MXN' => 'MX$', 'NGN' => '₦', 'RWF' => 'FRw', 'SAR' => '﷼',
        'TND' => 'DT', 'TRY' => '₺', 'TZS' => 'TSh', 'UGX' => 'USh', 'USD' => '$',
        'XAF' => 'FCFA', 'XOF' => 'CFA', 'ZAR' => 'R', 'ZMW' => 'ZK',
    ];

    private const FALLBACK = [
        'USD', 'EUR', 'GBP', 'NGN', 'GHS', 'KES', 'ZAR', 'XAF', 'XOF', 'UGX', 'TZS', 'INR', 'CAD', 'AUD',
    ];

    /**
     * @return array<int, array{code: string, name: string, symbol: string, precision: int, label: string}>
     */
    public static function options(): array
    {
        $codes = self::codes();
        sort($codes);

        $countries = [];
        foreach (Country::query()->get(['name', 'default_currency']) as $country) {
            $code = strtoupper((string) $country->default_currency);
            if ($code !== '' && ! isset($countries[$code])) {
                $countries[$code] = (string) $country->name;
            }
        }

        $options = [];
        foreach ($codes as $code) {
            $name = self::NAMES[$code] ?? ($countries[$code] ?? 'Currency '.$code);
            $symbol = self::SYMBOLS[$code] ?? '';
            $options[] = [
                'code' => $code,
                'name' => $name,
                'symbol' => $symbol,
                'precision' => CurrencyMinorUnits::precision($code),
                'label' => $code.' · '.$name.($symbol !== '' ? ' ('.$symbol.')' : ''),
            ];
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    public static function codes(): array
    {
        $codes = self::FALLBACK;

        try {
            foreach (Country::query()->distinct()->pluck('default_currency') as $currency) {
                $codes[] = strtoupper((string) $currency);
            }
            foreach (SocialHandle::query()->distinct()->pluck('currency') as $currency) {
                $codes[] = strtoupper((string) $currency);
            }
        } catch (\Throwable) {
            // A missing table (fresh install, partial migration) must not break the page.
        }

        // Precision-only entries in the config are not user-facing currencies;
        // only offer the codes we can label properly.
        foreach (array_keys((array) config('trustlens.currency_minor_units', [])) as $currency) {
            $code = strtoupper((string) $currency);
            if (isset(self::NAMES[$code])) {
                $codes[] = $code;
            }
        }

        $codes = array_values(array_unique(array_filter(
            $codes,
            static fn (string $code): bool => (bool) preg_match('/^[A-Z]{3}$/', $code),
        )));

        sort($codes);

        return $codes;
    }
}
