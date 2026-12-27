<?php

namespace App\Http\Requests\Budget;

use Illuminate\Foundation\Http\FormRequest;

class CopyBudgetsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'from_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'from_month' => ['required', 'integer', 'between:1,12'],
            'to_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'to_month' => ['required', 'integer', 'between:1,12'],
        ];
    }
}
