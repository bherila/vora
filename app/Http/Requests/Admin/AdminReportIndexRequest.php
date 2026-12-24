<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\FiltersByAccount;
use Illuminate\Foundation\Http\FormRequest;

/** Abuse reports, optionally about one account (`user_id`) or filed by one (`reporter_id`). */
class AdminReportIndexRequest extends FormRequest
{
    use FiltersByAccount;

    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        // An unknown status lists every report, as it always has.
        return [
            'user_id' => $this->accountRules(),
            'reporter_id' => $this->accountRules(),
        ];
    }
}
