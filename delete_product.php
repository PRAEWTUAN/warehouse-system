<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse']);

require_once "db.php";

if (file_exists("log_helper.php")) {
    require_once "log_helper.php";
}

/*
    delete_product.php
    ใช้ "ปิดใช้งานสินค้า" แทนการลบจริง
    เหตุผล: ถ้าลบ products จริง จะทำให้ product_lots, sale_items, stock_card, ใบเสร็จ อ้างอิงสินค้าไม่เจอ
*/

$id = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    header("Location: index.php");
    exit;
}

function hasColumn(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
        $stmt->execute([$column]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return false;
    }
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("
        SELECT id, code, name
        FROM products
        WHERE id = ?
        LIMIT 1
        FOR UPDATE
    ");
    $stmt->execute([$id]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$product) {
        $pdo->rollBack();
        header("Location: index.php?product_not_found=1");
        exit;
    }

    /*
        ถ้าตาราง products มี status ให้ปิดใช้งาน
        ถ้าไม่มี status จะไม่ลบจริง เพื่อป้องกันข้อมูล LOT/บิลขายพัง
    */
    if (hasColumn($pdo, "products", "status")) {
        $update = $pdo->prepare("
            UPDATE products
            SET status = 'inactive'
            WHERE id = ?
        ");
        $update->execute([$id]);
    } else {
        $pdo->rollBack();
        header("Location: index.php?missing_status_column=1");
        exit;
    }

    if (function_exists("saveLog")) {
        saveLog(
            $pdo,
            "ปิดใช้งานสินค้า",
            "ปิดใช้งานสินค้า ID: {$id}, รหัส: {$product['code']}, ชื่อ: {$product['name']} โดยไม่ได้ลบ LOT หรือประวัติขาย"
        );
    }

    $pdo->commit();

    header("Location: index.php?product_inactive=1");
    exit;

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    header("Location: index.php?inactive_error=1");
    exit;
}
