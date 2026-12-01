<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Concerns\NotifiesAccountingErrors;
use App\Filament\Admin\Resources\FiscalYearResource\Pages;
use App\Filament\Admin\Resources\FiscalYearResource\RelationManagers\PeriodsRelationManager;
use App\Models\FiscalYear;
use App\Services\Accounting\PeriodService;
use App\Support\Perm;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class FiscalYearResource extends Resource
{
    use NotifiesAccountingErrors;

    protected static ?string $model = FiscalYear::class;
    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';
    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string { return __('Configuration'); }
    public static function getModelLabel(): string { return __('Fiscal year'); }
    public static function getPluralModelLabel(): string { return __('Fiscal years & periods'); }

    public static function canViewAny(): bool { return auth()->user()->canAny([Perm::PERIODS_CLOSE, Perm::SETTINGS_MANAGE, Perm::REPORTS_VIEW]); }
    public static function canCreate(): bool { return auth()->user()->canAny([Perm::SETTINGS_MANAGE, Perm::YEAR_CLOSE]); }
    public static function canEdit(Model $record): bool { return true; }
    public static function canDelete(Model $record): bool { return false; }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\DatePicker::make('start_date')->label(__('Start date'))->required()->disabled(fn (?FiscalYear $record) => $record?->isClosed())->live()->native(false)->displayFormat('Y-m-d')
                ->helperText(__('Any day, not only 1 January.'))
                ->afterStateUpdated(fn ($state, \Filament\Forms\Set $set) => $set('end_date', $state ? \Carbon\CarbonImmutable::parse($state)->addMonthsNoOverflow(12)->subDay()->toDateString() : null)),
            Forms\Components\DatePicker::make('end_date')->label(__('End date'))->required()->disabled(fn (?FiscalYear $record) => $record?->isClosed())->native(false)->displayFormat('Y-m-d')
                ->afterOrEqual('start_date')->helperText(__('Filled in as 12 months after the start. You can change it.')),
            Forms\Components\TextInput::make('name')->label(__('Name')),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('start_date', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('name')->label(__('Name'))->weight('bold'),
                Tables\Columns\TextColumn::make('start_date')->label(__('Start date'))->date('Y-m-d'),
                Tables\Columns\TextColumn::make('end_date')->label(__('End date'))->date('Y-m-d'),
                Tables\Columns\TextColumn::make('open_periods')->label(__('Open periods'))->state(fn (FiscalYear $r) => $r->periods()->where('status', 'open')->count().' / '.$r->periods()->count()),
                Tables\Columns\TextColumn::make('status')->label(__('Status'))->badge()->formatStateUsing(fn ($state) => $state === 'open' ? __('Open') : __('Closed'))->color(fn ($state) => $state === 'open' ? 'success' : 'gray'),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->label(__('Periods')),
                Tables\Actions\Action::make('closeYear')->icon('heroicon-o-lock-closed')->color('danger')
                    ->label(fn (FiscalYear $r) => $r->closing_entry_id ? __('Review closing entry') : __('Close year'))
                    ->visible(fn (FiscalYear $r) => ! $r->isClosed() && auth()->user()->can(Perm::YEAR_CLOSE))
                    ->requiresConfirmation(fn (FiscalYear $r) => ! $r->closing_entry_id)
                    ->modalDescription(__('The closing entry is prepared as a draft for you to review. Nothing is posted until you post it.'))
                    ->action(function (FiscalYear $r, $livewire) {
                        $entry = null;
                        if (static::attempt(function () use ($r, &$entry) { $entry = app(PeriodService::class)->prepareClosing($r, auth()->user()); }, __('Closing entry prepared. Review it, then post it.'))) {
                            $livewire->redirect(JournalEntryResource::getUrl('view', ['record' => $entry]), navigate: true);
                        }
                    }),
                Tables\Actions\Action::make('opening')->label(__('Review opening entry'))->icon('heroicon-o-document-check')->color('primary')
                    ->visible(fn (FiscalYear $r) => $r->isClosed() && static::openingDraft($r) && auth()->user()->can(Perm::YEAR_CLOSE))
                    ->url(fn (FiscalYear $r) => JournalEntryResource::getUrl('view', ['record' => static::openingDraft($r)])),
            ]);
    }

    public static function openingDraft(FiscalYear $year): ?\App\Models\JournalEntry
    {
        return \App\Models\JournalEntry::where('company_id', $year->company_id)->where('type', 'opening')->where('status', 'draft')
            ->where('source_type', $year->getMorphClass())->where('source_id', $year->id)->first();
    }

    public static function getRelations(): array
    {
        return [PeriodsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFiscalYears::route('/'),
            'create' => Pages\CreateFiscalYear::route('/create'),
            'edit' => Pages\EditFiscalYear::route('/{record}/edit'),
        ];
    }
}
