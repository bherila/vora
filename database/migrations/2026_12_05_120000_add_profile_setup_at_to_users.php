<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When the account confirmed the profile others see (display name, picture,
 * who can see the profile). New accounts browse without it; sharing something
 * of their own is the moment the app asks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('profile_setup_at')->nullable();
        });

        // Accounts that already show something to others have, in effect, set
        // up their profile; asking them again on their next upload would be noise.
        DB::table('users')
            ->whereNull('profile_setup_at')
            ->where(function ($query): void {
                $query->whereNotNull('profile_picture_media_id')
                    ->orWhereExists(fn ($posts) => $posts->selectRaw('1')->from('posts')->whereColumn('posts.user_id', 'users.id'))
                    ->orWhereExists(fn ($media) => $media->selectRaw('1')->from('media')->whereColumn('media.user_id', 'users.id')->where('media.purpose', 'gallery'));
            })
            ->update(['profile_setup_at' => DB::raw('CURRENT_TIMESTAMP')]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('profile_setup_at');
        });
    }
};
