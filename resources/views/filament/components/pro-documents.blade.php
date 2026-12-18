{{-- Official documents of an employee or a vehicle: number, expiry (colored by how soon) and the copy. --}}
@php($rows = $getState() ?? [])
@if (! $rows)
    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No documents recorded yet.') }}</p>
@else
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="text-start text-gray-500 dark:text-gray-400">
                    <th class="py-2 pe-4 text-start font-medium">{{ __('Document') }}</th>
                    <th class="py-2 pe-4 text-start font-medium">{{ __('Number') }}</th>
                    <th class="py-2 pe-4 text-start font-medium">{{ __('Expiry date') }}</th>
                    <th class="py-2 pe-4 text-start font-medium">{{ __('Status') }}</th>
                    <th class="py-2 text-start font-medium">{{ __('File copy') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                @foreach ($rows as $r)
                    <tr>
                        <td class="py-2 pe-4 font-medium">{{ $r['label'] }}</td>
                        <td class="py-2 pe-4" dir="ltr" style="text-align:start">{{ $r['number'] ?: '—' }}</td>
                        <td class="py-2 pe-4" dir="ltr" style="text-align:start">{{ $r['expiry'] ?: '—' }}</td>
                        <td class="py-2 pe-4">
                            @if ($r['state'])<x-filament::badge :color="$r['color']" class="w-fit">{{ $r['state'] }}</x-filament::badge>@else — @endif
                        </td>
                        <td class="py-2">
                            @if ($r['url'])
                                <a href="{{ $r['url'] }}" target="_blank" class="inline-flex items-center gap-1 text-primary-600 hover:underline">
                                    <x-filament::icon icon="heroicon-o-paper-clip" class="h-4 w-4" />{{ __('Open the file') }}
                                </a>
                            @else — @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
