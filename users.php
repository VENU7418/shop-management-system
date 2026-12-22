<?php
session_start();
require_once 'config/database.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

if ($_SESSION['role'] !== 'admin') {
    die("Access Denied! Only administrators can manage users.");
}

$message = "";
$error = "";

// Modules that can receive individual permissions.
$permissionModules = [
    'products' => 'Products',
    'suppliers' => 'Suppliers',
    'purchases' => 'Purchases',
    'customers' => 'Customers',
    'billing' => 'Billing',
    'reports' => 'Reports'
];

// ADD USER
if (isset($_POST['add_user'])) {

    $name = trim($_POST['name']);
    $username = trim($_POST['username']);
    $password = $_POST['password'];
    $role = $_POST['role'];

    if ($name === "" || $username === "" || $password === "") {
        $error = "Please fill in all required fields.";
    } elseif (!in_array($role, ['admin', 'staff', 'cashier'], true)) {
        $error = "Invalid role selected.";
    } elseif (strlen($password) < 8) {
        $error = "Password must contain at least 8 characters.";
    } else {

        $check = $conn->prepare("SELECT id FROM users WHERE username = ?");
        $check->bind_param("s", $username);
        $check->execute();

        if ($check->get_result()->num_rows > 0) {
            $error = "Username already exists!";
        } else {

            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

            $stmt = $conn->prepare(
                "INSERT INTO users (name, username, password, role, status)
                 VALUES (?, ?, ?, ?, 'active')"
            );

            $stmt->bind_param(
                "ssss",
                $name,
                $username,
                $hashedPassword,
                $role
            );

            if ($stmt->execute()) {
                $message = "User added successfully!";
            } else {
                $error = "Unable to add user.";
            }
        }
    }
}


