<?php

namespace App\Filament\Admin\Resources\EmployeeLeaveResource\Pages;

use App\Filament\Admin\Resources\EmployeeLeaveResource;
use Filament\Resources\Pages\EditRecord;

class EditEmployeeLeave extends EditRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = EmployeeLeaveResource::class;

    protected function getRedirectUrl(): string { return static::getResource()::getUrl('view', ['record' => $this->record]); }
}
