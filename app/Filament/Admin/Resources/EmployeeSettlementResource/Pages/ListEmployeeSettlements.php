<?php

namespace App\Filament\Admin\Resources\EmployeeSettlementResource\Pages;

use App\Filament\Admin\Resources\EmployeeSettlementResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListEmployeeSettlements extends ListRecords
{
    use \App\Filament\Admin\Support\RemembersListOrder;

    protected static string $resource = EmployeeSettlementResource::class;

    protected function getHeaderActions(): array { return [EmployeeSettlementResource::startAction(Actions\Action::class)->label(__('New final settlement'))->color('primary')->icon('heroicon-o-plus')]; }
}
