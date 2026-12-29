<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;
use ZipArchive;

/** Expected amounts are worked by hand from the payroll workbook's Check Stub formulas. */
class PaystubTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private const URL = '/api/v1/stores/03795-00015/paystubs';

    private const WEEK = '2026-12-15';

    private array $columns = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeAuthServer();

        $stamp = ['created_at' => now(), 'updated_at' => now()];
        DB::table('stores')->insert([
            ['id' => 1, 'store_number' => '03795-00015', ...$stamp],
            ['id' => 2, 'store_number' => '03795-00020', ...$stamp],
        ]);
        DB::table('id_types')->insert([['id' => 1, 'label' => 'Main', ...$stamp], ['id' => 2, 'label' => 'Clock', ...$stamp]]);

        // id, name, store, latest status
        foreach ([[1, 'Ann', 1, 'hired'], [2, 'Bob', 1, 'rehired'], [3, 'Cy', 1, 'terminated'], [4, 'Dee', 2, 'hired'], [5, 'Eve', 1, 'hired']] as [$id, $name, $store, $status]) {
            DB::table('employees')->insert(['id' => $id, 'first_name' => $name, 'last_name' => 'Lee', 'gender' => 'female', 'ssn' => 'x', 'employment_type' => 'W2', ...$stamp]);
            DB::table('employee_stores')->insert(['employee_id' => $id, 'store_id' => $store, 'effective_date' => '2026-01-01', ...$stamp]);
            DB::table('employee_status_histories')->insert([
                ['employee_id' => $id, 'store_id' => $store, 'status' => 'hired', 'effective_date' => '2026-01-01', ...$stamp],
                ['employee_id' => $id, 'store_id' => $store, 'status' => $status, 'effective_date' => '2026-06-01', ...$stamp],
            ]);
            DB::table('employee_ids')->insert([
                ['employee_id' => $id, 'id_type_id' => 2, 'id_value' => "9{$id}", ...$stamp],
                ['employee_id' => $id, 'id_type_id' => 1, 'id_value' => "10{$id}", ...$stamp],
            ]);
        }

        $this->metrics(1, self::WEEK, [
            'position' => 'Assistant Manager - AT', 'hourly_pay' => 21.38, 'total_hours' => 60, 'base_pay' => 13, 'performance_bonus' => 1,
            'performance_score' => 0.9, 'final_score' => 1.9, 'total_tips' => 31.92, 'money_owed' => 5, 'store_operation_costs' => 7,
            'positive' => 3, 'team_profit_sharing' => 4, 'bread_boost_bonus' => 2, 'tax_allowans' => 112, 'amazon_wm_others' => 500, 'extra_pay' => 500,
            'total_tax' => 194.88, 'rent_pmt' => 10, 'phone_pmt' => 20, 'utilities' => 30, 'others' => 1, 'company_loan' => 2, 'legal' => 3, 'car' => 4,
        ]);
        $this->metrics(1, '2026-12-08', ['total_hours' => 10, 'base_pay' => 10]);
        $this->metrics(2, self::WEEK, ['position' => 'Shift Manager - AT', 'total_hours' => 50, 'base_pay' => 10, 'performance_bonus' => 0, 'final_score' => 1.9]);
        $this->metrics(3, self::WEEK, ['total_hours' => 10, 'base_pay' => 10, 'total_tax' => 0]);
        $this->metrics(4, self::WEEK, ['total_hours' => 10, 'base_pay' => 10, 'total_tax' => 0]);
    }

    private function metrics(int $employee, string $week, array $values): void
    {
        $stamp = ['created_at' => now(), 'updated_at' => now()];
        $metric = DB::table('employee_metrics')->insertGetId(['employee_id' => $employee, 'metric_date' => $week, 'store_number' => '15', ...$stamp]);
        foreach ($values as $key => $value) {
            $this->columns[$key] ??= DB::table('employee_metric_columns')->insertGetId(['key' => $key, 'label' => $key, ...$stamp]);
            DB::table('employee_metric_values')->insert([
                'employee_metric_id' => $metric, 'column_id' => $this->columns[$key],
                'value' => (string) $value, 'value_numeric' => is_string($value) ? null : $value, ...$stamp,
            ]);
        }
    }

    public function test_the_paystub_follows_the_check_stub_formulas(): void
    {
        $response = $this->getJson(self::URL, $this->headers())->assertOk();
        $ann = $response->json('paystubs.0');

        $this->assertSame([self::WEEK, '2026-12-08'], $response->json('weeks'));
        $this->assertSame(self::WEEK, $response->json('week'));
        $this->assertSame(['Net pay', 'Pago neto', 'صافي الدخل'], array_column($response->json('labels'), 'net_pay'));
        $this->assertSame(['101', 'Ann Lee', '2026-12-15', '2026-12-21', '2026-12-25'], [$ann['employee_code'], $ann['name'], $ann['week_start'], $ann['week_end'], $ann['check_date']]);
        // 40 × 13; 20 × 13 × 1.5; 0.9 × 1 × (40 + 20 × 1.5); money owed + store operation costs.
        $this->assertEquals([
            'regular' => 520, 'overtime' => 390, 'performance' => 63, 'tips' => 31.92, 'money_owed' => 12,
            'positive' => 3, 'labor_profit' => 4, 'bread_profit' => 2, 'company_support' => 112,
        ], $ann['earnings']);
        $this->assertEquals(1137.92, $ann['gross_pay']);
        $this->assertEquals(70, $ann['total_deductions']);
        $this->assertEquals(873.04, $ann['net_pay']);
    }

    public function test_shift_managers_at_use_the_final_score_and_missing_tax_leaves_no_net_pay(): void
    {
        $bob = $this->getJson(self::URL.'?week='.self::WEEK, $this->headers())->assertOk()->json('paystubs.1');

        $this->assertEquals(1.9, $bob['overtime_rate']);
        $this->assertEquals(590, $bob['gross_pay']);
        $this->assertNull($bob['total_tax']);
        $this->assertNull($bob['net_pay']);
    }

    public function test_a_score_imported_as_a_percentage_pays_the_bonus(): void
    {
        $this->metrics(1, '2026-12-22', [
            'position' => 'Assistant Manager - AT', 'total_hours' => 64.55, 'base_pay' => 13.5, 'performance_bonus' => 2,
            'performance_score' => '100%', 'total_tips' => 65.15, 'money_owed' => 5.36, 'tax_allowans' => 124, 'total_tax' => 200.09,
        ]);

        $stub = collect($this->getJson(self::URL.'?week=2026-12-22', $this->headers())->assertOk()->json('paystubs'))->firstWhere('employee_id', 1);

        $this->assertEquals(1, $stub['performance_score']);
        $this->assertEquals(153.65, $stub['earnings']['performance']);
        $this->assertEquals(1385.3, $stub['gross_pay']);
        $this->assertEquals(1185.21, $stub['net_pay']);
    }

    public function test_only_the_stores_active_employees_are_listed(): void
    {
        $response = $this->getJson(self::URL.'?week='.self::WEEK, $this->headers())->assertOk();

        $this->assertSame([1, 2], array_column($response->json('paystubs'), 'employee_id'));
        $this->assertSame([5], array_column($response->json('without_paystub'), 'employee_id'));
    }

    public function test_a_pdf_opens_in_every_language_and_not_for_other_stores_or_former_employees(): void
    {
        foreach (['en', 'es', 'ar'] as $language) {
            $pdf = $this->get(self::URL.'/1/pdf?week='.self::WEEK.'&lang='.$language, $this->headers())->assertOk();
            $this->assertStringStartsWith('%PDF', $pdf->getContent());
        }

        $this->getJson(self::URL.'/3/pdf?week='.self::WEEK.'&lang=en', $this->headers())->assertNotFound();
        $this->getJson(self::URL.'/4/pdf?week='.self::WEEK.'&lang=en', $this->headers())->assertNotFound();
        $this->getJson(self::URL.'/5/pdf?week='.self::WEEK.'&lang=en', $this->headers())->assertNotFound();
        $this->getJson(self::URL.'/1/pdf?week='.self::WEEK.'&lang=fr', $this->headers())->assertUnprocessable();
    }

    public function test_the_printed_paystub_leaves_out_what_is_zero(): void
    {
        [$ann, $bob] = $this->getJson(self::URL, $this->headers())->assertOk()->json('paystubs');
        $print = fn (array $stub) => $this->view('paystubs.pdf', ['stub' => $stub, 'language' => 'en', 'company' => 'X']);

        $print($ann)->assertSee('Performance bonus')->assertSee('Company support')->assertDontSee('non-taxed')
            ->assertSee('Total taxes')->assertSee('Car loan')->assertSee('Total deductions')
            ->assertSeeInOrder(['Total', '$1,137.92', 'Total taxes', 'Total deductions', 'Net pay', '$873.04']);
        $print(array_replace_recursive($ann, ['deductions' => ['car_loan' => 0]]))->assertSee('Rent')->assertDontSee('Car loan');
        // Taxes not entered yet stay marked; zero taxes and zero deductions go with their sections.
        $print($bob)->assertSee('Regular hours')->assertDontSee('Performance bonus')->assertDontSee('Tips')
            ->assertSee('Taxes not entered yet')->assertDontSee('Deductions')->assertDontSee('Total deductions');
        $print([...$bob, 'total_tax' => 0, 'net_pay' => 590])->assertDontSee('Total taxes')->assertDontSee('$0.00');
    }

    public function test_the_zip_holds_one_pdf_per_active_employee(): void
    {
        $response = $this->get(self::URL.'/zip?week='.self::WEEK.'&lang=es', $this->headers())
            ->assertOk()
            ->assertDownload('paystubs-03795-00015-2026-12-15-es.zip');

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $names = [$zip->getNameIndex(0), $zip->getNameIndex(1)];
        $this->assertSame(2, $zip->numFiles);
        $this->assertStringStartsWith('%PDF', $zip->getFromIndex(0));
        $zip->close();
        $this->assertSame(['Ann Lee 101 2026-12-15.pdf', 'Bob Lee 102 2026-12-15.pdf'], $names);

        $this->getJson(self::URL.'/zip?week=2026-01-06&lang=es', $this->headers())->assertNotFound();
    }

    public function test_it_is_refused_without_authorization(): void
    {
        $this->tokenAuthorized = false;

        foreach (['', '/zip', '/1/pdf'] as $path) {
            $this->getJson(self::URL.$path.'?week='.self::WEEK.'&lang=en', $this->headers())->assertForbidden();
        }
    }

    public function test_every_language_has_every_label(): void
    {
        $keys = array_keys(require lang_path('en/paystub.php'));

        foreach (['es', 'ar'] as $language) {
            $this->assertSame($keys, array_keys(require lang_path($language.'/paystub.php')));
        }
    }
}
