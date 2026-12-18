<?php

namespace App\Models\Concerns;

use App\Support\Expiry;
use Illuminate\Database\Eloquent\Builder;

/**
 * A record (employee, vehicle) with official documents: DOCUMENTS = [key => [label, number column, expiry column]].
 * Files are kept privately in the `files` JSON column, by document key.
 */
trait HasExpiringDocuments
{
    /** Documents expired or expiring within Expiry::WARN_DAYS. */
    public function scopeWithExpiringDocuments(Builder $q, int $days = Expiry::WARN_DAYS): Builder
    {
        $limit = now()->startOfDay()->addDays($days)->toDateString();

        return $q->where(function (Builder $w) use ($limit) {
            foreach (static::DOCUMENTS as [, , $expiry]) {
                $w->orWhere(fn ($d) => $d->whereNotNull($expiry)->where($expiry, '<=', $limit));
            }
        });
    }

    /** [['key', 'label', 'number', 'expiry' => Carbon, 'status']] of documents with an expiry date, soonest first. */
    public function documents(): array
    {
        $out = [];
        foreach (static::DOCUMENTS as $key => [$label, $number, $expiry]) {
            if ($this->{$expiry}) {
                $out[] = ['key' => $key, 'label' => __($label), 'number' => $number ? $this->{$number} : null, 'expiry' => $this->{$expiry}, 'status' => Expiry::status($this->{$expiry})];
            }
        }
        usort($out, fn ($a, $b) => $a['expiry'] <=> $b['expiry']);

        return $out;
    }

    /** Documents that need renewal now (expired or expiring). */
    public function alertDocuments(int $days = Expiry::WARN_DAYS): array
    {
        $limit = now()->startOfDay()->addDays($days);

        return array_values(array_filter($this->documents(), fn ($d) => $d['expiry']->lte($limit)));
    }

    public function nextExpiry(): ?array
    {
        return $this->documents()[0] ?? null;
    }

    public function fileFor(string $key): ?string
    {
        $path = $this->files[$key] ?? null;

        return is_string($path) && $path !== '' ? $path : null;
    }
}
