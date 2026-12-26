<?php

namespace App\Filament\Admin\Resources\JournalEntryResource\Pages;

use App\Filament\Admin\Resources\JournalEntryResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewJournalEntry extends ViewRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = JournalEntryResource::class;

    public function getTitle(): string
    {
        return __('Journal entry').' '.$this->record->display_number;
    }

    protected function getHeaderActions(): array
    {
        return [
            JournalEntryResource::postClosingAction(),
            JournalEntryResource::approveOpeningAction(),
            JournalEntryResource::discardClosingAction(),
            JournalEntryResource::postAction(),
            Actions\EditAction::make()->visible(fn () => JournalEntryResource::canEdit($this->record)),
            JournalEntryResource::reverseAction(),
        ];
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $hint = match (true) {
            $this->record->isYearEndDraft('closing') => __('This is the closing entry of the year, prepared for your review. If it is correct, press "Post closing entry".'),
            $this->record->isYearEndDraft('opening') => __('This is the opening entry of the new year (balances brought forward). If it is correct, press "Approve opening entry" to open the new fiscal year.'),
            $this->record->status === 'approved' => __('Approved opening entry: a record of the balances brought forward. They carry forward automatically and are not counted twice.'),
            default => null,
        };
        if ($hint) {
            \Filament\Notifications\Notification::make()->info()->title(__('Year end'))->body($hint)->persistent()->send();
        }
    }

    public function refreshRecord(): void
    {
        $this->record = $this->record->fresh();
    }
}
