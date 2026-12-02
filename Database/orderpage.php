<?php
include('host.php');

if ($conn->connect_error) {
    die("error" . $conn->connect_error);
}
session_start();
if((!isset($_SESSION['role']) && $_SESSION['role'] != "adminTan") || (!isset($_SESSION['role']) && $_SESSION['role'] != "adminTrung")){
    $_SESSION['error'] = "Restrict permission!";
    header("Location: ../Pages/home.php");
    exit();
}

$id = $_GET['id'];
$order = $conn->query("SELECT
    o.id,
    o.user_id,
    o.order_state,
    o.order_name,
    o.discount,
    o.ship_discount AS sdiscount,
    o.order_original_price,
    o.order_final_price,
    o.order_delivery_fee,
    o.order_address,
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

$orderItems = $conn->execute_query("SELECT * FROM order_items WHERE order_id = ?",[$id])->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Update Admin</title>
<link rel="icon" type="image/png" href="../Pictures/Banners/logo.png">
<script src="https://cdn.tailwindcss.com"></script>
<style>
@layer utilities {
        .custom-scrollbar::-webkit-scrollbar {
            width: 6px;
        }
        .custom-scrollbar::-webkit-scrollbar-track {
            background: #252525;
        }
        .custom-scrollbar::-webkit-scrollbar-thumb {
            background: #252525;
            border-radius: 9999px;
        }
        .custom-scrollbar::-webkit-scrollbar-thumb:hover {
            background: #252525;
        }
        .custom-scrollbar {
            scrollbar-width: thin;
            scrollbar-color: #585858 #ffffff;
        }
    }

.no-scrollbar::-webkit-scrollbar{
    width: 0;
    height: 0;
}

html {
    overflow-y: hidden;
}

body {
    font-family: Arial, sans-serif;
    background: #f4f6f8;
    padding: 40px;
    position: relative;
}

.container {
    max-width: 900px;
    margin: auto;
}

.card {
    background: #fff;
    padding: 24px;
    margin-bottom: 25px;
    box-shadow: 0 10px 25px rgba(0,0,0,.08);
}

.card h2 {
    margin-bottom: 20px;
    color: #333;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 16px;
}

.form-group {
    display: flex;
    flex-direction: column;
}

.form-group select{
    padding: 10px 12px;
    border-radius: 8px;
    border: 1px solid #ccc;
    font-size: 14px;
}

label {
    font-size: 14px;
    margin-bottom: 6px;
    color: #555;
}

input {
    padding: 10px 12px;
    border-radius: 8px;
    border: 1px solid #ccc;
    font-size: 14px;
}

input:focus {
    outline: none;
    border-color: #4f46e5;
}

.avatar {
    grid-column: span 2;
    display: flex;
    align-items: center;
    gap: 16px;
}

button {
    margin-top: 20px;
    padding: 12px;
    border: none;
    border-radius: 10px;
    background: black;
    color: #fff;
    font-size: 15px;
    cursor: pointer;
}

button:hover {
    background: gray;
}
</style>
</head>

<body>
<div class="container">

<?php foreach ($order as $row): ?>
<form action="update_order.php" method="post" enctype="multipart/form-data">

<div class="card">
    <h2 class="text-medium">Order Manage #<?= $row['id']?></h2>

    <input id="id" type="hidden" name="id" value="<?= $row['id'] ?>" data-id="<?=$row['user_id']?>">

    <div class="avatar flex flex-col gap-x-1 relative items-start">
        <img class="h-[80px] w-[80px] object-cover bg-[#808080]" src="../<?= $row['img'] ?>">
    </div>

    <div class="form-grid">

        <div class="form-group">
            <label>Order Name</label>
            <input class="py-2 px-3" type="text" value="<?= $row['order_name']?>" readonly/>
        </div>

        <div class="form-group">
            <label>Order Total</label>
            <input class="py-2 px-3" type="text" value="<?= $row['order_original_price'] ?>" readonly/>
        </div>

        <div class="form-group">
            <label>Order Discount</label>
            <input class="py-2 px-3" type="text" value="<?= $row['discount']?>" readonly/>
        </div>

        <div class="form-group">
            <label>Order Delivery Discount</label>
            <input class="py-2 px-3" type="text" value="<?= $row['sdiscount']?>" readonly/>
        </div>

        <div class="form-group">
            <label>Order State</label>
                <input id="stateCurrent" type="hidden" value="<?=$row['order_state']?>">
                <select id="stateSelect" name="order_state">
                    <?php
                        $state = ['success', 'cancel', 'delivery', 'delivered', 'completed', 'refund', 'warranty'];
                        foreach ($state as $status): ?>
                        <option value="<?=$status?>" ><?=ucwords($status)?></option>
                    <?php endforeach; ?>
                </select>
        </div>

        <div class="form-group">
            <label>Order Address</label>
            <textarea class="w-full custom-scrollbar auto-expand overflow-hidden transition-all duration-150 resize-none py-2 px-3 bg-gray-50 border border-gray-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-600" name="order_address"><?= $row['order_address'] ?></textarea>
        </div>

        <div class="form-group select-none">
            <div class="flex justify-between">
                <label class="itemsLabel">Items</label>
                <svg class="svg rotate-[180deg] transition-all duration-300 w-[13px] h-[13px] cursor-pointer"
                    xmlns="http://www.w3.org/2000/svg" viewBox="0 0 384 512">
                    <path
                    d="M169.4 137.4c12.5-12.5 32.8-12.5 45.3 0l160 160c12.5 12.5 12.5 32.8 0 45.3s-32.8 12.5-45.3 0L192 205.3 54.6 342.6c-12.5 12.5-32.8 12.5-45.3 0s-12.5-32.8 0-45.3l160-160z" />
                </svg>
            </div>
                <div class="itemsContainer transition-all duration-300 overflow-y-auto max-h-[60px] h-[1px] invisible opacity-0 no-scrollbar">
                    <?php foreach($orderItems as $order): ?>
                        <div class="orderItems flex items-center justify-between gap-3 py-2 border-b border-gray-100 last:border-b-0">
                            <div class="flex items-center gap-2 min-w-0">
                                <span class="font-medium text-gray-900 truncate">
                                    <?= htmlspecialchars($order['product_name'] ?? '') ?>
                                </span>
                                <?php if (!empty($order['color'])): ?>
                                    <span class="shrink-0 rounded bg-gray-100 px-2 py-0.5 text-xs text-gray-600">
                                        <?= htmlspecialchars($order['color']) ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <span class="shrink-0 text-sm font-medium text-gray-500">
                                x<?= (int) ($order['order_quantity'] ?? $order['quantity'] ?? 1) ?>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
        </div>

        

    <button class="absolute bottom-3 p-2 py-3 border border-bg-black bg-black text-white w-[10rem]" type="submit">Update</button>
</div> 
</form>
        <div class="flex flex-col items-end">
            <label>Order Grand Total</label>
            <div id="grandTotal" class="py-2 px-3 border border-zinc rounded-[8px]">$ <?= $row['order_final_price']?></div>
        </div>

<div id="modal" class="modal fixed hidden top-0 left-0 w-[100%] h-[100%] flex justify-center items-center">
    <div class="modalBox absolute bg-white w-[20rem] h-[8rem] opacity-1 z-[2] flex items-end justify-end rounded p-4">
        <span class="absolute top-[1rem] w-[100%] text-center text-lg left-[50%] translate-x-[-50%]">Confirm update on completed status?</span>
        <div class="modalButtonsContainer flex gap-x-2">
            <div id="modalCancel" class="border border-gray-200 bg-gray-200 text-black rounded p-2 px-3 cursor-pointer hover:bg-gray-300">Cancel</div>
            <div id="modalUpdate" class="border bg-black text-white rounded p-2 px-3 cursor-pointer hover:bg-gray-900">Confirm</div>
        </div>
    </div>
    <div id="modalBackground" class="modalBackground opacity-[0.5] bg-black min-w-[100%] h-[inherit] relative left-[50%] translate-x-[-50%] top-[50%] translate-y-[-50%] z-[1]"></div>
</div>
<?php endforeach; ?>
</div>
</body>
<script>
    const stateCurrent = document.getElementById('stateCurrent').value.toLocaleLowerCase();
    const stateSelect = document.getElementById('stateSelect').querySelectorAll('option');
    const select = document.getElementById('stateSelect');
    const modalCancel = document.getElementById('modalCancel');
    const modalUpdate =document.getElementById('modalUpdate');
    const modal = document.getElementById('modal');
    const modalBackground = document.getElementById('modalBackground');

    const id = document.getElementById('id').value;
    const userID = document.getElementById('id').dataset.id;

    const increase = document.getElementById('grandTotal').value;

    const svg = document.querySelector(".svg");

    const itemsContainer = document.querySelector('.itemsContainer');

    function modalClose() {
        modal.classList.add('hidden');
        stateSelect.forEach(state => {
            const content = state.textContent.toLowerCase();
            
            if (content === stateCurrent) state.selected = this;
        });
    }

    function itemDisplay() {
        itemsContainer.classList.toggle('h-[1px]');
        itemsContainer.classList.toggle('h-[60px]');
        itemsContainer.classList.toggle('invisible');
        itemsContainer.classList.toggle('opacity-0');
    }

    document.addEventListener('DOMContentLoaded', function () {
        const textareas = document.querySelectorAll('textarea.auto-expand');

        textareas.forEach(textarea => {
            function adjustHeight() {
                textarea.style.height = 'auto'; 
                textarea.style.height = textarea.scrollHeight + 'px'; 
            }

            adjustHeight();

            textarea.addEventListener('input', adjustHeight);
        }); 
    });    

    window.addEventListener('load', function(e) {
        stateSelect.forEach(state => {
            const content = state.textContent.toLowerCase();
            
            if (content === stateCurrent) state.selected = this;
        });
    });

    select.addEventListener('change', function() {
        if(select.value.toLowerCase() === 'completed') {
            fetch(`order_queries.php?id=${encodeURIComponent(id)}`)
            .then(response => {
                if (!response.ok) {
                    return response.json().then(errData => {
                        throw new Error(errData.message || `HTTP error: ${response.status}`);
                    });
                }
                return response.json();
            })
            .then(data => {
                if (data.status === "success") {
                    alert("This order is already completed!");

                    const status = data.order_state;
                    stateSelect.forEach(state => {
                        if (content === status.toLowerCase()) state.selected = this;
                    });
                } else if (data.status === "not_completed") {
                    modal.classList.remove('hidden');
                } else {
                    console.warn("Other responses:", data);
                    modal.classList.remove('hidden');
                }
            })
            .catch(error => {
                console.error("Error:", error.message);
            });
        }
    });
    
    modalCancel.addEventListener('click', function(e) {
        modalClose();
    });

    modalBackground.addEventListener('click', function() {
        modalClose();
    });

    modalUpdate.addEventListener('click', function(e) {
        e.preventDefault();
        const selectedOption = select.options[select.selectedIndex];
        const selectedState = selectedOption ? selectedOption.textContent.trim() : "";

        fetch('tier_update.php',{
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded'
            },
            body: `id=${id}&order_state=${selectedState.toLowerCase()}`
        })
        .then(response => {
            if (!response.ok) {
                throw new Error('Network response was not ok');
            }
            return response.json();
        })
        .then(message => {
            if (message.status === "success") {
                alert(message.message);
                modalClose();
                window.location.reload();
            } else {
                alert(message.message);
            }
        })
        .catch(error => {
            console.error('Error submitting form:', error); 
        });
    });

    svg.addEventListener('click', function() {
        svg.classList.toggle('rotate-[180deg]');
        itemDisplay();
    });
</script>
</html>