<?php

namespace App\Http\Requests\Post;

use App\Models\Post;
use App\Services\Post\AnnouncementPostService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A page of one post's attachments. The page is bounded by the most items a
 * single feed update can hold.
 */
class ListPostAttachmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        $lastPage = (int) ceil(AnnouncementPostService::MAX_UPLOAD_BATCH_ITEMS / Post::ATTACHMENT_PAGE_SIZE);

        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:'.$lastPage],
        ];
    }

    public function page(): int
    {
        return (int) $this->validated('page', 1);
    }
}
