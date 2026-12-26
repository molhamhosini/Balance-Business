<?php

namespace App\Filament\Admin\Resources\EmployeeAdvanceResource\Pages;

use App\Filament\Admin\Resources\EmployeeAdvanceResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewEmployeeAdvance extends ViewRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = EmployeeAdvanceResource::class;

    public function getTitle(): string { return __('Advance').' — '.$this->record->employee?->name; }

    protected function getHeaderActions(): array
    {
        return [
            EmployeeAdvanceResource::payAction(Actions\Action::class),
            EmployeeAdvanceResource::printAction(Actions\Action::class),
            EmployeeAdvanceResource::cancelAction(Actions\Action::class),
            Actions\EditAction::make(),
        ];
    }
}
