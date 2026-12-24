<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Store;
use App\Models\StorePayrollWeek;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** GET /api/v1/labor/weekly: final labor % per store and week, for Data's store score. */
class WeeklyFinalLaborTest extends TestCase
{
    use RefreshDatabase;

    private int $laborColumnId;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.x_secret_key', 'test-secret');
        $this->laborColumnId = DB::table('employee_metric_columns')->insertGetId([
            'key' => 'labor', 'label' => 'Labor', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_it_averages_each_week_and_uses_the_payroll_sheet_only_without_metrics(): void
    {
        $a = Store::query()->create(['id' => 1, 'store_number' => '03795-00001']);
        $b = Store::query()->create(['id' => 2, 'store_number' => '03795-00002']);
        Store::query()->create(['id' => 3, 'store_number' => '03795-00003']);

        $this->labor($this->employee([[$a, '2026-01-01']]), '2026-11-10', 0.20);
        $this->labor($this->employee([[$a, '2026-01-01']]), '2026-11-16', 0.25);
        $this->labor($this->employee([[$b, '2026-01-01']]), '2026-11-17', 0.30);

        foreach ([[$a, '2026-11-10', 99], [$b, '2026-11-10', 21.456]] as [$store, $week, $percent]) {
            StorePayrollWeek::query()->create(['store_id' => $store->id, 'week_start' => $week, 'week_end' => '2026-11-16', 'labor_percent' => $percent]);
        }

        $this->read('2026-11-10', '2026-11-23')->assertOk()->assertExactJson(['by_store' => [
            '03795-00001' => ['2026-11-10' => 22.5],
            '03795-00002' => ['2026-11-10' => 21.46, '2026-11-17' => 30],
        ]]);
    }

    /** Asking for more weeks must not move an old week's labor to someone's newer store. */
    public function test_a_later_transfer_does_not_change_an_earlier_week(): void
    {
        $a = Store::query()->create(['id' => 1, 'store_number' => '03795-00001']);
        $b = Store::query()->create(['id' => 2, 'store_number' => '03795-00002']);
        $employee = $this->employee([[$a, '2026-01-01'], [$b, '2026-11-18']]);
        $this->labor($employee, '2026-11-11', 0.20);
        $this->labor($employee, '2026-11-19', 0.24);

        $this->read('2026-11-10', '2026-11-23')->assertOk()->assertExactJson(['by_store' => [
            '03795-00001' => ['2026-11-10' => 20],
            '03795-00002' => ['2026-11-17' => 24],
        ]]);
    }

    public function test_it_needs_the_secret_and_a_range(): void
    {
        $this->getJson('/api/v1/labor/weekly?start_date=2026-11-10&end_date=2026-11-16')->assertStatus(401);
        $this->get('/api/v1/labor/weekly', ['X-Secret-Key' => 'test-secret'])->assertStatus(422);
    }

    public function test_data_can_read_several_ranges_in_a_minute(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->read('2026-11-10', '2026-11-16')->assertOk();
        }
    }

    private function read(string $from, string $to): TestResponse
    {
        return $this->getJson("/api/v1/labor/weekly?start_date={$from}&end_date={$to}", ['X-Secret-Key' => 'test-secret']);
    }

    /** @param list<array{0: Store, 1: string}> $stores */
    private function employee(array $stores): Employee
    {
        $employee = Employee::query()->create([
            'first_name' => 'Test', 'last_name' => 'Employee', 'gender' => 'male', 'ssn' => '000-00-0000', 'employment_type' => 'W2',
        ]);
        foreach ($stores as [$store, $date]) {
            DB::table('employee_stores')->insert([
                'employee_id' => $employee->id, 'store_id' => $store->id, 'effective_date' => $date, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $employee;
    }

    private function labor(Employee $employee, string $date, float $labor): void
    {
        $id = DB::table('employee_metrics')->insertGetId([
            'employee_id' => $employee->id, 'metric_date' => $date, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('employee_metric_values')->insert([
            'employee_metric_id' => $id, 'column_id' => $this->laborColumnId, 'value' => (string) $labor, 'value_numeric' => $labor,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
