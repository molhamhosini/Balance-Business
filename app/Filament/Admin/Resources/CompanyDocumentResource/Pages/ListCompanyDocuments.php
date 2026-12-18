<?php

namespace App\Filament\Admin\Resources\CompanyDocumentResource\Pages;

use App\Filament\Admin\Resources\CompanyDocumentResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCompanyDocuments extends ListRecords
{
    protected static string $resource = CompanyDocumentResource::class;

    protected function getHeaderActions(): array { return [Actions\CreateAction::make()]; }
}
