<?php

namespace App\Filament\Admin\Resources\EmployeeAdvanceResource\Pages;

use App\Filament\Admin\Resources\EmployeeAdvanceResource;
use Filament\Resources\Pages\CreateRecord;

class CreateEmployeeAdvance extends CreateRecord
{
    protected static string $resource = EmployeeAdvanceResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $data + ['created_by' => auth()->id(), 'status' => 'unpaid'];
    }

    protected function getRedirectUrl(): string { return static::getResource()::getUrl('view', ['record' => $this->record]); }
}
