<?php

namespace App\Support;

/** Cost shown with its currency and unit (e.g. "550.0000 AED/kg") and the valuation method in words. */
class CostLabel
{
    public static function currency(?string $code = null): string
    {
        $code ??= 'AED';

        return $code === 'AED' ? __('AED') : $code;
    }

    /** Amount per base unit in the company currency. */
    public static function perUnit(float|string|null $amount, ?string $unit, ?string $currency = null, int $decimals = 4): string
    {
        return number_format((float) $amount, $decimals).' '.self::currency($currency).($unit ? '/'.InvoiceText::unit($unit, app()->getLocale()) : '');
    }

    /** E.g. "AED/kg" for a column heading. */
    public static function unitHeading(?string $unit = null, ?string $currency = null): string
    {
        return self::currency($currency).'/'.($unit ? InvoiceText::unit($unit, app()->getLocale()) : __('unit'));
    }

    public static function method(?\App\Models\Company $company = null): string
    {
        return __('Weighted average cost').' — '.(($company?->isPeriodic()) ? __('periodic inventory') : __('perpetual inventory'));
    }
}
