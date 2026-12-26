<?php

namespace App\Filament\Admin\Resources\ItemResource\Pages;

use App\Filament\Admin\Resources\ItemResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewItem extends ViewRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = ItemResource::class;

    protected function getHeaderActions(): array { return [Actions\EditAction::make()]; }
}
