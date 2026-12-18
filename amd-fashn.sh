#!/usr/bin/env bash
set -euo pipefail

export HSA_OVERRIDE_GFX_VERSION="${HSA_OVERRIDE_GFX_VERSION:-11.0.0}"
export PYTORCH_ROCM_ARCH="${PYTORCH_ROCM_ARCH:-gfx1100}"
export TORCH_BLAS_PREFER_HIPBLASLT="${TORCH_BLAS_PREFER_HIPBLASLT:-0}"
export USE_HIPBLASLT="${USE_HIPBLASLT:-0}"
export ROCM_PATH="${ROCM_PATH:-/opt/rocm}"
export HIP_VISIBLE_DEVICES="${HIP_VISIBLE_DEVICES:-0}"
export HSA_ENABLE_SDMA="${HSA_ENABLE_SDMA:-0}"
export PYTORCH_HIP_ALLOC_CONF="${PYTORCH_HIP_ALLOC_CONF:-expandable_segments:True}"

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
AI_DIR="$SCRIPT_DIR/AI"
VENV_DIR="$SCRIPT_DIR/venv-fashn"
REQ_FILE="$SCRIPT_DIR/requirements-fashn.txt"
FASHN_SCRIPT="${FASHN_SCRIPT:-$AI_DIR/generative-fashn.py}"
FASHN_REPO_DIR="$AI_DIR/fashn-vton-1.5"
FASHN_WEIGHTS_DIR="$AI_DIR/weights"
FASHN_REPO_URL="https://github.com/fashn-AI/fashn-vton-1.5.git"
FASHN_REPO_COMMIT="194a30deb69ebf9acc445a13a8695a0d85aa16ea"
HUMAN_PARSER_SPEC="fashn-human-parser @ git+https://github.com/fashn-AI/fashn-human-parser.git@f2771f2fb8655349e87e2869bbde7ace0bd06f2c"
HF_WEIGHTS_REPO="${FASHN_HF_REPO:-fashn-ai/fashn-vton-1.5}"

echo "=========================================="
echo "[AMD FASHN Setup] Host Environment..."
echo "=========================================="
sudo chmod a+rw /dev/kfd 2>/dev/null || true
sudo chmod a+rw /dev/dri/renderD128 2>/dev/null || true
sudo usermod -a -G render,video "$USER" 2>/dev/null || true

echo "[+] Setting PCIe ASPM to performance..."
sudo bash -c 'echo performance > /sys/module/pcie_aspm/parameters/policy' 2>/dev/null || true

if [ -d /run/systemd/system ] && [ ! -f /etc/systemd/system/egpu-performance.service ]; then
    sudo bash -c 'cat <<EOF > /etc/systemd/system/egpu-performance.service
[Unit]
Description=Set PCIe ASPM to Performance for GPU stability
After=multi-user.target

[Service]
Type=oneshot
ExecStart=/bin/sh -c "echo performance > /sys/module/pcie_aspm/parameters/policy"

[Install]
WantedBy=multi-user.target
EOF'
    sudo systemctl daemon-reload || true
    sudo systemctl enable --now egpu-performance.service || true
fi

echo "[+] Installing system dependencies, python3.11 & patchelf..."
sudo apt update && sudo apt install -y \
    python3.11 \
    python3.11-dev \
    python3.11-venv \
    python3-pip \
    pkg-config \
    build-essential \
    curl \
    git \
    patchelf \
    execstack

if command -v python3.11 >/dev/null 2>&1; then
    PYTHON_BIN="python3.11"
elif command -v python3 >/dev/null 2>&1; then
    PYTHON_BIN="python3"
    echo "[!] Warning: python3.11 not found, falling back to $PYTHON_BIN ($($PYTHON_BIN --version))"
else
    echo "[!] Error: No Python interpreter found!"
    exit 1
fi

mkdir -p "$AI_DIR"

echo "=========================================="
echo "[AMD FASHN Setup] Preparing AI Assets in $AI_DIR..."
echo "=========================================="
if [ ! -d "$FASHN_REPO_DIR/.git" ]; then
    echo "[+] Cloning fashn-vton-1.5 into $FASHN_REPO_DIR..."
    rm -rf "$FASHN_REPO_DIR"
    (
        cd "$AI_DIR"
        git clone "$FASHN_REPO_URL" fashn-vton-1.5
        cd fashn-vton-1.5
        git checkout "$FASHN_REPO_COMMIT"
    )
