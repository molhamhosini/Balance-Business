<?php

namespace App\Filament\Admin\Resources\Base;

use App\Filament\Admin\Concerns\ChecksPermissions;
use App\Filament\Admin\Pages\Aging;
use App\Filament\Admin\Pages\PartyStatement;
use App\Filament\Admin\Support\Options;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Party;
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
use Illuminate\Database\Eloquent\Builder;

/** Customers and suppliers share one model (a sub-ledger on the control account); each has its own menu. */
abstract class PartyResource extends Resource
{
    use ChecksPermissions;

    protected static ?string $model = Party::class;
    protected static ?string $recordTitleAttribute = 'name_ar';
    protected static ?string $viewPermission = Perm::INVOICES_VIEW;
    protected static ?string $createPermission = Perm::PARTIES_MANAGE;

    /** customer | supplier */
    abstract public static function partyType(): string;

    abstract public static function invoiceResource(): string;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('type', static::partyType());
    }

    public static function getGloballySearchableAttributes(): array { return ['code', 'name_ar', 'name_en', 'trn', 'phone']; }

    public static function form(Form $form): Form
    {
        $customer = static::partyType() === 'customer';

        return $form->schema([
            Forms\Components\Section::make()->columns(3)->schema([
                Forms\Components\TextInput::make('name_ar')->label(__('Name (Arabic)'))->required()->maxLength(200)->columnSpan(2),
                Forms\Components\TextInput::make('code')->label(__('Code'))->placeholder(__('Automatic'))->disabled()->dehydrated(false)
                    ->helperText(__('Sequential under the control account')),
                Forms\Components\TextInput::make('name_en')->label(__('Name (English)'))->maxLength(200)->columnSpan(2),
                Forms\Components\Select::make('tax_code_id')->label(__('Tax classification'))->options(fn () => Options::taxCodes())->required()
                    ->default(fn () => \App\Models\TaxCode::where('company_id', Options::companyId())->where('code', 'SR')->value('id'))
                    ->helperText(__('Applied by default to the lines of this party\'s invoices')),
                Forms\Components\TextInput::make('trn')->label(__('TRN'))->maxLength(15)->minLength(15)->numeric()->helperText(__('15 digits, required on tax invoices for registered buyers')),
                Forms\Components\TextInput::make('phone')->label(__('Phone'))->tel(),
                Forms\Components\TextInput::make('email')->label(__('Email'))->email(),
                Forms\Components\Select::make('emirate')->label(__('Emirate'))->options(fn () => collect(Branch::EMIRATES)->map(fn ($l) => __($l))->all())->default('AUH'),
                Forms\Components\TextInput::make('address')->label(__('Address'))->columnSpan(2),
                Forms\Components\TextInput::make('country')->label(__('Country'))->default('AE')->maxLength(2)->required(),
            ]),
            Forms\Components\Section::make(__('Branches'))->columns(3)->schema([
                Forms\Components\Toggle::make('has_branches')->label(__('Has branches (main account)'))->live()->inline(false)
                    ->helperText(__('Invoices are issued to the branches; the main account statement shows all of them.'))
                    ->hidden(fn (Get $get) => filled($get('parent_id')))
                    ->disabled(fn (?Party $record) => $record && $record->branches()->exists()),
                Forms\Components\Select::make('parent_id')->label(__('Branch of'))->searchable()->live()->columnSpan(2)
                    ->options(fn () => Party::where('company_id', Options::companyId())->where('type', static::partyType())->where('has_branches', true)
                        ->orderBy('code')->get()->mapWithKeys(fn ($p) => [$p->id => $p->label])->all())
                    ->default(fn () => request()->query('parent'))
                    ->hidden(fn (Get $get) => (bool) $get('has_branches'))
                    ->disabledOn('edit')->dehydrated(fn (string $operation) => $operation === 'create')
                    ->helperText(__('Leave empty for an independent account. The branch code follows the main account code.'))
                    ->afterStateUpdated(function ($state, Forms\Set $set) {
                        $p = $state ? Party::find($state) : null;
                        if (! $p) {
                            return;
                        }
                        foreach (['tax_code_id', 'trn', 'email', 'payment_terms_days', 'credit_limit_action', 'is_related_party'] as $f) {
                            $set($f, $p->{$f});
                        }
                    }),
            ]),
            Forms\Components\Section::make(__('Trade license'))->columns(4)->schema([
                Forms\Components\Toggle::make('is_company')->label(__('Company (has a trade license)'))->live()->inline(false)->columnSpanFull(),
                Forms\Components\TextInput::make('license_number')->label(__('License number'))->maxLength(60)
                    ->visible(fn (Get $get) => (bool) $get('is_company'))->required(fn (Get $get) => (bool) $get('is_company')),
                Forms\Components\DatePicker::make('license_issue_date')->label(__('Issue date'))->visible(fn (Get $get) => (bool) $get('is_company')),
                Forms\Components\DatePicker::make('license_expiry_date')->label(__('Expiry date'))->afterOrEqual('license_issue_date')
                    ->visible(fn (Get $get) => (bool) $get('is_company'))->required(fn (Get $get) => (bool) $get('is_company'))
                    ->helperText(__('You are warned :n days before it expires.', ['n' => Party::LICENSE_WARN_DAYS])),
                Forms\Components\FileUpload::make('license_file')->label(__('License copy (PDF or image)'))
                    ->disk('local')->directory(fn () => 'licenses/'.Options::companyId())->visibility('private')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])->maxSize(10240)->downloadable()->openable()
                    ->visible(fn (Get $get) => (bool) $get('is_company')),
            ]),
            Forms\Components\Section::make(__('Terms'))->columns(4)->schema([
                Forms\Components\TextInput::make('payment_terms_days')->label(__('Payment terms (days)'))->numeric()->minValue(0)->default($customer ? 30 : 30)->required(),
                Forms\Components\TextInput::make('credit_limit')->label(__('Credit limit'))->numeric()->minValue(0)->default(0)->helperText(__('0 = no limit'))->visible($customer),
                Forms\Components\Select::make('credit_limit_action')->label(__('When exceeded'))->options(['warn' => __('Warn'), 'block' => __('Block')])->default('warn')->visible($customer),
                Forms\Components\Toggle::make('is_related_party')->label(__('Related party'))->inline(false),
                Forms\Components\Toggle::make('is_active')->label(__('Active'))->default(true)->inline(false),
                Forms\Components\Textarea::make('notes')->label(__('Notes'))->columnSpanFull()->rows(2),
            ]),
        ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\ViewEntry::make('smart')->hiddenLabel()->view('filament.components.smart-buttons')->state(function (Party $record) {
                $inv = static::invoiceResource();
                $open = \App\Models\Invoice::whereIn('party_id', $record->familyIds())->where('status', 'posted')->get()->filter(fn ($i) => $i->openCents() > 0)->count();

                return [
                    ['icon' => 'heroicon-o-document-text', 'label' => __('Invoices'), 'value' => \App\Models\Invoice::whereIn('party_id', $record->familyIds())->where('status', '!=', 'cancelled')->whereNotIn('kind', \App\Models\Invoice::OFFER_KINDS)->count(), 'url' => $inv::getUrl('index', ['tableFilters' => ['party_id' => ['value' => $record->id]]])],
                    ['icon' => 'heroicon-o-clock', 'label' => __('Open invoices'), 'value' => $open, 'url' => $inv::getUrl('index', ['tableFilters' => ['party_id' => ['value' => $record->id]], 'activeTab' => 'open'])],
                    ['icon' => 'heroicon-o-scale', 'label' => __('Balance'), 'value' => Money::format(abs($record->balance())), 'url' => PartyStatement::getUrl(['party' => $record->id])],
                    ['icon' => 'heroicon-o-chart-bar', 'label' => __('Aging'), 'value' => '', 'url' => Aging::getUrl(['type' => $record->type])],
                    ...($record->has_branches ? [['icon' => 'heroicon-o-building-storefront', 'label' => __('Branches'), 'value' => $record->branches()->count(), 'url' => static::getUrl('index', ['tableFilters' => ['parent_id' => ['value' => $record->id]]])]] : []),
                    ...($record->parent_id ? [['icon' => 'heroicon-o-building-office-2', 'label' => __('Main account'), 'value' => $record->parent?->name, 'url' => static::getUrl('view', ['record' => $record->parent_id])]] : []),
                ];
            }),
            Infolists\Components\Section::make(fn (Party $r) => $r->label)->columns(4)->schema([
                Infolists\Components\TextEntry::make('name_en')->label(__('Name (English)'))->placeholder('—'),
                Infolists\Components\TextEntry::make('trn')->label(__('TRN'))->placeholder('—'),
                Infolists\Components\TextEntry::make('taxCode.label')->label(__('Tax classification'))->placeholder('—'),
                Infolists\Components\TextEntry::make('phone')->label(__('Phone'))->placeholder('—'),
                Infolists\Components\TextEntry::make('email')->label(__('Email'))->placeholder('—'),
                Infolists\Components\TextEntry::make('address')->label(__('Address'))->placeholder('—')->columnSpan(2),
                Infolists\Components\TextEntry::make('emirate')->label(__('Emirate'))->formatStateUsing(fn ($state) => __(Branch::EMIRATES[$state] ?? $state))->placeholder('—'),
                Infolists\Components\TextEntry::make('account.label')->label(__('Control account')),
                Infolists\Components\TextEntry::make('payment_terms_days')->label(__('Payment terms (days)')),
                Infolists\Components\TextEntry::make('credit_limit')->label(__('Credit limit'))->numeric(2, locale: 'en')->visible(fn (Party $r) => $r->type === 'customer'),
                Infolists\Components\IconEntry::make('is_related_party')->label(__('Related party'))->boolean(),
                Infolists\Components\IconEntry::make('is_active')->label(__('Active'))->boolean(),
            ]),
            Infolists\Components\Section::make(__('Branches'))->visible(fn (Party $r) => $r->has_branches)->schema([
                Infolists\Components\ViewEntry::make('branch_list')->hiddenLabel()->view('filament.components.party-branches')
                    ->state(fn (Party $r) => $r->branches->map(fn (Party $b) => ['code' => $b->code, 'name' => $b->name, 'address' => $b->address,
                        'balance' => $b->balance(), 'active' => $b->is_active, 'url' => static::getUrl('view', ['record' => $b]),
                        'statement' => PartyStatement::getUrl(['party' => $b->id])])->all()),
            ]),
            Infolists\Components\Section::make(__('Trade license'))->columns(4)->visible(fn (Party $r) => $r->is_company)->schema([
                Infolists\Components\TextEntry::make('license_number')->label(__('License number'))->placeholder('—'),
                Infolists\Components\TextEntry::make('license_issue_date')->label(__('Issue date'))->date('Y-m-d')->placeholder('—'),
                Infolists\Components\TextEntry::make('license_expiry_date')->label(__('Expiry date'))->date('Y-m-d')->placeholder('—'),
                Infolists\Components\TextEntry::make('license_state')->label(__('Status'))->badge()
                    ->state(fn (Party $r) => static::licenseLabel($r->licenseStatus()))->color(fn (Party $r) => static::licenseColor($r->licenseStatus())),
            ]),
            Infolists\Components\Section::make(__('Activity'))->collapsible()->collapsed()->schema([
                Infolists\Components\ViewEntry::make('chatter')->hiddenLabel()->view('filament.components.chatter')
                    ->state(fn (Party $r) => AuditLog::with('user')->where('auditable_type', $r->getMorphClass())->where('auditable_id', $r->id)->latest('id')->get()),
            ]),
        ]);
    }

    public static function licenseLabel(?string $status): string
    {
        return match ($status) {
            'expired' => __('Expired'), 'expiring' => __('Expiring soon'), 'valid' => __('Valid'), default => '—',
        };
    }

    public static function licenseColor(?string $status): string
    {
        return match ($status) {
            'expired' => 'danger', 'expiring' => 'warning', 'valid' => 'success', default => 'gray',
        };
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('code')
            ->columns([
                Tables\Columns\TextColumn::make('code')->label(__('Code'))->searchable()->sortable()->weight('bold'),
                Tables\Columns\TextColumn::make('name_ar')->formatStateUsing(\App\Support\Localized::name())->label(__('Name'))->searchable(['name_ar', 'name_en'])->description(fn (Party $record) => $record->parent_id ? __('Branch of :p', ['p' => $record->parent?->name]) : $record->name_en),
                Tables\Columns\TextColumn::make('has_branches')->label(__('Branches'))->badge()->color('info')->toggleable()
                    ->state(fn (Party $record) => $record->has_branches ? __('Main · :n branches', ['n' => $record->branches()->count()]) : null)->placeholder(''),
                Tables\Columns\TextColumn::make('trn')->label(__('TRN'))->searchable()->toggleable()->placeholder('—'),
                Tables\Columns\TextColumn::make('taxCode.code')->label(__('Tax'))->badge()->color('gray')->toggleable(),
                Tables\Columns\TextColumn::make('phone')->label(__('Phone'))->toggleable()->placeholder('—'),
                Tables\Columns\TextColumn::make('payment_terms_days')->label(__('Terms'))->suffix(' '.__('days'))->toggleable(),
                Tables\Columns\TextColumn::make('balance')->label(__('Balance'))->alignEnd()
                    ->state(fn (Party $record) => Money::format(abs($record->balance())).($record->balance() === 0 ? '' : ' '.($record->balance() > 0 ? __('Dr') : __('Cr')))),
                Tables\Columns\TextColumn::make('license_expiry_date')->label(__('Trade license'))->badge()->toggleable()
                    ->formatStateUsing(fn (Party $record) => static::licenseLabel($record->licenseStatus()).' · '.$record->license_expiry_date?->format('Y-m-d'))
                    ->color(fn (Party $record) => static::licenseColor($record->licenseStatus()))->placeholder('—')->sortable(),
                Tables\Columns\IconColumn::make('is_related_party')->label(__('Related'))->boolean()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\IconColumn::make('is_active')->label(__('Active'))->boolean(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('parent_id')->label(__('Branches of'))->searchable()
                    ->options(fn () => Party::where('company_id', Options::companyId())->where('type', static::partyType())->where('has_branches', true)
                        ->orderBy('code')->get()->mapWithKeys(fn ($p) => [$p->id => $p->label])->all()),
                Tables\Filters\TernaryFilter::make('is_active')->label(__('Active')),
                Tables\Filters\TernaryFilter::make('is_related_party')->label(__('Related party')),
                Tables\Filters\Filter::make('license_alert')->label(__('License expired or expiring'))->query(fn (Builder $q) => $q->licenseAlerts()),
            ])
            ->actions([Tables\Actions\ViewAction::make()->iconButton(), Tables\Actions\EditAction::make()->iconButton()])
            ->recordUrl(fn (Party $record) => static::getUrl('view', ['record' => $record]));
    }
}
