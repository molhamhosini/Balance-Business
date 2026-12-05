@php($lang = \App\Support\InvoiceText::lang($lang ?? request('lang')))
@php($t = \App\Support\InvoiceText::labels($lang))
@php($m = fn ($v) => \App\Support\Money::format($v))
@php($c = $inv->company)
@php($p = $inv->party)
@php($title = \App\Support\InvoiceText::title($inv, $lang))
@php($num = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ','), '0'), '.'))
<!doctype html>
<html lang="{{ $lang }}" dir="{{ $lang === 'en' ? 'ltr' : 'rtl' }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $inv->display_number }}</title>
<style>
:root{--brand:#0f766e;--brand-soft:#e6f2f1;--line:#d7dee5;--muted:#5b6b7b;--ink:#111827}
*{box-sizing:border-box}
html,body{margin:0;background:#e9edf1;color:var(--ink);font-family:{!! $lang === 'en' ? '"Segoe UI",Arial,' : '' !!}Tahoma,"Segoe UI",Arial,sans-serif;font-size:14px;line-height:1.55}
.toolbar{max-width:210mm;margin:16px auto 0;display:flex;gap:8px;justify-content:flex-start}
.toolbar button{background:var(--brand);color:#fff;border:0;border-radius:6px;padding:8px 18px;font:inherit;font-weight:bold;cursor:pointer}
.page{position:relative;width:210mm;min-height:297mm;margin:12px auto 24px;background:#fff;padding:14mm 14mm 12mm;box-shadow:0 2px 14px rgba(0,0,0,.12);display:flex;flex-direction:column}
.el{direction:ltr;unicode-bidi:isolate;display:inline-block;color:var(--muted);font-size:.9em}
.n{direction:ltr;unicode-bidi:isolate;white-space:nowrap}
.head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px}
.co{display:flex;gap:12px;align-items:center;flex:1;min-width:0;padding-top:14px}
.co > div{min-width:0;flex:1}
.co img{max-height:120px;max-width:240px;object-fit:contain}
.co h1{margin:0 0 2px;font-size:19px;white-space:nowrap;overflow:hidden}
.co .en{font-weight:bold;color:var(--muted);margin-bottom:2px}
.co div{color:var(--muted)}
.doc{min-width:60mm;flex-shrink:0;border:1px solid var(--line);border-radius:8px;overflow:hidden}
.doc .t{background:var(--brand);color:#fff;text-align:center;padding:8px 10px}
.doc .t b{display:block;font-size:19px}
.doc .t span{font-size:11.5px;opacity:.9;letter-spacing:.5px}
.doc table{width:100%;border-collapse:collapse}
.doc td{padding:5px 10px;border-top:1px solid var(--line)}
.doc td:first-child{color:var(--muted);width:48%}
.doc td:last-child{text-align:center;font-weight:bold}
.stamp{margin:10px 0 0;padding:6px;border:2px solid #e11d48;color:#e11d48;font-weight:bold;text-align:center;border-radius:6px}
.parties{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:16px 0 14px}
.box{border:1px solid var(--line);border-radius:8px;padding:10px 12px}
.box h3{margin:0 0 6px;font-size:12.5px;color:var(--brand);letter-spacing:.3px;border-bottom:1px solid var(--brand-soft);padding-bottom:4px}
.box .name{font-weight:bold;font-size:15px}
.box div{margin:1px 0}
.lbl{color:var(--muted)}
table.lines{width:100%;border-collapse:collapse}
table.lines th{background:var(--brand);color:#fff;font-weight:bold;padding:7px 8px;text-align:start;font-size:13px;line-height:1.3}
table.lines td{padding:7px 8px;border-bottom:1px solid var(--line);vertical-align:top}
table.lines tbody tr:nth-child(even) td{background:#f7f9fb}
table.lines .num{text-align:end}
table.lines .c{text-align:center;width:28px;color:var(--muted)}
.bottom{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;margin-top:14px}
.notes{flex:1;color:var(--muted)}
.notes .footer{white-space:pre-line;border:1px dashed var(--line);border-radius:8px;padding:8px 10px;color:var(--ink)}
.totwrap{width:88mm}
.words{margin-top:6px;padding:6px 10px;background:#f3f7f7;border-radius:6px;font-weight:bold;color:#0f5f58;font-size:13.5px}
.totals{width:100%;border:1px solid var(--line);border-radius:8px;overflow:hidden;border-collapse:separate;border-spacing:0}
.totals td{padding:7px 10px;border-bottom:1px solid var(--line);white-space:nowrap}
.totals td:last-child{text-align:end;font-weight:bold}
.totals tr:last-child td{border-bottom:0;background:var(--brand);color:#fff;font-size:16px}
.totals tr:last-child .el,.doc .t .el{color:#e6f2f1}
.rc{margin-top:8px;font-weight:bold}
.spacer{flex:1}
.sign{display:grid;grid-template-columns:1fr 1fr;gap:40px;margin-top:40px}
.sign div{text-align:center;color:var(--muted)}
.sign .sig-space{display:flex;align-items:flex-end;justify-content:center;gap:8px;height:92px;border-bottom:1px solid #9aa7b4;margin-bottom:6px}
.sign .sig-space .cstamp{max-height:90px;max-width:45%}.sign .sig-space .sig{max-height:62px;max-width:50%}
.sign .signer{color:var(--ink,#111)}
.foot{margin-top:18px;padding-top:8px;border-top:2px solid var(--brand);display:flex;justify-content:space-between;color:var(--muted);font-size:11.5px}
@page{size:A4;margin:0}
.wm{position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);width:120mm;max-height:120mm;object-fit:contain;opacity:.07;pointer-events:none;z-index:5;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.signpad{max-width:210mm;margin:0 auto 24px;background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 2px 14px rgba(0,0,0,.08)}
.signpad canvas{display:block;width:100%;max-width:600px;height:auto;aspect-ratio:3/1;border:2px dashed #9aa7b4;border-radius:8px;margin:8px 0;touch-action:none;background:#fafcfc}
.signpad .row{display:flex;gap:8px;flex-wrap:wrap}.signpad input{flex:1;min-width:160px;padding:8px 10px;border:1px solid var(--line);border-radius:6px;font:inherit}
.signpad button{background:var(--brand);color:#fff;border:0;border-radius:6px;padding:8px 18px;font:inherit;font-weight:bold;cursor:pointer}.signpad button.alt{background:#eef2f5;color:var(--ink,#111)}
.signpad .ok{color:#0f5f58;font-weight:bold}.signpad .err{color:#e11d48;margin-bottom:6px}
@media print{
  .signpad{display:none}
  html,body{background:#fff}
  .toolbar{display:none}
  .page{margin:0;box-shadow:none;width:auto;min-height:297mm}
  table.lines th,.doc .t,.totals tr:last-child td,table.lines tbody tr:nth-child(even) td{-webkit-print-color-adjust:exact;print-color-adjust:exact}
  table.lines tr{page-break-inside:avoid}
}
@media screen and (max-width:820px){.page{width:auto;min-height:0;margin:8px;padding:16px;overflow-x:auto}.head,.bottom{flex-direction:column}.co,.doc,.totals,.totwrap{max-width:none;width:100%}.parties{grid-template-columns:1fr}}
</style></head>
<body>
<div class="toolbar"><button onclick="window.print()">{{ $t['print'] }}</button></div>
<div class="page">
  @if($c->logo_path)<img class="wm" src="{{ \App\Support\LogoTrim::url($c->logo_path) }}" alt="">@endif
  <div class="head">
    <div class="co">
      @if($c->logo_path)<img src="{{ \App\Support\LogoTrim::url($c->logo_path) }}" alt="">@endif
      <div>
        @php($coName = \App\Support\InvoiceText::name($c, $lang))
        <h1 class="fit">{{ $coName }}</h1>
        @if($c->address)<div>{{ $c->address }}</div>@endif
        @if($c->phone)<div>{{ $t['tel'] }}: <span class="n">{{ $c->phone }}</span></div>@endif
        @if($c->email)<div><span class="n">{{ $c->email }}</span></div>@endif
        <div>{{ $t['trn'] }}: <b class="n">{{ $c->trn ?: '—' }}</b></div>
      </div>
    </div>
    <div class="doc">
      <div class="t"><b>{{ $title }}</b></div>
      <table>
        <tr><td>{{ $inv->isPurchaseOrder() ? $t['po_no'] : $t['no'] }}</td><td class="n">{{ $inv->display_number }}</td></tr>
        <tr><td>{{ $t['date'] }}</td><td class="n">{{ $inv->date->format('Y-m-d') }}</td></tr>
        @if($inv->kind === 'quotation' && $inv->due_date)<tr><td>{{ $t['valid'] }}</td><td class="n">{{ $inv->due_date->format('Y-m-d') }}</td></tr>
        @elseif($inv->kind === 'purchase_order' && $inv->due_date)<tr><td>{{ $t['delivery'] }}</td><td class="n">{{ $inv->due_date->format('Y-m-d') }}</td></tr>
        @elseif($inv->due_date && $inv->payment === 'credit')<tr><td>{{ $t['due'] }}</td><td class="n">{{ $inv->due_date->format('Y-m-d') }}</td></tr>@endif
        <tr><td>{{ $t['payment'] }}</td><td>{{ $inv->payment === 'cash' ? $t['cash'] : $t['credit'] }}</td></tr>
        @if($inv->original)<tr><td>{{ $t['original'] }}</td><td class="n">{{ $inv->original->number }}</td></tr>@endif
        @if($inv->supplier_invoice_number)<tr><td>{{ $t['supplier_ref'] }}</td><td class="n">{{ $inv->supplier_invoice_number }}</td></tr>@endif
      </table>
    </div>
  </div>
  @if($inv->status === 'cancelled')<div class="stamp">{{ $t['cancelled'] }}</div>@elseif($inv->status === 'draft' && ! $inv->isQuotation())<div class="stamp">{{ $t['draft'] }}</div>@endif

  <div class="parties">
    <div class="box"><h3>{{ $inv->isSale() ? $t['bill_to'] : $t['supplier'] }}</h3>
      <div class="name">{{ \App\Support\InvoiceText::name($p, $lang) }}</div>
      @if($p?->address)<div>{{ $p->address }}</div>@endif
      @if($p?->phone)<div><span class="lbl">{{ $t['tel'] }}:</span> <span class="n">{{ $p->phone }}</span></div>@endif
      <div><span class="lbl">{{ $t['trn'] }}:</span> <b class="n">{{ $p?->trn ?: '—' }}</b></div>
    </div>
    <div class="box"><h3>{{ $t['details'] }}</h3>
      <div><span class="lbl">{{ $t['branch'] }}:</span> {{ \App\Support\InvoiceText::name($inv->branch, $lang) }}</div>
      <div><span class="lbl">{{ $t['currency'] }}:</span> {{ $inv->currency ?: 'AED' }}</div>
      @if($inv->description)<div><span class="lbl">{{ $t['note'] }}:</span> {{ $inv->description }}</div>@endif
    </div>
  </div>

  <table class="lines">
    <thead><tr>
      <th class="c">#</th><th>{{ $t['description'] }}</th><th class="num">{{ $t['qty'] }}</th><th class="num">{{ $t['unit_price'] }}</th>
      <th class="num">{{ $t['net'] }}</th><th class="num">{{ $t['rate'] }}</th><th class="num">{{ $t['vat'] }}</th><th class="num">{{ $t['line_total'] }}</th>
    </tr></thead>
    <tbody>
    @foreach ($inv->lines as $i => $l)
      <tr><td class="c">{{ $i + 1 }}</td><td>{{ \App\Support\InvoiceText::lineDescription($l, $lang) }}</td>
        <td class="num"><span class="n">{{ $num($l->quantity) }}</span> {{ \App\Support\InvoiceText::unit($l->unit, $lang) }}</td>
        <td class="num"><span class="n">{{ $num($l->unit_price) }}</span></td>
        <td class="num"><span class="n">{{ $m($l->net) }}</span></td>
        <td class="num"><span class="n">{{ $l->taxCode ? ($l->taxCode->type === 'standard' || $l->taxCode->type === 'reverse_charge' ? $num($l->taxCode->rate).'%' : $l->taxCode->code) : '—' }}</span></td>
        <td class="num"><span class="n">{{ $m($l->tax) }}</span></td>
        <td class="num"><b class="n">{{ $m($l->total) }}</b></td></tr>
    @endforeach
    </tbody>
  </table>

  <div class="bottom">
    <div class="notes">
      @if($inv->lines->contains(fn ($l) => $l->taxCode?->type === 'reverse_charge'))<div class="rc">{{ $t['reverse'] }}</div>@endif
      @if($c->invoice_footer)<div class="footer">{{ $c->invoice_footer }}</div>@endif
    </div>
    <div class="totwrap">
    <table class="totals">
      <tr><td>{{ $t['subtotal'] }}</td><td class="n">{{ $m($inv->subtotal) }}</td></tr>
      <tr><td>{{ $t['vat_total'] }}</td><td class="n">{{ $m($inv->tax_total) }}</td></tr>
      <tr><td>{{ $t['total'] }}</td><td class="n">{{ $inv->currency ?: 'AED' }} {{ $m($inv->total) }}</td></tr>
    </table>
    <div class="words">{{ \App\Support\AmountInWords::make($inv->total, $inv->currency, $lang) }}</div>
    </div>
  </div>


  @php($sg = \App\Support\InvoiceText::signer($inv, $lang))
  <div class="sign">
    @php($rs = \App\Support\DocImage::dataUri($inv->receiver_signature_path))
    <div><span class="sig-space">@if($rs)<img class="sig" src="{{ $rs }}" alt="">@endif</span>{{ $inv->isSale() ? $t['received_by'] : $t['supplier'] }}@if($inv->receiver_signed_at)<br><b class="signer">{{ $inv->receiver_name }}</b><br><small>{{ $t['signed_on'] }} <span class="n">{{ $inv->receiver_signed_at->format('Y-m-d H:i') }}</span></small>@endif</div>
    <div><span class="sig-space">@if($sg && $sg['stamp'])<img class="cstamp" src="{{ $sg['stamp'] }}" alt="">@endif @if($sg && $sg['signature'])<img class="sig" src="{{ $sg['signature'] }}" alt="">@endif</span>{{ $inv->isSale() ? $t['issued_by'] : $t['approved_by'] }}@if($sg)<br><b class="signer">{{ $sg['name'] }}</b>@if($sg['role']) ({{ $sg['role'] }})@endif @endif</div>
  </div>
  <div class="spacer"></div>
  <div class="foot"><span>{{ \App\Support\InvoiceText::name($c, $lang) }}@if($c->trn) · {{ $t['trn'] }} <span class="n">{{ $c->trn }}</span>@endif</span><span>{{ \App\Support\InvoiceText::printedBy($lang) }}</span></div>
</div>
@if(! empty($signUrl) || session('signed') || session('sign_error'))
<div class="signpad">
  @if(session('signed'))<div class="ok">{{ $t['signed_ok'] }}</div>
  @else
  @if(session('sign_error'))<div class="err">{{ session('sign_error') }}</div>@endif
  @if(! empty($signUrl))
  <form method="post" action="{{ $signUrl }}" onsubmit="return padSubmit(this)">
    @csrf
    <b>{{ $t['sign_here'] }}</b>
    <canvas id="pad" width="600" height="200"></canvas>
    <input type="hidden" name="signature">
    <div class="row"><input name="name" required maxlength="120" placeholder="{{ $t['your_name'] }}">
      <button type="button" class="alt" onclick="padClear()">{{ $t['clear'] }}</button><button type="submit">{{ $t['sign'] }}</button></div>
  </form>
  @endif
  @endif
</div>
<script>
var pad=document.getElementById('pad'),ctx=pad&&pad.getContext('2d'),drawing=false,inked=false;
function pos(e){var r=pad.getBoundingClientRect();return [(e.clientX-r.left)*pad.width/r.width,(e.clientY-r.top)*pad.height/r.height];}
if(pad){ctx.lineWidth=3;ctx.lineCap='round';ctx.strokeStyle='#123';
pad.addEventListener('pointerdown',function(e){drawing=true;inked=true;var p=pos(e);ctx.beginPath();ctx.moveTo(p[0],p[1]);pad.setPointerCapture(e.pointerId);e.preventDefault();});
pad.addEventListener('pointermove',function(e){if(!drawing)return;var p=pos(e);ctx.lineTo(p[0],p[1]);ctx.stroke();e.preventDefault();});
['pointerup','pointercancel'].forEach(function(t){pad.addEventListener(t,function(){drawing=false;});});}
function padClear(){ctx.clearRect(0,0,pad.width,pad.height);inked=false;}
function padSubmit(f){if(!inked){pad.style.borderColor='#e11d48';return false;}f.signature.value=pad.toDataURL('image/png');return true;}
</script>
@endif
<script>
// shrink the company name until it fits on one line (long names, narrow pages)
function fitNames(){document.querySelectorAll('h1.fit').forEach(function(h){h.style.fontSize='';var s=parseFloat(getComputedStyle(h).fontSize);while(h.scrollWidth>h.clientWidth+1&&s>11){s-=0.5;h.style.fontSize=s+'px';}});}
fitNames();window.addEventListener('resize',fitNames);window.addEventListener('beforeprint',fitNames);
</script>
</body></html>
