<?php

namespace App\Filament\Admin\Resources\PayrollRunResource\Pages;

use App\Filament\Admin\Resources\PayrollRunResource;
use App\Filament\Admin\Support\HrUi;
use App\Models\PayrollRun;
use App\Services\Hr\PayrollService;
use App\Services\Hr\Wps;
use App\Support\Money;
use App\Support\Perm;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewPayrollRun extends ViewRecord
{
    use \App\Filament\Admin\Support\HasRecordPager;

    protected static string $resource = PayrollRunResource::class;

    public function getTitle(): string { return $this->record->title; }

    protected function getHeaderActions(): array
    {
        $can = fn () => auth()->user()->can(Perm::PAYROLL_MANAGE);
        $after = fn () => $this->redirect(PayrollRunResource::getUrl('view', ['record' => $this->record]), navigate: true);

        return [
            Actions\Action::make('approve')->label(__('Approve and post'))->icon('heroicon-o-check-circle')->color('success')
                ->visible(fn () => $can() && $this->record->status === 'draft')
                ->requiresConfirmation()->modalHeading(fn () => __('Approve the payroll of :m', ['m' => $this->record->period_label]))
                ->modalDescription(fn () => __('Net salaries :n. The entry posts the salaries, the deductions from the employee accounts and the gratuity provision. Lines cannot be changed after that.', ['n' => Money::format((float) $this->record->net)]))
                ->form([Forms\Components\DatePicker::make('date')->label(__('Entry date'))->default(fn () => $this->record->periodEnd()->toDateString())->required()])
                ->action(fn (array $data) => HrUi::run(fn () => app(PayrollService::class)->approve($this->record, auth()->user(), $data['date']), __('Payroll approved')) && $after()),
            Actions\Action::make('pay')->label(__('Pay salaries'))->icon('heroicon-o-banknotes')->color('success')
                ->visible(fn () => $can() && $this->record->needsPayment())
                ->modalHeading(fn () => __('Pay salaries').' '.$this->record->period_label.' — '.Money::format((float) $this->record->net))
                ->modalDescription(__('One payment voucher for the net salaries, on salaries payable.'))
                ->fillForm(fn () => HrUi::paymentDefaults($this->record->company_id, 'bank_transfer'))
                ->form(HrUi::paymentFields())
                ->action(fn (array $data) => HrUi::run(fn () => app(PayrollService::class)->pay($this->record, $data, auth()->user()), __('Payment recorded'), fn ($r) => $r?->voucher) && $after()),
            Actions\ActionGroup::make([
                Actions\Action::make('register')->label(__('Payroll register'))->icon('heroicon-o-table-cells')
                    ->url(fn () => route('payroll.print', ['run' => $this->record]), true),
                Actions\Action::make('slips')->label(__('Payslips'))->icon('heroicon-o-document-text')
                    ->url(fn () => route('payroll.print', ['run' => $this->record, 'slips' => 1]), true),
                Actions\Action::make('wps')->label(__('WPS salary file (SIF)'))->icon('heroicon-o-arrow-down-tray')
                    ->visible(fn () => $this->record->status === 'approved')
                    ->action(function () {
                        try {
                            [$name, $body] = app(Wps::class)->sif($this->record);
                        } catch (\App\Exceptions\AccountingException $e) {
                            Notification::make()->danger()->title(__('Rejected'))->body($e->getMessage())->persistent()->send();

                            return null;
                        }

                        return response()->streamDownload(fn () => print ($body), $name, ['Content-Type' => 'text/plain']);
                    }),
            ])->label(__('Print'))->icon('heroicon-o-printer')->button()->color('gray'),
            Actions\ActionGroup::make([
                Actions\Action::make('refresh')->label(__('Re-read the employee files'))->icon('heroicon-o-arrow-path')
                    ->visible(fn () => $can() && $this->record->status === 'draft')->requiresConfirmation()
                    ->modalDescription(__('Salaries, unpaid leave and advance installments are read again. Overtime, additions and other deductions you entered are kept.'))
                    ->action(fn () => HrUi::run(fn () => app(PayrollService::class)->refresh($this->record, auth()->user()), __('Payroll updated')) && $after()),
                Actions\Action::make('cancel')->label(__('Cancel payroll'))->icon('heroicon-o-x-circle')->color('danger')
                    ->visible(fn () => $can() && $this->record->status !== 'cancelled')
                    ->modalDescription(fn () => $this->record->status === 'approved' ? __('The entry is reversed and the advance deductions are given back.') : null)
                    ->form([Forms\Components\TextInput::make('reason')->label(__('Reason'))->required()])
                    ->action(fn (array $data) => HrUi::run(fn () => app(PayrollService::class)->cancel($this->record, auth()->user(), $data['reason']), __('Cancelled')) && $after()),
            ])->icon('heroicon-o-ellipsis-vertical')->color('gray'),
        ];
    }
}
