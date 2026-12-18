<?php

namespace App\Mcp;

use App\Models\User;
use App\Support\InstanceFeatures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/** An agent may suggest a filter. Only the admin's session can resolve its matches. */
final class ProposeMediaTag extends Tool
{
    protected string $name = 'propose_media_tag';

    protected string $description = 'Suggest adding or removing a site tag such as official on one uploader’s media in one Event. Use the Event ULID and attendee_id from the gallery filter. Return the review URL to the administrator. No uploads or counts are disclosed and no edits are made.';

    public function shouldRegister(): bool
    {
        return request()->user()?->isAdmin() === true && InstanceFeatures::enabled('events');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'event_ulid' => $schema->string()->required(),
            'attendee_id' => $schema->integer()->required(),
            'label' => $schema->string()->required()->description('Existing tag slug, e.g. official'),
            'action' => $schema->string()->enum(['add', 'remove'])->required(),
        ];
    }

    public function handle(Request $request, UploadConnection $connection): Response
    {
        $user = request()->user();
        $grant = hash('sha256', (string) request()->bearerToken());
        if (! $this->shouldRegister() || $connection->digest($user) !== $grant || array_diff(array_keys($request->all()), ['event_ulid', 'attendee_id', 'label', 'action'])) {
            return Response::error('Only an organizer can propose one uploader and Event.');
        }
        $params = $request->validate([
            'event_ulid' => ['required', 'string', 'ulid'],
            'attendee_id' => ['required', 'integer', 'min:1'],
            'label' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9-]+$/D'],
            'action' => ['required', 'in:add,remove'],
        ]);
        $params['attendee_id'] = (string) $params['attendee_id'];
        $id = Str::random(48);
        $expires = now()->addMinutes(10);
        Cache::put("tag-proposal:{$user->id}:$id", ['grant' => $grant, 'params' => $params], $expires);
        $url = rtrim((string) config('app.url'), '/').'/events?'.http_build_query([
            'event_ulid' => $params['event_ulid'], 'attendee_id' => $params['attendee_id'],
        ]).'#'.http_build_query(['proposal' => $id, 'action' => $params['action'], 'label' => $params['label']]);

        return Response::json(['review_url' => $url, 'expires_at' => $expires->toIso8601String()]);
    }

    /** @param array<string,mixed> $params */
    public static function verify(User $user, array $params): void
    {
        $saved = Cache::get("tag-proposal:{$user->id}:".$params['proposal']);
        unset($params['proposal']);
        $error = 'This proposal is no longer available. Ask for a fresh proposal.';
        abort_unless($saved && app(UploadConnection::class)->digest($user) === $saved['grant'], 409, $error);
        $expected = ['scope' => 'matching', ...$saved['params']];
        ksort($expected);
        ksort($params);
        abort_unless($params === $expected, 409, $error);
    }
}
