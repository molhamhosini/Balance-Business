<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">
            <div class="flex items-center gap-2">
                {{ __('Status') }}:
                @if ($this->enabled())
                    <x-filament::badge color="success" icon="heroicon-o-shield-check">{{ __('On') }}</x-filament::badge>
                @else
                    <x-filament::badge color="gray">{{ __('Off') }}</x-filament::badge>
                @endif
            </div>
        </x-slot>
        <x-slot name="description">{{ __('After your password, the system asks for a 6-digit code from an app on your phone (Google Authenticator, Microsoft Authenticator or Authy). Someone who steals your password still cannot sign in.') }}</x-slot>

        @if ($recoveryCodes)
            <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 mb-4 dark:bg-amber-950/30 dark:border-amber-700">
                <p class="font-semibold mb-2">{{ __('Recovery codes: save them now, they are shown only once.') }}</p>
                <p class="text-sm text-gray-600 dark:text-gray-300 mb-3">{{ __('Each code signs you in once if you lose your phone. Keep them somewhere safe, away from your phone.') }}</p>
                <div class="grid grid-cols-2 gap-2 font-mono text-sm" dir="ltr">
                    @foreach ($recoveryCodes as $c)<div class="rounded bg-white dark:bg-gray-900 px-2 py-1 text-center">{{ $c }}</div>@endforeach
                </div>
            </div>
        @endif

        @if ($this->enabled())
            <div class="flex flex-wrap gap-3">
                {{ $this->regenerateAction }}
                {{ $this->disableAction }}
            </div>
        @elseif ($this->pendingSecret())
            <div class="flex flex-col gap-4 md:flex-row md:items-start">
                <div class="rounded-xl bg-white p-3 shadow-sm ring-1 ring-gray-200 self-start" style="width:224px">{!! $this->qrSvg() !!}</div>
                <div class="flex-1 space-y-3">
                    <p class="text-sm">1. {{ __('Open the authenticator app and scan this code.') }}</p>
                    <p class="text-sm text-gray-500">{{ __('Cannot scan? Type this key in the app:') }}
                        <span class="font-mono select-all" dir="ltr">{{ trim(chunk_split($this->pendingSecret(), 4, ' ')) }}</span></p>
                    <p class="text-sm">2. {{ __('Enter the 6-digit code the app shows:') }}</p>
                    <div style="max-width:14rem">
                        <x-filament::input.wrapper :valid="! $errors->has('code')">
                            <x-filament::input type="text" wire:model="code" inputmode="numeric" autocomplete="one-time-code" dir="ltr" maxlength="10" wire:keydown.enter="confirm" />
                        </x-filament::input.wrapper>
                        @error('code')<p class="text-sm text-danger-600 mt-1">{{ $message }}</p>@enderror
                    </div>
                    <div class="flex gap-3">
                        <x-filament::button wire:click="confirm">{{ __('Turn on') }}</x-filament::button>
                        <x-filament::button color="gray" wire:click="cancelSetup">{{ __('Cancel') }}</x-filament::button>
                    </div>
                </div>
            </div>
        @else
            <x-filament::button icon="heroicon-o-shield-check" wire:click="start">{{ __('Set up two-step verification') }}</x-filament::button>
        @endif
    </x-filament::section>
</x-filament-panels::page>
