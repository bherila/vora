<?php

namespace App\Mcp;

use App\Http\Requests\Uploads\SubmitUploadsRequest;
use App\Models\Media;
use App\Models\User;
use App\Services\Media\AccountStorageQuota;
use App\Services\Uploads\UploadSubmitService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** MCP may create proposals. Only the signed-in browser can review and apply one. */
final class UploadReview
{
    public function __construct(
        private AccountStorageQuota $quota,
        private UploadConnection $connection,
        private UploadSubmitService $submit,
        private UploadSnapshot $snapshot,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function propose(User $owner, array $input): array
    {
        return DB::transaction(function () use ($owner, $input): array {
            $user = $this->quota->lock($owner);
            $grant = hash('sha256', (string) request()->bearerToken());
            abort_unless($this->connection->digest($user) === $grant, 403);
            $id = (string) Str::uuid();
            $input['request_id'] = $id;
            $input['batch'] = (string) Str::uuid();
            [$preview] = $this->inspect($user, $input);
            $expires = now()->addMinutes(10);
            // Keep only the selection and a fingerprint. No paths, names or
            // share details are copied into the proposal store.
            Cache::put($this->key($user, $id), [
                'grant' => $grant, 'input' => $input, 'digest' => $preview['digest'],
                'confirmation' => Str::random(64),
            ], $expires);

            return [
                'changes' => $preview['changes'],
                'review_url' => rtrim((string) config('app.url'), '/').route('upload-agent.review', $id, false),
                'expires_at' => $expires->toIso8601String(),
            ];
        });
    }

    /** @return array<string, mixed> */
    public function review(User $owner, string $id, ?string $confirmation = null): array
    {
        return DB::transaction(function () use ($owner, $id, $confirmation): array {
            $user = $this->quota->lock($owner);
            $key = $this->key($user, $id);
            $pending = Cache::get($key);
            abort_unless($pending !== null && $pending['grant'] === $this->connection->digest($user), 404);
            if ($confirmation !== null) {
                abort_unless(hash_equals($pending['confirmation'], $confirmation), 403);
            }

            [$preview, $request] = $this->inspect($user, $pending['input']);
            abort_unless(hash_equals($pending['digest'], $preview['digest']), 409, 'This proposal has changed. Request a new preview.');
            if ($confirmation === null) {
                return ['changes' => $preview['changes'], 'confirmation' => $pending['confirmation']];
            }
            Cache::forget($key);

            // Still inside the same transaction with the destination, account
            // and files locked. Submit repeats the plan and handles replay.
            return $this->submit->submit($user, $request);
        });
    }

    public function key(User $user, string $id): string
    {
        return "upload-review:{$user->id}:{$id}";
    }

    /**
     * Build a fresh web Submit request for exactly the server-stored selection.
     * Profile changes use Submit's explicit per-file privacy edit path.
     *
     * @param  array<string, mixed>  $input
     * @return array{array{changes: list<array<string, mixed>>, digest: string}, SubmitUploadsRequest}
     */
    private function inspect(User $user, array $input): array
    {
        abort_unless($this->connection->eligible($user), 403);
        $payload = [
            'request_id' => $input['request_id'], 'upload_batch' => $input['batch'],
            'media_ulids' => $input['files'],
            'destination' => ['kind' => $input['kind'], 'ulid' => $input['target'] ?? null],
        ];
        if ($input['kind'] === 'collection') {
            // The signed-in page always discloses shared access, and membership
            // is part of the digest checked before this flag can be applied.
            $payload['destination']['confirm_shared'] = true;
        }
        if ($input['kind'] === 'profile') {
            $payload['announce'] = false;
            $payload['audience'] = $input['audience'] === 'only_me' ? 'specific' : $input['audience'];
            $payload['discoverable'] = (bool) ($input['discoverable'] ?? false);
            $files = Media::query()->where('user_id', $user->id)->whereIn('ulid', array_map('strtoupper', $input['files']))
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($files as $file) {
                if ($file->isSubmitted()) {
                    $payload['privacy_edits'][] = ['ulid' => $file->ulid, 'expected' => $file->privacySnapshot()];
                }
            }
        }

        $request = SubmitUploadsRequest::create('/api/uploads/commit', 'POST', $payload, server: [
            'REMOTE_ADDR' => request()->ip(), 'HTTP_USER_AGENT' => request()->userAgent(), 'HTTP_ACCEPT' => 'application/json',
        ]);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->setUserResolver(static fn () => $user);
        $request->validateResolved();
        [$target, $plan] = $this->submit->prepare($user, $request);

        return [$this->snapshot->build($user, $input, $target, $plan), $request];
    }
}
