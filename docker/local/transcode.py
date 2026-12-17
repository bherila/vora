"""Disposable local S3/ffmpeg worker; never connects to configured production storage."""

from datetime import datetime, timezone
import base64
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import time

from cryptography.hazmat.primitives.ciphers import Cipher, algorithms, modes
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from cryptography.hazmat.primitives.padding import PKCS7
import boto3
from botocore.client import Config
from botocore.exceptions import ClientError

ENDPOINT = "http://127.0.0.1:19000"
SOURCE = "vora-staging-videos"
OUTPUT = "vora-staging-hls"
FRAME_REQUESTS = "frame-requests/"
SCENE_THRESHOLD = 0.25


def client():
    return boto3.client(
        "s3", endpoint_url=ENDPOINT, aws_access_key_id="vora-local-staging",
        aws_secret_access_key="disposable-storage-password", region_name="us-east-1",
        config=Config(s3={"addressing_style": "path"}, connect_timeout=3, read_timeout=10),
    )


def exists(s3, bucket, key):
    try:
        s3.head_object(Bucket=bucket, Key=key)
        return True
    except ClientError as error:
        if error.response["Error"]["Code"] in ("404", "NoSuchKey", "NotFound"):
            return False
        raise


def fixture_kek():
    return AESGCM(base64.b64decode(os.environ["HLS_KEKS"].removeprefix("fixture:"), validate=True))


def transform_segments(rendition, key, iv, encrypt):
    for artifact in [rendition / "init.mp4", *rendition.glob("*.m4s")]:
        data = artifact.read_bytes()
        cipher = Cipher(algorithms.AES(key), modes.CBC(iv))
        if encrypt:
            pad = PKCS7(128).padder()
            ctx = cipher.encryptor()
            data = ctx.update(pad.update(data) + pad.finalize()) + ctx.finalize()
        else:
            ctx = cipher.decryptor()
            pad = PKCS7(128).unpadder()
            data = pad.update(ctx.update(data) + ctx.finalize()) + pad.finalize()
        artifact.write_bytes(data)


def encrypt_fixture(s3, content_id, rendition):
    """Match the Go worker's envelope and playlist format for browser tests."""
    if not os.environ.get("HLS_KEKS"):
        return {"method": "NONE"}
    dk_id, key, iv, nonce = os.urandom(8).hex(), os.urandom(16), os.urandom(16), os.urandom(12)
    sealed = fixture_kek().encrypt(nonce, key, f"{content_id}|{dk_id}".encode())
    put_json(s3, f"by-id/{content_id}/keys/{dk_id}.json", {
        "v": 1, "alg": "A256GCM", "kek": "fixture",
        "nonce": base64.b64encode(nonce).decode(), "ct": base64.b64encode(sealed).decode(),
    })
    transform_segments(rendition, key, iv, True)
    path = rendition / "index.m3u8"
    key_tag = f'#EXT-X-KEY:METHOD=AES-128,URI="keys/{dk_id}.key",IV=0x{iv.hex()}\n'
    path.write_text(path.read_text().replace("#EXT-X-MAP:", key_tag + "#EXT-X-MAP:"))
    return {"method": "AES-128", "dk": dk_id, "kek": "fixture"}


def decrypt_fixture(s3, content_id, playlist):
    body = playlist.read_text()
    match = re.search(r'^#EXT-X-KEY:METHOD=AES-128,URI="keys/([0-9a-f]{16})\.key",IV=0x([0-9a-f]{32})\n', body, re.MULTILINE)
    if not match:
        return
    dk_id, iv = match.groups()
    envelope = json.loads(s3.get_object(Bucket=OUTPUT, Key=f"by-id/{content_id}/keys/{dk_id}.json")["Body"].read())
    key = fixture_kek().decrypt(base64.b64decode(envelope["nonce"]), base64.b64decode(envelope["ct"]), f"{content_id}|{dk_id}".encode())
    transform_segments(playlist.parent, key, bytes.fromhex(iv), False)
    playlist.write_text(body.replace(match.group(), ""))


