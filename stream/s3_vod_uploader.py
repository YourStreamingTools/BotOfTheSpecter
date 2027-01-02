#!/usr/bin/env python3
"""Copy queued VODs to each streamer's own S3-compatible bucket."""
import os
import re
import socket
import ipaddress
import time
import asyncio
from urllib.parse import urlparse
import aiomysql
import logging
from logging.handlers import RotatingFileHandler
from dotenv import load_dotenv
from twitch_vod_downloader import pull_gate

try:
    import fcntl
except ImportError:
    fcntl = None

load_dotenv()

DB_HOST = os.getenv("SQL_HOST")
DB_USER = os.getenv("SQL_USER")
DB_PASS = os.getenv("SQL_PASSWORD")
DB_NAME = "website"
CHUNK = 64 * 1024 * 1024
SAFE_USER = re.compile(r"^[a-zA-Z0-9_]{1,64}$")
SAFE_FILE = re.compile(r"^[^/\\]+\.mp4$", re.I)
STREAM_DIR = os.path.dirname(os.path.abspath(__file__))


def stream_files_root():
    override = os.getenv("STREAM_FILES_ROOT")
    if override:
        return override
    server = (os.getenv("STREAM_SERVER") or "").lower().strip()
    if server in ("us-west", "us-east", "eu-central"):
        return "/mnt/s3/bots-stream"
    if server == "sydney":
        return STREAM_DIR
    if os.path.isdir("/mnt/s3/bots-stream"):
        return "/mnt/s3/bots-stream"
    return STREAM_DIR


VOD_ROOT = stream_files_root()
# Where twitch-recorder.py writes, which can differ from VOD_ROOT.
RECORDER_ROOT = os.getenv("STREAM_FILES_ROOT") or os.getenv("STREAM_ROOT_PATH") or "/var/lib/specter-stream"
log_dir = os.path.join(STREAM_DIR, "logs")
os.makedirs(log_dir, exist_ok=True)
log_file = os.path.join(log_dir, "s3_vod_uploader.log")
logger = logging.getLogger("s3_vod_uploader")
logger.setLevel(logging.INFO)
file_handler = RotatingFileHandler(log_file, maxBytes=200 * 1024, backupCount=5)
file_handler.setFormatter(logging.Formatter("%(asctime)s %(message)s", "%Y-%m-%d %H:%M:%S"))
logger.addHandler(file_handler)
console_handler = logging.StreamHandler()
console_handler.setFormatter(logging.Formatter("%(message)s"))
logger.addHandler(console_handler)
LOCK_PATH = os.path.join(log_dir, "s3_vod_uploader.lock")


def _safe_filename(name):
    if not isinstance(name, str) or not name or "/" in name or "\\" in name or "\x00" in name:
        return False
    if name in (".", "..") or os.path.basename(name) != name:
        return False
    return bool(SAFE_FILE.match(name))


def _normalise_endpoint(raw):
    raw = (raw or "").strip()
    if not raw:
        return ""
    if "://" not in raw:
        raw = "https://" + raw.lstrip("/")
    return raw.rstrip("/")


# is_global also rules out shared ranges such as 100.64.0.0/10.
def _ip_is_public(raw):
    ip = ipaddress.ip_address(raw)
    ip = getattr(ip, "ipv4_mapped", None) or ip
    return ip.is_global and not (ip.is_multicast or ip.is_reserved)


def _host_is_public(host):
    host = (host or "").strip().lower()
    if host.startswith("[") and host.endswith("]"):
        host = host[1:-1]
    if not host or host == "localhost" or host.endswith(".localhost") or host.endswith(".local"):
        return False
    try:
        infos = socket.getaddrinfo(host, None)
    except socket.gaierror:
        return False
    if not infos:
        return False
    for info in infos:
        if not _ip_is_public(info[4][0]):
            return False
    return True


