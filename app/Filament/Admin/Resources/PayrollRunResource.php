<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Concerns\ChecksPermissions;
use App\Filament\Admin\Resources\PayrollRunResource\Pages;
use App\Filament\Admin\Resources\PayrollRunResource\RelationManagers;
use App\Filament\Admin\Support\HrUi;
use App\Filament\Admin\Support\Options;
use App\Models\PayrollRun;
use App\Services\Hr\PayrollService;
use App\Services\Hr\Wps;
use App\Support\Money;
use App\Support\Perm;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/** Monthly payroll: generated from the employee files, reviewed as a draft, approved into an entry, paid by one voucher. */
class PayrollRunResource extends Resource
{
    use ChecksPermissions;

    protected static ?string $model = PayrollRun::class;
    protected static ?string $navigationIcon = 'heroicon-o-currency-dollar';
    protected static ?int $navigationSort = 6;
    protected static ?string $slug = 'payroll';
    protected static ?string $viewPermission = Perm::PAYROLL_VIEW;
    protected static ?string $createPermission = Perm::PAYROLL_MANAGE;

    public static function getNavigationGroup(): ?string { return __('Government relations and vehicles'); }
    public static function getNavigationLabel(): string { return __('Payroll'); }
    public static function getModelLabel(): string { return __('Payroll'); }
    public static function getPluralModelLabel(): string { return __('Payrolls'); }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool { return false; }

    public static function statusText(PayrollRun $r): string
    {
        $s = __(PayrollRun::STATUSES[$r->status] ?? $r->status);
        if ($r->status === 'approved') {
            $s .= ' · '.match (true) {
                $r->needsPayment() => __('not paid yet'),
                $r->voucher?->status === 'draft' => __('payment awaiting posting'),
                default => __('paid'),
            };
        }

        return $s;
    }

    public static function statusColor(PayrollRun $r): string
    {
        return match (true) {
            $r->status === 'cancelled' => 'gray',
            $r->status === 'draft' => 'warning',
            $r->needsPayment() || $r->voucher?->status === 'draft' => 'info',
            default => 'success',
        };
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make(fn (PayrollRun $r) => $r->title)->columns(4)->schema([
                Infolists\Components\TextEntry::make('status')->label(__('Status'))->badge()->state(fn (PayrollRun $r) => static::statusText($r))->color(fn (PayrollRun $r) => static::statusColor($r)),
                Infolists\Components\TextEntry::make('gross')->label(__('Total salaries'))->numeric(2, locale: 'en'),
                Infolists\Components\TextEntry::make('deductions')->label(__('Deductions'))->numeric(2, locale: 'en'),
                Infolists\Components\TextEntry::make('net')->label(__('Net payable'))->numeric(2, locale: 'en')->weight('bold')->size('lg'),
                Infolists\Components\TextEntry::make('lines_count')->label(__('Employees'))->state(fn (PayrollRun $r) => $r->lines()->count()),
                Infolists\Components\TextEntry::make('gratuity_provision')->label(__('Gratuity provision'))->numeric(2, locale: 'en')
                    ->state(fn (PayrollRun $r) => $r->status === 'draft' ? null : $r->gratuity_provision)
                    ->placeholder(fn (PayrollRun $r) => $r->provision_gratuity ? __('Worked out on approval') : __('Not included')),
                Infolists\Components\TextEntry::make('journalEntry.number')->label(__('Journal entry'))->placeholder('—')
                    ->url(fn (PayrollRun $r) => $r->journal_entry_id && auth()->user()->can(Perm::ENTRIES_VIEW) ? JournalEntryResource::getUrl('view', ['record' => $r->journal_entry_id]) : null),
                Infolists\Components\TextEntry::make('voucher')->label(__('Payment voucher'))->state(fn (PayrollRun $r) => ProChargeResource::voucherText($r->voucher))->placeholder('—')
                    ->url(fn (PayrollRun $r) => ProChargeResource::voucherUrl($r->voucher)),
                Infolists\Components\TextEntry::make('hint')->hiddenLabel()->columnSpanFull()->color('gray')
                    ->state(fn (PayrollRun $r) => $r->status === 'draft' ? __('Review each line: overtime, additions and deductions can be changed until the payroll is approved. Unpaid leave and advance installments were filled in from the employee files.') : null),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('period')->label(__('Month'))->weight('bold')->state(fn (PayrollRun $record) => $record->period_label)
                    ->description(fn (PayrollRun $record) => $record->branch?->name ?? __('All branches')),
                Tables\Columns\TextColumn::make('lines_count')->label(__('Employees'))->counts('lines')->alignCenter(),
                Tables\Columns\TextColumn::make('gross')->label(__('Total salaries'))->numeric(2, locale: 'en')->alignEnd(),
                Tables\Columns\TextColumn::make('deductions')->label(__('Deductions'))->numeric(2, locale: 'en')->alignEnd(),
                Tables\Columns\TextColumn::make('net')->label(__('Net payable'))->numeric(2, locale: 'en')->alignEnd()->weight('bold'),
                Tables\Columns\TextColumn::make('status')->label(__('Status'))->badge()->state(fn (PayrollRun $record) => static::statusText($record))->color(fn (PayrollRun $record) => static::statusColor($record))
                    ->description(fn (PayrollRun $record) => $record->journalEntry?->number),
            ])
            ->filters([Tables\Filters\SelectFilter::make('year')->label(__('Year'))->options(fn () => PayrollRun::where('company_id', Options::companyId())->distinct()->orderByDesc('year')->pluck('year', 'year')->all())]);
    }

    public static function newAction(string $class)
    {
        return $class::make('newPayroll')->label(__('New payroll'))->icon('heroicon-o-plus')
            ->visible(fn () => static::canCreate())
            ->fillForm(fn () => ['year' => (int) now()->format('Y'), 'month' => (int) now()->format('n'), 'provision' => true])
            ->form([
                Forms\Components\Grid::make(2)->schema([
                    Forms\Components\TextInput::make('year')->label(__('Year'))->required()->numeric()->integer()->minValue(2000)->maxValue(2100),
                    Forms\Components\Select::make('month')->label(__('Month'))->required()->options(fn () => HrUi::months()),
                ]),
                Forms\Components\Select::make('branch_id')->label(__('Branch'))->options(fn () => Options::branches())->placeholder(__('All branches'))
                    ->helperText(__('Leave empty for one payroll for the whole company.')),
                Forms\Components\Toggle::make('provision')->label(__('Include the end-of-service gratuity provision'))
                    ->helperText(__('Brings the provision account up to the gratuity earned by all employees at the month end.')),
            ])
            ->action(function (array $data, $livewire) {
                $run = HrUi::run(fn () => app(PayrollService::class)->generate(\Filament\Facades\Filament::getTenant(), (int) $data['year'], (int) $data['month'],
                    $data['branch_id'] ? (int) $data['branch_id'] : null, auth()->user(), (bool) $data['provision']), __('Payroll prepared'));
                if ($run) {
                    $livewire->redirect(static::getUrl('view', ['record' => $run]), navigate: true);
                }
            });
    }

    public static function getRelations(): array
    {
        return [RelationManagers\LinesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPayrollRuns::route('/'),
            'view' => Pages\ViewPayrollRun::route('/{record}'),
        ];
    }
}
