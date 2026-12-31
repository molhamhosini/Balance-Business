<?php

namespace App\Filament\Admin\Resources\Base\InvoicePages;

use App\Exceptions\AccountingException;
use App\Services\Accounting\InvoiceService;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

abstract class EditInvoice extends EditRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;
    use PostsOnSave;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['lines'] = $this->record->lines->map(fn ($l) => $l->only(['item_id', 'account_id', 'description', 'quantity', 'unit', 'unit_price', 'tax_code_id', 'warehouse_id', 'cost_center_id', 'lot_id', 'lot_no'])
            + ['production_date' => $l->production_date?->toDateString(), 'expiry_date' => $l->expiry_date?->toDateString()])->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $lines = $data['lines'] ?? [];
        unset($data['lines']);
        if (($data['payment'] ?? 'credit') !== 'cash') {
            $data['cash_account_id'] = null;
        }
        $posted = $record->status === 'posted';
        $record->fill($data);
        if (! $posted) {
            return $this->storeInvoice($record, $lines);
        }
        try {
            return app(InvoiceService::class)->amend($record, $lines, auth()->user());
        } catch (AccountingException $e) {
            $this->rejected($e);
        }
    }

    public function saveDraft(): void
    {
        $this->asDraft = true;
        $this->save();
    }

    protected function getFormActions(): array
    {
        $draft = $this->record->status === 'draft';

        return [
            $draft && ! $this->isOffer() ? $this->getSaveFormAction()->label(__('Save and post')) : $this->getSaveFormAction(),
            ...($draft ? [$this->draftAction('saveDraft')] : []),
            $this->getCancelFormAction(),
        ];
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return $this->postedOnSave ? __('Invoice posted') : parent::getSavedNotificationTitle();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            Actions\DeleteAction::make()->label(__('Delete draft'))->visible(fn () => $this->record->status === 'draft' && ! $this->record->isQuotation()),
        ];
    }

    public function getSubheading(): ?string
    {
        return $this->record->status === 'posted' ? __('This invoice is posted: saving updates its journal entry and stock automatically, with the same number.') : null;
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