def endpoint_ok(raw):
    parsed = urlparse(_normalise_endpoint(raw))
    if parsed.scheme not in ("http", "https") or not parsed.hostname:
        return False
    if parsed.username or parsed.password:
        return False
    return _host_is_public(parsed.hostname)


# Also checks bucket.endpoint, the host contacted when path-style is off.
def hosts_ok(row):
    if not endpoint_ok(row.get("endpoint") or ""):
        return False
    path_style = row.get("path_style")
    if path_style is None or int(path_style):
        return True
    host = urlparse(_normalise_endpoint(row.get("endpoint") or "")).hostname
    try:
        ipaddress.ip_address(host)
        return True
    except ValueError:
        return _host_is_public(f"{(row.get('bucket') or '').strip()}.{host}")


_ID_NAME = re.compile(r"^twitch[- ]\d{1,20}$", re.I)


def object_key(prefix, filename):
    if not _safe_filename(filename):
        return None
    prefix = (prefix or "").strip("/")
    if prefix and (".." in prefix.split("/") or not re.match(r"^[A-Za-z0-9._/-]+$", prefix)):
        return None
    return f"{prefix}/{filename}" if prefix else filename


def upload_basename(filename, title, media_path):
    from ffmpeg_jobs import sanitize_download_basename, vod_title_from_sidecar

    stem = os.path.splitext(os.path.basename(filename or ""))[0]
    side = vod_title_from_sidecar(media_path) if media_path else ""
    chosen = ""
    for candidate in (side, title):
        text = (candidate or "").strip()
        if not text or _ID_NAME.match(text):
            continue
        if text.lower() == stem.lower() and _ID_NAME.match(stem):
            continue
        chosen = text
        break
    if not chosen:
        chosen = stem or "video"
    base = sanitize_download_basename(chosen)
    if base.lower().endswith(".mp4"):
        return base
    return base + ".mp4"


def _object_is_absent(client, bucket, key):
    from botocore.exceptions import ClientError

    try:
        client.head_object(Bucket=bucket, Key=key)
    except ClientError as e:
        status = int((e.response or {}).get("ResponseMetadata", {}).get("HTTPStatusCode") or 0)
        code = str((e.response or {}).get("Error", {}).get("Code") or "")
        if status == 404 or code in ("404", "NoSuchKey", "NotFound"):
            return True
        return None
    except Exception:
        return None
    return False


def vacant_object_key(client, bucket, prefix, basename):
    stem, ext = os.path.splitext(basename)
    for n in range(1, 26):
        name = basename if n == 1 else f"{stem} ({n}){ext}"
        key = object_key(prefix, name)
        if not key:
            return None
        absent = _object_is_absent(client, bucket, key)
        if absent is False:
            continue
        return key
    return None


# Resolve, check and connect to the same address, so a DNS change after hosts_ok() gains nothing.
def _only_public_addresses(client):
    from botocore.awsrequest import AWSHTTPConnection, AWSHTTPConnectionPool, AWSHTTPSConnection, AWSHTTPSConnectionPool
    from urllib3.exceptions import NewConnectionError

    class PublicOnly:
        def _new_conn(self):
            name = self._dns_host
            try:
                found = socket.getaddrinfo(name.strip("[]"), self.port, type=socket.SOCK_STREAM)
            except OSError as e:
                raise NewConnectionError(self, f"Could not resolve host: {e}") from e
            addresses = list(dict.fromkeys(info[4][0] for info in found))
            if not addresses or not all(_ip_is_public(a) for a in addresses):
                raise NewConnectionError(self, "s3_endpoint_rejected")
            # The real name goes back afterwards because TLS checks the certificate against it.
            try:
                for n, address in enumerate(addresses, 1):
                    self._dns_host = address
                    try:
                        return super()._new_conn()
                    except Exception:
                        if n == len(addresses):
                            raise
            finally:
                self._dns_host = name

    class PublicHTTP(PublicOnly, AWSHTTPConnection):
        pass

    class PublicHTTPS(PublicOnly, AWSHTTPSConnection):
        pass

    class PublicHTTPPool(AWSHTTPConnectionPool):
        ConnectionCls = PublicHTTP

    class PublicHTTPSPool(AWSHTTPSConnectionPool):
        ConnectionCls = PublicHTTPS

    manager = client._endpoint.http_session._manager
    manager.pool_classes_by_scheme = {"http": PublicHTTPPool, "https": PublicHTTPSPool}
    return client


