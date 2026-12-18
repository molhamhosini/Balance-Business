<?php

namespace App\Filament\Admin\Resources\PayrollRunResource\RelationManagers;

use App\Filament\Admin\Resources\EmployeeResource;
use App\Models\PayrollLine;
use App\Services\Hr\PayrollService;
use App\Support\Perm;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class LinesRelationManager extends RelationManager
{
    protected static string $relationship = 'lines';

    public static function getTitle(Model $ownerRecord, string $pageClass): string { return __('Employees'); }

    public function isReadOnly(): bool { return false; }

    private function editable(): bool
    {
        return $this->getOwnerRecord()->status === 'draft' && auth()->user()->can(Perm::PAYROLL_MANAGE);
    }

    public function form(Form $form): Form
    {
        $money = fn (string $f, string $label) => Forms\Components\TextInput::make($f)->label($label)->numeric()->minValue(0)->suffix('AED');

        return $form->columns(4)->schema([
            Forms\Components\TextInput::make('days')->label(__('Paid days'))->numeric()->integer()->minValue(0)->maxValue(30)->required(),
            Forms\Components\TextInput::make('leave_days')->label(__('Paid leave days'))->numeric()->integer()->minValue(0)->maxValue(30),
            $money('basic', __('Basic salary')),
            $money('allowances', __('Allowances')),
            $money('overtime', __('Overtime')),
            $money('additions', __('Bonuses and other additions')),
            $money('absence', __('Absence and unpaid days')),
            $money('advance_deduction', __('Advance installment')),
            $money('other_deduction', __('Other deductions'))->helperText(__('Recovered from the employee account (fines…).')),
            Forms\Components\TextInput::make('notes')->label(__('Notes'))->maxLength(255)->columnSpan(3),
        ]);
    }

    public function table(Table $table): Table
    {
        $sum = fn () => Tables\Columns\Summarizers\Sum::make()->label('')->numeric(2, locale: 'en');
        $col = fn (string $f, string $label) => Tables\Columns\TextColumn::make($f)->label($label)->numeric(2, locale: 'en')->alignEnd()->summarize($sum());

        return $table
            ->paginated(false)
            ->modifyQueryUsing(fn ($query) => $query->with('employee')->join('employees', 'employees.id', '=', 'payroll_lines.employee_id')->select('payroll_lines.*')->orderBy('employees.code'))
            ->columns([
                Tables\Columns\TextColumn::make('employee.name_ar')->label(__('Employee'))->weight('bold')
                    ->formatStateUsing(fn (PayrollLine $record) => $record->employee?->label)->description(fn (PayrollLine $record) => $record->notes)
                    ->url(fn (PayrollLine $record) => EmployeeResource::getUrl('view', ['record' => $record->employee_id])),
                Tables\Columns\TextColumn::make('days')->label(__('Days'))->alignCenter(),
                $col('basic', __('Basic')),
                $col('allowances', __('Allowances')),
                $col('overtime', __('Overtime'))->toggleable(),
                $col('additions', __('Additions'))->toggleable(),
                $col('absence', __('Absence')),
                $col('gross', __('Gross')),
                $col('advance_deduction', __('Advance')),
                $col('other_deduction', __('Other deductions'))->toggleable(),
                $col('net', __('Net'))->weight('bold'),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->iconButton()->visible(fn () => $this->editable())
                    ->modalHeading(fn (PayrollLine $record) => $record->employee?->label)
                    ->using(function (PayrollLine $record, array $data) {
                        try {
                            return app(PayrollService::class)->updateLine($record, $data, auth()->user());
                        } catch (\App\Exceptions\AccountingException $e) {
                            Notification::make()->danger()->title(__('Rejected'))->body($e->getMessage())->send();

                            return $record;
                        }
                    })
                    ->after(fn () => $this->redirect(\App\Filament\Admin\Resources\PayrollRunResource::getUrl('view', ['record' => $this->getOwnerRecord()]), navigate: true)),
                Tables\Actions\Action::make('slip')->label(__('Payslip'))->icon('heroicon-o-document-text')->iconButton()->color('gray')
                    ->url(fn (PayrollLine $record) => route('payroll.print', ['run' => $record->payroll_run_id, 'slips' => 1, 'employee' => $record->employee_id]), true),
                Tables\Actions\DeleteAction::make()->iconButton()->visible(fn () => $this->editable())->label(__('Remove from the payroll'))
                    ->after(function () {
                        app(PayrollService::class)->totals($this->getOwnerRecord());
                        $this->redirect(\App\Filament\Admin\Resources\PayrollRunResource::getUrl('view', ['record' => $this->getOwnerRecord()]), navigate: true);
                    }),
            ]);
    }
}
