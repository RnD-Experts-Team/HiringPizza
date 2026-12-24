<?php

namespace App\Services;

use App\Models\HiringRequest;
use App\Models\SeparationRequest;
use App\Models\User;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV exports of the hiring and separation requests: one row per request,
 * newest first. Every filter is optional; $storeNumber is the request's store,
 * $from / $to bound the day the request was made (inclusive). The decision
 * columns come from the latest decision, as in the requests list, except that a
 * hiring request counts and names everyone hired across all its decisions.
 */
class WorkflowRequestExportService
{
    private const CHUNK = 500;

    public function exportHiring(?string $storeNumber = null, ?string $from = null, ?string $to = null): StreamedResponse
    {
        $query = $this->filtered(HiringRequest::query(), $storeNumber, $from, $to)
            ->with(['store', 'user', 'candidates', 'positions', 'decisions.user', 'decisions.employees.employee']);

        return $this->stream('hiring_requests_export', [
            'Request ID',
            'Store Number',
            'Requested By',
            'Requested At',
            'Desired Start Date',
            'Employees Needed',
            'Positions',
            'Candidates',
            'Final Notes',
            'Status',
            'Decided By',
            'Decided At',
            'Completed At',
            'Number Hired',
            'Hired Employees',
            'Decision Notes',
        ], $query, function (HiringRequest $request): array {
            $decision = $request->latestDecision();

            return [
                $request->id,
                $request->store?->store_number,
                $this->userName($request->user),
                $request->created_at?->toDateTimeString(),
                $request->desired_start_date?->toDateString(),
                $request->employees_needed,
                $request->positions->map(fn ($position) => trim(implode(' ', [
                    $this->enumValue($position->shift_type),
                    $this->enumValue($position->availability_type),
                    filled($position->notes) ? "({$position->notes})" : '',
                ])))->implode('; '),
                $request->candidates
                    ->map(fn ($candidate) => implode(' | ', array_filter([$candidate->name, $candidate->phone, $candidate->email])))
                    ->implode('; '),
                $request->final_notes,
                $request->workflowStatus(),
                $this->userName($decision?->user),
                $decision?->created_at?->toDateTimeString(),
                $decision?->completed_at?->toDateTimeString(),
                $decision ? $request->totalHired() : null,
                $request->decisions->flatMap->employees->map(fn ($hired) => $this->employeeName($hired->employee))->filter()->implode('; '),
                $decision?->notes,
            ];
        });
    }

    public function exportSeparation(?string $storeNumber = null, ?string $from = null, ?string $to = null): StreamedResponse
    {
        $query = $this->filtered(SeparationRequest::query(), $storeNumber, $from, $to)
            ->with(['store', 'user', 'employee', 'decisions.user'])
            ->withCount('attachments');

        return $this->stream('separation_requests_export', [
            'Request ID',
            'Store Number',
            'Requested By',
            'Requested At',
            'Employee ID',
            'Employee Name',
            'Separation Type',
            'Final Working Day',
            'Reason',
            'Reason Details',
            'Additional Notes',
            'Attachments',
            'Status',
            'Decided By',
            'Decided At',
            'Completed At',
            'Decision Notes',
        ], $query, function (SeparationRequest $request): array {
            $decision = $this->latestDecision($request->decisions);
            $value = $this->enumValue($decision?->decision);

            return [
                $request->id,
                $request->store?->store_number,
                $this->userName($request->user),
                $request->created_at?->toDateTimeString(),
                $request->employee_id,
                $this->employeeName($request->employee),
                $this->enumValue($request->separation_type),
                $request->final_working_day?->toDateString(),
                $this->enumValue($request->termination_reason ?? $request->resignation_reason),
                $request->termination_reason_details ?? $request->resignation_reason_details,
                $request->additional_notes,
                $request->attachments_count,
                in_array($value, ['completed', 'rejected'], true) ? $value : 'pending',
                $this->userName($decision?->user),
                $decision?->created_at?->toDateTimeString(),
                $decision?->completed_at?->toDateTimeString(),
                $decision?->notes,
            ];
        });
    }

    private function filtered(Builder $query, ?string $storeNumber, ?string $from, ?string $to): Builder
    {
        return $query
            ->when($storeNumber !== null, fn (Builder $q) => $q->whereHas('store', fn (Builder $s) => $s->where('store_number', $storeNumber)))
            ->when($from !== null, fn (Builder $q) => $q->whereDate('created_at', '>=', CarbonImmutable::parse($from)->toDateString()))
            ->when($to !== null, fn (Builder $q) => $q->whereDate('created_at', '<=', CarbonImmutable::parse($to)->toDateString()));
    }

    /**
     * @param  array<int, string>  $headers
     * @param  callable(Model): array<int, mixed>  $row
     */
    private function stream(string $name, array $headers, Builder $query, callable $row): StreamedResponse
    {
        $filename = $name . '_' . date('Y-m-d_His') . '.csv';

        return new StreamedResponse(function () use ($headers, $query, $row): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, $headers, ',', '"', '');

            foreach ($query->lazyByIdDesc(self::CHUNK) as $request) {
                fputcsv($handle, array_map($this->cell(...), $row($request)), ',', '"', '');
            }

            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * These rows carry free text, so anything a spreadsheet would run as a
     * formula is prefixed with a quote. Plain numbers and phones are left alone.
     */
    private function cell(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=@\t\r]|^[+\-](?![\d\s().\-]*$)/', $value) === 1 ? "'{$value}" : $value;
    }

    private function latestDecision(Collection $decisions): ?Model
    {
        return $decisions->sortBy([['created_at', 'desc'], ['id', 'desc']])->first();
    }

    private function enumValue(mixed $value): string
    {
        return (string) ($value instanceof BackedEnum ? $value->value : $value);
    }

    private function userName(?User $user): string
    {
        return (string) $user?->name;
    }

    private function employeeName(?Model $employee): string
    {
        return $employee === null ? '' : trim(implode(' ', array_filter([
            $employee->first_name,
            $employee->middle_name,
            $employee->last_name,
        ])));
    }
}
