<?php

namespace App\Filament\Admin\Resources\VehicleResource\Pages;

use App\Filament\Admin\Resources\VehicleResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditVehicle extends EditRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = VehicleResource::class;

    use \App\Filament\Admin\Support\WarnsAboutDuplicates;

    protected function duplicateWarnings(array $data): array
    {
        $plate = trim((string) ($data['plate_no'] ?? ''));
        if ($plate === '') {
            return [];
        }

        return \App\Models\Vehicle::where('company_id', \Filament\Facades\Filament::getTenant()->id)->where('plate_no', $plate)
            ->when($this->record?->exists, fn ($query) => $query->whereKeyNot($this->record->id))->get()
            ->map(fn ($v) => __(':f :v is already used by :e.', ['f' => __('Plate number'), 'v' => $plate, 'e' => trim($v->plate_emirate.' '.$v->plate_code.' '.$v->plate_no.' '.$v->make.' '.$v->model)]))->all();
    }

    protected function getHeaderActions(): array { return [Actions\ViewAction::make()]; }

    protected function getRedirectUrl(): string { return static::getResource()::getUrl('view', ['record' => $this->record]); }
}
