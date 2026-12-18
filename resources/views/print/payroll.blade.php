@php
    use App\Support\Money;
    $m = fn ($v) => Money::format((float) $v);
    $lines = $run->lines->sortBy(fn ($l) => $l->employee->code)->when($only, fn ($c) => $c->where('employee_id', $only));
    $c = $run->company;
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head><meta charset="utf-8"><title>{{ $run->title }}</title>
<style>
body{font-family:"IBM Plex Sans Arabic",Tahoma,sans-serif;color:#111;margin:24px;font-size:13px}
header{display:flex;justify-content:space-between;align-items:flex-end;border-bottom:3px solid #0f766e;padding-bottom:10px;margin-bottom:14px}
h1{margin:0;font-size:20px}h2{margin:0;font-size:17px;color:#0f766e}
table{width:100%;border-collapse:collapse}td,th{border:1px solid #cbd5e1;padding:5px 7px;text-align:start}th{background:#f1f5f9;font-weight:600}
td.n,th.n{text-align:end;white-space:nowrap;font-variant-numeric:tabular-nums}tr.total td{font-weight:700;background:#f8fafc}
.slip{page-break-after:always;max-width:720px;margin:0 auto 40px}.slip:last-child{page-break-after:auto}
.slip table th{width:45%}.grid{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:12px}
.sig{display:flex;justify-content:space-between;margin-top:50px}.sig div{border-top:1px solid #333;width:28%;padding-top:6px;text-align:center}
.stamp{color:#e11d48;font-weight:700}
@page{size:{{ $slips ? 'A4' : 'A4 landscape' }};margin:12mm}
@media print{button{display:none}body{margin:0}}
</style></head>
<body>
<button onclick="window.print()">{{ __('Print') }}</button>
@php $head = function ($title) use ($c, $run) { @endphp
<header>
  <div>@if($c->logo_path)<img src="{{ \App\Support\LogoTrim::url($c->logo_path) }}" alt="" style="max-height:70px;max-width:200px;display:block;margin-bottom:4px">@endif<h1>{{ $c->name }}</h1></div>
  <div style="text-align:end"><h2>{{ $title }}</h2><div><b>{{ $run->period_label }}</b>@if($run->branch) · {{ $run->branch->name }}@endif</div>
  @if($run->status === 'draft')<div class="stamp">{{ __('Draft') }}</div>@elseif($run->status === 'cancelled')<div class="stamp">{{ __('Cancelled') }}</div>@endif</div>
</header>
@php }; @endphp

@if(! $slips)
  @php $head(__('Payroll register')); @endphp
  <table>
    <thead><tr><th>#</th><th>{{ __('Employee') }}</th><th>{{ __('Job title') }}</th><th class="n">{{ __('Days') }}</th><th class="n">{{ __('Basic') }}</th><th class="n">{{ __('Allowances') }}</th>
      <th class="n">{{ __('Overtime') }}</th><th class="n">{{ __('Additions') }}</th><th class="n">{{ __('Absence') }}</th><th class="n">{{ __('Gross') }}</th><th class="n">{{ __('Advance') }}</th>
      <th class="n">{{ __('Other deductions') }}</th><th class="n">{{ __('Net') }}</th><th>{{ __('Salary paid by') }}</th><th style="width:90px">{{ __('Signature') }}</th></tr></thead>
    <tbody>
    @foreach($lines as $i => $l)
      <tr><td>{{ $loop->iteration }}</td><td>{{ $l->employee->label }}</td><td>{{ $l->employee->job_title }}</td><td class="n">{{ $l->days }}</td>
        <td class="n">{{ $m($l->basic) }}</td><td class="n">{{ $m($l->allowances) }}</td><td class="n">{{ $m($l->overtime) }}</td><td class="n">{{ $m($l->additions) }}</td>
        <td class="n">{{ $m($l->absence) }}</td><td class="n">{{ $m($l->gross) }}</td><td class="n">{{ $m($l->advance_deduction) }}</td><td class="n">{{ $m($l->other_deduction) }}</td>
        <td class="n"><b>{{ $m($l->net) }}</b></td><td>{{ __(\App\Models\Employee::SALARY_METHODS[$l->employee->salary_method] ?? '') }}</td><td></td></tr>
    @endforeach
    <tr class="total"><td colspan="4">{{ __('Total') }}</td>
      @foreach(['basic', 'allowances', 'overtime', 'additions', 'absence', 'gross', 'advance_deduction', 'other_deduction', 'net'] as $f)<td class="n">{{ Money::format($lines->sum(fn ($l) => $l->cents($f))) }}</td>@endforeach
      <td colspan="2"></td></tr>
    </tbody>
  </table>
  <div class="sig"><div>{{ __('Prepared by') }}<br>{{ $run->creator?->name }}</div><div>{{ __('Approved by') }}<br>{{ $run->approver?->name }}</div><div>{{ __('Management') }}</div></div>
@else
  @foreach($lines as $l)
    @php $e = $l->employee; @endphp
    <div class="slip">
      @php $head(__('Payslip')); @endphp
      <table>
        <tr><th>{{ __('Employee') }}</th><td>{{ $e->label }}</td></tr>
        <tr><th>{{ __('Job title') }}</th><td>{{ $e->job_title ?? '—' }}</td></tr>
        <tr><th>{{ __('Paid days') }}</th><td>{{ $l->days }} / 30</td></tr>
        @if($e->salary_method === 'bank' && $e->iban)<tr><th>{{ __('IBAN or card number') }}</th><td dir="ltr" style="text-align:start">{{ $e->iban }}</td></tr>@endif
      </table>
      <div class="grid">
        <table><tr><th colspan="2">{{ __('Earnings') }}</th></tr>
          <tr><td>{{ __('Basic salary') }}</td><td class="n">{{ $m($l->basic) }}</td></tr>
          <tr><td>{{ __('Allowances') }}</td><td class="n">{{ $m($l->allowances) }}</td></tr>
          @if($l->cents('overtime'))<tr><td>{{ __('Overtime') }}</td><td class="n">{{ $m($l->overtime) }}</td></tr>@endif
          @if($l->cents('additions'))<tr><td>{{ __('Bonuses and other additions') }}</td><td class="n">{{ $m($l->additions) }}</td></tr>@endif
          @if($l->cents('absence'))<tr><td>{{ __('Absence and unpaid days') }}</td><td class="n">−{{ $m($l->absence) }}</td></tr>@endif
          <tr class="total"><td>{{ __('Gross') }}</td><td class="n">{{ $m($l->gross) }}</td></tr>
        </table>
        <table><tr><th colspan="2">{{ __('Deductions') }}</th></tr>
          <tr><td>{{ __('Advance installment') }}</td><td class="n">{{ $m($l->advance_deduction) }}</td></tr>
          <tr><td>{{ __('Other deductions') }}</td><td class="n">{{ $m($l->other_deduction) }}</td></tr>
          <tr class="total"><td>{{ __('Total deductions') }}</td><td class="n">{{ Money::format($l->deductionsCents()) }}</td></tr>
        </table>
      </div>
      <table style="margin-top:12px"><tr class="total"><th>{{ __('Net salary') }}</th><td class="n" style="font-size:16px">{{ $m($l->net) }} {{ $c->base_currency }}</td></tr>
        <tr><th>{{ __('In words') }}</th><td>{{ \App\Support\AmountInWords::make((float) $l->net, $c->base_currency, app()->getLocale()) }}</td></tr></table>
      @if($l->notes)<p>{{ __('Notes') }}: {{ $l->notes }}</p>@endif
      <div class="sig"><div>{{ __('Prepared by') }}</div><div>{{ __('Approved by') }}</div><div>{{ __('Employee signature') }}</div></div>
    </div>
  @endforeach
@endif
</body></html>
