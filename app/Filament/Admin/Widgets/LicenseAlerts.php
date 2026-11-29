<?php

namespace App\Filament\Admin\Widgets;

use App\Filament\Admin\Resources\CustomerResource;
use App\Filament\Admin\Resources\SupplierResource;
use App\Models\Party;
use App\Support\Perm;
use Filament\Facades\Filament;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Dashboard (last): customers and suppliers whose trade license has expired or expires soon. Hidden when there are none. */
class LicenseAlerts extends TableWidget
{
    protected static ?int $sort = 99;
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return auth()->user()->canAny([Perm::INVOICES_VIEW, Perm::PARTIES_MANAGE])
            && Party::where('company_id', Filament::getTenant()?->id)->where('is_active', true)->licenseAlerts()->exists();
    }

    public function table(Table $table): Table
    {
        return $table->heading(__('Trade licenses to renew'))
            ->query(fn () => Party::where('company_id', Filament::getTenant()->id)->where('is_active', true)->licenseAlerts()->orderBy('license_expiry_date'))
            ->paginated([5, 10, 25])->defaultPaginationPageOption(5)
            ->columns([
                Tables\Columns\TextColumn::make('type')->label(__('Type'))->badge()->color('gray')->formatStateUsing(fn ($state) => __(Party::TYPES[$state] ?? $state)),
                Tables\Columns\TextColumn::make('name_ar')->label(__('Name'))->formatStateUsing(fn (Party $record) => $record->label)->weight('bold'),
                Tables\Columns\TextColumn::make('license_number')->label(__('License number')),
                Tables\Columns\TextColumn::make('license_expiry_date')->label(__('Expiry date'))->date('Y-m-d'),
                Tables\Columns\TextColumn::make('license_state')->label(__('Status'))->badge()
                    ->state(fn (Party $record) => $record->licenseStatus() === 'expired'
                        ? __('Expired :n days ago', ['n' => (int) $record->license_expiry_date->diffInDays(now()->startOfDay())])
                        : __('Expires in :n days', ['n' => (int) now()->startOfDay()->diffInDays($record->license_expiry_date)]))
                    ->color(fn (Party $record) => $record->licenseStatus() === 'expired' ? 'danger' : 'warning'),
            ])
            ->recordUrl(fn (Party $record) => ($record->type === 'customer' ? CustomerResource::class : SupplierResource::class)::getUrl('view', ['record' => $record]));
    }
}
