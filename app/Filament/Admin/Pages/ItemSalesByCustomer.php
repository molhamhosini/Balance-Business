<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Resources\SalesInvoiceResource;
use App\Models\InvoiceLine;
use App\Models\Party;
use App\Services\Accounting\InventoryService;
use App\Support\Money;
use App\Support\Perm;
use Filament\Forms;
use Livewire\Attributes\Url;

/**
 * Item movement by customer: posted sales invoices and returns, filtered by customer and item.
 * No customer / no item chosen means all customers / all items.
 */
class ItemSalesByCustomer extends TableReport
{
    protected static ?string $navigationIcon = 'heroicon-o-user-group';
    protected static ?int $navigationSort = 23;
    protected static bool $costCenterFilter = false;
    protected static ?string $reportPermission = Perm::INVOICES_VIEW;

    #[Url] public ?string $customer = null;
    #[Url] public ?string $item = null;

    /** Detail columns shown on screen and in print / export / send (the summary follows the amount columns). */
    #[Url] public array $cols = self::DEFAULT_COLS;

    public const DEFAULT_COLS = ['date', 'number', 'kind', 'customer', 'item', 'qty', 'unit', 'price', 'net'];

    public static function columnOptions(): array
    {
        return [
            'date' => __('Date'), 'number' => __('Number'), 'kind' => __('Document'), 'customer' => __('Customer'), 'item' => __('Item'),
            'description' => __('Description'), 'note' => __('Invoice description'), 'warehouse' => __('Warehouse'), 'branch' => __('Branch'),
            'qty' => __('Quantity'), 'unit' => __('Unit'), 'price' => __('Unit price'),
            'net' => __('Net amount'), 'vat' => __('VAT'), 'total' => __('Total incl. VAT'),
        ];
    }

    /** Selected columns in the fixed display order. */
    protected function selectedCols(): array
    {
        $picked = array_values(array_intersect(array_keys(static::columnOptions()), $this->cols ?: self::DEFAULT_COLS));

        return $picked ?: self::DEFAULT_COLS;
    }

    public static function getNavigationGroup(): ?string { return __('Inventory'); }
    public static function getNavigationLabel(): string { return __('Item movement by customer'); }
    public function getTitle(): string { return __('Item movement by customer'); }

    public function mount(): void
    {
        $this->from ??= $this->fiscalStart();
        $this->to ??= $this->fiscalTo();
        parent::mount();
    }

    protected function formState(): array { return parent::formState() + ['customer' => $this->customer, 'item' => $this->item, 'cols' => $this->cols]; }

    protected function filterFields(): array
    {
        return array_merge([
            Forms\Components\Select::make('customer')->label(__('Customer'))->searchable()->live()->placeholder(__('All customers'))
                ->options(fn () => Party::where('company_id', $this->company()->id)->where('type', 'customer')->orderBy('code')->get()->mapWithKeys(fn ($p) => [$p->id => $p->label])->all()),
            Forms\Components\Select::make('item')->label(__('Item'))->searchable()->live()->placeholder(__('All items'))
                ->options(fn () => \App\Filament\Admin\Support\Options::items()),
        ], parent::filterFields(), [
            Forms\Components\Select::make('cols')->label(__('Columns'))->multiple()->live()->columnSpanFull()
                ->options(fn () => static::columnOptions())->helperText(__('The chosen columns are used on screen, in print, export and send.')),
        ]);
    }

    /** @return \Illuminate\Support\Collection<int, InvoiceLine> */
    public function lines()
    {
        return InvoiceLine::query()->with(['invoice.party', 'invoice.branch', 'item', 'warehouse'])->whereNotNull('item_id')
            ->whereHas('invoice', fn ($q) => $q->where('company_id', $this->company()->id)->where('status', 'posted')->whereIn('kind', ['sale', 'sale_return'])
                ->when($this->from, fn ($q, $d) => $q->whereDate('date', '>=', $d))
                ->when($this->to, fn ($q, $d) => $q->whereDate('date', '<=', $d))
                ->when($this->branch, fn ($q, $b) => $q->where('branch_id', $b))
                ->when($this->customer, fn ($q, $p) => $q->whereIn('party_id', Party::find($p)?->familyIds() ?? [$p])))
            ->when($this->item, fn ($q, $i) => $q->where('item_id', $i))
            ->get()->sortBy(fn ($l) => [$l->invoice->date->toDateString(), $l->invoice->number, $l->sort])->values();
    }

