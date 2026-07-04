<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse']);

require_once "db.php";
require_once "log_helper.php";

$id = $_GET['id'] ?? null;
$product_id = $_GET['product_id'] ?? null;

if (!$id || !$product_id) {
    header("Location: index.php");
    exit;
}

$stmt = $pdo->prepare("
    SELECT *
    FROM stock_movements
    WHERE id = ?
");
$stmt->execute([$id]);
$movement = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$movement) {
    header("Location: stock_card.php?product_id=" . $product_id);
    exit;
}

/*
    ระบบใช้ LOT + FIFO แล้ว
    ไม่ควรลบ stock movement โดยตรง
    เพราะจะทำให้ข้อมูล stock_movements, product_lots, sale_items และกำไรเพี้ยน
*/

saveLog(
    $pdo,
    "พยายามลบรายการคลังย่อย",
    "ไม่อนุญาตให้ลบ Movement ID {$id} เพื่อป้องกันสต๊อกเพี้ยน"
);

header("Location: stock_card.php?product_id=" . $product_id . "&delete_blocked=1");
exit;