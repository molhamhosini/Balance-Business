<?php

namespace App\Filament\Admin\Resources\ProChargeResource\Pages;

use App\Filament\Admin\Resources\ProChargeResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewProCharge extends ViewRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = ProChargeResource::class;

    public function getTitle(): string { return $this->record->title; }

    protected function getHeaderActions(): array
    {
        return [
            ProChargeResource::payAction(Actions\Action::class)->after(fn () => $this->refreshFormData([])),
            ProChargeResource::recoverAction(Actions\Action::class),
            ProChargeResource::cancelAction(Actions\Action::class),
            Actions\EditAction::make(),
        ];
    }
}
