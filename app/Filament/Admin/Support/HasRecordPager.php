<?php

namespace App\Filament\Admin\Support;

use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;

/** «Previous / Next» buttons on a record's page, stepping through the list it was opened from (as in Odoo). */
trait HasRecordPager
{
    public function getCachedHeaderActions(): array
    {
        return [...$this->recordPagerActions(), ...parent::getCachedHeaderActions()];
    }

    /** @return array<Action> */
    protected function recordPagerActions(): array
    {
        $resource = static::getResource();
        $record = $this->getRecord();
        if (! $record?->exists) {
            return [];
        }
        $n = once(fn () => RecordPager::neighbours($resource, $record, Filament::getTenant()?->getKey()));
        if (! $n['prev'] && ! $n['next']) {
            return [];
        }
        // stay on the same kind of page (edit / view); a neighbour that cannot be edited opens on its view page
        $editing = $this instanceof EditRecord || ! $resource::hasPage('view');
        $url = function (?int $id) use ($resource, $editing): ?string {
            if (! $id) {
                return null;
            }
            $page = 'view';
            if ($editing) {
                $other = $resource::getEloquentQuery()->find($id);
                $page = ! $resource::hasPage('view') || ($other && $resource::canEdit($other)) ? 'edit' : 'view';
            }

            return $resource::getUrl($page, ['record' => $id]);
        };

        return array_values(array_filter([
            Action::make('pagerPrevious')->hiddenLabel()->tooltip(__('Previous'))->icon('heroicon-m-chevron-left')
                ->color('gray')->outlined()->url($url($n['prev']))->disabled(! $n['prev'])->livewire($this),
            $n['index'] ? Action::make('pagerPosition')->label(__(':index of :total', ['index' => $n['index'], 'total' => $n['total']]))->color('gray')->link()->disabled()->livewire($this) : null,
            Action::make('pagerNext')->hiddenLabel()->tooltip(__('Next'))->icon('heroicon-m-chevron-right')
                ->color('gray')->outlined()->url($url($n['next']))->disabled(! $n['next'])->livewire($this),
        ]));
    }
}
