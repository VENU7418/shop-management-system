<?php
session_start();

require_once 'config/database.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$startDate = $_GET['start_date'] ?? date('Y-m-01');
$endDate = $_GET['end_date'] ?? date('Y-m-d');

// Validate dates
$start = DateTime::createFromFormat('Y-m-d', $startDate);
$end = DateTime::createFromFormat('Y-m-d', $endDate);

if (!$start || $start->format('Y-m-d') !== $startDate ||
    !$end || $end->format('Y-m-d') !== $endDate ||
    $startDate > $endDate) {
    $startDate = date('Y-m-01');
    $endDate = date('Y-m-d');
}

// Overall summary
$summaryQuery = $conn->prepare("
    SELECT
        COUNT(DISTINCT s.id) AS total_bills,
        COALESCE(SUM(s.subtotal), 0) AS gross_sales,
        COALESCE(SUM(s.discount), 0) AS total_discount,
        COALESCE(SUM(s.gst_amount), 0) AS total_gst,
        COALESCE(SUM(s.total_amount), 0) AS total_revenue,
        COALESCE(SUM(si.quantity * COALESCE(p.purchase_price, 0)), 0) AS total_cost
    FROM sales s
    LEFT JOIN sale_items si ON s.id = si.sale_id
    LEFT JOIN products p ON si.product_id = p.id
    WHERE s.sale_date >= ? AND s.sale_date < DATE_ADD(?, INTERVAL 1 DAY)
");

$summaryQuery->bind_param("ss", $startDate, $endDate);
$summaryQuery->execute();

$summary = $summaryQuery->get_result()->fetch_assoc();

$totalBills = (int)$summary['total_bills'];
$totalRevenue = (float)$summary['total_revenue'];
$totalCost = (float)$summary['total_cost'];
$totalDiscount = (float)$summary['total_discount'];
$totalGST = (float)$summary['total_gst'];

// Estimated profit = sales before GST, after discount - product cost
$totalProfit = (float)$summary['gross_sales']
             - $totalDiscount
             - $totalCost;


// Daily report
$dailyQuery = $conn->prepare("
    SELECT
        DATE(s.sale_date) AS report_date,
        COUNT(DISTINCT s.id) AS total_bills,
        SUM(s.total_amount) AS total_sales,
        SUM(s.discount) AS total_discount,
        COALESCE(SUM(si.quantity * COALESCE(p.purchase_price, 0)), 0) AS total_cost
    FROM sales s
    LEFT JOIN sale_items si ON s.id = si.sale_id
    LEFT JOIN products p ON si.product_id = p.id
    WHERE s.sale_date >= ? AND s.sale_date < DATE_ADD(?, INTERVAL 1 DAY)
    GROUP BY DATE(s.sale_date)
    ORDER BY report_date DESC
");

$dailyQuery->bind_param("ss", $startDate, $endDate);
$dailyQuery->execute();
$dailyReports = $dailyQuery->get_result();


// Monthly report
$monthlyQuery = $conn->prepare("
    SELECT
        DATE_FORMAT(s.sale_date, '%Y-%m') AS report_month,
        COUNT(DISTINCT s.id) AS total_bills,
        SUM(s.total_amount) AS total_sales,
        SUM(s.discount) AS total_discount,
        COALESCE(SUM(si.quantity * COALESCE(p.purchase_price, 0)), 0) AS total_cost
    FROM sales s
    LEFT JOIN sale_items si ON s.id = si.sale_id
    LEFT JOIN products p ON si.product_id = p.id
    WHERE s.sale_date >= ? AND s.sale_date < DATE_ADD(?, INTERVAL 1 DAY)
    GROUP BY DATE_FORMAT(s.sale_date, '%Y-%m')
    ORDER BY report_month DESC
");

$monthlyQuery->bind_param("ss", $startDate, $endDate);
$monthlyQuery->execute();
$monthlyReports = $monthlyQuery->get_result();


// Invoice details
$invoiceQuery = $conn->prepare("
    SELECT
        s.id,
        s.invoice_number,
        s.sale_date,
        s.total_amount,
        s.discount,
        s.gst_amount,
        s.payment_method,
        COALESCE(SUM(si.quantity * COALESCE(p.purchase_price, 0)), 0) AS total_cost,
        COALESCE(SUM(si.subtotal), 0) AS item_total
    FROM sales s
    LEFT JOIN sale_items si ON s.id = si.sale_id
    LEFT JOIN products p ON si.product_id = p.id
    WHERE s.sale_date >= ? AND s.sale_date < DATE_ADD(?, INTERVAL 1 DAY)
    GROUP BY s.id
    ORDER BY s.sale_date DESC
");

$invoiceQuery->bind_param("ss", $startDate, $endDate);
$invoiceQuery->execute();
$invoices = $invoiceQuery->get_result();
// Chart data: Payment Method Distribution
$paymentQuery = $conn->prepare("
    SELECT payment_method, COUNT(*) AS total
    FROM sales
    WHERE sale_date >= ? AND sale_date < DATE_ADD(?, INTERVAL 1 DAY)
    GROUP BY payment_method
");

$paymentQuery->bind_param("ss", $startDate, $endDate);
$paymentQuery->execute();
$paymentResults = $paymentQuery->get_result();

$paymentLabels = [];
$paymentValues = [];

while ($row = $paymentResults->fetch_assoc()) {
    $paymentLabels[] = $row['payment_method'];
    $paymentValues[] = (int)$row['total'];
}

// Chart data: Sales and Cost
$chartSales = $totalRevenue;
$chartCost = $totalCost;
$chartProfit = max(0, $totalProfit);

// Chart data: Daily Sales
$dailyChartQuery = $conn->prepare("
    SELECT DATE(sale_date) AS report_date,
           SUM(total_amount) AS total_sales
    FROM sales
    WHERE sale_date >= ? AND sale_date < DATE_ADD(?, INTERVAL 1 DAY)
    GROUP BY DATE(sale_date)
    ORDER BY report_date ASC
");

$dailyChartQuery->bind_param("ss", $startDate, $endDate);
$dailyChartQuery->execute();
$dailyChartResults = $dailyChartQuery->get_result();

$dailyLabels = [];
$dailyValues = [];

while ($row = $dailyChartResults->fetch_assoc()) {
    $dailyLabels[] = $row['report_date'];
    $dailyValues[] = (float)$row['total_sales'];
}

// Chart data: Monthly Sales
$monthlyChartQuery = $conn->prepare("
    SELECT DATE_FORMAT(sale_date, '%Y-%m') AS report_month,
           SUM(total_amount) AS total_sales
    FROM sales
    WHERE sale_date >= ? AND sale_date < DATE_ADD(?, INTERVAL 1 DAY)
    GROUP BY DATE_FORMAT(sale_date, '%Y-%m')
    ORDER BY report_month ASC
");

$monthlyChartQuery->bind_param("ss", $startDate, $endDate);
$monthlyChartQuery->execute();
$monthlyChartResults = $monthlyChartQuery->get_result();

$monthlyLabels = [];
$monthlyValues = [];

while ($row = $monthlyChartResults->fetch_assoc()) {
    $monthlyLabels[] = date('M Y', strtotime($row['report_month'] . '-01'));
    $monthlyValues[] = (float)$row['total_sales'];
}

function money($amount) {
    return '₹' . number_format((float)$amount, 2);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Sales Reports - Shop Management</title>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, sans-serif;
    background: #f3f5fb;
    color: #263238;
}

.header {
    background: linear-gradient(120deg, #283593, #512da8);
    color: white;
    padding: 22px 30px;
}

.header h1 {
    font-size: 26px;
}

.header p {
    margin-top: 7px;
    color: #e0e0e0;
}

.container {
    width: 95%;
    max-width: 1400px;
    margin: 25px auto;
}

.top-links {
    margin-bottom: 20px;
}

.top-links a {
    display: inline-block;
    background: #3949ab;
    color: white;
    text-decoration: none;
    padding: 10px 18px;
    border-radius: 6px;
    margin-right: 8px;
    transition: 0.3s;
}

.top-links a:hover {
    background: #1a237e;
    transform: translateY(-2px);
}

.filter-box {
    background: white;
    padding: 22px;
    border-radius: 10px;
    margin-bottom: 25px;
    box-shadow: 0 3px 12px rgba(0,0,0,0.06);
}

.filter-box h3 {
    margin-bottom: 15px;
}

.filter-form {
    display: flex;
    flex-wrap: wrap;
    gap: 15px;
    align-items: end;
}

.filter-form div {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

input[type="date"] {
    padding: 10px;
    border: 1px solid #ccc;
    border-radius: 6px;
}

button {
    background: #00897b;
    color: white;
    border: none;
    padding: 11px 22px;
    border-radius: 6px;
    cursor: pointer;
    transition: 0.3s;
}

button:hover {
    background: #00695c;
    transform: translateY(-2px);
}

.cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 18px;
    margin-bottom: 30px;
}

.card {
    background: white;
    padding: 23px;
    border-radius: 10px;
    box-shadow: 0 3px 12px rgba(0,0,0,0.06);
    border-left: 5px solid #3949ab;
}

.card h4 {
    color: #777;
    font-size: 14px;
    margin-bottom: 12px;
}

.card h2 {
    font-size: 23px;
    color: #283593;
}

.card.profit {
    border-left-color: #00a86b;
}

.card.profit h2 {
    color: #00875a;
}

.section {
    background: white;
    padding: 22px;
    border-radius: 10px;
    margin-bottom: 25px;
    box-shadow: 0 3px 12px rgba(0,0,0,0.06);
    overflow-x: auto;
}

.section h2 {
    margin-bottom: 18px;
    color: #283593;
}
/* Chart Design */
.charts-container {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(350px, 1fr));
    gap: 20px;
    margin-bottom: 25px;
}

.chart-box {
    background: white;
    padding: 22px;
    border-radius: 10px;
    box-shadow: 0 3px 12px rgba(0,0,0,0.06);
    min-width: 0;
}

.chart-box h2 {
    color: #283593;
    font-size: 19px;
    margin-bottom: 20px;
}

.chart-box canvas {
    width: 100% !important;
    max-height: 320px;
}

@media(max-width: 600px) {
    .charts-container {
        grid-template-columns: 1fr;
    }
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 700px;
}

th, td {
    padding: 13px;
    text-align: left;
    border-bottom: 1px solid #eee;
}

th {
    background: #e8eaf6;
    color: #283593;
}

tr:hover {
    background: #f8f9ff;
}

.profit-text {
    color: #00875a;
    font-weight: bold;
}

.empty {
    text-align: center;
    padding: 25px;
    color: #888;
}

@media(max-width:600px) {
    .header {
        padding: 18px;
    }

    .container {
        width: 94%;
    }

    .card h2 {
        font-size: 19px;
    }
}
</style>
<link rel="stylesheet" href="assets/css/style.css">
</head>

<body>

<div class="header">
    <h1>📊 Sales Reports</h1>
    <p>Shop Management System | Daily & Monthly Reports</p>
</div>

<div class="container">

    <div class="top-links">
        <a href="dashboard.php">← Dashboard</a>
        <a href="billing.php">New Billing</a>
    </div>

    <div class="filter-box">
        <h3>📅 Select Report Period</h3>

        <form method="GET" class="filter-form">

            <div>
                <label>From Date</label>
                <input type="date" name="start_date"
                       value="<?= htmlspecialchars($startDate) ?>" required>
            </div>

            <div>
                <label>To Date</label>
                <input type="date" name="end_date"
                       value="<?= htmlspecialchars($endDate) ?>" required>
            </div>

            <button type="submit">Generate Report</button>

        </form>
    </div>


    <div class="cards">

        <div class="card">
            <h4>Total Bills</h4>
            <h2><?= $totalBills ?></h2>
        </div>

        <div class="card">
            <h4>Total Revenue</h4>
            <h2><?= money($totalRevenue) ?></h2>
        </div>

        <div class="card">
            <h4>Total Discount</h4>
            <h2><?= money($totalDiscount) ?></h2>
        </div>

        <div class="card">
            <h4>Total GST</h4>
            <h2><?= money($totalGST) ?></h2>
        </div>

        <div class="card">
            <h4>Estimated Product Cost</h4>
            <h2><?= money($totalCost) ?></h2>
        </div>

        <div class="card profit">
            <h4>Estimated Profit</h4>
            <h2><?= money($totalProfit) ?></h2>
        </div>

    </div>
</body>

    <div class="section">

        <h2>📅 Daily Sales Report</h2>
        <!-- Charts Section -->
<div class="charts-container">

    <div class="chart-box">
        <h2>📊 Sales, Cost & Profit</h2>
        <canvas id="salesPieChart"></canvas>
    </div>

    <div class="chart-box">
        <h2>💳 Payment Method Distribution</h2>
        <canvas id="paymentDoughnutChart"></canvas>
    </div>

    <div class="chart-box">
        <h2>📅 Daily Sales</h2>
        <canvas id="dailyBarChart"></canvas>
    </div>

    <div class="chart-box">
        <h2>📈 Monthly Sales Trend</h2>
        <canvas id="monthlyLineChart"></canvas>
    </div>

</div>

        <table>
            <tr>
                <th>Date</th>
                <th>Total Bills</th>
                <th>Total Sales</th>
                <th>Discount</th>
                <th>Estimated Profit</th>
            </tr>

            <?php if ($dailyReports->num_rows > 0): ?>

                <?php while ($row = $dailyReports->fetch_assoc()): ?>

                <?php
                    $profit = (float)$row['total_sales']
                            - (float)$row['total_discount']
                            - (float)$row['total_cost'];
                ?>

                <tr>
                    <td><?= htmlspecialchars($row['report_date']) ?></td>
                    <td><?= $row['total_bills'] ?></td>
                    <td><?= money($row['total_sales']) ?></td>
                    <td><?= money($row['total_discount']) ?></td>
                    <td class="profit-text"><?= money($profit) ?></td>
                </tr>

                <?php endwhile; ?>

            <?php else: ?>

                <tr>
                    <td colspan="5" class="empty">No daily sales found.</td>
                </tr>

            <?php endif; ?>

        </table>

    </div>


    <div class="section">

        <h2>📆 Monthly Sales Report</h2>

        <table>
            <tr>
                <th>Month</th>
                <th>Total Bills</th>
                <th>Total Sales</th>
                <th>Discount</th>
                <th>Estimated Profit</th>
            </tr>

            <?php if ($monthlyReports->num_rows > 0): ?>

                <?php while ($row = $monthlyReports->fetch_assoc()): ?>

                <?php
                    $profit = (float)$row['total_sales']
                            - (float)$row['total_discount']
                            - (float)$row['total_cost'];
                ?>

                <tr>
                    <td><?= date('F Y', strtotime($row['report_month'] . '-01')) ?></td>
                    <td><?= $row['total_bills'] ?></td>
                    <td><?= money($row['total_sales']) ?></td>
                    <td><?= money($row['total_discount']) ?></td>
                    <td class="profit-text"><?= money($profit) ?></td>
                </tr>

                <?php endwhile; ?>

            <?php else: ?>

                <tr>
                    <td colspan="5" class="empty">No monthly sales found.</td>
                </tr>

            <?php endif; ?>

        </table>

    </div>


    <div class="section">

        <h2>🧾 Invoice Details</h2>

        <table>
            <tr>
                <th>Invoice Number</th>
                <th>Date</th>
                <th>Payment</th>
                <th>Sales Amount</th>
                <th>Discount</th>
                <th>Estimated Profit</th>
            </tr>

            <?php if ($invoices->num_rows > 0): ?>

                <?php while ($row = $invoices->fetch_assoc()): ?>

                <?php
                    $profit = (float)$row['item_total']
                            - (float)$row['discount']
                            - (float)$row['total_cost'];
                ?>

                <tr>
                    <td><?= htmlspecialchars($row['invoice_number']) ?></td>

                    <td><?= date('d-m-Y H:i', strtotime($row['sale_date'])) ?></td>

                    <td><?= htmlspecialchars($row['payment_method']) ?></td>

                    <td><?= money($row['total_amount']) ?></td>

                    <td><?= money($row['discount']) ?></td>

                    <td class="profit-text"><?= money($profit) ?></td>
                </tr>

                <?php endwhile; ?>

            <?php else: ?>

                <tr>
                    <td colspan="6" class="empty">No invoices found.</td>
                </tr>

            <?php endif; ?>

        </table>

    </div>

</div>
<script>
// 1. Pie Chart
new Chart(document.getElementById('salesPieChart'), {
    type: 'pie',
    data: {
        labels: ['Revenue', 'Product Cost', 'Profit'],
        datasets: [{
            data: [
                <?= json_encode($chartSales) ?>,
                <?= json_encode($chartCost) ?>,
                <?= json_encode($chartProfit) ?>
            ],
            backgroundColor: ['#3949ab', '#ff9800', '#00a86b']
        }]
    }
});

// 2. Doughnut Chart
new Chart(document.getElementById('paymentDoughnutChart'), {
    type: 'doughnut',
    data: {
        labels: <?= json_encode($paymentLabels) ?>,
        datasets: [{
            data: <?= json_encode($paymentValues) ?>,
            backgroundColor: ['#3949ab', '#00a86b', '#ff9800', '#e91e63']
        }]
    }
});

// 3. Daily Bar Chart
new Chart(document.getElementById('dailyBarChart'), {
    type: 'bar',
    data: {
        labels: <?= json_encode($dailyLabels) ?>,
        datasets: [{
            label: 'Daily Sales',
            data: <?= json_encode($dailyValues) ?>,
            backgroundColor: '#3949ab'
        }]
    },
    options: {
        responsive: true,
        scales: {
            y: { beginAtZero: true }
        }
    }
});

// 4. Monthly Line Chart
new Chart(document.getElementById('monthlyLineChart'), {
    type: 'line',
    data: {
        labels: <?= json_encode($monthlyLabels) ?>,
        datasets: [{
            label: 'Monthly Sales',
            data: <?= json_encode($monthlyValues) ?>,
            borderColor: '#00a86b',
            backgroundColor: 'rgba(0,168,107,0.15)',
            fill: true,
            tension: 0.4
        }]
    },
    options: {
        responsive: true,
        scales: {
            y: { beginAtZero: true }
        }
    }
});
</script>
</body>
</html>