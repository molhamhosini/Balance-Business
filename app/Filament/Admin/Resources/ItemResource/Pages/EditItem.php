<?php

namespace App\Filament\Admin\Resources\ItemResource\Pages;

use App\Filament\Admin\Resources\ItemResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditItem extends EditRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = ItemResource::class;

    /** Factors of the purchase and sale units, shown next to them. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $item = $this->record->loadMissing('units');
        $f = fn (?string $u) => $u && $u !== $item->unit ? ItemResource::trimNum((float) $item->factorOf($u)) : null;
        $data['purchase_factor'] = $f($data['purchase_unit'] ?? null);
        $data['sale_factor'] = $f($data['sale_unit'] ?? null);
        $p = (float) ($data['purchase_factor'] ?? 1) ?: 1;
        $s = (float) ($data['sale_factor'] ?? 1) ?: 1;
        $data['purchase_to_sale'] = ($data['purchase_factor'] || $data['sale_factor']) ? ItemResource::trimNum($p / $s) : null;

        return $data;
    }

    protected function getHeaderActions(): array { return [Actions\ViewAction::make()]; }

    protected function getRedirectUrl(): string { return static::getResource()::getUrl('view', ['record' => $this->record]); }
}
