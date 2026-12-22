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

// ADD SUPPLIER
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        exit("Invalid request.");
    }

    $action = $_POST['action'] ?? '';

if ($action === 'add') {

    $name = trim($_POST['supplier_name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');

    if ($name === '') {
        $error = "Supplier name is required.";
    } else {

        // Get the next supplier ID
        $result = $conn->query(
            "SELECT COALESCE(MAX(id), 0) + 1 AS next_id FROM suppliers"
        );

        $next_id = (int)$result->fetch_assoc()['next_id'];

        // Insert supplier
        $stmt = $conn->prepare(
            "INSERT INTO suppliers (id, supplier_name, phone, address)
             VALUES (?, ?, ?, ?)"
        );

        $stmt->bind_param("isss", $next_id, $name, $phone, $address);

        if ($stmt->execute()) {
            $message = "Supplier added successfully!";
        } else {
            $error = "Unable to add supplier.";
        }
    }
}

    elseif ($action === 'update') {

        $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
        $name = trim($_POST['supplier_name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');

        if (!$id || $name === '') {
            $error = "Invalid supplier details.";
        } else {

            $stmt = $conn->prepare(
                "UPDATE suppliers
                 SET supplier_name=?, phone=?, address=?
                 WHERE id=?"
            );

            $stmt->bind_param("sssi", $name, $phone, $address, $id);

            if ($stmt->execute()) {
                $message = "Supplier updated successfully!";
            } else {
                $error = "Supplier update failed.";
            }
        }
    }
elseif ($action === 'delete') {

    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

    if (!$id) {
        $error = "Invalid supplier.";
    } else {

        try {
            $conn->begin_transaction();

            // Keep purchase history but disconnect the supplier
            $stmt = $conn->prepare(
                "UPDATE purchases
                 SET supplier_id = NULL
                 WHERE supplier_id = ?"
            );

            $stmt->bind_param("i", $id);
            $stmt->execute();

            // Delete supplier
            $stmt = $conn->prepare(
                "DELETE FROM suppliers WHERE id = ?"
            );

            $stmt->bind_param("i", $id);
            $stmt->execute();

            if ($stmt->affected_rows > 0) {
                $conn->commit();
                $message = "Supplier deleted successfully! Purchase history preserved.";
            } else {
                throw new Exception("Supplier not found.");
            }

        } catch (Throwable $e) {
            $conn->rollback();
            $error = "Delete failed: " . $e->getMessage();
        }
    }
}
}
// EDIT
$editSupplier = null;

if (isset($_GET['edit'])) {

    $id = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);

    if ($id) {
        $stmt = $conn->prepare(
            "SELECT * FROM suppliers WHERE id=?"
        );

        $stmt->bind_param("i", $id);
        $stmt->execute();

        $editSupplier = $stmt->get_result()->fetch_assoc();
    }
}

$suppliers = $conn->query(
    "SELECT * FROM suppliers ORDER BY id DESC"
);

$total = $conn->query(
    "SELECT COUNT(*) AS total FROM suppliers"
)->fetch_assoc()['total'];

?>

<!DOCTYPE html>
<html>
<head>
<title>Supplier Management</title>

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
    position: fixed;
    width: 240px;
    height: 100vh;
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
    color: white;
    padding: 14px;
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

