<?php
declare(strict_types=1);

include('host.php');
header('Content-Type: application/json; charset=utf-8');

if ($conn->connect_error) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Database connection error.'
    ]);
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$role = $_SESSION['role'] ?? '';
if (!in_array($role, ['adminTan', 'adminTrung'], true)) {
    http_response_code(403);
    echo json_encode([
        'status' => 'failed',
        'message' => 'Restrict permission!'
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'status' => 'failed',
        'message' => 'Method not allowed.'
    ]);
    exit;
}

$orderId = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
$newState = trim((string) ($_POST['order_state'] ?? ''));

$allowedStates = ['pending', 'processing', 'shipping', 'delivered', 'completed', 'cancelled', 'refund', 'warranty'];
if (!$orderId || $orderId <= 0 || !in_array($newState, $allowedStates, true)) {
    http_response_code(400);
    echo json_encode([
        'status' => 'failed',
        'message' => 'Invalid order ID or order state.'
    ]);
    exit;
}

$spendingImpactStates = ['completed', 'cancelled', 'refund'];

function resolveTierAndLimit(int $totalOrdersCount, float $totalSpent): array
{
    if (($totalOrdersCount >= 40 && $totalSpent >= 2500) || $totalSpent >= 5000) {
        return ['tier' => '4', 'limit' => 100];
    }
    if (($totalOrdersCount >= 25 && $totalSpent >= 1000) || $totalSpent >= 2000) {
        return ['tier' => '3', 'limit' => 50];
    }
    if (($totalOrdersCount >= 10 && $totalSpent >= 200) || $totalSpent >= 500) {
        return ['tier' => '2', 'limit' => 30];
    }
    return ['tier' => '1', 'limit' => 10]; 
}

$orderRow = $conn->execute_query(
    "SELECT id, user_id, order_state FROM orders WHERE id = ?",
    [$orderId]
)->fetch_assoc();

if (!$orderRow) {
    http_response_code(404);
    echo json_encode([
        'status' => 'failed',
        'message' => 'Order not found.'
    ]);
    exit;
}

$userId = (int) $orderRow['user_id'];
$oldState = (string) ($orderRow['order_state'] ?? '');

if ($oldState === $newState) {
    echo json_encode([
        'status' => 'no_change',
        'message' => 'Order state is already unchanged.'
    ]);
    exit;
}

$shouldRecalculateSpending = in_array($oldState, $spendingImpactStates, true)
    || in_array($newState, $spendingImpactStates, true);

$conn->begin_transaction();

try {
    $conn->execute_query(
        "UPDATE orders SET order_state = ? WHERE id = ?",
        [$newState, $orderId]
    );

    $conn->execute_query(
        "INSERT INTO order_tracking (order_id, user_id, order_state) VALUES (?, ?, ?)",
        [$orderId, $userId, $newState]
    );

    $totalSpent = null;
    $totalOrdersCount = null;
    $newTier = null;
    $newLimit = null;

    if ($shouldRecalculateSpending) {
        $summaryRow = $conn->execute_query(
            "SELECT
                COUNT(*) AS order_count,
                COALESCE(SUM(order_final_price), 0) AS total_spent
             FROM orders
             WHERE user_id = ? AND order_state = 'completed'",
            [$userId]
        )->fetch_assoc();

        $totalOrdersCount = (int) ($summaryRow['order_count'] ?? 0);
        $totalSpent = round((float) ($summaryRow['total_spent'] ?? 0), 2);

        $conn->execute_query(
            "INSERT INTO user_total_spent (user_id, total_spent)
             VALUES (?, ?)
             ON DUPLICATE KEY UPDATE total_spent = VALUES(total_spent)",
            [$userId, $totalSpent]
        );

        $userDataRow = $conn->execute_query(
            "SELECT user_tier, user_limit_tryon_daily FROM userdata WHERE id = ?",
            [$userId]
        )->fetch_assoc();

        $currentTier = (string) ($userDataRow['user_tier'] ?? '1');
        $currentLimit = (int) ($userDataRow['user_limit_tryon_daily'] ?? 10);

        $resolved = resolveTierAndLimit($totalOrdersCount, $totalSpent);
        $newTier = $resolved['tier'];
        $newLimit = $resolved['limit'];

        if ($newTier !== $currentTier || $newLimit !== $currentLimit) {
            $conn->execute_query(
                "UPDATE userdata SET user_tier = ?, user_limit_tryon_daily = ? WHERE id = ?",
                [$newTier, $newLimit, $userId]
            );
        }
    }

    $conn->commit();

    echo json_encode([
        'status' => 'success',
        'message' => 'Order updated successfully.',
        'order_id' => $orderId,
        'user_id' => $userId,
        'old_state' => $oldState,
        'new_state' => $newState,
        'total_spent' => $totalSpent,
        'tier' => $newTier,
        'limit' => $newLimit
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Failed to update order.'
    ]);
}
?>