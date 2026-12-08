<?php

namespace App\Application\Support;

use App\Application\Money\CurrencyMinorUnits;
use App\Application\Money\CurrencyConverter;
use App\Models\PackageAddon;
use Illuminate\Validation\ValidationException;

final class PackageAddonPriceQuote
{
    public function __construct(private readonly CurrencyConverter $currencyConverter) {}

    public function amountMinor(PackageAddon $addon, string $currency): int
    {
        return $this->quote($addon, $currency)['amount_minor'];
    }

    /**
     * The discounted price in the add-on's own currency — what a member pays
     * before conversion. The free-trial credit is a fraction of this figure.
     */
    public function payableMinor(PackageAddon $addon): int
    {
        $discount = min(max((float) $addon->discount, 0), 100);

        return (int) round($addon->price_minor * (100 - $discount) / 100);
    }

    /** @return array{amount_minor:int,rate:float} */
    public function quote(PackageAddon $addon, string $currency): array
    {
        $currency = strtoupper($currency);

        return $this->currencyConverter->convertMinor($this->payableMinor($addon), $addon->currency, $currency);
    }

    public function optionsFor(PackageAddon $addon): array
    {
        $options = [];
        foreach (PaymentGatewaySettings::options() as $option) {
            try {
                $options[] = $option + ['amount_minor' => $this->amountMinor($addon, $option['currency']), 'currency_minor_units' => CurrencyMinorUnits::precision($option['currency'])];
            } catch (ValidationException) {}
        }
        return $options;
    }
}
