<?php

namespace Tests\Feature\Accounting;

use App\Exceptions\AccountingException;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Party;
use App\Models\StockDocument;
use App\Models\StockLevel;
use App\Models\StockLot;
use App\Models\Warehouse;
use App\Services\Accounting\InventoryService;
use App\Services\Accounting\InvoiceService;
use App\Services\Accounting\PartyService;
use App\Services\Accounting\ReportService;
use App\Services\Accounting\StockAlerts;
use App\Support\CostLabel;
use App\Support\Money;

/** Lots and expiry (FEFO), processing loss, disassembly / production, reorder levels, reviewed counts. */
class AdvancedInventoryTest extends AccountingTestCase
{
    private function branchId(): int { return $this->company->branches()->orderBy('id')->first()->id; }
    private function wh(): Warehouse { return Warehouse::where('company_id', $this->company->id)->orderBy('id')->first(); }
    private function inv(): InventoryService { return app(InventoryService::class); }
    private function invoices(): InvoiceService { return app(InvoiceService::class); }

    private function item(array $a = []): Item
    {
        return Item::create($a + ['company_id' => $this->company->id, 'code' => 'P'.random_int(1000, 99999), 'name_ar' => 'صنف', 'unit' => 'كغ',
            'inventory_account_id' => $this->acc('1146'), 'cogs_account_id' => $this->acc('5111'), 'sales_account_id' => $this->acc('4117'), 'tax_code_id' => $this->tax('SR')]);
    }

    private function party(string $type): Party
    {
        return app(PartyService::class)->create($this->company, ['type' => $type, 'name_ar' => $type.random_int(1, 999), 'payment_terms_days' => 30], $this->accountant);
    }

    private function draftDoc(string $type, array $lines, array $a = []): StockDocument
    {
        return $this->inv()->saveDocument(new StockDocument($a + ['company_id' => $this->company->id, 'branch_id' => $this->branchId(), 'type' => $type, 'date' => '2026-11-10', 'warehouse_id' => $this->wh()->id]), $lines, $this->entry);
    }

    private function doc(string $type, array $lines, array $a = []): StockDocument
    {
        return $this->inv()->postDocument($this->draftDoc($type, $lines, $a), $this->accountant);
    }

    private function bill(Party $s, array $lines, string $date = '2026-11-04'): Invoice
    {
        return $this->invoices()->post($this->invoices()->saveDraft(new Invoice(['company_id' => $this->company->id, 'branch_id' => $this->branchId(), 'kind' => 'purchase', 'payment' => 'credit', 'party_id' => $s->id, 'date' => $date, 'supplier_invoice_number' => 'B'.random_int(1, 99999)]), $lines, $this->entry), $this->accountant);
    }

    private function sale(Party $c, array $lines, string $date = '2026-11-12'): Invoice
    {
        return $this->invoices()->post($this->invoices()->saveDraft(new Invoice(['company_id' => $this->company->id, 'branch_id' => $this->branchId(), 'kind' => 'sale', 'payment' => 'credit', 'party_id' => $c->id, 'date' => $date]), $lines, $this->entry), $this->accountant);
    }

    private function glMatchesStock(): void
    {
        $tb = app(ReportService::class)->sums($this->company, null, '2026-12-31');
        $gl = ($tb[$this->acc('1146')]['d'] ?? 0) - ($tb[$this->acc('1146')]['c'] ?? 0);
        $stock = Item::where('company_id', $this->company->id)->get()->sum(fn ($i) => Money::toCents($i->stock_value));
        $this->assertSame($stock, $gl, 'inventory account equals the stock ledger');
    }

    public function test_lots_with_production_and_expiry_dates_fefo_and_alerts(): void
    {
        $item = $this->item(['track_lots' => true, 'shelf_life_days' => 30, 'expiry_alert_days' => 5]);
        $supplier = $this->party('supplier');
        $this->bill($supplier, [['item_id' => $item->id, 'quantity' => '40', 'unit_price' => '10', 'lot_no' => 'A-1', 'production_date' => '2026-11-01', 'expiry_date' => '2026-11-20']]);
        $this->bill($supplier, [['item_id' => $item->id, 'quantity' => '60', 'unit_price' => '10', 'lot_no' => 'B-1', 'production_date' => '2026-11-03']]);

        $a = StockLot::where('lot_no', 'A-1')->firstOrFail();
        $b = StockLot::where('lot_no', 'B-1')->firstOrFail();
        $this->assertSame('2026-12-03', $b->expiry_date->toDateString(), 'expiry from the shelf life');
        $this->assertSame($supplier->id, $a->party_id);

        // a sale takes the lot that expires first, then the next one
        $this->sale($this->party('customer'), [['item_id' => $item->id, 'quantity' => '50', 'unit_price' => '15']]);
        $this->assertSame(0.0, (float) $a->qtyIn());
        $this->assertSame(50.0, (float) $b->qtyIn());
        $this->assertSame('500.00', $item->fresh()->stock_value);

        // alerts: B expires on 2026-12-03, within 5 days of 2026-11-30
        $alerts = app(StockAlerts::class);
        $this->assertSame('near', $alerts->lots($this->company, '2026-11-30', state: 'alert')->first()['state']);
        $this->assertCount(0, $alerts->lots($this->company, '2026-11-20', state: 'alert'));
        $this->assertSame('expired', $alerts->lots($this->company, '2026-12-04')->first()['state']);

        // an expired lot is not sold
        $this->expectException(AccountingException::class);
        $this->sale($this->party('customer'), [['item_id' => $item->id, 'quantity' => '5', 'unit_price' => '15']], '2026-12-05');
    }

