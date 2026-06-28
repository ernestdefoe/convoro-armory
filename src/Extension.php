<?php

namespace Convoro\Ext\Armory;

use App\Models\User;
use App\Support\ExtPage;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Armory — first-party Convoro extension.
 *
 * Battle.net OAuth (sign-in + account linking) plus cached World of Warcraft
 * character data from the official Blizzard API. Dependency-free: it uses only
 * Laravel's HTTP client (see BlizzardApi). The per-user OAuth token is stored
 * encrypted and used once to discover characters; everything else refreshes via
 * an app-wide client-credentials token (CharacterSync).
 */
class Extension extends ServiceProvider
{
    public function boot(): void
    {
        // OAuth dance.
        Route::middleware('web')->group(function () {
            Route::get('/auth/battlenet/redirect', fn (Request $r) => self::redirect($r))->name('armory.redirect');
            Route::get('/auth/battlenet/callback', fn (Request $r) => self::callback($r))->name('armory.callback');
        });

        // Public: is the extension configured (drives the sign-in button).
        Route::middleware('web')->get('/api/ext/armory/config', fn () => response()->json([
            'configured' => BlizzardApi::configured(),
            'region' => BlizzardApi::defaultRegion(),
        ]));

        // Public: a member's visible characters (drives profile cards / post badge).
        Route::middleware('web')->get('/api/ext/armory/user/{id}', fn (int $id) => response()->json([
            'characters' => self::visibleCharacters($id),
        ]));

        // Public: one character's full view (live equipment + cached summary).
        Route::middleware('web')->get('/api/ext/armory/full/{id}', fn (int $id) => response()->json(self::full($id)));

        // Public: lazily-loaded heavy tabs (pvp / reputations / achievements).
        Route::middleware('web')->get('/api/ext/armory/extra/{id}/{kind}', fn (int $id, string $kind) => response()->json(self::extra($id, $kind)));

        // The Armory page itself (full character view), in the Convoro shell.
        Route::middleware('web')->get('/armory', fn (Request $r) => self::armoryPage($r));

        // Signed-in member: manage their own connection + characters.
        Route::middleware(['web', 'auth'])->group(function () {
            Route::get('/api/ext/armory/me', fn (Request $r) => response()->json(self::me($r)));
            Route::post('/api/ext/armory/sync', fn (Request $r) => response()->json(self::syncNow($r)));
            Route::post('/api/ext/armory/disconnect', fn (Request $r) => response()->json(self::disconnect($r)));
            Route::post('/api/ext/armory/character/{id}/main', fn (Request $r, int $id) => response()->json(self::setMain($r, $id)));
            Route::post('/api/ext/armory/character/{id}/visible', fn (Request $r, int $id) => response()->json(self::setVisible($r, $id)));
            Route::post('/api/ext/armory/character/{id}/roleplay', fn (Request $r, int $id) => response()->json(self::toRoleplay($r, $id)));
        });

        // Admin settings.
        Route::middleware(['web', 'auth', 'admin'])->prefix('admin/ext/armory')->group(function () {
            Route::get('/', fn () => response(self::adminPage()));
            Route::post('/', fn (Request $r) => self::saveSettings($r));
        });
    }

    // ── OAuth ────────────────────────────────────────────────────────────

    public static function redirect(Request $request)
    {
        if (! BlizzardApi::configured()) {
            abort(404);
        }

        if ($request->boolean('link') && Auth::check()) {
            $request->session()->put('armory.link', true);
        } else {
            $request->session()->forget('armory.link');
        }

        $state = bin2hex(random_bytes(20));
        $request->session()->put('armory.state', $state);

        return redirect()->away(BlizzardApi::oauthHost().'/authorize?'.http_build_query([
            'client_id' => BlizzardApi::clientId(),
            'redirect_uri' => BlizzardApi::redirectUri(),
            'response_type' => 'code',
            'scope' => 'openid wow.profile',
            'state' => $state,
        ]));
    }

    public static function callback(Request $request)
    {
        if (! BlizzardApi::configured()) {
            abort(404);
        }

        $expected = $request->session()->pull('armory.state');
        $link = (bool) $request->session()->pull('armory.link');
        if (! $request->filled('code') || ! $expected || ! hash_equals($expected, (string) $request->query('state'))) {
            return redirect('/')->with('authError', 'Battle.net sign-in was cancelled or expired. Please try again.');
        }

        try {
            $token = BlizzardApi::exchangeCode((string) $request->query('code'));
            if (! ($token['access_token'] ?? null)) {
                throw new \RuntimeException('No access token.');
            }
            $info = BlizzardApi::userInfo($token['access_token']);
            $bnetId = (string) ($info['sub'] ?? $info['id'] ?? '');
            if ($bnetId === '') {
                throw new \RuntimeException('No Battle.net id.');
            }
        } catch (\Throwable $e) {
            report($e);

            return redirect('/')->with('authError', 'We could not sign you in with Battle.net. Please try again.');
        }

        $battletag = $info['battletag'] ?? null;
        $region = BlizzardApi::defaultRegion();
        $owner = DB::table('battlenet_accounts')->where('bnet_id', $bnetId)->first();

        if ($link && Auth::check()) {
            $user = Auth::user();
            if ($owner && (int) $owner->user_id !== (int) $user->id) {
                return redirect('/armory')->with('authError', 'That Battle.net account is already linked to another member.');
            }
        } else {
            $user = $owner ? (User::find($owner->user_id) ?? self::createUser($bnetId, $battletag)) : self::createUser($bnetId, $battletag);
            Auth::guard('web')->login($user, true);
            $request->session()->regenerate();
        }

        self::storeAccount((int) $user->id, $bnetId, $battletag, $region, $token);
        try {
            (new CharacterSync)->run((int) $user->id);
        } catch (\Throwable $e) {
            report($e);
        }

        return redirect()->intended('/armory');
    }

    private static function createUser(string $bnetId, ?string $battletag): User
    {
        $base = $battletag ? preg_replace('/#\d+$/', '', $battletag) : 'WoW Player';
        $user = new User;
        $user->forceFill([
            'name' => self::uniqueName($base ?: 'WoW Player'),
            'email' => 'bnet_'.$bnetId.'@users.noreply.convoro.co',
            'password' => bcrypt(bin2hex(random_bytes(16))),
            'email_verified_at' => now(),
        ])->save();

        return $user;
    }

    private static function uniqueName(string $name): string
    {
        $name = trim($name) ?: 'WoW Player';
        $candidate = $name;
        $i = 1;
        while (User::query()->where('name', $candidate)->exists()) {
            $candidate = $name.' '.(++$i);
        }

        return $candidate;
    }

    private static function storeAccount(int $userId, string $bnetId, ?string $battletag, string $region, array $token): void
    {
        $expires = isset($token['expires_in']) ? now()->addSeconds((int) $token['expires_in']) : null;
        DB::table('battlenet_accounts')->updateOrInsert(
            ['user_id' => $userId],
            [
                'bnet_id' => $bnetId,
                'battletag' => $battletag,
                'region' => $region,
                'access_token' => Crypt::encryptString($token['access_token']),
                'token_expires_at' => $expires,
                'updated_at' => now(),
            ]
        );
    }

    // ── Member API ───────────────────────────────────────────────────────

    private static function me(Request $request): array
    {
        $u = $request->user();
        $acct = DB::table('battlenet_accounts')->where('user_id', $u->id)->first();

        return [
            'configured' => BlizzardApi::configured(),
            'connected' => (bool) $acct,
            'battletag' => $acct->battletag ?? null,
            'region' => $acct->region ?? BlizzardApi::defaultRegion(),
            'synced_at' => $acct->synced_at ?? null,
            'characters' => self::characters((int) $u->id),
            'rp_installed' => \Illuminate\Support\Facades\Schema::hasTable('rp_cards') && \Illuminate\Support\Facades\Schema::hasTable('rp_sheets'),
        ];
    }

