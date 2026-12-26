<?php

namespace App\Filament\Admin\Resources\EmployeeLeaveResource\Pages;

use App\Filament\Admin\Resources\EmployeeLeaveResource;
use Filament\Actions;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListEmployeeLeaves extends ListRecords
{
    use \App\Filament\Admin\Support\RemembersListOrder;

    protected static string $resource = EmployeeLeaveResource::class;

    protected function getHeaderActions(): array { return [Actions\CreateAction::make()]; }

    public function getTabs(): array
    {
        return [
            'requested' => Tab::make(__('Awaiting approval'))->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'requested')),
            'current' => Tab::make(__('On leave now'))->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'approved')->where('start_date', '<=', now()->toDateString())->where('end_date', '>=', now()->toDateString())),
            'approved' => Tab::make(__('Approved'))->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'approved')),
            'all' => Tab::make(__('All')),
        ];
    }

    public function getDefaultActiveTab(): string|int|null { return 'all'; }
}
