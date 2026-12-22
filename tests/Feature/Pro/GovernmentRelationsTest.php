<?php

namespace Tests\Feature\Pro;

use App\Exceptions\AccountingException;
use App\Filament\Admin\Pages\Renewals as RenewalsPage;
use App\Filament\Admin\Resources\CompanyDocumentResource;
use App\Filament\Admin\Resources\EmployeeAdvanceResource;
use App\Filament\Admin\Resources\EmployeeResource;
use App\Filament\Admin\Resources\JournalEntryResource;
use App\Filament\Admin\Resources\ProChargeResource;
use App\Filament\Admin\Resources\VehicleResource;
use App\Filament\Admin\Resources\VoucherResource;
use App\Models\CompanyDocument;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\ProCharge;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Pro\ProService;
use App\Services\Pro\Renewals;
use Filament\Facades\Filament;
use Tests\Feature\Accounting\AccountingTestCase;

class GovernmentRelationsTest extends AccountingTestCase
{
    private User $pro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pro = User::factory()->create();
        $this->pro->assignRole('pro_officer');
        $this->pro->companies()->attach($this->company);
        Filament::setTenant($this->company);
        $this->postedOpening();
    }

    private function service(): ProService { return app(ProService::class); }

    private function employee(array $attrs = []): Employee
    {
        return Employee::create($attrs + ['company_id' => $this->company->id, 'name_ar' => 'أحمد علي', 'name_en' => 'Ahmad Ali']);
    }

    private function pay(): array
    {
        return ['paid_on' => '2026-11-15', 'cash_account_id' => $this->acc('1121'), 'payment_method' => 'bank_transfer', 'post' => true];
    }

    public function test_officer_sees_only_government_relations(): void
    {
        $this->actingAs($this->pro);
        foreach ([EmployeeResource::class, VehicleResource::class, ProChargeResource::class, EmployeeAdvanceResource::class, CompanyDocumentResource::class] as $r) {
            $this->assertTrue($r::canViewAny(), $r);
            $this->get($r::getUrl('index', ['tenant' => $this->company]))->assertOk();
            $this->get($r::getUrl('create', ['tenant' => $this->company]))->assertOk();
        }
        $this->get(RenewalsPage::getUrl(['tenant' => $this->company]))->assertOk();
        $this->assertFalse(VoucherResource::canViewAny());
        $this->assertFalse(JournalEntryResource::canViewAny());
        $this->get(\Filament\Pages\Dashboard::getUrl(['tenant' => $this->company]))->assertOk();
    }

    public function test_employee_codes_and_document_alerts(): void
    {
        $a = $this->employee(['residency_no' => '784-1', 'residency_expiry' => now()->addDays(10)->toDateString(), 'passport_expiry' => now()->addYears(3)->toDateString()]);
        $b = $this->employee(['name_ar' => 'سعيد', 'emirates_id_expiry' => now()->subDays(2)->toDateString()]);
        $this->employee(['name_ar' => 'سالم', 'residency_expiry' => now()->addDays(5)->toDateString(), 'status' => 'left']);
        $this->assertSame(['E-0001', 'E-0002'], [$a->code, $b->code]);

        Vehicle::create(['company_id' => $this->company->id, 'plate_no' => '12345', 'plate_code' => '5', 'registration_expiry' => now()->addDays(20)->toDateString(), 'insurance_expiry' => now()->addYear()->toDateString()]);
        CompanyDocument::create(['company_id' => $this->company->id, 'kind' => 'lease', 'title' => 'عقد إيجار المستودع', 'end_date' => now()->addDays(50)->toDateString(), 'remind_days' => 60]);
        CompanyDocument::create(['company_id' => $this->company->id, 'kind' => 'permit', 'title' => 'تصريح الدفاع المدني', 'end_date' => now()->addDays(50)->toDateString(), 'remind_days' => 30]);

        $rows = Renewals::rows($this->company->id);
        $this->assertSame([__('Emirates ID'), __('Residency'), __('Registration (mulkiya)'), 'عقد إيجار المستودع'], array_column($rows, 'document'), 'soonest first; left employee and far documents skipped; each document its own reminder');
        $this->assertSame('danger', $rows[0]['color']);
        $this->assertCount(5, Renewals::rows($this->company->id, 60));

        $this->actingAs($this->pro);
        $this->get(EmployeeResource::getUrl('view', ['record' => $a, 'tenant' => $this->company]))->assertOk()->assertSee('784-1')->assertSee(__('Awaiting an accountant\'s approval'));
        $this->get(RenewalsPage::getUrl(['tenant' => $this->company]))->assertOk()->assertSee('عقد إيجار المستودع');
    }

    public function test_fine_on_the_company_drafts_a_payment_voucher_for_the_accountants(): void
    {
        $this->actingAs($this->pro);
        $v = Vehicle::create(['company_id' => $this->company->id, 'plate_no' => '777']);
        $fine = ProCharge::create(['company_id' => $this->company->id, 'kind' => 'traffic_fine', 'date' => '2026-11-14', 'reference_no' => 'F-1', 'authority' => 'Abu Dhabi Police', 'vehicle_id' => $v->id, 'amount' => 400]);

        $fine = $this->service()->pay($fine, $this->pay(), $this->pro);
        $this->assertSame('paid', $fine->status);
        $voucher = $fine->voucher;
        $this->assertSame(['draft', 'payment', $this->acc('6640'), $this->acc('1121'), '400.00'], [$voucher->status, $voucher->type, $voucher->counter_account_id, $voucher->cash_account_id, (string) $voucher->amount], 'the officer may not post: draft for the accountants');
        $this->assertStringContainsString('F-1', $voucher->description);
        $this->assertFalse($fine->needsPayment());

        $t = ['tenant' => $this->company];
        $this->get(ProChargeResource::getUrl('view', ['record' => $fine] + $t))->assertOk()->assertSee(__('awaiting posting'));
        $this->get(ProChargeResource::getUrl('index', $t + ['activeTab' => 'paid']))->assertOk()->assertSee('F-1');
        $this->get(VehicleResource::getUrl('view', ['record' => $v] + $t))->assertOk()->assertSee('777');
        $this->get(ProChargeResource::getUrl('create', $t + ['vehicle' => $v->id]))->assertOk();

        $this->expectException(AccountingException::class);
        $this->service()->pay($fine, $this->pay(), $this->pro);
    }

    public function test_fine_borne_by_the_employee_goes_to_their_account_after_approval_and_is_recovered(): void
    {
        $e = $this->employee();
        $fine = ProCharge::create(['company_id' => $this->company->id, 'kind' => 'traffic_fine', 'date' => '2026-11-14', 'employee_id' => $e->id, 'charged_to' => 'employee', 'amount' => 600]);

        try {
            $this->service()->pay($fine, $this->pay(), $this->chief);
            $this->fail('no account yet');
        } catch (AccountingException $ex) {
            $this->assertSame(__('The account of :e awaits an accountant\'s approval.', ['e' => 'Ahmad Ali'] ) === $ex->getMessage() || str_contains($ex->getMessage(), 'أحمد'), true);
        }

        try {
            $this->service()->approveAccount($e, $this->pro);
            $this->fail('only accountants approve accounts');
        } catch (AccountingException) {
        }
        $e = $this->service()->approveAccount($e, $this->accountant);
        $this->assertSame('7001', $e->party->code);
        $this->assertSame('employee', $e->party->type);
        $this->assertSame($this->acc('7001'), $e->party->account_id);
        $root = \App\Models\Account::find($this->acc('7000'));
        $this->assertSame(['employee_accounts', 'balance_sheet', 'asset', false], [$root->system_key, $root->statement, $root->class, $root->is_postable]);
        $this->assertSame($root->id, $e->party->account->parent_id);
        $this->assertSame($e->name_ar, $e->party->account->name_ar);
        $this->assertSame('7002', $this->service()->approveAccount($this->employee(['name_ar' => 'ثانٍ']), $this->accountant)->party->code);

        $fine = $this->service()->pay($fine->fresh(), $this->pay(), $this->chief);
        $this->assertSame('posted', $fine->voucher->status, 'a user who may post vouchers posts at once');
        $this->assertSame($e->party_id, $fine->voucher->party_id);
        $this->assertSame(60000, $e->fresh()->balanceCents(), 'owed by the employee');
        $this->assertTrue($fine->canRecover());

        $fine = $this->service()->recover($fine, $this->pay(), $this->chief);
        $this->assertSame('receipt', $fine->recoveryVoucher->type);
        $this->assertSame(0, $e->fresh()->balanceCents());
        $this->assertFalse($fine->canRecover());

        $e->update(['name_ar' => 'أحمد علي حسن']);
        $this->assertSame('أحمد علي حسن', $e->party->fresh()->name_ar, 'the account keeps the employee name');
    }

    public function test_advance_paid_on_the_employee_account_and_repaid_in_part(): void
    {
        $e = $this->service()->approveAccount($this->employee(), $this->accountant);
        $adv = EmployeeAdvance::create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'date' => '2026-11-15', 'amount' => 3000, 'installments' => 3]);
        $this->assertEquals(1000, $adv->installmentAmount());

        $adv = $this->service()->payAdvance($adv, $this->pay(), $this->chief);
        $this->assertSame(['paid', 'posted', $e->party_id], [$adv->status, $adv->voucher->status, $adv->voucher->party_id]);
        $this->assertSame(300000, $e->fresh()->balanceCents());

        $this->actingAs($this->pro);
        $this->get(EmployeeAdvanceResource::getUrl('view', ['record' => $adv, 'tenant' => $this->company]))->assertOk()->assertSee('1,000.00');
        $this->get(EmployeeResource::getUrl('view', ['record' => $e, 'tenant' => $this->company]))->assertOk()->assertSee('7001');
        $r = $this->service()->receiveFromEmployee($e, $this->pay() + ['amount' => 1000, 'description' => 'قسط نوفمبر'], $this->chief);
        $this->assertSame('receipt', $r->type);
        $this->assertSame(200000, $e->fresh()->balanceCents());

        // a cancelled payment voucher frees the advance to be paid again
        $this->vouchers()->cancel($adv->voucher, $this->chief, 'خطأ');
        $this->assertTrue($adv->fresh()->needsPayment());
    }

    public function test_cancel_and_files_are_private(): void
    {
        $this->actingAs($this->pro);
        $fine = ProCharge::create(['company_id' => $this->company->id, 'kind' => 'parking', 'date' => '2026-11-14', 'amount' => 150, 'files' => ['receipt' => 'pro/x/receipt.png']]);
        $this->service()->cancel($fine, $this->pro, 'waived');
        $this->assertSame('cancelled', $fine->fresh()->status);

        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::disk('local')->put('pro/x/receipt.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        $this->get(route('pro.file', ['type' => 'charge', 'id' => $fine->id, 'key' => 'receipt']))->assertOk();
        $this->actingAs($this->entry);
        $this->get(route('pro.file', ['type' => 'charge', 'id' => $fine->id, 'key' => 'receipt']))->assertForbidden();
    }

    public function test_duplicate_emirates_id_passport_or_plate_asks_before_saving(): void
    {
        $this->actingAs($this->pro);
        $this->employee(['emirates_id_no' => '784-1990-1111111-1', 'passport_no' => 'P123']);
        $page = \Livewire\Livewire::test(EmployeeResource\Pages\CreateEmployee::class)
            ->fillForm(['name_ar' => 'موظف ثانٍ', 'emirates_id_no' => '784-1990-1111111-1', 'status' => 'active'])
            ->call('create')
            ->assertActionMounted('confirmDuplicate');
        $this->assertSame(1, Employee::count(), 'nothing saved until confirmed');
        $page->callMountedAction();
        $this->assertSame(2, Employee::where('emirates_id_no', '784-1990-1111111-1')->count(), 'confirmed: saved');

        \Livewire\Livewire::test(EmployeeResource\Pages\CreateEmployee::class)
            ->fillForm(['name_ar' => 'موظف ثالث', 'passport_no' => 'P123', 'status' => 'active'])
            ->call('create')->assertActionMounted('confirmDuplicate');
        $this->assertSame(0, Employee::where('name_ar', 'موظف ثالث')->count(), 'cancelled: not saved');

        \Livewire\Livewire::test(EmployeeResource\Pages\CreateEmployee::class)
            ->fillForm(['name_ar' => 'موظف رابع', 'passport_no' => 'P999', 'status' => 'active'])
            ->call('create')->assertHasNoFormErrors()->assertActionNotMounted('confirmDuplicate');
        $this->assertSame(1, Employee::where('name_ar', 'موظف رابع')->count(), 'no duplicate: saved at once');

        Vehicle::create(['company_id' => $this->company->id, 'plate_no' => '12345', 'plate_emirate' => 'AUH', 'plate_code' => '5']);
        \Livewire\Livewire::test(VehicleResource\Pages\CreateVehicle::class)
            ->fillForm(['plate_no' => '12345', 'plate_emirate' => 'DXB', 'plate_code' => 'A', 'status' => 'active'])
            ->call('create')->assertActionMounted('confirmDuplicate');
        $this->assertSame(1, Vehicle::where('plate_no', '12345')->count());
    }

    public function test_marketing_and_apps_fees_go_to_their_expense_accounts(): void
    {
        foreach (['marketing' => '6310', 'software' => '6240', 'phone_bills' => '6230'] as $kind => $code) {
            $fee = ProCharge::create(['company_id' => $this->company->id, 'kind' => $kind, 'date' => '2026-11-14', 'amount' => 300]);
            $voucher = $this->service()->pay($fee, $this->pay(), $this->chief)->voucher;
            $this->assertSame($this->acc($code), $voucher->counter_account_id, $kind);
            $this->assertSame('posted', $voucher->status);
        }
    }

    public function test_payment_voucher_shows_the_receipt_attached_to_the_transaction(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::disk('local')->put('pro/y/receipt.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        $fee = ProCharge::create(['company_id' => $this->company->id, 'kind' => 'residency', 'date' => '2026-11-14', 'authority' => 'ICP', 'amount' => 750, 'files' => ['receipt' => 'pro/y/receipt.png']]);
        $voucher = $this->service()->pay($fee, ['post' => false] + $this->pay(), $this->pro)->voucher;
        $this->assertSame('pro/y/receipt.png', $voucher->attachedReceipt());

        $this->actingAs($this->accountant); // an accountant without government relations access still sees it on the voucher
        $this->get(VoucherResource::getUrl('view', ['record' => $voucher, 'tenant' => $this->company]))->assertOk()
            ->assertSee('إيصال الدفع المرفق')->assertSee(route('voucher.receipt', $voucher), false);
        $this->get(route('voucher.receipt', $voucher))->assertOk()->assertHeader('Content-Type', 'image/png');

        $other = $this->voucher(['type' => 'payment', 'amount' => 10, 'cash_account_id' => $this->acc('1121'), 'counter_account_id' => $this->acc('6113')]);
        $this->get(VoucherResource::getUrl('view', ['record' => $other, 'tenant' => $this->company]))->assertOk()->assertDontSee('إيصال الدفع المرفق');
        $this->get(route('voucher.receipt', $other))->assertNotFound();
    }
}
