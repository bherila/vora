<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Chat\ChatGate;
use App\Services\Chat\ChatRequests;
use App\Services\Chat\ChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ChatRequestController extends Controller
{
    public function handle(Request $request, string $account, string $action, ChatGate $gate, ChatRequests $requests, ChatService $chat): JsonResponse
    {
        abort_if($request->all() !== [], 422);
        $viewerId = $request->user()->id;

        return DB::transaction(function () use ($viewerId, $account, $action, $gate, $requests, $chat): JsonResponse {
            $accounts = User::query()->where(fn ($q) => $q->whereKey($viewerId)->orWhere('public_ulid', $account))->orderBy('id')->lockForUpdate()->get();
            $viewer = $accounts->find($viewerId);
            $other = $accounts->firstWhere('public_ulid', $account);
            abort_unless($viewer instanceof User && $other instanceof User && $gate->eligible($viewer, $other) && $requests->sharedEvent($viewer, $other), 404);
            if ($action === 'ask') {
                if (! $gate->mayCreateOrSend($viewer, $other)) {
                    return response()->json(['success' => true, 'data' => ['status' => $requests->request($viewer, $other)]]);
                }
            } else {
                $requests->respond($viewer, $other, $action === 'accept');
                if ($action === 'decline') {
                    return response()->json(['success' => true, 'data' => ['status' => 'declined']]);
                }
            }

            return response()->json(['success' => true, 'data' => ['conversation' => $chat->conversationBetween($viewer, $other)->ulid]]);
        }, 3);
    }
}
