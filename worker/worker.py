import json
import os
import shutil
import subprocess
import sys
import tempfile
import time
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

import fcntl
import pika


APP_ROOT = Path(os.getenv("APP_ROOT", "/app"))
PUBLIC_ROOT = APP_ROOT / "public"
DATA_FILE = APP_ROOT / "data" / "videos.json"
LOCK_FILE = APP_ROOT / "data" / "videos.json.lock"
QUEUE_NAME = os.getenv("RABBITMQ_QUEUE", "video_transcoding")
THUMBNAILS_DIR = PUBLIC_ROOT / "storage" / "thumbnails"


def now() -> str:
    return datetime.now(timezone.utc).isoformat()


def log(message: str) -> None:
    print(f"[worker] {message}", flush=True)


def load_videos() -> list[dict[str, Any]]:
    if not DATA_FILE.exists():
        return []

    raw = DATA_FILE.read_text(encoding="utf-8").strip()
    if raw == "":
        return []

    data = json.loads(raw)
    return data if isinstance(data, list) else []


def save_videos(videos: list[dict[str, Any]]) -> None:
    DATA_FILE.parent.mkdir(parents=True, exist_ok=True)

    with tempfile.NamedTemporaryFile("w", encoding="utf-8", dir=DATA_FILE.parent, delete=False) as temp_file:
        json.dump(videos, temp_file, ensure_ascii=False, indent=4)
        temp_file.write("\n")
        temp_name = temp_file.name

    os.replace(temp_name, DATA_FILE)


def update_video(video_id: str, changes: dict[str, Any]) -> dict[str, Any] | None:
    LOCK_FILE.parent.mkdir(parents=True, exist_ok=True)

    with LOCK_FILE.open("a+") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        try:
            videos = load_videos()
            updated = None

            for index, video in enumerate(videos):
                if video.get("id") != video_id:
                    continue

                video.update(changes)
                video["updated_at"] = now()
                videos[index] = video
                updated = video
                break

            if updated is not None:
                save_videos(videos)

            return updated
        finally:
            fcntl.flock(lock, fcntl.LOCK_UN)


def find_video(video_id: str) -> dict[str, Any] | None:
    for video in load_videos():
        if video.get("id") == video_id:
            return video

    return None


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


def run_ffmpeg(video_id: str, video: dict[str, Any]) -> tuple[bool, str]:
    original_path = PUBLIC_ROOT / str(video.get("original_path", ""))
    playlist_path = PUBLIC_ROOT / str(video.get("hls_playlist_path", ""))
    output_dir = playlist_path.parent
    segment_pattern = output_dir / "segment_%03d.ts"

    if not original_path.is_file():
        return False, f"Original video file was not found: {original_path}"

    output_dir.mkdir(parents=True, exist_ok=True)
    duration = probe_duration(original_path)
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

        percent = max(1, min(99, int((out_time_ms / 1_000_000) / duration * 100)))
        if percent >= last_progress + 5:
            last_progress = percent
            update_video(video_id, {"progress_percent": percent})

    return_code = process.wait()
    log_output = "\n".join(output_lines).strip()

    return return_code == 0 and playlist_path.is_file(), log_output


def process_video(video_id: str) -> None:
    log(f"received job for video_id={video_id}")

    video = update_video(video_id, {
        "status": "processing",
        "progress_percent": 1,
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
