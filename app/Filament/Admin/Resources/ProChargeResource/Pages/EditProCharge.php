<?php

namespace App\Filament\Admin\Resources\ProChargeResource\Pages;

use App\Filament\Admin\Resources\ProChargeResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditProCharge extends EditRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = ProChargeResource::class;

    protected function getHeaderActions(): array { return [Actions\ViewAction::make(), Actions\DeleteAction::make()]; }

    protected function getRedirectUrl(): string { return static::getResource()::getUrl('view', ['record' => $this->record]); }
}