.stat {
    background: linear-gradient(135deg,#2563eb,#9333ea);
    color: white;
    padding: 23px;
    border-radius: 12px;
    margin-bottom: 22px;
}

input, textarea {
    width: 100%;
    padding: 12px;
    margin: 8px 0 16px;
    border: 1px solid #cbd5e1;
    border-radius: 7px;
}

textarea {
    resize: vertical;
}

button, .btn {
    padding: 11px 17px;
    border: none;
    border-radius: 7px;
    color: white;
    cursor: pointer;
    text-decoration: none;
    display: inline-block;
    transition: .3s;
}

button:hover, .btn:hover {
    transform: translateY(-2px);
    opacity: .85;
}

.add { background: #2563eb; }
.edit { background: #f59e0b; }
.delete { background: #ef4444; }

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 600px;
}

th, td {
    padding: 14px;
    border-bottom: 1px solid #e2e8f0;
    text-align: left;
}

th {
    background: #eef2ff;
    color: #3730a3;
}

.success {
    background: #dcfce7;
    color: #166534;
    padding: 13px;
    margin-bottom: 15px;
    border-radius: 8px;
}

.error {
    background: #fee2e2;
    color: #991b1b;
    padding: 13px;
    margin-bottom: 15px;
    border-radius: 8px;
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
    <a href="purchases.php">🛍️ Purchases</a>
    <a href="suppliers.php" class="active">🚚 Suppliers</a>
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
        <h2>🚚 Supplier Management</h2>
        Welcome, <?php echo htmlspecialchars($_SESSION['name']); ?>
    </div>

    <div class="stat">
        <h3>Total Suppliers</h3>
        <h1><?php echo $total; ?></h1>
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

        <h2>
            <?php echo $editSupplier ? "✏️ Edit Supplier" : "➕ Add New Supplier"; ?>
        </h2>

        <form method="POST">

            <input type="hidden" name="csrf_token"
                   value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

            <input type="hidden" name="action"
                   value="<?php echo $editSupplier ? 'update' : 'add'; ?>">

            <?php if($editSupplier): ?>
                <input type="hidden" name="id"
                       value="<?php echo (int)$editSupplier['id']; ?>">
            <?php endif; ?>

            <label>Supplier Name</label>

            <input type="text" name="supplier_name"
                   placeholder="Enter supplier name"
                   value="<?php echo htmlspecialchars($editSupplier['supplier_name'] ?? ''); ?>"
                   required>

            <label>Phone Number</label>

            <input type="text" name="phone"
                   placeholder="Enter phone number"
                   value="<?php echo htmlspecialchars($editSupplier['phone'] ?? ''); ?>">

            <label>Address</label>

            <textarea name="address"
                      placeholder="Enter supplier address"><?php
                echo htmlspecialchars($editSupplier['address'] ?? '');
            ?></textarea>

            <button class="add" type="submit">
                <?php echo $editSupplier ? "UPDATE SUPPLIER" : "ADD SUPPLIER"; ?>
            </button>

            <?php if($editSupplier): ?>
                <a href="suppliers.php" class="btn delete">CANCEL</a>
            <?php endif; ?>

        </form>

    </div>

    <div class="box">

        <h2>📋 Supplier Details</h2>

        <div style="overflow-x:auto;">

        <table>

            <tr>
                <th>ID</th>
                <th>Name</th>
                <th>Phone</th>
                <th>Address</th>
                <th>Actions</th>
            </tr>

            <?php while($row = $suppliers->fetch_assoc()): ?>

            <tr>

                <td><?php echo (int)$row['id']; ?></td>

                <td><?php echo htmlspecialchars($row['supplier_name']); ?></td>

                <td><?php echo htmlspecialchars($row['phone'] ?? ''); ?></td>

                <td><?php echo htmlspecialchars($row['address'] ?? ''); ?></td>

                <td>

                    <a class="btn edit"
                       href="suppliers.php?edit=<?php echo (int)$row['id']; ?>">
                       EDIT
                    </a>

                    <form method="POST" style="display:inline"
                          onsubmit="return confirm('Delete this supplier?');">

                        <input type="hidden" name="csrf_token"
                               value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

                        <input type="hidden" name="action" value="delete">

                        <input type="hidden" name="id"
                               value="<?php echo (int)$row['id']; ?>">

                        <button class="delete" type="submit">
                            DELETE
                        </button>

                    </form>

                </td>

            </tr>

            <?php endwhile; ?>

        </table>

        </div>

    </div>

</div>

</body>
</html>