    public function test_chosen_lot_is_issued_and_transfer_keeps_the_lot(): void
    {
        $item = $this->item(['track_lots' => true]);
        $wh2 = Warehouse::create(['company_id' => $this->company->id, 'code' => 'W2', 'name_ar' => 'مستودع 2']);
        $this->doc('opening', [
            ['item_id' => $item->id, 'quantity' => '10', 'unit_cost' => '5', 'lot_no' => 'L1', 'expiry_date' => '2026-12-01'],
            ['item_id' => $item->id, 'quantity' => '10', 'unit_cost' => '5', 'lot_no' => 'L2', 'expiry_date' => '2027-01-01'],
        ], ['counter_account_id' => $this->acc('3111'), 'date' => '2026-11-01']);
        $l2 = StockLot::where('lot_no', 'L2')->first();
        $this->doc('transfer', [['item_id' => $item->id, 'quantity' => '4', 'lot_id' => $l2->id]], ['to_warehouse_id' => $wh2->id]);
        $this->assertSame(4.0, (float) $l2->qtyIn($wh2->id));
        $this->assertSame(6.0, (float) $l2->qtyIn($this->wh()->id));
        $this->assertSame([$l2->id => true], array_map(fn () => true, StockAlerts::lotOptions($item->fresh(), $wh2->id)));
    }

    public function test_processing_loss_absorbed_or_expensed(): void
    {
        $item = $this->item(['track_lots' => true]);
        $this->bill($this->party('supplier'), [['item_id' => $item->id, 'quantity' => '100', 'unit_price' => '20', 'lot_no' => 'R-100']]);
        $lot = StockLot::where('lot_no', 'R-100')->first();

        // received 100, 82 left after processing: loss 18 (18%), the 82 carry the whole 2,000
        $d = $this->doc('processing', [['item_id' => $item->id, 'lot_id' => $lot->id, 'input_quantity' => '100', 'quantity' => '82']], ['loss_treatment' => 'absorb']);
        $this->assertNull($d->journal_entry_id);
        $item->refresh();
        $this->assertSame('82.000', $item->qty_on_hand);
        $this->assertSame('2000.00', $item->stock_value);
        $row = app(StockAlerts::class)->lots($this->company)->first();
        $this->assertSame(100000, $row['received']);
        $this->assertSame(18000, $row['loss']);
        $this->assertSame(18.0, $row['loss_pct']);
        $this->assertSame(82000, $row['qty']);

        // expensed: 2 of the 82 lost at average cost go to the variance account
        $avg = (float) $item->avg_cost;
        $d = $this->doc('processing', [['item_id' => $item->id, 'input_quantity' => '82', 'quantity' => '80']], ['loss_treatment' => 'expense']);
        $lines = $d->journalEntry->lines->keyBy(fn ($l) => $l->account->code);
        $this->assertSame(number_format(round(2 * $avg, 2), 2, '.', ''), $lines['5130']->debit);
        $this->glMatchesStock();

        $this->expectException(AccountingException::class); // after cannot exceed before
        $this->draftDoc('processing', [['item_id' => $item->id, 'input_quantity' => '5', 'quantity' => '6']]);
    }

