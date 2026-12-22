<?php
session_start();
require_once "config/database.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

$role = $_SESSION['role'];

if (!in_array($role, ['admin', 'staff', 'cashier'], true)) {
    exit("Access denied.");
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = "";
$error = "";
// DELETE BILL
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'delete_sale') {

    if (!in_array($role, ['admin', 'staff'], true)) {
        http_response_code(403);
        exit("Access denied.");
    }

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        exit("Invalid request.");
    }

    $saleId = filter_input(INPUT_POST, 'sale_id', FILTER_VALIDATE_INT);

    if (!$saleId) {
        $error = "Invalid bill selected.";
    } else {
        try {
            $conn->begin_transaction();

            // Check sale
            $stmt = $conn->prepare(
                "SELECT id FROM sales WHERE id = ? FOR UPDATE"
            );
            $stmt->bind_param("i", $saleId);
            $stmt->execute();

            if (!$stmt->get_result()->fetch_assoc()) {
                throw new Exception("Bill not found.");
            }

            // Get sold products
            $stmt = $conn->prepare(
                "SELECT product_id, quantity
                 FROM sale_items
                 WHERE sale_id = ?
                 FOR UPDATE"
            );
            $stmt->bind_param("i", $saleId);
            $stmt->execute();

            $items = $stmt->get_result();

            while ($item = $items->fetch_assoc()) {

                // Restore stock
                $update = $conn->prepare(
                    "UPDATE products
                     SET stock_quantity = stock_quantity + ?
                     WHERE id = ?"
                );

                $update->bind_param(
                    "ii",
                    $item['quantity'],
                    $item['product_id']
                );

                $update->execute();

                if ($update->affected_rows !== 1) {
                    throw new Exception("Product not found while restoring stock.");
                }
            }

            // Delete sale items
            $stmt = $conn->prepare(
                "DELETE FROM sale_items WHERE sale_id = ?"
            );
            $stmt->bind_param("i", $saleId);
            $stmt->execute();

            // Delete bill
            $stmt = $conn->prepare(
                "DELETE FROM sales WHERE id = ?"
            );
            $stmt->bind_param("i", $saleId);
            $stmt->execute();

            $conn->commit();

            header("Location: billing.php?deleted=1");
            exit();

        } catch (Throwable $e) {
            $conn->rollback();
            $error = "Delete failed: " . $e->getMessage();
        }
    }
}

