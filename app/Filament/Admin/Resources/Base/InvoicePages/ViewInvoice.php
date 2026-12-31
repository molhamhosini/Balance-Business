<?php

namespace App\Filament\Admin\Resources\Base\InvoicePages;

use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

abstract class ViewInvoice extends ViewRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    public function getTitle(): string
    {
        return static::getResource()::kindLabel($this->record->kind).' '.$this->record->display_number;
    }

    protected function getHeaderActions(): array
    {
        $r = static::getResource();
        $sale = $r::side() === 'sale';
        $offer = $this->record->isQuotation();

        return [
            Actions\Action::make('new')->icon('heroicon-o-plus')->visible(fn () => $r::canCreate())
                ->label($offer ? ($sale ? __('New quotation') : __('New purchase order')) : ($sale ? __('New invoice') : __('New bill')))
                ->url(fn () => $r::getUrl('create', ['kind' => $offer ? $r::offerKind() : $r::side()])),
            $r::postAction(),
            ...$r::quotationActions(),
            $r::registerPaymentAction(),
            $r::writeOffAction(),
            Actions\EditAction::make()->visible(fn () => $r::canEdit($this->record)),
            $r::creditNoteAction(),
            ...$r::printActions(),
            $r::sendActions(),
            $r::einvoiceActions(),
            $r::cancelAction(),
        ];
    }

    public function refreshRecord(): void
    {
        $this->record = $this->record->fresh();
    }
}
