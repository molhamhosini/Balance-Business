<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Resources\JournalEntryResource;
use App\Services\Accounting\ControlReports;
use App\Support\Money;
use Filament\Forms;

/** Control and reconciliation › Customer and supplier balances against their control accounts. */
class PartyControlReconciliation extends TableReport
{
    protected static ?string $navigationIcon = 'heroicon-o-user-group';
    protected static ?int $navigationSort = 2;
    protected static ?string $slug = 'party-control-reconciliation';
    protected static bool $costCenterFilter = false;

    public static function getNavigationGroup(): ?string { return __('Control and reconciliation'); }
    public static function getNavigationLabel(): string { return __('Party balances against control accounts'); }
    public function getTitle(): string { return __('Party balances against control accounts'); }

    public function mount(): void
    {
        $this->to ??= now()->toDateString();
        parent::mount();
    }

    protected function formState(): array { return ['to' => $this->to]; }

    protected function filterFields(): array
    {
        return [Forms\Components\DatePicker::make('to')->label(__('As of'))->live()->native(false)->displayFormat('Y-m-d')];
    }

    public function intro(): ?string
    {
        return e(__('The control account balance in the ledger should equal the total of the customers (or suppliers) under it. Lines posted to a control account without a party, or with a party on another account, make them differ and are listed below.'));
    }

    public function tables(): array
    {
        $d = app(ControlReports::class)->partiesVsControl($this->company(), $this->to);
        $acc = fn ($id) => ($a = $d['accounts'][$id] ?? null) ? $a->code.' '.$a->name : '—';
        $entry = fn ($l) => ['t' => $l->number ?? '#'.$l->id, 'url' => JournalEntryResource::getUrl('view', ['record' => $l->id])];
        $rows = array_map(fn ($r) => ['cells' => [
            ['t' => $r['account']->code.' '.$r['account']->name, 'url' => Ledger::getUrl(['account' => $r['account']->id, 'to' => $this->to])],
            ['t' => (string) $r['count'], 'n' => true], static::money($r['gl']), static::money($r['parties']), static::diff($r['gl'] - $r['parties']),
        ]], $d['rows']);

        return [
            ['title' => __('By control account'), 'headers' => [__('Control account'), __('Parties'), __('Ledger balance'), __('Total of parties'), __('Difference')], 'numeric' => [1, 2, 3, 4], 'rows' => $rows],
            ['title' => __('Lines on a control account without a party'), 'headers' => [__('Date'), __('Entry'), __('Account'), __('Description'), __('Debit'), __('Credit')], 'numeric' => [4, 5],
                'rows' => $d['no_party']->map(fn ($l) => ['cells' => [(string) $l->date, $entry($l), $acc($l->account_id), (string) $l->description, Money::toCents((string) $l->debit), Money::toCents((string) $l->credit)]])->all(),
                'empty' => __('None.')],
            ['title' => __('Party lines posted to another account'), 'headers' => [__('Date'), __('Entry'), __('Party'), __('Account'), __('Debit'), __('Credit')], 'numeric' => [4, 5],
                'rows' => $d['elsewhere']->map(fn ($l) => ['cells' => [(string) $l->date, $entry($l), $l->code.' · '.$l->name_ar, $acc($l->account_id), Money::toCents((string) $l->debit), Money::toCents((string) $l->credit)]])->all(),
                'empty' => __('None.')],
        ];
    }
}
