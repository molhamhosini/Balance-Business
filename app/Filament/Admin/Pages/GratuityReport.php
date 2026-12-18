<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Resources\EmployeeResource;
use App\Models\Employee;
use App\Services\Hr\Entitlements;
use App\Services\Hr\PayrollService;
use App\Support\Perm;
use Filament\Forms;

/** Gratuity earned and annual leave balances of the employees on the job, against the provision in the books. */
class GratuityReport extends TableReport
{
    protected static ?string $navigationIcon = 'heroicon-o-calculator';
    protected static ?int $navigationSort = 8;
    protected static ?string $slug = 'gratuity-and-leave';
    protected static bool $costCenterFilter = false;
    protected static ?string $reportPermission = Perm::PAYROLL_VIEW;

    public static function getNavigationGroup(): ?string { return __('Government relations and vehicles'); }
    public static function getNavigationLabel(): string { return __('Gratuity and leave balances'); }
    public function getTitle(): string { return __('Gratuity and leave balances'); }

    public function mount(): void
    {
        $this->to ??= now()->toDateString();
        parent::mount();
    }

    protected function formState(): array { return ['to' => $this->to, 'branch' => $this->branch]; }

    protected function filterFields(): array
    {
        return [
            Forms\Components\DatePicker::make('to')->label(__('As of'))->live()->native(false)->displayFormat('Y-m-d'),
            Forms\Components\Select::make('branch')->label(__('Branch'))->options(fn () => \App\Filament\Admin\Support\Options::branches())->placeholder(__('All branches'))->live(),
        ];
    }

    public function intro(): ?string
    {
        return e(__('Gratuity per the UAE labour law: 21 days of basic salary for each of the first five years and 30 days for each year after, fractions pro rata, after one year of service; not more than two years\' wage. Unpaid leave is not counted. A day = basic salary ÷ 30.'));
    }

    public function tables(): array
    {
        $asOf = $this->to ?? now()->toDateString();
        $rows = [];
        $tg = 0;
        $tl = 0;
        $employees = Employee::where('company_id', $this->company()->id)->where(fn ($q) => $q->where('status', 'active')->orWhere('left_date', '>', $asOf))
            ->when($this->branchId(), fn ($q, $b) => $q->where('branch_id', $b))->orderBy('code')->get();
        foreach ($employees as $e) {
            $g = Entitlements::gratuity($e, $asOf);
            $l = Entitlements::leave($e, $asOf);
            $rows[] = ['cells' => [
                ['t' => $e->label, 'url' => EmployeeResource::getUrl('view', ['record' => $e])],
                $e->hire_date?->format('Y-m-d') ?? '—',
                static::num($g['years'], 2),
                static::money(\App\Support\Money::toCents((string) $e->basic_salary)),
                static::num($g['days'], 2),
                ['t' => \App\Support\Money::format($g['amount']).($g['capped'] ? ' *' : ''), 'n' => true],
                static::num($l['balance'], 1),
                static::money($l['value']),
            ]];
            $tg += $g['amount'];
            $tl += $l['value'];
        }
        $rows[] = ['class' => 'total', 'cells' => [__('Total'), '', '', '', '', static::money($tg), '', static::money($tl)]];

        $tables = [['title' => __('Employees'), 'headers' => [__('Employee'), __('Hire date'), __('Years of service'), __('Basic salary'), __('Gratuity days'), __('Gratuity'), __('Leave balance (days)'), __('Leave value')],
            'rows' => $rows, 'empty' => __('No employees.')]];
        if (! $this->branchId()) {
            $needed = app(PayrollService::class)->provisionNeeded($this->company(), $asOf);
            $tables[] = ['title' => __('Provision in the books'), 'headers' => [__('Item'), __('Amount')], 'rows' => [
                ['cells' => [__('Gratuity earned by the employees'), static::money($tg)]],
                ['cells' => [__('Balance of the gratuity provision account'), static::money($tg - $needed)]],
                ['class' => 'total', 'cells' => [__('Provision still to book'), static::diff($needed)]],
            ]];
        }

        return $tables;
    }
}
