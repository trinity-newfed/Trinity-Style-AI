<?php
include('../Database/host.php');
session_start();

$bg_images = [
  "https://images.unsplash.com/photo-1490481651871-ab68de25d43d?q=80&w=2070",
  "https://images.unsplash.com/photo-1483985988355-763728e1935b?q=80&w=2070",
  "https://images.unsplash.com/photo-1441984904996-e0b6ba687e04?q=80&w=2070"
];
$selected_bg = $bg_images[array_rand($bg_images)];

$show_otp_form = false;
$display_email = "";
$expire = 0;
$max_otp = 0;
$reg_expire = 0;
$reg_max_otp = 0;

function parseTimestamp($val) {
  if ($val === null || $val === '') return 0;
  if (is_numeric($val)) return (int) $val;
  $ts = strtotime((string) $val);
  return $ts !== false ? (int) $ts : 0;
}

function resolveCountdownTarget($row, $fallbackExpire = 0) {
  $now = time();
  $maxOtp = isset($row['max_otp']) ? (int) $row['max_otp'] : 0;
  $expireAt = isset($row['expire_at']) ? (int) $row['expire_at'] : (int) $fallbackExpire;
  $nextReset = isset($row['next_reset_otp']) ? parseTimestamp($row['next_reset_otp']) : 0;

  if ($nextReset > $now) {
    return $nextReset;
  }
  if ($maxOtp >= 3) {
    return $nextReset > 0 ? $nextReset : ($now + 600);
  }
  return $expireAt;
}

function getOtpMeta($conn, $email) {
  $meta = ['target_at' => 0, 'expire_at' => 0, 'max_otp' => 0, 'next_reset_otp' => 0];
  if (!$email || !$conn) return $meta;
  $stmt = $conn->prepare("SELECT expire_at, max_otp, next_reset_otp FROM user_otp WHERE email = ? LIMIT 1");
  $stmt->bind_param("s", $email);
  $stmt->execute();
  $res = $stmt->get_result();
  if ($row = $res ? $res->fetch_assoc() : null) {
    $meta['expire_at'] = isset($row['expire_at']) ? (int) $row['expire_at'] : 0;
    $meta['max_otp'] = isset($row['max_otp']) ? (int) $row['max_otp'] : 0;
    $meta['next_reset_otp'] = isset($row['next_reset_otp']) ? parseTimestamp($row['next_reset_otp']) : 0;
    $meta['target_at'] = resolveCountdownTarget($row, $meta['expire_at']);
  }
  $stmt->close();
  return $meta;
}

if (isset($_SESSION['register_data'])) {
  $show_otp_form = true;
  $display_email = is_array($_SESSION['register_data'])
    ? ($_SESSION['register_data']['email'] ?? '')
    : (string) $_SESSION['register_data'];
  $otpMeta = getOtpMeta($conn, $display_email);
  $expire = $otpMeta['target_at'];
  $max_otp = $otpMeta['max_otp'];
} elseif (isset($_SESSION['otp']) || isset($_SESSION['admin_otp'])) {
  $show_otp_form = true;
  $display_email = $_SESSION['otp_email'] ?? $_SESSION['admin_username'] ?? "Your Registered Email";
  $sessionExpire = (int) ($_SESSION['otp_expire'] ?? $_SESSION['admin_otp_expire'] ?? 0);
  $expire = $sessionExpire;
  if (!empty($_SESSION['otp_email'])) {
    $otpMeta = getOtpMeta($conn, $_SESSION['otp_email']);
    $max_otp = $otpMeta['max_otp'];
    $expire = resolveCountdownTarget($otpMeta, $sessionExpire);
  }
}

$reg_email_check = $_GET['email'] ?? (is_array($_SESSION['pending_register_email'] ?? null) ? '' : ($_SESSION['pending_register_email'] ?? ''));
if ($reg_email_check) {
  $regMeta = getOtpMeta($conn, $reg_email_check);
  $reg_expire = $regMeta['target_at'];
  $reg_max_otp = $regMeta['max_otp'];
} elseif (!empty($_SESSION['register_otp_expire'])) {
  $reg_expire = (int) $_SESSION['register_otp_expire'];
}

