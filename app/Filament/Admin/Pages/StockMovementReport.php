<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Support\Options;
use App\Services\Accounting\ControlReports;
use App\Support\Perm;
use Filament\Forms;
use Livewire\Attributes\Url;

/** Inventory › Stock movement by warehouse and kind: opening, purchases, sales, returns, adjustments, transfers, closing. */
class StockMovementReport extends TableReport
{
    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';
    protected static ?int $navigationSort = 24;
    protected static ?string $slug = 'stock-movement';
    protected static bool $costCenterFilter = false;
    protected static ?string $reportPermission = Perm::INVENTORY_VIEW;

    #[Url] public ?string $warehouse = null;

    /** qty | value */
    #[Url] public ?string $measure = 'qty';

    public static function getNavigationGroup(): ?string { return __('Inventory'); }
    public static function getNavigationLabel(): string { return __('Stock movement by warehouse and kind'); }
    public function getTitle(): string { return __('Stock movement by warehouse and kind'); }

    protected function formState(): array { return ['from' => $this->from, 'to' => $this->to, 'warehouse' => $this->warehouse, 'measure' => $this->measure]; }

    protected function filterFields(): array
    {
        return [
            Forms\Components\DatePicker::make('from')->label(__('From'))->live()->native(false)->displayFormat('Y-m-d'),
            Forms\Components\DatePicker::make('to')->label(__('To'))->live()->native(false)->displayFormat('Y-m-d'),
            Forms\Components\Select::make('warehouse')->label(__('Warehouse'))->options(fn () => Options::warehouses())->placeholder(__('All warehouses'))->live(),
            Forms\Components\Select::make('measure')->label(__('Show'))->options(['qty' => __('Quantity'), 'value' => __('Value')])->selectablePlaceholder(false)->live(),
        ];
    }

    public function intro(): ?string
    {
        return e(__('Closing = opening + purchases + sales returns + opening stock − sales − purchase returns − issues ± transfers ± processing ± adjustments. Out movements show as negative.'));
    }

    public function tables(): array
    {
        $v = $this->measure === 'value';
        $cell = fn (int $n) => $v ? $n : ['q' => $n === 0 ? null : $n, 'cls' => $n < 0 ? 'bb-bad' : ''];
        $keys = ['open', ...array_keys(ControlReports::MOVE_KINDS), 'close'];
        $headers = [__('Item'), __('Unit'), __('Opening balance'), ...array_map(fn ($l) => __($l), array_values(ControlReports::MOVE_KINDS)), __('Closing balance')];
        $out = [];
        foreach (app(ControlReports::class)->stockMovement($this->company(), $this->from, $this->to, $this->warehouse ? (int) $this->warehouse : null) as $wh) {
            $rows = array_map(fn ($r) => ['cells' => [
                ['t' => $r['item']->code.' · '.$r['item']->name_ar, 'url' => ItemCard::getUrl(['item' => $r['item']->id, 'from' => $this->from, 'to' => $this->to])],
                $r['item']->unit, ...array_map(fn ($k) => $cell($r[$k.($v ? '_v' : '_q')]), $keys),
            ]], $wh['rows']);
            if ($v) {
                $rows[] = ['class' => 'total', 'cells' => [__('Total'), '', ...array_map(fn ($k) => $wh['totals'][$k.'_v'], $keys)]];
            }
            $out[] = ['title' => __('Warehouse').': '.$wh['warehouse'], 'headers' => $headers, 'numeric' => range(2, count($headers) - 1), 'rows' => $rows];
        }

        return $out ?: [['headers' => $headers, 'rows' => [], 'empty' => __('No stock movement in this period.')]];
    }

    public function chartData(): ?array
    {
        $tot = [];
        foreach (app(ControlReports::class)->stockMovement($this->company(), $this->from, $this->to, $this->warehouse ? (int) $this->warehouse : null) as $wh) {
            foreach (['open', ...array_keys(ControlReports::MOVE_KINDS), 'close'] as $k) {
                $tot[$k] = ($tot[$k] ?? 0) + $wh['totals'][$k.'_v'];
            }
        }
        if (! $tot) {
            return null;
        }

        return ['type' => 'bar', 'horizontal' => true, 'title' => __('Stock value by movement kind'), 'labels' => [__('Opening balance'), ...array_map(fn ($l) => __($l), array_values(ControlReports::MOVE_KINDS)), __('Closing balance')],
            'series' => [['label' => __('Value'), 'data' => array_map(fn ($v) => $v / 100, array_values($tot))]],
            'note' => __('Values in AED for all items; out movements are negative.')];
    }
}
