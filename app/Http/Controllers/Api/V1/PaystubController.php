<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PaystubRequest;
use App\Services\EmployeeWorkflowService;
use App\Services\PaystubPdfService;
use App\Services\PaystubService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

class PaystubController extends Controller
{
    public function __construct(
        private readonly EmployeeWorkflowService $workflowService,
        private readonly PaystubService $paystubService,
        private readonly PaystubPdfService $pdfService,
    ) {
    }

    /** The store's pay weeks and one week's paystubs (the newest week by default). */
    public function index(Request $request, string $storeNumber): JsonResponse
    {
        $validated = $request->validate(['week' => ['nullable', 'date_format:Y-m-d']]);
        $store = $this->workflowService->resolveStoreByNumber($storeNumber);

        return response()->json([
            ...$this->paystubService->forStore($store, $validated['week'] ?? null),
            // The printed labels, so the on-screen paystub reads the same as the PDF.
            'labels' => collect(config('paystubs.languages'))
                ->mapWithKeys(fn (string $language) => [$language => __('paystub', [], $language)]),
        ]);
    }

    public function pdf(PaystubRequest $request, string $storeNumber, int $employee): Response
    {
        $store = $this->workflowService->resolveStoreByNumber($storeNumber);
        $stub = $this->paystubService->forEmployee($store, $employee, $request->validated('week'));
        $filename = $this->pdfService->filename($stub);

        return response($this->pdfService->pdf($stub, $request->validated('lang')), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition('inline', $filename, 'paystub.pdf'),
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** Every active employee's paystub for the week, one PDF each. */
    public function zip(PaystubRequest $request, string $storeNumber): BinaryFileResponse|JsonResponse
    {
        $store = $this->workflowService->resolveStoreByNumber($storeNumber);
        ['week' => $week, 'lang' => $language] = $request->validated();
        $stubs = $this->paystubService->forStore($store, $week)['paystubs'];

        if ($stubs === []) {
            return response()->json(['message' => 'No paystubs for this store and week.'], 404);
        }

        set_time_limit(300);

        return response()
            ->download($this->pdfService->zip($stubs, $language), "paystubs-{$store->store_number}-{$week}-{$language}.zip", [
                'Content-Type' => 'application/zip',
                'Cache-Control' => 'no-store, private',
            ])
            ->deleteFileAfterSend();
    }
}
