<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Concerns\ChecksPermissions;
use App\Filament\Admin\Resources\EmployeeAdvanceResource\Pages;
use App\Filament\Admin\Support\Options;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\Voucher;
use App\Services\Pro\ProService;
use App\Support\Money;
use App\Support\Perm;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Advances to employees: paid by a payment voucher on the employee's account, repaid by receipts (salary deductions come with payroll). */
class EmployeeAdvanceResource extends Resource
{
    use ChecksPermissions;

    protected static ?string $model = EmployeeAdvance::class;
    protected static ?string $navigationIcon = 'heroicon-o-banknotes';
    protected static ?int $navigationSort = 4;
    protected static ?string $slug = 'employee-advances';
    protected static ?string $viewPermission = Perm::PRO_VIEW;
    protected static ?string $createPermission = Perm::PRO_MANAGE;

    public static function getNavigationGroup(): ?string { return __('Government relations and vehicles'); }
    public static function getNavigationLabel(): string { return __('Advances'); }
    public static function getModelLabel(): string { return __('Advance'); }
    public static function getPluralModelLabel(): string { return __('Advances'); }

    public static function isEditable(Model $record): bool { return $record->status === 'unpaid'; }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->columns(3)->schema([
                Forms\Components\Select::make('employee_id')->label(__('Employee'))->required()->searchable()->live()->columnSpan(2)
                    ->options(fn () => Employee::where('company_id', Options::companyId())->where('status', 'active')->orderBy('code')->get()->mapWithKeys(fn ($e) => [$e->id => $e->label])->all())
                    ->default(fn () => request()->query('employee'))
                    ->helperText(fn (Get $get) => ($e = Employee::find($get('employee_id'))) && ! $e->party_id ? __('The account of :e awaits an accountant\'s approval; the advance can be paid after that.', ['e' => $e->name]) : null),
                Forms\Components\DatePicker::make('date')->label(__('Date'))->required()->default(now()),
                Forms\Components\TextInput::make('amount')->label(__('Amount'))->required()->numeric()->minValue(0.01)->suffix('AED')->live(onBlur: true),
                Forms\Components\TextInput::make('installments')->label(__('Installments (months)'))->required()->numeric()->integer()->minValue(1)->maxValue(60)->default(1)->live(onBlur: true)
                    ->helperText(fn (Get $get) => (float) $get('amount') > 0 && (int) $get('installments') > 0 ? __(':a per month', ['a' => Money::format(round((float) $get('amount') / (int) $get('installments'), 2))]) : null),
                Forms\Components\DatePicker::make('first_deduction')->label(__('First deduction'))->helperText(__('Month of the first salary deduction.')),
                Forms\Components\TextInput::make('reason')->label(__('Reason'))->maxLength(255)->columnSpanFull(),
            ]),
        ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make(fn (EmployeeAdvance $r) => __('Advance').' — '.$r->employee?->name)->columns(4)->schema([
                Infolists\Components\TextEntry::make('employee.name_ar')->label(__('Employee'))->formatStateUsing(fn (EmployeeAdvance $r) => $r->employee?->label)
                    ->url(fn (EmployeeAdvance $r) => EmployeeResource::getUrl('view', ['record' => $r->employee_id])),
                Infolists\Components\TextEntry::make('date')->label(__('Date'))->date('Y-m-d'),
                Infolists\Components\TextEntry::make('amount')->label(__('Amount'))->numeric(2, locale: 'en')->weight('bold'),
                Infolists\Components\TextEntry::make('installments')->label(__('Installments (months)'))
                    ->formatStateUsing(fn (EmployeeAdvance $r) => $r->installments.' × '.Money::format($r->installmentAmount())),
                Infolists\Components\TextEntry::make('first_deduction')->label(__('First deduction'))->date('Y-m')->placeholder('—'),
                Infolists\Components\TextEntry::make('status')->label(__('Status'))->badge()->state(fn (EmployeeAdvance $r) => static::statusText($r))->color(fn (EmployeeAdvance $r) => static::statusColor($r)),
                Infolists\Components\TextEntry::make('voucher')->label(__('Payment voucher'))->state(fn (EmployeeAdvance $r) => ProChargeResource::voucherText($r->voucher))->placeholder('—')
                    ->url(fn (EmployeeAdvance $r) => ProChargeResource::voucherUrl($r->voucher)),
                Infolists\Components\TextEntry::make('owed')->label(__('Owed by the employee'))->state(fn (EmployeeAdvance $r) => $r->employee?->party_id ? Money::format($r->employee->balanceCents()) : null)->placeholder('—'),
                Infolists\Components\TextEntry::make('reason')->label(__('Reason'))->placeholder('—')->columnSpanFull(),
            ]),
        ]);
    }

    public static function statusText(EmployeeAdvance $r): string
    {
        if ($r->status === 'paid' && ! $r->voucherIsLive()) {
            return __('Voucher cancelled — pay again');
        }

        return __(EmployeeAdvance::STATUSES[$r->status] ?? $r->status).($r->status === 'paid' && $r->voucher?->status === 'draft' ? ' · '.__('awaiting posting') : '');
    }

    public static function statusColor(EmployeeAdvance $r): string
    {
        return match (true) {
            $r->status === 'cancelled' => 'gray',
            $r->needsPayment() => 'danger',
            $r->voucher?->status === 'draft' => 'warning',
            default => 'success',
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('date', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('date')->label(__('Date'))->date('Y-m-d')->sortable(),
                Tables\Columns\TextColumn::make('employee.name_ar')->label(__('Employee'))->weight('bold')->formatStateUsing(fn (EmployeeAdvance $record) => $record->employee?->label)
                    ->description(fn (EmployeeAdvance $record) => $record->reason)->searchable(['reason']),
                Tables\Columns\TextColumn::make('amount')->label(__('Amount'))->numeric(2, locale: 'en')->alignEnd()->sortable()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->label('')->numeric(2, locale: 'en')),
                Tables\Columns\TextColumn::make('installments')->label(__('Installments (months)'))->alignCenter()
                    ->formatStateUsing(fn (EmployeeAdvance $record) => $record->installments.' × '.Money::format($record->installmentAmount())),
                Tables\Columns\TextColumn::make('status')->label(__('Status'))->badge()->state(fn (EmployeeAdvance $record) => static::statusText($record))
                    ->color(fn (EmployeeAdvance $record) => static::statusColor($record))->description(fn (EmployeeAdvance $record) => $record->voucher?->display_number),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('employee_id')->label(__('Employee'))->searchable()->options(fn () => ProChargeResource::employeeOptions()),
            ])
            ->actions([static::payAction(Tables\Actions\Action::class), static::printAction(Tables\Actions\Action::class)->iconButton(), Tables\Actions\EditAction::make()->iconButton()]);
    }

    /** The advance on paper: amount, repayment schedule and the employee's acknowledgement. */
    public static function printAction(string $class)
    {
        return $class::make('printAdvance')->label(__('Print advance request'))->icon('heroicon-o-printer')->color('gray')
            ->url(fn (EmployeeAdvance $record) => route('advance.print', ['advance' => $record]), true);
    }

    public static function payAction(string $class)
    {
        return $class::make('pay')->label(__('Pay'))->icon('heroicon-o-banknotes')->color('success')
            ->visible(fn (EmployeeAdvance $record) => static::allowed(Perm::PRO_MANAGE) && $record->status !== 'cancelled' && $record->needsPayment())
            ->modalHeading(fn (EmployeeAdvance $record) => __('Pay advance').': '.$record->employee?->name.' — '.Money::format((float) $record->amount))
            ->modalDescription(__('A payment voucher is made on the employee\'s account.'))
            ->fillForm(fn (EmployeeAdvance $record) => ['paid_on' => now()->toDateString(), 'payment_method' => 'cash',
                'cash_account_id' => ProService::defaultCashAccountId($record->company_id), 'post' => auth()->user()->can(Perm::VOUCHERS_POST)])
            ->form([
                Forms\Components\DatePicker::make('paid_on')->label(__('Payment date'))->required(),
                Forms\Components\Select::make('payment_method')->label(__('Payment method'))->required()
                    ->options(fn () => collect(Voucher::METHODS)->except('cheque')->map(fn ($l) => __($l))->all()),
                Forms\Components\Select::make('cash_account_id')->label(__('Paid from (cash / bank)'))->required()->options(fn () => Options::cashAndBank()),
                Forms\Components\Toggle::make('post')->label(__('Post the voucher now'))->helperText(__('Off: the voucher stays a draft for the accountants to post.'))
                    ->visible(fn () => auth()->user()->can(Perm::VOUCHERS_POST)),
            ])
            ->action(fn (EmployeeAdvance $record, array $data) => ProChargeResource::run(fn () => app(ProService::class)->payAdvance($record, $data, auth()->user()), 'paid'));
    }

    public static function cancelAction(string $class)
    {
        return $class::make('cancelAdvance')->label(__('Cancel'))->icon('heroicon-o-x-circle')->color('danger')
            ->visible(fn (EmployeeAdvance $record) => static::allowed(Perm::PRO_MANAGE) && $record->status === 'unpaid')
            ->form([Forms\Components\TextInput::make('reason')->label(__('Reason'))->required()])
            ->action(fn (EmployeeAdvance $record, array $data) => ProChargeResource::run(fn () => app(ProService::class)->cancel($record, auth()->user(), $data['reason']), 'cancelled'));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEmployeeAdvances::route('/'),
            'create' => Pages\CreateEmployeeAdvance::route('/create'),
            'view' => Pages\ViewEmployeeAdvance::route('/{record}'),
            'edit' => Pages\EditEmployeeAdvance::route('/{record}/edit'),
        ];
    }
}
