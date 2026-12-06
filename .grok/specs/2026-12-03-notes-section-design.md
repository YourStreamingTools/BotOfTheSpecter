# Notes Section — System-Wide Design Spec

**Date:** 2026-12-03
**Status:** Draft / Proposed
**Companion plan:** `.grok/plans/2026-12-03-notes-section.md`

---

## 1. Problem & Goals

The existing To-Do List (`todos` table) was built for short, single-line stream objectives: a 255-character `objective` column, a binary `completed` flag, a `latin1` character set, and public-by-default visibility on the Members portal and OBS overlay. While that works well for live stream checklists, streamers and moderators regularly need a place for longer-form, note-driven content that does not fit into a single-line task:

- **Stream run-sheets & talking points** (sponsor reads, segment outlines, patch-note highlights, interview questions).
- **Moderator handoff notes** (ongoing channel context, recurring viewer notes, event reminders).
- **Game & creative scratchpads** (boss notes, crafting recipes, seed codes, clip timestamps, bug reports).
- **Viewer-facing reference notes** (channel FAQs, RPG/build guides, stream lore, community guidelines).

The goal of the **Notes** feature is to add a first-class, note-driven workspace across the entire BotOfTheSpecter ecosystem while keeping the To-Do List focused on simple task tracking.

### Design Principles

1. **Private by default:** Unlike `todos` (where `private` defaults to `0`), every new dashboard or API note defaults to `private` so scratchpads and personal reminders never leak to viewers by accident.
2. **Markdown-first with safe rendering:** Notes store plain UTF-8 Markdown (`utf8mb4`) and render cleanly across the dashboard, overlay, Members portal, Extension, and companion apps with strict HTML sanitization.
3. **Single per-user database source of truth:** All user notes, folders, and overlay display settings live in the channel's per-user database, centrally managed by `dashboard/includes/usr_database.php`.
4. **Decoupled from To-Do List, connected by workflow:** Notes get their own tables, folders, and endpoints rather than overloading `todos` or `categories`, with a lightweight "Send to To-Do List" action when a note line turns into an actionable stream task.
5. **Real-time across all surfaces:** Any edit, pin, append, or deletion broadcasts a lightweight WebSocket invalidation event so overlays, dashboards, and studio panels stay in sync without polling.

---

## 2. Visibility & Access Model

Each note carries a `visibility` enum-like string (`private`, `mod`, or `public`) plus an independent `show_on_overlay` boolean flag.

| Visibility | Broadcaster & Admin Act-As | Channel Mods (`mod_access` / Mod Chat) | Members Page & Extension | Public Chat (`!note` / `!notes`) |
| --- | --- | --- | --- | --- |
| `private` (default) | Read / Write | Hidden | Hidden | Never echoed |
| `mod` | Read / Write | Read / Write | Hidden | Mod-gated lookup only |
| `public` | Read / Write | Read / Write | Read-only | Public lookup allowed |

### Key Access Rules

- **Moderator isolation on Dashboard:** When a user opens a channel via `mod_access`, the dashboard BFF restricts reads and writes to `visibility IN ('mod', 'public')`. Only the channel owner (or an admin using act-as) can read, create, or modify `private` notes.
- **Decoupled OBS overlay flag (`show_on_overlay`):** Publishing a note to `members.botofthespecter.com/{channel}/` should not automatically plaster every channel FAQ onto the stream canvas, and conversely a streamer may want a private on-screen reminder pinned to an OBS corner. Making `show_on_overlay` a separate boolean handles both cleanly. When a user toggles `show_on_overlay` on a `private` or `mod` note, the dashboard displays a clear notice reminding them that anything on the OBS source is visible to stream viewers.
- **Public chat safety boundary:** Even when the broadcaster runs `!note` in Twitch chat, the bot never outputs `private` note contents into public chat. It replies that the note is private and points them to the dashboard.

---

## 3. Data Model (Per-User Database)

