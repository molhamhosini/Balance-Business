<?php

namespace App\Filament\Admin\Resources\EmployeeSettlementResource\Pages;

use App\Filament\Admin\Resources\EmployeeSettlementResource;
use App\Filament\Admin\Support\HrUi;
use App\Services\Hr\SettlementService;
use App\Support\Money;
use App\Support\Perm;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\Pages\ViewRecord;

class ViewEmployeeSettlement extends ViewRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = EmployeeSettlementResource::class;

    protected function getHeaderActions(): array
    {
        $can = fn () => auth()->user()->can(Perm::PAYROLL_MANAGE);
        $after = fn () => $this->redirect(EmployeeSettlementResource::getUrl('view', ['record' => $this->record]), navigate: true);

        return [
            Actions\Action::make('approve')->label(__('Approve and post'))->icon('heroicon-o-check-circle')->color('success')
                ->visible(fn () => $can() && $this->record->status === 'draft')->requiresConfirmation()
                ->modalDescription(fn () => __('Net payable :n. The entry is posted and the employee is marked as left.', ['n' => Money::format((float) $this->record->net)]))
                ->action(fn () => HrUi::run(fn () => app(SettlementService::class)->approve($this->record, auth()->user()), __('Final settlement approved')) && $after()),
            Actions\Action::make('pay')->label(__('Pay'))->icon('heroicon-o-banknotes')->color('success')
                ->visible(fn () => $can() && $this->record->needsPayment())
                ->modalHeading(fn () => __('Pay').' — '.Money::format((float) $this->record->net))
                ->fillForm(fn () => HrUi::paymentDefaults($this->record->company_id))
                ->form(HrUi::paymentFields())
                ->action(fn (array $data) => HrUi::run(fn () => app(SettlementService::class)->pay($this->record, $data, auth()->user()), __('Payment recorded'), fn ($s) => $s?->voucher) && $after()),
            Actions\Action::make('recalculate')->label(__('Recalculate'))->icon('heroicon-o-arrow-path')->color('gray')
                ->visible(fn () => $can() && $this->record->status === 'draft')->requiresConfirmation()
                ->modalDescription(__('Gratuity, unused leave and deductions are worked out again from the employee file for the last working day.'))
                ->action(function () use ($after) {
                    $this->record->update(app(SettlementService::class)->propose($this->record->employee, $this->record->last_day->toDateString()));
                    $after();
                }),
            Actions\Action::make('print')->label(__('Print'))->icon('heroicon-o-printer')->color('gray')
                ->url(fn () => route('settlement.print', ['settlement' => $this->record]), true),
            Actions\EditAction::make(),
            Actions\Action::make('cancel')->label(__('Cancel'))->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn () => $can() && $this->record->status !== 'cancelled')
                ->modalDescription(fn () => $this->record->status === 'approved' ? __('The entry is reversed and the employee is back on the job.') : null)
                ->form([Forms\Components\TextInput::make('reason')->label(__('Reason'))->required()])
                ->action(fn (array $data) => HrUi::run(fn () => app(SettlementService::class)->cancel($this->record, auth()->user(), $data['reason']), __('Cancelled')) && $after()),
        ];
    }
}
