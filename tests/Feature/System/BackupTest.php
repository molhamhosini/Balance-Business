<?php

namespace Tests\Feature\System;

use App\Filament\Admin\Pages\Backups;
use App\Filament\Admin\Pages\DataImport;
use App\Models\AuditLog;
use App\Services\System\BackupService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Feature\Accounting\AccountingTestCase;

class BackupTest extends AccountingTestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/bb-backup-test-'.uniqid();
        File::ensureDirectoryExists($this->storage.'/app');
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function svc(): BackupService
    {
        return app(BackupService::class);
    }

    public function test_create_list_and_path_validation(): void
    {
        $name = $this->svc()->create('manual', 'قبل الإقفال');
        $this->assertMatchesRegularExpression('/-\d{4}-\d{2}-\d{2}_\d{6}-manual\.sql\.gz$/', $name);
        $list = $this->svc()->list();
        $this->assertCount(1, $list);
        $this->assertSame('manual', $list[0]['tag']);
        $this->assertSame('قبل الإقفال', $list[0]['note']);
        $this->assertGreaterThan(100, $list[0]['size']);

        $this->expectException(\InvalidArgumentException::class);
        $this->svc()->path('../../.env');
    }

    public function test_page_is_admin_only_and_creates_a_backup(): void
    {
        Filament::setTenant($this->company);
        $this->actingAs($this->entry);
        $this->assertFalse(Backups::canAccess());

        $admin = \App\Models\User::factory()->create();
        $admin->assignRole('system_admin');
        $admin->companies()->attach($this->company);
        $this->actingAs($admin);
        $this->get(Backups::getUrl(['tenant' => $this->company]))->assertOk()->assertSee(__('Create backup now'));
        Livewire::test(Backups::class)->callAction('create', ['note' => 'test'])->assertHasNoActionErrors();
        $this->assertCount(1, $this->svc()->list());
        $name = $this->svc()->list()[0]['name'];
        Livewire::test(Backups::class)->callAction('download', ['current_password' => 'wrong-password'], arguments: ['name' => $name])->assertHasActionErrors(['current_password']);
        Livewire::test(Backups::class)->callAction('download', ['current_password' => 'password'], arguments: ['name' => $name])->assertFileDownloaded($name);
        Livewire::test(Backups::class)->callAction('delete', ['current_password' => 'wrong-password'], arguments: ['name' => $name]);
        $this->assertCount(1, $this->svc()->list());
        Livewire::test(Backups::class)->callAction('delete', ['current_password' => 'password'], arguments: ['name' => $name]);
        $this->assertCount(0, $this->svc()->list());
    }

    public function test_import_takes_a_backup_first(): void
    {
        Filament::setTenant($this->company);
        $this->actingAs($this->chief);
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $book->getActiveSheet()->fromArray([['code', 'name_ar'], ['', 'عميل جديد']]);
        $rel = 'imports/c.xlsx';
        File::ensureDirectoryExists(dirname(\Illuminate\Support\Facades\Storage::disk('local')->path($rel)));
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save(\Illuminate\Support\Facades\Storage::disk('local')->path($rel));
        Livewire::test(DataImport::class)->set('data.type', 'customers')->set('data.file', [$rel])->call('import');
        $tags = array_column($this->svc()->list(), 'tag');
        $this->assertSame(['before-import'], $tags);
        \Illuminate\Support\Facades\Storage::disk('local')->delete($rel);
    }

    public function test_restore_round_trip_keeps_a_safety_copy(): void
    {
        $name = $this->svc()->create('manual');
        DB::table('companies')->where('id', $this->company->id)->update(['name_ar' => 'اسم بعد النسخة']);

        $safety = $this->svc()->restore($name);

        $this->assertSame('شركة الذبائح', DB::table('companies')->where('id', $this->company->id)->value('name_ar'));
        $this->assertStringEndsWith('-before-restore.sql.gz', $safety);
        $this->assertContains($safety, array_column($this->svc()->list(), 'name'));
        $this->assertTrue(AuditLog::where('action', 'restored')->exists());
        // the restore ran DDL (implicit commit): rebuild the test database for the next tests
        RefreshDatabaseState::$migrated = false;
    }

    public function test_delete_invoices_command_removes_only_the_invoices(): void
    {
        $svc = app(\App\Services\Accounting\InvoiceService::class);
        $parties = app(\App\Services\Accounting\PartyService::class);
        $branch = $this->company->branches()->value('id');
        $this->postedOpening();
        $customer = $parties->create($this->company, ['type' => 'customer', 'name_ar' => 'عميل', 'payment_terms_days' => 30], $this->accountant);
        $supplier = $parties->create($this->company, ['type' => 'supplier', 'name_ar' => 'مورد', 'payment_terms_days' => 30], $this->accountant);
        $item = \App\Models\Item::create(['company_id' => $this->company->id, 'code' => 'P1', 'name_ar' => 'صنف', 'unit' => 'كغ', 'track_lots' => true, 'shelf_life_days' => 20,
            'inventory_account_id' => $this->acc('1146'), 'cogs_account_id' => $this->acc('5111'), 'sales_account_id' => $this->acc('4117'), 'tax_code_id' => $this->tax('SR')]);
        $make = fn (string $kind, $party, array $line, array $a = []) => $svc->saveAndPost(new \App\Models\Invoice($a + ['company_id' => $this->company->id, 'branch_id' => $branch, 'kind' => $kind, 'payment' => 'credit', 'party_id' => $party->id, 'date' => '2026-11-05']), [$line], $this->accountant);
        $make('purchase', $supplier, ['item_id' => $item->id, 'quantity' => '10', 'unit_price' => '20']);
        $sale = $make('sale', $customer, ['item_id' => $item->id, 'quantity' => '4', 'unit_price' => '50']);
        $svc->post($svc->makeReturn($sale, $this->accountant), $this->accountant);
        $cancelled = $make('sale', $customer, ['item_id' => $item->id, 'quantity' => '1', 'unit_price' => '50']);
        $svc->cancel($cancelled, $this->chief, 'خطأ');
        $paid = $make('sale', $customer, ['item_id' => $item->id, 'quantity' => '1', 'unit_price' => '100']);
        $voucher = $svc->registerPayment($paid, ['amount' => '105', 'date' => '2026-11-06', 'cash_account_id' => $this->acc('1121'), 'payment_method' => 'bank_transfer'], $this->accountant, $this->vouchers());
        $quotation = $svc->saveDraft(new \App\Models\Invoice(['company_id' => $this->company->id, 'branch_id' => $branch, 'kind' => 'quotation', 'payment' => 'credit', 'party_id' => $customer->id, 'date' => '2026-11-05']), [['item_id' => $item->id, 'quantity' => '1', 'unit_price' => '50']], $this->accountant);
        $svc->convertQuotation($quotation, $this->accountant);

        // Purchases alone would leave the sales without stock: refused, nothing deleted.
        $before = \App\Models\Invoice::count();
        $this->artisan('app:delete-invoices', ['--only' => 'purchases', '--force' => true])->assertFailed();
        $this->assertSame($before, \App\Models\Invoice::count());

        $this->artisan('app:delete-invoices')->expectsConfirmation('Delete these invoices with their entries and stock moves? A backup is taken first.', 'no')->assertFailed();
        $this->assertSame($before, \App\Models\Invoice::count());

        $this->artisan('app:delete-invoices')->expectsConfirmation('Delete these invoices with their entries and stock moves? A backup is taken first.', 'yes')->assertSuccessful();
        $this->assertSame([$quotation->id], \App\Models\Invoice::pluck('id')->all());
        $this->assertSame('sent', $quotation->fresh()->status);
        $this->assertSame(0, \App\Models\StockMove::count());
        $this->assertSame(0, \App\Models\StockLot::count());
        $this->assertSame(0, \App\Models\Allocation::count());
        $this->assertEquals(0, $item->fresh()->qty_on_hand);
        $this->assertEquals(0, $item->fresh()->stock_value);
        // only the opening entry and the payment are left, and the payment is now an advance of the customer
        $this->assertSame('posted', $voucher->fresh()->status);
        $this->assertSame(2, \App\Models\JournalEntry::count());
        $this->assertSame(-10500, $customer->fresh()->balance());
        $this->assertEquals(0, $supplier->fresh()->balance());
        // numbering starts again
        $this->assertSame('INV-2026-00001', $make('sale', $customer, ['account_id' => $this->acc('4111'), 'description' => 'x', 'quantity' => 1, 'unit_price' => 10])->number);
    }

    public function test_delete_vouchers_command_frees_what_they_paid(): void
    {
        $svc = app(\App\Services\Accounting\InvoiceService::class);
        $this->postedOpening();
        $customer = app(\App\Services\Accounting\PartyService::class)->create($this->company, ['type' => 'customer', 'name_ar' => 'عميل', 'payment_terms_days' => 30], $this->accountant);
        $inv = $svc->saveAndPost(new \App\Models\Invoice(['company_id' => $this->company->id, 'branch_id' => $this->company->branches()->value('id'), 'kind' => 'sale', 'payment' => 'credit', 'party_id' => $customer->id, 'date' => '2026-11-05']),
            [['account_id' => $this->acc('4111'), 'description' => 'x', 'quantity' => 1, 'unit_price' => 100, 'tax_code_id' => $this->tax('SR')]], $this->accountant);
        $receipt = $svc->registerPayment($inv, ['amount' => '105', 'date' => '2026-11-06', 'cash_account_id' => $this->acc('1121'), 'payment_method' => 'bank_transfer'], $this->accountant, $this->vouchers());
        $pay = function () {
            $charge = \App\Models\ProCharge::create(['company_id' => $this->company->id, 'kind' => 'phone_bills', 'date' => '2026-11-07', 'amount' => 50, 'charged_to' => 'company', 'status' => 'unpaid']);
            app(\App\Services\Pro\ProService::class)->pay($charge, ['paid_on' => '2026-11-07', 'cash_account_id' => $this->acc('1121'), 'payment_method' => 'bank_transfer', 'post' => true], $this->chief);

            return $charge->fresh();
        };
        $cancelled = $pay();
        $this->vouchers()->cancel($cancelled->voucher, $this->chief, 'خطأ');
        $live = $pay();
        $this->assertSame('PV-2026-00002', $live->voucher->number);

        // cancelled ones only
        $this->artisan('app:delete-vouchers', ['--only' => 'cancelled'])->expectsConfirmation('Delete these 1 vouchers with their entries? A backup is taken first.', 'yes')->assertSuccessful();
        $this->assertEqualsCanonicalizing([$receipt->id, $live->voucher_id], \App\Models\Voucher::pluck('id')->all());
        $this->assertSame('unpaid', $cancelled->fresh()->status);
        $this->assertSame('paid', $live->fresh()->status);
        $this->assertSame(0, \App\Models\JournalEntry::where('type', 'reversal')->count());
        $this->assertSame('PV-2026-00003', $pay()->voucher->number); // continues after the last one in use

        // all of them
        $this->artisan('app:delete-vouchers', ['--force' => true])->assertSuccessful();
        $this->assertSame(0, \App\Models\Voucher::count());
        $this->assertSame(2, \App\Models\JournalEntry::count()); // the opening entry and the invoice
        $this->assertSame(10500, $inv->fresh()->openCents());
        $this->assertSame('unpaid', $live->fresh()->status);
        $this->assertSame('PV-2026-00001', $pay()->voucher->number);
    }
}
