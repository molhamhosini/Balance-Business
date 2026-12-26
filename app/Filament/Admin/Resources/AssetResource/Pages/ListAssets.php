<?php

namespace App\Filament\Admin\Resources\AssetResource\Pages;

use App\Filament\Admin\Resources\AssetResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListAssets extends ListRecords
{
    use \App\Filament\Admin\Support\RemembersListOrder;

    protected static string $resource = AssetResource::class;

    protected function getHeaderActions(): array { return [AssetResource::runDepreciationAction(), Actions\CreateAction::make()]; }
}