def make_client(row):
    import boto3
    from botocore.config import Config as BotoConfig

    if not hosts_ok(row):
        raise ValueError("s3_endpoint_rejected")
    endpoint = _normalise_endpoint(row.get("endpoint") or "")
    region = (row.get("region") or "").strip() or "us-east-1"
    client = boto3.client(
        "s3",
        endpoint_url=endpoint,
        region_name=region,
        aws_access_key_id=row.get("access_key") or "",
        aws_secret_access_key=row.get("secret_key") or "",
        config=BotoConfig(
            # No proxy from the environment: it would resolve names for us, unchecked.
            proxies={},
            s3={"addressing_style": "path" if int(1 if row.get("path_style") is None else row.get("path_style")) else "virtual"}
        ),
    )
    return _only_public_addresses(client)


async def set_title(pool, job_id, title):
    title = (title or "")[:255]
    async with pool.acquire() as conn:
        async with conn.cursor() as cur:
            await cur.execute(
                "UPDATE user_s3_uploads SET title = %s WHERE id = %s",
                (title, job_id),
            )
            await conn.commit()


async def set_job(pool, job_id, status, object_key=None, error=None):
    async with pool.acquire() as conn:
        async with conn.cursor() as cur:
            await cur.execute(
                "UPDATE user_s3_uploads SET status = %s, object_key = %s, error_message = %s WHERE id = %s",
                (status, object_key, error, job_id),
            )
            await conn.commit()


async def set_progress(pool, job_id, sent, total):
    sent = int(sent or 0)
    total = int(total or 0)
    pct = round((100.0 * sent / total), 1) if total > 0 else 0.0
    try:
        async with pool.acquire() as conn:
            async with conn.cursor() as cur:
                await cur.execute(
                    "UPDATE user_s3_uploads SET bytes_sent = %s, bytes_total = %s, progress_percent = %s WHERE id = %s",
                    (sent, total, pct, job_id),
                )
                await conn.commit()
    except Exception as e:
        logger.warning(f"Could not store S3 progress for job {job_id}: {e}")
    return pct


async def claim_job(pool, job_id):
    async with pool.acquire() as conn:
        async with conn.cursor() as cur:
            await cur.execute(
                "UPDATE user_s3_uploads SET status = 'uploading', error_message = NULL "
                "WHERE id = %s AND status IN ('queued', 'pulling')",
                (job_id,),
            )
            await conn.commit()
            return cur.rowcount == 1


async def mark_waiting_on_pull(pool, job_id, pull):
    """Job stays 'pulling' while the shared Twitch pull runs; mirror its progress."""
    pull = pull or {}
    async with pool.acquire() as conn:
        async with conn.cursor() as cur:
            await cur.execute(
                """
                UPDATE user_s3_uploads
                SET status = 'pulling', error_message = NULL, bytes_sent = %s, bytes_total = %s,
                    progress_percent = %s, updated_at = NOW()
                WHERE id = %s AND status IN ('queued', 'pulling')
                """,
                (int(pull.get("bytes_sent") or 0), int(pull.get("bytes_total") or 0),
                 float(pull.get("progress_percent") or 0), job_id),
            )
            await conn.commit()


async def fail_stale_jobs(pool):
    async with pool.acquire() as conn:
        async with conn.cursor() as cur:
            await cur.execute(
                """
                UPDATE user_s3_uploads
                SET status = 'failed', error_message = 'stale_progress'
                WHERE status = 'uploading'
                  AND updated_at < (NOW() - INTERVAL 1800 SECOND)
                """
            )
            n = cur.rowcount
            await conn.commit()
    if n:
        logger.warning(f"Marked {n} stale S3 job(s) as failed")


