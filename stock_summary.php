<?php
require_once "auth.php";
require_once "db.php";

$products = $pdo->query("
    SELECT 
        products.id,
        products.code,
        products.name,
        COALESCE(SUM(stock_movements.in_qty), 0) AS total_in,
        COALESCE(SUM(stock_movements.out_qty), 0) AS total_out,
        COALESCE(SUM(stock_movements.in_qty), 0) - COALESCE(SUM(stock_movements.out_qty), 0) AS balance_qty
    FROM products
    LEFT JOIN stock_movements 
        ON products.id = stock_movements.product_id
    WHERE products.status = 'active'
    GROUP BY products.id
    ORDER BY products.id ASC
")->fetchAll(PDO::FETCH_ASSOC);
?>

<h1>คลังรวม</h1>

<a href="index.php">กลับหน้าแรก</a>

<br><br>

<table border="1" cellpadding="10" width="100%">
    <tr>
        <th>ลำดับ</th>
        <th>รหัสสินค้า</th>
        <th>รายการ</th>
        <th>รับ</th>
        <th>จ่าย</th>
        <th>คงเหลือ</th>
        <th>จัดการ</th>
    </tr>

    <?php foreach($products as $index => $row): ?>
    <tr>
        <td><?= $index + 1 ?></td>
        <td><?= $row['code'] ?></td>
        <td><?= $row['name'] ?></td>
        <td><?= number_format($row['total_in'], 2) ?></td>
        <td><?= number_format($row['total_out'], 2) ?></td>
        <td><?= number_format($row['balance_qty'], 2) ?></td>
        <td>
            <a href="stock_card.php?product_id=<?= $row['id'] ?>">
                ดูคลังย่อย
            </a>
        </td>
    </tr>
    <?php endforeach; ?>
</table>