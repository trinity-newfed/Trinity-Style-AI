<?php 
include('host.php');
header('Content-Type: application/json; charset=utf-8');

if ($conn->connect_error) {
    die("error" . $conn->connect_error);
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$role = $_SESSION['role'] ?? '';
if (!in_array($role, ['adminTan', 'adminTrung'], true)) {
    $_SESSION['error'] = "Restrict permission!";
    header("Location: ../Pages/home.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit("Method not allowed.");
}

$id = $_POST['id'] ?? '';
$userID = $_POST['userID'] ?? '';
$increase = $_POST['increase'] ?? '';

if(!empty($id) && !empty($userID) && !empty($increase) || $id !== NULL && $userID !== NULL && $increase !== NULL) {
    $conn->execute_query(
    "INSERT INTO user_purchase_history (user_id, order_id, increase_number)
     VALUES (?, ?, ?)
     ON DUPLICATE KEY UPDATE order_id = order_id",
    [$userID, $id, $increase]
    );

    $affectedRows = $conn->affected_rows;

    if($affectedRows > 0) {
        $conn->execute_query("UPDATE orders SET order_state = ? WHERE id = ?",['delivered', $id]);
        $conn->execute_query("INSERT INTO order_tracking(order_id, user_id, order_state) VALUES(?, ?, ?)",[$id, $userID, 'delivered']);
        
        $message = "Update successfully!";
    }else{
        $message = "Update Failed, missing or duplicate rows";
    }

    echo json_encode([
        "status" => "success",
        "message" => $message
    ]);
}else {
    echo json_encode([
        "status" => "failed",
        "message" => "Failed"
    ]);
}
?>