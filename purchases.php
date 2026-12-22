<?php
session_start();
require_once "config/database.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

if (!in_array($_SESSION['role'], ['admin', 'staff'], true)) {
    http_response_code(403);
    exit("Access denied.");
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = "";
$error = "";
// DELETE PURCHASE
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'delete_purchase') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        exit("Invalid request. Refresh the page.");
    }

    $purchaseId = filter_input(INPUT_POST, 'purchase_id', FILTER_VALIDATE_INT);

    if (!$purchaseId) {
        $error = "Invalid purchase selected.";
    } else {
        try {
            $conn->begin_transaction();

            // Lock purchase
            $stmt = $conn->prepare(
                "SELECT id FROM purchases WHERE id = ? FOR UPDATE"
            );
            $stmt->bind_param("i", $purchaseId);
            $stmt->execute();

            if (!$stmt->get_result()->fetch_assoc()) {
                throw new Exception("Purchase not found.");
            }

            // Get purchased products
            $stmt = $conn->prepare(
                "SELECT product_id, quantity
                 FROM purchase_items
                 WHERE purchase_id = ?
                 FOR UPDATE"
            );
            $stmt->bind_param("i", $purchaseId);
            $stmt->execute();

            $items = $stmt->get_result();

            while ($item = $items->fetch_assoc()) {

                // Lock product stock
                $check = $conn->prepare(
                    "SELECT stock_quantity FROM products
                     WHERE id = ? FOR UPDATE"
                );

                $check->bind_param("i", $item['product_id']);
                $check->execute();

                $product = $check->get_result()->fetch_assoc();

                if (!$product) {
                    throw new Exception("Product not found.");
                }

                if ((int)$product['stock_quantity'] < (int)$item['quantity']) {
                    throw new Exception(
                        "Cannot delete this purchase because some purchased stock has already been sold or used."
                    );
                }

                // Reverse stock
                $update = $conn->prepare(
                    "UPDATE products
                     SET stock_quantity = stock_quantity - ?
                     WHERE id = ?"
                );

                $update->bind_param(
                    "ii",
                    $item['quantity'],
                    $item['product_id']
                );

                $update->execute();
            }

            // Delete purchase items first
            $stmt = $conn->prepare(
                "DELETE FROM purchase_items WHERE purchase_id = ?"
            );
            $stmt->bind_param("i", $purchaseId);
            $stmt->execute();

            // Delete purchase
            $stmt = $conn->prepare(
                "DELETE FROM purchases WHERE id = ?"
            );
            $stmt->bind_param("i", $purchaseId);
            $stmt->execute();

            $conn->commit();

            header("Location: purchases.php?deleted=1");
            exit();

        } catch (Throwable $e) {
            $conn->rollback();
            $error = "Delete failed: " . $e->getMessage();
        }
    }
}

if (isset($_GET['deleted'])) {
    $message = "Purchase deleted and stock adjusted successfully!";
}

