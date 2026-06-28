# Armory

A **Blizzard / World of Warcraft** integration for [Convoro](https://convoro.co) — Battle.net
sign-in and a full, in-game-style character armory for your members.

Free · MIT · dependency-free (uses only Laravel's HTTP client — no Composer packages).

## Features

- **Sign in / link with Battle.net** (OAuth2, `openid wow.profile`).
- **Character sync** — pulls a member's WoW characters (item level, spec, guild, faction, render).
- **Class-colored character cards** on member profiles, with a "main" character badge; cards link
  through to the full armory.
- **Full armory page** (`/armory`), styled after the in-game character sheet, with tabs:
  - **Gear** — big 3D render flanked by equipment, each item with a Wowhead-style hover tooltip
    (item level, stats, enchants, set bonuses, sell price…)
  - **Stats** — attributes + secondary stats + defenses
  - **Talents** — active spec + the talent **loadout import string**
  - **PvE** — Mythic+ rating, best runs, and raid progress per difficulty
  - **Professions**, **PvP** ratings, **Reputations**, and **Achievements** (points / mounts / pets)
- **Role-Play integration** *(optional)* — if [convoro-roleplay](https://github.com/ernestdefoe/convoro-roleplay)
  is installed, one click turns a WoW character into a Role-Play combatant: a combat sheet (HP +
  attributes mapped from the character's stats) and a deck of **class ability cards** scaled by item
  level, ready to duel in RP encounters.
- **Theme-aware** (light/dark), with the official Battle.net brand mark.

## Setup

1. Create an API client at the [Battle.net developer portal](https://develop.battle.net/access/clients)
   and set the **Redirect URL** to `https://YOUR-FORUM/auth/battlenet/callback`.
2. In Convoro admin → **Armory**, paste the **Client ID** + **Client secret** and pick a region.
3. Members can then connect Battle.net from their **Settings** and view their characters at `/armory`.

Character data refreshes via an app-wide client-credentials token, so members don't need to keep
signing in. Only characters that have logged in recently are returned by Blizzard.