def transcode(s3, key):
    mapping_key = "mappings/" + key + ".json"
    if exists(s3, OUTPUT, mapping_key):
        return
    with tempfile.TemporaryDirectory(prefix="vora-local-hls-") as temporary:
        root = Path(temporary)
        source = root / "source.mp4"
        s3.download_file(SOURCE, key, str(source))
        with source.open("rb") as source_bytes:
            content_id = "sha256:" + hashlib.file_digest(source_bytes, "sha256").hexdigest()
        rendition = root / "360p"
        rendition.mkdir()
        subprocess.run([
            "ffmpeg", "-hide_banner", "-loglevel", "error", "-i", str(source),
            "-vf", "scale='min(640,iw)':-2", "-c:v", "libx264", "-preset", "ultrafast",
            "-pix_fmt", "yuv420p", "-c:a", "aac", "-b:a", "96k", "-f", "hls",
            "-hls_time", "2", "-hls_playlist_type", "vod", "-hls_segment_type", "fmp4",
            "-hls_fmp4_init_filename", "init.mp4", "-hls_segment_filename",
            str(rendition / "seg_%04d.m4s"), str(rendition / "index.m3u8"),
        ], check=True, timeout=120)
        (root / "master.m3u8").write_text(
            "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1000000\n360p/index.m3u8\n"
        )
        encryption = encrypt_fixture(s3, content_id, rendition)
        for artifact in [*rendition.glob("*.mp4"), *rendition.glob("*.m4s"), rendition / "index.m3u8", root / "master.m3u8"]:
            relative = artifact.relative_to(root).as_posix()
            mime = "application/vnd.apple.mpegurl" if artifact.suffix == ".m3u8" else "video/mp4"
            s3.upload_file(str(artifact), OUTPUT, "by-id/" + content_id + "/" + relative,
                           ExtraArgs={"ContentType": mime})
        analyse(s3, source, root, content_id, encryption)
        s3.put_object(Bucket=OUTPUT, Key=mapping_key, ContentType="application/json", Body=json.dumps({
            "contentId": content_id, "hlsRoot": "by-id/" + content_id + "/master.m3u8",
        }).encode())
        print("Transcoded a disposable local reviewed video.", flush=True)


def probe(source):
    """Duration in seconds and the frame rate as an exact rational."""
    result = subprocess.run([
        "ffprobe", "-v", "error", "-select_streams", "v:0", "-show_entries",
        "stream=avg_frame_rate:format=duration", "-of", "json", str(source),
    ], check=True, capture_output=True, text=True, timeout=60)
    info = json.loads(result.stdout)
    return float(info["format"]["duration"]), info["streams"][0]["avg_frame_rate"]


def analyse(s3, source, root, content_id, encryption):
    """A small stand-in for the real transcoder's scene analysis (its SPEC
    §6a): hard cuts from FFmpeg's scene score, each with a thumbnail, written
    as scenes.json and pointed to from metadata.json. No black detection."""
    duration, frame_rate = probe(source)
    result = subprocess.run([
        "ffmpeg", "-hide_banner", "-nostats", "-i", str(source), "-an",
        "-vf", f"select='gt(scene,{SCENE_THRESHOLD})',metadata=print", "-f", "null", "-",
    ], capture_output=True, text=True, timeout=120)
    cuts = []
    for match in re.finditer(r"pts_time:([0-9.]+)\s*\n\[[^\]]*\]\s*lavfi\.scene_score=([0-9.]+)", result.stderr):
        seconds, score = float(match.group(1)), float(match.group(2))
        ms = int(seconds * 1000)
        thumbnail = root / f"scene-{ms}.jpg"
        subprocess.run([
            "ffmpeg", "-hide_banner", "-loglevel", "error", "-ss", f"{seconds + 0.001:.3f}", "-i", str(source),
            "-frames:v", "1", "-vf", "scale=320:-2", str(thumbnail),
        ], check=True, timeout=60)
        s3.upload_file(str(thumbnail), OUTPUT, f"by-id/{content_id}/scenes/{ms}.jpg", ExtraArgs={"ContentType": "image/jpeg"})
        cuts.append({"ms": ms, "score": round(score * 100, 1), "thumbnail": f"scenes/{ms}.jpg"})
    put_json(s3, f"by-id/{content_id}/scenes.json", {
        "schema": 1, "durationMs": int(duration * 1000), "cuts": cuts, "blackSegments": [], "truncated": False,
    })
    put_json(s3, f"by-id/{content_id}/metadata.json", {
        "contentId": content_id, "encryption": encryption,
        "source": {"durationSeconds": duration, "frameRate": frame_rate},
        "analysis": {"scenes": {"key": "scenes.json", "detectorVersion": 2}},
    })


def put_json(s3, key, value):
    s3.put_object(Bucket=OUTPUT, Key=key, ContentType="application/json", Body=json.dumps(value).encode())


