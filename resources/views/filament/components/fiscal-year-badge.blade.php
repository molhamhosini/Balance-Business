@php($tenant = \Filament\Facades\Filament::getTenant())
@php($y = $tenant?->currentFiscalYear())
@if ($y)
    <a href="{{ \App\Filament\Admin\Resources\FiscalYearResource::getUrl('index') }}" wire:navigate
       class="bb-fy {{ $y->isClosed() ? 'closed' : '' }}"
       title="{{ $y->start_date->format('Y-m-d') }} → {{ $y->end_date->format('Y-m-d') }}">
        <x-filament::icon icon="heroicon-o-calendar-days" class="h-4 w-4" />
        {{ __('Fiscal year') }} {{ $y->name }} · {{ $y->isClosed() ? __('Closed') : __('Open') }}
    </a>
@endif
