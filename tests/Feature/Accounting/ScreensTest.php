<?php

namespace Tests\Feature\Accounting;

use App\Filament\Admin\Pages;
use App\Filament\Admin\Resources;

/** Every screen renders for the chief accountant, and the data-entry role is kept out of reports. */
class ScreensTest extends AccountingTestCase
{
    public function test_screens_render(): void
    {
        $this->postedOpening();
        $customer = app(\App\Services\Accounting\PartyService::class)->create($this->company, ['type' => 'customer', 'name_ar' => 'فندق', 'payment_terms_days' => 30], $this->chief);
        $svc = app(\App\Services\Accounting\InvoiceService::class);
        $line = [['account_id' => $this->acc('4111'), 'description' => 'لحم', 'quantity' => 2, 'unit_price' => 100, 'tax_code_id' => $this->tax('SR')]];
        $new = fn () => new \App\Models\Invoice(['company_id' => $this->company->id, 'branch_id' => $this->company->branches()->orderBy('id')->first()->id, 'kind' => 'sale', 'payment' => 'credit', 'party_id' => $customer->id, 'date' => '2026-11-05']);
        $inv = $svc->post($svc->saveDraft($new(), $line, $this->entry), $this->accountant);
        $this->vouchers()->post($svc->registerPayment($inv, ['date' => '2026-11-06', 'cash_account_id' => $this->acc('1114'), 'amount' => '50'], $this->entry, $this->vouchers()), $this->accountant);
        $draft = $svc->saveDraft($new(), $line, $this->entry);
        $this->actingAs($this->chief);
        $t = ['tenant' => $this->company];
        $urls = [
            Resources\JournalEntryResource::getUrl('index', $t),
            Resources\JournalEntryResource::getUrl('create', $t),
            Resources\JournalEntryResource::getUrl('view', $t + ['record' => \App\Models\JournalEntry::first()]),
            Resources\VoucherResource::getUrl('index', $t),
            Resources\VoucherResource::getUrl('create', $t),
            Resources\AccountResource::getUrl('index', $t),
            Resources\FiscalYearResource::getUrl('index', $t),
            Resources\AuditLogResource::getUrl('index', $t),
            Pages\TrialBalance::getUrl($t),
            Pages\Ledger::getUrl($t + ['account' => $this->acc('1114')]),
            Pages\JournalBook::getUrl($t),
            Pages\IncomeStatement::getUrl($t),
            Pages\BalanceSheet::getUrl($t),
            Pages\VatReturn::getUrl($t),
            Resources\CustomerResource::getUrl('index', $t),
            Resources\CustomerResource::getUrl('create', $t),
            Resources\CustomerResource::getUrl('view', $t + ['record' => $customer]),
            Resources\CustomerResource::getUrl('edit', $t + ['record' => $customer]),
            Resources\SupplierResource::getUrl('index', $t),
            Resources\SalesInvoiceResource::getUrl('index', $t),
            Resources\SalesInvoiceResource::getUrl('create', $t + ['kind' => 'sale']),
            Resources\SalesInvoiceResource::getUrl('create', $t + ['kind' => 'sale_return']),
            Resources\SalesInvoiceResource::getUrl('view', $t + ['record' => $inv]),
            Resources\SalesInvoiceResource::getUrl('edit', $t + ['record' => $draft]),
            Resources\PurchaseInvoiceResource::getUrl('index', $t),
            Resources\PurchaseInvoiceResource::getUrl('create', $t),
            Resources\VoucherResource::getUrl('view', $t + ['record' => $inv->allocations()->first()->voucher_id]),
            Pages\PartyStatement::getUrl($t + ['party' => $customer->id]),
            Pages\Aging::getUrl($t),
            Pages\Aging::getUrl($t + ['type' => 'supplier']),
            route('invoice.print', $inv),
            route('invoice.einvoice', [$inv, 'xml']),
            route('invoice.einvoice', [$inv, 'json']),
        ];
        foreach ($urls as $url) {
            $this->assertSame(200, $this->get($url)->status(), $url);
        }
    }

