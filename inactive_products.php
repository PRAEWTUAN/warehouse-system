<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'manager', 'warehouse']);

require_once "db.php";

$products = $pdo->query("
    SELECT id, code, name, sale_price
    FROM products
    WHERE status = 'inactive'
    ORDER BY id DESC
")->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>สินค้าที่ปิดใช้งาน</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background:#f5f6f8;
    color:#111827;
}

.page-wrap {
    max-width:1100px;
}

.card-box {
    background:#fff;
    border:1px solid #d1d5db;
    border-radius:10px;
    padding:24px;
    box-shadow:0 2px 8px rgba(0,0,0,.04);
}

.table thead th {
    background:#212529;
    color:white;
}

.btn {
    border-radius:6px;
}

.badge-inactive {
    background:#fee2e2;
    color:#991b1b;
    padding:6px 10px;
    border-radius:20px;
    font-size:13px;
}
</style>
</head>

<body>

<div class="container-fluid">
<div class="row">

<div class="col-md-2 p-0">
    <?php include 'sidebar.php'; ?>
</div>

<div class="col-md-10">
<div class="container page-wrap mt-4">

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="mb-1">สินค้าที่ปิดใช้งาน</h1>
        <div class="text-muted">
            รายการสินค้าที่ถูกปิดไว้ สามารถกู้คืนกลับมาใช้งานได้
        </div>
    </div>

    <a class="btn btn-secondary" href="index.php">
        กลับ Dashboard
    </a>
</div>

<div class="card-box">

    <div class="d-flex justify-content-between align-items-center mb-3">
        <h5 class="mb-0">รายการสินค้าที่ปิดใช้งาน</h5>
        <span class="badge bg-danger">
            ทั้งหมด <?= count($products) ?> รายการ
        </span>
    </div>

    <div class="table-responsive">
        <table class="table table-bordered table-hover align-middle">
            <thead>
            <tr>
                <th width="80">ID</th>
                <th width="160">รหัสสินค้า</th>
                <th>ชื่อสินค้า</th>
                <th width="150">ราคาขาย</th>
                <th width="140">สถานะ</th>
                <th width="160">จัดการ</th>
            </tr>
            </thead>

            <tbody>
            <?php foreach($products as $p): ?>
            <tr>
                <td><?= htmlspecialchars($p['id']) ?></td>
                <td>
                    <strong><?= htmlspecialchars($p['code']) ?></strong>
                </td>
                <td><?= htmlspecialchars($p['name']) ?></td>
                <td><?= number_format($p['sale_price'], 2) ?></td>
                <td>
                    <span class="badge-inactive">ปิดใช้งาน</span>
                </td>
                <td>
                    <a 
                        class="btn btn-success btn-sm"
                        href="restore_product.php?id=<?= $p['id'] ?>"
                        onclick="return confirm('ต้องการกู้คืนสินค้านี้ใช่ไหม?')"
                    >
                        กู้คืน
                    </a>
                </td>
            </tr>
            <?php endforeach; ?>

            <?php if(count($products) == 0): ?>
            <tr>
                <td colspan="6" class="text-center text-muted py-4">
                    ไม่มีสินค้าที่ปิดใช้งาน
                </td>
            </tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

</div>

</div>
</div>

</div>
</div>

</body>
</html>