# Notes Section — Implementation Plan

**Date:** 2026-12-03
**Companion spec:** `.grok/specs/2026-12-03-notes-section-design.md`

---

## Overview & Rollout Strategy

Building Notes across the entire BotOfTheSpecter ecosystem touches the per-user MySQL schema, FastAPI, WebSocket server, React dashboard, PHP overlay, Twitch bot, Members portal, Twitch Extension, and companion repos. Rolling it out in five sequential phases lets each layer stabilize on a single shared contract before downstream clients depend on it:

| Phase | Scope | Primary Repos / Files |
| --- | --- | --- |
| **Phase 1** | Per-user schema, FastAPI CRUD, Dashboard BFF & React Workspace | `usr_database.php`, `api/api.py`, `dashboard-ui/`, `dashboard/` |
| **Phase 2** | Real-time WebSocket sync, OBS Overlay & Overlay registration | `websocket/server.py`, `overlay/notes.php`, `Overlays.tsx`, `overlays.php` |
| **Phase 3** | Twitch bot commands (`!note`, `!notes`) & `(note.add...)` variable | `bot/beta-v6.py`, `api/builtin_commands.json` |
| **Phase 4** | Public Members portal & Twitch Extension panel | `members/api/channel.php`, `members-ui/`, `extension/` |
| **Phase 5** | Companion apps (Mobile, Cloud Studio, StreamDeck, OBS Connector) | Companion repositories |

---

## Phase 1 — Foundation: Schema, FastAPI CRUD & Dashboard Workspace

### 1.1 Per-User Database Schema

Add `note_folders`, `notes`, and `notes_obs_settings` to the central `$tables` array in `dashboard/includes/usr_database.php` using `InnoDB` and `utf8mb4` / `utf8mb4_unicode_ci`.

- Keep `note_folders` separate from To-Do `categories`; unfiled notes hold `folder_id = NULL`.
- Keep `notes_obs_settings` as a single-row table (`id TINYINT PRIMARY KEY DEFAULT 1`) with no separate seed query; writes use `INSERT ... ON DUPLICATE KEY UPDATE`.
- Ensure column definitions follow `usr_database.php` formatting so its automatic column-diff `ALTER TABLE` logic cleanly migrates both new and existing per-user databases.

### 1.2 FastAPI Notes Endpoints (`api/api.py`)

Add Pydantic request/response schemas and dual-auth endpoints under the `Notes` OpenAPI tag:

- `GET /notes`, `GET /notes/{note_id}`, `POST /notes`, `PATCH /notes/{note_id}`, `POST /notes/{note_id}/append`, `DELETE /notes/{note_id}`.
- `GET /notes/folders`, `POST /notes/folders`, `PATCH /notes/folders/{folder_id}`, `DELETE /notes/folders/{folder_id}`.
- `GET /notes/overlay-settings`, `PUT /notes/overlay-settings`.

All queries run through async `aiomysql` with parameterized placeholders against the authenticated user's database. Validate title length (1–160), content length (up to 50,000), normalized lowercase tag tokens (max 10), allowed visibility (`private` / `mod` / `public`), and valid `folder_id`. Deleting a folder wraps `UPDATE notes SET folder_id = NULL WHERE folder_id = ?` and `DELETE FROM note_folders WHERE id = ?` in one transaction. Handle missing-table SQL errors gracefully in case a channel has not loaded the dashboard since deployment.

### 1.3 Dashboard BFF (`dashboard-ui/public/api/notes/notes.php`)

Create a same-origin PHP JSON endpoint following the `todolist.php` pattern (`_live.php` auth gate, `user_db_connect.php`, `session_write_close()`):

- Enforce broadcaster vs moderator scope: when a user is accessing via `mod_access` (and is not the channel owner or admin act-as), restrict queries and mutations to `visibility IN ('mod', 'public')` and forbid setting a note to `private`.
- Support all note, folder, overlay-settings, and "Send to To-Do List" actions cleanly.
- Trigger a WebSocket `NOTES_UPDATED` notification after mutations (wired in Phase 2, safe no-op if WebSocket is unreachable).

### 1.4 Dashboard React UI & Navigation

