<?php

namespace Tests\Feature\Accounting;

use App\Exceptions\AccountingException;
use App\Models\Voucher;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Party;
use App\Models\StockDocument;
use App\Models\Transfer;
use App\Models\Warehouse;
use App\Services\Accounting\AssetService;
use App\Services\Accounting\BankingService;
use App\Services\Accounting\InventoryService;
use App\Services\Accounting\InvoiceService;
use App\Services\Accounting\PartyService;
use App\Services\Accounting\ReportService;
use App\Support\Money;

/** Phase 3: banks & cheques, reconciliation, inventory, assets, cost centers, currencies, cash flow. */
class Phase3Test extends AccountingTestCase
{
    private function branchId(): int { return $this->company->branches()->orderBy('id')->first()->id; }
    private function wh(): Warehouse { return Warehouse::where('company_id', $this->company->id)->orderBy('id')->first(); }
    private function inv(): InventoryService { return app(InventoryService::class); }
    private function invoices(): InvoiceService { return app(InvoiceService::class); }

    private function item(array $a = []): Item
    {
        return Item::create($a + ['company_id' => $this->company->id, 'code' => 'P'.random_int(1000, 9999), 'name_ar' => 'لحم غنم', 'unit' => 'كغ',
            'inventory_account_id' => $this->acc('1146'), 'cogs_account_id' => $this->acc('5111'), 'sales_account_id' => $this->acc('4117'), 'tax_code_id' => $this->tax('SR')]);
    }

    private function party(string $type): Party
    {
        return app(PartyService::class)->create($this->company, ['type' => $type, 'name_ar' => $type, 'payment_terms_days' => 30], $this->accountant);
    }

    private function doc(string $type, array $lines, array $a = []): StockDocument
    {
        $d = $this->inv()->saveDocument(new StockDocument($a + ['company_id' => $this->company->id, 'branch_id' => $this->branchId(), 'type' => $type, 'date' => '2026-11-03', 'warehouse_id' => $this->wh()->id]), $lines, $this->entry);
        if ($type === 'count') {
            $d = $this->inv()->submitCount($d, $this->entry);
        }

        return $this->inv()->postDocument($d, $this->accountant);
    }

    private function bill(Party $s, array $lines, array $a = []): Invoice
    {
        return $this->invoices()->post($this->invoices()->saveDraft(new Invoice($a + ['company_id' => $this->company->id, 'branch_id' => $this->branchId(), 'kind' => 'purchase', 'payment' => 'credit', 'party_id' => $s->id, 'date' => '2026-11-04', 'supplier_invoice_number' => 'B'.random_int(1, 99999)]), $lines, $this->entry), $this->accountant);
    }

    private function sale(Party $c, array $lines, array $a = []): Invoice
    {
        return $this->invoices()->post($this->invoices()->saveDraft(new Invoice($a + ['company_id' => $this->company->id, 'branch_id' => $this->branchId(), 'kind' => 'sale', 'payment' => 'credit', 'party_id' => $c->id, 'date' => '2026-11-06']), $lines, $this->entry), $this->accountant);
    }

    public function test_item_bought_by_carton_and_sold_by_kg(): void
    {
        $item = $this->item();
        $item->units()->create(['name' => 'كرتون', 'factor' => 10]);
        $item->forceFill(['purchase_unit' => 'كرتون', 'sale_unit' => $item->unit, 'sale_price' => '30'])->save();
        $item->refresh();
        $this->assertSame('كرتون', $item->defaultUnit(false));
        $this->assertSame($item->unit, $item->defaultUnit(true));
        $this->assertSame(300.0, $item->salePriceFor('كرتون'));
        $this->assertSame(30.0, $item->salePriceFor($item->unit));

        // 5 cartons bought = 50 kg in stock; selling 12 kg leaves 38 kg.
        $this->bill($this->party('supplier'), [['item_id' => $item->id, 'quantity' => '5', 'unit' => 'كرتون', 'unit_price' => '200', 'tax_code_id' => $this->tax('SR')]]);
        $this->assertSame('50.000', $item->fresh()->qty_on_hand);
        $this->assertSame('20.000000', $item->fresh()->avg_cost);
        $this->sale($this->party('customer'), [['item_id' => $item->id, 'quantity' => '12', 'unit' => $item->unit, 'unit_price' => '30']]);
        $this->assertSame('38.000', $item->fresh()->qty_on_hand);

        // A unit removed from the card falls back to the base unit.
        $item->forceFill(['purchase_unit' => 'صندوق'])->save();
        $this->assertSame($item->unit, $item->fresh()->defaultUnit(false));
    }

    public function test_weighted_average_cost_and_sale_posts_cogs(): void
    {
        $item = $this->item();
        $this->doc('opening', [['item_id' => $item->id, 'quantity' => '100', 'unit_cost' => '20']], ['counter_account_id' => $this->acc('3111')]);
        $this->bill($this->party('supplier'), [['item_id' => $item->id, 'quantity' => '50', 'unit_price' => '26', 'tax_code_id' => $this->tax('SR')]]);
        $item->refresh();
        $this->assertSame('150.000', $item->qty_on_hand);
        $this->assertSame('22.000000', $item->avg_cost); // (2000 + 1300) / 150
        $this->assertSame('3300.00', $item->stock_value);
        $sb = collect(app(ReportService::class)->stockBalances($this->company, '2026-11-30')['rows'])->firstWhere('item_id', $item->id);
        $this->assertSame(2200.0, (float) $sb['avg'], 'stock balances: 22.00 AED per unit, in fils');

        $sale = $this->sale($this->party('customer'), [['item_id' => $item->id, 'quantity' => '30', 'unit_price' => '40']]);
        $lines = $sale->journalEntry->lines->keyBy(fn ($l) => $l->account->code);
        $this->assertSame('660.00', $lines['5111']->debit, 'COGS 30 × 22');
        $this->assertSame('660.00', $lines['1146']->credit);
        $this->assertSame('1200.00', $lines['4117']->credit);
        $this->assertSame('120.000', $item->fresh()->qty_on_hand);

        // the inventory account equals the stock ledger
        $tb = app(ReportService::class)->sums($this->company, null, '2026-11-30');
        $gl = ($tb[$this->acc('1146')]['d'] ?? 0) - ($tb[$this->acc('1146')]['c'] ?? 0);
        $this->assertSame(Money::toCents($item->fresh()->stock_value), $gl);

        // cancelling the sale puts the stock back at the same cost
        $this->invoices()->cancel($sale, $this->chief, 'test');
        $this->assertSame('150.000', $item->fresh()->qty_on_hand);
        $this->assertSame('3300.00', $item->fresh()->stock_value);
    }

