<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse']);

require_once "db.php";

$keyword = trim($_GET['keyword'] ?? '');

$catSql = "
    SELECT *
    FROM categories
    WHERE status = 'active'
";

$catParams = [];

if ($keyword != '') {
    $catSql .= " AND name LIKE ? ";
    $catParams[] = "%{$keyword}%";
}

$catSql .= " ORDER BY id ASC";

$catStmt = $pdo->prepare($catSql);
$catStmt->execute($catParams);
$categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);

$totalCategories = count($categories);
$totalProducts = 0;
$totalStockValue = 0;
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>หมวดหมู่สินค้า</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background:#f5f6f8;
    color:#111827;
}
.page-wrap {
    max-width:1200px;
}
.summary-card,
.filter-card,
.category-card {
    background:#fff;
    border:1px solid #d1d5db;
    border-radius:12px;
    box-shadow:0 2px 8px rgba(0,0,0,.04);
}
.summary-card {
    padding:18px;
}
.summary-card h5 {
    color:#6b7280;
    font-size:15px;
}
.summary-card h3 {
    margin:0;
    font-weight:700;
}
.filter-card {
    padding:18px;
}
.category-card {
    overflow:hidden;
    margin-bottom:22px;
}
.category-header {
    background:#212529;
    color:white;
    padding:13px 16px;
    display:flex;
    justify-content:space-between;
    align-items:center;
}
.category-title {
    font-weight:700;
}
.category-count {
    background:rgba(255,255,255,.15);
    padding:4px 10px;
    border-radius:999px;
    font-size:13px;
}
.table thead th {
    background:#f8fafc;
    color:#111827;
}
.btn {
    border-radius:8px;
}
.num {
    text-align:right;
    white-space:nowrap;
}
.action-btns {
    display:flex;
    flex-wrap:wrap;
    gap:6px;
}
.empty-box {
    background:#f9fafb;
    border:1px dashed #cbd5e1;
    border-radius:10px;
    padding:18px;
    text-align:center;
    color:#6b7280;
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

<div class="d-flex justify-content-between align-items-center mb-3">
    <h1 class="mb-0">หมวดหมู่สินค้า</h1>

    <a class="btn btn-primary" href="add_category.php">
        เพิ่มหมวดหมู่
    </a>
</div>

<div class="filter-card mb-4">
<form method="get">
    <div class="row g-2">
        <div class="col-md-10">
            <input
                type="text"
                name="keyword"
                class="form-control"
                placeholder="ค้นหาชื่อหมวดหมู่"
                value="<?= htmlspecialchars($keyword) ?>"
            >
        </div>

        <div class="col-md-2">
            <button class="btn btn-primary w-100">
                ค้นหา
            </button>
        </div>
    </div>
</form>
</div>

<?php
$productDataByCategory = [];

foreach ($categories as $cat) {
    $stmt = $pdo->prepare("
        SELECT
            p.*,
            COALESCE(SUM(pl.remain_qty), 0) AS balance_qty,
            COALESCE(SUM(pl.remain_qty * pl.cost_price), 0) AS stock_value
        FROM products p
        LEFT JOIN product_lots pl ON p.id = pl.product_id
        WHERE p.category_id = ?
          AND p.status = 'active'
        GROUP BY p.id
        ORDER BY p.code ASC
    ");
    $stmt->execute([$cat['id']]);
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $productDataByCategory[$cat['id']] = $products;

    $totalProducts += count($products);

    foreach ($products as $p) {
        $totalStockValue += $p['stock_value'];
    }
}
?>

<div class="row mb-4">
    <div class="col-md-4 mb-3">
        <div class="summary-card">
            <h5>จำนวนหมวดหมู่</h5>
            <h3><?= number_format($totalCategories, 0) ?></h3>
        </div>
    </div>

    <div class="col-md-4 mb-3">
        <div class="summary-card">
            <h5>จำนวนสินค้าในหมวด</h5>
            <h3><?= number_format($totalProducts, 0) ?></h3>
        </div>
    </div>

    <div class="col-md-4 mb-3">
        <div class="summary-card">
            <h5>มูลค่าสต๊อกจาก LOT</h5>
            <h3><?= number_format($totalStockValue, 2) ?></h3>
        </div>
    </div>
</div>

<?php foreach($categories as $cat): ?>
<?php
    $products = $productDataByCategory[$cat['id']] ?? [];
?>

<div class="category-card">

    <div class="category-header">
        <div class="category-title">
            <?= htmlspecialchars($cat['name']) ?>
        </div>

        <div class="category-count">
            <?= count($products) ?> สินค้า
        </div>
    </div>

    <div class="card-body">

        <?php if(count($products) == 0): ?>

            <div class="empty-box">
                ยังไม่มีสินค้าในหมวดหมู่นี้
            </div>

        <?php else: ?>

            <table class="table table-bordered table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>รหัสสินค้า</th>
                        <th>ชื่อสินค้า</th>
                        <th class="text-end">ราคาขาย</th>
                        <th class="text-end">คงเหลือ LOT</th>
                        <th class="text-end">มูลค่าสต๊อก</th>
                        <th>หน่วยนับ</th>
                        <th width="220">จัดการ</th>
                    </tr>
                </thead>

                <tbody>
                <?php foreach($products as $p): ?>
                    <tr>
                        <td><?= htmlspecialchars($p['code']) ?></td>
                        <td><?= htmlspecialchars($p['name']) ?></td>
                        <td class="num"><?= number_format($p['sale_price'], 2) ?></td>
                        <td class="num"><?= number_format($p['balance_qty'], 0) ?></td>
                        <td class="num"><?= number_format($p['stock_value'], 2) ?></td>
                        <td><?= htmlspecialchars($p['unit'] ?? 'ชิ้น') ?></td>
                        <td>
                            <div class="action-btns">
                                <a class="btn btn-sm btn-info"
                                   href="stock_card.php?product_id=<?= $p['id'] ?>">
                                    คลังย่อย
                                </a>

                                <a class="btn btn-sm btn-warning"
                                   href="edit_product.php?id=<?= $p['id'] ?>">
                                    แก้ไข
                                </a>

                                <a class="btn btn-sm btn-danger"
                                   href="delete_product.php?id=<?= $p['id'] ?>"
                                   onclick="return confirm('ยืนยันการลบสินค้านี้หรือไม่?')">
                                    ลบ
                                </a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

        <?php endif; ?>

    </div>
</div>

<?php endforeach; ?>

<?php if(count($categories) == 0): ?>
    <div class="empty-box">
        ไม่พบหมวดหมู่สินค้า
    </div>
<?php endif; ?>

<a class="btn btn-secondary mb-4" href="index.php">
    กลับหน้าแรก
</a>

</div>
</div>

</div>
</div>

</body>
</html>