// UPDATE USER
if (isset($_POST['update_user'])) {

    $id = (int)$_POST['id'];
    $name = trim($_POST['name']);
    $username = trim($_POST['username']);
    $role = $_POST['role'];
    $password = $_POST['password'];

    if ($id <= 0 || $name === "" || $username === "") {
        $error = "Please enter valid user details.";
    } elseif (!in_array($role, ['admin', 'staff', 'cashier'], true)) {
        $error = "Invalid role selected.";
    } elseif ($id === (int)$_SESSION['user_id'] && $role !== 'admin') {
        $error = "You cannot remove your own administrator role.";
    } elseif ($password !== "" && strlen($password) < 8) {
        $error = "New password must contain at least 8 characters.";
    } else {

        $check = $conn->prepare(
            "SELECT id FROM users WHERE username = ? AND id != ?"
        );
        $check->bind_param("si", $username, $id);
        $check->execute();

        if ($check->get_result()->num_rows > 0) {
            $error = "Username already exists!";
        } else {

            if ($password !== "") {

                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

                $stmt = $conn->prepare(
                    "UPDATE users
                     SET name = ?, username = ?, role = ?, password = ?
                     WHERE id = ?"
                );

                $stmt->bind_param(
                    "ssssi",
                    $name,
                    $username,
                    $role,
                    $hashedPassword,
                    $id
                );

            } else {

                $stmt = $conn->prepare(
                    "UPDATE users
                     SET name = ?, username = ?, role = ?
                     WHERE id = ?"
                );

                $stmt->bind_param(
                    "sssi",
                    $name,
                    $username,
                    $role,
                    $id
                );
            }

            if ($stmt->execute()) {

                // Save individual module permissions for this user.
                $permissionStmt = $conn->prepare(
                    "INSERT INTO user_permissions
                     (user_id, module, can_view, can_add, can_edit, can_delete)
                     VALUES (?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                     can_view = VALUES(can_view),
                     can_add = VALUES(can_add),
                     can_edit = VALUES(can_edit),
                     can_delete = VALUES(can_delete)"
                );

                if (!$permissionStmt) {
                    $error = "User updated, but permissions could not be prepared.";
                } else {
                    foreach ($permissionModules as $module => $label) {
                        $selected = $_POST['permissions'][$module] ?? [];

                        $canView = isset($selected['view']) ? 1 : 0;
                        $canAdd = isset($selected['add']) ? 1 : 0;
                        $canEdit = isset($selected['edit']) ? 1 : 0;
                        $canDelete = isset($selected['delete']) ? 1 : 0;

                        $permissionStmt->bind_param(
                            "isiiii",
                            $id,
                            $module,
                            $canView,
                            $canAdd,
                            $canEdit,
                            $canDelete
                        );

                        if (!$permissionStmt->execute()) {
                            $error = "User updated, but saving permissions failed.";
                            break;
                        }
                    }

                    if ($error === "") {
                        $message = "User and permissions updated successfully!";
                    }
                }

            } else {
                $error = "Unable to update user.";
            }
        }
    }
}


// ACTIVATE / DEACTIVATE USER
if (isset($_GET['toggle'])) {

    $id = (int)$_GET['toggle'];

    if ($id === (int)$_SESSION['user_id']) {
        $error = "You cannot deactivate your own account.";
    } elseif ($id > 0) {

        $stmt = $conn->prepare(
            "UPDATE users
             SET status = IF(status = 'active', 'inactive', 'active')
             WHERE id = ?"
        );

        $stmt->bind_param("i", $id);

        if ($stmt->execute()) {
            header("Location: users.php?success=status");
            exit();
        }
    }
}


// DELETE USER
if (isset($_GET['delete'])) {

    $id = (int)$_GET['delete'];

    if ($id === (int)$_SESSION['user_id']) {
        $error = "You cannot delete your own account.";
    } elseif ($id > 0) {

        $stmt = $conn->prepare(
            "DELETE FROM users WHERE id = ?"
        );

        $stmt->bind_param("i", $id);

        if ($stmt->execute()) {
            header("Location: users.php?success=deleted");
            exit();
        } else {
            $error = "Unable to delete user. This account may have existing sales records.";
        }
    }
}


// SUCCESS MESSAGES
if (isset($_GET['success'])) {
    if ($_GET['success'] === 'status') {
        $message = "User status updated successfully!";
    } elseif ($_GET['success'] === 'deleted') {
        $message = "User deleted successfully!";
    }
}


// SEARCH USERS
$search = trim($_GET['search'] ?? '');

if ($search !== "") {

    $stmt = $conn->prepare(
        "SELECT id, name, username, role, status, created_at
         FROM users
         WHERE name LIKE ? OR username LIKE ? OR role LIKE ?
         ORDER BY id DESC"
    );

    $term = "%".$search."%";
    $stmt->bind_param("sss", $term, $term, $term);

} else {

    $stmt = $conn->prepare(
        "SELECT id, name, username, role, status, created_at
         FROM users
         ORDER BY id DESC"
    );
}

$stmt->execute();
$users = $stmt->get_result();

$editUser = null;

if (isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];

    $editStmt = $conn->prepare(
        "SELECT id, name, username, role
         FROM users WHERE id = ?"
    );

    $editStmt->bind_param("i", $editId);
    $editStmt->execute();

    $editUser = $editStmt->get_result()->fetch_assoc();
}

$editPermissions = [];