    public function tables(): array
    {
        $cols = $this->selectedCols();
        $opts = static::columnOptions();
        $detail = [];
        $summary = [];
        $tot = ['qty' => 0, 'net' => 0, 'vat' => 0, 'total' => 0];
        foreach ($this->lines() as $l) {
            $inv = $l->invoice;
            $sign = $inv->kind === 'sale_return' ? -1 : 1;
            $rate = (float) ($inv->fx_rate ?: 1);
            $baseQty = $sign * InventoryService::milli(round((float) $l->quantity * (float) ($l->unit_factor ?: 1), 3));
            $net = $sign * (int) round(Money::toCents($l->net) * $rate);
            $total = $sign * (int) round(Money::toCents($l->total) * $rate);
            $vat = $total - $net;
            $all = [
                'date' => $inv->date->toDateString(),
                'number' => ['t' => $inv->number, 'url' => SalesInvoiceResource::getUrl('view', ['record' => $inv])],
                'kind' => __(\App\Models\Invoice::KINDS[$inv->kind]),
                'customer' => $inv->party?->label ?? '',
                'item' => $l->item->label,
                'description' => (string) $l->description,
                'note' => (string) $inv->description,
                'warehouse' => (string) ($l->warehouse?->name ?? ''),
                'branch' => (string) ($inv->branch?->name ?? ''),
                'qty' => ['q' => $sign * InventoryService::milli((string) $l->quantity)],
                'unit' => $l->unit ?: $l->item->unit,
                'price' => (int) round(Money::toCents($l->unit_price) * $rate),
                'net' => $net, 'vat' => $vat, 'total' => $total,
            ];
            $detail[] = ['cells' => array_map(fn ($c) => $all[$c], $cols)];
            $k = $inv->party_id.'-'.$l->item_id;
            $summary[$k] ??= ['party' => $inv->party?->label ?? '', 'item' => $l->item->label, 'unit' => $l->item->unit, 'qty' => 0, 'net' => 0, 'vat' => 0, 'total' => 0, 'count' => 0];
            $summary[$k]['qty'] += $baseQty;
            $summary[$k]['net'] += $net;
            $summary[$k]['vat'] += $vat;
            $summary[$k]['total'] += $total;
            $summary[$k]['count']++;
            $tot['qty'] += $baseQty;
            $tot['net'] += $net;
            $tot['vat'] += $vat;
            $tot['total'] += $total;
        }
        if ($detail && array_intersect(['qty', 'net', 'vat', 'total'], $cols)) {
            $first = true;
            $detail[] = ['cells' => array_map(function ($c) use ($tot, &$first) {
                $cell = match ($c) { 'qty' => ['q' => $tot['qty']], 'net', 'vat', 'total' => $tot[$c], default => '' };
                if ($first && $cell === '') {
                    $first = false;

                    return __('Total');
                }
                $first = false;

                return $cell;
            }, $cols), 'class' => 'total'];
        }

        // summary: always net; VAT and total incl. VAT when chosen
        $amounts = array_values(array_intersect(['net', 'vat', 'total'], $cols)) ?: ['net'];
        usort($summary, fn ($a, $b) => [$a['party'], $a['item']] <=> [$b['party'], $b['item']]);
        $sumRows = array_map(fn ($s) => ['cells' => array_merge([$s['party'], $s['item'], ['t' => (string) $s['count'], 'n' => true], ['q' => $s['qty']], $s['unit'],
            $s['qty'] ? (int) round($s['net'] * 1000 / $s['qty']) : 0], array_map(fn ($a) => $s[$a], $amounts))], $summary);
        if ($sumRows) {
            $sumRows[] = ['cells' => array_merge([__('Total'), '', '', ['q' => $tot['qty']], '', ''], array_map(fn ($a) => $tot[$a], $amounts)), 'class' => 'total'];
        }

        return [
            ['title' => __('Summary by customer and item'), 'headers' => array_merge([__('Customer'), __('Item'), __('Invoice count'), __('Quantity'), __('Unit'), __('Average price')], array_map(fn ($a) => $opts[$a], $amounts)),
                'rows' => $sumRows, 'empty' => __('No sales in this period.')],
            ['title' => __('Details'), 'headers' => array_map(fn ($c) => $opts[$c], $cols),
                'rows' => $detail, 'empty' => __('No sales in this period.')],
        ];
    }
}
