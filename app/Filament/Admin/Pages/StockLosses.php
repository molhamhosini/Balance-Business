<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Resources\StockDocumentResource;
use App\Filament\Admin\Support\Options;
use App\Services\Accounting\ControlReports;
use App\Support\Perm;
use Filament\Forms;
use Livewire\Attributes\Url;

/** Inventory › Loss and spoilage: processing loss kept apart from spoilage and count shortages. */
class StockLosses extends TableReport
{
    protected static ?string $navigationIcon = 'heroicon-o-fire';
    protected static ?int $navigationSort = 25;
    protected static ?string $slug = 'stock-losses';
    protected static bool $costCenterFilter = false;
    protected static ?string $reportPermission = Perm::INVENTORY_VIEW;

    #[Url] public ?string $warehouse = null;
    #[Url] public ?string $kind = null;

    public static function getNavigationGroup(): ?string { return __('Inventory'); }
    public static function getNavigationLabel(): string { return __('Loss, spoilage and waste'); }
    public function getTitle(): string { return __('Loss, spoilage and waste'); }

    protected function formState(): array { return ['from' => $this->from, 'to' => $this->to, 'warehouse' => $this->warehouse, 'kind' => $this->kind]; }

    protected function filterFields(): array
    {
        return [
            Forms\Components\DatePicker::make('from')->label(__('From'))->live()->native(false)->displayFormat('Y-m-d'),
            Forms\Components\DatePicker::make('to')->label(__('To'))->live()->native(false)->displayFormat('Y-m-d'),
            Forms\Components\Select::make('warehouse')->label(__('Warehouse'))->options(fn () => Options::warehouses())->placeholder(__('All warehouses'))->live(),
            Forms\Components\Select::make('kind')->label(__('Kind'))->options(array_map(fn ($l) => __($l), ControlReports::LOSS_KINDS))->placeholder(__('All'))->live(),
        ];
    }

    public function intro(): ?string
    {
        return e(__('Processing loss comes from processing documents; count shortage from posted physical counts; spoilage or own use from stock issues to an expense account. Values are at average cost.'));
    }

    public function tables(): array
    {
        $data = app(ControlReports::class)->losses($this->company(), $this->from, $this->to, $this->warehouse ? (int) $this->warehouse : null, $this->kind);
        $summary = [];
        $tq = $tv = 0;
        foreach ($data['totals'] as $k => $t) {
            if ($this->kind && $k !== $this->kind) {
                continue;
            }
            $summary[] = ['cells' => [__(ControlReports::LOSS_KINDS[$k]), ['t' => (string) $t['n'], 'n' => true], $t['v']]];
            $tv += $t['v'];
        }
        $summary[] = ['class' => 'total', 'cells' => [__('Total'), '', $tv]];
        $rows = array_map(fn ($r) => ['cells' => [
            $r['date'], ['t' => $r['number'] ?? '#'.$r['doc_id'], 'url' => StockDocumentResource::getUrl('view', ['record' => $r['doc_id']])],
            __(ControlReports::LOSS_KINDS[$r['kind']]), ['t' => $r['item'], 'url' => ItemCard::getUrl(['item' => $r['item_id']])],
            $r['lot'] ?? '', $r['warehouse'], ['q' => $r['qty']], $r['unit'], $r['value'], $r['reason'],
        ]], $data['rows']);

        return [
            ['title' => __('Summary by kind'), 'headers' => [__('Kind'), __('Lines'), __('Value')], 'numeric' => [1, 2], 'rows' => $summary],
            ['title' => __('Details'), 'headers' => [__('Date'), __('Document'), __('Kind'), __('Item'), __('Lot'), __('Warehouse'), __('Quantity'), __('Unit'), __('Value'), __('Reason')],
                'numeric' => [6, 8], 'rows' => $rows, 'empty' => __('No loss or spoilage in this period.')],
        ];
    }

    public function chartData(): ?array
    {
        $t = app(ControlReports::class)->losses($this->company(), $this->from, $this->to, $this->warehouse ? (int) $this->warehouse : null, $this->kind)['totals'];

        return ['type' => 'bar', 'title' => __('Loss value by kind'), 'labels' => array_map(fn ($l) => __($l), array_values(ControlReports::LOSS_KINDS)),
            'series' => [['label' => __('Value'), 'data' => array_map(fn ($x) => $x['v'] / 100, array_values($t))]]];
    }
}
