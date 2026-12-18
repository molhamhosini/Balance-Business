<x-filament-widgets::widget>
    <div class="space-y-3">
        @if ($pending)
            <a href="{{ \App\Filament\Admin\Resources\EmployeeResource::getUrl('index', ['tableFilters' => ['pending_account' => ['isActive' => true], 'status' => ['value' => 'active']]]) }}" wire:navigate
                class="flex items-center gap-2 rounded-xl bg-warning-50 px-4 py-3 text-sm font-medium text-warning-700 ring-1 ring-warning-200 dark:bg-warning-500/10 dark:text-warning-400 dark:ring-warning-500/20">
                <x-filament::icon icon="heroicon-o-check-badge" class="h-5 w-5" />
                {{ __(':n employee accounts await your approval', ['n' => $pending]) }}
            </a>
        @endif
        @if ($rows)
            <div class="flex items-center justify-between">
                <h3 class="text-base font-semibold">{{ __('Documents to renew') }}</h3>
                <a href="{{ \App\Filament\Admin\Pages\Renewals::getUrl() }}" wire:navigate class="text-sm text-primary-600 hover:underline">
                    {{ $more ? __('View all (:n more)', ['n' => $more]) : __('View all') }}
                </a>
            </div>
            @include('filament.components.renewals-table', ['rows' => $rows])
        @endif
    </div>
</x-filament-widgets::widget>
