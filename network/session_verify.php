<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$incomingSessId = $_COOKIE['PHPSESSID'] ?? ($_SERVER['HTTP_X_PHP_SESSION_ID'] ?? '');
if (is_string($incomingSessId) && $incomingSessId !== '') {
    if (preg_match('/^[a-zA-Z0-9,-]{10,128}$/', $incomingSessId)) {
        session_id($incomingSessId);
    } else {
        http_response_code(401);
        echo json_encode([
            'authenticated' => false,
            'message'       => 'Invalid PHPSESSID format.'
        ]);
        exit;
    }
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$rawUserId = $_SESSION['user_id'] ?? null;
$csrfToken = $_SESSION['csrf_token'] ?? null;

$userId = 0;
if (is_int($rawUserId)) {
    $userId = $rawUserId;
} elseif (is_string($rawUserId) && ctype_digit($rawUserId)) {
    $userId = (int)$rawUserId;
}

if ($userId <= 0) {
    http_response_code(401);
    echo json_encode([
        'authenticated' => false,
        'message'       => 'Session expired.'
    ]);
    exit;
}

http_response_code(200);
echo json_encode([
    'authenticated' => true,
    'user_id'       => $userId,
    'csrf_token'    => is_string($csrfToken) ? $csrfToken : '',
    'message'       => 'OK'
]);