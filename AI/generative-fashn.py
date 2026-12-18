import base64
import gc
import io
import json
import os
import sys
import threading
import time
from datetime import datetime, timedelta
from pathlib import Path

os.environ.setdefault("HIP_VISIBLE_DEVICES", "1")
os.environ.setdefault("HSA_OVERRIDE_GFX_VERSION", "11.0.0")
os.environ.setdefault("PYTORCH_ROCM_ARCH", "gfx1100")
os.environ.setdefault("PYTORCH_HIP_ALLOC_CONF", "expandable_segments:True")
os.environ.setdefault("TORCH_BLAS_PREFER_HIPBLASLT", "0")
os.environ.setdefault("USE_HIPBLASLT", "0")
os.environ.setdefault("HSA_ENABLE_SDMA", "0")
os.environ.setdefault("ROCM_PATH", "/opt/rocm")

import cv2
import numpy as np
import redis
import torch
from PIL import Image

sys.stdout.reconfigure(line_buffering=True)

SCRIPT_DIR = Path(__file__).resolve().parent
REPO_DIR = SCRIPT_DIR / "fashn-vton-1.5"
WEIGHTS_DIR = Path(os.getenv("FASHN_WEIGHTS_DIR", str(SCRIPT_DIR / "weights")))

if REPO_DIR.exists() and str(REPO_DIR) not in sys.path:
    sys.path.insert(0, str(REPO_DIR))

has_gpu = torch.cuda.is_available()
device = "cuda" if has_gpu else "cpu"
gpu_name = torch.cuda.get_device_name(0) if has_gpu else "CPU"
is_nvidia = has_gpu and ("nvidia" in gpu_name.lower())
is_amd = has_gpu and (("amd" in gpu_name.lower()) or (torch.version.hip is not None))

print(f"[*] torch.cuda.is_available() = {has_gpu}, hip = {torch.version.hip}")
print(f"[*] Target hardware detected: {device.upper()} - {gpu_name}")
print(f"[*] Optimizing pipeline for: {'NVIDIA' if is_nvidia else 'AMD' if is_amd else 'CPU'}")

DEFAULT_REDIS_HOST = os.getenv("REDIS_HOST", "127.0.0.1" if is_amd else "trinity_redis_ai")
DEFAULT_REDIS_PORT = os.getenv("REDIS_PORT", "6380" if is_amd else "6379")
DEFAULT_DB_HOST = "127.0.0.1" if is_amd else "trinity_db"

REDIS_HOST = os.getenv("REDIS_AI_HOST", DEFAULT_REDIS_HOST)
REDIS_PORT = int(os.getenv("REDIS_AI_PORT", DEFAULT_REDIS_PORT))
REDIS_PASSWORD = os.getenv("REDIS_PASSWORD") or None
REDIS_DB = int(os.getenv("REDIS_DB", "0"))

PENDING_ZSET = "ai_pending_tasks_zset"
PENDING_HASH = "ai_pending_tasks"
SSE_CHANNEL_PREFIX = os.getenv("REDIS_SSE_CHANNEL_PREFIX", "task_progress")
SSE_GLOBAL_CHANNEL = os.getenv("REDIS_SSE_GLOBAL_CHANNEL", "ai_task_events")

POP_HIGHEST_PRIORITY_LUA = """
local popped = redis.call('ZPOPMAX', KEYS[1], 1)
if #popped == 0 then
    return nil
end
local task_id = popped[1]
local score = popped[2]
local payload = redis.call('HGET', KEYS[2], task_id)
redis.call('HDEL', KEYS[2], task_id)
return {task_id, tostring(score), payload}
"""

DEFAULT_STEPS = int(os.getenv("FASHN_STEPS", "22"))
DEFAULT_GUIDANCE_SCALE = float(os.getenv("FASHN_GUIDANCE_SCALE", "2.0"))

DB_CONFIG = {
    "host": os.getenv("DB_HOST", DEFAULT_DB_HOST),
    "port": int(os.getenv("DB_PORT", "3306")),
    "user": os.getenv("DB_USER", "root"),
    "password": os.getenv("DB_PASSWORD", "root_password"),
    "database": os.getenv("DB_NAME", "TF_Database"),
    "connection_timeout": 10,
}

vton_pipe = None


