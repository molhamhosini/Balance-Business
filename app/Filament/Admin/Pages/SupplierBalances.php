<?php

namespace App\Filament\Admin\Pages;

/** Purchases › Supplier balances: what we owe each supplier as of a date. */
class SupplierBalances extends PartyBalancesReport
{
    protected static ?string $navigationIcon = 'heroicon-o-scale';
    protected static ?int $navigationSort = 3;
    protected static ?string $slug = 'supplier-balances';

    protected static function partyType(): string { return 'supplier'; }

    public static function getNavigationGroup(): ?string { return __('Purchases'); }
    public static function getNavigationLabel(): string { return __('Supplier balances'); }
    public function getTitle(): string { return __('Supplier balances'); }
}
