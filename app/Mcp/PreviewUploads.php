<?php

namespace App\Mcp;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class PreviewUploads extends Tool
{
    public const LIMIT = 25;

    private const UNAVAILABLE = 'The files or destination are unavailable for this change. Refresh the lists and check the access settings.';

    protected string $name = 'preview_uploads';

    protected string $description = 'Propose up to 25 files for one destination. Use one proposal per group. Pass the review URL to the owner for confirmation. No change is made here. A profile proposal sets privacy, including on existing posts, and retains existing public links and Library access.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'files' => $schema->array()->items($schema->string())->min(1)->max(self::LIMIT)->unique()->required()->description('File ULIDs from list_uploads'),
            'kind' => $schema->string()->enum(['profile', 'event', 'collection'])->required(),
            'target' => $schema->string()->description('Event or collection ULID. Omit for unfiled Library or profile.'),
            'audience' => $schema->string()->enum(['only_me', 'followers', 'mutuals', 'everyone'])->description('Required for profile only.'),
            'discoverable' => $schema->boolean()->description('Profile only. Defaults to false.'),
        ];
    }

    public function handle(Request $request, UploadReview $review): Response
    {
        $owner = request()->user();
        assert($owner instanceof User);
        $args = $request->all();
        if (array_diff(array_keys($args), ['files', 'kind', 'target', 'audience', 'discoverable']) || ! is_array($args['files'] ?? null) || count($args['files']) > self::LIMIT) {
            return Response::error('Provide only the documented fields and 1–25 file ULIDs.');
        }
        $input = $request->validate([
            'files' => ['required', 'list', 'min:1', 'max:'.self::LIMIT],
            'files.*' => ['required', 'string', 'ulid', 'distinct:ignore_case'],
            'kind' => ['required', 'string', 'in:profile,event,collection'],
            'target' => ['required_if:kind,event', 'prohibited_if:kind,profile', 'string', 'ulid'],
            'audience' => ['required_if:kind,profile', 'prohibited_unless:kind,profile', 'string', 'in:only_me,followers,mutuals,everyone'],
            'discoverable' => ['sometimes', 'prohibited_unless:kind,profile', 'boolean'],
        ]);
        if (($input['audience'] ?? null) === 'only_me' && ($input['discoverable'] ?? false)) {
            return Response::error('Only me uploads cannot be discoverable.');
        }

        try {
            return Response::json($review->propose($owner, $input));
        } catch (ValidationException $exception) {
            $refused = $this->refusedFiles($exception, $input['files']);

            return Response::error($refused === [] ? self::UNAVAILABLE
                : 'Nothing was proposed. Leave out these files, or choose another destination: '.implode(' ', $refused));
        } catch (AuthorizationException|ModelNotFoundException|HttpExceptionInterface|HttpResponseException) {
            return Response::error(self::UNAVAILABLE);
        }
    }

    /**
     * Submit's per-file refusals, which the owner's browser shows for the same
     * files (such as a capture time outside the Event's capture-time rule),
     * each named by the ULID it was asked about.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    private function refusedFiles(ValidationException $exception, array $files): array
    {
        $refused = [];
        foreach ($exception->errors() as $key => $messages) {
            if (preg_match('/\Amedia_ulids\.(\d+)\z/', $key, $match) === 1 && isset($files[(int) $match[1]])) {
                $refused[] = $files[(int) $match[1]].': '.implode(' ', $messages);
            }
        }

        return $refused;
    }
}
