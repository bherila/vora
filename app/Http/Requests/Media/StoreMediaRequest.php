<?php

namespace App\Http\Requests\Media;

use App\Enums\MediaType;
use App\Enums\RestrictionCapability;
use App\Http\Requests\Concerns\ValidatesAudience;
use App\Models\Character;
use App\Rules\AllExist;
use App\Rules\PersonasEnabled;
use App\Services\Moderation\RestrictionGate;
use App\Support\HeifPhoto;
use App\Support\LivePhoto;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMediaRequest extends FormRequest
{
    use ValidatesAudience;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && $user->isApproved()
            && $user->canLogin()
            && ! app(RestrictionGate::class)->denies($user, RestrictionCapability::MediaUpload);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(MediaType::values())],
            'filename' => ['required', 'string', 'max:255'],
            'content_type' => ['required', 'string', 'max:255'],
            // Signed into the presigned PUT: storage rejects any other length.
            'size' => ['required', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:255'],
            'character_id' => [
                'nullable',
                'integer',
                new PersonasEnabled,
                Rule::exists('characters', 'id')->where('user_id', $this->user()?->id),
            ],
            ...$this->audienceRules(['required_without:character_id']),
            'interest_ids' => ['nullable', 'array', 'max:100', new AllExist('interests')],
            'interest_ids.*' => ['integer', 'distinct'],
            // The client generates the thumbnail/poster itself; ask for a second
            // presigned URL when it has one to upload.
            'has_thumbnail' => ['nullable', 'boolean'],
            'thumbnail_size' => ['nullable', 'required_if_accepted:has_thumbnail', 'integer', 'min:1', 'max:'.(int) config('media.thumbnail.max_bytes')],
            // A photo's display copy (≤2048px JPEG) viewers show instead of the
            // original; its own presigned URL, bound to this length.
            'has_display' => ['nullable', 'boolean'],
            'display_size' => ['nullable', 'required_if_accepted:has_display', 'integer', 'min:1', 'max:'.(int) config('media.display.max_bytes')],
            // Base64 of a 32-byte blockhash (44 chars incl. padding). Photos only.
            'perceptual_hash' => ['nullable', 'string', 'max:64'],
            // Lowercase hex SHA-256 of the file bytes (64 chars), for exact-dup
            // detection. Null when the client could not hash (e.g. a huge video).
            'file_hash' => ['nullable', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'announce' => ['sometimes', 'boolean'],
            // The upload dialog's id for files it sends together, so they share
            // one feed update. Never trusted for more than grouping.
            'upload_batch' => ['sometimes', 'nullable', 'uuid'],
            // An Apple Live Photo's clip, paired with this still in the browser.
            // It is stored on the same item; completion re-checks the pairing.
            'live_clip' => ['sometimes', 'nullable', 'array:filename,content_type,size,content_id', 'prohibited_unless:type,photo'],
            'live_clip.filename' => ['required_with:live_clip', 'string', 'max:255'],
            'live_clip.content_type' => ['required_with:live_clip', 'string', Rule::in(LivePhoto::CLIP_MIME_TYPES)],
            'live_clip.size' => ['required_with:live_clip', 'integer', 'min:1', 'max:'.LivePhoto::MAX_CLIP_BYTES],
            'live_clip.content_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    /**
     * What the browser read from a photo's file, for uploads that may become
     * Event media: dimensions and which metadata it carried (never the values),
     * and the capture time as sent.
     *
     * @return array<string, mixed>
     */
    protected static function captureRules(): array
    {
        return [
            'photo_metadata' => ['sometimes', 'array:width,height,has_gps,has_capture_time,has_camera', 'prohibited_unless:type,photo'],
            'photo_metadata.width' => ['nullable', 'required_with:photo_metadata.height', 'integer', 'min:1', 'max:100000'],
            'photo_metadata.height' => ['nullable', 'required_with:photo_metadata.width', 'integer', 'min:1', 'max:100000'],
            'photo_metadata.has_gps' => ['sometimes', 'boolean'],
            'photo_metadata.has_capture_time' => ['sometimes', 'boolean'],
            'photo_metadata.has_camera' => ['sometimes', 'boolean'],
            // An ordering hint only; CaptureTime discards anything implausible.
            'captured_at' => ['sometimes', 'nullable', 'string', 'max:40'],
        ];
    }

    public function announce(): bool
    {
        return (bool) $this->validated('announce', true);
    }

    /**
     * Enforce per-type MIME and size constraints that depend on the chosen type.
     */
    protected function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $typeValue = $this->input('type');
            if (! in_array($typeValue, MediaType::values(), true)) {
                return;
            }

            $type = MediaType::from($typeValue);

            $contentType = $this->input('content_type');
            $contentType = is_string($contentType) ? $contentType : '';
            if ($contentType !== '' && ! $type->allowsMimeType($contentType)) {
                $validator->errors()->add('content_type', $type->isVideo()
                    ? __('This file type is not allowed for video uploads.')
                    : __('This file type is not allowed for photo uploads.'));
            }

            if ($type === MediaType::Photo && HeifPhoto::isMimeType($contentType) && ! $this->boolean('has_display')) {
                $validator->errors()->add('has_display', __('A JPEG preview is required for HEIC/HEIF photos. Please retry this photo.'));
            }

            $size = $this->input('size');
            if (is_numeric($size) && (int) $size > $type->maxBytes()) {
                $validator->errors()->add('size', __('This file exceeds the maximum allowed size.'));
            }

            if ($type === MediaType::Photo) {
                $this->validateDerivativeBudget($validator, HeifPhoto::isMimeType($contentType), $size);
            }

            if ($this->input('character_id') === null) {
                $this->validateSpecificAudienceMembersAreMutuals($validator);
            }
        });
    }

    /**
     * Derivatives are not charged to the storage quota, so keep what a photo
     * can add bounded by what is charged. An ordinary photo's display copy may
     * be no larger than its original (a bigger copy is pointless: viewers then
     * load the original). A HEIC/HEIF photo's display copy and thumbnail
     * together stay within the display limit, the allowance its preview had
     * when it was stored in the thumbnail slot.
     */
    private function validateDerivativeBudget(Validator $validator, bool $heif, mixed $size): void
    {
        $displaySize = $this->input('display_size');
        if (! $this->boolean('has_display') || ! is_numeric($displaySize)) {
            return;
        }
        if ($heif) {
            $thumbnailSize = $this->boolean('has_thumbnail') && is_numeric($this->input('thumbnail_size')) ? (int) $this->input('thumbnail_size') : 0;
            if ((int) $displaySize + $thumbnailSize > (int) config('media.display.max_bytes')) {
                $validator->errors()->add('thumbnail_size', __('This photo\'s preview and thumbnail are too large together. Please retry this photo.'));
            }

            return;
        }
        if (is_numeric($size) && (int) $displaySize > (int) $size) {
            $validator->errors()->add('display_size', __('A display copy may not be larger than its original.'));
        }
    }

    /** The display copy's declared size, or null when the client sends none. */
    public function displaySize(): ?int
    {
        $size = $this->validated('display_size');

        return $this->boolean('has_display') && $size !== null ? (int) $size : null;
    }

    /** @return array{filename: string, content_type: string, size: int, content_id: ?string}|null */
    public function liveClip(): ?array
    {
        $clip = $this->validated('live_clip');
        if (! is_array($clip)) {
            return null;
        }

        return [
            'filename' => (string) $clip['filename'], 'content_type' => (string) $clip['content_type'],
            'size' => (int) $clip['size'], 'content_id' => LivePhoto::normalizeContentId($clip['content_id'] ?? null),
        ];
    }

    /**
     * @return list<int>
     */
    public function interestIds(): array
    {
        return array_values(array_map('intval', (array) $this->input('interest_ids', [])));
    }

    public function character(): ?Character
    {
        $id = $this->input('character_id');
        if ($id === null) {
            return null;
        }

        return Character::query()
            ->with('audienceMembers')
            ->where('user_id', $this->user()?->id)
            ->find((int) $id);
    }
}
