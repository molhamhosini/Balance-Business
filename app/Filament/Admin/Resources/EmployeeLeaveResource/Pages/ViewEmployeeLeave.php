<?php

namespace App\Filament\Admin\Resources\EmployeeLeaveResource\Pages;

use App\Filament\Admin\Resources\EmployeeLeaveResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewEmployeeLeave extends ViewRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = EmployeeLeaveResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EmployeeLeaveResource::approveAction(Actions\Action::class)->after(fn () => $this->refreshFormData([])),
            EmployeeLeaveResource::payTicketAction(Actions\Action::class),
            EmployeeLeaveResource::printAction(Actions\Action::class),
            EmployeeLeaveResource::cancelAction(Actions\Action::class),
            Actions\EditAction::make(),
        ];
    }
}