    public function test_editing_a_posted_sale_rebuilds_its_stock_and_cost(): void
    {
        $item = $this->item();
        $this->doc('opening', [['item_id' => $item->id, 'quantity' => '100', 'unit_cost' => '20']], ['counter_account_id' => $this->acc('3111')]);
        $sale = $this->sale($this->party('customer'), [['item_id' => $item->id, 'quantity' => '30', 'unit_price' => '40']]);
        $this->assertSame('70.000', $item->fresh()->qty_on_hand);

        $sale = $this->invoices()->amend($sale, [['item_id' => $item->id, 'quantity' => '10', 'unit_price' => '40']], $this->accountant);
        $sale = $this->invoices()->amend($sale, [['item_id' => $item->id, 'quantity' => '12', 'unit_price' => '40']], $this->accountant);
        $item->refresh();
        $this->assertSame('88.000', $item->qty_on_hand);
        $this->assertSame('1760.00', $item->stock_value);
        $lines = $sale->journalEntry->lines->keyBy(fn ($l) => $l->account->code);
        $this->assertSame('240.00', $lines['5111']->debit, 'COGS 12 × 20');
        $this->assertSame('480.00', $lines['4117']->credit);
        $tb = app(ReportService::class)->sums($this->company, null, '2026-11-30');
        $this->assertSame(Money::toCents($item->stock_value), ($tb[$this->acc('1146')]['d'] ?? 0) - ($tb[$this->acc('1146')]['c'] ?? 0));

        // cancelling after an edit still puts back exactly what is out
        $this->invoices()->cancel($sale, $this->chief, 'test');
        $this->assertSame('100.000', $item->fresh()->qty_on_hand);
        $this->assertSame('2000.00', $item->fresh()->stock_value);
    }

    public function test_negative_stock_is_blocked_unless_allowed(): void
    {
        $item = $this->item();
        try {
            $this->sale($this->party('customer'), [['item_id' => $item->id, 'quantity' => '1', 'unit_price' => '10']]);
            $this->fail('negative stock allowed');
        } catch (AccountingException) {
        }
        $this->company->update(['allow_negative_stock' => true]);
        $this->assertSame('posted', $this->sale($this->party('customer'), [['item_id' => $item->id, 'quantity' => '1', 'unit_price' => '10']])->status);
    }

    public function test_item_movement_by_customer_filters_and_defaults_to_all(): void
    {
        $a = $this->item();
        $b = $this->item(['name_ar' => 'لحم بقر']);
        $this->doc('opening', [['item_id' => $a->id, 'quantity' => '100', 'unit_cost' => '20'], ['item_id' => $b->id, 'quantity' => '100', 'unit_cost' => '30']], ['counter_account_id' => $this->acc('3111')]);
        $c1 = $this->party('customer');
        $c2 = $this->party('customer');
        $this->sale($c1, [['item_id' => $a->id, 'quantity' => '10', 'unit_price' => '40'], ['item_id' => $b->id, 'quantity' => '5', 'unit_price' => '60']]);
        $this->sale($c2, [['item_id' => $a->id, 'quantity' => '3', 'unit_price' => '50']]);

        \Filament\Facades\Filament::setTenant($this->company);
        $page = new \App\Filament\Admin\Pages\ItemSalesByCustomer;
        $page->from = '2026-11-01';
        $page->to = '2026-11-30';
        $this->assertCount(4, $page->tables()[1]['rows']); // nothing chosen: all customers, all items (+ total)

        $page->customer = (string) $c1->id;
        $this->assertCount(3, $page->tables()[1]['rows']);
        $page->item = (string) $a->id;
        $rows = $page->tables()[1]['rows'];
        $this->assertCount(2, $rows);
        $this->assertSame(40000, $rows[0]['cells'][8]);

        $page->customer = null; // item A for all customers
        $sum = $page->tables()[0]['rows'];
        $this->assertCount(3, $sum); // two customers + total
        $this->assertSame(['q' => 13000], end($sum)['cells'][3]);
        $this->assertSame(55000, end($sum)['cells'][6]);
    }

    public function test_item_movement_by_customer_chosen_columns(): void
    {
        $a = $this->item();
        $this->doc('opening', [['item_id' => $a->id, 'quantity' => '100', 'unit_cost' => '20']], ['counter_account_id' => $this->acc('3111')]);
        $c1 = $this->party('customer');
        $this->sale($c1, [['item_id' => $a->id, 'quantity' => '10', 'unit_price' => '40', 'description' => 'ذبيحة كاملة']]);

        \Filament\Facades\Filament::setTenant($this->company);
        $page = new \App\Filament\Admin\Pages\ItemSalesByCustomer;
        $page->from = '2026-11-01';
        $page->to = '2026-11-30';
        $page->cols = ['total', 'description', 'warehouse', 'net', 'vat', 'number']; // order follows the fixed layout
        [$sum, $det] = $page->tables();
        $this->assertSame([__('Number'), __('Description'), __('Warehouse'), __('Net amount'), __('VAT'), __('Total incl. VAT')], $det['headers']);
        $cells = $det['rows'][0]['cells'];
        $this->assertSame('ذبيحة كاملة', $cells[1]);
        $this->assertNotSame('', $cells[2]);
        $this->assertSame([40000, 2000, 42000], array_slice($cells, 3));
        $this->assertSame([__('Total'), '', '', 40000, 2000, 42000], end($det['rows'])['cells']);
        $this->assertSame([__('Net amount'), __('VAT'), __('Total incl. VAT')], array_slice($sum['headers'], 6));

        $page->cols = []; // nothing chosen: default layout
        $this->assertCount(9, $page->tables()[1]['headers']);
    }

    public function test_dashboard_party_balances_tabs(): void
    {
        $item = $this->item();
        $this->doc('opening', [['item_id' => $item->id, 'quantity' => '100', 'unit_cost' => '20']], ['counter_account_id' => $this->acc('3111')]);
        $c1 = $this->party('customer');
        $c2 = $this->party('customer');
        $this->party('customer'); // no movement: not listed
        $s = $this->party('supplier');
        $this->sale($c1, [['item_id' => $item->id, 'quantity' => '10', 'unit_price' => '100']]); // 1,000 + VAT 50
        $this->sale($c2, [['item_id' => $item->id, 'quantity' => '40', 'unit_price' => '100']]);
        $this->bill($s, [['item_id' => $item->id, 'quantity' => '10', 'unit_price' => '20']]);

        \Filament\Facades\Filament::setTenant($this->company);
        $w = new \App\Filament\Admin\Widgets\PartyBalances;
        $cust = $w->balances('customer');
        $this->assertSame([420000, 105000], array_column($cust['rows'], 'balance'));
        $this->assertSame(525000, $cust['total']);
        $this->assertSame(21000, $w->balances('supplier')['total']); // shown positive: we owe it
    }

    public function test_dashboard_due_transactions(): void
    {
        $this->postedOpening();
        $c = $this->party('customer');
        $sale = $this->sale($c, [['account_id' => $this->acc('4111'), 'description' => 'x', 'quantity' => '1', 'unit_price' => '1000']], ['due_date' => now()->subDays(5)->toDateString()]);
        $v = $this->invoices()->registerPayment($sale, ['date' => now()->toDateString(), 'cash_account_id' => $this->acc('1121'), 'amount' => '300', 'payment_method' => 'cheque', 'cheque_number' => '9'], $this->entry, $this->vouchers());
        $v->forceFill(['cheque_due_date' => now()->subDay()->toDateString()])->saveQuietly();
        $this->vouchers()->post($v->fresh(), $this->accountant);
        $later = $this->vouchers()->post($this->voucher(['type' => 'payment', 'cash_account_id' => $this->acc('1121'), 'counter_account_id' => $this->acc('6220'), 'amount' => '200',
            'payment_method' => 'cheque', 'cheque_number' => '10', 'cheque_due_date' => now()->addMonth()->toDateString()]), $this->accountant);
        $this->assertSame('issued', $later->cheque_status);

        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $stats = (fn () => $this->getStats())->call(new \App\Filament\Admin\Widgets\DueTransactions);
        $this->assertSame(['750.00', '300.00', '0.00'], array_map(fn ($s) => (string) $s->getValue(), $stats), 'open 1,050 − 300; one received cheque due; the issued one is next month');
        $this->get(\App\Filament\Admin\Resources\ChequeResource::getUrl('index', ['tenant' => $this->company, 'activeTab' => 'due_received']))->assertOk()->assertSee('9');
    }

