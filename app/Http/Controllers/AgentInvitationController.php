<?php

namespace App\Http\Controllers;

use App\Mcp\Code\Invitations;
use App\Models\ProviderInvitation;
use App\Services\Auth\ProviderInvitationService;
use BWH\Auth\Models\AuthAuditLog;
use BWH\Auth\OAuth\Invitations\InvitationReview;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class AgentInvitationController
{
    public function __construct(private Invitations $invitations, private InvitationReview $reviews, private ProviderInvitationService $service) {}

    public function show(Request $request, string $id): Response
    {
        $actor = $request->user();
        $binding = $this->invitations->binding($actor);
        $plan = $this->reviews->preview($binding, $id, $request->session()->token());
        $recipients = [];
        if ($plan['action'] === 'send') {
            $this->invitations->checkBalance($actor, count($plan['recipients']));
        }
        foreach ($plan['recipients'] as $entry) {
            $target = $this->invitations->target($actor, $plan['action'], $entry);
            $recipients[] = $target instanceof ProviderInvitation ? $target->email : $target;
        }

        return $this->page(['id' => $id, 'action' => $plan['action'], 'confirmation' => $plan['confirmation'], 'recipients' => $recipients]);
    }

    public function apply(Request $request, string $id): Response
    {
        abort_if($request->query->count() || array_diff(array_keys($request->all()), ['_token', 'confirmation']), 422);
        $data = $request->validate(['confirmation' => ['required', 'string', 'size:64']]);
        $actor = $request->user();
        $binding = $this->invitations->binding($actor);

        $lock = Cache::lock('agent-invitations:'.$actor->id, 60);
        abort_unless($lock->get(), 409);
        try {
            $plan = $this->reviews->claim($binding, $id, $request->session()->token(), $data['confirmation']);
            $action = $plan['action'];
            $count = count($plan['recipients']);
            if ($action === 'send') {
                $this->invitations->checkBalance($actor, $count);
            }
            foreach ($plan['recipients'] as $entry) {
                $this->invitations->target($actor, $action, $entry);
            }

            $this->service->reserveBrowserActions($actor, $count);
            $completed = 0;
            $deadline = microtime(true) + 15;
            foreach ($plan['recipients'] as $entry) {
                if (microtime(true) >= $deadline) {
                    break;
                }
                try {
                    $current = $actor->fresh();
                    abort_unless($current && $binding === $this->invitations->binding($current), 409);
                    $target = $this->invitations->target($current, $action, $entry);
                    // One submission per confirmed batch. Never persist or return an acceptance link.
                    if (is_string($target)) {
                        [, $issued] = $this->service->create($current, $target);
                        if (! $issued->emailSent) {
                            break;
                        }
                    } elseif ($action === 'resend') {
                        if (! $this->service->resend($current, $target)->emailSent) {
                            break;
                        }
                    } else {
                        $this->service->revoke($current, $target);
                    }
                    $completed++;
                } catch (Throwable) {
                    // An ambiguous delivery cannot be retried automatically. Return only confirmed counts.
                    break;
                }
            }

            AuthAuditLog::create([
                'user_id' => $actor->id, 'acting_user_id' => $actor->id,
                'event' => 'agent_invitations_confirmed', 'succeeded' => $completed === $count,
                'metadata' => ['action' => $action, 'count' => $count, 'completed' => $completed, 'batch' => hash('sha256', $id)],
            ]);

            return $this->page(compact('action', 'count', 'completed'));
        } finally {
            $lock->release();
        }
    }

    private function page(array $data): Response
    {
        return response()->view('media.agent-invitations', $data, 200, [
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Frame-Options' => 'DENY',
        ]);
    }
}
