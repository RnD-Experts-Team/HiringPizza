<?php

namespace App\Services;

use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use RuntimeException;
use ZipArchive;

/**
 * Prints paystubs in English, Spanish or Arabic. mPDF rather than dompdf:
 * dompdf neither joins Arabic letters nor lays a page out right to left.
 */
class PaystubPdfService
{
    /** @param array<string, mixed> $stub */
    public function pdf(array $stub, string $language): string
    {
        $tempDir = storage_path('framework/cache/mpdf');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'Letter',
            'tempDir' => $tempDir,
            'margin_left' => 12,
            'margin_right' => 12,
            'margin_top' => 12,
            'margin_bottom' => 12,
            'default_font' => $language === 'ar' ? 'xbriyaz' : 'dejavusans',
        ]);
        $mpdf->SetDirectionality($language === 'ar' ? 'rtl' : 'ltr');
        $mpdf->SetTitle(__('paystub.title', [], $language).' - '.$stub['name']);
        $mpdf->WriteHTML(view('paystubs.pdf', [
            'stub' => $stub,
            'language' => $language,
            'company' => config('paystubs.company_name'),
        ])->render());

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    /**
     * One PDF per paystub. Returns the path of a temporary file the caller deletes.
     *
     * @param  list<array<string, mixed>>  $stubs
     */
    public function zip(array $stubs, string $language): string
    {
        $path = tempnam(sys_get_temp_dir(), 'paystubs');
        $zip = new ZipArchive();

        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create the paystubs zip.');
        }

        foreach ($stubs as $stub) {
            $zip->addFromString($this->filename($stub), $this->pdf($stub, $language));
        }

        $zip->close();

        return $path;
    }

    /** The employee's name and number, so two people with one name never overwrite each other. */
    public function filename(array $stub): string
    {
        $name = trim(preg_replace('/[^\pL\pN \-]+/u', '', $stub['name']));

        return sprintf('%s %s %s.pdf', $name, $stub['employee_code'] ?? 'E'.$stub['employee_id'], $stub['week_start']);
    }
}
