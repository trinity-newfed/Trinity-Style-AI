const TRYON_ENDPOINT = '/api/ai/try-on';
const SSE_ENDPOINT = '/api/ai/stream';

function changeProduct(id, color) {
    const productID = id;
    const productColor = color;

    const form = document.createElement('form');
    form.method = 'POST';
    form.action = 'tryon.php';

    const inputID = document.createElement('input');
    inputID.type = 'hidden';
    inputID.name = 'productID';
    inputID.value = productID;
    form.appendChild(inputID);

    const inputColor = document.createElement('input');
    inputColor.type = 'hidden';
    inputColor.name = 'productColor';
    inputColor.value = productColor;
    form.appendChild(inputColor);

    document.body.appendChild(form);
    form.submit();
}

// Change Product
const otherProduct = document.querySelectorAll(".otherProducts");

otherProduct.forEach(product => {
    product.addEventListener('click', function () {
        const id = this.dataset.id;
        const color = this.dataset.color;

        changeProduct(id, color);
    });
});

// Img Main
const img = document.getElementById("main-preview");
const subImg = document.getElementById("sub-preview");

if (img && document.querySelector(".activeColor")) {
    img.src = document.querySelector(".activeColor").dataset.path;
}

// Upload Img
let subImgStatus = false;
const uploadInput = document.getElementById('uploadInput');

function handleImageUpload(inputSelector, imgSelector) {
    const fileInput = document.querySelector(inputSelector);
    const imgElement = document.querySelector(imgSelector);

    if (!fileInput || !imgElement) {
        console.warn("No Input File Found.");
        return;
    }

    fileInput.addEventListener('change', function (event) {
        const file = event.target.files[0];

        if (!file) return;

        if (!file.type.startsWith('image/')) {
            alert("Only Accept (.jpg, .png, .webp,...)");
            fileInput.value = '';
            return;
        }

        const reader = new FileReader();

        reader.onload = function (e) {
            imgElement.src = e.target.result;
        };

        reader.readAsDataURL(file);
    });
}

if (uploadInput && img) {
    uploadInput.addEventListener('change', function (event) {
        const file = event.target.files[0];

        if (file && file.type.startsWith('image/')) {
            if (img.src !== null && !subImgStatus && subImg) subImg.src = img.src;
            if (subImg) subImg.classList.remove("opacity-0");
            img.src = URL.createObjectURL(file);

            subImgStatus = true;
        }
    });
}

// Variant Img Update
const variantBtn = document.querySelectorAll(".variantBtn");

if (variantBtn) {
    variantBtn.forEach(btn => {
        btn.addEventListener('click', function () {
            variantBtn.forEach(b => {
                b.classList.remove("activeColor");
                b.classList.add("border-zinc-800");
            });
            const src = this.dataset.path;

            this.classList.add("activeColor");
            this.classList.remove("border-zinc-800");

            if (!subImgStatus && img) img.src = src;
            if (subImg) subImg.src = src;
        });
    });
}

// Slider
const slider = document.getElementById('slider');
const mainPreview = document.getElementById('main-preview');
const sliderLine = document.getElementById('slider-line');

if (uploadInput && slider && mainPreview && sliderLine) {
    slider.addEventListener('input', (e) => {
        const value = e.target.value;

        mainPreview.style.clipPath = `inset(0 ${100 - value}% 0 0)`;
        sliderLine.style.left = `${value}%`;
    });
}

// Try on (SSE)
const tryonBtn = document.querySelector(".tryonBtn") || document.getElementById("tryonBtn");
const csrfMeta = document.querySelector('meta[name="csrf-token"]');
const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';

const progressContainer = document.getElementById("progressContainer");
const circle = document.getElementById('progress-circle');
const text = document.getElementById('progress-text');
const CIRCUMFERENCE = 125.66;

function resetClient() {
    if (img) img.classList.replace("blur-[5px]", "blur-[0]");
    if (progressContainer) progressContainer.classList.add("hidden");
}