def upload_file_sync(client, path, bucket, key, size, progress_state):
    from boto3.s3.transfer import TransferConfig

    def cb(n):
        progress_state["sent"] = progress_state.get("sent", 0) + n

    from ffmpeg_jobs import content_disposition_attachment

    extra = {
        "ContentType": "video/mp4",
        "ContentDisposition": content_disposition_attachment(os.path.basename(key)),
    }
    client.upload_file(
        path,
        bucket,
        key,
        ExtraArgs=extra,
        Config=TransferConfig(
            multipart_threshold=CHUNK,
            multipart_chunksize=CHUNK,
            max_concurrency=4,
        ),
        Callback=cb,
    )


async def process_one(pool, skip_ids):
    skip_sql = ""
    params = []
    if skip_ids:
        skip_sql = "AND u.id NOT IN (" + ", ".join(["%s"] * len(skip_ids)) + ")"
        params = list(skip_ids)
    async with pool.acquire() as conn:
        async with conn.cursor(aiomysql.DictCursor) as cur:
            await cur.execute(
                f"""
                SELECT u.id AS job_id, u.user_id, u.filename, u.title, u.status AS job_status,
                       u.source, u.twitch_video_id,
                       u.destination,
                       IF(u.destination = 'watched', w.endpoint, s.endpoint) AS endpoint,
                       IF(u.destination = 'watched', w.region, s.region) AS region,
                       IF(u.destination = 'watched', w.bucket, s.bucket) AS bucket,
                       IF(u.destination = 'watched', w.prefix, s.prefix) AS prefix,
                       IF(u.destination = 'watched', w.access_key, s.access_key) AS access_key,
                       IF(u.destination = 'watched', w.secret_key, s.secret_key) AS secret_key,
                       IF(u.destination = 'watched', w.path_style, s.path_style) AS path_style,
                       usr.username
                FROM user_s3_uploads u
                LEFT JOIN user_s3_settings s ON s.user_id = u.user_id
                LEFT JOIN watched_recordings r ON r.user_id = u.user_id AND r.filename = u.filename
                LEFT JOIN user_s3_channel_settings w ON w.user_id = u.user_id AND w.channel_login = r.channel_login
                JOIN users usr ON usr.id = u.user_id
                WHERE (u.status = 'queued' OR (u.status = 'pulling' AND u.source = 'twitch_vod'))
                  AND (u.destination = 'watched' OR (
                      s.endpoint IS NOT NULL AND s.endpoint != ''
                      AND s.bucket IS NOT NULL AND s.bucket != ''
                      AND s.access_key IS NOT NULL AND s.access_key != ''
                      AND s.secret_key IS NOT NULL AND s.secret_key != ''))
                  {skip_sql}
                ORDER BY u.id ASC
                LIMIT 1
                """,
                params,
            )
            job = await cur.fetchone()
    if not job:
        if not skip_ids:
            logger.info("No queued user S3 VOD copies")
        return None

    job_id = job["job_id"]
    username = job["username"]
    filename = job["filename"]
    twitch_video_id = (job.get("twitch_video_id") or "").strip()
    is_twitch_vod = (job.get("source") or "stream") == "twitch_vod"
    if not SAFE_USER.match(username or "") or not _safe_filename(filename):
        await set_job(pool, job_id, "failed", error="unsafe_path")
        return True
    if job.get("destination") == "watched" and not all(job.get(k) for k in ("endpoint", "bucket", "access_key", "secret_key")):
        await set_job(pool, job_id, "failed", error="custom_bucket_removed")
        return True
    if not endpoint_ok(job.get("endpoint") or ""):
        await set_job(pool, job_id, "failed", error="bad_endpoint")
        return True
    path = os.path.join(VOD_ROOT, username, filename)
    if not is_twitch_vod and not os.path.isfile(path):
        recorded = os.path.join(RECORDER_ROOT, username, filename)
        if os.path.isfile(recorded):
            path = recorded
    if is_twitch_vod:
        if not twitch_video_id:
            await set_job(pool, job_id, "failed", error="missing_twitch_video_id")
            return True
        gate, info = await pull_gate(
            pool, job["user_id"], username, twitch_video_id, job.get("title") or "", path,
            waiting=job.get("job_status") == "pulling",
        )
        if gate == "failed":
            await set_job(pool, job_id, "failed", error=f"twitch_pull_failed:{info}"[:500])
            logger.error(f"Twitch pull for S3 job {job_id} ({twitch_video_id}) failed: {info}")
            return True
        if gate == "waiting":
            await mark_waiting_on_pull(pool, job_id, info)
            logger.info(f"S3 job {job_id} waiting on Twitch VOD {twitch_video_id} download")
            skip_ids.add(job_id)
            return "waiting"
    elif not os.path.isfile(path):
        logger.info(f"{username}/{filename} is not on this stream host; leaving queued")
        skip_ids.add(job_id)
        return "skipped"
    upload_name = upload_basename(filename, job.get("title") or "", path)
    logger.info(f"Starting S3 copy job {job_id} for {username} ({filename})")
    if not await claim_job(pool, job_id):
        return True
    size = os.path.getsize(path)
    await set_progress(pool, job_id, 0, size)
    progress_state = {"sent": 0}
    stop = asyncio.Event()

    async def ticker():
        last = -1
        while not stop.is_set():
            sent = int(progress_state.get("sent") or 0)
            if sent != last:
                last = sent
                await set_progress(pool, job_id, sent, size)
                logger.info(f"Job {job_id} S3 upload {round(100.0 * sent / size, 1) if size else 0}% ({sent}/{size})")
            try:
                await asyncio.wait_for(stop.wait(), timeout=2)
            except asyncio.TimeoutError:
                pass

    tick = asyncio.create_task(ticker())
    try:
        client = make_client(job)
        key = vacant_object_key(client, job["bucket"], job.get("prefix") or "", upload_name)
        if not key:
            stop.set()
            await tick
            await set_job(pool, job_id, "failed", error="bad_key")
            return True
        await set_title(pool, job_id, os.path.splitext(os.path.basename(key))[0])
        await asyncio.to_thread(upload_file_sync, client, path, job["bucket"], key, size, progress_state)
    except Exception as e:
        stop.set()
        await tick
        err = str(e)[:500]
        logger.error(f"S3 copy failed for job {job_id}: {err}")
        await set_job(pool, job_id, "failed", error=err)
        return True
    stop.set()
    await tick
    await set_progress(pool, job_id, size, size)
    await set_job(pool, job_id, "done", object_key=key)
    logger.info(f"Copied job {job_id} for {username} to {key}")
    return True


async def main():
    lock_fh = open(LOCK_PATH, "a+")
    if fcntl is not None:
        try:
            fcntl.flock(lock_fh.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            logger.info("Another S3 VOD copier is already running")
            lock_fh.close()
            return
    if not DB_HOST or not DB_USER or not DB_PASS:
        logger.error("Missing SQL_HOST / SQL_USER / SQL_PASSWORD")
        return
    try:
        pool = await aiomysql.create_pool(
            host=DB_HOST,
            user=DB_USER,
            password=DB_PASS,
            db=DB_NAME,
            autocommit=True,
        )
    except Exception as e:
        logger.error(f"Failed to connect to database: {e}")
        return
    try:
        await fail_stale_jobs(pool)
        skip_ids = set()
        while True:
            result = await process_one(pool, skip_ids)
            if result is None:
                break
    except Exception as e:
        logger.error(f"S3 copier error: {e}")
    finally:
        pool.close()
        await pool.wait_closed()
        if fcntl is not None:
            try:
                fcntl.flock(lock_fh.fileno(), fcntl.LOCK_UN)
            except OSError:
                pass
        lock_fh.close()


if __name__ == "__main__":
    asyncio.run(main())
