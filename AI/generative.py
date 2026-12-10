import os
import sys
import time
import gc
import io
import json
import base64
import redis
from pathlib import Path
from datetime import datetime, timedelta

os.environ["HIP_VISIBLE_DEVICES"] = "1"
os.environ["HSA_OVERRIDE_GFX_VERSION"] = "11.0.0"
os.environ["PYTORCH_ROCM_ARCH"] = "gfx1100"

os.environ["PYTORCH_HIP_ALLOC_CONF"] = "expandable_segments:True"
os.environ["TORCH_BLAS_PREFER_HIPBLASLT"] = "0"
os.environ["USE_HIPBLASLT"] = "0"
os.environ["HSA_ENABLE_SDMA"] = "0"
os.environ["ROCM_PATH"] = "/opt/rocm"

import torch
import cv2
import numpy as np
from PIL import Image, ImageFilter

import torch.backends.cuda
torch.backends.cuda.enable_flash_sdp(False)
torch.backends.cuda.enable_mem_efficient_sdp(True)
torch.backends.cuda.enable_math_sdp(True)

from transformers import SegformerImageProcessor, SegformerForSemanticSegmentation
from diffusers import (
    ControlNetModel,
    StableDiffusionControlNetInpaintPipeline,
    DPMSolverMultistepScheduler
)

sys.stdout.reconfigure(line_buffering=True)

device = "cuda" if torch.cuda.is_available() else "cpu"
dtype = torch.float16 if device == "cuda" else torch.float32

if device == "cuda":
    gpu_name = torch.cuda.get_device_name(0)
    print(f"[*] Target hardware detected: {device.upper()} - {gpu_name} ({dtype})")
else:
    print(f"[*] Target hardware detected: {device.upper()} ({dtype})")

is_nvidia = torch.cuda.is_available() and "nvidia" in torch.cuda.get_device_name(0).lower()
is_amd = torch.cuda.is_available() and (("amd" in torch.cuda.get_device_name(0).lower()) or (torch.version.hip is not None))

print(f"[*] Optimizing pipeline for: {'NVIDIA' if is_nvidia else 'AMD' if is_amd else 'CPU'}")

# Dynamic IP Mapping
DEFAULT_REDIS_HOST = "127.0.0.1" if is_amd else "trinity_redis_ai"
DEFAULT_REDIS_PORT = 6380 if is_amd else 6379
DEFAULT_DB_HOST = "127.0.0.1" if is_amd else "trinity_db"

REDIS_HOST = os.getenv("REDIS_AI_HOST", DEFAULT_REDIS_HOST)
REDIS_PORT = int(os.getenv("REDIS_AI_PORT", os.getenv("REDIS_PORT", DEFAULT_REDIS_PORT)))
REDIS_PASSWORD = os.getenv("REDIS_PASSWORD", None)
PENDING_ZSET = "ai_pending_tasks_zset"
PENDING_HASH = "ai_pending_tasks"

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

TOTAL_STEPS = 40
current_task_id = None
r_client_global = None

seg_processor = None
seg_model = None
controlnet = None
pipe = None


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
    try:
        pool = redis.ConnectionPool(
            host=REDIS_HOST, port=REDIS_PORT, password=REDIS_PASSWORD,
            db=0, decode_responses=True, socket_keepalive=True
        )
        client = redis.Redis(connection_pool=pool)
        client.ping()
        print("[✓] Redis Connect Successfully")
        return client
    except Exception as e:
        print(f"[X] Critical: Failed to connect to Redis Pool: {e}")
        raise e


def update_redis_status(client, task_id, progress, status, result_url="", message=""):
    try:
        if status == "success":
            status = "complete"

        payload = json.dumps({
            "status": status,
            "progress": progress,
            "result_url": result_url,
            "message": message
        })

        client.set(f"task_status:{task_id}", payload, ex=3600)
    except Exception as e:
        print(f"[!] Cannot update Redis task progress {task_id}: {e}")


# DB Config
DB_CONFIG = {
    "host": os.getenv("DB_HOST", DEFAULT_DB_HOST),
    "user": os.getenv("DB_USER", "root"),
    "password": os.getenv("DB_PASSWORD", "root_password"),
    "database": os.getenv("DB_NAME", "TF_Database"),
    "connection_timeout": 10
}


