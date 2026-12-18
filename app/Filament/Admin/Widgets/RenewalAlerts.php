<?php

namespace App\Filament\Admin\Widgets;

use App\Models\Employee;
use App\Services\Pro\Renewals;
use App\Support\Perm;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/** Dashboard: documents to renew (government relations) and employee accounts awaiting an accountant. Hidden when there is nothing. */
class RenewalAlerts extends Widget
{
    protected static ?int $sort = 98;
    protected int|string|array $columnSpan = 'full';
    protected static string $view = 'filament.widgets.renewal-alerts';

    public static function canView(): bool
    {
        $u = auth()->user();
        $id = Filament::getTenant()?->id;

        return ($u->can(Perm::PRO_VIEW) && Renewals::count($id) > 0) || ($u->can(Perm::ACCOUNTS_MANAGE) && static::pendingAccounts() > 0);
    }

    public static function pendingAccounts(): int
    {
        return Employee::where('company_id', Filament::getTenant()?->id)->where('status', 'active')->whereNull('party_id')->count();
    }

    protected function getViewData(): array
    {
        $u = auth()->user();
        $rows = $u->can(Perm::PRO_VIEW) ? Renewals::rows(Filament::getTenant()->id) : [];

        return [
            'rows' => array_slice($rows, 0, 8), 'more' => max(0, count($rows) - 8),
            'pending' => $u->can(Perm::ACCOUNTS_MANAGE) ? static::pendingAccounts() : 0,
        ];
    }
}
