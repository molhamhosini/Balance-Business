<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\FiscalPeriod;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\Money;
use App\Support\Perm;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class PeriodService
{
    public function __construct(private PostingService $posting) {}

    /**
     * Fiscal year with monthly periods (§1). The end date defaults to 12 months after the start
     * but can be changed (a short or long year, up to 24 months); the last period ends on it.
     */
    public function createYear(Company $company, string $startDate, ?string $name = null, ?string $endDate = null): FiscalYear
    {
        [$start, $end] = $this->checkRange($company->id, $startDate, $endDate);

        return DB::transaction(function () use ($company, $start, $end, $name) {
            $year = FiscalYear::create([
                'company_id' => $company->id,
                'name' => $name ?: self::defaultName($start, $end),
                'start_date' => $start, 'end_date' => $end,
            ]);
            foreach (self::monthRanges($start, $end) as $i => [$ps, $pe]) {
                FiscalPeriod::create(['company_id' => $company->id, 'fiscal_year_id' => $year->id, 'number' => $i + 1, 'start_date' => $ps, 'end_date' => $pe]);
            }

            return $year;
        });
    }

    /**
     * Change an open year's start / end at any time. Its monthly periods are rebuilt (a period keeps its
     * open / closed state by number) and entries are re-attached to the period of their date. Refused when
     * a posted entry would fall outside the new dates, or while a closing draft is waiting.
     */
    public function updateYearDates(FiscalYear $year, string $startDate, string $endDate, ?string $name, User $user): FiscalYear
    {
        $this->posting->authorize($user, Perm::YEAR_CLOSE);
        if ($year->isClosed()) {
            throw new AccountingException(__('The fiscal year is closed.'));
        }
        if ($year->closing_entry_id) {
            throw new AccountingException(__('A closing entry is waiting for this year. Discard it before changing the dates.'));
        }
        [$start, $end] = $this->checkRange($year->company_id, $startDate, $endDate, $year->id);
        $outside = JournalEntry::where('company_id', $year->company_id)->whereIn('status', ['posted', 'reversed'])
            ->whereBetween('date', [$year->start_date->toDateString(), $year->end_date->toDateString()])
            ->where(fn ($q) => $q->whereDate('date', '<', $start)->orWhereDate('date', '>', $end))->count();
        if ($outside) {
            throw new AccountingException(__(':n posted entries would fall outside the new dates. Keep them inside the year.', ['n' => $outside]));
        }

        return DB::transaction(function () use ($year, $start, $end, $name) {
            $oldStart = $year->start_date->toDateString();
            $year->forceFill(['start_date' => $start, 'end_date' => $end, 'name' => $name ?: self::defaultName($start, $end)])->save();
            $periods = $year->periods()->reorder('number')->get()->keyBy('number');
            $ranges = self::monthRanges($start, $end);
            foreach ($ranges as $i => [$ps, $pe]) {
                $p = $periods[$i + 1] ?? new FiscalPeriod(['company_id' => $year->company_id, 'fiscal_year_id' => $year->id, 'number' => $i + 1]);
                $p->forceFill(['start_date' => $ps, 'end_date' => $pe])->save();
                // query update: posted entries are otherwise read-only, and only their period link moves
                DB::table('journal_entries')->where('company_id', $year->company_id)->whereNotNull('fiscal_period_id')
                    ->whereBetween('date', [$ps->toDateString(), $pe->toDateString()])->update(['fiscal_period_id' => $p->id]);
            }
            $year->periods()->where('number', '>', count($ranges))->delete();
            // the approved opening memo of this year moves with its start
            DB::table('journal_entries')->where('company_id', $year->company_id)->where('type', 'opening')->where('status', 'approved')
                ->whereDate('date', $oldStart)->update(['date' => $start->toDateString()]);

            return $year->fresh();
        });
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function checkRange(int $companyId, string $startDate, ?string $endDate, ?int $ignoreYearId = null): array
    {
        $start = CarbonImmutable::parse($startDate)->startOfDay();
        $end = $endDate ? CarbonImmutable::parse($endDate)->startOfDay() : $start->addMonthsNoOverflow(12)->subDay();
        if ($end->lt($start)) {
            throw new AccountingException(__('The end date must be after the start date.'));
        }
        if ($end->gt($start->addMonthsNoOverflow(24)->subDay())) {
            throw new AccountingException(__('A fiscal year cannot be longer than 24 months.'));
        }
        $overlap = FiscalYear::where('company_id', $companyId)->when($ignoreYearId, fn ($q) => $q->whereKeyNot($ignoreYearId))
            ->whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $start)->exists();
        if ($overlap) {
            throw new AccountingException(__('This fiscal year overlaps an existing one.'));
        }

        return [$start, $end];
    }

    private static function defaultName(CarbonImmutable $start, CarbonImmutable $end): string
    {
        return $start->year === $end->year ? (string) $start->year : $start->year.'/'.$end->year;
    }

    /** @return list<array{0: CarbonImmutable, 1: CarbonImmutable}> monthly periods; the last one ends on $end */
    private static function monthRanges(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $out = [];
        for ($i = 0, $ps = $start; $ps->lte($end); $i++, $ps = $start->addMonthsNoOverflow($i)) {
            $pe = $ps->addMonthsNoOverflow(1)->subDay();
            $out[] = [$ps, $pe->gt($end) ? $end : $pe];
        }

        return $out;
    }

    public function close(FiscalPeriod $period, User $user): void
    {
        $this->posting->authorize($user, Perm::PERIODS_CLOSE);
        if (! $period->isOpen()) {
            return;
        }
        $drafts = JournalEntry::where('company_id', $period->company_id)->where('status', 'draft')
            ->whereBetween('date', [$period->start_date, $period->end_date])->count();
        $period->update(['status' => 'closed', 'closed_by' => $user->id, 'closed_at' => now()]);
        AuditLog::record('period_closed', $period, ['status' => 'open'], ['status' => 'closed', 'drafts_left' => $drafts]);
    }

    public function reopen(FiscalPeriod $period, User $user, string $reason): void
    {
        $this->posting->authorize($user, Perm::PERIODS_REOPEN);
        if (trim($reason) === '') {
            throw new AccountingException(__('A reason is required to reopen a period.'));
        }
        if ($period->fiscalYear->isClosed()) {
            throw new AccountingException(__('The fiscal year is closed.'));
        }
        $period->update(['status' => 'open', 'closed_by' => null, 'closed_at' => null]);
        AuditLog::record('period_reopened', $period, ['status' => 'closed'], ['status' => 'open'], $reason);
    }

    /**
     * Year-end close, step 1 of 3 (§6.6): build the closing entry as a DRAFT for review. It moves every
     * revenue, COGS and expense balance of the year to retained earnings, dated the last day of the year.
     * Calling it again refreshes the draft.
     */
    public function prepareClosing(FiscalYear $year, User $user): JournalEntry
    {
        $this->posting->authorize($user, Perm::YEAR_CLOSE);
        if ($year->isClosed()) {
            throw new AccountingException(__('The fiscal year is already closed.'));
        }
        $company = $year->company;
        $re = $company->systemAccount('retained_earnings')
            ?? throw new AccountingException(__('Bind the retained earnings account in settings first.'));
        if (JournalEntry::where('company_id', $company->id)->where('status', 'draft')->where('type', '!=', 'closing')
            ->whereBetween('date', [$year->start_date->toDateString(), $year->end_date->toDateString()])->exists()) {
            throw new AccountingException(__('Post or delete all drafts in this year before closing it.'));
        }

        return DB::transaction(function () use ($year, $user, $company, $re) {
            $entry = $year->closing_entry_id ? JournalEntry::where('status', 'draft')->find($year->closing_entry_id) : null;
            $entry ??= JournalEntry::create([
                'company_id' => $company->id, 'branch_id' => $company->branches()->orderBy('id')->firstOrFail()->id, 'type' => 'closing',
                'date' => $year->end_date->toDateString(), 'description' => __('Year-end closing :y', ['y' => $year->name]),
                'source_type' => $year->getMorphClass(), 'source_id' => $year->id, 'created_by' => $user->id,
            ]);
            $lines = $this->closingLines($year, $re->id);
            if (count($lines) < 2) {
                throw new AccountingException(__('There is nothing to close: revenue and expense accounts have no balance this year.'));
            }
            $this->posting->replaceLines($entry, $lines);
            $year->update(['closing_entry_id' => $entry->id]);
            AuditLog::record('year_closing_prepared', $year, null, ['entry' => $entry->id]);

            return $entry->fresh();
        });
    }

    /**
     * Step 2: the user reviewed the closing draft and posts it. The year's periods are locked and the
     * opening entry of the next year is prepared as a draft for review. Returns that opening draft.
     */
    public function postClosing(JournalEntry $entry, User $user): JournalEntry
    {
        $this->posting->authorize($user, Perm::YEAR_CLOSE);
        $year = $this->yearOf($entry, 'closing');
        $re = $year->company->systemAccount('retained_earnings');
        $fresh = $this->closingLines($year, $re->id);
        $now = $entry->lines()->get()->map(fn ($l) => [$l->account_id, Money::toCents($l->debit), Money::toCents($l->credit)])->sort()->values()->all();
        $want = collect($fresh)->map(fn ($l) => [$l['account_id'], Money::toCents((string) $l['debit']), Money::toCents((string) $l['credit'])])->sort()->values()->all();
        if ($now != $want) { // something was posted in the year after the draft was built
            $this->posting->replaceLines($entry, $fresh);
            throw new AccountingException(__('Balances changed since the closing entry was prepared. It has been refreshed; review it and post again.'));
        }

        return DB::transaction(function () use ($entry, $user, $year) {
            $last = $year->periods()->reorder('number', 'desc')->first();
            $last->update(['status' => 'open']); // the closing entry is dated in the last period
            $this->posting->post($entry, $user, system: true);
            $year->periods()->update(['status' => 'closed', 'closed_by' => $user->id, 'closed_at' => now()]);
            $year->update(['status' => 'closed', 'closing_entry_id' => $entry->id]);
            AuditLog::record('year_closed', $year, ['status' => 'open'], ['status' => 'closed', 'entry' => $entry->fresh()->number]);

            return $this->prepareOpening($year, $user);
        });
    }

    /**
     * Opening entry of the year after $year, as a draft: every balance-sheet account (per customer /
     * supplier on control accounts) with its balance at year end. Balances already carry forward in the
     * books, so this entry is a reviewed record of them: approving it does not post it again.
     */
    public function prepareOpening(FiscalYear $year, User $user): JournalEntry
    {
        $company = $year->company;
        $date = $year->end_date->copy()->addDay()->toDateString();
        $existing = JournalEntry::where('company_id', $company->id)->where('type', 'opening')->where('source_type', $year->getMorphClass())
            ->where('source_id', $year->id)->first();
        if ($existing && $existing->status !== 'draft') {
            return $existing;
        }
        $rows = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.company_id', $company->id)->whereIn('e.status', ['posted', 'reversed'])
            ->where('e.date', '<=', $year->end_date->toDateString())->where('a.statement', 'balance_sheet')
            ->leftJoin('parties as p', 'p.id', '=', 'l.party_id')
            ->groupBy('l.account_id', 'l.party_id', 'a.code', 'p.code', 'p.name_ar')->orderBy('a.code')->orderBy('p.code')
            ->selectRaw('l.account_id, l.party_id, p.code as party_code, p.name_ar as party_name, SUM(l.debit) d, SUM(l.credit) c')->get();
        $lines = [];
        $net = 0;
        foreach ($rows as $r) {
            $bal = Money::toCents((string) $r->d) - Money::toCents((string) $r->c);
            if ($bal === 0) {
                continue;
            }
            $net += $bal;
            $lines[] = ['account_id' => $r->account_id, 'party_id' => $r->party_id,
                'description' => __('Balance brought forward').($r->party_id ? ' — '.$r->party_code.' '.$r->party_name : ''),
                'debit' => $bal > 0 ? Money::fromCents($bal) : 0, 'credit' => $bal < 0 ? Money::fromCents(-$bal) : 0];
        }
        if ($net !== 0) { // results of years before the system that were never closed
            $re = $company->systemAccount('retained_earnings');
            $lines[] = ['account_id' => $re->id, 'description' => __('Balance brought forward'),
                'debit' => $net < 0 ? Money::fromCents(-$net) : 0, 'credit' => $net > 0 ? Money::fromCents($net) : 0];
        }

        return DB::transaction(function () use ($existing, $company, $year, $user, $date, $lines) {
            $entry = $existing ?? JournalEntry::create([
                'company_id' => $company->id, 'branch_id' => $company->branches()->orderBy('id')->firstOrFail()->id, 'type' => 'opening',
                'date' => $date, 'description' => __('Opening balances :y', ['y' => CarbonImmutable::parse($date)->format('Y-m-d')]),
                'source_type' => $year->getMorphClass(), 'source_id' => $year->id, 'created_by' => $user->id,
            ]);
            if ($lines) {
                $this->posting->replaceLines($entry, $lines);
            }

            return $entry->fresh();
        });
    }

    /**
     * Step 3: the user reviewed the opening entry and approves it. The next fiscal year is created
     * (12 months by default) if it does not exist yet, and the entry is numbered and marked approved.
     */
    public function approveOpening(JournalEntry $entry, User $user, ?string $startDate = null, ?string $endDate = null): FiscalYear
    {
        $this->posting->authorize($user, Perm::YEAR_CLOSE);
        $prev = $this->yearOf($entry, 'opening');
        if (! $prev->isClosed()) {
            throw new AccountingException(__('Post the closing entry of :y first.', ['y' => $prev->name]));
        }
        $company = $prev->company;
        $date = $startDate ? CarbonImmutable::parse($startDate)->toDateString() : $entry->date->toDateString();
        if ($date <= $prev->end_date->toDateString()) {
            throw new AccountingException(__('The new year must start after :d.', ['d' => $prev->end_date->toDateString()]));
        }

        return DB::transaction(function () use ($entry, $user, $company, $date, $endDate) {
            $next = FiscalYear::where('company_id', $company->id)->whereDate('start_date', $date)->first()
                ?? $this->createYear($company, $date, null, $endDate);
            $entry->forceFill(['date' => $date])->save();
            $entry->forceFill([
                'status' => 'approved', 'number' => $this->sequences()->next($company->id, 'OPN', (int) $entry->date->format('Y')),
                'posted_by' => $user->id, 'posted_at' => now(),
            ])->save();
            AuditLog::record('opening_approved', $entry, ['status' => 'draft'], ['status' => 'approved', 'year' => $next->name]);

            return $next;
        });
    }

    /** Discard a closing draft (e.g. to correct the year first). */
    public function discardClosing(JournalEntry $entry, User $user): void
    {
        $this->posting->authorize($user, Perm::YEAR_CLOSE);
        $year = $this->yearOf($entry, 'closing');
        DB::transaction(function () use ($entry, $year) {
            $year->update(['closing_entry_id' => null]);
            $entry->lines()->delete();
            $entry->delete();
        });
    }

    private function yearOf(JournalEntry $entry, string $type): FiscalYear
    {
        if ($entry->type !== $type || $entry->status !== 'draft' || $entry->source_type !== (new FiscalYear)->getMorphClass()) {
            throw new AccountingException(__('Only a draft year-end entry can be used here.'));
        }

        return FiscalYear::findOrFail($entry->source_id);
    }

    /** Lines moving the year's income-statement balances to retained earnings. */
    private function closingLines(FiscalYear $year, int $retainedEarningsId): array
    {
        $rows = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.company_id', $year->company_id)->whereIn('e.status', ['posted', 'reversed'])
            ->whereBetween('e.date', [$year->start_date->toDateString(), $year->end_date->toDateString()])
            ->where('a.statement', 'income_statement')
            ->groupBy('l.account_id')->orderBy('l.account_id')->selectRaw('l.account_id, SUM(l.debit) d, SUM(l.credit) c')->get();
        $lines = [];
        $net = 0;
        foreach ($rows as $r) {
            $bal = Money::toCents((string) $r->d) - Money::toCents((string) $r->c);
            if ($bal === 0) {
                continue;
            }
            $lines[] = ['account_id' => $r->account_id, 'debit' => $bal < 0 ? Money::fromCents(-$bal) : 0, 'credit' => $bal > 0 ? Money::fromCents($bal) : 0];
            $net += $bal;
        }
        if ($net !== 0) {
            $lines[] = ['account_id' => $retainedEarningsId, 'debit' => $net > 0 ? Money::fromCents($net) : 0, 'credit' => $net < 0 ? Money::fromCents(-$net) : 0, 'description' => __('Net result of the year')];
        }

        return $lines;
    }

    private function sequences(): SequenceService
    {
        return app(SequenceService::class);
    }
}
