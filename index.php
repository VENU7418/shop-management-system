<?php
session_start();

if (isset($_SESSION['user_id'])) {
    header("Location: dashboard.php");
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Shop Management System</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: Arial, sans-serif;
        }

        body {
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            background: linear-gradient(135deg,
                #2563eb, #7c3aed, #db2777);
            padding: 20px;
        }

        .login-box {
            background: white;
            width: 400px;
            max-width: 100%;
            padding: 35px;
            border-radius: 20px;
            text-align: center;
            box-shadow: 0 15px 40px #0004;
        }

        .icon {
            font-size: 55px;
            margin-bottom: 15px;
        }

        h1 {
            color: #312e81;
            margin-bottom: 10px;
        }

        .subtitle {
            color: #64748b;
            margin-bottom: 25px;
        }

        label {
            display: block;
            text-align: left;
            margin: 15px 0 7px;
            font-weight: bold;
            color: #334155;
        }

        input {
            width: 100%;
            padding: 13px;
            border: 1px solid #cbd5e1;
            border-radius: 9px;
            outline: none;
        }

        input:focus {
            border-color: #7c3aed;
            box-shadow: 0 0 5px #c4b5fd;
        }

        button {
            width: 100%;
            padding: 14px;
            margin-top: 23px;
            border: none;
            border-radius: 9px;
            background: linear-gradient(90deg,
                #2563eb, #9333ea);
            color: white;
            font-size: 15px;
            font-weight: bold;
            cursor: pointer;
            transition: .3s;
        }

        button:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 20px #93c5fd;
        }

        .demo {
            background: #eff6ff;
            padding: 15px;
            margin-top: 22px;
            border-radius: 10px;
            font-size: 13px;
            line-height: 1.8;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
            padding: 10px;
            border-radius: 8px;
        }
    </style>
    <link rel="stylesheet" href="assets/css/style.css">
</head>

<body>

<div class="login-box">

    <div class="icon">🛒</div>

    <h1>SHOP MANAGER</h1>

    <p class="subtitle">
        Welcome Back! Please Login
    </p>

    <?php if(isset($_GET['error'])): ?>
        <p class="error">Invalid username or password!</p>
    <?php endif; ?>

    <form action="login.php" method="POST">

        <label>Username</label>

        <input type="text"
               name="username"
               placeholder="Enter username"
               required>

        <label>Password</label>

        <input type="password"
               name="password"
               placeholder="Enter password"
               required>

        <button type="submit">
            LOGIN TO SHOP MANAGER →
        </button>

    </form>

</div>

</body>
</html>