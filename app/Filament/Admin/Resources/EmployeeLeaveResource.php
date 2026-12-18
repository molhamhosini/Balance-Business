<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Concerns\ChecksPermissions;
use App\Filament\Admin\Resources\EmployeeLeaveResource\Pages;
use App\Filament\Admin\Support\HrUi;
use App\Filament\Admin\Support\Options;
use App\Models\Employee;
use App\Models\EmployeeLeave;
use App\Services\Hr\Entitlements;
use App\Services\Hr\LeaveService;
use App\Support\Money;
use App\Support\Perm;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Employee leaves: requested → approved (annual leave comes off the balance, unpaid leave off the salary) and the air ticket. */
class EmployeeLeaveResource extends Resource
{
    use ChecksPermissions;

    protected static ?string $model = EmployeeLeave::class;
    protected static ?string $navigationIcon = 'heroicon-o-sun';
    protected static ?int $navigationSort = 5;
    protected static ?string $slug = 'employee-leaves';
    protected static ?string $viewPermission = Perm::PRO_VIEW;
    protected static ?string $createPermission = Perm::PRO_MANAGE;

    public static function getNavigationGroup(): ?string { return __('Government relations and vehicles'); }
    public static function getNavigationLabel(): string { return __('Leaves'); }
    public static function getModelLabel(): string { return __('Leave'); }
    public static function getPluralModelLabel(): string { return __('Leaves'); }

    public static function isEditable(Model $record): bool { return $record->status === 'requested'; }

