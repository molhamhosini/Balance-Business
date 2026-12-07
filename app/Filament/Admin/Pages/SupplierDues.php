<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Resources\PurchaseInvoiceResource;
use App\Services\Accounting\ControlReports;
use App\Support\Perm;

/** Purchases › Expected supplier dues: open bills by due date, to plan cash and payments. */
class SupplierDues extends TableReport
{
    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';
    protected static ?int $navigationSort = 4;
    protected static ?string $slug = 'supplier-dues';
    protected static bool $costCenterFilter = false;
    protected static ?string $reportPermission = Perm::INVOICES_VIEW;

    public static function getNavigationGroup(): ?string { return __('Purchases'); }
    public static function getNavigationLabel(): string { return __('Expected supplier dues'); }
    public function getTitle(): string { return __('Expected supplier dues'); }

    public function mount(): void
    {
        $this->from ??= now()->toDateString();
        $this->to ??= now()->addDays(30)->toDateString();
        parent::mount();
    }

    public function intro(): ?string
    {
        return e(__('Open credit bills due up to the end date. Bills already past due on the start date are listed first as overdue. A bill without a due date is due on its date.'));
    }

    public function tables(): array
    {
        $d = app(ControlReports::class)->supplierDues($this->company(), $this->from, $this->to, $this->branchId());
        $weeks = [];
        foreach ($d['weeks'] as $k => $w) {
            $weeks[] = ['cells' => [$k === 'overdue' ? __('Overdue') : __('Week of').' '.$k, ['t' => (string) $w['count'], 'n' => true], $w['amount']], 'class' => $k === 'overdue' ? 'head' : ''];
        }
        $weeks[] = ['class' => 'total', 'cells' => [__('Total'), '', $d['total']]];
        $rows = array_map(fn ($r) => ['cells' => [
            ['t' => $r['due'], 'cls' => $r['days'] < 0 ? 'bb-bad' : ''], $r['days'] < 0 ? __('Overdue').' '.abs($r['days']).' '.__('days') : ($r['days'] === 0 ? __('Today') : __('In').' '.$r['days'].' '.__('days')),
            ['t' => $r['invoice']->party->code.' · '.$r['invoice']->party->name, 'url' => PartyStatement::getUrl(['party' => $r['invoice']->party_id])],
            ['t' => $r['invoice']->number, 'url' => PurchaseInvoiceResource::getUrl('view', ['record' => $r['invoice']])],
            $r['invoice']->supplier_invoice_number ?? '', $r['open'],
        ]], $d['rows']);

        return [
            ['title' => __('By week'), 'headers' => [__('Due'), __('Bills'), __('Amount')], 'numeric' => [1, 2], 'rows' => $weeks],
            ['title' => __('Bills'), 'headers' => [__('Due date'), __('When'), __('Supplier'), __('Bill'), __('Supplier invoice no.'), __('Open amount')], 'numeric' => [5],
                'rows' => $rows, 'empty' => __('No supplier bills due in this period.')],
        ];
    }

    public function chartData(): ?array
    {
        $w = app(ControlReports::class)->supplierDues($this->company(), $this->from, $this->to, $this->branchId())['weeks'];
        if (! $w) {
            return null;
        }

        return ['type' => 'bar', 'title' => __('Supplier dues by week'), 'labels' => array_map(fn ($k) => $k === 'overdue' ? __('Overdue') : __('Week of').' '.$k, array_keys($w)),
            'series' => [['label' => __('Amount'), 'data' => array_map(fn ($x) => $x['amount'] / 100, array_values($w))]]];
    }
}