    public function test_disassembly_into_several_products_with_cost_per_product(): void
    {
        $whole = $this->item(['name_ar' => 'صنف رئيسي', 'track_lots' => true]);
        $partA = $this->item(['name_ar' => 'ناتج أ', 'sale_price' => '40', 'track_lots' => true]);
        $partB = $this->item(['name_ar' => 'ناتج ب', 'sale_price' => '20']);
        $this->bill($this->party('supplier'), [['item_id' => $whole->id, 'quantity' => '100', 'unit_price' => '20', 'lot_no' => 'S-7', 'expiry_date' => '2026-11-25']]);

        // 100 kg (2,000) + 100 additional cost → A 50 kg, B 30 kg, 20 kg loss; shared by sales value 2,000 : 600
        $d = $this->doc('production', [
            ['role' => 'input', 'item_id' => $whole->id, 'quantity' => '100'],
            ['role' => 'output', 'item_id' => $partA->id, 'quantity' => '50'],
            ['role' => 'output', 'item_id' => $partB->id, 'quantity' => '30'],
        ], ['allocation' => 'value', 'amount' => '100', 'counter_account_id' => $this->acc('2121')]);

        $this->assertSame('0.000', $whole->fresh()->qty_on_hand);
        $this->assertSame('1615.38', $partA->fresh()->stock_value);
        $this->assertSame('484.62', $partB->fresh()->stock_value);
        $out = $d->fresh('lines')->lines->where('role', 'output')->values();
        $this->assertSame('32.307600', $out[0]->unit_cost, 'cost per kg of product A');
        $lotA = StockLot::where('item_id', $partA->id)->first();
        $this->assertSame('S-7', $lotA->lot_no, 'traceable to the source lot');
        $this->assertSame('2026-11-25', $lotA->expiry_date->toDateString(), 'keeps the source expiry');
        $this->assertSame($d->journalEntry->lines->sum(fn ($l) => Money::toCents($l->debit)), $d->journalEntry->lines->sum(fn ($l) => Money::toCents($l->credit)));
        $this->glMatchesStock();

        // manual cost shares must add up to 100%
        $this->expectException(AccountingException::class);
        $this->draftDoc('production', [
            ['role' => 'input', 'item_id' => $partA->id, 'quantity' => '1'],
            ['role' => 'output', 'item_id' => $partB->id, 'quantity' => '1', 'cost_share' => '60'],
        ]);
    }

    public function test_manual_cost_shares(): void
    {
        $whole = $this->item();
        $a = $this->item();
        $b = $this->item();
        $this->doc('opening', [['item_id' => $whole->id, 'quantity' => '10', 'unit_cost' => '100']], ['counter_account_id' => $this->acc('3111'), 'date' => '2026-11-01']);
        $this->doc('production', [
            ['role' => 'input', 'item_id' => $whole->id, 'quantity' => '10'],
            ['role' => 'output', 'item_id' => $a->id, 'quantity' => '4', 'cost_share' => '70'],
            ['role' => 'output', 'item_id' => $b->id, 'quantity' => '5', 'cost_share' => '30'],
        ]);
        $this->assertSame('700.00', $a->fresh()->stock_value);
        $this->assertSame('300.00', $b->fresh()->stock_value);
    }

    public function test_minimum_level_shortage_and_suggested_order(): void
    {
        $item = $this->item(['purchase_unit' => 'كرتون']);
        $item->units()->create(['name' => 'كرتون', 'factor' => 10]);
        $other = $this->item();
        StockLevel::create(['company_id' => $this->company->id, 'item_id' => $item->id, 'warehouse_id' => $this->wh()->id, 'min_qty' => 10, 'max_qty' => 50]);
        StockLevel::create(['company_id' => $this->company->id, 'item_id' => $other->id, 'warehouse_id' => null, 'min_qty' => 5]);
        $supplier = $this->party('supplier');
        $this->bill($supplier, [['item_id' => $item->id, 'quantity' => '8', 'unit' => $item->unit, 'unit_price' => '3']]);
        $this->bill($supplier, [['item_id' => $other->id, 'quantity' => '9', 'unit_price' => '3']]);

        $rows = app(StockAlerts::class)->shortages($this->company->fresh());
        $this->assertCount(1, $rows, 'only the item below its minimum');
        $r = $rows->first();
        $this->assertSame($item->id, $r['item']->id);
        $this->assertSame(8000, $r['on_hand']);
        $this->assertSame(2000, $r['shortage']);
        $this->assertSame(5, $r['order_units'], '42 kg up to the maximum = 5 cartons');
        $this->assertSame('كرتون', $r['order_unit']);
        $this->assertSame($supplier->id, $r['last_party_id']);
    }

