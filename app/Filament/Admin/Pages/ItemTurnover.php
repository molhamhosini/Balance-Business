<?php

namespace App\Filament\Admin\Pages;

use App\Services\Accounting\ControlReports;
use App\Support\Perm;

/** Inventory › Item turnover and profitability: cost of sales, average stock, margin and days in stock. */
class ItemTurnover extends TableReport
{
    protected static ?string $navigationIcon = 'heroicon-o-arrow-path';
    protected static ?int $navigationSort = 26;
    protected static ?string $slug = 'item-turnover';
    protected static bool $costCenterFilter = false;
    protected static ?string $reportPermission = Perm::INVENTORY_VIEW;

    public static function getNavigationGroup(): ?string { return __('Inventory'); }
    public static function getNavigationLabel(): string { return __('Item turnover and profitability'); }
    public function getTitle(): string { return __('Item turnover and profitability'); }

    public function intro(): ?string
    {
        return e(__('Net sales = sales less returns, before VAT. Average stock = (opening value + closing value) ÷ 2. Turnover = cost of sales ÷ average stock. Days in stock = days in the period ÷ turnover.'));
    }

    public function tables(): array
    {
        $d = app(ControlReports::class)->itemTurnover($this->company(), $this->from, $this->to, $this->branchId());
        $rows = array_map(fn ($r) => ['cells' => [
            ['t' => $r['item']->code.' · '.$r['item']->name_ar, 'url' => ItemCard::getUrl(['item' => $r['item']->id, 'from' => $this->from, 'to' => $this->to])],
            $r['item']->unit, ['q' => $r['qty'] ?: null], $r['sales'], $r['cost'], static::money($r['margin']), static::pct($r['margin_pct']),
            $r['open'], $r['close'], $r['avg'], static::num($r['turnover'], 2), static::num($r['days'], 0),
        ]], $d['rows']);
        $t = $d['totals'];
        $rows[] = ['class' => 'total', 'cells' => [__('Total'), '', '', $t['sales'], $t['cost'], static::money($t['margin']), static::pct($t['margin_pct']), '', '', $t['avg'], static::num($t['turnover'], 2), static::num($t['days'], 0)]];

        return [['headers' => [__('Item'), __('Unit'), __('Quantity sold'), __('Net sales'), __('Cost of sales'), __('Margin'), __('Margin %'),
            __('Opening stock'), __('Closing stock'), __('Average stock'), __('Turnover'), __('Days in stock')], 'numeric' => range(2, 11), 'rows' => $rows,
            'description' => __('Period').': '.$d['period_days'].' '.__('days')]];
    }

    public function chartData(): ?array
    {
        $d = app(ControlReports::class)->itemTurnover($this->company(), $this->from, $this->to, $this->branchId());

        return static::rankingChart(__('Top 10 items by margin'), __('Margin'), array_map(fn ($r) => [$r['item']->name_ar, $r['margin'] / 100], $d['rows']));
    }
}
