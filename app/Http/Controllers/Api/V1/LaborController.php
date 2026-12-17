<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\EmployeeWorkflowService;
use App\Services\LaborReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class LaborController extends Controller
{
    public function __construct(
        private readonly EmployeeWorkflowService $workflowService,
        private readonly LaborReportService $laborReportService,
    ) {
    }

    public function show(Request $request, string $storeNumber, string $date): JsonResponse
    {
        $store = $this->workflowService->resolveStoreByNumber($storeNumber);

        $trendWeeks = $request->query('trend_weeks');

        return response()->json(
            $this->laborReportService->getLaborReport($store, $date, $trendWeeks !== null ? (int) $trendWeeks : null)
        );
    }

    /**
     * Service-to-service (auth.secret.key): labor % and overtime for every
     * store for one Tue–Mon week, identified by its Tuesday.
     *
     * Validates by hand so a caller that doesn't send Accept: application/json
     * still gets a 422 JSON body instead of a redirect.
     */
    public function weekly(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'week_start' => ['required', 'date_format:Y-m-d'],
        ]);

        $validator->after(function ($validator) use ($request): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if (!CarbonImmutable::parse((string) $request->query('week_start'))->isTuesday()) {
                $validator->errors()->add('week_start', 'The week start must be a Tuesday (weeks run Tuesday to Monday).');
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        return response()->json(
            $this->laborReportService->getWeeklyLaborForAllStores(
                CarbonImmutable::parse((string) $request->query('week_start'))
            )
        );
    }
}
