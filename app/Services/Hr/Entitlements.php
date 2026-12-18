<?php

namespace App\Services\Hr;

use App\Models\Employee;
use App\Models\EmployeeLeave;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * What an employee has earned under the UAE labour law (Federal Decree-Law 33 of 2021), on the basic salary:
 *  - Gratuity (art. 51): after one year of service, 21 days' basic pay for each of the first five years and
 *    30 days for each year after, fractions pro rata, capped at two years' wage. Unpaid leave is not service.
 *  - Annual leave (art. 29): none in the first six months, 2 days a month until the first year is complete, then the
 *    yearly entitlement (30 days by default) for every year of service, pro rata by month; approved annual leave comes off the balance.
 *    A balance carried over (leave_balance_days at leave_balance_date) replaces what was earned and taken before that date.
 * A day's pay is the monthly basic ÷ 30.
 */
class Entitlements
{
    /** Days of service from the hire date to $asOf (inclusive), less unpaid leave. */
    public static function serviceDays(Employee $e, string $asOf): int
    {
        if (! $e->hire_date) {
            return 0;
        }
        $end = Carbon::parse($asOf);
        if ($e->left_date && $e->left_date->lt($end)) {
            $end = $e->left_date;
        }
        if ($end->lt($e->hire_date)) {
            return 0;
        }
        $days = (int) $e->hire_date->diffInDays($end) + 1;
        $unpaid = EmployeeLeave::where('employee_id', $e->id)->approved()->whereIn('type', static::unpaidTypes())
            ->overlapping($e->hire_date->toDateString(), $end->toDateString())->get()
            ->sum(fn (EmployeeLeave $l) => $l->daysWithin($e->hire_date->toDateString(), $end->toDateString()));

        return max(0, $days - $unpaid);
    }

    /** Whole calendar months of service to $asOf, less unpaid leave. */
    public static function serviceMonths(Employee $e, string $asOf): int
    {
        if (! $e->hire_date) {
            return 0;
        }
        $end = Carbon::parse($asOf);
        if ($e->left_date && $e->left_date->lt($end)) {
            $end = $e->left_date;
        }
        if ($end->lt($e->hire_date)) {
            return 0;
        }
        $calendar = (int) floor($e->hire_date->diffInMonths($end->copy()->addDay()) + 1e-9);
        $unpaid = (int) $e->hire_date->diffInDays($end) + 1 - static::serviceDays($e, $asOf);

        return max(0, (int) floor($calendar - $unpaid * 12 / 365 + 1e-9));
    }

    public static function unpaidTypes(): array
    {
        return array_keys(array_filter(EmployeeLeave::TYPES, fn ($t) => ! $t[1]));
    }

    /** ['years' => 3.25, 'days' => 68.25, 'daily' => fils, 'amount' => fils, 'capped' => bool, 'eligible' => bool] */
    public static function gratuity(Employee $e, string $asOf): array
    {
        $years = static::serviceDays($e, $asOf) / 365;
        $basic = Money::toCents((string) $e->basic_salary);
        $daily = intdiv($basic, 30);
        $eligible = $years >= 1;
        $days = $eligible ? 21 * min($years, 5) + 30 * max(0, $years - 5) : 0;
        $amount = (int) round($basic * $days / 30);
        $cap = $e->wageCents() * 24;
        $capped = $amount > $cap;

        return ['years' => round($years, 3), 'days' => round($days, 2), 'daily' => $daily, 'amount' => min($amount, $cap), 'capped' => $capped, 'eligible' => $eligible];
    }

    /** ['earned' => days, 'taken' => days, 'balance' => days, 'value' => fils at basic ÷ 30] */
    public static function leave(Employee $e, string $asOf): array
    {
        $annual = max(0, (int) ($e->annual_leave_days ?: 30));
        $earnedTo = function (string $day) use ($e, $annual): float {
            $months = static::serviceMonths($e, $day);

            return match (true) {
                $months < 6 => 0.0,
                $months < 12 => 2.0 * $months,
                default => $months * $annual / 12,
            };
        };
        $taken = EmployeeLeave::where('employee_id', $e->id)->approved()->where('type', 'annual')->where('start_date', '<=', $asOf);
        $opening = $e->leave_balance_date && $e->leave_balance_days !== null && $e->leave_balance_date->toDateString() <= $asOf;
        if ($opening) { // balance carried over from before the system: earn from that date on, count leaves taken after it
            $earned = (float) $e->leave_balance_days + max(0, $earnedTo($asOf) - $earnedTo($e->leave_balance_date->toDateString()));
            $taken->where('start_date', '>', $e->leave_balance_date->toDateString());
        } else {
            $earned = $earnedTo($asOf);
        }
        $taken = (int) $taken->sum('days');
        $balance = round($earned - $taken, 2);

        return ['earned' => round($earned, 2), 'taken' => $taken, 'balance' => $balance, 'value' => (int) round(Money::toCents((string) $e->basic_salary) * max(0, $balance) / 30)];
    }
}
