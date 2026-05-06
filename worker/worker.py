import json
import os
import shutil
import subprocess
import sys
import time
import tempfile
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

import mysql.connector
import pika


APP_ROOT = Path(os.getenv("APP_ROOT", "/app"))
PUBLIC_ROOT = APP_ROOT / "public"
QUEUE_NAME = os.getenv("RABBITMQ_QUEUE", "video_transcoding")
THUMBNAILS_DIR = PUBLIC_ROOT / "storage" / "thumbnails"
PREVIEWS_DIR = PUBLIC_ROOT / "storage" / "previews"


def now() -> str:
    return datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S")


def log(message: str) -> None:
    print(f"[worker] {message}", flush=True)


def db_config() -> dict[str, Any]:
    return {
        "host": os.getenv("MYSQL_HOST", "mysql"),
        "port": int(os.getenv("MYSQL_PORT", "3306")),
        "database": os.getenv("MYSQL_DATABASE", "video_hls_demo"),
        "user": os.getenv("MYSQL_USER", "video_app"),
        "password": os.getenv("MYSQL_PASSWORD", "video_app_password"),
    }


def connect_db():
    return mysql.connector.connect(**db_config())


def update_video(video_id: str, changes: dict[str, Any]) -> dict[str, Any] | None:
    allowed_fields = {
        "title",
        "original_filename",
        "original_path",
        "hls_playlist_path",
        "thumbnail_path",
        "preview_path",
        "status",
        "progress_percent",
        "hls_segment_count",
        "duration_seconds",
        "ffmpeg_log",
        "queued_at",
        "processing_started_at",
        "processed_at",
    }
    fields = [field for field in changes if field in allowed_fields]
    if not fields:
        return find_video(video_id)

    assignments = ", ".join(f"{field} = %({field})s" for field in fields)
    query = f"UPDATE videos SET {assignments}, updated_at = %(updated_at)s WHERE id = %(id)s"
    params = {field: changes[field] for field in fields}
    params["updated_at"] = now()
    params["id"] = video_id

    connection = connect_db()
    try:
        cursor = connection.cursor()
        cursor.execute(query, params)
        connection.commit()
        if cursor.rowcount == 0:
            return None
    finally:
        connection.close()

    return find_video(video_id)


def find_video(video_id: str) -> dict[str, Any] | None:
    connection = connect_db()
    try:
        cursor = connection.cursor(dictionary=True)
        cursor.execute("SELECT * FROM videos WHERE id = %s LIMIT 1", (video_id,))
        row = cursor.fetchone()
        return dict(row) if row is not None else None
    finally:
        connection.close()


def probe_duration(path: Path) -> float | None:
    process = subprocess.run(
        [
            "ffprobe",
            "-v",
            "error",
            "-show_entries",
            "format=duration",
            "-of",
            "default=noprint_wrappers=1:nokey=1",
            str(path),
        ],
        capture_output=True,
        text=True,
    )

    try:
        duration = float(process.stdout.strip())
    except ValueError:
        return None

    return duration if duration > 0 else None


def current_progress(video_id: str) -> int:
    video = find_video(video_id)
    if video is None:
        return 0

    try:
        return int(video.get("progress_percent") or 0)
    except (TypeError, ValueError):
        return 0


def update_progress(video_id: str, percent: int) -> None:
    percent = max(0, min(100, percent))
    if percent > current_progress(video_id):
        update_video(video_id, {"progress_percent": percent})


def generate_thumbnail(video_id: str, original_path: Path, duration: float | None) -> str | None:
    THUMBNAILS_DIR.mkdir(parents=True, exist_ok=True)
    thumbnail_path = THUMBNAILS_DIR / f"{video_id}.jpg"
    timestamp = max(0.1, (duration or 1.0) / 2)

    command = [
        "ffmpeg",
        "-y",
        "-ss",
        f"{timestamp:.3f}",
        "-i",
        str(original_path),
        "-frames:v",
        "1",
        "-q:v",
        "3",
        str(thumbnail_path),
    ]

    process = subprocess.run(command, capture_output=True, text=True)
    if process.returncode != 0 or not thumbnail_path.is_file():
        log(f"thumbnail generation failed for video_id={video_id}: {process.stderr.strip()}")
        return None

    return f"storage/thumbnails/{video_id}.jpg"


def concat_file_line(path: Path) -> str:
    return "file '" + str(path).replace("'", "'\\''") + "'"


