<?php

namespace App\Filament\Admin\Pages;

use App\Models\Party;
use App\Support\Money;
use App\Support\Perm;
use Filament\Forms;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;

/**
 * Balance of every customer (or supplier) as of a date, from posted entries:
 * total debit, total credit and the resulting balance. A main account with branches
 * shows the group total, with its branches listed under it.
 */
abstract class PartyBalancesReport extends TableReport
{
    protected static bool $costCenterFilter = false;
    protected static ?string $reportPermission = Perm::INVOICES_VIEW;

    /** Also list parties whose balance is zero. */
    #[Url] public bool $zero = false;

    /** 'customer' or 'supplier' */
    abstract protected static function partyType(): string;

    public function mount(): void
    {
        $this->to ??= now()->toDateString();
        parent::mount();
    }

    protected function formState(): array { return ['to' => $this->to, 'zero' => $this->zero]; }

    protected function filterFields(): array
    {
        return [
            Forms\Components\DatePicker::make('to')->label(__('As of'))->live()->native(false)->displayFormat('Y-m-d'),
            Forms\Components\Toggle::make('zero')->label(__('Show zero balances'))->live()->inline(false),
        ];
    }

    /** @return array<int, array{d: int, c: int}> fils per party id */
    protected function sums(): array
    {
        return DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.company_id', $this->company()->id)->whereIn('e.status', ['posted', 'reversed'])->whereNotNull('l.party_id')
            ->when($this->to, fn ($q, $d) => $q->whereDate('e.date', '<=', $d))
            ->groupBy('l.party_id')->selectRaw('l.party_id, COALESCE(SUM(l.debit),0) d, COALESCE(SUM(l.credit),0) c')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->party_id => ['d' => Money::toCents((string) $r->d), 'c' => Money::toCents((string) $r->c)]])->all();
    }

    /** Rows and totals; balance is positive when the customer owes us / we owe the supplier. */
    public function data(): array
    {
        $sums = $this->sums();
        $sign = static::partyType() === 'supplier' ? -1 : 1;
        $parties = Party::where('company_id', $this->company()->id)->where('type', static::partyType())->orderBy('code')->get();
        $children = $parties->whereNotNull('parent_id')->groupBy('parent_id');
        $line = function (Party $p, array $ids, bool $branch) use ($sums, $sign) {
            $d = $c = 0;
            foreach ($ids as $id) {
                $d += $sums[$id]['d'] ?? 0;
                $c += $sums[$id]['c'] ?? 0;
            }

            return ['party' => $p, 'branch' => $branch, 'debit' => $d, 'credit' => $c, 'balance' => $sign * ($d - $c)];
        };
        $rows = [];
        $tot = ['debit' => 0, 'credit' => 0, 'balance' => 0];
        foreach ($parties->whereNull('parent_id') as $p) {
            $kids = $p->has_branches ? ($children[$p->id] ?? collect()) : collect();
            $main = $line($p, [$p->id, ...$kids->pluck('id')->all()], false);
            if (! $this->zero && $main['balance'] === 0) {
                continue;
            }
            $rows[] = $main;
            foreach ($kids as $k) {
                $r = $line($k, [$k->id], true);
                if ($this->zero || $r['balance'] !== 0) {
                    $rows[] = $r;
                }
            }
            foreach ($tot as $key => $v) {
                $tot[$key] = $v + $main[$key];
            }
        }

        return ['rows' => $rows, 'totals' => $tot];
    }

    public function tables(): array
    {
        $d = $this->data();
        $out = [];
        foreach ($d['rows'] as $r) {
            $p = $r['party'];
            $out[] = ['cells' => [
                $p->code,
                ['t' => ($r['branch'] ? '↳ ' : '').$p->name, 'url' => PartyStatement::getUrl(['party' => $p->id, 'to' => $this->to])],
                (string) ($p->phone ?? ''),
                $r['debit'], $r['credit'],
                ['t' => Money::format($r['balance']), 'n' => true, 'cls' => $r['balance'] < 0 ? 'text-danger-600' : ''],
            ]];
        }
        if ($out) {
            $out[] = ['cells' => [__('Total'), '', '', $d['totals']['debit'], $d['totals']['credit'], ['t' => Money::format($d['totals']['balance']), 'n' => true]], 'class' => 'total'];
        }
        $customer = static::partyType() === 'customer';

        return [[
            'headers' => [__('Code'), $customer ? __('Customer') : __('Supplier'), __('Phone'), __('Debit'), __('Credit'), $customer ? __('Owed to us') : __('We owe')],
            'rows' => $out,
            'empty' => __('No open balances.'),
        ]];
    }

    public function chartData(): ?array
    {
        $rows = array_filter($this->data()['rows'], fn ($r) => ! $r['branch']);

        return static::rankingChart(__('Top 10 balances'), __('Balance'), array_map(fn ($r) => [$r['party']->name, $r['balance'] / 100], $rows));
    }
}
