<?php

use App\Http\Controllers\BulkTransferController;
use App\Http\Controllers\Events\EventAdminController;
use App\Http\Controllers\Events\EventController;
use App\Http\Controllers\Events\EventGuestController;
use App\Http\Controllers\Events\EventGuestJoinController;
use App\Http\Controllers\Events\EventGuestLinkController;
use App\Http\Controllers\Events\EventJoinController;
use App\Http\Controllers\Events\EventMediaController;
use App\Http\Controllers\Events\EventOrganizerController;
use App\Http\Controllers\Events\EventPinController;
use App\Http\Controllers\Events\EventSlideshowController;
use App\Http\Controllers\Events\EventTagController;
use App\Http\Controllers\Events\OrganizeEventPhotosController;
use App\Http\Controllers\MediaUploadPageController;
use App\Http\Controllers\PostCommentController;
use App\Http\Controllers\UploadDuplicateController;
use App\Models\Event;
use App\Services\Events\EventAccess;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

// Bind only events this account may access. Missing and hidden ULIDs share
// the same response, including when a deployment disables the Event module.
Route::bind('event', fn (string $ulid): Event => app(EventAccess::class)
    ->visibleTo(Event::query(), request()->user())->where('ulid', $ulid)->first()
    ?? abort(404, __('Not found.')));

Route::get('/events/join/{ulid}', [EventJoinController::class, 'start'])->whereUlid('ulid')
    ->middleware('module:events')->name('events.join');

// Where an Event's guest link opens. The limit is generous because a room of
// guests shares one address; codes are random, so guessing them is hopeless.
Route::get('/join/event/{code}', [EventGuestJoinController::class, 'open'])->where('code', '[A-Za-z0-9-]{6,64}')
    ->middleware(['module:events', 'throttle:600,1,event-guest-link-open'])->name('events.guest-link.open');
Route::post('/join/event/{code}', [EventGuestJoinController::class, 'join'])->where('code', '[A-Za-z0-9-]{6,64}')
    ->middleware(['auth', 'module:events', 'throttle:10,1,event-guest-link-join'])->name('events.guest-link.join');

// Normally answered by the service worker. Without one (a share before the app
// has registered it), return to the gallery rather than failing on CSRF.
Route::post('/events/share', fn () => redirect('/events', 303))
    ->withoutMiddleware(PreventRequestForgery::class)->middleware('module:events')->name('events.share');