def preview_segments(duration: float) -> list[tuple[float, float]]:
    if duration <= 30:
        return [(0.0, max(0.1, duration))]

    segment_length = 3.0
    segment_count = 10
    max_start = max(0.0, duration - segment_length)
    interval = max_start / (segment_count - 1)

    return [
        (interval * index, segment_length)
        for index in range(segment_count)
    ]


def generate_preview(video_id: str, original_path: Path, duration: float | None) -> tuple[str | None, str]:
    output_lines = ["", "# Preview generation"]

    if duration is None or duration <= 0:
        return None, "\n".join([*output_lines, "Could not determine source duration for preview."]).strip()

    PREVIEWS_DIR.mkdir(parents=True, exist_ok=True)
    preview_path = PREVIEWS_DIR / f"{video_id}.mp4"
    segments = preview_segments(duration)

    with tempfile.TemporaryDirectory(prefix=f"preview-{video_id}-") as temp_dir_name:
        temp_dir = Path(temp_dir_name)
        chunk_paths: list[Path] = []

        for index, (start, length) in enumerate(segments):
            chunk_path = temp_dir / f"chunk_{index:03d}.mp4"
            command = [
                "ffmpeg",
                "-y",
                "-ss",
                f"{start:.3f}",
                "-t",
                f"{length:.3f}",
                "-i",
                str(original_path),
                "-an",
                "-vf",
                "scale=trunc(iw/2)*2:trunc(ih/2)*2",
                "-codec:v",
                "libx264",
                "-preset",
                "veryfast",
                "-crf",
                "28",
                "-pix_fmt",
                "yuv420p",
                str(chunk_path),
            ]
            output_lines.append("$ " + " ".join(command))
            process = subprocess.run(command, capture_output=True, text=True)
            if process.stdout.strip():
                output_lines.append(process.stdout.strip())
            if process.stderr.strip():
                output_lines.append(process.stderr.strip())

            if process.returncode != 0 or not chunk_path.is_file():
                output_lines.append(f"Preview chunk {index + 1}/{len(segments)} failed.")
                return None, "\n".join(output_lines).strip()

            chunk_paths.append(chunk_path)
            update_progress(video_id, 91 + int(((index + 1) / len(segments)) * 6))

        concat_list = temp_dir / "concat.txt"
        concat_list.write_text("\n".join(concat_file_line(path) for path in chunk_paths) + "\n", encoding="utf-8")
        command = [
            "ffmpeg",
            "-y",
            "-f",
            "concat",
            "-safe",
            "0",
            "-i",
            str(concat_list),
            "-an",
            "-codec:v",
            "libx264",
            "-preset",
            "veryfast",
            "-crf",
            "28",
            "-pix_fmt",
            "yuv420p",
            "-movflags",
            "+faststart",
            str(preview_path),
        ]
        output_lines.append("$ " + " ".join(command))
        update_progress(video_id, 98)
        process = subprocess.run(command, capture_output=True, text=True)
        if process.stdout.strip():
            output_lines.append(process.stdout.strip())
        if process.stderr.strip():
            output_lines.append(process.stderr.strip())

        if process.returncode != 0 or not preview_path.is_file():
            output_lines.append("Preview concat failed.")
            return None, "\n".join(output_lines).strip()

    update_progress(video_id, 99)
    return f"storage/previews/{video_id}.mp4", "\n".join(output_lines).strip()


