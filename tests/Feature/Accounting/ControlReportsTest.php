<?php

namespace Tests\Feature\Accounting;

use App\Filament\Admin\Pages;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Party;
use App\Models\StockDocument;
use App\Models\Warehouse;
use App\Services\Accounting\ControlReports;
use App\Services\Accounting\InventoryService;
use App\Services\Accounting\InvoiceService;
use App\Services\Accounting\PartyService;

/** Stock movement, losses, item and customer profitability, credit, supplier dues and the reconciliation checks. */
class ControlReportsTest extends AccountingTestCase
{
    private function branchId(): int { return $this->company->branches()->orderBy('id')->first()->id; }
    private function wh(): Warehouse { return Warehouse::where('company_id', $this->company->id)->orderBy('id')->first(); }
    private function invoices(): InvoiceService { return app(InvoiceService::class); }
    private function reports(): ControlReports { return app(ControlReports::class); }

    private function doc(string $type, array $lines, array $a = []): StockDocument
    {
        $inv = app(InventoryService::class);

        return $inv->postDocument($inv->saveDocument(new StockDocument($a + ['company_id' => $this->company->id, 'branch_id' => $this->branchId(), 'type' => $type, 'date' => '2026-11-15', 'warehouse_id' => $this->wh()->id]), $lines, $this->entry), $this->accountant);
    }

    private function invoice(string $kind, Party $p, array $lines, string $date): Invoice
    {
        return $this->invoices()->post($this->invoices()->saveDraft(new Invoice(['company_id' => $this->company->id, 'branch_id' => $this->branchId(), 'kind' => $kind, 'payment' => 'credit', 'party_id' => $p->id, 'date' => $date]
            + ($kind === 'purchase' ? ['supplier_invoice_number' => 'S-77'] : [])), $lines, $this->entry), $this->accountant);
    }

    /** Bought 100 at 20, sold 50 at 30, 2 lost in processing (expensed), 1 issued as spoiled. */
    private function scenario(): array
    {
        $item = Item::create(['company_id' => $this->company->id, 'code' => 'L1', 'name_ar' => 'لحم', 'unit' => 'كغ', 'inventory_account_id' => $this->acc('1146'),
            'cogs_account_id' => $this->acc('5111'), 'sales_account_id' => $this->acc('4117'), 'tax_code_id' => $this->tax('SR')]);
        $ps = app(PartyService::class);
        $supplier = $ps->create($this->company, ['type' => 'supplier', 'name_ar' => 'مورد', 'payment_terms_days' => 30], $this->accountant);
        $customer = $ps->create($this->company, ['type' => 'customer', 'name_ar' => 'عميل', 'payment_terms_days' => 10, 'credit_limit' => '3000'], $this->accountant);
        $this->invoice('purchase', $supplier, [['item_id' => $item->id, 'quantity' => '100', 'unit_price' => '20']], '2026-11-04');
        $this->invoice('sale', $customer, [['item_id' => $item->id, 'quantity' => '50', 'unit_price' => '30']], '2026-11-12');
        $this->doc('processing', [['item_id' => $item->id, 'input_quantity' => '50', 'quantity' => '48']], ['loss_treatment' => 'expense', 'description' => 'تنظيف']);
        $this->doc('issue', [['item_id' => $item->id, 'quantity' => '1']], ['counter_account_id' => $this->acc('5111'), 'description' => 'تالف']);

        return [$item, $supplier, $customer];
    }