// RECORD PURCHASE
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') !== 'delete_purchase') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        exit("Invalid request. Refresh the page.");
    }

    $supplierId = filter_input(INPUT_POST, 'supplier_id', FILTER_VALIDATE_INT);
    $productId = filter_input(INPUT_POST, 'product_id', FILTER_VALIDATE_INT);
    $quantity = filter_input(INPUT_POST, 'quantity', FILTER_VALIDATE_INT);
    $priceInput = $_POST['unit_price'] ?? '';

    if (
        !$supplierId ||
        !$productId ||
        !$quantity ||
        $quantity < 1 ||
        !is_numeric($priceInput) ||
        (float)$priceInput < 0
    ) {
        $error = "Please enter valid purchase details.";
    } else {

        $price = (float)$priceInput;

        try {

            $conn->begin_transaction();

            // Check supplier
            $stmt = $conn->prepare(
                "SELECT id FROM suppliers WHERE id=? FOR UPDATE"
            );

            $stmt->bind_param("i", $supplierId);
            $stmt->execute();

            if (!$stmt->get_result()->fetch_assoc()) {
                throw new Exception("Supplier not found.");
            }

            // Lock product record
            $stmt = $conn->prepare(
                "SELECT id, product_name
                 FROM products WHERE id=? FOR UPDATE"
            );

            $stmt->bind_param("i", $productId);
            $stmt->execute();

            $product = $stmt->get_result()->fetch_assoc();

            if (!$product) {
                throw new Exception("Product not found.");
            }

            // Calculate total
            $total = $quantity * $price;

            // Generate invoice
            $invoice = "PUR-" . date("YmdHis") . "-" . random_int(100,999);

            // Insert purchase
            $stmt = $conn->prepare(
                "INSERT INTO purchases
                (supplier_id, invoice_number, total_amount,
                 purchase_date, user_id)
                VALUES (?, ?, ?, CURDATE(), ?)"
            );

            $userId = (int)$_SESSION['user_id'];

            $stmt->bind_param(
                "isdi",
                $supplierId,
                $invoice,
                $total,
                $userId
            );

            $stmt->execute();

            $purchaseId = $conn->insert_id;

            // Insert purchase item
            $stmt = $conn->prepare(
                "INSERT INTO purchase_items
                (purchase_id, product_id, quantity, unit_price, subtotal)
                VALUES (?, ?, ?, ?, ?)"
            );

            $stmt->bind_param(
                "iiidd",
                $purchaseId,
                $productId,
                $quantity,
                $price,
                $total
            );

            $stmt->execute();

            // Update product stock and latest purchase price
            $stmt = $conn->prepare(
                "UPDATE products
                 SET stock_quantity = stock_quantity + ?,
                     purchase_price = ?
                 WHERE id = ?"
            );

            $stmt->bind_param(
                "idi",
                $quantity,
                $price,
                $productId
            );

            $stmt->execute();

            $conn->commit();

            $message = "Purchase recorded successfully! Invoice: " . $invoice;

        } catch (Throwable $e) {

            $conn->rollback();

            $error = "Purchase failed: " . $e->getMessage();
        }
    }
}

// SUPPLIERS
$suppliers = $conn->query(
    "SELECT id, supplier_name FROM suppliers ORDER BY supplier_name"
);

// PRODUCTS
$products = $conn->query(
    "SELECT id, product_name, product_code, stock_quantity,
            purchase_price
     FROM products ORDER BY product_name"
);

// PURCHASE HISTORY
$history = $conn->query(
    "SELECT p.id, p.invoice_number, p.purchase_date,
            p.total_amount, s.supplier_name,
            u.name AS created_by,
            COUNT(pi.id) AS item_count
     FROM purchases p
     LEFT JOIN suppliers s ON p.supplier_id = s.id
     LEFT JOIN users u ON p.user_id = u.id
     LEFT JOIN purchase_items pi ON p.id = pi.purchase_id
     GROUP BY p.id, p.invoice_number, p.purchase_date,
              p.total_amount, s.supplier_name, u.name
     ORDER BY p.id DESC
     LIMIT 50"
);

// STATISTICS
$totalPurchases = $conn->query(
    "SELECT COUNT(*) AS total FROM purchases"
)->fetch_assoc()['total'];

$totalAmount = $conn->query(
    "SELECT COALESCE(SUM(total_amount),0) AS total FROM purchases"
)->fetch_assoc()['total'];

$todayAmount = $conn->query(
    "SELECT COALESCE(SUM(total_amount),0) AS total
     FROM purchases WHERE purchase_date=CURDATE()"
)->fetch_assoc()['total'];

?>

<!DOCTYPE html>
<html>
<head>

<title>Purchase Management</title>

<meta name="viewport" content="width=device-width, initial-scale=1">

<style>

* {
    box-sizing: border-box;
    font-family: Arial, sans-serif;
}

body {
    margin: 0;
    background: #f1f5f9;
}