$otp_hidden_email = $_SESSION['otp_email'] ?? ($show_otp_form ? $display_email : '');
?>
<!doctype html>
<html lang="en" class="h-full">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>TRINITY — AUTHENTICATION</title>
  <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;400;500&family=Playfair+Display:ital,wght@0,400;0,700;1,400&display=swap" rel="stylesheet" />
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="icon" type="image/png" href="../Pictures/Banners/logo.png">
  <script>
    tailwind.config = {
      theme: {
        extend: {
          fontFamily: {
            sans: ['Montserrat', 'sans-serif'],
            serif: ['Playfair Display', 'serif']
          }
        }
      }
    }
  </script>
  <style>
    body { user-select: none; }
    .form-container { transition: all 0.5s cubic-bezier(0.4, 0, 0.2, 1); }
    .no-scrollbar::-webkit-scrollbar { display: none; }
    input:focus + label,
    input:not(:placeholder-shown) + label {
      transform: translateY(-1.5rem) scale(0.85);
      color: #000;
    }
    .bg-overlay {
      background: linear-gradient(to right, rgba(0, 0, 0, 0.4) 0%, rgba(0, 0, 0, 0.1) 100%);
    }
  </style>
</head>

<body class="h-full bg-zinc-50 font-sans text-zinc-900 overflow-hidden">

  <div class="fixed inset-0 z-0">
    <img src="<?= htmlspecialchars($selected_bg) ?>" class="w-full h-full object-cover grayscale-[30%]" alt="Fashion Background">
    <div class="absolute inset-0 bg-overlay"></div>
  </div>

  <main class="relative h-full w-full flex items-center justify-center p-4 sm:p-8 z-10">
    <div class="bg-white w-full max-w-[1000px] h-full max-h-[700px] flex overflow-hidden shadow-[0_30px_60px_-15px_rgba(0,0,0,0.3)]">

      <div class="hidden md:flex md:w-1/2 bg-zinc-900 relative items-center justify-center p-12 text-white overflow-hidden">
        <div class="absolute inset-0 opacity-40">
          <img src="<?= htmlspecialchars($selected_bg) ?>" class="w-full h-full object-cover scale-110" alt="Sidebar view">
        </div>
        <div class="relative z-10 border border-white/30 p-8 text-center backdrop-blur-sm">
          <p class="font-serif italic text-xl mb-4">The Trinity Archive</p>
          <div class="w-12 h-px bg-white mx-auto mb-4"></div>
          <p class="text-[10px] tracking-[0.4em] uppercase opacity-70">Define your identity</p>
        </div>
        <div class="absolute bottom-8 left-8">
          <h1 onclick="window.location.href='../Pages/home.php'" class="text-2xl font-serif tracking-widest cursor-pointer hover:opacity-50 transition">TRINITY.</h1>
        </div>
      </div>

      <div class="relative w-full md:w-1/2 flex flex-col px-8 py-8 sm:py-12 overflow-y-auto no-scrollbar">

        <div class="mb-3 sm:mb-10 text-center">
          <h2 class="text-xs tracking-[0.5em] uppercase text-zinc-400 mb-2">Member Portal</h2>
          <div class="w-8 h-px bg-zinc-200 mx-auto"></div>
        </div>

        <?php if ($show_otp_form): ?>
          <form action="<?= isset($_SESSION['register_data']) ? '../Database/register.php' : '../Database/login.php' ?>" method="POST" id="otpForm" class="space-y-8">
            <div class="text-center">
              <h3 class="font-serif text-2xl">Security Verification</h3>
              <p class="text-[11px] text-zinc-500 mt-2 uppercase tracking-wide">Sent to: <?= htmlspecialchars($display_email) ?></p>
            </div>
            <div class="relative border-b border-zinc-200 focus-within:border-zinc-900 transition-all">
              <input type="hidden" name="email" value="<?= htmlspecialchars($otp_hidden_email) ?>">
              <input type="text" name="<?= isset($_SESSION['register_data']) ? 'registerOtp' : 'otp' ?>" maxlength="6" pattern="\d{6}" required placeholder=" "
                class="peer w-full bg-transparent py-3 text-center text-xl tracking-[0.8em] outline-none" />
              <label class="absolute left-0 top-3 text-[10px] uppercase tracking-widest text-zinc-400 transition-all pointer-events-none origin-left">Enter 6-Digit OTP</label>
            </div>
            <button type="submit" class="submit w-full py-4 bg-zinc-900 text-white text-[10px] uppercase tracking-[0.3em] hover:bg-zinc-800 transition shadow-lg">Verify Secure Key</button>
            <div class="text-center pt-4">
              <span id="countdown" class="text-[10px] text-zinc-400 tracking-widest"></span>
              <button type="button" id="resent" data-email="<?= htmlspecialchars($otp_hidden_email) ?>" data-max-otp="<?= (int) $max_otp ?>" class="resend-otp-btn hidden text-[10px] underline underline-offset-4 tracking-widest uppercase hover:text-black transition">Request New Code</button>
            </div>
            <div class="text-center">
              <a href="../Database/outAdmin.php" class="text-[10px] text-zinc-400 hover:text-black transition tracking-widest underline underline-offset-4 uppercase">Cancel Verification</a>
            </div>
          </form>

        <?php else: ?>

          <form action="../Database/login.php" method="POST" id="loginForm" class="form-container space-y-8 opacity-100">
            <div class="text-center mb-10">
              <h3 class="font-serif text-3xl">Sign In</h3>
            </div>
            <div class="space-y-6">
              <div class="relative border-b border-zinc-200 focus-within:border-zinc-900 transition-all">
                <input type="text" name="email" required placeholder=" " class="peer w-full bg-transparent py-3 outline-none text-sm font-light tracking-wide" />
                <label class="absolute left-0 top-3 text-[10px] uppercase tracking-widest text-zinc-400 transition-all pointer-events-none origin-left">Email</label>
              </div>
              <div class="relative border-b border-zinc-200 focus-within:border-zinc-900 transition-all" id="password_layer">
                <input type="password" name="user_password" id="user_password" required placeholder=" " class="peer w-full bg-transparent py-3 outline-none text-sm font-light tracking-wide" />
                <label class="absolute left-0 top-3 text-[10px] uppercase tracking-widest text-zinc-400 transition-all pointer-events-none origin-left">Password</label>
              </div>
            </div>
            <div class="flex items-center justify-between">
              <label class="flex items-center text-[10px] tracking-widest text-zinc-400 cursor-pointer">
                <input type="checkbox" name="passless" id="passlessCheckbox" value="1" class="hidden peer">
                <div class="w-3 h-3 border border-zinc-300 mr-2 peer-checked:bg-zinc-900 peer-checked:border-zinc-900 transition"></div>
                PASSWORDLESS ACCESS
              </label>
              <a href="resetPass.php" class="text-[10px] text-zinc-400 hover:text-black tracking-widest transition">Forgot?</a>
            </div>
            <button type="submit" class="submit w-full py-4 bg-zinc-900 text-white text-[10px] uppercase tracking-[0.3em] hover:bg-zinc-800 transition shadow-lg">Authenticate</button>
            <p class="text-center text-[10px] tracking-widest text-zinc-400">
              Not a member? <button type="button" class="switch-form-btn text-black font-medium underline underline-offset-4">Register Account</button>
            </p>
          </form>

          <form action="../Database/register.php" method="POST" id="regForm" class="form-container space-y-5 hidden opacity-0 translate-y-4">
            <div class="text-center mb-6">
              <h3 class="font-serif text-3xl">Register</h3>
            </div>
            <div class="grid grid-cols-1 gap-4">
              <div class="relative border-b border-zinc-100 py-1">
                <input type="text" name="registerEmail" id="registerEmailInput" required placeholder=" " class="peer w-full bg-transparent py-2 text-xs outline-none" />
                <label class="absolute left-0 top-2 text-[9px] uppercase tracking-widest text-zinc-400 transition-all pointer-events-none origin-left">Email <span class="text-[red]">*</span></label>
              </div>
              <div class="relative border-b border-zinc-100 py-1">
                <input type="password" name="user_password" required placeholder=" " class="peer w-full bg-transparent py-2 text-xs outline-none" />
                <label class="absolute left-0 top-2 text-[9px] uppercase tracking-widest text-zinc-400 transition-all pointer-events-none origin-left">Password <span class="text-[red]">*</span></label>
              </div>
              <div class="relative border-b border-zinc-100 py-1">
                <input type="text" name="user_hotline" pattern="\d{10}" id="hotline" required placeholder=" " class="peer w-full bg-transparent py-2 text-xs outline-none" />
                <label class="absolute left-0 top-2 text-[9px] uppercase tracking-widest text-zinc-400 transition-all pointer-events-none origin-left">Hotline <span class="text-[red]">*</span></label>
              </div>
              <div class="relative address-container border-b border-zinc-100 py-1">
                <input type="text" id="address" name="user_address" oninput="searchAddress(this, 'toList')" required placeholder=" " class="peer w-full bg-transparent py-2 text-xs outline-none" />
                <label class="absolute left-0 top-2 text-[9px] uppercase tracking-widest text-zinc-400 transition-all pointer-events-none origin-left">Geolocation <span class="text-[red]">*</span></label>
                <div id="toList" class="hidden absolute top-full left-0 w-full max-h-32 bg-white shadow-2xl z-50 text-[10px] overflow-y-auto no-scrollbar border-t border-zinc-50"></div>
              </div>
            </div>

            <div id="regCountdownBox" class="text-center pt-1 <?= $reg_expire > 0 ? '' : 'hidden' ?>">
              <span id="regCountdown" class="text-[10px] text-zinc-500 tracking-widest uppercase"></span>
              <button type="button" id="regResendBtn" data-max-otp="<?= (int) $reg_max_otp ?>" class="resend-otp-btn hidden text-[10px] underline underline-offset-4 tracking-widest uppercase hover:text-black transition">Request New Code</button>
            </div>

            <button type="submit" class="submit w-full py-4 bg-zinc-900 text-white text-[10px] uppercase tracking-[0.3em] hover:bg-zinc-800 transition">Create Archive</button>
            <p class="text-center text-[10px] tracking-widest text-zinc-400">
              Already registered? <button type="button" class="switch-form-btn text-black font-medium underline underline-offset-4">Return to login</button>
            </p>
          </form>
        <?php endif; ?>

        <div class="toast text-center absolute bottom-[7%] sm:bottom-[10%] rounded left-[50%] -translate-x-1/2 translate-y-[60px] opacity-0 invisible transition-all duration-300 w-[80%] h-fit p-4 text-black text-xs tracking-wider"></div>
      </div>
    </div>
  </main>

  <script>
    const loginForm = document.getElementById("loginForm");
    const regForm = document.getElementById("regForm");
    let isAnimating = false;

    document.querySelectorAll(".switch-form-btn").forEach(btn => {
      btn.addEventListener("click", () => {
        if (isAnimating || !loginForm || !regForm) return;
        isAnimating = true;

        const toRegister = !loginForm.classList.contains("hidden");
        const hideEl = toRegister ? loginForm : regForm;
        const showEl = toRegister ? regForm : loginForm;

        hideEl.classList.remove("opacity-100", "translate-y-0");
        hideEl.classList.add("opacity-0", "translate-y-4");

        setTimeout(() => {
          hideEl.classList.add("hidden");
          showEl.classList.remove("hidden");
          setTimeout(() => {
            showEl.classList.remove("opacity-0", "translate-y-4");
            showEl.classList.add("opacity-100", "translate-y-0");
            isAnimating = false;
          }, 40);
        }, 300);
      });
    });

    const hotline = document.getElementById("hotline");
    hotline?.addEventListener("input", function () {
      let digits = this.value.replace(/\D/g, "");
      if (digits.length > 0 && digits[0] !== "0") digits = "0" + digits;
      this.value = digits.slice(0, 10);
      this.parentElement.style.borderBottomColor = this.value.length === 10 ? "#000" : "#f4f4f5";
    });

    const suggestBox = document.getElementById("toList");
    async function searchAddress(input) {
      if (!suggestBox) return;
      if (input.value.trim().length < 3) {
        suggestBox.classList.add("hidden");
        return;
      }
      try {
        const res = await fetch(`https://photon.komoot.io/api/?q=${encodeURIComponent(input.value)}&limit=5`);
        const data = await res.json();
        suggestBox.innerHTML = "";
        suggestBox.classList.remove("hidden");

        (data.features || []).forEach(place => {
          const p = place.properties || {};
          const name = p.name || p.city || p.country;
          if (!name) return;
          const div = document.createElement("div");
          div.className = "p-3 hover:bg-zinc-50 cursor-pointer border-b border-zinc-50 tracking-widest text-zinc-500 uppercase";
          div.textContent = name;
          div.onclick = () => {
            input.value = name;
            suggestBox.classList.add("hidden");
          };
          suggestBox.appendChild(div);
        });
      } catch (err) {
        console.error("Address search error:", err);
      }
    }

    function getTierDurationSeconds(maxOtp) {
      const n = Number(maxOtp) || 1;
      if (n >= 3) return 10 * 60;
      return n <= 1 ? 3 * 60 : 5 * 60;
    }

    function startCountdown(targetUnix, textEl, resendEl, boxEl) {
      if (!targetUnix || !textEl) return;
      boxEl?.classList.remove("hidden");

      const tick = () => {
        const rem = Number(targetUnix) - Math.floor(Date.now() / 1000);
        if (rem <= 0) {
          textEl.classList.add("hidden");
          resendEl?.classList.remove("hidden");
          return;
        }
        textEl.classList.remove("hidden");
        resendEl?.classList.add("hidden");
        const m = Math.floor(rem / 60);
        const s = rem % 60;
        textEl.textContent = `RETRY IN ${m}:${String(s).padStart(2, "0")}`;
      };

      tick();
      if (textEl._timer) clearInterval(textEl._timer);
      textEl._timer = setInterval(tick, 1000);
    }

    const otpCountdownEl = document.getElementById("countdown");
    const otpResendBtn = document.getElementById("resent");
    startCountdown(<?= json_encode($expire) ?>, otpCountdownEl, otpResendBtn);

    let regExpireTime = <?= json_encode($reg_expire) ?>;
    const regCountdownEl = document.getElementById("regCountdown");
    const regResendBtn = document.getElementById("regResendBtn");
    const regCountdownBox = document.getElementById("regCountdownBox");
    if (regExpireTime > 0) {
      startCountdown(regExpireTime, regCountdownEl, regResendBtn, regCountdownBox);
    }

    document.querySelectorAll(".resend-otp-btn").forEach(btn => {
      btn.addEventListener("click", async function (e) {
        e.preventDefault();
        if (this.disabled) return;
        this.disabled = true;

        const isRegResend = this.id === "regResendBtn";
        const targetTextEl = isRegResend ? regCountdownEl : otpCountdownEl;
        const targetBoxEl = isRegResend ? regCountdownBox : null;
        const regEmailVal = document.getElementById("registerEmailInput")?.value.trim() || "";
        const emailVal = this.dataset.email || regEmailVal;

        const body = new URLSearchParams();
        if (emailVal) body.append("email", emailVal);

        try {
          const res = await fetch("../Database/resetOTP.php", {
            method: "POST",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: body.toString()
          });

          const rawText = await res.text();
          let data = null;
          try {
            data = JSON.parse(rawText);
          } catch (_) {
            data = null;
          }

          const currentMax = Number(data?.max_otp ?? this.dataset.maxOtp ?? 1);
          const nextMax = data?.max_otp !== undefined ? Number(data.max_otp) : currentMax + 1;
          this.dataset.maxOtp = String(nextMax);

          const tierSeconds = getTierDurationSeconds(nextMax);
          const nextExpire = Number(data?.next_reset_otp || data?.expire_at || (Math.floor(Date.now() / 1000) + tierSeconds));

          if (isRegResend) {
            regExpireTime = nextExpire;
          }

          startCountdown(nextExpire, targetTextEl, this, targetBoxEl);

          if (data) {
            toastNoti(data);
          } else if (rawText.trim()) {
            toastNoti({ message: rawText.trim() });
          }
        } catch (err) {
          console.error("Resend OTP error:", err);
          toastNoti({ message: "Failed to request new OTP." });
        } finally {
          this.disabled = false;
        }
      });
    });

    if (new URLSearchParams(window.location.search).get("otp") && loginForm && regForm) {
      loginForm.classList.add("hidden");
      regForm.classList.remove("hidden", "opacity-0", "translate-y-4");
      regForm.classList.add("opacity-100", "translate-y-0");
    }

    const passless = document.getElementById("passlessCheckbox");
    const passLayer = document.getElementById("password_layer");
    const passInput = document.getElementById("user_password");
    passless?.addEventListener("change", function () {
      passLayer?.classList.toggle("hidden", this.checked);
      if (this.checked) passInput?.removeAttribute("required");
      else passInput?.setAttribute("required", "");
    });

    const toast = document.querySelector(".toast");
    let notiTimer = null;
    function toastNoti(data) {
      if (!toast || !data) return;
      clearTimeout(notiTimer);

      const isSuccess = data.status === true || data.status === "success" || data.status === "OTP_success";
      const bgColor = data.color || (data.status === undefined ? "" : (isSuccess ? "#daffcc" : "#FFCCCC"));
      if (bgColor) toast.style.background = bgColor;

      toast.textContent = data.message || "";
      toast.classList.remove("invisible", "opacity-0", "translate-y-[60px]");
      toast.classList.add("opacity-100", "translate-y-[30px]");

      notiTimer = setTimeout(() => {
        toast.classList.remove("opacity-100", "translate-y-[30px]");
        toast.classList.add("opacity-0", "translate-y-[60px]");
        setTimeout(() => toast.classList.add("invisible"), 300);
      }, 5000);
    }

    document.querySelectorAll("form").forEach(form => {
      form.addEventListener("submit", async function (e) {
        e.preventDefault();
        try {
          const res = await fetch(this.getAttribute("action"), {
            method: "POST",
            body: new FormData(this)
          });
          if (!res.ok) throw new Error("Server error, please try again later!");
          const data = await res.json();

          if (this.id === "regForm" && (data.otp === "required" || data.expire_at)) {
            const nextExpire = data.expire_at
              ? Number(data.expire_at)
              : Math.floor(Date.now() / 1000) + 120;
            if (data.max_otp !== undefined && regResendBtn) {
              regResendBtn.dataset.maxOtp = String(data.max_otp);
            }
            startCountdown(nextExpire, regCountdownEl, regResendBtn, regCountdownBox);
          }

          toastNoti(data);

          if (data.otp === "required") {
            setTimeout(() => window.location.reload(), 3000);
          } else if (data.redirect === "true" && data.redirectLink) {
            setTimeout(() => { window.location.href = data.redirectLink; }, 100);
          } else if (data.status === "OTP_success") {
            setTimeout(() => { window.location.href = "../Pages/home.php"; }, 1500);
          }
        } catch (error) {
          console.error("Error:", error);
          toastNoti({ status: false, message: error.message });
        }
      });
    });
  </script>
</body>

</html>