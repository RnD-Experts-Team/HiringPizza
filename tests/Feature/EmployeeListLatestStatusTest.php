<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The employees list (store and global) returns each employee's current status
 * (latest_status) and the one before it (previous_status), and can sort by the
 * current status's effective date.
 *
 * Ann (1): hired 2026-01-05 → terminated 2026-12-10.
 * Bob (2): hired 2026-03-01 only.
 * Cid (3): hired 2026-02-01, then two rows on 2026-06-01 (resigned id 4, rehired id 5):
 *          same date → highest id wins, so current = rehired, previous = resigned.
 */
class EmployeeListLatestStatusTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private const STORE = '03795-00041';

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer();
        $this->seedData();
    }

    private function seedData(): void
    {
        $now = now();

        DB::table('stores')->insert([
            ['id' => 1, 'store_number' => self::STORE, 'created_at' => $now, 'updated_at' => $now],
        ]);

        foreach ([[1, 'Ann'], [2, 'Bob'], [3, 'Cid']] as [$id, $first]) {
            DB::table('employees')->insert([
                'id' => $id, 'first_name' => $first, 'middle_name' => null, 'last_name' => 'Test',
                'gender' => 'male', 'ssn' => 'secret-'.$id, 'employment_type' => 'W2',
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('employee_stores')->insert([
                'employee_id' => $id, 'store_id' => 1, 'effective_date' => '2026-01-01',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        DB::table('employee_status_histories')->insert([
            ['id' => 1, 'employee_id' => 1, 'status' => 'hired', 'effective_date' => '2026-01-05', 'store_id' => 1, 'notes' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'employee_id' => 1, 'status' => 'terminated', 'effective_date' => '2026-12-10', 'store_id' => 1, 'notes' => 'No call no show', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'employee_id' => 2, 'status' => 'hired', 'effective_date' => '2026-03-01', 'store_id' => 1, 'notes' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 6, 'employee_id' => 3, 'status' => 'hired', 'effective_date' => '2026-02-01', 'store_id' => 1, 'notes' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 4, 'employee_id' => 3, 'status' => 'resigned', 'effective_date' => '2026-06-01', 'store_id' => 1, 'notes' => null, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 5, 'employee_id' => 3, 'status' => 'rehired', 'effective_date' => '2026-06-01', 'store_id' => 1, 'notes' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    /**
     * @return array<int, array<string, mixed>> rows keyed by employee id
     */
    private function rowsById(string $url): array
    {
        $rows = $this->getJson($url, $this->headers())->assertOk()->json('data');

        return collect($rows)->keyBy('id')->all();
    }

    public static function listUrls(): array
    {
        return [
            'store list' => ['/api/v1/stores/'.self::STORE.'/employees'],
            'global list' => ['/api/v1/employees?storeIds[]='.self::STORE],
        ];
    }

    #[DataProvider('listUrls')]
    public function test_each_row_has_its_current_status_with_date_store_and_notes(string $url): void
    {
        $ann = $this->rowsById($url)[1];

        $this->assertSame('terminated', $ann['latest_status']['status']);
        $this->assertStringStartsWith('2026-12-10', $ann['latest_status']['effective_date']);
        $this->assertSame('No call no show', $ann['latest_status']['notes']);
        $this->assertSame(self::STORE, $ann['latest_status']['store']['store_number']);
    }

    #[DataProvider('listUrls')]
    public function test_each_row_has_the_status_before_the_current_one(string $url): void
    {
        $rows = $this->rowsById($url);

        $this->assertSame('hired', $rows[1]['previous_status']);
        $this->assertStringStartsWith('2026-01-05', $rows[1]['previous_status_date']);

        $this->assertSame('hired', $rows[2]['latest_status']['status']);
        $this->assertNull($rows[2]['previous_status']);
        $this->assertNull($rows[2]['previous_status_date']);
    }

    #[DataProvider('listUrls')]
    public function test_same_effective_date_is_broken_by_the_highest_id(string $url): void
    {
        $cid = $this->rowsById($url)[3];

        $this->assertSame('rehired', $cid['latest_status']['status']);
        $this->assertSame('resigned', $cid['previous_status']);
    }

    #[DataProvider('listUrls')]
    public function test_it_sorts_by_the_current_status_date_both_ways(string $url): void
    {
        $sep = str_contains($url, '?') ? '&' : '?';

        $asc = $this->getJson($url.$sep.'sort_by=status_date&sort_dir=asc', $this->headers())
            ->assertOk()->json('data.*.id');
        $desc = $this->getJson($url.$sep.'sort_by=status_date&sort_dir=desc', $this->headers())
            ->assertOk()->json('data.*.id');

        // Bob 03-01, Cid 06-01, Ann 12-10
        $this->assertSame([2, 3, 1], $asc);
        $this->assertSame([1, 3, 2], $desc);
    }

    public function test_the_status_filter_still_uses_the_current_status(): void
    {
        $ids = $this->getJson('/api/v1/stores/'.self::STORE.'/employees?status=terminated', $this->headers())
            ->assertOk()->json('data.*.id');

        $this->assertSame([1], $ids);
    }

    public function test_an_unknown_sort_is_rejected(): void
    {
        $this->getJson('/api/v1/stores/'.self::STORE.'/employees?sort_by=nope', $this->headers())
            ->assertUnprocessable();
    }
}
