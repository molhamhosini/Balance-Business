<?php

namespace App\Filament\Admin\Pages;

use App\Support\Perm;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

/** Documents to renew: employees, vehicles, company documents and contracts, expired or ending soon. */
class Renewals extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-clock';
    protected static ?int $navigationSort = 5;
    protected static ?string $slug = 'renewals';
    protected static string $view = 'filament.pages.renewals';

    #[Url] public int $days = 30;

    public static function canAccess(): bool { return (bool) auth()->user()?->can(Perm::PRO_VIEW); }
    public static function getNavigationGroup(): ?string { return __('Government relations and vehicles'); }
    public static function getNavigationLabel(): string { return __('Renewals'); }
    public function getTitle(): string { return __('Documents to renew'); }

    public static function getNavigationBadge(): ?string
    {
        $n = \App\Services\Pro\Renewals::count(Filament::getTenant()?->id ?? 0);

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string { return 'danger'; }

    public function rows(): array
    {
        return \App\Services\Pro\Renewals::rows(Filament::getTenant()->id, in_array($this->days, [30, 60, 90, 180], true) ? $this->days : 30);
    }
}