def resize_with_padding(img: Image.Image, target_size=(512, 768)):
    w, h = img.size
    scale = min(target_size[0] / w, target_size[1] / h)
    new_w, new_h = int(w * scale), int(h * scale)
    img_resized = img.resize((new_w, new_h), Image.LANCZOS)
    new_img = Image.new("RGB", target_size, (0, 0, 0))
    paste_x = (target_size[0] - new_w) // 2
    paste_y = (target_size[1] - new_h) // 2
    new_img.paste(img_resized, (paste_x, paste_y))
    return new_img


def get_raw_segformer_mask(person_img: Image.Image, seg_processor, seg_model):
    orig_w, orig_h = person_img.size
    inputs = seg_processor(images=person_img, return_tensors="pt")
    inputs = {k: v.to(device) for k, v in inputs.items()}

    with torch.no_grad():
        outputs = seg_model(**inputs)

    logits = outputs.logits
    upsampled_logits = torch.nn.functional.interpolate(
        logits, size=(orig_h, orig_w), mode="bilinear", align_corners=False
    )
    pred = upsampled_logits.argmax(dim=1)[0].cpu().numpy()

    raw_mask = np.zeros_like(pred, dtype=np.uint8)
    raw_mask[pred == 4] = 255
    return raw_mask


def process_mask_and_canny(person_img: Image.Image, raw_mask_np: np.ndarray):
    person_np = np.array(person_img)

    contours, _ = cv2.findContours(raw_mask_np, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
    filled_mask = np.zeros_like(raw_mask_np)
    cv2.drawContours(filled_mask, contours, -1, 255, thickness=cv2.FILLED)

    kernel_dilate = np.ones((13, 13), np.uint8)
    expanded_mask = cv2.dilate(filled_mask, kernel_dilate, iterations=1)

    expanded_mask = cv2.GaussianBlur(expanded_mask, (5, 5), 0)
    _, final_mask_np = cv2.threshold(expanded_mask, 127, 255, cv2.THRESH_BINARY)

    edges = cv2.Canny(person_np, 50, 150)

    kernel_erase = np.ones((17, 17), np.uint8)
    mask_for_erase = cv2.dilate(final_mask_np, kernel_erase, iterations=1)

    if edges.shape == mask_for_erase.shape:
        edges[mask_for_erase == 255] = 0
    else:
        mask_for_erase = cv2.resize(mask_for_erase, (edges.shape[1], edges.shape[0]), interpolation=cv2.INTER_NEAREST)
        edges[mask_for_erase == 255] = 0

    final_mask = Image.fromarray(final_mask_np)
    canny_image = Image.fromarray(np.stack([edges] * 3, axis=-1))

    return final_mask, canny_image


def restore_face_and_upscale(original_img: Image.Image, generated_img: Image.Image, mask_img: Image.Image, target_size=(1024, 1536)):
    orig_upscaled = resize_with_padding(original_img, target_size)

    gen_upscaled = generated_img.resize(target_size, Image.LANCZOS)
    gen_upscaled = gen_upscaled.filter(ImageFilter.UnsharpMask(radius=2, percent=150, threshold=3))

    mask_upscaled = mask_img.resize(target_size, Image.LANCZOS).convert("L")
    mask_blurred = mask_upscaled.filter(ImageFilter.GaussianBlur(radius=7))

    final_img = Image.composite(gen_upscaled, orig_upscaled, mask_blurred)
    return final_img


def load_ai_models():
    global seg_processor, seg_model, controlnet, pipe

    seg_model_name = "sayeed99/segformer_b3_clothes"
    seg_processor = SegformerImageProcessor.from_pretrained(seg_model_name)
    seg_model = SegformerForSemanticSegmentation.from_pretrained(seg_model_name).to(device).eval()

    controlnet = ControlNetModel.from_pretrained(
        "lllyasviel/control_v11p_sd15_canny",
        torch_dtype=dtype
    )

    pipe = StableDiffusionControlNetInpaintPipeline.from_pretrained(
        "runwayml/stable-diffusion-inpainting",
        controlnet=controlnet,
        torch_dtype=dtype
    )

    pipe.scheduler = DPMSolverMultistepScheduler.from_config(
        pipe.scheduler.config,
        algorithm_type="dpmsolver++",
        use_karras_sigmas=True
    )

    pipe.load_ip_adapter(
        "h94/IP-Adapter",
        subfolder="models",
        weight_name="ip-adapter-plus_sd15.bin"
    )
    pipe.set_ip_adapter_scale(1.05)

    if device == "cuda":
        pipe.to("cuda")
        pipe.enable_vae_slicing()
        pipe.enable_vae_tiling()

    pipe.safety_checker = None

    print("[✓] Pipeline Loaded!")


def warmup_ai_models():
    global seg_processor, seg_model, pipe
    print("[*] Warming up AI models to allocate VRAM buffers...")
    try:
        dummy_person = Image.new("RGB", (512, 768), color=(128, 128, 128))
        dummy_cloth = Image.new("RGB", (512, 768), color=(200, 200, 200))

        raw_mask_np = get_raw_segformer_mask(dummy_person, seg_processor, seg_model)
        final_mask, canny_image = process_mask_and_canny(dummy_person, raw_mask_np)

        with torch.inference_mode():
            _ = pipe(
                prompt="warmup prompt",
                negative_prompt="warmup negative",
                image=dummy_person,
                mask_image=final_mask,
                control_image=canny_image,
                ip_adapter_image=dummy_cloth,
                num_inference_steps=1,
                strength=1.0,
                guidance_scale=7.5,
                controlnet_conditioning_scale=0.6,
            )

        gc.collect()
        if torch.cuda.is_available():
            torch.cuda.empty_cache()
            torch.cuda.ipc_collect()

        print("[✓] AI Models Warm-up Completed Successfully!")
    except Exception as e:
        print(f"[!] Warm-up Warning: {e}")


def step_callback(pipe, step_index, timestep, callback_kwargs):
    global current_task_id, r_client_global

    if current_task_id and r_client_global:
        current_step = step_index + 1
        progress_percent = int(30 + (current_step / TOTAL_STEPS) * 55)

        update_redis_status(
            r_client_global,
            current_task_id,
            progress_percent,
            "processing",
            message=f"({current_step}/{TOTAL_STEPS} steps)..."
        )

    return callback_kwargs


def process_task(r_client, task_data):
    global current_task_id, r_client_global

    task_id = task_data.get("task_id")
    user_id = task_data.get("user_id", "default_user")
    cloth_path_raw = task_data.get("product_img")
    base64_str = task_data.get("image_base64")

    current_task_id = task_id
    r_client_global = r_client

    print(f"\n[+] Processing High-Fidelity Task ID: {task_id}")
    update_redis_status(r_client, task_id, 10, "processing", message="Processing...")

    try:
        if not base64_str or not cloth_path_raw:
            print("[X] Missing data base64 from Redis!")
            update_redis_status(r_client, task_id, 0, "failed", message="Input image is missing...")
            return

        cloth_path = os.path.join("picture-uploads", cloth_path_raw) if not cloth_path_raw.startswith("picture-uploads") else cloth_path_raw

        script_dir = Path(__file__).resolve().parent
        project_root = script_dir.parent if script_dir.name == "AI" else script_dir

        style_image_path = project_root / cloth_path
        if not style_image_path.exists():
            print(f"[X] Couldn't locate dir path: {style_image_path}")
            update_redis_status(r_client, task_id, 0, "failed", message="Can not find image path")
            return

        output_dir = script_dir / "static" / str(user_id)
        output_dir.mkdir(parents=True, exist_ok=True)

        try:
            if "," in base64_str:
                base64_str = base64_str.split(",")[1]

            person_bytes = base64.b64decode(base64_str)
            person_img = Image.open(io.BytesIO(person_bytes)).convert("RGB")
        except Exception as e:
            print(f"[X] Failed to resolve image from Redis: {e}")
            update_redis_status(r_client, task_id, 0, "failed", message="Image base64 error")
            return

        try:
            cloth_img = Image.open(style_image_path).convert("RGB")
        except Exception as e:
            print(f"[X] Failed to read at {style_image_path}: {e}")
            update_redis_status(r_client, task_id, 0, "failed", message="Input error!")
            return

        person_resized = resize_with_padding(person_img, target_size=(512, 768))
        cloth_resized = resize_with_padding(cloth_img, target_size=(512, 768))

        raw_mask_np = get_raw_segformer_mask(person_resized, seg_processor, seg_model)
        final_mask, canny_image = process_mask_and_canny(person_resized, raw_mask_np)

        prompt = "A highly realistic photo of the same person wearing the clothing from the reference image, natural lighting, realistic fabric texture, symmetrical collar, centered zipper, perfect anatomy, high quality"
        negative_prompt = "color change, faded colors, blurry, distorted body, extra arms, halo, white aura, glowing background, misaligned zipper, messy edges"

        seed = torch.randint(0, 1_000_000, (1,)).item()
        generator = torch.Generator(device=device).manual_seed(seed)

        print(f"\n[*] Generating with Seed: {seed}...")
        start_time = time.time()

        with torch.inference_mode():
            result = pipe(
                prompt=prompt,
                negative_prompt=negative_prompt,
                image=person_resized,
                mask_image=final_mask,
                control_image=canny_image,
                ip_adapter_image=cloth_resized,
                num_inference_steps=TOTAL_STEPS,
                strength=1.0,
                guidance_scale=7.5,
                controlnet_conditioning_scale=0.6,
                generator=generator,
                callback_on_step_end=step_callback,
                callback_on_step_end_tensor_inputs=["latents"]
            )

        final_generated_image = result.images[0]
        perfect_upscaled_image = restore_face_and_upscale(
            original_img=person_img,
            generated_img=final_generated_image,
            mask_img=final_mask,
            target_size=(1024, 1536)
        )

        file_name = f"final_result_optimized_{seed}.png"
        output_path = output_dir / file_name
        perfect_upscaled_image.save(output_path)

        relative_result_url = f"{user_id}/{file_name}"

        print("==================================================")
        print(f"[✓] Done ({time.time() - start_time:.2f}s)!")
        print(f"[✓] Path: {output_path}")
        print("==================================================")

        if user_id and str(user_id).isdigit() and user_id != "default_user":
            db_conn = None
            try:
                import mysql.connector

                db_conn = mysql.connector.connect(
                    host=DB_CONFIG["host"],
                    user=DB_CONFIG["user"],
                    password=DB_CONFIG["password"],
                    database=DB_CONFIG["database"],
                    connection_timeout=DB_CONFIG["connection_timeout"]
                )

                if db_conn.is_connected():
                    current_now = datetime.now()
                    current_next_day = current_now + timedelta(days=1)

                    cursor = db_conn.cursor()
                    sql = """ UPDATE userdata SET user_limit_tryon_daily = GREATEST(0, user_limit_tryon_daily - 1), next_limit_reset = CASE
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
        else:
            print(f"[*] Task completed by guest/IP session ({user_id}), skipping database limit deduction.")

        update_redis_status(r_client, task_id, 100, "complete", result_url=relative_result_url, message="Done!")

    except Exception as e:
        print(f"[X] Unexpected Error Task {task_id}: {e}")
        update_redis_status(r_client, task_id, 0, "failed", message=str(e))

    finally:
        gc.collect()
        if torch.cuda.is_available():
            torch.cuda.empty_cache()
            torch.cuda.ipc_collect()


def main():
    print("\n[*] AI CORE ENGINE ONLINE - PRE-LOADING MODELS...")

    try:
        load_ai_models()
        warmup_ai_models()
    except Exception as e:
        print(f"[X] Fatal error with AI pipeline: {e}")
        return

    try:
        r = get_redis_client()
    except Exception:
        print("[X] Couldn't connect to Redis.")
        return

    processed_count = 0

    while True:
        try:
            popped = pop_highest_priority_task(r)
            if not popped:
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
                update_redis_status(r, task_id, 0, "failed", message=str(inner_err))

        except (redis.ConnectionError, redis.TimeoutError):
            print("[!] Try again after 5s...")
            time.sleep(5)
            try:
                r = get_redis_client()
            except Exception:
                pass
        except KeyboardInterrupt:
            print("\n[*] Stopping AI Engine.")
            break


if __name__ == "__main__":
    main()