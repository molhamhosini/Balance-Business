<?php

namespace App\Filament\Admin\Pages;

use App\Services\Accounting\ControlReports;
use App\Support\Perm;

/** Sales › Customer profitability: net sales after returns, cost of goods and margin per customer. */
class CustomerProfitability extends TableReport
{
    protected static ?string $navigationIcon = 'heroicon-o-trophy';
    protected static ?int $navigationSort = 4;
    protected static ?string $slug = 'customer-profitability';
    protected static bool $costCenterFilter = false;
    protected static ?string $reportPermission = Perm::INVOICES_VIEW;

    public static function getNavigationGroup(): ?string { return __('Sales'); }
    public static function getNavigationLabel(): string { return __('Customer profitability'); }
    public function getTitle(): string { return __('Customer profitability'); }

    public function intro(): ?string
    {
        return e(__('Amounts before VAT. There is no separate discount field: a reduced price on the invoice line is already inside its net. Cost of goods is the average cost of the stock items sold, less what came back on returns.'));
    }

    public function tables(): array
    {
        $d = app(ControlReports::class)->customerProfit($this->company(), $this->from, $this->to, $this->branchId());
        $rows = array_map(fn ($r) => ['cells' => [
            ['t' => $r['party']->code.' · '.$r['party']->name, 'url' => PartyStatement::getUrl(['party' => $r['party']->id, 'from' => $this->from, 'to' => $this->to])],
            $r['sales'], $r['returns'], $r['net'], $r['cost'], static::money($r['margin']), static::pct($r['margin_pct']),
        ]], $d['rows']);
        $t = $d['totals'];
        $rows[] = ['class' => 'total', 'cells' => [__('Total'), $t['sales'], $t['returns'], $t['net'], $t['cost'], static::money($t['margin']), static::pct($t['margin_pct'])]];

        return [['headers' => [__('Customer'), __('Sales'), __('Returns'), __('Net sales'), __('Cost of goods'), __('Margin'), __('Margin %')],
            'numeric' => range(1, 6), 'rows' => $rows]];
    }

    public function chartData(): ?array
    {
        $d = app(ControlReports::class)->customerProfit($this->company(), $this->from, $this->to, $this->branchId());

        return static::rankingChart(__('Top 10 customers by margin'), __('Margin'), array_map(fn ($r) => [$r['party']->name, $r['margin'] / 100], $d['rows']));
    }
}
