<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('discord_user_id', 20)->nullable()->unique();
        });

        foreach ((array) config('services.discord.legacy_users') as $discordId => $userId) {
            if (! preg_match('/^[0-9]{17,20}$/D', (string) $discordId)
                || filter_var($userId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                continue;
            }

            DB::table('users')->where('id', $userId)->whereNull('discord_user_id')
                ->update(['discord_user_id' => (string) $discordId]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['discord_user_id']);
            $table->dropColumn('discord_user_id');
        });
    }
};
