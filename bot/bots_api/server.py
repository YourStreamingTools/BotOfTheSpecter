#!/usr/bin/env python3
"""
Private bot-host control API.

Runs on the bot server only. Trusted backends (public API, dashboard) call it
with an admin API key created on the dashboard Admin → API Keys page.

Create a key with service name:  bots
(super-admin service "admin" is also accepted)

Public surface (behind TLS at bots.botofthespecter.com):
  GET  /health  (ok, started_at, uptime_seconds, pid, mod_check — no auth)
  GET  /health/metrics  (live host CPU/RAM/disk/net — no auth)
  GET  /api/running_bots
  GET  /api/running_bots/snapshot  (durable last-seen inventory for crash recovery)
  GET  /api/bot/status?channel=&bot_type=  (includes script_mtime / last_run_mtime)
  GET  /api/online/{channel}  (stream online marker file True/False)
  POST /api/bot/start
  POST /api/bot/stop
  POST /api/bot/restart
  POST /api/ops/run_script  (allowlisted token-refresh scripts only)

Auth: header X-API-KEY (or X-BOTS-CONTROL-KEY) must be a row in
website.admin_api_keys with service "bots" or "admin".
"""
from __future__ import annotations

import asyncio
import logging
import os
import secrets
from contextlib import asynccontextmanager
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

import aiomysql
from dotenv import load_dotenv
from fastapi import Depends, FastAPI, Header, HTTPException, Query, status
from fastapi.responses import FileResponse, RedirectResponse
from fastapi.staticfiles import StaticFiles
from pydantic import BaseModel, Field

_BOTS_API_DIR = Path(__file__).resolve().parent
_DOCS_UI_DIR = _BOTS_API_DIR / "docs_ui"

from manager import (
    SNAPSHOT_INTERVAL_SECONDS,
    list_running_bots,
    read_online_marker,
    refresh_running_snapshot,
    restart_bot,
    run_allowlisted_script,
    snapshot_view,
    start_bot,
    status_for_channel,
    stop_bot,
)
from mod_check import mod_check_health, run_mod_check_loop

load_dotenv()

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s %(levelname)s [bots-api] %(message)s",
)
log = logging.getLogger("bots_api")

# Canonical admin_api_keys.service name (create this on Admin → API Keys)
BOTS_ADMIN_SERVICE = (os.getenv("BOTS_ADMIN_SERVICE") or "bots").strip().lower()
# Optional env fallback while migrating; prefer DB admin key with service=bots
ENV_FALLBACK_KEY = (os.getenv("BOTS_CONTROL_KEY") or "").strip()

SQL_HOST = os.getenv("SQL_HOST")
SQL_USER = os.getenv("SQL_USER")
SQL_PASSWORD = os.getenv("SQL_PASSWORD")
SQL_PORT = int(os.getenv("SQL_PORT") or "3306")

HOST = os.getenv("BOTS_API_HOST", "0.0.0.0")
PORT = int(os.getenv("BOTS_API_PORT", "8090"))

_pool: aiomysql.Pool | None = None
_snapshot_task: asyncio.Task | None = None
_mod_check_task: asyncio.Task | None = None
_process_started_at = datetime.now(timezone.utc)


async def _snapshot_loop() -> None:
    """Periodically scan processes and refresh durable last-seen snapshot."""
    interval = max(5.0, float(SNAPSHOT_INTERVAL_SECONDS))
    # Initial capture soon after boot so post-crash inventory is current.
    await asyncio.sleep(2.0)
    while True:
        try:
            result = await asyncio.to_thread(refresh_running_snapshot)
            missing = (result.get("snapshot") or {}).get("missing_total", 0)
            total = result.get("total", 0)
            if missing:
                log.warning(
                    "running-bots snapshot: live=%s expected-missing=%s (possible crash/OOM)",
                    total,
                    missing,
                )
            else:
                log.debug("running-bots snapshot refreshed: live=%s", total)
        except asyncio.CancelledError:
            raise
        except Exception as e:
            log.error("snapshot refresh failed: %s", e)
        await asyncio.sleep(interval)