function resetProgress() {
    if (img) img.classList.replace("blur-[0]", "blur-[5px]");
    if (text) text.innerText = "0%";
    if (circle) circle.style.strokeDashoffset = CIRCUMFERENCE;
}

function startProgress() {
    if (progressContainer) progressContainer.classList.remove("hidden");
    if (img) img.classList.add("blur-[5px]");
    resetProgress();
}

function setProgress(percent) {
    const clampedPercent = Math.min(100, Math.max(0, Number(percent) || 0));
    const offset = CIRCUMFERENCE - (clampedPercent / 100) * CIRCUMFERENCE;

    if (circle) circle.style.strokeDashoffset = offset;
    if (text) text.innerText = `${Math.round(clampedPercent)}%`;
}

function listenTaskProgress(taskId, onComplete) {
    const previewEl = document.getElementById('main-preview');
    let settled = false;

    const finishOnce = (callback) => {
        if (settled) return;
        settled = true;
        if (callback) callback();
    };

    const url = new URL(SSE_ENDPOINT, window.location.origin);
    url.searchParams.set('task_id', taskId);

    const eventSource = new EventSource(url.toString(), {
        withCredentials: true
    });

    const abortWithError = (err, fallbackMsg) => {
        eventSource.close();
        resetClient();
        console.error("SSE Error:", err);
        alert(err?.message || fallbackMsg || "Lost connection to progress tracker.");
        finishOnce(onComplete);
    };

    const handlePayload = (rawData) => {
        let parsed;
        try {
            parsed = JSON.parse(rawData);
        } catch {
            throw new Error("Invalid SSE JSON payload.");
        }

        if (parsed.success === false) {
            throw new Error(parsed.message || "Cannot fetch task status.");
        }

        const task = parsed.data || parsed;
        if (!task || !task.status) {
            throw new Error("Invalid data format received from SSE stream.");
        }

        if (task.status === 'pending' || task.status === 'processing') {
            resetProgress();
            setProgress(task.progress);
        } else if (task.status === 'complete') {
            eventSource.close();
            console.log("[✓] Tryon completed successfully!");

            if (previewEl && task.result_url) {
                previewEl.src = `../AI/static/${task.result_url}`;
                previewEl.style.display = 'block';
                resetClient();
            }

            finishOnce(onComplete);
        } else if (task.status === 'failed' || task.status === 'db_error') {
            eventSource.close();
            resetClient();
            alert(`AI Generation Failed: ${task.status}`);
            finishOnce(onComplete);
        }
    };

    const onStreamEvent = (event) => {
        try {
            handlePayload(event.data);
        } catch (err) {
            abortWithError(err, "Invalid SSE event received.");
        }
    };

    eventSource.onmessage = onStreamEvent;
    ['progress', 'complete', 'task_error'].forEach(eventName => {
        eventSource.addEventListener(eventName, onStreamEvent);
    });

    eventSource.onerror = (err) => {
        if (settled || eventSource.readyState === EventSource.CLOSED) {
            eventSource.close();
            return;
        }
        abortWithError(err, "Lost connection to progress tracker.");
    };
}

