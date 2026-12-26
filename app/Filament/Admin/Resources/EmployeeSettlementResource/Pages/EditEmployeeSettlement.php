<?php

namespace App\Filament\Admin\Resources\EmployeeSettlementResource\Pages;

use App\Filament\Admin\Resources\EmployeeSettlementResource;
use Filament\Resources\Pages\EditRecord;

class EditEmployeeSettlement extends EditRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = EmployeeSettlementResource::class;

    protected function getRedirectUrl(): string { return static::getResource()::getUrl('view', ['record' => $this->record]); }
}
