<?php

namespace App\Filament\Admin\Resources\PayrollRunResource\Pages;

use App\Filament\Admin\Resources\PayrollRunResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListPayrollRuns extends ListRecords
{
    use \App\Filament\Admin\Support\RemembersListOrder;

    protected static string $resource = PayrollRunResource::class;

    protected function getHeaderActions(): array { return [PayrollRunResource::newAction(Actions\Action::class)]; }
}
