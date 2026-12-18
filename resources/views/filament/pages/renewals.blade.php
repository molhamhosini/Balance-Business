<x-filament-panels::page>
    <div class="flex flex-wrap items-center gap-2">
        <span class="text-sm text-gray-500 dark:text-gray-400">{{ __('Ending within') }}</span>
        @foreach ([30, 60, 90, 180] as $d)
            <x-filament::button size="sm" :color="$days === $d ? 'primary' : 'gray'" wire:click="$set('days', {{ $d }})">{{ __(':n days', ['n' => $d]) }}</x-filament::button>
        @endforeach
    </div>
    @include('filament.components.renewals-table', ['rows' => $this->rows()])
</x-filament-panels::page>
