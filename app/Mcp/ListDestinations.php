<?php

namespace App\Mcp;

use App\Models\Event;
use App\Models\LibraryCollection;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Services\Events\EventCaptureWindow;
use App\Support\InstanceFeatures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

final class ListDestinations extends Tool
{
    protected string $name = 'list_destinations';

    protected string $description = 'List available events and your own collections, with access summaries. Pass next_page as page for more.';

    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000)];
    }

    public function handle(Request $request, EventAccess $access, EventCaptureWindow $captureWindow): Response
    {
        $owner = request()->user();
        assert($owner instanceof User);
        $page = (int) ($request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:10000']])['page'] ?? 1);
        $events = $access->visibleTo(Event::query(), $owner)->orderBy('id')->offset(($page - 1) * 25)->limit(26)->get();
        $collections = $owner->canUseLibrary()
            ? $owner->libraryCollections()->withCount('members')->orderBy('id')->offset(($page - 1) * 25)->limit(26)->get()
            : collect();

        return Response::json([
            'profile' => InstanceFeatures::enabled('galleries'),
            'library' => $owner->canUseLibrary(),
            'events' => $events->take(25)->map(fn (Event $event) => [
                'ulid' => $event->ulid, 'name' => $event->name, 'visibility' => $event->visibility->value, 'timezone' => $event->timezone,
                // Files taken outside this span are refused; null when nothing is checked.
                'capture_window' => $captureWindow->forViewer($event, $owner),
            ])->all(),
            'collections' => $collections->take(25)->map(fn (LibraryCollection $collection) => [
                'ulid' => $collection->ulid, 'name' => $collection->name, 'shared' => $collection->members_count > 0,
            ])->all(),
            'next_page' => max($events->count(), $collections->count()) > 25 ? $page + 1 : null,
        ]);
    }
}
