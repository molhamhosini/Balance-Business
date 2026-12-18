<?php

namespace App\Filament\Admin\Resources\CompanyDocumentResource\Pages;

use App\Filament\Admin\Resources\CompanyDocumentResource;
use Filament\Resources\Pages\CreateRecord;

class CreateCompanyDocument extends CreateRecord
{
    protected static string $resource = CompanyDocumentResource::class;

    protected function getRedirectUrl(): string { return static::getResource()::getUrl('index'); }
}