All three tables are added to the central `$tables` definition in `dashboard/includes/usr_database.php` using `InnoDB` and `utf8mb4` / `utf8mb4_unicode_ci` (supporting emojis, CJK characters, and Markdown symbols cleanly, unlike legacy `latin1` tables). No tables are created inline in dashboard pages, bots, or API handlers.

### `note_folders`

Organizes notes into notebooks independent of To-Do `categories`.

| Column | Type | Notes |
| --- | --- | --- |
| `id` | `INT(11) AUTO_INCREMENT PK` | Folder identifier |
| `name` | `VARCHAR(100) NOT NULL` | Display name (unique check at app layer) |
| `color` | `VARCHAR(20) DEFAULT NULL` | Optional accent hex or token |
| `sort_order` | `INT(11) NOT NULL DEFAULT 0` | Custom ordering in sidebar |
| `created_at` | `TIMESTAMP DEFAULT CURRENT_TIMESTAMP` | Creation timestamp |
| `updated_at` | `TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` | Last modification |

Unfiled notes use `folder_id IS NULL`. Deleting a folder sets `notes.folder_id = NULL` rather than deleting the notes inside it.

### `notes`

| Column | Type | Notes |
| --- | --- | --- |
| `id` | `INT(11) AUTO_INCREMENT PK` | Note identifier |
| `folder_id` | `INT(11) DEFAULT NULL` | Optional link to `note_folders.id` |
| `title` | `VARCHAR(160) NOT NULL` | Note heading |
| `content` | `MEDIUMTEXT NOT NULL` | UTF-8 Markdown body (validated up to 50,000 chars) |
| `tags` | `VARCHAR(500) NOT NULL DEFAULT ''` | Normalized lowercase comma-separated tags (max 10) |
| `color` | `VARCHAR(20) DEFAULT NULL` | Optional card accent color |
| `visibility` | `VARCHAR(16) NOT NULL DEFAULT 'private'` | `private`, `mod`, or `public` |
| `pinned` | `TINYINT(1) NOT NULL DEFAULT 0` | Pins note to top of lists and studio drawers |
| `archived` | `TINYINT(1) NOT NULL DEFAULT 0` | Soft-archive state |
| `show_on_overlay` | `TINYINT(1) NOT NULL DEFAULT 0` | Eligible for `overlay/notes.php` |
| `author_name` | `VARCHAR(100) NOT NULL DEFAULT ''` | Display name of creator or last chat contributor |
| `author_source` | `VARCHAR(32) NOT NULL DEFAULT 'dashboard'` | `dashboard`, `chat`, `mobile`, `cloud_studio`, `api`, `streamdeck` |
| `created_at` | `TIMESTAMP DEFAULT CURRENT_TIMESTAMP` | Creation timestamp |
| `updated_at` | `TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` | Last modification |

**Indexes:** `(archived, pinned, updated_at)`, `(folder_id)`, `(visibility, archived)`, and `(show_on_overlay, archived)`.

### `notes_obs_settings`

Single-row overlay styling table (`id TINYINT PRIMARY KEY DEFAULT 1`), self-seeded on first save via `INSERT ... ON DUPLICATE KEY UPDATE` so no separate migration seed is required.

| Column | Type | Default | Notes |
| --- | --- | --- | --- |
| `id` | `TINYINT(1) PK` | `1` | Single settings row |
| `font` | `VARCHAR(50)` | `'Arial'` | Font family from overlay allowlist |
| `font_size` | `INT(11)` | `18` | Pixel size (`10`–`64`) |
| `text_color` | `VARCHAR(20)` | `'#ffffff'` | Foreground hex color |
| `bg_color` | `VARCHAR(20)` | `'#111827'` | Card background hex color |
| `bg_opacity` | `TINYINT(3)` | `80` | `0`–`100` percent |
| `accent_color` | `VARCHAR(20)` | `'#6366f1'` | Header/border accent hex |
| `max_width` | `INT(11)` | `480` | Max overlay card width in px (`240`–`1200`) |
| `shadow` | `TINYINT(1)` | `1` | Text/card shadow toggle |
| `bold` | `TINYINT(1)` | `0` | Bold body text toggle |
| `show_title` | `TINYINT(1)` | `1` | Show note title header |
| `show_tags` | `TINYINT(1)` | `0` | Show tag pills on overlay |
| `cycle_seconds` | `INT(11)` | `0` | `0` stacks active overlay notes; `> 0` rotates through them |

