<x-filament-panels::page>
    @php($s = $this->state())
    <div class="bb-chat" wire:poll.4s>
        <aside class="bb-chat-list">
            @if ($s['mentions']->isNotEmpty())
                <div class="bb-chat-mentions">
                    <div class="bb-chat-sep">{{ __('Mentioned you') }}</div>
                    @foreach ($s['mentions'] as $mn)
                        <button type="button" wire:click="openMention({{ $mn->id }})" wire:key="mn-{{ $mn->id }}" class="bb-chat-conv">
                            <x-filament::icon icon="heroicon-o-at-symbol" class="h-5 w-5 shrink-0" />
                            <span class="truncate">{{ \App\Services\Chat\ChatService::documentLabel($mn->note?->notable) }} · {{ $mn->note?->user?->name }}</span>
                            <span class="bb-chat-badge">1</span>
                        </button>
                    @endforeach
                </div>
            @endif
            @foreach ($s['list'] as $c)
                @php($n = $s['unread'][$c->id] ?? 0)
                <button type="button" wire:click="open({{ $c->id }})" wire:key="conv-{{ $c->id }}" class="bb-chat-conv {{ $s['current']?->id === $c->id ? 'active' : '' }}">
                    <x-filament::icon :icon="$c->type === 'company' ? 'heroicon-o-user-group' : 'heroicon-o-user'" class="h-5 w-5 shrink-0" />
                    <span class="truncate">{{ $this->title($c) }}</span>
                    @if ($n)<span class="bb-chat-badge">{{ $n }}</span>@endif
                </button>
            @endforeach
            @if ($s['people']->isNotEmpty())
                <div class="bb-chat-sep">{{ __('New conversation') }}</div>
                @foreach ($s['people'] as $u)
                    <button type="button" wire:click="startWith({{ $u->id }})" wire:key="u-{{ $u->id }}" class="bb-chat-conv muted">
                        <x-filament::icon icon="heroicon-o-plus-circle" class="h-5 w-5 shrink-0" />
                        <span class="truncate">{{ $u->name }}</span>
                    </button>
                @endforeach
            @endif
        </aside>

        <section class="bb-chat-main">
            @if ($s['current'])
                <header class="bb-chat-head">{{ $this->title($s['current']) }}</header>
                <div class="bb-chat-msgs" id="bb-chat-msgs" x-data x-init="$el.scrollTop = $el.scrollHeight"
                     x-on:chat-sent.window="$nextTick(() => $el.scrollTop = $el.scrollHeight)">
                    @if ($s['more'])
                        <div class="text-center"><x-filament::link tag="button" wire:click="loadMore" size="sm">{{ __('Earlier messages') }}</x-filament::link></div>
                    @endif
                    @forelse ($s['messages'] as $m)
                        @php($mine = $m->user_id === $s['me']->id)
                        <div class="bb-chat-row {{ $mine ? 'mine' : '' }}" wire:key="m-{{ $m->id }}">
                            <div class="bb-chat-bubble">
                                @unless ($mine)<div class="bb-chat-author">{{ $m->user?->name }}</div>@endunless
                                @if ($m->body)<div class="bb-chat-text">{{ \App\Services\Chat\ChatService::render($m->body) }}</div>@endif
                                @if ($m->file_path)
                                    @if ($m->isImage())
                                        <a href="{{ route('chat.file', $m) }}" target="_blank"><img src="{{ route('chat.file', $m) }}" alt="{{ $m->file_name }}" class="bb-chat-img"></a>
                                    @else
                                        <a href="{{ route('chat.file', $m) }}" class="bb-chat-file" target="_blank"><x-filament::icon icon="heroicon-o-paper-clip" class="h-4 w-4" /> {{ $m->file_name }}</a>
                                    @endif
                                @endif
                                <div class="bb-chat-time" dir="ltr">{{ $m->created_at->format('Y-m-d H:i') }}
                                    @if ($mine && $s['otherRead'] !== null && $loop->last && $s['otherRead'] >= $m->id) · {{ __('Seen') }}@endif
                                </div>
                            </div>
                        </div>
                    @empty
                        <p class="text-center text-gray-500">{{ __('No messages yet. Say hello!') }}</p>
                    @endforelse
                </div>
                <form wire:submit="send" class="bb-chat-form">
                    <label class="bb-chat-attach" title="{{ __('Attach a file') }}">
                        <x-filament::icon icon="heroicon-o-paper-clip" class="h-5 w-5" />
                        <input type="file" wire:model="upload" class="hidden">
                    </label>
                    <div class="flex-1">
                        <textarea wire:model="body" rows="1" class="bb-chat-input" placeholder="{{ __('Write a message…') }}"
                            x-on:keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); $el.form.requestSubmit(); }"></textarea>
                        <div wire:loading wire:target="upload" class="text-xs text-gray-500">{{ __('Uploading…') }}</div>
                        @if ($upload)<div class="text-xs text-gray-600">📎 {{ $upload->getClientOriginalName() }} <button type="button" wire:click="$set('upload', null)" class="text-danger-600">✕</button></div>@endif
                        @error('upload')<div class="text-xs text-danger-600">{{ $message }}</div>@enderror
                    </div>
                    <x-filament::button type="submit" icon="heroicon-o-paper-airplane" wire:loading.attr="disabled" wire:target="send,upload">{{ __('Send') }}</x-filament::button>
                </form>
            @endif
        </section>
    </div>
</x-filament-panels::page>