else
    echo "[✓] Existing fashn-vton-1.5 repo found at $FASHN_REPO_DIR"
fi

echo "=========================================="
echo "[AMD FASHN Setup] Creating venv: $VENV_DIR..."
echo "=========================================="
rm -rf "$VENV_DIR"
"$PYTHON_BIN" -m venv "$VENV_DIR"

if [ ! -f "$VENV_DIR/bin/activate" ]; then
    echo "[!] Error: Failed to create virtual environment at $VENV_DIR"
    exit 1
fi

# shellcheck disable=SC1091
source "$VENV_DIR/bin/activate"
VENV_PY="$VENV_DIR/bin/python"
VENV_PIP="$VENV_DIR/bin/pip"

"$VENV_PIP" install --upgrade pip setuptools wheel

echo "[+] Installing PyTorch ROCm 5.7 (v2.2.2)..."
"$VENV_PIP" install torch==2.2.2 torchvision==0.17.2 torchaudio==2.2.2 --index-url https://download.pytorch.org/whl/rocm5.7

echo "[+] Clearing executable stack flags on ROCm & Torch shared libraries..."
if [ -d "$ROCM_PATH/lib" ]; then
    sudo execstack -c "$ROCM_PATH/lib/"*.so* 2>/dev/null || sudo patchelf --clear-execstack "$ROCM_PATH/lib/"*.so* 2>/dev/null || true
fi
for torch_lib_dir in "$VENV_DIR"/lib/python*/site-packages/torch/lib; do
    if [ -d "$torch_lib_dir" ]; then
        execstack -c "$torch_lib_dir/"*.so* 2>/dev/null || patchelf --clear-execstack "$torch_lib_dir/"*.so* 2>/dev/null || true
    fi
done

echo "[+] Installing core & runtime dependencies..."
"$VENV_PIP" install --prefer-binary \
    "numpy==1.26.4" \
    "diffusers==0.30.3" \
    "transformers==4.44.2" \
    "accelerate==0.33.0" \
    "safetensors==0.8.0" \
    "huggingface-hub>=0.23.2,<1.0" \
    "tokenizers==0.19.1" \
    "pillow>=10.0.0,<13.0.0" \
    "pyparsing" \
    "matplotlib" \
    "scipy" \
    "einops" \
    "onnxruntime" \
    "opencv-python-headless<5" \
    "redis" \
    "mysql-connector-python"

if [ -f "$REQ_FILE" ]; then
    echo "[+] Installing extra compatible packages from $REQ_FILE..."
    FILTERED_REQ="$(mktemp /tmp/requirements-fashn-rocm.XXXXXX.txt)"
    grep -vE '^(nvidia-|triton==|pytorch-triton-rocm==|torch==|torchvision==|torchaudio==|numpy==|diffusers==|transformers==|accelerate==|safetensors==|huggingface_hub|huggingface-hub|kernels|tokenizers==|pillow==|opencv-python==|opencv-python-headless|matplotlib|scipy|einops|onnxruntime|pyparsing|redis|mysql-connector-python|fashn-human-parser|-e git\+https://github\.com/fashn-AI/fashn-vton-1\.5\.git)' "$REQ_FILE" > "$FILTERED_REQ" || true

    if [ -s "$FILTERED_REQ" ]; then
        while IFS= read -r pkg || [ -n "$pkg" ]; do
            pkg_trimmed="$(echo "$pkg" | sed 's/#.*//;s/^[[:space:]]*//;s/[[:space:]]*$//')"
            [ -z "$pkg_trimmed" ] && continue
            "$VENV_PIP" install "$pkg_trimmed" --prefer-binary || echo "[!] Skipped conflicting package: $pkg_trimmed"
        done < "$FILTERED_REQ"
    fi
    rm -f "$FILTERED_REQ"
fi

echo "[+] Enforcing compatible huggingface-hub & removing conflicting kernels package..."
"$VENV_PIP" uninstall -y kernels 2>/dev/null || true
"$VENV_PIP" install --no-deps "numpy==1.26.4" "huggingface-hub>=0.23.2,<1.0"

echo "[+] Installing fashn-human-parser (--no-deps)..."
"$VENV_PIP" install --no-deps "$HUMAN_PARSER_SPEC"