    public function test_phase3_screens_render(): void
    {
        $this->postedOpening();
        $c = $this->company;
        $branch = $c->branches()->orderBy('id')->first()->id;
        $wh = \App\Models\Warehouse::where('company_id', $c->id)->first();
        $item = \App\Models\Item::create(['company_id' => $c->id, 'code' => 'P00001', 'name_ar' => 'لحم', 'unit' => 'كغ', 'sales_account_id' => $this->acc('4111'), 'inventory_account_id' => $this->acc('1141'), 'cogs_account_id' => $this->acc('5111'), 'track_lots' => true, 'shelf_life_days' => 20]);
        $item->units()->create(['name' => 'كرتونة', 'factor' => 10]);
        \App\Models\StockLevel::create(['company_id' => $c->id, 'item_id' => $item->id, 'warehouse_id' => null, 'min_qty' => 500]);
        $inv = app(\App\Services\Accounting\InventoryService::class);
        $doc = $inv->postDocument($inv->saveDocument(new \App\Models\StockDocument(['company_id' => $c->id, 'branch_id' => $branch, 'type' => 'opening', 'date' => '2026-11-02', 'warehouse_id' => $wh->id, 'counter_account_id' => $this->acc('3111')]),
            [['item_id' => $item->id, 'quantity' => 100, 'unit_cost' => 20, 'lot_no' => 'LOT-1', 'production_date' => now()->subDays(18)->toDateString()]], $this->entry), $this->accountant);
        $part = \App\Models\Item::create(['company_id' => $c->id, 'code' => 'P00002', 'name_ar' => 'ناتج', 'unit' => 'كغ', 'sales_account_id' => $this->acc('4111'), 'inventory_account_id' => $this->acc('1141'), 'cogs_account_id' => $this->acc('5111')]);
        $prod = $inv->postDocument($inv->saveDocument(new \App\Models\StockDocument(['company_id' => $c->id, 'branch_id' => $branch, 'type' => 'production', 'date' => '2026-11-03', 'warehouse_id' => $wh->id]),
            [['role' => 'input', 'item_id' => $item->id, 'quantity' => 10], ['role' => 'output', 'item_id' => $part->id, 'quantity' => 8]], $this->entry), $this->accountant);
        $proc = $inv->postDocument($inv->saveDocument(new \App\Models\StockDocument(['company_id' => $c->id, 'branch_id' => $branch, 'type' => 'processing', 'date' => '2026-11-03', 'warehouse_id' => $wh->id, 'loss_treatment' => 'absorb']),
            [['item_id' => $item->id, 'input_quantity' => 10, 'quantity' => 9]], $this->entry), $this->accountant);
        $review = $inv->submitCount($inv->saveDocument(new \App\Models\StockDocument(['company_id' => $c->id, 'branch_id' => $branch, 'type' => 'count', 'date' => '2026-11-03', 'warehouse_id' => $wh->id]), [['item_id' => $part->id, 'quantity' => 7]], $this->entry), $this->entry);
        $draftDoc = $inv->saveDocument(new \App\Models\StockDocument(['company_id' => $c->id, 'branch_id' => $branch, 'type' => 'count', 'date' => '2026-11-03', 'warehouse_id' => $wh->id]), [['item_id' => $item->id, 'quantity' => 98]], $this->entry);
        $banking = app(\App\Services\Accounting\BankingService::class);
        $trf = $banking->saveTransfer(new \App\Models\Transfer(['company_id' => $c->id, 'branch_id' => $branch, 'date' => '2026-11-04', 'from_account_id' => $this->acc('1114'), 'to_account_id' => $this->acc('1121'), 'amount' => '100']), $this->entry);
        $st = $banking->importStatement(\App\Models\Account::find($this->acc('1121')), [['date' => '2026-11-04', 'description' => 'deposit', 'reference' => null, 'amount' => '100.00']],
            ['date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'opening_balance' => 0, 'closing_balance' => '100'], $this->chief, 'st.csv');
        $cat = \App\Models\AssetCategory::where('company_id', $c->id)->first();
        $asset = app(\App\Services\Accounting\AssetService::class)->create($c, ['branch_id' => $branch, 'asset_category_id' => $cat->id, 'name_ar' => 'سيارة', 'purchase_date' => '2026-01-10', 'cost' => '60000', 'useful_life_months' => 60], $this->chief);
        $this->actingAs($this->chief);
        $t = ['tenant' => $c];
        $urls = [
            Resources\ItemResource::getUrl('index', $t), Resources\ItemResource::getUrl('create', $t),
            Resources\ItemResource::getUrl('view', $t + ['record' => $item]), Resources\ItemResource::getUrl('edit', $t + ['record' => $item]),
            Resources\StockDocumentResource::getUrl('index', $t),
            Resources\StockDocumentResource::getUrl('create', $t + ['type' => 'opening']), Resources\StockDocumentResource::getUrl('create', $t + ['type' => 'landed_cost']),
            Resources\StockDocumentResource::getUrl('view', $t + ['record' => $doc]), Resources\StockDocumentResource::getUrl('edit', $t + ['record' => $draftDoc]),
            Resources\StockDocumentResource::getUrl('view', $t + ['record' => $draftDoc]), Resources\StockDocumentResource::getUrl('view', $t + ['record' => $review]),
            Resources\StockDocumentResource::getUrl('view', $t + ['record' => $prod]), Resources\StockDocumentResource::getUrl('view', $t + ['record' => $proc]),
            Resources\StockDocumentResource::getUrl('create', $t + ['type' => 'production']), Resources\StockDocumentResource::getUrl('create', $t + ['type' => 'processing']),
            Resources\StockDocumentResource::getUrl('create', $t + ['type' => 'count']),
            Pages\StockLots::getUrl($t), Pages\StockLots::getUrl($t + ['state' => 'alert']), Pages\ReorderReport::getUrl($t), \Filament\Pages\Dashboard::getUrl($t),
            Resources\WarehouseResource::getUrl('index', $t), Resources\CostCenterResource::getUrl('index', $t), Resources\ExchangeRateResource::getUrl('index', $t),
            Resources\AssetCategoryResource::getUrl('index', $t),
            Resources\AssetResource::getUrl('index', $t), Resources\AssetResource::getUrl('create', $t),
            Resources\AssetResource::getUrl('view', $t + ['record' => $asset]), Resources\AssetResource::getUrl('edit', $t + ['record' => $asset]),
            Resources\TransferResource::getUrl('index', $t), Resources\TransferResource::getUrl('create', $t),
            Resources\TransferResource::getUrl('view', $t + ['record' => $trf]), Resources\TransferResource::getUrl('edit', $t + ['record' => $trf]),
            Resources\ChequeResource::getUrl('index', $t),
            Resources\BankStatementResource::getUrl('index', $t), Resources\BankStatementResource::getUrl('create', $t),
            Resources\BankStatementResource::getUrl('view', $t + ['record' => $st]),
            Pages\CostCenterReport::getUrl($t), Pages\CashFlow::getUrl($t), Pages\CashMovement::getUrl($t + ['daily' => 1]),
            Pages\StockBalance::getUrl($t), Pages\ItemCard::getUrl($t + ['item' => $item->id]), Pages\SlowMoving::getUrl($t), Pages\FinancialPosition::getUrl($t), Pages\BalanceSheet::getUrl($t), Pages\ItemSalesByCustomer::getUrl($t), Pages\ItemSalesByCustomer::getUrl($t + ['item' => $item->id]), Pages\AssetRegister::getUrl($t),
            Pages\IncomeStatement::getUrl($t + ['cc' => \App\Models\CostCenter::where('company_id', $c->id)->value('id')]),
            Pages\DataImport::getUrl($t),
        ];
        foreach ($urls as $url) {
            $this->assertSame(200, $this->get($url)->status(), $url);
        }
        $this->get(Pages\StockLots::getUrl($t))->assertSee('LOT-1')->assertSee(__('Expires in :n days', ['n' => 2]));
        $this->get(Pages\ReorderReport::getUrl($t))->assertSee('P00001');
        $this->get(Resources\StockDocumentResource::getUrl('view', $t + ['record' => $review]))->assertSee(__('Approve and post'))->assertSee(__('Under review'));
        \Filament\Facades\Filament::setTenant($c);
        $this->assertTrue(\App\Filament\Admin\Widgets\StockAlertsOverview::canView());
        \Livewire\Livewire::test(\App\Filament\Admin\Widgets\StockAlertsOverview::class)->assertSee(__('Items below minimum'))->assertSee(__('Lots expiring soon'));
        \Livewire\Livewire::test(Resources\StockDocumentResource\Pages\ViewStockDocument::class, ['record' => $draftDoc->getRouteKey()])
            ->callAction('fillCount')->callAction('submitCount');
        $this->assertSame('review', $draftDoc->fresh()->status);
        \Livewire\Livewire::test(Resources\StockDocumentResource\Pages\ViewStockDocument::class, ['record' => $draftDoc->getRouteKey()])->callAction('post');
        $this->assertSame('posted', $draftDoc->fresh()->status);
    }

    public function test_admin_can_open_role_and_user_edit_forms(): void
    {
        $admin = \App\Models\User::factory()->create();
        $admin->assignRole('system_admin');
        $admin->companies()->attach($this->company->id);
        $this->actingAs($admin);
        \Filament\Facades\Filament::setTenant($this->company);
        $role = \Spatie\Permission\Models\Role::findByName('data_entry');
        \Livewire\Livewire::test(\App\Filament\Admin\Resources\RoleResource\Pages\ManageRoles::class)
            ->mountTableAction('edit', $role)->assertHasNoTableActionErrors()
            ->assertSee(__(\App\Support\Perm::LABELS[\App\Support\Perm::INVOICES_POST]))
            ->callMountedTableAction()->assertHasNoTableActionErrors();
    }

    public function test_cheques_page_offers_new_received_and_issued_cheque(): void
    {
        $this->actingAs($this->chief);
        $this->get(Resources\ChequeResource::getUrl('index', ['tenant' => $this->company]))
            ->assertOk()->assertSee(__('New received cheque'))->assertSee(__('New issued cheque'));
        $this->get(Resources\VoucherResource::getUrl('create', ['tenant' => $this->company, 'type' => 'payment', 'method' => 'cheque']))
            ->assertOk()->assertSee('"type":"payment"')->assertSee('"payment_method":"cheque"');
    }

    public function test_company_logo_appears_on_report_pdf_print_and_vouchers(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        \Illuminate\Support\Facades\Storage::disk('public')->put('logos/l.png', $png);
        $this->company->update(['logo_path' => 'logos/l.png']);
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $pdf = \Livewire\Livewire::test(Pages\TrialBalance::class)->instance()->pdfBinary();
        $this->assertStringContainsString('/Subtype /Image', $pdf, 'logo embedded in the PDF');
        $this->get(Pages\TrialBalance::getUrl(['tenant' => $this->company]))->assertOk()->assertSee('storage/logos/l.png');
    }

    public function test_invoice_lists_and_single_invoices_download_as_pdf_and_excel(): void
    {
        $this->postedOpening();
        $customer = app(\App\Services\Accounting\PartyService::class)->create($this->company, ['type' => 'customer', 'name_ar' => 'فندق', 'payment_terms_days' => 30], $this->chief);
        $svc = app(\App\Services\Accounting\InvoiceService::class);
        $line = [['account_id' => $this->acc('4111'), 'description' => 'لحم غنم', 'quantity' => 2, 'unit_price' => 100, 'tax_code_id' => $this->tax('SR')]];
        $new = fn ($kind = 'sale') => new \App\Models\Invoice(['company_id' => $this->company->id, 'branch_id' => $this->company->branches()->orderBy('id')->first()->id, 'kind' => $kind, 'payment' => 'credit', 'party_id' => $customer->id, 'date' => '2026-11-05']);
        $inv = $svc->post($svc->saveDraft($new(), $line, $this->entry), $this->accountant);
        $svc->saveDraft($new(), $line, $this->entry);
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);

        $lw = \Livewire\Livewire::test(Resources\SalesInvoiceResource\Pages\ListInvoices::class);
        $lw->callAction('exportPdf')->assertFileDownloaded();
        $lw->callAction('exportExcel')->assertFileDownloaded();
        [$h, $rows] = \App\Services\Documents\InvoiceExport::listRows(\App\Models\Invoice::where('kind', 'sale')->get(), fn ($k) => $k, [], 'x');
        $this->assertSame(21000, end($rows)[7], 'totals row counts the posted invoice only (200 + 5% VAT)');
        $this->assertCount(3, $rows);

        $xlsx = \App\Services\Documents\InvoiceExport::listExcel($this->company, 'T', '', $h, $rows);
        $this->assertStringStartsWith('PK', $xlsx);
        $pdf = \App\Services\Documents\InvoiceExport::invoicePdf($inv);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->get(route('invoice.pdf', [$inv, 'lang' => 'en']))->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="'.\App\Services\Documents\InvoiceExport::fileName($inv, 'pdf', 'en').'"');
        $this->get(route('invoice.pdf', $inv))->assertOk();
        foreach (['ar' => '', 'en' => '-en'] as $lang => $suffix) { // the buttons download through Livewire (SPA links can't open a PDF)
            \Livewire\Livewire::test(Resources\SalesInvoiceResource\Pages\ViewInvoice::class, ['record' => $inv->getRouteKey()])
                ->callAction('pdf_'.$lang)->assertFileDownloaded(str_replace('/', '-', $inv->number).$suffix.'.pdf');
        }
        $en = $this->get(route('invoice.print', [$inv, 'lang' => 'en']))->assertOk()->assertSee('dir="ltr"', false)->assertSee('Tax Invoice')->assertSee('Bill to')->assertSee('Two hundred ten UAE dirhams');
        $this->assertStringNotContainsString('العميل', $en->getContent(), 'English print has no Arabic labels');
        $inv->branch->update(['name_en' => 'Main Branch']);
        $this->get(route('invoice.print', [$inv, 'lang' => 'en']))->assertSee('Main Branch')->assertDontSee($inv->branch->name_ar);

        // continuous pre-printed paper: data only for the dot matrix printer, preview over the form, and the empty form for the print shop
        $data = $this->get(route('invoice.continuous', $inv))->assertOk()->assertSee($inv->display_number)->assertSee('size:241.3mm 279.4mm', false)->getContent();
        $this->assertStringNotContainsString('class="layer form"', $data, 'data only: nothing of the form is printed');
        $this->get(route('invoice.continuous', [$inv, 'mode' => 'preview']))->assertOk()->assertSee('class="layer form"', false)->assertSee($inv->display_number);
        $form = $this->get(route('invoice.form', $this->company))->assertOk()->assertSee('class="layer form"', false)->assertDontSee('Tax Invoice')->getContent();
        $this->assertStringNotContainsString('class="layer data"', $form);
        $this->assertCount(2, \App\Support\ContinuousForm::sheets(range(1, 16)), 'more than 15 lines continue on a second sheet');
        $this->get(route('invoice.continuous', [$inv, 'lang' => 'en']))->assertSee('Tax Invoice'); // the title is printed with the data

        // an invoice without VAT codes is a plain invoice, not a tax invoice
        $plain = $inv->fresh();
        $plain->lines->each(fn ($l) => $l->tax_code_id = null);
        $this->assertSame('أمر تسليم', \App\Support\InvoiceText::title($plain, 'ar'));
        $this->assertSame('Delivery Order', \App\Support\InvoiceText::title($plain, 'en'));
        // continuous paper reads left to right; description is "English / Arabic"
        $this->get(route('invoice.continuous', [$inv, 'mode' => 'preview']))->assertSee('dir="ltr"', false)->assertSee('Amount in words');
        $both = (object) ['description' => 'لحم غنم', 'item' => (object) ['name_en' => 'Lamb']];
        $this->assertSame('Lamb / لحم غنم', \App\Support\InvoiceText::lineDescriptionBoth($both));
        $this->assertSame('لحم غنم', \App\Support\InvoiceText::lineDescriptionBoth((object) ['description' => 'لحم غنم', 'item' => null]));
        // exempt-only lines are not a tax invoice either
        $exempt = $inv->fresh();
        $ex = \App\Models\TaxCode::where('company_id', $inv->company_id)->where('type', 'exempt')->first();
        $exempt->lines->each(fn ($l) => $l->setRelation('taxCode', $ex)->tax_code_id = $ex->id);
        $this->assertSame('Delivery Order', \App\Support\InvoiceText::title($exempt, 'en'));
        $this->assertFalse(\App\Support\InvoiceText::taxable($exempt));
        $this->assertTrue(\App\Support\InvoiceText::taxable($inv->fresh()));
        $this->assertSame('kg', \App\Support\InvoiceText::unit('كغ', 'en'));
        $this->assertSame('كغ', \App\Support\InvoiceText::unit('كغ', 'ar'));
        $this->assertSame('سطل', \App\Support\InvoiceText::unit('سطل', 'en'));
        $ar = $this->get(route('invoice.print', $inv))->assertOk()->assertSee('dir="rtl"', false)->assertSee('فاتورة ضريبية');
        $this->assertStringNotContainsString('Bill to', $ar->getContent(), 'Arabic print has no English labels');
        $sharing = app(\App\Services\Accounting\InvoiceSharing::class);
        $this->assertStringContainsString('lang=en', $sharing->link($inv, 'en'));
        $this->assertStringStartsWith('Dear ', $sharing->defaultMessage($inv, 'en'));
        $this->get($sharing->link($inv, 'en'))->assertOk()->assertSee('Tax Invoice');
        \Livewire\Livewire::test(Resources\PurchaseInvoiceResource\Pages\ListInvoices::class)->callAction('exportPdf')->assertFileDownloaded();
    }

    public function test_lists_show_english_names_in_english(): void
    {
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        \App\Models\Account::where('company_id', $this->company->id)->where('code', '1111')->update(['name_ar' => 'الصندوق الرئيسي', 'name_en' => 'Main Cash Box']);
        app()->setLocale('en');
        \Livewire\Livewire::test(Resources\AccountResource\Pages\ListAccounts::class)->assertSee('Main Cash Box')->assertDontSee('الصندوق الرئيسي');
        app()->setLocale('ar');
        \Livewire\Livewire::test(Resources\AccountResource\Pages\ListAccounts::class)->assertSee('الصندوق الرئيسي');
    }

    public function test_every_list_tab_can_be_opened(): void
    {
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $pages = collect(glob(app_path('Filament/Admin/Resources/*/Pages/List*.php')))
            ->map(fn ($f) => 'App\\Filament\\Admin\\Resources\\'.basename(dirname($f, 2)).'\\Pages\\'.basename($f, '.php'))
            ->filter(fn ($c) => class_exists($c) && method_exists($c, 'getTabs'));
        $checked = 0;
        foreach ($pages as $page) {
            $lw = \Livewire\Livewire::test($page);
            foreach (array_keys($lw->instance()->getTabs()) as $tab) {
                $lw->set('activeTab', $tab)->assertOk();
                $checked++;
            }
        }
        $this->assertGreaterThan(15, $checked);
    }

    public function test_every_report_exports_to_excel_and_pdf(): void
    {
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $pages = collect(glob(app_path('Filament/Admin/Pages/*.php')))->map(fn ($f) => 'App\\Filament\\Admin\\Pages\\'.basename($f, '.php'))
            ->filter(fn ($c) => is_subclass_of($c, \App\Filament\Admin\Pages\ReportPage::class) && ! (new \ReflectionClass($c))->isAbstract())->values();
        $this->assertGreaterThanOrEqual(16, $pages->count());
        foreach ($pages as $page) {
            $lw = \Livewire\Livewire::test($page);
            $this->assertNotNull($lw->instance()->downloadExcel(), $page.' excel');
            $res = $lw->instance()->downloadPdf();
            ob_start();
            $res->sendContent();
            $pdf = ob_get_clean();
            $this->assertStringStartsWith('%PDF', $pdf, $page.' pdf');
            $en = $lw->instance()->inLanguage('en', fn () => $lw->instance()->pdfBinary());
            $this->assertStringStartsWith('%PDF', $en, $page.' english pdf');
        }
    }

    public function test_report_print_opens_the_designed_pdf_inline(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        \Livewire\Livewire::test(Pages\IncomeStatement::class)->callAction('print_ar');
        $files = \Illuminate\Support\Facades\Storage::disk('local')->files('print-reports');
        $this->assertCount(1, $files);
        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('report.print', now()->addHour(), ['file' => basename($files[0]), 'name' => 'x.pdf']);
        $res = $this->get($url)->assertOk();
        $this->assertStringStartsWith('inline', $res->headers->get('Content-Disposition'));
        $this->get(route('report.print', ['file' => basename($files[0])]))->assertForbidden(); // unsigned
    }

    public function test_year_end_screens(): void
    {
        $this->postedOpening();
        $this->vouchers()->post($this->voucher(['type' => 'receipt', 'cash_account_id' => $this->acc('1114'), 'counter_account_id' => $this->acc('4117'), 'amount' => '1000']), $this->accountant);
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $year = $this->company->fiscalYears()->first();

        \Livewire\Livewire::test(Resources\FiscalYearResource\Pages\ListFiscalYears::class)->callTableAction('closeYear', $year)->assertRedirect();
        $closing = \App\Models\JournalEntry::where('type', 'closing')->firstOrFail();
        $this->assertSame('draft', $closing->status);
        $this->get(Resources\JournalEntryResource::getUrl('view', ['record' => $closing]))->assertOk()->assertSee(__('Post closing entry'));

        \Livewire\Livewire::test(Resources\JournalEntryResource\Pages\ViewJournalEntry::class, ['record' => $closing->getRouteKey()])
            ->callAction('postClosing')->assertRedirect();
        $opening = \App\Models\JournalEntry::where('type', 'opening')->where('status', 'draft')->firstOrFail();
        \Livewire\Livewire::test(Resources\JournalEntryResource\Pages\ViewJournalEntry::class, ['record' => $opening->getRouteKey()])
            ->callAction('approveOpening')->assertRedirect();
        $this->assertSame(2, $this->company->fiscalYears()->count());
        $this->get(Resources\FiscalYearResource::getUrl('index'))->assertOk()->assertSee('2027');

        \Livewire\Livewire::test(Resources\FiscalYearResource\Pages\CreateFiscalYear::class)
            ->fillForm(['start_date' => '2028-01-01'])->assertFormSet(['end_date' => '2028-12-31'])
            ->fillForm(['start_date' => '2028-01-01', 'end_date' => '2029-03-31'])->call('create')->assertHasNoFormErrors();
        $this->assertSame(15, \App\Models\FiscalYear::whereDate('start_date', '2028-01-01')->first()->periods()->count());
    }

    public function test_invoice_carries_the_issuers_signature_and_company_stamp(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        \Illuminate\Support\Facades\Storage::disk('local')->put('signatures/a.png', $png);
        \Illuminate\Support\Facades\Storage::disk('local')->put('stamps/c.png', $png);
        $this->accountant->update(['name' => 'سارة', 'name_en' => 'Sara', 'signature_path' => 'signatures/a.png']);
        $this->company->update(['stamp_path' => 'stamps/c.png']);
        $customer = app(\App\Services\Accounting\PartyService::class)->create($this->company, ['type' => 'customer', 'name_ar' => 'عميل', 'payment_terms_days' => 30], $this->accountant);
        $svc = app(\App\Services\Accounting\InvoiceService::class);
        $inv = new \App\Models\Invoice(['company_id' => $this->company->id, 'branch_id' => $this->company->branches()->orderBy('id')->first()->id, 'kind' => 'sale', 'payment' => 'credit', 'party_id' => $customer->id, 'date' => '2026-11-05']);
        $inv = $svc->saveDraft($inv, [['account_id' => $this->acc('4111'), 'description' => 'x', 'quantity' => '1', 'unit_price' => '100', 'tax_code_id' => $this->tax('SR')]], $this->accountant);

        $draft = \App\Support\InvoiceText::signer($inv, 'ar');
        $this->assertNull($draft['signature'], 'no signature on a draft');
        $inv = $svc->post($inv, $this->accountant);
        $s = \App\Support\InvoiceText::signer($inv->fresh(), 'en');
        $this->assertSame('Sara', $s['name']);
        $this->assertStringStartsWith('data:image/png;base64,', $s['signature']);
        $this->assertStringStartsWith('data:image/png;base64,', $s['stamp']);
        $this->assertStringStartsWith('%PDF', \App\Services\Documents\InvoiceExport::invoicePdf($inv->fresh(), 'ar'));
        $this->actingAs($this->chief);
        $this->get(route('invoice.print', [$inv, 'lang' => 'ar']))->assertOk()->assertSee('data:image/png;base64,', false)->assertSee('سارة');
        \Filament\Facades\Filament::setTenant($this->company);
        $this->get(\Filament\Facades\Filament::getProfileUrl())->assertOk()->assertSee(__('Signature'));
    }

    public function test_amount_in_words(): void
    {
        $w = fn ($v, $lang, $cur = 'AED') => \App\Support\AmountInWords::make($v, $cur, $lang);
        $this->assertSame('ألف ومئتان وستون درهم إماراتي', $w('1260.00', 'ar'));
        $this->assertSame('One thousand two hundred sixty UAE dirhams', $w('1260.00', 'en'));
        $this->assertSame('ثلاثة آلاف وخمسة وعشرون درهم إماراتي وخمسون فلس', $w('3025.50', 'ar'));
        $this->assertSame('خمسة عشر ألف درهم إماراتي', $w(15000, 'ar'));
        $this->assertSame('مليونان ومئة وواحد درهم إماراتي', $w(2000101, 'ar'));
        $this->assertSame('Two thousand twenty-five US dollars and five cents', $w('2025.05', 'en', 'USD'));
    }

    public function test_documents_show_who_printed_them_with_their_role(): void
    {
        $u = \App\Models\User::factory()->create(['name' => 'Sara']);
        $u->assignRole('data_entry');
        $this->actingAs($u);
        $this->assertStringStartsWith('طُبعت بواسطة: Sara (مدخل بيانات) · ', \App\Support\InvoiceText::printedBy('ar'));
        $this->assertStringStartsWith('Printed by: Sara (Data entry) · ', \App\Support\InvoiceText::printedBy('en'));
        $u->update(['name' => 'سارة', 'name_en' => 'Sara A.']);
        $this->assertStringStartsWith('طُبعت بواسطة: سارة (مدخل بيانات)', \App\Support\InvoiceText::printedBy('ar'));
        $this->assertStringStartsWith('Printed by: Sara A. (Data entry)', \App\Support\InvoiceText::printedBy('en'));
    }

    public function test_pdf_rows_get_section_total_and_grand_styles(): void
    {
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $page = \Livewire\Livewire::test(Pages\IncomeStatement::class)->instance();
        $t = (fn () => $this->pdfTables())->call($page)[0];
        $this->assertCount(2, $t['headers'], 'empty previous period column dropped');
        $styles = array_column($t['rows'], 'style');
        $this->assertSame('section', $styles[0]);
        $this->assertContains('total', $styles);
        $this->assertSame('grand', end($styles));
        $this->assertSame('(1,815.00)', \App\Support\ReportPdf::cell(-181500)['t']);
    }

    public function test_report_exports_in_english_have_no_arabic(): void
    {
        $this->postedOpening();
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $this->company->update(['name_en' => 'Meat Co']);
        \App\Models\Account::where('company_id', $this->company->id)->update(['name_en' => \DB::raw("concat('Account ', code)")]);
        $lw = \Livewire\Livewire::test(Pages\TrialBalance::class)->set('from', '2026-01-01')->set('to', '2026-12-31')->set('level', 4);
        $xlsx = function (string $lang) use ($lw) {
            ob_start();
            $lw->instance()->inLanguage($lang, fn () => $lw->instance()->downloadExcel())->sendContent();
            $file = tempnam(sys_get_temp_dir(), 'x');
            file_put_contents($file, ob_get_clean());
            $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file)->getActiveSheet();

            return [$sheet, json_encode($sheet->toArray(), JSON_UNESCAPED_UNICODE)];
        };
        [$sheet, $text] = $xlsx('en');
        $this->assertFalse($sheet->getRightToLeft());
        $this->assertStringContainsString('Meat Co', $text);
        $this->assertStringContainsString('Account ', $text);
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $text, 'English export has no Arabic text');
        [$sheet, $text] = $xlsx('ar');
        $this->assertTrue($sheet->getRightToLeft());
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $text);
        $this->assertSame('ar', app()->getLocale(), 'locale restored after an export');
    }

    public function test_report_can_be_sent_by_email_and_whatsapp(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        \Livewire\Livewire::test(\App\Filament\Admin\Pages\TrialBalance::class)
            ->callAction('sendEmail', ['to' => 'owner@example.com', 'message' => 'ميزان المراجعة', 'excel' => true])->assertHasNoActionErrors();
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\ReportMail::class, fn ($m) => $m->hasTo('owner@example.com') && count($m->files) === 2);

        \Livewire\Livewire::test(\App\Filament\Admin\Pages\PartyStatement::class)
            ->callAction('sendWhatsapp', ['phone' => '0501234567', 'message' => 'كشف حساب'])->assertHasNoActionErrors();
        $files = \Illuminate\Support\Facades\Storage::disk('local')->files('shared-reports');
        $this->assertCount(1, $files);
        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('report.shared', now()->addDay(), ['file' => basename($files[0]), 'name' => 'x.pdf']);
        auth()->logout();
        $this->get($url)->assertOk();
        $this->get('/r/'.basename($files[0]))->assertForbidden();
    }

    public function test_data_entry_cannot_open_trial_balance(): void
    {
        $this->actingAs($this->entry);
        $this->get(Pages\TrialBalance::getUrl(['tenant' => $this->company]))->assertForbidden();
    }

    public function test_side_calculator_is_on_every_page(): void
    {
        $this->actingAs($this->entry);
        $this->get(\Filament\Pages\Dashboard::getUrl(['tenant' => $this->company]))->assertOk()
            ->assertSee("\$dispatch('bb-calc-toggle')", false)
            ->assertSee('bbCalc(5)', false)
            ->assertSee(__('Calculator'))
            ->assertSee('requestFullscreen', false);
    }
}
