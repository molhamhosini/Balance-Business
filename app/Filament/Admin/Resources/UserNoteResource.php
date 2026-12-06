<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\UserNoteResource\Pages;
use App\Models\UserNote;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** User notes and reminders: private to their writer unless shared; due ones show on the bell and the dashboard. */
class UserNoteResource extends Resource
{
    protected static ?string $model = UserNote::class;
    protected static ?string $navigationIcon = 'heroicon-o-bell-alert';
    protected static ?int $navigationSort = 0;
    protected static ?string $slug = 'notes';

    public static function getNavigationGroup(): ?string { return null; } // top level, under Chat
    public static function getNavigationLabel(): string { return __('Notes and reminders'); }
    public static function getModelLabel(): string { return __('Note'); }
    public static function getPluralModelLabel(): string { return __('Notes and reminders'); }

    public static function getNavigationBadge(): ?string
    {
        $n = UserNote::dueCount(auth()->user(), Filament::getTenant()?->id);

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string { return 'danger'; }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where(fn ($w) => $w->where('user_id', auth()->id())->orWhere('is_shared', true));
    }

    public static function canViewAny(): bool { return (bool) auth()->user(); }
    public static function canCreate(): bool { return (bool) auth()->user(); }
    public static function canEdit(Model $record): bool { return $record->isOwnedBy(auth()->user()); }
    public static function canDelete(Model $record): bool { return $record->isOwnedBy(auth()->user()); }
    public static function canDeleteAny(): bool { return false; }

    public static function form(Form $form): Form
    {
        return $form->columns(2)->schema([
            Forms\Components\TextInput::make('title')->label(__('Title'))->required()->maxLength(255)->columnSpanFull()
                ->placeholder(__('e.g. Review the accrual entry, file the VAT return')),
            Forms\Components\Textarea::make('body')->label(__('Details'))->rows(4)->columnSpanFull(),
            Forms\Components\Select::make('category')->label(__('Category'))->required()->default('general')
                ->options(fn () => collect(UserNote::CATEGORIES)->map(fn ($l) => __($l))->all()),
            Forms\Components\DatePicker::make('due_date')->label(__('Due date'))->live()
                ->helperText(__('Leave empty for a plain note without a reminder.')),
            Forms\Components\TextInput::make('remind_days_before')->label(__('Remind me (days before)'))
                ->numeric()->integer()->minValue(0)->maxValue(365)->default(0)->required()
                ->visible(fn (Forms\Get $get) => filled($get('due_date'))),
            Forms\Components\Select::make('repeat')->label(__('Repeat'))->required()->default('none')
                ->options(fn () => collect(UserNote::REPEATS)->map(fn ($l) => __($l))->all())
                ->helperText(__('A repeating reminder moves to its next date when you mark it done.'))
                ->visible(fn (Forms\Get $get) => filled($get('due_date'))),
            Forms\Components\Toggle::make('is_shared')->label(__('Share with all users of the company'))
                ->helperText(__('Off: only you see this note.'))->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort(fn (Builder $query) => $query->orderByRaw('remind_on is null')->orderBy('remind_on')->orderByDesc('id'))
            ->columns([
                Tables\Columns\TextColumn::make('title')->label(__('Title'))->weight('bold')->searchable(['title', 'body'])->wrap()
                    ->description(fn (UserNote $record) => \Illuminate\Support\Str::limit((string) $record->body, 120)),
                Tables\Columns\TextColumn::make('category')->label(__('Category'))->badge()->color('gray')
                    ->formatStateUsing(fn ($state) => __(UserNote::CATEGORIES[$state] ?? $state)),
                Tables\Columns\TextColumn::make('due_date')->label(__('Due date'))->date('Y-m-d')->sortable()
                    ->description(fn (UserNote $record) => $record->dueLabel()),
                Tables\Columns\TextColumn::make('remind_on')->label(__('Reminder'))->date('Y-m-d')->sortable()->toggleable(),
                Tables\Columns\TextColumn::make('repeat')->label(__('Repeat'))->toggleable()
                    ->formatStateUsing(fn ($state) => __(UserNote::REPEATS[$state] ?? $state)),
                Tables\Columns\TextColumn::make('status')->label(__('Status'))->badge()
                    ->state(fn (UserNote $record) => match (true) {
                        $record->status === 'done' => __('Done'),
                        $record->isOverdue() => __('Late'),
                        $record->remind_on && $record->remind_on->lte(now()->startOfDay()) => __('Due'),
                        default => __('Open'),
                    })
                    ->color(fn (UserNote $record) => match (true) {
                        $record->status === 'done' => 'success',
                        $record->isOverdue() => 'danger',
                        $record->remind_on && $record->remind_on->lte(now()->startOfDay()) => 'warning',
                        default => 'gray',
                    }),
                Tables\Columns\IconColumn::make('is_shared')->label(__('Shared'))->boolean()->toggleable(),
                Tables\Columns\TextColumn::make('user.name')->label(__('Written by'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('category')->label(__('Category'))
                    ->options(fn () => collect(UserNote::CATEGORIES)->map(fn ($l) => __($l))->all()),
                Tables\Filters\TernaryFilter::make('is_shared')->label(__('Shared')),
            ])
            ->actions(static::rowActions())
            ->emptyStateHeading(__('No notes yet'))
            ->emptyStateDescription(__('Write a note and give it a date, and the program will remind you on that date.'));
    }

    /** Row actions shared with the dashboard widget. */
    public static function rowActions(): array
    {
        return [
            Tables\Actions\Action::make('done')->label(__('Done'))->icon('heroicon-o-check-circle')->color('success')
                ->visible(fn (UserNote $record) => $record->status === 'open' && $record->isOwnedBy(auth()->user()))
                ->action(function (UserNote $record) {
                    $record->complete();
                    Notification::make()->success()->title($record->status === 'open'
                        ? __('Next reminder: :date', ['date' => $record->due_date->format('Y-m-d')])
                        : __('Marked as done'))->send();
                }),
            Tables\Actions\Action::make('snooze')->label(__('Remind me later'))->icon('heroicon-o-clock')->color('gray')
                ->visible(fn (UserNote $record) => $record->status === 'open' && $record->remind_on && $record->isOwnedBy(auth()->user()))
                ->form([
                    Forms\Components\DatePicker::make('date')->label(__('Remind me on'))->required()
                        ->default(now()->addDay()->toDateString())->minDate(now()->addDay()->toDateString()),
                ])
                ->modalWidth('sm')
                ->action(fn (UserNote $record, array $data) => $record->snooze($data['date'])),
            Tables\Actions\Action::make('reopen')->label(__('Reopen'))->icon('heroicon-o-arrow-uturn-left')->color('gray')
                ->visible(fn (UserNote $record) => $record->status === 'done' && $record->isOwnedBy(auth()->user()))
                ->action(fn (UserNote $record) => $record->reopen()),
            Tables\Actions\EditAction::make()->iconButton(),
            Tables\Actions\DeleteAction::make()->iconButton(),
        ];
    }

    public static function getPages(): array { return ['index' => Pages\ManageUserNotes::route('/')]; }
}
