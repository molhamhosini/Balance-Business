<?php

namespace Tests\Feature\Accounting;

use App\Exceptions\AccountingException;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Voucher;
use App\Services\Accounting\EInvoiceService;
use App\Services\Accounting\InvoiceService;
use App\Services\Accounting\PartyService;
use App\Services\Accounting\ReportService;
use App\Support\Money;

/** Phase 2: customers & suppliers, invoices, VAT per line, allocations, aging, e-invoicing. */
class InvoicingTest extends AccountingTestCase
{
    private ?InvoiceService $svc = null;

    private function invoices(): InvoiceService { return $this->svc ??= app(InvoiceService::class); }

    private function party(string $type, array $attrs = []): Party
    {
        return app(PartyService::class)->create($this->company, $attrs + ['type' => $type, 'name_ar' => $type === 'customer' ? 'فندق الواحة' : 'مزرعة النخيل', 'payment_terms_days' => 30], $this->accountant);
    }

    private function invoice(string $kind, Party $p, array $lines, array $attrs = []): Invoice
    {
        $inv = new Invoice($attrs + ['company_id' => $this->company->id, 'branch_id' => $this->company->branches()->orderBy('id')->first()->id, 'kind' => $kind, 'payment' => 'credit', 'party_id' => $p->id, 'date' => '2026-11-05']);

        return $this->invoices()->saveDraft($inv, $lines, $this->entry);
    }

    private function line(string $acc, string $qty, string $price, ?string $tax = 'SR'): array
    {
        return ['account_id' => $this->acc($acc), 'description' => 'لحم', 'quantity' => $qty, 'unit_price' => $price, 'tax_code_id' => $tax ? $this->tax($tax) : null];
    }

    public function test_credit_sale_posts_customer_revenue_and_output_vat_per_line(): void
    {
        $c = $this->party('customer');
        $inv = $this->invoice('sale', $c, [$this->line('4111', '10.5', '33.3333'), $this->line('4113', '1', '200', 'ZR')]);
        $this->assertSame('350.00', $inv->lines[0]->net); // 10.5 × 33.3333 = 349.99965 → 350.00
        $this->assertSame('17.50', $inv->tax_total);
        $this->assertSame('567.50', $inv->total);
        $this->assertSame('2026-12-05', $inv->due_date->toDateString());

        $inv = $this->invoices()->post($inv, $this->accountant);
        $this->assertSame('INV-2026-00001', $inv->number);
        $lines = $inv->journalEntry->lines->keyBy(fn ($l) => $l->account->code);
        $this->assertSame('567.50', $lines['1131']->debit);
        $this->assertSame($c->id, $lines['1131']->party_id);
        $this->assertSame('350.00', $lines['4111']->credit);
        $this->assertSame('17.50', $lines['2131']->credit);
        $this->assertSame(56750, $c->balance());
        $this->assertSame('not_paid', $inv->paymentState());

        $vat = app(ReportService::class)->vat201($this->company, '2026-11-01', '2026-11-30');
        $this->assertSame(35000, $vat['1.1']['amount']);
        $this->assertSame(1750, $vat['1.1']['vat']);
        $this->assertSame(20000, $vat['4']['amount']);
    }

    public function test_quotation_is_numbered_never_posts_and_converts_to_a_draft_invoice(): void
    {
        $c = $this->party('customer');
        $q = $this->invoice('quotation', $c, [$this->line('4111', '10', '50')]);
        $this->assertSame('QT-2026-00001', $q->number);
        $this->assertSame('draft', $q->status);
        $this->assertSame('2026-12-05', $q->due_date->toDateString()); // valid 30 days
        $this->assertNull($q->journal_entry_id);
        $this->assertSame(0, $c->balance());
        $this->assertTrue($q->isSendable());

        try {
            $this->invoices()->post($q, $this->accountant);
            $this->fail('A quotation must not post.');
        } catch (\App\Exceptions\AccountingException) {
        }

        $q = $this->invoices()->markQuotationSent($q, $this->entry);
        $this->assertSame('sent', $q->status);
        $q = $this->invoices()->saveDraft($q->fresh(), [$this->line('4111', '12', '50')], $this->entry); // still editable once sent
        $this->assertSame('sent', $q->status);
        $this->assertSame('QT-2026-00001', $q->number);
        $this->assertSame('630.00', $q->total);

        $inv = $this->invoices()->convertQuotation($q, $this->entry);
        $this->assertSame('sale', $inv->kind);
        $this->assertSame('draft', $inv->status);
        $this->assertSame($q->id, $inv->quotation_id);
        $this->assertSame('630.00', $inv->total);
        $this->assertSame('converted', $q->fresh()->status);
        $this->expectException(\App\Exceptions\AccountingException::class);
        $this->invoices()->saveDraft($q->fresh(), [$this->line('4111', '1', '1')], $this->entry);
    }

