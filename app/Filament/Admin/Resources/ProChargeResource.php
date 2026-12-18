<?php

namespace App\Filament\Admin\Resources;

use App\Exceptions\AccountingException;
use App\Filament\Admin\Concerns\ChecksPermissions;
use App\Filament\Admin\Resources\ProChargeResource\Pages;
use App\Filament\Admin\Support\DocumentFields;
use App\Filament\Admin\Support\Options;
use App\Models\Account;
use App\Models\Employee;
use App\Models\ProCharge;
use App\Models\Vehicle;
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
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Fines and government fees. Paying one drafts a payment voucher (posted at once by users who may post vouchers). */
class ProChargeResource extends Resource
{
    use ChecksPermissions;

    protected static ?string $model = ProCharge::class;
    protected static ?string $navigationIcon = 'heroicon-o-receipt-percent';
    protected static ?int $navigationSort = 3;
    protected static ?string $slug = 'fines-and-fees';
    protected static ?string $viewPermission = Perm::PRO_VIEW;
    protected static ?string $createPermission = Perm::PRO_MANAGE;

    public static function getNavigationGroup(): ?string { return __('Government relations and vehicles'); }
    public static function getNavigationLabel(): string { return __('Fines and fees'); }
    public static function getModelLabel(): string { return __('Fine or fee'); }
    public static function getPluralModelLabel(): string { return __('Fines and fees'); }

