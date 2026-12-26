<?php

namespace App\Filament\Admin\Resources\EmployeeAdvanceResource\Pages;

use App\Filament\Admin\Resources\EmployeeAdvanceResource;
use Filament\Actions;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListEmployeeAdvances extends ListRecords
{
    use \App\Filament\Admin\Support\RemembersListOrder;

    protected static string $resource = EmployeeAdvanceResource::class;

    protected function getHeaderActions(): array { return [Actions\CreateAction::make()]; }

    public function getTabs(): array
    {
        return [
            'unpaid' => Tab::make(__('Not paid yet'))->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'unpaid')),
            'paid' => Tab::make(__('Paid'))->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'paid')),
            'all' => Tab::make(__('All')),
        ];
    }

    public function getDefaultActiveTab(): string|int|null { return 'all'; }
}