    public function test_send_invoice_by_email_and_whatsapp_with_signed_link(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $item = $this->item();
        $this->doc('opening', [['item_id' => $item->id, 'quantity' => '10', 'unit_cost' => '20']], ['counter_account_id' => $this->acc('3111')]);
        $c = $this->party('customer');
        $inv = $this->sale($c, [['item_id' => $item->id, 'quantity' => '1', 'unit_price' => '100']]);
        $svc = app(\App\Services\Accounting\InvoiceSharing::class);

        $this->actingAs($this->accountant);
        $svc->email($inv, 'buyer@example.com', null, $svc->defaultMessage($inv));
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\InvoiceMail::class, fn ($m) => $m->hasTo('buyer@example.com') && str_contains($m->link, '/i/'.$inv->id));
        $this->assertSame(1, \App\Models\AuditLog::where('action', 'emailed')->where('auditable_id', $inv->id)->count());

        $url = $svc->whatsappUrl($inv, '050 123 4567', 'مرحبا');
        $this->assertStringStartsWith('https://wa.me/971501234567?text=', $url);
        $this->assertSame('971501234567', $svc::normalizePhone('+971 50 123 4567'));
        $this->assertSame('971501234567', $svc::normalizePhone('00971501234567'));

        auth()->logout();
        $this->get($svc->link($inv))->assertOk()->assertSee($inv->number);   // customer opens the link without logging in
        $this->get('/i/'.$inv->id)->assertForbidden();                         // unsigned link is refused
    }

    public function test_customer_signs_the_shared_invoice_and_it_prints_in_received_by(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $c = $this->party('customer');
        $inv = $this->invoices()->post($this->invoices()->saveDraft(new Invoice(['company_id' => $this->company->id, 'branch_id' => $this->branchId(), 'kind' => 'sale', 'payment' => 'credit', 'party_id' => $c->id, 'date' => '2026-11-06']),
            [['account_id' => $this->acc('4111'), 'description' => 'لحم', 'quantity' => '1', 'unit_price' => '100', 'tax_code_id' => $this->tax('SR')]], $this->entry), $this->accountant);
        $page = $this->get(app(\App\Services\Accounting\InvoiceSharing::class)->link($inv))->assertOk()->assertSee('وقّع هنا لتأكيد الاستلام');
        preg_match('#action="([^"]+/sign[^"]*)"#', $page->getContent(), $m);
        $signUrl = html_entity_decode($m[1]);

        $im = imagecreatetruecolor(60, 20);
        imageline($im, 2, 10, 58, 12, imagecolorallocate($im, 255, 255, 255));
        ob_start();
        imagepng($im);
        $png = 'data:image/png;base64,'.base64_encode(ob_get_clean());

        $this->post('/i/'.$inv->id.'/sign', ['signature' => $png, 'name' => 'أحمد'])->assertForbidden(); // needs the signed address
        $this->post($signUrl, ['signature' => 'data:image/png;base64,xyz', 'name' => 'أحمد'])->assertSessionHas('sign_error');
        $this->post($signUrl, ['signature' => $png, 'name' => 'أحمد'])->assertSessionHas('signed');
        $inv->refresh();
        $this->assertSame('أحمد', $inv->receiver_name);
        $this->assertNotNull($inv->receiver_signed_at);
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($inv->receiver_signature_path);
        $this->assertTrue(\App\Models\AuditLog::where('action', 'receiver_signed')->where('auditable_id', $inv->id)->exists());

        // signs only once; the signature shows on the printed copy and the PDF
        $this->post($signUrl, ['signature' => $png, 'name' => 'غيره'])->assertSessionHas('sign_error');
        $this->assertSame('أحمد', $inv->fresh()->receiver_name);
        $this->actingAs($this->accountant)->get(route('invoice.print', $inv))->assertOk()->assertSee('أحمد')->assertSee('data:image/png;base64,', false);
        $this->assertStringStartsWith('%PDF', \App\Services\Documents\InvoiceExport::invoicePdf($inv->fresh(), 'ar'));
    }

    public function test_last_sale_price_is_remembered_per_customer(): void
    {
        $item = $this->item(['sale_price' => '30']);
        $this->doc('opening', [['item_id' => $item->id, 'quantity' => '100', 'unit_cost' => '20']], ['counter_account_id' => $this->acc('3111')]);
        $c1 = $this->party('customer');
        $c2 = $this->party('customer');
        $this->sale($c1, [['item_id' => $item->id, 'quantity' => '5', 'unit_price' => '41']], ['date' => '2026-11-03']);
        $this->sale($c1, [['item_id' => $item->id, 'quantity' => '5', 'unit_price' => '43.5']], ['date' => '2026-11-05']);
        $this->sale($c2, [['item_id' => $item->id, 'quantity' => '5', 'unit_price' => '38']]);

        \Filament\Facades\Filament::setTenant($this->company);
        $r = \App\Filament\Admin\Resources\SalesInvoiceResource::class;
        $this->assertSame(43.5, $r::lastSalePrice($c1->id, $item->id)['price']);
        $this->assertSame('2026-11-05', $r::lastSalePrice($c1->id, $item->id)['date']);
        $this->assertSame(38.0, $r::lastSalePrice($c2->id, $item->id)['price']);
        $this->assertNull($r::lastSalePrice($this->party('customer')->id, $item->id)); // new customer: item list price is used
        $this->assertNull($r::lastSalePrice($c1->id, $item->id, null, 'USD'));
    }

    public function test_periodic_inventory_posts_purchases_and_closing_adjustment(): void
    {
        $this->company->update(['inventory_system' => 'periodic']);
        $this->company->refresh();
        $item = $this->item();
        $this->doc('opening', [['item_id' => $item->id, 'quantity' => '100', 'unit_cost' => '20']], ['counter_account_id' => $this->acc('3111')]); // inventory 2,000
        $bill = $this->bill($this->party('supplier'), [['item_id' => $item->id, 'quantity' => '50', 'unit_price' => '26', 'tax_code_id' => $this->tax('SR')]]);
        $bl = $bill->journalEntry->lines->keyBy(fn ($l) => $l->account->code);
        $this->assertSame('1300.00', $bl['5111']->debit, 'purchase goes to purchases, not inventory');
        $this->assertArrayNotHasKey('1146', $bl->all());

        $sale = $this->sale($this->party('customer'), [['item_id' => $item->id, 'quantity' => '30', 'unit_price' => '40']]);
        $codes = $sale->journalEntry->lines->map(fn ($l) => $l->account->code)->all();
        $this->assertNotContains('1146', $codes, 'no cost-of-sales entry per sale');
        $this->assertSame('120.000', $item->fresh()->qty_on_hand); // quantities still tracked
        $this->assertSame('22.000000', $item->fresh()->avg_cost);

        $r = app(ReportService::class);
        $d = $this->inv()->postClosing($this->company, '2026-11-30', $this->branchId(), $this->accountant);
        $this->assertSame('posted', $d->status);
        $tb = $r->sums($this->company, null, '2026-11-30');
        $this->assertSame(264000, ($tb[$this->acc('1146')]['d'] ?? 0) - ($tb[$this->acc('1146')]['c'] ?? 0), 'closing stock 120 × 22');
        // cost of sales = opening 2,000 + purchases 1,300 − closing 2,640 = 660, same as the perpetual method
        $this->assertSame(66000, ($tb[$this->acc('5111')]['d'] ?? 0) - ($tb[$this->acc('5111')]['c'] ?? 0));
        $this->assertTrue($r->balanceSheet($this->company, '2026-11-30')['balanced']);

        // a second run with nothing new changes nothing
        $this->assertNull($this->inv()->postClosing($this->company, '2026-11-30', $this->branchId(), $this->accountant)->journal_entry_id);
    }

    public function test_units_conversion_transfer_count_and_landed_cost(): void
    {
        $item = $this->item(['unit' => 'كغ']);
        $item->units()->create(['name' => 'كرتون', 'factor' => '12.5']);
        $wh2 = Warehouse::create(['company_id' => $this->company->id, 'code' => 'W2', 'name_ar' => 'ثلاجة 2']);
        $bill = $this->bill($this->party('supplier'), [['item_id' => $item->id, 'quantity' => '8', 'unit' => 'كرتون', 'unit_price' => '250']]); // 100 kg for 2000
        $this->assertSame('100.000', $item->fresh()->qty_on_hand);

        $this->doc('transfer', [['item_id' => $item->id, 'quantity' => '40']], ['to_warehouse_id' => $wh2->id]);
        $this->assertSame('40.000', $item->fresh()->qtyIn($wh2->id) === '40.000' ? '40.000' : $item->fresh()->qtyIn($wh2->id));

        // count finds 58 kg instead of 60 in the main store: 2 kg shortage at 20 = 40 to inventory variance
        $adj = $this->doc('count', [['item_id' => $item->id, 'quantity' => '58']]);
        $lines = $adj->journalEntry->lines->keyBy(fn ($l) => $l->account->code);
        $this->assertSame('40.00', $lines['5130']->debit);
        $this->assertSame('98.000', $item->fresh()->qty_on_hand);

        // freight & customs of 196 raise the average cost of the 98 kg left: (1960 + 196) / 98 = 22
        $this->doc('landed_cost', [['invoice_id' => $bill->id]], ['amount' => '196', 'allocation' => 'value', 'counter_account_id' => $this->acc('2121')]);
        $this->assertSame('22.000000', $item->fresh()->avg_cost);
    }

    public function test_transfer_between_cash_and_bank(): void
    {
        $this->postedOpening();
        $b = app(BankingService::class);
        $t = $b->saveTransfer(new Transfer(['company_id' => $this->company->id, 'branch_id' => $this->branchId(), 'date' => '2026-11-05', 'from_account_id' => $this->acc('1114'), 'to_account_id' => $this->acc('1121'), 'amount' => '3000']), $this->entry);
        $t = $b->postTransfer($t, $this->accountant);
        $this->assertSame('TRF-2026-00001', $t->number);
        $lines = $t->journalEntry->lines->keyBy(fn ($l) => $l->account->code);
        $this->assertSame('3000.00', $lines['1121']->debit);
        $this->assertSame('3000.00', $lines['1114']->credit);

        // more than the cash box holds is refused (no negative cash)
        $t2 = $b->saveTransfer(new Transfer(['company_id' => $this->company->id, 'branch_id' => $this->branchId(), 'date' => '2026-11-05', 'from_account_id' => $this->acc('1114'), 'to_account_id' => $this->acc('1121'), 'amount' => '999999']), $this->entry);
        $this->expectException(AccountingException::class);
        $b->postTransfer($t2, $this->accountant);
    }

    public function test_duplicate_cheque_number_is_rejected(): void
    {
        $c = $this->party('customer');
        $base = ['type' => 'receipt', 'cash_account_id' => $this->acc('1121'), 'party_id' => $c->id, 'amount' => '100', 'payment_method' => 'cheque'];
        $first = $this->voucher($base + ['cheque_number' => '5001']);
        try {
            $this->voucher($base + ['cheque_number' => ' 5001 ']);
            $this->fail('duplicate received cheque accepted');
        } catch (AccountingException $e) {
            $this->assertStringContainsString('5001', $e->getMessage());
        }
        // an issued cheque with the same number is another cheque book
        $this->assertTrue($this->voucher(['type' => 'payment', 'cash_account_id' => $this->acc('1121'), 'counter_account_id' => $this->acc('6220'), 'amount' => '50', 'payment_method' => 'cheque', 'cheque_number' => '5001'])->exists);
        // saving the same voucher again is not a duplicate of itself
        $this->assertTrue($this->vouchers()->saveDraft($first->fresh(), $this->entry)->exists);
    }

    public function test_new_cheque_from_the_cheque_register_stays_on_the_page(): void
    {
        $this->postedOpening();
        $c = $this->party('customer');
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $data = ['cash_account_id' => $this->acc('1121'), 'party_id' => $c->id, 'amount' => '250', 'cheque_number' => '7001', 'cheque_due_date' => '2026-12-15'];
        \Livewire\Livewire::test(\App\Filament\Admin\Resources\ChequeResource\Pages\ListCheques::class)
            ->callAction('newReceived', $data + ['date' => '2026-11-12'])
            ->assertHasNoActionErrors()->assertNoRedirect();
        $v = Voucher::where('cheque_number', '7001')->sole();
        $this->assertSame(['receipt', 'cheque', 'posted', 'in_box'], [$v->type, $v->payment_method, $v->status, $v->cheque_status]);

        \Livewire\Livewire::test(\App\Filament\Admin\Resources\ChequeResource\Pages\ListCheques::class)
            ->callAction('newReceived', $data + ['date' => '2026-11-12'])
            ->assertHasActionErrors(['cheque_number']);
        $this->assertSame(1, Voucher::where('cheque_number', '7001')->count());
    }

    public function test_cheque_image_can_be_attached_and_opened_by_company_users_only(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->postedOpening();
        $c = $this->party('customer');
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        \Livewire\Livewire::test(\App\Filament\Admin\Resources\ChequeResource\Pages\ListCheques::class)
            ->callAction('newReceived', ['cash_account_id' => $this->acc('1121'), 'party_id' => $c->id, 'amount' => '250', 'cheque_number' => '7101', 'date' => '2026-11-12'])
            ->assertHasNoActionErrors();
        $v = Voucher::where('cheque_number', '7101')->sole();
        $this->assertNull($v->cheque_image_path);

        // Attach later, also on a posted cheque.
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        \Illuminate\Support\Facades\Storage::disk('local')->put('cheques/'.$this->company->id.'/c.png', $png);
        \Livewire\Livewire::test(\App\Filament\Admin\Resources\ChequeResource\Pages\ListCheques::class)
            ->assertTableActionVisible('chequeImage', $v);
        $v->forceFill(['cheque_image_path' => 'cheques/'.$this->company->id.'/c.png'])->save();

        $this->get(route('cheque.image', $v))->assertOk()->assertHeader('Content-Type', 'image/png');
        $outsider = \App\Models\User::factory()->create();
        $outsider->assignRole('chief_accountant');
        $this->actingAs($outsider)->get(route('cheque.image', $v))->assertForbidden();
    }

    public function test_cheque_received_deposited_then_returned_reopens_invoice(): void
    {
        $this->postedOpening();
        $c = $this->party('customer');
        $sale = $this->sale($c, [['account_id' => $this->acc('4111'), 'description' => 'x', 'quantity' => 1, 'unit_price' => '1000']]);
        $v = $this->invoices()->registerPayment($sale, ['date' => '2026-11-07', 'cash_account_id' => $this->acc('1121'), 'amount' => '1050', 'payment_method' => 'cheque', 'cheque_number' => '000123'], $this->entry, $this->vouchers());
        $v = $this->vouchers()->post($v, $this->accountant);
        $this->assertSame('in_box', $v->cheque_status);
        $this->assertSame('1050.00', $v->journalEntry->lines->firstWhere('account_id', $this->acc('1119'))->debit, 'cheque waits in cheques under collection');
        $this->assertSame('paid', $sale->fresh()->paymentState());

        $b = app(BankingService::class);
        $v = $b->chequeAction($v, 'deposit', $this->accountant, '2026-11-08', $this->acc('1121'));
        $this->assertSame('deposited', $v->cheque_status);
        $v = $b->chequeAction($v, 'return', $this->accountant, '2026-11-10', null, 'insufficient funds');
        $this->assertSame('returned', $v->cheque_status);
        $this->assertSame(105000, $c->balance());
        $this->assertSame('not_paid', $sale->fresh()->paymentState());
        // The return is a reversing entry of the receipt voucher's entry, with an automatic description.
        $rev = $v->chequeEntry;
        $this->assertSame('reversal', $rev->type);
        $this->assertSame($v->journal_entry_id, $rev->reverses_id);
        $this->assertSame('posted', $v->journalEntry->fresh()->status);
        $this->assertStringContainsString($v->cheque_number, $rev->description);
        $this->assertStringContainsString('insufficient funds', $rev->description);
        $ledger = app(ReportService::class)->ledger(\App\Models\Account::find($this->acc('1121')), '2026-11-01', '2026-11-30');
        $this->assertContains($rev->number, collect($ledger['rows'] ?? [])->pluck('number')->all());
        $sums = app(ReportService::class)->sums($this->company, null, '2026-11-30');
        $this->assertSame(0, ($sums[$this->acc('1119')]['d'] ?? 0) - ($sums[$this->acc('1119')]['c'] ?? 0));
    }

    public function test_returned_cheque_redeposited_or_handed_back_to_customer(): void
    {
        $this->postedOpening();
        $c = $this->party('customer');
        $sale = $this->sale($c, [['account_id' => $this->acc('4111'), 'description' => 'x', 'quantity' => 1, 'unit_price' => '1000']]);
        $v = $this->invoices()->registerPayment($sale, ['date' => '2026-11-07', 'cash_account_id' => $this->acc('1121'), 'amount' => '1050', 'payment_method' => 'cheque', 'cheque_number' => '000555'], $this->entry, $this->vouchers());
        $v = $this->vouchers()->post($v, $this->accountant);
        $b = app(BankingService::class);
        $v = $b->chequeAction($v, 'deposit', $this->accountant, '2026-11-08', $this->acc('1121'));
        $v = $b->chequeAction($v, 'return', $this->accountant, '2026-11-10', null, 'insufficient funds');
        $this->assertSame(105000, $c->balance());

        // Deposited again: the customer is credited and the bank debited once more.
        $v = $b->chequeAction($v, 'redeposit', $this->accountant, '2026-11-12', $this->acc('1121'));
        $this->assertSame('deposited', $v->cheque_status);
        $this->assertSame(0, $c->balance());
        $this->assertSame('1050.00', $v->chequeEntry->lines->firstWhere('account_id', $this->acc('1121'))->debit);

        // Bounced again, then handed back: no new entry, the customer owes the invoice again.
        $v = $b->chequeAction($v, 'return', $this->accountant, '2026-11-14', null, 'insufficient funds');
        $entries = \App\Models\JournalEntry::count();
        $v = $b->chequeAction($v, 'hand_back', $this->accountant, '2026-11-15', null, 'given to the customer');
        $this->assertSame('handed_back', $v->cheque_status);
        $this->assertSame($entries, \App\Models\JournalEntry::count());
        $this->assertSame(105000, $c->balance());

        // Statement: every cheque line stays visible, each return as a reversing entry with its own description.
        $st = app(ReportService::class)->partyStatement($c, '2026-11-01', '2026-11-30');
        $returns = collect($st['rows'])->where('returned_cheque', true);
        $this->assertCount(2, $returns);
        $this->assertSame([105000, 0], [$returns->first()['debit'], $returns->first()['credit']]);
        $this->assertStringContainsString('000555', $returns->first()['description']);
        $this->assertStringStartsWith('REV-', $returns->first()['number']);
        $this->assertCount(5, $st['rows']); // invoice, receipt, return, re-deposit, return
        $this->assertSame(105000, $st['closing']);

        $this->expectException(\App\Exceptions\AccountingException::class);
        $b->chequeAction($v, 'redeposit', $this->accountant, '2026-11-16', $this->acc('1121'));
    }

    public function test_bank_statement_file_with_bank_formatting(): void
    {
        $csv = tempnam(sys_get_temp_dir(), 'st').'.csv';
        file_put_contents($csv, "Account statement,,,,\nValue Date,Narration,Cheque No,Withdrawal,Deposit\nOpening Balance,,,,\"AED 10,000.00\"\n02/11/2026 10:15,Transfer in,,,\"AED 1,250.50\"\n٠٣/١١/٢٠٢٦,Fee,,(20.00),\n04-Nov-2026,Cheque,77,\"300.00 DR\",\nTotal,,,320.00,1250.50\n");
        $rows = app(BankingService::class)->readStatementFile($csv);
        $this->assertSame([['2026-11-02', '1250.50'], ['2026-11-03', '-20.00'], ['2026-11-04', '-300.00']], array_map(fn ($r) => [$r['date'], $r['amount']], $rows));
    }

    public function test_bank_reconciliation_import_and_auto_match(): void
    {
        $this->postedOpening(); // bank 50,000 on 2026-11-01
        $v = $this->vouchers()->post($this->voucher(['type' => 'payment', 'cash_account_id' => $this->acc('1121'), 'counter_account_id' => $this->acc('6210'), 'amount' => '1000', 'tax_code_id' => $this->tax('OS'), 'payment_method' => 'bank_transfer', 'date' => '2026-11-12']), $this->accountant);
        $csv = tempnam(sys_get_temp_dir(), 'st').'.csv';
        file_put_contents($csv, "Date,Description,Reference,Debit,Credit\n01/11/2026,Opening deposit,,,50000\n13/11/2026,Rent transfer,,1000,\n30/11/2026,Bank charges,,25,\n");
        $b = app(BankingService::class);
        $rows = $b->readStatementFile($csv);
        $this->assertCount(3, $rows);
        $this->assertSame('-1000.00', $rows[1]['amount']);
        $st = $b->importStatement(\App\Models\Account::find($this->acc('1121')), $rows, ['date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'opening_balance' => 0, 'closing_balance' => '48975'], $this->accountant, 'nov.csv');
        $sum = $b->summary($st);
        $this->assertSame(2, $sum['matched']);
        $this->assertSame(0, $sum['statement_check']);
        $this->assertSame(-2500, $sum['unmatched_cents'], 'bank charges not yet booked');
        $this->assertSame(0, $sum['difference']);
    }

    public function test_depreciation_run_and_disposal_with_gain(): void
    {
        $cat = AssetCategory::where('company_id', $this->company->id)->where('asset_account_id', $this->acc('1215'))->firstOrFail();
        $svc = app(AssetService::class);
        $a = $svc->create($this->company, ['branch_id' => $this->branchId(), 'asset_category_id' => $cat->id, 'name_ar' => 'شاحنة مبردة', 'purchase_date' => '2026-01-10', 'cost' => '120000', 'salvage_value' => '12000', 'useful_life_months' => 60, 'opening_accumulated' => '16200'], $this->chief);
        $run = $svc->run($this->company, '2026-11-30', $this->chief);
        $this->assertSame('1800.00', $run->total); // (120000 - 12000) / 60
        $this->assertSame('DEP-2026-00001', $run->journalEntry->number);
        try {
            $svc->run($this->company, '2026-11-15', $this->chief);
            $this->fail('ran twice');
        } catch (AccountingException) {
        }
        $this->postedOpening();
        // book value 120000 - 18000 = 102000, sold for 105000 → gain 3000
        $svc->dispose($a, '2026-11-30', '105000', $this->acc('1121'), $this->chief, 'sold');
        $lines = Asset::find($a->id)->disposalEntry->lines->keyBy(fn ($l) => $l->account->code);
        $this->assertSame('18000.00', $lines['1224']->debit);
        $this->assertSame('120000.00', $lines['1215']->credit);
        $this->assertSame('3000.00', $lines['4240']->credit);
        $reg = app(ReportService::class)->assetRegister($this->company, '2026-11-30');
        $this->assertSame(0, $reg['totals']['nbv']);
    }

    public function test_cost_center_profit_and_report_filter(): void
    {
        $cc = \App\Models\CostCenter::create(['company_id' => $this->company->id, 'code' => 'P1', 'name_ar' => 'مشروع']);
        $this->sale($this->party('customer'), [['account_id' => $this->acc('4111'), 'description' => 'x', 'quantity' => 1, 'unit_price' => '500', 'cost_center_id' => $cc->id]]);
        $e = $this->draft([['account_id' => $this->acc('6210'), 'debit' => '200', 'credit' => 0, 'cost_center_id' => $cc->id], ['account_id' => $this->acc('2121'), 'debit' => 0, 'credit' => '200']]);
        $this->posting()->post($e, $this->accountant);
        $p = app(ReportService::class)->costCenterProfit($this->company, '2026-11-01', '2026-11-30');
        $row = collect($p['rows'])->first(fn ($r) => $r['center']?->id === $cc->id);
        $this->assertSame(50000, $row['revenue']);
        $this->assertSame(20000, $row['expense']);
        $this->assertSame(30000, $row['net']);
        $is = app(ReportService::class)->forCostCenter($cc->id)->incomeStatement($this->company, '2026-11-01', '2026-11-30');
        $this->assertSame(30000, $is['net']);
    }

    public function test_foreign_currency_bill_converts_to_aed_and_fx_difference_written_off(): void
    {
        ExchangeRate::create(['company_id' => $this->company->id, 'currency' => 'USD', 'date' => '2026-11-01', 'rate' => '3.6725']);
        $s = $this->party('supplier');
        $bill = $this->bill($s, [['account_id' => $this->acc('6210'), 'description' => 'service', 'quantity' => 1, 'unit_price' => '1000', 'tax_code_id' => $this->tax('OS')]], ['currency' => 'USD']);
        $this->assertSame('3.672500', $bill->fx_rate);
        $this->assertSame('3672.50', $bill->base_total);
        $party = $bill->journalEntry->lines->firstWhere('party_id', $s->id);
        $this->assertSame('3672.50', $party->credit);
        $this->assertSame('USD', $party->currency);
        $this->assertSame('1000.00', $party->amount_fc);
        // paid 3,670.00 AED at a better rate: the 2.50 left is written off to exchange gains
        $this->postedOpening();
        $v = $this->invoices()->registerPayment($bill, ['date' => '2026-11-20', 'cash_account_id' => $this->acc('1121'), 'amount' => '3670', 'payment_method' => 'bank_transfer'], $this->entry, $this->vouchers());
        $this->vouchers()->post($v, $this->accountant);
        $this->invoices()->writeOffDifference($bill->fresh(), $this->chief, 'fx');
        $this->assertSame('paid', $bill->fresh()->paymentState());
        $this->assertSame(0, $s->balance());
    }

    public function test_cash_flow_reconciles_to_cash_movement(): void
    {
        $this->postedOpening();
        $item = $this->item();
        $this->bill($this->party('supplier'), [['item_id' => $item->id, 'quantity' => '10', 'unit_price' => '100']], ['payment' => 'cash', 'cash_account_id' => $this->acc('1114')]);
        $this->sale($this->party('customer'), [['item_id' => $item->id, 'quantity' => '4', 'unit_price' => '300']], ['payment' => 'cash', 'cash_account_id' => $this->acc('1114')]);
        $cf = app(ReportService::class)->cashFlow($this->company, '2026-11-01', '2026-11-30');
        $this->assertSame(0, $cf['check']);
        $this->assertSame(80000, $cf['net_income']); // 1200 - 400
        $mv = app(ReportService::class)->cashMovement($this->company, '2026-11-01', '2026-11-30');
        $this->assertSame($cf['cash_close'], $mv['totals']['closing']);
    }

    public function test_excel_import_of_master_data_and_opening_balances(): void
    {
        $imp = app(\App\Services\Accounting\DataImporter::class);
        $file = function (string $type, array $rows) use ($imp) {
            $book = $imp->template($type);
            $sheet = $book->getActiveSheet();
            $keys = array_keys(\App\Services\Accounting\DataImporter::columns($type));
            $sheet->removeRow(2); // the grey example
            foreach ($rows as $i => $r) {
                foreach ($r as $k => $v) {
                    $sheet->setCellValue([array_search($k, $keys, true) + 1, $i + 2], $v);
                }
            }
            $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);

            return $imp->readRows($path, $type);
        };
        $r = $imp->import($this->company, 'customers', $file('customers', [
            ['name_ar' => 'مطعم الندى', 'trn' => '100111222300003', 'tax' => 'SR', 'payment_terms_days' => 15],
            ['name_ar' => 'شركة تصدير', 'tax' => 'ZR'],
            ['name_ar' => 'خطأ', 'trn' => '123'],
        ]), $this->chief);
        $this->assertSame(2, $r['created']);
        $this->assertCount(1, $r['errors']);
        $this->assertSame('1131-0002', Party::where('company_id', $this->company->id)->where('name_ar', 'شركة تصدير')->value('code'));
        $this->assertSame('ZR', Party::where('name_ar', 'شركة تصدير')->first()->taxCode->code);
        // importing the same TRN again updates instead of duplicating
        $r = $imp->import($this->company, 'customers', $file('customers', [['name_ar' => 'مطعم الندى الجديد', 'trn' => '100111222300003']]), $this->chief);
        $this->assertSame(1, $r['updated']);

        $r = $imp->import($this->company, 'items', $file('items', [
            ['code' => 'P10', 'name_ar' => 'لحم غنم', 'unit' => 'كغ', 'sale_price' => '45', 'sales_account' => '4117', 'unit2' => 'كرتونة', 'unit2_factor' => '10'],
            ['code' => 'S10', 'name_ar' => 'توصيل', 'type' => 'service', 'sales_account' => '4111'],
        ]), $this->chief);
        $this->assertSame(2, $r['created'], json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertSame('10.000000', (string) Item::where('code', 'P10')->first()->units->first()->factor);

        $r = $imp->import($this->company->fresh(), 'opening_stock', $file('opening_stock', [['item' => 'P10', 'quantity' => '200', 'unit_cost' => '30'], ['item' => 'S10', 'quantity' => '1', 'unit_cost' => '1']]),
            $this->chief, ['counter_account_id' => $this->acc('3111'), 'date' => '2026-11-01']);
        $this->assertSame(1, $r['created']);
        $this->assertCount(1, $r['errors']);
        $this->assertSame('6000.00', (string) Item::where('code', 'P10')->first()->stock_value);

        $r = $imp->import($this->company->fresh(), 'assets', $file('assets', [['name_ar' => 'شاحنة مبردة', 'category_account' => '1215', 'purchase_date' => '2025-06-10', 'cost' => '120000', 'opening_accumulated' => '20000']]), $this->chief);
        $this->assertSame(1, $r['created'], json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(60, Asset::where('name_ar', 'شاحنة مبردة')->first()->useful_life_months);

        $r = $imp->import($this->company->fresh(), 'open_invoices', $file('open_invoices', [['party_type' => 'customer', 'party' => '1131-0001', 'number' => 'OLD-77', 'date' => '2026-10-20', 'amount' => '5250']]),
            $this->chief, ['counter_account_id' => $this->acc('3111')]);
        $this->assertSame(1, $r['created'], json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
        $old = Invoice::where('description', 'like', '%OLD-77%')->first();
        $this->assertSame('posted', $old->status);
        $this->assertSame(525000, $old->openCents());
        $this->assertSame('0.00', (string) $old->tax_total);
    }

    public function test_excel_import_of_sales_and_purchase_invoices(): void
    {
        $imp = app(\App\Services\Accounting\DataImporter::class);
        $file = function (string $type, array $rows) use ($imp) {
            $book = $imp->template($type);
            $sheet = $book->getActiveSheet();
            $keys = array_keys(\App\Services\Accounting\DataImporter::columns($type));
            $sheet->removeRow(2);
            foreach ($rows as $i => $r) {
                foreach ($r as $k => $v) {
                    $sheet->setCellValue([array_search($k, $keys, true) + 1, $i + 2], $v);
                }
            }
            $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);

            return $imp->readRows($path, $type);
        };
        $parties = app(\App\Services\Accounting\PartyService::class);
        $c = $parties->create($this->company, ['type' => 'customer', 'name_ar' => 'فندق الواحة', 'payment_terms_days' => 30], $this->chief);
        $s = $parties->create($this->company, ['type' => 'supplier', 'name_ar' => 'مزرعة النخيل', 'payment_terms_days' => 30], $this->chief);
        $imp->import($this->company, 'items', $file('items', [['code' => 'P10', 'name_ar' => 'لحم غنم', 'unit' => 'كغ', 'sales_account' => '4117']]), $this->chief);

        // purchase on credit: 2 lines in one bill; then a cash sale paid into the cash box
        $r = $imp->import($this->company->fresh(), 'purchase_invoices', $file('purchase_invoices', [
            ['number' => 'F-900', 'date' => '2026-11-03', 'party' => $s->code, 'item' => 'P10', 'quantity' => '100', 'unit_price' => '30'],
            ['number' => 'F-900', 'date' => '2026-11-03', 'party' => $s->code, 'account' => '5111', 'description' => 'نقل', 'quantity' => '1', 'unit_price' => '200'],
        ]), $this->chief);
        $this->assertSame(1, $r['created'], json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
        $bill = Invoice::where('supplier_invoice_number', 'F-900')->first();
        $this->assertSame('posted', $bill->status);
        $this->assertCount(2, $bill->lines);
        $this->assertSame('3360.00', (string) $bill->total);
        $this->assertSame('100.000', (string) Item::where('code', 'P10')->first()->qty_on_hand);

        $r = $imp->import($this->company->fresh(), 'sales_invoices', $file('sales_invoices', [
            ['number' => 'S-1', 'date' => '2026-11-05', 'party' => 'فندق الواحة', 'payment' => 'cash', 'cash_account' => '1111', 'item' => 'P10', 'quantity' => '10', 'unit_price' => '50'],
            ['number' => 'S-2', 'date' => '2026-11-06', 'party' => $c->code, 'payment' => 'cash', 'cash_account' => '4117', 'item' => 'P10', 'quantity' => '1', 'unit_price' => '50'],
            ['number' => 'S-3', 'date' => '2026-11-06', 'party' => $c->code, 'item' => 'P10', 'quantity' => '2', 'unit_price' => '50', 'due_date' => '2026-12-20'],
        ]), $this->chief, ['post' => false]);
        $this->assertSame(2, $r['created'], json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertCount(1, $r['errors'], 'S-2: 4117 is not a cash account');
        $sale = Invoice::where('description', 'like', '%S-1')->first();
        $this->assertSame('draft', $sale->status);
        $this->assertSame('cash', $sale->payment);
        $this->assertSame($this->acc('1111'), $sale->cash_account_id);
        $this->assertSame('525.00', (string) $sale->total);
        $this->assertSame('2026-12-20', Invoice::where('description', 'like', '%S-3')->first()->due_date->toDateString());

        // importing the same file again does not duplicate
        $r = $imp->import($this->company->fresh(), 'purchase_invoices', $file('purchase_invoices', [
            ['number' => 'F-900', 'date' => '2026-11-03', 'party' => $s->code, 'item' => 'P10', 'quantity' => '100', 'unit_price' => '30'],
        ]), $this->chief);
        $this->assertSame(0, $r['created']);
        $this->assertCount(1, $r['errors']);
    }

    public function test_notes_on_an_invoice_with_mentions(): void
    {
        $inv = $this->sale($this->party('customer'), [['account_id' => $this->acc('4111'), 'description' => 'x', 'quantity' => 1, 'unit_price' => '100']]);
        $this->accountant->update(['name' => 'سامر الحلبي']);
        $this->entry->update(['name' => 'سامر']);
        $chat = app(\App\Services\Chat\ChatService::class);
        $note = $chat->addNote($this->chief, $inv, 'العميل طلب تأجيل الدفع @سامر الحلبي راجعها', null, 'http://x/inv');
        $this->assertSame([$this->accountant->id], $note->mentions()->pluck('user_id')->all(), 'longest name wins, the shorter one is not notified');
        $this->assertSame(1, $chat->unreadTotal($this->accountant->fresh(), $this->company));
        $this->assertSame(0, $chat->unreadTotal($this->entry->fresh(), $this->company));

        // the invoice page shows notes and the audit trail; opening it clears the mention
        $this->actingAs($this->accountant);
        \Filament\Facades\Filament::setTenant($this->company);
        \Livewire\Livewire::test(\App\Livewire\RecordChatter::class, ['type' => \App\Models\Invoice::class, 'recordId' => $inv->id])
            ->assertSee('العميل طلب تأجيل الدفع')->assertSee(__(\App\Models\AuditLog::ACTIONS['posted']))
            ->set('body', 'تمام @'.$this->chief->name)->call('send');
        $this->assertSame(0, $chat->unreadTotal($this->accountant->fresh(), $this->company));
        $this->assertSame(1, $chat->unreadMentions($this->chief, $this->company)->count());
        $this->get(\App\Filament\Admin\Resources\SalesInvoiceResource::getUrl('view', ['record' => $inv, 'tenant' => $this->company]))->assertOk()->assertSee('العميل طلب تأجيل الدفع');

        // users of another company cannot write on it
        $outsider = \App\Models\User::factory()->create();
        $this->assertNull($chat->notable($outsider, \App\Models\Invoice::class, $inv->id));
        $this->assertNull($chat->notable($this->chief, \App\Models\User::class, $this->chief->id), 'only documents');
    }

    public function test_adding_a_fixed_asset_can_record_its_purchase_entry(): void
    {
        $cat = AssetCategory::where('company_id', $this->company->id)->where('asset_account_id', $this->acc('1215'))->firstOrFail();
        $svc = app(AssetService::class);
        $bal = fn (string $code) => (float) \App\Models\JournalLine::where('account_id', $this->acc($code))->whereHas('entry', fn ($q) => $q->where('status', 'posted'))->sum(\Illuminate\Support\Facades\DB::raw('debit - credit'));

        // bought for cash: Dr vehicles 1215, Cr bank
        $a = $svc->create($this->company, ['branch_id' => $this->branchId(), 'asset_category_id' => $cat->id, 'name_ar' => 'سيارة توصيل', 'purchase_date' => '2026-11-05', 'cost' => '80000', 'salvage_value' => '0', 'useful_life_months' => 60, 'purchase_account_id' => $this->acc('1121')], $this->chief);
        $this->assertNotNull($a->acquisition_entry_id);
        $this->assertSame('FAA-2026-00001', $a->acquisitionEntry->number);
        $this->assertSame(80000.0, $bal('1215'));

        // on credit from a supplier: the supplier is required
        $supplier = $this->party('supplier');
        try {
            $svc->create($this->company, ['branch_id' => $this->branchId(), 'asset_category_id' => $cat->id, 'name_ar' => 'شاحنة', 'purchase_date' => '2026-11-06', 'cost' => '50000', 'useful_life_months' => 60, 'purchase_account_id' => $this->acc('2111')], $this->chief);
            $this->fail('supplier required');
        } catch (\App\Exceptions\AccountingException) {
        }
        $b = $svc->create($this->company, ['branch_id' => $this->branchId(), 'asset_category_id' => $cat->id, 'name_ar' => 'شاحنة', 'purchase_date' => '2026-11-06', 'cost' => '50000', 'useful_life_months' => 60, 'purchase_account_id' => $this->acc('2111'), 'purchase_party_id' => $supplier->id], $this->chief);
        $this->assertSame($supplier->id, $b->acquisitionEntry->lines()->where('account_id', $this->acc('2111'))->value('party_id'));
        $this->assertSame(130000.0, $bal('1215'));

        // added earlier without an entry (owned before go-live): recorded later, with its accumulated depreciation
        $c = $svc->create($this->company, ['branch_id' => $this->branchId(), 'asset_category_id' => $cat->id, 'name_ar' => 'سيارة قديمة', 'purchase_date' => '2024-01-10', 'cost' => '60000', 'useful_life_months' => 60, 'opening_accumulated' => '20000'], $this->chief);
        $this->assertNull($c->acquisition_entry_id);
        $c = $svc->recordPurchase($c, $this->acc('3131'), null, '2026-11-01', $this->chief);
        $this->assertSame(190000.0, $bal('1215'));
        $this->assertSame([0.0, 20000.0], [(float) $c->acquisitionEntry->lines()->where('account_id', $cat->accumulated_account_id)->value('debit'), (float) $c->acquisitionEntry->lines()->where('account_id', $cat->accumulated_account_id)->value('credit')]);
        $this->expectException(\App\Exceptions\AccountingException::class);
        $svc->recordPurchase($c, $this->acc('3131'), null, '2026-11-01', $this->chief);
    }

    public function test_asset_form_records_the_purchase_entry_and_page_offers_it_later(): void
    {
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $cat = AssetCategory::where('company_id', $this->company->id)->where('asset_account_id', $this->acc('1215'))->firstOrFail();
        $form = ['asset_category_id' => $cat->id, 'name_ar' => 'سيارة', 'branch_id' => $this->branchId(), 'purchase_date' => '2026-11-05', 'cost' => 40000, 'salvage_value' => 0, 'useful_life_months' => 48];
        \Livewire\Livewire::test(\App\Filament\Admin\Resources\AssetResource\Pages\CreateAsset::class)
            ->fillForm($form + ['record_purchase' => true, 'purchase_account_id' => $this->acc('1121')])->call('create')->assertHasNoFormErrors();
        $this->assertNotNull(\App\Models\Asset::where('name_ar', 'سيارة')->value('acquisition_entry_id'));

        \Livewire\Livewire::test(\App\Filament\Admin\Resources\AssetResource\Pages\CreateAsset::class)
            ->fillForm(['name_ar' => 'سيارة ثانية', 'record_purchase' => false] + $form)->call('create')->assertHasNoFormErrors();
        $later = \App\Models\Asset::where('name_ar', 'سيارة ثانية')->firstOrFail();
        $this->assertNull($later->acquisition_entry_id);
        \Livewire\Livewire::test(\App\Filament\Admin\Resources\AssetResource\Pages\ViewAsset::class, ['record' => $later->id])
            ->assertActionVisible('recordPurchase')
            ->callAction('recordPurchase', ['date' => '2026-11-05', 'purchase_account_id' => $this->acc('1121')])->assertHasNoActionErrors();
        $this->assertNotNull($later->fresh()->acquisition_entry_id);
    }
}
