<?php

namespace Tests\Feature\Notifications;

use App\Enums\Audience;
use App\Enums\ModerationStatus;
use App\Models\ChatMessage;
use App\Models\FollowRequest;
use App\Models\Mute;
use App\Models\Post;
use App\Models\Report;
use App\Models\User;
use App\Notifications\AbuseReportFiled;
use App\Notifications\ChatMessageWakeup;
use App\Notifications\FollowedUserPosted;
use App\Notifications\PostReactedTo;
use App\Services\Chat\ChatService;
use App\Services\Privacy\BlockService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use NotificationChannels\WebPush\WebPushChannel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A web push that waited in the queue goes out only if its recipient may still be told. */
final class QueuedPushTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<class-string> */
    private array $pushed = [];

    private User $author;

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database']);
        $this->app->instance(WebPushChannel::class, new class(function (Notification $notification): void {
            $this->pushed[] = $notification::class;
        })
        {

            public function __construct(private readonly Closure $record) {}

            public function send(object $notifiable, Notification $notification): void
            {
                ($this->record)($notification);
            }
        });

        // The first account is always an administrator.
        User::factory()->approved()->create();
        $this->author = User::factory()->approved()->create();
        $this->reader = User::factory()->approved()->create();
        foreach ([[$this->author, $this->reader], [$this->reader, $this->author]] as [$requester, $recipient]) {
            FollowRequest::query()->create([
                'requester_id' => $requester->id,
                'recipient_id' => $recipient->id,
                'status' => FollowRequest::STATUS_ACCEPTED,
                'responded_at' => now(),
            ]);
        }
    }

    /** @return array<string, array{Closure(User, User, Post): mixed}> */
    public static function changes(): array
    {
        return [
            'the reader blocked the author' => [fn (User $reader, User $author, Post $post) => app(BlockService::class)->block($reader, $author)],
            'the author blocked the reader' => [fn (User $reader, User $author, Post $post) => app(BlockService::class)->block($author, $reader)],
            'the reader muted the author' => [fn (User $reader, User $author, Post $post) => Mute::query()->create(['user_id' => $reader->id, 'muted_user_id' => $author->id])],
            'the reader turned these off' => [fn (User $reader, User $author, Post $post) => $reader->forceFill(['notify_new_post' => false])->save()],
            'the reader deactivated their account' => [fn (User $reader, User $author, Post $post) => $reader->forceFill(['deactivated_at' => now()])->save()],
            'the reader was disabled' => [fn (User $reader, User $author, Post $post) => $reader->forceFill(['is_disabled' => true])->save()],
            'the reader was banned' => [fn (User $reader, User $author, Post $post) => $reader->forceFill(['banned_at' => now()])->save()],
            'the reader left' => [fn (User $reader, User $author, Post $post) => $reader->delete()],
            'the reader stopped following' => [fn (User $reader, User $author, Post $post) => FollowRequest::query()->where('requester_id', $reader->id)->delete()],
            'the post was deleted' => [fn (User $reader, User $author, Post $post) => $post->delete()],
            'the post was rejected' => [fn (User $reader, User $author, Post $post) => $post->forceFill(['moderation_status' => ModerationStatus::Rejected])->save()],
        ];
    }

    public function test_a_push_goes_out_when_nothing_changed(): void
    {
        $this->announcePost();

        $this->assertSame([FollowedUserPosted::class], $this->deliver());
    }

    /** @param  Closure(User, User, Post): mixed  $change */
    #[DataProvider('changes')]
    public function test_a_push_about_a_post_is_dropped_if(Closure $change): void
    {
        $post = $this->announcePost();

        $change($this->reader, $this->author, $post);

        $this->assertSame([], $this->deliver());
    }

    public function test_a_push_about_a_reaction_is_dropped_with_its_post(): void
    {
        [$kept, $deleted] = Post::factory()->count(2)->for($this->author)->approved()->create()->all();
        $this->author->notify(new PostReactedTo($kept, $this->reader));
        $this->author->notify(new PostReactedTo($deleted, $this->reader));

        $deleted->delete();

        $this->assertSame([PostReactedTo::class], $this->deliver());
    }

    public function test_a_report_is_pushed_only_to_someone_who_is_still_an_administrator(): void
    {
        [$admin, $former] = User::factory()->count(2)->admin()->create()->all();
        $report = Report::factory()->create();
        foreach ([$admin, $former] as $recipient) {
            $recipient->notify(new AbuseReportFiled($report));
        }

        $former->forceFill(['is_admin' => false])->save();

        $this->assertSame([AbuseReportFiled::class], $this->deliver());
    }

    public function test_a_chat_wakeup_is_dropped_once_there_is_nothing_to_wake_for(): void
    {
        $message = $this->wake();
        $this->assertSame([ChatMessageWakeup::class], $this->deliver());

        $this->wake();
        $mute = Mute::query()->create(['user_id' => $this->reader->id, 'muted_user_id' => $this->author->id]);
        $this->assertSame([], $this->deliver());
        $mute->delete();

        $this->wake();
        app(ChatService::class)->markRead($this->reader, $message->conversation, $message);
        $this->assertSame([], $this->deliver());
    }

    public function test_a_chat_wakeup_is_dropped_after_a_block(): void
    {
        $this->wake();
        app(BlockService::class)->block($this->reader, $this->author);

        $this->assertSame([], $this->deliver());
    }

    private function announcePost(): Post
    {
        $post = Post::factory()->for($this->author)->approved()->audience(Audience::Followers)->create();
        $this->reader->notify(new FollowedUserPosted($post));

        return $post;
    }

    /** Queue one wakeup for the reader about an unread message, which is sent the first time. */
    private function wake(): ChatMessage
    {
        $service = app(ChatService::class);
        $conversation = $service->conversationBetween($this->author, $this->reader);
        $message = ChatMessage::query()->first() ?? Queue::fakeFor(
            fn (): ChatMessage => $service->send($this->author, $conversation, (string) Str::ulid(), 'Hello'),
        );
        $this->reader->notify(new ChatMessageWakeup($conversation->ulid, $this->author->public_ulid, 'Author'));

        return $message;
    }

    /** @return list<class-string> what was pushed once the queue is empty */
    private function deliver(): array
    {
        $this->assertSame([], $this->pushed);
        $this->assertGreaterThan(0, Queue::size() + Queue::size('chat-notifications'));
        // The suite runs in one process, which can be past the worker's default limit.
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 2048, '--queue' => 'default,chat-notifications']);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('jobs', 0);
        [$pushed, $this->pushed] = [$this->pushed, []];

        return $pushed;
    }
}
