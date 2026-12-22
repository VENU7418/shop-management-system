<?php
session_start();
require_once "config/database.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

$role = $_SESSION['role'];
$canManage = in_array($role, ['admin', 'staff'], true);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = "";
$error = "";

// ADD / UPDATE / DELETE
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!$canManage) {
        http_response_code(403);
        exit("You do not have permission to modify products.");
    }

    if (!hash_equals(
        $_SESSION['csrf_token'],
        $_POST['csrf_token'] ?? ''
    )) {
        exit("Invalid request token. Refresh the page.");
    }

    $action = $_POST['action'] ?? '';

    // ADD PRODUCT
    if ($action === 'add') {

        $code = trim($_POST['product_code'] ?? '');
        $name = trim($_POST['product_name'] ?? '');
        $purchase = $_POST['purchase_price'] ?? '';
        $selling = $_POST['selling_price'] ?? '';

        if (
            $name === '' ||
            !is_numeric($purchase) ||
            !is_numeric($selling) ||
            (float)$purchase < 0 ||
            (float)$selling < 0
        ) {
            $error = "Please enter valid product details.";
        } else {

            $stmt = $conn->prepare(
                "INSERT INTO products
                (product_code, product_name, purchase_price,
                 selling_price, stock_quantity)
                VALUES (?, ?, ?, ?, 0)"
            );

            $purchase = (float)$purchase;
            $selling = (float)$selling;

            $stmt->bind_param(
                "ssdd",
                $code,
                $name,
                $purchase,
                $selling
            );

            if ($stmt->execute()) {
                $message = "Product added successfully!";
            } else {
                $error = "Product code may already exist.";
            }
        }
    }

    // UPDATE PRODUCT
    elseif ($action === 'update') {

        $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
        $code = trim($_POST['product_code'] ?? '');
        $name = trim($_POST['product_name'] ?? '');
        $purchase = $_POST['purchase_price'] ?? '';
        $selling = $_POST['selling_price'] ?? '';

        if (
            !$id ||
            $name === '' ||
            !is_numeric($purchase) ||
            !is_numeric($selling) ||
            (float)$purchase < 0 ||
            (float)$selling < 0
        ) {
            $error = "Invalid product information.";
        } else {

            $stmt = $conn->prepare(
                "UPDATE products SET
                product_code = ?,
                product_name = ?,
                purchase_price = ?,
                selling_price = ?
                WHERE id = ?"
            );

            $purchase = (float)$purchase;
            $selling = (float)$selling;

            $stmt->bind_param(
                "ssddi",
                $code,
                $name,
                $purchase,
                $selling,
                $id
            );

            if ($stmt->execute()) {
                $message = "Product updated successfully!";
            } else {
                $error = "Update failed. Check whether the product code is duplicated.";
            }
        }
    }

    // DELETE PRODUCT
    elseif ($action === 'delete') {

        $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

        if (!$id) {
            $error = "Invalid product.";
        } else {

            // Prevent deleting products used in transactions
            $check = $conn->prepare(
                "SELECT
                    (SELECT COUNT(*) FROM sale_items WHERE product_id = ?) +
                    (SELECT COUNT(*) FROM purchase_items WHERE product_id = ?)
                    AS total"
            );

            $check->bind_param("ii", $id, $id);
            $check->execute();

            $used = $check->get_result()->fetch_assoc()['total'];

            if ($used > 0) {
                $error = "This product has transaction history and cannot be deleted.";
            } else {

                $stmt = $conn->prepare(
                    "DELETE FROM products WHERE id = ?"
                );

                $stmt->bind_param("i", $id);

                if ($stmt->execute() && $stmt->affected_rows > 0) {
                    $message = "Product deleted successfully!";
                } else {
                    $error = "Product not found or deletion failed.";
                }
            }
        }
    }
}

// EDIT PRODUCT DATA
$editProduct = null;

if (isset($_GET['edit']) && $canManage) {

    $id = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);

    if ($id) {
        $stmt = $conn->prepare(
            "SELECT * FROM products WHERE id = ?"
        );

        $stmt->bind_param("i", $id);
        $stmt->execute();

        $editProduct = $stmt->get_result()->fetch_assoc();
    }
}

// SEARCH PRODUCTS
$search = trim($_GET['search'] ?? '');

if ($search !== '') {

    $keyword = "%$search%";

    $stmt = $conn->prepare(
        "SELECT * FROM products
         WHERE product_name LIKE ?
         OR product_code LIKE ?
         ORDER BY id DESC"
    );

    $stmt->bind_param("ss", $keyword, $keyword);
    $stmt->execute();

    $products = $stmt->get_result();

} else {

    $products = $conn->query(
        "SELECT * FROM products ORDER BY id DESC"
    );
}

// STATISTICS
$totalProducts = $conn->query(
    "SELECT COUNT(*) AS total FROM products"
)->fetch_assoc()['total'];

$totalStock = $conn->query(
    "SELECT COALESCE(SUM(stock_quantity),0) AS total FROM products"
)->fetch_assoc()['total'];

