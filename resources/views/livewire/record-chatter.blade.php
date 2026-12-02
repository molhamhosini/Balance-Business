<div class="bb-chatter" wire:poll.20s>
    <form wire:submit="send" class="bb-note-form"
          x-data="{ q: null, people: @js($people), pick(n) { const t = $refs.box; const v = t.value; const at = v.slice(0, t.selectionStart).lastIndexOf('@'); const nv = v.slice(0, at) + '@' + n + ' ' + v.slice(t.selectionStart); $wire.set('body', nv, false); t.value = nv; this.q = null; t.focus(); } }">
        <div class="relative flex-1">
            <textarea x-ref="box" wire:model="body" rows="2" class="bb-chat-input" placeholder="{{ __('Write a note… type @ to notify a colleague') }}"
                x-on:input="const m = $el.value.slice(0, $el.selectionStart).match(/@([^\s@]*)$/); q = m ? m[1] : null"
                x-on:keydown.escape="q = null"></textarea>
            <div x-show="q !== null && people.filter(p => p.includes(q)).length" x-cloak class="bb-mention-list">
                <template x-for="p in people.filter(p => p.includes(q)).slice(0, 6)" :key="p">
                    <button type="button" x-on:click="pick(p)" x-text="p"></button>
                </template>
            </div>
            <div wire:loading wire:target="upload" class="text-xs text-gray-500">{{ __('Uploading…') }}</div>
            @if ($upload)<div class="text-xs text-gray-600">📎 {{ $upload->getClientOriginalName() }} <button type="button" wire:click="$set('upload', null)" class="text-danger-600">✕</button></div>@endif
            @error('upload')<div class="text-xs text-danger-600">{{ $message }}</div>@enderror
        </div>
        <label class="bb-chat-attach" title="{{ __('Attach a file') }}">
            <x-filament::icon icon="heroicon-o-paper-clip" class="h-5 w-5" />
            <input type="file" wire:model="upload" class="hidden">
        </label>
        <x-filament::button type="submit" size="sm" icon="heroicon-o-paper-airplane" wire:loading.attr="disabled" wire:target="send,upload">{{ __('Send') }}</x-filament::button>
    </form>

    @forelse ($items as $i)
        <div class="msg {{ $i['kind'] === 'note' ? 'note' : '' }}" wire:key="{{ $i['id'] }}">
            @if ($i['kind'] === 'note')
                @php($n = $i['note'])
                <div class="av">{{ mb_substr($n->user?->name ?? '؟', 0, 1) }}</div>
                <div class="bb-note">
                    <div class="meta">{{ $n->user?->name }} · {{ $n->created_at->format('Y-m-d H:i') }}</div>
                    @if ($n->body)<div class="what">{{ \App\Services\Chat\ChatService::render($n->body, $people->concat([auth()->user()->name])) }}</div>@endif
                    @if ($n->file_path)
                        @if ($n->isImage())
                            <a href="{{ route('note.file', $n) }}" target="_blank"><img src="{{ route('note.file', $n) }}" alt="{{ $n->file_name }}" class="bb-chat-img"></a>
                        @else
                            <a href="{{ route('note.file', $n) }}" target="_blank" class="bb-chat-file"><x-filament::icon icon="heroicon-o-paper-clip" class="h-4 w-4" /> {{ $n->file_name }}</a>
                        @endif
                    @endif
                </div>
            @else
                @php($log = $i['log'])
                <div class="av sys">{{ mb_substr($log->user?->name ?? '؟', 0, 1) }}</div>
                <div>
                    <div class="meta">{{ $log->user?->name ?? __('System') }} · {{ $log->created_at->format('Y-m-d H:i') }}</div>
                    <div class="what">{{ __(\App\Models\AuditLog::ACTIONS[$log->action] ?? $log->action) }}@if($log->reason) — {{ $log->reason }}@endif</div>
                    @if (is_array($log->before) && is_array($log->after))
                        @foreach (collect($log->after)->except(['lines'])->filter(fn ($v, $k) => !is_array($v) && ($log->before[$k] ?? null) != $v) as $k => $v)
                            <div class="chg">{{ __($k) }}: {{ is_array($log->before[$k] ?? null) ? '' : ($log->before[$k] ?? '—') }} ← {{ $v }}</div>
                        @endforeach
                    @endif
                </div>
            @endif
        </div>
    @empty
        <div class="meta">{{ __('No activity yet.') }}</div>
    @endforelse
</div>