    public static function getNavigationBadge(): ?string
    {
        $n = ProCharge::where('company_id', Filament::getTenant()?->id)->where('status', 'unpaid')->count();

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string { return 'danger'; }

    public static function getNavigationBadgeTooltip(): ?string { return __('Unpaid'); }

    /** Only an unpaid charge can be changed; after payment its voucher carries the amounts. */
    public static function isEditable(Model $record): bool { return $record->status === 'unpaid'; }

    public static function kindOptions(): array
    {
        return collect(ProCharge::KINDS)->map(fn ($k) => __($k[0]))->all();
    }

    public static function employeeOptions(): array
    {
        return Employee::where('company_id', Options::companyId())->orderBy('code')->get()->mapWithKeys(fn ($e) => [$e->id => $e->label])->all();
    }

    public static function vehicleOptions(): array
    {
        return Vehicle::where('company_id', Options::companyId())->orderBy('plate_no')->get()->mapWithKeys(fn ($v) => [$v->id => $v->label])->all();
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->columns(3)->schema([
                Forms\Components\Select::make('kind')->label(__('Type'))->required()->live()->options(fn () => static::kindOptions())
                    ->default(fn () => request()->query('employee') && ! request()->query('vehicle') ? 'residency' : 'traffic_fine'),
                Forms\Components\DatePicker::make('date')->label(__('Date'))->required()->default(now())->maxDate(now()->addYear()),
                Forms\Components\TextInput::make('reference_no')->label(__('Reference number'))->maxLength(60)
                    ->helperText(__('Fine, receipt or transaction number.')),
                Forms\Components\TextInput::make('authority')->label(__('Authority'))->maxLength(100)
                    ->datalist(fn () => array_map(fn ($a) => __($a), ProCharge::AUTHORITIES)),
                Forms\Components\TextInput::make('amount')->label(__('Amount'))->required()->numeric()->minValue(0.01)->suffix('AED'),
                Forms\Components\TextInput::make('black_points')->label(__('Black points'))->numeric()->integer()->minValue(0)->maxValue(24)
                    ->visible(fn (Get $get) => $get('kind') === 'traffic_fine'),
                Forms\Components\Select::make('vehicle_id')->label(__('Vehicle'))->searchable()->live()->options(fn () => static::vehicleOptions())
                    ->default(fn () => request()->query('vehicle'))
                    ->afterStateUpdated(function ($state, Forms\Set $set, Get $get) {
                        if ($state && blank($get('employee_id')) && ($driver = Vehicle::find($state)?->driver_id)) {
                            $set('employee_id', $driver);
                        }
                    }),
                Forms\Components\Select::make('employee_id')->label(__('Employee'))->searchable()->live()->options(fn () => static::employeeOptions())
                    ->default(fn () => request()->query('employee') ?: (request()->query('vehicle') ? Vehicle::find(request()->query('vehicle'))?->driver_id : null))
                    ->helperText(__('The driver responsible, or the employee the fee is for.'))
                    ->required(fn (Get $get) => $get('charged_to') === 'employee'),
                Forms\Components\ToggleButtons::make('charged_to')->label(__('Borne by'))->inline()->required()->default('company')->live()
                    ->options(fn () => collect(ProCharge::CHARGED_TO)->map(fn ($l) => __($l))->all())
                    ->helperText(fn (Get $get) => $get('charged_to') === 'employee'
                        ? __('Recorded as owed by the employee (employee receivables) until recovered.')
                        : __('Recorded as an expense of the company.')),
                Forms\Components\Select::make('branch_id')->label(__('Branch'))->options(fn () => Options::branches())
                    ->helperText(__('Empty: the branch of the vehicle or employee.')),
                Forms\Components\TextInput::make('description')->label(__('Description'))->maxLength(255)->columnSpan(2),
                DocumentFields::file('receipt', __('Copy of the fine or receipt')),
            ]),
        ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make(fn (ProCharge $r) => $r->title)->columns(4)->schema([
                Infolists\Components\TextEntry::make('date')->label(__('Date'))->date('Y-m-d'),
                Infolists\Components\TextEntry::make('authority')->label(__('Authority'))->placeholder('—'),
                Infolists\Components\TextEntry::make('amount')->label(__('Amount'))->numeric(2, locale: 'en')->weight('bold'),
                Infolists\Components\TextEntry::make('black_points')->label(__('Black points'))->placeholder('—')->visible(fn (ProCharge $r) => $r->kind === 'traffic_fine'),
                Infolists\Components\TextEntry::make('vehicle.plate')->label(__('Vehicle'))->placeholder('—')
                    ->url(fn (ProCharge $r) => $r->vehicle_id ? VehicleResource::getUrl('view', ['record' => $r->vehicle_id]) : null),
                Infolists\Components\TextEntry::make('employee.name_ar')->label(__('Employee'))->formatStateUsing(fn (ProCharge $r) => $r->employee?->name)->placeholder('—')
                    ->url(fn (ProCharge $r) => $r->employee_id ? EmployeeResource::getUrl('view', ['record' => $r->employee_id]) : null),
                Infolists\Components\TextEntry::make('charged_to')->label(__('Borne by'))->badge()->color(fn ($state) => $state === 'employee' ? 'warning' : 'gray')
                    ->formatStateUsing(fn ($state) => __(ProCharge::CHARGED_TO[$state] ?? $state)),
                Infolists\Components\TextEntry::make('status')->label(__('Status'))->badge()->state(fn (ProCharge $r) => static::statusText($r))->color(fn (ProCharge $r) => static::statusColor($r)),
                Infolists\Components\TextEntry::make('voucher')->label(__('Payment voucher'))->state(fn (ProCharge $r) => static::voucherText($r->voucher))->placeholder('—')
                    ->url(fn (ProCharge $r) => static::voucherUrl($r->voucher)),
                Infolists\Components\TextEntry::make('recovery')->label(__('Recovery voucher'))->state(fn (ProCharge $r) => static::voucherText($r->recoveryVoucher))->placeholder('—')
                    ->url(fn (ProCharge $r) => static::voucherUrl($r->recoveryVoucher))->visible(fn (ProCharge $r) => $r->charged_to === 'employee'),
                Infolists\Components\TextEntry::make('description')->label(__('Description'))->placeholder('—')->columnSpan(2),
                Infolists\Components\TextEntry::make('receipt')->label(__('Copy of the fine or receipt'))
                    ->state(fn (ProCharge $r) => $r->files['receipt'] ?? null ? __('Open the file') : null)->placeholder('—')
                    ->url(fn (ProCharge $r) => ($r->files['receipt'] ?? null) ? route('pro.file', ['type' => 'charge', 'id' => $r->id, 'key' => 'receipt']) : null, true),
                Infolists\Components\TextEntry::make('creator.name')->label(__('Recorded by'))->placeholder('—'),
            ]),
        ]);
    }

    public static function statusText(ProCharge $r): string
    {
        if ($r->status === 'paid' && ! $r->voucherIsLive()) {
            return __('Voucher cancelled — pay again');
        }
        $text = __(ProCharge::STATUSES[$r->status] ?? $r->status);
        if ($r->status === 'paid' && $r->voucher?->status === 'draft') {
            $text .= ' · '.__('awaiting posting');
        }
        if ($r->charged_to === 'employee' && $r->status === 'paid') {
            $text .= ' · '.($r->canRecover() ? __('owed by the employee') : __('recovered'));
        }

        return $text;
    }

    public static function statusColor(ProCharge $r): string
    {
        return match (true) {
            $r->status === 'cancelled' => 'gray',
            $r->needsPayment() => 'danger',
            $r->voucher?->status === 'draft' || $r->canRecover() => 'warning',
            default => 'success',
        };
    }

    public static function voucherText(?Voucher $v): ?string
    {
        return $v ? $v->display_number.' · '.__(Voucher::STATUSES[$v->status] ?? $v->status) : null;
    }

    public static function voucherUrl(?Voucher $v): ?string
    {
        return $v && auth()->user()->can(Perm::VOUCHERS_VIEW) ? VoucherResource::getUrl('view', ['record' => $v]) : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('date', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('date')->label(__('Date'))->date('Y-m-d')->sortable(),
                Tables\Columns\TextColumn::make('kind')->label(__('Type'))->weight('bold')->formatStateUsing(fn (ProCharge $record) => $record->title)
                    ->description(fn (ProCharge $record) => $record->authority)->searchable(['reference_no', 'authority', 'description']),
                Tables\Columns\TextColumn::make('vehicle.plate_no')->label(__('Vehicle'))->formatStateUsing(fn (ProCharge $record) => $record->vehicle?->plate)->placeholder('—'),
                Tables\Columns\TextColumn::make('employee.name_ar')->label(__('Employee'))->formatStateUsing(fn (ProCharge $record) => $record->employee?->name)->placeholder('—')
                    ->description(fn (ProCharge $record) => $record->charged_to === 'employee' ? __('Borne by the employee') : null),
                Tables\Columns\TextColumn::make('amount')->label(__('Amount'))->numeric(2, locale: 'en')->alignEnd()->sortable()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->label('')->numeric(2, locale: 'en')),
                Tables\Columns\TextColumn::make('status')->label(__('Status'))->badge()->state(fn (ProCharge $record) => static::statusText($record))
                    ->color(fn (ProCharge $record) => static::statusColor($record))->description(fn (ProCharge $record) => $record->voucher?->display_number),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('kind')->label(__('Type'))->multiple()->options(fn () => static::kindOptions()),
                Tables\Filters\SelectFilter::make('vehicle_id')->label(__('Vehicle'))->searchable()->options(fn () => static::vehicleOptions()),
                Tables\Filters\SelectFilter::make('employee_id')->label(__('Employee'))->searchable()->options(fn () => static::employeeOptions()),
                Tables\Filters\Filter::make('period')->form([
                    Forms\Components\DatePicker::make('from')->label(__('From')),
                    Forms\Components\DatePicker::make('to')->label(__('To')),
                ])->columns(2)->query(fn (Builder $query, array $data) => $query
                    ->when($data['from'] ?? null, fn ($w, $d) => $w->whereDate('date', '>=', $d))
                    ->when($data['to'] ?? null, fn ($w, $d) => $w->whereDate('date', '<=', $d))),
            ])
            ->actions([
                static::payAction(Tables\Actions\Action::class),
                static::recoverAction(Tables\Actions\Action::class),
                Tables\Actions\EditAction::make()->iconButton(),
            ]);
    }

    /** Record the payment (a payment voucher: drafted, or posted by users who may post). */
    public static function payAction(string $class)
    {
        return $class::make('pay')->label(__('Pay'))->icon('heroicon-o-banknotes')->color('success')
            ->visible(fn (ProCharge $record) => static::allowed(Perm::PRO_MANAGE) && $record->status !== 'cancelled' && $record->needsPayment())
            ->modalHeading(fn (ProCharge $record) => __('Pay').': '.$record->title.' — '.Money::format((float) $record->amount))
            ->modalDescription(fn (ProCharge $record) => $record->charged_to === 'employee'
                ? __('A payment voucher is made on the account of :e: they owe this amount until it is recovered.', ['e' => $record->employee?->name])
                : __('A payment voucher is made on the expense account below.'))
            ->fillForm(fn (ProCharge $record) => [
                'paid_on' => now()->toDateString(),
                'cash_account_id' => ProService::defaultCashAccountId($record->company_id),
                'payment_method' => 'cash',
                'account_id' => ProService::defaultExpenseAccountId($record->company_id, $record->kind),
                'post' => auth()->user()->can(Perm::VOUCHERS_POST),
            ])
            ->form(fn (ProCharge $record) => [
                Forms\Components\DatePicker::make('paid_on')->label(__('Payment date'))->required(),
                Forms\Components\Select::make('payment_method')->label(__('Payment method'))->required()
                    ->options(fn () => collect(Voucher::METHODS)->except('cheque')->map(fn ($l) => __($l))->all()),
                Forms\Components\Select::make('cash_account_id')->label(__('Paid from (cash / bank)'))->required()->options(fn () => Options::cashAndBank()),
                Forms\Components\Select::make('account_id')->label(__('Expense account'))->required()->searchable()
                    ->options(fn () => Options::postableAccounts(fn ($query) => $query->whereIn('class', ['expense', 'cogs'])))
                    ->visible($record->charged_to !== 'employee'),
                Forms\Components\Toggle::make('post')->label(__('Post the voucher now'))
                    ->helperText(__('Off: the voucher stays a draft for the accountants to post.'))
                    ->visible(fn () => auth()->user()->can(Perm::VOUCHERS_POST)),
            ])
            ->action(fn (ProCharge $record, array $data) => static::run(fn () => app(ProService::class)->pay($record, $data, auth()->user()), 'paid'));
    }

    /** The employee paid back what was charged to them (a receipt voucher). */
    public static function recoverAction(string $class)
    {
        return $class::make('recover')->label(__('Recover from the employee'))->icon('heroicon-o-arrow-uturn-left')->color('warning')
            ->visible(fn (ProCharge $record) => static::allowed(Perm::PRO_MANAGE) && $record->canRecover())
            ->modalDescription(fn (ProCharge $record) => __(':e pays back :a. A receipt voucher clears the employee receivable.', ['e' => $record->employee?->name, 'a' => Money::format((float) $record->amount)]))
            ->fillForm(fn (ProCharge $record) => [
                'paid_on' => now()->toDateString(), 'payment_method' => 'cash',
                'cash_account_id' => ProService::defaultCashAccountId($record->company_id),
                'post' => auth()->user()->can(Perm::VOUCHERS_POST),
            ])
            ->form([
                Forms\Components\DatePicker::make('paid_on')->label(__('Date'))->required(),
                Forms\Components\Select::make('payment_method')->label(__('Payment method'))->required()
                    ->options(fn () => collect(Voucher::METHODS)->except('cheque')->map(fn ($l) => __($l))->all()),
                Forms\Components\Select::make('cash_account_id')->label(__('Received into (cash / bank)'))->required()->options(fn () => Options::cashAndBank()),
                Forms\Components\Toggle::make('post')->label(__('Post the voucher now'))
                    ->helperText(__('Off: the voucher stays a draft for the accountants to post.'))
                    ->visible(fn () => auth()->user()->can(Perm::VOUCHERS_POST)),
            ])
            ->action(fn (ProCharge $record, array $data) => static::run(fn () => app(ProService::class)->recover($record, $data, auth()->user()), 'recovered'));
    }

    public static function cancelAction(string $class)
    {
        return $class::make('cancelCharge')->label(__('Cancel'))->icon('heroicon-o-x-circle')->color('danger')
            ->visible(fn (ProCharge $record) => static::allowed(Perm::PRO_MANAGE) && $record->status === 'unpaid')
            ->form([Forms\Components\TextInput::make('reason')->label(__('Reason'))->required()->placeholder(__('e.g. fine waived after objection'))])
            ->action(fn (ProCharge $record, array $data) => static::run(fn () => app(ProService::class)->cancel($record, auth()->user(), $data['reason']), 'cancelled'));
    }

    public static function run(callable $fn, string $what): void
    {
        try {
            $charge = $fn();
        } catch (AccountingException $e) {
            Notification::make()->danger()->title(__('Rejected'))->body($e->getMessage())->persistent()->send();

            return;
        }
        $v = $charge instanceof Voucher ? $charge : ($what === 'recovered' ? $charge->recoveryVoucher : $charge->voucher);
        $error = app(ProService::class)->postError;
        $body = match (true) {
            $what === 'cancelled' => null,
            $v?->status === 'posted' => __('Voucher :n posted.', ['n' => $v->number]),
            (bool) $error => __('The voucher stays a draft and was not posted: :r', ['r' => $error]),
            default => __('A draft voucher was made for the accountants to post.'),
        };
        Notification::make()->status($error ? 'warning' : 'success')->title(match ($what) {
            'paid' => __('Payment recorded'),
            'recovered' => __('Recovery recorded'),
            default => __('Cancelled'),
        })->body($body)->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProCharges::route('/'),
            'create' => Pages\CreateProCharge::route('/create'),
            'view' => Pages\ViewProCharge::route('/{record}'),
            'edit' => Pages\EditProCharge::route('/{record}/edit'),
        ];
    }
}