$lowStock = $conn->query(
    "SELECT COUNT(*) AS total FROM products
     WHERE stock_quantity <= 5"
)->fetch_assoc()['total'];

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Product Management</title>

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: Arial, sans-serif;
}

body {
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
    font-size: 22px;
    font-weight: bold;
    text-align: center;
    margin-bottom: 35px;
}

.sidebar a {
    display: block;
    padding: 14px;
    color: white;
    text-decoration: none;
    border-radius: 8px;
    margin-bottom: 9px;
    transition: .3s;
}

.sidebar a:hover,
.sidebar a.active {
    background: #ffffff35;
    padding-left: 22px;
}

.main {
    margin-left: 240px;
    padding: 25px;
}

.header {
    background: white;
    padding: 20px;
    border-radius: 12px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    box-shadow: 0 3px 12px #00000008;
}

.header h2 {
    color: #1e293b;
}

.logout {
    background: #ef4444;
    color: white;
    padding: 10px 15px;
    text-decoration: none;
    border-radius: 7px;
}

.title {
    margin: 25px 0;
    color: #1e293b;
}

.stats {
    display: grid;
    grid-template-columns: repeat(auto-fit,minmax(180px,1fr));
    gap: 18px;
}

.stat {
    padding: 22px;
    color: white;
    border-radius: 12px;
    transition: .3s;
}

.stat:hover {
    transform: translateY(-5px);
}

.stat h1 {
    margin-top: 12px;
}

