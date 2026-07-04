<?php

function saveLog($pdo, $action, $detail = "")
{
    $user_id = $_SESSION['user_id'] ?? null;
    $username = $_SESSION['username'] ?? 'system';

    $stmt = $pdo->prepare("
        INSERT INTO activity_logs (user_id, username, action, detail)
        VALUES (?, ?, ?, ?)
    ");

    $stmt->execute([
        $user_id,
        $username,
        $action,
        $detail
    ]);
}