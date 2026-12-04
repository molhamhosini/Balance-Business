<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Concerns\ChecksPermissions;
use App\Filament\Admin\Concerns\NotifiesAccountingErrors;
use App\Filament\Admin\Resources\StockDocumentResource\Pages;
use App\Filament\Admin\Support\Options;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\StockDocument;
use App\Services\Accounting\InventoryService;
use App\Support\Perm;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Stock documents: opening stock, issue, warehouse transfer, physical count (reviewed), landed cost, processing loss, disassembly / production. */
class StockDocumentResource extends Resource
{
    use ChecksPermissions, NotifiesAccountingErrors;

    protected static ?string $model = StockDocument::class;
    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';
    protected static ?int $navigationSort = 2;
    protected static ?string $viewPermission = Perm::INVENTORY_VIEW;
    protected static ?string $createPermission = Perm::INVENTORY_MANAGE;

    public static function getNavigationGroup(): ?string { return __('Inventory'); }
    public static function getModelLabel(): string { return __('Stock document'); }
    public static function getPluralModelLabel(): string { return __('Stock documents'); }

    public static function isEditable(Model $record): bool { return $record->status === 'draft'; }

    public static function form(Form $form): Form
    {
        $is = fn (string ...$types) => fn (Get $get) => in_array($get('type'), $types, true);
        $isLine = fn (string ...$types) => fn (Get $get) => in_array($get('../../type'), $types, true);
        $lineItem = fn (Get $get) => $get('item_id') ? Item::find($get('item_id')) : null;
        $tracks = fn (Get $get) => (bool) $lineItem($get)?->tracksLots();
        $isOutput = fn (Get $get) => $get('../../type') === 'production' && $get('role') === 'output';

        return $form->schema([
            Forms\Components\Section::make()->columns(4)->schema([
                Forms\Components\Select::make('type')->label(__('Document type'))->required()->live()
                    ->options(fn () => collect(StockDocument::TYPES)->except('closing')->map(fn ($l) => __($l))->all())->default(fn () => request('type', 'issue'))
                    ->disabled(fn (?StockDocument $record) => (bool) $record?->exists)->dehydrated(),
                Forms\Components\DatePicker::make('date')->label(__('Accounting date'))->default(now())->required()->native(false)->displayFormat('Y-m-d'),
                Forms\Components\Select::make('branch_id')->label(__('Branch'))->options(fn () => Options::branches())->default(fn () => array_key_first(Options::branches()))->required(),
                Forms\Components\Select::make('warehouse_id')->label(fn (Get $get) => $get('type') === 'transfer' ? __('From warehouse') : __('Warehouse'))->live()
                    ->options(fn () => Options::warehouses())->default(fn () => array_key_first(Options::warehouses()))->required(fn (Get $get) => $get('type') !== 'landed_cost'),
                Forms\Components\Select::make('to_warehouse_id')->label(__('To warehouse'))->options(fn () => Options::warehouses())->visible($is('transfer'))->required($is('transfer'))->different('warehouse_id'),
                Forms\Components\ToggleButtons::make('loss_treatment')->label(__('Loss treatment'))->inline()->visible($is('processing'))->default('absorb')->live()
                    ->options(fn () => collect(StockDocument::LOSS_TREATMENTS)->map(fn ($l) => __($l))->all())->columnSpan(2),
                Forms\Components\Select::make('counter_account_id')->searchable()
                    ->visible(fn (Get $get) => in_array($get('type'), ['opening', 'issue', 'count', 'landed_cost', 'production'], true) || ($get('type') === 'processing' && $get('loss_treatment') === 'expense'))
                    ->required(fn (Get $get) => in_array($get('type'), ['opening', 'issue', 'landed_cost'], true) || ($get('type') === 'production' && (float) $get('amount') > 0))
                    ->label(fn (Get $get) => match ($get('type')) {
                        'opening' => __('Opening balance account'), 'issue' => __('Expense / cost account'),
                        'count' => __('Difference account (default: inventory variance)'),
                        'processing' => __('Loss account (default: inventory variance)'),
                        'production' => __('Account to credit for the additional cost'),
                        default => __('Account to credit (payable / clearing)'),
                    })
                    ->options(fn (Get $get) => Options::postableAccounts(fn ($q) => match ($get('type')) {
                        'opening' => $q->where('class', 'equity'), 'issue', 'count', 'processing' => $q->whereIn('class', ['cogs', 'expense']), default => $q,
                    })),
                Forms\Components\TextInput::make('amount')->live(onBlur: true)
                    ->label(fn (Get $get) => $get('type') === 'production' ? __('Additional cost (labour, packing…)') : __('Landed cost amount'))
                    ->numeric()->minValue(fn (Get $get) => $get('type') === 'production' ? 0 : 0.01)->visible($is('landed_cost', 'production'))->required($is('landed_cost'))
                    ->suffix(fn () => \App\Support\CostLabel::currency()),
                Forms\Components\ToggleButtons::make('allocation')->label(fn (Get $get) => $get('type') === 'production' ? __('Share the cost by') : __('Allocate by'))->inline()->visible($is('landed_cost', 'production'))->default('value')
                    ->options(fn (Get $get) => $get('type') === 'production' ? ['value' => __('Sales value'), 'quantity' => __('Quantity')] : ['value' => __('Value'), 'quantity' => __('Quantity')])
                    ->helperText(fn (Get $get) => $get('type') === 'production' ? __('Used when no cost share (%) is entered on the produced items.') : null),
                Forms\Components\TextInput::make('description')->label(__('Description'))->columnSpanFull(),
            ]),
            Forms\Components\Section::make(fn (Get $get) => $get('type') === 'landed_cost' ? __('Purchase bills to charge') : __('Items'))
                ->description(fn (Get $get) => match ($get('type')) {
                    'count' => __('Enter the counted quantity. The differences are computed for review and approval before posting.'),
                    'landed_cost' => __('The amount is spread over the stock items of these bills and raises their average cost.'),
                    'opening' => __('Quantity in the base unit and cost per base unit.'),
                    'processing' => __('Quantity before (e.g. weight received) and after processing (cleaning, trimming, drying…). The difference is the loss.'),
                    'production' => __('Consumed items leave stock at average cost; their cost (plus any additional cost) is shared over the produced items. Use it to break one item into several products, or to make one product from several items.'),
                    default => __('Quantities in the base unit. Cost is taken from the weighted average.').' '.\App\Support\CostLabel::method(\Filament\Facades\Filament::getTenant()),
                })
                ->schema([
                    Forms\Components\Repeater::make('lines')->hiddenLabel()->columns(6)->minItems(1)->defaultItems(1)->addActionLabel(__('Add line'))->schema([
                        Forms\Components\ToggleButtons::make('role')->label(__('Line'))->inline()->visible($isLine('production'))->default('input')->live()
                            ->options(['input' => __('Consumed'), 'output' => __('Produced')])->colors(['input' => 'danger', 'output' => 'success'])->columnSpan(2),
                        Forms\Components\Select::make('item_id')->label(__('Item'))->options(fn () => Options::items('stock'))->searchable()->live()
                            ->visible(fn (Get $get) => $get('../../type') !== 'landed_cost')->required(fn (Get $get) => $get('../../type') !== 'landed_cost')->columnSpan(2)
                            ->helperText(fn ($state, Get $get) => $state && ($i = Item::find($state)) ? __('On hand').': '.number_format((float) ($get('../../warehouse_id') ? $i->qtyIn((int) $get('../../warehouse_id')) : $i->qty_on_hand), 3).' '.$i->unit.' · '.__('Average cost').' '.$i->costLabel() : null),
                        Forms\Components\Select::make('lot_id')->label(__('Lot / batch'))->columnSpan(2)
                            ->visible(fn (Get $get) => $tracks($get) && in_array($get('../../type'), ['issue', 'transfer', 'count', 'processing', 'production'], true) && ! $isOutput($get))
                            ->options(fn (Get $get) => \App\Services\Accounting\StockAlerts::lotOptions($lineItem($get), $get('../../warehouse_id') ? (int) $get('../../warehouse_id') : null))
                            ->placeholder(fn (Get $get) => $get('../../type') === 'count' ? __('Whole item (all lots)') : __('Automatic: earliest expiry first')),
                        Forms\Components\TextInput::make('input_quantity')->label(__('Quantity before'))->numeric()->minValue(0.001)->visible($isLine('processing'))->required($isLine('processing'))->live(onBlur: true),
                        Forms\Components\TextInput::make('quantity')->live(onBlur: true)
                            ->label(fn (Get $get) => match ($get('../../type')) { 'count' => __('Counted quantity'), 'processing' => __('Quantity after'), default => __('Quantity') })
                            ->numeric()->required(fn (Get $get) => $get('../../type') !== 'landed_cost')->visible(fn (Get $get) => $get('../../type') !== 'landed_cost')
                            ->helperText(function (Get $get) {
                                if ($get('../../type') !== 'processing' || ! (float) $get('input_quantity')) {
                                    return null;
                                }
                                $loss = (float) $get('input_quantity') - (float) $get('quantity');

                                return __('Loss').': '.number_format($loss, 3).' ('.number_format($loss * 100 / (float) $get('input_quantity'), 2).'%)';
                            }),
                        Forms\Components\TextInput::make('unit_cost')->label(fn (Get $get) => __('Unit cost').' ('.\App\Support\CostLabel::unitHeading($lineItem($get)?->unit).')')->numeric()->minValue(0)->visible($isLine('opening'))->required($isLine('opening')),
                        Forms\Components\TextInput::make('cost_share')->label(__('Cost share %'))->numeric()->minValue(0)->maxValue(100)->visible($isOutput)
                            ->placeholder(__('By the rule above')),
                        Forms\Components\TextInput::make('lot_no')->label(__('Lot / batch no.'))->maxLength(60)
                            ->visible(fn (Get $get) => $tracks($get) && ($get('../../type') === 'opening' || $isOutput($get)))
                            ->placeholder(fn (Get $get) => $isOutput($get) ? __('Automatic: source lot') : __('Automatic: document no.')),
                        Forms\Components\DatePicker::make('production_date')->label(__('Production / receipt date'))->native(false)->displayFormat('Y-m-d')
                            ->visible(fn (Get $get) => $tracks($get) && ($get('../../type') === 'opening' || $isOutput($get)))->placeholder(__('Document date')),
                        Forms\Components\DatePicker::make('expiry_date')->label(__('Expiry date'))->native(false)->displayFormat('Y-m-d')->afterOrEqual('production_date')
                            ->visible(fn (Get $get) => $tracks($get) && ($get('../../type') === 'opening' || $isOutput($get)))
                            ->placeholder(fn (Get $get) => $isOutput($get) ? __('Automatic: earliest of the source lots') : (($d = $lineItem($get)?->shelf_life_days) ? __('Automatic: :n days after production', ['n' => $d]) : null)),
                        Forms\Components\Select::make('invoice_id')->label(__('Purchase bill'))->visible($isLine('landed_cost'))->required($isLine('landed_cost'))->searchable()->columnSpan(3)
                            ->options(fn () => Invoice::where('company_id', Options::companyId())->where('kind', 'purchase')->where('status', 'posted')->with('party')->latest('date')->limit(300)->get()
                                ->mapWithKeys(fn ($i) => [$i->id => $i->number.' · '.$i->party?->name.' · '.$i->date->format('Y-m-d')])->all()),
                    ]),
                    Forms\Components\Placeholder::make('production_summary')->hiddenLabel()->visible($is('production'))
                        ->content(function (Get $get) {
                            $in = collect($get('lines') ?? [])->where('role', '!=', 'output')->sum(fn ($l) => (float) ($l['quantity'] ?? 0));
                            $out = collect($get('lines') ?? [])->where('role', 'output')->sum(fn ($l) => (float) ($l['quantity'] ?? 0));

                            return $in > 0 ? __('Consumed :i · produced :o · loss :l (:p%)', ['i' => number_format($in, 3), 'o' => number_format($out, 3), 'l' => number_format($in - $out, 3), 'p' => number_format(($in - $out) * 100 / $in, 2)]) : null;
                        }),
                ]),
        ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        $type = fn (string ...$t) => fn ($livewire) => in_array($livewire->record->type, $t, true);
        $unitCost = fn ($l) => $l->item ? $l->item->costLabel($l->unit_cost) : number_format((float) $l->unit_cost, 4);

        return $infolist->schema([
            Infolists\Components\Grid::make(2)->schema([
                Infolists\Components\ViewEntry::make('smart')->hiddenLabel()->view('filament.components.smart-buttons')->state(fn (StockDocument $record) => array_values(array_filter([
                    $record->journalEntry ? ['icon' => 'heroicon-o-book-open', 'label' => __('Journal entry'), 'value' => $record->journalEntry->number, 'url' => JournalEntryResource::getUrl('view', ['record' => $record->journalEntry])] : null,
                ]))),
                Infolists\Components\ViewEntry::make('statusbar')->hiddenLabel()->view('filament.components.statusbar')
                    ->state(fn (StockDocument $record) => ['current' => $record->status, 'steps' => ['draft' => __('Draft')] + ($record->type === 'count' ? ['review' => __('Under review')] : []) + ['posted' => $record->type === 'count' ? __('Approved and posted') : __('Posted')] + ($record->status === 'cancelled' ? ['cancelled' => __('Cancelled')] : [])]),
            ]),
            Infolists\Components\Section::make(fn (StockDocument $record) => __(StockDocument::TYPES[$record->type]).' '.$record->display_number)->columns(4)->schema([
                Infolists\Components\TextEntry::make('date')->label(__('Accounting date'))->date('Y-m-d'),
                Infolists\Components\TextEntry::make('branch.name')->label(__('Branch')),
                Infolists\Components\TextEntry::make('warehouse.label')->label(__('Warehouse'))->placeholder('—'),
                Infolists\Components\TextEntry::make('toWarehouse.label')->label(__('To warehouse'))->visible(fn (StockDocument $r) => $r->type === 'transfer'),
                Infolists\Components\TextEntry::make('counterAccount.label')->label(__('Counter account'))->placeholder('—'),
                Infolists\Components\TextEntry::make('amount')->label(fn (StockDocument $r) => $r->type === 'production' ? __('Additional cost (labour, packing…)') : __('Landed cost amount'))->numeric(2, locale: 'en')->visible(fn (StockDocument $r) => in_array($r->type, ['landed_cost', 'production'], true))->placeholder('—'),
                Infolists\Components\TextEntry::make('loss_treatment')->label(__('Loss treatment'))->visible(fn (StockDocument $r) => $r->type === 'processing')->formatStateUsing(fn ($state) => __(StockDocument::LOSS_TREATMENTS[$state] ?? $state)),
                Infolists\Components\TextEntry::make('valuation')->label(__('Valuation method'))->state(fn (StockDocument $r) => \App\Support\CostLabel::method($r->company)),
                Infolists\Components\TextEntry::make('reviewer.name')->label(__('Sent for review by'))->visible(fn (StockDocument $r) => $r->type === 'count' && $r->reviewed_by)
                    ->formatStateUsing(fn (StockDocument $record) => $record->reviewer?->name.' · '.$record->reviewed_at?->format('Y-m-d H:i')),
                Infolists\Components\TextEntry::make('approver.name')->label(fn (StockDocument $r) => $r->type === 'count' ? __('Approved by') : __('Posted by'))->placeholder('—')->visible(fn (StockDocument $r) => (bool) $r->posted_by),
                Infolists\Components\TextEntry::make('description')->label(__('Description'))->placeholder('—')->columnSpanFull(),
            ]),
            Infolists\Components\Section::make(__('Lines'))->schema([
                Infolists\Components\RepeatableEntry::make('lines')->hiddenLabel()->columns(8)->schema([
                    Infolists\Components\TextEntry::make('role')->label(__('Line'))->badge()->visible($type('production'))
                        ->formatStateUsing(fn ($state) => $state === 'output' ? __('Produced') : __('Consumed'))->color(fn ($state) => $state === 'output' ? 'success' : 'danger'),
                    Infolists\Components\TextEntry::make('item.label')->label(__('Item'))->placeholder('—')->columnSpan(2),
                    Infolists\Components\TextEntry::make('lot.label')->label(__('Lot / batch'))->placeholder('—'),
                    Infolists\Components\TextEntry::make('input_quantity')->label(__('Quantity before'))->numeric(3, locale: 'en')->visible($type('processing')),
                    Infolists\Components\TextEntry::make('quantity')->label(fn ($livewire) => match ($livewire->record->type) { 'count' => __('Counted quantity'), 'processing' => __('Quantity after'), default => __('Quantity') })
                        ->formatStateUsing(fn ($state, $record) => number_format((float) $state, 3).' '.$record->item?->unit),
                    Infolists\Components\TextEntry::make('loss')->label(__('Loss'))->visible($type('processing'))
                        ->state(fn ($record) => (float) $record->input_quantity > 0 ? number_format((float) $record->input_quantity - (float) $record->quantity, 3).' ('.number_format(((float) $record->input_quantity - (float) $record->quantity) * 100 / (float) $record->input_quantity, 2).'%)' : '—'),
                    Infolists\Components\TextEntry::make('system_quantity')->label(__('Book quantity'))->numeric(3, locale: 'en')->placeholder('—')->visible($type('count')),
                    Infolists\Components\TextEntry::make('difference')->label(__('Difference'))->visible($type('count'))->placeholder('—')
                        ->state(fn ($record) => $record->system_quantity === null ? null : number_format((float) $record->quantity - (float) $record->system_quantity, 3))
                        ->color(fn ($state) => $state === null ? null : ((float) str_replace(',', '', $state) < 0 ? 'danger' : ((float) str_replace(',', '', $state) > 0 ? 'success' : null))),
                    Infolists\Components\TextEntry::make('unit_cost')->label(__('Unit cost'))->placeholder('—')->state(fn ($record) => $record->unit_cost !== null ? $unitCost($record) : null),
                    Infolists\Components\TextEntry::make('cost_share')->label(__('Cost share %'))->numeric(2, locale: 'en')->placeholder('—')->visible($type('production')),
                    Infolists\Components\TextEntry::make('value')->label(fn () => __('Value').' ('.\App\Support\CostLabel::currency().')')->numeric(2, locale: 'en')->placeholder('—'),
                    Infolists\Components\TextEntry::make('invoice.number')->label(__('Purchase bill'))->placeholder('—')->visible($type('landed_cost')),
                ]),
                Infolists\Components\TextEntry::make('count_total')->label(__('Net count difference'))->visible(fn (StockDocument $r) => $r->type === 'count' && $r->status !== 'draft')
                    ->state(fn (StockDocument $r) => \App\Support\Money::format($r->lines->sum(fn ($l) => \App\Support\Money::toCents($l->value ?? 0))).' '.\App\Support\CostLabel::currency()),
                Infolists\Components\TextEntry::make('production_loss')->label(__('Loss'))->visible(fn (StockDocument $r) => $r->type === 'production')
                    ->state(function (StockDocument $r) {
                        $in = $r->lines->where('role', 'input')->sum(fn ($l) => (float) $l->quantity);
                        $out = $r->lines->where('role', 'output')->sum(fn ($l) => (float) $l->quantity);

                        return $in > 0 ? number_format($in - $out, 3).' ('.number_format(($in - $out) * 100 / $in, 2).'%)' : '—';
                    }),
            ]),
            Infolists\Components\Section::make(__('Activity'))->collapsible()->schema([
                Infolists\Components\ViewEntry::make('chatter')->hiddenLabel()->view('filament.components.chatter')
                    ->state(fn (StockDocument $record) => AuditLog::with('user')->where('auditable_type', $record->getMorphClass())->where('auditable_id', $record->id)->latest('id')->get()),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('date', 'desc')->columns([
            Tables\Columns\TextColumn::make('display_number')->label(__('Number'))->searchable(['number'])->weight('bold'),
            Tables\Columns\TextColumn::make('type')->label(__('Type'))->badge()->formatStateUsing(fn ($state) => __(StockDocument::TYPES[$state])),
            Tables\Columns\TextColumn::make('date')->label(__('Date'))->date('Y-m-d')->sortable(),
            Tables\Columns\TextColumn::make('warehouse.name_ar')->formatStateUsing(\App\Support\Localized::name('warehouse'))->label(__('Warehouse'))->placeholder('—'),
            Tables\Columns\TextColumn::make('description')->label(__('Description'))->limit(40)->placeholder('—'),
            Tables\Columns\TextColumn::make('status')->label(__('Status'))->badge()->formatStateUsing(fn ($state) => __(StockDocument::STATUSES[$state]))
                ->color(fn ($state) => match ($state) { 'posted' => 'success', 'cancelled' => 'danger', 'review' => 'warning', default => 'gray' }),
        ])->filters([
            Tables\Filters\SelectFilter::make('type')->label(__('Type'))->options(fn () => collect(StockDocument::TYPES)->map(fn ($l) => __($l))->all()),
            Tables\Filters\SelectFilter::make('status')->label(__('Status'))->options(fn () => collect(StockDocument::STATUSES)->map(fn ($l) => __($l))->all()),
        ])->actions([Tables\Actions\ViewAction::make()->iconButton(), Tables\Actions\EditAction::make()->iconButton()])
            ->recordUrl(fn (StockDocument $record) => static::getUrl('view', ['record' => $record]));
    }

    public static function headerActions(): array
    {
        $svc = fn () => app(InventoryService::class);
        $isCount = fn (StockDocument $record, string $status) => $record->type === 'count' && $record->status === $status;

        return [
            Action::make('fillCount')->label(__('Fill with stock items'))->icon('heroicon-o-queue-list')->color('gray')
                ->visible(fn (StockDocument $record) => $isCount($record, 'draft') && auth()->user()->can(Perm::INVENTORY_MANAGE))
                ->action(fn (StockDocument $record, $livewire) => static::attempt(fn () => $svc()->fillCount($record, auth()->user()), __('Lines added')) && $livewire->refreshRecord()),
            Action::make('submitCount')->label(__('Compute differences and send for review'))->icon('heroicon-o-scale')->color('warning')->requiresConfirmation()
                ->visible(fn (StockDocument $record) => $isCount($record, 'draft') && auth()->user()->can(Perm::INVENTORY_MANAGE))
                ->action(fn (StockDocument $record, $livewire) => static::attempt(fn () => $svc()->submitCount($record, auth()->user()), __('Sent for review')) && $livewire->refreshRecord()),
            Action::make('backToDraft')->label(__('Back to draft'))->icon('heroicon-o-arrow-uturn-left')->color('gray')
                ->visible(fn (StockDocument $record) => $isCount($record, 'review') && auth()->user()->can(Perm::INVENTORY_MANAGE))
                ->form([Forms\Components\TextInput::make('reason')->label(__('Reason'))])
                ->action(fn (StockDocument $record, array $data, $livewire) => static::attempt(fn () => $svc()->countBackToDraft($record, auth()->user(), $data['reason'] ?? null), __('Back to draft')) && $livewire->refreshRecord()),
            Action::make('post')->label(fn (StockDocument $record) => $record->type === 'count' ? __('Approve and post') : __('Post'))->icon('heroicon-o-check-circle')->requiresConfirmation()
                ->modalDescription(fn (StockDocument $record) => $record->type === 'count' ? __('The approved differences are posted to stock and to the journal.') : null)
                ->visible(fn (StockDocument $record) => ($record->type === 'count' ? $record->status === 'review' : $record->status === 'draft') && auth()->user()->can(Perm::INVENTORY_POST))
                ->action(fn (StockDocument $record, $livewire) => static::attempt(fn () => $svc()->postDocument($record, auth()->user()), __('Posted')) && $livewire->refreshRecord()),
            Action::make('cancel')->label(__('Cancel'))->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn (StockDocument $record) => $record->status === 'posted' && auth()->user()->can(Perm::INVENTORY_POST))
                ->form([Forms\Components\TextInput::make('reason')->label(__('Reason'))->required()])
                ->action(fn (StockDocument $record, array $data, $livewire) => static::attempt(fn () => $svc()->cancelDocument($record, auth()->user(), $data['reason']), __('Cancelled')) && $livewire->refreshRecord()),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStockDocuments::route('/'),
            'create' => Pages\CreateStockDocument::route('/create'),
            'view' => Pages\ViewStockDocument::route('/{record}'),
            'edit' => Pages\EditStockDocument::route('/{record}/edit'),
        ];
    }
}