    public function test_stock_movement_losses_and_profitability(): void
    {
        [$item, , $customer] = $this->scenario();
        $c = $this->company;

        $wh = $this->reports()->stockMovement($c, '2026-11-01', '2026-11-30')[0]['rows'][0];
        $this->assertSame([100000, -50000, -2000, -1000, 47000], [$wh['purchases_q'], $wh['sales_q'], $wh['processing_q'], $wh['issues_q'], $wh['close_q']]);
        $this->assertSame(94000, $wh['close_v'], '47 left at 20');

        $loss = $this->reports()->losses($c, '2026-11-01', '2026-11-30');
        $this->assertSame(2000, $loss['totals']['processing']['q']);
        $this->assertSame(4000, $loss['totals']['processing']['v']);
        $this->assertSame(1000, $loss['totals']['issue']['q']);
        $this->assertStringContainsString('تالف', collect($loss['rows'])->firstWhere('kind', 'issue')['reason']);
        $this->assertCount(1, $this->reports()->losses($c, '2026-11-01', '2026-11-30', kind: 'issue')['rows']);

        $t = $this->reports()->itemTurnover($c, '2026-11-01', '2026-11-30')['rows'][0];
        $this->assertSame([150000, 100000, 50000, 47000], [$t['sales'], $t['cost'], $t['margin'], $t['avg']], 'avg = (0 + 940) / 2');

        $p = $this->reports()->customerProfit($c, '2026-11-01', '2026-11-30')['rows'][0];
        $this->assertSame($customer->id, $p['party']->id);
        $this->assertSame([150000, 0, 150000, 100000, 50000], [$p['sales'], $p['returns'], $p['net'], $p['cost'], $p['margin']]);

        $cr = $this->reports()->customerCredit($c, '2026-11-30')['rows'][0];
        $this->assertSame(157500, $cr['balance']);
        $this->assertSame(157500, $cr['overdue'], 'due 2026-11-22');
        $this->assertSame(52.5, round($cr['use'], 1));
        $this->assertSame(18, $cr['oldest_days']);
    }

    public function test_supplier_dues_and_reconciliations(): void
    {
        [, $supplier] = $this->scenario();
        $c = $this->company;

        $dues = $this->reports()->supplierDues($c, '2026-11-30', '2026-12-31');
        $this->assertCount(1, $dues['rows']);
        $this->assertSame('2026-12-04', $dues['rows'][0]['due']);
        $this->assertSame(4, $dues['rows'][0]['days']);
        $this->assertSame(210000, $dues['total']);
        $this->assertCount(0, $this->reports()->supplierDues($c, '2026-11-30', '2026-12-01')['rows']);

        $inv = $this->reports()->inventoryVsLedger($c, '2026-11-01', '2026-11-30');
        $row = collect($inv['rows'])->first(fn ($r) => $r['account']->id === $this->acc('1146'));
        $this->assertSame(94000, $row['close_stock']);
        $this->assertSame($row['close_stock'], $row['close_gl']);
        $this->assertCount(0, $inv['ledger_only']);

        $pc = $this->reports()->partiesVsControl($c, '2026-11-30');
        foreach ($pc['rows'] as $r) {
            $this->assertSame($r['gl'], $r['parties'], $r['account']->code);
        }
        $this->assertCount(0, $pc['no_party']);

        $this->actingAs($this->chief);
        $kpi = collect($this->reports()->dashboardCheck($c, '2026-11-30'))->keyBy('kpi');
        $this->assertSame(150000, $kpi[__('Revenue this month')]['report']);
        $this->assertSame($kpi[__('Customer balances')]['dashboard'], $kpi[__('Customer balances')]['report']);
        $this->assertSame($kpi[__('Supplier balances')]['dashboard'], $kpi[__('Supplier balances')]['report']);
    }