if ($editUser) {
    $permissionLoad = $conn->prepare(
        "SELECT module, can_view, can_add, can_edit, can_delete
         FROM user_permissions
         WHERE user_id = ?"
    );

    if ($permissionLoad) {
        $permissionLoad->bind_param("i", $editId);
        $permissionLoad->execute();
        $permissionResult = $permissionLoad->get_result();

        while ($permissionRow = $permissionResult->fetch_assoc()) {
            $editPermissions[$permissionRow['module']] = $permissionRow;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>User Management</title>

<style>
* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

body {
    font-family: Arial, sans-serif;
    background: #f2f4fa;
    color: #263238;
}

.header {
    background: linear-gradient(120deg, #283593, #7b1fa2);
    color: white;
    padding: 25px;
}

.header h1 {
    font-size: 27px;
}

.header p {
    margin-top: 7px;
}

.container {
    width: 95%;
    max-width: 1300px;
    margin: 25px auto;
}

.top-links {
    margin-bottom: 20px;
}

.top-links a {
    display: inline-block;
    background: #3949ab;
    color: white;
    padding: 11px 18px;
    text-decoration: none;
    border-radius: 6px;
    transition: 0.3s;
}

.top-links a:hover {
    background: #1a237e;
    transform: translateY(-2px);
}

.box {
    background: white;
    padding: 23px;
    border-radius: 10px;
    margin-bottom: 25px;
    box-shadow: 0 3px 12px rgba(0,0,0,.06);
}

.box h2 {
    margin-bottom: 20px;
    color: #283593;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 16px;
}

.form-group {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

input, select {
    padding: 12px;
    border: 1px solid #ccc;
    border-radius: 6px;
    outline: none;
    width: 100%;
}

input:focus, select:focus {
    border-color: #3949ab;
}

button {
    background: #00897b;
    color: white;
    border: none;
    padding: 12px 22px;
    border-radius: 6px;
    cursor: pointer;
    transition: .3s;
}

button:hover {
    background: #00695c;
    transform: translateY(-2px);
}

.form-button {
    margin-top: 18px;
}

.message {
    background: #d4edda;
    color: #155724;
    padding: 13px;
    border-radius: 6px;
    margin-bottom: 18px;
}

.error {
    background: #f8d7da;
    color: #721c24;
    padding: 13px;
    border-radius: 6px;
    margin-bottom: 18px;
}

.search-form {
    display: flex;
    gap: 10px;
    margin-bottom: 20px;
}

.search-form input {
    max-width: 400px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

.table-wrap {
    overflow-x: auto;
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

.badge {
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
}

.active {
    background: #d4edda;
    color: #155724;
}

.inactive {
    background: #f8d7da;
    color: #721c24;
}

.admin {
    color: #6a1b9a;
    font-weight: bold;
}

.staff {
    color: #1565c0;
    font-weight: bold;
}

.cashier {
    color: #00897b;
    font-weight: bold;
}

.action {
    display: inline-block;
    padding: 7px 10px;
    margin: 2px;
    border-radius: 5px;
    color: white;
    text-decoration: none;
    font-size: 12px;
}

.edit {
    background: #1976d2;
}

.toggle {
    background: #ef6c00;
}

.delete {
    background: #d32f2f;
}

.empty {
    text-align: center;
    padding: 25px;
    color: #888;
}

@media(max-width:600px) {
    .container {
        width: 94%;
    }

    .search-form {
        flex-direction: column;
    }
}
</style>
<link rel="stylesheet" href="assets/css/style.css">
</head>

<body>

<div class="header">
    <h1>👥 User Management</h1>
    <p>Manage administrators, staff and cashiers</p>
</div>

<div class="container">

    <div class="top-links">
        <a href="dashboard.php">← Back to Dashboard</a>
    </div>

    <?php if ($message): ?>
        <div class="message">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="error">
            <?= htmlspecialchars($error) ?>
        </div>
    <?php endif; ?>


    <div class="box">

        <h2>
            <?= $editUser ? "✏️ Edit User" : "➕ Add New User" ?>
        </h2>

        <form method="POST">

            <?php if ($editUser): ?>

                <input type="hidden" name="id"
                       value="<?= (int)$editUser['id'] ?>">

            <?php endif; ?>

            <div class="form-grid">

                <div class="form-group">
                    <label>Full Name</label>
                    <input type="text" name="name"
                           value="<?= htmlspecialchars($editUser['name'] ?? '') ?>"
                           maxlength="100" required>
                </div>

                <div class="form-group">
                    <label>Username</label>
                    <input type="text" name="username"
                           value="<?= htmlspecialchars($editUser['username'] ?? '') ?>"
                           maxlength="50" required>
                </div>

                <div class="form-group">
                    <label>
                        <?= $editUser ? "New Password (leave blank to keep current)" : "Password" ?>
                    </label>

                    <input type="password" name="password"
                           <?= $editUser ? '' : 'required' ?>
                           minlength="8"
                           autocomplete="new-password">
                </div>

                <div class="form-group">
                    <label>User Role</label>

                    <select name="role" required>

                        <option value="admin"
                            <?= ($editUser['role'] ?? '') === 'admin' ? 'selected' : '' ?>>
                            Admin
                        </option>

                        <option value="staff"
                            <?= ($editUser['role'] ?? '') === 'staff' ? 'selected' : '' ?>>
                            Staff
                        </option>

                        <option value="cashier"
                            <?= ($editUser['role'] ?? '') === 'cashier' ? 'selected' : '' ?>>
                            Cashier
                        </option>

                    </select>
                </div>

            </div>

            <?php if ($editUser): ?>
                <div class="permissions-panel" style="margin-top:25px; padding:20px; border:1px solid #dfe3f0; border-radius:12px; background:#f8f9ff;">
                    <h3 style="margin-bottom:8px; color:#283593;">Individual Module Permissions</h3>
                    <p style="margin-bottom:15px; color:#555; font-size:14px;">
                        Choose what this user can do in each module. These settings apply to non-admin users.
                    </p>

                    <div class="table-wrap">
                        <table style="min-width:650px;">
                            <thead>
                                <tr>
                                    <th>Module</th>
                                    <th>View</th>
                                    <th>Add</th>
                                    <th>Edit</th>
                                    <th>Delete</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($permissionModules as $module => $label): ?>
                                    <?php $savedPermission = $editPermissions[$module] ?? []; ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($label) ?></strong></td>
                                        <?php foreach (['view', 'add', 'edit', 'delete'] as $action): ?>
                                            <td style="text-align:center;">
                                                <input
                                                    type="checkbox"
                                                    name="permissions[<?= htmlspecialchars($module) ?>][<?= $action ?>]"
                                                    value="1"
                                                    style="width:18px; height:18px;"
                                                    <?= !empty($savedPermission['can_' . $action]) ? 'checked' : '' ?>
                                                >
                                            </td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

            <div class="form-button">

                <?php if ($editUser): ?>

                    <button type="submit" name="update_user">
                        Update User
                    </button>

                    <a href="users.php">Cancel</a>

                <?php else: ?>

                    <button type="submit" name="add_user">
                        Add User
                    </button>

                <?php endif; ?>

            </div>

        </form>

    </div>


    <div class="box">

        <h2>📋 User Accounts</h2>

        <form method="GET" class="search-form">

            <input type="text" name="search"
                   placeholder="Search name, username or role..."
                   value="<?= htmlspecialchars($search) ?>">

            <button type="submit">Search</button>

        </form>

        <div class="table-wrap">

            <table>

                <tr>
                    <th>ID</th>
                    <th>Name</th>
                    <th>Username</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>

                <?php if ($users->num_rows > 0): ?>

                    <?php while ($user = $users->fetch_assoc()): ?>

                        <tr>

                            <td><?= (int)$user['id'] ?></td>

                            <td><?= htmlspecialchars($user['name']) ?></td>

                            <td><?= htmlspecialchars($user['username']) ?></td>

                            <td class="<?= htmlspecialchars($user['role']) ?>">
                                <?= ucfirst(htmlspecialchars($user['role'])) ?>
                            </td>

                            <td>
                                <span class="badge <?= htmlspecialchars($user['status']) ?>">
                                    <?= ucfirst(htmlspecialchars($user['status'])) ?>
                                </span>
                            </td>

                            <td>
                                <?= date('d-m-Y', strtotime($user['created_at'])) ?>
                            </td>

                            <td>

                                <a class="action edit"
                                   href="users.php?edit=<?= (int)$user['id'] ?>">
                                    Edit
                                </a>

                                <?php if ((int)$user['id'] !== (int)$_SESSION['user_id']): ?>

                                    <a class="action toggle"
                                       href="users.php?toggle=<?= (int)$user['id'] ?>"
                                       onclick="return confirm('Change this user status?')">
                                        <?= $user['status'] === 'active' ? 'Deactivate' : 'Activate' ?>
                                    </a>

                                    <a class="action delete"
                                       href="users.php?delete=<?= (int)$user['id'] ?>"
                                       onclick="return confirm('Are you sure you want to delete this user?')">
                                        Delete
                                    </a>

                                <?php else: ?>

                                    <strong>Current User</strong>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endwhile; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="7" class="empty">
                            No users found.
                        </td>
                    </tr>

                <?php endif; ?>

            </table>

        </div>

    </div>

</div>

</body>
</html>
```