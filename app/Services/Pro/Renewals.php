<?php

namespace App\Services\Pro;

use App\Filament\Admin\Resources\CompanyDocumentResource;
use App\Filament\Admin\Resources\EmployeeResource;
use App\Filament\Admin\Resources\VehicleResource;
use App\Models\CompanyDocument;
use App\Models\Employee;
use App\Models\Vehicle;
use App\Support\Expiry;

/** Everything to renew: employee and vehicle documents, company documents and contracts. Soonest first. */
class Renewals
{
    /** @return array<int, array{group: string, owner: string, document: string, number: ?string, expiry: \Carbon\CarbonInterface, state: string, color: string, url: string}> */
    public static function rows(int $companyId, int $days = Expiry::WARN_DAYS): array
    {
        $rows = [];
        $emp = Employee::where('company_id', $companyId)->where('status', 'active')->withExpiringDocuments($days)->get();
        foreach ($emp as $e) {
            foreach ($e->alertDocuments($days) as $d) {
                $rows[] = static::row(__('Employee'), $e->label, $d['label'], $d['number'], $d['expiry'], EmployeeResource::getUrl('view', ['record' => $e]));
            }
        }
        foreach (Vehicle::where('company_id', $companyId)->where('status', 'active')->withExpiringDocuments($days)->get() as $v) {
            foreach ($v->alertDocuments($days) as $d) {
                $rows[] = static::row(__('Vehicle'), $v->label, $d['label'], $d['number'], $d['expiry'], VehicleResource::getUrl('view', ['record' => $v]));
            }
        }
        $docs = CompanyDocument::where('company_id', $companyId)->where('status', 'active')->whereNotNull('end_date')
            ->where(fn ($q) => $q->whereRaw('end_date <= DATE_ADD(?, INTERVAL remind_days DAY)', [now()->toDateString()])
                ->orWhere('end_date', '<=', now()->addDays($days)->toDateString()))->get();
        foreach ($docs as $d) {
            $rows[] = static::row(__('Company'), $d->kindLabel(), $d->title, $d->number, $d->end_date, CompanyDocumentResource::getUrl('edit', ['record' => $d]));
        }
        usort($rows, fn ($a, $b) => $a['expiry'] <=> $b['expiry']);

        return $rows;
    }

    public static function count(int $companyId): int
    {
        return count(static::rows($companyId));
    }

    private static function row(string $group, string $owner, string $document, ?string $number, $expiry, string $url): array
    {
        return ['group' => $group, 'owner' => $owner, 'document' => $document, 'number' => $number, 'expiry' => $expiry,
            'state' => Expiry::describe($expiry), 'color' => Expiry::status($expiry) === 'expired' ? 'danger' : 'warning', 'url' => $url];
    }
}
