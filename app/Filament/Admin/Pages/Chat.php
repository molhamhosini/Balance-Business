<?php

namespace App\Filament\Admin\Pages;

use App\Models\ChatConversation;
use App\Models\User;
use App\Services\Chat\ChatService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Attributes\Url;
use Livewire\WithFileUploads;

/** Chat between the users of the system: the company room and private conversations (refreshes every few seconds). */
class Chat extends Page
{
    use WithFileUploads;

    protected static ?string $navigationIcon = 'heroicon-o-chat-bubble-left-right';
    protected static ?int $navigationSort = -1;
    protected static string $view = 'filament.pages.chat';

    #[Url(as: 'c')] public ?int $conversation = null;
    public string $body = '';
    public $upload = null;
    public int $limit = 60;
    public ?int $companyId = null;

    public static function getNavigationLabel(): string { return __('Chat'); }
    public function getTitle(): string { return __('Chat'); }

    public static function getNavigationBadge(): ?string
    {
        $n = auth()->user() ? app(ChatService::class)->unreadTotal(auth()->user(), \Filament\Facades\Filament::getTenant()) : 0;

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string { return 'danger'; }

    protected function chat(): ChatService { return app(ChatService::class); }

    public function mount(): void
    {
        $this->companyId = \Filament\Facades\Filament::getTenant()?->id;
        if (! $this->current()) {
            $this->conversation = $this->chat()->companyRoom(\Filament\Facades\Filament::getTenant())->id;
        }
    }

    public function current(): ?ChatConversation
    {
        $c = $this->conversation ? ChatConversation::with(['company', 'userA', 'userB'])->find($this->conversation) : null;

        return $c && $this->chat()->canAccess(auth()->user(), $c) ? $c : null;
    }

    public function open(int $id): void
    {
        $this->conversation = $id;
        $this->limit = 60;
        $this->reset('body', 'upload');
    }

    public function startWith(int $userId): void
    {
        $this->open($this->chat()->direct(auth()->user(), User::findOrFail($userId))->id);
    }

    public function openMention(int $id): void
    {
        $m = \App\Models\RecordNoteMention::with('note')->where('user_id', auth()->id())->findOrFail($id);
        $m->update(['read_at' => now()]);
        $this->redirect($m->note->url ?: static::getUrl(), navigate: true);
    }

    public function loadMore(): void { $this->limit += 60; }

    public function send(): void
    {
        $this->validate(['body' => 'nullable|string|max:5000', 'upload' => 'nullable|file|max:10240']);
        $c = $this->current();
        if (! $c || (trim($this->body) === '' && ! $this->upload)) {
            return;
        }
        $this->chat()->send(auth()->user(), $c, $this->body, $this->upload);
        $this->reset('body', 'upload');
        $this->dispatch('chat-sent');
    }

    public function title(ChatConversation $c): string
    {
        return $c->type === 'company' ? __('Everyone').' · '.$c->company?->name : (string) $c->other(auth()->user())?->name;
    }

    /** Data for the view; marks the open conversation as read. */
    public function state(): array
    {
        $me = auth()->user();
        $list = $this->chat()->conversationsFor($me, \App\Models\Company::find($this->companyId));
        $c = $this->current();
        $messages = collect();
        $more = false;
        $otherRead = null;
        if ($c) {
            $q = $c->messages()->with('user')->orderByDesc('id');
            $messages = $q->limit($this->limit + 1)->get();
            $more = $messages->count() > $this->limit;
            $messages = $messages->take($this->limit)->reverse()->values();
            $this->chat()->markRead($me, $c);
            if ($c->type === 'direct' && ($o = $c->other($me))) {
                $otherRead = $this->chat()->lastReadBy($o, $c);
            }
        }
        $withChat = $list->where('type', 'direct')->map(fn ($x) => $x->other($me)?->id)->filter()->all();

        return [
            'me' => $me, 'list' => $list, 'mentions' => $this->chat()->unreadMentions($me, \App\Models\Company::find($this->companyId)), 'unread' => $this->chat()->unread($me, $list), 'current' => $c,
            'messages' => $messages, 'more' => $more, 'otherRead' => $otherRead,
            'people' => $this->chat()->colleagues($me)->reject(fn ($u) => in_array($u->id, $withChat, true)),
        ];
    }
}
