<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** A user's note or reminder (private unless shared with the company). */
class UserNote extends Model
{
    public const CATEGORIES = [
        'general' => 'General',
        'review' => 'Review',
        'tax' => 'Tax',
        'payment' => 'Payment',
        'collection' => 'Collection',
        'renewal' => 'Renewal',
        'other' => 'Other',
    ];

    public const REPEATS = [
        'none' => 'Does not repeat',
        'weekly' => 'Weekly',
        'monthly' => 'Monthly',
        'quarterly' => 'Quarterly',
        'yearly' => 'Yearly',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'due_date' => 'date',
        'remind_on' => 'date',
        'done_at' => 'datetime',
        'is_shared' => 'boolean',
        'remind_days_before' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(function (UserNote $note) {
            // The reminder date follows the due date unless only the reminder was moved (snooze).
            if ($note->isDirty(['due_date', 'remind_days_before']) || ($note->due_date && ! $note->remind_on)) {
                $note->remind_on = $note->due_date?->copy()->subDays((int) $note->remind_days_before);
            }
            if (! $note->due_date && ! $note->isDirty('remind_on')) {
                $note->remind_on = null;
            }
        });
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function company(): BelongsTo { return $this->belongsTo(Company::class); }

    /** Notes a user can see in a company: their own plus the shared ones. */
    public function scopeVisibleTo(Builder $q, User $user, int $companyId): Builder
    {
        return $q->where('company_id', $companyId)
            ->where(fn ($w) => $w->where('user_id', $user->id)->orWhere('is_shared', true));
    }

    /** Open notes whose reminder date has arrived. */
    public function scopeDue(Builder $q, ?Carbon $today = null): Builder
    {
        return $q->where('status', 'open')->whereNotNull('remind_on')
            ->whereDate('remind_on', '<=', ($today ?? now())->toDateString());
    }

    public function scopeUpcoming(Builder $q, ?Carbon $today = null): Builder
    {
        return $q->where('status', 'open')->whereNotNull('remind_on')
            ->whereDate('remind_on', '>', ($today ?? now())->toDateString());
    }

    public static function dueCount(User $user, ?int $companyId): int
    {
        return $companyId ? static::query()->visibleTo($user, $companyId)->due()->count() : 0;
    }

    public function isOwnedBy(?User $user): bool { return $user && $this->user_id === $user->id; }

    public function isOverdue(): bool
    {
        return $this->status === 'open' && $this->due_date && $this->due_date->lt(now()->startOfDay());
    }

    /** Done: a repeating note moves to its next date and stays open; a one-off note is closed. */
    public function complete(): void
    {
        if ($this->repeat !== 'none' && $this->due_date) {
            $next = $this->due_date->copy();
            match ($this->repeat) {
                'weekly' => $next->addWeek(),
                'monthly' => $next->addMonthNoOverflow(),
                'quarterly' => $next->addMonthsNoOverflow(3),
                'yearly' => $next->addYearNoOverflow(),
            };
            $this->update(['due_date' => $next, 'remind_on' => null]);

            return;
        }
        $this->update(['status' => 'done', 'done_at' => now()]);
    }

    public function reopen(): void
    {
        $this->update(['status' => 'open', 'done_at' => null]);
    }

    /** Remind me again on a later date (the due date stays). */
    public function snooze(string $date): void
    {
        $this->remind_on = Carbon::parse($date);
        $this->save();
    }

    public function dueLabel(): ?string
    {
        if (! $this->due_date || $this->status !== 'open') {
            return null;
        }
        $days = (int) now()->startOfDay()->diffInDays($this->due_date, false);

        return match (true) {
            $days < 0 => __('Overdue by :n days', ['n' => -$days]),
            $days === 0 => __('Due today'),
            default => __('Due in :n days', ['n' => $days]),
        };
    }
}
