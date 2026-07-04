<?php
require_once "auth.php";
require_once "db.php";
require_once "log_helper.php";

if (!isset($_GET['id'])) {
    header("Location: inactive_products.php");
    exit;
}

$id = (int)$_GET['id'];

$stmt = $pdo->prepare("
    UPDATE products
    SET status = 'active'
    WHERE id = ?
");

$stmt->execute([$id]);

saveLog(
    $pdo,
    "กู้คืนสินค้า",
    "สินค้า ID: {$id}"
);

header("Location: inactive_products.php");
exit;