/* ==================================
   PROCESS BILL
================================== */
if (isset($_GET['deleted'])) {
    $message = "Bill deleted and stock restored successfully!";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_bill'])) {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        exit("Invalid request.");
    }

    $customerId = !empty($_POST['customer_id'])
        ? filter_var($_POST['customer_id'], FILTER_VALIDATE_INT)
        : null;

    $discount = filter_var($_POST['discount'] ?? 0, FILTER_VALIDATE_FLOAT);
    $gstRate = filter_var($_POST['gst_rate'] ?? 0, FILTER_VALIDATE_FLOAT);
    $paymentMethod = $_POST['payment_method'] ?? 'Cash';

    $allowedPayments = ['Cash', 'UPI', 'Card'];

    $cart = json_decode($_POST['cart_data'] ?? '', true);

    if ($discount === false || $gstRate === false ||
        $discount < 0 || $gstRate < 0 || $gstRate > 100) {
        $error = "Invalid discount or GST value.";
    } elseif (!in_array($paymentMethod, $allowedPayments, true)) {
        $error = "Invalid payment method.";
    } elseif (!is_array($cart) || empty($cart)) {
        $error = "Please add at least one product.";
    } elseif ($customerId !== null && !$customerId) {
        $error = "Invalid customer.";
    } else {

        $conn->begin_transaction();

        try {

            // Validate customer
            if ($customerId !== null) {
                $stmt = $conn->prepare(
                    "SELECT id FROM customers WHERE id=?"
                );
                $stmt->bind_param("i", $customerId);
                $stmt->execute();

                if (!$stmt->get_result()->fetch_assoc()) {
                    throw new Exception("Selected customer does not exist.");
                }
            }

            // Combine duplicate product entries
            $quantities = [];

            foreach ($cart as $item) {
                $productId = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT);
                $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);

                if (!$productId || !$quantity || $quantity < 1) {
                    throw new Exception("Invalid product or quantity.");
                }

                $quantities[$productId] =
                    ($quantities[$productId] ?? 0) + $quantity;
            }

            $subtotal = 0;
            $saleProducts = [];

            // Lock products and verify stock
            foreach ($quantities as $productId => $quantity) {

                $stmt = $conn->prepare(
                    "SELECT id, product_name, selling_price, stock_quantity
                     FROM products
                     WHERE id=?
                     FOR UPDATE"
                );

                $stmt->bind_param("i", $productId);
                $stmt->execute();

                $product = $stmt->get_result()->fetch_assoc();

                if (!$product) {
                    throw new Exception("A selected product was not found.");
                }

                if ($quantity > (int)$product['stock_quantity']) {
                    throw new Exception(
                        "Insufficient stock for " .
                        $product['product_name'] .
                        ". Available stock: " .
                        $product['stock_quantity']
                    );
                }

                $price = (float)$product['selling_price'];
                $itemTotal = $price * $quantity;

                $subtotal += $itemTotal;

                $saleProducts[] = [
                    'id' => $productId,
                    'name' => $product['product_name'],
                    'quantity' => $quantity,
                    'price' => $price,
                    'subtotal' => $itemTotal
                ];
            }

            if ($discount > $subtotal) {
                throw new Exception("Discount cannot exceed subtotal.");
            }

            $taxableAmount = $subtotal - $discount;
            $gstAmount = $taxableAmount * ($gstRate / 100);
            $totalAmount = $taxableAmount + $gstAmount;

            $invoiceNumber = 'INV-' . date('YmdHis') . '-' .
                random_int(100, 999);

            $userId = (int)$_SESSION['user_id'];

            // Insert sale
            $stmt = $conn->prepare(
                "INSERT INTO sales
                (invoice_number, customer_id, subtotal, discount,
                 gst_amount, total_amount, payment_method, user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );

            $stmt->bind_param(
                "siddddsi",
                $invoiceNumber,
                $customerId,
                $subtotal,
                $discount,
                $gstAmount,
                $totalAmount,
                $paymentMethod,
                $userId
            );

            $stmt->execute();

            $saleId = $conn->insert_id;

            // Insert sale items and reduce stock
            foreach ($saleProducts as $item) {

                $stmt = $conn->prepare(
                    "INSERT INTO sale_items
                    (sale_id, product_id, product_name, quantity,
                    selling_price, unit_price, subtotal)
                    VALUES (?, ?, ?, ?, ?, ?, ?)"
                );

                $stmt->bind_param(
                    "iisiddd",
                    $saleId,
                    $item['id'],
                    $item['name'],
                    $item['quantity'],
                    $item['price'],
                    $item['price'],
                    $item['subtotal']
                );

                $stmt->execute();

                $stmt = $conn->prepare(
                    "UPDATE products
                     SET stock_quantity = stock_quantity - ?
                     WHERE id=?"
                );

                $stmt->bind_param(
                    "ii",
                    $item['quantity'],
                    $item['id']
                );

                $stmt->execute();
            }

            $conn->commit();

            header("Location: billing.php?invoice=" . $saleId);
            exit;

        } catch (Throwable $e) {

            $conn->rollback();
            $error = $e->getMessage();
        }
    }
}

/* ==================================
   DISPLAY PRINTABLE INVOICE
================================== */

$invoice = null;
$invoiceItems = null;
$invoiceCustomer = null;

