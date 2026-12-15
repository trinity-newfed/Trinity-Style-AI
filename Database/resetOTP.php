<?php
require __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\Exception;

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$dotenv = Dotenv\Dotenv::createImmutable(dirname(__DIR__));
$dotenv->load();

include('host.php');

if ($conn->connect_error) {
    die("error " . $conn->connect_error);
}

$email = $_SESSION['otp_email'] ?? '';
if ($email === '') {
    die("Email not found in session.");
}

$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
$cooldownTime = 30;
$otpExpire = 180;
$maxAttempt = 3;
$resetLockDuration = 600;

$stmt = $conn->prepare("SELECT otp, expire_at, max_otp, created_at, next_reset_otp FROM user_otp WHERE email = ? LIMIT 1");
$stmt->bind_param("s", $email);
$stmt->execute();
$result = $stmt->get_result();
$check = $result->fetch_assoc();
$stmt->close();

$now = time();

if ($check) {
    $lastSent = strtotime($check['created_at'] ?? '');
    $maxOtp = (int) ($check['max_otp'] ?? 0);

    $nextResetRaw = $check['next_reset_otp'] ?? null;
    $nextResetOtp = 0;
    if ($nextResetRaw !== null && $nextResetRaw !== '') {
        $nextResetOtp = is_numeric($nextResetRaw)
            ? (int) $nextResetRaw
            : (int) strtotime((string) $nextResetRaw);
    }

    if ($lastSent === false) {
        die("Error: invalid created_at timestamp.");
    }

    if ($nextResetOtp > 0) {
        if ($now >= $nextResetOtp) {
            $maxOtp = 0;
            $nextResetOtp = 0;

            $resetStmt = $conn->prepare("UPDATE user_otp SET max_otp = 0, next_reset_otp = NULL WHERE email = ?");
            $resetStmt->bind_param("s", $email);
            $resetStmt->execute();
            $resetStmt->close();
        } elseif ($isPost || $maxOtp >= $maxAttempt) {
            $remaining = $nextResetOtp - $now;
            echo json_encode([
                'status' => false,
                'color' => '#FFCCCC',
                'message' => "Too many requests. Please try again after {$remaining} seconds.",
                'next_reset_otp' => $nextResetOtp
            ]);
            exit;
        }
    } elseif ($now > ($lastSent + 300)) {
        $maxOtp = 0;
    }

    if (($lastSent + $cooldownTime) > $now) {
        echo "Not available yet: " . date('Y-m-d H:i:s', $lastSent + $cooldownTime) . " | Current:" . date('Y-m-d H:i:s', $now);
        exit;
    }

    $nextMaxOtp = $maxOtp + 1;
    $newNextResetTimestamp = ($nextMaxOtp >= $maxAttempt) ? ($now + $resetLockDuration) : null;
    $newNextResetDatetime = $newNextResetTimestamp !== null
        ? date('Y-m-d H:i:s', $newNextResetTimestamp)
        : null;

    $otp = random_int(100000, 999999);
    $hashedOtp = password_hash($otp, PASSWORD_DEFAULT);
    $expire = $now + $otpExpire;
    $created_at = date('Y-m-d H:i:s', $now);

    $stmt = $conn->prepare("UPDATE user_otp
        SET otp = ?, expire_at = ?, max_otp = ?, created_at = ?, next_reset_otp = ?
        WHERE email = ?");
    $stmt->bind_param("siisss", $hashedOtp, $expire, $nextMaxOtp, $created_at, $newNextResetDatetime, $email);
    $stmt->execute();
    $stmt->close();

    if ($nextMaxOtp >= $maxAttempt) {
        $_SESSION['otp_expire'] = $expire;
        echo json_encode([
            'status' => false,
            'color' => '#FFCCCC',
            'message' => 'Too many requests, please try again later!',
            'next_reset_otp' => $newNextResetTimestamp,
            'max_otp' => $nextMaxOtp
        ]);
        exit;
    }

} else {
    $otp = random_int(100000, 999999);
    $hashedOtp = password_hash($otp, PASSWORD_DEFAULT);
    $expire = $now + $otpExpire;
    $created_at = date('Y-m-d H:i:s', $now);
    $maxOtp = 1;
    $newNextResetTimestamp = ($maxOtp >= $maxAttempt) ? ($now + $resetLockDuration) : null;
    $newNextResetDatetime = $newNextResetTimestamp !== null
        ? date('Y-m-d H:i:s', $newNextResetTimestamp)
        : null;

    $stmt = $conn->prepare("INSERT INTO user_otp (email, otp, expire_at, max_otp, created_at, next_reset_otp)
                            VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("ssiiss", $email, $hashedOtp, $expire, $maxOtp, $created_at, $newNextResetDatetime);
    $stmt->execute();
    $stmt->close();
}

try {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? "https://" : "http://";
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $baseUrl = $_ENV['APP_URL'] ?? ($protocol . $host);

    $url = rtrim($baseUrl, '/') . "/Database/loginMail.php";

    $key = "trinitySMTP2026";
    $timestamp = time();
    $tempToken = hash_hmac('sha256', $email . $timestamp, $key);

    $param = [
        'email' => $email,
        'timestamp' => $timestamp,
        'token' => $tempToken,
        'content' => 'Your New OTP'
    ];

    $redisHost = $_ENV['REDIS_MAIL_HOST'] ?? 'trinity_redis_mail';
    $redisPort = (int) ($_ENV['REDIS_MAIL_PORT'] ?? 6379);

    try {
        $redis = new Predis\Client([
            'scheme' => 'tcp',
            'host'   => $redisHost,
            'port'   => $redisPort,
            'timeout' => 2.0,
        ]);

        $job_data = json_encode([
            'url' => $url,
            'param' => $param,
            'created_at' => time()
        ]);

        $redis->rpush('smtp_mail_queue', $job_data);

        echo json_encode([
            'status' => true,
            'color' => '#daffcc',
            'message' => 'New OTP sent successfully.',
            'expire_at' => $expire,
            'max_otp' => $nextMaxOtp ?? $maxOtp
        ]);
    } catch (\Throwable $e) {
        echo json_encode([
            'status' => false,
            'color' => '#FFCCCC',
            'message' => 'Redis Error: ' . $e->getMessage()
        ]);
        exit;
    }
} catch (Exception $e) {
    error_log("Redis Queue Error: " . $e->getMessage());
}