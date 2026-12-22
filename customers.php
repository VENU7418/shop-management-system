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

// ADD / UPDATE / DELETE CUSTOMER

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!$canManage) {
        http_response_code(403);
        exit("Access denied.");
    }

    if (!hash_equals(
        $_SESSION['csrf_token'],
        $_POST['csrf_token'] ?? ''
    )) {
        exit("Invalid request.");
    }

    $action = $_POST['action'] ?? '';

    // ADD CUSTOMER

    if ($action === 'add') {

        $name = trim($_POST['customer_name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');

        if ($name === '') {
            $error = "Customer name is required.";
        } else {

            $stmt = $conn->prepare(
                "INSERT INTO customers
                (customer_name, phone, address)
                VALUES (?, ?, ?)"
            );

            $stmt->bind_param("sss", $name, $phone, $address);

            if ($stmt->execute()) {
                $message = "Customer added successfully!";
            } else {
                $error = "Unable to add customer.";
            }
        }
    }

    // UPDATE CUSTOMER

    elseif ($action === 'update') {

        $id = filter_input(
            INPUT_POST,
            'id',
            FILTER_VALIDATE_INT
        );

        $name = trim($_POST['customer_name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');

        if (!$id || $name === '') {

            $error = "Invalid customer details.";

        } else {

            $stmt = $conn->prepare(
                "UPDATE customers
                 SET customer_name=?,
                     phone=?,
                     address=?
                 WHERE id=?"
            );

            $stmt->bind_param(
                "sssi",
                $name,
                $phone,
                $address,
                $id
            );

            if ($stmt->execute()) {
                $message = "Customer updated successfully!";
            } else {
                $error = "Customer update failed.";
            }
        }
    }

    // DELETE CUSTOMER

    elseif ($action === 'delete') {

        $id = filter_input(
            INPUT_POST,
            'id',
            FILTER_VALIDATE_INT
        );

        if (!$id) {

            $error = "Invalid customer.";

        } else {

            // Protect existing sales history

            $check = $conn->prepare(
                "SELECT COUNT(*) AS total
                 FROM sales
                 WHERE customer_id=?"
            );

            $check->bind_param("i", $id);
            $check->execute();

            $used = $check->get_result()->fetch_assoc()['total'];

            if ($used > 0) {

                $error = "This customer has billing history and cannot be deleted.";

            } else {

                $stmt = $conn->prepare(
                    "DELETE FROM customers WHERE id=?"
                );

                $stmt->bind_param("i", $id);

                if ($stmt->execute() && $stmt->affected_rows > 0) {
                    $message = "Customer deleted successfully!";
                } else {
                    $error = "Customer not found.";
                }
            }
        }
    }
}

// EDIT CUSTOMER

$editCustomer = null;

if (isset($_GET['edit']) && $canManage) {

    $id = filter_input(
        INPUT_GET,
        'edit',
        FILTER_VALIDATE_INT
    );

    if ($id) {

        $stmt = $conn->prepare(
            "SELECT * FROM customers WHERE id=?"
        );

        $stmt->bind_param("i", $id);
        $stmt->execute();

        $editCustomer = $stmt->get_result()->fetch_assoc();
    }
}

// SEARCH CUSTOMER

$search = trim($_GET['search'] ?? '');

if ($search !== '') {

    $keyword = "%$search%";

    $stmt = $conn->prepare(
        "SELECT * FROM customers
         WHERE customer_name LIKE ?
         OR phone LIKE ?
         ORDER BY id DESC"
    );

    $stmt->bind_param("ss", $keyword, $keyword);
    $stmt->execute();

    $customers = $stmt->get_result();

} else {

    $customers = $conn->query(
        "SELECT * FROM customers ORDER BY id DESC"
    );
}

// CUSTOMER STATISTICS

$totalCustomers = $conn->query(
    "SELECT COUNT(*) AS total FROM customers"
)->fetch_assoc()['total'];

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Customer Management</title>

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
    width: 240px;
    height: 100vh;
    position: fixed;
    background: linear-gradient(
        180deg,
        #172554,
        #4338ca,
        #7e22ce
    );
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

/* MAIN */

.main {
    margin-left: 240px;
    padding: 25px;
}

.header {
    background: white;
    padding: 22px;
    border-radius: 13px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    box-shadow: 0 3px 15px #00000008;
}

.header h2 {
    color: #1e293b;
}

/* STATISTICS */

.stat {
    margin-top: 25px;
    padding: 25px;
    border-radius: 13px;
    color: white;
    background: linear-gradient(
        135deg,
        #2563eb,
        #9333ea
    );
}

.stat h1 {
    font-size: 35px;
    margin-top: 12px;
}

/* CONTAINER */

.container {
    background: white;
    margin-top: 25px;
    padding: 25px;
    border-radius: 13px;
    box-shadow: 0 3px 15px #00000008;
}

.container h2 {
    color: #1e293b;
    margin-bottom: 20px;
}

/* FORM */

.form-grid {
    display: grid;
    grid-template-columns: repeat(
        auto-fit,
        minmax(200px, 1fr)
    );
    gap: 18px;
}

label {
    display: block;
    margin-bottom: 8px;
    font-weight: bold;
    color: #334155;
}

input,
textarea {
    width: 100%;
    padding: 13px;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    outline: none;
}

input:focus,
textarea:focus {
    border-color: #7c3aed;
    box-shadow: 0 0 5px #c4b5fd;
}

textarea {
    resize: vertical;
}

/* BUTTONS */

.btn {
    padding: 12px 18px;
    border: none;
    border-radius: 8px;
    color: white;
    cursor: pointer;
    text-decoration: none;
    display: inline-block;
    transition: .3s;
    font-weight: bold;
}

.btn:hover {
    transform: translateY(-3px);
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
}

/* SEARCH */

.search {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}

.search input {
    max-width: 350px;
}

.search button {
    background: #7c3aed;
    margin: 0;
}

/* TABLE */

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 650px;
}

