<?php

require_once "config/database.php";

$sql = "CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    username VARCHAR(50) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    role ENUM('admin','staff','cashier') NOT NULL,
    status ENUM('active','inactive') DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)";

if (!$conn->query($sql)) {
    die("Table creation failed: " . $conn->error);
}

$users = [
    ['Administrator', 'admin', 'admin123', 'admin'],
    ['Shop Staff', 'staff', 'staff123', 'staff'],
    ['Shop Cashier', 'cashier', 'cashier123', 'cashier']
];

$stmt = $conn->prepare(
    "INSERT IGNORE INTO users (name, username, password, role)
     VALUES (?, ?, ?, ?)"
);

foreach ($users as $user) {

    $name = $user[0];
    $username = $user[1];
    $password = password_hash($user[2], PASSWORD_DEFAULT);
    $role = $user[3];

    $stmt->bind_param(
        "ssss",
        $name,
        $username,
        $password,
        $role
    );

    $stmt->execute();
}

echo "<h1 style='color:green'>Installation Successful!</h1>";
echo "<p>Database and default users created.</p>";
echo "<a href='index.php'>Go to Login Page</a>";

?>