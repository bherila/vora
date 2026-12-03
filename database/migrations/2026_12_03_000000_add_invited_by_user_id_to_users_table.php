<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who invited each account: the edge of the invite tree, whether the invitation was one of this
 * installation's links (users.referred_by_invite_id) or the identity provider's (its admissions,
 * App\Services\Auth\InviteLineage). Filled in from the links for everyone already invited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('invited_by_user_id')->nullable()
                ->constrained('users', 'id', 'users_invited_by_fk')->nullOnDelete();
        });

        DB::table('users')->whereNotNull('referred_by_invite_id')->update([
            'invited_by_user_id' => DB::raw('(select invites.inviter_user_id from invites where invites.id = users.referred_by_invite_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign('users_invited_by_fk');
            $table->dropColumn('invited_by_user_id');
        });
    }
};
