<?php
include('host.php');
header('Content-Type: application/json; charset=utf-8');

if ($conn->connect_error) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Database error.'
    ]);
    exit;
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id <= 0) {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'message' => 'Order id not valid.'
    ]);
    exit;
}

$rows = $conn->execute_query(
    "SELECT
        orders.id,
        orders.user_id,
        orders.order_state,
        orders.order_name,
        orders.order_original_price,
        orders.order_final_price,
        orders.order_delivery_fee,
        orders.created_at,
        orders.discount,
        orders.ship_discount AS sdiscount,
        orders.order_address,
        order_items.order_id,
        order_items.product_name,
        order_items.quantity AS order_quantity,
        product_variant.product_img AS img
    FROM orders
    JOIN order_items ON orders.id = order_items.order_id
    LEFT JOIN product_variant ON (
        order_items.product_id = product_variant.product_id
        AND LOWER(TRIM(order_items.color)) = LOWER(TRIM(product_variant.product_color))
    )
    WHERE orders.id = ?",
    [$id]
)->fetch_all(MYSQLI_ASSOC);

if (empty($rows)) {
    http_response_code(404);
    echo json_encode([
        'status' => 'error',
        'message' => 'Order not found.'
    ]);
    exit;
}

$state = $rows[0]['order_state'] ?? '';

if ($state === 'completed') {
    echo json_encode([
        'status' => 'success',
        'data' => $rows
    ]);
} else {
    echo json_encode([
        'status' => 'not_delivered',
        'message' => "Current: {$state}"
    ]);
}
?>