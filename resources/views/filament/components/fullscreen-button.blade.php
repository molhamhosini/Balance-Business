{{-- Full screen on / off for the whole app (browser Fullscreen API; hidden where the browser has none). --}}
<button type="button" class="bb-chat-top" x-cloak
    x-data="{ fs: !! document.fullscreenElement, ok: !! document.documentElement.requestFullscreen }"
    x-show="ok"
    x-on:fullscreenchange.window="fs = !! document.fullscreenElement"
    x-on:click="fs ? document.exitFullscreen() : document.documentElement.requestFullscreen().catch(() => {})"
    x-bind:title="fs ? @js(__('Exit full screen')) : @js(__('Full screen'))"
    x-bind:aria-label="fs ? @js(__('Exit full screen')) : @js(__('Full screen'))">
    <x-filament::icon icon="heroicon-o-arrows-pointing-out" class="h-6 w-6" x-show="! fs" />
    <x-filament::icon icon="heroicon-o-arrows-pointing-in" class="h-6 w-6" x-show="fs" />
</button>
