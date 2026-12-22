<?php

namespace Tests\Feature\Pro;

use App\Exceptions\AccountingException;
use App\Filament\Admin\Pages\GratuityReport;
use App\Filament\Admin\Resources\EmployeeLeaveResource;
use App\Filament\Admin\Resources\EmployeeResource;
use App\Filament\Admin\Resources\EmployeeSettlementResource;
use App\Filament\Admin\Resources\PayrollRunResource;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeLeave;
use App\Models\JournalLine;
use App\Models\PayrollRun;
use App\Models\User;
use App\Services\Hr\Entitlements;
use App\Services\Hr\LeaveService;
use App\Services\Hr\PayrollService;
use App\Services\Hr\SettlementService;
use App\Services\Hr\Wps;
use App\Services\Pro\ProService;
use Filament\Facades\Filament;
use Tests\Feature\Accounting\AccountingTestCase;

class PayrollTest extends AccountingTestCase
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

    private function employee(array $attrs = []): Employee
    {
        return Employee::create($attrs + ['company_id' => $this->company->id, 'name_ar' => 'أحمد علي', 'name_en' => 'Ahmad Ali', 'hire_date' => '2025-01-01', 'basic_salary' => 3000, 'housing_allowance' => 1000]);
    }

    private function leave(Employee $e, string $type, string $from, string $to, bool $approve = true): EmployeeLeave
    {
        $l = EmployeeLeave::create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'type' => $type, 'start_date' => $from, 'end_date' => $to]);

        return $approve ? app(LeaveService::class)->approve($l, $this->pro) : $l;
    }

    private function pay(): array
    {
        return ['paid_on' => '2026-11-30', 'cash_account_id' => $this->acc('1121'), 'payment_method' => 'bank_transfer', 'post' => true];
    }

    /** Lines of an entry as [code => [debit, credit]] (summed). */
    private function entryLines(int $entryId): array
    {
        $out = [];
        foreach (JournalLine::with('account')->where('journal_entry_id', $entryId)->get() as $l) {
            $c = $l->account->code;
            $out[$c] = [round(($out[$c][0] ?? 0) + (float) $l->debit, 2), round(($out[$c][1] ?? 0) + (float) $l->credit, 2)];
        }
        ksort($out);

        return $out;
    }

    public function test_gratuity_and_leave_follow_the_labour_law(): void
    {
        $e = $this->employee(['hire_date' => '2020-01-01']);
        $g = Entitlements::gratuity($e, '2026-12-31');
        $years = 2557 / 365;
        $this->assertEqualsWithDelta($years, $g['years'], 0.001);
        $this->assertSame((int) round(300000 * (21 * 5 + 30 * ($years - 5)) / 30), $g['amount'], '21 days for the first five years, 30 after, on the basic salary');

        $new = $this->employee(['hire_date' => '2026-03-01']);
        $this->assertSame(0, Entitlements::gratuity($new, '2026-11-30')['amount'], 'nothing before one year');
        $this->assertSame(18.0, Entitlements::leave($new, '2026-11-30')['earned'], '9 months: 2 days a month in the first year');

        $this->leave($new, 'annual', '2026-11-01', '2026-11-05');
        $this->assertSame(13.0, Entitlements::leave($new, '2026-11-30')['balance']);

        $carried = $this->employee(['hire_date' => '2015-01-01', 'leave_balance_date' => '2026-06-30', 'leave_balance_days' => 12]);
        $this->leave($carried, 'annual', '2026-03-01', '2026-03-10'); // before the balance date: already in the 12 days
        $this->leave($carried, 'annual', '2026-08-01', '2026-08-04');
        $this->assertEqualsWithDelta(12 + 5 * 30 / 12, Entitlements::leave($carried, '2026-11-30')['earned'], 0.01, 'carried-over balance plus what was earned since');
        $this->assertEqualsWithDelta(12 + 12.5 - 4, Entitlements::leave($carried, '2026-11-30')['balance'], 0.01);

        $old = $this->employee(['hire_date' => '2024-11-01']);
        $this->assertEqualsWithDelta(30 * 25 / 12, Entitlements::leave($old, '2026-11-30')['earned'], 0.01, '30 days a year after the first year');
        $before = Entitlements::gratuity($old, '2026-11-30')['years'];
        $this->leave($old, 'unpaid', '2026-06-01', '2026-06-30');
        $this->assertEqualsWithDelta($before - 30 / 365, Entitlements::gratuity($old, '2026-11-30')['years'], 0.001, 'unpaid leave is not service');
    }

    public function test_payroll_absence_advances_entry_and_payment(): void
    {
        $a = $this->employee();
        app(ProService::class)->approveAccount($a, $this->chief);
        $adv = EmployeeAdvance::create(['company_id' => $this->company->id, 'employee_id' => $a->id, 'date' => '2026-11-02', 'amount' => 1200, 'installments' => 3, 'first_deduction' => '2026-11-01', 'status' => 'unpaid']);
        app(ProService::class)->payAdvance($adv, $this->pay() + ['paid_on' => '2026-11-02'], $this->chief);
        $b = $this->employee(['name_ar' => 'سعيد', 'name_en' => 'Saeed', 'hire_date' => '2026-11-16', 'basic_salary' => 2000, 'housing_allowance' => 0]);
        $this->employee(['name_ar' => 'بلا راتب', 'basic_salary' => 0, 'housing_allowance' => 0]);
        $this->leave($a, 'unpaid', '2026-11-10', '2026-11-11');
        $this->leave($a, 'annual', '2026-11-20', '2026-11-22');

        $svc = app(PayrollService::class);
        try {
            $svc->generate($this->company, 2026, 11, null, $this->pro);
            $this->fail('the officer may not prepare payroll');
        } catch (AccountingException) {
        }
        $run = $svc->generate($this->company, 2026, 11, null, $this->chief);
        $this->assertCount(2, $run->lines, 'employees without a salary are left out');
        $la = $run->lines->firstWhere('employee_id', $a->id);
        $this->assertSame(['28', '3', '3000.00', '1000.00', '266.67', '400.00', '3333.33'], [(string) $la->days, (string) $la->leave_days, $la->basic, $la->allowances, $la->absence, $la->advance_deduction, $la->net]);
        $lb = $run->lines->firstWhere('employee_id', $b->id);
        $this->assertSame(['15', '1000.00', '1000.00'], [(string) $lb->days, $lb->absence, $lb->net], 'hired on the 16th: half a month');

        $svc->updateLine($la, ['overtime' => 150], $this->chief);
        $this->assertSame('3483.33', $la->fresh()->net);
        $this->assertSame('4483.33', $run->fresh()->net);

        try {
            $svc->generate($this->company, 2026, 11, null, $this->chief);
            $this->fail('one payroll a month');
        } catch (AccountingException) {
        }

        $run = $svc->approve($run, $this->chief);
        $this->assertSame(['approved', 'PAY-2026-00001'], [$run->status, $run->journalEntry->number]);
        $gratuity = round(Entitlements::gratuity($a->fresh(), '2026-11-30')['amount'] / 100, 2);
        $this->assertSame([
            '2122' => [0.0, 4483.33],
            '2123' => [0.0, $gratuity],
            '6111' => [1150.0, 0.0],
            '6112' => [$gratuity, 0.0],
            '6115' => [3733.33, 0.0],
            '7001' => [0.0, 400.0],
        ], $this->entryLines($run->journal_entry_id));
        $this->assertSame('400.00', $adv->fresh()->deducted);
        $this->assertSame(80000, $a->fresh()->balanceCents(), 'advance 1200 less the 400 installment');

        try {
            $svc->updateLine($la->fresh(), ['overtime' => 0], $this->chief);
            $this->fail('approved lines are locked');
        } catch (AccountingException) {
        }
        try {
            app(LeaveService::class)->approve(EmployeeLeave::create(['company_id' => $this->company->id, 'employee_id' => $a->id, 'type' => 'unpaid', 'start_date' => '2026-11-25', 'end_date' => '2026-11-25']), $this->pro);
            $this->fail('the month is closed for leaves once its payroll is approved');
        } catch (AccountingException) {
        }

        // next month's provision only adds what was earned since
        $this->assertLessThan(60000, $svc->provisionNeeded($this->company, '2026-12-31'));

        $run = $svc->pay($run, $this->pay(), $this->chief);
        $this->assertSame(['posted', '4483.33', $this->acc('2122')], [$run->voucher->status, $run->voucher->amount, $run->voucher->counter_account_id]);
        $this->assertFalse($run->needsPayment());
        try {
            $svc->cancel($run, $this->chief, 'x');
            $this->fail('cancel the payment first');
        } catch (AccountingException) {
        }

        // payslips, register and the WPS file
        $this->actingAs($this->chief);
        $this->get(PayrollRunResource::getUrl('view', ['record' => $run, 'tenant' => $this->company]))->assertOk()->assertSee('4,483.33');
        $this->get(route('payroll.print', ['run' => $run]))->assertOk()->assertSee('أحمد علي', false);
        $this->get(route('payroll.print', ['run' => $run, 'slips' => 1, 'employee' => $b->id]))->assertOk()->assertSee('1,000.00');
        $this->actingAs($this->pro)->get(route('payroll.print', ['run' => $run]))->assertForbidden();

        try {
            app(Wps::class)->sif($run);
            $this->fail('needs the employer ids');
        } catch (AccountingException) {
        }
        $this->company->update(['mohre_establishment_id' => '1234567890123', 'wps_bank_routing' => '803320101']);
        $a->update(['wps_person_id' => '10012345678901', 'bank_routing_code' => '602620101', 'iban' => 'AE07 0331 2345 6789 0123 456']);
        $b->update(['salary_method' => 'cash']);
        [$name, $body] = app(Wps::class)->sif($run->fresh());
        $this->assertMatchesRegularExpression('/^1234567890123\d{12}\.SIF$/', $name);
        $rows = explode("\r\n", trim($body));
        $this->assertSame('EDR,10012345678901,602620101,AE070331234567890123456,2026-11-01,2026-11-30,28,3333.33,150.00,3', $rows[0]);
        $this->assertStringStartsWith('SCR,1234567890123,803320101,', $rows[1]);
        $this->assertStringEndsWith(',112026,1,3483.33,AED,PAYROLL202611', $rows[1]);
    }

    public function test_cancelling_an_approved_payroll_reverses_it_and_gives_back_the_advance(): void
    {
        $a = $this->employee();
        app(ProService::class)->approveAccount($a, $this->chief);
        $adv = EmployeeAdvance::create(['company_id' => $this->company->id, 'employee_id' => $a->id, 'date' => '2026-10-20', 'amount' => 500, 'installments' => 1, 'status' => 'unpaid']);
        app(ProService::class)->payAdvance($adv, $this->pay() + ['paid_on' => '2026-11-01'], $this->chief);
        $svc = app(PayrollService::class);
        $run = $svc->approve($svc->generate($this->company, 2026, 11, null, $this->chief, provision: false), $this->chief);
        $this->assertSame(['500.00', '0.00'], [$adv->fresh()->deducted, $run->gratuity_provision]);
        $this->assertArrayNotHasKey('2123', $this->entryLines($run->journal_entry_id));

        $run = $svc->cancel($run, $this->chief, 'خطأ');
        $this->assertSame(['cancelled', 'reversed', '0.00'], [$run->status, $run->journalEntry->status, $adv->fresh()->deducted]);
        $this->assertSame(50000, $a->fresh()->balanceCents());
        $again = $svc->generate($this->company, 2026, 11, null, $this->chief);
        $this->assertSame('500.00', $again->lines->first()->advance_deduction, 'the installment is due again');
    }

    public function test_final_settlement(): void
    {
        $e = $this->employee(['hire_date' => '2021-01-01', 'basic_salary' => 5000, 'housing_allowance' => 2000]);
        app(ProService::class)->approveAccount($e, $this->chief);
        $adv = EmployeeAdvance::create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'date' => '2026-11-01', 'amount' => 500, 'installments' => 1, 'status' => 'unpaid']);
        app(ProService::class)->payAdvance($adv, $this->pay() + ['paid_on' => '2026-11-01'], $this->chief);
        $this->leave($e, 'annual', '2026-06-01', '2026-06-20');

        $svc = app(SettlementService::class);
        $s = $svc->create($e, ['last_day' => '2026-11-30', 'reason' => 'resignation', 'salary_due' => 1000], $this->chief);
        $g = Entitlements::gratuity($e, '2026-11-30');
        $l = Entitlements::leave($e, '2026-11-30');
        $this->assertSame([round($g['amount'] / 100, 2), round($l['value'] / 100, 2), 500.0], [(float) $s->gratuity, (float) $s->leave_pay, (float) $s->deductions]);
        $net = round(($g['amount'] + $l['value'] + 100000 - 50000) / 100, 2);
        $this->assertSame($net, (float) $s->net);
        try {
            $svc->create($e, ['last_day' => '2026-11-30', 'reason' => 'resignation'], $this->chief);
            $this->fail('one settlement per employee');
        } catch (AccountingException) {
        }

        $s = $svc->approve($s, $this->chief);
        $this->assertSame('EOS-2026-00001', $s->journalEntry->number);
        $this->assertSame([
            '2122' => [0.0, $net],
            '2123' => [round($g['amount'] / 100, 2), 0.0],
            '6115' => [1000.0, 0.0],
            '6116' => [round($l['value'] / 100, 2), 0.0],
            '7001' => [0.0, 500.0],
        ], $this->entryLines($s->journal_entry_id));
        $this->assertSame(['left', '2026-11-30'], [$e->fresh()->status, $e->fresh()->left_date->toDateString()]);
        $this->assertSame(0, $e->fresh()->balanceCents());

        $s = $svc->pay($s, $this->pay(), $this->chief);
        $this->assertSame('posted', $s->voucher->status);
        $this->actingAs($this->chief)->get(route('settlement.print', ['settlement' => $s]))->assertOk()->assertSee(number_format($net, 2));
        $this->get(EmployeeSettlementResource::getUrl('view', ['record' => $s, 'tenant' => $this->company]))->assertOk();
    }

    public function test_leaves_tickets_and_access(): void
    {
        $e = $this->employee(['ticket_entitlement' => 'yearly', 'ticket_amount' => 1500]);
        $l = $this->leave($e, 'annual', '2026-12-01', '2026-12-25', approve: false);
        $this->assertSame(25, $l->days);
        $l->update(['with_ticket' => true, 'ticket_amount' => 1800]);
        $l = app(LeaveService::class)->approve($l, $this->pro);
        try {
            $this->leave($e, 'sick', '2026-12-20', '2026-12-21');
            $this->fail('overlapping leave');
        } catch (AccountingException) {
        }
        $l = app(LeaveService::class)->payTicket($l, $this->pay(), $this->pro);
        $this->assertSame(['draft', $this->acc('6116'), '1800.00'], [$l->ticketVoucher->status, $l->ticketVoucher->counter_account_id, $l->ticketVoucher->amount], 'the officer drafts; accountants post');
        $this->assertFalse($l->needsTicketPayment());
        $this->assertSame($l->id, $e->currentLeave('2026-12-10')?->id);

        $this->actingAs($this->pro);
        $this->get(route('leave.print', ['leave' => $l]))->assertOk()->assertSee('طلب إجازة')->assertSee('Leave request')->assertSee('رقم الهوية')->assertSee('Employee undertaking')->assertSee('LV-'.str_pad((string) $l->id, 5, '0', STR_PAD_LEFT));
        $adv = EmployeeAdvance::create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'date' => '2026-11-20', 'amount' => 1000, 'installments' => 3, 'status' => 'unpaid']);
        $this->get(route('advance.print', ['advance' => $adv]))->assertOk()->assertSee('طلب سلفة')->assertSee('Advance request')->assertSee('Repayment schedule')->assertSee('2027-02')->assertSee('333.34')
            ->assertSee('أقرّ أنا أحمد علي', false)->assertSee('I, Ahmad Ali, acknowledge', false);
        $this->actingAs($this->entry)->get(route('leave.print', ['leave' => $l]))->assertForbidden();
        $this->actingAs($this->pro);
        $this->assertTrue(EmployeeLeaveResource::canViewAny());
        $this->assertFalse(PayrollRunResource::canViewAny());
        $this->assertFalse(EmployeeSettlementResource::canViewAny());
        $this->get(EmployeeLeaveResource::getUrl('index', ['tenant' => $this->company]))->assertOk();
        $this->get(EmployeeLeaveResource::getUrl('create', ['tenant' => $this->company]))->assertOk();
        $this->get(EmployeeResource::getUrl('view', ['record' => $e, 'tenant' => $this->company]))->assertOk()->assertDontSee('3,000.00');
        $this->get(PayrollRunResource::getUrl('index', ['tenant' => $this->company]))->assertForbidden();

        $this->actingAs($this->chief);
        $this->get(EmployeeResource::getUrl('view', ['record' => $e, 'tenant' => $this->company]))->assertOk()->assertSee('3,000.00');
        $this->get(EmployeeResource::getUrl('edit', ['record' => $e, 'tenant' => $this->company]))->assertOk();
        $this->get(PayrollRunResource::getUrl('index', ['tenant' => $this->company]))->assertOk();
        $this->get(EmployeeSettlementResource::getUrl('index', ['tenant' => $this->company]))->assertOk();
        $this->get(GratuityReport::getUrl(['tenant' => $this->company]))->assertOk()->assertSee('أحمد علي', false);
        $this->actingAs($this->management)->get(GratuityReport::getUrl(['tenant' => $this->company]))->assertOk();
    }
}
