<?php

namespace App\Filament\Admin\Resources\EmployeeLeaveResource\Pages;

use App\Filament\Admin\Resources\EmployeeLeaveResource;
use Filament\Resources\Pages\CreateRecord;

class CreateEmployeeLeave extends CreateRecord
{
    protected static string $resource = EmployeeLeaveResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $data + ['created_by' => auth()->id(), 'status' => 'requested'];
    }

    protected function getRedirectUrl(): string { return static::getResource()::getUrl('view', ['record' => $this->record]); }
}