th,
td {
    padding: 15px;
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

.actions {
    display: flex;
    gap: 8px;
    align-items: center;
}

.actions form {
    margin: 0;
}

/* MESSAGES */

.success {
    background: #dcfce7;
    color: #166534;
    padding: 14px;
    border-radius: 8px;
    margin-top: 18px;
}

.error {
    background: #fee2e2;
    color: #991b1b;
    padding: 14px;
    border-radius: 8px;
    margin-top: 18px;
}

/* RESPONSIVE */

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

</style>
<link rel="stylesheet" href="assets/css/style.css">
</head>

<body>

<!-- SIDEBAR -->

<div class="sidebar">

    <div class="logo">
        🛒 SHOP MANAGER
    </div>

    <a href="dashboard.php">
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

    <a href="customers.php" class="active">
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

    <div class="header">

        <h2>👥 Customer Management</h2>

        <div>
            Welcome,
            <b><?php echo htmlspecialchars($_SESSION['name']); ?></b>
        </div>

    </div>


    <!-- STATISTICS -->

    <div class="stat">

        <h3>👥 Total Customers</h3>

        <h1><?php echo $totalCustomers; ?></h1>

        <p>Registered customers in your shop</p>

    </div>


    <!-- MESSAGES -->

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


    <!-- ADD CUSTOMER -->

    <?php if($canManage): ?>

    <div class="container">

        <h2>
            <?php echo $editCustomer
                ? "✏️ Edit Customer"
                : "➕ Add New Customer"; ?>
        </h2>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>"
            >

            <input
                type="hidden"
                name="action"
                value="<?php echo $editCustomer ? 'update' : 'add'; ?>"
            >

            <?php if($editCustomer): ?>

                <input
                    type="hidden"
                    name="id"
                    value="<?php echo (int)$editCustomer['id']; ?>"
                >

            <?php endif; ?>


            <div class="form-grid">

                <div>

                    <label>Customer Name *</label>

                    <input
                        type="text"
                        name="customer_name"
                        placeholder="Enter customer name"
                        value="<?php echo htmlspecialchars(
                            $editCustomer['customer_name'] ?? ''
                        ); ?>"
                        required
                    >

                </div>


                <div>

                    <label>Phone Number</label>

                    <input
                        type="tel"
                        name="phone"
                        placeholder="Enter phone number"
                        value="<?php echo htmlspecialchars(
                            $editCustomer['phone'] ?? ''
                        ); ?>"
                    >

                </div>


                <div>

                    <label>Address</label>

                    <textarea
                        name="address"
                        placeholder="Enter customer address"
                        rows="3"
                    ><?php echo htmlspecialchars(
                        $editCustomer['address'] ?? ''
                    ); ?></textarea>

                </div>

            </div>


            <button type="submit" class="btn add">

                <?php echo $editCustomer
                    ? "UPDATE CUSTOMER"
                    : "ADD CUSTOMER"; ?>

            </button>


            <?php if($editCustomer): ?>

                <a href="customers.php" class="btn cancel">
                    CANCEL
                </a>

            <?php endif; ?>

        </form>

    </div>

    <?php endif; ?>


    <!-- CUSTOMER LIST -->

    <div class="container">

        <h2>📋 Customer Details</h2>


        <!-- SEARCH -->

        <form method="GET" class="search">

            <input
                type="text"
                name="search"
                placeholder="Search name or phone number..."
                value="<?php echo htmlspecialchars($search); ?>"
            >

            <button class="btn" type="submit">
                SEARCH
            </button>

            <a href="customers.php" class="btn cancel">
                RESET
            </a>

        </form>


        <div style="overflow-x:auto;">

        <table>

            <tr>

                <th>ID</th>

                <th>Customer Name</th>

                <th>Phone Number</th>

                <th>Address</th>

                <?php if($canManage): ?>
                    <th>Actions</th>
                <?php endif; ?>

            </tr>


            <?php if($customers && $customers->num_rows > 0): ?>

                <?php while($row = $customers->fetch_assoc()): ?>

                <tr>

                    <td>
                        <?php echo (int)$row['id']; ?>
                    </td>

                    <td>
                        <?php echo htmlspecialchars($row['customer_name']); ?>
                    </td>

                    <td>
                        <?php echo htmlspecialchars($row['phone'] ?? ''); ?>
                    </td>

                    <td>
                        <?php echo htmlspecialchars($row['address'] ?? ''); ?>
                    </td>


                    <?php if($canManage): ?>

                    <td>

                        <div class="actions">

                            <a
                                href="customers.php?edit=<?php echo (int)$row['id']; ?>"
                                class="btn edit"
                            >
                                EDIT
                            </a>


                            <form
                                method="POST"
                                onsubmit="return confirm('Are you sure you want to delete this customer?');"
                            >

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="delete"
                                >

                                <input
                                    type="hidden"
                                    name="id"
                                    value="<?php echo (int)$row['id']; ?>"
                                >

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

                    <td colspan="<?php echo $canManage ? 5 : 4; ?>"
                        style="text-align:center;padding:25px;">

                        No customers found.

                    </td>

                </tr>

            <?php endif; ?>

        </table>

        </div>

    </div>

</div>

</body>

</html>