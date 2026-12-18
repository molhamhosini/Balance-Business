@php
    use App\Support\Money;
    $m = fn ($v) => Money::format((float) $v);
    $c = $s->company; $e = $s->employee;
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head><meta charset="utf-8"><title>{{ __('Final settlement') }} — {{ $e->name }}</title>
<style>
body{font-family:"IBM Plex Sans Arabic",Tahoma,sans-serif;color:#111;margin:32px;font-size:14px;max-width:760px}
header{display:flex;justify-content:space-between;align-items:flex-end;border-bottom:3px solid #0f766e;padding-bottom:12px;margin-bottom:18px}
h1{margin:0;font-size:21px}h2{margin:0;font-size:18px;color:#0f766e}
table{width:100%;border-collapse:collapse;margin-top:12px}td,th{border:1px solid #cbd5e1;padding:7px;text-align:start}th{background:#f1f5f9;width:45%}
td.n{text-align:end;font-variant-numeric:tabular-nums}tr.total td,tr.total th{font-weight:700;background:#ecfdf5}
.note{color:#475569;font-size:12px;margin-top:14px}
.sig{display:flex;justify-content:space-between;margin-top:60px}.sig div{border-top:1px solid #333;width:28%;padding-top:6px;text-align:center}
.stamp{color:#e11d48;font-weight:700}
@media print{button{display:none}body{margin:0}}
</style></head>
<body>
<button onclick="window.print()">{{ __('Print') }}</button>
<header>
  <div>@if($c->logo_path)<img src="{{ \App\Support\LogoTrim::url($c->logo_path) }}" alt="" style="max-height:80px;max-width:220px;display:block;margin-bottom:6px">@endif<h1>{{ $c->name }}</h1></div>
  <div style="text-align:end"><h2>{{ __('Final settlement') }}</h2><div>{{ $s->last_day->format('Y-m-d') }}</div>@if($s->journalEntry)<div>{{ $s->journalEntry->number }}</div>@endif
  @if($s->status === 'draft')<div class="stamp">{{ __('Draft') }}</div>@elseif($s->status === 'cancelled')<div class="stamp">{{ __('Cancelled') }}</div>@endif</div>
</header>
<table>
  <tr><th>{{ __('Employee') }}</th><td>{{ $e->label }}</td></tr>
  <tr><th>{{ __('Job title') }}</th><td>{{ $e->job_title ?? '—' }}</td></tr>
  <tr><th>{{ __('Hire date') }}</th><td>{{ $e->hire_date?->format('Y-m-d') ?? '—' }}</td></tr>
  <tr><th>{{ __('Last working day') }}</th><td>{{ $s->last_day->format('Y-m-d') }}</td></tr>
  <tr><th>{{ __('Reason for leaving') }}</th><td>{{ __(\App\Models\EmployeeSettlement::REASONS[$s->reason] ?? $s->reason) }}</td></tr>
  <tr><th>{{ __('Years of service') }}</th><td>{{ number_format((float) $s->service_years, 2) }}</td></tr>
  <tr><th>{{ __('Basic salary') }}</th><td>{{ $m($s->basic_salary) }}</td></tr>
</table>
<table>
  <tr><th>{{ __('End-of-service gratuity') }}</th><td class="n">{{ $m($s->gratuity) }}</td></tr>
  <tr><th>{{ __('Unused leave pay') }} ({{ number_format((float) $s->leave_days, 2) }} {{ __('days') }})</th><td class="n">{{ $m($s->leave_pay) }}</td></tr>
  <tr><th>{{ __('Salary due (not in a payroll)') }}</th><td class="n">{{ $m($s->salary_due) }}</td></tr>
  <tr><th>{{ __('Other dues') }}</th><td class="n">{{ $m($s->other_dues) }}</td></tr>
  <tr><th>{{ __('Deductions') }}</th><td class="n">−{{ $m($s->deductions) }}</td></tr>
  <tr class="total"><th>{{ __('Net payable') }}</th><td class="n">{{ $m($s->net) }} {{ $c->base_currency }}</td></tr>
  <tr><th>{{ __('In words') }}</th><td>{{ \App\Support\AmountInWords::make((float) $s->net, $c->base_currency, app()->getLocale()) }}</td></tr>
</table>
@if($s->notes)<p>{{ __('Notes') }}: {{ $s->notes }}</p>@endif
<p class="note">{{ __('Gratuity per the UAE labour law: 21 days of basic salary for each of the first five years and 30 days for each year after, fractions pro rata, after one year of service; not more than two years\' wage. Unpaid leave is not counted. A day = basic salary ÷ 30.') }}</p>
<p>{{ __('I received all my dues from the company and have no further claims.') }}</p>
<div class="sig"><div>{{ __('Prepared by') }}<br>{{ $s->creator?->name }}</div><div>{{ __('Approved by') }}</div><div>{{ __('Employee signature') }}</div></div>
</body></html>
