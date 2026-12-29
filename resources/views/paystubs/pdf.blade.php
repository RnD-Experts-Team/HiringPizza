@php
    $t = fn (string $key) => __('paystub.'.$key, [], $language);
    // Numbers and dates read left to right in every language.
    $ltr = fn (string $text) => new \Illuminate\Support\HtmlString('<span dir="ltr">'.e($text).'</span>');
    $money = fn (float $amount) => $ltr(($amount < 0 ? '-' : '').'$'.number_format(abs($amount), 2));
    $number = fn (float $value) => $ltr(number_format($value, 2));
    $day = fn (string $date) => \Carbon\CarbonImmutable::parse($date)->format('m/d/Y');
    $date = fn (string $date) => $ltr($day($date));
    $period = $ltr($day($stub['week_start']).' - '.$day($stub['week_end']));
    $start = $language === 'ar' ? 'right' : 'left';
    $end = $language === 'ar' ? 'left' : 'right';
    // Only what is not zero is printed.
    $earnings = $stub['earnings'];
    $deductions = array_filter($stub['deductions'], fn ($amount) => $amount != 0);
@endphp
<style>
    body { font-size: 10pt; color: #1f2430; }
    table { width: 100%; border-collapse: collapse; }
    .company { font-size: 18pt; font-weight: bold; text-align: center; }
    .title { font-size: 12pt; text-align: center; color: #5b6172; padding-bottom: 6pt; }
    .section { background-color: #ffe08a; font-weight: bold; font-size: 11pt; text-align: center; padding: 3pt; }
    .label { text-align: {{ $start }}; color: #5b6172; padding: 4pt 6pt; }
    .value { text-align: {{ $start }}; font-weight: bold; padding: 4pt 6pt; }
    .lines td, .lines th { padding: 3.2pt 6pt; border-bottom: 0.4pt solid #e3e5ea; }
    .lines th { color: #5b6172; font-weight: normal; font-size: 8.5pt; }
    .text { text-align: {{ $start }}; }
    .num { text-align: {{ $end }}; }
    .total td { font-weight: bold; background-color: #fff4d1; border-bottom: none; }
    .net-line td { font-weight: bold; font-size: 11pt; background-color: #ffe08a; padding: 5pt 6pt; border-bottom: none; }
    .gap { height: 7pt; }
    .result { background-color: #fff4d1; text-align: center; padding: 6pt; width: 50%; }
    .net { background-color: #ffe08a; text-align: center; padding: 6pt; width: 50%; }
    .result-label { font-size: 10pt; color: #5b6172; }
    .result-value { font-size: 17pt; font-weight: bold; }
    .pending { font-size: 11pt; font-weight: bold; color: #a33a00; }
</style>

@if ($company !== '')
    <div class="company">{{ $company }}</div>
@endif
<div class="title">{{ $t('title') }}</div>

<div class="section">{{ $t('employee_info') }}</div>
<table>
    <tr>
        <td class="label" width="18%">{{ $t('name') }}</td>
        <td class="value" width="32%">{{ $stub['name'] }}</td>
        <td class="label" width="18%">{{ $t('pay_period') }}</td>
        <td class="value" width="32%">{{ $period }}</td>
    </tr>
    <tr>
        <td class="label">{{ $t('position') }}</td>
        <td class="value">{{ $ltr($stub['position'] ?? '-') }}</td>
        <td class="label">{{ $t('check_date') }}</td>
        <td class="value">{{ $date($stub['check_date']) }}</td>
    </tr>
    <tr>
        <td class="label">{{ $t('employee_code') }}</td>
        <td class="value">{{ $stub['employee_code'] ?? '-' }}</td>
        <td class="label">{{ $t('total_hours') }}</td>
        <td class="value">{{ $number($stub['total_hours']) }}</td>
    </tr>
</table>
<div class="gap"></div>

<table>
    <tr>
        <td class="result">
            <span class="result-label">{{ $t('gross_pay') }}</span><br>
            <span class="result-value">{{ $money($stub['gross_pay']) }}</span>
        </td>
        <td class="net">
            <span class="result-label">{{ $t('net_pay') }}</span><br>
            @if ($stub['net_pay'] === null)
                <span class="pending">{{ $t('tax_pending') }}</span>
            @else
                <span class="result-value">{{ $money($stub['net_pay']) }}</span>
            @endif
        </td>
    </tr>
</table>
<div class="gap"></div>

<div class="section">{{ $t('earnings') }}</div>
<table class="lines">
    <tr>
        <th class="text" width="40%"></th>
        <th class="num" width="14%">{{ $t('hours') }}</th>
        <th class="num" width="28%">{{ $t('rate') }}</th>
        <th class="num" width="18%">{{ $t('amount') }}</th>
    </tr>
    @if ($earnings['regular'] != 0)
    <tr>
        <td class="text">{{ $t('regular') }}</td>
        <td class="num">{{ $number($stub['regular_hours']) }}</td>
        <td class="num">{{ $money($stub['base_pay']) }}</td>
        <td class="num">{{ $money($earnings['regular']) }}</td>
    </tr>
    @endif
    @if ($earnings['overtime'] != 0)
    <tr>
        <td class="text">{{ $t('overtime') }}</td>
        <td class="num">{{ $number($stub['overtime_hours']) }}</td>
        <td class="num">{{ $ltr('$'.number_format($stub['base_pay'], 2).' × '.(float) $stub['overtime_rate']) }}</td>
        <td class="num">{{ $money($earnings['overtime']) }}</td>
    </tr>
    @endif
    @if ($earnings['performance'] != 0)
    <tr>
        <td class="text">{{ $t('performance') }} ({{ $t('score') }} {{ $ltr(round($stub['performance_score'] * 100, 2).'%') }})</td>
        <td class="num"></td>
        <td class="num">{{ $money($stub['performance_rate']) }}</td>
        <td class="num">{{ $money($earnings['performance']) }}</td>
    </tr>
    @endif
    @foreach (['tips', 'money_owed', 'positive', 'labor_profit', 'bread_profit', 'company_support'] as $line)
        @continue ($earnings[$line] == 0)
        <tr>
            <td class="text">{{ $t($line) }}</td>
            <td></td>
            <td></td>
            <td class="num">{{ $money($earnings[$line]) }}</td>
        </tr>
    @endforeach
    <tr class="total">
        <td class="text" colspan="3">{{ $t('total') }}</td>
        <td class="num">{{ $money($stub['gross_pay']) }}</td>
    </tr>
</table>
{{-- Taxes not entered yet are null and stay, marked as pending. --}}
@if ($stub['total_tax'] === null || $stub['total_tax'] != 0)
<div class="gap"></div>

<div class="section">{{ $t('taxes') }}</div>
<table class="lines">
    <tr class="total">
        <td class="text" width="60%">{{ $t('total_tax') }}</td>
        <td class="num" width="40%">
            @if ($stub['total_tax'] === null)
                <span class="pending">{{ $t('tax_pending') }}</span>
            @else
                {{ $money($stub['total_tax']) }}
            @endif
        </td>
    </tr>
</table>
@endif

@if ($deductions !== [])
<div class="gap"></div>

<div class="section">{{ $t('deductions') }}</div>
<table class="lines">
    @foreach ($deductions as $line => $amount)
        <tr>
            <td class="text" width="60%">{{ $t($line) }}</td>
            <td class="num" width="40%">{{ $money($amount) }}</td>
        </tr>
    @endforeach
    <tr class="total">
        <td class="text">{{ $t('total_deductions') }}</td>
        <td class="num">{{ $money($stub['total_deductions']) }}</td>
    </tr>
</table>
@endif

<div class="gap"></div>
<table class="lines">
    <tr class="net-line">
        <td class="text" width="60%">{{ $t('net_pay') }}</td>
        <td class="num" width="40%">
            @if ($stub['net_pay'] === null)
                <span class="pending">{{ $t('tax_pending') }}</span>
            @else
                {{ $money($stub['net_pay']) }}
            @endif
        </td>
    </tr>
</table>
