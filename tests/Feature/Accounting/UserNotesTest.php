<?php

namespace Tests\Feature\Accounting;

use App\Filament\Admin\Resources\UserNoteResource\Pages\ManageUserNotes;
use App\Filament\Admin\Widgets\DueReminders;
use App\Livewire\ReminderBell;
use App\Models\UserNote;
use Filament\Facades\Filament;
use Livewire\Livewire;

class UserNotesTest extends AccountingTestCase
{
    private function note(array $attrs = []): UserNote
    {
        return UserNote::create($attrs + ['company_id' => $this->company->id, 'user_id' => $this->accountant->id, 'title' => 'راجع القيد']);
    }

    public function test_reminder_dates_privacy_and_repeat(): void
    {
        $this->travelTo('2026-12-10');
        $vat = $this->note(['title' => 'إقرار الضريبة', 'due_date' => '2026-12-28', 'remind_days_before' => 3, 'repeat' => 'quarterly']);
        $this->assertSame('2026-12-25', $vat->remind_on->toDateString());
        $today = $this->note(['due_date' => '2026-12-10']);
        $this->note(['title' => 'ملاحظة بلا تاريخ']);
        $this->note(['user_id' => $this->chief->id, 'title' => 'خاصة بالرئيس', 'due_date' => '2026-12-01']);
        $this->note(['user_id' => $this->chief->id, 'title' => 'مشتركة', 'due_date' => '2026-12-05', 'is_shared' => true]);

        // own due note + shared one; the chief's private note stays private
        $this->assertSame(2, UserNote::dueCount($this->accountant, $this->company->id));
        $this->assertSame(2, UserNote::dueCount($this->chief, $this->company->id));

        $today->snooze('2026-12-12');
        $this->assertSame('2026-12-10', $today->fresh()->due_date->toDateString(), 'snooze keeps the due date');
        $this->assertSame(1, UserNote::dueCount($this->accountant, $this->company->id));

        $this->travelTo('2026-12-26');
        $vat->refresh()->complete();
        $this->assertSame('open', $vat->status);
        $this->assertSame('2027-03-28', $vat->due_date->toDateString());
        $this->assertSame('2027-03-25', $vat->remind_on->toDateString());
        $today->refresh()->complete();
        $this->assertSame('done', $today->status);
    }

    public function test_screens_bell_and_widget(): void
    {
        $this->travelTo('2026-12-10');
        $this->note(['title' => 'موعد الضريبة', 'due_date' => '2026-12-09']);
        $private = $this->note(['user_id' => $this->chief->id, 'title' => 'سر الرئيس', 'due_date' => '2026-12-09']);
        Filament::setTenant($this->company);

        Livewire::test(ManageUserNotes::class)->assertSee('موعد الضريبة')->assertDontSee('سر الرئيس')
            ->callAction('create', ['title' => 'ملاحظة جديدة', 'category' => 'review', 'due_date' => '2026-12-20', 'remind_days_before' => 2, 'repeat' => 'none'])
            ->assertHasNoActionErrors();
        $new = UserNote::where('title', 'ملاحظة جديدة')->sole();
        $this->assertSame($this->accountant->id, $new->user_id);
        $this->assertSame($this->company->id, $new->company_id);
        $this->assertSame('2026-12-18', $new->remind_on->toDateString());
        $this->assertFalse(\App\Filament\Admin\Resources\UserNoteResource::canEdit($private));

        Livewire::test(ReminderBell::class)->assertSeeHtml('bb-chat-badge');
        $this->assertTrue(DueReminders::canView());
        Livewire::test(DueReminders::class)->assertSee('موعد الضريبة')->assertDontSee('سر الرئيس');
        $this->get(\App\Filament\Admin\Resources\UserNoteResource::getUrl('index'))->assertOk()->assertSee(__('Notes and reminders'));
    }
}
