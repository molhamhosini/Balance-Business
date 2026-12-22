<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Concerns\ChecksPermissions;
use App\Filament\Admin\Concerns\NotifiesAccountingErrors;
use App\Filament\Admin\Resources\VoucherResource\Pages;
use App\Filament\Admin\Support\Options;
use App\Models\AuditLog;
use App\Models\TaxCode;
use App\Models\Voucher;
use App\Services\Accounting\InvoiceService;
use App\Services\Accounting\VoucherService;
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
use Illuminate\Database\Eloquent\Model;

class VoucherResource extends Resource
{
    use ChecksPermissions, NotifiesAccountingErrors;

    protected static ?string $model = Voucher::class;
    protected static ?string $navigationIcon = 'heroicon-o-banknotes';
    protected static ?int $navigationSort = 2;
    protected static ?string $recordTitleAttribute = 'display_number';
    protected static ?string $viewPermission = Perm::VOUCHERS_VIEW;
    protected static ?string $createPermission = Perm::VOUCHERS_DRAFT;

    public static function getNavigationGroup(): ?string { return __('Cash & banks'); }
    public static function getModelLabel(): string { return __('Voucher'); }
    public static function getPluralModelLabel(): string { return __('Receipts & payments'); }

    public static function isEditable(Model $record): bool { return $record->status === 'draft'; }

