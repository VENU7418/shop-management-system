<?php
session_start();

require_once "config/database.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

$name = $_SESSION['name'];
$role = $_SESSION['role'];

// Total Products
$result = $conn->query("SELECT COUNT(*) AS total FROM products");
$totalProducts = $result->fetch_assoc()['total'];

// Total Stock
$result = $conn->query("SELECT COALESCE(SUM(stock_quantity),0) AS total FROM products");
$totalStock = $result->fetch_assoc()['total'];

// Total Purchases
$result = $conn->query("SELECT COUNT(*) AS total FROM purchases");
$totalPurchases = $result->fetch_assoc()['total'];

// Today's Sales
$result = $conn->query("
    SELECT COALESCE(SUM(total_amount),0) AS total
    FROM sales
    WHERE DATE(sale_date) = CURDATE()
");
$todaySales = $result->fetch_assoc()['total'];

// Monthly Sales
$result = $conn->query("
    SELECT COALESCE(SUM(total_amount),0) AS total
    FROM sales
    WHERE MONTH(sale_date) = MONTH(CURDATE())
    AND YEAR(sale_date) = YEAR(CURDATE())
");
$monthlySales = $result->fetch_assoc()['total'];

// Low Stock
$result = $conn->query("
    SELECT COUNT(*) AS total
    FROM products
    WHERE stock_quantity <= 5
");
$lowStock = $result->fetch_assoc()['total'];

// Estimated Gross Profit
$result = $conn->query("
    SELECT COALESCE(SUM(
        si.quantity * (si.selling_price - p.purchase_price)
    ),0) AS profit
    FROM sale_items si
    JOIN products p ON si.product_id = p.id
");
$totalProfit = $result->fetch_assoc()['profit'];

// Recent Sales
$recentSales = $conn->query("
    SELECT s.invoice_number,
           s.sale_date,
           s.total_amount,
           c.customer_name
    FROM sales s
    LEFT JOIN customers c ON s.customer_id = c.id
    ORDER BY s.id DESC
    LIMIT 5
");

// Low Stock Products
$lowProducts = $conn->query("
    SELECT product_name, stock_quantity
    FROM products
    WHERE stock_quantity <= 5
    ORDER BY stock_quantity ASC
    LIMIT 5
");

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Shop Management Dashboard</title>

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

/* SIDEBAR */

.sidebar {
    width: 250px;
    height: 100vh;
    background: linear-gradient(180deg,#172554,#4338ca,#7e22ce);
    position: fixed;
    top: 0;
    left: 0;
    color: white;
    padding: 25px 15px;
}

.logo {
    text-align: center;
    font-size: 23px;
    font-weight: bold;
    margin-bottom: 40px;
}

.sidebar a {
    display: block;
    padding: 14px;
    color: white;
    text-decoration: none;
    border-radius: 9px;
    margin-bottom: 10px;
    transition: .3s;
}

.sidebar a:hover,
.sidebar a.active {
    background: #ffffff35;
    padding-left: 22px;
}

/* MAIN */

.main {
    margin-left: 250px;
    padding: 25px;
}

/* HEADER */

.topbar {
    background: white;
    padding: 20px;
    border-radius: 12px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    box-shadow: 0 3px 15px #00000008;
}

.topbar h2 {
    color: #1e293b;
}

.user {
    color: #475569;
}

.logout {
    background: #ef4444;
    color: white;
    padding: 10px 17px;
    border-radius: 8px;
    text-decoration: none;
}

.logout:hover {
    background: #b91c1c;
}

/* WELCOME */

.welcome {
    margin-top: 25px;
    background: linear-gradient(90deg,#2563eb,#9333ea);
    color: white;
    padding: 28px;
    border-radius: 15px;
}

.welcome h1 {
    margin-bottom: 10px;
}

/* CARDS */

.cards {
    display: grid;
    grid-template-columns: repeat(auto-fit,minmax(210px,1fr));
    gap: 20px;
    margin-top: 25px;
}

.card {
    background: white;
    padding: 24px;
    border-radius: 14px;
    box-shadow: 0 4px 15px #00000008;
    transition: .3s;
    border-left: 5px solid #2563eb;
}

.card:hover {
    transform: translateY(-6px);
    box-shadow: 0 10px 25px #00000015;
}

.card h3 {
    color: #64748b;
    font-size: 15px;
}

.card h1 {
    margin-top: 15px;
    color: #1e293b;
    font-size: 27px;
}

.card:nth-child(2) {
    border-color: #10b981;
}

.card:nth-child(3) {
    border-color: #f59e0b;
}

.card:nth-child(4) {
    border-color: #9333ea;
}

.card:nth-child(5) {
    border-color: #ec4899;
}

.card:nth-child(6) {
    border-color: #ef4444;
}

/* CONTENT */

.content {
    display: grid;
    grid-template-columns: 2fr 1fr;
    gap: 20px;
    margin-top: 25px;
}

.panel {
    background: white;
    padding: 22px;
    border-radius: 14px;
    box-shadow: 0 4px 15px #00000008;
}

.panel h2 {
    margin-bottom: 20px;
    color: #1e293b;
}

table {
    width: 100%;
    border-collapse: collapse;
}

th, td {
    padding: 13px;
    border-bottom: 1px solid #e2e8f0;
    text-align: left;
    font-size: 14px;
}

th {
    background: #eff6ff;
    color: #1e40af;
}

.stock-item {
    padding: 13px;
    background: #fff1f2;
    color: #be123c;
    margin-bottom: 10px;
    border-radius: 8px;
    display: flex;
    justify-content: space-between;
    gap: 10px;
}

.empty {
    color: #64748b;
    padding: 15px 0;
}

footer {
    text-align: center;
    margin-top: 35px;
    color: #94a3b8;
}

@media(max-width:900px) {

    .sidebar {
        width: 100%;
        height: auto;
        position: relative;
    }

    .main {
        margin-left: 0;
    }

    .content {
        grid-template-columns: 1fr;
    }

}

@media(max-width:500px) {

    .main {
        padding: 12px;
    }

    .topbar {
        align-items: flex-start;
    }

    table {
        min-width: 500px;
    }

    .panel {
        overflow-x: auto;
    }

}

</style>
<link rel="stylesheet" href="assets/css/style.css">
</head>

<body>

<!-- SIDEBAR -->

<div class="sidebar">

    <div class="logo">
        🛒 SHOP MANAGER
    </div>

    <a href="dashboard.php" class="active">
        🏠 Dashboard
    </a>

    <a href="products.php">
        📦 Products
    </a>

    <a href="purchases.php">
        🛍️ Purchases
    </a>

    <a href="suppliers.php">
        🚚 Suppliers
    </a>

    <a href="customers.php">
        👥 Customers
    </a>

    <a href="billing.php">
        🧾 Billing
    </a>

    <a href="reports.php">
        📊 Reports
    </a>

    <?php if($role === 'admin'): ?>

    <a href="users.php">
        ⚙️ User Management
    </a>

    <?php endif; ?>

    <a href="logout.php">
        🚪 Logout
    </a>

</div>


<!-- MAIN CONTENT -->

<div class="main">

    <div class="topbar">

        <h2>Dashboard</h2>

        <div class="user">

            Welcome,
            <b><?php echo htmlspecialchars($name); ?></b>

            |
            <?php echo htmlspecialchars(ucfirst($role)); ?>

            <a href="logout.php" class="logout">
                Logout
            </a>

        </div>

    </div>


    <div class="welcome">

        <h1>Welcome to shop Management 👋</h1>

        <p>Manage your shop operations from one place.</p>

    </div>


    <!-- DASHBOARD CARDS -->

    <div class="cards">

        <div class="card">

            <h3>📦 Total Products</h3>

            <h1><?php echo $totalProducts; ?></h1>

        </div>


        <div class="card">

            <h3>📊 Available Stock</h3>

            <h1><?php echo $totalStock; ?></h1>

        </div>


        <div class="card">

            <h3>🛍️ Total Purchases</h3>

            <h1><?php echo $totalPurchases; ?></h1>

        </div>


        <div class="card">

            <h3>💰 Today's Sales</h3>

            <h1>₹<?php echo number_format($todaySales,2); ?></h1>

        </div>


        <div class="card">

            <h3>📈 Monthly Revenue</h3>

            <h1>₹<?php echo number_format($monthlySales,2); ?></h1>

        </div>


        <div class="card">

            <h3>💵 Estimated Gross Profit</h3>

            <h1>₹<?php echo number_format($totalProfit,2); ?></h1>

        </div>

    </div>


    <!-- TABLE CONTENT -->

    <div class="content">


        <!-- RECENT SALES -->

        <div class="panel">

            <h2>🧾 Recent Sales</h2>

            <table>

                <tr>

                    <th>Invoice</th>

                    <th>Customer</th>

                    <th>Date</th>

                    <th>Amount</th>

                </tr>

                <?php if($recentSales && $recentSales->num_rows > 0): ?>

                    <?php while($row = $recentSales->fetch_assoc()): ?>

                    <tr>

                        <td>
                            <?php echo htmlspecialchars($row['invoice_number']); ?>
                        </td>

                        <td>
                            <?php echo htmlspecialchars($row['customer_name'] ?? 'Walk-in'); ?>
                        </td>

                        <td>
                            <?php echo date('d-m-Y', strtotime($row['sale_date'])); ?>
                        </td>

                        <td>
                            ₹<?php echo number_format($row['total_amount'],2); ?>
                        </td>

                    </tr>

                    <?php endwhile; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="4" class="empty">
                            No sales records available.
                        </td>
                    </tr>

                <?php endif; ?>

            </table>

        </div>


        <!-- LOW STOCK -->

        <div class="panel">

            <h2>⚠️ Low Stock Alerts</h2>

            <?php if($lowProducts && $lowProducts->num_rows > 0): ?>

                <?php while($row = $lowProducts->fetch_assoc()): ?>

                    <div class="stock-item">

                        <span>
                            <?php echo htmlspecialchars($row['product_name']); ?>
                        </span>

                        <b>
                            <?php echo $row['stock_quantity']; ?> left
                        </b>

                    </div>

                <?php endwhile; ?>

            <?php else: ?>

                <p class="empty">
                    All products have sufficient stock.
                </p>

            <?php endif; ?>

        </div>

    </div>


    <footer>

        Shop Management System © <?php echo date('Y'); ?>

    </footer>

</div>

</body>
</html>