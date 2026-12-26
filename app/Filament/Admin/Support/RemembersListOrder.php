<?php

namespace App\Filament\Admin\Support;

use Filament\Facades\Filament;

/**
 * List pages remember the records they show, in the order shown (tab, filters, search and sort),
 * so a record's page can step to the previous / next one of that list (HasRecordPager).
 */
trait RemembersListOrder
{
    public function renderingRemembersListOrder(): void
    {
        try {
            $query = $this->getFilteredSortedTableQuery();
            $key = $query->getModel()->getQualifiedKeyName();
            session([RecordPager::key(static::getResource(), Filament::getTenant()?->getKey()) => $query->limit(RecordPager::MAX)->pluck($key)->map(fn ($id) => (int) $id)->all()]);
        } catch (\Throwable) {
            // the pager falls back to the record order
        }
    }
}