.sidebar {
    width: 240px;
    height: 100vh;
    position: fixed;
    background: linear-gradient(180deg,#172554,#4338ca,#7e22ce);
    padding: 25px 15px;
    color: white;
}

.logo {
    text-align: center;
    font-size: 21px;
    font-weight: bold;
    margin-bottom: 35px;
}

.sidebar a {
    display: block;
    padding: 14px;
    color: white;
    text-decoration: none;
    border-radius: 8px;
    margin-bottom: 8px;
}

.sidebar a:hover,
.sidebar a.active {
    background: #ffffff35;
}

.main {
    margin-left: 240px;
    padding: 25px;
}

.header, .box {
    background: white;
    padding: 23px;
    border-radius: 13px;
    margin-bottom: 22px;
    box-shadow: 0 3px 15px #00000008;
}

.header {
    display: flex;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
}

.stats {
    display: grid;
    grid-template-columns: repeat(auto-fit,minmax(180px,1fr));
    gap: 18px;
    margin-bottom: 22px;
}

.stat {
    padding: 22px;
    border-radius: 12px;
    color: white;
    background: linear-gradient(135deg,#2563eb,#60a5fa);
}

.stat:nth-child(2) {
    background: linear-gradient(135deg,#059669,#34d399);
}

.stat:nth-child(3) {
    background: linear-gradient(135deg,#9333ea,#c084fc);
}

.stat h1 {
    margin: 12px 0 0;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit,minmax(200px,1fr));
    gap: 18px;
}

label {
    display: block;
    font-weight: bold;
    margin-bottom: 8px;
    color: #334155;
}

input, select {
    width: 100%;
    padding: 13px;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    background: white;
}

input:focus, select:focus {
    outline: none;
    border-color: #7c3aed;
    box-shadow: 0 0 5px #c4b5fd;
}

button, .btn {
    border: none;
    padding: 13px 20px;
    border-radius: 8px;
    color: white;
    background: #2563eb;
    cursor: pointer;
    text-decoration: none;
    display: inline-block;
    margin-top: 18px;
    transition: .3s;
}

button:hover, .btn:hover {
    transform: translateY(-2px);
    background: #4338ca;
}

.success {
    background: #dcfce7;
    color: #166534;
    padding: 14px;
    border-radius: 8px;
    margin-bottom: 18px;
}

.error {
    background: #fee2e2;
    color: #991b1b;
    padding: 14px;
    border-radius: 8px;
    margin-bottom: 18px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 700px;
}

th, td {
    padding: 14px;
    text-align: left;
    border-bottom: 1px solid #e2e8f0;
}

th {
    background: #eef2ff;
    color: #3730a3;
}

.total-box {
    background: #eff6ff;
    padding: 17px;
    border-radius: 9px;
    margin-top: 18px;
    color: #1e40af;
    font-weight: bold;
}

@media(max-width:800px) {
    .sidebar {
        position: relative;
        width: 100%;
        height: auto;
    }

    .main {
        margin-left: 0;
        padding: 12px;
    }
}

</style>
<link rel="stylesheet" href="assets/css/style.css">
</head>

<body>

<div class="sidebar">

    <div class="logo">🛒 SHOP MANAGER</div>

    <a href="dashboard.php">🏠 Dashboard</a>
    <a href="products.php">📦 Products</a>
    <a href="purchases.php" class="active">🛍️ Purchases</a>
    <a href="suppliers.php">🚚 Suppliers</a>
    <a href="customers.php">👥 Customers</a>
    <a href="billing.php">🧾 Billing</a>
    <a href="reports.php">📊 Reports</a>

    <?php if($_SESSION['role'] === 'admin'): ?>
    <a href="users.php">⚙️ User Management</a>
    <?php endif; ?>

    <a href="logout.php">🚪 Logout</a>

</div>


<div class="main">

    <div class="header">

        <h2>🛍️ Purchase Management</h2>

        <div>
            Welcome,
            <b><?php echo htmlspecialchars($_SESSION['name']); ?></b>
        </div>

    </div>


    <div class="stats">

        <div class="stat">
            <h3>Total Purchases</h3>
            <h1><?php echo $totalPurchases; ?></h1>
        </div>

        <div class="stat">
            <h3>Total Purchase Amount</h3>
            <h1>₹<?php echo number_format($totalAmount,2); ?></h1>
        </div>

        <div class="stat">
            <h3>Today's Purchases</h3>
            <h1>₹<?php echo number_format($todayAmount,2); ?></h1>
        </div>

    </div>


    <?php if($message): ?>
        <div class="success">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <?php if($error): ?>
        <div class="error">
            <?php echo htmlspecialchars($error); ?>
        </div>
    <?php endif; ?>


    <div class="box">

        <h2>➕ Record New Purchase</h2>

        <?php if($suppliers->num_rows === 0): ?>

            <p>No suppliers found. Add a supplier first.</p>

            <a href="suppliers.php" class="btn">
                ADD SUPPLIER
            </a>

        <?php elseif($products->num_rows === 0): ?>

            <p>No products found. Add a product first.</p>

            <a href="products.php" class="btn">
                ADD PRODUCT
            </a>

        <?php else: ?>

        <form method="POST" id="purchaseForm">

            <input type="hidden" name="csrf_token"
                   value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

            <div class="form-grid">

                <div>

                    <label>Select Supplier</label>

                    <select name="supplier_id" required>

                        <option value="">Choose Supplier</option>

                        <?php while($s = $suppliers->fetch_assoc()): ?>

                        <option value="<?php echo (int)$s['id']; ?>">
                            <?php echo htmlspecialchars($s['supplier_name']); ?>
                        </option>

                        <?php endwhile; ?>

                    </select>

                </div>


                <div>

                    <label>Select Product</label>

                    <select name="product_id" id="product" required>

                        <option value="">Choose Product</option>

                        <?php while($p = $products->fetch_assoc()): ?>

                        <option
                            value="<?php echo (int)$p['id']; ?>"
                            data-price="<?php echo htmlspecialchars($p['purchase_price']); ?>"
                        >
                            <?php echo htmlspecialchars($p['product_name']); ?>
                            (Stock: <?php echo (int)$p['stock_quantity']; ?>)
                        </option>

                        <?php endwhile; ?>

                    </select>

                </div>


                <div>

                    <label>Purchase Quantity</label>

                    <input type="number"
                           name="quantity"
                           id="quantity"
                           min="1"
                           value="1"
                           required>

                </div>


                <div>

                    <label>Purchase Price Per Unit (₹)</label>

                    <input type="number"
                           name="unit_price"
                           id="price"
                           min="0"
                           step="0.01"
                           required>

                </div>

            </div>


            <div class="total-box">

                Estimated Purchase Total:

                ₹<span id="total">0.00</span>

            </div>


            <button type="submit">
                SAVE PURCHASE
            </button>

        </form>

        <?php endif; ?>

    </div>


    <div class="box">

        <h2>📋 Purchase History</h2>

        <div style="overflow-x:auto;">

        <table>

            <tr>
                <th>Invoice</th>
                <th>Supplier</th>
                <th>Items</th>
                <th>Date</th>
                <th>Created By</th>
                <th>Total Amount</th>
                <th>Action</th>
            </tr>

            <?php if($history && $history->num_rows > 0): ?>

                <?php while($row = $history->fetch_assoc()): ?>

                <tr>

                    <td><?php echo htmlspecialchars($row['invoice_number']); ?></td>

                    <td><?php echo htmlspecialchars($row['supplier_name'] ?? 'Unknown'); ?></td>

                    <td><?php echo (int)$row['item_count']; ?></td>

                    <td><?php echo date('d-m-Y', strtotime($row['purchase_date'])); ?></td>

                    <td><?php echo htmlspecialchars($row['created_by'] ?? 'Unknown'); ?></td>

                    <td>₹<?php echo number_format($row['total_amount'],2); ?></td>
                    <td>
    <form method="POST"
          onsubmit="return confirm('Are you sure you want to delete this purchase? Stock will also be adjusted.');">

        <input type="hidden" name="csrf_token"
               value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

        <input type="hidden" name="action"
               value="delete_purchase">

        <input type="hidden" name="purchase_id"
               value="<?php echo (int)$row['id']; ?>">

        <button type="submit" style="background:#dc2626;">
            Delete
        </button>

    </form>
</td>

                </tr>

                <?php endwhile; ?>

            <?php else: ?>

                <tr>
                    <td colspan="7" style="text-align:center;">
                        No purchase records found.
                    </td>
                </tr>

            <?php endif; ?>

        </table>

        </div>

    </div>

</div>


<script>

const product = document.getElementById("product");
const quantity = document.getElementById("quantity");
const price = document.getElementById("price");
const total = document.getElementById("total");

function calculateTotal() {

    const qty = Number(quantity.value) || 0;
    const unitPrice = Number(price.value) || 0;

    total.textContent = (qty * unitPrice).toFixed(2);
}

product?.addEventListener("change", function() {

    const option = product.options[product.selectedIndex];

    if (option.dataset.price !== undefined) {
        price.value = option.dataset.price;
    }

    calculateTotal();

});

quantity?.addEventListener("input", calculateTotal);
price?.addEventListener("input", calculateTotal);

</script>

</body>
</html>