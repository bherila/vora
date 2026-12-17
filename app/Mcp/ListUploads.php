<?php

namespace App\Mcp;

use App\Models\Media;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

final class ListUploads extends Tool
{
    protected string $name = 'list_uploads';

    protected string $description = 'Read a page of your ready uploads, including folder path, capture time, current filing and access. Pass next_after as after for more.';

    public function schema(JsonSchema $schema): array
    {
        return ['after' => $schema->string(), 'unsubmitted_only' => $schema->boolean()];
    }

    public function handle(Request $request, UploadFacts $facts): Response
    {
        $input = $request->validate(['after' => ['sometimes', 'string', 'ulid'], 'unsubmitted_only' => ['sometimes', 'boolean']]);
        $owner = request()->user();
        assert($owner instanceof User);
        $query = $facts->owned($owner)->with(['character', 'event', 'libraryItems' => fn ($items) => $items->where('user_id', $owner->id)->with('collections')])
            ->withCount(['shareLinks as active_links' => fn ($links) => $links->active(), 'audienceMembers']);
        if (isset($input['after'])) {
            $query->where('ulid', '>', strtoupper($input['after']));
        }
        if ($input['unsubmitted_only'] ?? false) {
            $query->notSubmitted();
        }
        $rows = $query->orderBy('ulid')->limit(51)->get();
        $page = $rows->take(50);

        return Response::json([
            'files' => $page->filter(fn (Media $file) => $owner->can('view', $file))
                ->map(fn (Media $file) => $facts->describe($owner, $file))->values()->all(),
            'next_after' => $rows->count() > 50 ? $page->last()?->ulid : null,
        ]);
    }
}