def answer_frame_requests(s3):
    """A stand-in for the real frame worker (cmd/framegrabber): answer each
    frame-requests/<contentId>/<ms>.json with frames/<ms>_thumb.jpg and then
    frames/<ms>.jpg, cut from the HLS output, or frames/<ms>.error.json. Like
    the real worker it never deletes requests; the app does."""
    for page in s3.get_paginator("list_objects_v2").paginate(Bucket=SOURCE, Prefix=FRAME_REQUESTS):
        for entry in page.get("Contents", []):
            match = re.fullmatch(FRAME_REQUESTS + r"(sha256:[0-9a-f]{64})/([0-9]{1,9})\.json", entry["Key"])
            if match is None:
                continue
            content_id, ms = match.group(1), int(match.group(2))
            prefix = f"by-id/{content_id}/frames/{ms}"
            if exists(s3, OUTPUT, prefix + ".jpg") or exists(s3, OUTPUT, prefix + ".error.json"):
                continue
            extract_frame(s3, content_id, ms, prefix)


def extract_frame(s3, content_id, ms, prefix):
    with tempfile.TemporaryDirectory(prefix="vora-local-frame-") as temporary:
        root = Path(temporary)
        rendition = f"by-id/{content_id}/360p/"
        for page in s3.get_paginator("list_objects_v2").paginate(Bucket=OUTPUT, Prefix=rendition):
            for entry in page.get("Contents", []):
                s3.download_file(OUTPUT, entry["Key"], str(root / entry["Key"][len(rendition):]))
        full, thumb = root / "frame.jpg", root / "thumb.jpg"
        playlist = root / "index.m3u8"
        if playlist.exists():
            decrypt_fixture(s3, content_id, playlist)
            # A millisecond into the requested frame, as the app's seeks do.
            # Output-side seeking decodes from the start, which the HLS
            # demuxer needs; local fixtures are only seconds long.
            subprocess.run([
                "ffmpeg", "-hide_banner", "-loglevel", "error", "-i", str(playlist),
                "-ss", f"{(ms + 1) / 1000:.3f}", "-frames:v", "1", "-q:v", "3", str(full),
            ], timeout=60)
        if not full.exists():
            put_json(s3, prefix + ".error.json", {
                "error": "no frame at that time", "failedAt": datetime.now(timezone.utc).isoformat(),
            })
            print("Answered a disposable local frame request with an error.", flush=True)
            return
        subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", "-i", str(full), "-vf", "scale=320:-2", str(thumb)],
                       check=True, timeout=60)
        s3.upload_file(str(thumb), OUTPUT, prefix + "_thumb.jpg", ExtraArgs={"ContentType": "image/jpeg"})
        s3.upload_file(str(full), OUTPUT, prefix + ".jpg", ExtraArgs={"ContentType": "image/jpeg"})
        print("Answered a disposable local frame request.", flush=True)


def cleanup(s3):
    """Mirror the real transcoder's reference-counted cleanup: drop mappings
    whose source is gone, then any output tree no remaining mapping uses."""
    mappings = {}
    for page in s3.get_paginator("list_objects_v2").paginate(Bucket=OUTPUT, Prefix="mappings/"):
        for entry in page.get("Contents", []):
            body = s3.get_object(Bucket=OUTPUT, Key=entry["Key"])["Body"].read()
            mappings[entry["Key"]] = json.loads(body).get("contentId")
    orphaned = set()
    for mapping_key, content_id in mappings.items():
        source_key = mapping_key[len("mappings/"):-len(".json")]
        if not exists(s3, SOURCE, source_key):
            s3.delete_object(Bucket=OUTPUT, Key=mapping_key)
            orphaned.add(content_id)
    live = {content_id for key, content_id in mappings.items() if exists(s3, OUTPUT, key)}
    for content_id in orphaned - live:
        for page in s3.get_paginator("list_objects_v2").paginate(Bucket=OUTPUT, Prefix="by-id/" + content_id + "/"):
            for entry in page.get("Contents", []):
                s3.delete_object(Bucket=OUTPUT, Key=entry["Key"])
        print("Removed unreferenced disposable local HLS output.", flush=True)


def run():
    if os.environ.get("LOCAL_STAGING_ENABLED") != "1":
        raise SystemExit("Local staging opt-in is required.")
    s3 = client()
    while True:
        try:
            buckets = {entry["Name"] for entry in s3.list_buckets().get("Buckets", [])}
            for bucket in ["vora-staging-photos", SOURCE, OUTPUT]:
                if bucket not in buckets:
                    s3.create_bucket(Bucket=bucket)
            break
        except Exception:
            print("Waiting for the isolated local object store.", flush=True)
            time.sleep(2)
    print("Local staging buckets are ready.", flush=True)
    while True:
        try:
            for page in s3.get_paginator("list_objects_v2").paginate(Bucket=SOURCE, Prefix="uploads/reviewed/"):
                for entry in page.get("Contents", []):
                    transcode(s3, entry["Key"])
            answer_frame_requests(s3)
            cleanup(s3)
        except Exception as error:
            print("Local transcoder retry: " + type(error).__name__, flush=True)
        time.sleep(2)


if __name__ == "__main__":
    run()
