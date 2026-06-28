<?php

namespace Convoro\Ext\Armory;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Refreshes a member's cached WoW characters from the Blizzard API.
 *
 * The roster comes from the user's OAuth token (Account Profile Summary, once);
 * item level + media are enriched with the app-wide client-credentials token, so
 * routine refreshes never need the member to sign in again.
 */
class CharacterSync
{
    /** Cap on per-sync enrichment calls (item level + media) to respect rate limits. */
    public const ENRICH_CAP = 30;

    public function run(int $userId): array
    {
        $acct = DB::table('battlenet_accounts')->where('user_id', $userId)->first();
        if (! $acct) {
            return ['ok' => false, 'reason' => 'not_linked'];
        }
        $token = self::decrypt($acct->access_token ?? null);
        if (! $token) {
            return ['ok' => false, 'reason' => 'no_token'];
        }
        $region = $acct->region ?: BlizzardApi::defaultRegion();

        $profile = BlizzardApi::accountProfile($token, $region);
        if (! $profile) {
            return ['ok' => false, 'reason' => 'profile_unavailable'];
        }

        $found = 0;
        foreach ($profile['wow_accounts'] ?? [] as $wowAcct) {
            foreach ($wowAcct['characters'] ?? [] as $c) {
                $realmSlug = $c['realm']['slug'] ?? null;
                $name = $c['name'] ?? null;
                if (! $realmSlug || ! $name) {
                    continue;
                }
                $found++;
                DB::table('wow_characters')->updateOrInsert(
                    ['region' => $region, 'realm_slug' => $realmSlug, 'name' => $name],
                    [
                        'user_id' => $userId,
                        'character_id' => $c['id'] ?? null,
                        'level' => $c['level'] ?? 0,
                        'class' => $c['playable_class']['name'] ?? null,
                        'race' => $c['playable_race']['name'] ?? null,
                        'faction' => $c['faction']['type'] ?? ($c['faction']['name'] ?? null),
                        'updated_at' => now(),
                    ]
                );
            }
        }

        // Enrich the top characters (by level) with item level + media.
        $rows = DB::table('wow_characters')->where('user_id', $userId)->where('region', $region)
            ->orderByDesc('level')->limit(self::ENRICH_CAP)->get();
        foreach ($rows as $row) {
            $detail = BlizzardApi::character($region, $row->realm_slug, $row->name);
            $media = BlizzardApi::characterMedia($region, $row->realm_slug, $row->name);
            $update = ['synced_at' => now(), 'updated_at' => now()];
            if ($detail) {
                $update['item_level'] = $detail['equipped_item_level'] ?? $detail['average_item_level'] ?? $row->item_level;
                $update['guild'] = $detail['guild']['name'] ?? $row->guild;
                $update['spec'] = $detail['active_spec']['name'] ?? $row->spec;
                $update['faction'] = $detail['faction']['type'] ?? $row->faction;
            }
            if ($media) {
                $update['avatar_url'] = BlizzardApi::mediaUrl($media, 'avatar') ?? $row->avatar_url;
                $update['render_url'] = BlizzardApi::mediaUrl($media, 'main-raw')
                    ?? BlizzardApi::mediaUrl($media, 'main') ?? $row->render_url;
            }
            DB::table('wow_characters')->where('id', $row->id)->update($update);
        }

        // Default the main character to the strongest one if none is chosen.
        if (! DB::table('wow_characters')->where('user_id', $userId)->where('is_main', true)->exists()) {
            $top = DB::table('wow_characters')->where('user_id', $userId)
                ->orderByDesc('item_level')->orderByDesc('level')->first();
            if ($top) {
                DB::table('wow_characters')->where('id', $top->id)->update(['is_main' => true]);
            }
        }

        DB::table('battlenet_accounts')->where('user_id', $userId)->update(['synced_at' => now(), 'updated_at' => now()]);

        return ['ok' => true, 'found' => $found, 'enriched' => $rows->count()];
    }

    public static function decrypt(?string $v): ?string
    {
        if (! $v) {
            return null;
        }
        try {
            return Crypt::decryptString($v);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