    private static function characters(int $userId): array
    {
        return DB::table('wow_characters')->where('user_id', $userId)
            ->orderByDesc('is_main')->orderByDesc('item_level')->orderByDesc('level')
            ->get()->map(fn ($c) => (array) $c)->all();
    }

    private static function visibleCharacters(int $userId): array
    {
        return DB::table('wow_characters')->where('user_id', $userId)->where('is_visible', true)
            ->orderByDesc('is_main')->orderByDesc('item_level')->orderByDesc('level')
            ->get()->map(fn ($c) => (array) $c)->all();
    }

    /** One character's cached summary + live equipment (public — client-creds). */
    private static function full(int $id): array
    {
        $c = DB::table('wow_characters')->where('id', $id)->where('is_visible', true)->first();
        if (! $c) {
            return ['ok' => false];
        }

        // Everything the Armory tabs need, assembled once + cached ~10 min (these
        // pages make ~6 Blizzard calls; data changes slowly).
        return \Illuminate\Support\Facades\Cache::remember('armory.full.'.$id.'.'.md5($c->name.$c->realm_slug), 600, function () use ($c) {
            $r = $c->region;
            $rs = $c->realm_slug;
            $n = $c->name;

            return [
                'ok' => true,
                'character' => (array) $c,
                'equipment' => self::equipmentBlock($r, $rs, $n),
                'stats' => self::statBlock($r, $rs, $n),
                'talents' => self::talentBlock($r, $rs, $n),
                'mythic' => self::mythicBlock($r, $rs, $n),
                'raids' => self::raidBlock($r, $rs, $n),
                'professions' => self::profBlock($r, $rs, $n),
            ];
        });
    }

    private static function equipmentBlock(string $r, string $rs, string $n): array
    {
        $equip = BlizzardApi::equipment($r, $rs, $n);
        $items = [];
        foreach (($equip['equipped_items'] ?? []) as $it) {
            $items[] = [
                'slot' => $it['slot']['name'] ?? ($it['slot']['type'] ?? ''),
                'name' => $it['name'] ?? '',
                'quality' => $it['quality']['type'] ?? '',
                'ilvl' => $it['level']['value'] ?? null,
                'ilvlStr' => $it['level']['display_string'] ?? null,
                'icon' => BlizzardApi::itemIcon($it),
                'binding' => $it['binding']['name'] ?? null,
                'type' => $it['item_subclass']['name'] ?? null,
                'invtype' => $it['inventory_type']['name'] ?? null,
                'armor' => $it['armor']['display']['display_string'] ?? null,
                'stats' => array_values(array_filter(array_map(fn ($s) => $s['display']['display_string'] ?? '', $it['stats'] ?? []))),
                'durability' => $it['durability']['display_string'] ?? null,
                'requires' => $it['requirements']['level']['display_string'] ?? null,
                'classes' => $it['requirements']['playable_classes']['display_string'] ?? null,
                'sell' => $it['sell_price']['display_strings'] ?? null,
                'enchants' => array_values(array_filter(array_map(fn ($e) => $e['display_string'] ?? '', $it['enchantments'] ?? []))),
                'nameDesc' => $it['name_description']['display_string'] ?? null,
                'set' => isset($it['set']) ? [
                    'name' => $it['set']['item_set']['name'] ?? ($it['set']['display_string'] ?? ''),
                    'items' => array_map(fn ($x) => ['name' => $x['item']['name'] ?? '', 'active' => $x['is_equipped'] ?? false], $it['set']['items'] ?? []),
                    'effects' => array_map(fn ($x) => ['str' => $x['display_string'] ?? '', 'active' => $x['is_active'] ?? false], $it['set']['effects'] ?? []),
                ] : null,
            ];
        }

        return $items;
    }

    private static function statBlock(string $r, string $rs, string $n): ?array
    {
        $s = BlizzardApi::statistics($r, $rs, $n);
        if (! $s) {
            return null;
        }
        $eff = fn ($k) => is_array($s[$k] ?? null) ? ($s[$k]['effective'] ?? null) : ($s[$k] ?? null);
        $val = fn ($k) => is_array($s[$k] ?? null) ? round((float) ($s[$k]['value'] ?? 0), 2) : null;
        $armor = is_array($s['armor'] ?? null) ? ($s['armor']['effective'] ?? null) : ($s['armor'] ?? null);

        return [
            'primary' => array_values(array_filter([
                ['Strength', $eff('strength')], ['Agility', $eff('agility')],
                ['Intellect', $eff('intellect')], ['Stamina', $eff('stamina')],
            ], fn ($x) => $x[1])),
            'secondary' => [
                ['Crit', ($val('spell_crit') ?? $val('melee_crit') ?? 0).'%'],
                ['Haste', ($val('spell_haste') ?? $val('melee_haste') ?? 0).'%'],
                ['Mastery', ($val('mastery') ?? 0).'%'],
                ['Versatility', round((float) ($s['versatility_damage_done_bonus'] ?? 0), 2).'%'],
            ],
            'extra' => array_values(array_filter([
                ['Health', isset($s['health']) ? number_format((int) $s['health']) : null],
                [$s['power_type']['name'] ?? 'Power', isset($s['power']) ? number_format((int) $s['power']) : null],
                ['Armor', $armor ? number_format((int) $armor) : null],
            ], fn ($x) => $x[1])),
        ];
    }

    private static function talentBlock(string $r, string $rs, string $n): ?array
    {
        $sp = BlizzardApi::specializations($r, $rs, $n);
        if (! $sp) {
            return null;
        }
        $active = $sp['active_specialization']['name'] ?? null;
        $code = null;
        $talents = [];
        foreach ($sp['specializations'] ?? [] as $spec) {
            $isActive = ($spec['specialization']['name'] ?? null) === $active;
            foreach ($spec['loadouts'] ?? [] as $lo) {
                if (($lo['is_active'] ?? false) || ($isActive && ! $code)) {
                    $code = $lo['talent_loadout_code'] ?? $code;
                    foreach (array_merge($lo['selected_class_talents'] ?? [], $lo['selected_spec_talents'] ?? []) as $t) {
                        $nm = $t['tooltip']['talent']['name'] ?? ($t['talent']['name'] ?? null);
                        if ($nm) {
                            $talents[] = ['name' => $nm, 'rank' => $t['rank'] ?? 1];
                        }
                    }
                }
            }
        }

        return ['active' => $active, 'code' => $code, 'talents' => $talents];
    }

    private static function mythicBlock(string $r, string $rs, string $n): ?array
    {
        $m = BlizzardApi::mythicKeystone($r, $rs, $n);
        if (! $m) {
            return null;
        }
        $runs = [];
        foreach ($m['current_period']['best_runs'] ?? [] as $run) {
            $runs[] = [
                'dungeon' => $run['dungeon']['name'] ?? '?',
                'level' => $run['keystone_level'] ?? 0,
                'rating' => round((float) ($run['mythic_rating']['rating'] ?? 0), 1),
            ];
        }
        usort($runs, fn ($a, $b) => $b['rating'] <=> $a['rating']);
        $rating = $m['current_mythic_rating']['rating'] ?? null;

        return ['rating' => $rating !== null ? round((float) $rating, 1) : null, 'runs' => array_slice($runs, 0, 12)];
    }

    private static function raidBlock(string $r, string $rs, string $n): ?array
    {
        $rd = BlizzardApi::raids($r, $rs, $n);
        $exps = $rd['expansions'] ?? [];
        if (! $exps) {
            return null;
        }
        $last = end($exps);
        $instances = [];
        foreach ($last['instances'] ?? [] as $inst) {
            $modes = [];
            foreach ($inst['modes'] ?? [] as $mode) {
                $modes[] = [
                    'diff' => $mode['difficulty']['name'] ?? '?',
                    'done' => $mode['progress']['completed_count'] ?? 0,
                    'total' => $mode['progress']['total_count'] ?? 0,
                ];
            }
            $instances[] = ['name' => $inst['instance']['name'] ?? '?', 'modes' => $modes];
        }

        return ['expansion' => $last['expansion']['name'] ?? null, 'instances' => $instances];
    }

