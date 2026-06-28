<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Armory — Battle.net account links + cached WoW characters.
 *
 * battlenet_accounts: one Battle.net identity per Convoro member (the linked
 * BattleTag + the user OAuth token used once to discover characters).
 * wow_characters: the member's characters, refreshed from the Blizzard WoW API
 * (item level / media via client-credentials, so no re-login is needed).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('battlenet_accounts')) {
            Schema::create('battlenet_accounts', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->string('battletag')->nullable();
                $t->string('bnet_id');                  // sub/id from /userinfo
                $t->string('region', 8)->default('us');
                $t->text('access_token')->nullable();    // encrypted at the app layer
                $t->timestamp('token_expires_at')->nullable();
                $t->timestamp('synced_at')->nullable();
                $t->timestamps();
                $t->unique('bnet_id');
                $t->unique('user_id');
                $t->index('user_id');
            });
        }

        if (! Schema::hasTable('wow_characters')) {
            Schema::create('wow_characters', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->string('region', 8)->default('us');
                $t->string('realm_slug');
                $t->string('name');
                $t->unsignedBigInteger('character_id')->nullable();
                $t->unsignedSmallInteger('level')->default(0);
                $t->string('class')->nullable();
                $t->string('race')->nullable();
                $t->string('faction')->nullable();
                $t->string('spec')->nullable();
                $t->unsignedInteger('item_level')->default(0);
                $t->string('guild')->nullable();
                $t->string('avatar_url')->nullable();
                $t->string('render_url')->nullable();
                $t->boolean('is_main')->default(false);
                $t->boolean('is_visible')->default(true);
                $t->timestamp('synced_at')->nullable();
                $t->timestamps();
                $t->unique(['region', 'realm_slug', 'name']);
                $t->index('user_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('wow_characters');
        Schema::dropIfExists('battlenet_accounts');
    }
};
