<?php

namespace App\Filament\Admin\Resources\ProChargeResource\Pages;

use App\Filament\Admin\Resources\ProChargeResource;
use Filament\Resources\Pages\CreateRecord;

class CreateProCharge extends CreateRecord
{
    protected static string $resource = ProChargeResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $data + ['created_by' => auth()->id(), 'status' => 'unpaid'];
    }

    protected function getRedirectUrl(): string { return static::getResource()::getUrl('view', ['record' => $this->record]); }
}
