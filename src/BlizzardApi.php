<?php

namespace Convoro\Ext\Armory;

use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Thin, dependency-free client for Battle.net OAuth + the Blizzard WoW API.
 *
 * Two token types:
 *  - the per-user OAuth token (wow.profile scope) — used once to list the
 *    member's characters (accountProfile);
 *  - an app-wide client-credentials token (cached) — used for everything else
 *    (per-character summary + media), so refreshing characters never needs the
 *    member to log in again.
 */
class BlizzardApi
{
    public const REGIONS = ['us', 'eu', 'kr', 'tw'];

    public static function clientId(): string
    {
        return trim((string) Settings::get('armory.client_id', ''));
    }

    public static function clientSecret(): string
    {
        return trim((string) Settings::get('armory.client_secret', ''));
    }

    public static function defaultRegion(): string
    {
        $r = (string) Settings::get('armory.region', 'us');

        return in_array($r, self::REGIONS, true) ? $r : 'us';
    }

    public static function configured(): bool
    {
        return self::clientId() !== '' && self::clientSecret() !== '';
    }

    public static function oauthHost(): string
    {
        return 'https://oauth.battle.net';
    }

    public static function apiHost(string $region): string
    {
        $region = in_array($region, self::REGIONS, true) ? $region : 'us';

        return "https://{$region}.api.blizzard.com";
    }

    public static function redirectUri(): string
    {
        return url('/auth/battlenet/callback');
    }

    /** App-wide client-credentials token (cached ~23h) for public game/character data. */
    public static function clientToken(): ?string
    {
        if (! self::configured()) {
            return null;
        }

        return Cache::remember('armory.client_token', 82800, function () {
            try {
                $r = Http::asForm()->withBasicAuth(self::clientId(), self::clientSecret())
                    ->post(self::oauthHost().'/token', ['grant_type' => 'client_credentials']);

                return $r->ok() ? $r->json('access_token') : null;
            } catch (\Throwable $e) {
                return null;
            }
        });
    }

    /** Exchange an authorization code for a user token (openid + wow.profile). */
    public static function exchangeCode(string $code): ?array
    {
        try {
            $r = Http::asForm()->withBasicAuth(self::clientId(), self::clientSecret())
                ->post(self::oauthHost().'/token', [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => self::redirectUri(),
                ]);

            return $r->ok() ? $r->json() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** OpenID userinfo → ['sub','id','battletag']. */
    public static function userInfo(string $userToken): ?array
    {
        try {
            $r = Http::withToken($userToken)->acceptJson()->get(self::oauthHost().'/userinfo');

            return $r->ok() ? $r->json() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** The member's WoW account summary (their characters). Needs the user token. */
    public static function accountProfile(string $userToken, string $region): ?array
    {
        try {
            $r = Http::withToken($userToken)->acceptJson()
                ->get(self::apiHost($region).'/profile/user/wow', [
                    'namespace' => "profile-{$region}",
                    'locale' => 'en_US',
                ]);

            return $r->ok() ? $r->json() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** A single character's public summary (client-credentials token). */
    public static function character(string $region, string $realmSlug, string $name): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '');
    }

    /** A character's media (avatar / inset / main render image URLs). */
    public static function characterMedia(string $region, string $realmSlug, string $name): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '/character-media');
    }

    /** A character's equipped items (per-slot). */
    public static function equipment(string $region, string $realmSlug, string $name): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '/equipment');
    }

    /** Resolve + cache an equipped item's icon URL (icons are static → cache long). */
    public static function itemIcon(array $item): ?string
    {
        $href = $item['media']['key']['href'] ?? null;
        $id = $item['media']['id'] ?? ($item['item']['id'] ?? null);
        if (! $href || ! $id) {
            return null;
        }

        return Cache::remember('armory.icon.'.$id, 2592000, function () use ($href) {
            $token = self::clientToken();
            if (! $token) {
                return null;
            }
            try {
                $r = Http::withToken($token)->acceptJson()->get($href);
                if ($r->ok()) {
                    foreach ($r->json('assets') ?? [] as $a) {
                        if (($a['key'] ?? '') === 'icon') {
                            return $a['value'] ?? null;
                        }
                    }
                }
            } catch (\Throwable $e) {
            }

            return null;
        });
    }

    public static function statistics(string $region, string $realmSlug, string $name): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '/statistics');
    }

    public static function specializations(string $region, string $realmSlug, string $name): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '/specializations');
    }

    public static function mythicKeystone(string $region, string $realmSlug, string $name): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '/mythic-keystone-profile');
    }

    public static function raids(string $region, string $realmSlug, string $name): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '/encounters/raids');
    }

    public static function professions(string $region, string $realmSlug, string $name): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '/professions');
    }

    public static function pvpSummary(string $region, string $realmSlug, string $name): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '/pvp-summary');
    }

    public static function pvpBracket(string $region, string $realmSlug, string $name, string $bracket): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '/pvp-bracket/'.$bracket);
    }

    public static function reputations(string $region, string $realmSlug, string $name): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '/reputations');
    }

    public static function achievements(string $region, string $realmSlug, string $name): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '/achievements');
    }

    public static function mounts(string $region, string $realmSlug, string $name): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '/collections/mounts');
    }

    public static function pets(string $region, string $realmSlug, string $name): ?array
    {
        return self::profileGet($region, $realmSlug, $name, '/collections/pets');
    }

    private static function profileGet(string $region, string $realmSlug, string $name, string $suffix): ?array
    {
        $token = self::clientToken();
        if (! $token) {
            return null;
        }
        try {
            $path = '/profile/wow/character/'.$realmSlug.'/'.rawurlencode(mb_strtolower($name)).$suffix;
            $r = Http::withToken($token)->acceptJson()
                ->get(self::apiHost($region).$path, [
                    'namespace' => "profile-{$region}",
                    'locale' => 'en_US',
                ]);

            return $r->ok() ? $r->json() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Pull an avatar URL out of a character-media payload across API shapes. */
    public static function mediaUrl(array $media, string $key = 'avatar'): ?string
    {
        foreach ($media['assets'] ?? [] as $asset) {
            if (($asset['key'] ?? null) === $key) {
                return $asset['value'] ?? null;
            }
        }

        return $media['avatar_url'] ?? null;
    }
}
