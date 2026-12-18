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
    $late = $l->return_date ? max(0, (int) $returnDue->diffInDays($l->return_date, false)) : null;
@endphp
<!doctype html>
<html lang="ar" dir="rtl">
<head><meta charset="utf-8"><title>{{ __('Leave form') }} — {{ $e->name }}</title>
<style>
body{font-family:"IBM Plex Sans Arabic",Tahoma,sans-serif;color:#111;margin:28px auto;font-size:13.5px;max-width:780px}
header{display:flex;justify-content:space-between;align-items:flex-end;border-bottom:3px solid #0f766e;padding-bottom:10px;margin-bottom:14px}
h1{margin:0;font-size:20px}h2{margin:0;font-size:19px;color:#0f766e}
h3{margin:16px 0 6px;font-size:14px;color:#0f766e;border-bottom:1px solid #cbd5e1;padding-bottom:3px}
table{width:100%;border-collapse:collapse}td,th{border:1px solid #cbd5e1;padding:6px 8px;text-align:start;vertical-align:top}th{background:#f1f5f9;font-weight:600;width:18%;white-space:nowrap}
.n{font-variant-numeric:tabular-nums}.ltr{direction:ltr;unicode-bidi:isolate}
.box{display:inline-block;width:12px;height:12px;border:1.5px solid #334155;vertical-align:middle;margin-inline-end:4px;text-align:center;line-height:11px;font-size:11px}
.sig{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-top:8px}.sig>div{border:1px solid #cbd5e1;border-radius:4px;padding:6px 8px;min-height:86px;font-size:12.5px}
.sig b{display:block;margin-bottom:4px}.sig .line{margin-top:34px;border-top:1px dotted #64748b;padding-top:3px;color:#64748b;font-size:11px}
.stamp{color:#e11d48;font-weight:700}.ok{color:#047857;font-weight:700}
.note{color:#475569;font-size:11.5px;margin-top:10px}
.en{display:block;font-size:10.5px;color:#475569;font-weight:400;text-align:right;direction:ltr}.eni{font-size:10.5px;color:#475569;font-weight:400;padding-right:5px;direction:ltr;unicode-bidi:isolate}
.meta{border-collapse:collapse;width:auto;margin-top:6px}.meta td{border:0;padding:1px 0 1px 10px;font-size:12.5px;vertical-align:baseline}
@page{size:A4;margin:12mm}
@media print{button{display:none}body{margin:0 auto}}
</style></head>
<body>
<button onclick="window.print()">{!! $b('Print') !!}</button>
<header>
  <div>@if($c->logo_path)<img src="{{ \App\Support\LogoTrim::url($c->logo_path) }}" alt="" style="max-height:80px;max-width:220px;display:block;margin-bottom:6px">@endif<h1>{{ $c->name_ar }}</h1>@if($c->name_en)<div class="ltr" style="font-weight:600">{{ $c->name_en }}</div>@endif</div>
  <div style="text-align:end"><h2>{!! $b('Leave form') !!}</h2>
    <table class="meta">
      <tr><td>{!! $b('No.', [], true) !!}</td><td class="ltr"><b>LV-{{ str_pad((string) $l->id, 5, '0', STR_PAD_LEFT) }}</b></td></tr>
      <tr><td>{!! $b('Request date', [], true) !!}</td><td class="ltr">{{ $l->created_at?->format('Y-m-d') }}</td></tr>
      <tr><td>{!! $b('Status', [], true) !!}</td><td>@if($l->status === 'approved')<span class="ok">{!! $b('Approved', [], true) !!}</span>@elseif($l->status === 'cancelled')<span class="stamp">{!! $b('Cancelled', [], true) !!}</span>@else<span class="stamp">{!! $b('Awaiting approval', [], true) !!}</span>@endif</td></tr>
    </table>
  </div>
</header>

<h3>{!! $b('Employee details') !!}</h3>
<table>
  <tr><th>{!! $b('Employee') !!}</th><td>{{ $e->name_ar }}@if($e->name_en) / <span class="ltr">{{ $e->name_en }}</span>@endif</td><th>{!! $b('Code') !!}</th><td class="ltr">{{ $e->code }}</td></tr>
  <tr><th>{!! $b('Job title') !!}</th><td>{{ $e->job_title ?? '—' }}</td><th>{!! $b('Nationality') !!}</th><td>{{ $e->nationality ?? '—' }}</td></tr>
  <tr><th>{!! $b('Branch') !!}</th><td>{{ $e->branch?->name_ar ?? '—' }}@if($e->branch?->name_en)<span class="en">{{ $e->branch->name_en }}</span>@endif</td><th>{!! $b('Hire date') !!}</th><td class="ltr">{{ $e->hire_date?->format('Y-m-d') ?? '—' }}</td></tr>
  <tr><th>{!! $b('Passport') !!}</th><td class="ltr">{{ $e->passport_no ?? '—' }}</td><th>{!! $b('Phone') !!}</th><td class="ltr">{{ $e->phone ?? '—' }}</td></tr>
</table>

<h3>{!! $b('Leave details') !!}</h3>
<table>
  <tr><th>{!! $b('Leave type') !!}</th><td colspan="3">
    @foreach(\App\Models\EmployeeLeave::TYPES as $k => $t)<span style="margin-inline-end:14px;white-space:nowrap"><span class="box">{{ $l->type === $k ? '✓' : '' }}</span>{!! $b($t[0], [], true) !!}</span>@endforeach
  </td></tr>
  <tr><th>{!! $b('From') !!}</th><td class="ltr n">{{ $l->start_date->format('Y-m-d') }}</td><th>{!! $b('To') !!}</th><td class="ltr n">{{ $l->end_date->format('Y-m-d') }}</td></tr>
  <tr><th>{!! $b('Days') !!}</th><td class="n">{{ $l->days }}</td><th>{!! $b('Return to work on') !!}</th><td class="ltr n">{{ $returnDue->format('Y-m-d') }}</td></tr>
  <tr><th>{!! $b('Pay') !!}</th><td>{!! $b(\App\Models\EmployeeLeave::isPaidType($l->type) ? 'Paid' : 'Unpaid leave', [], true) !!}</td>
      <th>{!! $b('Air ticket') !!}</th><td><span class="box">{{ $l->with_ticket ? '✓' : '' }}</span>{!! $b('Yes', [], true) !!} &nbsp; <span class="box">{{ $l->with_ticket ? '' : '✓' }}</span>{!! $b('No', [], true) !!}@if($l->with_ticket && (float) $l->ticket_amount > 0) — <span class="n">{{ \App\Support\Money::format((float) $l->ticket_amount) }}</span>@endif</td></tr>
  <tr><th>{!! $b('Notes') !!}</th><td colspan="3" style="height:34px">{{ $l->reason }}</td></tr>
</table>

<h3>{!! $b('Annual leave balance') !!}</h3>
<table>
  <tr><th>{!! $b('Balance before this leave') !!}</th><td class="n">{{ $fmt($before) }} {!! $b('days') !!}</td>
      <th>{!! $b('This leave') !!}</th><td class="n">{!! $annual ? e($fmt($l->days)).' '.$b('days', [], true) : $b('Not deducted from the balance') !!}</td>
      <th>{!! $b('Balance after') !!}</th><td class="n">{{ $fmt($after) }} {!! $b('days') !!}</td></tr>
</table>

<h3>{!! $b('Approvals') !!}</h3>
<div class="sig">
  <div><b>{!! $b('Employee') !!}</b>{{ $e->name }}<div class="line">{!! $b('Signature') !!}</div></div>
  <div><b>{!! $b('Direct manager') !!}</b><div class="line">{!! $b('Signature') !!}</div></div>
  <div><b>{!! $b('Human resources') !!}</b>{{ $l->creator?->name }}<div class="line">{!! $b('Signature') !!}</div></div>
  <div><b>{!! $b('Management') !!}</b>{{ $l->approver?->name }}<div class="line">{!! $b('Signature') !!}</div></div>
</div>

<h3>{!! $b('Return from leave') !!}</h3>
<table>
  <tr><th>{!! $b('Actual return date') !!}</th><td class="ltr n" style="width:30%">{{ $l->return_date?->format('Y-m-d') }}</td>
      <th>{!! $b('Days late') !!}</th><td class="n">{{ $late === null ? '' : $late }}</td></tr>
  <tr><th>{!! $b('Employee signature') !!}</th><td style="height:38px"></td><th>{!! $b('Direct manager') !!}</th><td></td></tr>
</table>
<p class="note">{!! $b('Days late without an accepted excuse are deducted from the salary as unpaid leave.') !!}</p>
</body></html>
