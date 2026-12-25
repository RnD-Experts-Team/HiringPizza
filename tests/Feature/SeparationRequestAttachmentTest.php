<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;
use ZipArchive;

/** Which files a separation request accepts as attachments. */
class SeparationRequestAttachmentTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private const STORE = '03795-00041';

    /** @var array<int, string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer();
        Storage::fake('public');

        $this->insert('stores', ['id' => 1, 'store_number' => self::STORE]);
        $this->insert('employees', [
            'id' => 1, 'first_name' => 'E1', 'last_name' => 'Test',
            'gender' => 'male', 'ssn' => 'secret-1', 'employment_type' => 'W2',
        ]);
        $this->insert('employee_stores', ['employee_id' => 1, 'store_id' => 1, 'effective_date' => '2026-01-01']);
    }

    protected function tearDown(): void
    {
        array_map(fn (string $path) => @unlink($path), $this->tempFiles);

        parent::tearDown();
    }

    private function insert(string $table, array $row): void
    {
        DB::table($table)->insert($row + ['created_at' => now(), 'updated_at' => now()]);
    }

    private function tempPath(): string
    {
        return $this->tempFiles[] = tempnam(sys_get_temp_dir(), 'sep');
    }

    /**
     * A real upload. UploadedFile::fake() takes its type from the name instead of
     * the content, and the auth middleware cannot send it on as JSON (503).
     */
    private function upload(string $content, string $name, string $clientType = 'application/octet-stream'): UploadedFile
    {
        $path = $this->tempPath();
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, $clientType, null, true);
    }

    private function realZip(string $clientType = 'application/zip', string $content = 'hello'): UploadedFile
    {
        $path = $this->tempPath();
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('proof/letter.txt', $content);
        $zip->close();

        return new UploadedFile($path, 'proof.zip', $clientType, null, true);
    }

    private function submit(UploadedFile ...$files): TestResponse
    {
        return $this->post('/api/v1/stores/'.self::STORE.'/separation-requests', [
            'employee_id' => 1,
            'separation_type' => 'resignation',
            'final_working_day' => '2026-12-31',
            'resignation_reason' => 'relocation',
            'attachments' => $files,
        ], $this->headers() + ['Accept' => 'application/json']);
    }

    /** Windows browsers send the second type. */
    #[DataProvider('zipTypes')]
    public function test_a_zip_is_saved_with_the_request(string $clientType): void
    {
        $this->submit($this->realZip($clientType))->assertCreated();

        $attachment = DB::table('separation_request_attachments')->sole();
        $this->assertSame('proof.zip', $attachment->original_name);
        $this->assertStringEndsWith('.zip', $attachment->file_path);
        Storage::disk('public')->assertExists($attachment->file_path);
    }

    public static function zipTypes(): array
    {
        return [['application/zip'], ['application/x-zip-compressed']];
    }

    public function test_a_zip_can_be_sent_with_other_files(): void
    {
        $this->submit($this->realZip(), $this->upload("%PDF-1.4\n%%EOF", 'letter.pdf', 'application/pdf'))->assertCreated();

        $this->assertDatabaseCount('separation_request_attachments', 2);
    }

    public function test_a_zip_over_20_mb_is_refused(): void
    {
        // Random bytes do not compress, so the zip itself is over the limit.
        $this->submit($this->realZip(content: random_bytes(21 * 1024 * 1024)))
            ->assertStatus(422)
            ->assertJsonPath('errors', ['attachments.0' => ['The attachments.0 field must not be greater than 20480 kilobytes.']]);

        $this->assertDatabaseCount('separation_requests', 0);
    }

    #[DataProvider('refusedFiles')]
    public function test_other_types_are_still_refused(string $content, string $name): void
    {
        $this->submit($this->upload($content, $name))
            ->assertStatus(422)->assertJsonValidationErrors('attachments.0');

        $this->assertDatabaseCount('separation_requests', 0);
    }

    public static function refusedFiles(): array
    {
        $program = 'MZ'.str_repeat("\0", 200);

        return [
            'program' => [$program, 'setup.exe'],
            'program renamed to zip' => [$program, 'proof.zip'],
            'rar' => ["Rar!\x1a\x07\x00".str_repeat("\0", 50), 'files.rar'],
            '7z' => ["7z\xbc\xaf\x27\x1c".str_repeat("\0", 50), 'files.7z'],
        ];
    }
}
