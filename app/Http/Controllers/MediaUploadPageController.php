<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\LibraryCollection;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Services\Events\EventCaptureWindow;
use App\Services\Media\MediaResponseService;
use App\Support\InstanceFeatures;
use App\Support\MediaUploadContext;
use App\Support\ProfileSetup;
use App\Support\SiteFeatures;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The one full-page uploader, for every destination: the viewer's profile,
 * an Event they can see, their Library outside any collection, or one of their
 * own collections. The query picks where it starts: `?event=<ulid>`,
 * `?collection=<ulid>`, `?to=my-library` (the Library, no collection),
 * `?to=profile`, or `?to=event` / `?to=library` to open on Events or the
 * Library with nothing chosen, so the viewer must pick an event, or a
 * collection or the Library itself, before anything uploads. With none it
 * starts on the profile, or the first destination this deployment offers.
 * Opened on Events without one named, a viewer who can see exactly one Event
 * starts on it: files still upload privately and wait for Submit, which says
 * who will see them.
 * Uploads still go through each destination's own throttled endpoints; this
 * only renders the page and the destinations the viewer may choose from.
 */
class MediaUploadPageController extends Controller
{
    public function __construct(
        private readonly MediaResponseService $mediaResponder,
        private readonly EventAccess $eventAccess,
    ) {}

    public function page(Request $request): View
    {
        $user = $request->user();
        $profiles = InstanceFeatures::enabled('galleries');
        $events = $this->eventAccess->enabled() ? $this->events($user) : null;
        $collections = $user->canUseLibrary() ? $this->collections($user) : null;

        return view('media.upload', ['initialData' => [
            'upload' => [
                'ownerId' => $user->id,
                'destination' => $this->destination($request, $user, $profiles, $events),
                'profile' => $profiles ? MediaUploadContext::forUser($user) : null,
                'events' => $events,
                'event_uploads_require_review' => ! $user->event_uploads_auto_approved,
                'collections' => $collections,
            ],
            // Asked only before a profile upload; null once the account has saved it.
            'profileSetup' => ProfileSetup::payload($user, $this->mediaResponder),
        ]]);
    }

    /** The retired Library upload page: the same destination on /upload. */
    public function libraryRedirect(Request $request): RedirectResponse
    {
        $collection = $request->query('collection');

        return $this->redirectToPage($request, $collection === null ? ['to' => 'library'] : ['collection' => $collection]);
    }

    /** The retired Event upload page (and the share target's landing): the same destination on /upload. */
    public function eventsRedirect(Request $request): RedirectResponse
    {
        $event = $request->query('event_ulid');

        return $this->redirectToPage($request, $event === null ? ['to' => 'event'] : ['event' => $event]);
    }

    /**
     * @param  array<string, mixed>  $destination
     */
    private function redirectToPage(Request $request, array $destination): RedirectResponse
    {
        $kept = array_filter(['from' => $request->query('from'), 'shared' => $request->query('shared')], is_string(...));

        return redirect()->route('media.upload', [...$destination, ...$kept]);
    }

    /**
     * Where the page starts. An unusable collection answers as the Library
     * page did (404, or 403 without Library storage); an Event the viewer
     * cannot see is ignored, so the page asks for one, as the Event page did.
     *
     * @param  list<array{ulid: string, name: string, visibility: string}>|null  $events
     * @return array{kind: 'profile'|'library'}|array{kind: 'event'|'collection', ulid: string|null}
     */
    private function destination(Request $request, User $user, bool $profiles, ?array $events): array
    {
        $to = $request->query('to');
        // The installed worker uses the same handoff URL for every profile.
        if ($events === null && $profiles && $to === 'event' && $request->query('shared') === '1' && InstanceFeatures::enabled('chat')) {
            $to = 'profile';
        }
        $collection = $request->query('collection');
        $event = $request->query('event');

        if ($collection !== null || $to === 'library' || $to === 'my-library') {
            abort_unless(InstanceFeatures::enabled('library'), 404);
            abort_unless($user->canUseLibrary(), 403, __('Storage for :library is not enabled for this account.', ['library' => app(SiteFeatures::class)->yourLibrary()]));
            if ($collection === null) {
                return $to === 'my-library' ? ['kind' => 'library'] : ['kind' => 'collection', 'ulid' => null];
            }
            abort_unless(Str::isUlid($collection), 404);

            return ['kind' => 'collection', 'ulid' => $user->libraryCollections()->where('ulid', $collection)->firstOrFail()->ulid];
        }

        if ($event !== null || $to === 'event') {
            abort_if($events === null, 404);
            if ($event === null) {
                return ['kind' => 'event', 'ulid' => $this->onlyEvent($events)];
            }
            $visible = is_string($event) && in_array($event, array_column($events, 'ulid'), true);

            return ['kind' => 'event', 'ulid' => $visible ? $event : null];
        }

        abort_if($to === 'profile' && ! $profiles, 404);

        return match (true) {
            $profiles => ['kind' => 'profile'],
            $events !== null => ['kind' => 'event', 'ulid' => $this->onlyEvent($events)],
            $user->canUseLibrary() => ['kind' => 'collection', 'ulid' => null],
            default => abort(404),
        };
    }

    /**
     * The viewer's one Event, when there is no other to choose. An Event
     * named but hidden is never replaced by it.
     *
     * @param  list<array{ulid: string, name: string, visibility: string}>  $events
     */
    private function onlyEvent(array $events): ?string
    {
        return count($events) === 1 ? $events[0]['ulid'] : null;
    }

    /**
     * Events the viewer can see, and so upload to.
     *
     * @return list<array{ulid: string, name: string, visibility: string, capture_window: array{from: string, to: string, hours: int, description: string}|null}>
     */
    private function events(User $user): array
    {
        $window = app(EventCaptureWindow::class);

        return $this->eventAccess->visibleTo(Event::query(), $user)
            ->orderBy('starts_at')->orderBy('id')->get(['ulid', 'name', 'visibility', 'timezone', 'starts_at', 'ends_at', 'capture_window_hours'])
            ->map(fn (Event $event): array => [
                'ulid' => (string) $event->ulid,
                'name' => (string) $event->name,
                'visibility' => $event->visibility->value,
                // Uploads taken outside it are refused; null when nothing is checked.
                'capture_window' => $window->forViewer($event, $user),
            ])->values()->all();
    }

    /**
     * The viewer's own collections: the only ones the Library upload accepts.
     *
     * @return list<array{ulid: string, name: string, shared: bool}>
     */
    private function collections(User $user): array
    {
        return $user->libraryCollections()->withExists('members')->orderBy('name')->orderBy('id')->get()
            ->map(fn (LibraryCollection $collection): array => [
                'ulid' => (string) $collection->ulid,
                'name' => (string) $collection->name,
                'shared' => (bool) $collection->members_exists,
            ])->values()->all();
    }
}
