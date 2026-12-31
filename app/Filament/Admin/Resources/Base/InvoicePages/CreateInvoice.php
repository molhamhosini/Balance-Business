<?php

namespace App\Filament\Admin\Resources\Base\InvoicePages;

use App\Models\Invoice;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

abstract class CreateInvoice extends CreateRecord
{
    use PostsOnSave;

    protected function handleRecordCreation(array $data): Model
    {
        $lines = $data['lines'] ?? [];
        unset($data['lines']);
        if (($data['payment'] ?? 'credit') !== 'cash') {
            $data['cash_account_id'] = null;
        }

        return $this->storeInvoice(new Invoice($data + ['company_id' => Filament::getTenant()->id]), $lines);
    }

    public function createDraft(): void
    {
        $this->asDraft = true;
        $this->create();
    }

    protected function getFormActions(): array
    {
        $label = fn (string $offer, string $invoice) => fn () => $this->isOffer() ? __($offer) : __($invoice);

        return [
            $this->getCreateFormAction()->label($label('Save', 'Save and post')),
            $this->getCreateAnotherFormAction()->label($label('Save and add another', 'Save, post and add another')),
            $this->draftAction('createDraft'),
            $this->getCancelFormAction(),
        ];
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return $this->postedOnSave ? __('Invoice posted') : parent::getCreatedNotificationTitle();
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