    public function test_quotation_can_be_cancelled_and_not_converted_after(): void
    {
        $q = $this->invoice('quotation', $this->party('customer'), [$this->line('4111', '1', '100')]);
        $this->invoices()->cancelQuotation($q, $this->entry, 'السعر تغير');
        $this->assertSame('cancelled', $q->fresh()->status);
        $this->assertFalse($q->fresh()->isSendable());
        $this->expectException(\App\Exceptions\AccountingException::class);
        $this->invoices()->convertQuotation($q->fresh(), $this->entry);
    }

    public function test_quotation_can_be_deleted_even_when_sent_unless_invoiced(): void
    {
        $c = $this->party('customer');
        $first = $this->invoice('quotation', $c, [$this->line('4111', '1', '100')]);
        $second = $this->invoices()->markQuotationSent($this->invoice('quotation', $c, [$this->line('4111', '1', '100')]), $this->entry);
        $this->actingAs($this->entry);
        \Filament\Facades\Filament::setTenant($this->company);
        $view = \App\Filament\Admin\Resources\SalesInvoiceResource\Pages\ViewInvoice::class;
        \Livewire\Livewire::test($view, ['record' => $second->id])->callAction('deleteQuotation')->assertRedirect();
        $this->assertNull(Invoice::find($second->id));
        $this->assertSame('QT-2026-00002', $this->invoice('quotation', $c, [$this->line('4111', '1', '100')])->number); // the number is used again

        $inv = $this->invoices()->convertQuotation($first, $this->entry);
        \Livewire\Livewire::test($view, ['record' => $first->id])->assertActionHidden('deleteQuotation');
        \Livewire\Livewire::test($view, ['record' => $inv->id])->assertActionHidden('deleteQuotation');
        $this->expectException(\App\Exceptions\AccountingException::class);
        $this->invoices()->deleteQuotation($first->fresh(), $this->entry);
    }

    public function test_purchase_order_never_posts_and_converts_to_a_draft_bill(): void
    {
        $s = $this->party('supplier');
        $po = $this->invoice('purchase_order', $s, [$this->line('5111', '10', '20')]);
        $this->assertSame('PO-2026-00001', $po->number);
        $this->assertTrue($po->isQuotation());
        $this->assertNull($po->supplier_invoice_number);
        $this->assertNull($po->journal_entry_id);
        $this->assertSame(0, $s->balance());
        try {
            $this->invoices()->post($po, $this->accountant);
            $this->fail('A purchase order must not post.');
        } catch (\App\Exceptions\AccountingException) {
        }
        $po = $this->invoices()->markQuotationSent($po, $this->entry);
        $bill = $this->invoices()->convertQuotation($po, $this->entry);
        $this->assertSame('purchase', $bill->kind);
        $this->assertSame('draft', $bill->status);
        $this->assertSame($po->id, $bill->quotation_id);
        $this->assertSame('210.00', $bill->total);
        $this->assertSame('converted', $po->fresh()->status);
        $bill = $this->invoices()->post($bill, $this->accountant);
        $this->assertSame('posted', $bill->status);
        $this->assertStringStartsWith('BILL-', $bill->number);

        $po2 = $this->invoice('purchase_order', $s, [$this->line('5111', '1', '5')]);
        $this->assertSame('PO-2026-00002', $po2->number);
        $this->invoices()->cancelQuotation($po2, $this->entry);
        $this->assertSame('cancelled', $po2->fresh()->status);
    }

    public function test_cash_sale_debits_the_cash_box(): void
    {
        $inv = $this->invoice('sale', $this->party('customer'), [$this->line('4113', '2', '50')], ['payment' => 'cash', 'cash_account_id' => $this->acc('1111')]);
        $inv = $this->invoices()->post($inv, $this->accountant);
        $this->assertSame('105.00', $inv->journalEntry->lines->firstWhere('account_id', $this->acc('1111'))->debit);
        $this->assertSame('paid', $inv->paymentState());
    }

    public function test_purchase_with_input_vat_and_duplicate_supplier_invoice_blocked(): void
    {
        $s = $this->party('supplier');
        $bill = $this->invoice('purchase', $s, [$this->line('5111', '1', '1000')], ['supplier_invoice_number' => 'F-77']);
        $bill = $this->invoices()->post($bill, $this->accountant);
        $this->assertSame('BILL-2026-00001', $bill->number);
        $lines = $bill->journalEntry->lines->keyBy(fn ($l) => $l->account->code);
        $this->assertSame('1050.00', $lines['2111']->credit);
        $this->assertSame('50.00', $lines['1161']->debit);
        $this->assertSame(-105000, $s->balance());

        $this->expectException(AccountingException::class);
        $this->invoice('purchase', $s, [$this->line('5111', '1', '10')], ['supplier_invoice_number' => 'F-77']);
    }

    public function test_purchase_invoice_number_is_automatic_and_sequential_when_left_empty(): void
    {
        $s = $this->party('supplier');
        $a = $this->invoice('purchase', $s, [$this->line('5111', '1', '100')]);
        $b = $this->invoice('purchase', $s, [$this->line('5111', '1', '200')]);
        $this->assertSame('INV-2026-10001', $a->supplier_invoice_number);
        $this->assertSame('INV-2026-10002', $b->supplier_invoice_number);
        $this->assertSame('INV-2026-10003', app(\App\Services\Accounting\SequenceService::class)->peekSupplierInvoice($this->company->id, 2026));
        $this->assertSame('INV-2026-10001', $this->invoices()->post($a, $this->accountant)->supplier_invoice_number);
        // a new year starts its own series
        $this->assertSame('INV-2027-10001', $this->invoice('purchase', $s, [$this->line('5111', '1', '50')], ['date' => '2027-01-05'])->supplier_invoice_number);
    }

