<?php

namespace App\Filament\Admin\Resources\EmployeeResource\Pages;

use App\Filament\Admin\Resources\EmployeeResource;
use App\Filament\Admin\Resources\ProChargeResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewEmployee extends ViewRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = EmployeeResource::class;

    public function getTitle(): string { return $this->record->name; }

    protected function getHeaderActions(): array
    {
        return [
            EmployeeResource::approveAccountAction(Actions\Action::class),
            Actions\ActionGroup::make([
                Actions\Action::make('newAdvance')->label(__('New advance'))->icon('heroicon-o-banknotes')
                    ->visible(fn () => \App\Filament\Admin\Resources\EmployeeAdvanceResource::canCreate())
                    ->url(fn () => \App\Filament\Admin\Resources\EmployeeAdvanceResource::getUrl('create', ['employee' => $this->record->id])),
                EmployeeResource::repaymentAction(Actions\Action::class),
            ])->label(__('Advances and repayments'))->icon('heroicon-o-banknotes')->button()->color('gray'),
            Actions\Action::make('newLeave')->label(__('New leave'))->icon('heroicon-o-sun')->color('gray')
                ->visible(fn () => \App\Filament\Admin\Resources\EmployeeLeaveResource::canCreate() && $this->record->status === 'active')
                ->url(fn () => \App\Filament\Admin\Resources\EmployeeLeaveResource::getUrl('create', ['employee' => $this->record->id])),
            \App\Filament\Admin\Resources\EmployeeSettlementResource::startAction(Actions\Action::class, $this->record)
                ->visible(fn () => \App\Filament\Admin\Resources\EmployeeSettlementResource::canCreate() && ! $this->record->settlements()->where('status', '!=', 'cancelled')->exists()),
            Actions\Action::make('newCharge')->label(__('New fine or fee'))->icon('heroicon-o-plus')->color('gray')
                ->visible(fn () => ProChargeResource::canCreate())
                ->url(fn () => ProChargeResource::getUrl('create', ['employee' => $this->record->id])),
            Actions\EditAction::make(),
        ];
    }
}