if (tryonBtn) {
    tryonBtn.addEventListener('click', async function () {
        const currentUploadInput = document.getElementById('uploadInput');
        const file = currentUploadInput?.files[0];

        if (!file) {
            alert("Please upload your image before proceed!");
            return;
        }

        const originalText = tryonBtn.innerHTML;
        const unlockBtn = () => {
            tryonBtn.disabled = false;
            tryonBtn.classList.remove('opacity-50', 'cursor-not-allowed');
            tryonBtn.innerHTML = originalText;
        };

        startProgress();
        tryonBtn.disabled = true;
        tryonBtn.classList.add('opacity-50', 'cursor-not-allowed');
        tryonBtn.innerHTML = `<span>Uploading Assets...</span>`;

        const controller = new AbortController();
        const timeoutId = setTimeout(() => controller.abort(), 15000);

        let result;

        try {
            const formData = new FormData();
            formData.append('image', file);

            const activeColorEl = document.querySelector(".activeColor");
            if (activeColorEl) {
                formData.append('color', activeColorEl.dataset.color || '');
            }

            const activeID = document.getElementById("productID")?.dataset.id;
            if (activeID) {
                formData.append('product_id', activeID);
            }

            try {
                const response = await fetch(TRYON_ENDPOINT, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken || ''
                    },
                    credentials: 'include',
                    body: formData,
                    signal: controller.signal
                });

                const rawText = await response.text();
                try {
                    result = JSON.parse(rawText);
                } catch {
                    throw new Error(`Server returned non-JSON (${response.status}): ${rawText.slice(0, 120)}`);
                }

                if (!response.ok || result.success === false) {
                    throw new Error(result.message || result.error || `Request failed with status ${response.status}`);
                }
            } catch (err) {
                if (err.name === 'AbortError') {
                    throw new Error('Request timed out when connecting to AI service.');
                }
                throw err;
            } finally {
                clearTimeout(timeoutId);
            }

            const taskId = result.task_id;
            if (!taskId) {
                throw new Error('Missing task_id from server response.');
            }

            console.log("New Task Id accepted. Task ID:", taskId);
            listenTaskProgress(taskId, unlockBtn);

        } catch (error) {
            resetClient();
            console.error("Tryon Error:", error);
            alert(error.message || "Something went wrong, please try again later!");
            unlockBtn();
        }
    });
}

// Toast
const toastNoti = document.querySelector(".toast");
function Toast() {
    if (!toastNoti) return;
    toastNoti.classList.add("active");
    setTimeout(() => {
        toastNoti.classList.remove("active");
    }, 5000);
}

// ADD CART
const modalAddCart = document.querySelector(".modal-add");

if (modalAddCart) {
    modalAddCart.addEventListener('click', function (e) {
        e.preventDefault();

        const currentProduct = document.querySelector(".activeColor");
        if (!currentProduct) return;

        const category = currentProduct.dataset.category;
        const color = currentProduct.dataset.color;
        const id = currentProduct.dataset.id;
        const size = "S";

        fetch('../Database/add_item_to_cart.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded'
            },
            credentials: 'include',
            body: `product_category=${encodeURIComponent(category)}&product_color=${encodeURIComponent(color)}&cart_size=${encodeURIComponent(size)}&product_id=${parseInt(id, 10)}`
        })
            .then(response => response.json())
            .then(data => {
                if (data.status == "success") {
                    Toast();
                } else if (data.status == "failed" && data.redirect == "true") {
                    window.location.replace(data.href);
                } else {
                    alert(data.message);
                }
            })
            .catch(error => {
                console.error('Error updating cart:', error);
            });
    });
}

// Color Data
const outerColorBtn = document.querySelectorAll(".variantBtn");

outerColorBtn.forEach(btn => {
    btn.addEventListener('click', function (e) {
        e.stopPropagation();

        const modalImg = document.querySelector("#main-preview");
        const stockBadge = document.querySelector(".stock");

        if (Number(this.dataset.stock) <= 0) {
            if (modalAddCart) {
                modalAddCart.disabled = true;
                modalAddCart.style.background = "gray";
                modalAddCart.textContent = "OUT OF STOCK";
            }
            if (modalImg) modalImg.classList.add("grayscale-[80%]", "opacity-60");
            if (stockBadge) stockBadge.classList.remove("hidden");
        } else {
            if (modalAddCart) {
                modalAddCart.disabled = false;
                modalAddCart.style.background = "";
                modalAddCart.textContent = "ADD TO BAG";
            }
            if (modalImg) modalImg.classList.remove("grayscale-[80%]", "opacity-60");
            if (stockBadge) stockBadge.classList.add("hidden");
        }
    });
});