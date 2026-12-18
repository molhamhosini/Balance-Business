<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Concerns\ChecksPermissions;
use App\Filament\Admin\Resources\EmployeeResource\Pages;
use App\Filament\Admin\Support\DocumentFields;
use App\Filament\Admin\Support\Options;
use App\Models\Employee;
use App\Support\Expiry;
use App\Support\Money;
use App\Support\Perm;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use App\Services\Pro\ProService;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Government relations: employees and the official documents renewed for them. */
class EmployeeResource extends Resource
{
    use ChecksPermissions;

    protected static ?string $model = Employee::class;
    protected static ?string $navigationIcon = 'heroicon-o-identification';
    protected static ?int $navigationSort = 1;
    protected static ?string $recordTitleAttribute = 'name_ar';
    protected static ?string $viewPermission = Perm::PRO_VIEW;
    protected static ?string $createPermission = Perm::PRO_MANAGE;

    /** Accountants see the employees too, to approve their accounts. */
    public static function canViewAny(): bool { return (bool) auth()->user()?->canAny([Perm::PRO_VIEW, Perm::ACCOUNTS_MANAGE]); }

    public static function getNavigationGroup(): ?string { return __('Government relations and vehicles'); }
    public static function getModelLabel(): string { return __('Employee'); }
    public static function getPluralModelLabel(): string { return __('Employees'); }
    public static function getGloballySearchableAttributes(): array { return ['code', 'name_ar', 'name_en', 'passport_no', 'emirates_id_no', 'residency_no']; }

