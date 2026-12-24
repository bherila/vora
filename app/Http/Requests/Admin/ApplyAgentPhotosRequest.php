<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\AcceptsOnlyItsFields;
use Illuminate\Foundation\Http\FormRequest;

/** One confirmed step of an agent's photo proposal. */
class ApplyAgentPhotosRequest extends FormRequest
{
    use AcceptsOnlyItsFields;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $this->refuseOtherInput(['confirmation', 'step']);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'confirmation' => ['required', 'string', 'size:64'],
            'step' => ['required', 'integer', 'min:0', 'max:59'],
        ];
    }
}