@asynccontextmanager
async def lifespan(_app: FastAPI):
    global _pool, _snapshot_task, _mod_check_task
    if not all([SQL_HOST, SQL_USER, SQL_PASSWORD]):
        log.warning("SQL_* not fully set — admin_api_keys lookup will fail (env fallback only)")
    else:
        _pool = await aiomysql.create_pool(
            host=SQL_HOST,
            user=SQL_USER,
            password=SQL_PASSWORD,
            db="website",
            port=SQL_PORT,
            autocommit=True,
            minsize=1,
            maxsize=5,
        )
        log.info(
            "bots control API ready (auth: admin_api_keys service=%r or admin; env fallback=%s)",
            BOTS_ADMIN_SERVICE,
            "yes" if ENV_FALLBACK_KEY else "no",
        )
    _snapshot_task = asyncio.create_task(_snapshot_loop(), name="bots-snapshot-loop")
    _mod_check_task = asyncio.create_task(
        run_mod_check_loop(lambda: _pool),
        name="bots-mod-check-loop",
    )
    yield
    for task in (_snapshot_task, _mod_check_task):
        if task is None:
            continue
        task.cancel()
        try:
            await task
        except asyncio.CancelledError:
            pass
    _snapshot_task = None
    _mod_check_task = None
    if _pool is not None:
        _pool.close()
        await _pool.wait_closed()
        _pool = None


app = FastAPI(
    title="BotOfTheSpecter Bot Host Control API",
    description=(
        "Authenticated API for managing chat bot processes. "
        "Use an authorized API key in the X-API-KEY header."
    ),
    version="1.0.0",
    lifespan=lifespan,
    docs_url=None,
    redoc_url=None,
)

class HeadAsGetMiddleware:
    """Answer HEAD like GET, without a body, so uptime monitors get a real status."""

    def __init__(self, app):
        self.app = app

    async def __call__(self, scope, receive, send):
        if scope.get("type") != "http" or scope.get("method") != "HEAD":
            await self.app(scope, receive, send)
            return
        scope = dict(scope, method="GET")

        async def send_without_body(message):
            if message.get("type") == "http.response.body":
                message = dict(message, body=b"")
            await send(message)

        await self.app(scope, receive, send_without_body)


app.add_middleware(HeadAsGetMiddleware)


@app.get("/", include_in_schema=False)
async def root_to_docs():
    return RedirectResponse(url="/docs")

@app.get("/docs", include_in_schema=False)
async def themed_docs():
    # Custom dark explorer (./bot/bots_api/docs_ui).
    index = _DOCS_UI_DIR / "index.html"
    if not index.is_file():
        raise HTTPException(status_code=500, detail="Docs UI not installed")
    return FileResponse(index)

if _DOCS_UI_DIR.is_dir():
    app.mount("/docs-static", StaticFiles(directory=str(_DOCS_UI_DIR)), name="docs_static")


# True when the v6 host reports this channel as joined
async def _v6_channel_joined(channel: str) -> bool:
    if _pool is None:
        return False
    try:
        async with _pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    "SELECT 1 FROM users WHERE username = %s AND v6_joined = 1 AND v6_status = 'joined' LIMIT 1",
                    (channel.lower(),),
                )
                return await cur.fetchone() is not None
    except Exception as e:
        log.error("v6 join lookup failed for %s: %s", channel, e)
        return False


async def _admin_key_allowed(api_key: str) -> bool:
    """True if key is super-admin or scoped to the bots service."""
    if not api_key or _pool is None:
        return False
    try:
        async with _pool.acquire() as conn:
            async with conn.cursor(aiomysql.DictCursor) as cur:
                await cur.execute(
                    "SELECT service FROM admin_api_keys WHERE api_key = %s LIMIT 1",
                    (api_key,),
                )
                row = await cur.fetchone()
        if not row:
            return False
        key_service = (row.get("service") or "").strip().lower()
        if key_service == "admin":
            return True
        return key_service == BOTS_ADMIN_SERVICE
    except Exception as e:
        log.error("admin_api_keys lookup failed: %s", e)
        return False


async def require_control_key(
    x_api_key: str | None = Header(None, alias="X-API-KEY"),
    x_bots_key: str | None = Header(None, alias="X-BOTS-CONTROL-KEY", include_in_schema=False),
) -> None:
    provided = (x_bots_key or x_api_key or "").strip()
    if not provided:
        raise HTTPException(
            status_code=status.HTTP_401_UNAUTHORIZED,
            detail="Missing X-API-KEY",
        )
    if await _admin_key_allowed(provided):
        return
    # Optional env fallback (legacy / break-glass)
    if ENV_FALLBACK_KEY and secrets.compare_digest(provided, ENV_FALLBACK_KEY):
        return
    raise HTTPException(
        status_code=status.HTTP_401_UNAUTHORIZED,
        detail="Invalid key",
    )


