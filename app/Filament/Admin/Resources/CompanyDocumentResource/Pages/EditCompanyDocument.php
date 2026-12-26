<?php

namespace App\Filament\Admin\Resources\CompanyDocumentResource\Pages;

use App\Filament\Admin\Resources\CompanyDocumentResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditCompanyDocument extends EditRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = CompanyDocumentResource::class;

    protected function getHeaderActions(): array { return [Actions\DeleteAction::make()]; }

    protected function getRedirectUrl(): string { return static::getResource()::getUrl('index'); }
}
