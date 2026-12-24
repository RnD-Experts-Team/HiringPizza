<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/{hiring,separation}-requests/export/csv behind auth.secret.key.
 */
class WorkflowRequestExportTest extends TestCase
{
    use RefreshDatabase;

    private const HIRING = '/api/hiring-requests/export/csv';

    private const SEPARATION = '/api/separation-requests/export/csv';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.x_secret_key' => 'test-secret']);
        $this->seedData();
    }

    private function seedData(): void
    {
        $this->insert('stores', ['id' => 1, 'store_number' => '03795-00044']);
        $this->insert('stores', ['id' => 2, 'store_number' => '03795-00042']);
        $this->insert('users', ['id' => 1, 'name' => 'Mia Manager', 'email' => 'mia@example.com']);
        $this->insert('employees', [
            'id' => 1, 'first_name' => 'Ann', 'middle_name' => null, 'last_name' => 'Lee',
            'gender' => 'male', 'ssn' => 'secret-1', 'employment_type' => 'W2',
        ]);

        $this->insert('hiring_requests', ['id' => 1, 'store_id' => 1, 'user_id' => 1, 'employees_needed' => 2, 'desired_start_date' => '2026-03-01', 'final_notes' => '=1+1'], '2026-02-10 09:00:00');
        $this->insert('hiring_requests', ['id' => 2, 'store_id' => 2, 'user_id' => 1, 'employees_needed' => 1, 'desired_start_date' => '2026-05-01'], '2026-04-10 09:00:00');
        $this->insert('hiring_request_candidates', ['hiring_request_id' => 1, 'name' => 'Cal', 'phone' => '+1 555-0100', 'email' => 'cal@example.com']);
        $this->insert('hiring_request_positions', ['hiring_request_id' => 1, 'shift_type' => 'AM', 'availability_type' => 'weekday', 'notes' => 'opener']);
        $this->insert('hiring_request_decisions', ['id' => 1, 'hiring_request_id' => 1, 'user_id' => 1, 'number_hired' => 1, 'completed_at' => '2026-02-20 10:00:00'], '2026-02-20 10:00:00');
        $this->insert('hiring_request_decision_employees', ['hiring_request_decision_id' => 1, 'employee_id' => 1]);

        $this->insert('separation_requests', [
            'id' => 1, 'store_id' => 1, 'user_id' => 1, 'employee_id' => 1, 'separation_type' => 'resignation',
            'final_working_day' => '2026-03-15', 'resignation_reason' => 'relocation', 'resignation_reason_details' => 'Moving, "far" away',
        ], '2026-03-01 09:00:00');
        $this->insert('separation_request_decisions', ['separation_request_id' => 1, 'user_id' => 1, 'decision' => 'rejected', 'notes' => 'old'], '2026-03-02 09:00:00');
        $this->insert('separation_request_decisions', ['separation_request_id' => 1, 'user_id' => 1, 'decision' => 'completed', 'notes' => 'new'], '2026-03-03 09:00:00');
    }

    private function insert(string $table, array $row, ?string $createdAt = null): void
    {
        $at = $createdAt ?? now();

        DB::table($table)->insert($row + ['created_at' => $at, 'updated_at' => $at]);
    }

    /** @return array<int, array<string, string>> */
    private function csv(string $url): array
    {
        $response = $this->get($url, ['X-Secret-Key' => 'test-secret'])->assertOk();

        $lines = array_filter(explode("\n", $response->streamedContent()), 'strlen');
        $rows = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), array_values($lines));
        $headers = array_shift($rows);

        return array_map(fn (array $row) => array_combine($headers, $row), $rows);
    }

    public function test_both_require_the_secret_key(): void
    {
        foreach ([self::HIRING, self::SEPARATION] as $url) {
            $this->get($url)->assertUnauthorized();
            $this->get($url, ['X-Secret-Key' => 'wrong'])->assertUnauthorized();
        }
    }

    public function test_hiring_rows_are_newest_first_with_their_details(): void
    {
        [$pending, $done] = $this->csv(self::HIRING);

        $this->assertSame(['2', 'pending', ''], [$pending['Request ID'], $pending['Status'], $pending['Number Hired']]);
        $this->assertSame('03795-00044', $done['Store Number']);
        $this->assertSame('Mia Manager', $done['Requested By']);
        $this->assertSame('AM weekday (opener)', $done['Positions']);
        $this->assertSame('Cal | +1 555-0100 | cal@example.com', $done['Candidates']);
        $this->assertSame("'=1+1", $done['Final Notes']);
        $this->assertSame('completed', $done['Status']);
        $this->assertSame('1', $done['Number Hired']);
        $this->assertSame('Ann Lee', $done['Hired Employees']);
    }

    public function test_separation_rows_carry_the_latest_decision(): void
    {
        $rows = $this->csv(self::SEPARATION);

        $this->assertCount(1, $rows);
        $this->assertSame('Ann Lee', $rows[0]['Employee Name']);
        $this->assertSame('resignation', $rows[0]['Separation Type']);
        $this->assertSame('relocation', $rows[0]['Reason']);
        $this->assertSame('Moving, "far" away', $rows[0]['Reason Details']);
        $this->assertSame('completed', $rows[0]['Status']);
        $this->assertSame('new', $rows[0]['Decision Notes']);
    }

    public function test_filters_by_store_and_request_date(): void
    {
        $this->assertCount(1, $this->csv(self::HIRING.'?store_number=03795-00042'));
        $this->assertCount(1, $this->csv(self::HIRING.'?from=2026-02-10&to=2026-02-10'));
        $this->assertCount(2, $this->csv(self::HIRING.'?store_number=&from=&to='));
        $this->assertCount(0, $this->csv(self::SEPARATION.'?from=2026-03-02'));
    }

    public function test_bad_filters_are_rejected(): void
    {
        $headers = ['X-Secret-Key' => 'test-secret'];

        $this->getJson(self::HIRING.'?store_number=nope', $headers)->assertUnprocessable();
        $this->getJson(self::SEPARATION.'?from=2026-05-01&to=2026-04-01', $headers)->assertUnprocessable();
    }
}