class StartBody(BaseModel):
    channel: str = Field(..., description="Twitch login / channel name")
    bot_type: str = Field("stable", description="stable | beta | v6 | kick")
    channel_id: str = Field(..., description="Twitch user id, or Kick broadcaster user id when bot_type=kick")
    token: str = Field(..., description="Twitch user access token, or Kick OAuth access token when bot_type=kick")
    refresh: str = Field(..., description="Twitch user refresh token, or Kick OAuth refresh token when bot_type=kick")
    apitoken: str = Field(..., description="Specter per-user API key (bot -apitoken)")
    custom: bool = False
    botusername: str | None = None
    self_mode: bool = Field(False, alias="self")
    version: str | None = Field(None, description="Optional version string to write after start")
    load_custom_module: bool = Field(
        False,
        description=(
            "If true and custom_channel_modules/{channel}.py exists, pass "
            "-load-custom-module so beta/v6 load that channel's module only"
        ),
    )
    kick_username: str | None = Field(None, description="Kick channel slug; required when bot_type=kick")
    chatroom_id: str | None = Field(None, description="Kick chatroom id; required when bot_type=kick")
    client_id: str | None = Field(None, description="Kick app client id; required when bot_type=kick")
    client_secret: str | None = Field(None, description="Kick app client secret; required when bot_type=kick")

    model_config = {"populate_by_name": True}


class StopBody(BaseModel):
    channel: str
    bot_type: str = "stable"


class RunScriptBody(BaseModel):
    # Name must match an approved maintenance job in the operator allowlist.
    script: str = Field(
        ...,
        description="Name of an approved maintenance job.",
    )


@app.get("/health")
async def health() -> dict[str, Any]:
    now = datetime.now(timezone.utc)
    uptime_seconds = max(0, int((now - _process_started_at).total_seconds()))
    return {
        "ok": True,
        "service": "bots-control-api",
        "started_at": _process_started_at.strftime("%Y-%m-%d %H:%M:%S"),
        "started_at_utc": _process_started_at.isoformat(),
        "uptime_seconds": uptime_seconds,
        "pid": os.getpid(),
        "mod_check": mod_check_health(),
    }


@app.get("/health/metrics")
async def health_metrics() -> dict[str, Any]:
    # Live host metrics for the public status page (no auth).
    from host_metrics import collect_host_metrics

    return collect_host_metrics(
        os.getenv("METRICS_SERVER_NAME", "bots"),
        service="bots-control-api",
    )


@app.get("/api/online/{channel}", dependencies=[Depends(require_control_key)])
async def api_online_marker(channel: str) -> dict[str, Any]:
    # Stream online marker from logs/online/{channel}.txt
    value = await asyncio.to_thread(read_online_marker, channel)
    return {
        "channel": channel.lower().strip(),
        "online": value,  # "True" | "False" | None
        "known": value is not None,
    }


# systemd units this server reports on; v6-host is specterbot's old name until the server next reboots
SERVICE_UNITS: dict[str, tuple[str, ...]] = {"v6host": ("specterbot", "v6-host"), "discordbot": ("discordbot",)}


async def _unit_state(unit: str) -> str:
    try:
        proc = await asyncio.create_subprocess_exec(
            "systemctl", "is-active", unit,
            stdout=asyncio.subprocess.PIPE,
            stderr=asyncio.subprocess.DEVNULL,
        )
        out_b, _ = await asyncio.wait_for(proc.communicate(), timeout=5)
        return out_b.decode(errors="replace").strip() or "unknown"
    except Exception as e:
        log.error("systemctl is-active %s failed: %s", unit, e)
        return "unknown"


@app.get("/api/service/status", dependencies=[Depends(require_control_key)])
async def api_service_status(name: str = Query(..., description="v6host | discordbot")) -> dict[str, Any]:
    units = SERVICE_UNITS.get(name.strip().lower())
    if not units:
        raise HTTPException(status_code=400, detail=f"Unknown service. Allowed: {', '.join(SERVICE_UNITS)}")
    state = "unknown"
    for unit in units:
        state = await _unit_state(unit)
        if state == "active":
            return {"name": name, "unit": unit, "active": True, "state": state}
    return {"name": name, "unit": units[0], "active": False, "state": state}


