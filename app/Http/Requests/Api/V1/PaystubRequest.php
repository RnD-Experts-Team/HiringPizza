<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The week and language of a printed paystub or a store's zip. */
class PaystubRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'week' => ['required', 'date_format:Y-m-d'],
            'lang' => ['required', Rule::in(config('paystubs.languages'))],
        ];
    }
}
