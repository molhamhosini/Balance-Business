@php($d = $getState())
<div class="flex flex-col gap-3">
    <div class="flex flex-wrap items-center gap-4 text-sm">
        <a href="{{ $d['url'] }}" target="_blank" rel="noopener" class="inline-flex items-center gap-1 font-semibold text-primary-600 hover:underline">
            <x-filament::icon icon="heroicon-o-arrow-top-right-on-square" class="h-4 w-4" />{{ __('Open the receipt') }}
        </a>
        @if($d['source'])
            <span class="text-gray-500">{{ __('From the transaction') }}:
                @if($d['source_url'])<a href="{{ $d['source_url'] }}" class="text-primary-600 hover:underline">{{ $d['source'] }}</a>@else{{ $d['source'] }}@endif
            </span>
        @endif
    </div>
    @if($d['image'])
        <a href="{{ $d['url'] }}" target="_blank" rel="noopener"><img src="{{ $d['url'] }}" alt="{{ __('Attached payment receipt') }}" class="max-h-96 max-w-full rounded-lg border border-gray-200 dark:border-white/10"></a>
    @endif
</div>
