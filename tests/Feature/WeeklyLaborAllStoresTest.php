<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Store;
use App\Services\LaborReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * GET api/v1/labor/weekly — labor % and overtime for every store for one
 * Tue–Mon week, for the Data project's incentives scorecard.
 */
class WeeklyLaborAllStoresTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/labor/weekly';

    private const SECRET = 'test-secret';

    private int $hoursColumnId;

    private int $laborColumnId;

    /**
     * RefreshDatabase migrates whatever the default connection is. phpunit.xml
     * points it at sqlite :memory:, but refuse outright if something (a cached
     * config, an exported DB_CONNECTION) ever points it at the real MySQL.
     */
    protected function beforeRefreshingDatabase()
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('Refusing to migrate a non-sqlite database in tests.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.x_secret_key', self::SECRET);

        $this->hoursColumnId = DB::table('employee_metric_columns')->insertGetId([
            'key' => 'total_hours', 'label' => 'Total Hours', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->laborColumnId = DB::table('employee_metric_columns')->insertGetId([
            'key' => 'labor', 'label' => 'Labor', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_returns_labor_and_overtime_for_every_store(): void
    {
        $a = $this->makeStore(990001, '03795-00001');
        $b = $this->makeStore(990002, '03798-00001');

        // Store A: 45h (5 OT) split over two days, plus 30h. Labor 25%.
        $e1 = $this->makeEmployee($a);
        $this->metric($e1, '2026-11-10', hours: 25, labor: 0.25);
        $this->metric($e1, '2026-11-16', hours: 20, labor: 0.25);
        $this->metric($e1, '2026-11-17', hours: 10, labor: 0.99); // next week: ignored
        $e2 = $this->makeEmployee($a);
        $this->metric($e2, '2026-11-12', hours: 30, labor: 0.25);

        // Store B: 62h (22 OT) + 41.5h (1.5 OT). Labor avg of 20% and 22%.
        $e3 = $this->makeEmployee($b);
        $this->metric($e3, '2026-11-11', hours: 62, labor: 0.20);
        $e4 = $this->makeEmployee($b);
        $this->metric($e4, '2026-11-11', hours: 41.5, labor: 0.22);

        $response = $this->getJson(self::URL . '?week_start=2026-11-10', ['X-Secret-Key' => self::SECRET])
            ->assertOk()
            ->assertJsonPath('week_start', '2026-11-10')
            ->assertJsonPath('week_end', '2026-11-16');

        $stores = collect($response->json('stores'))->keyBy('store_number');

        $this->assertEquals([
            'store_number' => '03795-00001',
            'labor_percent' => 25.0,
            'overtime_hours' => 5.0,
            'total_hours' => 75.0,
            'employees_with_hours' => 2,
        ], $stores['03795-00001']);

        $this->assertEquals([
            'store_number' => '03798-00001',
            'labor_percent' => 21.0,
            'overtime_hours' => 23.5,
            'total_hours' => 103.5,
            'employees_with_hours' => 2,
        ], $stores['03798-00001']);

        // Same numbers as the existing per-store labor report for that week.
        $single = app(LaborReportService::class)->getLaborReport($b, '2026-11-10');
        $this->assertEquals($single['labor']['highlights']['average_labor_percent'], $stores['03798-00001']['labor_percent']);
        $this->assertEquals($single['labor']['highlights']['total_hours'], $stores['03798-00001']['total_hours']);
        $this->assertEquals(
            collect($single['overtime']['over_40_hours'])->sum('overtime_hours'),
            $stores['03798-00001']['overtime_hours']
        );
    }

    public function test_store_with_no_hours_is_listed_with_zeros(): void
    {
        $store = $this->makeStore(990003, '03800-00001');
        $this->makeEmployee($store); // on the roster, no metrics imported

        $this->getJson(self::URL . '?week_start=2026-11-10', ['X-Secret-Key' => self::SECRET])
            ->assertOk()
            ->assertExactJson([
                'week_start' => '2026-11-10',
                'week_end' => '2026-11-16',
                'stores' => [[
                    'store_number' => '03800-00001',
                    'labor_percent' => null,
                    'overtime_hours' => 0,
                    'total_hours' => 0,
                    'employees_with_hours' => 0,
                ]],
            ]);
    }

    /** Hours follow the employee's store assignment as of the week's Monday. */
    public function test_mid_week_transfer_counts_toward_the_store_held_at_week_end(): void
    {
        $from = $this->makeStore(990001, '03795-00001');
        $to = $this->makeStore(990002, '03798-00001');

        $employee = $this->makeEmployee($from);
        $this->assignStore($employee, $to, '2026-11-13');
        $this->metric($employee, '2026-11-11', hours: 20, labor: 0.3);
        $this->metric($employee, '2026-11-14', hours: 25, labor: 0.3);

        $stores = collect(
            $this->getJson(self::URL . '?week_start=2026-11-10', ['X-Secret-Key' => self::SECRET])->assertOk()->json('stores')
        )->keyBy('store_number');

        $this->assertEquals(0, $stores['03795-00001']['total_hours']);
        $this->assertEquals(45, $stores['03798-00001']['total_hours']);
        $this->assertEquals(5, $stores['03798-00001']['overtime_hours']);
    }

    public function test_week_start_must_be_a_tuesday(): void
    {
        $this->getJson(self::URL . '?week_start=2026-11-11', ['X-Secret-Key' => self::SECRET])
            ->assertStatus(422)
            ->assertJsonValidationErrors('week_start');
    }

    public function test_week_start_is_required_and_must_be_a_date(): void
    {
        $this->getJson(self::URL, ['X-Secret-Key' => self::SECRET])->assertStatus(422);
        $this->getJson(self::URL . '?week_start=11/10/2026', ['X-Secret-Key' => self::SECRET])->assertStatus(422);
    }

    /** No Accept: application/json — still a JSON 422, not a redirect. */
    public function test_validation_error_is_json_even_without_accept_header(): void
    {
        $this->get(self::URL . '?week_start=2026-11-11', ['X-Secret-Key' => self::SECRET])
            ->assertStatus(422)
            ->assertJsonValidationErrors('week_start');
    }

    public function test_missing_or_wrong_secret_is_rejected(): void
    {
        $this->getJson(self::URL . '?week_start=2026-11-10')->assertStatus(401);
        $this->getJson(self::URL . '?week_start=2026-11-10', ['X-Secret-Key' => 'nope'])->assertStatus(401);
    }

    // -------------------------------------------------------------------------

    private function makeStore(int $id, string $storeNumber): Store
    {
        return Store::query()->create(['id' => $id, 'store_number' => $storeNumber]);
    }

    private function makeEmployee(Store $store): Employee
    {
        $employee = Employee::query()->create([
            'first_name' => 'Test',
            'last_name' => 'Employee',
            'gender' => 'male',
            'ssn' => '000-00-0000',
            'employment_type' => 'W2',
        ]);

        $this->assignStore($employee, $store, '2026-01-01');

        DB::table('employee_status_histories')->insert([
            'employee_id' => $employee->id,
            'status' => 'hired',
            'effective_date' => '2026-01-01',
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $employee;
    }

    private function assignStore(Employee $employee, Store $store, string $effective): void
    {
        DB::table('employee_stores')->insert([
            'employee_id' => $employee->id,
            'store_id' => $store->id,
            'effective_date' => $effective,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function metric(Employee $employee, string $date, float $hours, float $labor): void
    {
        $metricId = DB::table('employee_metrics')->insertGetId([
            'employee_id' => $employee->id,
            'metric_date' => $date,
            'store_number' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([$this->hoursColumnId => $hours, $this->laborColumnId => $labor] as $columnId => $value) {
            DB::table('employee_metric_values')->insert([
                'employee_metric_id' => $metricId,
                'column_id' => $columnId,
                'value' => (string) $value,
                'value_numeric' => $value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
