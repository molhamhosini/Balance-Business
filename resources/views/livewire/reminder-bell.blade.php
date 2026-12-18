<a href="{{ $href }}" wire:navigate wire:poll.60s class="bb-chat-top" title="{{ __('Notes and reminders') }}">
    <x-filament::icon icon="heroicon-o-bell" class="h-6 w-6" />
    @if ($n)<span class="bb-chat-badge">{{ $n > 99 ? '99+' : $n }}</span>@endif
</a>
