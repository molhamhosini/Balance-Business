<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Resources\JournalEntryResource;
use App\Services\Accounting\ControlReports;
use App\Support\Money;

/** Control and reconciliation › Stock against the ledger: stock value by account and warehouse versus the inventory accounts. */
class InventoryReconciliation extends TableReport
{
    protected static ?string $navigationIcon = 'heroicon-o-cube-transparent';
    protected static ?int $navigationSort = 1;
    protected static ?string $slug = 'inventory-reconciliation';
    protected static bool $costCenterFilter = false;

    public static function getNavigationGroup(): ?string { return __('Control and reconciliation'); }
    public static function getNavigationLabel(): string { return __('Stock against the ledger'); }
    public function getTitle(): string { return __('Stock against the ledger'); }

    protected function filterFields(): array { return array_slice(parent::filterFields(), 0, 2); }

    public function intro(): ?string
    {
        $t = e(__('Stock value comes from the stock ledger (quantity × average cost); the ledger balance from posted entries on the inventory accounts. A difference is explained by the two lists below.'));
        if ($this->data()['periodic']) {
            $t .= '<br><b>'.e(__('This company uses periodic inventory: the inventory account moves only with the opening stock and the closing adjustment, so a difference during the year is expected.')).'</b>';
        }

        return $t;
    }

    private function data(): array
    {
        return once(fn () => app(ControlReports::class)->inventoryVsLedger($this->company(), $this->from, $this->to));
    }

    public function tables(): array
    {
        $d = $this->data();
        $rows = array_map(fn ($r) => ['cells' => [
            ['t' => $r['account']->code.' '.$r['account']->name, 'url' => Ledger::getUrl(['account' => $r['account']->id, 'from' => $this->from, 'to' => $this->to])],
            $r['open_stock'], $r['open_gl'], static::diff($r['open_stock'] - $r['open_gl']),
            $r['close_stock'], $r['close_gl'], static::diff($r['close_stock'] - $r['close_gl']),
        ]], $d['rows']);
        $t = $d['totals'];
        $rows[] = ['class' => 'total', 'cells' => [__('Total'), $t['open_stock'], $t['open_gl'], static::diff($t['open_stock'] - $t['open_gl']), $t['close_stock'], $t['close_gl'], static::diff($t['close_stock'] - $t['close_gl'])]];
        $wh = array_map(fn ($r) => ['cells' => [$r['warehouse'], $r['account'] ? $r['account']->code.' '.$r['account']->name : '—', $r['value']]], $d['warehouses']);
        $entry = fn ($l) => ['t' => $l->number ?? '#'.$l->id, 'url' => JournalEntryResource::getUrl('view', ['record' => $l->id])];

        return [
            ['title' => __('By inventory account'), 'headers' => [__('Account'), __('Stock value at start'), __('Ledger at start'), __('Difference'), __('Stock value at end'), __('Ledger at end'), __('Difference')],
                'numeric' => range(1, 6), 'rows' => $rows, 'empty' => __('No inventory account is set.')],
            ['title' => __('Stock value by warehouse at the end date'), 'headers' => [__('Warehouse'), __('Account'), __('Value')], 'numeric' => [2], 'rows' => $wh],
            ['title' => __('Ledger entries on inventory accounts with no stock movement'), 'headers' => [__('Date'), __('Entry'), __('Description'), __('Debit'), __('Credit')], 'numeric' => [3, 4],
                'rows' => $d['ledger_only']->map(fn ($l) => ['cells' => [(string) $l->date, $entry($l), (string) $l->description, Money::toCents((string) $l->debit), Money::toCents((string) $l->credit)]])->all(),
                'empty' => __('None.')],
            ['title' => __('Valued stock movements with no ledger entry'), 'headers' => [__('Date'), __('Item'), __('Description'), __('Value')], 'numeric' => [3],
                'rows' => $d['stock_only']->map(fn ($m) => ['cells' => [(string) $m->date, $m->code.' · '.$m->name_ar, (string) $m->description, Money::toCents((string) $m->value)]])->all(),
                'empty' => __('None.')],
        ];
    }
}
