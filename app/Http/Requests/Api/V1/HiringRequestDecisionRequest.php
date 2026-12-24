<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\HiringDecision;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class HiringRequestDecisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::enum(HiringDecision::class)],
            'notes' => ['nullable', 'required_if:decision,rejected', 'string', 'max:2000'],

            'number_hired' => ['exclude_unless:decision,hired', 'required', 'integer', 'min:1'],
            'employee_ids' => ['exclude_unless:decision,hired', 'required', 'array', 'min:1'],
            'employee_ids.*' => ['exclude_unless:decision,hired', 'required', 'integer', 'exists:employees,id', 'distinct'],
        ];
    }

    public function messages(): array
    {
        return [
            'notes.required_if' => 'A reason is required to reject a hiring request.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $employeeIds = $this->input('employee_ids', []);

        if (is_string($employeeIds)) {
            $employeeIds = array_filter(array_map('trim', explode(',', $employeeIds)), fn(string $value) => $value !== '');
        }

        if (!is_array($employeeIds)) {
            $employeeIds = [$employeeIds];
        }

        $this->merge([
            // Callers that predate reject/close send no decision: they are hiring.
            'decision' => $this->input('decision') ?? HiringDecision::Hired->value,
            'number_hired' => is_numeric($this->input('number_hired'))
                ? (int) $this->input('number_hired')
                : $this->input('number_hired'),
            'employee_ids' => array_values($employeeIds),
        ]);
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('decision') !== HiringDecision::Hired->value) {
                return;
            }

            $numberHired = (int) $this->input('number_hired');
            $employeeIds = (array) $this->input('employee_ids', []);

            if (count($employeeIds) !== $numberHired) {
                $validator->errors()->add(
                    'employee_ids',
                    "The number of employee_ids must equal number_hired ({$numberHired})"
                );
            }
        });
    }
}