    public function test_reverse_charge_purchase_self_assesses_and_fills_boxes_3_and_10(): void
    {
        $s = $this->party('supplier', ['country' => 'GB']);
        $bill = $this->invoices()->post($this->invoice('purchase', $s, [$this->line('6111', '1', '2000', 'RC')], ['supplier_invoice_number' => 'UK-1']), $this->accountant);
        $this->assertSame('2000.00', $bill->total); // supplier is paid the net only
        $vat = app(ReportService::class)->vat201($this->company, '2026-11-01', '2026-11-30');
        $this->assertSame(200000, $vat['3']['amount']);
        $this->assertSame(10000, $vat['3']['vat']);
        $this->assertSame(200000, $vat['10']['amount']);
        $this->assertSame(10000, $vat['10']['vat']);
        $this->assertSame(0, $vat['14']['vat']);
    }

    public function test_vat_return_box_14_is_positive_and_says_refundable_when_input_exceeds_output(): void
    {
        $s = $this->party('supplier');
        $this->invoices()->post($this->invoice('purchase', $s, [$this->line('6111', '1', '1000', 'SR')], ['supplier_invoice_number' => 'P-1']), $this->accountant);
        $vat = app(ReportService::class)->vat201($this->company, '2026-11-01', '2026-11-30');
        $this->assertSame(5000, $vat['14']['vat']);
        $this->assertTrue($vat['14']['refundable']);
        $this->assertSame(ReportService::VAT_REFUNDABLE_LABEL, ReportService::vat201Labels($vat)['14']);

        $c = $this->party('customer');
        $this->invoices()->post($this->invoice('sale', $c, [$this->line('4111', '1', '3000', 'SR')]), $this->accountant);
        $vat = app(ReportService::class)->vat201($this->company, '2026-11-01', '2026-11-30');
        $this->assertSame(10000, $vat['14']['vat']);
        $this->assertFalse($vat['14']['refundable']);
        $this->assertSame(ReportService::VAT201_LABELS['14'], ReportService::vat201Labels($vat)['14']);
    }

    public function test_trade_license_expiry_is_flagged_everywhere(): void
    {
        $expired = $this->party('customer', ['is_company' => true, 'license_number' => 'CN-123', 'license_expiry_date' => now()->subDays(3)->toDateString()]);
        $soon = $this->party('supplier', ['is_company' => true, 'license_number' => 'CN-9', 'license_expiry_date' => now()->addDays(10)->toDateString()]);
        $valid = $this->party('customer', ['name_ar' => 'شركة سارية', 'is_company' => true, 'license_number' => 'CN-1', 'license_expiry_date' => now()->addYear()->toDateString()]);
        $person = $this->party('customer', ['name_ar' => 'فرد', 'license_expiry_date' => now()->subYear()->toDateString()]); // not a company: ignored

        $this->assertSame('expired', $expired->licenseStatus());
        $this->assertSame('expiring', $soon->licenseStatus());
        $this->assertSame('valid', $valid->licenseStatus());
        $this->assertNull($person->licenseStatus());
        $this->assertEqualsCanonicalizing([$expired->id, $soon->id], Party::licenseAlerts()->pluck('id')->all());

        // Selling to a customer whose license expired: the invoice posts, with a warning.
        $this->invoices()->post($this->invoice('sale', $expired, [$this->line('4111', '1', '200')]), $this->accountant);
        $this->assertContains($expired->licenseWarning(), $this->invoices()->warnings);
        $this->assertStringContainsString('CN', 'CN'.$expired->license_number);

        // Dashboard widget and the party page.
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $this->get(\Filament\Pages\Dashboard::getUrl(['tenant' => $this->company]))->assertOk();
        \Livewire\Livewire::test(\App\Filament\Admin\Widgets\LicenseAlerts::class)->assertCanSeeTableRecords([$expired, $soon])->assertCanNotSeeTableRecords([$valid, $person]);
        $this->get(\App\Filament\Admin\Resources\CustomerResource::getUrl('view', ['record' => $expired, 'tenant' => $this->company]))->assertOk()->assertSee('CN-123');
    }

    public function test_due_date_fills_from_payment_terms_and_stays_editable(): void
    {
        $c = $this->party('customer', ['payment_terms_days' => 45]);
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $page = \Livewire\Livewire::test(\App\Filament\Admin\Resources\SalesInvoiceResource\Pages\CreateInvoice::class)
            ->fillForm(['date' => '2026-11-10'])->fillForm(['party_id' => $c->id])
            ->assertFormSet(['due_date' => '2026-12-25'])
            ->fillForm(['date' => '2026-11-20'])->assertFormSet(['due_date' => '2027-01-04'])
            ->fillForm(['kind' => 'quotation'])->assertFormSet(['due_date' => '2026-12-20']);
        $page->fillForm(['kind' => 'sale', 'due_date' => '2026-12-01'])->assertFormSet(['due_date' => '2026-12-01']); // edited by hand
    }