def pop_highest_priority_task(r_client):
    res = r_client.eval(POP_HIGHEST_PRIORITY_LUA, 2, PENDING_ZSET, PENDING_HASH)
    if not res or len(res) < 3:
        return None

    task_id = res[0]
    score = res[1]
    raw_payload = res[2]

    if not raw_payload:
        return None

    task_data = json.loads(raw_payload)
    if not task_data.get("task_id"):
        task_data["task_id"] = task_id
    return task_id, score, task_data


def get_redis_client():
    print(f"[*] Connecting to Redis at {REDIS_HOST}:{REDIS_PORT}...")
    pool = redis.ConnectionPool(
        host=REDIS_HOST,
        port=REDIS_PORT,
        password=REDIS_PASSWORD,
        db=REDIS_DB,
        decode_responses=True,
        socket_keepalive=True,
    )
    client = redis.Redis(connection_pool=pool)
    client.ping()
    print("[✓] Redis Connect Successfully")
    return client


def publish_sse_progress(client, task_id, progress, status, result_url="", message="", owner=""):
    if not task_id:
        return
    try:
        if status == "success":
            status = "complete"

        state_payload = {
            "task_id": str(task_id),
            "status": status,
            "progress": int(progress),
            "result_url": result_url,
            "message": message,
            "updated_at": datetime.now().isoformat(),
        }
        if owner:
            state_payload["owner"] = owner

        raw_json = json.dumps(state_payload)
        client.set(f"task_status:{task_id}", raw_json, ex=3600)
        client.publish(f"{SSE_CHANNEL_PREFIX}:{task_id}", raw_json)
        client.publish(SSE_GLOBAL_CHANNEL, raw_json)
        print(f"[SSE] task_id={task_id} status={status} progress={progress}% msg={message}")
    except Exception as e:
        print(f"[!] Failed to push SSE progress for {task_id}: {e}")


def resolve_cloth_path(cloth_path_raw: str) -> Path:
    raw_path = Path(cloth_path_raw)
    if raw_path.is_absolute() and raw_path.exists():
        return raw_path

    rel_path = (
        cloth_path_raw
        if cloth_path_raw.startswith("picture-uploads")
        else os.path.join("picture-uploads", cloth_path_raw)
    )
    project_root = SCRIPT_DIR.parent if SCRIPT_DIR.name == "AI" else SCRIPT_DIR

    candidates = [
        project_root / rel_path,
        SCRIPT_DIR / rel_path,
        project_root / cloth_path_raw,
        SCRIPT_DIR / cloth_path_raw,
    ]
    for candidate in candidates:
        if candidate.exists():
            return candidate
    return candidates[0]


def decode_base64_image(base64_str: str) -> Image.Image:
    if "," in base64_str:
        base64_str = base64_str.split(",")[1]
    img_bytes = base64.b64decode(base64_str)
    return Image.open(io.BytesIO(img_bytes)).convert("RGB")

def load_ai_models():
    global vton_pipe, human_parser, arm_label_ids

    if not WEIGHTS_DIR.exists() or not any(WEIGHTS_DIR.iterdir()):
        raise FileNotFoundError(
            f"Missing or empty weights dir: {WEIGHTS_DIR}. Run scripts/download_weights.py first."
        )

    from fashn_vton import TryOnPipeline

    t0 = time.time()
    vton_pipe = TryOnPipeline(weights_dir=str(WEIGHTS_DIR), device=device)
    print(f"[✓] FASHN VTON Pipeline Loaded in {time.time() - t0:.2f}s!")


def warmup_ai_models():
    global vton_pipe
    if vton_pipe is None:
        return
    print("[*] Warming up FASHN VTON model buffers...")
    try:
        dummy_person = Image.new("RGB", (512, 768), color=(128, 128, 128))
        dummy_cloth = Image.new("RGB", (512, 768), color=(200, 200, 200))

        with torch.inference_mode():
            try:
                _ = vton_pipe(
                    person_image=dummy_person,
                    garment_image=dummy_cloth,
                    category="tops",
                    garment_photo_type="model",
                    num_timesteps=2,
                    guidance_scale=DEFAULT_GUIDANCE_SCALE,
                    seed=42,
                )
            except TypeError:
                _ = vton_pipe(
                    person_image=dummy_person,
                    garment_image=dummy_cloth,
                    category="tops",
                    num_timesteps=2,
                    guidance_scale=DEFAULT_GUIDANCE_SCALE,
                    seed=42,
                )
            if device == "cuda" and torch.cuda.is_available():
                torch.cuda.synchronize()

        gc.collect()
        if torch.cuda.is_available():
            torch.cuda.empty_cache()
            torch.cuda.ipc_collect()

        print("[✓] FASHN VTON Warm-up Completed Successfully!")
    except Exception as e:
        print(f"[!] Warm-up Warning: {e}")


