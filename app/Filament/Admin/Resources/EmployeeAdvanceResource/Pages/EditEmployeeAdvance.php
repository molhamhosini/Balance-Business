<?php

namespace App\Filament\Admin\Resources\EmployeeAdvanceResource\Pages;

use App\Filament\Admin\Resources\EmployeeAdvanceResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditEmployeeAdvance extends EditRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = EmployeeAdvanceResource::class;

    protected function getHeaderActions(): array { return [Actions\ViewAction::make(), Actions\DeleteAction::make()]; }

    protected function getRedirectUrl(): string { return static::getResource()::getUrl('view', ['record' => $this->record]); }
}
