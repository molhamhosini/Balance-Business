<?php

namespace App\Support;

/**
 * Spells an amount out in Arabic or English for printed invoices, e.g.
 * 1260.00 AED → "ألف ومئتان وستون درهم إماراتي" / "One thousand two hundred sixty UAE dirhams".
 */
final class AmountInWords
{
    /** code => [ar major, ar minor, en major, en minor] */
    private const CURRENCIES = [
        'AED' => ['درهم إماراتي', 'فلس', 'UAE dirhams', 'fils'],
        'USD' => ['دولار أمريكي', 'سنت', 'US dollars', 'cents'],
        'EUR' => ['يورو', 'سنت', 'euros', 'cents'],
        'GBP' => ['جنيه إسترليني', 'بنس', 'pounds sterling', 'pence'],
        'SAR' => ['ريال سعودي', 'هللة', 'Saudi riyals', 'halalas'],
        'OMR' => ['ريال عماني', 'بيسة', 'Omani rials', 'baisa'],
        'KWD' => ['دينار كويتي', 'فلس', 'Kuwaiti dinars', 'fils'],
        'BHD' => ['دينار بحريني', 'فلس', 'Bahraini dinars', 'fils'],
        'QAR' => ['ريال قطري', 'درهم', 'Qatari riyals', 'dirhams'],
    ];

    public static function make(string|int|float|null $amount, ?string $currency, string $lang): string
    {
        $cents = abs(Money::toCents($amount));
        $major = intdiv($cents, 100);
        $minor = $cents % 100;
        $code = strtoupper($currency ?: 'AED');
        $names = self::CURRENCIES[$code] ?? [$code, '', $code, ''];

        if ($lang === 'en') {
            $text = ucfirst(self::en($major)).' '.$names[2];
            if ($minor > 0) {
                $text .= ' and '.self::en($minor).' '.($names[3] ?: '/100');
            }

            return $text;
        }

        $text = self::ar($major).' '.$names[0];
        if ($minor > 0) {
            $text .= ' و'.self::ar($minor).' '.($names[1] ?: 'من مئة');
        }

        return $text;
    }

    // ---- Arabic ----

    private const AR_ONES = ['', 'واحد', 'اثنان', 'ثلاثة', 'أربعة', 'خمسة', 'ستة', 'سبعة', 'ثمانية', 'تسعة'];

    private const AR_TEENS = ['عشرة', 'أحد عشر', 'اثنا عشر', 'ثلاثة عشر', 'أربعة عشر', 'خمسة عشر', 'ستة عشر', 'سبعة عشر', 'ثمانية عشر', 'تسعة عشر'];

    private const AR_TENS = ['', '', 'عشرون', 'ثلاثون', 'أربعون', 'خمسون', 'ستون', 'سبعون', 'ثمانون', 'تسعون'];

    private const AR_HUNDREDS = ['', 'مئة', 'مئتان', 'ثلاثمئة', 'أربعمئة', 'خمسمئة', 'ستمئة', 'سبعمئة', 'ثمانمئة', 'تسعمئة'];

    /** [one, two, plural (3-10), singular (11+)] */
    private const AR_SCALES = [
        1_000_000_000 => ['مليار', 'ملياران', 'مليارات', 'مليار'],
        1_000_000 => ['مليون', 'مليونان', 'ملايين', 'مليون'],
        1_000 => ['ألف', 'ألفان', 'آلاف', 'ألف'],
    ];

    private static function ar(int $n): string
    {
        if ($n === 0) {
            return 'صفر';
        }
        $parts = [];
        foreach (self::AR_SCALES as $size => [$one, $two, $plural, $single]) {
            $count = intdiv($n, $size);
            $n %= $size;
            if ($count === 0) {
                continue;
            }
            $parts[] = match (true) {
                $count === 1 => $one,
                $count === 2 => $two,
                $count <= 10 => self::arBelowThousand($count).' '.$plural,
                default => self::arBelowThousand($count).' '.$single,
            };
        }
        if ($n > 0) {
            $parts[] = self::arBelowThousand($n);
        }

        return implode(' و', $parts);
    }

    private static function arBelowThousand(int $n): string
    {
        $parts = [];
        if ($n >= 100) {
            $parts[] = self::AR_HUNDREDS[intdiv($n, 100)];
            $n %= 100;
        }
        if ($n >= 20) {
            $parts[] = $n % 10 ? self::AR_ONES[$n % 10].' و'.self::AR_TENS[intdiv($n, 10)] : self::AR_TENS[intdiv($n, 10)];
        } elseif ($n >= 10) {
            $parts[] = self::AR_TEENS[$n - 10];
        } elseif ($n > 0) {
            $parts[] = self::AR_ONES[$n];
        }

        return implode(' و', $parts);
    }

    // ---- English ----

    private const EN_ONES = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve',
        'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];

    private const EN_TENS = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];

    private static function en(int $n): string
    {
        if ($n === 0) {
            return 'zero';
        }
        $parts = [];
        foreach ([1_000_000_000 => 'billion', 1_000_000 => 'million', 1_000 => 'thousand'] as $size => $word) {
            if ($n >= $size) {
                $parts[] = self::enBelowThousand(intdiv($n, $size)).' '.$word;
                $n %= $size;
            }
        }
        if ($n > 0) {
            $parts[] = self::enBelowThousand($n);
        }

        return implode(' ', $parts);
    }

    private static function enBelowThousand(int $n): string
    {
        $parts = [];
        if ($n >= 100) {
            $parts[] = self::EN_ONES[intdiv($n, 100)].' hundred';
            $n %= 100;
        }
        if ($n >= 20) {
            $parts[] = self::EN_TENS[intdiv($n, 10)].($n % 10 ? '-'.self::EN_ONES[$n % 10] : '');
        } elseif ($n > 0) {
            $parts[] = self::EN_ONES[$n];
        }

        return implode(' ', $parts);
    }
}
