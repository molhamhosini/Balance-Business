<?php

namespace App\Filament\Admin\Resources\ProChargeResource\Pages;

use App\Filament\Admin\Resources\ProChargeResource;
use Filament\Actions;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListProCharges extends ListRecords
{
    use \App\Filament\Admin\Support\RemembersListOrder;

    protected static string $resource = ProChargeResource::class;

    protected function getHeaderActions(): array { return [Actions\CreateAction::make()]; }

    public function getTabs(): array
    {
        return [
            'unpaid' => Tab::make(__('Unpaid'))->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'unpaid')),
            'paid' => Tab::make(__('Paid'))->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'paid')),
            'on_employees' => Tab::make(__('Owed by employees'))->modifyQueryUsing(fn (Builder $query) => $query->where('charged_to', 'employee')->where('status', 'paid')
                ->where(fn ($w) => $w->whereNull('recovery_voucher_id')->orWhereHas('recoveryVoucher', fn ($v) => $v->where('status', 'cancelled')))),
            'all' => Tab::make(__('All')),
        ];
    }

    public function getDefaultActiveTab(): string|int|null { return 'unpaid'; }
}
