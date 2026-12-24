<?php

namespace App\Services;

use App\Enums\HiringDecision;
use App\Jobs\PublishOutboxEventJob;
use App\Models\HiringRequest;
use App\Models\HiringRequestCandidate;
use App\Models\HiringRequestDecision;
use App\Models\HiringRequestPosition;
use App\Models\Store;
use App\Services\HiringEvents\HiringEventFactory;
use App\Services\HiringEvents\HiringOutboxService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HiringRequestWorkflowService
{
    public function resolveStoreByNumber(string $storeNumber): Store
    {
        return Store::query()->where('store_number', $storeNumber)->firstOrFail();
    }

    public function create(Store $store, array $data): HiringRequest
    {
        return DB::transaction(function () use ($store, $data) {
            $hiringRequest = HiringRequest::query()->create([
                'store_id' => $store->id,
                'user_id' => Auth::id(),
                'employees_needed' => $data['employees_needed'],
                'final_notes' => $data['final_notes'] ?? null,
            ]);

            // Add candidates if provided
            if (!empty($data['candidates'])) {
                foreach ($data['candidates'] as $candidate) {
                    HiringRequestCandidate::query()->create([
                        'hiring_request_id' => $hiringRequest->id,
                        'name' => $candidate['name'],
                        'phone' => $candidate['phone'],
                        'email' => $candidate['email'],
                    ]);
                }
            }

            // Add position details
            foreach ($data['positions'] as $position) {
                HiringRequestPosition::query()->create([
                    'hiring_request_id' => $hiringRequest->id,
                    'shift_type' => $position['shift_type'],
                    'availability_type' => $position['availability_type'],
                    'notes' => $position['notes'],
                ]);
            }


            $this->sendCreatedNotification($store, $hiringRequest);

            return $this->load($hiringRequest);
        });
    }

    /**
     * @param  array{decision: string, notes?: ?string, number_hired?: int, employee_ids?: array<int, int>}  $data
     */
    public function makeDecision(HiringRequest $hiringRequest, array $data): HiringRequestDecision
    {
        return DB::transaction(function () use ($hiringRequest, $data) {
            // Locked so two people deciding at once cannot hire more than needed.
            $hiringRequest = HiringRequest::query()->lockForUpdate()->findOrFail($hiringRequest->id);
            $hiringRequest->load('decisions.employees');

            $type = HiringDecision::from($data['decision']);
            $employeeIds = $type === HiringDecision::Hired ? $data['employee_ids'] : [];

            $this->assertDecisionAllowed($hiringRequest, $type, $employeeIds);

            $totalHired = $hiringRequest->totalHired() + count($employeeIds);
            $finished = $type !== HiringDecision::Hired || $totalHired >= $hiringRequest->employees_needed;

            $decision = HiringRequestDecision::query()->create([
                'hiring_request_id' => $hiringRequest->id,
                'user_id' => Auth::id(),
                'decision' => $type,
                'number_hired' => count($employeeIds),
                'notes' => $data['notes'] ?? null,
                'completed_at' => $finished ? now() : null,
            ]);

            foreach ($employeeIds as $employeeId) {
                $decision->employees()->create(['employee_id' => $employeeId]);
            }

            $this->sendDecisionNotification($hiringRequest, $decision, $totalHired);

            return $decision->load('employees.employee');
        });
    }

    /**
     * @param  array<int, int>  $employeeIds
     */
    private function assertDecisionAllowed(HiringRequest $hiringRequest, HiringDecision $type, array $employeeIds): void
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);

        $status = $hiringRequest->workflowStatus();
        if ($status !== 'pending') {
            $fail('decision', "This hiring request is already {$status}.");
        }

        $hired = $hiringRequest->totalHired();

        if ($type === HiringDecision::Rejected && $hired > 0) {
            $fail('decision', 'Employees were already hired for this request. Close it instead of rejecting it.');
        }

        if ($type === HiringDecision::Closed && $hired === 0) {
            $fail('decision', 'No one was hired for this request. Reject it instead of closing it.');
        }

        if ($type !== HiringDecision::Hired) {
            return;
        }

        $remaining = $hiringRequest->employees_needed - $hired;
        if (count($employeeIds) > $remaining) {
            $fail('employee_ids', "Only {$remaining} more employee(s) needed for this request.");
        }

        $alreadyHired = $hiringRequest->decisions->flatMap->employees->pluck('employee_id');
        if ($alreadyHired->intersect($employeeIds)->isNotEmpty()) {
            $fail('employee_ids', 'One or more employees were already hired for this request.');
        }
    }

    private function sendCreatedNotification(Store $store, HiringRequest $request): void
    {
        $this->recordEvent('notifications.v1.notification.role.send', [
            'channels' => ['web'],
            'roles'    => ['Hiring Specialist', 'Hiring Manager'],
            'stores'   => [$store->store_number],
            'payload'  => [
                'type'       => 'hiring_request_created',
                'title'      => 'Hiring request submitted',
                'body'       => "A hiring request for {$request->employees_needed} employee(s) has been submitted for Store {$store->store_number}.",
                'action_url' => "/hiring/store/{$store->store_number}/hiring-requests/{$request->id}",
            ],
        ]);
    }

    private function sendDecisionNotification(HiringRequest $request, HiringRequestDecision $decision, int $totalHired): void
    {
        $storeNumber = $request->store()->value('store_number');
        $progress = "{$totalHired} of {$request->employees_needed} hired";

        $body = match ($decision->decision) {
            HiringDecision::Hired => "{$progress} for hiring request #{$request->id} for Store {$storeNumber}.",
            HiringDecision::Rejected => "Hiring request #{$request->id} for Store {$storeNumber} was rejected: {$decision->notes}",
            HiringDecision::Closed => "Hiring request #{$request->id} for Store {$storeNumber} was closed with {$progress}."
                . (filled($decision->notes) ? " {$decision->notes}" : ''),
        };

        $this->recordEvent('notifications.v1.notification.role.send', [
            'channels' => ['web'],
            'roles'    => ['Store Manager'],
            'stores'   => [$storeNumber],
            'payload'  => [
                'type'       => 'hiring_request_decided',
                'title'      => 'Hiring request decision made',
                'body'       => $body,
                'action_url' => "/hiring/store/{$storeNumber}/hiring-requests/{$request->id}",
            ],
        ]);
    }

    private function recordEvent(string $subject, array $data): void
    {
        $factory = app(HiringEventFactory::class);
        $outbox  = app(HiringOutboxService::class);

        $envelope = $factory->make($subject, $data);
        $row      = $outbox->record($subject, $envelope);

        PublishOutboxEventJob::dispatch($row->id);
    }

    public function load(HiringRequest $hiringRequest): HiringRequest
    {
        return $hiringRequest->load([
            'store',
            'user',
            'candidates',
            'positions',
            'decisions.user',
            'decisions.employees.employee',
        ]);
    }

}