.blue {
    background: linear-gradient(135deg,#2563eb,#60a5fa);
}

.green {
    background: linear-gradient(135deg,#059669,#34d399);
}

.red {
    background: linear-gradient(135deg,#dc2626,#fb7185);
}

.container {
    background: white;
    margin-top: 25px;
    padding: 25px;
    border-radius: 14px;
    box-shadow: 0 3px 15px #00000008;
}

.container h2 {
    margin-bottom: 20px;
    color: #1e293b;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit,minmax(180px,1fr));
    gap: 15px;
}

label {
    display: block;
    margin-bottom: 7px;
    font-weight: bold;
    color: #334155;
}

input {
    width: 100%;
    padding: 12px;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    outline: none;
}

input:focus {
    border-color: #7c3aed;
    box-shadow: 0 0 5px #c4b5fd;
}

.btn {
    border: none;
    padding: 12px 18px;
    border-radius: 8px;
    color: white;
    cursor: pointer;
    transition: .3s;
    text-decoration: none;
    display: inline-block;
    font-weight: bold;
}

.btn:hover {
    transform: translateY(-2px);
    opacity: .85;
}

.add {
    background: #2563eb;
    margin-top: 20px;
}

.edit {
    background: #f59e0b;
}

.delete {
    background: #ef4444;
}

.cancel {
    background: #64748b;
    margin-top: 20px;
}

.search {
    display: flex;
    gap: 10px;
    margin-bottom: 20px;
    flex-wrap: wrap;
}

.search input {
    max-width: 350px;
}

.search button {
    background: #7c3aed;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 750px;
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

tr:hover {
    background: #f8fafc;
}

.low {
    color: #dc2626;
    font-weight: bold;
}

.good {
    color: #059669;
    font-weight: bold;
}

.message {
    background: #dcfce7;
    color: #166534;
    padding: 14px;
    border-radius: 8px;
    margin: 15px 0;
}

.error {
    background: #fee2e2;
    color: #991b1b;
    padding: 14px;
    border-radius: 8px;
    margin: 15px 0;
}

.action {
    display: flex;
    gap: 7px;
    align-items: center;
}

.action form {
    margin: 0;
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

@media(max-width:600px) {

    .container {
        padding: 15px;
    }

}

</style>
<link rel="stylesheet" href="assets/css/style.css">
</head>

<body>

<div class="sidebar">

    <div class="logo">🛒 SHOP MANAGER</div>

    <a href="dashboard.php">🏠 Dashboard</a>

    <a href="products.php" class="active">📦 Products</a>

    <a href="purchases.php">🛍️ Purchases</a>

    <a href="suppliers.php">🚚 Suppliers</a>

    <a href="customers.php">👥 Customers</a>

    <a href="billing.php">🧾 Billing</a>

    <a href="reports.php">📊 Reports</a>

    <?php if($role === 'admin'): ?>

    <a href="users.php">⚙️ User Management</a>

    <?php endif; ?>

    <a href="logout.php">🚪 Logout</a>

</div>


<div class="main">

    <div class="header">

        <h2>📦 Product Management</h2>

        <div>
            Welcome,
            <b><?php echo htmlspecialchars($_SESSION['name']); ?></b>

            <a href="logout.php" class="logout">Logout</a>
        </div>

    </div>


    <h2 class="title">Product Overview</h2>


    <div class="stats">

        <div class="stat blue">
            <h3>Total Products</h3>
            <h1><?php echo $totalProducts; ?></h1>
        </div>

        <div class="stat green">
            <h3>Total Stock Units</h3>
            <h1><?php echo $totalStock; ?></h1>
        </div>

        <div class="stat red">
            <h3>Low Stock Products</h3>
            <h1><?php echo $lowStock; ?></h1>
        </div>

    </div>


    <?php if($message): ?>

        <div class="message">
            <?php echo htmlspecialchars($message); ?>
        </div>

    <?php endif; ?>


    <?php if($error): ?>

        <div class="error">
            <?php echo htmlspecialchars($error); ?>
        </div>

    <?php endif; ?>


    <?php if($canManage): ?>

    <div class="container">

        <h2>
            <?php echo $editProduct ? "✏️ Edit Product" : "➕ Add New Product"; ?>
        </h2>

        <form method="POST" action="products.php">

            <input type="hidden" name="csrf_token"
                   value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

            <input type="hidden" name="action"
                   value="<?php echo $editProduct ? 'update' : 'add'; ?>">

            <?php if($editProduct): ?>

                <input type="hidden" name="id"
                       value="<?php echo (int)$editProduct['id']; ?>">

            <?php endif; ?>

            <div class="form-grid">

                <div>

                    <label>Product Code</label>

                    <input type="text"
                           name="product_code"
                           placeholder="Example: P001"
                           value="<?php echo htmlspecialchars($editProduct['product_code'] ?? ''); ?>">

                </div>


                <div>

                    <label>Product Name *</label>

                    <input type="text"
                           name="product_name"
                           placeholder="Enter product name"
                           value="<?php echo htmlspecialchars($editProduct['product_name'] ?? ''); ?>"
                           required>

                </div>


                <div>

                    <label>Purchase Price (₹) *</label>

                    <input type="number"
                           name="purchase_price"
                           step="0.01"
                           min="0"
                           placeholder="0.00"
                           value="<?php echo htmlspecialchars($editProduct['purchase_price'] ?? ''); ?>"
                           required>

                </div>


                <div>

                    <label>Selling Price (₹) *</label>

                    <input type="number"
                           name="selling_price"
                           step="0.01"
                           min="0"
                           placeholder="0.00"
                           value="<?php echo htmlspecialchars($editProduct['selling_price'] ?? ''); ?>"
                           required>

                </div>


            </div>


            <button type="submit" class="btn add">

                <?php echo $editProduct ? "UPDATE PRODUCT" : "ADD PRODUCT"; ?>

            </button>

            <?php if($editProduct): ?>

                <a href="products.php" class="btn cancel">
                    CANCEL
                </a>

            <?php endif; ?>

        </form>

    </div>

    <?php endif; ?>


    <div class="container">

        <h2>📋 Available Products</h2>

        <form method="GET" class="search">

            <input type="text"
                   name="search"
                   placeholder="Search product name or code..."
                   value="<?php echo htmlspecialchars($search); ?>">

            <button class="btn" type="submit">
                SEARCH
            </button>

            <a href="products.php" class="btn cancel">
                RESET
            </a>

        </form>


        <div style="overflow-x:auto;">

        <table>

            <tr>

                <th>ID</th>

                <th>Code</th>

                <th>Product Name</th>

                <th>Purchase Price</th>

                <th>Selling Price</th>

                <th>Profit / Unit</th>

                <th>Stock</th>

                <?php if($canManage): ?>
                <th>Actions</th>
                <?php endif; ?>

            </tr>


            <?php if($products && $products->num_rows > 0): ?>

                <?php while($row = $products->fetch_assoc()): ?>

                <tr>

                    <td><?php echo (int)$row['id']; ?></td>

                    <td><?php echo htmlspecialchars($row['product_code'] ?? ''); ?></td>

                    <td><?php echo htmlspecialchars($row['product_name']); ?></td>

                    <td>₹<?php echo number_format($row['purchase_price'],2); ?></td>

                    <td>₹<?php echo number_format($row['selling_price'],2); ?></td>

                    <td>
                        ₹<?php echo number_format(
                            $row['selling_price'] - $row['purchase_price'],2
                        ); ?>
                    </td>

                    <td class="<?php echo $row['stock_quantity'] <= 5 ? 'low' : 'good'; ?>">

                        <?php echo (int)$row['stock_quantity']; ?>

                        <?php if($row['stock_quantity'] <= 5): ?>
                            ⚠️
                        <?php endif; ?>

                    </td>


                    <?php if($canManage): ?>

                    <td>

                        <div class="action">

                            <a class="btn edit"
                               href="products.php?edit=<?php echo (int)$row['id']; ?>">
                                EDIT
                            </a>

                            <form method="POST"
                                  onsubmit="return confirm('Are you sure you want to delete this product?');">

                                <input type="hidden"
                                       name="csrf_token"
                                       value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

                                <input type="hidden"
                                       name="action"
                                       value="delete">

                                <input type="hidden"
                                       name="id"
                                       value="<?php echo (int)$row['id']; ?>">

                                <button class="btn delete" type="submit">
                                    DELETE
                                </button>

                            </form>

                        </div>

                    </td>

                    <?php endif; ?>

                </tr>

                <?php endwhile; ?>

            <?php else: ?>

                <tr>

                    <td colspan="<?php echo $canManage ? 8 : 7; ?>"
                        style="text-align:center;padding:30px;">

                        No products found. Add your first product!

                    </td>

                </tr>

            <?php endif; ?>

        </table>

        </div>

    </div>

</div>

</body>
</html>