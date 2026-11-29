<?php

namespace App\Filament\Admin\Pages;

/** Sales by customer: amount before VAT, VAT and total per party; all parties when none is chosen. */
class SalesByCustomer extends InvoicesByParty
{
    protected static ?string $navigationIcon = 'heroicon-o-arrow-trending-up';
    protected static ?int $navigationSort = 13;

    protected static function side(): string { return 'sale'; }

    public static function getNavigationLabel(): string { return __('Sales by customer'); }
    public function getTitle(): string { return __('Sales by customer'); }
}