    public function test_saving_an_invoice_posts_it_at_once_for_the_data_entry_user(): void
    {
        $c = $this->party('customer', ['credit_limit' => 1000, 'credit_limit_action' => 'block']);
        $this->assertFalse($this->entry->can(\App\Support\Perm::INVOICES_POST));
        $this->actingAs($this->entry);
        \Filament\Facades\Filament::setTenant($this->company);
        $create = \App\Filament\Admin\Resources\SalesInvoiceResource\Pages\CreateInvoice::class;
        $edit = \App\Filament\Admin\Resources\SalesInvoiceResource\Pages\EditInvoice::class;
        $line = fn ($price) => [['account_id' => $this->acc('4111'), 'description' => 'x', 'quantity' => 1, 'unit_price' => $price, 'tax_code_id' => $this->tax('SR')]];
        $form = fn ($price, $kind = 'sale') => ['kind' => $kind, 'party_id' => $c->id, 'date' => '2026-11-10', 'due_date' => '2026-12-10', 'payment' => 'credit', 'branch_id' => $this->company->branches()->value('id'), 'lines' => $line($price)];

        \Livewire\Livewire::test($create)->fillForm($form(100))->call('create')->assertHasNoFormErrors();
        $inv = Invoice::latest('id')->first();
        $this->assertSame('posted', $inv->status);
        $this->assertSame($this->entry->id, $inv->posted_by);
        $this->assertSame('posted', $inv->journalEntry->status);

        \Livewire\Livewire::test(\App\Filament\Admin\Resources\SalesInvoiceResource\Pages\ViewInvoice::class, ['record' => $inv->id])
            ->assertActionHasUrl('new', \App\Filament\Admin\Resources\SalesInvoiceResource::getUrl('create', ['kind' => 'sale']));

        // Refused (credit limit): nothing is saved and the form stays open; it can still be kept as a draft.
        $page = \Livewire\Livewire::test($create)->fillForm($form(5000))->call('create')->assertNoRedirect()->assertNotified(__('Rejected'));
        $this->assertSame(1, Invoice::count());
        $page->call('createDraft')->assertHasNoFormErrors();
        $draft = Invoice::latest('id')->first();
        $this->assertSame('draft', $draft->status);

        // Saving a draft from its edit page posts it too.
        \Livewire\Livewire::test($edit, ['record' => $draft->id])->fillForm(['lines' => $line(200)])->call('saveDraft')->assertHasNoFormErrors();
        $this->assertSame('draft', $draft->fresh()->status);
        \Livewire\Livewire::test($edit, ['record' => $draft->id])->call('save')->assertHasNoFormErrors();
        $this->assertSame('posted', $draft->fresh()->status);
        $this->assertEquals(210, $draft->fresh()->total);

        // A quotation is only saved; posted invoices still need the posting permission to be edited or confirmed.
        \Livewire\Livewire::test($create)->fillForm($form(100, 'quotation'))->call('create')->assertHasNoFormErrors();
        $this->assertSame('draft', Invoice::where('kind', 'quotation')->first()->status);
        $this->assertFalse(\App\Filament\Admin\Resources\SalesInvoiceResource::canEdit($inv));
    }

    public function test_customer_form_saves_the_trade_license_with_its_copy(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $file = \Illuminate\Http\UploadedFile::fake()->create('license.pdf', 100, 'application/pdf');
        \Livewire\Livewire::test(\App\Filament\Admin\Resources\CustomerResource\Pages\CreateParty::class)
            ->fillForm(['name_ar' => 'شركة الأمل', 'is_company' => true, 'license_number' => 'CN-555', 'license_issue_date' => '2025-01-01', 'license_expiry_date' => '2027-01-01', 'license_file' => $file])
            ->call('create')->assertHasNoFormErrors();
        $p = Party::where('name_ar', 'شركة الأمل')->firstOrFail();
        $this->assertTrue($p->is_company);
        $this->assertSame('2027-01-01', $p->license_expiry_date->toDateString());
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($p->license_file);

        \Livewire\Livewire::test(\App\Filament\Admin\Resources\CustomerResource\Pages\CreateParty::class)
            ->fillForm(['name_ar' => 'شركة بلا رخصة', 'is_company' => true])->call('create')->assertHasFormErrors(['license_number' => 'required', 'license_expiry_date' => 'required']);
    }

