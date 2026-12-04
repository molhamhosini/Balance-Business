<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Concerns\ChecksPermissions;
use App\Filament\Admin\Pages\ItemCard;
use App\Filament\Admin\Resources\ItemResource\Pages;
use App\Filament\Admin\Support\Options;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\Warehouse;
use App\Services\Accounting\InventoryService;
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

/** Item card: code, barcode, units with conversion factors, price, tax and accounts (requirements §5). */
class ItemResource extends Resource
{
    use ChecksPermissions;

    protected static ?string $model = Item::class;
    protected static ?string $navigationIcon = 'heroicon-o-cube';
    protected static ?int $navigationSort = 1;
    protected static ?string $recordTitleAttribute = 'name_ar';
    protected static ?string $viewPermission = Perm::INVENTORY_VIEW;
    protected static ?string $createPermission = Perm::INVENTORY_MANAGE;

    public static function getNavigationGroup(): ?string { return __('Inventory'); }
    public static function getModelLabel(): string { return __('Item'); }
    public static function getPluralModelLabel(): string { return __('Items'); }
    public static function getGloballySearchableAttributes(): array { return ['code', 'barcode', 'name_ar', 'name_en']; }

    public static function canDelete(Model $record): bool { return false; }

    public static function form(Form $form): Form
    {
        $hasMoves = fn (?Item $record) => $record && $record->moves()->exists();

        return $form->schema([
            Forms\Components\Section::make()->columns(4)->schema([
                Forms\Components\TextInput::make('code')->label(__('Code'))->required()->maxLength(30)->default(fn () => Item::nextCode(Options::companyId()))
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('company_id', Options::companyId())),
                Forms\Components\TextInput::make('barcode')->label(__('Barcode')),
                Forms\Components\TextInput::make('name_ar')->label(__('Arabic name'))->required(),
                Forms\Components\TextInput::make('name_en')->label(__('English name')),
                Forms\Components\ToggleButtons::make('type')->label(__('Type'))->inline()->live()->required()->default('stock')
                    ->options(fn () => collect(Item::TYPES)->map(fn ($l) => __($l))->all())->disabled($hasMoves)->dehydrated(),
                Forms\Components\TextInput::make('unit')->label(__('Base unit'))->required()->default('كغ')->maxLength(20)->disabled($hasMoves)->dehydrated()
                    ->helperText(__('Stock is kept and costed in this unit.')),
                Forms\Components\TextInput::make('sale_price')->label(__('Sale price (per base unit)'))->numeric()->default(0),
                Forms\Components\Select::make('tax_code_id')->label(__('Tax code'))->options(fn () => Options::taxCodes())
                    ->helperText(__('Used when the customer/supplier card has no tax classification.')),
                Forms\Components\Toggle::make('is_active')->label(__('Active'))->default(true),
            ]),
            Forms\Components\Section::make(__('Accounts'))->columns(2)->collapsible()->schema([
                Forms\Components\Select::make('sales_account_id')->label(__('Sales account'))->options(fn () => Options::postableAccounts(fn ($q) => $q->where('class', 'revenue')))->searchable()->required(),
                Forms\Components\Select::make('inventory_account_id')->label(__('Inventory account'))->visible(fn (Get $get) => $get('type') === 'stock')
                    ->options(fn () => Options::postableAccounts(fn ($q) => $q->where('code', 'like', '114%')))->searchable()
                    ->default(fn () => \Filament\Facades\Filament::getTenant()->systemAccount('inventory')?->id),
                Forms\Components\Select::make('cogs_account_id')->label(__('Cost of sales account'))->visible(fn (Get $get) => $get('type') === 'stock')
                    ->options(fn () => Options::postableAccounts(fn ($q) => $q->where('class', 'cogs')))->searchable()
                    ->default(fn () => \Filament\Facades\Filament::getTenant()->systemAccount('cogs')?->id),
                Forms\Components\Select::make('purchase_account_id')->label(__('Purchase / expense account'))->visible(fn (Get $get) => $get('type') === 'service')
                    ->options(fn () => Options::postableAccounts(fn ($q) => $q->whereIn('class', ['cogs', 'expense'])))->searchable(),
            ]),
            Forms\Components\Section::make(__('Purchase and sale units'))->collapsible()->columns(4)
                ->description(__('E.g. bought by the carton, sold by the kg: 1 carton = 10 kg. Stock is kept and costed in the base unit.'))->schema([
                    Forms\Components\TextInput::make('purchase_unit')->label(__('Purchase unit'))->maxLength(20)->placeholder(fn (Get $get) => $get('unit') ?: __('Base unit'))
                        ->datalist(fn (Get $get) => array_values(static::unitOptions($get)))->live(onBlur: true)
                        ->afterStateUpdated(fn (Get $get, Forms\Set $set) => static::unitChanged('purchase', $get, $set)),
                    Forms\Components\TextInput::make('purchase_factor')->dehydrated(false)->numeric()->minValue(0.000001)->live(onBlur: true)
                        ->label(fn (Get $get) => __('Base units in one purchase unit').($get('unit') ? ' ('.$get('unit').')' : ''))
                        ->visible(fn (Get $get) => static::isOtherUnit($get, 'purchase_unit'))->required(fn (Get $get) => static::isOtherUnit($get, 'purchase_unit'))
                        ->afterStateUpdated(fn (Get $get, Forms\Set $set) => static::syncUnit($get, $set, 'purchase')),
                    Forms\Components\TextInput::make('sale_unit')->label(__('Sale unit'))->maxLength(20)->placeholder(fn (Get $get) => $get('unit') ?: __('Base unit'))
                        ->datalist(fn (Get $get) => array_values(static::unitOptions($get)))->live(onBlur: true)
                        ->afterStateUpdated(fn (Get $get, Forms\Set $set) => static::unitChanged('sale', $get, $set)),
                    Forms\Components\TextInput::make('sale_factor')->dehydrated(false)->numeric()->minValue(0.000001)->live(onBlur: true)
                        ->label(fn (Get $get) => __('Base units in one sale unit').($get('unit') ? ' ('.$get('unit').')' : ''))
                        ->visible(fn (Get $get) => static::isOtherUnit($get, 'sale_unit'))->required(fn (Get $get) => static::isOtherUnit($get, 'sale_unit'))
                        ->afterStateUpdated(fn (Get $get, Forms\Set $set) => static::syncUnit($get, $set, 'sale')),
                    Forms\Components\TextInput::make('purchase_to_sale')->dehydrated(false)->numeric()->minValue(0.000001)->live(onBlur: true)->columnSpan(2)
                        ->label(fn (Get $get) => __('Conversion factor: sale units in one purchase unit'))
                        ->helperText(fn (Get $get) => static::conversionText($get))
                        ->visible(fn (Get $get) => static::isOtherUnit($get, 'purchase_unit') || static::isOtherUnit($get, 'sale_unit'))
                        ->afterStateUpdated(function ($state, Get $get, Forms\Set $set) {
                            if ((float) $state <= 0 || ! static::isOtherUnit($get, 'purchase_unit')) {
                                return;
                            }
                            $sale = static::isOtherUnit($get, 'sale_unit') ? (float) $get('sale_factor') : 1.0;
                            $set('purchase_factor', static::trimNum((float) $state * $sale));
                            static::syncUnit($get, $set, 'purchase');
                        }),
                ]),
            Forms\Components\Section::make(__('Other units'))->description(__('E.g. carton = 10 kg. Invoices can use any of these units; stock is converted to the base unit.'))->collapsible()->collapsed()->schema([
                Forms\Components\Repeater::make('units')->relationship()->hiddenLabel()->columns(4)->defaultItems(0)->addActionLabel(__('Add unit'))->schema([
                    Forms\Components\TextInput::make('name')->label(__('Unit'))->required()->maxLength(20),
                    Forms\Components\TextInput::make('factor')->label(__('Base units per unit'))->numeric()->minValue(0.000001)->required(),
                    Forms\Components\TextInput::make('barcode')->label(__('Barcode')),
                    Forms\Components\TextInput::make('sale_price')->label(__('Sale price'))->numeric(),
                ])->live(onBlur: true)->afterStateUpdated(function (Get $get, Forms\Set $set) {
                    $set('purchase_factor', static::factorFor($get, $get('purchase_unit')));
                    $set('sale_factor', static::factorFor($get, $get('sale_unit')));
                    $set('purchase_to_sale', static::purchaseToSale($get));
                }),
            ]),
            Forms\Components\Section::make(__('Lots and expiry'))->description(__('Keep stock by lot / batch with production (or receipt) and expiry dates, warn before expiry and issue the earliest expiry first.'))
                ->visible(fn (Get $get) => $get('type') === 'stock')->collapsible()->columns(5)->schema([
                    Forms\Components\Toggle::make('track_lots')->label(__('Track lots and expiry'))->live()->inline(false),
                    Forms\Components\TextInput::make('shelf_life_days')->label(__('Shelf life (days)'))->numeric()->minValue(1)->visible(fn (Get $get) => $get('track_lots'))->live(onBlur: true)
                        ->helperText(__('Expiry = production date + these days, when no expiry date is entered.'))
                        ->afterStateUpdated(fn ($state, Get $get, Forms\Set $set) => $state && $get('validity_start_date') ? $set('validity_end_date', \Illuminate\Support\Carbon::parse($get('validity_start_date'))->addDays((int) $state)->toDateString()) : null),
                    Forms\Components\DatePicker::make('validity_start_date')->label(__('Validity start date'))->native(false)->displayFormat('Y-m-d')->visible(fn (Get $get) => $get('track_lots'))->live()
                        ->helperText(__('Production / receipt date used when a receipt gives none.'))
                        ->afterStateUpdated(function ($state, Get $get, Forms\Set $set) {
                            if ($state && $get('validity_end_date')) {
                                $set('shelf_life_days', max(1, (int) \Illuminate\Support\Carbon::parse($state)->diffInDays(\Illuminate\Support\Carbon::parse($get('validity_end_date')), false)));
                            } elseif ($state && $get('shelf_life_days')) {
                                $set('validity_end_date', \Illuminate\Support\Carbon::parse($state)->addDays((int) $get('shelf_life_days'))->toDateString());
                            }
                        }),
                    Forms\Components\DatePicker::make('validity_end_date')->label(__('Validity end date'))->native(false)->displayFormat('Y-m-d')->visible(fn (Get $get) => $get('track_lots'))->live()
                        ->afterOrEqual('validity_start_date')->helperText(__('Expiry date used when a receipt gives none.'))
                        ->afterStateUpdated(fn ($state, Get $get, Forms\Set $set) => $state && $get('validity_start_date') ? $set('shelf_life_days', max(1, (int) \Illuminate\Support\Carbon::parse($get('validity_start_date'))->diffInDays(\Illuminate\Support\Carbon::parse($state), false))) : null),
                    Forms\Components\TextInput::make('expiry_alert_days')->label(__('Warn before expiry (days)'))->numeric()->minValue(0)->visible(fn (Get $get) => $get('track_lots'))
                        ->placeholder((string) \App\Models\StockLot::DEFAULT_ALERT_DAYS),
                ]),
            Forms\Components\Section::make(__('Minimum and reorder levels'))->description(__('In the base unit. When the stock falls to the minimum, the item appears in the reorder report with a suggested quantity up to the maximum.'))
                ->visible(fn (Get $get) => $get('type') === 'stock')->collapsible()->schema([
                    Forms\Components\Repeater::make('stockLevels')->relationship()->hiddenLabel()->columns(3)->defaultItems(0)->addActionLabel(__('Add level'))
                        ->mutateRelationshipDataBeforeCreateUsing(fn (array $data) => $data + ['company_id' => Options::companyId()])
                        ->schema([
                            Forms\Components\Select::make('warehouse_id')->label(__('Warehouse'))->options(fn () => Options::warehouses())->placeholder(__('All warehouses')),
                            Forms\Components\TextInput::make('min_qty')->label(__('Minimum (reorder point)'))->numeric()->minValue(0)->required(),
                            Forms\Components\TextInput::make('max_qty')->label(__('Maximum (order up to)'))->numeric()->minValue(0)->gte('min_qty')
                                ->placeholder(__('Twice the minimum')),
                        ]),
                ]),
        ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\ViewEntry::make('smart')->hiddenLabel()->view('filament.components.smart-buttons')->state(fn (Item $record) => $record->isStock() ? array_values(array_filter([
                ['icon' => 'heroicon-o-cube', 'label' => __('On hand').' ('.$record->unit.')', 'value' => number_format((float) $record->qty_on_hand, 3), 'url' => ItemCard::getUrl(['item' => $record->id])],
                ['icon' => 'heroicon-o-banknotes', 'label' => __('Stock value'), 'value' => Money::format($record->stock_value), 'url' => ItemCard::getUrl(['item' => $record->id])],
                ['icon' => 'heroicon-o-scale', 'label' => __('Average cost'), 'value' => $record->costLabel(), 'url' => ItemCard::getUrl(['item' => $record->id])],
                $record->tracksLots() ? ['icon' => 'heroicon-o-calendar-days', 'label' => __('Lots'), 'value' => (string) app(\App\Services\Accounting\InventoryService::class)->lotBalances($record)->count(), 'url' => \App\Filament\Admin\Pages\StockLots::getUrl(['item' => $record->id])] : null,
            ])) : []),
            Infolists\Components\Section::make(fn (Item $record) => $record->label)->columns(4)->schema([
                Infolists\Components\TextEntry::make('type')->label(__('Type'))->badge()->formatStateUsing(fn ($state) => __(Item::TYPES[$state])),
                Infolists\Components\TextEntry::make('unit')->label(__('Base unit')),
                Infolists\Components\TextEntry::make('barcode')->label(__('Barcode'))->placeholder('—'),
                Infolists\Components\TextEntry::make('sale_price')->label(__('Sale price'))->numeric(2, locale: 'en'),
                Infolists\Components\TextEntry::make('taxCode.label')->label(__('Tax code'))->placeholder('—'),
                Infolists\Components\TextEntry::make('salesAccount.label')->label(__('Sales account'))->placeholder('—'),
                Infolists\Components\TextEntry::make('inventoryAccount.label')->label(__('Inventory account'))->placeholder('—')->visible(fn (Item $record) => $record->isStock()),
                Infolists\Components\TextEntry::make('cogsAccount.label')->label(__('Cost of sales account'))->placeholder('—')->visible(fn (Item $record) => $record->isStock()),
                Infolists\Components\TextEntry::make('purchaseAccount.label')->label(__('Purchase / expense account'))->placeholder('—')->visible(fn (Item $record) => ! $record->isStock()),
                Infolists\Components\TextEntry::make('purchase_unit')->label(__('Purchase unit'))->placeholder(fn (Item $record) => $record->unit),
                Infolists\Components\TextEntry::make('sale_unit')->label(__('Sale unit'))->placeholder(fn (Item $record) => $record->unit),
                Infolists\Components\TextEntry::make('conversion')->label(__('Conversion factor'))->placeholder('—')
                    ->state(fn (Item $record) => $record->conversionText()),
                Infolists\Components\TextEntry::make('valuation')->label(__('Valuation method'))->visible(fn (Item $record) => $record->isStock())
                    ->state(fn (Item $record) => \App\Support\CostLabel::method($record->company)),
                Infolists\Components\TextEntry::make('lots_info')->label(__('Lots and expiry'))->visible(fn (Item $record) => $record->isStock())
                    ->state(fn (Item $record) => $record->track_lots
                        ? __('Tracked').($record->shelf_life_days ? ' · '.__('Shelf life :n days', ['n' => $record->shelf_life_days]) : '')
                            .($record->validity_start_date ? ' · '.__('Validity start date').' '.$record->validity_start_date->format('Y-m-d') : '')
                            .($record->validity_end_date ? ' · '.__('Validity end date').' '.$record->validity_end_date->format('Y-m-d') : '').' · '.__('Warn :n days before expiry', ['n' => $record->expiry_alert_days ?? \App\Models\StockLot::DEFAULT_ALERT_DAYS])
                        : __('Not tracked')),
                Infolists\Components\TextEntry::make('levels_info')->label(__('Minimum and reorder levels'))->visible(fn (Item $record) => $record->isStock())->columnSpan(2)->placeholder('—')
                    ->state(fn (Item $record) => $record->stockLevels()->with('warehouse')->get()->map(fn ($l) => ($l->warehouse?->name ?? __('All warehouses')).': '.__('min').' '.rtrim(rtrim((string) $l->min_qty, '0'), '.')
                        .($l->max_qty !== null ? ' · '.__('max').' '.rtrim(rtrim((string) $l->max_qty, '0'), '.') : '').' '.$record->unit)->implode(' — ')),
                Infolists\Components\TextEntry::make('units_list')->label(__('Other units'))->columnSpanFull()->placeholder('—')
                    ->state(fn (Item $record) => $record->units->map(fn ($u) => $u->name.' = '.rtrim(rtrim((string) $u->factor, '0'), '.').' '.$record->unit)->implode(' · ')),
            ]),
            Infolists\Components\Section::make(__('Stock by warehouse'))->visible(fn (Item $record) => $record->isStock())->schema([
                Infolists\Components\RepeatableEntry::make('by_warehouse')->hiddenLabel()->columns(2)->contained(false)
                    ->state(fn (Item $record) => Warehouse::where('company_id', $record->company_id)->orderBy('code')->get()
                        ->map(fn ($w) => ['warehouse' => $w->label, 'qty' => number_format((float) InventoryService::qty(InventoryService::milli($record->qtyIn($w->id))), 3).' '.$record->unit])
                        ->filter(fn ($r) => (float) str_replace(',', '', $r['qty']) != 0)->values()->all())
                    ->schema([
                        Infolists\Components\TextEntry::make('warehouse')->hiddenLabel(),
                        Infolists\Components\TextEntry::make('qty')->hiddenLabel()->weight('bold'),
                    ]),
            ]),
            Infolists\Components\Section::make(__('Activity'))->collapsible()->collapsed()->schema([
                Infolists\Components\ViewEntry::make('chatter')->hiddenLabel()->view('filament.components.chatter')
                    ->state(fn (Item $record) => AuditLog::with('user')->where('auditable_type', $record->getMorphClass())->where('auditable_id', $record->id)->latest('id')->get()),
            ]),
        ]);
    }

    public static function isOtherUnit(Get $get, string $field): bool
    {
        $u = trim((string) $get($field));

        return $u !== '' && $u !== trim((string) $get('unit'));
    }

    /** Base units in one unit, from the units being edited ('' when unknown). */
    public static function factorFor(Get $get, ?string $unit): ?string
    {
        $unit = trim((string) $unit);
        if ($unit === '' || $unit === trim((string) $get('unit'))) {
            return null;
        }
        $f = collect($get('units') ?? [])->firstWhere('name', $unit)['factor'] ?? null;

        return $f !== null && $f !== '' ? static::trimNum((float) $f) : null;
    }

    public static function trimNum(float $n): string
    {
        return rtrim(rtrim(number_format($n, 6, '.', ''), '0'), '.');
    }

    public static function purchaseToSale(Get $get): ?string
    {
        $p = static::isOtherUnit($get, 'purchase_unit') ? (float) $get('purchase_factor') : 1.0;
        $s = static::isOtherUnit($get, 'sale_unit') ? (float) $get('sale_factor') : 1.0;

        return $p > 0 && $s > 0 ? static::trimNum($p / $s) : null;
    }

    public static function conversionText(Get $get): ?string
    {
        $base = $get('unit') ?: '';
        $pu = trim((string) $get('purchase_unit')) ?: $base;
        $su = trim((string) $get('sale_unit')) ?: $base;
        $ratio = static::purchaseToSale($get);
        if (! $ratio) {
            return null;
        }
        $parts = ['1 '.$pu.' = '.$ratio.' '.$su];
        if (static::isOtherUnit($get, 'purchase_unit') && $su !== $base) {
            $parts[] = '1 '.$pu.' = '.static::trimNum((float) $get('purchase_factor')).' '.$base;
        }
        if (static::isOtherUnit($get, 'sale_unit')) {
            $parts[] = '1 '.$su.' = '.static::trimNum((float) $get('sale_factor')).' '.$base;
        }

        return implode(' · ', $parts);
    }

    /** A purchase / sale unit was typed: take its factor when the unit is known, else keep the one entered. */
    public static function unitChanged(string $side, Get $get, Forms\Set $set): void
    {
        $known = static::factorFor($get, $get($side.'_unit'));
        if ($known !== null) {
            $set($side.'_factor', $known);
        } else {
            static::syncUnit($get, $set, $side);
        }
        $set('purchase_to_sale', static::purchaseToSale($get));
    }

    /** Keep the other-units list in step with the purchase / sale unit and its factor. */
    public static function syncUnit(Get $get, Forms\Set $set, string $side): void
    {
        $name = trim((string) $get($side.'_unit'));
        $factor = (float) $get($side.'_factor');
        if ($name !== '' && $name !== trim((string) $get('unit')) && $factor > 0) {
            $units = $get('units') ?? [];
            $key = collect($units)->search(fn ($u) => ($u['name'] ?? null) === $name);
            if ($key === false) {
                $units[(string) \Illuminate\Support\Str::uuid()] = ['name' => $name, 'factor' => static::trimNum($factor), 'barcode' => null, 'sale_price' => null];
            } else {
                $units[$key]['factor'] = static::trimNum($factor);
            }
            $set('units', $units);
        }
        $set('purchase_to_sale', static::purchaseToSale($get));
    }

    /** Base unit plus the other units being edited, by name. */
    public static function unitOptions(Get $get): array
    {
        $names = collect($get('units') ?? [])->pluck('name')->filter()->prepend($get('unit'))->filter()->unique()->values();

        return $names->mapWithKeys(fn ($n) => [$n => $n])->all();
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('code')->columns([
            Tables\Columns\TextColumn::make('code')->label(__('Code'))->weight('bold')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('name_ar')->formatStateUsing(\App\Support\Localized::name())->label(__('Name'))->searchable(['name_ar', 'name_en', 'barcode'])->description(fn (Item $r) => $r->barcode),
            Tables\Columns\TextColumn::make('type')->label(__('Type'))->badge()->formatStateUsing(fn ($state) => __(Item::TYPES[$state]))->color(fn ($state) => $state === 'stock' ? 'info' : 'gray'),
            Tables\Columns\TextColumn::make('unit')->label(__('Unit')),
            Tables\Columns\TextColumn::make('sale_price')->label(__('Sale price'))->numeric(2, locale: 'en')->alignEnd(),
            Tables\Columns\TextColumn::make('qty_on_hand')->label(__('On hand'))->numeric(3, locale: 'en')->alignEnd()->sortable()
                ->color(fn ($state) => (float) $state < 0 ? 'danger' : null),
            Tables\Columns\TextColumn::make('avg_cost')->label(__('Average cost'))->alignEnd()->toggleable()
                ->formatStateUsing(fn (Item $record) => $record->isStock() ? $record->costLabel() : '—'),
            Tables\Columns\TextColumn::make('stock_value')->label(fn () => __('Stock value').' ('.\App\Support\CostLabel::currency().')')->numeric(2, locale: 'en')->alignEnd()
                ->summarize(Tables\Columns\Summarizers\Sum::make()->label('')->numeric(2, locale: 'en')),
            Tables\Columns\IconColumn::make('is_active')->label(__('Active'))->boolean()->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            Tables\Filters\SelectFilter::make('type')->label(__('Type'))->options(fn () => collect(Item::TYPES)->map(fn ($l) => __($l))->all()),
            Tables\Filters\TernaryFilter::make('is_active')->label(__('Active')),
        ])->actions([
            Tables\Actions\Action::make('card')->label(__('Item card'))->icon('heroicon-o-queue-list')->iconButton()->visible(fn (Item $r) => $r->isStock())
                ->url(fn (Item $r) => ItemCard::getUrl(['item' => $r->id])),
            Tables\Actions\EditAction::make()->iconButton(),
        ])->recordUrl(fn (Item $r) => static::getUrl('view', ['record' => $r]));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListItems::route('/'),
            'create' => Pages\CreateItem::route('/create'),
            'view' => Pages\ViewItem::route('/{record}'),
            'edit' => Pages\EditItem::route('/{record}/edit'),
        ];
    }
}
