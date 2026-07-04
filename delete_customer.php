<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'sales']);

require_once "db.php";
require_once "log_helper.php";

$id = $_GET['id'] ?? 0;

if (!$id) {
    header("Location: customers.php");
    exit;
}

$stmt = $pdo->prepare("
    DELETE FROM customers
    WHERE id = ?
");

$stmt->execute([$id]);

saveLog($pdo, "ลบลูกค้า", "Customer ID: {$id}");

header("Location: customers.php");
exit;