    public function test_customer_with_branches_groups_their_invoices(): void
    {
        $main = $this->party('customer', ['name_ar' => 'مطعم ومطبخ السعودي', 'has_branches' => true]);
        $mussafah = $this->party('customer', ['name_ar' => 'السعودي المصفح', 'parent_id' => $main->id]);
        $dubai = $this->party('customer', ['name_ar' => 'السعودي دبي', 'parent_id' => $main->id]);
        $other = $this->party('customer', ['name_ar' => 'عميل آخر']);
        $this->assertSame($main->code.'-01', $mussafah->code);
        $this->assertSame($main->code.'-02', $dubai->code);
        $this->assertSame(substr($main->code, 0, -1).((int) substr($main->code, -1) + 1), $other->code, 'branches do not use up main codes');

        // the main account itself cannot be invoiced
        try {
            $this->invoice('sale', $main, [$this->line('4111', '1', '100')]);
            $this->fail('invoiced a main account');
        } catch (AccountingException $e) {
            $this->assertStringContainsString('مطعم ومطبخ السعودي', $e->getMessage());
        }

        $this->invoices()->post($this->invoice('sale', $mussafah, [$this->line('4111', '1', '100')]), $this->accountant);
        $this->invoices()->post($this->invoice('sale', $dubai, [$this->line('4111', '2', '100')]), $this->accountant);
        $this->assertSame(10500, $mussafah->balance());
        $this->assertSame(31500, $main->fresh()->balance(), 'main account = all branches');

        $all = app(\App\Services\Accounting\ReportService::class)->partyStatement($main->fresh(), '2026-01-01', '2026-12-31');
        $this->assertCount(2, $all['rows']);
        $this->assertTrue($all['branches']);
        $this->assertStringContainsString('السعودي دبي', $all['rows'][1]['branch']);
        $one = app(\App\Services\Accounting\ReportService::class)->partyStatement($mussafah, '2026-01-01', '2026-12-31');
        $this->assertCount(1, $one['rows']);

        $this->actingAs($this->chief);
        \Filament\Facades\Filament::setTenant($this->company);
        $this->get(\App\Filament\Admin\Resources\CustomerResource::getUrl('view', ['record' => $main, 'tenant' => $this->company]))
            ->assertOk()->assertSee('السعودي المصفح')->assertSee('السعودي دبي')->assertSee(__('Add branch'));
        \Livewire\Livewire::test(\App\Filament\Admin\Resources\CustomerResource\Pages\CreateParty::class)
            ->fillForm(['name_ar' => 'السعودي الرويس', 'parent_id' => $main->id])->call('create')->assertHasNoFormErrors();
        $this->assertSame($main->code.'-03', Party::where('name_ar', 'السعودي الرويس')->value('code'));
        \Livewire\Livewire::test(\App\Filament\Admin\Pages\PartyStatement::class, ['party' => (string) $main->id])->assertSee('السعودي دبي');
    }

    public function test_credit_limit_warns_or_blocks(): void
    {
        $warn = $this->party('customer', ['credit_limit' => '100', 'credit_limit_action' => 'warn']);
        $this->invoices()->post($this->invoice('sale', $warn, [$this->line('4111', '1', '200')]), $this->accountant);
        $this->assertNotEmpty($this->invoices()->warnings);

        $block = $this->party('customer', ['name_ar' => 'مطعم', 'credit_limit' => '100', 'credit_limit_action' => 'block']);
        $inv = $this->invoice('sale', $block, [$this->line('4111', '1', '200')]);
        try {
            $this->invoices()->post($inv, $this->accountant);
            $this->fail('limit not enforced');
        } catch (AccountingException) {
        }
        $this->assertSame('posted', $this->invoices()->post($inv, $this->chief)->status); // chief may override
    }

    public function test_credit_note_reverses_vat_and_settles_the_invoice(): void
    {
        $this->travelTo('2026-11-20'); // the credit note is dated today
        $c = $this->party('customer');
        $inv = $this->invoices()->post($this->invoice('sale', $c, [$this->line('4111', '4', '100')]), $this->accountant);
        $cn = $this->invoices()->makeReturn($inv, $this->entry);
        $this->assertSame('4114', $cn->lines[0]->account->code);
        $cn = $this->invoices()->post($cn, $this->accountant);
        $this->assertSame('CN-2026-00001', $cn->number);
        $this->assertSame(0, $c->balance());
        $this->assertSame('paid', $inv->fresh()->paymentState());
        $vat = app(ReportService::class)->vat201($this->company, '2026-11-01', '2026-11-30');
        $this->assertSame(0, $vat['1.1']['vat']);
    }

