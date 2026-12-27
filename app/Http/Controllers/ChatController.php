<?php

namespace App\Http\Controllers;

use App\Enums\MediaPurpose;
use App\Http\Requests\Chat\CreateConversationRequest;
use App\Http\Requests\Chat\ListChatConversationsRequest;
use App\Http\Requests\Chat\ListChatMediaSendsRequest;
use App\Http\Requests\Chat\ListChatMessagesRequest;
use App\Http\Requests\Chat\ReadChatMessageRequest;
use App\Http\Requests\Chat\SendChatMessageRequest;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatParticipant;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Chat\ChatGate;
use App\Services\Chat\ChatInbox;
use App\Services\Chat\ChatRequests;
use App\Services\Chat\ChatService;
use App\Services\Events\EventAccess;
use App\Support\ChatCursor;
use App\Support\ChatPresenter;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ChatController extends Controller
{
    private const PAGE_SIZE = 24;

    private const MEDIA_SENDS_LIMIT = 50;

    public function __construct(
        private readonly ChatGate $gate,
        private readonly ChatInbox $inbox,
        private readonly ChatService $chat,
        private readonly ChatPresenter $presenter,
        private readonly EventAccess $events,
    ) {}

    public function page(): View
    {
        return view('chat.index');
    }

    public function index(ListChatConversationsRequest $request, ChatRequests $requests): JsonResponse
    {
        $viewer = $request->user();
        $query = $this->gate
            ->constrainVisibleConversations(ChatConversation::query(), $viewer)
            ->join('chat_participants as inbox_chat_participants', function ($join) use ($viewer): void {
                $join->on('inbox_chat_participants.conversation_id', '=', 'chat_conversations.id')
                    ->where('inbox_chat_participants.user_id', $viewer->id);
            })
            ->select('chat_conversations.*', 'inbox_chat_participants.last_activity_at as inbox_activity_at')
            ->with($this->conversationRelations());

        $cursor = $request->validated('cursor');
        if (is_string($cursor) && $cursor !== '') {
            $decoded = ChatCursor::decode($cursor, 'conversation');
            $query->where(function (Builder $boundary) use ($decoded): void {
                $boundary->where('inbox_chat_participants.last_activity_at', '<', $decoded['timestamp'])
                    ->orWhere(function (Builder $tie) use ($decoded): void {
                        $tie->where('inbox_chat_participants.last_activity_at', $decoded['timestamp'])
                            ->where('chat_conversations.ulid', '<', $decoded['ulid']);
                    });
            });
        }

        $items = $query
            ->orderByDesc('inbox_chat_participants.last_activity_at')
            ->orderByDesc('chat_conversations.ulid')
            ->limit(self::PAGE_SIZE + 1)
            ->get();
        $hasMore = $items->count() > self::PAGE_SIZE;
        $page = $items->take(self::PAGE_SIZE)->values();
        $last = $page->last();

        $upload = $this->ownEventUpload($viewer, $request->validated('media'));
        $event = $upload?->event;
        if (! $this->events->canView($viewer, $event)) {
            $event = null;
        }
        // Which of these chats already hold this upload, however long ago it was sent.
        $holding = $upload instanceof Media && $event instanceof Event
            ? $this->ownMediaSends($viewer, [$upload->id])->whereIn('conversation_id', $page->pluck('id'))->distinct()->pluck('conversation_id')->flip()
            : collect();

        return response()->json([
            'success' => true,
            'requests' => $cursor ? [] : $requests->incoming($viewer)->orderBy('cr.created_at')->orderBy('users.id')->limit(self::PAGE_SIZE)
                ->get(['users.public_ulid', 'users.display_name', 'users.name'])->map(fn (User $user): array => ['id' => $user->public_ulid, 'display_name' => $user->display_name ?: $user->name]),
            'data' => $page
                ->map(fn (ChatConversation $conversation): array => $this->presenter->conversation($conversation, $viewer)
                    + ($event instanceof Event ? [
                        'in_event' => $this->events->canView($this->presenter->otherParticipant($conversation, $viewer), $event),
                        'media_sent' => $holding->has($conversation->id),
                    ] : [])),
            'next_cursor' => $hasMore && $last instanceof ChatConversation
                ? ChatCursor::encode(
                    'conversation',
                    (string) $last->getAttribute('inbox_activity_at'),
                    $last->ulid,
                )
                : null,
        ]);
    }

    public function sync(Request $request): JsonResponse
    {
        $viewer = $request->user()->fresh();
        $token = hash_hmac(
            'sha256',
            $viewer->id.':'.$viewer->chat_sync_version,
            (string) config('app.key'),
        );
        $etag = '"'.$token.'"';

        if ($request->header('If-None-Match') === $etag) {
            return response()->json(status: 304)->withHeaders([
                'ETag' => $etag,
                'Cache-Control' => 'private, no-cache',
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => ['cursor' => $token],
        ])->withHeaders([
            'ETag' => $etag,
            'Cache-Control' => 'private, no-cache',
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $viewer = $request->user();

        return response()->json([
            'success' => true,
            'data' => ['count' => $this->inbox->unreadCount($viewer)],
        ]);
    }

    public function store(CreateConversationRequest $request): JsonResponse
    {
        $viewer = $request->user();
        $recipient = User::query()
            ->where('public_ulid', $request->validated('recipient_id'))
            ->first();

        if (! $recipient instanceof User) {
            return $this->unavailable();
        }

        try {
            $conversation = $this->chat->conversationBetween($viewer, $recipient);
        } catch (DomainException) {
            return $this->unavailable();
        }

        $conversation->load($this->conversationRelations());

        return response()->json([
            'success' => true,
            'data' => $this->presenter->conversation($conversation, $viewer),
        ], $conversation->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        $viewer = $request->user();
        $resolved = $this->resolveVisible($viewer, $conversation);

        return response()->json([
            'success' => true,
            'data' => $this->presenter->conversation($resolved, $viewer),
        ]);
    }

    public function messages(ListChatMessagesRequest $request, string $conversation): JsonResponse
    {
        $viewer = $request->user();
        $resolved = $this->resolveVisible($viewer, $conversation);
        $query = ChatMessage::query()->unexpired()->when($request->boolean('gallery'), fn ($q) => $q->whereNotNull('media_id'))
            ->where('conversation_id', $resolved->id)
            ->with('sender');
        $after = $request->validated('after');

        if (is_string($after)) {
            $boundary = ChatMessage::query()
                ->where('conversation_id', $resolved->id)
                ->where('ulid', $after)
                ->first();
            if (! $boundary instanceof ChatMessage) {
                throw ValidationException::withMessages(['after' => __('The message cursor is invalid.')]);
            }

            $query->where(function (Builder $newer) use ($boundary): void {
                $newer->where('created_at', '>', $boundary->created_at)
                    ->orWhere(function (Builder $tie) use ($boundary): void {
                        $tie->where('created_at', $boundary->created_at)
                            ->where('ulid', '>', $boundary->ulid);
                    });
            })->orderBy('created_at')->orderBy('ulid');
        } else {
            $cursor = $request->validated('cursor');
            if (is_string($cursor)) {
                $decoded = ChatCursor::decode($cursor, 'message');
                $query->where(function (Builder $older) use ($decoded): void {
                    $older->where('created_at', '<', $decoded['timestamp'])
                        ->orWhere(function (Builder $tie) use ($decoded): void {
                            $tie->where('created_at', $decoded['timestamp'])
                                ->where('ulid', '<', $decoded['ulid']);
                        });
                });
            }

            $query->orderByDesc('created_at')->orderByDesc('ulid');
        }

        $items = $query->limit(self::PAGE_SIZE + 1)->get();
        $hasMore = $items->count() > self::PAGE_SIZE;
        $page = $items->take(self::PAGE_SIZE)->values();
        $last = $page->last();

        return response()->json([
            'success' => true,
            'watched' => $request->filled('watch') ? ChatMessage::query()->unexpired()->where('conversation_id', $resolved->id)
                ->whereIn('ulid', $request->validated('watch'))->get(['ulid', 'saved', 'expires_at', 'unopened'])
                ->map(fn (ChatMessage $m): array => ['id' => $m->ulid, 'saved' => $m->saved, 'expires_at' => $m->expires_at?->toIso8601String(), 'unopened' => $m->unopened]) : [],
            'data' => $page->map(fn (ChatMessage $message): array => $this->presenter->message($message, $viewer)),
            'next_cursor' => $hasMore && $last instanceof ChatMessage
                ? ($after !== null
                    ? $last->ulid
                    : ChatCursor::encode(
                        'message',
                        $last->created_at?->format('Y-m-d H:i:s') ?? '',
                        $last->ulid,
                    ))
                : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function send(SendChatMessageRequest $request, string $conversation): JsonResponse
    {
        $viewer = $request->user();
        $resolved = $this->resolveVisible($viewer, $conversation);

        try {
            $message = $this->chat->send(
                $viewer,
                $resolved,
                $request->validated('client_message_id'),
                $request->validated('body') ?? 'Private photo',
                $request->validated('photo'),
            );
        } catch (DomainException) {
            return $this->unavailable();
        }

        $message->load('sender');

        return response()->json([
            'success' => true,
            'data' => $this->presenter->message($message, $viewer),
        ], $message->wasRecentlyCreated ? 201 : 200);
    }

    public function markRead(ReadChatMessageRequest $request, string $conversation): JsonResponse
    {
        $viewer = $request->user();
        $resolved = $this->resolveVisible($viewer, $conversation);
        $message = ChatMessage::query()
            ->where('conversation_id', $resolved->id)
            ->where('ulid', $request->validated('message_id'))
            ->first();

        if (! $message instanceof ChatMessage) {
            $this->notFound();
        }

        $message = $this->chat->markRead($viewer, $resolved, $message);
        $participant = ChatParticipant::query()
            ->where('conversation_id', $resolved->id)
            ->where('user_id', $viewer->id)
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => ['unread_count' => $participant->unread_count, 'message' => $this->presenter->message($message->load('sender'), $viewer)],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function keep(Request $request, string $conversation, string $message): JsonResponse
    {
        $viewer = $request->user();
        $item = $this->chat->keep($viewer, $this->resolveVisible($viewer, $conversation), $message, $request->isMethod('put'));

        return response()->json(['success' => true, 'data' => $this->presenter->message($item->load('sender'), $viewer)])->header('Cache-Control', 'private, no-store');
    }

    public function unsend(Request $request, string $conversation, string $message): JsonResponse
    {
        $resolved = $this->resolveVisible($request->user(), $conversation);
        $this->chat->unsend($request->user(), $resolved, $resolved->messages()->where('ulid', $message)->firstOrFail());

        return response()->json(['success' => true]);
    }

    /**
     * The viewer's own sends of one of their media items, newest first. Only
     * messages the viewer sent are read, so a media ulid that is unknown, is
     * someone else's, or was never sent answers the same empty list. Unsent
     * messages are expired at once, so unexpired() leaves them out, as the
     * thread does; threads the viewer can no longer read are left out in SQL.
     */
    public function mediaSends(ListChatMediaSendsRequest $request, string $ulid): JsonResponse
    {
        $viewer = $request->user();
        $query = $this->ownMediaSends($viewer, Media::query()->where('ulid', $ulid)->where('user_id', $viewer->id)->select('id'))
            ->with('conversation.participants.user.profilePicture');
        $cursor = $request->validated('cursor');
        if (is_string($cursor) && $cursor !== '') {
            $decoded = ChatCursor::decode($cursor, 'media-send');
            $query->where(function (Builder $older) use ($decoded): void {
                $older->where('created_at', '<', $decoded['timestamp'])
                    ->orWhere(function (Builder $tie) use ($decoded): void {
                        $tie->where('created_at', $decoded['timestamp'])
                            ->where('ulid', '<', $decoded['ulid']);
                    });
            });
        }
        $items = $query->orderByDesc('created_at')->orderByDesc('ulid')->limit(self::MEDIA_SENDS_LIMIT + 1)->get();
        $page = $items->take(self::MEDIA_SENDS_LIMIT)->values();
        $last = $page->last();

        return response()->json([
            'success' => true,
            'data' => $page->map(fn (ChatMessage $message): array => $this->presenter->mediaSend($message, $viewer)),
            'next_cursor' => $items->count() > self::MEDIA_SENDS_LIMIT && $last instanceof ChatMessage
                ? ChatCursor::encode('media-send', (string) $last->created_at, $last->ulid)
                : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * The viewer's own messages, still in the chat, that carry one of the
     * given media, in threads the viewer can still read.
     *
     * @param  Builder<Media>|list<int>  $media
     * @return Builder<ChatMessage>
     */
    private function ownMediaSends(User $viewer, Builder|array $media): Builder
    {
        return ChatMessage::query()
            ->unexpired()
            ->where('sender_user_id', $viewer->id)
            ->whereIn('media_id', $media)
            ->whereIn('conversation_id', $this->gate
                ->constrainVisibleConversations(ChatConversation::query(), $viewer)
                ->select('chat_conversations.id'));
    }

    /**
     * The Event of one of the viewer's own Event uploads, members loaded, so
     * the photo's sender can see who is outside it before sending it to them.
     * It only says whether a person the viewer already chats with can see an
     * Event the viewer is in, which the attendee directory already tells them.
     */
    private function ownEventUpload(User $viewer, mixed $ulid): ?Media
    {
        if (! is_string($ulid) || $ulid === '') {
            return null;
        }

        return Media::query()
            ->where('ulid', $ulid)
            ->where('user_id', $viewer->id)
            ->where('purpose', MediaPurpose::Event->value)
            ->whereNotNull('event_id')
            ->with(['event.members' => fn ($members) => $members->select('users.id')])
            ->first();
    }

    private function resolveVisible(User $viewer, string $ulid): ChatConversation
    {
        $conversation = $this->gate
            ->constrainVisibleConversations(ChatConversation::query(), $viewer)
            ->where('chat_conversations.ulid', $ulid)
            ->with($this->conversationRelations())
            ->first();

        if (! $conversation instanceof ChatConversation) {
            $this->notFound();
        }

        return $conversation;
    }

    /** @return array<int, string> */
    private function conversationRelations(): array
    {
        return ['participants.user.profilePicture', 'latestMessage.sender'];
    }

    private function unavailable(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => __('Messaging is unavailable.'),
        ], 422);
    }

    private function notFound(): never
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => __('Not found.'),
        ], 404));
    }
}