    public function test_count_is_reviewed_and_approved_before_posting(): void
    {
        $item = $this->item();
        $lotItem = $this->item(['track_lots' => true]);
        $this->doc('opening', [
            ['item_id' => $item->id, 'quantity' => '60', 'unit_cost' => '20'],
            ['item_id' => $lotItem->id, 'quantity' => '5', 'unit_cost' => '10', 'lot_no' => 'K1'],
        ], ['counter_account_id' => $this->acc('3111'), 'date' => '2026-11-01']);

        $d = $this->draftDoc('count', [['item_id' => $item->id, 'quantity' => '58']]);
        $this->assertSame(1, $this->inv()->fillCount($d->fresh('lines'), $this->entry), 'adds the lot of the other item');

        try {
            $this->inv()->postDocument($d, $this->accountant);
            $this->fail('a count is approved only after review');
        } catch (AccountingException) {
        }
        $d = $this->inv()->submitCount($d, $this->entry);
        $this->assertSame('review', $d->status);
        $line = $d->fresh('lines')->lines->firstWhere('item_id', $item->id);
        $this->assertSame('60.000', $line->system_quantity);
        $this->assertSame('-40.00', $line->value);

        // stock moved after the review: approval is refused until the differences are computed again
        $this->sale($this->party('customer'), [['item_id' => $item->id, 'quantity' => '1', 'unit_price' => '30']]);
        try {
            $this->inv()->postDocument($d, $this->accountant);
            $this->fail('stale differences');
        } catch (AccountingException) {
        }
        $d = $this->inv()->countBackToDraft($d, $this->entry);
        $this->assertSame('draft', $d->status);
        $d = $this->inv()->submitCount($d, $this->entry);
        $d = $this->inv()->postDocument($d, $this->accountant);
        $this->assertSame('posted', $d->status);
        $this->assertSame('58.000', $item->fresh()->qty_on_hand);
        $lines = $d->journalEntry->lines->keyBy(fn ($l) => $l->account->code);
        $this->assertSame('20.00', $lines['5130']->debit, '1 kg shortage at 20');
        $this->glMatchesStock();
    }

    public function test_cost_is_shown_with_currency_and_unit(): void
    {
        $item = $this->item(['unit' => 'كغ']);
        $this->doc('opening', [['item_id' => $item->id, 'quantity' => '2', 'unit_cost' => '550']], ['counter_account_id' => $this->acc('3111'), 'date' => '2026-11-01']);
        app()->setLocale('en');
        $this->assertSame('550.0000 AED/kg', $item->fresh()->costLabel());
        $this->assertStringContainsString('Weighted average', CostLabel::method($this->company));
    }

    public function test_item_card_sets_purchase_and_sale_units_with_conversion_factor(): void
    {
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $page = \Livewire\Livewire::test(\App\Filament\Admin\Resources\ItemResource\Pages\CreateItem::class)
            ->fillForm(['code' => 'X1', 'name_ar' => 'صنف تحويل', 'type' => 'stock', 'unit' => 'كغ', 'sales_account_id' => $this->acc('4117')])
            ->set('data.purchase_unit', 'كرتون')->set('data.purchase_factor', '12')
            ->set('data.sale_unit', 'علبة')->set('data.sale_factor', '0.5');
        $this->assertSame('24', (string) $page->get('data.purchase_to_sale'), '1 carton = 24 boxes');
        $page->set('data.purchase_to_sale', '20'); // edit the conversion directly: 1 carton = 20 boxes = 10 kg
        $page->call('create')->assertHasNoFormErrors();

        $item = Item::where('code', 'X1')->firstOrFail()->load('units');
        $this->assertSame('10.000000', (string) $item->units->firstWhere('name', 'كرتون')->factor);
        $this->assertSame('0.500000', (string) $item->units->firstWhere('name', 'علبة')->factor);
        $this->assertSame('1 كرتون = 20 علبة · 1 علبة = 0.5 كغ', $item->conversionText());

        \Livewire\Livewire::test(\App\Filament\Admin\Resources\ItemResource\Pages\EditItem::class, ['record' => $item->getRouteKey()])
            ->assertSet('data.purchase_factor', '10')->assertSet('data.sale_factor', '0.5')->assertSet('data.purchase_to_sale', '20');
        $item->forceFill(['track_lots' => true, 'validity_start_date' => '2026-12-01', 'validity_end_date' => '2026-12-11'])->save();
        \Livewire\Livewire::test(\App\Filament\Admin\Resources\ItemResource\Pages\EditItem::class, ['record' => $item->getRouteKey()])
            ->assertSet('data.validity_start_date', fn ($v) => str_starts_with((string) $v, '2026-12-01'))->assertSet('data.validity_end_date', fn ($v) => str_starts_with((string) $v, '2026-12-11'));
    }

    public function test_item_validity_dates_are_the_default_for_lots_received_without_dates(): void
    {
        $item = $this->item(['track_lots' => true, 'shelf_life_days' => 30, 'validity_start_date' => '2026-11-02', 'validity_end_date' => '2026-11-22']);
        $this->bill($this->party('supplier'), [['item_id' => $item->id, 'quantity' => '5', 'unit_price' => '10']]);
        $lot = StockLot::where('item_id', $item->id)->firstOrFail();
        $this->assertSame('2026-11-02', $lot->production_date->toDateString());
        $this->assertSame('2026-11-22', $lot->expiry_date->toDateString());
    }
}
