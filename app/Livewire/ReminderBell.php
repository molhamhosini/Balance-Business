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
        $n = auth()->user() ? UserNote::dueCount(auth()->user(), $this->companyId) : 0;

        return view('livewire.reminder-bell', ['n' => $n]);
    }
}