    public function test_payment_allocation_partial_then_full_and_advance(): void
    {
        $this->postedOpening();
        $c = $this->party('customer');
        $inv = $this->invoices()->post($this->invoice('sale', $c, [$this->line('4111', '1', '1000')]), $this->accountant);
        $v = $this->invoices()->registerPayment($inv, ['date' => '2026-11-20', 'cash_account_id' => $this->acc('1114'), 'amount' => '400'], $this->entry, $this->vouchers());
        $this->assertSame('draft', $v->status); // data entry may not post vouchers: someone else posts it
        $v = $this->vouchers()->post($v, $this->accountant);
        $this->assertSame('RV-2026-00001', $v->number);
        $this->assertSame($c->id, $v->journalEntry->lines->firstWhere('account_id', $this->acc('1131'))->party_id);
        $this->assertSame('partial', $inv->fresh()->paymentState());
        $this->assertSame(65000, $inv->fresh()->openCents());

        // Receipt larger than the invoice: the rest stays as an advance (unapplied) for the customer.
        $v2 = $this->vouchers()->post($this->voucher(['type' => 'receipt', 'party_id' => $c->id, 'cash_account_id' => $this->acc('1114'), 'counter_account_id' => $this->acc('4111'), 'amount' => '1000', 'tax_code_id' => $this->tax('OS')]), $this->accountant);
        $this->assertSame($this->acc('1131'), $v2->counter_account_id, 'party forces its control account');
        $this->invoices()->allocate($v2, [$inv->id => '650'], $this->accountant);
        $this->assertSame('paid', $inv->fresh()->paymentState());
        $this->assertSame(35000, $this->invoices()->unallocatedCents($v2));
        $this->assertSame(-35000, $c->balance());

        $aging = app(ReportService::class)->aging($this->company, 'customer', '2026-11-30');
        $this->assertSame(-35000, $aging['totals']['unapplied']);
        $this->assertSame(-35000, $aging['totals']['total']);

        // Over-allocation rejected
        $inv2 = $this->invoices()->post($this->invoice('sale', $c, [$this->line('4111', '1', '100')]), $this->accountant);
        $this->expectException(AccountingException::class);
        $this->invoices()->allocate($v2, [$inv2->id => '400'], $this->accountant);
    }

    public function test_voucher_settles_the_invoices_chosen_on_it_when_posted(): void
    {
        $this->postedOpening();
        $c = $this->party('customer');
        $a = $this->invoices()->post($this->invoice('sale', $c, [$this->line('4111', '1', '1000')]), $this->accountant); // 1,050.00
        $b = $this->invoices()->post($this->invoice('sale', $c, [$this->line('4111', '1', '200')]), $this->accountant);  // 210.00
        $this->assertSame([$a->id, $b->id], $this->invoices()->openInvoicesFor($c->id, 'receipt')->pluck('id')->all());
        $this->assertCount(0, $this->invoices()->openInvoicesFor($c->id, 'payment'));

        $v = $this->voucher(['type' => 'receipt', 'party_id' => $c->id, 'cash_account_id' => $this->acc('1114'), 'counter_account_id' => $this->acc('1131'), 'amount' => '1160', 'tax_code_id' => $this->tax('OS'),
            'planned_allocations' => [['invoice_id' => $a->id, 'amount' => '1050'], ['invoice_id' => $b->id, 'amount' => '110']]]);
        $this->assertSame('draft', $v->status);
        $this->assertSame('not_paid', $a->fresh()->paymentState(), 'nothing is settled before posting');

        $this->vouchers()->post($v, $this->accountant);
        $this->assertSame('paid', $a->fresh()->paymentState());
        $this->assertSame('partial', $b->fresh()->paymentState());
        $this->assertSame(10000, $b->fresh()->openCents());
        $this->assertSame(0, $this->invoices()->unallocatedCents($v->fresh()));

        // More than the open balance, or more than the voucher, is rejected on save.
        $this->expectException(AccountingException::class);
        $this->voucher(['type' => 'receipt', 'party_id' => $c->id, 'cash_account_id' => $this->acc('1114'), 'counter_account_id' => $this->acc('1131'), 'amount' => '50', 'tax_code_id' => $this->tax('OS'),
            'planned_allocations' => [['invoice_id' => $b->id, 'amount' => '100']]]);
    }

    public function test_aging_buckets_by_due_date_and_statement(): void
    {
        $c = $this->party('customer', ['payment_terms_days' => 0]);
        $this->invoices()->post($this->invoice('sale', $c, [$this->line('4111', '1', '100', null)], ['date' => '2026-08-01']), $this->accountant);
        $this->invoices()->post($this->invoice('sale', $c, [$this->line('4111', '1', '200', null)], ['date' => '2026-11-20']), $this->accountant);
        $a = app(ReportService::class)->aging($this->company, 'customer', '2026-11-30');
        $this->assertSame(10000, $a['rows'][0]['90+']);
        $this->assertSame(20000, $a['rows'][0]['8-15']);
        $st = app(ReportService::class)->partyStatement($c, '2026-11-01', '2026-11-30');
        $this->assertSame(10000, $st['opening']);
        $this->assertSame(30000, $st['closing']);
    }

    public function test_posted_invoice_locked_and_einvoiced_cannot_be_cancelled(): void
    {
        $inv = $this->invoices()->post($this->invoice('sale', $this->party('customer', ['trn' => '100000000000003']), [$this->line('4111', '1', '100')]), $this->accountant);
        try {
            $inv->update(['total' => 1]);
            $this->fail('edit allowed');
        } catch (AccountingException) {
        }
        $xml = app(EInvoiceService::class)->toUbl($inv);
        $this->assertStringContainsString('<cbc:ID>INV-2026-00001</cbc:ID>', $xml);
        $this->assertStringContainsString('100000000000003', $xml);
        $this->assertNotNull(simplexml_load_string($xml));
        $inv = $inv->fresh();
        app(EInvoiceService::class)->setStatus($inv, 'sent', $this->chief, 'ASP-1');
        $this->expectException(AccountingException::class);
        $this->invoices()->cancel($inv->fresh(), $this->chief, 'error');
    }

