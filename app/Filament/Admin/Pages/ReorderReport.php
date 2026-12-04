<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Support\Options;
use App\Models\Party;
use App\Services\Accounting\InventoryService;
use App\Services\Accounting\StockAlerts;
use App\Support\CostLabel;
use App\Support\Perm;
use Filament\Forms;
use Livewire\Attributes\Url;

/** Items at or below their minimum level with the quantity to order (up to the maximum), last supplier and price. */
class ReorderReport extends TableReport
{
    protected static ?string $navigationIcon = 'heroicon-o-arrow-trending-down';
    protected static ?int $navigationSort = 23;
    protected static bool $costCenterFilter = false;
    protected static ?string $reportPermission = Perm::INVENTORY_VIEW;

    #[Url] public ?string $warehouse = null;
    #[Url] public ?string $show = 'short';

    public static function getNavigationGroup(): ?string { return __('Inventory'); }
    public static function getNavigationLabel(): string { return __('Shortages and reorder'); }
    public function getTitle(): string { return __('Shortages and reorder'); }

    protected function formState(): array { return ['warehouse' => $this->warehouse, 'show' => $this->show]; }

    protected function filterFields(): array
    {
        return [
            Forms\Components\Select::make('warehouse')->label(__('Warehouse'))->options(fn () => Options::warehouses())->placeholder(__('All warehouses'))->live(),
            Forms\Components\Select::make('show')->label(__('Show'))->live()->selectablePlaceholder(false)
                ->options(['short' => __('At or below the minimum'), 'all' => __('All items with levels')]),
        ];
    }

    public function intro(): ?string
    {
        return e(__('Levels are set on the item card (Minimum and reorder levels). Suggested quantity = maximum − on hand (twice the minimum when no maximum), rounded up to whole purchase units.'));
    }

    public function tables(): array
    {
        $rows = app(StockAlerts::class)->shortages($this->company(), $this->warehouse ? (int) $this->warehouse : null, $this->show === 'all');
        $parties = Party::whereIn('id', $rows->pluck('last_party_id')->filter()->unique())->get()->keyBy('id');
        $out = $rows->map(fn ($r) => ['cells' => [
            ['t' => $r['item']->code.' · '.$r['item']->name, 'url' => ItemCard::getUrl(['item' => $r['item']->id])],
            $r['warehouse']?->name ?? __('All warehouses'),
            ['q' => $r['on_hand'], 'cls' => $r['short'] ? 'bb-bad' : ''], ['q' => $r['min']], ['q' => $r['max']], $r['item']->unit,
            ['q' => $r['shortage'] ?: null],
            ['t' => $r['order_units'] ? number_format($r['order_units']).' '.$r['order_unit'] : '', 'n' => true, 'cls' => 'bb-warn'],
            $r['last_party_id'] ? ($parties[$r['last_party_id']]?->name ?? '') : '',
            ['t' => $r['last_price'] !== null ? number_format($r['last_price'], 2).' '.CostLabel::currency().'/'.($r['last_unit'] ?: $r['item']->unit) : '', 'n' => true],
            $r['last_price'] !== null && $r['order_units'] ? (int) round($r['last_price'] * 100 * ($r['last_unit'] && $r['last_unit'] !== $r['order_unit'] ? $r['order_base'] / max(1, InventoryService::milli($r['item']->factorOf($r['last_unit']))) : $r['order_units'])) : 0,
        ]])->all();

        return [['headers' => [__('Item'), __('Warehouse'), __('On hand'), __('Minimum'), __('Maximum'), __('Unit'), __('Shortage'), __('Suggested order'), __('Last supplier'), __('Last purchase price'), __('Estimated cost')],
            'numeric' => [2, 3, 4, 6, 7, 9, 10], 'rows' => $out, 'empty' => __('No item is below its minimum level.')]];
    }
}
