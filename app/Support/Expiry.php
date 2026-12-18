<?php

namespace App\Support;

use Carbon\CarbonInterface;

/** Expiry of an official document: expired, expiring (within WARN_DAYS) or valid. */
final class Expiry
{
    /** A document expiring within this many days is flagged. */
    public const WARN_DAYS = 30;

    public static function status(?CarbonInterface $date): ?string
    {
        if (! $date) {
            return null;
        }
        $today = now()->startOfDay();

        return match (true) {
            $date->lt($today) => 'expired',
            $date->lte($today->copy()->addDays(self::WARN_DAYS)) => 'expiring',
            default => 'valid',
        };
    }

    public static function color(?CarbonInterface $date): string
    {
        return match (self::status($date)) {
            'expired' => 'danger',
            'expiring' => 'warning',
            'valid' => 'success',
            default => 'gray',
        };
    }

    /** "Expired 3 days ago" / "Expires in 12 days" / "Expires today". */
    public static function describe(?CarbonInterface $date): ?string
    {
        if (! $date) {
            return null;
        }
        $today = now()->startOfDay();
        $days = (int) $today->diffInDays($date->copy()->startOfDay(), false);

        return match (true) {
            $days < 0 => __('Expired :n days ago', ['n' => -$days]),
            $days === 0 => __('Expires today'),
            default => __('Expires in :n days', ['n' => $days]),
        };
    }
}
