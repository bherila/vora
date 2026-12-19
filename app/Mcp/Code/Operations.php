<?php

namespace App\Mcp\Code;

use App\Mcp\ListDestinations;
use App\Mcp\ListUploads;
use App\Mcp\PreviewUploads;
use App\Mcp\ProposeMediaTag;
use App\Mcp\UploadConnection;
use Laravel\Mcp\Request;

final class Operations
{
    private const OWNER = [
        'list_uploads' => [ListUploads::class, '{after?: ULID, unsubmitted_only?: boolean}'],
        'list_destinations' => [ListDestinations::class, '{page?: number}'],
        'preview_uploads' => [PreviewUploads::class, '{files: ULID[1..25], kind: event|collection|profile, target?: ULID, audience?: string, discoverable?: boolean}'],
        'propose_media_tag' => [ProposeMediaTag::class, '{event_ulid: ULID, attendee_id: number, label: string, action: add|remove}'],
    ];

    public function __construct(private UploadConnection $connection) {}

    /** @return array<string,string> */
    public function catalog(): array
    {
        if (request()->attributes->get('invitation_only')) {
            $actor = request()->user()->fresh();
            abort_unless($actor && ($grant = $this->connection->invitationGrant($actor)) && $grant === $this->connection->reviewGrant($actor), 403);

            return Invitations::catalog($actor);
        }
        $catalog = [];
        foreach (self::OWNER as $name => [$class, $signature]) {
            $tool = new $class;
            if ($tool->eligibleForRegistration()) {
                $catalog[$name] = $signature.' '.$tool->description();
            }
        }

        $actor = request()->user();
        if ($this->connection->adminPhotos($actor, $this->connection->reviewGrant($actor))) {
            $catalog += AdminPhotos::CATALOG;
        }

        return $catalog;
    }

    /** @param array<string,mixed> $args */
    public function call(string $name, array $args): mixed
    {
        $actor = request()->user()->fresh();
        abort_unless($actor && $this->connection->eligible($actor) && $this->connection->reviewGrant($actor)
            && isset($this->catalog()[$name]), 403);
        if (request()->attributes->get('invitation_only')) {
            return app(Invitations::class)->run($actor, $name, $args);
        }
        if (isset(AdminPhotos::CATALOG[$name])) {
            abort_unless($this->connection->adminPhotos($actor, $this->connection->reviewGrant($actor)), 403);

            return app(AdminPhotos::class)->run($actor, $name, $args);
        }
        $tool = new (self::OWNER[$name][0]);
        $reply = app()->call([$tool, 'handle'], ['request' => new Request($args)]);
        abort_if($reply->isError(), 422);

        return json_decode($reply->content()->toTool($tool)['text'], true, 32, JSON_THROW_ON_ERROR);
    }
}
