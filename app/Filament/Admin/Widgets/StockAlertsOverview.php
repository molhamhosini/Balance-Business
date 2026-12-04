<?php

namespace App\Filament\Admin\Widgets;

use App\Filament\Admin\Pages\ReorderReport;
use App\Filament\Admin\Pages\StockLots;
use App\Services\Accounting\StockAlerts;
use App\Support\Perm;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Dashboard: lots expired or about to expire, and items at or below their minimum level. Hidden when there are none. */
class StockAlertsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 98;

    public static function canView(): bool
    {
        $c = Filament::getTenant();
        if (! $c || ! auth()->user()->can(Perm::INVENTORY_VIEW)) {
            return false;
        }
        $a = app(StockAlerts::class);

        return $a->alertCount($c) > 0 || $a->shortageCount($c) > 0;
    }

    protected function getStats(): array
    {
        $c = Filament::getTenant();
        $a = app(StockAlerts::class);
        $lots = $a->lots($c, state: 'alert');
        $expired = $lots->where('state', 'expired')->count();
        $near = $lots->where('state', 'near')->count();
        $short = $a->shortageCount($c);

        return [
            Stat::make(__('Expired lots'), (string) $expired)->description(__('Not sold; issue them as wastage'))->color($expired ? 'danger' : 'gray')
                ->icon('heroicon-o-exclamation-triangle')->url(StockLots::getUrl(['state' => 'expired'])),
            Stat::make(__('Lots expiring soon'), (string) $near)->description(__('Within the warning days of each item'))->color($near ? 'warning' : 'gray')
                ->icon('heroicon-o-clock')->url(StockLots::getUrl(['state' => 'near'])),
            Stat::make(__('Items below minimum'), (string) $short)->description(__('Suggested quantities to order'))->color($short ? 'warning' : 'gray')
                ->icon('heroicon-o-arrow-trending-down')->url(ReorderReport::getUrl()),
        ];
    }
}
