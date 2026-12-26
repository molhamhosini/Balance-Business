<?php

namespace App\Filament\Admin\Resources\BankStatementResource\Pages;

use App\Filament\Admin\Resources\BankStatementResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListBankStatements extends ListRecords
{
    use \App\Filament\Admin\Support\RemembersListOrder;

    protected static string $resource = BankStatementResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()->label(__('Import bank statement'))->icon('heroicon-o-arrow-up-tray')];
    }
}
