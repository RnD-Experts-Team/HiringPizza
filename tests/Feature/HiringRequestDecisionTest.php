<?php

namespace Tests\Feature;

use App\Models\HiringRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * Creating a hiring request, then hiring in parts, rejecting or closing it.
 * Request 1 needs 3 employees; employees 1 to 4 exist.
 */
class HiringRequestDecisionTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private const STORE = '03795-00041';

    private const URL = '/api/v1/stores/'.self::STORE.'/hiring-requests';

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer();

        $this->insert('stores', ['id' => 1, 'store_number' => self::STORE]);
        foreach ([1, 2, 3, 4] as $id) {
            $this->insert('employees', [
                'id' => $id, 'first_name' => 'E'.$id, 'last_name' => 'Test',
                'gender' => 'male', 'ssn' => 'secret-'.$id, 'employment_type' => 'W2',
            ]);
        }
        $this->insert('hiring_requests', ['id' => 1, 'store_id' => 1, 'user_id' => 9, 'employees_needed' => 3]);
    }

    private function insert(string $table, array $row): void
    {
        DB::table($table)->insert($row + ['created_at' => now(), 'updated_at' => now()]);
    }

    private function decide(array $body): TestResponse
    {
        return $this->postJson(self::URL.'/1/decision', $body, $this->headers());
    }

    private function hire(int ...$ids): TestResponse
    {
        return $this->decide(['decision' => 'hired', 'number_hired' => count($ids), 'employee_ids' => $ids]);
    }

    /** @return array<string, mixed> */
    private function row(string $query = ''): array
    {
        $response = $this->getJson('/api/v1/requests?request_type=hiring&storeIds[]='.self::STORE.$query, $this->headers())->assertOk();

        return $response->json('hiring.data.0') ?? $response->json('data.hiring.data.0') ?? [];
    }

    private function assertProgress(string $status, int $hired, int $remaining, ?string $decision): void
    {
        $row = $this->row();

        $this->assertSame(
            [$status, 3, $hired, $remaining, $decision],
            [$row['workflow_status'], $row['employees_needed'], $row['total_hired'], $row['remaining'], $row['latest_decision']['decision'] ?? null],
        );
    }

    private function lastNotification(): string
    {
        return (string) DB::table('hiring_outbox_events')->orderByDesc('created_at')->get()
            ->map(fn ($event) => json_encode($event))->implode("\n");
    }

    private function createBody(string $availability): array
    {
        return [
            'employees_needed' => 1,
            'positions' => [['shift_type' => 'AM', 'availability_type' => $availability, 'notes' => 'opener']],
        ];
    }

    public function test_a_request_is_created_without_a_desired_start_date(): void
    {
        $this->postJson(self::URL, $this->createBody('weekday'), $this->headers())->assertCreated();

        $this->assertNull(HiringRequest::query()->latest('id')->first()->desired_start_date);
    }

    public function test_a_desired_start_date_from_an_older_caller_is_ignored(): void
    {
        $this->postJson(self::URL, $this->createBody('weekend') + ['desired_start_date' => '2030-01-01'], $this->headers())->assertCreated();

        $this->assertNull(HiringRequest::query()->latest('id')->first()->desired_start_date);
    }

    public function test_open_availability_is_refused_on_new_requests_but_old_ones_still_load(): void
    {
        $this->postJson(self::URL, $this->createBody('open_availability'), $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('positions.0.availability_type');

        $this->insert('hiring_request_positions', ['hiring_request_id' => 1, 'shift_type' => 'AM', 'availability_type' => 'open_availability', 'notes' => 'old']);
        $this->assertSame('open_availability', $this->row()['hiring_request']['positions'][0]['availability_type']);
    }

    public function test_a_partly_hired_request_stays_open_until_everyone_is_hired(): void
    {
        $this->assertProgress('pending', 0, 3, null);

        $this->hire(1)->assertCreated();
        $this->assertProgress('pending', 1, 2, 'hired');
        $this->assertStringContainsString('1 of 3 hired', $this->lastNotification());
        $this->assertNotEmpty($this->row('&workflow_status=pending'));

        $this->hire(2, 3)->assertCreated();
        $this->assertProgress('completed', 3, 0, 'completed');

        $this->hire(4)->assertUnprocessable()->assertJsonValidationErrors('decision');
    }

    public function test_a_caller_that_sends_no_decision_is_hiring(): void
    {
        $this->decide(['number_hired' => 1, 'employee_ids' => [1]])->assertCreated()->assertJsonPath('data.decision', 'hired');
    }

    public function test_it_refuses_more_hires_than_needed_and_the_same_employee_twice(): void
    {
        $this->hire(1, 2, 3, 4)->assertUnprocessable()->assertJsonValidationErrors('employee_ids');

        $this->hire(1)->assertCreated();
        $this->hire(1)->assertUnprocessable()->assertJsonValidationErrors('employee_ids');
        $this->hire(2, 3, 4)->assertUnprocessable()->assertJsonValidationErrors('employee_ids');

        $this->assertProgress('pending', 1, 2, 'hired');
    }

    public function test_rejecting_needs_a_reason_and_is_final(): void
    {
        $this->decide(['decision' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('notes');
        $this->decide(['decision' => 'rejected', 'notes' => '   '])->assertUnprocessable()->assertJsonValidationErrors('notes');

        $this->decide(['decision' => 'rejected', 'notes' => 'No budget'])->assertCreated();

        $this->assertProgress('rejected', 0, 3, 'rejected');
        $this->assertSame('No budget', $this->row()['latest_decision']['notes']);
        $this->assertStringContainsString('was rejected: No budget', $this->lastNotification());

        $this->hire(1)->assertUnprocessable();
        $this->decide(['decision' => 'rejected', 'notes' => 'again'])->assertUnprocessable();
    }

    public function test_a_request_with_hires_is_closed_early_not_rejected(): void
    {
        $this->hire(1)->assertCreated();
        $this->decide(['decision' => 'rejected', 'notes' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('decision');

        $this->decide(['decision' => 'closed'])->assertCreated();

        $this->assertProgress('completed', 1, 2, 'completed');
        $this->assertStringContainsString('closed with 1 of 3 hired', $this->lastNotification());
        $this->hire(2)->assertUnprocessable();
    }

    public function test_a_request_with_no_hires_cannot_be_closed(): void
    {
        $this->decide(['decision' => 'closed'])->assertUnprocessable()->assertJsonValidationErrors('decision');
    }

    public function test_an_unknown_decision_is_refused(): void
    {
        $this->decide(['decision' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('decision');
    }

    public function test_the_report_and_export_add_up_every_hire(): void
    {
        $this->hire(1);
        $this->hire(2, 3);
        $this->insert('hiring_requests', ['id' => 2, 'store_id' => 1, 'user_id' => 9, 'employees_needed' => 1]);
        $this->postJson(self::URL.'/2/decision', ['decision' => 'rejected', 'notes' => 'No budget'], $this->headers())->assertCreated();

        $rows = (new \App\Reports\Datasets\HiringRequestsDataset)->baseQuery()
            ->orderBy('hiring_requests.id')
            ->get(['decision_totals.hired', 'decision_totals.rejected', 'decision_totals.finished_at']);
        $this->assertSame([[3, 0], [0, 1]], $rows->map(fn ($r) => [(int) $r->hired, (int) $r->rejected])->all());

        config(['services.x_secret_key' => 'test-secret']);
        $csv = $this->get('/api/hiring-requests/export/csv', ['X-Secret-Key' => 'test-secret'])->assertOk()->streamedContent();
        $this->assertStringContainsString('E1 Test; E2 Test; E3 Test', str_replace('"', '', $csv));
        $this->assertStringContainsString('No budget', $csv);
        $this->assertStringContainsString('rejected', $csv);
    }
}
