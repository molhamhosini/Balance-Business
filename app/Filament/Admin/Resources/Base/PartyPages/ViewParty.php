<?php

namespace App\Filament\Admin\Resources\Base\PartyPages;

use App\Filament\Admin\Pages\PartyStatement;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

abstract class ViewParty extends ViewRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected function getHeaderActions(): array
    {
        $inv = static::getResource()::invoiceResource();
        $kind = static::getResource()::partyType() === 'customer' ? 'sale' : 'purchase';

        return [
            Actions\Action::make('newInvoice')->label($kind === 'sale' ? __('New invoice') : __('New bill'))->icon('heroicon-o-plus')
                ->url(fn () => $inv::getUrl('create', ['kind' => $kind, 'party' => $this->record->id]))->visible(fn () => $inv::canCreate() && ! $this->record->has_branches),
            Actions\Action::make('addBranch')->label(__('Add branch'))->icon('heroicon-o-building-storefront')
                ->url(fn () => static::getResource()::getUrl('create', ['parent' => $this->record->id]))
                ->visible(fn () => $this->record->has_branches && static::getResource()::canCreate()),
            Actions\Action::make('statement')->label(__('Statement'))->icon('heroicon-o-document-magnifying-glass')->color('gray')
                ->url(fn () => PartyStatement::getUrl(['party' => $this->record->id])),
            Actions\Action::make('licenseFile')->label(__('Download license'))->icon('heroicon-o-identification')->color('gray')
                ->visible(fn () => $this->record->is_company && $this->record->license_file && \Illuminate\Support\Facades\Storage::disk('local')->exists($this->record->license_file))
                ->action(fn () => \Illuminate\Support\Facades\Storage::disk('local')->download($this->record->license_file, 'license-'.$this->record->code.'.'.pathinfo($this->record->license_file, PATHINFO_EXTENSION))),
            Actions\EditAction::make(),
        ];
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);
        if ($w = $this->record->licenseWarning()) {
            \Filament\Notifications\Notification::make()->title(__('Trade license'))->body($w)
                ->{$this->record->licenseStatus() === 'expired' ? 'danger' : 'warning'}()->persistent()->send();
        }
    }
}