    public static function getNavigationBadge(): ?string
    {
        $n = Employee::where('company_id', Filament::getTenant()?->id)->where('status', 'active')->withExpiringDocuments()->count();

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string { return 'warning'; }

    public static function getNavigationBadgeTooltip(): ?string { return __('Employees with documents to renew'); }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->columns(3)->schema([
                Forms\Components\TextInput::make('name_ar')->label(__('Name (Arabic)'))->required()->maxLength(200)->columnSpan(2),
                Forms\Components\TextInput::make('code')->label(__('Code'))->placeholder(__('Automatic'))->disabled()->dehydrated(false),
                Forms\Components\TextInput::make('name_en')->label(__('Name (English)'))->maxLength(200)->columnSpan(2)
                    ->helperText(__('As written in the passport.')),
                Forms\Components\TextInput::make('nationality')->label(__('Nationality'))->maxLength(60),
                Forms\Components\TextInput::make('job_title')->label(__('Job title'))->maxLength(100),
                Forms\Components\Select::make('branch_id')->label(__('Branch'))->options(fn () => Options::branches()),
                Forms\Components\TextInput::make('phone')->label(__('Phone'))->tel()->maxLength(30),
                Forms\Components\DatePicker::make('hire_date')->label(__('Hire date')),
                Forms\Components\Select::make('status')->label(__('Status'))->required()->default('active')->live()
                    ->options(fn () => collect(Employee::STATUSES)->map(fn ($l) => __($l))->all()),
                Forms\Components\DatePicker::make('left_date')->label(__('Leaving date'))->visible(fn (Forms\Get $get) => $get('status') === 'left'),
            ]),
            Forms\Components\Section::make(__('Official documents'))->description(__('Leave empty what does not apply. Expiry dates drive the renewal alerts.'))->schema([
                DocumentFields::for(Employee::class, 'passport'),
                DocumentFields::for(Employee::class, 'emirates_id'),
                DocumentFields::for(Employee::class, 'residency'),
                DocumentFields::for(Employee::class, 'work_permit'),
                DocumentFields::for(Employee::class, 'contract', [
                    Forms\Components\Select::make('contract_type')->label(__('Contract type'))->options(fn () => collect(Employee::CONTRACT_TYPES)->map(fn ($l) => __($l))->all()),
                    Forms\Components\DatePicker::make('contract_start')->label(__('Start date')),
                ]),
                DocumentFields::for(Employee::class, 'insurance'),
                DocumentFields::for(Employee::class, 'driving_license'),
            ]),
            Forms\Components\Section::make()->schema([
                Forms\Components\Textarea::make('notes')->label(__('Notes'))->rows(2),
            ]),
        ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\ViewEntry::make('smart')->hiddenLabel()->view('filament.components.smart-buttons')->state(fn (Employee $record) => array_values(array_filter([
                ['icon' => 'heroicon-o-truck', 'label' => __('Vehicles'), 'value' => $record->vehicles()->count(), 'url' => VehicleResource::getUrl('index', ['tableFilters' => ['driver_id' => ['value' => $record->id]]])],
                ['icon' => 'heroicon-o-receipt-percent', 'label' => __('Fines and fees'), 'value' => $record->charges()->where('status', '!=', 'cancelled')->count(), 'url' => ProChargeResource::getUrl('index', ['tableFilters' => ['employee_id' => ['value' => $record->id]], 'activeTab' => 'all'])],
                ['icon' => 'heroicon-o-banknotes', 'label' => __('Advances'), 'value' => $record->advances()->where('status', 'paid')->count(), 'url' => EmployeeAdvanceResource::getUrl('index', ['tableFilters' => ['employee_id' => ['value' => $record->id]], 'activeTab' => 'all'])],
                $record->party_id ? ['icon' => 'heroicon-o-scale', 'label' => __('Owed by the employee'), 'value' => Money::format($record->balanceCents()),
                    'url' => \App\Filament\Admin\Pages\PartyStatement::canAccess() ? \App\Filament\Admin\Pages\PartyStatement::getUrl(['party' => $record->party_id]) : '#'] : null,
            ]))),
            Infolists\Components\Section::make(__('Employee account'))->compact()->columns(3)->schema([
                Infolists\Components\TextEntry::make('party.code')->label(__('Account in the chart of accounts'))
                    ->state(fn (Employee $record) => $record->party ? $record->party->code.' · '.$record->party->account?->label : __('Awaiting an accountant\'s approval'))
                    ->badge()->color(fn (Employee $record) => $record->party_id ? 'success' : 'warning'),
                Infolists\Components\TextEntry::make('account_hint')->hiddenLabel()->columnSpan(2)
                    ->state(fn (Employee $record) => $record->party_id
                        ? __('Fines borne by the employee, advances and repayments post to this account.')
                        : __('Fines borne by the employee and advances can be paid once an accountant approves the account.')),
            ]),
            Infolists\Components\Section::make(fn (Employee $r) => $r->label)->columns(4)->schema([
                Infolists\Components\TextEntry::make('name_en')->label(__('Name (English)'))->placeholder('—'),
                Infolists\Components\TextEntry::make('nationality')->label(__('Nationality'))->placeholder('—'),
                Infolists\Components\TextEntry::make('job_title')->label(__('Job title'))->placeholder('—'),
                Infolists\Components\TextEntry::make('branch.name')->label(__('Branch'))->placeholder('—'),
                Infolists\Components\TextEntry::make('phone')->label(__('Phone'))->placeholder('—'),
                Infolists\Components\TextEntry::make('hire_date')->label(__('Hire date'))->date('Y-m-d')->placeholder('—'),
                Infolists\Components\TextEntry::make('contract_type')->label(__('Contract type'))->formatStateUsing(fn ($state) => __(Employee::CONTRACT_TYPES[$state] ?? $state))->placeholder('—'),
                Infolists\Components\TextEntry::make('status')->label(__('Status'))->badge()->color(fn ($state) => $state === 'active' ? 'success' : 'gray')
                    ->formatStateUsing(fn ($state, Employee $record) => __(Employee::STATUSES[$state] ?? $state).($state === 'left' && $record->left_date ? ' · '.$record->left_date->format('Y-m-d') : '')),
                Infolists\Components\TextEntry::make('notes')->label(__('Notes'))->placeholder('—')->columnSpanFull(),
            ]),
            static::documentsEntry('employee'),
        ]);
    }

    /** The documents of an employee or a vehicle: number, expiry (colored) and a link to the copy. */
    public static function documentsEntry(string $type): Infolists\Components\Section
    {
        return Infolists\Components\Section::make(__('Official documents'))->schema([
            Infolists\Components\ViewEntry::make('documents')->hiddenLabel()->view('filament.components.pro-documents')
                ->state(function ($record) use ($type) {
                    $rows = [];
                    foreach ($record::DOCUMENTS as $key => [$label, $number, $expiry]) {
                        $date = $record->{$expiry};
                        $no = $number ? $record->{$number} : null;
                        $file = $record->fileFor($key);
                        if (! $date && ! $no && ! $file) {
                            continue;
                        }
                        $rows[] = ['label' => __($label), 'number' => $no, 'expiry' => $date?->format('Y-m-d'), 'state' => Expiry::describe($date), 'color' => Expiry::color($date),
                            'url' => $file ? route('pro.file', ['type' => $type, 'id' => $record->id, 'key' => $key]) : null];
                    }

                    return $rows;
                }),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('code')
            ->columns([
                Tables\Columns\TextColumn::make('code')->label(__('Code'))->searchable()->sortable(),
                Tables\Columns\TextColumn::make('name_ar')->label(__('Name'))->weight('bold')->searchable(['name_ar', 'name_en', 'passport_no', 'emirates_id_no'])->sortable()
                    ->formatStateUsing(fn (Employee $record) => $record->name)->description(fn (Employee $record) => $record->job_title),
                Tables\Columns\TextColumn::make('nationality')->label(__('Nationality'))->toggleable(),
                Tables\Columns\TextColumn::make('branch.name_ar')->label(__('Branch'))->formatStateUsing(fn (Employee $record) => $record->branch?->name)->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('residency_expiry')->label(__('Residency'))->date('Y-m-d')->sortable()->badge()
                    ->color(fn (Employee $record) => Expiry::color($record->residency_expiry))->placeholder('—'),
                Tables\Columns\TextColumn::make('next_expiry')->label(__('Next to expire'))->badge()
                    ->state(fn (Employee $record) => ($d = $record->nextExpiry()) ? $d['label'].' · '.$d['expiry']->format('Y-m-d') : null)
                    ->color(fn (Employee $record) => Expiry::color($record->nextExpiry()['expiry'] ?? null))
                    ->tooltip(fn (Employee $record) => Expiry::describe($record->nextExpiry()['expiry'] ?? null))->placeholder('—'),
                Tables\Columns\TextColumn::make('party.code')->label(__('Account'))->badge()
                    ->state(fn (Employee $record) => $record->party?->code ?? __('Awaiting approval'))->color(fn (Employee $record) => $record->party_id ? 'gray' : 'warning'),
                Tables\Columns\TextColumn::make('status')->label(__('Status'))->badge()->color(fn ($state) => $state === 'active' ? 'success' : 'gray')
                    ->formatStateUsing(fn ($state) => __(Employee::STATUSES[$state] ?? $state)),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label(__('Status'))->default('active')
                    ->options(fn () => collect(Employee::STATUSES)->map(fn ($l) => __($l))->all()),
                Tables\Filters\Filter::make('expiring')->label(__('Documents to renew'))->toggle()
                    ->query(fn (Builder $query) => $query->withExpiringDocuments()),
                Tables\Filters\Filter::make('pending_account')->label(__('Account awaiting approval'))->toggle()
                    ->query(fn (Builder $query) => $query->whereNull('party_id')),
                Tables\Filters\SelectFilter::make('branch_id')->label(__('Branch'))->options(fn () => Options::branches()),
            ])
            ->actions([static::approveAccountAction(Tables\Actions\Action::class)->iconButton(), Tables\Actions\EditAction::make()->iconButton()])
            ->bulkActions([
                Tables\Actions\BulkAction::make('approveAccounts')->label(__('Approve accounts'))->icon('heroicon-o-check-badge')->color('success')
                    ->visible(fn () => auth()->user()->can(Perm::ACCOUNTS_MANAGE))->requiresConfirmation()
                    ->modalDescription(__('Each selected employee gets an account under employee receivables in the chart of accounts.'))
                    ->action(function (\Illuminate\Support\Collection $records) {
                        $n = 0;
                        foreach ($records->whereNull('party_id') as $e) {
                            app(ProService::class)->approveAccount($e, auth()->user());
                            $n++;
                        }
                        Notification::make()->success()->title(__(':n accounts approved', ['n' => $n]))->send();
                    })->deselectRecordsAfterCompletion(),
            ]);
    }

    /** An accountant approves the employee's account (sub-ledger under employee receivables). */
    public static function approveAccountAction(string $class)
    {
        return $class::make('approveAccount')->label(__('Approve account'))->icon('heroicon-o-check-badge')->color('success')
            ->visible(fn (Employee $record) => ! $record->party_id && auth()->user()->can(Perm::ACCOUNTS_MANAGE))
            ->requiresConfirmation()
            ->modalDescription(fn (Employee $record) => __(':e gets an account under employee receivables in the chart of accounts, for fines they bear, advances and repayments.', ['e' => $record->name]))
            ->action(function (Employee $record) {
                try {
                    $e = app(ProService::class)->approveAccount($record, auth()->user());
                    Notification::make()->success()->title(__('Account approved').': '.$e->party?->code)->send();
                } catch (\App\Exceptions\AccountingException $ex) {
                    Notification::make()->danger()->title(__('Rejected'))->body($ex->getMessage())->send();
                }
            });
    }

    /** The employee pays back part of what they owe: a receipt voucher on their account. */
    public static function repaymentAction(string $class)
    {
        return $class::make('repayment')->label(__('Repayment from the employee'))->icon('heroicon-o-arrow-uturn-left')->color('gray')
            ->visible(fn (Employee $record) => $record->party_id && auth()->user()->can(Perm::PRO_MANAGE))
            ->modalDescription(fn (Employee $record) => __('Currently owed: :a', ['a' => Money::format($record->balanceCents())]))
            ->fillForm(fn (Employee $record) => ['paid_on' => now()->toDateString(), 'payment_method' => 'cash', 'cash_account_id' => ProService::defaultCashAccountId($record->company_id),
                'amount' => max(0, $record->balanceCents()) / 100 ?: null, 'post' => auth()->user()->can(Perm::VOUCHERS_POST)])
            ->form([
                Forms\Components\Grid::make(2)->schema([
                    Forms\Components\TextInput::make('amount')->label(__('Amount'))->numeric()->minValue(0.01)->required()->suffix('AED'),
                    Forms\Components\DatePicker::make('paid_on')->label(__('Date'))->required(),
                    Forms\Components\Select::make('payment_method')->label(__('Payment method'))->required()
                        ->options(fn () => collect(\App\Models\Voucher::METHODS)->except('cheque')->map(fn ($l) => __($l))->all()),
                    Forms\Components\Select::make('cash_account_id')->label(__('Received into (cash / bank)'))->required()->options(fn () => Options::cashAndBank()),
                    Forms\Components\TextInput::make('description')->label(__('Description'))->maxLength(150)->columnSpanFull()->placeholder(__('e.g. advance installment for December')),
                    Forms\Components\Toggle::make('post')->label(__('Post the voucher now'))->helperText(__('Off: the voucher stays a draft for the accountants to post.'))
                        ->visible(fn () => auth()->user()->can(Perm::VOUCHERS_POST))->columnSpanFull(),
                ]),
            ])
            ->action(fn (Employee $record, array $data) => ProChargeResource::run(fn () => app(ProService::class)->receiveFromEmployee($record, $data, auth()->user()), 'recovered'));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEmployees::route('/'),
            'create' => Pages\CreateEmployee::route('/create'),
            'view' => Pages\ViewEmployee::route('/{record}'),
            'edit' => Pages\EditEmployee::route('/{record}/edit'),
        ];
    }
}
