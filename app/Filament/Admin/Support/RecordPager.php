<?php

namespace App\Filament\Admin\Support;

use Illuminate\Database\Eloquent\Model;

/** Previous / next record for a record page: the order of the list it was opened from, else the record order. */
class RecordPager
{
    public const MAX = 5000;

    public static function key(string $resource, mixed $tenant): string
    {
        return 'pager.'.md5($resource.'|'.$tenant);
    }

    /** @return array{prev: ?int, next: ?int, index: ?int, total: ?int} */
    public static function neighbours(string $resource, Model $record, mixed $tenant): array
    {
        $id = (int) $record->getKey();
        $ids = session(self::key($resource, $tenant), []);
        $at = is_array($ids) ? array_search($id, $ids, true) : false;
        if ($at !== false) {
            return ['prev' => $ids[$at - 1] ?? null, 'next' => $ids[$at + 1] ?? null, 'index' => $at + 1, 'total' => count($ids)];
        }
        $q = fn () => $resource::getEloquentQuery();
        $keyName = $record->getQualifiedKeyName();

        return [
            'prev' => $q()->where($keyName, '<', $id)->orderByDesc($keyName)->value($keyName),
            'next' => $q()->where($keyName, '>', $id)->orderBy($keyName)->value($keyName),
            'index' => null, 'total' => null,
        ];
    }
}
