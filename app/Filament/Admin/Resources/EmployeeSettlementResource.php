<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Concerns\ChecksPermissions;
use App\Filament\Admin\Resources\EmployeeSettlementResource\Pages;
use App\Filament\Admin\Support\HrUi;
use App\Filament\Admin\Support\Options;
use App\Models\Employee;
use App\Models\EmployeeSettlement;
use App\Services\Hr\SettlementService;
use App\Support\Money;
use App\Support\Perm;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** End-of-service: gratuity, unused leave, dues less what the employee owes. */
class EmployeeSettlementResource extends Resource
{
    use ChecksPermissions;

    protected static ?string $model = EmployeeSettlement::class;
    protected static ?string $navigationIcon = 'heroicon-o-arrow-right-start-on-rectangle';
    protected static ?int $navigationSort = 7;
    protected static ?string $slug = 'end-of-service';
    protected static ?string $viewPermission = Perm::PAYROLL_VIEW;
    protected static ?string $createPermission = Perm::PAYROLL_MANAGE;

    public static function getNavigationGroup(): ?string { return __('Government relations and vehicles'); }
    public static function getNavigationLabel(): string { return __('End of service'); }
    public static function getModelLabel(): string { return __('Final settlement'); }
    public static function getPluralModelLabel(): string { return __('Final settlements'); }

    public static function isEditable(Model $record): bool { return $record->status === 'draft'; }

