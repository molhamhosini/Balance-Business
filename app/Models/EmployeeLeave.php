<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** A leave of an employee: requested, then approved (counts against the balance, unpaid days come off the salary) or cancelled. */
class EmployeeLeave extends Model
{
    /** type => [label, paid] */
    public const TYPES = [
        'annual' => ['Annual leave', true],
        'sick' => ['Sick leave', true],
        'unpaid' => ['Unpaid leave', false],
        'maternity' => ['Maternity leave', true],
        'parental' => ['Parental leave', true],
        'bereavement' => ['Bereavement leave', true],
        'hajj' => ['Hajj leave', false],
        'study' => ['Study leave', true],
        'other' => ['Other leave', true],
    ];

    public const STATUSES = ['requested' => 'Requested', 'approved' => 'Approved', 'cancelled' => 'Cancelled'];

    protected $guarded = ['id'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'return_date' => 'date', 'with_ticket' => 'boolean', 'ticket_amount' => 'decimal:2', 'days' => 'integer', 'files' => 'array'];

    protected static function booted(): void
    {
        static::saving(function (EmployeeLeave $l) {
            if ($l->start_date && $l->end_date) {
                $l->days = (int) $l->start_date->diffInDays($l->end_date) + 1;
            }
        });
    }

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function employee(): BelongsTo { return $this->belongsTo(Employee::class); }
    public function ticketVoucher(): BelongsTo { return $this->belongsTo(Voucher::class, 'ticket_voucher_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function approver(): BelongsTo { return $this->belongsTo(User::class, 'approved_by'); }

    public static function isPaidType(string $type): bool
    {
        return self::TYPES[$type][1] ?? true;
    }

    public function typeLabelKey(): string
    {
        return self::TYPES[$this->type][0] ?? $this->type;
    }

    public function typeLabel(): string
    {
        return __(self::TYPES[$this->type][0] ?? $this->type);
    }

    public function scopeApproved(Builder $q): Builder
    {
        return $q->where('status', 'approved');
    }

    /** Leaves overlapping [from, to]. */
    public function scopeOverlapping(Builder $q, string $from, string $to): Builder
    {
        return $q->where('start_date', '<=', $to)->where('end_date', '>=', $from);
    }

    /** Days of this leave inside [from, to]. */
    public function daysWithin(string $from, string $to): int
    {
        $a = $this->start_date->max(Carbon::parse($from));
        $b = $this->end_date->min(Carbon::parse($to));

        return $a->lte($b) ? (int) $a->diffInDays($b) + 1 : 0;
    }

    public function ticketIsPaid(): bool
    {
        return $this->ticket_voucher_id && $this->ticketVoucher && $this->ticketVoucher->status !== 'cancelled';
    }

    public function needsTicketPayment(): bool
    {
        return $this->status === 'approved' && $this->with_ticket && (float) $this->ticket_amount > 0 && ! $this->ticketIsPaid();
    }
}
