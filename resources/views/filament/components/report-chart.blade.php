{{-- Report chart (Chart.js through Filament's chart component), drawn when "Show chart" is ticked. --}}
@if ($this->chart && $this::hasChart() && ($c = $this->chartData()))
    @php
        // Categorical slots in fixed order (identity follows the series, never its rank).
        $palette = ['#257de0', '#f47230', '#00b894', '#f2a600'];
        $horizontal = (bool) ($c['horizontal'] ?? false);
        $line = ($c['type'] ?? 'bar') === 'line';
        $rtl = app()->getLocale() === 'ar';
        $datasets = array_map(fn ($s, $i) => [
            'label' => $s['label'],
            'data' => array_map(fn ($v) => round((float) $v, 3), $s['data']),
            'backgroundColor' => $palette[$i % 4],
            'borderColor' => $palette[$i % 4],
            'borderWidth' => $line ? 2 : 0,
            'borderRadius' => $line ? 0 : 4,
            'borderSkipped' => 'start',
            'maxBarThickness' => 28,
            'pointRadius' => $line && count($s['data']) <= 40 ? 3 : 0,
            'pointHoverRadius' => 5,
            'tension' => 0,
            'fill' => false,
            'stepped' => $c['stepped'] ?? false,
        ], $c['series'], array_keys($c['series']));
        $height = $horizontal ? max(180, count($c['labels']) * 30 + 60) : 300;
        $key = md5(json_encode([$c, app()->getLocale()]));
        $stacked = (bool) ($c['stacked'] ?? false);
        $valueAxis = $horizontal ? 'x' : 'y';
        $opts = [
            'maintainAspectRatio' => false,
            'animation' => ['duration' => 250],
            'indexAxis' => $horizontal ? 'y' : 'x',
            'interaction' => ['mode' => $line ? 'index' : 'nearest', 'intersect' => false, 'axis' => $horizontal ? 'y' : 'x'],
            'plugins' => [
                'legend' => ['display' => count($datasets) > 1, 'position' => 'top', 'rtl' => $rtl, 'labels' => ['boxWidth' => 12, 'boxHeight' => 12]],
                'tooltip' => ['rtl' => $rtl, 'callbacks' => new stdClass],
            ],
            'scales' => [
                'x' => ['stacked' => $stacked, 'reverse' => $horizontal && $rtl, 'grid' => ['display' => $horizontal], 'ticks' => ['maxRotation' => $line ? 0 : 45, 'autoSkip' => $line]],
                'y' => ['stacked' => $stacked, 'position' => $rtl ? 'right' : 'left', 'grid' => ['display' => ! $horizontal], 'ticks' => new stdClass],
            ],
        ];
        $fmt = ['axis' => $valueAxis, 'digits' => ($c['unit'] ?? 'AED') === 'AED' ? 2 : 0, 'unit' => ($c['unit'] ?? 'AED') ? ' '.__($c['unit'] ?? 'AED') : ''];
    @endphp
    <x-filament::section :heading="$c['title'] ?? __('Chart')" wire:key="bb-chart-{{ $key }}">
        <div class="bb-report-chart" style="height: {{ $height }}px" wire:ignore
            @if (\Filament\Support\Facades\FilamentView::hasSpaMode()) x-load="visible" @else x-load @endif
            x-load-src="{{ \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('chart', 'filament/widgets') }}"
            x-data="chart({
                cachedData: @js(['labels' => array_values($c['labels']), 'datasets' => $datasets]),
                type: '{{ $line ? 'line' : 'bar' }}',
                options: ((o, f) => {
                    o.plugins.tooltip.callbacks.label = (ctx) => ' ' + ctx.dataset.label + ': '
                        + Number(ctx.parsed[f.axis]).toLocaleString('en-US', { minimumFractionDigits: f.digits, maximumFractionDigits: 3 }) + f.unit;
                    o.scales[f.axis].ticks.callback = (v) => Number(v).toLocaleString('en-US', { notation: 'compact' });
                    return o;
                })(@js($opts), @js($fmt)),
            })">
            <canvas x-ref="canvas"></canvas>
            <span x-ref="backgroundColorElement" class="text-gray-100 dark:text-gray-800"></span>
            <span x-ref="borderColorElement" class="text-gray-400"></span>
            <span x-ref="gridColorElement" class="text-gray-200 dark:text-gray-800"></span>
            <span x-ref="textColorElement" class="text-gray-500 dark:text-gray-400"></span>
        </div>
        @if (! empty($c['note']))
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $c['note'] }}</p>
        @endif
    </x-filament::section>
@endif
