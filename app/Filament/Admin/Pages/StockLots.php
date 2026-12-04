<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Support\Options;
use App\Services\Accounting\InventoryService;
use App\Services\Accounting\StockAlerts;
use App\Support\CostLabel;
use App\Support\Perm;
use Filament\Forms;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;

/** Lots / batches on hand with production and expiry dates, days left, quantity received, processing loss and loss %. */
class StockLots extends TableReport
{
    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';
    protected static ?int $navigationSort = 21;
    protected static bool $costCenterFilter = false;
    protected static ?string $reportPermission = Perm::INVENTORY_VIEW;

    #[Url] public ?string $warehouse = null;
    #[Url] public ?string $item = null;
    #[Url] public ?string $state = 'all';

    public static function getNavigationGroup(): ?string { return __('Inventory'); }
    public static function getNavigationLabel(): string { return __('Lots and expiry'); }
    public function getTitle(): string { return __('Lots and expiry'); }

    public function mount(): void
    {
        $this->to ??= now()->toDateString();
        parent::mount();
    }

    protected function formState(): array { return ['to' => $this->to, 'warehouse' => $this->warehouse, 'item' => $this->item, 'state' => $this->state]; }

    protected function filterFields(): array
    {
        return [
            Forms\Components\DatePicker::make('to')->label(__('As of'))->live()->native(false)->displayFormat('Y-m-d'),
            Forms\Components\Select::make('warehouse')->label(__('Warehouse'))->options(fn () => Options::warehouses())->placeholder(__('All warehouses'))->live(),
            Forms\Components\Select::make('item')->label(__('Item'))->options(fn () => Options::items('stock'))->searchable()->placeholder(__('All items'))->live(),
            Forms\Components\Select::make('state')->label(__('Show'))->live()->selectablePlaceholder(false)->options([
                'all' => __('All lots'), 'alert' => __('Expired or expiring soon'), 'near' => __('Expiring soon'), 'expired' => __('Expired'),
            ]),
        ];
    }

    public function intro(): ?string
    {
        return e(__('Sales take the lot that expires first (FEFO) unless a lot is chosen. Expired lots are not sold; issue them as wastage.'));
    }

    public function tables(): array
    {
        $asOf = Carbon::parse($this->to)->toDateString();
        $rows = app(StockAlerts::class)->lots($this->company(), $asOf, $this->warehouse ? (int) $this->warehouse : null, $this->state ?: 'all', $this->item ? (int) $this->item : null)
            ->map(function ($r) {
                $lot = $r['lot'];
                $item = $r['item'];
                [$text, $cls] = match ($r['state']) {
                    'expired' => [__('Expired :n days ago', ['n' => -$r['days_left']]), 'bb-bad'],
                    'near' => [$r['days_left'] === 0 ? __('Expires today') : __('Expires in :n days', ['n' => $r['days_left']]), 'bb-warn'],
                    'ok' => [__(':n days left', ['n' => $r['days_left']]), 'bb-ok'],
                    default => ['—', ''],
                };

                return ['cells' => [
                    ['t' => $item->code.' · '.$item->name, 'url' => ItemCard::getUrl(['item' => $item->id])],
                    $lot->lot_no, $r['warehouse']?->name ?? '', $lot->production_date?->format('Y-m-d') ?? '—', $lot->expiry_date?->format('Y-m-d') ?? '—',
                    ['t' => $text, 'cls' => $cls], ['q' => $r['received'] ?: null], ['q' => $r['loss'] ?: null],
                    ['t' => $r['loss_pct'] !== null && $r['loss'] ? number_format($r['loss_pct'], 2).'%' : '', 'n' => true],
                    ['q' => $r['qty']], $item->unit, $lot->party?->name ?? '',
                    (int) round($r['qty'] * (float) $item->avg_cost / 10),
                ]];
            })->all();

        return [['headers' => [__('Item'), __('Lot / batch'), __('Warehouse'), __('Production / receipt date'), __('Expiry date'), __('Status'), __('Received'), __('Processing loss'), __('Loss %'), __('On hand'), __('Unit'), __('Supplier'), __('Value').' ('.CostLabel::currency().')'],
            'numeric' => [6, 7, 8, 9, 12], 'rows' => $rows, 'empty' => __('No lots in stock. Turn on “Track lots and expiry” on the item card.')]];
    }
}
