<?php

namespace App\Filament\Admin\Resources\UserNoteResource\Pages;

use App\Filament\Admin\Resources\UserNoteResource;
use Filament\Actions;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Database\Eloquent\Builder;

class ManageUserNotes extends ManageRecords
{
    protected static string $resource = UserNoteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label(__('New note'))
                ->mutateFormDataUsing(fn (array $data) => $data + ['user_id' => auth()->id()]),
        ];
    }

    public function getTabs(): array
    {
        $count = fn (\Closure $scope) => $scope(UserNoteResource::getEloquentQuery())->count() ?: null;
        $due = fn (Builder $query) => $query->due();
        $upcoming = fn (Builder $query) => $query->upcoming();
        $notes = fn (Builder $query) => $query->where('status', 'open')->whereNull('due_date');

        return [
            'due' => Tab::make(__('Due now'))->modifyQueryUsing($due)->badge(fn () => $count($due))->badgeColor('danger'),
            'upcoming' => Tab::make(__('Upcoming'))->modifyQueryUsing($upcoming),
            'notes' => Tab::make(__('Notes without date'))->modifyQueryUsing($notes),
            'done' => Tab::make(__('Done'))->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'done')),
            'all' => Tab::make(__('All')),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return UserNoteResource::getEloquentQuery()->due()->exists() ? 'due' : 'all';
    }
}
