<?php

namespace App\Mcp;

use App\Enums\MediaPurpose;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Support\MediaPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Explicit metadata allowlist. Never serialize media, links or storage URLs. */
final class UploadFacts
{
    public function __construct(private EventAccess $events) {}

    /** @return Builder<Media> */
    public function owned(User $owner): Builder
    {
        return Media::query()->where('user_id', $owner->id)->where('upload_status', 'ready')
            ->whereIn('purpose', [MediaPurpose::Gallery, MediaPurpose::Event, MediaPurpose::Library]);
    }

    /** @param Collection<int, Media> $files */
    public function load(User $owner, Collection $files, bool $lock = false): void
    {
        $files->load([
            'character',
            'event' => fn ($event) => $this->events->visibleTo($event->getQuery(), $owner),
            'libraryItems' => fn ($items) => $items->where('user_id', $owner->id)
                ->when($lock, fn ($rows) => $rows->lockForUpdate())
                ->withCount('members')
                ->with(['collections' => fn ($collections) => $collections->where('library_collections.user_id', $owner->id)
                    ->withCount('members')->orderBy('library_collections.id')]),
        ]);
        $files->loadCount(['shareLinks as active_links' => fn ($links) => $links->active(), 'audienceMembers']);
    }

    /** @return array<string, mixed> */
    public function describe(User $owner, Media $file): array
    {
        $event = $file->event;
        $library = $owner->canUseLibrary() ? $file->libraryItems->firstWhere('user_id', $owner->id) : null;
        $private = MediaPresenter::uploaderOnly($file);

        return [
            'ulid' => $file->ulid, 'filename' => $file->original_filename, 'source_path' => $private['source_path'],
            'captured_at' => $private['captured_at'] ?? $file->captured_at?->toIso8601String(),
            'destination' => ! $file->isSubmitted() ? 'not_submitted' : ($file->purpose === MediaPurpose::Gallery ? 'profile' : $file->purpose->value),
            'event' => $event ? ['ulid' => $event->ulid, 'name' => $event->name, 'visibility' => $event->visibility->value] : null,
            'in_library' => $library !== null,
            'collections' => $library?->collections->where('user_id', $owner->id)->map(fn ($c) => [
                'name' => $c->name, 'ulid' => $c->ulid, 'shared' => $c->members_count > 0,
            ])->values()->all() ?? [],
            'privacy' => [
                'audience' => $file->audience->value, 'specific_people' => (int) $file->audience_members_count,
                'discoverable' => (bool) $file->discoverable, 'active_share_links' => (int) $file->active_links,
                'persona' => $file->character?->display_name, 'direct_library_shares' => $library?->members_count ?? 0,
            ],
        ];
    }
}
