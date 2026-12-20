<?php

namespace App\Http\Requests\Events;

use App\Enums\RestrictionCapability;
use App\Services\Moderation\RestrictionGate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class OrganizeEventPhotosRequest extends FormRequest
{
    /** Ungroup takes out at most this many versions in one request. */
    public const MAX_SEPARATE = 50;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->isApproved() && $user->canLogin()
            && ! app(RestrictionGate::class)->denies($user, RestrictionCapability::MediaUpload);
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', Rule::in(['group', 'separate', 'move'])],
            'event' => ['required', 'string', 'ulid'],
            'destination' => ['required_if:action,move', 'prohibited_unless:action,move', 'string', 'ulid', 'different:event'],
            'folder' => ['sometimes', 'prohibited_unless:action,move', 'string', 'max:500', 'regex:~^[^/\\\\]+(?:/[^/\\\\]+)*$~uD'],
            'files' => ['bail', 'required_without:folder', 'prohibits:folder', 'list', 'min:1', 'max:1000',
                Rule::when($this->input('action') === 'separate', ['max:'.self::MAX_SEPARATE])],
            'files.*' => ['required', 'string', 'ulid', 'distinct:ignore_case'],
            'cover' => ['required_if:action,group', 'prohibited_unless:action,group', 'string', 'ulid'],
            'confirmation' => ['sometimes', 'string', 'size:48', 'alpha_num:ascii'],
        ];
    }
}
