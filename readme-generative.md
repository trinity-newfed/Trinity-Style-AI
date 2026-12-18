# Trinity AI — VTON Pipeline Comparison

## 1. SD 1.5 Pipeline
- **Stack:** SD 1.5 + IP-Adapter + ControlNet Canny + SegFormer
- **VRAM Usage:** ~7.98 GB
- **Resolution:** `512x768`
- **Inference Speed:** ~13–20s / image (30 steps)
- **Progress Callback:** Yes (step-level callback supported)

## 2. FASHN VTON Pipeline
- **Stack:** `fashn-vton`
- **VRAM Usage:** ~8.01 GB
- **Resolution:** Higher resolution than SD 1.5 (`512x768`)
- **Inference Speed:** ~60–64s / image (22 steps)
- **Progress Callback:** No native step callback

## Quick Comparison Table

| Metric | SD 1.5 Pipeline | FASHN VTON Pipeline |
| :--- | :--- | :--- |
| **VRAM** | ~7.98 GB | ~8.01 GB |
| **Resolution** | `512x768` | Higher resolution |
| **Speed** | ~13–20s / img (30 steps) | ~60–64s / img (22 steps) |
| **Step Callback** | Yes | No |

## Practical Notes
- Both pipelines sit right around **~8 GB VRAM**, so monitor memory headroom and avoid overlapping heavy GPU jobs.
- **SD 1.5** fits workflows needing faster turnaround at `512x768` and step-by-step progress callbacks.
- **FASHN VTON** fits workflows prioritizing higher output resolution and garment preservation despite slower runtime and no native step callback.