def deduct_user_limit(user_id):
    if not (user_id and str(user_id).isdigit() and user_id != "default_user"):
        print(f"[*] Task completed by guest/IP session ({user_id}), skipping database limit deduction.")
        return

    db_conn = None
    try:
        import mysql.connector

        db_conn = mysql.connector.connect(
            host=DB_CONFIG["host"],
            port=DB_CONFIG["port"],
            user=DB_CONFIG["user"],
            password=DB_CONFIG["password"],
            database=DB_CONFIG["database"],
            connection_timeout=DB_CONFIG["connection_timeout"],
        )

        if db_conn.is_connected():
            current_now = datetime.now()
            current_next_day = current_now + timedelta(days=1)

            cursor = db_conn.cursor()
            sql = """
                UPDATE userdata
                SET user_limit_tryon_daily = GREATEST(0, user_limit_tryon_daily - 1),
                    next_limit_reset = CASE
                        WHEN user_limit_tryon_daily = 1 AND (next_limit_reset IS NULL OR next_limit_reset <= %s)
                            THEN %s
                        WHEN user_limit_tryon_daily = 0 AND (next_limit_reset IS NULL OR next_limit_reset <= %s)
                            THEN %s
                        ELSE next_limit_reset
                    END
                WHERE id = %s
            """
            cursor.execute(sql, (current_now, current_next_day, current_now, current_next_day, int(user_id)))
            db_conn.commit()
            print(f"[✓] Successfully deducted 1 trial limit for user_id: {user_id}")
            cursor.close()
    except Exception as db_err:
        print(f"[X] Failed to update user limit in MySQL for user {user_id}: {db_err}")
    finally:
        if db_conn and db_conn.is_connected():
            db_conn.close()


def _heartbeat_inference_sse(r_client, task_id, steps, stop_event):
    prog = 35
    while not stop_event.wait(3.0):
        prog = min(80, prog + 5)
        publish_sse_progress(
            r_client,
            task_id,
            prog,
            "processing",
            message=f"FASHN VTON generating ({steps} steps)...",
        )
        if prog >= 80:
            break


