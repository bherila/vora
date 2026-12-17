<?php

namespace App\Http\Controllers;

use App\Mcp\UploadConnection;
use App\Mcp\UploadReview;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class UploadAgentController
{
    public function __construct(private UploadConnection $connection, private UploadReview $reviews) {}

    public function show(Request $request): Response
    {
        return $this->page(['connected' => $this->connection->digest($request->user()) !== null]);
    }

    public function connect(Request $request): Response
    {
        return $this->page(['connected' => true, 'token' => $this->connection->connect($request->user())]);
    }

    public function revoke(Request $request): Response
    {
        $this->connection->disconnect($request->user());

        return $this->page(['connected' => false, 'message' => 'Access revoked. Pending reviews have expired.']);
    }

    public function review(Request $request, string $id): Response
    {
        return $this->showReview($request->user(), $id);
    }

    public function confirm(Request $request, string $id): Response
    {
        // Neither an MCP bearer nor a preview URL can consent. Accept only
        // the one-time value from the signed-in owner's review page.
        abort_if(array_diff(array_keys($request->all()), ['_token', 'confirmation']) !== [], 422);
        $value = $request->post('confirmation');
        abort_unless(is_string($value) && strlen($value) === 64, 422);

        return $this->showReview($request->user(), $id, $value);
    }

    private function showReview(User $owner, string $id, ?string $confirmation = null): Response
    {
        try {
            $result = $this->reviews->review($owner, $id, $confirmation);
        } catch (AuthorizationException|ModelNotFoundException|ValidationException|HttpResponseException|HttpExceptionInterface $error) {
            if ($error instanceof HttpExceptionInterface && $error->getStatusCode() === 403 && $confirmation !== null) {
                throw $error;
            }
            Cache::forget($this->reviews->key($owner, $id));

            return $this->page(['message' => 'This preview is no longer valid. Nothing changed. Ask for a new preview.'], 409);
        }

        return $confirmation === null
            ? $this->page(['id' => $id, ...$result])
            : $this->page(['message' => 'Review complete. Your confirmed changes have been applied.']);
    }

    /** @param array<string, mixed> $data */
    private function page(array $data, int $status = 200): Response
    {
        return response()->view('media.agent', $data, $status, [
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Frame-Options' => 'DENY',
        ]);
    }
}
