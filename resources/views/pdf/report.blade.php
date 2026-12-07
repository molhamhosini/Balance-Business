@php($rtl = app()->getLocale() === 'ar')
@php($start = $rtl ? 'right' : 'left')
@php($end = $rtl ? 'left' : 'right')
<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<style>
    body { font-family: tajawal; font-size: 9pt; color: #1f2937; }
    table { border-collapse: collapse; }
    .muted { color: #6b7280; }

    /* Header band */
    .head { width: 100%; }
    .head td { vertical-align: middle; border: 0; padding: 0; }
    .co-name { font-size: 14pt; font-weight: bold; color: #111827; }
    .co-line { font-size: 8.5pt; color: #6b7280; }
    .rep { text-align: {{ $end }}; }
    .rep-title { font-size: 16pt; font-weight: bold; color: #0f766e; }
    .rep-sub { font-size: 9pt; color: #374151; }
    .rule { height: 2px; background: #0f766e; margin: 8px 0 12px; }

    /* Section caption (reports with several tables) */
    .caption { font-size: 10.5pt; font-weight: bold; color: #0f5f58; padding: 4px 0; margin: 14px 0 4px; border-bottom: 1px solid #99d1cb; }

    /* Grid */
    .grid { width: 100%; }
    .grid th { background: #0f766e; color: #ffffff; font-weight: bold; font-size: 8.5pt; padding: 6px 7px; text-align: {{ $start }}; }
    .grid th.n { text-align: {{ $end }}; }
    .grid td { padding: 5px 7px; border-bottom: 0.4px solid #e5e7eb; text-align: {{ $start }}; }
    .grid td.n { text-align: {{ $end }}; white-space: nowrap; }
    .grid td.neg { color: #b91c1c; }
    .grid tr.alt td { background: #f9fafb; }
    .grid td.indent { padding-{{ $start }}: 18px; }
    .grid tr.section td { background: #e8f3f2; color: #0f5f58; font-weight: bold; padding-top: 6px; padding-bottom: 6px; border-bottom: 0; }
    .grid tr.sub td { color: #374151; font-weight: bold; background: #f3f4f6; }
    .grid tr.total td { font-weight: bold; border-top: 0.8px solid #0f766e; border-bottom: 0.8px solid #0f766e; background: #f3f7f7; }
    .grid tr.grand td { font-weight: bold; font-size: 10pt; background: #0f766e; color: #ffffff; border: 0; padding-top: 7px; padding-bottom: 7px; }
    .grid tr.grand td.neg { color: #fecaca; }
    .grid tr.gap td { border: 0; padding: 3px; background: #ffffff; }
    .chart-block { page-break-inside: avoid; }
    .chart { margin: 0 0 10px; text-align: center; }
    .empty { padding: 14px; text-align: center; color: #6b7280; border: 0.5px dashed #d1d5db; }

    .foot { width: 100%; font-size: 7.5pt; color: #6b7280; border-top: 0.6px solid #d1d5db; }
    .foot td { padding-top: 4px; border: 0; }
</style>
</head>
<body>
<htmlpagefooter name="foot">
    <table class="foot"><tr>
        <td style="text-align:{{ $start }}">{{ $company }} · {{ $title }}</td>
        <td style="text-align:center">{{ __('Printed on') }} {{ \App\Support\ReportPdf::ltrDates(now()->format('Y-m-d H:i')) }}@if (auth()->user())@php($uname = auth()->user()->displayName())@php($role = \App\Support\InvoiceText::roleLabel(auth()->user(), app()->getLocale())) — {{ $uname }}@if ($role && $role !== $uname) ({{ $role }})@endif @endif</td>
        <td style="text-align:{{ $end }}">{{ __('Page') }} {PAGENO} / {nbpg}</td>
    </tr></table>
</htmlpagefooter>
<sethtmlpagefooter name="foot" value="on" />

@php([$lw, $lh] = \App\Support\ReportPdf::logoSize($logo ?? null, 16, 32))
<table class="head"><tr>
    @if (! empty($logo))<td style="width:{{ $lw + 4 }}mm"><img src="{{ $logo }}" width="{{ $lw }}mm" height="{{ $lh }}mm"></td>@endif
    <td>
        <div class="co-name">{{ $company }}</div>
        @if (! empty($trn))<div class="co-line">{{ __('TRN') }}: {{ $trn }}</div>@endif
        @if (! empty($address))<div class="co-line">{{ $address }}</div>@endif
    </td>
    <td class="rep" style="width:48%">
        <div class="rep-title">{{ $title }}</div>
        @foreach ($subtitle as $line)
            <div class="rep-sub">{{ str_replace(" ", "\u{00A0}", $line) }}</div>
        @endforeach
    </td>
</tr></table>
<div class="rule"></div>

@foreach ($tables as $t)
    @if (! empty($t['title']))<div class="caption">{{ $t['title'] }}</div>@endif
    @if (empty($t['rows']))
        <div class="empty">{{ $t['empty'] ?: __('No data for this period.') }}</div>
    @else
        <table class="grid">
            <thead><tr>
                @foreach ($t['headers'] as $i => $h)
                    <th class="{{ in_array($i, $t['numeric'], true) ? 'n' : '' }}" @if (isset($t['widths'][$i])) style="width:{{ $t['widths'][$i] }}" @endif>{{ $h }}</th>
                @endforeach
            </tr></thead>
            <tbody>
                @php($n = 0)
                @foreach ($t['rows'] as $row)
                    @php($cls = $row['style'] === '' ? (($n++ % 2) ? 'alt' : '') : $row['style'])
                    @if ($row['style'] === 'gap')
                        <tr class="gap"><td colspan="{{ count($t['headers']) }}"></td></tr>
                    @elseif ($row['style'] === 'section' && count(array_filter($row['cells'], fn ($c) => $c['t'] !== '')) === 1)
                        <tr class="section"><td colspan="{{ count($t['headers']) }}">{{ $row['cells'][0]['t'] }}</td></tr>
                    @else
                        <tr class="{{ $cls }}">
                            @foreach ($row['cells'] as $i => $c)
                                <td class="{{ $c['n'] ? 'n' : '' }} {{ $c['neg'] ? 'neg' : '' }} {{ $c['indent'] ? 'indent' : '' }}">{{ $c['t'] }}</td>
                            @endforeach
                        </tr>
                    @endif
                @endforeach
            </tbody>
        </table>
    @endif
@endforeach
@if (! empty($chart['image']))
    <div class="chart-block">
        @if (! empty($chart['title']))<div class="caption">{{ $chart['title'] }}</div>@endif
        <div class="chart"><img src="{{ $chart['image'] }}" style="width:100%"></div>
    </div>
@endif
</body>
</html>
