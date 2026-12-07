<?php

namespace App\Filament\Admin\Pages;

use App\Models\Party;
use App\Services\Accounting\ReportService;
use App\Support\Perm;
use Filament\Forms;
use Livewire\Attributes\Url;

class PartyStatement extends ReportPage
{
    protected static ?string $navigationIcon = 'heroicon-o-user-circle';
    protected static ?int $navigationSort = 8;
    protected static bool $costCenterFilter = false;
    protected static string $view = 'filament.pages.party-statement';
    protected static ?string $reportPermission = Perm::INVOICES_VIEW;

    #[Url] public ?string $party = null;

    public static function getNavigationLabel(): string { return __('Customer / supplier statement'); }
    public function getTitle(): string { return __('Customer / supplier statement'); }

    public static function canAccess(): bool { return auth()->user()->can(Perm::INVOICES_VIEW); }

    public function mount(): void
    {
        $this->from ??= $this->fiscalStart();
        $this->to ??= $this->fiscalTo();
        parent::mount();
    }

    protected function formState(): array { return parent::formState() + ['party' => $this->party]; }

    protected function filterFields(): array
    {
        return [
            Forms\Components\Select::make('party')->label(__('Customer / supplier'))->searchable()->live()->columnSpan(3)
                ->options(fn () => Party::where('company_id', $this->company()->id)->orderBy('type')->orderBy('code')->get()
                    ->mapWithKeys(fn ($p) => [$p->id => __(Party::TYPES[$p->type]).' · '.$p->label])->all()),
            Forms\Components\DatePicker::make('from')->label(__('From'))->live()->native(false)->displayFormat('Y-m-d'),
            Forms\Components\DatePicker::make('to')->label(__('To'))->live()->native(false)->displayFormat('Y-m-d'),
        ];
    }

    public function getParty(): ?Party
    {
        return $this->party ? Party::where('company_id', $this->company()->id)->find($this->party) : null;
    }

    public function getData(): ?array
    {
        $p = $this->getParty();

        return $p ? $this->reports()->partyStatement($p, $this->from, $this->to) : null;
    }

    protected function exportRows(): array
    {
        $d = $this->getData();
        $b = ! empty($d['branches']); // a main account: show which branch each line belongs to
        $rows = [['', '', ...($b ? [''] : []), __('Opening balance'), '', '', $d['opening'] ?? 0]];
        foreach ($d['rows'] ?? [] as $r) {
            $rows[] = [$r['date'], $r['number'], ...($b ? [$r['branch']] : []), $r['description'], $r['debit'], $r['credit'], $r['balance']];
        }
        $rows[] = ['', '', ...($b ? [''] : []), __('Total'), $d['debit'] ?? 0, $d['credit'] ?? 0, $d['closing'] ?? 0];

        return [[__('Date'), __('Number'), ...($b ? [__('Branch')] : []), __('Description'), __('Debit'), __('Credit'), __('Balance')], $rows];
    }

    public function chartData(): ?array
    {
        $d = $this->getData();
        if (! $d) {
            return null;
        }
        $points = [substr((string) $this->from, 0, 10) => $d['opening']];
        foreach ($d['rows'] as $r) {
            $points[(string) $r['date']] = $r['balance'];
        }

        return ['type' => 'line', 'stepped' => true, 'title' => __('Balance over time'), 'labels' => array_keys($points),
            'series' => [['label' => __('Balance'), 'data' => array_map(fn ($v) => $v / 100, array_values($points))]],
            'note' => __('Debit balances are positive, credit balances negative.')];
    }
}
