<?php

namespace App\Livewire;

use App\Services\Chat\ChatService;
use Livewire\Component;

/** Chat icon in the top bar with the unread count (refreshes every 15 seconds). */
class ChatBell extends Component
{
    public string $url = '#';
    public ?int $companyId = null;

    public function mount(): void
    {
        $this->url = \App\Filament\Admin\Pages\Chat::getUrl();
        $this->companyId = \Filament\Facades\Filament::getTenant()?->id;
    }

    public function render()
    {
        $n = auth()->user() ? app(ChatService::class)->unreadTotal(auth()->user(), \App\Models\Company::find($this->companyId)) : 0;

        return view('livewire.chat-bell', ['n' => $n]);
    }
}
