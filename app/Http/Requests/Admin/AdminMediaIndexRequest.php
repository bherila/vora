<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\FiltersByAccount;
use Illuminate\Foundation\Http\FormRequest;

/** Media for review, optionally one account's uploads (`user_id`). */
class AdminMediaIndexRequest extends FormRequest
{
    use FiltersByAccount;

    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['user_id' => $this->accountRules()];
    }
}
