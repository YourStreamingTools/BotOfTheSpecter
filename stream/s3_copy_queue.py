# Queues finished recordings for the S3 copier (s3_vod_uploader.py). Used by stream.py and twitch-recorder.py.
import os

import aiomysql

MISSING_TABLE = 1146


def _has_bucket(row, prefix=""):
    return all(str(row.get(prefix + k) or "").strip() for k in ("endpoint", "bucket", "access_key", "secret_key"))


async def _user_id(cur, username):
    await cur.execute("SELECT id FROM users WHERE username = %s LIMIT 1", (username,))
    row = await cur.fetchone()
    return int(row["id"]) if row else None


# Remember that this file is another channel's stream, so its S3 copy can go to a different bucket.
async def mark_watched_recording(conn, username, filename, channel):
    try:
        async with conn.cursor(aiomysql.DictCursor) as cur:
            user_id = await _user_id(cur, username)
            if user_id is None:
                return
            await cur.execute(
                "INSERT IGNORE INTO watched_recordings (user_id, filename, channel_login) VALUES (%s, %s, %s)",
                (user_id, filename, channel),
            )
        await conn.commit()
    except aiomysql.ProgrammingError as e:
        if e.args[0] != MISSING_TABLE:
            raise


# Which bucket an automatic copy goes to, or None when automatic copies are off or no bucket is connected.
async def _auto_destination(cur, user_id, channel):
    await cur.execute(
        "SELECT endpoint, bucket, access_key, secret_key, auto_copy FROM user_s3_settings WHERE user_id = %s LIMIT 1",
        (user_id,),
    )
    default = await cur.fetchone() or {}
    if not channel:
        return "default" if default.get("auto_copy") and _has_bucket(default) else None
    try:
        await cur.execute(
            "SELECT mode, endpoint, bucket, access_key, secret_key, auto_copy "
            "FROM user_s3_channel_settings WHERE user_id = %s AND channel_login = %s LIMIT 1",
            (user_id, channel),
        )
        custom = await cur.fetchone() or {}
    except aiomysql.ProgrammingError as e:
        if e.args[0] != MISSING_TABLE:
            raise
        return None
    if not custom.get("auto_copy"):
        return None
    if custom.get("mode") == "custom":
        return "watched" if _has_bucket(custom) else None
    return "default" if _has_bucket(default) else None


# channel is the other channel that was recorded, empty for the user's own stream.
# Returns the destination queued, or None when there was nothing to do. Database errors are raised so the caller can retry.
async def queue_s3_copy(conn, username, filename, title, channel=""):
    async with conn.cursor(aiomysql.DictCursor) as cur:
        user_id = await _user_id(cur, username)
        if user_id is None:
            return None
        destination = await _auto_destination(cur, user_id, channel)
        if destination is None:
            return None
        await cur.execute(
            """
            SELECT id FROM user_s3_uploads
            WHERE user_id = %s AND filename = %s AND status IN ('queued','pulling','uploading','done')
            LIMIT 1
            """,
            (user_id, filename),
        )
        if await cur.fetchone():
            return None
        title = (title or os.path.splitext(filename)[0])[:180]
        if destination == "default":
            await cur.execute(
                "INSERT INTO user_s3_uploads (user_id, filename, title, status) VALUES (%s, %s, %s, 'queued')",
                (user_id, filename, title),
            )
        else:
            await cur.execute(
                "INSERT INTO user_s3_uploads (user_id, filename, title, status, destination) VALUES (%s, %s, %s, 'queued', %s)",
                (user_id, filename, title, destination),
            )
    await conn.commit()
    return destination