    public static function getNavigationBadge(): ?string
    {
        $n = EmployeeLeave::where('company_id', Options::companyId())->where('status', 'requested')->count();

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeTooltip(): ?string { return __('Leaves awaiting approval'); }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->columns(3)->schema([
                Forms\Components\Select::make('employee_id')->label(__('Employee'))->required()->searchable()->live()->columnSpan(2)
                    ->options(fn () => Employee::where('company_id', Options::companyId())->where('status', 'active')->orderBy('code')->get()->mapWithKeys(fn ($e) => [$e->id => $e->label])->all())
                    ->default(fn () => request()->query('employee'))
                    ->afterStateUpdated(function (Forms\Set $set, $state) {
                        $e = Employee::find($state);
                        $set('ticket_amount', $e && (float) $e->ticket_amount > 0 ? $e->ticket_amount : null);
                    })
                    ->helperText(fn (Get $get) => ($e = Employee::find($get('employee_id'))) ? static::balanceText($e) : null),
                Forms\Components\Select::make('type')->label(__('Leave type'))->required()->default('annual')->live()
                    ->options(fn () => collect(EmployeeLeave::TYPES)->map(fn ($t) => __($t[0]).($t[1] ? '' : ' ('.__('unpaid').')'))->all()),
                Forms\Components\DatePicker::make('start_date')->label(__('From'))->required()->live(),
                Forms\Components\DatePicker::make('end_date')->label(__('To'))->required()->live()->afterOrEqual('start_date')
                    ->helperText(fn (Get $get) => $get('start_date') && $get('end_date') && $get('end_date') >= $get('start_date')
                        ? __(':n days', ['n' => \Illuminate\Support\Carbon::parse($get('start_date'))->diffInDays($get('end_date')) + 1]) : null),
                Forms\Components\DatePicker::make('return_date')->label(__('Actual return date')),
                Forms\Components\Toggle::make('with_ticket')->label(__('With air ticket'))->live()->inline(false),
                Forms\Components\TextInput::make('ticket_amount')->label(__('Ticket amount'))->numeric()->minValue(0)->suffix('AED')
                    ->default(fn () => ($e = Employee::find(request()->query('employee'))) && (float) $e->ticket_amount > 0 ? $e->ticket_amount : null)->visible(fn (Get $get) => $get('with_ticket')),
                Forms\Components\TextInput::make('reason')->label(__('Notes'))->maxLength(255)->columnSpanFull(),
                \App\Filament\Admin\Support\DocumentFields::file('request', __('Leave request copy')),
            ]),
        ]);
    }

    public static function balanceText(Employee $e): string
    {
        $b = Entitlements::leave($e, now()->toDateString());

        return __('Annual leave balance: :b days (earned :e, taken :t).', ['b' => rtrim(rtrim(number_format($b['balance'], 2), '0'), '.'), 'e' => rtrim(rtrim(number_format($b['earned'], 2), '0'), '.'), 't' => $b['taken']]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make(fn (EmployeeLeave $r) => $r->typeLabel().' — '.$r->employee?->name)->columns(4)->schema([
                Infolists\Components\TextEntry::make('employee.name_ar')->label(__('Employee'))->formatStateUsing(fn (EmployeeLeave $r) => $r->employee?->label)
                    ->url(fn (EmployeeLeave $r) => EmployeeResource::getUrl('view', ['record' => $r->employee_id])),
                Infolists\Components\TextEntry::make('period')->label(__('Period'))->state(fn (EmployeeLeave $r) => __('From :a to :b', ['a' => $r->start_date->format('Y-m-d'), 'b' => $r->end_date->format('Y-m-d')])),
                Infolists\Components\TextEntry::make('days')->label(__('Days')),
                Infolists\Components\TextEntry::make('status')->label(__('Status'))->badge()->formatStateUsing(fn ($state) => __(EmployeeLeave::STATUSES[$state] ?? $state))->color(fn ($state) => static::statusColor($state)),
                Infolists\Components\TextEntry::make('return_date')->label(__('Actual return date'))->date('Y-m-d')->placeholder('—'),
                Infolists\Components\TextEntry::make('ticket')->label(__('Air ticket'))->state(fn (EmployeeLeave $r) => $r->with_ticket ? Money::format((float) $r->ticket_amount) : __('No'))
                    ->helperText(fn (EmployeeLeave $r) => ProChargeResource::voucherText($r->ticketVoucher)),
                Infolists\Components\TextEntry::make('balance')->label(__('Annual leave balance'))->state(fn (EmployeeLeave $r) => $r->employee ? static::balanceText($r->employee) : null)->columnSpan(2),
                Infolists\Components\TextEntry::make('reason')->label(__('Notes'))->placeholder('—')->columnSpanFull(),
                Infolists\Components\TextEntry::make('file')->label(__('Leave request copy'))->state(fn (EmployeeLeave $r) => ($r->files['request'] ?? null) ? __('Open the file') : null)->placeholder('—')
                    ->url(fn (EmployeeLeave $r) => ($r->files['request'] ?? null) ? route('pro.file', ['type' => 'leave', 'id' => $r->id, 'key' => 'request']) : null, true),
            ]),
        ]);
    }

    public static function statusColor(string $state): string
    {
        return match ($state) { 'approved' => 'success', 'requested' => 'warning', default => 'gray' };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('start_date', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('employee.name_ar')->label(__('Employee'))->weight('bold')->formatStateUsing(fn (EmployeeLeave $record) => $record->employee?->label)
                    ->searchable(['reason']),
                Tables\Columns\TextColumn::make('type')->label(__('Leave type'))->formatStateUsing(fn (EmployeeLeave $record) => $record->typeLabel()),
                Tables\Columns\TextColumn::make('start_date')->label(__('From'))->date('Y-m-d')->sortable(),
                Tables\Columns\TextColumn::make('end_date')->label(__('To'))->date('Y-m-d')->sortable(),
                Tables\Columns\TextColumn::make('days')->label(__('Days'))->alignCenter(),
                Tables\Columns\TextColumn::make('ticket_amount')->label(__('Air ticket'))->alignEnd()
                    ->state(fn (EmployeeLeave $record) => $record->with_ticket ? Money::format((float) $record->ticket_amount) : null)->placeholder('—')
                    ->description(fn (EmployeeLeave $record) => $record->ticketVoucher?->display_number ?? ($record->needsTicketPayment() ? __('Not paid yet') : null)),
                Tables\Columns\TextColumn::make('status')->label(__('Status'))->badge()->formatStateUsing(fn ($state) => __(EmployeeLeave::STATUSES[$state] ?? $state))->color(fn ($state) => static::statusColor($state)),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('employee_id')->label(__('Employee'))->searchable()->options(fn () => ProChargeResource::employeeOptions()),
                Tables\Filters\SelectFilter::make('type')->label(__('Leave type'))->options(fn () => collect(EmployeeLeave::TYPES)->map(fn ($t) => __($t[0]))->all()),
            ])
            ->actions([static::approveAction(Tables\Actions\Action::class)->iconButton(), static::payTicketAction(Tables\Actions\Action::class)->iconButton(),
                static::printAction(Tables\Actions\Action::class)->iconButton(), Tables\Actions\EditAction::make()->iconButton()]);
    }

    /** The leave form on paper: request, balance, approvals and the return from leave. */
    public static function printAction(string $class)
    {
        return $class::make('printLeave')->label(__('Print leave request'))->icon('heroicon-o-printer')->color('gray')
            ->url(fn (EmployeeLeave $record) => route('leave.print', ['leave' => $record]), true);
    }

    public static function approveAction(string $class)
    {
        return $class::make('approveLeave')->label(__('Approve'))->icon('heroicon-o-check-circle')->color('success')
            ->visible(fn (EmployeeLeave $record) => static::allowed(Perm::PRO_MANAGE) && $record->status === 'requested')
            ->requiresConfirmation()->modalDescription(fn (EmployeeLeave $record) => $record->employee ? static::balanceText($record->employee) : null)
            ->action(fn (EmployeeLeave $record) => HrUi::run(fn () => app(LeaveService::class)->approve($record, auth()->user()), __('Leave approved')));
    }

    public static function cancelAction(string $class)
    {
        return $class::make('cancelLeave')->label(__('Cancel'))->icon('heroicon-o-x-circle')->color('danger')
            ->visible(fn (EmployeeLeave $record) => static::allowed(Perm::PRO_MANAGE) && $record->status !== 'cancelled')
            ->form([Forms\Components\TextInput::make('reason')->label(__('Reason'))->required()])
            ->action(fn (EmployeeLeave $record, array $data) => HrUi::run(fn () => app(LeaveService::class)->cancel($record, auth()->user(), $data['reason']), __('Cancelled')));
    }

    public static function payTicketAction(string $class)
    {
        return $class::make('payTicket')->label(__('Pay the ticket'))->icon('heroicon-o-paper-airplane')->color('success')
            ->visible(fn (EmployeeLeave $record) => static::allowed(Perm::PRO_MANAGE) && $record->needsTicketPayment())
            ->modalHeading(fn (EmployeeLeave $record) => __('Pay the ticket').': '.$record->employee?->name.' — '.Money::format((float) $record->ticket_amount))
            ->modalDescription(__('A payment voucher is made on leave salary and air tickets.'))
            ->fillForm(fn (EmployeeLeave $record) => HrUi::paymentDefaults($record->company_id) + ['payee' => $record->employee?->name])
            ->form([Forms\Components\TextInput::make('payee')->label(__('Paid to'))->helperText(__('The employee, or the travel agency.'))->maxLength(150), ...HrUi::paymentFields()])
            ->action(fn (EmployeeLeave $record, array $data) => HrUi::run(fn () => app(LeaveService::class)->payTicket($record, $data, auth()->user()), __('Payment recorded'), fn ($l) => $l?->ticketVoucher));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEmployeeLeaves::route('/'),
            'create' => Pages\CreateEmployeeLeave::route('/create'),
            'view' => Pages\ViewEmployeeLeave::route('/{record}'),
            'edit' => Pages\EditEmployeeLeave::route('/{record}/edit'),
        ];
    }
}