    private static function profBlock(string $r, string $rs, string $n): ?array
    {
        $p = BlizzardApi::professions($r, $rs, $n);
        if (! $p) {
            return null;
        }
        $map = function ($list) {
            $out = [];
            foreach ($list ?? [] as $pr) {
                $tiers = [];
                foreach ($pr['tiers'] ?? [] as $t) {
                    $tiers[] = ['name' => $t['tier']['name'] ?? '?', 'skill' => $t['skill_points'] ?? 0, 'max' => $t['max_skill_points'] ?? 0];
                }
                $out[] = ['name' => $pr['profession']['name'] ?? '?', 'tiers' => $tiers];
            }

            return $out;
        };

        return ['primary' => $map($p['primaries'] ?? []), 'secondary' => $map($p['secondaries'] ?? [])];
    }

    /** Lazily-loaded heavy tabs, cached 10 min per character + kind. */
    private static function extra(int $id, string $kind): array
    {
        $c = DB::table('wow_characters')->where('id', $id)->where('is_visible', true)->first();
        if (! $c || ! in_array($kind, ['pvp', 'reputations', 'achievements'], true)) {
            return ['ok' => false];
        }

        return \Illuminate\Support\Facades\Cache::remember('armory.extra.'.$id.'.'.$kind, 600, function () use ($c, $kind) {
            $r = $c->region;
            $rs = $c->realm_slug;
            $n = $c->name;
            $data = match ($kind) {
                'pvp' => self::pvpBlock($r, $rs, $n),
                'reputations' => self::repBlock($r, $rs, $n),
                'achievements' => self::achieveBlock($r, $rs, $n),
                default => null,
            };

            return ['ok' => true, 'data' => $data];
        });
    }

    private static function pvpBlock(string $r, string $rs, string $n): array
    {
        $sum = BlizzardApi::pvpSummary($r, $rs, $n);
        $brackets = [];
        foreach (['2v2' => '2v2', '3v3' => '3v3', 'rbg' => 'RBG'] as $key => $label) {
            $d = BlizzardApi::pvpBracket($r, $rs, $n, $key);
            if ($d && isset($d['rating'])) {
                $st = $d['season_match_statistics'] ?? [];
                $brackets[] = ['name' => $label, 'rating' => $d['rating'], 'won' => $st['won'] ?? null, 'lost' => $st['lost'] ?? null];
            }
        }

        return ['honor_level' => $sum['honor_level'] ?? null, 'brackets' => $brackets];
    }

    private static function repBlock(string $r, string $rs, string $n): array
    {
        $d = BlizzardApi::reputations($r, $rs, $n);
        $out = [];
        foreach (array_slice($d['reputations'] ?? [], 0, 100) as $rep) {
            $st = $rep['standing'] ?? [];
            $out[] = [
                'faction' => $rep['faction']['name'] ?? '?',
                'standing' => $st['name'] ?? ($st['tier'] ?? ''),
                'value' => $st['value'] ?? null,
                'max' => $st['max'] ?? null,
            ];
        }

        return $out;
    }

    private static function achieveBlock(string $r, string $rs, string $n): array
    {
        $a = BlizzardApi::achievements($r, $rs, $n);
        $mounts = BlizzardApi::mounts($r, $rs, $n);
        $pets = BlizzardApi::pets($r, $rs, $n);

        return [
            'points' => $a['total_points'] ?? null,
            'count' => $a['total_quantity'] ?? null,
            'mounts' => isset($mounts['mounts']) ? count($mounts['mounts']) : null,
            'pets' => isset($pets['pets']) ? count($pets['pets']) : null,
        ];
    }

    // ── Role-Play integration ──────────────────────────────────────────────

