@php($rows = $getState() ?? [])
@php($bal = fn ($v) => $v === 0 ? '0.00' : \App\Support\Money::format(abs($v)).' '.($v > 0 ? __('Dr') : __('Cr')))
@if (! $rows)
    <p class="text-sm text-gray-500">{{ __('No branches yet. Use "Add branch" above.') }}</p>
@else
    <div class="bb-scroll"><table class="bb-report">
        <thead><tr><th>{{ __('Code') }}</th><th>{{ __('Branch') }}</th><th>{{ __('Address') }}</th><th class="n">{{ __('Balance') }}</th><th></th></tr></thead>
        <tbody>
            @foreach ($rows as $r)
                <tr>
                    <td><a href="{{ $r['url'] }}" wire:navigate>{{ $r['code'] }}</a></td>
                    <td><a href="{{ $r['url'] }}" wire:navigate>{{ $r['name'] }}</a>@unless($r['active']) <span class="text-gray-400">({{ __('Inactive') }})</span>@endunless</td>
                    <td>{{ $r['address'] ?: '—' }}</td>
                    <td class="n">{{ $bal($r['balance']) }}</td>
                    <td><a href="{{ $r['statement'] }}" wire:navigate class="text-primary-600">{{ __('Statement') }}</a></td>
                </tr>
            @endforeach
            <tr class="total"><td colspan="3">{{ __('Total') }}</td><td class="n">{{ $bal(array_sum(array_column($rows, 'balance'))) }}</td><td></td></tr>
        </tbody>
    </table></div>
@endif
