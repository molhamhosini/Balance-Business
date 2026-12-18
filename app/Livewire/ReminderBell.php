<?php

namespace App\Livewire;

use App\Models\UserNote;
use Livewire\Component;

/** Bell in the top bar with the number of the user's reminders that are due (refreshes every minute). */
class ReminderBell extends Component
{
    public string $url = '#';
    public ?int $companyId = null;

    public function mount(): void
    {
        $this->url = \App\Filament\Admin\Resources\UserNoteResource::getUrl('index', ['activeTab' => 'due']);
        $this->companyId = \Filament\Facades\Filament::getTenant()?->id;
    }

    public function render()
    {
        $u = auth()->user();
        $n = $u ? UserNote::dueCount($u, $this->companyId) : 0;
        // Documents to renew (government relations) count too; with no note due the bell opens the renewals page.
        $renew = $u && $this->companyId && $u->can(\App\Support\Perm::PRO_VIEW) ? \App\Services\Pro\Renewals::count($this->companyId) : 0;
        $url = $n === 0 && $renew > 0 ? \App\Filament\Admin\Pages\Renewals::getUrl() : $this->url;

        return view('livewire.reminder-bell', ['n' => $n + $renew, 'href' => $url]);
    }
}
