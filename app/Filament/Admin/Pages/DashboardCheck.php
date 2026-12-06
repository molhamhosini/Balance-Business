<?php

namespace App\Filament\Admin\Pages;

use App\Services\Accounting\ControlReports;
use Filament\Forms;

/** Control and reconciliation › Dashboard against reports: what each figure means, its period, VAT, and the same figure from a report. */
class DashboardCheck extends TableReport
{
    protected static ?string $navigationIcon = 'heroicon-o-presentation-chart-bar';
    protected static ?int $navigationSort = 3;
    protected static ?string $slug = 'dashboard-check';
    protected static bool $costCenterFilter = false;

    public static function getNavigationGroup(): ?string { return __('Control and reconciliation'); }
    public static function getNavigationLabel(): string { return __('Dashboard against reports'); }
    public function getTitle(): string { return __('Dashboard against reports'); }

    public function mount(): void
    {
        $this->to ??= now()->toDateString();
        parent::mount();
    }

    protected function formState(): array { return ['to' => $this->to]; }

    protected function filterFields(): array
    {
        return [Forms\Components\DatePicker::make('to')->label(__('Dashboard date'))->live()->native(false)->displayFormat('Y-m-d')];
    }

    public function intro(): ?string
    {
        return e(__('A difference is not always an error: revenue in the ledger includes other revenue besides invoices, and VAT on the return follows the tax codes. Open the report to see the detail.'));
    }

    public function tables(): array
    {
        $rows = array_map(fn ($r) => ['cells' => [
            $r['kpi'], $r['definition'], $r['period'], $r['vat'], static::money($r['dashboard']),
            ['t' => $r['report_name'], 'url' => $r['url']], static::money($r['report']), static::diff($r['dashboard'] - $r['report']),
        ]], app(ControlReports::class)->dashboardCheck($this->company(), $this->to));

        return [['headers' => [__('Indicator'), __('Definition'), __('Period'), __('VAT'), __('Dashboard'), __('Compared with'), __('Report value'), __('Difference')],
            'numeric' => [4, 6, 7], 'rows' => $rows]];
    }
}