- Add `dashboard-ui/src/pages/Notes.tsx` and wire its route in `dashboard-ui/src/App.tsx`.
- Add the **Notes** entry alongside **To Do List** in `dashboard-ui/src/nav.ts`, and mirror the menu item and translation keys in `dashboard/menu.php` and `dashboard/lang/{en,de,fr,es,zh}.php` (keeping `dashboard/css/dashboard.css` theme tokens consistent).
- Build the workspace around a responsive split pane:
  - **Sidebar:** Smart views (`All`, `Pinned`, `Public`, `On Overlay`, `Archived`), folder management, tag chips, and instant search.
  - **Note list:** Pinned notes sorted first, then by `updated_at DESC`, with visibility, folder, and overlay badges.
  - **Editor:** Title, folder, normalized tag input, color accent, visibility dropdown, `Pin` / `Show on Overlay` / `Archive` / `Delete` actions, Write/Preview Markdown toggle, interactive Markdown checkbox toggling (`- [ ]` / `- [x]`), debounced autosave, and a "Send to To-Do List" action that inserts a task into `todos`.
  - **Overlay Settings tab:** Reuses the `UrlReveal` pattern to expose `https://overlay.botofthespecter.com/notes.php?code=...` and edit `notes_obs_settings`.

### Phase 1 Acceptance Criteria

- Creating, editing, autosaving, pinning, archiving, and deleting notes works across folders and tags; deleting a folder preserves its notes as unfiled.
- A moderator viewing a channel via `mod_access` never sees `private` notes in list responses, detail fetches, or search results.
- Markdown preview strips/escapes raw HTML and unsafe link protocols.
- "Send to To-Do List" creates a valid task in `todos` without modifying the source note unless desired.

---

## Phase 2 — Real-Time Sync & OBS Overlay

### 2.1 WebSocket Event (`websocket/server.py`)

- Register `NOTES_UPDATED` inside `setup_event_handlers()` and broadcast to channel listeners via `broadcast_event_with_globals`, keyed by the user's `code`.
- Keep the payload strictly to invalidation metadata (`action`, `note_id`, `folder_id`, `source`, `timestamp`) so no private note text travels over shared room broadcasts.
- Update the Dashboard BFF and FastAPI mutation handlers to emit `NOTES_UPDATED` after committed writes.

### 2.2 OBS Overlay (`overlay/notes.php`)

Create `overlay/notes.php` following the structure of `overlay/todolist.php`:

- Authenticate via `?code=API_KEY`, returning clear setup guidance if missing or invalid.
- Support optional `&id=<note_id>` (pin one specific note) and `&folder=<folder_id>` query filters, plus `?theme=true` preview framing if desired.
- Query `notes WHERE show_on_overlay = 1 AND archived = 0` (plus any `&id` / `&folder` filter), ordered by `pinned DESC, updated_at DESC`, and load styling from `notes_obs_settings` with safe defaults.
- Render sanitized Markdown on a transparent OBS canvas; support stacked layout (`cycle_seconds = 0`) or timed rotation (`cycle_seconds > 0`).
- Connect to the Socket.IO server with auto-reconnect, refreshing on `NOTES_UPDATED` and reloading the page on `OVERLAY_REFRESH`.

### 2.3 Overlay Registration

Add the Notes overlay card to `dashboard/overlays.php`, `dashboard-ui/src/pages/Overlays.tsx`, and the overlay catalog/translation files (`dashboard/lang/*.php` and `dashboard-ui/public/api/overlays/overlays.php`) so `UrlReveal` resolves the overlay URL automatically.

### Phase 2 Acceptance Criteria

- Editing, pinning, or toggling `show_on_overlay` in the dashboard updates `overlay/notes.php` live in OBS without a manual browser-source refresh.
- Toggling `OVERLAY_REFRESH` reloads the overlay cleanly.
- Notes with `show_on_overlay = 0` never render on `overlay/notes.php`, even if `public`.

---

## Phase 3 — Twitch Bot & Chat Capture (`bot/beta-v6.py`)

### 3.1 Built-in Command Registration

- Add `"note"` and `"notes"` to the registered command sets in `bot/beta-v6.py` so `builtin_commands_creation()` seeds them into every channel's `builtin_commands` table and `event_message` honors enabled/disabled status and permission levels.
- Seed `"notes"` and `"note"` with `cooldown_bucket = 'user'` for viewer-safe lookups, and document both commands (syntax, description, aliases, permissions) in `api/builtin_commands.json`.

### 3.2 Command Handlers & Custom-Command Variable

Place helper functions under the command-helpers section in `bot/beta-v6.py`:

- `!notes [folder | search]`: Lists up to 5 matching `public` notes (or `mod` + `public` when called by a mod/broadcaster) and links to `https://members.botofthespecter.com/{channel}/`.
- `!note <id | title>`: Outputs a clean single-line excerpt for `public` notes (and `mod` notes for mods/broadcaster). Explicitly refuses `private` notes so private content is never leaked in Twitch chat.
- `!note add <title> | <body>` (or quick single-argument text that auto-generates a short title): Mod/broadcaster capture creating a `mod` note with `author_source = 'chat'`.
- `!note append <id> <text>`: Mod/broadcaster append to an existing `mod` or `public` note.
- `!note pin <id>` / `!note unpin <id>` / `!note del <id>`: Mod/broadcaster management (with confirmation state for delete, matching `!todo`).
- Custom-command variable `(note.add.<folder>.[content])`: Mirrors `(todo.add.<category>.[description])`, creating or appending a `mod`-visibility note in the target folder so channel rewards or custom commands can log viewer suggestions safely.
- Emit `NOTES_UPDATED` over `specterSocket.emit` on every chat write so the dashboard and overlay reflect chat captures right away.

### Phase 3 Acceptance Criteria

- Disabling `!note` or `!notes` in the dashboard blocks execution in chat; permissions and per-user cooldowns are respected.
- Calling `!note <id>` on a `private` note never prints its title or body in chat.
- Notes added or appended from chat appear immediately in the dashboard and on `overlay/notes.php` (when flagged for overlay).

---

## Phase 4 — Public Members Portal & Twitch Extension

### 4.1 Members Portal (`members/` & `members-ui/`)

- Extend `members/api/channel.php` using `members_fetch_all` (which safely checks table existence) to include:
  - `notes`: `id, folder_id, title, content, tags, color, pinned, updated_at` where `visibility = 'public' AND archived = 0`, ordered `pinned DESC, updated_at DESC`.
  - `note_folders`: only folders referenced by at least one returned public note (preventing private folder names from leaking).
- Update `members-ui/src/pages/ChannelPage.tsx` and `members-ui/src/api.ts` to add a **Notes** tab/section with folder filtering, search, tag pills, and sanitized Markdown rendering.

### 4.2 Twitch Extension (`extension/`)

- Add `GET /extension/notes` to `api/api.py` (taking `channel_id`, returning only `visibility = 'public' AND archived = 0`).
- Add a clean Notes view inside `extension/panel.js` (and `panel.html` if needed) with safe text/Markdown formatting and graceful fallback if a channel has no public notes.

### Phase 4 Acceptance Criteria

- Only `public`, non-archived notes and their non-empty folders appear on `members.botofthespecter.com/{channel}/` and in the Twitch Extension.
- Channels whose per-user database has not yet migrated return empty `notes` arrays cleanly without errors.

---

## Phase 5 — Companion Ecosystem

Once the FastAPI `/notes` endpoints and `NOTES_UPDATED` WebSocket event are live, integrate across the companion repositories:

- **Mobile App (`BotOfTheSpecter-Mobile-App`):**
  - Add Notes data models and HTTP methods to `ApiClient.kt`.
  - Add a Jetpack Compose Notes screen with quick-capture sheet, folder/visibility filters, and Markdown edit/preview so streamers can jot ideas or check talking points from their phone.
- **Cloud Studio (`BotOfTheSpecter-Cloud-Studio`):**
  - Add a collapsible **Show Notes** drawer in the Vue studio client (`client/src/components/`) fetching notes from the API and subscribing to `NOTES_UPDATED` so broadcasters see run-sheets alongside camera and audio controls.
- **OBS Connector (`BotOfTheSpecter-OBS-Connector`) & StreamDeck (`BotOfTheSpecter-StreamDeck`):**
  - Add a "Stream Marker / Quick Append" action calling `POST /notes/{id}/append` with an optional live timestamp prefix.
  - Add an action to toggle `show_on_overlay` on a pinned note directly from a StreamDeck key or connector hotkey.

---

## Deployment & Migration Order

1. **Web1 (`dashboard/includes/usr_database.php` + dashboard BFF + React build):** Deploy first so per-user tables auto-create on dashboard load (optionally trigger bulk rollout via `dashboard/admin/user_schema.php`).
2. **API server (`api/api.py`):** Deploy `/notes*` and `/extension/notes` endpoints once schema definitions are live.
3. **WebSocket server (`websocket/server.py`):** Deploy `NOTES_UPDATED` event handler and restart service.
4. **Overlay & Members (`overlay/notes.php`, `members/`, `members-ui/`):** Deploy once API and WebSocket are ready.
5. **Twitch Bot (`bot/beta-v6.py` + `api/builtin_commands.json`):** Deploy and restart beta v6 workers so `builtin_commands` rows seed for `!note` and `!notes`.
6. **Extension & Companion Apps:** Release independently against the stable `/notes` and `/extension/notes` API contracts.