def process_task(r_client, task_data):
    task_id = task_data.get("task_id")
    user_id = task_data.get("user_id", "default_user")
    cloth_path_raw = task_data.get("product_img")
    base64_str = task_data.get("image_base64")

    category = task_data.get("category", "tops")
    if category not in ("tops", "bottoms", "one-pieces"):
        category = "tops"

    steps = int(task_data.get("steps", DEFAULT_STEPS))
    guidance_scale = float(task_data.get("guidance_scale", DEFAULT_GUIDANCE_SCALE))
    seed = int(task_data.get("seed", torch.randint(0, 1_000_000, (1,)).item()))

    print(f"\n[+] Processing FASHN VTON Task ID: {task_id} (mode=model, category={category}, steps={steps}, seed={seed})")
    publish_sse_progress(r_client, task_id, 10, "processing", message="Task picked up by FASHN worker...")

    try:
        if not base64_str or not cloth_path_raw:
            print("[X] Missing image_base64 or product_img from Redis task!")
            publish_sse_progress(r_client, task_id, 0, "failed", message="Input image is missing.")
            return

        style_image_path = resolve_cloth_path(cloth_path_raw)
        if not style_image_path.exists():
            print(f"[X] Couldn't locate cloth image path: {style_image_path}")
            publish_sse_progress(r_client, task_id, 0, "failed", message="Cannot find product image path.")
            return

        output_dir = SCRIPT_DIR / "static" / str(user_id)
        output_dir.mkdir(parents=True, exist_ok=True)

        publish_sse_progress(r_client, task_id, 25, "processing", message="Decoding input images...")
        try:
            person_img = decode_base64_image(base64_str)
        except Exception as e:
            print(f"[X] Failed to decode person base64: {e}")
            publish_sse_progress(r_client, task_id, 0, "failed", message="Invalid image base64.")
            return

        try:
            cloth_img = Image.open(style_image_path).convert("RGB")
        except Exception as e:
            print(f"[X] Failed to open cloth image {style_image_path}: {e}")
            publish_sse_progress(r_client, task_id, 0, "failed", message="Failed to read garment image.")
            return

        publish_sse_progress(r_client, task_id, 35, "processing", message=f"Running FASHN VTON ({steps} steps)...")
        start_time = time.time()

        stop_hb = threading.Event()
        hb_thread = threading.Thread(
            target=_heartbeat_inference_sse,
            args=(r_client, task_id, steps, stop_hb),
            daemon=True,
        )
        hb_thread.start()

        try:
            with torch.inference_mode():
                try:
                    result = vton_pipe(
                        person_image=person_img,
                        garment_image=cloth_img,
                        category=category,
                        garment_photo_type="model",
                        num_timesteps=steps,
                        guidance_scale=guidance_scale,
                        seed=seed,
                    )
                except TypeError:
                    result = vton_pipe(
                        person_image=person_img,
                        garment_image=cloth_img,
                        category=category,
                        num_timesteps=steps,
                        guidance_scale=guidance_scale,
                        seed=seed,
                    )

                if device == "cuda" and torch.cuda.is_available():
                    torch.cuda.synchronize()
        finally:
            stop_hb.set()
            hb_thread.join(timeout=1.0)

        final_img = result.images[0]

        file_name = f"final_result_fashn_{seed}.png"
        output_path = output_dir / file_name
        final_img.save(output_path)

        relative_result_url = f"{user_id}/{file_name}"

        print("==================================================")
        print(f"[✓] Done ({time.time() - start_time:.2f}s)!")
        print(f"[✓] Path: {output_path}")
        print("==================================================")

        publish_sse_progress(r_client, task_id, 92, "processing", message="Updating daily quota...")
        deduct_user_limit(user_id)

        publish_sse_progress(
            r_client,
            task_id,
            100,
            "complete",
            result_url=relative_result_url,
            message="Done!",
        )

    except Exception as e:
        print(f"[X] Unexpected Error Task {task_id}: {e}")
        publish_sse_progress(r_client, task_id, 0, "failed", message=str(e))

    finally:
        gc.collect()
        if torch.cuda.is_available():
            torch.cuda.empty_cache()
            torch.cuda.ipc_collect()


def main():
    print("\n[*] AI CORE ENGINE (FASHN VTON) ONLINE - PRE-LOADING MODELS...")

    try:
        load_ai_models()
        warmup_ai_models()
    except Exception as e:
        print(f"[X] Fatal error with AI pipeline: {e}")
        return

    r = None
    processed_count = 0
    last_idle_log = 0.0

    while True:
        try:
            if r is None:
                r = get_redis_client()

            popped = pop_highest_priority_task(r)
            if not popped:
                now = time.monotonic()
                if now - last_idle_log >= 30.0:
                    print(f"[*] Idle: waiting for tasks on {PENDING_ZSET} ({REDIS_HOST}:{REDIS_PORT})...")
                    last_idle_log = now
                time.sleep(0.5)
                continue

            task_id, score, task_data = popped
            try:
                print(f"[*] Popped task {task_id} (zset_score={score}, tier={task_data.get('user_tier')})")
                process_task(r, task_data)

                processed_count += 1
                print(f"[*] Done request number: {processed_count}")
                if processed_count % 3 == 0:
                    print(f"[*] Processed {processed_count} requests. Resting for 6s...")
                    time.sleep(6)

            except Exception as inner_err:
                print(f"[X] Task error {task_id}: {inner_err}")
                publish_sse_progress(r, task_id, 0, "failed", message=str(inner_err))

        except (redis.ConnectionError, redis.TimeoutError, OSError) as conn_err:
            print(f"[!] Redis connection error ({conn_err}). Retrying in 5s...")
            r = None
            time.sleep(5)
        except KeyboardInterrupt:
            print("\n[*] Stopping AI Engine.")
            break


if __name__ == "__main__":
    main()