    public static function form(Form $form): Form
    {
        $money = fn (string $f, string $label) => Forms\Components\TextInput::make($f)->label($label)->numeric()->minValue(0)->suffix('AED')->live(onBlur: true);

        return $form->schema([
            Forms\Components\Section::make()->columns(3)->schema([
                Forms\Components\DatePicker::make('last_day')->label(__('Last working day'))->required(),
                Forms\Components\Select::make('reason')->label(__('Reason for leaving'))->required()->options(fn () => collect(EmployeeSettlement::REASONS)->map(fn ($l) => __($l))->all()),
                Forms\Components\TextInput::make('service_years')->label(__('Years of service'))->numeric()->disabled()->dehydrated(false),
                $money('gratuity', __('End-of-service gratuity')),
                Forms\Components\TextInput::make('leave_days')->label(__('Unused leave days'))->numeric()->minValue(0),
                $money('leave_pay', __('Unused leave pay')),
                $money('salary_due', __('Salary due (not in a payroll)')),
                $money('other_dues', __('Other dues')),
                $money('deductions', __('Deductions'))->helperText(__('What the employee owes on their account (advances, fines).')),
                Forms\Components\Placeholder::make('net_preview')->label(__('Net payable'))
                    ->content(fn (Forms\Get $get) => Money::format((float) $get('gratuity') + (float) $get('leave_pay') + (float) $get('salary_due') + (float) $get('other_dues') - (float) $get('deductions'))),
                Forms\Components\Textarea::make('notes')->label(__('Notes'))->rows(2)->columnSpanFull(),
            ]),
        ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        $m = fn (string $f, string $label) => Infolists\Components\TextEntry::make($f)->label($label)->numeric(2, locale: 'en');

        return $infolist->schema([
            Infolists\Components\Section::make(fn (EmployeeSettlement $r) => __('Final settlement').' — '.$r->employee?->name)->columns(4)->schema([
                Infolists\Components\TextEntry::make('employee.name_ar')->label(__('Employee'))->formatStateUsing(fn (EmployeeSettlement $r) => $r->employee?->label)
                    ->url(fn (EmployeeSettlement $r) => EmployeeResource::getUrl('view', ['record' => $r->employee_id])),
                Infolists\Components\TextEntry::make('employee.hire_date')->label(__('Hire date'))->date('Y-m-d')->placeholder('—'),
                Infolists\Components\TextEntry::make('last_day')->label(__('Last working day'))->date('Y-m-d'),
                Infolists\Components\TextEntry::make('reason')->label(__('Reason for leaving'))->formatStateUsing(fn ($state) => __(EmployeeSettlement::REASONS[$state] ?? $state)),
                Infolists\Components\TextEntry::make('service_years')->label(__('Years of service'))->numeric(2, locale: 'en'),
                $m('basic_salary', __('Basic salary')),
                $m('gratuity', __('End-of-service gratuity')),
                Infolists\Components\TextEntry::make('leave_days')->label(__('Unused leave days'))->numeric(2, locale: 'en'),
                $m('leave_pay', __('Unused leave pay')),
                $m('salary_due', __('Salary due (not in a payroll)')),
                $m('other_dues', __('Other dues')),
                $m('deductions', __('Deductions')),
                $m('net', __('Net payable'))->weight('bold')->size('lg'),
                Infolists\Components\TextEntry::make('status')->label(__('Status'))->badge()->state(fn (EmployeeSettlement $r) => static::statusText($r))->color(fn (EmployeeSettlement $r) => static::statusColor($r)),
                Infolists\Components\TextEntry::make('journalEntry.number')->label(__('Journal entry'))->placeholder('—')
                    ->url(fn (EmployeeSettlement $r) => $r->journal_entry_id && auth()->user()->can(Perm::ENTRIES_VIEW) ? JournalEntryResource::getUrl('view', ['record' => $r->journal_entry_id]) : null),
                Infolists\Components\TextEntry::make('voucher')->label(__('Payment voucher'))->state(fn (EmployeeSettlement $r) => ProChargeResource::voucherText($r->voucher))->placeholder('—')
                    ->url(fn (EmployeeSettlement $r) => ProChargeResource::voucherUrl($r->voucher)),
                Infolists\Components\TextEntry::make('notes')->label(__('Notes'))->placeholder('—')->columnSpanFull(),
                Infolists\Components\TextEntry::make('law')->hiddenLabel()->columnSpanFull()->color('gray')
                    ->state(__('Gratuity per the UAE labour law: 21 days of basic salary for each of the first five years and 30 days for each year after, fractions pro rata, after one year of service; not more than two years\' wage. Unpaid leave is not counted. A day = basic salary ÷ 30.')),
            ]),
        ]);
    }

    public static function statusText(EmployeeSettlement $r): string
    {
        $s = __(EmployeeSettlement::STATUSES[$r->status] ?? $r->status);
        if ($r->status === 'approved' && (float) $r->net > 0) {
            $s .= ' · '.match (true) {
                $r->needsPayment() => __('not paid yet'),
                $r->voucher?->status === 'draft' => __('payment awaiting posting'),
                default => __('paid'),
            };
        }

        return $s;
    }

    public static function statusColor(EmployeeSettlement $r): string
    {
        return match (true) {
            $r->status === 'cancelled' => 'gray',
            $r->status === 'draft' => 'warning',
            $r->needsPayment() => 'info',
            default => 'success',
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('last_day', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('employee.name_ar')->label(__('Employee'))->weight('bold')->formatStateUsing(fn (EmployeeSettlement $record) => $record->employee?->label),
                Tables\Columns\TextColumn::make('last_day')->label(__('Last working day'))->date('Y-m-d')->sortable(),
                Tables\Columns\TextColumn::make('service_years')->label(__('Years of service'))->numeric(2, locale: 'en')->alignCenter(),
                Tables\Columns\TextColumn::make('gratuity')->label(__('Gratuity'))->numeric(2, locale: 'en')->alignEnd(),
                Tables\Columns\TextColumn::make('net')->label(__('Net payable'))->numeric(2, locale: 'en')->alignEnd()->weight('bold'),
                Tables\Columns\TextColumn::make('status')->label(__('Status'))->badge()->state(fn (EmployeeSettlement $record) => static::statusText($record))->color(fn (EmployeeSettlement $record) => static::statusColor($record)),
            ]);
    }

    /** Start a settlement for an employee: proposed figures from the employee file, editable as a draft. */
    public static function startAction(string $class, ?Employee $employee = null)
    {
        return $class::make('startSettlement')->label(__('Final settlement'))->icon('heroicon-o-arrow-right-start-on-rectangle')->color('gray')
            ->visible(fn () => static::canCreate() && (! $employee || ! $employee->settlements()->where('status', '!=', 'cancelled')->exists()))
            ->modalDescription(__('Gratuity, unused leave and what the employee owes are worked out from the employee file; you can change them before approval.'))
            ->fillForm(fn () => ['employee_id' => $employee?->id, 'last_day' => now()->toDateString(), 'reason' => 'resignation'])
            ->form([
                Forms\Components\Select::make('employee_id')->label(__('Employee'))->required()->searchable()->hidden((bool) $employee)
                    ->options(fn () => Employee::where('company_id', Options::companyId())->where('status', 'active')->orderBy('code')->get()->mapWithKeys(fn ($e) => [$e->id => $e->label])->all()),
                Forms\Components\DatePicker::make('last_day')->label(__('Last working day'))->required(),
                Forms\Components\Select::make('reason')->label(__('Reason for leaving'))->required()->options(fn () => collect(EmployeeSettlement::REASONS)->map(fn ($l) => __($l))->all()),
            ])
            ->action(function (array $data, $livewire) use ($employee) {
                $e = $employee ?? Employee::where('company_id', Options::companyId())->findOrFail($data['employee_id']);
                $s = HrUi::run(fn () => app(SettlementService::class)->create($e, $data, auth()->user()), __('Final settlement prepared'));
                if ($s) {
                    $livewire->redirect(static::getUrl('view', ['record' => $s]), navigate: true);
                }
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEmployeeSettlements::route('/'),
            'view' => Pages\ViewEmployeeSettlement::route('/{record}'),
            'edit' => Pages\EditEmployeeSettlement::route('/{record}/edit'),
        ];
    }
}