if (isset($_GET['invoice'])) {

    $invoiceId = filter_input(
        INPUT_GET,
        'invoice',
        FILTER_VALIDATE_INT
    );

    if ($invoiceId) {

        $stmt = $conn->prepare(
            "SELECT s.*, u.name AS cashier_name
             FROM sales s
             LEFT JOIN users u ON s.user_id=u.id
             WHERE s.id=?"
        );

        $stmt->bind_param("i", $invoiceId);
        $stmt->execute();

        $invoice = $stmt->get_result()->fetch_assoc();

        if ($invoice) {

            $stmt = $conn->prepare(
                "SELECT si.*, p.product_code
                 FROM sale_items si
                 LEFT JOIN products p ON si.product_id=p.id
                 WHERE si.sale_id=?"
            );

            $stmt->bind_param("i", $invoiceId);
            $stmt->execute();

            $invoiceItems = $stmt->get_result();

            if ($invoice['customer_id']) {

                $stmt = $conn->prepare(
                    "SELECT * FROM customers WHERE id=?"
                );

                $stmt->bind_param("i", $invoice['customer_id']);
                $stmt->execute();

                $invoiceCustomer = $stmt->get_result()->fetch_assoc();
            }
        }
    }
}

/* ==================================
   LOAD PRODUCTS AND CUSTOMERS
================================== */

$products = $conn->query(
    "SELECT id, product_code, product_name,
            selling_price, stock_quantity
     FROM products
     WHERE stock_quantity > 0
     ORDER BY product_name"
);

$customers = $conn->query(
    "SELECT id, customer_name, phone
     FROM customers
     ORDER BY customer_name"
);

$recentSales = $conn->query(
    "SELECT s.*, c.customer_name
     FROM sales s
     LEFT JOIN customers c ON s.customer_id=c.id
     ORDER BY s.id DESC
     LIMIT 10"
);

function money($amount) {
    return '₹' . number_format((float)$amount, 2);
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Professional Billing System</title>

<style>

* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
    font-family: Arial, sans-serif;
}

body {
    background: #f1f5f9;
}

.sidebar {
    width: 235px;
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
    transition: .3s;
}

.sidebar a:hover,
.sidebar a.active {
    background: #ffffff35;
    padding-left: 22px;
}

.main {
    margin-left: 235px;
    padding: 25px;
}

.header {
    background: white;
    padding: 22px;
    border-radius: 12px;
    display: flex;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 10px;
}

.card {
    background: white;
    padding: 25px;
    border-radius: 12px;
    margin-top: 22px;
    box-shadow: 0 3px 15px #00000008;
}

h2 {
    color: #1e293b;
    margin-bottom: 20px;
}

label {
    display: block;
    font-weight: bold;
    margin-bottom: 8px;
    color: #334155;
}

input, select {
    width: 100%;
    padding: 12px;
    border: 1px solid #cbd5e1;
    border-radius: 7px;
    margin-bottom: 15px;
    outline: none;
}

input:focus, select:focus {
    border-color: #7c3aed;
}

.grid {
    display: grid;
    grid-template-columns: repeat(auto-fit,minmax(200px,1fr));
    gap: 18px;
}

.btn {
    padding: 12px 17px;
    border: none;
    border-radius: 7px;
    color: white;
    cursor: pointer;
    font-weight: bold;
    transition: .3s;
    text-decoration: none;
    display: inline-block;
}

.btn:hover {
    transform: translateY(-3px);
    opacity: .85;
}

