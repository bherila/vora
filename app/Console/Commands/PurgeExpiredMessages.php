<?php

namespace App\Console\Commands;

use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Chat\ChatPhotos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PurgeExpiredMessages extends Command
{
    protected $signature = 'chat:purge-expired {--apply : Permanently remove eligible messages}';

    protected $description = 'Count expired messages outside legal holds, or explicitly purge them';

    public function handle(): int
    {
        $count = 0;
        $apply = $this->option('apply');
        foreach (ChatMessage::query()->where('expires_at', '<=', now())->with('conversation')->lazyById(100) as $message) {
            $thread = $message->conversation;
            if (! $thread) {
                continue;
            }
            $count += DB::transaction(function () use ($thread, $message, $apply): int {
                $accounts = User::withTrashed()->whereKey([$thread->lower_user_id, $thread->higher_user_id])->orderBy('id')->lockForUpdate()->get();
                if ($accounts->count() !== 2 || $accounts->contains(fn (User $user) => $user->isOnLegalHold())) {
                    return 0;
                }
                $locked = ChatMessage::whereKey($message->id)->where('expires_at', '<=', now())->lockForUpdate()->first();
                if (! $locked || DB::table('reports')->where('reportable_type', 'chat_message')->where('reportable_id', $message->id)->where('status', 'open')->exists()) {
                    return 0;
                }
                if ($apply) {
                    app(ChatPhotos::class)->purge($locked);
                    $locked->delete();
                }

                return 1;
            }, 3);
        }
        $this->info($apply ? "Purged $count expired messages." : "$count expired messages eligible. Use --apply to purge.");

        return self::SUCCESS;
    }
}
