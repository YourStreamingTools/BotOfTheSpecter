# Bot Version Policy

There is one Twitch bot: **SpecterSystems**, `./bot/specterbot.py` (v6.0.1, TwitchIO **3.3.3**). It was called `beta-v6.py` until 2026-12-26.

## Files

| File | Status |
| ---- | ------ |
| `./bot/specterbot.py` | **The bot.** All fixes and features go here. TwitchIO 3.x (`from twitchio import eventsub`). Docs: https://twitchio.dev/en/stable/ |
| `./bot/retired/bot.py`, `./bot/retired/beta.py` | **Retired** (5.9 generation, TwitchIO 2.10). Do not edit, fix or port to them. |

Companion bots run as their own processes: `./bot/specterdiscord.py` (Discord) and `./bot/kick.py` (Kick).

## Hosting

- One shared process, `specterbot.service`, serves every joined channel (`v6-host.service` before the rename). See `system_bot.md` (Multi-channel host).
- `users.v6_joined` decides which channels it is in. The `v6` names in columns, API values, env vars, `venvs/v6` and `logs/v6host` are kept on purpose.
- The bots API refuses to start `stable` or `beta`. `BOTS_ALLOW_OLD_BOTS=1` on the bot server plus copying the old files back out of `retired/` is the rollback path.

## Rules

1. There is only ever one version of SpecterSystems. The current one is `6.0.1` (2027-01-01, fixes AI replies to channel owners); before it was `6.0.0` (2026-12-27). Fixes that ship as a release bump the last number and get a `./docs/<version>.md` changelog.
2. EventSub models are `from twitchio import eventsub` (not `twitchio.ext.eventsub`).
3. Twitch *user* tokens refresh in-process. The shared Specter **app** token (`website.bot_chat_token`) is checked by `./bot/refresh_twitch_app_token.py` via `token_refresh_scheduler`. Companion scripts: `refresh_custom_bot_tokens.py`, `refresh_spotify_tokens.py`, `refresh_streamelements_tokens.py`, `refresh_discord_tokens.py`.
4. User-facing text says SpecterSystems, never stable, beta or v6.