    public static function getEloquentQuery(): Builder
    {
        $q = parent::getEloquentQuery();
        $allowed = auth()->user()->allowedBranchIds(Options::companyId());

        return $allowed ? $q->whereIn('branch_id', $allowed) : $q;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->columns(3)->schema([
                Forms\Components\ToggleButtons::make('type')->label(__('Voucher type'))->inline()->required()
                    ->options(fn () => collect(Voucher::TYPES)->map(fn ($l) => __($l))->all())
                    ->colors(['receipt' => 'success', 'payment' => 'danger'])
                    ->icons(['receipt' => 'heroicon-o-arrow-down-tray', 'payment' => 'heroicon-o-arrow-up-tray'])
                    ->default(fn () => request('type', 'receipt'))->live()->hidden(fn ($livewire) => $livewire instanceof \App\Filament\Admin\Resources\ChequeResource\Pages\ListCheques)
                    ->afterStateUpdated(function (Forms\Set $set) {
                        $set('settle_invoice_ids', []);
                        $set('planned_allocations', []);
                    }),
                Forms\Components\Select::make('branch_id')->label(__('Branch'))->options(fn () => Options::branches())->default(fn () => array_key_first(Options::branches()))->required(),
                Forms\Components\DatePicker::make('date')->label(__('Accounting date'))->default(now())->required()->native(false)->displayFormat('Y-m-d'),
                Forms\Components\Select::make('cash_account_id')->label(fn (Get $get) => $get('type') === 'payment' ? __('Paid from (cash / bank)') : __('Received into (cash / bank)'))
                    ->options(fn () => Options::cashAndBank())->searchable()->required(),
                Forms\Components\Select::make('party_id')->label(__('Customer / supplier'))->searchable()->live()
                    ->options(fn () => \App\Models\Party::where('company_id', Options::companyId())->where('is_active', true)->where('has_branches', false)->orderBy('type')->orderBy('code')->get()->mapWithKeys(fn ($p) => [$p->id => __(\App\Models\Party::TYPES[$p->type]).' · '.$p->label])->all())
                    ->afterStateUpdated(function ($state, Forms\Set $set) {
                        $p = $state ? \App\Models\Party::find($state) : null;
                        if ($p) {
                            $set('counter_account_id', $p->account_id);
                            $set('party_name', $p->name);
                        }
                        $set('settle_invoice_ids', []);
                        $set('planned_allocations', []);
                    })
                    ->helperText(__('Optional. Settles invoices of this customer/supplier; the counter account becomes their control account.')),
                Forms\Components\Select::make('counter_account_id')->label(fn (Get $get) => $get('type') === 'payment' ? __('Expense / supplier account') : __('Revenue / customer account'))
                    ->options(fn () => Options::postableAccounts())->searchable()->required()->disabled(fn (Get $get) => filled($get('party_id')))->dehydrated(),
                Forms\Components\TextInput::make('party_name')->label(fn (Get $get) => $get('type') === 'payment' ? __('Paid to') : __('Received from')),
            ]),
            Forms\Components\Section::make(__('Invoices to settle'))->visible(fn (Get $get) => filled($get('party_id')))
                ->description(fn (Get $get) => $get('type') === 'payment' ? __('Choose the supplier bills this payment settles. The amount is filled from your choice.') : __('Choose the customer invoices this receipt settles. The amount is filled from your choice.'))
                ->schema([
                    Forms\Components\Select::make('settle_invoice_ids')->label(__('Search open invoices'))->multiple()->searchable()->live()->dehydrated(false)
                        ->placeholder(__('Type an invoice number'))
                        ->options(fn (Get $get) => static::openInvoiceOptions($get))
                        ->noSearchResultsMessage(__('No open invoices for this party.'))
                        ->afterStateUpdated(fn ($state, Get $get, Forms\Set $set) => static::syncSettlements((array) $state, $get, $set))
                        ->hintAction(Forms\Components\Actions\Action::make('selectAll')->label(__('Select all'))->icon('heroicon-m-check')
                            ->action(function (Get $get, Forms\Set $set) {
                                $ids = array_map('strval', array_keys(static::openInvoiceOptions($get)));
                                $set('settle_invoice_ids', $ids);
                                static::syncSettlements($ids, $get, $set);
                            })),
                    Forms\Components\Repeater::make('planned_allocations')->hiddenLabel()->addable(false)->deletable(false)->reorderable(false)->columns(4)
                        ->visible(fn (Get $get) => filled($get('settle_invoice_ids')))
                        ->schema([
                            Forms\Components\Hidden::make('invoice_id'),
                            Forms\Components\Placeholder::make('inv')->label(__('Invoice'))
                                ->content(fn (Get $get) => ($i = \App\Models\Invoice::find($get('invoice_id'))) ? $i->display_number.' · '.$i->date->format('Y-m-d') : '—'),
                            Forms\Components\Placeholder::make('due')->label(__('Due date'))
                                ->content(fn (Get $get) => \App\Models\Invoice::find($get('invoice_id'))?->due_date?->format('Y-m-d') ?? '—'),
                            Forms\Components\Placeholder::make('open')->label(__('Amount due'))
                                ->content(fn (Get $get) => ($i = \App\Models\Invoice::find($get('invoice_id'))) ? Money::format($i->openCents()) : '—'),
                            Forms\Components\TextInput::make('amount')->label(__('Amount paid'))->numeric()->minValue(0.01)->required()->live(onBlur: true)
                                ->afterStateUpdated(fn (Get $get, Forms\Set $set) => $set('../../amount', Money::fromCents(collect($get('../../planned_allocations') ?? [])->sum(fn ($r) => Money::toCents($r['amount'] ?: 0))))),
                        ]),
                ]),
            Forms\Components\Section::make(__('Amount'))->columns(4)->schema([
                Forms\Components\TextInput::make('amount')->label(__('Amount'))->numeric()->minValue(0.01)->required(),
                Forms\Components\Select::make('payment_method')->label(__('Payment method'))->options(fn () => collect(Voucher::METHODS)->map(fn ($l) => __($l))->all())->default(fn () => array_key_exists((string) request('method'), Voucher::METHODS) ? request('method') : 'cash')->live()->required()->hidden(fn ($livewire) => $livewire instanceof \App\Filament\Admin\Resources\ChequeResource\Pages\ListCheques),
                Forms\Components\TextInput::make('cheque_number')->label(__('Cheque number'))->visible(fn (Get $get) => $get('payment_method') === 'cheque')->required(fn (Get $get) => $get('payment_method') === 'cheque')
                    ->rule(fn (Get $get, ?Voucher $record) => function (string $attribute, $value, \Closure $fail) use ($get, $record) {
                        if ($get('payment_method') === 'cheque' && ($dup = VoucherService::duplicateCheque(Options::companyId(), (string) $get('type'), $value, $record?->id))) {
                            $fail(__('Cheque number :n already exists (:d).', ['n' => trim((string) $value), 'd' => $dup->display_number]));
                        }
                    }),
                Forms\Components\TextInput::make('cheque_bank')->label(__('Drawn on bank'))->visible(fn (Get $get) => $get('payment_method') === 'cheque'),
                Forms\Components\DatePicker::make('cheque_due_date')->label(__('Cheque due date'))->visible(fn (Get $get) => $get('payment_method') === 'cheque'),
                static::chequeImageField()->visible(fn (Get $get) => $get('payment_method') === 'cheque')->columnSpanFull(),
                Forms\Components\Select::make('cost_center_id')->label(__('Cost center'))->options(fn () => Options::costCenters())->searchable(),
                Forms\Components\TextInput::make('description')->label(__('Description'))->columnSpan(3),
                Forms\Components\Toggle::make('post_now')->label(__('Post now'))->inline(false)
                    ->visible(fn ($livewire) => $livewire instanceof \App\Filament\Admin\Resources\ChequeResource\Pages\ListCheques && auth()->user()->can(Perm::VOUCHERS_POST)),
            ]),
        ]);
    }

    /** Open invoices of the chosen party that this voucher type can settle: id => "number · date · due". */
    public static function openInvoiceOptions(Get $get): array
    {
        return app(InvoiceService::class)->openInvoicesFor($get('party_id') ? (int) $get('party_id') : null, (string) $get('type'))
            ->mapWithKeys(fn ($i) => [$i->id => $i->display_number.' · '.$i->date->format('Y-m-d').' · '.__('Amount due').' '.Money::format($i->openCents())])->all();
    }

    /** Rebuild the settlement rows from the chosen invoices (keeping typed amounts) and set the voucher amount to their sum. */
    public static function syncSettlements(array $ids, Get $get, Forms\Set $set): void
    {
        $typed = collect($get('planned_allocations') ?? [])->keyBy(fn ($r) => (string) ($r['invoice_id'] ?? ''));
        $open = app(InvoiceService::class)->openInvoicesFor($get('party_id') ? (int) $get('party_id') : null, (string) $get('type'))->keyBy('id');
        $rows = [];
        foreach ($ids as $id) {
            if ($inv = $open->get((int) $id)) {
                $rows[(string) \Illuminate\Support\Str::uuid()] = ['invoice_id' => $inv->id, 'amount' => $typed->get((string) $inv->id)['amount'] ?? Money::fromCents($inv->openCents())];
            }
        }
        $set('planned_allocations', $rows);
        if ($rows) {
            $set('amount', Money::fromCents(collect($rows)->sum(fn ($r) => Money::toCents($r['amount'] ?: 0))));
        }
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Grid::make(2)->schema([
                Infolists\Components\ViewEntry::make('smart')->hiddenLabel()->view('filament.components.smart-buttons')->state(fn (Voucher $r) => array_values(array_filter([
                    $r->journalEntry ? ['icon' => 'heroicon-o-book-open', 'label' => __('Journal entry'), 'value' => $r->journalEntry->number, 'url' => JournalEntryResource::getUrl('view', ['record' => $r->journalEntry])] : null,
                    $r->journalEntry?->reversedBy ? ['icon' => 'heroicon-o-arrow-uturn-left', 'label' => __('Reversal entry'), 'value' => $r->journalEntry->reversedBy->number, 'url' => JournalEntryResource::getUrl('view', ['record' => $r->journalEntry->reversedBy])] : null,
                    ...$r->allocations()->with('invoice')->get()->map(fn ($a) => ['icon' => 'heroicon-o-document-check', 'label' => __('Settles').' '.Money::format($a->amount), 'value' => $a->invoice->number,
                        'url' => ($a->invoice->isSale() ? SalesInvoiceResource::class : PurchaseInvoiceResource::class)::getUrl('view', ['record' => $a->invoice])])->all(),
                    ...($r->status === 'draft' ? collect($r->planned_allocations ?? [])->map(fn ($p) => ($i = \App\Models\Invoice::find($p['invoice_id'])) ? ['icon' => 'heroicon-o-document-text', 'label' => __('Will settle').' '.Money::format($p['amount']), 'value' => $i->display_number,
                        'url' => ($i->isSale() ? SalesInvoiceResource::class : PurchaseInvoiceResource::class)::getUrl('view', ['record' => $i])] : null)->filter()->values()->all() : []),
                    $r->party_id && $r->status === 'posted' && ($left = app(InvoiceService::class)->unallocatedCents($r)) > 0 ? ['icon' => 'heroicon-o-exclamation-circle', 'label' => __('Unallocated (advance)'), 'value' => Money::format($left), 'url' => '#'] : null,
                    ['icon' => 'heroicon-o-printer', 'label' => __('Print'), 'value' => '', 'url' => route('voucher.print', $r)],
                ]))),
                Infolists\Components\ViewEntry::make('statusbar')->hiddenLabel()->view('filament.components.statusbar')
                    ->state(fn (Voucher $r) => ['current' => $r->status, 'steps' => ['draft' => __('Draft'), 'posted' => __('Posted')] + ($r->status === 'cancelled' ? ['cancelled' => __('Cancelled')] : [])]),
            ]),
            Infolists\Components\Section::make(fn (Voucher $r) => __(Voucher::TYPES[$r->type]).' '.$r->display_number)->columns(4)->schema([
                Infolists\Components\TextEntry::make('date')->label(__('Accounting date'))->date('Y-m-d'),
                Infolists\Components\TextEntry::make('branch.name')->label(__('Branch')),
                Infolists\Components\TextEntry::make('party_name')->label(__('Party'))->placeholder('—'),
                Infolists\Components\TextEntry::make('payment_method')->label(__('Payment method'))->formatStateUsing(fn ($state) => __(Voucher::METHODS[$state] ?? $state)),
                Infolists\Components\TextEntry::make('cashAccount.label')->label(__('Cash / bank')),
                Infolists\Components\TextEntry::make('counterAccount.label')->label(__('Counter account'))->columnSpan(2),
                Infolists\Components\TextEntry::make('taxCode.code')->label(__('Tax code'))->visible(fn (Voucher $r) => (bool) $r->tax_code_id),
                Infolists\Components\TextEntry::make('tax_amount')->label(__('VAT'))->numeric(2, locale: 'en')->visible(fn (Voucher $r) => Money::toCents($r->tax_amount) !== 0),
                Infolists\Components\TextEntry::make('total')->label(__('Total'))->numeric(2, locale: 'en')->weight('bold')->size('lg'),
                Infolists\Components\TextEntry::make('cheque_number')->label(__('Cheque number'))->visible(fn (Voucher $r) => $r->payment_method === 'cheque')
                    ->suffix(fn (Voucher $r) => $r->cheque_status ? ' · '.__(Voucher::CHEQUE_STATUSES[$r->cheque_status]).($r->cheque_due_date ? ' · '.$r->cheque_due_date->format('Y-m-d') : '') : ''),
                Infolists\Components\TextEntry::make('cheque_image_path')->label(__('Cheque image'))->visible(fn (Voucher $r) => filled($r->cheque_image_path))
                    ->formatStateUsing(fn () => __('Open'))->url(fn (Voucher $r) => route('cheque.image', $r), true)->color('primary')->icon('heroicon-o-photo'),
                Infolists\Components\TextEntry::make('costCenter.label')->label(__('Cost center'))->placeholder('—'),
                Infolists\Components\TextEntry::make('description')->label(__('Description'))->placeholder('—'),
                Infolists\Components\TextEntry::make('creator.name')->label(__('Entered by')),
                Infolists\Components\TextEntry::make('poster.name')->label(__('Posted by'))->placeholder('—'),
            ]),
            Infolists\Components\Section::make(__('Attached payment receipt'))->icon('heroicon-o-paper-clip')->collapsible()
                ->visible(fn (Voucher $r) => $r->attachedReceipt() !== null)->schema([
                    Infolists\Components\ViewEntry::make('receipt')->hiddenLabel()->view('filament.components.voucher-receipt')
                        ->state(fn (Voucher $r) => [
                            'url' => route('voucher.receipt', $r),
                            'image' => in_array(strtolower(pathinfo((string) $r->attachedReceipt(), PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true),
                            'source' => $r->proCharge() ? trim($r->proCharge()->kindLabel().' '.($r->proCharge()->authority ? '('.$r->proCharge()->authority.')' : '')) : null,
                            'source_url' => auth()->user()->can(\App\Support\Perm::PRO_VIEW) && $r->proCharge() ? \App\Filament\Admin\Resources\ProChargeResource::getUrl('view', ['record' => $r->proCharge()]) : null,
                        ]),
                ]),
            Infolists\Components\Section::make(__('Journal items'))->visible(fn (Voucher $r) => $r->journalEntry !== null)->schema([
                Infolists\Components\ViewEntry::make('lines_table')->hiddenLabel()->view('filament.components.entry-lines')->state(fn (Voucher $r) => $r->journalEntry?->lines()->with(['account', 'taxCode'])->get()),
            ]),
            Infolists\Components\Section::make(__('Activity'))->collapsible()->schema([
                Infolists\Components\ViewEntry::make('chatter')->hiddenLabel()->view('filament.components.chatter')
                    ->state(fn (Voucher $r) => AuditLog::with('user')->where('auditable_type', $r->getMorphClass())->where('auditable_id', $r->id)->latest('id')->get()),
            ]),
        ]);
    }

    /** Optional photo or scan of the cheque (drag and drop or pick a file); kept private, opened only by signed-in users. */
    public static function chequeImageField(): Forms\Components\FileUpload
    {
        return Forms\Components\FileUpload::make('cheque_image_path')->label(__('Cheque image (optional)'))
            ->disk('local')->directory(fn () => 'cheques/'.Options::companyId())->visibility('private')
            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'application/pdf'])->maxSize(10240)
            ->openable()->downloadable()->imagePreviewHeight('140')
            ->helperText(__('Drag the photo or scan of the cheque here, or click to choose it (JPG, PNG or PDF).'));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('date', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('display_number')->label(__('Number'))->searchable(['number'])->weight('bold'),
                Tables\Columns\TextColumn::make('type')->label(__('Type'))->badge()->formatStateUsing(fn ($state) => __(Voucher::TYPES[$state]))
                    ->color(fn ($state) => $state === 'receipt' ? 'success' : 'danger'),
                Tables\Columns\TextColumn::make('date')->label(__('Date'))->date('Y-m-d')->sortable(),
                Tables\Columns\TextColumn::make('party_name')->label(__('Party'))->searchable(),
                Tables\Columns\TextColumn::make('counterAccount.name_ar')->formatStateUsing(\App\Support\Localized::name('counterAccount'))->label(__('Account'))->toggleable(),
                Tables\Columns\TextColumn::make('cashAccount.name_ar')->formatStateUsing(\App\Support\Localized::name('cashAccount'))->label(__('Cash / bank'))->toggleable(),
                Tables\Columns\TextColumn::make('total')->label(__('Total'))->numeric(2, locale: 'en')->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('status')->label(__('Status'))->badge()->formatStateUsing(fn ($state) => __(Voucher::STATUSES[$state]))
                    ->color(fn ($state) => match ($state) { 'posted' => 'success', 'cancelled' => 'danger', default => 'gray' }),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('type')->label(__('Type'))->options(fn () => collect(Voucher::TYPES)->map(fn ($l) => __($l))->all()),
                Tables\Filters\SelectFilter::make('status')->label(__('Status'))->options(fn () => collect(Voucher::STATUSES)->map(fn ($l) => __($l))->all()),
                Tables\Filters\SelectFilter::make('branch_id')->label(__('Branch'))->options(fn () => Options::branches()),
                Tables\Filters\SelectFilter::make('payment_method')->label(__('Payment method'))->options(fn () => collect(Voucher::METHODS)->map(fn ($l) => __($l))->all()),
            ])
            ->groups([
                Tables\Grouping\Group::make('type')->label(__('Type'))->getTitleFromRecordUsing(fn ($record) => __(Voucher::TYPES[$record->type])),
                Tables\Grouping\Group::make('status')->label(__('Status'))->getTitleFromRecordUsing(fn ($record) => __(Voucher::STATUSES[$record->status])),
                Tables\Grouping\Group::make('date')->label(__('Month'))->date()->getTitleFromRecordUsing(fn ($record) => $record->date->format('Y-m')),
                Tables\Grouping\Group::make('cashAccount.name_ar')->label(__('Cash / bank')),
            ])
            ->actions([Tables\Actions\ViewAction::make()->iconButton(), Tables\Actions\EditAction::make()->iconButton()])
            ->recordUrl(fn (Voucher $r) => static::getUrl('view', ['record' => $r]));
    }

    public static function postAction(): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make('post')->label(__('Post'))->icon('heroicon-o-check-circle')->color('primary')
            ->visible(fn (Voucher $record) => $record->status === 'draft' && auth()->user()->can(Perm::VOUCHERS_POST))
            ->requiresConfirmation()->modalDescription(__('Posting creates the journal entry automatically. A posted voucher can only be cancelled.'))
            ->action(fn (Voucher $record, $livewire) => static::attempt(fn () => app(VoucherService::class)->post($record, auth()->user()), __('Voucher posted')) && $livewire->refreshRecord());
    }

    /** Match a posted customer/supplier voucher to that party's open invoices. */
    public static function allocateAction(): \Filament\Actions\Action
    {
        $open = fn (Voucher $v) => \App\Models\Invoice::where('party_id', $v->party_id)->where('status', 'posted')->where('payment', 'credit')
            ->whereIn('kind', $v->type === 'receipt' ? ['sale', 'purchase_return'] : ['purchase', 'sale_return'])->orderBy('due_date')->get()->filter(fn ($i) => $i->openCents() > 0);

        return \Filament\Actions\Action::make('allocate')->label(__('Allocate to invoices'))->icon('heroicon-o-link')->color('gray')
            ->visible(fn (Voucher $record) => $record->status === 'posted' && $record->party_id && auth()->user()->can(Perm::VOUCHERS_POST) && app(InvoiceService::class)->unallocatedCents($record) > 0)
            ->modalDescription(fn (Voucher $record) => __('Unallocated').': '.Money::format(app(InvoiceService::class)->unallocatedCents($record)))
            ->form(fn (Voucher $record) => $open($record)->map(fn ($i) => Forms\Components\TextInput::make('inv_'.$i->id)->numeric()->minValue(0)
                ->label($i->number.' · '.$i->date->format('Y-m-d').' · '.__('Amount due').' '.Money::format($i->openCents())))->values()->all() ?: [Forms\Components\Placeholder::make('none')->hiddenLabel()->content(__('No open invoices for this party.'))])
            ->action(function (Voucher $record, array $data, $livewire) {
                $amounts = collect($data)->filter(fn ($v, $k) => str_starts_with($k, 'inv_') && (float) $v > 0)->mapWithKeys(fn ($v, $k) => [(int) substr($k, 4) => (string) $v])->all();
                static::attempt(fn () => app(InvoiceService::class)->allocate($record, $amounts, auth()->user()), __('Saved')) && $livewire->refreshRecord();
            });
    }

    public static function cancelAction(): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make('cancel')->label(__('Cancel voucher'))->icon('heroicon-o-x-circle')->color('danger')
            ->visible(fn (Voucher $record) => $record->status === 'posted' && auth()->user()->can(Perm::VOUCHERS_CANCEL))
            ->form([
                Forms\Components\DatePicker::make('date')->label(__('Reversal date'))->default(fn (Voucher $record) => $record->date)->required(),
                Forms\Components\TextInput::make('reason')->label(__('Reason'))->required(),
            ])
            ->action(fn (Voucher $record, array $data, $livewire) => static::attempt(fn () => app(VoucherService::class)->cancel($record, auth()->user(), $data['reason'], $data['date']), __('Voucher cancelled')) && $livewire->refreshRecord());
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVouchers::route('/'),
            'create' => Pages\CreateVoucher::route('/create'),
            'view' => Pages\ViewVoucher::route('/{record}'),
            'edit' => Pages\EditVoucher::route('/{record}/edit'),
        ];
    }
}