    /** Import a WoW character into convoro-roleplay: an rp_character + combat sheet + a deck of class ability cards. */
    private static function toRoleplay(Request $request, int $id): array
    {
        $sb = DB::getSchemaBuilder();
        if (! $sb->hasTable('rp_cards') || ! $sb->hasTable('rp_sheets') || ! $sb->hasTable('rp_characters')) {
            return ['ok' => false, 'error' => 'Role-Play is not installed on this forum.'];
        }
        $uid = (int) $request->user()->id;
        $c = DB::table('wow_characters')->where('id', $id)->where('user_id', $uid)->first();
        if (! $c) {
            return ['ok' => false, 'error' => 'Character not found.'];
        }

        $stats = self::full($id)['stats'] ?? [];
        $prim = [];
        foreach ($stats['primary'] ?? [] as $p) {
            $prim[$p[0]] = (int) $p[1];
        }
        $ilvl = (int) ($c->item_level ?: 0);
        $sta = $prim['Stamina'] ?? 0;
        $clamp = fn ($v, $lo, $hi) => (int) max($lo, min($hi, round($v)));

        $slug = \Illuminate\Support\Str::slug($c->name.'-'.$c->realm_slug);
        $charId = DB::table('rp_characters')->where('user_id', $uid)->where('slug', $slug)->value('id');
        if (! $charId) {
            $charId = DB::table('rp_characters')->insertGetId([
                'user_id' => $uid,
                'name' => $c->name,
                'slug' => $slug,
                'color' => (abs(crc32((string) $c->class)) % 12) + 1,
                'bio' => trim('Level '.($c->level ?: '').' '.($c->race ?: '').' '.($c->class ?: '').($c->guild ? " · <{$c->guild}>" : '')),
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $maxHp = $clamp(($ilvl / 5) + ($sta / 4000), 25, 99);
        $attrs = [
            'might' => $clamp(($prim['Strength'] ?? 0) / 120, 1, 25),
            'agility' => $clamp(($prim['Agility'] ?? 0) / 120, 1, 25),
            'wits' => $clamp(($prim['Intellect'] ?? 0) / 120, 1, 25),
            'heart' => $clamp($sta / 1200, 1, 25),
        ];
        DB::table('rp_sheets')->updateOrInsert(
            ['character_id' => $charId],
            ['max_hp' => $maxHp, 'hp' => $maxHp, 'attributes' => json_encode($attrs), 'updated_at' => now(), 'created_at' => now()]
        );

        // Remove any previously-imported deck for this character, then regenerate
        // (so re-importing after a gear upgrade rescales cleanly).
        DB::table('rp_cards')->where('user_id', $uid)->where('name', 'like', '%')->whereIn('name', array_map(fn ($x) => $x['name'], self::classCards((string) $c->class)))->delete();

        $mod = (int) floor($ilvl / 40);
        $equipped = [];
        foreach (self::classCards((string) $c->class) as $card) {
            $dmg = ! empty($card['damage']) ? $card['damage'].($mod > 0 ? '+'.$mod : '') : null;
            $equipped[] = DB::table('rp_cards')->insertGetId([
                'user_id' => $uid,
                'name' => $card['name'],
                'icon' => $card['icon'],
                'type' => $card['type'],
                'description' => $card['desc'] ?? '',
                'attack_expr' => $card['attack'] ?? null,
                'damage_expr' => $dmg,
                'defense' => $card['defense'] ?? 0,
                'hp' => $card['hp'] ?? 0,
                'cost' => $card['cost'] ?? 1,
                'is_public' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        DB::table('rp_sheets')->where('character_id', $charId)->update(['equipped' => json_encode(array_slice($equipped, 0, 6))]);

        return ['ok' => true, 'cards' => count($equipped), 'character' => $c->name];
    }

    /** Signature ability cards per WoW class (dice scaled by item level on import). */
    private static function classCards(string $class): array
    {
        $c = fn ($name, $icon, $type, $attack, $damage, $def = 0, $hp = 0, $cost = 1) => compact('name', 'icon', 'type', 'attack', 'damage', 'def', 'hp', 'cost') + ['defense' => $def];

        $sets = [
            'Warlock' => [$c('Shadow Bolt', 'fas fa-skull', 'spell', '1d20+5', '2d8'), $c('Chaos Bolt', 'fas fa-fire', 'spell', '1d20+6', '3d10', 0, 0, 2), $c('Drain Life', 'fas fa-droplet', 'spell', '1d20+4', '1d8', 0, 4), $c('Fear', 'fas fa-ghost', 'spell', null, null, 3)],
            'Mage' => [$c('Frostbolt', 'fas fa-snowflake', 'spell', '1d20+5', '2d8'), $c('Fireball', 'fas fa-fire', 'spell', '1d20+5', '2d10'), $c('Arcane Blast', 'fas fa-wand-magic-sparkles', 'spell', '1d20+6', '3d8', 0, 0, 2), $c('Ice Block', 'fas fa-cube', 'spell', null, null, 8, 0, 2)],
            'Warrior' => [$c('Mortal Strike', 'fas fa-khanda', 'ability', '1d20+6', '2d10'), $c('Execute', 'fas fa-axe-battle', 'ability', '1d20+7', '3d8', 0, 0, 2), $c('Charge', 'fas fa-bolt', 'ability', '1d20+4', '1d8'), $c('Shield Wall', 'fas fa-shield', 'ability', null, null, 9, 0, 2)],
            'Hunter' => [$c('Aimed Shot', 'fas fa-crosshairs', 'ability', '1d20+6', '2d10'), $c('Kill Shot', 'fas fa-bullseye', 'ability', '1d20+7', '3d8', 0, 0, 2), $c('Multi-Shot', 'fas fa-arrows-split-up-and-left', 'ability', '1d20+4', '2d6'), $c('Feign Death', 'fas fa-heart-crack', 'ability', null, null, 5)],
            'Rogue' => [$c('Sinister Strike', 'fas fa-dagger', 'ability', '1d20+6', '2d8'), $c('Eviscerate', 'fas fa-burst', 'ability', '1d20+6', '3d8', 0, 0, 2), $c('Ambush', 'fas fa-user-ninja', 'ability', '1d20+7', '2d10'), $c('Evasion', 'fas fa-person-running', 'ability', null, null, 6)],
            'Priest' => [$c('Smite', 'fas fa-sun', 'spell', '1d20+5', '2d8'), $c('Shadow Word: Pain', 'fas fa-skull', 'spell', '1d20+4', '2d6'), $c('Heal', 'fas fa-plus', 'spell', null, null, 0, 12, 2), $c('Power Word: Shield', 'fas fa-shield-halved', 'spell', null, null, 8)],
            'Paladin' => [$c('Crusader Strike', 'fas fa-hammer', 'ability', '1d20+6', '2d8'), $c("Templar's Verdict", 'fas fa-gavel', 'ability', '1d20+6', '3d8', 0, 0, 2), $c('Holy Light', 'fas fa-plus', 'spell', null, null, 0, 12, 2), $c('Divine Shield', 'fas fa-shield', 'spell', null, null, 10, 0, 3)],
            'Druid' => [$c('Wrath', 'fas fa-leaf', 'spell', '1d20+5', '2d8'), $c('Starsurge', 'fas fa-star', 'spell', '1d20+6', '3d8', 0, 0, 2), $c('Rejuvenation', 'fas fa-seedling', 'spell', null, null, 0, 10), $c('Barkskin', 'fas fa-tree', 'spell', null, null, 6)],
            'Shaman' => [$c('Lightning Bolt', 'fas fa-bolt', 'spell', '1d20+5', '2d8'), $c('Lava Burst', 'fas fa-volcano', 'spell', '1d20+6', '3d8', 0, 0, 2), $c('Chain Lightning', 'fas fa-bolt-lightning', 'spell', '1d20+4', '2d6'), $c('Healing Surge', 'fas fa-droplet', 'spell', null, null, 0, 12, 2)],
            'Monk' => [$c('Tiger Palm', 'fas fa-hand-fist', 'ability', '1d20+6', '2d8'), $c('Rising Sun Kick', 'fas fa-sun', 'ability', '1d20+6', '3d8', 0, 0, 2), $c('Blackout Kick', 'fas fa-shoe-prints', 'ability', '1d20+5', '2d6'), $c('Fortifying Brew', 'fas fa-mug-hot', 'ability', null, null, 8)],
            'Death Knight' => [$c('Death Strike', 'fas fa-skull-crossbones', 'ability', '1d20+6', '2d10', 0, 4), $c('Obliterate', 'fas fa-snowflake', 'ability', '1d20+6', '3d8', 0, 0, 2), $c('Death Coil', 'fas fa-skull', 'spell', '1d20+5', '2d6'), $c('Anti-Magic Shell', 'fas fa-shield', 'ability', null, null, 8)],
            'Demon Hunter' => [$c('Chaos Strike', 'fas fa-fire', 'ability', '1d20+6', '2d10'), $c('Eye Beam', 'fas fa-eye', 'ability', '1d20+6', '3d8', 0, 0, 2), $c('Fel Rush', 'fas fa-bolt', 'ability', '1d20+4', '1d8'), $c('Blur', 'fas fa-wind', 'ability', null, null, 6)],
            'Evoker' => [$c('Living Flame', 'fas fa-fire-flame-curved', 'spell', '1d20+5', '2d8'), $c('Disintegrate', 'fas fa-bolt', 'spell', '1d20+6', '3d8', 0, 0, 2), $c('Fire Breath', 'fas fa-dragon', 'spell', '1d20+5', '2d10', 0, 0, 2), $c('Emerald Blossom', 'fas fa-leaf', 'spell', null, null, 0, 12, 2)],
        ];

        return $sets[$class] ?? [
            $c('Strike', 'fas fa-khanda', 'ability', '1d20+4', '2d6'),
            $c('Power Attack', 'fas fa-burst', 'ability', '1d20+5', '2d8', 0, 0, 2),
            $c('Guard', 'fas fa-shield', 'ability', null, null, 5),
            $c('Recover', 'fas fa-plus', 'ability', null, null, 0, 8),
        ];
    }

    // ── Armory page (full character view in the Convoro shell) ─────────────

    public static function armoryPage(Request $request)
    {
        $css = <<<'CSS'
.ar-wrap{display:grid;grid-template-columns:240px 1fr;gap:16px;max-width:1220px;margin:0 auto;padding:8px 0}
@media(max-width:820px){.ar-wrap{grid-template-columns:1fr}}
.ar-roster{display:flex;flex-direction:column;gap:6px}
.ar-ritem{display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:10px;border:1px solid rgb(var(--c-border,230 232 240));background:rgb(var(--c-surface,255 255 255));cursor:pointer;text-align:left;font:inherit}
.ar-ritem.active{outline:2px solid rgb(var(--c-primary,99 102 241));outline-offset:-1px}
.ar-ritem img{width:34px;height:34px;border-radius:8px;object-fit:cover}
.ar-rname{font-weight:700;font-size:13px}
.ar-rmeta{font-size:11px;color:rgb(var(--c-muted,138 144 166))}
.ar-hero{position:relative;border-radius:18px;overflow:hidden;background:rgb(var(--c-surface,255 255 255));color:rgb(var(--c-text,30 32 44));border:1px solid rgb(var(--c-border,230 232 240))}
.ar-hero::before{content:"";position:absolute;inset:0;background:radial-gradient(130% 90% at 50% -15%, var(--accent,#3fc7eb) 0%, transparent 55%);opacity:.14;pointer-events:none}
.ar-head{position:relative;display:flex;align-items:flex-end;gap:14px;flex-wrap:wrap;padding:24px 26px 10px}
.ar-name{font-size:34px;font-weight:900;margin:0;line-height:1.02}
.ar-titleline{font-size:13.5px;color:rgb(var(--c-muted,138 144 166));margin:4px 0 0}
.ar-ilvl{margin-left:auto;text-align:right}
.ar-ilvl b{font-size:34px;font-weight:900;display:block;line-height:1}
.ar-ilvl span{font-size:10.5px;color:rgb(var(--c-muted,138 144 166));text-transform:uppercase;letter-spacing:.06em}
.ar-tabs{position:relative;display:flex;gap:2px;flex-wrap:wrap;padding:0 18px;border-bottom:1px solid rgb(var(--c-border,230 232 240))}
.ar-tab{font:inherit;font-size:13px;font-weight:600;color:rgb(var(--c-muted,138 144 166));background:transparent;border:0;border-bottom:2px solid transparent;padding:10px 13px;cursor:pointer;margin-bottom:-1px}
.ar-tab.on{color:rgb(var(--c-text,30 32 44));border-bottom-color:var(--accent,#3fc7eb)}
.ar-tabbody{position:relative;padding:16px 22px 22px}
.ar-body{position:relative;display:grid;grid-template-columns:235px 1fr 235px;gap:14px;align-items:center}
@media(max-width:760px){.ar-body{grid-template-columns:1fr}}
.ar-col{display:flex;flex-direction:column;gap:7px}
.ar-render{width:100%;max-width:460px;height:clamp(480px,62vh,720px);margin:0 auto;border-radius:14px;background-repeat:no-repeat;background-position:center center;background-size:auto 145%}
.ar-slot{display:flex;align-items:center;gap:9px;padding:6px 9px;border-radius:9px;background:rgb(var(--c-surface-2,247 248 252));border:1px solid rgb(var(--c-border,230 232 240));cursor:help}
.ar-col.r .ar-slot{flex-direction:row-reverse;text-align:right}
.ar-slot .ic{width:40px;height:40px;border-radius:7px;border:2px solid #555;object-fit:cover;flex:none;background:#0e1118}
.ar-slot .meta{display:flex;flex-direction:column;min-width:0;flex:1}
.ar-slot .sl{font-size:9px;text-transform:uppercase;letter-spacing:.05em;color:rgb(var(--c-muted,138 144 166))}
.ar-slot .it{font-size:12.5px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ar-slot .iv{font-size:10.5px;color:rgb(var(--c-muted,138 144 166))}
.ar-slot .en{color:#1ea01e}
.ar-weps{position:relative;display:flex;gap:8px;justify-content:center;flex-wrap:wrap;margin-top:10px}
.ar-weps .ar-slot{min-width:235px}
.ar-h3{font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:rgb(var(--c-muted,138 144 166));margin:16px 0 8px}
.ar-h3:first-child{margin-top:0}
.ar-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px}
.ar-statc{background:rgb(var(--c-surface-2,247 248 252));border:1px solid rgb(var(--c-border,230 232 240));border-radius:10px;padding:10px 12px}
.ar-statc b{display:block;font-size:18px}
.ar-statc span{font-size:11px;color:rgb(var(--c-muted,138 144 166))}
.ar-score{font-size:32px;font-weight:900;color:var(--accent,#3fc7eb)}
.ar-runs{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:6px}
.ar-run{display:flex;justify-content:space-between;gap:8px;font-size:12.5px;background:rgb(var(--c-surface-2,247 248 252));border:1px solid rgb(var(--c-border,230 232 240));border-radius:8px;padding:6px 10px}
.ar-run b{color:var(--accent,#3fc7eb)}
.ar-raid{margin-bottom:10px}
.ar-raid .rn{font-weight:700;font-size:13px;margin-bottom:5px}
.ar-modes{display:flex;flex-wrap:wrap;gap:6px}
.ar-mode{font-size:11.5px;background:rgb(var(--c-surface-2,247 248 252));border:1px solid rgb(var(--c-border,230 232 240));border-radius:8px;padding:4px 9px}
.ar-code{display:flex;gap:8px;align-items:center;background:rgb(var(--c-surface-2,247 248 252));border:1px solid rgb(var(--c-border,230 232 240));border-radius:9px;padding:8px 10px;font-size:11px;font-family:ui-monospace,monospace;word-break:break-all}
.ar-chips{display:flex;flex-wrap:wrap;gap:6px}
.ar-chip{font-size:11.5px;background:rgb(var(--c-surface-2,247 248 252));border:1px solid rgb(var(--c-border,230 232 240));border-radius:999px;padding:4px 10px}
.ar-empty{padding:36px 20px;text-align:center;color:rgb(var(--c-muted,138 144 166));font-size:14px}
.ar-btn{display:inline-flex;align-items:center;gap:8px;border:1px solid rgb(var(--c-border,230 232 240));background:rgb(var(--c-surface-2,247 248 252));color:rgb(var(--c-text-2,60 66 88));border-radius:10px;padding:9px 14px;font-size:13.5px;font-weight:600;text-decoration:none;cursor:pointer}
#ar-tip{position:fixed;z-index:99999;display:none;max-width:340px;background:#05050a;border:1px solid #2c2c3c;border-radius:6px;padding:9px 11px;box-shadow:0 12px 32px rgba(0,0,0,.65);font-size:12.5px;line-height:1.42;pointer-events:none}
#ar-tip .tn{font-size:14px;font-weight:700;margin-bottom:2px}
#ar-tip .g{color:#ffd100}
#ar-tip .w{color:#fff}
#ar-tip .gr{color:#1eff00}
#ar-tip .gd{color:#7a7a7a}
#ar-tip .rowx{display:flex;justify-content:space-between;gap:18px}
#ar-tip .st{color:#ffd100;margin-top:6px}
#ar-tip .sp{color:#fff;margin-top:6px}
CSS;

        $body = <<<'HTML'
<div class="ar-wrap">
  <aside class="ar-roster" id="ar-roster"></aside>
  <section id="ar-detail"><div class="ar-hero"><div class="ar-empty">Loading...</div></div></section>
</div>
HTML;

        $js = <<<'JS'
var CLASS_COLOR={'Death Knight':'#C41E3A','Demon Hunter':'#A330C9',Druid:'#FF7C0A',Evoker:'#33937F',Hunter:'#AAD372',Mage:'#3FC7EB',Monk:'#00FF98',Paladin:'#F48CBA',Priest:'#bfbfbf',Rogue:'#FFF468',Shaman:'#0070DD',Warlock:'#8788EE',Warrior:'#C69B6D'};
var QUAL={POOR:'#9d9d9d',COMMON:'#cfcfcf',UNCOMMON:'#1eff00',RARE:'#0070dd',EPIC:'#a335ee',LEGENDARY:'#ff8000',ARTIFACT:'#e6cc80',HEIRLOOM:'#00ccff'};
var cc=function(k){return CLASS_COLOR[k]||'inherit';};
var fc=function(f){return /horde/i.test(f||'')?'#b91c1c':(/alliance/i.test(f||'')?'#1f6feb':'inherit');};
var tz=function(s){return s?(s.charAt(0)+s.slice(1).toLowerCase()):s;};
var esc=function(s){var d=document.createElement('div');d.textContent=(s==null?'':String(s));return d.innerHTML;};
var roster=document.getElementById('ar-roster');
var detail=document.getElementById('ar-detail');
function getJson(u){return fetch(u,{headers:{Accept:'application/json'},credentials:'same-origin'}).then(function(r){return r.ok?r.json():null;}).catch(function(){return null;});}
function empty(msg,extra){detail.innerHTML='<div class="ar-hero"><div class="ar-empty">'+msg+(extra||'')+'</div></div>';}
function renderRoster(chars,activeId){
  roster.innerHTML='';
  chars.forEach(function(ch){
    var b=document.createElement('button');
    b.className='ar-ritem'+(String(ch.id)===String(activeId)?' active':'');
    b.innerHTML=(ch.avatar_url?'<img src="'+esc(ch.avatar_url)+'" alt="">':'')+'<span><span class="ar-rname" style="color:'+cc(ch.class)+'">'+esc(ch.name)+'</span><br><span class="ar-rmeta">'+(ch.item_level||0)+' ilvl - '+esc((ch.realm_slug||'').replace(/-/g,' '))+'</span></span>';
    b.onclick=function(){activeTab='gear';loadFull(ch.id,chars);};
    roster.appendChild(b);
  });
}
var LEFT=[['Head',['head']],['Neck',['neck']],['Shoulders',['shoulder']],['Back',['back']],['Chest',['chest']],['Shirt',['shirt']],['Tabard',['tabard']],['Wrist',['wrist']]];
var RIGHT=[['Hands',['hands']],['Waist',['waist']],['Legs',['legs']],['Feet',['feet']],['Ring 1',['ring 1','finger 1']],['Ring 2',['ring 2','finger 2']],['Trinket 1',['trinket 1']],['Trinket 2',['trinket 2']]];
var WEPS=[['Main Hand',['main hand','main-hand']],['Off Hand',['off hand','off-hand']]];
function findItem(eq,keys){for(var i=0;i<eq.length;i++){var s=(eq[i].slot||'').toLowerCase();for(var j=0;j<keys.length;j++){if(s===keys[j]||s.indexOf(keys[j])===0)return eq[i];}}return null;}
var EQ=[];
function slotHtml(label,it){
  if(!it)return '';
  var q=QUAL[it.quality]||'#9aa0b8';
  var idx=EQ.push(it)-1;
  var ench=(it.enchants&&it.enchants.length)?(' - <span class="en">'+esc(it.enchants[0].replace(/^Enchanted:\s*/,''))+'</span>'):'';
  return '<div class="ar-slot" data-i="'+idx+'">'+
    (it.icon?'<img class="ic" src="'+esc(it.icon)+'" style="border-color:'+q+'" alt="">':'<span class="ic" style="border-color:'+q+'"></span>')+
    '<span class="meta"><span class="sl">'+esc(label)+'</span><span class="it" style="color:'+q+'">'+esc(it.name||'-')+'</span><span class="iv">'+(it.ilvl||'')+ench+'</span></span></div>';
}
function colHtml(defs,eq){return defs.map(function(d){return slotHtml(d[0],findItem(eq,d[1]));}).join('');}
function buildTip(it){
  var q=QUAL[it.quality]||'#fff';var h='<div class="tn" style="color:'+q+'">'+esc(it.name)+'</div>';
  if(it.ilvlStr)h+='<div class="g">'+esc(it.ilvlStr)+'</div>';
  if(it.nameDesc)h+='<div class="g">'+esc(it.nameDesc)+'</div>';
  if(it.binding)h+='<div class="w">'+esc(it.binding)+'</div>';
  if(it.invtype||it.type)h+='<div class="rowx"><span class="w">'+esc(it.invtype||'')+'</span><span class="w">'+esc(it.type||'')+'</span></div>';
  if(it.armor)h+='<div class="w">'+esc(it.armor)+'</div>';
  (it.stats||[]).forEach(function(x){h+='<div class="w">'+esc(x)+'</div>';});
  if(it.durability)h+='<div class="w">'+esc(it.durability)+'</div>';
  if(it.classes)h+='<div class="w">'+esc(it.classes)+'</div>';
  if(it.requires)h+='<div class="w">'+esc(it.requires)+'</div>';
  (it.enchants||[]).forEach(function(e){h+='<div class="gr">'+esc(e)+'</div>';});
  if(it.set){var items=it.set.items||[];var act=items.filter(function(x){return x.active;}).length;
    h+='<div class="st">'+esc(it.set.name)+' ('+act+'/'+items.length+')</div>';
    items.forEach(function(x){h+='<div class="'+(x.active?'w':'gd')+'">'+esc(x.name)+'</div>';});
    (it.set.effects||[]).forEach(function(x){h+='<div class="'+(x.active?'gr':'gd')+'">'+esc(x.str)+'</div>';});
  }
  if(it.sell){var sp=it.sell;var coins=[];if(sp.gold)coins.push(sp.gold+'g');if(sp.silver)coins.push(sp.silver+'s');if(sp.copper)coins.push(sp.copper+'c');if(coins.length)h+='<div class="sp">'+esc(sp.header||'Sell Price:')+' '+coins.join(' ')+'</div>';}
  return h;
}
function attachTips(){
  var tip=document.getElementById('ar-tip');
  if(!tip){tip=document.createElement('div');tip.id='ar-tip';document.body.appendChild(tip);}
  detail.querySelectorAll('.ar-slot[data-i]').forEach(function(el){
    var it=EQ[+el.getAttribute('data-i')];if(!it)return;
    el.addEventListener('mouseenter',function(){tip.innerHTML=buildTip(it);tip.style.display='block';});
    el.addEventListener('mousemove',function(e){var x=e.clientX+16,y=e.clientY+16,w=tip.offsetWidth,hh=tip.offsetHeight;if(x+w>window.innerWidth-8)x=e.clientX-w-16;if(y+hh>window.innerHeight-8)y=window.innerHeight-hh-8;tip.style.left=Math.max(8,x)+'px';tip.style.top=Math.max(8,y)+'px';});
    el.addEventListener('mouseleave',function(){tip.style.display='none';});
  });
}
function headerHtml(c){
  var guild=c.guild?(' - &lt;'+esc(c.guild)+'&gt;'):'';
  var fac=c.faction?(' - <span style="color:'+fc(c.faction)+'">'+esc(tz(c.faction))+'</span>'):'';
  var title='Level '+(c.level||0)+' '+esc(c.race||'')+' '+esc((c.spec?c.spec+' ':''))+esc(c.class||'')+guild+' - '+esc((c.realm_slug||'').replace(/-/g,' '))+' ('+esc((c.region||'us').toUpperCase())+')'+fac;
  var rp=(OWN&&RP_OK)?'<button type="button" id="ar-rp" class="ar-btn" style="margin-left:14px">Add to Role-Play</button>':'';
  return '<div class="ar-head"><div><h1 class="ar-name" style="color:'+cc(c.class)+'">'+esc(c.name)+'</h1><div class="ar-titleline">'+title+'</div></div><div class="ar-ilvl"><b>'+(c.item_level||0)+'</b><span>Item level</span></div>'+rp+'</div>';
}
function gearHtml(c,eq){
  var leftH=colHtml(LEFT,eq),rightH=colHtml(RIGHT,eq),weps=WEPS.map(function(w){return slotHtml(w[0],findItem(eq,w[1]));}).join('');
  return '<div class="ar-body"><div class="ar-col r">'+leftH+'</div><div>'+(c.render_url?'<div class="ar-render" role="img" aria-label="'+esc(c.name)+'" style="background-image:url(\''+esc(c.render_url)+'\')"></div>':'')+'</div><div class="ar-col">'+rightH+'</div></div>'+(weps?('<div class="ar-weps">'+weps+'</div>'):'');
}
function cell(label,val){return '<div class="ar-statc"><b>'+esc(val)+'</b><span>'+esc(label)+'</span></div>';}
function statsHtml(s){
  if(!s)return '<div class="ar-empty">No stats available.</div>';
  var h='<div class="ar-h3">Attributes</div><div class="ar-grid">'+(s.primary||[]).map(function(p){return cell(p[0],p[1]);}).join('')+'</div>';
  h+='<div class="ar-h3">Secondary</div><div class="ar-grid">'+(s.secondary||[]).map(function(p){return cell(p[0],p[1]);}).join('')+'</div>';
  if((s.extra||[]).length)h+='<div class="ar-h3">Defenses & resources</div><div class="ar-grid">'+(s.extra||[]).map(function(p){return cell(p[0],p[1]);}).join('')+'</div>';
  return h;
}
function talentsHtml(t){
  if(!t)return '<div class="ar-empty">No talent data.</div>';
  var h='';
  if(t.active)h+='<div class="ar-h3">Specialization</div><div style="font-size:15px;font-weight:700;margin-bottom:6px">'+esc(t.active)+'</div>';
  if(t.code)h+='<div class="ar-h3">Loadout import string</div><div class="ar-code"><span style="flex:1">'+esc(t.code)+'</span><button type="button" class="ar-btn" style="padding:5px 11px" onclick="var c=this.previousSibling.textContent;navigator.clipboard&&navigator.clipboard.writeText(c);this.textContent=\'Copied\'">Copy</button></div>';
  if((t.talents||[]).length)h+='<div class="ar-h3">Talents ('+t.talents.length+')</div><div class="ar-chips">'+t.talents.map(function(x){return '<span class="ar-chip">'+esc(x.name)+(x.rank>1?(' '+x.rank):'')+'</span>';}).join('')+'</div>';
  return h||'<div class="ar-empty">No talent data.</div>';
}
function pveHtml(m,raids){
  var h='';
  if(m){
    h+='<div class="ar-h3">Mythic+ rating</div><div class="ar-score">'+(m.rating!=null?m.rating:'-')+'</div>';
    if((m.runs||[]).length)h+='<div class="ar-h3">Best runs this week</div><div class="ar-runs">'+m.runs.map(function(r){return '<div class="ar-run"><span>'+esc(r.dungeon)+'</span><b>+'+r.level+'</b></div>';}).join('')+'</div>';
  }
  if(raids&&(raids.instances||[]).length){
    h+='<div class="ar-h3">Raids'+(raids.expansion?(' - '+esc(raids.expansion)):'')+'</div>';
    h+=raids.instances.map(function(i){return '<div class="ar-raid"><div class="rn">'+esc(i.name)+'</div><div class="ar-modes">'+(i.modes||[]).map(function(md){return '<span class="ar-mode">'+esc(md.diff)+' '+md.done+'/'+md.total+'</span>';}).join('')+'</div></div>';}).join('');
  }
  return h||'<div class="ar-empty">No PvE data.</div>';
}
function profHtml(p){
  if(!p||(!(p.primary||[]).length&&!(p.secondary||[]).length))return '<div class="ar-empty">No professions.</div>';
  function block(list){return (list||[]).map(function(pr){return '<div class="ar-raid"><div class="rn">'+esc(pr.name)+'</div><div class="ar-modes">'+(pr.tiers||[]).map(function(t){return '<span class="ar-mode">'+esc(t.name)+' '+t.skill+'/'+t.max+'</span>';}).join('')+'</div></div>';}).join('');}
  var h='';
  if((p.primary||[]).length)h+='<div class="ar-h3">Primary</div>'+block(p.primary);
  if((p.secondary||[]).length)h+='<div class="ar-h3">Secondary</div>'+block(p.secondary);
  return h;
}
var D=null,activeTab='gear',OWN=false,RP_OK=false;
function importRP(){
  var btn=document.getElementById('ar-rp');if(btn){btn.disabled=true;btn.textContent='Importing...';}
  fetch('/api/ext/armory/character/'+D.character.id+'/roleplay',{method:'POST',headers:{'X-CSRF-TOKEN':csrf,'Accept':'application/json'},credentials:'same-origin'}).then(function(r){return r.json();}).then(function(d){
    if(d&&d.ok){if(btn){btn.disabled=false;btn.textContent='Added ✓';}alert(d.character+' imported to Role-Play with '+d.cards+' ability cards.\n\nManage the deck + jump into encounters at /rp/deck.');}
    else{if(btn){btn.disabled=false;btn.textContent='Add to Role-Play';}alert((d&&d.error)||'Import failed.');}
  }).catch(function(){if(btn){btn.disabled=false;btn.textContent='Add to Role-Play';}alert('Import failed.');});
}
var TABS=[['gear','Gear'],['stats','Stats'],['talents','Talents'],['pve','PvE'],['prof','Professions'],['pvp','PvP'],['reputations','Reputations'],['achievements','Achievements']];
function pvpHtml(p){
  var h='';
  if(p.honor_level!=null)h+='<div class="ar-h3">Honor level</div><div class="ar-score">'+p.honor_level+'</div>';
  if((p.brackets||[]).length)h+='<div class="ar-h3">Rated brackets</div><div class="ar-grid">'+p.brackets.map(function(b){return '<div class="ar-statc"><b>'+b.rating+'</b><span>'+esc(b.name)+(b.won!=null?(' - '+b.won+'W / '+b.lost+'L'):'')+'</span></div>';}).join('')+'</div>';
  return h||'<div class="ar-empty">No PvP data.</div>';
}
function repHtml(list){
  if(!list||!list.length)return '<div class="ar-empty">No reputations.</div>';
  return '<div class="ar-grid">'+list.map(function(x){var prog=(x.value!=null&&x.max)?(' '+x.value+'/'+x.max):'';return '<div class="ar-statc"><b style="font-size:13px">'+esc(x.faction)+'</b><span>'+esc(x.standing||'')+prog+'</span></div>';}).join('')+'</div>';
}
function achHtml(a){
  if(!a)return '<div class="ar-empty">No data.</div>';
  var cells=[];
  if(a.points!=null)cells.push(cell('Achievement points',a.points));
  if(a.count!=null)cells.push(cell('Achievements earned',a.count));
  if(a.mounts!=null)cells.push(cell('Mounts',a.mounts));
  if(a.pets!=null)cells.push(cell('Battle pets',a.pets));
  return cells.length?('<div class="ar-grid">'+cells.join('')+'</div>'):'<div class="ar-empty">No data.</div>';
}
function tabContent(tab){
  if(tab==='gear')return gearHtml(D.character,D.equipment||[]);
  if(tab==='stats')return statsHtml(D.stats);
  if(tab==='talents')return talentsHtml(D.talents);
  if(tab==='pve')return pveHtml(D.mythic,D.raids);
  if(tab==='prof')return profHtml(D.professions);
  if(tab==='pvp'||tab==='reputations'||tab==='achievements'){
    var k='_'+tab;
    if(D[k]===undefined){D[k]='loading';getJson('/api/ext/armory/extra/'+D.character.id+'/'+tab).then(function(r){D[k]=(r&&r.ok)?(r.data||false):false;if(activeTab===tab)renderHero();});return '<div class="ar-empty">Loading...</div>';}
    if(D[k]==='loading')return '<div class="ar-empty">Loading...</div>';
    if(!D[k])return '<div class="ar-empty">No data available.</div>';
    if(tab==='pvp')return pvpHtml(D[k]);
    if(tab==='reputations')return repHtml(D[k]);
    return achHtml(D[k]);
  }
  return '';
}
function renderHero(){
  var c=D.character;EQ=[];
  var accent=cc(c.class);if(accent==='inherit')accent='#3fc7eb';
  var tabbar='<div class="ar-tabs">'+TABS.map(function(t){return '<button type="button" class="ar-tab'+(t[0]===activeTab?' on':'')+'" data-tab="'+t[0]+'">'+t[1]+'</button>';}).join('')+'</div>';
  detail.innerHTML='<div class="ar-hero" style="--accent:'+accent+'">'+headerHtml(c)+tabbar+'<div class="ar-tabbody">'+tabContent(activeTab)+'</div></div>';
  detail.querySelectorAll('.ar-tab').forEach(function(b){b.onclick=function(){activeTab=b.getAttribute('data-tab');renderHero();};});
  if(activeTab==='gear')attachTips();
  var rb=detail.querySelector('#ar-rp');if(rb)rb.onclick=importRP;
}
function loadFull(id,chars){
  if(chars)renderRoster(chars,id);
  detail.innerHTML='<div class="ar-hero"><div class="ar-empty">Loading...</div></div>';
  getJson('/api/ext/armory/full/'+id).then(function(d){
    if(!d||!d.ok){empty('Could not load this character.');return;}
    D=d;renderHero();
  });
}
var charParam=new URLSearchParams(location.search).get('char');
if(charParam){
  loadFull(charParam);
}else{
  getJson('/api/ext/armory/me').then(function(s){
    if(!s){empty('Sign in and connect Battle.net to see your characters.');return;}
    if(!s.configured){empty('Armory is not configured yet.');return;}
    if(!s.connected){empty('Connect your Battle.net account to load your characters.','<br><br><a class="ar-btn" href="/auth/battlenet/redirect?link=1">Connect Battle.net</a>');return;}
    OWN=true;RP_OK=!!s.rp_installed;
    var chars=s.characters||[];
    if(!chars.length){empty('No characters synced yet. Make sure they have logged in recently, then Sync from Settings.');return;}
    var main=chars.filter(function(c){return c.is_main;})[0]||chars[0];
    renderRoster(chars,main.id);
    loadFull(main.id,chars);
  });
}
JS;

        return ExtPage::render('Armory', $body, $css, $js);
    }

    private static function syncNow(Request $request): array
    {
        return (new CharacterSync)->run((int) $request->user()->id);
    }

    private static function disconnect(Request $request): array
    {
        $id = (int) $request->user()->id;
        DB::table('wow_characters')->where('user_id', $id)->delete();
        DB::table('battlenet_accounts')->where('user_id', $id)->delete();

        return ['ok' => true];
    }

    private static function setMain(Request $request, int $characterId): array
    {
        $uid = (int) $request->user()->id;
        $owned = DB::table('wow_characters')->where('id', $characterId)->where('user_id', $uid)->exists();
        if (! $owned) {
            return ['ok' => false];
        }
        DB::table('wow_characters')->where('user_id', $uid)->update(['is_main' => false]);
        DB::table('wow_characters')->where('id', $characterId)->update(['is_main' => true, 'is_visible' => true]);

        return ['ok' => true];
    }

    private static function setVisible(Request $request, int $characterId): array
    {
        $uid = (int) $request->user()->id;
        $row = DB::table('wow_characters')->where('id', $characterId)->where('user_id', $uid)->first();
        if (! $row) {
            return ['ok' => false];
        }
        DB::table('wow_characters')->where('id', $characterId)->update(['is_visible' => ! $row->is_visible]);

        return ['ok' => true, 'is_visible' => ! $row->is_visible];
    }

    // ── Admin ────────────────────────────────────────────────────────────

    public static function saveSettings(Request $request)
    {
        $data = $request->validate([
            'client_id' => ['nullable', 'string', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:255'],
            'region' => ['nullable', 'string', 'in:us,eu,kr,tw'],
        ]);

        Settings::setMany([
            'armory.client_id' => $data['client_id'] ?? '',
            'armory.client_secret' => $data['client_secret'] ?? '',
            'armory.region' => $data['region'] ?? 'us',
        ]);

        return response()->json(['ok' => true]);
    }

    private static function adminPage(): string
    {
        $csrf = csrf_token();
        $id = htmlspecialchars(BlizzardApi::clientId(), ENT_QUOTES);
        $secret = htmlspecialchars(BlizzardApi::clientSecret(), ENT_QUOTES);
        $region = BlizzardApi::defaultRegion();
        $redirect = htmlspecialchars(BlizzardApi::redirectUri(), ENT_QUOTES);
        $opt = fn ($v, $label) => '<option value="'.$v.'"'.($region === $v ? ' selected' : '').'>'.$label.'</option>';
        $regions = $opt('us', 'Americas (US)').$opt('eu', 'Europe (EU)').$opt('kr', 'Korea (KR)').$opt('tw', 'Taiwan (TW)');

        return <<<HTML
<!DOCTYPE html><html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{$csrf}"><title>Armory · Convoro</title>
<style>
*{box-sizing:border-box}body{margin:0;font-family:Inter,system-ui,sans-serif;background:#0f1120;color:#e6e8f5}
.wrap{max-width:720px;margin:0 auto;padding:40px 20px}a{color:#8b8bf0}
h1{font-size:24px;margin:0 0 4px}.sub{color:#9aa0b8;margin:0 0 24px;font-size:14px}
.card{background:#14172a;border:1px solid rgba(255,255,255,.06);border-radius:14px;padding:20px;margin-bottom:16px}
.card h2{font-size:15px;margin:0 0 4px}
.hint{color:#9aa0b8;font-size:12.5px;margin:0 0 14px;line-height:1.55}
.hint code{background:#0f1120;border:1px solid rgba(255,255,255,.1);border-radius:6px;padding:2px 6px;font-size:12px;user-select:all}
.row{display:grid;grid-template-columns:1fr 1fr;gap:12px}
label.f{display:block;font-size:13px;color:#c7cbe0;margin:10px 0 4px}
input[type=text],select{width:100%;background:#0f1120;border:1px solid rgba(255,255,255,.1);border-radius:9px;color:#e6e8f5;padding:10px 12px;font:inherit}
.top{display:flex;align-items:center;gap:12px;margin-bottom:20px}.top .sp{flex:1}
.ok{color:#9aa0b8;font-size:13px}
</style></head><body><div class="wrap">
<div class="top"><div><h1>Armory</h1><p class="sub">Battle.net sign-in &amp; World of Warcraft character cards.</p></div>
<div class="sp"></div><a href="/admin/marketplace">← Marketplace</a></div>

<div class="card"><h2>Blizzard API client</h2>
<p class="hint">Create a client at the <a href="https://develop.battle.net/access/clients" target="_blank" rel="noopener">Battle.net developer portal</a>. Set the <strong>Redirect URL</strong> to: <code>{$redirect}</code>. Then paste the client id and secret here. A "Connect Battle.net" button appears for members once these are set.</p>
<div class="row">
  <div><label class="f">Client ID</label><input type="text" id="client_id" value="{$id}"></div>
  <div><label class="f">Client secret</label><input type="text" id="client_secret" value="{$secret}"></div>
</div>
<label class="f">Default region</label>
<select id="region">{$regions}</select>
</div>

<div><span class="ok" id="saveMsg">Changes save automatically</span></div>
</div><script>
const csrf=document.querySelector('meta[name=csrf-token]').content;
const h={'X-CSRF-TOKEN':csrf,'Content-Type':'application/json','Accept':'application/json'};
const msg=document.getElementById('saveMsg');let t=null;
const notifyParent=(message,kind='success')=>{try{if(window.parent!==window)window.parent.postMessage({type:'convoro:toast',message,kind},location.origin);}catch(e){}};
function collect(){return{client_id:document.getElementById('client_id').value,client_secret:document.getElementById('client_secret').value,region:document.getElementById('region').value};}
async function save(){msg.style.color='#9aa0b8';msg.textContent='Saving…';
  try{const r=await fetch('/admin/ext/armory',{method:'POST',headers:h,body:JSON.stringify(collect())});
    msg.style.color=r.ok?'#34d399':'#f87171';msg.textContent=r.ok?'Saved ✓':'Error — will retry';
    notifyParent(r.ok?'Settings saved':"Couldn't save",r.ok?'success':'error');}
  catch(e){msg.style.color='#f87171';msg.textContent='Error — will retry';}
  setTimeout(()=>{if(msg.textContent==='Saved ✓'){msg.style.color='#9aa0b8';msg.textContent='Changes save automatically';}},1800);}
function debounced(){if(t)clearTimeout(t);t=setTimeout(save,700);}
['client_id','client_secret'].forEach(id=>document.getElementById(id).addEventListener('input',debounced));
document.getElementById('region').addEventListener('change',save);
</script></body></html>
HTML;
    }
}
