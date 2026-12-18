{{-- Documents to renew, soonest first. $rows from App\Services\Pro\Renewals::rows(). --}}
<x-filament::section>
    @if (! $rows)
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing to renew in this period.') }}</p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-gray-500 dark:text-gray-400">
                        <th class="py-2 pe-4 text-start font-medium">{{ __('For') }}</th>
                        <th class="py-2 pe-4 text-start font-medium">{{ __('Document') }}</th>
                        <th class="py-2 pe-4 text-start font-medium">{{ __('Number') }}</th>
                        <th class="py-2 pe-4 text-start font-medium">{{ __('Expiry date') }}</th>
                        <th class="py-2 text-start font-medium">{{ __('Status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                    @foreach ($rows as $r)
                        <tr>
                            <td class="py-2 pe-4">
                                <a href="{{ $r['url'] }}" wire:navigate class="font-medium text-primary-600 hover:underline">{{ $r['owner'] }}</a>
                                <div class="text-xs text-gray-500 dark:text-gray-400">{{ $r['group'] }}</div>
                            </td>
                            <td class="py-2 pe-4">{{ $r['document'] }}</td>
                            <td class="py-2 pe-4" dir="ltr" style="text-align:start">{{ $r['number'] ?: '—' }}</td>
                            <td class="py-2 pe-4" dir="ltr" style="text-align:start">{{ $r['expiry']->format('Y-m-d') }}</td>
                            <td class="py-2"><x-filament::badge :color="$r['color']" class="w-fit">{{ $r['state'] }}</x-filament::badge></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-filament::section>
