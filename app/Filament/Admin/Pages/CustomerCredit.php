<?php

namespace App\Filament\Admin\Pages;

use App\Services\Accounting\ControlReports;
use App\Support\Perm;
use Filament\Forms;

/** Sales › Customer credit and collection: balance, overdue, credit limit use, oldest open invoice, last collection. */
class CustomerCredit extends TableReport
{
    protected static ?string $navigationIcon = 'heroicon-o-credit-card';
    protected static ?int $navigationSort = 5;
    protected static ?string $slug = 'customer-credit';
    protected static bool $costCenterFilter = false;
    protected static ?string $reportPermission = Perm::INVOICES_VIEW;

    public static function getNavigationGroup(): ?string { return __('Sales'); }
    public static function getNavigationLabel(): string { return __('Customer credit and collection'); }
    public function getTitle(): string { return __('Customer credit and collection'); }

    public function mount(): void
    {
        $this->to ??= now()->toDateString();
        parent::mount();
    }

    protected function formState(): array { return ['to' => $this->to, 'branch' => $this->branch]; }

    protected function filterFields(): array
    {
        return [
            Forms\Components\DatePicker::make('to')->label(__('As of'))->live()->native(false)->displayFormat('Y-m-d'),
            Forms\Components\Select::make('branch')->label(__('Branch'))->options(fn () => \App\Filament\Admin\Support\Options::branches())->placeholder(__('All branches'))->live(),
        ];
    }

    public function tables(): array
    {
        $d = app(ControlReports::class)->customerCredit($this->company(), $this->to, $this->branchId());
        $rows = array_map(fn ($r) => ['cells' => [
            ['t' => $r['party']->code.' · '.$r['party']->name, 'url' => PartyStatement::getUrl(['party' => $r['party']->id])],
            static::money($r['balance']), $r['overdue'], $r['limit'] ?: __('No limit'),
            $r['use'] === null ? ['t' => '—', 'n' => true] : static::pct($r['use']) + ['cls' => $r['over'] ? 'bb-bad' : ''],
            $r['oldest'] ? $r['oldest']['number'].' · '.$r['oldest']['date'] : '—', static::num($r['oldest_days'], 0),
            $r['last_date'] ?? __('None'), $r['last_amount'],
        ]], $d['rows']);
        $t = $d['totals'];
        $rows[] = ['class' => 'total', 'cells' => [__('Total'), static::money($t['balance']), $t['overdue'], '', '', '', '', '', '']];

        return [['headers' => [__('Customer'), __('Balance'), __('Overdue'), __('Credit limit'), __('Limit used'), __('Oldest open invoice'), __('Age (days)'), __('Last collection'), __('Amount')],
            'numeric' => [1, 2, 3, 4, 6, 8], 'rows' => $rows, 'empty' => __('No customer balances.')]];
    }

    public function chartData(): ?array
    {
        $rows = app(ControlReports::class)->customerCredit($this->company(), $this->to, $this->branchId())['rows'];
        usort($rows, fn ($a, $b) => $b['balance'] <=> $a['balance']);
        $rows = array_slice(array_filter($rows, fn ($r) => $r['balance'] > 0), 0, 10);
        if (! $rows) {
            return null;
        }

        return ['type' => 'bar', 'horizontal' => true, 'stacked' => true, 'title' => __('Top 10 balances: not yet due and overdue'), 'labels' => array_map(fn ($r) => $r['party']->name, $rows),
            'series' => [
                ['label' => __('Not due'), 'data' => array_map(fn ($r) => max(0, $r['balance'] - $r['overdue']) / 100, $rows)],
                ['label' => __('Overdue'), 'data' => array_map(fn ($r) => $r['overdue'] / 100, $rows)],
            ]];
    }
}
