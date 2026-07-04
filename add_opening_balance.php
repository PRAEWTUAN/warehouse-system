<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse']);

/*
    add_opening_balance.php
    ระบบใหม่ไม่ใช้หน้า "เพิ่มยอดยกมา" แยกแล้ว
    ให้รวมการรับสินค้าเข้า/เพิ่ม LOT ไว้ที่ receive.php หน้าเดียว
    เพื่อไม่ให้ผู้ใช้สับสน
*/

$product_id = (int)($_GET['product_id'] ?? 0);

if ($product_id > 0) {
    header("Location: receive.php?product_id=" . $product_id);
    exit;
}

header("Location: receive.php");
exit;