    public function test_pages_render_in_their_groups(): void
    {
        $this->scenario();
        $this->actingAs($this->chief);
        $t = ['tenant' => $this->company];
        foreach ([Pages\StockMovementReport::getUrl($t + ['from' => '2026-11-01', 'to' => '2026-11-30', 'measure' => 'value']), Pages\StockMovementReport::getUrl($t + ['from' => '2026-11-01', 'to' => '2026-11-30']),
            Pages\StockLosses::getUrl($t + ['from' => '2026-11-01', 'to' => '2026-11-30']), Pages\ItemTurnover::getUrl($t + ['from' => '2026-11-01', 'to' => '2026-11-30']),
            Pages\CustomerProfitability::getUrl($t + ['from' => '2026-11-01', 'to' => '2026-11-30']), Pages\CustomerCredit::getUrl($t + ['to' => '2026-11-30']),
            Pages\SupplierDues::getUrl($t + ['from' => '2026-11-30', 'to' => '2026-12-31']), Pages\InventoryReconciliation::getUrl($t + ['from' => '2026-11-01', 'to' => '2026-11-30']),
            Pages\PartyControlReconciliation::getUrl($t + ['to' => '2026-11-30']), Pages\DashboardCheck::getUrl($t)] as $url) {
            $this->get($url)->assertOk();
        }
        $this->assertSame(__('Control and reconciliation'), Pages\InventoryReconciliation::getNavigationGroup());
        $this->assertSame(__('Inventory'), Pages\StockLosses::getNavigationGroup());
        $this->assertSame(__('Sales'), Pages\CustomerCredit::getNavigationGroup());
        $this->assertSame(__('Purchases'), Pages\SupplierDues::getNavigationGroup());
        $this->assertNull(\App\Filament\Admin\Resources\UserNoteResource::getNavigationGroup(), 'notes sit under Chat');
    }

    public function test_reports_draw_a_chart_when_ticked(): void
    {
        $this->scenario();
        $this->actingAs($this->chief);
        $t = ['tenant' => $this->company, 'from' => '2026-11-01', 'to' => '2026-11-30'];
        $this->get(Pages\ItemTurnover::getUrl($t))->assertOk()->assertSee(__('Show chart'))->assertDontSee('x-ref="canvas"', false);
        foreach ([Pages\ItemTurnover::class, Pages\StockLosses::class, Pages\IncomeStatement::class, Pages\Aging::class, Pages\StockBalance::class, Pages\CustomerProfitability::class, Pages\SalesByCustomer::class] as $page) {
            $this->get($page::getUrl($t + ['chart' => 1]))->assertOk()->assertSee('x-ref="canvas"', false);
        }
        $this->assertFalse(Pages\TrialBalance::hasChart(), 'no chart where it adds nothing');

        $page = new Pages\ItemTurnover;
        $page->from = '2026-11-01';
        $page->to = '2026-11-30';
        \Filament\Facades\Filament::setTenant($this->company);
        $c = $page->chartData();
        $this->assertSame(['لحم'], $c['labels']);
        $this->assertEquals([500], $c['series'][0]['data'], 'margin 1,500 − 1,000');
    }

    public function test_printed_report_carries_the_chart_drawn_on_screen(): void
    {
        $this->scenario();
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $img = imagecreatetruecolor(400, 200);
        ob_start();
        imagepng($img);
        $png = 'data:image/png;base64,'.base64_encode(ob_get_clean());

        $this->assertSame($png, \App\Support\ReportPdf::chartPng($png));
        $this->assertNull(\App\Support\ReportPdf::chartPng('data:image/png;base64,'.base64_encode('<svg onload=x>')), 'only a real PNG');
        $this->assertNull(\App\Support\ReportPdf::chartPng('data:text/html;base64,PGI+'));

        $images = fn (string $pdf) => substr_count($pdf, '/Subtype /Image');
        $page = new Pages\ItemTurnover;
        $page->from = '2026-11-01';
        $page->to = '2026-11-30';
        $plain = $images($page->pdfBinary());

        $page->chart = true;
        $page->chartImage = $png;
        $this->assertGreaterThan($plain, $images($page->pdfBinary()), 'chart printed when ticked');
        $this->assertNull($page->chartImage, 'used once, not carried in every request');

        $page->chart = false;
        $page->chartImage = $png;
        $this->assertSame($plain, $images($page->pdfBinary()), 'no chart when unticked');
    }
}
