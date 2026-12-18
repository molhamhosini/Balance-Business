<?php

namespace App\Services\Hr;

use App\Exceptions\AccountingException;
use App\Models\PayrollRun;
use App\Support\Money;

/**
 * UAE Wage Protection System salary information file (SIF) for the bank or exchange house:
 *   EDR,<MOHRE personal no>,<employee bank routing code>,<IBAN>,<pay start>,<pay end>,<days>,<fixed>,<variable>,<leave days>
 *   SCR,<MOHRE establishment id>,<employer bank routing code>,<date>,<HHMM>,<MMYYYY>,<EDR count>,<total>,AED,<reference>
 * Only employees paid by bank transfer are in the file. The variable part is overtime and additions; the fixed part is the rest of the net.
 */
class Wps
{
    /** @return array{0: string, 1: string} file name and contents */
    public function sif(PayrollRun $run): array
    {
        $company = $run->company;
        if (blank($company->mohre_establishment_id) || blank($company->wps_bank_routing)) {
            throw new AccountingException(__('Enter the MOHRE establishment number and the bank routing code in the company profile first.'));
        }
        $missing = [];
        $rows = [];
        $total = 0;
        $from = $run->periodStart()->toDateString();
        $to = $run->periodEnd()->toDateString();
        foreach ($run->lines()->with('employee')->get()->sortBy(fn ($l) => $l->employee->code) as $l) {
            $e = $l->employee;
            if ($e->salary_method !== 'bank' || $l->cents('net') <= 0) {
                continue;
            }
            if (blank($e->wps_person_id) || blank($e->bank_routing_code) || blank($e->iban)) {
                $missing[] = $e->label;

                continue;
            }
            $net = $l->cents('net');
            $variable = min($net, $l->cents('overtime') + $l->cents('additions'));
            $rows[] = implode(',', ['EDR', $this->digits($e->wps_person_id), $this->digits($e->bank_routing_code), strtoupper(str_replace(' ', '', $e->iban)),
                $from, $to, $l->days, Money::fromCents($net - $variable), Money::fromCents($variable), $l->leave_days]);
            $total += $net;
        }
        if ($missing) {
            throw new AccountingException(__('These employees are paid by bank but miss the MOHRE personal number, routing code or IBAN: :e', ['e' => implode('، ', $missing)]));
        }
        if (! $rows) {
            throw new AccountingException(__('No employee in this payroll is paid by bank transfer.'));
        }
        $now = now();
        $rows[] = implode(',', ['SCR', $this->digits($company->mohre_establishment_id), $this->digits($company->wps_bank_routing), $now->format('Y-m-d'), $now->format('Hi'),
            sprintf('%02d%04d', $run->month, $run->year), count($rows), Money::fromCents($total), 'AED', 'PAYROLL'.$run->year.sprintf('%02d', $run->month)]);

        return [$this->digits($company->mohre_establishment_id).$now->format('ymdHis').'.SIF', implode("\r\n", $rows)."\r\n"];
    }

    private function digits(string $v): string
    {
        return preg_replace('/\D/', '', $v);
    }
}
