<?php

namespace App\Filament\Admin\Resources\VehicleResource\Pages;

use App\Filament\Admin\Resources\VehicleResource;
use App\Filament\Admin\Resources\ProChargeResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewVehicle extends ViewRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = VehicleResource::class;

    public function getTitle(): string { return $this->record->label; }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('newCharge')->label(__('New fine or fee'))->icon('heroicon-o-plus')->color('gray')
                ->visible(fn () => ProChargeResource::canCreate())
                ->url(fn () => ProChargeResource::getUrl('create', ['vehicle' => $this->record->id])),
            Actions\EditAction::make(),
        ];
    }
}