    public function test_posted_invoice_can_be_edited_and_its_entry_follows(): void
    {
        $c = $this->party('customer');
        $inv = $this->invoices()->post($this->invoice('sale', $c, [$this->line('4111', '1', '100')]), $this->accountant);
        $entryId = $inv->journal_entry_id;

        $inv->fill(['date' => '2026-11-07']);
        $inv = $this->invoices()->amend($inv, [$this->line('4111', '3', '100')], $this->accountant);
        $this->assertSame('posted', $inv->status);
        $this->assertSame('INV-2026-00001', $inv->number);
        $this->assertSame('315.00', $inv->total);
        $this->assertSame($entryId, $inv->journal_entry_id);
        $entry = $inv->journalEntry;
        $this->assertSame('INV-2026-00001', $entry->number);
        $this->assertSame('2026-11-07', $entry->date->toDateString());
        $lines = $entry->lines->keyBy(fn ($l) => $l->account->code);
        $this->assertSame('315.00', $lines['1131']->debit);
        $this->assertSame('15.00', $lines['2131']->credit);
        $this->assertSame(31500, $c->balance());
        $this->assertSame(1500, app(ReportService::class)->vat201($this->company, '2026-11-01', '2026-11-30')['1.1']['vat']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'amended', 'auditable_id' => $entry->id]);

