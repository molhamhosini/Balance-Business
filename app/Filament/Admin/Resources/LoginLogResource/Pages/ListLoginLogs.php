<?php

namespace App\Filament\Admin\Resources\LoginLogResource\Pages;

use App\Filament\Admin\Resources\LoginLogResource;
use Filament\Resources\Pages\ListRecords;

class ListLoginLogs extends ListRecords
{
    use \App\Filament\Admin\Support\RemembersListOrder;

    protected static string $resource = LoginLogResource::class;
}
