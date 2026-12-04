<?php

namespace App\Filament\Admin\Pages;

/** Sales › Customer balances: what each customer owes as of a date. */
class CustomerBalances extends PartyBalancesReport
{
    protected static ?string $navigationIcon = 'heroicon-o-scale';
    protected static ?int $navigationSort = 3;
    protected static ?string $slug = 'customer-balances';

    protected static function partyType(): string { return 'customer'; }

    public static function getNavigationGroup(): ?string { return __('Sales'); }
    public static function getNavigationLabel(): string { return __('Customer balances'); }
    public function getTitle(): string { return __('Customer balances'); }
}
