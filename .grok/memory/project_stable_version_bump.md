---
name: project_stable_version_bump
description: "Where the bot version lives and how to write its changelog when a fix is released (specterbot.py, 6.0.x)"
metadata: 
  node_type: memory
  type: project
  originSessionId: 51fee23f-85f4-4f37-9597-34bff233937b
---

Each fix released for the Twitch bot (`./bot/specterbot.py`, SpecterSystems) gets a patch bump (6.0.1 → 6.0.2) and its own changelog. Update all of these:

1. `./bot/specterbot.py` — `VERSION`.
2. `./api/versions.json` — `specter_systems` (the only Twitch bot version; `/versions` returns it with `discord_bot` and `kick_bot`).
3. `./api/api.py` — the `_specter_version` fallback and the doc examples.
4. Fallback versions in `./dashboard/api/check_bot_status.php`, `./dashboard-ui/public/api/bot/check_bot_status.php`, `./dashboard/includes/bot_control.php` and `./dashboard/includes/bot_control_functions.php`.
5. `./docs/<version>.md` — new file, using the previous one as the template (Version Information, Bug Fixes, optional Technical Details, thank-you footer), with the date in the heading as `(YYYY-MM-DD)`.
6. `./docs/README.md` — add `[Version x.y.z](x.y.z.md)` at the top of the list, with no date.
7. `./README.md` — the Twitch Bot heading and changelog link. List only the current versions.
8. `.grok/rules/bot-versions.md`, `.grok/CLAUDE.md`, `AGENTS.md` and `.grok/agents/twitch-expert.md` — the current version.

The new dashboard has its own version (`BETA_DASHBOARD_VERSION`); it is not the bot's.

**Changelog rules:** each patch gets its own file, never added to an older one. Never name the channel that reported the problem, or its database. Version 6.0.0 was released on 2026-12-27.
