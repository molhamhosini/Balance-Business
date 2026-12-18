@php
    // every label in Arabic with its English under it (bilingual form)
    $b = fn (string $k, array $r = [], bool $inline = false) => e(__($k, $r, 'ar')).'<span class="'.($inline ? 'eni' : 'en').'">'.e(__($k, $r, 'en')).'</span>';
    use App\Services\Hr\Entitlements;
    $c = $l->company; $e = $l->employee;
    $annual = $l->type === 'annual';
    $bal = Entitlements::leave($e, $l->start_date->toDateString());
    // the balance before this leave and after it (an approved annual leave is already counted in the balance)
    $counted = $annual && $l->status === 'approved';
    $before = $counted ? $bal['balance'] + $l->days : $bal['balance'];
    $after = $annual ? $before - $l->days : $before;
    $fmt = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    $returnDue = $l->end_date->copy()->addDay();
@endphp
<!doctype html>
<html lang="ar" dir="rtl">
<head><meta charset="utf-8"><title>{{ __('Leave request') }} — {{ $e->name }}</title>
<style>
body{font-family:"IBM Plex Sans Arabic",Tahoma,sans-serif;color:#111;margin:20px auto;font-size:13px;max-width:780px}
.page{min-height:268mm;display:flex;flex-direction:column}
header{display:flex;justify-content:space-between;align-items:flex-end;border-bottom:3px solid #0f766e;padding-bottom:8px;margin-bottom:2px}
h1{margin:0;font-size:18px}h2{margin:0;font-size:21px;color:#0f766e}
h3{margin:7px 0 4px;font-size:14px;color:#0f766e;border-bottom:1px solid #cbd5e1;padding-bottom:3px}
table{width:100%;border-collapse:collapse}td,th{border:1px solid #cbd5e1;padding:3px 8px;text-align:start;vertical-align:top}th{background:#f1f5f9;font-weight:600;width:18%;white-space:nowrap}
.n{font-variant-numeric:tabular-nums}.ltr{direction:ltr;unicode-bidi:isolate}
.bal th,.bal td{text-align:center;width:25%}.bal .en{text-align:center}
.fill{height:20px}
.ack{border:1px solid #0f766e;background:#f0fdfa;border-radius:4px;padding:5px 12px;line-height:1.6}
.sig{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-top:6px;break-inside:avoid;page-break-inside:avoid}.sig>div{border:1px solid #cbd5e1;border-radius:4px;padding:6px 8px;min-height:84px;font-size:12.5px;display:flex;flex-direction:column}
.sig b{display:block;margin-bottom:4px}.sig .row{margin-top:auto;border-top:1px dotted #64748b;padding-top:3px;color:#64748b;font-size:11px}.sig .row+.row{margin-top:10px}
.stamp{color:#e11d48;font-weight:700}.ok{color:#047857;font-weight:700}
.en{display:block;font-size:10px;color:#475569;font-weight:400;text-align:right;direction:ltr}.eni{font-size:10px;color:#475569;font-weight:400;padding-right:5px;direction:ltr;unicode-bidi:isolate}
.meta{border-collapse:collapse;width:auto;margin-top:6px}.meta td{border:0;padding:1px 0 1px 10px;font-size:12.5px;vertical-align:baseline}
.grow{flex:1}
@page{size:A4;margin:12mm}
@media print{button{display:none}body{margin:0 auto}}
</style></head>
<body>
<button onclick="window.print()">{!! $b('Print') !!}</button>
<div class="page">
<header>
  <div>@if($c->logo_path)<img src="{{ \App\Support\LogoTrim::url($c->logo_path) }}" alt="" style="max-height:54px;max-width:200px;display:block;margin-bottom:4px">@endif<h1>{{ $c->name_ar }}</h1>@if($c->name_en)<div class="ltr" style="font-weight:600">{{ $c->name_en }}</div>@endif</div>
  <div style="text-align:end"><h2>{!! $b('Leave request') !!}</h2>
    <table class="meta">
      <tr><td>{!! $b('No.', [], true) !!}</td><td class="ltr"><b>LV-{{ str_pad((string) $l->id, 5, '0', STR_PAD_LEFT) }}</b></td></tr>
      <tr><td>{!! $b('Request date', [], true) !!}</td><td class="ltr">{{ $l->created_at?->format('Y-m-d') }}</td></tr>
      <tr><td>{!! $b('Status', [], true) !!}</td><td>@if($l->status === 'approved')<span class="ok">{!! $b('Approved', [], true) !!}</span>@elseif($l->status === 'cancelled')<span class="stamp">{!! $b('Cancelled', [], true) !!}</span>@else<span class="stamp">{!! $b('Awaiting approval', [], true) !!}</span>@endif</td></tr>
    </table>
  </div>
</header>

<h3>{!! $b('Employee details') !!}</h3>
<table>
  <tr><th>{!! $b('Employee') !!}</th><td>{{ $e->name_ar }}@if($e->name_en)<span class="en" style="text-align:right">{{ $e->name_en }}</span>@endif</td><th>{!! $b('Code') !!}</th><td class="ltr">{{ $e->code }}</td></tr>
  <tr><th>{!! $b('Job title') !!}</th><td>{{ $e->job_title ?? '—' }}</td><th>{!! $b('Nationality') !!}</th><td>{{ $e->nationality ?? '—' }}</td></tr>
  <tr><th>{!! $b('Emirates ID no.') !!}</th><td class="ltr n">{{ $e->emirates_id_no ?? '—' }}</td><th>{!! $b('Passport') !!}</th><td class="ltr">{{ $e->passport_no ?? '—' }}</td></tr>
  <tr><th>{!! $b('Hire date') !!}</th><td class="ltr n">{{ $e->hire_date?->format('Y-m-d') ?? '—' }}</td><th>{!! $b('Branch') !!}</th><td>{{ $e->branch?->name ?? '—' }}</td></tr>
</table>

<h3>{!! $b('Leave details') !!}</h3>
<table>
  <tr><th>{!! $b('Leave type') !!}</th><td>{!! $b($l->typeLabelKey(), [], true) !!}</td><th>{!! $b('Air ticket') !!}</th><td>{!! $b($l->with_ticket ? 'Yes' : 'No', [], true) !!}</td></tr>
  <tr><th>{!! $b('From') !!}</th><td class="ltr n">{{ $l->start_date->format('Y-m-d') }}</td><th>{!! $b('To') !!}</th><td class="ltr n">{{ $l->end_date->format('Y-m-d') }}</td></tr>
  <tr><th>{!! $b('Days') !!}</th><td class="n">{{ $l->days }}</td><th>{!! $b('Return to work on') !!}</th><td class="ltr n">{{ $returnDue->format('Y-m-d') }}</td></tr>
  <tr><th>{!! $b('Phone during leave') !!}</th><td class="ltr">{{ $e->phone }}</td><th>{!! $b('Address during leave') !!}</th><td></td></tr>
  <tr><th>{!! $b('Duties handed over to') !!}</th><td colspan="3" class="fill"></td></tr>
  <tr><th>{!! $b('Reason') !!}</th><td colspan="3" class="fill">{{ $l->reason }}</td></tr>
</table>

@if($annual)
<h3>{!! $b('Annual leave balance') !!}</h3>
<table class="bal">
  <tr><th>{!! $b('Earned') !!}</th><th>{!! $b('Taken') !!}</th><th>{!! $b('Balance before') !!}</th><th>{!! $b('Balance after') !!}</th></tr>
  <tr><td class="n">{{ $fmt($bal['earned']) }}</td><td class="n">{{ $fmt($counted ? $bal['taken'] - $l->days : $bal['taken']) }}</td><td class="n"><b>{{ $fmt($before) }}</b></td><td class="n"><b>{{ $fmt($after) }}</b></td></tr>
</table>
@endif

<h3>{!! $b('Employee undertaking') !!}</h3>
<div class="ack">{{ __('I undertake to return to work on :d. If I do not return on that date without an excuse accepted by the company, the company may take the action set out in the labour law and its internal rules.', ['d' => $returnDue->format('Y-m-d')], 'ar') }}
  <div dir="ltr" style="text-align:left;border-top:1px dashed #99f6e4;margin-top:6px;padding-top:4px;font-size:12.5px">{{ __('I undertake to return to work on :d. If I do not return on that date without an excuse accepted by the company, the company may take the action set out in the labour law and its internal rules.', ['d' => $returnDue->format('Y-m-d')], 'en') }}</div></div>

<h3>{!! $b('Approvals') !!}</h3>
<div class="sig">
  <div><b>{!! $b('Employee') !!}</b>{{ $e->name }}<div class="row">{!! $b('Date', [], true) !!}</div><div class="row">{!! $b('Signature', [], true) !!}</div></div>
  <div><b>{!! $b('Direct manager') !!}</b><div class="row">{!! $b('Date', [], true) !!}</div><div class="row">{!! $b('Signature', [], true) !!}</div></div>
  <div><b>{!! $b('Human resources') !!}</b><div class="row">{!! $b('Date', [], true) !!}</div><div class="row">{!! $b('Signature', [], true) !!}</div></div>
  <div><b>{!! $b('Management') !!}</b><div class="row">{!! $b('Date', [], true) !!}</div><div class="row">{!! $b('Signature', [], true) !!}</div></div>
</div>

<div class="grow"></div>
<h3>{!! $b('For human resources use') !!}</h3>
<table>
  <tr><th>{!! $b('Actual return date') !!}</th><td style="width:32%"></td><th>{!! $b('Notes') !!}</th><td></td></tr>
</table>
</div>
</body></html>
