<?php

namespace App\Filament\Admin\Pages;

/** Purchases by supplier: amount before VAT, VAT and total per party; all parties when none is chosen. */
class PurchasesBySupplier extends InvoicesByParty
{
    protected static ?string $navigationIcon = 'heroicon-o-arrow-trending-down';
    protected static ?int $navigationSort = 14;

    protected static function side(): string { return 'purchase'; }

    public static function getNavigationLabel(): string { return __('Purchases by supplier'); }
    public function getTitle(): string { return __('Purchases by supplier'); }
}
