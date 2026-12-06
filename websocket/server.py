import os
import sys
import signal
import asyncio
import logging
import ssl
import argparse
import socketio
from aiohttp import web, web_log
import time
import asyncssh
import json
import aiomysql
from datetime import datetime, timezone
from logging.handlers import RotatingFileHandler

# Import our modular components
from music_handler import MusicHandler
from media_handler import MediaHandler
from tts_handler import TTSHandler
from event_handler import EventHandler
from security_manager import SecurityManager
from donation_handler import DonationEventHandler
from settings_manager import SettingsManager
from obs_handler import ObsHandler

# Load ENV file
from dotenv import load_dotenv, find_dotenv
load_dotenv(find_dotenv("/home/botofthespecter/.env"))

class QuietAccessLogger(web_log.AccessLogger):
    def log(self, request, response, time):
        if response.status == 400:
            peername = request.transport.get_extra_info('peername')
            remote_ip = peername[0] if peername else 'unknown'
            self.logger.info(f"{remote_ip} - Rejected malformed HTTP request (400)")
            return
        super().log(request, response, time)

class SSHConnectionManager:
    def __init__(self, logger, timeout_minutes=2):
        self.logger = logger
        self.timeout_seconds = timeout_minutes * 60
        self.connections = {}  # hostname -> {'conn': asyncssh conn, 'last_used': float}
        self.lock = asyncio.Lock()
    async def get_connection(self, ssh_config):
        hostname = ssh_config['hostname']
        async with self.lock:
            if hostname in self.connections:
                conn_info = self.connections[hostname]
                if time.time() - conn_info['last_used'] < self.timeout_seconds:
                    conn_info['last_used'] = time.time()
                    self.logger.debug(f"Reusing SSH connection to {hostname}")
                    return conn_info['conn']
                conn_info['conn'].close()
                del self.connections[hostname]
            self.logger.info(f"Creating new SSH connection to {hostname}")
            connect_kwargs = {
                'host': ssh_config['hostname'],
                'port': ssh_config.get('port', 22),
                'username': ssh_config['username'],
                'known_hosts': None,
                'connect_timeout': 30,
            }
            if ssh_config.get('password'):
                connect_kwargs['password'] = ssh_config['password']
            elif ssh_config.get('key_filename'):
                connect_kwargs['client_keys'] = [ssh_config['key_filename']]
            else:
                raise ValueError("Either password or key_filename must be provided in SSH config")
            conn = await asyncssh.connect(**connect_kwargs)
            self.connections[hostname] = {'conn': conn, 'last_used': time.time()}
            self.logger.info(f"SSH connection established to {hostname}")
            return conn
    async def cleanup_expired_connections(self):
        current_time = time.time()
        async with self.lock:
            expired = [h for h, info in self.connections.items()
                       if current_time - info['last_used'] > self.timeout_seconds]
            for hostname in expired:
                self.logger.info(f"Cleaning up expired SSH connection to {hostname}")
                self.connections[hostname]['conn'].close()
                del self.connections[hostname]
    async def cleanup_all_connections(self):
        async with self.lock:
            for conn_info in self.connections.values():
                try:
                    conn_info['conn'].close()
                except Exception:
                    pass
            self.connections.clear()
            self.logger.info("All SSH connections cleaned up")

