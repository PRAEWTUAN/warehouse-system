<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'manager']);

require_once "db.php";
require_once "log_helper.php";

$id = $_GET['id'] ?? 0;

if (!$id) {
    header("Location: customer_report.php");
    exit;
}

try {

    $customerStmt = $pdo->prepare("
        SELECT
            customer_code,
            COALESCE(name, customer_name) AS customer_name
        FROM customers
        WHERE id = ?
    ");
    $customerStmt->execute([$id]);

    $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        UPDATE sales
        SET customer_id = NULL,
            customer_name = 'ลูกค้าทั่วไป'
        WHERE customer_id = ?
    ");

    $stmt->execute([$id]);

    saveLog(
        $pdo,
        "ลบลูกค้าออกจากรายงาน",
        "Customer ID {$id} : " . ($customer['customer_name'] ?? '-')
    );

} catch (Exception $e) {

    die("เกิดข้อผิดพลาด : " . $e->getMessage());
}

header("Location: customer_report.php");
exit;