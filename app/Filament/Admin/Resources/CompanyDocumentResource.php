<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Concerns\ChecksPermissions;
use App\Filament\Admin\Resources\CompanyDocumentResource\Pages;
use App\Filament\Admin\Support\DocumentFields;
use App\Filament\Admin\Support\Options;
use App\Models\CompanyDocument;
use App\Support\Perm;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Company documents and contracts: start and end dates, a reminder before the end, and a private copy. */
class CompanyDocumentResource extends Resource
{
    use ChecksPermissions;

    protected static ?string $model = CompanyDocument::class;
    protected static ?string $navigationIcon = 'heroicon-o-document-duplicate';
    protected static ?int $navigationSort = 0;
    protected static ?string $slug = 'company-documents';
    protected static ?string $recordTitleAttribute = 'title';
    protected static ?string $viewPermission = Perm::PRO_VIEW;
    protected static ?string $createPermission = Perm::PRO_MANAGE;

    public static function getNavigationGroup(): ?string { return __('Government relations and vehicles'); }
    public static function getNavigationLabel(): string { return __('Company documents and contracts'); }
    public static function getModelLabel(): string { return __('Document'); }
    public static function getPluralModelLabel(): string { return __('Company documents and contracts'); }
    public static function getGloballySearchableAttributes(): array { return ['title', 'number', 'issuer']; }

    public static function getNavigationBadge(): ?string
    {
        $n = CompanyDocument::where('company_id', Filament::getTenant()?->id)->needingRenewal()->count();

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string { return 'warning'; }

    public static function getNavigationBadgeTooltip(): ?string { return __('Documents to renew'); }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->columns(3)->schema([
                Forms\Components\Select::make('kind')->label(__('Type'))->required()->default('contract')
                    ->options(fn () => collect(CompanyDocument::KINDS)->map(fn ($l) => __($l))->all()),
                Forms\Components\TextInput::make('title')->label(__('Title'))->required()->maxLength(255)->columnSpan(2)
                    ->placeholder(__('e.g. Warehouse lease, Abu Dhabi trade license')),
                Forms\Components\TextInput::make('number')->label(__('Number'))->maxLength(60),
                Forms\Components\TextInput::make('issuer')->label(__('Issuer or other party'))->maxLength(120),
                Forms\Components\Select::make('branch_id')->label(__('Branch'))->options(fn () => Options::branches())->placeholder(__('The whole company')),
                Forms\Components\DatePicker::make('start_date')->label(__('Start date')),
                Forms\Components\DatePicker::make('end_date')->label(__('End date'))->afterOrEqual('start_date'),
                Forms\Components\TextInput::make('remind_days')->label(__('Remind me (days before)'))->required()->numeric()->integer()->minValue(0)->maxValue(365)->default(30),
                Forms\Components\TextInput::make('value')->label(__('Value'))->numeric()->minValue(0)->suffix('AED')->helperText(__('Optional: contract value, rent or fee.')),
                Forms\Components\Select::make('status')->label(__('Status'))->required()->default('active')
                    ->options(fn () => collect(CompanyDocument::STATUSES)->map(fn ($l) => __($l))->all())
                    ->helperText(__('Archive a document replaced by its renewal.')),
                DocumentFields::file('copy', __('Copy (PDF or image)')),
                Forms\Components\Textarea::make('notes')->label(__('Notes'))->rows(2)->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort(fn (Builder $query) => $query->orderByRaw('end_date is null')->orderBy('end_date'))
            ->columns([
                Tables\Columns\TextColumn::make('title')->label(__('Title'))->weight('bold')->searchable(['title', 'number', 'issuer'])->wrap()
                    ->description(fn (CompanyDocument $record) => trim($record->kindLabel().($record->number ? ' · '.$record->number : ''))),
                Tables\Columns\TextColumn::make('issuer')->label(__('Issuer or other party'))->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('branch.name_ar')->label(__('Branch'))->formatStateUsing(fn (CompanyDocument $record) => $record->branch?->name)->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('start_date')->label(__('Start date'))->date('Y-m-d')->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('end_date')->label(__('End date'))->date('Y-m-d')->sortable()->badge()->placeholder('—')
                    ->color(fn (CompanyDocument $record) => $record->color())->tooltip(fn (CompanyDocument $record) => $record->describe()),
                Tables\Columns\TextColumn::make('remaining')->label(__('Status'))->state(fn (CompanyDocument $record) => $record->status === 'archived' ? __('Archived') : $record->describe())
                    ->color(fn (CompanyDocument $record) => $record->status === 'archived' ? 'gray' : $record->color())->placeholder('—'),
                Tables\Columns\IconColumn::make('has_copy')->label(__('File copy'))->state(fn (CompanyDocument $record) => filled($record->files['copy'] ?? null))->boolean()
                    ->url(fn (CompanyDocument $record) => filled($record->files['copy'] ?? null) ? route('pro.file', ['type' => 'document', 'id' => $record->id, 'key' => 'copy']) : null, true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label(__('Status'))->default('active')
                    ->options(fn () => collect(CompanyDocument::STATUSES)->map(fn ($l) => __($l))->all()),
                Tables\Filters\SelectFilter::make('kind')->label(__('Type'))->options(fn () => collect(CompanyDocument::KINDS)->map(fn ($l) => __($l))->all()),
                Tables\Filters\Filter::make('renew')->label(__('Documents to renew'))->toggle()->query(fn (Builder $query) => $query->needingRenewal()),
            ])
            ->actions([Tables\Actions\EditAction::make()->iconButton(), Tables\Actions\DeleteAction::make()->iconButton()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCompanyDocuments::route('/'),
            'create' => Pages\CreateCompanyDocument::route('/create'),
            'edit' => Pages\EditCompanyDocument::route('/{record}/edit'),
        ];
    }
}
