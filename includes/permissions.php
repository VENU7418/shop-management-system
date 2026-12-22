<?php

function userCan($conn, $module, $action)
{
    // Admin has full permissions
    if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin') {
        return true;
    }

    if (!isset($_SESSION['user_id'])) {
        return false;
    }

    $allowedActions = ['view', 'add', 'edit', 'delete'];

    if (!in_array($action, $allowedActions, true)) {
        return false;
    }

    $column = 'can_' . $action;

    $stmt = $conn->prepare(
        "SELECT $column FROM user_permissions
         WHERE user_id = ? AND module = ?"
    );

    if (!$stmt) {
        return false;
    }

    $userId = (int) $_SESSION['user_id'];

    $stmt->bind_param("is", $userId, $module);
    $stmt->execute();

    $result = $stmt->get_result();

    if ($result->num_rows === 0) {
        return false;
    }

    $permission = $result->fetch_assoc();

    return (int) $permission[$column] === 1;
}