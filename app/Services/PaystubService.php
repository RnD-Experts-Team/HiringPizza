<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\EmployeeMetric;
use App\Models\EmployeeMetricValue;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

/**
 * Weekly paystubs, worked out from the imported employee metrics with the same
 * formulas as the payroll workbook's "Check Stub" sheet. The metric date is the
 * first day of the pay week. Nothing is stored: a corrected import corrects the
 * paystub.
 */
class PaystubService
{
    private const REGULAR_HOURS = 40;

    private const OVERTIME_RATE = 1.5;

    /** These positions are paid their final score as the overtime rate. */
    private const FINAL_SCORE_RATE_POSITIONS = ['SM - AT', 'Shift Manager - AT'];

    private const CHECK_DATE_DAYS = 10;

    /** The id type the metrics import matches employees by. */
    private const EMPLOYEE_CODE_ID_TYPE = 1;

    /**
     * The store's pay weeks (newest first) and one week's paystubs.
     *
     * @return array{weeks: list<string>, week: ?string, paystubs: list<array<string, mixed>>, without_paystub: list<array<string, mixed>>}
     */
    public function forStore(Store $store, ?string $week): array
    {
        $employees = $this->activeEmployees($store)->get();
        $weeks = EmployeeMetric::query()
            ->whereIn('employee_id', $employees->modelKeys())
            ->distinct()
            ->orderByDesc('metric_date')
            ->pluck('metric_date')
            ->map(fn ($date) => $date->toDateString())
            ->all();

        $week ??= $weeks[0] ?? null;
        $metrics = $week === null ? collect() : $this->metricsFor($employees->modelKeys(), $week);
        [$with, $without] = $employees->partition(fn (Employee $employee) => $metrics->has($employee->id));

        return [
            'weeks' => $weeks,
            'week' => $week,
            'paystubs' => $with->map(fn (Employee $employee) => $this->build($employee, $metrics[$employee->id]))->values()->all(),
            'without_paystub' => $without->map(fn (Employee $employee) => [
                'employee_id' => $employee->id,
                'name' => $this->name($employee),
            ])->values()->all(),
        ];
    }

    /** One active employee's paystub, or a 404 when they are not at the store or have no metrics that week. */
    public function forEmployee(Store $store, int $employeeId, string $week): array
    {
        $employee = $this->activeEmployees($store)->findOrFail($employeeId);
        $metric = $this->metricsFor([$employee->id], $week)->get($employee->id)
            ?? throw (new ModelNotFoundException())->setModel(EmployeeMetric::class);

        return $this->build($employee, $metric);
    }

    /** Everyone whose latest assignment is this store and whose latest status is active. */
    private function activeEmployees(Store $store): Builder
    {
        return Employee::query()
            ->with(['ids' => fn ($query) => $query->where('id_type_id', self::EMPLOYEE_CODE_ID_TYPE)->orderBy('id')])
            ->whereHas('latestStore', fn (Builder $query) => $query->where('store_id', $store->id))
            ->whereHas('latestStatus', fn (Builder $query) => $query->whereIn('status', [
                EmployeeStatus::Hired->value,
                EmployeeStatus::Rehired->value,
            ]))
            ->orderBy('first_name')
            ->orderBy('last_name');
    }

    /**
     * @param  array<int, int>  $employeeIds
     * @return Collection<int, EmployeeMetric>
     */
    private function metricsFor(array $employeeIds, string $week): Collection
    {
        return EmployeeMetric::query()
            ->with('values.column')
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('metric_date', $week)
            ->get()
            ->keyBy('employee_id');
    }

    /** @return array<string, mixed> */
    private function build(Employee $employee, EmployeeMetric $metric): array
    {
        $values = $metric->values->keyBy(fn ($value) => $value->column->key);
        $number = fn (string $key): float => $this->numeric($values->get($key)) ?? 0.0;
        $position = $values->get('position')?->value;

        $totalHours = $number('total_hours');
        $regularHours = min($totalHours, self::REGULAR_HOURS);
        $overtimeHours = max($totalHours - self::REGULAR_HOURS, 0);
        $basePay = $number('base_pay');
        $overtimeRate = $this->overtimeRate($position, $this->numeric($values->get('final_score')));
        // The "Performance Bonus" metric is a rate per hour, not an amount.
        $performanceRate = $number('performance_bonus');
        $performanceScore = $number('performance_score');

        $earnings = [
            'regular' => $regularHours * $basePay,
            'overtime' => $overtimeHours * $basePay * $overtimeRate,
            'performance' => $performanceScore * $performanceRate * ($regularHours + $overtimeHours * $overtimeRate),
            'tips' => $number('total_tips'),
            'money_owed' => $number('money_owed') + $number('store_operation_costs'),
            'positive' => $number('positive'),
            'labor_profit' => $number('team_profit_sharing'),
            'bread_profit' => $number('bread_boost_bonus'),
            'company_support' => $number('tax_allowans'),
        ];
        $deductions = [
            'rent' => $number('rent_pmt'),
            'phone' => $number('phone_pmt'),
            'utilities' => $number('utilities'),
            'other_loans' => $number('others'),
            'company_loan' => $number('company_loan'),
            'legal_loan' => $number('legal'),
            'car_loan' => $number('car'),
        ];

        $gross = array_sum($earnings);
        $totalDeductions = array_sum($deductions);
        // No tax yet is not zero tax: without it there is no net pay to show.
        $tax = $this->numeric($values->get('total_tax'));
        $weekStart = CarbonImmutable::parse($metric->metric_date);

        return [
            'employee_id' => $employee->id,
            'employee_code' => $employee->ids->first()?->id_value,
            'name' => $this->name($employee),
            'position' => $position,
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekStart->addDays(6)->toDateString(),
            'check_date' => $weekStart->addDays(self::CHECK_DATE_DAYS)->toDateString(),
            'total_hours' => round($totalHours, 2),
            'regular_hours' => round($regularHours, 2),
            'overtime_hours' => round($overtimeHours, 2),
            'base_pay' => round($basePay, 2),
            'overtime_rate' => round($overtimeRate, 2),
            'performance_rate' => round($performanceRate, 2),
            'performance_score' => round($performanceScore, 4),
            'earnings' => array_map(fn (float $amount) => round($amount, 2), $earnings),
            'gross_pay' => round($gross, 2),
            'total_tax' => $tax === null ? null : round($tax, 2),
            'deductions' => array_map(fn (float $amount) => round($amount, 2), $deductions),
            'total_deductions' => round($totalDeductions, 2),
            'net_pay' => $tax === null ? null : round($gross - $tax - $totalDeductions, 2),
        ];
    }

    /** The import keeps a percentage as text only: "90.00%" has no numeric value and is read here as 0.9. */
    private function numeric(?EmployeeMetricValue $value): ?float
    {
        if ($value?->value_numeric !== null) {
            return (float) $value->value_numeric;
        }

        $percent = str_replace([',', ' '], '', (string) $value?->value);

        return str_ends_with($percent, '%') && is_numeric(rtrim($percent, '%')) ? (float) rtrim($percent, '%') / 100 : null;
    }

    private function overtimeRate(?string $position, ?float $finalScore): float
    {
        foreach (self::FINAL_SCORE_RATE_POSITIONS as $title) {
            if ($finalScore !== null && stripos((string) $position, $title) !== false) {
                return $finalScore;
            }
        }

        return self::OVERTIME_RATE;
    }

    private function name(Employee $employee): string
    {
        return trim(preg_replace('/\s+/', ' ', "{$employee->first_name} {$employee->middle_name} {$employee->last_name}"));
    }
}