@app.post("/api/ops/run_script", dependencies=[Depends(require_control_key)])
async def api_run_script(body: RunScriptBody) -> dict[str, Any]:
    # Allowlisted maintenance script only (no arbitrary shell).
    result = await run_allowlisted_script(body.script)
    if not result.get("success"):
        raise HTTPException(status_code=400, detail=result)
    return result


@app.get("/api/running_bots", dependencies=[Depends(require_control_key)])
async def api_running_bots() -> dict[str, Any]:
    """
    Full inventory of local bot processes (admin / ops).

    Also merges a durable on-disk snapshot so after crash/OOM/reboot you still
    see which bots were last reported running (`snapshot.missing` +
    `last_seen_ago_seconds`).
    """
    try:
        # Keyword arg: older asyncio.to_thread + positional bool was fine, but
        # keyword is clearer and survives signature changes.
        return await asyncio.to_thread(list_running_bots, update_snapshot=True)
    except Exception as e:
        log.exception("list_running_bots failed")
        raise HTTPException(
            status_code=status.HTTP_500_INTERNAL_SERVER_ERROR,
            detail=f"running_bots scan failed: {e}",
        ) from e


@app.get("/api/running_bots/snapshot", dependencies=[Depends(require_control_key)])
async def api_running_bots_snapshot() -> dict[str, Any]:
    """Durable last-seen inventory only (refresh + return snapshot view)."""
    try:
        full = await asyncio.to_thread(refresh_running_snapshot)
        return full.get("snapshot") or snapshot_view()
    except Exception as e:
        log.exception("running_bots snapshot failed")
        raise HTTPException(
            status_code=status.HTTP_500_INTERNAL_SERVER_ERROR,
            detail=f"snapshot failed: {e}",
        ) from e


@app.get("/api/bot/status", dependencies=[Depends(require_control_key)])
async def api_bot_status(
    channel: str = Query(..., min_length=1),
    bot_type: str | None = Query(None, description="Optional: stable|beta|v6|custom|kick"),
) -> dict[str, Any]:
    v6_joined = bot_type in (None, "v6") and await _v6_channel_joined(channel)
    return await asyncio.to_thread(status_for_channel, channel, bot_type, v6_joined)


@app.post("/api/bot/start", dependencies=[Depends(require_control_key)])
async def api_bot_start(body: StartBody) -> dict[str, Any]:
    result = await start_bot(
        channel=body.channel,
        bot_type=body.bot_type,
        channel_id=body.channel_id,
        token=body.token,
        refresh=body.refresh,
        apitoken=body.apitoken,
        custom=body.custom,
        botusername=body.botusername,
        self_mode=body.self_mode,
        version=body.version,
        load_custom_module=body.load_custom_module,
        kick_username=body.kick_username,
        chatroom_id=body.chatroom_id,
        client_id=body.client_id,
        client_secret=body.client_secret,
    )
    if not result.get("success") and result.get("state") == "error":
        raise HTTPException(status_code=400, detail=result.get("message") or "start failed")
    return result


@app.post("/api/bot/stop", dependencies=[Depends(require_control_key)])
async def api_bot_stop(body: StopBody) -> dict[str, Any]:
    result = await stop_bot(body.channel, body.bot_type)
    if not result.get("success") and result.get("state") == "error":
        raise HTTPException(status_code=400, detail=result.get("message") or "stop failed")
    return result


@app.post("/api/bot/restart", dependencies=[Depends(require_control_key)])
async def api_bot_restart(body: StartBody) -> dict[str, Any]:
    result = await restart_bot(
        channel=body.channel,
        bot_type=body.bot_type,
        channel_id=body.channel_id,
        token=body.token,
        refresh=body.refresh,
        apitoken=body.apitoken,
        custom=body.custom,
        botusername=body.botusername,
        self_mode=body.self_mode,
        version=body.version,
        load_custom_module=body.load_custom_module,
        kick_username=body.kick_username,
        chatroom_id=body.chatroom_id,
        client_id=body.client_id,
        client_secret=body.client_secret,
    )
    if not result.get("success") and result.get("state") == "error":
        raise HTTPException(status_code=400, detail=result.get("message") or "restart failed")
    return result


def main() -> None:
    import uvicorn

    uvicorn.run(
        "server:app",
        host=HOST,
        port=PORT,
        log_level="info",
        proxy_headers=True,
        forwarded_allow_ips="*",
    )


if __name__ == "__main__":
    main()
