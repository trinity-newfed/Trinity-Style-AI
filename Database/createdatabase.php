<?php
include('host.php');

if ($conn->connect_error) {
    die("error" . $conn->connect_error);
}

$sql = "CREATE DATABASE IF NOT EXISTS $dbname";

if ($conn->query($sql)) {

} else {
    echo "<script>alert('Database khởi tạo thất bại')</script>";
}
$conn->select_db($dbname);


//Product Table
$conn->query("CREATE TABLE IF NOT EXISTS products(
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_name VARCHAR(100),
    product_group INT,
    product_price DECIMAL(10,2),
    product_category ENUM('collections','men','women','accesories'),
    product_type VARCHAR(255),
    product_describe TEXT,
    color_display VARCHAR(30),
    product_img VARCHAR(255),
    product_img1 VARCHAR(255),
    product_img2 VARCHAR(255),
    product_is_delete TINYINT(1) DEFAULT 0,
    product_state ENUM('active','inactive') DEFAULT 'active',
    UNIQUE KEY unique_product (product_name, product_category)
    )");

//Variant Table
$conn->query("CREATE TABLE IF NOT EXISTS product_variant(
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_id INT,
    product_price DECIMAL(10,2),
    product_color VARCHAR(255),
    product_size VARCHAR(255),
    product_img VARCHAR(255),
    product_img1 VARCHAR(255),
    product_img2 VARCHAR(255),
    product_stock INT DEFAULT 999,
    product_is_delete TINYINT(1) DEFAULT 0,
    product_state ENUM('active','inactive') DEFAULT 'active',
    UNIQUE KEY unique_variant (product_id, product_color)
    )");

//Sold Table
$conn->query("CREATE TABLE IF NOT EXISTS product_sold(
    id INT(10) AUTO_INCREMENT PRIMARY KEY,
    product_id INT,
    sold INT DEFAULT 0,
    product_color VARCHAR(255),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP 
    )");

//Cart Table
$conn->query("CREATE TABLE IF NOT EXISTS cart(
    id INT(10) AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    product_category VARCHAR(100),
    product_color VARCHAR(100),
    cart_size ENUM('S','M','L','XL') DEFAULT 'S',
    product_id INT,
    quantity INT,
    UNIQUE KEY unique_cart_item (user_id, product_id, product_category, product_color, cart_size)
    )");

//Orders Table
$conn->query("CREATE TABLE IF NOT EXISTS orders(
    id INT(10) AUTO_INCREMENT PRIMARY KEY,
    user_id VARCHAR(100),
    order_name VARCHAR(100),
    order_original_price DECIMAL(10,2),
    order_delivery_fee DECIMAL(10,2),
    discount INT,
    ship_discount INT,
    order_final_price DECIMAL(10,2),
    order_address VARCHAR(255),
    order_state ENUM('success','cancel','delivery','delivered','completed','refund','warranty'),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");

//Order Tracking
$conn->query("CREATE TABLE IF NOT EXISTS order_tracking(
    id INT(10) AUTO_INCREMENT PRIMARY KEY,
    order_id VARCHAR(100),
    user_id VARCHAR(100),
    order_state TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

//Order (Items) Table
$conn->query("CREATE TABLE IF NOT EXISTS order_items(
    id INT(10) AUTO_INCREMENT PRIMARY KEY,
    order_id VARCHAR(100),
    product_name VARCHAR(100),
    product_id INT,
    price DECIMAL(10,2),
    img VARCHAR(255),
    color VARCHAR(100),
    size VARCHAR(100),
    quantity INT(10)
    )");

//User Table
$conn->query("CREATE TABLE IF NOT EXISTS userdata(
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(40) UNIQUE NOT NULL,
    img VARCHAR(255),
    user_password VARCHAR(255) NOT NULL,
    user_address VARCHAR(100),
    user_hotline VARCHAR(20),
    user_tier ENUM('1','2','3','4') DEFAULT '1',
    user_limit_tryon ENUM('10','30','50','100') DEFAULT '10',
    user_limit_tryon_daily INT DEFAULT 10,
    user_limit_password INT DEFAULT 0,
    next_limit_reset TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

//User (Spent) Table
$conn->query("CREATE TABLE IF NOT EXISTS user_total_spent(
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    total_spent DECIMAL(10,2),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

//User (Contact) Table
$conn->query("CREATE TABLE IF NOT EXISTS contact(
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(40) UNIQUE NOT NULL,
    name VARCHAR(255) NOT NULL,
    address VARCHAR(100),
    hotline VARCHAR(20),
    more VARCHAR(255),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

//Otp Table
$conn->query("CREATE TABLE IF NOT EXISTS user_otp(
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(40),
    otp VARCHAR(255),
    expire_at INT,
    max_otp INT DEFAULT 0,
    next_reset_otp TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY unique_email (email)
    )");

//Policy Table
$conn->query("CREATE TABLE IF NOT EXISTS user_policy_agreement(
    user_id INT,
    policy_id ENUM('terms','privacy','ai_usage','delivery'),
    policy_version TEXT,
    agree_at TIMESTAMP
    )");

//Vouchers Table
$conn->query("CREATE TABLE IF NOT EXISTS vouchers(
    id INT AUTO_INCREMENT PRIMARY KEY,
    voucher_discount INT,
    voucher_condition INT,
    voucher_max INT,
    voucher_type ENUM('order','shipping'),
    voucher_min_tier ENUM('1','2','3','4'),
    vouchcer_state ENUM('active','inactive') DEFAULT 'active',
    starts_date VARCHAR(255),
    end_date VARCHAR(255),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

//User Voucher Table
$conn->query("CREATE TABLE IF NOT EXISTS user_voucher(
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id VARCHAR(100),
    voucher_id VARCHAR(255),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

//Used Voucher Table
$conn->query("CREATE TABLE IF NOT EXISTS used_voucher(
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id VARCHAR(100),
    voucher_id VARCHAR(255),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

//Tryon Table
$conn->query("CREATE TABLE IF NOT EXISTS tryon(
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id VARCHAR(255),
    cloth_path VARCHAR(255),
    result_img VARCHAR(255),
    product_id INT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

//Agent Chat Support 
try {
    $conn->query("CREATE USER IF NOT EXISTS 'chat-agent-support'@'%' IDENTIFIED BY 'chatagent123'");

    $conn->query("REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'chat-agent-support'@'%'");

    $conn->query("GRANT SELECT ON {$dbname}.products TO 'chat-agent-support'@'%'");
    $conn->query("GRANT SELECT ON {$dbname}.product_variant TO 'chat-agent-support'@'%'");
    $conn->query("GRANT SELECT ON {$dbname}.vouchers TO 'chat-agent-support'@'%'");
    $conn->query("GRANT SELECT ON {$dbname}.orders TO 'chat-agent-support'@'%'");
    $conn->query("GRANT SELECT ON {$dbname}.order_items TO 'chat-agent-support'@'%'");

    $conn->query("FLUSH PRIVILEGES");
} catch (Exception $e) {
    echo $e;
    exit;
}

try {
    $conn->query("CREATE USER IF NOT EXISTS 'trinity_user'@'%' IDENTIFIED BY 'trinity_pass'");

    $conn->query("ALTER USER 'trinity_user'@'%' IDENTIFIED BY 'trinity_pass'");
    $conn->query("GRANT ALL PRIVILEGES ON `TF_Database`.* TO 'trinity_user'@'%'");
    $conn->query("FLUSH PRIVILEGES");
} catch (Exception $e) {
    echo $e;
    exit;
}
?>