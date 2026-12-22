<?php

namespace Tests\Feature\Accounting;

use App\Models\Account;

class AccountOptionsTest extends AccountingTestCase
{
    public function test_debit_and_credit_nature_and_account_type_follow_the_chosen_statement(): void
    {
        $parent = Account::find($this->acc('6100'));
        $a = Account::create(['company_id' => $this->company->id, 'parent_id' => $parent->id, 'code' => '6199', 'name_ar' => 'حساب تجريبي', 'nature' => 'both', 'statement' => 'balance_sheet', 'is_postable' => true]);
        $this->assertSame(['both', 'balance_sheet', 'asset'], [$a->nature, $a->statement, $a->class]);

        $a->update(['statement' => 'income_statement']);
        $this->assertSame('expense', $a->fresh()->class);

        $a->update(['nature' => 'credit', 'statement' => 'balance_sheet']);
        $this->assertSame('liability', $a->fresh()->class);

        $this->assertSame('asset', Account::find($this->acc('1154'))->class, 'existing accounts keep their class');
    }

    public function test_a_main_account_can_be_added_without_a_parent(): void
    {
        $this->actingAs($this->accountant);
        \Filament\Facades\Filament::setTenant($this->company);
        \Livewire\Livewire::test(\App\Filament\Admin\Resources\AccountResource\Pages\CreateAccount::class)
            ->fillForm(['parent_id' => null, 'code' => '8000', 'name_ar' => 'حسابات نظامية', 'nature' => 'both', 'statement' => 'balance_sheet', 'is_active' => true])
            ->call('create')->assertHasNoFormErrors();
        $a = Account::where('company_id', $this->company->id)->where('code', '8000')->firstOrFail();
        $this->assertSame([1, null, 'asset', 'balance_sheet', 'both'], [$a->level, $a->parent_id, $a->class, $a->statement, $a->nature]);
    }
}
