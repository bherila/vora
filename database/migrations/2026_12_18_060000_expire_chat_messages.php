<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable()->index();
            $table->boolean('saved')->default(false);
            $table->timestamp('viewed_at')->nullable();
            $table->boolean('unopened')->default(true);
        });
        // Existing read receipts prevent unsending. Their next view starts the clock.
        DB::table('chat_messages')->whereExists(fn ($q) => $q->from('chat_participants')
            ->whereColumn('chat_participants.conversation_id', 'chat_messages.conversation_id')
            ->whereColumn('chat_participants.user_id', '!=', 'chat_messages.sender_user_id')
            ->whereColumn('last_read_message_id', '>=', 'chat_messages.id'))->update(['unopened' => false]);
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->dropIndex(['expires_at']);
            $table->dropColumn(['expires_at', 'unopened', 'saved', 'viewed_at']);
        });
    }
};