class BotOfTheSpecter_WebsocketServer:
    def __init__(self, logger):
        # Initialize the WebSocket server.
        self.logger = logger
        self.script_dir = os.path.dirname(os.path.realpath(__file__)).replace("\\", "/")
        self.registered_clients = {}
        # Global listeners share this room. Key rooms are "key:" + the code so they are not session ids.
        self.global_room = "specter-global-listeners"
        self.last_timer_control_event = {}
        self.last_avatar_state = {}
        # Global listeners that receive events from all channels
        self.global_listeners = []
        # Track explicitly registered event names so wildcard handling doesn't duplicate
        self.explicit_event_handlers = set()
        self._pomo_active_dbs = {}
        self.pomo_ticker_task = None
        # Load admin code from environment variable
        self.admin_code = os.getenv("ADMIN_KEY")
        if not self.admin_code:
            self.logger.warning("ADMIN_KEY not set - global listeners will not be available")
        else:
            self.logger.info("Admin key loaded for global listener authentication")
        # Initialize SocketIO server FIRST so handlers can receive it via their constructors
        socketio_logger = logging.getLogger('socketio')
        engineio_logger = logging.getLogger('engineio')
        engineio_logger.setLevel(logging.WARNING)  # Only log warnings and errors from engineio
        # Initialize SocketIO server
        self.sio = socketio.AsyncServer(
            logger=socketio_logger, 
            engineio_logger=engineio_logger,
            cors_allowed_origins='*',
            ping_timeout=30,
            ping_interval=25
        )
        # Shared clients accessor used by all handlers
        get_clients = lambda: self.registered_clients
        # Initialize modular components
        self.ssh_manager = SSHConnectionManager(logger, timeout_minutes=2)
        self.security_manager = SecurityManager(logger)
        self.settings_manager = SettingsManager(logger)
        self.tts_handler = TTSHandler(logger, self.ssh_manager, sio=self.sio, get_clients=get_clients)
        self.event_handler = EventHandler(self.sio, logger, get_clients, self.broadcast_event_with_globals, self.get_code_by_sid, self.tts_handler)
        # OBS handler: dedicated OBS websocket event routing and state tracking
        self.obs_handler = ObsHandler(logger, get_clients, self.broadcast_event_with_globals, self.get_code_by_sid, sio=self.sio)
        self.donation_handler = DonationEventHandler(self.sio, logger, get_clients, self.broadcast_event_with_globals)
        self.music_handler = MusicHandler(
            sio=self.sio,
            logger=self.logger,
            get_clients=get_clients,
            save_settings=self.settings_manager.save_music_settings,
            load_settings=self.settings_manager.load_music_settings,
        )
        self.media_handler = MediaHandler(
            sio=self.sio,
            logger=self.logger,
            get_clients=get_clients,
            execute_query=self.execute_query,
            get_user_info=self.get_user_api_key_info,
        )
        # Initialize web application with security middleware
        self.app = web.Application(
            middlewares=[self.security_manager.ip_restriction_middleware],
            logger=self.logger
        )
        self.app.on_startup.append(self.on_startup)
        self.app.on_shutdown.append(self.on_shutdown)
        self.setup_routes()
        self.setup_event_handlers()
        self.sio.attach(self.app)
        self.loop = None

    def setup_routes(self):
        # Set up the routes for the web application.
        self._process_started_at = datetime.now(timezone.utc)
        self.app.add_routes([
            web.get("/", self.index),
            web.get("/health", self.health_http),
            web.get("/health/metrics", self.health_metrics_http),
            web.get("/notify", self.notify_http),
            web.get("/system-update", self.system_update_http),
            web.get("/heartbeat", self.heartbeat),
            web.get("/clients", self.list_clients),
            web.post("/admin/disconnect", self.admin_disconnect_client),
            web.get("/favicon.ico", self.favicon_redirect)
        ])

    def setup_event_handlers(self):
        # Set up the event handlers for the SocketIO server.
        event_handlers = [
            ("connect", self.connect),
            ("disconnect", self.disconnect),
            ("REGISTER", self.register),
            ("LIST_CLIENTS", self.list_clients_event),
            ("NOTIFY", self.event_handler.handle_generic_notify),
            ("DEATHS", self.event_handler.handle_deaths),
            ("WEATHER", self.event_handler.handle_weather),
            ("WEATHER_DATA", self.event_handler.handle_weather_data),
            ("TWITCH_FOLLOW", self.event_handler.handle_twitch_follow),
            ("TWITCH_CHEER", self.event_handler.handle_twitch_cheer),
            ("TWITCH_RAID", self.event_handler.handle_twitch_raid),
            ("TWITCH_SUB", self.event_handler.handle_twitch_sub),
            ("TWITCH_CHANNELPOINTS", self.event_handler.handle_twitch_channelpoints),
            ("WALKON", self.event_handler.handle_walkon),
            ("RAFFLE_WINNER", getattr(self.event_handler, "handle_raffle_winner", self.event_handler.handle_generic_notify)),
            ("TTS", self.tts),
            ("SOUND_ALERT", self.event_handler.handle_sound_alert),
            ("VIDEO_ALERT", self.event_handler.handle_video_alert),
            ("STORE", self.event_handler.handle_store),
            ("CUSTOM_COMMAND", self.event_handler.handle_custom_command),
            ("STREAM_ONLINE", self.event_handler.handle_stream_online),
            ("STREAM_OFFLINE", self.event_handler.handle_stream_offline),
            ("DISCORD_JOIN", self.event_handler.handle_discord_join),
            ("FOURTHWALL", self.handle_fourthwall_event),
            ("KOFI", self.handle_kofi_event),
            ("PATREON", self.handle_patreon_event),
            ("SYSTEM_UPDATE", self.event_handler.handle_system_update),
            ("SPECTER_TIMER_CONTROL", self.handle_specter_timer_control),
            ("SPECTER_TIMER_COMMAND", self.handle_specter_timer_command),
            ("SPECTER_SESSION_STATS", self.handle_specter_session_stats),
            ("SPECTER_TIMER_STATE", self.handle_specter_timer_state),
            ("SPECTER_TIMER_UPDATE", self.handle_specter_timer_update),
            ("SPECTER_SETTINGS_UPDATE", self.handle_specter_settings_update),
            ("SPECTER_PHASE", self.handle_specter_phase),
            ("SPECTER_TASKLIST_UPDATE", self.handle_specter_tasklist_update),
            ("SPECTER_TASKLIST", self.handle_specter_tasklist),
            ("SPECTER_STATS_REQUEST", self.handle_specter_stats_request),
            # Task system events
            ("TASK_CREATE",          self.handle_task_create),
            ("TASK_UPDATE",          self.handle_task_update),
            ("TASK_COMPLETE",        self.handle_task_complete),
            ("TASK_APPROVE",         self.handle_task_approve),
            ("TASK_REJECT",          self.handle_task_reject),
            ("TASK_DELETE",          self.handle_task_delete),
            ("TASK_REWARD_CONFIRM",  self.handle_task_reward_confirm),
            ("TASK_SETTINGS_UPDATE", self.handle_task_settings_update),
            ("PROJECT_UPDATE",       self.handle_project_update),
            ("USER_POMO_START",    self.handle_user_pomo_start),
            ("USER_POMO_CANCEL",   self.handle_user_pomo_cancel),
            ("USER_POMO_UPDATE",   self.handle_user_pomo_outbound),
            ("USER_POMO_PHASE",    self.handle_user_pomo_outbound),
            ("USER_POMO_COMPLETE", self.handle_user_pomo_outbound),
            # OBS events: FROM OBS TO Specter (incoming notifications from OBS)
            ("OBS_EVENT", self.obs_handler.handle_obs_event),
            ("OBS_EVENT_RECEIVED", self.obs_handler.handle_obs_event_received),
            # OBS commands: FROM Specter TO OBS (outgoing commands to control OBS)
            ("OBS_REQUEST", self.obs_handler.handle_obs_request),
            ("MUSIC_COMMAND", self.music_handler.music_command),
            ("MEDIA_COMMAND", self.media_handler.media_command),
            # Chat overlay relay
            ("CHAT_MESSAGE", self.handle_chat_message),
            # Chat moderation events (from bot, relayed to overlay)
            ("CHAT_CLEAR", self.handle_chat_clear),
            ("CHAT_MESSAGE_DELETE", self.handle_chat_message_delete),
            ("CLOSED_CAPTION",       self.handle_closed_caption),
            ("CLOSED_CAPTION_CLEAR", self.handle_closed_caption_clear),
            ("CLOSED_CAPTION_SETTINGS", self.handle_closed_caption_settings),
            ("AVATAR_STATE",         self.handle_avatar_state),
            ("AVATAR_STATE_REQUEST", self.handle_avatar_state_request),
            ("AVATAR_SETTINGS_UPDATE", self.handle_avatar_settings_update),
            ("NOTES_UPDATED",        self.handle_notes_updated),
            ("*", self.event)
        ]
        for event, handler in event_handlers:
            self.explicit_event_handlers.add(event)
            self.sio.on(event, handler)
        # Treat key wildcard-managed events as already handled
        self.explicit_event_handlers.update({"NOW_PLAYING", "MUSIC_SETTINGS"})

    async def _route_timer_event(self, event_name, sid, data):
        payload = data if isinstance(data, dict) else {}
        payload_repr = "<empty>"
        if payload:
            try:
                payload_repr = json.dumps(payload, default=str)
            except Exception:
                payload_repr = str(payload)
            if len(payload_repr) > 400:
                payload_repr = f"{payload_repr[:400]}..."
        if event_name == "SPECTER_TIMER_CONTROL":
            self.last_timer_control_event = {
                "sid": sid,
                "data": payload,
                "timestamp": time.time()
            }
        self.logger.info(f"{event_name} from [{sid}]: {payload_repr}")
        await self.broadcast_to_timer_clients_only(event_name, payload, source_sid=sid)

    async def handle_specter_timer_control(self, sid, data):
        await self._route_timer_event("SPECTER_TIMER_CONTROL", sid, data)

    async def handle_specter_timer_command(self, sid, data):
        await self._route_timer_event("SPECTER_TIMER_COMMAND", sid, data)

    async def handle_specter_session_stats(self, sid, data):
        await self._route_timer_event("SPECTER_SESSION_STATS", sid, data)

    async def handle_specter_timer_state(self, sid, data):
        await self._route_timer_event("SPECTER_TIMER_STATE", sid, data)

    async def handle_specter_timer_update(self, sid, data):
        await self._route_timer_event("SPECTER_TIMER_UPDATE", sid, data)

    async def handle_specter_settings_update(self, sid, data):
        await self._route_timer_event("SPECTER_SETTINGS_UPDATE", sid, data)

    async def handle_specter_phase(self, sid, data):
        await self._route_timer_event("SPECTER_PHASE", sid, data)

    async def handle_specter_tasklist_update(self, sid, data):
        await self._route_timer_event("SPECTER_TASKLIST_UPDATE", sid, data)

    async def handle_specter_tasklist(self, sid, data):
        await self._route_timer_event("SPECTER_TASKLIST", sid, data)

    async def handle_specter_stats_request(self, sid, data):
        await self._route_timer_event("SPECTER_STATS_REQUEST", sid, data)

    async def handle_chat_message(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        code = self.get_code_by_sid(sid)
        self.logger.info(f"CHAT_MESSAGE from [{sid}] (code: {code}): user={payload.get('username', '?')} msg={str(payload.get('message', ''))[:80]}")
        if not code:
            self.logger.warning(f"CHAT_MESSAGE from [{sid}]: could not resolve code, message dropped")
            return
        await self.broadcast_event_with_globals("CHAT_MESSAGE", payload, code=code, source_sid=sid)

    async def handle_chat_clear(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        code = self.get_code_by_sid(sid)
        self.logger.info(f"CHAT_CLEAR from [{sid}] (code: {code})")
        if not code:
            self.logger.warning(f"CHAT_CLEAR from [{sid}]: could not resolve code, event dropped")
            return
        await self.broadcast_event_with_globals("CHAT_CLEAR", payload, code=code, source_sid=sid)

    async def handle_chat_message_delete(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        code = self.get_code_by_sid(sid)
        self.logger.info(f"CHAT_MESSAGE_DELETE from [{sid}] (code: {code}): message_id={payload.get('message_id', '?')}")
        if not code:
            self.logger.warning(f"CHAT_MESSAGE_DELETE from [{sid}]: could not resolve code, event dropped")
            return
        await self.broadcast_event_with_globals("CHAT_MESSAGE_DELETE", payload, code=code, source_sid=sid)

    async def handle_closed_caption(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        code = self.get_code_by_sid(sid)
        if not code:
            self.logger.warning(f"CLOSED_CAPTION from [{sid}]: could not resolve code, dropped")
            return
        await self.broadcast_event_with_globals("CLOSED_CAPTION", payload, code=code, source_sid=sid)

    async def handle_closed_caption_clear(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        code = self.get_code_by_sid(sid)
        if not code:
            return
        await self.broadcast_event_with_globals("CLOSED_CAPTION_CLEAR", payload, code=code, source_sid=sid)

    async def handle_closed_caption_settings(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        code = self.get_code_by_sid(sid)
        if not code:
            self.logger.warning(f"CLOSED_CAPTION_SETTINGS from [{sid}]: could not resolve code, dropped")
            return
        await self.broadcast_event_with_globals("CLOSED_CAPTION_SETTINGS", payload, code=code, source_sid=sid)

    def _remember_avatar_state(self, code, payload):
        if not code or not isinstance(payload, dict):
            return
        state = payload.get('state', 'idle')
        if state not in ('idle', 'talking', 'loud'):
            state = 'idle'
        self.last_avatar_state[code] = {
            'code': code,
            'state': state,
            'expression': payload.get('expression', 'default'),
        }

    async def _emit_avatar_state_to_sid(self, sid, code):
        cached = self.last_avatar_state.get(code)
        if not cached:
            return
        payload = dict(cached)
        payload['channel_code'] = code
        await self.sio.emit('AVATAR_STATE', payload, to=sid)

    async def handle_avatar_state(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        code = self.get_code_by_sid(sid)
        if not code and isinstance(payload, dict):
            code = payload.get('code') or payload.get('channel_code')
        if not code:
            self.logger.warning(f"AVATAR_STATE from [{sid}]: could not resolve code, dropped")
            return
        state = payload.get('state', 'idle')
        self.logger.info(f"AVATAR_STATE from [{sid}] (code: {code}): state={state}")
        self._remember_avatar_state(code, payload)
        await self.broadcast_event_with_globals("AVATAR_STATE", payload, code=code, source_sid=sid)

    async def handle_avatar_state_request(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        code = self.get_code_by_sid(sid)
        if not code and isinstance(payload, dict):
            code = payload.get('code') or payload.get('channel_code')
        if not code:
            self.logger.warning(f"AVATAR_STATE_REQUEST from [{sid}]: could not resolve code, dropped")
            return
        await self._emit_avatar_state_to_sid(sid, code)
        await self.broadcast_event_with_globals("AVATAR_STATE_REQUEST", payload, code=code, source_sid=sid)

    async def handle_avatar_settings_update(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        code = self.get_code_by_sid(sid)
        if not code and isinstance(payload, dict):
            code = payload.get('code') or payload.get('channel_code')
        if not code:
            self.logger.warning(f"AVATAR_SETTINGS_UPDATE from [{sid}]: could not resolve code, dropped")
            return
        await self.broadcast_event_with_globals("AVATAR_SETTINGS_UPDATE", payload, code=code, source_sid=sid)

    @staticmethod
    def _parse_optional_int(value):
        if value is None or isinstance(value, bool):
            return None
        if isinstance(value, int):
            return value
        if isinstance(value, str):
            trimmed = value.strip()
            if not trimmed or trimmed.lower() in ("null", "none"):
                return None
            try:
                return int(trimmed)
            except ValueError:
                return None
        return None

    def _sanitize_notes_updated_payload(self, data):
        """Return a strictly metadata-only NOTES_UPDATED payload without note titles or contents."""
        raw = data if isinstance(data, dict) else {}
        raw_action = raw.get("action")
        action = raw_action.strip()[:64] if isinstance(raw_action, str) and raw_action.strip() else "updated"

        raw_source = raw.get("source")
        source = raw_source.strip()[:32] if isinstance(raw_source, str) and raw_source.strip() else None

        raw_ts = raw.get("timestamp")
        if isinstance(raw_ts, str) and raw_ts.strip():
            timestamp = raw_ts.strip()[:64]
        elif isinstance(raw_ts, (int, float)) and not isinstance(raw_ts, bool):
            timestamp = raw_ts
        else:
            timestamp = datetime.now(timezone.utc).isoformat()

        return {
            "action": action,
            "note_id": self._parse_optional_int(raw.get("note_id")),
            "folder_id": self._parse_optional_int(raw.get("folder_id")),
            "source": source,
            "timestamp": timestamp,
        }

    async def handle_notes_updated(self, sid, data):
        """Broadcast a metadata-only NOTES_UPDATED invalidation event for the resolved channel code."""
        payload = data if isinstance(data, dict) else {}
        code = self.get_code_by_sid(sid)
        if not code and isinstance(payload, dict):
            code = payload.get("code") or payload.get("channel_code")
        if isinstance(code, str):
            code = code.strip()
        if not code:
            self.logger.warning(f"NOTES_UPDATED from [{sid}]: could not resolve code, dropped")
            return
        sanitized_payload = self._sanitize_notes_updated_payload(payload)
        self.logger.info(
            f"NOTES_UPDATED from [{sid}]: action={sanitized_payload['action']} "
            f"note_id={sanitized_payload['note_id']} folder_id={sanitized_payload['folder_id']} "
            f"source={sanitized_payload['source']}"
        )
        await self.broadcast_event_with_globals("NOTES_UPDATED", sanitized_payload, code=code, source_sid=sid)

    async def handle_task_create(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        self.logger.info(f"TASK_CREATE from [{sid}]: {payload}")
        await self.broadcast_to_task_clients_only("TASK_CREATE", payload, source_sid=sid)

    async def handle_task_complete(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        self.logger.info(f"TASK_COMPLETE from [{sid}]: {payload}")
        # Broadcast completion to all task clients (dashboard + overlay)
        await self.broadcast_to_task_clients_only("TASK_COMPLETE", payload, source_sid=sid)
        # Determine whether approval is required (payload flag set by dashboard)
        require_approval = payload.get("require_approval", False)
        if not require_approval:
            # Fire reward trigger directly to bot
            await self.emit_task_reward_trigger(sid, payload)

    async def emit_task_reward_trigger(self, sid, payload):
        code = self.get_code_by_sid(sid)
        if not code and isinstance(payload, dict):
            code = payload.get('code') or payload.get('channel_code')
        if not code or code not in self.registered_clients:
            self.logger.warning(f"emit_task_reward_trigger: no code found for sid [{sid}]")
            return
        trigger_payload = {
            "channel_code": code,
            "user_id":      payload.get("user_id"),
            "user_name":    payload.get("user_name"),
            "task_id":      payload.get("task_id"),
            "points":       payload.get("reward_points", 0),
            "task_title":   payload.get("title", ""),
        }
        for client in self.registered_clients[code]:
            if client.get('channel', '').lower() not in ['dashboard', 'overlay']:
                # Send only to non-dashboard/non-overlay = bot
                await self.sio.emit("TASK_REWARD_TRIGGER", trigger_payload, to=client['sid'])
                self.logger.info(f"TASK_REWARD_TRIGGER sent to bot [{client['sid']}] for user {payload.get('user_name')}")

    async def handle_task_update(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        self.logger.info(f"TASK_UPDATE from [{sid}]: {payload}")
        await self.broadcast_to_task_clients_only("TASK_UPDATE", payload, source_sid=sid)

    async def handle_task_approve(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        self.logger.info(f"TASK_APPROVE from [{sid}]: {payload}")
        await self.broadcast_to_task_clients_only("TASK_APPROVE", payload, source_sid=sid)
        await self.emit_task_reward_trigger(sid, payload)

    async def handle_task_reject(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        self.logger.info(f"TASK_REJECT from [{sid}]: {payload}")
        await self.broadcast_to_task_clients_only("TASK_REJECT", payload, source_sid=sid)

    async def handle_task_delete(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        self.logger.info(f"TASK_DELETE from [{sid}]: {payload}")
        await self.broadcast_to_task_clients_only("TASK_DELETE", payload, source_sid=sid)

    async def handle_task_settings_update(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        self.logger.info(f"TASK_SETTINGS_UPDATE from [{sid}]: {payload}")
        await self.broadcast_to_task_clients_only("TASK_SETTINGS_UPDATE", payload, source_sid=sid)

    async def handle_task_reward_confirm(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        self.logger.info(f"TASK_REWARD_CONFIRM from [{sid}]: {payload}")
        await self.broadcast_to_task_clients_only("TASK_REWARD_CONFIRM", payload, source_sid=sid)

    async def handle_project_update(self, sid, data):
        payload = data if isinstance(data, dict) else {}
        self.logger.info(f"PROJECT_UPDATE from [{sid}]: {payload}")
        await self.broadcast_to_task_clients_only("PROJECT_UPDATE", payload, source_sid=sid)

    async def broadcast_to_task_clients_only(self, event_name, data, source_sid=None):
        count = 0
        effective_code = None
        if source_sid:
            effective_code = self.get_code_by_sid(source_sid)
        if not effective_code and data and isinstance(data, dict):
            effective_code = data.get('code') or data.get('channel_code')
        if not effective_code:
            self.logger.warning(f"broadcast_to_task_clients_only: No code found for event {event_name}")
            return 0
        if effective_code not in self.registered_clients:
            self.logger.warning(f"broadcast_to_task_clients_only: Code {effective_code} not found in registered_clients")
            return 0
        payload = dict(data) if isinstance(data, dict) else {}
        payload["channel_code"] = effective_code
        for client in self.registered_clients[effective_code]:
            if client['sid'] != source_sid:
                await self.sio.emit(event_name, payload, to=client['sid'])
                count += 1
        self.logger.info(f"broadcast_to_task_clients_only: Broadcasted {event_name} to {count} clients (code: {effective_code})")
        return count

    POMO_UPDATE_INTERVAL = 10  # seconds between USER_POMO_UPDATE countdown broadcasts

    def _coerce_pomo_int(self, value, default, lo, hi):
        try:
            n = int(value)
        except (TypeError, ValueError):
            return default
        if n < lo:
            return lo
        if n > hi:
            return hi
        return n

    async def handle_user_pomo_start(self, sid, data):
        # Bot owns user_timers writes + timer schedule. WS only fans out for overlays.
        payload = data if isinstance(data, dict) else {}
        code = self.get_code_by_sid(sid) or payload.get('code') or payload.get('channel_code')
        self.logger.info(f"USER_POMO_START broadcast from [{sid}] (code: {code})")
        if code and isinstance(payload, dict) and not payload.get('channel_code'):
            payload = {**payload, "channel_code": code}
        await self.broadcast_to_task_clients_only("USER_POMO_START", payload, source_sid=sid)

    async def handle_user_pomo_cancel(self, sid, data):
        # Bot owns cancel. WS only fans out for overlays.
        payload = data if isinstance(data, dict) else {}
        code = self.get_code_by_sid(sid) or payload.get('code') or payload.get('channel_code')
        self.logger.info(f"USER_POMO_CANCEL broadcast from [{sid}] (code: {code})")
        if code and isinstance(payload, dict) and not payload.get('channel_code'):
            payload = {**payload, "channel_code": code}
        await self.broadcast_to_task_clients_only("USER_POMO_CANCEL", payload, source_sid=sid)

    async def handle_user_pomo_outbound(self, sid, data):
        # UPDATE / PHASE / COMPLETE are bot→overlay only (via /notify). Ignore client emits.
        self.logger.debug(f"Ignoring inbound outbound-only pomo event from [{sid}]")

    async def _resolve_pomo_db(self, code):
        # Map a channel API key (code) to its per-user database name (username).
        if not code:
            return None
        try:
            info = await self.get_user_api_key_info(code)
            if info and info.get('username'):
                return info['username']
        except Exception as e:
            self.logger.error(f"_resolve_pomo_db: failed to resolve code: {e}")
        return None

    async def handle_user_pomo_start_http(self, code, data, source_sid=None):
        # Create (or replace) the chatter's active pomo. Server is the single writer.
        try:
            payload = data if isinstance(data, dict) else {}
            user_id = payload.get('user_id')
            user_name = payload.get('user_name') or 'unknown'
            label = payload.get('label') or None
            if isinstance(label, str):
                label = label.strip()[:255] or None
            if not user_id:
                self.logger.warning("USER_POMO_START: missing user_id, ignoring")
                return 0
            # Validate/clamp timings server-side too (defence in depth - never trust input).
            work_minutes = self._coerce_pomo_int(payload.get('work_minutes'), None, 1, 600)
            break_minutes = self._coerce_pomo_int(payload.get('break_minutes'), 0, 0, 120)
            total_cycles = self._coerce_pomo_int(payload.get('total_cycles'), 1, 1, 24)
            if work_minutes is None:
                self.logger.warning("USER_POMO_START: invalid work_minutes, ignoring")
                return 0
            db_name = await self._resolve_pomo_db(code)
            if not db_name:
                self.logger.warning(f"USER_POMO_START: could not resolve DB for code, ignoring")
                return 0
            # Single-active / replace-on-new (locked decision §8.4): cancel any existing
            # active pomo for this user_id, and mark its task as rejected.
            is_streamer = user_name.lower() == db_name.lower()
            task_table = 'streamer_tasks' if is_streamer else 'user_tasks'
            task_owner = 'streamer' if is_streamer else 'user'

            old_pomos = await self.execute_query(
                "SELECT task_id FROM user_timers WHERE user_id = %s AND status = 'active'",
                (str(user_id),), database_name=db_name
            )
            old_task_id = old_pomos[0].get('task_id') if old_pomos else None
            if old_task_id:
                await self.execute_query(
                    f"UPDATE {task_table} SET status = 'rejected' WHERE id = %s",
                    (old_task_id,), database_name=db_name
                )
                await self.broadcast_to_task_clients_only("TASK_DELETE", {
                    "channel_code": code, "id": old_task_id, "owner": task_owner
                }, source_sid=source_sid)

            # Insert the new timer task
            task_title = label if label else f"Timer ({work_minutes}m)"
            task_desc = f"Timer task: {work_minutes}m work / {break_minutes}m break, {total_cycles} cycle(s)"
            if is_streamer:
                await self.execute_query(
                    f"INSERT INTO {task_table} (title, description, category, status, approval_status, reward_points, project, backlog_position, user_id, user_name, task_type) "
                    "VALUES (%s, %s, 'Timer', 'active', 'auto', 0, NULL, NULL, %s, %s, 'timer')",
                    (task_title, task_desc, str(user_id), user_name),
                    database_name=db_name
                )
            else:
                await self.execute_query(
                    f"INSERT INTO {task_table} (user_id, user_name, title, description, category, status, approval_status, reward_points, backlog_position, project, task_type) "
                    "VALUES (%s, %s, %s, %s, 'Timer', 'active', 'auto', 0, NULL, NULL, 'timer')",
                    (str(user_id), user_name, task_title, task_desc),
                    database_name=db_name
                )
            
            res_id = await self.execute_query("SELECT LAST_INSERT_ID() as last_id", database_name=db_name)
            task_id = res_id[0].get('last_id') if res_id else None

            replaced = await self.execute_query(
                "UPDATE user_timers SET status = 'cancelled', current_phase = 'cancelled' "
                "WHERE user_id = %s AND status = 'active'",
                (str(user_id),), database_name=db_name
            )
            # Only when we actually cancelled a prior pomo, tell overlays the old badge is
            # gone (reason='replaced') before the new USER_POMO_START arrives.
            if replaced:
                await self.broadcast_to_task_clients_only("USER_POMO_CANCEL", {
                    "channel_code": code, "user_id": str(user_id), "user_name": user_name,
                    "reason": "replaced",
                }, source_sid=source_sid)
            # Insert the new pomo: phase_started_at = NOW(), phase_ends_at = NOW() + work.
            await self.execute_query(
                "INSERT INTO user_timers "
                "(user_id, user_name, label, work_minutes, break_minutes, total_cycles, "
                " current_cycle, current_phase, phase_started_at, phase_ends_at, status, task_id) "
                "VALUES (%s, %s, %s, %s, %s, %s, 1, 'work', NOW(), "
                " DATE_ADD(NOW(), INTERVAL %s MINUTE), 'active', %s)",
                (str(user_id), user_name, label, work_minutes, break_minutes, total_cycles, work_minutes, task_id),
                database_name=db_name
            )
            # Event-driven tracking: track BEFORE the read-back so a failed read can't
            # orphan the freshly-inserted pomo (a wrongly-added DB is harmlessly
            # untracked on the next tick).
            self._pomo_active_dbs[db_name] = code
            # Read back the freshly-created row so the broadcast carries real ids/timestamps.
            rows = await self.execute_query(
                "SELECT id, user_id, user_name, label, work_minutes, break_minutes, total_cycles, "
                "current_cycle, current_phase, "
                "DATE_FORMAT(phase_started_at, '%%Y-%%m-%%dT%%H:%%i:%%sZ') AS phase_started_at, "
                "DATE_FORMAT(phase_ends_at, '%%Y-%%m-%%dT%%H:%%i:%%sZ') AS phase_ends_at, "
                "TIMESTAMPDIFF(SECOND, NOW(), phase_ends_at) AS remaining_seconds, status "
                "FROM user_timers WHERE user_id = %s AND status = 'active' ORDER BY id DESC LIMIT 1",
                (str(user_id),), database_name=db_name
            )
            row = rows[0] if rows else None
            if not row:
                self.logger.error("USER_POMO_START: row not found after insert")
                return 0
            event_payload = self._pomo_row_to_payload(row, code)
            count = await self.broadcast_to_task_clients_only("USER_POMO_START", event_payload, source_sid=source_sid)
            if task_id:
                await self.broadcast_to_task_clients_only("TASK_CREATE", {
                    "channel_code": code,
                    "owner": task_owner,
                    "task": {
                        "id": task_id,
                        "user_id": str(user_id),
                        "user_name": user_name,
                        "title": task_title,
                        "description": task_desc,
                        "category": "Timer",
                        "status": "active",
                        "approval_status": "auto",
                        "reward_points": 0,
                        "backlog_position": None,
                        "project": None,
                        "task_type": "timer",
                        "owner": task_owner
                    }
                }, source_sid=source_sid)
            self.logger.info(f"USER_POMO_START: created pomo {row.get('id')} for user {user_name} in DB {db_name}")
            return count
        except Exception as e:
            self.logger.error(f"handle_user_pomo_start_http error: {e}")
            return 0

    async def handle_user_pomo_cancel_http(self, code, data, source_sid=None):
        try:
            payload = data if isinstance(data, dict) else {}
            user_id = payload.get('user_id')
            user_name = payload.get('user_name') or 'unknown'
            if not user_id:
                self.logger.warning("USER_POMO_CANCEL: missing user_id, ignoring")
                return 0
            db_name = await self._resolve_pomo_db(code)
            if not db_name:
                self.logger.warning("USER_POMO_CANCEL: could not resolve DB for code, ignoring")
                return 0

            is_streamer = user_name.lower() == db_name.lower()
            task_table = 'streamer_tasks' if is_streamer else 'user_tasks'
            task_owner = 'streamer' if is_streamer else 'user'

            old_pomos = await self.execute_query(
                "SELECT task_id FROM user_timers WHERE user_id = %s AND status = 'active'",
                (str(user_id),), database_name=db_name
            )
            old_task_id = old_pomos[0].get('task_id') if old_pomos else None

            await self.execute_query(
                "UPDATE user_timers SET status = 'cancelled', current_phase = 'cancelled' "
                "WHERE user_id = %s AND status = 'active'",
                (str(user_id),), database_name=db_name
            )
            if old_task_id:
                await self.execute_query(
                    f"UPDATE {task_table} SET status = 'rejected' WHERE id = %s",
                    (old_task_id,), database_name=db_name
                )
                await self.broadcast_to_task_clients_only("TASK_DELETE", {
                    "channel_code": code,
                    "id": old_task_id,
                    "user_id": str(user_id),
                    "user_name": user_name,
                    "owner": task_owner
                }, source_sid=source_sid)

            count = await self.broadcast_to_task_clients_only("USER_POMO_CANCEL", {
                "channel_code": code, "user_id": str(user_id), "user_name": user_name,
                "reason": "cancelled",
            }, source_sid=source_sid)
            self.logger.info(f"USER_POMO_CANCEL: cancelled pomo(s) for user {user_name} in DB {db_name}")
            return count
        except Exception as e:
            self.logger.error(f"handle_user_pomo_cancel_http error: {e}")
            return 0

    def _pomo_row_to_payload(self, row, code):
        # Normalise a user_timers row dict into the wire payload consumed by the overlay.
        remaining = row.get('remaining_seconds')
        try:
            remaining = max(0, int(remaining)) if remaining is not None else 0
        except (TypeError, ValueError):
            remaining = 0
        return {
            "channel_code": code,
            "id": row.get('id'),
            "user_id": str(row.get('user_id')) if row.get('user_id') is not None else None,
            "user_name": row.get('user_name'),
            "label": row.get('label'),
            "work_minutes": int(row.get('work_minutes') or 0),
            "break_minutes": int(row.get('break_minutes') or 0),
            "total_cycles": int(row.get('total_cycles') or 1),
            "current_cycle": int(row.get('current_cycle') or 1),
            "current_phase": row.get('current_phase') or 'work',
            "phase_started_at": row.get('phase_started_at'),
            "phase_ends_at": row.get('phase_ends_at'),
            "remaining_seconds": remaining,
            "status": row.get('status') or 'active',
        }

    async def scan_active_pomo_dbs(self):
        # One-time startup recovery: find tenants with a running pomo so the ticker
        # can resume them after a restart. Steady-state tracking is event-driven -
        # USER_POMO_START adds a DB, a tick that finds no active pomos removes it -
        # so the ticker never polls every user database.
        try:
            rows = await self.execute_query(
                "SELECT username, api_key FROM users WHERE username IS NOT NULL AND api_key IS NOT NULL",
                database_name='website'
            )
            if not rows:
                self.logger.warning("scan_active_pomo_dbs: users query returned no rows")
                return
            found = 0
            for r in rows:
                username = r.get('username')
                api_key = r.get('api_key')
                if not username or not api_key:
                    continue
                active = await self.execute_query(
                    "SELECT COUNT(*) AS cnt FROM user_timers WHERE status = 'active'",
                    database_name=username
                )
                if active and int(active[0].get('cnt') or 0) > 0:
                    self._pomo_active_dbs[username] = api_key
                    found += 1
            self.logger.info(f"scan_active_pomo_dbs: resuming pomo ticking for {found} database(s)")
        except Exception as e:
            self.logger.error(f"scan_active_pomo_dbs error: {e}")

    async def _advance_pomo_row(self, db_name, code, row):
        pomo_id = row.get('id')
        work_minutes = int(row.get('work_minutes') or 0)
        break_minutes = int(row.get('break_minutes') or 0)
        total_cycles = int(row.get('total_cycles') or 1)
        current_cycle = int(row.get('current_cycle') or 1)
        current_phase = row.get('current_phase') or 'work'
        guard = 0  # safety bound against any pathological 0-length loop
        while guard < 10000:
            guard += 1
            if current_phase == 'work':
                if current_cycle >= total_cycles:
                    await self.execute_query(
                        "UPDATE user_timers SET status = 'completed', current_phase = 'completed' "
                        "WHERE id = %s",
                        (pomo_id,), database_name=db_name
                    )
                    await self._emit_pomo_event("USER_POMO_COMPLETE", db_name, code, pomo_id)
                    return
                elif break_minutes > 0:
                    current_phase = 'break'
                    await self.execute_query(
                        "UPDATE user_timers SET current_phase = 'break', phase_started_at = phase_ends_at, "
                        "phase_ends_at = DATE_ADD(phase_ends_at, INTERVAL %s MINUTE) WHERE id = %s",
                        (break_minutes, pomo_id), database_name=db_name
                    )
                else:
                    current_cycle += 1
                    current_phase = 'work'
                    await self.execute_query(
                        "UPDATE user_timers SET current_cycle = current_cycle + 1, current_phase = 'work', "
                        "phase_started_at = phase_ends_at, "
                        "phase_ends_at = DATE_ADD(phase_ends_at, INTERVAL %s MINUTE) WHERE id = %s",
                        (work_minutes, pomo_id), database_name=db_name
                    )
                await self._emit_pomo_event("USER_POMO_PHASE", db_name, code, pomo_id)
            else:  # current_phase == 'break' ending -> next work cycle
                current_cycle += 1
                current_phase = 'work'
                await self.execute_query(
                    "UPDATE user_timers SET current_cycle = current_cycle + 1, current_phase = 'work', "
                    "phase_started_at = phase_ends_at, "
                    "phase_ends_at = DATE_ADD(phase_ends_at, INTERVAL %s MINUTE) WHERE id = %s",
                    (work_minutes, pomo_id), database_name=db_name
                )
                await self._emit_pomo_event("USER_POMO_PHASE", db_name, code, pomo_id)
            # Re-check: is the (now advanced) phase still expired? If so, loop (catch-up).
            check = await self.execute_query(
                "SELECT (phase_ends_at <= NOW()) AS expired FROM user_timers WHERE id = %s",
                (pomo_id,), database_name=db_name
            )
            if not check or not check[0].get('expired'):
                return

    async def _emit_pomo_event(self, event_name, db_name, code, pomo_id):
        try:
            rows = await self.execute_query(
                "SELECT id, user_id, user_name, label, work_minutes, break_minutes, total_cycles, "
                "current_cycle, current_phase, task_id, "
                "DATE_FORMAT(phase_started_at, '%%Y-%%m-%%dT%%H:%%i:%%sZ') AS phase_started_at, "
                "DATE_FORMAT(phase_ends_at, '%%Y-%%m-%%dT%%H:%%i:%%sZ') AS phase_ends_at, "
                "TIMESTAMPDIFF(SECOND, NOW(), phase_ends_at) AS remaining_seconds, status "
                "FROM user_timers WHERE id = %s LIMIT 1",
                (pomo_id,), database_name=db_name
            )
            if not rows:
                return
            pomo_row = rows[0]
            payload = self._pomo_row_to_payload(pomo_row, code)
            await self.broadcast_to_task_clients_only(event_name, payload)

            if event_name == "USER_POMO_COMPLETE":
                task_id = pomo_row.get('task_id')
                user_id = pomo_row.get('user_id')
                user_name = pomo_row.get('user_name') or 'unknown'
                if task_id:
                    is_streamer = user_name.lower() == db_name.lower()
                    task_table = 'streamer_tasks' if is_streamer else 'user_tasks'
                    task_owner = 'streamer' if is_streamer else 'user'
                    await self.execute_query(
                        f"UPDATE {task_table} SET status = 'completed', completed_at = NOW() WHERE id = %s",
                        (task_id,), database_name=db_name
                    )
                    await self.broadcast_to_task_clients_only("TASK_COMPLETE", {
                        "channel_code": code,
                        "id": task_id,
                        "user_id": str(user_id),
                        "user_name": user_name,
                        "status": "completed",
                        "project": None,
                        "owner": task_owner
                    })
        except Exception as e:
            self.logger.error(f"_emit_pomo_event({event_name}) error for pomo {pomo_id} in {db_name}: {e}")

    async def _process_pomo_db(self, db_name, code, do_update):
        # Returns True while this DB still has an active pomo; False tells the ticker
        # to stop tracking it (the next USER_POMO_START re-adds it).
        actives = await self.execute_query(
            "SELECT id, user_id, user_name, label, work_minutes, break_minutes, total_cycles, "
            "current_cycle, current_phase, "
            "DATE_FORMAT(phase_started_at, '%%Y-%%m-%%dT%%H:%%i:%%sZ') AS phase_started_at, "
            "DATE_FORMAT(phase_ends_at, '%%Y-%%m-%%dT%%H:%%i:%%sZ') AS phase_ends_at, "
            "TIMESTAMPDIFF(SECOND, NOW(), phase_ends_at) AS remaining_seconds, "
            "(phase_ends_at <= NOW()) AS expired, status "
            "FROM user_timers WHERE status = 'active'",
            (), database_name=db_name
        )
        if actives is None:
            # Query FAILED (transient MySQL outage, DB restart) - keep the DB tracked
            # and just skip this tick, otherwise a one-second blip would freeze every
            # running pomo until its owner manually restarts it. A DB with a missing
            # user_timers table can never enter the set (USER_POMO_START and the
            # startup scan both require the table), so this can't reintroduce the
            # per-second error spam.
            return True
        if not actives:
            return False
        expired_rows = [r for r in actives if r.get('expired')]
        for row in expired_rows:
            await self._advance_pomo_row(db_name, code, row)
        if do_update:
            fresh = actives
            if expired_rows:
                # Phases just advanced - re-read so UPDATE broadcasts carry new state.
                fresh = await self.execute_query(
                    "SELECT id, user_id, user_name, label, work_minutes, break_minutes, total_cycles, "
                    "current_cycle, current_phase, "
                    "DATE_FORMAT(phase_started_at, '%%Y-%%m-%%dT%%H:%%i:%%sZ') AS phase_started_at, "
                    "DATE_FORMAT(phase_ends_at, '%%Y-%%m-%%dT%%H:%%i:%%sZ') AS phase_ends_at, "
                    "TIMESTAMPDIFF(SECOND, NOW(), phase_ends_at) AS remaining_seconds, status "
                    "FROM user_timers WHERE status = 'active'",
                    (), database_name=db_name
                )
            for row in (fresh or []):
                payload = self._pomo_row_to_payload(row, code)
                await self.broadcast_to_task_clients_only("USER_POMO_UPDATE", payload)
        return True

    async def start_pomo_ticker_task(self):
        # Launch the once-per-second pomo ticker. Initialises the active-DB set with a
        # one-time recovery scan, then loops. The set only ever contains tenants with
        # a running pomo. Stored as self.pomo_ticker_task so on_shutdown can cancel it.
        if not hasattr(self, '_pomo_active_dbs'):
            self._pomo_active_dbs = {}
        await self.scan_active_pomo_dbs()

        async def pomo_ticker():
            last_global_update = time.time()
            while True:
                try:
                    await asyncio.sleep(1)
                    now = time.time()
                    # Decide whether this tick should also emit periodic UPDATE broadcasts.
                    do_update = (now - last_global_update) >= self.POMO_UPDATE_INTERVAL
                    if do_update:
                        last_global_update = now
                    # Iterate a snapshot so a concurrent USER_POMO_START can't mutate mid-loop.
                    for db_name, code in list(self._pomo_active_dbs.items()):
                        try:
                            still_active = await self._process_pomo_db(db_name, code, do_update)
                            if not still_active:
                                self._pomo_active_dbs.pop(db_name, None)
                                self.logger.info(f"pomo_ticker: no active pomos in {db_name}, untracking")
                        except Exception as e:
                            # Multi-tenant isolation: log and continue past a bad tenant.
                            self.logger.error(f"pomo_ticker: error processing DB {db_name}: {e}")
                except asyncio.CancelledError:
                    break
                except Exception as e:
                    self.logger.error(f"Error in pomo ticker: {e}")
        self.pomo_ticker_task = asyncio.create_task(pomo_ticker())
        self.logger.info("Pomo ticker task started")

    async def event(self, event, sid, data=None):
        # Catch-all ("*") handler for SocketIO: python-socketio calls it as (event, sid, data).
        # The order matters - with sid and event swapped, NOW_PLAYING and MUSIC_SETTINGS were never relayed.
        self.logger.debug(f"Event {event} from SID [{sid}]: {data}")
        # Timer-specific events - route only to Dashboard and Overlay timer clients
        timer_events = [
            "SPECTER_TIMER_CONTROL",
            "SPECTER_TIMER_COMMAND",
            "SPECTER_SESSION_STATS",
            "SPECTER_TIMER_STATE",
            "SPECTER_TIMER_UPDATE",
            "SPECTER_SETTINGS_UPDATE",
            "SPECTER_PHASE",
            "SPECTER_TASKLIST_UPDATE",
            "SPECTER_TASKLIST",
            "SPECTER_STATS_REQUEST"
        ]
        if event in timer_events and event not in self.explicit_event_handlers:
            payload_repr = "<empty>"
            if data:
                try:
                    payload_repr = json.dumps(data, default=str)
                except Exception:
                    payload_repr = str(data)
                if len(payload_repr) > 400:
                    payload_repr = f"{payload_repr[:400]}..."
            if event == "SPECTER_TIMER_CONTROL":
                self.last_timer_control_event = {
                    "sid": sid,
                    "data": data,
                    "timestamp": time.time()
                }
            self.logger.info(f"{event} from [{sid}]: {payload_repr}")
            await self.broadcast_to_timer_clients_only(event, data, source_sid=sid)
            return
        # Relay NOW_PLAYING and MUSIC_SETTINGS to all clients with same code
        if event in ("NOW_PLAYING", "MUSIC_SETTINGS"):
            code = None
            for c, clients in self.registered_clients.items():
                for client in clients:
                    if client['sid'] == sid:
                        code = c
                        break
                if code:
                    break
            if code:
                await self.sio.emit(event, data, to=self._key_room(code), skip_sid=sid)
                self.logger.info(f"Relayed {event} from SID [{sid}] to other clients on this key")
            # Save settings if MUSIC_SETTINGS event received
            if event == "MUSIC_SETTINGS" and code:
                self.settings_manager.save_music_settings(code, data)
                self.logger.info(f"Saved MUSIC_SETTINGS from event for code {code}")
        elif event and event not in self.explicit_event_handlers:
            await self.broadcast_event_with_globals(event, data or {}, source_sid=sid)

    async def connect(self, sid, environ, auth):
        # Handle the connect event for SocketIO.
        self.logger.info(f"Connect event: {sid}")
        self.logger.debug(environ)
        await self.sio.emit("WELCOME", {"message": "Please register your code"}, to=sid)

    async def disconnect(self, sid):
        # Handle the disconnect event for SocketIO.
        self.logger.info(f"Disconnect event: {sid}")
        # Check if it's a global listener
        global_listener_removed = False
        for listener in list(self.global_listeners):
            if listener['sid'] == sid:
                self.global_listeners.remove(listener)
                self.logger.info(f"Removed global listener [{sid}] - {listener['name']}")
                global_listener_removed = True
                break
        # If not a global listener, check regular clients
        if not global_listener_removed:
            # Iterate through all registered clients and remove the disconnected SID
            for code, clients in list(self.registered_clients.items()):
                for client in list(clients):
                    if client['sid'] == sid:
                        clients.remove(client)
                        self.logger.info(f"Unregistered SID [{sid}] from code [{code}]")
                        if not clients:
                            del self.registered_clients[code]
                            self.logger.info(f"No more clients for code [{code}]. Removed code from registered clients.")
                        break
                else:
                    continue
                break
            else:
                self.logger.info(f"SID [{sid}] not found in registered clients.")

    def _key_room(self, code):
        # Room id is the registration code, prefixed so it is not a session id.
        return "key:" + str(code)

    async def _join_key_room(self, sid, code):
        await self.sio.leave_room(sid, self.global_room)
        await self.sio.enter_room(sid, self._key_room(code))

    async def _join_global_room(self, sid, code=None):
        if code:
            await self.sio.leave_room(sid, self._key_room(code))
        await self.sio.enter_room(sid, self.global_room)

    async def _note_key_type(self, code, admin_info, legacy_env):
        # Admin row or the env break-glass key. Otherwise a users.api_key, or an unknown code.
        if legacy_env or admin_info.get("service"):
            service = admin_info.get("service") or ("env" if legacy_env else None)
            return "admin", service
        if code and await self.verify_user_key(code):
            return "user", None
        return "unknown", None

    def _success_body(self, message, **fields):
        payload = {"message": message}
        for key, value in fields.items():
            if value is not None:
                payload[key] = value
        return payload

    async def register(self, sid, data):
        # Handle the register event for SocketIO.
        code = data.get("code")
        channel = str(data.get("channel", "Unknown-Channel"))
        sid_name = data.get("name", f"Unnamed-{sid}")
        is_global_listener = data.get("global_listener", False)
        legacy_env = bool(self.admin_code and code and code == self.admin_code)
        admin_info = await self.verify_admin_key(code) if code else self._admin_key_denied()
        code_label = admin_info.get("service") or ("env" if legacy_env else ("set" if code else "missing"))
        self.logger.info(f"Register event received from SID {sid} code={code_label} channel={channel!r} name={sid_name!r} global_listener={is_global_listener}")
        name = f"{channel} - {sid_name}"
        # Admin keys need the websocket mark. The env ADMIN_KEY stays a break-glass global listener.
        if admin_info.get("service") and not admin_info.get("legacy") and not admin_info.get("websocket_access") and not legacy_env:
            self.logger.warning(f"WebSocket registration denied for SID [{sid}] service={admin_info.get('service')!r} — websocket access is off")
            await self.sio.emit("SUCCESS", {"message": "Not registered, no WebSocket Access", "key_type": "admin", "service": admin_info.get("service")}, to=sid)
            await self.sio.disconnect(sid)
            return
        key_type, key_service = await self._note_key_type(code, admin_info, legacy_env)
        # Handle global listener registration
        if is_global_listener:
            allowed = legacy_env
            if admin_info.get("legacy"):
                allowed = allowed or (admin_info.get("valid") and admin_info.get("is_super_admin"))
            else:
                allowed = allowed or bool(admin_info.get("websocket_global"))
            if not allowed:
                self.logger.warning(f"Global listener registration denied for SID [{sid}] service={code_label!r}")
                await self.sio.emit("ERROR", {"message": "Global WebSocket access is not enabled for this key"}, to=sid)
                return
            if admin_info.get("service"):
                self.logger.info(f"Global listener authenticated with admin key service={admin_info.get('service')!r}")
            elif legacy_env:
                self.logger.info("Global listener authenticated with environment admin key (legacy)")
            # Disconnect other global listeners with same name; same-SID re-REGISTER is idempotent (no self-disconnect)
            for listener in list(self.global_listeners):
                if listener['name'] == name:
                    old_sid = listener['sid']
                    if old_sid == sid:
                        listener["key_type"] = key_type
                        listener["service"] = key_service
                        await self._join_global_room(sid, code)
                        self.logger.info(f"Global listener [{sid}] name [{name}] already registered — re-confirming SUCCESS key_type={key_type} service={key_service or '-'}")
                        await self.sio.emit("SUCCESS", self._success_body("Global listener registration successful", name=name, admin_authenticated=True, key_type=key_type, service=key_service), to=sid)
                        return
                    self.logger.info(f"Disconnecting old global listener [{old_sid}] for name [{name}] before registering new session [{sid}]")
                    await self.sio.emit("ERROR", {"message": f"Disconnected: Duplicate global listener for name {name}"}, to=old_sid)
                    await self.sio.disconnect(old_sid)
                    break
            # Register the new global listener
            listener_data = {"sid": sid, "name": name, "admin_authenticated": True, "key_type": key_type, "service": key_service}
            await self._join_global_room(sid, code)
            self.global_listeners.append(listener_data)
            self.logger.info(f"Global listener [{sid}] with name [{name}] registered key_type={key_type} service={key_service or '-'}")
            await self.sio.emit("SUCCESS", self._success_body("Global listener registration successful", name=name, admin_authenticated=True, key_type=key_type, service=key_service), to=sid)
            self.logger.info(f"Total global listeners: {len(self.global_listeners)}")
        elif code:
            # Handle regular client registration
            # Env break-glass key or a super-admin row marked for websocket access
            is_admin = legacy_env or bool(admin_info.get("valid") and admin_info.get("is_super_admin") and (admin_info.get("legacy") or admin_info.get("websocket_access")))
            # Disconnect other clients with same name; same-SID re-REGISTER is idempotent (connect+WELCOME must not self-disconnect)
            for client in list(self.registered_clients.get(code, [])):
                if client['name'] == name:
                    old_sid = client['sid']
                    if old_sid == sid:
                        client['is_admin'] = is_admin
                        client['channel'] = channel
                        client['key_type'] = key_type
                        client['service'] = key_service
                        await self._join_key_room(sid, code)
                        self.logger.info(f"Client [{sid}] name [{name}] already registered — re-confirming SUCCESS key_type={key_type} service={key_service or '-'}")
                        if is_admin:
                            await self.sio.emit("SUCCESS", self._success_body("Admin registration successful", code=code, name=name, admin_authenticated=True, key_type=key_type, service=key_service), to=sid)
                        else:
                            await self.sio.emit("SUCCESS", self._success_body("Registration successful", code=code, name=name, key_type=key_type, service=key_service), to=sid)
                        if channel.lower() == 'overlay' and 'avatar' in sid_name.lower():
                            await self._emit_avatar_state_to_sid(sid, code)
                        return
                    self.logger.info(f"Disconnecting old session [{old_sid}] for name [{name}] before registering new session [{sid}]")
                    await self.sio.emit("ERROR", {"message": f"Disconnected: Duplicate session for name {name}"}, to=old_sid)
                    await self.sio.disconnect(old_sid)
                    break
            # disconnect handler may have removed the code key; ensure it exists
            if code not in self.registered_clients:
                self.registered_clients[code] = []
            client_data = {"sid": sid, "name": name, "is_admin": is_admin, "channel": channel, "key_type": key_type, "service": key_service}
            await self._join_key_room(sid, code)
            if code not in self.registered_clients:
                self.registered_clients[code] = []
            self.registered_clients[code].append(client_data)
            if is_admin:
                self.logger.info(f"Admin client [{sid}] with name [{name}] registered key_type={key_type} service={key_service or '-'}")
                await self.sio.emit("SUCCESS", self._success_body("Admin registration successful", code=code, name=name, admin_authenticated=True, key_type=key_type, service=key_service), to=sid)
            else:
                self.logger.info(f"Client [{sid}] with name [{name}] registered key_type={key_type} service={key_service or '-'}")
                await self.sio.emit("SUCCESS", self._success_body("Registration successful", code=code, name=name, key_type=key_type, service=key_service), to=sid)
            if channel.lower() == 'overlay' and 'avatar' in sid_name.lower():
                await self._emit_avatar_state_to_sid(sid, code)
            self.logger.info(f"Registered clients on this key: {len(self.registered_clients[code])} key_type={key_type}")
        else:
            self.logger.warning("Code not provided and not a global listener during registration")
            await self.sio.emit("ERROR", {"message": "Registration failed: code missing and not global listener"}, to=sid)

    async def index(self, request):
        # Operator docs for the host control API (Caddy path /control/* → 8093)
        raise web.HTTPFound(location="/control/docs")
    
    async def favicon_redirect(self, request):
        # Redirect favicon.ico requests to the actual favicon.ico file
        raise web.HTTPFound(location="https://cdn.botofthespecter.com/favicon.ico")
    
    async def heartbeat(self, request):
        if request.method == 'OPTIONS':
            response = web.Response(status=204)
        else:
            response = web.json_response({"status": "OK"})
        response.headers['Access-Control-Allow-Origin'] = '*'
        response.headers['Access-Control-Allow-Methods'] = 'GET, OPTIONS'
        response.headers['Access-Control-Allow-Headers'] = 'Content-Type'
        return response

    async def health_http(self, request):
        # Liveness + uptime for public API /system/uptime
        started = getattr(self, "_process_started_at", None) or datetime.now(timezone.utc)
        now = datetime.now(timezone.utc)
        uptime_seconds = max(0, int((now - started).total_seconds()))
        return web.json_response({
            "ok": True,
            "service": "websocket",
            "started_at": started.strftime("%Y-%m-%d %H:%M:%S"),
            "started_at_utc": started.isoformat(),
            "uptime_seconds": uptime_seconds,
        })

    async def health_metrics_http(self, request):
        # Live host metrics for the public status page (replaces stale system_metrics DB).
        try:
            from host_metrics import collect_host_metrics
            payload = collect_host_metrics(
                os.getenv("METRICS_SERVER_NAME", "websocket"),
                service="websocket",
            )
        except Exception as e:
            payload = {
                "ok": False,
                "error": str(e),
                "server_name": "websocket",
                "service": "websocket",
            }
        response = web.json_response(payload)
        response.headers['Access-Control-Allow-Origin'] = '*'
        response.headers['Access-Control-Allow-Methods'] = 'GET, OPTIONS'
        response.headers['Access-Control-Allow-Headers'] = 'Content-Type'
        return response

    async def list_clients(self, request):
        # List the registered clients and global listeners.
        output = {
            "clients": self.registered_clients,
            "global_listeners": [
                {"sid": l["sid"], "name": l["name"], "admin_authenticated": l.get("admin_authenticated", False), "key_type": l.get("key_type") or "admin", "service": l.get("service")}
                for l in self.global_listeners
            ]
        }
        return web.json_response(output)

    async def list_clients_event(self, sid):
        # Handle the LIST_CLIENTS event for SocketIO.
        self.logger.info(f"LIST_CLIENTS event from SID [{sid}]")
        output = {
            "clients": self.registered_clients,
            "global_listeners": [
                {"sid": l["sid"], "name": l["name"], "admin_authenticated": l.get("admin_authenticated", False), "key_type": l.get("key_type") or "admin", "service": l.get("service")}
                for l in self.global_listeners
            ]
        }
        await self.sio.emit("LIST_CLIENTS", output, to=sid)

    async def _emit_registered_only(self, event_name, data, code):
        # Channel-scoped admin key: clients registered under this code only. Strip the key.
        if not code or code not in self.registered_clients:
            return 0
        payload = dict(data) if isinstance(data, dict) else {}
        payload.pop("code", None)
        payload["channel_code"] = code
        await self.sio.emit(event_name, payload, to=self._key_room(code))
        return len(self.registered_clients[code])

    async def broadcast_event_with_globals(self, event_name, data, code=None, source_sid=None):
        count = 0
        effective_code = code
        if not effective_code:
            if source_sid:
                effective_code = self.get_code_by_sid(source_sid)
            if not effective_code and data and isinstance(data, dict):
                effective_code = data.get('code') or data.get('channel_code')
        targeted_clients = self.registered_clients.get(effective_code, []) if effective_code else []
        # DEBUG LOGGING FOR SPECTER EVENTS
        if event_name.startswith("SPECTER_"):
            client_names = [client.get('name', '<unnamed>') for client in targeted_clients]
            kind = targeted_clients[0].get('key_type') if targeted_clients else None
            self.logger.info(f"debug_broadcast: event={event_name}, key_type={kind}, source_sid={source_sid}")
            self.logger.info(f"debug_broadcast: found {len(targeted_clients)} targeted clients: {client_names}")
        # Everyone registered under this key is in its Socket.IO room.
        if effective_code and targeted_clients:
            await self.sio.emit(event_name, {**data, "channel_code": effective_code}, to=self._key_room(effective_code))
            count += len(targeted_clients)
        elif event_name.startswith("SPECTER_"):
            self.logger.warning(f"debug_broadcast: no registered clients for {event_name}")
        channel_code_for_globals = effective_code or "unknown"
        if self.global_listeners:
            await self.sio.emit(event_name, {**data, "channel_code": channel_code_for_globals}, to=self.global_room)
            count += len(self.global_listeners)
        if data:
            try:
                payload_repr = json.dumps(data, default=str)
            except Exception:
                payload_repr = str(data)
            payload_snippet = payload_repr if len(payload_repr) <= 400 else f"{payload_repr[:400]}..."
            source_info = f" source_sid={source_sid}" if source_sid else ""
            self.logger.info(f"Payload for {event_name}:{source_info} {payload_snippet}")
        self.logger.info(f"Broadcasted {event_name} to {count} clients")
        return count

    async def broadcast_to_timer_clients_only(self, event_name, data, source_sid=None):
        count = 0
        effective_code = None
        if source_sid:
            effective_code = self.get_code_by_sid(source_sid)
        if not effective_code and data and isinstance(data, dict):
            effective_code = data.get('code') or data.get('channel_code')
        if not effective_code:
            self.logger.warning(f"broadcast_to_timer_clients_only: No code found for event {event_name}")
            return 0
        if effective_code not in self.registered_clients:
            self.logger.warning(f"broadcast_to_timer_clients_only: Code {effective_code} not found in registered_clients")
            return 0
        timer_clients = []
        for client in self.registered_clients[effective_code]:
            channel = client.get('channel', '').lower()
            name = client.get('name', '').lower()
            if channel in ['dashboard', 'overlay'] and 'timer' in name:
                timer_clients.append(client)
        self.logger.info(f"broadcast_to_timer_clients_only: Routing {event_name} to {len(timer_clients)} timer clients (code: {effective_code})")
        for client in timer_clients:
            self.logger.info(f"Emitting {event_name} to {client['sid']} (name: {client.get('name')})")
            payload = dict(data) if isinstance(data, dict) else {}
            payload["channel_code"] = effective_code
            await self.sio.emit(event_name, payload, to=client['sid'])
            count += 1
        if data:
            try:
                payload_repr = json.dumps(data, default=str)
            except Exception:
                payload_repr = str(data)
            payload_snippet = payload_repr if len(payload_repr) <= 400 else f"{payload_repr[:400]}..."
            source_info = f" source_sid={source_sid}" if source_sid else ""
            self.logger.info(f"Payload for {event_name}:{source_info} {payload_snippet}")
        self.logger.info(f"Broadcasted {event_name} to {count} timer clients (code: {effective_code})")
        return count

    def get_code_by_sid(self, sid):
        for code, clients in self.registered_clients.items():
            for client in clients:
                if client['sid'] == sid:
                    return code
        return None

    def _admin_key_denied(self):
        return {
            'valid': False,
            'service': None,
            'is_super_admin': False,
            'websocket_access': False,
            'websocket_global': False,
            'legacy': False,
        }

    async def _admin_key_columns_ready(self):
        # Cache only a positive result so a migration applied after startup is picked up.
        if getattr(self, "_admin_key_ws_cols", False):
            return True
        rows = await self.execute_query(
            "SELECT COLUMN_NAME AS column_name FROM information_schema.COLUMNS "
            "WHERE TABLE_SCHEMA = 'website' AND TABLE_NAME = 'admin_api_keys' "
            "AND COLUMN_NAME IN ('websocket_access', 'websocket_global')"
        )
        names = set()
        for row in rows or []:
            name = row.get('column_name') or row.get('COLUMN_NAME')
            if name:
                names.add(str(name).lower())
        ready = 'websocket_access' in names and 'websocket_global' in names
        if ready:
            self._admin_key_ws_cols = True
        return ready

    async def verify_admin_key(self, admin_key, service=None):
        try:
            legacy = not await self._admin_key_columns_ready()
            if legacy:
                query = "SELECT service FROM admin_api_keys WHERE api_key = %s"
            else:
                query = "SELECT service, websocket_access, websocket_global FROM admin_api_keys WHERE api_key = %s"
            result = await self.execute_query(query, (admin_key,), database_name='website')
            if not result:
                return self._admin_key_denied()
            row = result[0]
            key_service = row['service']
            is_super_admin = (key_service == 'admin')
            if legacy:
                access, glob = True, True
            else:
                access = bool(row.get('websocket_access'))
                glob = access and bool(row.get('websocket_global'))
            base = {
                'service': key_service,
                'is_super_admin': is_super_admin,
                'websocket_access': access,
                'websocket_global': glob,
                'legacy': legacy,
            }
            # Super admin can access every service. Flags still gate websocket use once columns exist.
            if is_super_admin:
                return {**base, 'valid': True, 'service': 'admin'}
            if service and str(key_service).lower() == service.lower():
                return {**base, 'valid': True}
            if service and str(key_service).lower() != service.lower():
                self.logger.warning(f"Admin key for service '{key_service}' attempted to access '{service}'")
                return {**base, 'valid': False}
            # Key exists but no service was requested (websocket flag checks use this)
            return {**base, 'valid': False}
        except Exception as e:
            self.logger.error(f"Error verifying admin key: {e}")
            return self._admin_key_denied()

    async def verify_user_key(self, api_key):
        try:
            query = "SELECT api_key FROM users WHERE api_key = %s"
            result = await self.execute_query(query, (api_key,), database_name='website')
            return bool(result)
        except Exception as e:
            self.logger.error(f"Error verifying user key: {e}")
            return False

    async def notify_http(self, request):
        # Extract query parameters
        # V2 sends the key in the X-API-KEY header so it stays out of URLs and access logs; ?code= is the V1 fallback.
        code = request.headers.get("X-API-KEY") or request.query.get("code")
        event = request.query.get("event")
        text = request.query.get("text")
        language_code = request.query.get("language_code") or request.query.get("language") or None
        gender = request.query.get("gender") or None
        voice_name = request.query.get("voice_name") or request.query.get("voice") or None
        tts_style = request.query.get("style") or None
        expressive_voice = request.query.get("expressive_voice") or None
        webhook_scope = (request.query.get("scope") or "").strip().lower()
        # Validate mandatory parameters
        if not code:
            raise web.HTTPBadRequest(text="400 Bad Request: API Key is missing")
        if not event:
            raise web.HTTPBadRequest(text="400 Bad Request: Event is missing")
        event = event.upper().replace(" ", "_")
        # Determine the service for admin key validation
        service_map = {
            'FREESTUFF': 'FreeStuff',
            'GITHUB': 'GitHub',
        }
        required_service = service_map.get(event, None)
        # Verify the key - check admin keys first, then user keys
        is_valid_key = False
        is_admin_key = False
        is_service_admin = False
        admin_info = None
        if required_service:
            # Events that require admin keys. These only reach global listeners.
            admin_info = await self.verify_admin_key(code, service=required_service)
            is_valid_key = admin_info['valid']
            is_admin_key = True
            if not is_valid_key:
                self.logger.warning(f"Invalid or unauthorized admin key for {event} event")
                raise web.HTTPForbidden(text="403 Forbidden: Invalid or unauthorized admin key")
            if not admin_info.get('legacy') and not admin_info.get('websocket_global'):
                self.logger.warning(f"{event} denied: service '{admin_info.get('service')}' is not marked for global websocket access")
                raise web.HTTPForbidden(text="403 Forbidden: Global WebSocket access is not enabled for this key")
        else:
            # Check if it's an admin key (super admin can do anything the flags allow)
            admin_info = await self.verify_admin_key(code)
            if admin_info['valid'] and admin_info['is_super_admin']:
                if not admin_info.get('legacy') and not admin_info.get('websocket_access'):
                    self.logger.warning("Super admin key is not marked for websocket access")
                    raise web.HTTPForbidden(text="403 Forbidden: WebSocket access is not enabled for this key")
                is_valid_key = True
                is_admin_key = True
                self.logger.info(f"Super admin key used for {event} event")
            elif admin_info.get('service'):
                # Service key. Global fan-out needs websocket_global; otherwise only clients on this key.
                if not admin_info.get('legacy') and not admin_info.get('websocket_access'):
                    self.logger.warning(f"Service '{admin_info.get('service')}' is not marked for websocket access")
                    raise web.HTTPForbidden(text="403 Forbidden: WebSocket access is not enabled for this key")
                is_valid_key = True
                is_admin_key = True
                is_service_admin = True
                self.logger.info(f"Service admin key ('{admin_info.get('service')}') used for {event} event")
            else:
                # Check if it's a valid user key
                is_valid_key = await self.verify_user_key(code)
                if not is_valid_key:
                    self.logger.warning(f"Invalid API key for {event} event")
                    raise web.HTTPForbidden(text="403 Forbidden: Invalid API key")
        # The key never rides in the event body. Broadcasts name the channel through channel_code.
        data = {k: v for k, v in request.query.items() if k != "code"}
        safe_log = data
        self.logger.info(f"Notify request data: {safe_log} (admin_key: {is_admin_key})")
        # Admin keys reach every channel only when marked global. User keys still do.
        allow_global_fanout = True
        if is_admin_key and admin_info and not admin_info.get('legacy'):
            allow_global_fanout = bool(admin_info.get('websocket_global'))
        async def fanout(event_name, payload, channel_code):
            if allow_global_fanout:
                return await self.broadcast_event_with_globals(event_name, payload, channel_code)
            return await self._emit_registered_only(event_name, payload, channel_code)
        count = 0
        if event == "TWITCH_FOLLOW":
            await fanout(event, data, code)
        elif event == "TWITCH_CHEER":
            await fanout(event, data, code)
        elif event == "TWITCH_RAID":
            await fanout(event, data, code)
        elif event == "TWITCH_SUB":
            await fanout(event, data, code)
        elif event == "TWITCH_CHANNELPOINTS":
            # Just broadcast channel points events, TTS is handled by dedicated TTS event
            await fanout(event, data, code)
        elif event == "TTS" and text:
            # Add TTS request to queue with additional parameters
            await self.tts_handler.add_tts_request(text, code, language_code, gender, voice_name, tts_style, expressive_voice)
            self.logger.info(f"TTS request added to queue: {text}")
            count = 1
        elif event == "FOURTHWALL":
            # Handle Fourthwall-specific event
            await self.handle_fourthwall_event(code, data)
        elif event == "KOFI":
            # Handle Ko-Fi-specific event
            await self.handle_kofi_event(code, data)
        elif event == "PATREON":
            # Handle Patreon-specific event
            await self.handle_patreon_event(code, data)
        elif event == "FREESTUFF":
            # Handle FreeStuff-specific event (game announcements)
            await self.handle_freestuff_event(code, data)
        elif event == "GITHUB":
            # Handle GitHub webhook event
            await self.handle_github_event(code, data)
        elif event in ["STREAM_ONLINE", "STREAM_OFFLINE", "POST_REACTION_ROLES_MESSAGE", "POST_RULES_MESSAGE", "POST_STREAM_SCHEDULE_MESSAGE"]:
            # Handle stream status events, reaction roles message, rules message, and stream schedule message with proper global broadcasting
            count = await fanout(event, data, code)
            self.logger.info(f"Broadcasted {event} event to {count} clients (including global listeners)")
        elif event in [
            "TANNGLE_COMPLETE",
            "STREAM_BINGO_STARTED", "STREAM_BINGO_ENDED", "STREAM_BINGO_EVENT_CALLED",
            "STREAM_BINGO_WINNER", "STREAM_BINGO_EXTRA_CARD",
            "STREAM_BINGO_VOTE_STARTED", "STREAM_BINGO_VOTE_ENDED", "STREAM_BINGO_ALL_CALLED",
            "STORE",
        ]:
            # Tanngle / Stream Bingo / Point Store purchases
            count = await fanout(event, data, code)
            self.logger.info(f"Broadcasted {event} event to {count} clients (including global listeners)")
        elif event in ["TASK_CREATE", "TASK_UPDATE", "TASK_COMPLETE", "TASK_DELETE", "TASK_REWARD_CONFIRM", "PROJECT_UPDATE"]:
            raw_task = data.get("task")
            if isinstance(raw_task, str):
                try:
                    data["task"] = json.loads(raw_task)
                except (ValueError, TypeError):
                    pass
            count = await self.broadcast_to_task_clients_only(event, {**data, "channel_code": code})
        elif event in [
            "USER_POMO_START", "USER_POMO_CANCEL", "USER_POMO_UPDATE",
            "USER_POMO_PHASE", "USER_POMO_COMPLETE",
        ]:
            # Personal timers are bot-owned (DB + schedule). /notify only fans out to overlays.
            count = await self.broadcast_to_task_clients_only(event, {**data, "channel_code": code})
        elif event == "NOTES_UPDATED":
            sanitized_payload = self._sanitize_notes_updated_payload(data)
            count = await fanout(event, sanitized_payload, code)
            self.logger.info(f"Broadcasted {event} event to {count} clients")
        elif is_service_admin and allow_global_fanout:
            # Service-scoped admin key marked global: deliver the custom event to
            # global listeners only, tagged with the service name. Strip the key.
            svc = admin_info.get('service') or "unknown"
            safe_data = {k: v for k, v in data.items() if k != 'code'}
            payload = {**safe_data, "channel_code": svc, "webhook_event": event}
            logs_only = webhook_scope == "discord_logs" or (safe_data.get("scope") or "").strip().lower() == "discord_logs"
            if self.global_listeners:
                if not logs_only:
                    await self.sio.emit(event, payload, to=self.global_room)
                await self.sio.emit("WEBHOOK_LOG", payload, to=self.global_room)
                count = len(self.global_listeners)
            self.logger.info(f"Broadcasted service event '{event}' to {count} global listeners (service: {svc})")
        elif is_service_admin:
            # WebSocket access without global: only clients registered with this key.
            count = await self._emit_registered_only(event, data, code)
            self.logger.info(f"Broadcasted service event '{event}' to {count} clients registered on this key")
        else:
            # Broadcast other events to connected clients
            emit_data = data
            channel_for_globals = (admin_info.get('service') if is_admin_key and admin_info else None) or code or "unknown"
            if code in self.registered_clients:
                await self.sio.emit(event, emit_data, to=self._key_room(code))
                count += len(self.registered_clients[code])
            # Global listeners hear user-channel events, and admin keys only when marked global
            if allow_global_fanout and self.global_listeners:
                await self.sio.emit(event, {**emit_data, "channel_code": channel_for_globals}, to=self.global_room)
                count += len(self.global_listeners)
            self.logger.info(f"Broadcasted event to {count} clients (including global listeners)")
        # Return a JSON response indicating success
        return web.json_response({"success": 1, "count": count, "msg": f"Broadcasted event to {count} clients"})

    async def system_update_http(self, request):
        # Handle system update requests with admin key validation
        admin_key = request.query.get("admin_key")
        if not admin_key or admin_key != self.admin_code:
            raise web.HTTPForbidden(text="403 Forbidden: Invalid or missing admin key")
        # Broadcast SYSTEM_UPDATE event to all clients
        count = await self.broadcast_event_with_globals("SYSTEM_UPDATE", {}, None)
        self.logger.info(f"System update triggered, broadcasted to {count} clients")
        return web.json_response({"success": 1, "count": count, "msg": f"System update notification sent to {count} clients"})

    async def admin_disconnect_client(self, request):
        # Handle admin disconnect requests with proper authentication
        try:
            # Check for admin authentication using query parameter (matching system_update_http pattern)
            admin_key = request.query.get("admin_key")
            if not admin_key or admin_key != self.admin_code:
                return web.json_response({'success': False, 'message': 'Unauthorized - Invalid or missing admin key'}, status=401)
            # Get request data
            try:
                data = await request.json()
            except Exception as e:
                return web.json_response({'success': False, 'message': 'Invalid JSON data'}, status=400)
            if not data or 'sid' not in data:
                return web.json_response({'success': False, 'message': 'Socket ID (sid) is required'}, status=400)
            sid = data['sid']
            self.logger.info(f"Admin disconnect request for SID: {sid}")
            # Check if the SID exists in registered clients or global listeners
            client_found = False
            client_info = None
            # Check in registered clients
            for code, clients in self.registered_clients.items():
                for client in clients:
                    if client.get('sid') == sid:
                        client_found = True
                        client_info = f"Registered client in code '{code}': {client.get('name', 'Unknown')}"
                        break
                if client_found:
                    break
            # Check in global listeners if not found in registered clients
            if not client_found:
                for listener in self.global_listeners:
                    if listener.get('sid') == sid:
                        client_found = True
                        client_info = f"Global listener: {listener.get('name', 'Unknown')}"
                        break
            if not client_found:
                return web.json_response({'success': False, 'message': f'Client with SID {sid} not found'}, status=404)
            # Attempt to disconnect the client
            try:
                # Send a notification to the client before disconnecting (optional)
                await self.sio.emit('admin_disconnect', {
                    'message': 'You have been disconnected by an administrator',
                    'reason': 'Admin action'
                }, room=sid)
                # Wait a moment for the message to be sent
                await asyncio.sleep(0.1)
                # Disconnect the client
                await self.sio.disconnect(sid)
                self.logger.info(f"Successfully disconnected client: {client_info}")
                return web.json_response({
                    'success': True, 
                    'message': f'Client disconnected successfully: {client_info}'
                })
            except Exception as e:
                self.logger.error(f"Failed to disconnect client {sid}: {str(e)}")
                return web.json_response({
                    'success': False, 
                    'message': f'Failed to disconnect client: {str(e)}'
                }, status=500)
        except Exception as e:
            self.logger.error(f"Error in admin_disconnect_client: {str(e)}")
            return web.json_response({
                'success': False, 
                'message': f'Internal server error: {str(e)}'
            }, status=500)

    async def notify(self, sid, data):
        self.logger.info(f"Notify event from SID [{sid}]: {data}")
        event = data.get('event')
        if not event:
            self.logger.error('Missing event information for NOTIFY event')
            return
        await self.sio.emit(event, data, sid)

    async def walkon(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_walkon(sid, data)

    async def handle_fourthwall_event(self, code, data):
        # Use the donation handler to handle FOURTHWALL events
        return await self.donation_handler.handle_fourthwall_event(code, data)

    async def handle_kofi_event(self, code, data):
        # Use the donation handler to handle KOFI events
        return await self.donation_handler.handle_kofi_event(code, data)

    async def handle_patreon_event(self, code, data):
        # Use the donation handler to handle PATREON events
        return await self.donation_handler.handle_patreon_event(code, data)

    async def handle_freestuff_event(self, code, data):
        # Handle FreeStuff game announcement events - admin key validation done in notify_http
        if isinstance(data, str):
            try:
                # Try JSON first
                data = json.loads(data)
            except json.JSONDecodeError:
                # Fallback to ast.literal_eval for Python dict syntax
                try:
                    import ast
                    data = ast.literal_eval(data)
                except (ValueError, SyntaxError):
                    self.logger.error(f"Failed to parse FreeStuff data: {data}")
                    return
        # Get webhook_data, which might also be a string
        webhook_data = data.get('data', {})
        if isinstance(webhook_data, str):
            try:
                webhook_data = json.loads(webhook_data)
            except json.JSONDecodeError:
                try:
                    import ast
                    webhook_data = ast.literal_eval(webhook_data)
                except (ValueError, SyntaxError):
                    self.logger.error(f"Failed to parse nested webhook_data: {webhook_data}")
                    return
        event_type = webhook_data.get('type')
        self.logger.info(f"Broadcasting FreeStuff event: {event_type}")
        # Broadcast to all global listeners (Discord bot)
        for listener in self.global_listeners:
            await self.sio.emit('FREESTUFF_ANNOUNCEMENT', {
                'type': event_type,
                'timestamp': webhook_data.get('timestamp'),
                'data': webhook_data.get('data')
            }, to=listener['sid'])
            self.logger.info(f"Sent FreeStuff event to global listener {listener['name']}")

    async def handle_github_event(self, code, data):
        # Handle GitHub webhook events - admin key validation done in notify_http
        if isinstance(data, str):
            try:
                data = json.loads(data)
            except json.JSONDecodeError:
                try:
                    import ast
                    data = ast.literal_eval(data)
                except (ValueError, SyntaxError):
                    self.logger.error(f"Failed to parse GitHub data: {data}")
                    return
        webhook_data = data.get('data', {})
        if isinstance(webhook_data, str):
            try:
                webhook_data = json.loads(webhook_data)
            except json.JSONDecodeError:
                try:
                    import ast
                    webhook_data = ast.literal_eval(webhook_data)
                except (ValueError, SyntaxError):
                    self.logger.error(f"Failed to parse nested GitHub webhook_data: {webhook_data}")
                    return
        github_event = webhook_data.get('event', 'unknown')
        self.logger.info(f"Broadcasting GitHub event: {github_event}")
        # Broadcast to all global listeners (Discord bot)
        for listener in self.global_listeners:
            await self.sio.emit('GITHUB_EVENT', {
                'event': github_event,
                'delivery': webhook_data.get('delivery'),
                'data': webhook_data.get('data')
            }, to=listener['sid'])
            self.logger.info(f"Sent GitHub event to global listener {listener['name']}")

    async def handle_obs_event(self, sid, data):
        # Redirect OBS events to the dedicated OBS handler
        return await self.obs_handler.handle_obs_event(sid, data)

    async def tts(self, sid, data):
        # Handle TTS event for SocketIO
        text = data.get("text")
        code = data.get("code") or self.get_code_by_sid(sid)
        language_code = data.get("language_code") or data.get("language")
        gender = data.get("gender")
        voice_name = data.get("voice_name") or data.get("voice")
        tts_style = data.get("style")
        expressive_voice = data.get("expressive_voice")
        if text and code:
            await self.tts_handler.add_tts_request(text, code, language_code, gender, voice_name, tts_style, expressive_voice)
            self.logger.info(f"TTS request added to queue: {text}")
        else:
            self.logger.warning(f"TTS event missing required parameters: text={text}, code={code}")

    async def deaths(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_deaths(sid, data)

    async def twitch_follow(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_twitch_follow(sid, data)

    async def twitch_cheer(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_twitch_cheer(sid, data)

    async def twitch_raid(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_twitch_raid(sid, data)

    async def twitch_sub(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_twitch_sub(sid, data)

    async def twitch_channelpoints(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_twitch_channelpoints(sid, data)

    async def stream_online(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_stream_online(sid, data)

    async def stream_offline(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_stream_offline(sid, data)

    async def weather(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_weather(sid, data)

    async def weather_data(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_weather_data(sid, data)

    async def discord_join(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_discord_join(sid, data)

    async def sound_alert(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_sound_alert(sid, data)

    async def video_alert(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_video_alert(sid, data)

    async def system_update(self, sid, data):
        # Redirect to event handler for proper global broadcasting
        return await self.event_handler.handle_system_update(sid, data)

    async def send_notification(self, message):
        # Broadcast a notification to all registered clients
        for sid in self.registered_clients.keys():
            await self.sio.emit("NOTIFY", {"message": message}, to=sid)

    async def on_shutdown(self, app):
        self.logger.info("Shutting down...")
        # Cancel SSH cleanup task if running
        if hasattr(self, 'ssh_cleanup_task') and self.ssh_cleanup_task:
            self.ssh_cleanup_task.cancel()
        # Cancel the pomo ticker if running
        if hasattr(self, 'pomo_ticker_task') and self.pomo_ticker_task:
            self.pomo_ticker_task.cancel()
        # Stop TTS processing
        await self.tts_handler.stop_processing()
        # Clean up all SSH connections
        await self.ssh_manager.cleanup_all_connections()
        # Disconnect all registered clients properly
        for code, sids in list(self.registered_clients.items()):
            for client in sids:
                sid = client['sid']
                self.logger.info(f"Disconnecting SID [{sid}] during shutdown.")
                try:
                    await self.sio.disconnect(sid)
                except Exception as e:
                    self.logger.error(f"Error disconnecting SID [{sid}]: {e}")
        self.logger.info("All clients disconnected.")

    async def on_startup(self, app):
        self.logger.info("Starting application startup tasks...")
        # Start the SSH cleanup task
        await self.start_ssh_cleanup_task()
        # Personal pomos are bot-owned (DB phase_ends_at + chat tag). Do not run a WS ticker.
        self.logger.info("Pomo ticker disabled - bot owns personal timer lifecycle")
        # Start the TTS processing task
        await self.tts_handler.start_processing()
        # Write (or touch) an uptime marker file so external services can read websocket start time via SSH
        try:
            uptime_path = "/home/botofthespecter/websocket_uptime"
            # Ensure directory exists (should on production hosts)
            dirpath = os.path.dirname(uptime_path)
            if not os.path.exists(dirpath):
                os.makedirs(dirpath, exist_ok=True)
            with open(uptime_path, "w") as fh:
                fh.write(datetime.now(timezone.utc).strftime('%Y-%m-%d %H:%M:%S UTC'))
            # Update file mtime to now
            os.utime(uptime_path, None)
            self.logger.info(f"Wrote websocket uptime file: {uptime_path}")
        except Exception as e:
            self.logger.error(f"Failed to write websocket uptime file: {e}")
        self.logger.info("Application startup completed.")

    async def start_ssh_cleanup_task(self):
        async def periodic_ssh_cleanup():
            while True:
                try:
                    await asyncio.sleep(60)  # Check every minute
                    await self.ssh_manager.cleanup_expired_connections()
                except asyncio.CancelledError:
                    break
                except Exception as e:
                    self.logger.error(f"Error in SSH cleanup task: {e}")
        self.ssh_cleanup_task = asyncio.create_task(periodic_ssh_cleanup())
        self.logger.info("SSH cleanup task started")

    def sig_handler(self, signum, frame):
        # Handle system signals for graceful shutdown.
        signame = signal.Signals(signum).name
        self.logger.info(f'Caught signal {signame} ({signum})')
        self.stop()
        self.logger.info("Server stopped")

    def run_app(self, host="0.0.0.0", port=443, insecure=False, behind_caddy=False):
        # Run the web application.
        # Preferred production: behind_caddy=True, host=127.0.0.1, port=8080 + Caddy TLS
        # (see websocket/Caddyfile + websocket.service). Legacy: in-process LE on :443.
        self.logger.info("=== Starting BotOfTheSpecter Websocket Server ===")
        # Test database connection first
        self.loop = asyncio.new_event_loop()
        asyncio.set_event_loop(self.loop)
        db_test_result = self.loop.run_until_complete(self.test_database_connection())
        if not db_test_result:
            self.logger.warning("⚠ Database connection test failed, but server will continue starting...")
        if behind_caddy:
            # TLS at Caddy; app is loopback HTTP only (Socket.IO upgrade proxied)
            self.logger.info(f"Starting WebSocket server on {host}:{port} (HTTP; TLS expected at Caddy)")
            web.run_app(self.app, loop=self.loop, host=host, port=port, ssl_context=None, handle_signals=True, shutdown_timeout=10, access_log_class=QuietAccessLogger)
            return
        # Try to create SSL context
        ssl_context = self.create_ssl_context()
        if ssl_context is not None:
            # SSL certificates available - run secure server
            self.logger.info(f"🔒 Starting secure WebSocket server on {host}:{port}")
            web.run_app(self.app, loop=self.loop, host=host, port=port, ssl_context=ssl_context, handle_signals=True, shutdown_timeout=10, access_log_class=QuietAccessLogger)
        elif insecure:
            # Explicit opt-in to run without SSL (dev only) - traffic will be plain HTTP.
            fallback_port = 80 if port == 443 else port
            self.logger.warning(f"⚠ --insecure flag set: starting WITHOUT SSL on {host}:{fallback_port}")
            self.logger.warning("  This exposes API keys and admin keys on the wire. DEV USE ONLY.")
            web.run_app(self.app, loop=self.loop, host=host, port=fallback_port, ssl_context=None, handle_signals=True, shutdown_timeout=10, access_log_class=QuietAccessLogger)
        else:
            # SSL missing and --insecure not set - refuse to start so a cert problem
            # can't silently downgrade prod to plain HTTP (which would leak API keys).
            self.logger.error("✗ SSL certificates not found and --insecure not set. Refusing to start in plaintext mode.")
            self.logger.error("  Provide SSL certificates at /etc/letsencrypt/live/websocket.botofthespecter.com/")
            self.logger.error("  or set WS_HOST=127.0.0.1 WS_PORT=8080 behind Caddy, or pass --insecure for development only.")
            sys.exit(1)

    def stop(self):
        # Stop the SocketIO server.
        self.logger.info("Stopping SocketIO Server")
        future = asyncio.run_coroutine_threadsafe(self.sio.shutdown(), self.loop)
        try:
            future.result(5)
        except TimeoutError:
            self.logger.error("Timeout error - SocketIO Server didn't respond. Forcing close.")
        raise web.GracefulExit

    def create_ssl_context(self):
        # Create the SSL context for secure connections.
        domain = 'websocket.botofthespecter.com'
        # Check for Let's Encrypt certificates first
        letsencrypt_cert = f'/etc/letsencrypt/live/{domain}/fullchain.pem'
        letsencrypt_key = f'/etc/letsencrypt/live/{domain}/privkey.pem'
        ssl_context = ssl.create_default_context(ssl.Purpose.CLIENT_AUTH)
        # Try Let's Encrypt certificates first
        if os.path.exists(letsencrypt_cert) and os.path.exists(letsencrypt_key):
            try:
                ssl_context.load_cert_chain(certfile=letsencrypt_cert, keyfile=letsencrypt_key)
                self.logger.info(f"✓ Using Let's Encrypt SSL certificates for {domain}")
                return ssl_context
            except Exception as e:
                self.logger.warning(f"Failed to load Let's Encrypt certificates: {e}")
        else:
            self.logger.info("Let's Encrypt certificates not found, checking local certificates...")
        # No SSL certificates available
        self.logger.error("✗ No SSL certificates found. Server will not start with SSL.")
        return None

    @staticmethod
    def ext_to_content_type(ext, default="text/html"):
        # Get the content type based on file extension.
        content_types = {
            ".js": "text/javascript",
            ".css": "text/css",
            ".json": "application/json",
            ".png": "image/png",
            ".jpg": "image/jpeg",
            ".gif": "image/gif",
            ".ico": "image/vnd.microsoft.icon"
        }
        return content_types.get(ext, default)

    async def get_database_connection(self, database_name='website'):
        try:
            # Get database configuration from environment variables
            db_host = os.getenv('SQL_HOST')
            db_user = os.getenv('SQL_USER')
            db_password = os.getenv('SQL_PASSWORD')
            db_port = os.getenv('SQL_PORT') or '3306'
            # Validate required environment variables
            if not all([db_host, db_user, db_password, db_port]):
                missing_vars = []
                if not db_host: missing_vars.append('SQL_HOST')
                if not db_user: missing_vars.append('SQL_USER')
                if not db_password: missing_vars.append('SQL_PASSWORD')
                if not db_port: missing_vars.append('SQL_PORT')
                self.logger.error(f"✗ Missing required environment variables: {', '.join(missing_vars)}")
                return None 
            try:
                db_port = int(db_port)
            except ValueError:
                self.logger.error(f"✗ Invalid SQL_PORT value: {db_port}. Must be a number.")
                return None
            conn = await aiomysql.connect(
                host=db_host,
                user=db_user,
                password=db_password,
                db=database_name,
                port=db_port,
                autocommit=True
            )
            self.logger.info(f"✓ Database connection established to {db_host}:{db_port} for database '{database_name}'")
            return conn
        except Exception as e:
            self.logger.error(f"✗ Failed to connect to database: {e}")
            return None

    async def execute_query(self, query, params=None, database_name='website'):
        conn = None
        try:
            conn = await self.get_database_connection(database_name)
            if not conn:
                return None
            async with conn.cursor(aiomysql.DictCursor) as cursor:
                await cursor.execute(query, params)
                if query.strip().upper().startswith('SELECT'):
                    result = await cursor.fetchall()
                    return result
                else:
                    return cursor.rowcount
        except Exception as e:
            self.logger.error(f"Database query error: {e}")
            return None
        finally:
            if conn:
                conn.close()

    async def get_user_settings(self, channel_name):
        query = "SELECT * FROM profile WHERE id = 1"
        result = await self.execute_query(query, database_name=channel_name)
        return result[0] if result else None

    async def test_database_connection(self):
        self.logger.info("Testing database connection...")
        conn = None
        try:
            conn = await self.get_database_connection('website')
            if not conn:
                self.logger.error("✗ Database connection test failed")
                return False
            async with conn.cursor() as cursor:
                await cursor.execute("SELECT 1")
                result = await cursor.fetchone()
            if result:
                self.logger.info("✓ Database connection test successful")
                return True
            self.logger.error("✗ Database connection test returned no result")
            return False
        except Exception as e:
            self.logger.error(f"✗ Database connection test error: {e}")
            return False
        finally:
            if conn:
                conn.close()

    async def get_user_api_key_info(self, api_key):
        try:
            query = "SELECT username, twitch_user_id FROM users WHERE api_key = %s"
            result = await self.execute_query(query, (api_key,), 'website')
            return result[0] if result else None
        except Exception as e:
            self.logger.error(f"Failed to get user API key info: {e}")
            return None

if __name__ == '__main__':
    SCRIPT_DIR = os.path.dirname(__file__)
    parser = argparse.ArgumentParser(prog='BotOfTheSpecter Websocket Server', description='A WebSocket server for handling notifications and real-time communication between the Website, System Overlays, Twitch Chat Bot, and Discord Bot.')
    parser.add_argument("-H", "--host", default="0.0.0.0", help="Specify the listener host. Default is 0.0.0.0")
    parser.add_argument("-p", "--port", default=443, type=int, help="Specify the listener port number. Default is 443")
    parser.add_argument("-l", "--loglevel", choices=["DEBUG", "INFO", "WARNING", "ERROR", "CRITICAL"], default="INFO", help="Specify the log level. INFO is the default.")
    parser.add_argument(
        "-f",
        "--logfile",
        help="Log file path. Default production: /home/botofthespecter/logs/noti_server.log",
    )
    parser.add_argument("--insecure", action="store_true", help="Allow starting without SSL (DEV ONLY). Without this flag, missing certs cause exit.")
    args = parser.parse_args()
    log_level = {"DEBUG": logging.DEBUG, "INFO": logging.INFO, "WARNING": logging.WARNING, "ERROR": logging.ERROR, "CRITICAL": logging.CRITICAL}[args.loglevel]
    default_log = "/home/botofthespecter/logs/noti_server.log"
    log_file = args.logfile if args.logfile else default_log
    try:
        os.makedirs(os.path.dirname(log_file), exist_ok=True)
    except OSError:
        if not args.logfile:
            log_file = os.path.join(SCRIPT_DIR, "noti_server.log")
    # Create custom formatter with specific date format
    formatter = logging.Formatter('%(asctime)s - %(levelname)s - %(message)s', datefmt='%Y-%m-%d %H:%M:%S')
    # Configure file handler with rotation (10 MB per file, 10 backups)
    file_handler = RotatingFileHandler(log_file, mode="a", maxBytes=10 * 1024 * 1024, backupCount=10)
    file_handler.setFormatter(formatter)
    file_handler.setLevel(log_level)
    # Configure console handler
    console_handler = logging.StreamHandler()
    console_handler.setFormatter(formatter)
    console_handler.setLevel(log_level)
    # Configure root logger
    root_logger = logging.getLogger()
    root_logger.setLevel(log_level)
    root_logger.addHandler(file_handler)
    root_logger.addHandler(console_handler)
    logger = logging.getLogger("specter.websocket")
    server = BotOfTheSpecter_WebsocketServer(logger)
    # Preferred production: WS_HOST=127.0.0.1 WS_PORT=8080 + Caddy TLS (websocket.service).
    # CLI -H/-p still work; env wins when either WS_HOST or WS_PORT is set.
    env_host = os.getenv("WS_HOST")
    env_port = os.getenv("WS_PORT")
    behind_caddy = False
    if env_host is not None or env_port is not None:
        host = env_host if env_host is not None else "127.0.0.1"
        port = int(env_port if env_port is not None else "8080")
        behind_caddy = True
        logger.info(f"WS_HOST/WS_PORT set → Caddy mode {host}:{port}")
    else:
        host = args.host
        port = args.port
    server.run_app(host=host, port=port, insecure=args.insecure, behind_caddy=behind_caddy)