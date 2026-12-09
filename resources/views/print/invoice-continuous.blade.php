{{-- Invoice on pre-printed continuous paper (9.5 x 11 in). mode: form (for the print shop), data (dot matrix), preview (both). --}}
@php($F = \App\Support\ContinuousForm::class)
@php($mode = in_array($mode ?? null, ['form', 'data', 'preview'], true) ? $mode : 'data')
@php($lang = \App\Support\InvoiceText::lang($lang ?? request('lang')))
@php($t = \App\Support\InvoiceText::labels($lang))
@php($ar = \App\Support\InvoiceText::labels('ar'))
@php($en = \App\Support\InvoiceText::labels('en'))
@php($c = $company)
@php($m = fn ($v) => \App\Support\Money::format($v))
@php($num = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ','), '0'), '.'))
@php($pos = fn ($top, $x, $w, $h = null) => 'top:'.$top.'mm;inset-inline-start:'.$x.'mm;width:'.$w.'mm'.($h ? ';height:'.$h.'mm' : ''))
@php($endX = fn ($w) => $F::WIDTH - $F::MARGIN - $w)
@php($cols = $F::columns())
@php($showForm = $mode !== 'data')
@php($showData = $mode !== 'form' && $inv)
@php($sheets = $inv ? $F::sheets($inv->lines) : [collect()])
{{-- the form always reads left to right: English headings, Arabic under them --}}
@php($lbl = fn ($k) => '<b>'.e($en[$k]).'</b><i>'.e($ar[$k]).'</i>')
<!doctype html>
<html lang="{{ $lang }}" dir="ltr">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $inv?->display_number ?? __('Continuous invoice form') }}</title>
<style>
:root{--brand:#0f766e;--soft:#e6f2f1;--line:#0f766e;--dx:0;--dy:0}
*{box-sizing:border-box}
html,body{margin:0;background:#e9edf1;font-family:Tahoma,"Segoe UI",Arial,sans-serif;color:#111}
.toolbar{width:{{ $F::WIDTH }}mm;margin:14px auto 0;display:flex;flex-wrap:wrap;gap:8px;align-items:center;font-size:13px}
.toolbar a,.toolbar button{background:#fff;border:1px solid #cbd5e1;border-radius:6px;padding:6px 12px;color:#111;text-decoration:none;font:inherit;cursor:pointer}
.toolbar a.on,.toolbar button.main{background:var(--brand);border-color:var(--brand);color:#fff;font-weight:bold}
.toolbar label{display:flex;gap:4px;align-items:center}.toolbar input{width:58px;padding:5px;border:1px solid #cbd5e1;border-radius:6px;font:inherit}
.toolbar .hint{flex-basis:100%;color:#475569}
.sheet{position:relative;width:{{ $F::WIDTH }}mm;height:{{ $F::HEIGHT }}mm;margin:12px auto 24px;background:#fff;overflow:hidden;box-shadow:0 2px 14px rgba(0,0,0,.12);page-break-after:always}
.sheet:last-child{page-break-after:auto}
.layer{position:absolute;inset:0}
.data{transform:translate(calc(var(--dx) * 1mm),calc(var(--dy) * 1mm))}
.a{position:absolute;overflow:hidden}
/* pre-printed form */
.form .strip{position:absolute;top:0;bottom:0;width:12.7mm;background:repeating-linear-gradient(to bottom,transparent 0 4.35mm,#cbd5e1 4.35mm 8.35mm,transparent 8.35mm 12.7mm);background-size:4mm 12.7mm;background-repeat:repeat-y;background-position:center}
.form .strip.s{inset-inline-start:0}.form .strip.e{inset-inline-end:0}
.form .box{border:.35mm solid var(--line);border-radius:2mm}
.form .band{background:var(--brand);color:#fff;text-align:center;font-weight:bold;display:flex;align-items:center;justify-content:center;gap:3mm;font-size:4mm}
.form .band i{font-style:normal;font-weight:normal;font-size:2.8mm;opacity:.9}
.form .l{font-size:2.9mm;color:#0f5f58;line-height:1.15;display:flex;flex-direction:column;padding:0 1.5mm}
.form .l b{font-weight:bold}.form .l i{font-style:normal;color:#5b6b7b;font-size:2.3mm}
.form .titlebox{background:var(--soft);border-bottom:.5mm solid var(--brand);border-radius:2mm 2mm 0 0}
.form .rule{border-top:.2mm solid #9fc9c4}
.form .co{display:flex;gap:4mm;align-items:center}
.form .co img{max-height:30mm;max-width:40mm;object-fit:contain}
.form .co h1{margin:0;font-size:5.2mm;color:var(--brand)}.form .co .en{font-size:3.2mm;white-space:nowrap;font-weight:bold;color:#334155;unicode-bidi:isolate}
.form .co h1.h-en{font-size:3.8mm;white-space:nowrap}.form .co .en.ar{font-size:4.2mm;color:var(--brand);text-align:left}
.form .co div div{font-size:3.1mm;color:#475569;line-height:1.35}
.form .co div div b{color:#111}
.form .th{background:var(--brand);color:#fff;font-size:2.6mm;line-height:1.1;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center}
.form .th i{font-style:normal;font-size:2.1mm;opacity:.9}
.form .vline{position:absolute;border-inline-start:.2mm solid #9fc9c4}
.form .zebra{background:var(--soft)}
/* watermark: the logo in one soft brand tone, blended into the rows so the stripes and lines stay clean */
.form .wm{display:flex;align-items:center;justify-content:center;pointer-events:none}
.form .wm img{max-width:100%;max-height:100%;object-fit:contain;filter:grayscale(1) sepia(1) hue-rotate(125deg) saturate(1.6) contrast(.9);mix-blend-mode:multiply;opacity:.09}
.form .foot{font-size:2.6mm;color:#475569;text-align:center;white-space:pre-line}
.form .sig{border-bottom:.3mm solid #64748b}
/* data */
.data .v{font-size:3.5mm;font-weight:bold;white-space:nowrap;line-height:1.2}
.data .n{direction:ltr;unicode-bidi:isolate;display:inline-block}
.data .r{text-align:end}.data .cen{text-align:center}
.data .desc{font-size:3.1mm}
.data .wrap{white-space:normal;font-size:3.2mm}
.data .big{font-size:4.2mm}
@page{size:{{ $F::WIDTH }}mm {{ $F::HEIGHT }}mm;margin:0}
@media print{
  html,body{background:#fff}.toolbar{display:none}
  .sheet{margin:0;box-shadow:none;height:{{ $F::HEIGHT - 0.6 }}mm}
  @if($mode === 'data').sheet{background:transparent}@endif
  .form *{-webkit-print-color-adjust:exact;print-color-adjust:exact}
}
</style></head>
<body>
@if($inv)
<div class="toolbar" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
  <a href="{{ request()->fullUrlWithQuery(['mode' => 'data']) }}" class="{{ $mode === 'data' ? 'on' : '' }}">{{ __('Data only (for the printer)') }}</a>
  <a href="{{ request()->fullUrlWithQuery(['mode' => 'preview']) }}" class="{{ $mode === 'preview' ? 'on' : '' }}">{{ __('Preview on the form') }}</a>
  <label>{{ __('Shift right') }} <input type="number" step="0.5" id="dx" value="0"> mm</label>
  <label>{{ __('Shift down') }} <input type="number" step="0.5" id="dy" value="0"> mm</label>
  <button class="main" onclick="window.print()">{{ $t['print'] }}</button>
  <div class="hint">{{ __('If the text is off its boxes, shift it here (negative values move left / up). The shift is remembered on this computer.') }}</div>
</div>
@else
<div class="toolbar" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}"><button class="main" onclick="window.print()">{{ $t['print'] }}</button>
  <div class="hint">{{ __('Print or save as PDF and send it to the print shop: 3-part carbonless continuous paper, 9.5 x 11 in, with tractor holes. The data is printed on it by the dot matrix printer.') }}</div></div>
@endif

@foreach ($sheets as $si => $rows)
@php($last = $si === count($sheets) - 1)
<div class="sheet">
  @if($showForm)
  <div class="layer form">
    <div class="strip s"></div><div class="strip e"></div>
    {{-- company --}}
    <div class="a co" style="{{ $pos(10, $F::MARGIN, 137, 36) }}">
      @if($c->logo_path)<img src="{{ \App\Support\LogoTrim::url($c->logo_path) }}" alt="">@endif
      <div>
        {{-- English name first, Arabic under it --}}
        @if($c->name_en)<h1 dir="ltr" class="h-en">{{ $c->name_en }}</h1><div class="en ar" dir="rtl">{{ $c->name }}</div>@else<h1 dir="rtl">{{ $c->name }}</h1>@endif
        @if($c->address)<div>{{ $c->address }}</div>@endif
        @if($c->phone)<div>{{ $en['tel'] }}: <span dir="ltr">{{ $c->phone }}</span></div>@endif
        @if($c->email)<div><span dir="ltr">{{ $c->email }}</span></div>@endif
        <div>{{ $en['trn'] }}: <b dir="ltr">{{ $c->trn ?: '—' }}</b></div>
      </div>
    </div>
    {{-- document box --}}
    <div class="a box" style="{{ $pos(10, $endX(72), 72, 36) }}"></div>
    {{-- the title is printed with the data (tax invoice, simplified, invoice, credit note…): a light band so it reads on it --}}
    <div class="a titlebox" style="{{ $pos(10, $endX(72), 72, 8) }}"></div>
    @foreach (['no', 'date', 'payment', 'due'] as $i => $k)
      <div class="a l" style="{{ $pos(19 + $i * 7, $endX(72), 26, 6.5) }}">{!! $lbl($k) !!}</div>
      @if($i)<div class="a rule" style="{{ $pos(18.5 + $i * 7, $endX(72), 72) }}"></div>@endif
    @endforeach
    {{-- customer --}}
    <div class="a box" style="{{ $pos(50, $F::MARGIN, $F::inner(), 32) }}"></div>
    <div class="a band" style="{{ $pos(50, $F::MARGIN, $F::inner(), 6.5) }};border-radius:2mm 2mm 0 0;justify-content:flex-start;padding:0 3mm">{{ $en['bill_to'] }} <i>{{ $ar['bill_to'] }}</i></div>
    <div class="a l" style="{{ $pos(57, $F::MARGIN, 22, 6) }}"><b>Name</b><i>الاسم</i></div>
    <div class="a l" style="{{ $pos(63, $F::MARGIN, 22, 6) }}"><b>Address</b><i>العنوان</i></div>
    <div class="a l" style="{{ $pos(69, $F::MARGIN, 22, 6) }}">{!! $lbl('tel') !!}</div>
    <div class="a l" style="{{ $pos(75, $F::MARGIN, 22, 6) }}">{!! $lbl('trn') !!}</div>
    <div class="a l" style="{{ $pos(57, $F::MARGIN + 150, 18, 6) }}">{!! $lbl('branch') !!}</div>
    <div class="a l" style="{{ $pos(63, $F::MARGIN + 150, 18, 6) }}">{!! $lbl('note') !!}</div>
    {{-- items --}}
    @foreach ($cols as $k => $col)
      <div class="a th" style="{{ $pos($F::TABLE_TOP, $col['x'], $col['w'], $F::HEAD_H) }}">@if($k === 'no')#@else<span>{{ $en[$k] }}</span><i>{{ $ar[$k] }}</i>@endif</div>
    @endforeach
    @for ($r = 0; $r < $F::ROWS; $r++)
      @if($r % 2)<div class="a zebra" style="{{ $pos($F::rowTop($r), $F::MARGIN, $F::inner(), $F::ROW_H) }}"></div>@endif
    @endfor
    {{-- faint logo watermark in the middle of the item rows, under the column lines --}}
    @if($c->logo_path)<div class="a wm" style="{{ $pos($F::rowTop(2), $F::WIDTH / 2 - 50, 100, $F::ROW_H * ($F::ROWS - 4)) }}"><img src="{{ \App\Support\LogoTrim::url($c->logo_path) }}" alt=""></div>@endif
    @foreach ($cols as $k => $col)
      @if($k !== 'no')<div class="vline" style="top:{{ $F::TABLE_TOP + $F::HEAD_H }}mm;height:{{ $F::ROWS * $F::ROW_H }}mm;inset-inline-start:{{ $col['x'] }}mm"></div>@endif
    @endforeach
    <div class="a box" style="{{ $pos($F::TABLE_TOP, $F::MARGIN, $F::inner(), $F::HEAD_H + $F::ROWS * $F::ROW_H) }};border-radius:2mm"></div>
    {{-- amount in words + totals --}}
    <div class="a box" style="{{ $pos(202, $F::MARGIN, 128, 24) }}"></div>
    <div class="a l" style="{{ $pos(203.5, $F::MARGIN + 1, 40, 6) }}"><b>Amount in words</b><i>المبلغ كتابةً</i></div>
    <div class="a box" style="{{ $pos(202, $endX(82), 82, 24) }}"></div>
    @foreach (['subtotal', 'vat_total', 'total'] as $i => $k)
      @if($k === 'total')<div class="a band" style="{{ $pos(202 + $i * 8, $endX(82), 82, 8) }};border-radius:0 0 2mm 2mm;opacity:.12"></div>@endif
      <div class="a l" style="{{ $pos(203 + $i * 8, $endX(82), 40, 7) }}">{!! $lbl($k) !!}</div>
      @if($i)<div class="a rule" style="{{ $pos(202 + $i * 8, $endX(82), 82) }}"></div>@endif
    @endforeach
    {{-- signatures --}}
    <div class="a sig" style="{{ $pos(232, $F::MARGIN + 8, 70, 20) }}"></div>
    <div class="a l" style="{{ $pos(253, $F::MARGIN + 8, 70, 7) }};align-items:center">{!! $lbl('received_by') !!}</div>
    <div class="a sig" style="{{ $pos(232, $endX(78), 70, 20) }}"></div>
    <div class="a l" style="{{ $pos(253, $endX(78), 70, 7) }};align-items:center">{!! $lbl('issued_by') !!}</div>
    <div class="a foot" style="{{ $pos(263, $F::MARGIN, $F::inner(), 12) }}">{{ $c->invoice_footer }}</div>
  </div>
  @endif

  @if($showData)
  @php($p = $inv->party)
  {{-- delivery order (no taxable line): before-VAT and VAT values stay empty --}}
  @php($taxable = \App\Support\InvoiceText::taxable($inv))
  <div class="layer data">
    <div class="a v cen big" style="{{ $pos(11.5, $endX(72), 72) }}">{{ \App\Support\InvoiceText::title($inv, $lang) }}</div>
    <div class="a v cen" style="{{ $pos(19.5, $endX(72) + 26, 46) }}"><span class="n">{{ $inv->display_number }}@if(count($sheets) > 1) ({{ $si + 1 }}/{{ count($sheets) }})@endif</span></div>
    <div class="a v cen" style="{{ $pos(26.5, $endX(72) + 26, 46) }}"><span class="n">{{ $inv->date->format('Y-m-d') }}</span></div>
    <div class="a v cen" style="{{ $pos(33.5, $endX(72) + 26, 46) }}">{{ $inv->payment === 'cash' ? $t['cash'] : $t['credit'] }}</div>
    <div class="a v cen" style="{{ $pos(40.5, $endX(72) + 26, 46) }}"><span class="n">{{ $inv->payment === 'credit' ? $inv->due_date?->format('Y-m-d') : '' }}</span></div>

    <div class="a v" style="{{ $pos(57.8, $F::MARGIN + 23, 125) }}">{{ \App\Support\InvoiceText::name($p, $lang) }}</div>
    <div class="a v" style="{{ $pos(63.8, $F::MARGIN + 23, 125) }}">{{ $p?->address }}</div>
    <div class="a v" style="{{ $pos(69.8, $F::MARGIN + 23, 125) }}"><span class="n">{{ $p?->phone }}</span></div>
    <div class="a v" style="{{ $pos(75.8, $F::MARGIN + 23, 125) }}"><span class="n">{{ $p?->trn ?: '—' }}</span></div>
    <div class="a v" style="{{ $pos(57.8, $F::MARGIN + 169, 44) }}">{{ \App\Support\InvoiceText::name($inv->branch, $lang) }}</div>
    <div class="a v" style="{{ $pos(63.8, $F::MARGIN + 169, 44) }}">{{ $inv->description }}</div>

    @foreach ($rows as $ri => $l)
      @php($top = $F::rowTop($ri) + 1.4)
      @php($rate = $l->taxCode ? (in_array($l->taxCode->type, ['standard', 'reverse_charge'], true) ? $num($l->taxCode->rate).'%' : $l->taxCode->code) : '')
      @php($cells = ['no' => $si * $F::ROWS + $ri + 1, 'description' => \App\Support\InvoiceText::lineDescriptionBoth($l),
          'qty' => $num($l->quantity).' '.\App\Support\InvoiceText::unit($l->unit, $lang), 'unit_price' => $num($l->unit_price),
          'net' => $taxable ? $m($l->net) : '', 'rate' => $taxable ? $rate : '', 'vat' => $taxable ? $m($l->tax) : '', 'line_total' => $m($l->total)])
      @foreach ($cols as $k => $col)
        <div class="a v {{ $k === 'description' ? 'desc' : ($k === 'no' || $k === 'rate' ? 'cen' : 'r') }}" style="{{ $pos($top, $col['x'] + 1, $col['w'] - 2) }}">@if($k === 'description'){{ $cells[$k] }}@else<span class="n">{{ $cells[$k] }}</span>@endif</div>
      @endforeach
    @endforeach

    @if($last)
      <div class="a v wrap" style="{{ $pos(210, $F::MARGIN + 3, 122, 15) }}">{{ \App\Support\AmountInWords::make($inv->total, $inv->currency, $lang) }}</div>
      <div class="a v r" style="{{ $pos(204.5, $endX(82) + 40, 40) }}"><span class="n">{{ $taxable ? $m($inv->subtotal) : '' }}</span></div>
      <div class="a v r" style="{{ $pos(212.5, $endX(82) + 40, 40) }}"><span class="n">{{ $taxable ? $m($inv->tax_total) : '' }}</span></div>
      <div class="a v r big" style="{{ $pos(220, $endX(82) + 40, 40) }}"><span class="n">{{ $m($inv->total) }}</span></div>
      @php($sg = \App\Support\InvoiceText::signer($inv, $lang))
      @if($sg)<div class="a v cen" style="{{ $pos(247, $endX(78), 70) }}">{{ $sg['name'] }}</div>@endif
    @else
      <div class="a v cen big" style="{{ $pos(212, $endX(82), 82) }}">{{ $lang === 'en' ? 'Continued…' : 'يتبع…' }}</div>
    @endif
  </div>
  @endif
</div>
@endforeach

@if($inv)
<script>
(function(){var k='bb-cont-shift',s={dx:0,dy:0};try{s=Object.assign(s,JSON.parse(localStorage.getItem(k)||'{}'));}catch(e){}
var root=document.documentElement,dx=document.getElementById('dx'),dy=document.getElementById('dy');
function apply(){root.style.setProperty('--dx',parseFloat(dx.value)||0);root.style.setProperty('--dy',parseFloat(dy.value)||0);try{localStorage.setItem(k,JSON.stringify({dx:dx.value,dy:dy.value}));}catch(e){}}
dx.value=s.dx;dy.value=s.dy;apply();dx.addEventListener('input',apply);dy.addEventListener('input',apply);})();
</script>
@endif
</body></html>
