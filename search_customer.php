<?php
require_once "auth.php";
require_once "db.php";

header('Content-Type: application/json; charset=utf-8');

$phone = trim($_GET['phone'] ?? '');

if ($phone == '') {
    echo json_encode([]);
    exit;
}

$stmt = $pdo->prepare("
    SELECT 
        id,
        customer_code,
        customer_name,
        phone,
        province,
        district,
        subdistrict
    FROM customers
    WHERE 
        status = 'active'
        AND phone LIKE ?
    ORDER BY customer_name ASC
    LIMIT 10
");

$stmt->execute(["%{$phone}%"]);
$customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo json_encode($customers, JSON_UNESCAPED_UNICODE);