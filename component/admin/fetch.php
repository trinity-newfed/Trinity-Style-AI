<?php
//PRODUCT FETCH
$product = $conn
    ->query("SELECT 
                products.id AS id,
                products.product_name, 
                products.product_is_delete,
                products.product_state,

                product_variant.id AS variant_id,
                product_variant.product_img as product_img,
                product_variant.product_price, 
                product_variant.product_color,
                product_variant.product_size,
                product_variant.product_stock

             FROM products
             INNER JOIN product_variant ON products.id = product_variant.product_id
             WHERE products.product_is_delete = 0 
               AND product_variant.product_is_delete = 0")
    ->fetch_all(MYSQLI_ASSOC);

//USER FETCH
$userdata = $conn
    ->query("SELECT * FROM userdata")
    ->fetch_all(MYSQLI_ASSOC);

//VOUCHER FETCH
$voucher = $conn
    ->query("SELECT * FROM vouchers")
    ->fetch_all(MYSQLI_ASSOC);

//ORDER FETCH
$order = $conn->query("SELECT
    o.id AS order_id,
    o.user_id,
    o.order_state,
    o.order_name,
    o.order_original_price,
    o.order_final_price,
    o.order_delivery_fee,
    o.created_at,
    COALESCE(oi_agg.total_quantity, 0) AS order_quantity,
    oi_agg.items_summary,
    oi_agg.img
FROM orders o
LEFT JOIN (
    SELECT
        oi.order_id,
        SUM(oi.quantity) AS total_quantity,
        GROUP_CONCAT(
            CONCAT(oi.product_name, ' (x', oi.quantity, ')')
            ORDER BY oi.id
            SEPARATOR ', '
        ) AS items_summary,
        SUBSTRING_INDEX(
            GROUP_CONCAT(
                COALESCE(pv.product_img, oi.img)
                ORDER BY oi.id
                SEPARATOR '||'
            ),
            '||',
            1
        ) AS img
    FROM order_items oi
    LEFT JOIN (
        SELECT
            product_id,
            LOWER(TRIM(product_color)) AS norm_color,
            MIN(product_img) AS product_img
        FROM product_variant
        GROUP BY product_id, LOWER(TRIM(product_color))
    ) pv
        ON oi.product_id = pv.product_id
        AND LOWER(TRIM(oi.color)) = pv.norm_color
    GROUP BY oi.order_id
) oi_agg ON o.id = oi_agg.order_id
ORDER BY o.created_at DESC, o.id DESC;")->fetch_all(MYSQLI_ASSOC);
?>