---

## 4. API Surface (`api/api.py`)

The FastAPI server exposes dual-auth endpoints (V2 `X-API-KEY` header and V1 `api_key` query parameter) under the `Notes` tag, reading and writing the resolved user's per-user database via async `aiomysql` with parameterized SQL.

| Method & Path | Purpose | Key Parameters / Payload |
| --- | --- | --- |
| `GET /notes` | List notes with filtering and pagination | `folder_id`, `tag`, `visibility`, `pinned`, `archived` (default `0`), `show_on_overlay`, `q` (search title/content/tags), `limit` (max 100), `offset`. Sorted `pinned DESC, updated_at DESC`. |
| `GET /notes/{note_id}` | Fetch a single note | Returns 404 if absent. |
| `POST /notes` | Create a new note | `title`, `content`, `folder_id`, `tags`, `color`, `visibility`, `pinned`, `show_on_overlay`, `author_name`, `author_source`. |
| `PATCH /notes/{note_id}` | Partial update | Any subset of editable fields; updates `updated_at`. |
| `POST /notes/{note_id}/append` | Atomic append | `{ text, prepend_timestamp? }`. Appends a new line onto `content` in SQL/transaction without overwriting concurrent edits; ideal for bot, StreamDeck, and OBS Connector markers. |
| `DELETE /notes/{note_id}` | Permanent deletion | Deletes the row; soft archiving uses `PATCH` with `archived: true`. |
| `GET /notes/folders` | List folders with note counts | Returns folders ordered by `sort_order ASC, id ASC` plus counts. |
| `POST /notes/folders` | Create folder | `name`, `color`, `sort_order`. |
| `PATCH /notes/folders/{folder_id}` | Rename, recolor, or reorder folder | Partial update. |
| `DELETE /notes/folders/{folder_id}` | Remove folder | Clears `notes.folder_id = NULL` on child notes in the same transaction, then deletes the folder. |
| `GET /notes/overlay-settings` | Fetch overlay appearance config | Returns defaults if no row has been saved yet. |
| `PUT /notes/overlay-settings` | Save overlay appearance config | Upserts `id = 1` via `INSERT ... ON DUPLICATE KEY UPDATE`. |
| `GET /extension/notes` | Public Twitch Extension endpoint | Query param `channel_id`; mirrors `/extension/todos`. Returns only `visibility = 'public' AND archived = 0`. |

Mutations through the API also notify the WebSocket hub so connected dashboards, overlays, and studio clients refresh immediately.

---

## 5. Real-Time Sync (`websocket/server.py`)

A new channel-scoped Socket.IO event, `NOTES_UPDATED`, keeps all surfaces aligned without polling:

- Registered in `setup_event_handlers()` and broadcast with `broadcast_event_with_globals` using the channel's `code` (`users.api_key`).
- **Metadata-only payloads:** Broadcast payloads carry `{ action, note_id, folder_id, source, timestamp }` rather than full note bodies. Each connected client (dashboard, overlay, Cloud Studio, mobile) re-fetches through its own authenticated endpoint, guaranteeing that a `private` note edit never leaks content over a shared socket room.
- **Bot signaling:** The bot emits `NOTES_UPDATED` over `specterSocket.emit(...)` rather than calling the whitelisted HTTP `/notify` endpoint.

---

## 6. Dashboard Experience (`dashboard-ui/` + Session BFF)