Route::middleware(['auth', 'approved', 'module:events'])->group(function (): void {
    Route::get('/events/continue', [EventJoinController::class, 'continue'])->name('events.join.continue');
    Route::get('/events', [EventController::class, 'page'])->name('events.index');
    Route::get('/events/upload', [MediaUploadPageController::class, 'eventsRedirect'])->name('events.upload');
    Route::get('/attendees', [EventController::class, 'page'])->name('events.attendees');
    Route::get('/attendees/{user}', [EventController::class, 'page'])->name('events.attendee');
    Route::get('/api/events', [EventController::class, 'index']);
    Route::get('/api/events/attendees', [EventController::class, 'attendees']);
    Route::get('/api/events/settings', [EventController::class, 'settings']);
    Route::get('/api/events/media', [EventMediaController::class, 'index']);
    Route::post('/api/events/media/organize', OrganizeEventPhotosController::class)->middleware('throttle:30,1,organize-event-photos');
    Route::post('/api/events/media/bulk-save', [BulkTransferController::class, 'save'])->middleware(['module:library', 'throttle:10,1,bulk-save'])->name('bulk-transfer.events.save');
    Route::post('/api/events/media/bulk-downloads', [BulkTransferController::class, 'prepare'])->middleware('throttle:5,1,bulk-prepare')->name('bulk-transfer.events.prepare');
    Route::get('/api/events/media/{ulid}/download', [EventMediaController::class, 'download'])->middleware('throttle:120,1,event-media-download')->name('events.media.download');
    Route::prefix('api/events/media/{ulid}/comments')->middleware('module:discussions')->group(function (): void {
        Route::get('/', [PostCommentController::class, 'eventIndex'])->middleware('throttle:120,1,event-comments-read');
        Route::post('/', [PostCommentController::class, 'eventStore'])->middleware('throttle:20,1,comment-create')->name('events.comments.store');
        Route::delete('/{comment}', [PostCommentController::class, 'eventDestroy'])->middleware('throttle:30,1,event-comment-delete');
    });
    Route::get('/api/events/media/{ulid}/variants', [EventMediaController::class, 'variants']);
    Route::put('/api/events/media/{ulid}/original-download', [EventMediaController::class, 'originalDownload'])->middleware('throttle:60,1,event-original-download')->name('events.media.original-download');
    Route::get('/api/events/media/{ulid}', [EventMediaController::class, 'show']);
    Route::post('/api/events/media/{ulid}/view', [EventMediaController::class, 'viewed'])->whereUlid('ulid')->middleware('throttle:600,1,event-media-view')->name('events.media.viewed');
    Route::get('/api/events/{event:ulid}/pins', [EventPinController::class, 'index'])->name('events.pins');
    // Each open slideshow polls every ten seconds; this allows several per account.
    Route::get('/events/{event:ulid}/slideshow', [EventSlideshowController::class, 'page'])->name('events.slideshow');
    Route::get('/api/events/{event:ulid}/slideshow', [EventSlideshowController::class, 'photos'])->middleware('throttle:60,1,event-slideshow')->name('events.slideshow.photos');
    Route::post('/api/events/media/{ulid}/review', [EventMediaController::class, 'review'])->whereUlid('ulid')->middleware('throttle:240,1,event-media-review')->name('events.media.review');
    // An Event's hosts and administrators. As with the edit page, the binding
    // answers 404 for an Event the viewer cannot see before this check says 403.
    Route::middleware('can:manage-event,event')->group(function (): void {
        Route::get('/events/{event:ulid}/guests', [EventGuestController::class, 'page'])->name('events.guests');
        Route::get('/api/events/{event:ulid}/guests', [EventGuestController::class, 'index']);
        Route::post('/api/events/{event:ulid}/guests', [EventGuestController::class, 'store'])->middleware('throttle:event-guest-adds');
        Route::delete('/api/events/{event:ulid}/guests/{user}', [EventGuestController::class, 'destroy'])->whereNumber('user')->middleware('throttle:120,1,event-guest-remove');
        Route::post('/api/events/{event:ulid}/pins', [EventPinController::class, 'update'])->middleware('throttle:60,1,event-pins')->name('events.pins.update');
    });
    // EventAccess::canManage decides who may use these.
    Route::get('/events/{event:ulid}/guest-link', [EventGuestLinkController::class, 'page'])->name('events.guest-link');
    Route::get('/events/{event:ulid}/guest-link/card', [EventGuestLinkController::class, 'card'])->name('events.guest-link.card');
    Route::get('/api/events/{event:ulid}/guest-link', [EventGuestLinkController::class, 'show'])->name('events.guest-link.show');
    Route::post('/api/events/{event:ulid}/guest-link', [EventGuestLinkController::class, 'store'])->middleware('throttle:10,1,event-guest-link-make')->name('events.guest-link.store');
    Route::delete('/api/events/{event:ulid}/guest-link', [EventGuestLinkController::class, 'destroy'])->middleware('throttle:10,1,event-guest-link-off')->name('events.guest-link.destroy');
    Route::post('/api/events/{event:ulid}/upload-duplicates', UploadDuplicateController::class)->middleware('throttle:60,1,events-upload-duplicates')->name('events.upload-duplicates');
    // Superseded by POST /api/uploads; kept for one release for cached clients and the service worker.
    Route::post('/api/events/{event:ulid}/uploads', [EventMediaController::class, 'upload'])->middleware('throttle:event-upload-reserve');
    Route::middleware('can:admin-only')->group(function (): void {
        Route::post('/api/admin/events/media/tags', EventTagController::class)->middleware('throttle:30,1,tag-event-media');
        Route::get('/events/organizer', [EventOrganizerController::class, 'page'])->name('events.organizer');
        // The event form pages sit with the API they save through, so they
        // answer exactly as it does: 403 for a non-admin, 404 for an event the
        // viewer cannot see (the binding runs before the admin check).
        Route::get('/events/new', [EventAdminController::class, 'create'])->name('events.create');
        Route::get('/events/{event:ulid}/edit', [EventAdminController::class, 'edit'])->name('events.edit');
        Route::get('/api/admin/events/attendees', [EventOrganizerController::class, 'index']);
        Route::put('/api/admin/events/attendees/{user}/access', [EventOrganizerController::class, 'access']);
        Route::post('/api/admin/events', [EventAdminController::class, 'store']);
        Route::patch('/api/admin/events/{event:ulid}', [EventAdminController::class, 'update']);
        // Superseded by POST /api/events/{event}/pins; kept for one release for cached clients.
        Route::post('/api/admin/events/{event:ulid}/pins', [EventPinController::class, 'update'])->middleware('throttle:60,1,event-pins');
        Route::put('/api/admin/events/settings', [EventAdminController::class, 'settings'])->middleware('module:favorites');
    });
});