.blue { background: #2563eb; }
.green { background: #16a34a; }
.red { background: #dc2626; }
.purple { background: #7c3aed; }
.gray { background: #64748b; }

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 650px;
}

th, td {
    padding: 13px;
    text-align: left;
    border-bottom: 1px solid #e2e8f0;
}

th {
    background: #eef2ff;
    color: #3730a3;
}

.table-wrap {
    overflow-x: auto;
}

.total-box {
    max-width: 400px;
    margin-left: auto;
    margin-top: 20px;
}

.total-row {
    display: flex;
    justify-content: space-between;
    padding: 10px;
    border-bottom: 1px solid #e2e8f0;
}

.grand {
    font-size: 22px;
    font-weight: bold;
    color: #15803d;
}

.success {
    background: #dcfce7;
    color: #166534;
    padding: 14px;
    margin-top: 15px;
    border-radius: 8px;
}

.error {
    background: #fee2e2;
    color: #991b1b;
    padding: 14px;
    margin-top: 15px;
    border-radius: 8px;
}

.invoice-paper {
    background: white;
    max-width: 850px;
    margin: 25px auto;
    padding: 40px;
    border: 1px solid #ddd;
}

.invoice-header {
    text-align: center;
    border-bottom: 2px solid #333;
    padding-bottom: 20px;
    margin-bottom: 25px;
}

.invoice-header h1 {
    font-size: 30px;
    color: #4338ca;
    margin-bottom: 8px;
}

.invoice-info {
    display: flex;
    justify-content: space-between;
    gap: 20px;
    margin-bottom: 25px;
}

.invoice-total {
    width: 350px;
    margin-left: auto;
    margin-top: 20px;
}

@media(max-width:850px) {
    .sidebar {
        position: relative;
        width: 100%;
        height: auto;
    }

    .main {
        margin-left: 0;
        padding: 15px;
    }
}

@media print {

    body {
        background: white;
    }

    .sidebar,
    .header,
    .no-print {
        display: none !important;
    }

    .main {
        margin: 0;
        padding: 0;
    }

    .invoice-paper {
        margin: 0;
        padding: 15px;
        border: none;
        max-width: none;
    }

    table {
        min-width: 0;
    }

    th, td {
        padding: 8px;
    }

    @page {
        size: A4;
        margin: 12mm;
    }
}

</style>
<link rel="stylesheet" href="assets/css/style.css">
</head>

<body>

<div class="sidebar no-print">

    <div class="logo">🛒 SHOP MANAGER</div>

    <a href="dashboard.php">🏠 Dashboard</a>
    <a href="products.php">📦 Products</a>
    <a href="purchases.php">🛍️ Purchases</a>
    <a href="suppliers.php">🚚 Suppliers</a>
    <a href="customers.php">👥 Customers</a>
    <a href="billing.php" class="active">🧾 Billing</a>
    <a href="reports.php">📊 Reports</a>

    <?php if($role === 'admin'): ?>
    <a href="users.php">⚙️ User Management</a>
    <?php endif; ?>

    <a href="logout.php">🚪 Logout</a>

</div>


<div class="main">

<div class="header no-print">

    <h2>🧾 Professional Billing System</h2>

    <div>
        Welcome,
        <b><?php echo htmlspecialchars($_SESSION['name']); ?></b>
    </div>

</div>


<?php if($error): ?>
<div class="error no-print">
    <?php echo htmlspecialchars($error); ?>
</div>
<?php endif; ?>


<?php if($invoice): ?>

<!-- PRINTABLE INVOICE -->

<div class="invoice-paper">

    <div class="invoice-header">

        <h1>YOUR SHOP NAME</h1>

        <p>Shop Address, City, Tamil Nadu</p>

        <p>Phone: 9876543210</p>

        <h2 style="margin-top:20px;">TAX INVOICE</h2>

    </div>


    <div class="invoice-info">

        <div>

            <h3>Invoice Details</h3>

            <p>Invoice:
                <b><?php echo htmlspecialchars($invoice['invoice_number']); ?></b>
            </p>

            <p>Date:
                <?php echo htmlspecialchars($invoice['sale_date']); ?>
            </p>

            <p>Cashier:
                <?php echo htmlspecialchars($invoice['cashier_name'] ?? ''); ?>
            </p>

        </div>


        <div>

            <h3>Customer Details</h3>

            <?php if($invoiceCustomer): ?>

                <p>
                    <?php echo htmlspecialchars($invoiceCustomer['customer_name']); ?>
                </p>

                <p>
                    <?php echo htmlspecialchars($invoiceCustomer['phone'] ?? ''); ?>
                </p>

                <p>
                    <?php echo htmlspecialchars($invoiceCustomer['address'] ?? ''); ?>
                </p>

            <?php else: ?>

                <p>Walk-in Customer</p>

            <?php endif; ?>

        </div>

    </div>


    <div class="table-wrap">

    <table>

        <tr>
            <th>Product</th>
            <th>Code</th>
            <th>Qty</th>
            <th>Price</th>
            <th>Total</th>
        </tr>

        <?php while($item = $invoiceItems->fetch_assoc()): ?>

        <tr>

            <td><?php echo htmlspecialchars($item['product_name']); ?></td>

            <td><?php echo htmlspecialchars($item['product_code'] ?? ''); ?></td>

            <td><?php echo (int)$item['quantity']; ?></td>

            <td><?php echo money($item['unit_price']); ?></td>

            <td><?php echo money($item['subtotal']); ?></td>

        </tr>

        <?php endwhile; ?>

    </table>

    </div>


    <div class="invoice-total">

        <div class="total-row">
            <span>Subtotal</span>
            <b><?php echo money($invoice['subtotal']); ?></b>
        </div>

        <div class="total-row">
            <span>Discount</span>
            <b><?php echo money($invoice['discount']); ?></b>
        </div>

        <div class="total-row">
            <span>GST</span>
            <b><?php echo money($invoice['gst_amount']); ?></b>
        </div>

        <div class="total-row grand">
            <span>Grand Total</span>
            <span><?php echo money($invoice['total_amount']); ?></span>
        </div>

        <div class="total-row">
            <span>Payment</span>
            <b><?php echo htmlspecialchars($invoice['payment_method']); ?></b>
        </div>

    </div>


    <div style="text-align:center;margin-top:50px;">

        <h3>Thank You! Visit Again!</h3>

        <p>Thank you for shopping with us.</p>

    </div>

</div>


<div class="no-print" style="text-align:center;margin:20px;">

    <button onclick="window.print()" class="btn green">
        🖨️ PRINT INVOICE
    </button>

    <a href="billing.php" class="btn blue">
        ➕ NEW BILL
    </a>

</div>


<?php elseif($products && $products->num_rows > 0): ?>

<!-- BILLING FORM -->

<div class="card no-print">

    <h2>➕ Create New Invoice</h2>

    <form method="POST" id="billingForm">

        <input
            type="hidden"
            name="csrf_token"
            value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>"
        >

        <input type="hidden" name="create_bill" value="1">

        <input type="hidden" name="cart_data" id="cart_data">


        <div class="grid">

            <div>

                <label>Select Customer</label>

                <select name="customer_id">

                    <option value="">Walk-in Customer</option>

                    <?php while($customer = $customers->fetch_assoc()): ?>

                    <option value="<?php echo (int)$customer['id']; ?>">

                        <?php echo htmlspecialchars(
                            $customer['customer_name'] . ' - ' .
                            ($customer['phone'] ?? '')
                        ); ?>

                    </option>

                    <?php endwhile; ?>

                </select>

            </div>


            <div>

                <label>Payment Method</label>

                <select name="payment_method">

                    <option value="Cash">Cash</option>
                    <option value="UPI">UPI</option>
                    <option value="Card">Card</option>

                </select>

            </div>

        </div>


        <h2 style="margin-top:20px;">Select Products</h2>


        <div class="grid">

            <div>

                <label>Product</label>

                <select id="productSelect">

                    <option value="">Select Product</option>

                    <?php while($product = $products->fetch_assoc()): ?>

                    <option
                        value="<?php echo (int)$product['id']; ?>"
                        data-name="<?php echo htmlspecialchars($product['product_name'], ENT_QUOTES); ?>"
                        data-code="<?php echo htmlspecialchars($product['product_code'], ENT_QUOTES); ?>"
                        data-price="<?php echo (float)$product['selling_price']; ?>"
                        data-stock="<?php echo (int)$product['stock_quantity']; ?>"
                    >

                        <?php echo htmlspecialchars($product['product_name']); ?>
                        (Stock: <?php echo (int)$product['stock_quantity']; ?>)

                    </option>

                    <?php endwhile; ?>

                </select>

            </div>


            <div>

                <label>Quantity</label>

                <input type="number" id="productQuantity" min="1" value="1">

            </div>

        </div>


        <button type="button" class="btn blue" onclick="addProduct()">
            ➕ ADD PRODUCT
        </button>


        <h2 style="margin-top:30px;">🛒 Shopping Cart</h2>


        <div class="table-wrap">

        <table>

            <thead>

                <tr>
                    <th>Product</th>
                    <th>Code</th>
                    <th>Price</th>
                    <th>Quantity</th>
                    <th>Total</th>
                    <th>Action</th>
                </tr>

            </thead>

            <tbody id="cartBody">

                <tr>
                    <td colspan="6" style="text-align:center;">
                        No products added.
                    </td>
                </tr>

            </tbody>

        </table>

        </div>


        <div class="total-box">

            <div class="total-row">
                <span>Subtotal</span>
                <b id="subtotal">₹0.00</b>
            </div>

            <label style="margin-top:15px;">Discount Amount (₹)</label>

            <input
                type="number"
                name="discount"
                id="discount"
                value="0"
                min="0"
                step="0.01"
                oninput="calculateTotal()"
            >

            <label>GST Percentage (%)</label>

            <input
                type="number"
                name="gst_rate"
                id="gst_rate"
                value="0"
                min="0"
                max="100"
                step="0.01"
                oninput="calculateTotal()"
            >

            <div class="total-row">
                <span>GST Amount</span>
                <b id="gstAmount">₹0.00</b>
            </div>

            <div class="total-row grand">
                <span>Grand Total</span>
                <span id="grandTotal">₹0.00</span>
            </div>

        </div>


        <button type="submit" class="btn green" style="margin-top:25px;">
            ✅ COMPLETE BILL & GENERATE INVOICE
        </button>

    </form>

</div>


<?php else: ?>

<div class="card no-print">

    <h2>No Products Available</h2>

    <p>Please add products or purchase stock before creating a bill.</p>

    <a href="products.php" class="btn blue">
        GO TO PRODUCTS
    </a>

</div>

<?php endif; ?>


<!-- RECENT SALES -->

<?php if(!$invoice): ?>

<div class="card no-print">

    <h2>📋 Recent Sales</h2>

    <div class="table-wrap">

    <table>

        <tr>
            <th>Invoice Number</th>
            <th>Customer</th>
            <th>Date</th>
            <th>Payment</th>
            <th>Total</th>
            <th>Invoice</th>
            <?php if (in_array($role, ['admin', 'staff'], true)): ?>
    <th>Action</th>
<?php endif; ?>
        </tr>

        <?php if($recentSales): ?>

            <?php while($sale = $recentSales->fetch_assoc()): ?>

            <tr>

                <td><?php echo htmlspecialchars($sale['invoice_number']); ?></td>

                <td><?php echo htmlspecialchars($sale['customer_name'] ?? 'Walk-in'); ?></td>

                <td><?php echo htmlspecialchars($sale['sale_date']); ?></td>

                <td><?php echo htmlspecialchars($sale['payment_method']); ?></td>

                <td><?php echo money($sale['total_amount']); ?></td>

                <td>
                    <a
                        href="billing.php?invoice=<?php echo (int)$sale['id']; ?>"
                        class="btn purple"
                    >
                        VIEW
                    </a>
                </td>
                                <?php if (in_array($role, ['admin', 'staff'], true)): ?>
                <td>
                    <form method="POST"
                          onsubmit="return confirm('Are you sure you want to delete this bill and restore its stock?');">

                        <input type="hidden" name="csrf_token"
                               value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

                        <input type="hidden" name="action" value="delete_sale">

                        <input type="hidden" name="sale_id"
                               value="<?php echo (int)$sale['id']; ?>">

                        <button type="submit" class="btn red">DELETE</button>
                    </form>
                </td>
                <?php endif; ?>

            </tr>

            <?php endwhile; ?>

        <?php endif; ?>

    </table>

    </div>

</div>

<?php endif; ?>


</div>


<script>

let cart = [];

function money(value) {
    return "₹" + Number(value).toFixed(2);
}

function addProduct() {

    const select = document.getElementById("productSelect");
    const option = select.options[select.selectedIndex];

    if (!option.value) {
        alert("Please select a product.");
        return;
    }

    const id = Number(option.value);
    const name = option.dataset.name;
    const code = option.dataset.code;
    const price = Number(option.dataset.price);
    const stock = Number(option.dataset.stock);

    const quantity = Number(
        document.getElementById("productQuantity").value
    );

    if (!Number.isInteger(quantity) || quantity < 1) {
        alert("Enter a valid quantity.");
        return;
    }

    const existing = cart.find(item => item.id === id);

    const currentQuantity = existing ? existing.quantity : 0;

    if (currentQuantity + quantity > stock) {
        alert("Not enough stock. Available: " + stock);
        return;
    }

    if (existing) {
        existing.quantity += quantity;
    } else {
        cart.push({
            id: id,
            name: name,
            code: code,
            price: price,
            stock: stock,
            quantity: quantity
        });
    }

    select.selectedIndex = 0;

    document.getElementById("productQuantity").value = 1;

    displayCart();
}

function removeProduct(index) {

    cart.splice(index, 1);

    displayCart();
}

function displayCart() {

    const body = document.getElementById("cartBody");

    body.innerHTML = "";

    if (cart.length === 0) {

        body.innerHTML =
            '<tr><td colspan="6" style="text-align:center;">No products added.</td></tr>';

    }

    cart.forEach((item, index) => {

        const row = document.createElement("tr");

        const values = [
            item.name,
            item.code,
            money(item.price),
            item.quantity,
            money(item.price * item.quantity)
        ];

        values.forEach(value => {

            const cell = document.createElement("td");

            cell.textContent = value;

            row.appendChild(cell);

        });

        const actionCell = document.createElement("td");

        const button = document.createElement("button");

        button.type = "button";
        button.textContent = "REMOVE";
        button.className = "btn red";

        button.addEventListener("click", () => removeProduct(index));

        actionCell.appendChild(button);

        row.appendChild(actionCell);

        body.appendChild(row);

    });

    calculateTotal();
}

function calculateTotal() {

    let subtotal = 0;

    cart.forEach(item => {
        subtotal += item.price * item.quantity;
    });

    let discount = Number(
        document.getElementById("discount").value
    );

    let gstRate = Number(
        document.getElementById("gst_rate").value
    );

    if (!Number.isFinite(discount) || discount < 0) discount = 0;

    if (!Number.isFinite(gstRate) || gstRate < 0) gstRate = 0;

    const taxable = Math.max(0, subtotal - discount);

    const gst = taxable * gstRate / 100;

    const total = taxable + gst;

    document.getElementById("subtotal").textContent = money(subtotal);

    document.getElementById("gstAmount").textContent = money(gst);

    document.getElementById("grandTotal").textContent = money(total);
}

document.getElementById("billingForm")?.addEventListener("submit", function(e) {

    if (cart.length === 0) {
        e.preventDefault();
        alert("Please add at least one product.");
        return;
    }

    const discount = Number(document.getElementById("discount").value);

    const gstRate = Number(document.getElementById("gst_rate").value);

    const subtotal = cart.reduce(
        (sum, item) => sum + item.price * item.quantity,
        0
    );

    if (!Number.isFinite(discount) || discount < 0 || discount > subtotal) {
        e.preventDefault();
        alert("Please enter a valid discount.");
        return;
    }

    if (!Number.isFinite(gstRate) || gstRate < 0 || gstRate > 100) {
        e.preventDefault();
        alert("Please enter a valid GST percentage.");
        return;
    }

    document.getElementById("cart_data").value = JSON.stringify(cart);

});

</script>

</body>
</html>