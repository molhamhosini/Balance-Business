<a href="{{ $url }}" wire:navigate wire:poll.15s.keep-alive class="bb-chat-top" title="{{ __('Chat') }}">
    <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="h-6 w-6" />
    @if ($n)<span class="bb-chat-badge">{{ $n > 99 ? '99+' : $n }}</span>@endif
</a>
