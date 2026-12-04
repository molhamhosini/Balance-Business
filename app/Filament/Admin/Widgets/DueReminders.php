<?php

namespace App\Filament\Admin\Widgets;

use App\Filament\Admin\Resources\UserNoteResource;
use App\Models\UserNote;
use Filament\Facades\Filament;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Dashboard (first): the user's notes whose reminder date has arrived. Hidden when there are none. */
class DueReminders extends TableWidget
{
    protected static ?int $sort = 0;
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return UserNote::dueCount(auth()->user(), Filament::getTenant()?->id) > 0;
    }

    public function table(Table $table): Table
    {
        return $table->heading(__('My reminders'))
            ->query(fn () => UserNote::query()->visibleTo(auth()->user(), Filament::getTenant()->id)->due()->orderBy('due_date')->orderBy('id'))
            ->paginated([5, 10, 25])->defaultPaginationPageOption(5)
            ->columns([
                Tables\Columns\TextColumn::make('title')->label(__('Title'))->weight('bold')->wrap()
                    ->description(fn (UserNote $record) => \Illuminate\Support\Str::limit((string) $record->body, 100)),
                Tables\Columns\TextColumn::make('category')->label(__('Category'))->badge()->color('gray')
                    ->formatStateUsing(fn ($state) => __(UserNote::CATEGORIES[$state] ?? $state)),
                Tables\Columns\TextColumn::make('due_date')->label(__('Due date'))->date('Y-m-d'),
                Tables\Columns\TextColumn::make('due_state')->label(__('Status'))->badge()
                    ->state(fn (UserNote $record) => $record->dueLabel())
                    ->color(fn (UserNote $record) => $record->isOverdue() ? 'danger' : 'warning'),
            ])
            ->actions(array_slice(UserNoteResource::rowActions(), 0, 2))
            ->headerActions([
                Tables\Actions\Action::make('all')->label(__('All notes'))->link()
                    ->url(UserNoteResource::getUrl('index')),
            ]);
    }
}
