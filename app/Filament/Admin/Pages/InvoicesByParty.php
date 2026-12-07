<?php

namespace App\Filament\Admin\Pages;

use App\Models\Invoice;
use App\Models\Party;
use App\Support\Money;
use App\Support\Perm;
use Filament\Forms;
use Livewire\Attributes\Url;

/**
 * Posted invoices grouped by party: amount before VAT, VAT and total, in AED.
 * Returns (credit / debit notes) are subtracted. No party chosen means all parties.
 */
abstract class InvoicesByParty extends TableReport
{
    protected static bool $costCenterFilter = false;
    protected static ?string $reportPermission = Perm::INVOICES_VIEW;

    #[Url] public ?string $party = null;

    /** 'sale' or 'purchase' */
    abstract protected static function side(): string;

    protected static function partyType(): string { return static::side() === 'sale' ? 'customer' : 'supplier'; }
    protected static function partyLabel(): string { return static::side() === 'sale' ? __('Customer') : __('Supplier'); }
    protected static function allLabel(): string { return static::side() === 'sale' ? __('All customers') : __('All suppliers'); }

    public function mount(): void
    {
        $this->from ??= $this->fiscalStart();
        $this->to ??= $this->fiscalTo();
        parent::mount();
    }

    protected function formState(): array { return parent::formState() + ['party' => $this->party]; }

    protected function filterFields(): array
    {
        return array_merge([
            Forms\Components\Select::make('party')->label(static::partyLabel())->searchable()->live()->placeholder(static::allLabel())
                ->options(fn () => Party::where('company_id', $this->company()->id)->where('type', static::partyType())->orderBy('code')->get()->mapWithKeys(fn ($p) => [$p->id => $p->label])->all()),
        ], parent::filterFields());
    }

    /** @return \Illuminate\Support\Collection<int, Invoice> */
    public function invoices()
    {
        $side = static::side();

        return Invoice::query()->with('party')
            ->where('company_id', $this->company()->id)->where('status', 'posted')->whereIn('kind', [$side, $side.'_return'])
            ->when($this->from, fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($this->to, fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->when($this->branch, fn ($q, $b) => $q->where('branch_id', $b))
            ->when($this->party, fn ($q, $p) => $q->whereIn('party_id', Party::find($p)?->familyIds() ?? [$p]))
            ->orderBy('date')->orderBy('number')->get();
    }

    /** Amounts in AED fils, negative for returns. */
    public static function amounts(Invoice $inv): array
    {
        $sign = str_ends_with($inv->kind, '_return') ? -1 : 1;
        $fx = (float) ($inv->fx_rate ?: 1);
        $net = $sign * (int) round(Money::toCents($inv->subtotal) * $fx);
        $vat = $sign * (int) round(Money::toCents($inv->tax_total) * $fx);

        return [$net, $vat, $net + $vat];
    }

    public function tables(): array
    {
        $resource = static::side() === 'sale' ? \App\Filament\Admin\Resources\SalesInvoiceResource::class : \App\Filament\Admin\Resources\PurchaseInvoiceResource::class;
        $purchase = static::side() === 'purchase';
        $detail = $summary = [];
        $tot = [0, 0, 0];
        foreach ($this->invoices() as $inv) {
            [$net, $vat, $gross] = static::amounts($inv);
            $party = $inv->party?->label ?? '';
            $detail[] = ['cells' => [
                $inv->date->toDateString(),
                ['t' => $inv->number, 'url' => $resource::getUrl('view', ['record' => $inv])],
                __(Invoice::KINDS[$inv->kind]),
                $party,
                ...($purchase ? [$inv->supplier_invoice_number ?? ''] : []),
                $net, $vat, $gross,
            ]];
            $k = (int) $inv->party_id;
            $summary[$k] ??= ['party' => $party, 'trn' => $inv->party?->trn ?? '', 'count' => 0, 'net' => 0, 'vat' => 0, 'gross' => 0];
            $summary[$k]['count']++;
            $summary[$k]['net'] += $net;
            $summary[$k]['vat'] += $vat;
            $summary[$k]['gross'] += $gross;
            $tot = [$tot[0] + $net, $tot[1] + $vat, $tot[2] + $gross];
        }
        usort($summary, fn ($a, $b) => $a['party'] <=> $b['party']);
        $sumRows = array_map(fn ($s) => ['cells' => [$s['party'], $s['trn'], ['t' => (string) $s['count'], 'n' => true], $s['net'], $s['vat'], $s['gross']]], $summary);
        $empty = ! $purchase ? __('No sales in this period.') : __('No purchases in this period.');
        if ($sumRows) {
            $sumRows[] = ['cells' => [__('Total'), '', ['t' => (string) count($detail), 'n' => true], ...$tot], 'class' => 'total'];
            $detail[] = ['cells' => [__('Total'), '', '', '', ...($purchase ? [''] : []), ...$tot], 'class' => 'total'];
        }
        $amountHeads = [__('Amount before VAT'), __('VAT amount'), __('Total after VAT')];
        $detailHeads = [__('Date'), __('Number'), __('Document'), static::partyLabel(), ...($purchase ? [__('Supplier invoice no.')] : [])];

        return [
            ['title' => $purchase ? __('Summary by supplier') : __('Summary by customer'),
                'headers' => [static::partyLabel(), __('TRN'), __('Invoice count'), ...$amountHeads], 'rows' => $sumRows, 'empty' => $empty],
            ['title' => __('Details'), 'headers' => [...$detailHeads, ...$amountHeads], 'rows' => $detail, 'empty' => $empty],
        ];
    }

    public function chartData(): ?array
    {
        $sum = [];
        foreach ($this->invoices() as $inv) {
            $k = $inv->party?->label ?? '';
            $sum[$k] = ($sum[$k] ?? 0) + static::amounts($inv)[0];
        }

        return static::rankingChart(__('Top 10 by amount before VAT'), __('Before VAT'), array_map(fn ($k, $v) => [$k, $v / 100], array_keys($sum), $sum));
    }
}
