<?php

namespace App\Http\Controllers;

use App\Http\Requests\Uploads\ConfirmUploadReviewRequest;
use App\Mcp\UploadConnection;
use App\Mcp\UploadReview;
use App\Models\UploadSubmitRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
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
        return $this->page([
            'invitations' => $this->connection->invitationGrant($request->user()) !== null,
            'connected' => $this->connection->digest($request->user()) !== null,
            'message' => $request->session()->get('upload_agent_result'),
        ]);
    }

    public function connect(Request $request): Response
    {
        $invitations = $request->post('invitations') === '1';
        $admin = $request->post('admin_photos') === '1';

        return $this->page(['connected' => true, 'adminPhotos' => $admin, 'invitations' => $invitations, 'token' => $this->connection->connect($request->user(), $admin, $invitations)]);
    }

    public function revoke(Request $request): Response
    {
        $this->connection->disconnect($request->user());

        return $this->page(['connected' => false, 'message' => __('Manual access revoked. Its pending reviews have expired.')]);
    }

    public function review(Request $request, string $id): Response
    {
        $result = $this->processReview($request->user(), $id);

        return $result instanceof Response ? $result : $this->page(['id' => $id, ...$result]);
    }

    public function confirm(ConfirmUploadReviewRequest $request, string $id): Response|RedirectResponse
    {
        $result = $this->processReview($request->user(), $id, $request->validated('confirmation'));

        return $result instanceof Response ? $result : redirect()->route('upload-agent.show', [], 303)
            ->with('upload_agent_result', __('Review complete. Your confirmed changes have been applied.'));
    }

    /** @return array<string, mixed>|Response */
    private function processReview(User $owner, string $id, ?string $confirmation = null): array|Response
    {
        try {
            return $this->reviews->review($owner, $id, $confirmation);
        } catch (AuthorizationException|ModelNotFoundException|ValidationException|HttpResponseException|HttpExceptionInterface $error) {
            if ($error instanceof HttpExceptionInterface && $error->getStatusCode() === 403 && $confirmation !== null) {
                throw $error;
            }
            Cache::forget($this->reviews->key($owner, $id));

            // The review ID is also Submit's request ID. Only a committed
            // Submit leaves a receipt, even if the first response was lost.
            $applied = UploadSubmitRequest::query()->where('user_id', $owner->id)->where('request_id', $id)->exists();

            return $this->page(['message' => $applied
                ? __('This list was already applied. No changes were repeated.')
                : __('This preview is no longer valid. Ask for a new preview.')], 409);
        }
    }

    /** @param array<string, mixed> $data */
    private function page(array $data, int $status = 200): Response
    {
        return response()->view('media.agent', $data, $status, [
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Frame-Options' => 'DENY',
        ]);
    }
}