def run_ffmpeg(video_id: str, video: dict[str, Any]) -> tuple[bool, str]:
    original_path = PUBLIC_ROOT / str(video.get("original_path", ""))
    playlist_path = PUBLIC_ROOT / str(video.get("hls_playlist_path", ""))
    output_dir = playlist_path.parent
    segment_pattern = output_dir / "segment_%03d.ts"

    if not original_path.is_file():
        return False, f"Original video file was not found: {original_path}"

    output_dir.mkdir(parents=True, exist_ok=True)
    duration = probe_duration(original_path)
    if duration is not None and duration > 0:
        duration_seconds = max(1, int(round(duration)))
        update_video(video_id, {"duration_seconds": duration_seconds})

    thumbnail_path = generate_thumbnail(video_id, original_path, duration)
    if thumbnail_path is not None:
        update_video(video_id, {"thumbnail_path": thumbnail_path})

    for existing_file in output_dir.glob("*"):
        if existing_file.is_file():
            existing_file.unlink()
        elif existing_file.is_dir():
            shutil.rmtree(existing_file)

    command = [
        "ffmpeg",
        "-y",
        "-i",
        str(original_path),
        "-progress",
        "pipe:1",
        "-nostats",
        "-codec:v",
        "libx264",
        "-preset",
        "veryfast",
        "-codec:a",
        "aac",
        "-hls_time",
        "10",
        "-hls_playlist_type",
        "vod",
        "-hls_segment_filename",
        str(segment_pattern),
        str(playlist_path),
    ]

    command_line = "$ " + " ".join(command)
    output_lines = [command_line]
    last_progress = current_progress(video_id)

    process = subprocess.Popen(
        command,
        stdout=subprocess.PIPE,
        stderr=subprocess.STDOUT,
        text=True,
        bufsize=1,
    )

    assert process.stdout is not None

    for line in process.stdout:
        clean_line = line.rstrip()
        if clean_line:
            output_lines.append(clean_line)

        if duration is None or not clean_line.startswith("out_time_ms="):
            continue

        try:
            out_time_ms = int(clean_line.split("=", 1)[1])
        except ValueError:
            continue

        percent = max(1, min(90, int((out_time_ms / 1_000_000) / duration * 90)))
        if percent >= last_progress + 5:
            last_progress = percent
            update_video(video_id, {"progress_percent": percent})

    return_code = process.wait()
    log_output = "\n".join(output_lines).strip()

    hls_success = return_code == 0 and playlist_path.is_file()
    if not hls_success:
        return False, log_output

    segment_count = len(list(output_dir.glob("segment_*.ts")))
    update_video(video_id, {"hls_segment_count": segment_count})

    update_progress(video_id, 90)
    preview_path, preview_log = generate_preview(video_id, original_path, duration)
    if preview_log:
        log_output = "\n".join([log_output, preview_log]).strip()

    if preview_path is not None:
        update_video(video_id, {"preview_path": preview_path})
    else:
        log(f"preview generation failed for video_id={video_id}")
        update_progress(video_id, 99)

    return True, log_output


def process_video(video_id: str) -> None:
    log(f"received job for video_id={video_id}")

    video = update_video(video_id, {
        "status": "processing",
        "progress_percent": 1,
        "preview_path": None,
        "processing_started_at": now(),
        "ffmpeg_log": "",
    })

    if video is None:
        log(f"video_id={video_id} not found, acking job")
        return

    success, ffmpeg_log = run_ffmpeg(video_id, video)
    update_video(video_id, {
        "status": "ready" if success else "failed",
        "progress_percent": 100 if success else current_progress(video_id),
        "ffmpeg_log": ffmpeg_log,
        "processed_at": now(),
    })

    log(f"finished video_id={video_id} status={'ready' if success else 'failed'}")


def connect() -> pika.BlockingConnection:
    host = os.getenv("RABBITMQ_HOST", "rabbitmq")
    port = int(os.getenv("RABBITMQ_PORT", "5672"))
    user = os.getenv("RABBITMQ_USER", "guest")
    password = os.getenv("RABBITMQ_PASSWORD", "guest")
    credentials = pika.PlainCredentials(user, password)
    parameters = pika.ConnectionParameters(host=host, port=port, credentials=credentials, heartbeat=600)

    for attempt in range(1, 31):
        try:
            return pika.BlockingConnection(parameters)
        except pika.exceptions.AMQPConnectionError as exc:
            log(f"RabbitMQ is not ready yet, retry {attempt}/30: {exc}")
            time.sleep(2)

    raise RuntimeError("Could not connect to RabbitMQ")


def main() -> int:
    connection = connect()
    channel = connection.channel()
    channel.queue_declare(queue=QUEUE_NAME, durable=True)
    channel.basic_qos(prefetch_count=1)

    def callback(ch, method, properties, body) -> None:
        try:
            payload = json.loads(body.decode("utf-8"))
            video_id = str(payload["video_id"])
            process_video(video_id)
        except Exception as exc:
            log(f"job failed unexpectedly: {exc}")
        finally:
            ch.basic_ack(delivery_tag=method.delivery_tag)

    channel.basic_consume(queue=QUEUE_NAME, on_message_callback=callback)
    log(f"waiting for jobs on queue={QUEUE_NAME}")
    channel.start_consuming()
    return 0


if __name__ == "__main__":
    sys.exit(main())
