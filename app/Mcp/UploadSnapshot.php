<?php

namespace App\Mcp;

use App\Enums\EventOriginalDownloads;
use App\Enums\EventVisibility;
use App\Enums\OriginalDownloadOverride;
use App\Models\FollowRequest;
use App\Models\Media;
use App\Models\PrivacyAuditLog;
use App\Models\User;
use App\Services\Uploads\Destinations\LockedDestination;
use App\Support\SiteFeatures;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Capture both the visible diff and the authorization state behind it under Submit's locks. */
final class UploadSnapshot
{
    public function __construct(private UploadFacts $facts) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{media: Media, action: string}>  $plan
     * @return array{changes: list<array<string, mixed>>, digest: string}
     */
    public function build(User $user, array $input, LockedDestination $target, array $plan): array
    {
        $state = [
            'input' => $input, 'owner' => $user->id, 'admin' => $user->isAdmin(),
            'modules' => app(SiteFeatures::class)->all(), 'library' => $user->canUseLibrary(),
            'profile' => $user->profile_audience,
            'profile_members' => $user->profileAudienceMembers()->orderBy('user_id')->lockForUpdate()->pluck('user_id')->all(),
            'restrictions' => $user->restrictions()->active()->lockForUpdate()->orderBy('id')->pluck('capability', 'id')->all(),
        ];
        if ($input['kind'] === 'profile') {
            $state['relationships'] = FollowRequest::query()->where('status', FollowRequest::STATUS_ACCEPTED)
                ->where(fn ($edges) => $edges->where('recipient_id', $user->id)->orWhere('requester_id', $user->id))
                ->orderBy('id')->lockForUpdate()->get(['id', 'recipient_id', 'recipient_character_id', 'requester_id'])->toArray();
        }
        $event = $target->event;
        $collection = $target->destination->collection;
        if ($event) {
            $members = $this->members('event_user', 'event_id', $event->id);
            $state['event'] = [$event->getRawOriginal(), $members];
            $audience = $event->visibility === EventVisibility::Everyone ? 'Everyone at the event' : count($members).' selected attendees';
            $to = "Event “{$event->name}” · {$audience} · {$event->timezone}";
        } elseif ($collection) {
            $collection->refresh();
            $members = $this->members('library_collection_members', 'library_collection_id', $collection->id);
            $state['collection'] = [$collection->getRawOriginal(), $members];
            $access = $members === [] ? 'Private collection' : count($members).' members can view and save these files, regardless of profile privacy';
            $to = "Add to “{$collection->name}” · {$access}. Existing access stays in place.";
        } elseif ($input['kind'] === 'collection') {
            $to = 'Add to your private Library. Existing access stays in place.';
        } else {
            $to = 'Profile · '.str_replace('_', ' ', $input['audience'])
                .(($input['discoverable'] ?? false) ? ' · Listed in Explore' : ' · Hidden from Explore')
                .'. Existing posts follow this privacy. Public links and Library access stay in place.';
        }

        $files = new Collection(array_column($plan, 'media'));
        $this->facts->load($user, $files, lock: true);
        $auditIds = PrivacyAuditLog::query()->where('privacyable_type', (new Media)->getMorphClass())
            ->whereIn('privacyable_id', $files->modelKeys())->groupBy('privacyable_id')
            ->selectRaw('privacyable_id, MAX(id) AS latest')->pluck('latest', 'privacyable_id');
        $files->load(['shareLinks' => fn ($links) => $links->active()->orderBy('id')->lockForUpdate()
            ->select(['id', 'media_id', 'expires_at', 'include_live'])]);
        $changes = [];
        foreach ($plan as ['media' => $file, 'action' => $action]) {
            abort_unless($file->user_id === $user->id && $user->can('view', $file) && $user->can('update', $file), 404);
            $before = $this->facts->describe($user, $file);
            $state['files'][] = [
                $file->getRawOriginal(), $file->privacySnapshot(), $action,
                $file->character?->getRawOriginal(), $file->character?->privacySnapshot(),
                $file->shareLinks->toArray(), $auditIds->get($file->id),
            ];
            foreach ($file->libraryItems as $item) {
                $state['library'][$item->id] = [
                    $item->getRawOriginal(), $this->members('library_item_members', 'library_item_id', $item->id),
                ];
                foreach ($item->collections->sortBy('id') as $existing) {
                    $state['library'][$item->id][] = [
                        $existing->getRawOriginal(), $this->members('library_collection_members', 'library_collection_id', $existing->id),
                    ];
                }
            }
            $effect = $to;
            if ($collection && $file->libraryItems->contains(fn ($item) => $item->collections->contains($collection))) {
                $action = 'unchanged';
            } elseif ($input['kind'] === 'collection' && ! $collection && $before['in_library']) {
                $action = 'unchanged';
            }
            if ($input['kind'] === 'profile' && $before['privacy']['specific_people'] > 0) {
                $effect .= ' This replaces the current list of selected people.';
            }
            if ($event) {
                $downloads = match ($file->original_download ?? OriginalDownloadOverride::Inherit) {
                    OriginalDownloadOverride::Allow => true,
                    OriginalDownloadOverride::Block => false,
                    OriginalDownloadOverride::Inherit => ($event->original_downloads ?? EventOriginalDownloads::Everyone) === EventOriginalDownloads::Everyone,
                };
                $effect .= $downloads ? ' · Attendees can download originals' : ' · Only owners and organizers can download originals';
            }
            $changes[] = [
                'file' => $file->ulid, 'filename' => $before['filename'], 'source_path' => $before['source_path'],
                'from' => $this->current($before), 'to' => $action === 'unchanged' ? 'Already there. No change.' : $effect,
                'target' => $target->destination->ulid(),
            ];
        }

        // Bind to membership, even if one member was replaced by another and
        // the displayed count did not change. Never return the roster or raw rows.
        return ['changes' => $changes, 'digest' => hash('sha256', serialize([$state, $changes]))];
    }

    /** @return list<int> */
    private function members(string $table, string $column, int $id): array
    {
        return DB::table($table)->where($column, $id)->orderBy('user_id')->lockForUpdate()->pluck('user_id')->map('intval')->values()->all();
    }

    /** @param array<string, mixed> $before */
    private function current(array $before): string
    {
        $privacy = $before['privacy'];
        $audience = $privacy['audience'] === 'specific'
            ? ($privacy['specific_people'] === 0 ? 'Only me' : $privacy['specific_people'].' selected people')
            : $privacy['audience'];
        $parts = [ucfirst(str_replace('_', ' ', $before['destination']))];
        if ($before['event']) {
            $parts[] = $before['event']['name'].' ('.$before['event']['visibility'].')';
        } else {
            $parts[] = $audience;
            $parts[] = $privacy['discoverable'] ? 'Listed in Explore' : 'Hidden from Explore';
        }
        if ($privacy['persona']) {
            $parts[] = 'Persona '.$privacy['persona'];
        }
        if ($privacy['active_share_links']) {
            $parts[] = $privacy['active_share_links'].' active public links';
        }
        if ($before['in_library']) {
            $parts[] = 'Library';
        }
        if ($privacy['direct_library_shares']) {
            $parts[] = $privacy['direct_library_shares'].' direct Library shares';
        }
        foreach ($before['collections'] as $collection) {
            $parts[] = $collection['name'].($collection['shared'] ? ' (shared)' : ' (private)');
        }

        return implode(' · ', $parts);
    }
}