Following the PHP-to-React strangler architecture, the Notes UI lives in the React dashboard (`dashboard-ui/src/pages/Notes.tsx`) backed by a same-origin PHP session BFF (`dashboard-ui/public/api/notes/notes.php`). Navigation is added right next to **To Do List** in `dashboard-ui/src/nav.ts` (and mirrored in `dashboard/menu.php` plus `dashboard/lang/*.php` if classic sidebar parity is kept active).

### Workspace Layout

- **Desktop split-pane / Mobile drill-down:**
  - **Left pane (Library):** Smart views (`All Notes`, `Pinned`, `Public`, `On Overlay`, `Archived`), custom folders with inline add/rename/delete, tag chips, and instant search across titles, bodies, and tags.
  - **Middle / List column (or compact cards):** Pinned notes grouped at the top, showing title, short preview snippet, folder pill, visibility badge (`Private` / `Mod` / `Public`), overlay badge if active, and relative updated time.
  - **Right pane (Editor):**
    - Title input, folder picker, tag editor (comma or Enter to add normalized lowercase tags), color accent selector, and visibility selector (`Private` / `Mod` / `Public`).
    - Quick action toggles: `Pin`, `Show on Overlay` (with visibility heads-up if the note isn't `public`), `Archive`, `Delete`, and **Send to To-Do List** (copies the note title or highlighted lines into `todos` via the existing To-Do flow).
    - **Write / Preview / Split Markdown editor** with interactive task checkboxes (`- [ ]` / `- [x]` toggling directly updates the Markdown source and triggers autosave).
    - **Debounced autosave** with clear `Saving…` / `Saved` status indicator and conflict-safe save handling.
- **Overlay Settings Tab:** Accessible right inside the Notes page (mirroring `TodoList.tsx`), providing `UrlReveal` for `https://overlay.botofthespecter.com/notes.php?code=API_KEY` (plus optional `&id=` or `&folder=` query hints) and controls for `notes_obs_settings`. Also registered as an `sp-card` on `dashboard/overlays.php` and `dashboard-ui/src/pages/Overlays.tsx`.

---

## 7. Twitch Bot Integration (`bot/beta-v6.py`)

New bot features land on `beta-v6.py` (leaving stable `bot.py` untouched). Both `!note` and `!notes` are registered into the bot's command sets, seeded into per-user `builtin_commands` (with `cooldown_bucket = 'user'` for viewer-facing lookups), and documented in `api/builtin_commands.json`.

### Chat Commands

| Command | Default Permission | Behavior |
| --- | --- | --- |
| `!notes [folder \| search]` | `everyone` | Lists up to 5 matching `public` note titles and IDs (plus `mod` notes if invoked by a mod/broadcaster, or directs viewers to `https://members.botofthespecter.com/{channel}/`). |
| `!note <id \| title>` | `everyone` | Replies with a concise, single-line excerpt of a matching `public` note (or `mod` note for mods/broadcaster). Never prints `private` notes in chat. |
| `!note add <title> \| <body>` | `moderator` | Creates a new note with `visibility = 'mod'` and `author_source = 'chat'`. If `\|` is omitted, uses the first few words as the title and stores the full text as the body. |
| `!note append <id> <text>` | `moderator` | Appends a new line to an existing `mod` or `public` note (refuses `private` notes from chat). |
| `!note pin <id>` / `!note unpin <id>` | `moderator` | Toggles the `pinned` flag on a `mod` or `public` note. |
| `!note del <id>` | `moderator` | Prompts for confirmation before deleting a `mod` or `public` note (mirroring `!todo` removal safety). |

### Custom-Command Variable

Support `(note.add.<folder>.[content])` alongside `(todo.add.<category>.[description])` in custom command processing. When triggered by a custom command or channel point redemption, the variable creates or appends a note in the named/ID folder with `visibility = 'mod'` and `author_source = 'chat'` so viewer suggestions or bug reports can be collected without exposing them publicly.

---

## 8. OBS Overlay (`overlay/notes.php`)

Consistent with the decision to keep OBS browser sources as lightweight PHP pages, `overlay/notes.php` renders live notes on a transparent background:

- **Auth & Filtering:** Uses `?code=API_KEY` (matching `todolist.php`). Supports optional `&id=<note_id>` to lock the browser source to one specific note, or `&folder=<folder_id>` to scope by notebook.
- **Query Scope:** Selects notes where `show_on_overlay = 1 AND archived = 0`, ordered by `pinned DESC, updated_at DESC`.
- **Rendering:** Reads styling from `notes_obs_settings`, converts Markdown safely to HTML (headings, bold/italic, bullet/numbered lists, rendered checkboxes, inline code) with raw HTML stripped/escaped, and optionally rotates through multiple active notes when `cycle_seconds > 0`.
- **Live Updates:** Connects to `wss://websocket.botofthespecter.com` with automatic reconnection, refreshing its rendered data on `NOTES_UPDATED` and reloading cleanly on `OVERLAY_REFRESH`.

---

## 9. Public Surfaces (`members/`, `members-ui/`, `extension/`)

- **Members Portal (`members/api/channel.php` & `members-ui/src/pages/ChannelPage.tsx`):**
  - `channel.php` includes `notes` (`visibility = 'public' AND archived = 0`) and `note_folders` (filtered to folders that contain at least one public, non-archived note so private folder names are never exposed).
  - `ChannelPage.tsx` adds a **Notes** section/tab alongside Commands, Quotes, and To-Do List, with folder filtering, search, and safe Markdown rendering.
- **Twitch Extension (`extension/panel.js`):**
  - Adds an optional Notes view backed by `GET /extension/notes?channel_id=...` so viewers can read pinned public stream notes (FAQs, rules, build specs) directly below the stream.

---

## 10. Companion Ecosystem

Because FastAPI exposes the full `/notes` contract under existing dual-auth API keys, companion apps integrate without inventing separate backends:

- **Mobile App (`BotOfTheSpecter-Mobile-App`):** Adds endpoints in `ApiClient.kt` and a Jetpack Compose Notes screen with quick-capture FAB, folder/search filter, Markdown preview/edit, and visibility toggle—useful for jotting stream ideas away from the desk or reading talking points mid-stream.
- **Cloud Studio (`BotOfTheSpecter-Cloud-Studio`):** Adds a collapsible **Show Notes** drawer in the Vue client (`client/src/components/`) showing pinned and `mod`/`private` run-sheets during broadcasts, updated live via `NOTES_UPDATED`.
- **OBS Connector (`BotOfTheSpecter-OBS-Connector`) & StreamDeck (`BotOfTheSpecter-StreamDeck`):** Adds a quick action to append a timestamped stream marker (`POST /notes/{id}/append`) to a chosen "Stream Markers / Clip Notes" note, plus an action to toggle `show_on_overlay` on a pinned note mid-stream.

---

## 11. Security, Edge Cases & Risks

- **Markdown XSS:** All Markdown renderers (React Dashboard, Members UI, PHP Overlay, Extension, Cloud Studio) must disallow raw HTML tags, strip inline event handlers, and reject `javascript:` / `data:` URLs.
- **Folder Name Leakage:** `members/api/channel.php` and `/extension/notes` must only return `note_folders` rows referenced by returned `public` notes—never expose empty or private-only folder names.
- **Lazy Schema Migration:** Existing per-user databases create `notes`, `note_folders`, and `notes_obs_settings` the next time the user loads a dashboard page calling `usr_database.php`. FastAPI, `beta-v6.py`, `overlay/notes.php`, and `members/api/channel.php` must handle missing tables gracefully (returning empty lists or a friendly message rather than 500 errors) until migration runs, or administrators can run the bulk schema sync in `dashboard/admin/user_schema.php`.
- **Payload & Abuse Limits:** Enforce 160-char titles, 50,000-char note bodies, max 10 tags per note, and `builtin_commands` cooldowns on chat commands so chat cannot spam database writes.
