@php
    // every label in Arabic with its English under it (bilingual form)
    $b = fn (string $k, array $r = [], bool $inline = false) => e(__($k, $r, 'ar')).'<span class="'.($inline ? 'eni' : 'en').'">'.e(__($k, $r, 'en')).'</span>';
    use App\Support\Money;
    $c = $a->company; $e = $a->employee;
    $total = Money::toCents((string) $a->amount);
    $n = max(1, (int) $a->installments);
    $each = intdiv($total, $n);
    $start = ($a->first_deduction ?? $a->date->copy()->addMonthNoOverflow())->copy()->startOfMonth();
    $deducted = Money::toCents((string) $a->deducted);
    $rows = [];
    $run = 0;
    for ($i = 0; $i < $n; $i++) {
        $amt = $i === $n - 1 ? $total - $each * ($n - 1) : $each;
        $run += $amt;
        $rows[] = ['month' => $start->copy()->addMonthsNoOverflow($i), 'amount' => $amt, 'done' => $deducted >= $run];
    }
@endphp
<!doctype html>
<html lang="ar" dir="rtl">
<head><meta charset="utf-8"><title>{{ __('Advance request') }} — {{ $e->name }}</title>
<style>
body{font-family:"IBM Plex Sans Arabic",Tahoma,sans-serif;color:#111;margin:20px auto;font-size:12.5px;max-width:780px}
header{display:flex;justify-content:space-between;align-items:flex-end;border-bottom:3px solid #0f766e;padding-bottom:6px;margin-bottom:8px}
h1{margin:0;font-size:17px}h2{margin:0;font-size:17px;color:#0f766e}
h3{margin:9px 0 4px;font-size:13px;color:#0f766e;border-bottom:1px solid #cbd5e1;padding-bottom:3px}
table{width:100%;border-collapse:collapse}td,th{border:1px solid #cbd5e1;padding:3px 7px;text-align:start;vertical-align:top}th{background:#f1f5f9;font-weight:600;width:18%;white-space:nowrap}
.n{font-variant-numeric:tabular-nums}.ltr{direction:ltr;unicode-bidi:isolate}
.sched th,.sched td{text-align:center;width:auto;padding:2px 5px}.sched td.gap{border:0;width:10px;padding:0}.sched .en{text-align:center}
.ack{border:1px solid #0f766e;background:#f0fdfa;border-radius:4px;padding:6px 10px;line-height:1.65;margin-top:6px;font-size:12px}
.sig{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-top:6px;break-inside:avoid;page-break-inside:avoid}.sig>div{border:1px solid #cbd5e1;border-radius:4px;padding:5px 8px;min-height:100px;font-size:12px;display:flex;flex-direction:column}
.sig b{display:block;margin-bottom:4px}.sig .line{margin-top:auto;border-top:1px dotted #64748b;padding-top:3px;color:#64748b;font-size:11px}
.stamp{color:#e11d48;font-weight:700}.ok{color:#047857;font-weight:700}
.en{display:block;font-size:9.5px;color:#475569;font-weight:400;text-align:right;direction:ltr}.eni{font-size:9.5px;color:#475569;font-weight:400;padding-right:5px;direction:ltr;unicode-bidi:isolate}
.meta{border-collapse:collapse;width:auto;margin-top:6px}.meta td{border:0;padding:0 0 0 10px;font-size:12px;vertical-align:baseline}
@page{size:A4;margin:9mm 10mm}
@media print{button{display:none}body{margin:0 auto}}
</style></head>
<body>
<button onclick="window.print()">{!! $b('Print') !!}</button>
<header>
  <div>@if($c->logo_path)<img src="{{ \App\Support\LogoTrim::url($c->logo_path) }}" alt="" style="max-height:58px;max-width:200px;display:block;margin-bottom:4px">@endif<h1>{{ $c->name_ar }}</h1>@if($c->name_en)<div class="ltr" style="font-weight:600">{{ $c->name_en }}</div>@endif</div>
  <div style="text-align:end"><h2>{!! $b('Advance request') !!}</h2>
    <table class="meta">
      <tr><td>{!! $b('No.', [], true) !!}</td><td class="ltr"><b>ADV-{{ str_pad((string) $a->id, 5, '0', STR_PAD_LEFT) }}</b></td></tr>
      <tr><td>{!! $b('Date', [], true) !!}</td><td class="ltr">{{ $a->date->format('Y-m-d') }}</td></tr>
      <tr><td>{!! $b('Status', [], true) !!}</td><td>@if($a->status === 'cancelled')<span class="stamp">{!! $b('Cancelled', [], true) !!}</span>@elseif($a->status === 'paid')<span class="ok">{!! $b('Paid', [], true) !!}</span>@if($a->voucher) · <span class="ltr">{{ $a->voucher->display_number }}</span>@endif @else<span class="stamp">{!! $b('Not paid yet', [], true) !!}</span>@endif</td></tr>
    </table>
  </div>
</header>

<h3>{!! $b('Employee details') !!}</h3>
<table>
  <tr><th>{!! $b('Employee') !!}</th><td>{{ $e->name_ar }}@if($e->name_en) / <span class="ltr">{{ $e->name_en }}</span>@endif</td><th>{!! $b('Code') !!}</th><td class="ltr">{{ $e->code }}</td></tr>
  <tr><th>{!! $b('Job title') !!}</th><td>{{ $e->job_title ?? '—' }}</td><th>{!! $b('Nationality') !!}</th><td>{{ $e->nationality ?? '—' }}</td></tr>
  <tr><th>{!! $b('Hire date') !!}</th><td class="ltr">{{ $e->hire_date?->format('Y-m-d') ?? '—' }}</td><th>{!! $b('Passport') !!}</th><td class="ltr">{{ $e->passport_no ?? '—' }}</td></tr>
</table>

<h3>{!! $b('Advance details') !!}</h3>
<table>
  <tr><th>{!! $b('Amount') !!}</th><td class="n"><b>{{ Money::format($total) }} {{ $c->base_currency }}</b></td><th>{!! $b('Installments (months)') !!}</th><td class="n">{{ $n }} × {{ Money::format($each) }}</td></tr>
  <tr><th>{!! $b('In words') !!}</th><td colspan="3">{{ \App\Support\AmountInWords::make((float) $a->amount, $c->base_currency, 'ar') }}<span class="en">{{ \App\Support\AmountInWords::make((float) $a->amount, $c->base_currency, 'en') }}</span></td></tr>
  <tr><th>{!! $b('Reason') !!}</th><td colspan="3" style="height:24px">{{ $a->reason }}</td></tr>
</table>

<h3>{!! $b('Repayment schedule') !!}</h3>
@php
    // long schedules run side by side so the form stays on one A4 page
    $groups = $n <= 4 ? 1 : ($n <= 12 ? 2 : 3);
    $per = (int) ceil($n / $groups);
@endphp
<table class="sched">
  <tr>@for($g = 0; $g < $groups; $g++)@if($g)<td class="gap"></td>@endif<th>#</th><th>{!! $b('Salary month') !!}</th><th>{!! $b('Installment') !!}</th><th>{!! $b('Deducted') !!}</th>@endfor</tr>
  @for($i = 0; $i < $per; $i++)
    <tr>@for($g = 0; $g < $groups; $g++)@php $k = $g * $per + $i; $r = $rows[$k] ?? null; @endphp @if($g)<td class="gap"></td>@endif
      @if($r)<td>{{ $k + 1 }}</td><td class="ltr">{{ $r['month']->format('Y-m') }}</td><td class="n">{{ Money::format($r['amount']) }}</td><td>{{ $r['done'] ? '✓' : '' }}</td>@else<td></td><td></td><td></td><td></td>@endif
    @endfor</tr>
  @endfor
</table>

<div class="ack">{{ __('I, :e, acknowledge that I received an advance of :a from :c, and I authorise the company to deduct it from my salary in :n monthly installments starting with the salary of :m. If my service ends before it is repaid, the remaining balance is deducted from my end-of-service dues.', ['e' => $e->name_ar, 'a' => Money::format($total).' '.$c->base_currency, 'c' => $c->name_ar, 'n' => $n, 'm' => $start->format('Y-m')], 'ar') }}
  <div dir="ltr" style="text-align:left;border-top:1px dashed #99f6e4;margin-top:8px;padding-top:6px">{{ __('I, :e, acknowledge that I received an advance of :a from :c, and I authorise the company to deduct it from my salary in :n monthly installments starting with the salary of :m. If my service ends before it is repaid, the remaining balance is deducted from my end-of-service dues.', ['e' => $e->name_en ?: $e->name_ar, 'a' => Money::format($total).' '.$c->base_currency, 'c' => $c->name_en ?: $c->name_ar, 'n' => $n, 'm' => $start->format('Y-m')], 'en') }}</div></div>

<h3>{!! $b('Approvals') !!}</h3>
<div class="sig">
  <div><b>{!! $b('Employee') !!}</b>{{ $e->name }}<div class="line">{!! $b('Signature') !!}</div></div>
  <div><b>{!! $b('Human resources') !!}</b>{{ $a->creator?->name }}<div class="line">{!! $b('Signature') !!}</div></div>
  <div><b>{!! $b('Accountant') !!}</b><div class="line">{!! $b('Signature') !!}</div></div>
  <div><b>{!! $b('Management') !!}</b><div class="line">{!! $b('Signature') !!}</div></div>
</div>
</body></html>
