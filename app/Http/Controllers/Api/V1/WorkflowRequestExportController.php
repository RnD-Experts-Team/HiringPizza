<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\WorkflowRequestExportRequest;
use App\Services\WorkflowRequestExportService;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkflowRequestExportController extends Controller
{
    public function __construct(private readonly WorkflowRequestExportService $exportService)
    {
    }

    public function hiring(WorkflowRequestExportRequest $request): StreamedResponse
    {
        $filters = $request->validated();

        return $this->exportService->exportHiring(
            $filters['store_number'] ?? null,
            $filters['from'] ?? null,
            $filters['to'] ?? null,
        );
    }

    public function separation(WorkflowRequestExportRequest $request): StreamedResponse
    {
        $filters = $request->validated();

        return $this->exportService->exportSeparation(
            $filters['store_number'] ?? null,
            $filters['from'] ?? null,
            $filters['to'] ?? null,
        );
    }
}