        // its entry cannot be edited directly: only through the invoice
        try {
            $this->posting()->amendPosted($entry, [], [], $this->chief);
            $this->fail('generated entry edited directly');
        } catch (AccountingException) {
        }
        // a data-entry user cannot edit a posted invoice
        try {
            $this->invoices()->amend($inv, [$this->line('4111', '1', '100')], $this->entry);
            $this->fail('data entry edited a posted invoice');
        } catch (AccountingException) {
        }
    }

    public function test_posted_invoice_edit_respects_payments_and_e_invoicing(): void
    {
        $c = $this->party('customer');
        $inv = $this->invoices()->post($this->invoice('sale', $c, [$this->line('4111', '4', '100')]), $this->accountant);
        $this->postedOpening();
        $v = $this->invoices()->registerPayment($inv, ['date' => '2026-11-20', 'cash_account_id' => $this->acc('1114'), 'amount' => '300'], $this->entry, $this->vouchers());
        $this->vouchers()->post($v, $this->accountant);
        $this->assertSame('partial', $inv->fresh()->paymentState());
        try {
            $this->invoices()->amend($inv->fresh(), [$this->line('4111', '1', '100')], $this->accountant);
            $this->fail('total below payments allowed');
        } catch (AccountingException) {
        }
        $this->assertSame('420.00', $inv->fresh()->total);
        $inv = $this->invoices()->amend($inv->fresh(), [$this->line('4111', '3', '100')], $this->accountant);
        $this->assertSame('315.00', $inv->total);
        $this->assertSame('partial', $inv->paymentState());

        app(EInvoiceService::class)->setStatus($inv, 'sent', $this->chief, 'ASP-1');
        $this->expectException(AccountingException::class);
        $this->invoices()->amend($inv->fresh(), [$this->line('4111', '2', '100')], $this->accountant);
    }

    public function test_cancel_reverses_entry_and_vat(): void
    {
        $c = $this->party('customer');
        $inv = $this->invoices()->post($this->invoice('sale', $c, [$this->line('4111', '1', '100')]), $this->accountant);
        $this->invoices()->cancel($inv, $this->chief, 'wrong customer');
        $this->assertSame('cancelled', $inv->fresh()->status);
        $this->assertSame(0, $c->balance());
        $this->assertSame(0, app(ReportService::class)->vat201($this->company, '2026-11-01', '2026-11-30')['1.1']['vat']);
    }

    public function test_party_codes_are_sequential_under_control_account_and_tax_class_applies(): void
    {
        $a = $this->party('customer');
        $b = $this->party('customer', ['name_ar' => 'ب', 'tax_code_id' => $this->tax('ZR')]);
        $s = $this->party('supplier');
        $this->assertSame('1131-0001', $a->code);
        $this->assertSame('1131-0002', $b->code);
        $this->assertSame('2111-0001', $s->code);
        $this->assertSame($this->tax('SR'), $a->tax_code_id);
        $inv = $this->invoice('sale', $b, [['account_id' => $this->acc('4111'), 'description' => 'x', 'quantity' => 1, 'unit_price' => 100]]);
        $this->assertSame('0.00', $inv->tax_total, 'zero-rated customer');
        $b->update(['name_ar' => 'اسم جديد', 'trn' => '100000000000003']); // names and TRNs stay editable
        $this->assertSame('اسم جديد', $b->fresh()->name_ar);
    }

    public function test_data_entry_cannot_post_invoices(): void
    {
        $inv = $this->invoice('sale', $this->party('customer'), [$this->line('4111', '1', '100')]);
        $this->expectException(AccountingException::class);
        $this->invoices()->post($inv, $this->entry);
    }

    public function test_sales_by_customer_and_purchases_by_supplier_reports(): void
    {
        $c1 = $this->party('customer');
        $c2 = $this->party('customer', ['name_ar' => 'مطعم الشام']);
        $post = fn ($inv) => $this->invoices()->post($inv, $this->accountant);
        $post($this->invoice('sale', $c1, [$this->line('4111', '10', '100'), $this->line('4113', '1', '200', 'ZR')]));
        $post($this->invoice('sale', $c2, [$this->line('4111', '2', '50')]));
        $post($this->invoice('sale_return', $c1, [$this->line('4111', '1', '100')]));
        $this->invoice('sale', $c2, [$this->line('4111', '9', '999')]); // draft: left out
        $s = $this->party('supplier');
        $post($this->invoice('purchase', $s, [$this->line('5111', '4', '25')]));

        \Filament\Facades\Filament::setTenant($this->company);
        $page = new \App\Filament\Admin\Pages\SalesByCustomer;
        $page->from = '2026-11-01';
        $page->to = '2026-11-30';
        [$sum, $detail] = $page->tables();
        $this->assertCount(3, $sum['rows']); // nothing chosen: both customers + total
        $this->assertSame([__('Total'), '', ['t' => '3', 'n' => true], 120000, 5000, 125000], end($sum['rows'])['cells']);
        $return = collect($detail['rows'])->first(fn ($r) => str_starts_with($r['cells'][1]['t'] ?? '', 'CN-'));
        $this->assertSame([-10000, -500, -10500], array_slice($return['cells'], 4)); // the return is subtracted
        $this->assertCount(4, $detail['rows']); // 3 posted documents + total

        $page->party = (string) $c2->id;
        $this->assertSame([10000, 500, 10500], array_slice(end($page->tables()[0]['rows'])['cells'], 3));

        $page = new \App\Filament\Admin\Pages\PurchasesBySupplier;
        $page->from = '2026-11-01';
        $page->to = '2026-11-30';
        [$sum, $detail] = $page->tables();
        $this->assertSame([10000, 500, 10500], array_slice(end($sum['rows'])['cells'], 3));
        $this->assertCount(8, $detail['headers']); // includes the supplier invoice number

        $this->actingAs($this->chief);
        $this->get(\App\Filament\Admin\Pages\SalesByCustomer::getUrl(['tenant' => $this->company]))->assertOk()->assertSee('مطعم الشام');
        $this->get(\App\Filament\Admin\Pages\PurchasesBySupplier::getUrl(['tenant' => $this->company]))->assertOk();
    }

    public function test_customer_and_supplier_balance_pages(): void
    {
        $c1 = $this->party('customer');
        $c2 = $this->party('customer', ['name_ar' => 'مطعم الشام']);
        $idle = $this->party('customer', ['name_ar' => 'عميل بلا حركة']);
        $post = fn ($inv) => $this->invoices()->post($inv, $this->accountant);
        $post($this->invoice('sale', $c1, [$this->line('4111', '10', '100'), $this->line('4113', '1', '200', 'ZR')]));
        $post($this->invoice('sale', $c2, [$this->line('4111', '2', '50')]));
        $post($this->invoice('sale_return', $c1, [$this->line('4111', '1', '100')]));
        $this->invoice('sale', $c2, [$this->line('4111', '9', '999')]); // draft: left out
        $s = $this->party('supplier');
        $post($this->invoice('purchase', $s, [$this->line('5111', '4', '25')]));

        \Filament\Facades\Filament::setTenant($this->company);
        $page = new \App\Filament\Admin\Pages\CustomerBalances;
        $page->to = now()->toDateString();
        $rows = $page->tables()[0]['rows'];
        $this->assertCount(3, $rows); // two customers with a balance + total; the idle one is hidden
        $byName = collect($rows)->mapWithKeys(fn ($r) => [is_array($r['cells'][1]) ? $r['cells'][1]['t'] : $r['cells'][0] => $r['cells']]);
        $this->assertSame('1,145.00', $byName[$c1->name][5]['t']); // 1,250 sold - 105 returned
        $this->assertSame([125000, 10500], array_slice($byName[$c1->name], 3, 2));
        $this->assertSame('1,250.00', end($rows)['cells'][5]['t']);
        $this->assertSame(\App\Support\Money::toCents('1250'), $page->data()['totals']['balance']); // fils, divided once

        $page->zero = true;
        $this->assertCount(4, $page->tables()[0]['rows']);

        $page = new \App\Filament\Admin\Pages\SupplierBalances;
        $page->to = now()->toDateString();
        $rows = $page->tables()[0]['rows'];
        $this->assertSame('105.00', $rows[0]['cells'][5]['t']); // we owe the supplier: shown positive

        $this->actingAs($this->chief);
        $t = ['tenant' => $this->company];
        $this->get(\App\Filament\Admin\Pages\CustomerBalances::getUrl($t))->assertOk()->assertSee('مطعم الشام')->assertDontSee('عميل بلا حركة');
        $this->get(\App\Filament\Admin\Pages\SupplierBalances::getUrl($t))->assertOk();
    }
}