echo "[+] Installing local fashn-vton-1.5 from $FASHN_REPO_DIR..."
if ! "$VENV_PIP" install --no-build-isolation --no-deps -e "$FASHN_REPO_DIR"; then
    echo "[!] Editable install failed; falling back to non-editable install (--no-build-isolation --no-deps)..."
    "$VENV_PIP" install --no-build-isolation --no-deps "$FASHN_REPO_DIR"
fi

echo "[+] Verifying critical Python imports in venv-fashn..."
"$VENV_PY" -c "
import numpy as np
import torch, diffusers, transformers, fashn_human_parser, cv2, matplotlib, pyparsing, scipy, einops, onnxruntime, redis
from fashn_vton import TryOnPipeline
print('numpy:', np.__version__)
print('torch:', torch.__version__, 'cuda_available:', torch.cuda.is_available())
print('diffusers:', diffusers.__version__, 'transformers:', transformers.__version__)
print('All runtime imports OK')
"

if [ ! -d "$FASHN_WEIGHTS_DIR" ] || [ -z "$(ls -A "$FASHN_WEIGHTS_DIR" 2>/dev/null)" ]; then
    echo "[+] Downloading weights into $FASHN_WEIGHTS_DIR..."
    mkdir -p "$FASHN_WEIGHTS_DIR"
    if [ -f "$FASHN_REPO_DIR/scripts/download_weights.py" ]; then
        (
            cd "$AI_DIR"
            "$VENV_PY" "$FASHN_REPO_DIR/scripts/download_weights.py" --weights-dir "$FASHN_WEIGHTS_DIR" || \
            "$VENV_PY" "$FASHN_REPO_DIR/scripts/download_weights.py"
        )
    fi

    if [ -z "$(ls -A "$FASHN_WEIGHTS_DIR" 2>/dev/null)" ]; then
        "$VENV_PY" - <<EOF
import os
from huggingface_hub import snapshot_download

repo_id = os.environ.get("FASHN_HF_REPO", "$HF_WEIGHTS_REPO")
local_dir = "$FASHN_WEIGHTS_DIR"
print(f"[*] Downloading weights from {repo_id} -> {local_dir}")
snapshot_download(repo_id=repo_id, local_dir=local_dir, local_dir_use_symlinks=False)
print("[✓] Weights downloaded.")
EOF
    fi
else
    echo "[✓] Existing weights found at $FASHN_WEIGHTS_DIR"
fi

pkill -f "$VENV_PY -u $FASHN_SCRIPT" 2>/dev/null || true
sleep 2

if [ -f "$FASHN_SCRIPT" ]; then
    echo "[+] Starting $FASHN_SCRIPT..."
    nohup env \
        HSA_OVERRIDE_GFX_VERSION="$HSA_OVERRIDE_GFX_VERSION" \
        PYTORCH_ROCM_ARCH="$PYTORCH_ROCM_ARCH" \
        TORCH_BLAS_PREFER_HIPBLASLT="$TORCH_BLAS_PREFER_HIPBLASLT" \
        USE_HIPBLASLT="$USE_HIPBLASLT" \
        ROCM_PATH="$ROCM_PATH" \
        HIP_VISIBLE_DEVICES="$HIP_VISIBLE_DEVICES" \
        HSA_ENABLE_SDMA="$HSA_ENABLE_SDMA" \
        PYTORCH_HIP_ALLOC_CONF="$PYTORCH_HIP_ALLOC_CONF" \
        FASHN_WEIGHTS_DIR="$FASHN_WEIGHTS_DIR" \
        REDIS_AI_HOST="${REDIS_AI_HOST:-127.0.0.1}" \
        REDIS_AI_PORT="${REDIS_AI_PORT:-6380}" \
        DB_HOST="${DB_HOST:-127.0.0.1}" \
        "$VENV_PY" -u "$FASHN_SCRIPT" > "$SCRIPT_DIR/fashn_service.log" 2>&1 &

    sleep 3
    if pgrep -f "$VENV_PY -u $FASHN_SCRIPT" > /dev/null; then
        echo "[✓] Native AMD FASHN VTON Service started! (Logs: $SCRIPT_DIR/fashn_service.log)"
        echo "[*] Monitor with: tail -f $SCRIPT_DIR/fashn_service.log"
    else
        echo "[!] Error: $FASHN_SCRIPT failed to start. Recent logs:"
        tail -n 25 "$SCRIPT_DIR/fashn_service.log" || true
        exit 1
    fi
else
    echo "[!] Error: $FASHN_SCRIPT not found!"
    exit 1
fi