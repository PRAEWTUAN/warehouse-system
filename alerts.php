<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse', 'manager']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function thaiDate($date) {
    if (!$date || $date === '0000-00-00') {
        return '-';
    }

    $timestamp = strtotime($date);
    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543);
}

function tableColumnExists(PDO $pdo, $table, $column) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

$keyword = trim($_GET['keyword'] ?? '');
$filter = trim($_GET['filter'] ?? 'all');

$hasMinStock = tableColumnExists($pdo, 'products', 'min_stock');
$hasLowStockThreshold = tableColumnExists($pdo, 'products', 'low_stock_threshold');

if ($hasMinStock) {
    $thresholdExpr = "COALESCE(p.min_stock, 5)";
} elseif ($hasLowStockThreshold) {
    $thresholdExpr = "COALESCE(p.low_stock_threshold, 5)";
} else {
    $thresholdExpr = "5";
}

$params = [];
$productSearchSql = "";

if ($keyword !== '') {
    $productSearchSql = "
        AND (
            p.code LIKE ?
            OR p.name LIKE ?
        )
    ";

    $search = "%{$keyword}%";
    $params[] = $search;
    $params[] = $search;
}

$productAlertSql = "
    SELECT
        p.id,
        p.code,
        p.name,
        {$thresholdExpr} AS min_stock,
        COALESCE(SUM(CASE
            WHEN pl.remain_qty > 0
            THEN pl.remain_qty ELSE 0
        END), 0) AS total_balance,
        COALESCE(SUM(CASE
            WHEN pl.remain_qty > 0
             AND (pl.expiry_date IS NULL OR pl.expiry_date >= CURDATE())
            THEN pl.remain_qty ELSE 0
        END), 0) AS ready_balance,
        COALESCE(SUM(CASE
            WHEN pl.remain_qty > 0
             AND pl.expiry_date IS NOT NULL
             AND pl.expiry_date < CURDATE()
            THEN pl.remain_qty ELSE 0
        END), 0) AS expired_balance,
        COUNT(CASE
            WHEN pl.remain_qty > 0
             AND (pl.expiry_date IS NULL OR pl.expiry_date >= CURDATE())
            THEN 1 ELSE NULL
        END) AS ready_lot_count,
        COUNT(CASE
            WHEN pl.remain_qty > 0
            THEN 1 ELSE NULL
        END) AS lot_with_stock_count
    FROM products p
    LEFT JOIN product_lots pl ON p.id = pl.product_id
    WHERE p.status = 'active'
    {$productSearchSql}
    GROUP BY p.id, p.code, p.name, min_stock
    ORDER BY ready_balance ASC, p.code ASC
";

$productStmt = $pdo->prepare($productAlertSql);
$productStmt->execute($params);
$products = $productStmt->fetchAll(PDO::FETCH_ASSOC);

$lowStockProducts = [];
$noReadyLotProducts = [];

foreach ($products as $p) {
    $readyBalance = (int)$p['ready_balance'];
    $minStock = (int)$p['min_stock'];
    $readyLotCount = (int)$p['ready_lot_count'];

    if ($readyLotCount <= 0) {
        $noReadyLotProducts[] = $p;
    }

    if ($readyBalance <= $minStock) {
        $lowStockProducts[] = $p;
    }
}

$lotParams = [];
$lotSearchSql = "";

if ($keyword !== '') {
    $lotSearchSql = "
        AND (
            p.code LIKE ?
            OR p.name LIKE ?
            OR pl.lot_no LIKE ?
        )
    ";

    $search = "%{$keyword}%";
    $lotParams[] = $search;
    $lotParams[] = $search;
    $lotParams[] = $search;
}

$nearExpiryStmt = $pdo->prepare("
    SELECT
        pl.id AS lot_id,
        pl.product_id,
        pl.lot_no,
        pl.qty,
        pl.remain_qty,
        pl.expiry_date,
        pl.received_date,
        p.code AS product_code,
        p.name AS product_name,
        DATEDIFF(pl.expiry_date, CURDATE()) AS days_left
    FROM product_lots pl
    JOIN products p ON pl.product_id = p.id
    WHERE p.status = 'active'
      AND pl.remain_qty > 0
      AND pl.expiry_date IS NOT NULL
      AND pl.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 180 DAY)
      {$lotSearchSql}
    ORDER BY pl.expiry_date ASC, p.code ASC, pl.id ASC
");
$nearExpiryStmt->execute($lotParams);
$nearExpiryLots = $nearExpiryStmt->fetchAll(PDO::FETCH_ASSOC);

$expiredLots = [];
$urgentExpiryLots = [];
$warningExpiryLots = [];

foreach ($nearExpiryLots as $lot) {
    $daysLeft = (int)$lot['days_left'];

    if ($daysLeft < 0) {
        $expiredLots[] = $lot;
    } elseif ($daysLeft <= 30) {
        $urgentExpiryLots[] = $lot;
    } else {
        $warningExpiryLots[] = $lot;
    }
}

$visibleLowStockProducts = $lowStockProducts;
$visibleNearExpiryLots = $nearExpiryLots;

if ($filter === 'no_ready') {
    $visibleLowStockProducts = $noReadyLotProducts;
    $visibleNearExpiryLots = [];
} elseif ($filter === 'low_stock') {
    $visibleNearExpiryLots = [];
} elseif ($filter === 'expired') {
    $visibleLowStockProducts = [];
    $visibleNearExpiryLots = $expiredLots;
} elseif ($filter === 'urgent_expiry') {
    $visibleLowStockProducts = [];
    $visibleNearExpiryLots = $urgentExpiryLots;
} elseif ($filter === 'near_expiry') {
    $visibleLowStockProducts = [];
    $visibleNearExpiryLots = $warningExpiryLots;
}

$totalCritical = count($noReadyLotProducts) + count($expiredLots);
$totalNeedAction = count($lowStockProducts) + count($nearExpiryLots);

function filterUrl($filter, $keyword) {
    return 'alerts.php?filter=' . urlencode($filter) . '&keyword=' . urlencode($keyword);
}

function activeFilter($current, $target) {
    return $current === $target ? 'active-filter' : '';
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>แจ้งเตือนสต๊อกและวันหมดอายุ</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
* { box-sizing: border-box; }

body {
    background:#f3f4f6;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}

.page-wrap {
    max-width:1320px;
}

.breadcrumb-box {
    color:#6b7280;
    font-size:14px;
    margin-bottom:10px;
}

.breadcrumb-box a {
    color:#2563eb;
    text-decoration:none;
    font-weight:700;
}

.page-header {
    display:flex;
    justify-content:space-between;
    align-items:flex-start;
    gap:16px;
    margin-bottom:18px;
}

.page-title {
    font-size:34px;
    font-weight:900;
    margin:0;
    letter-spacing:-.5px;
}

.page-subtitle {
    color:#6b7280;
    margin-top:6px;
    line-height:1.7;
}

.top-actions {
    display:flex;
    gap:8px;
    flex-wrap:wrap;
    justify-content:flex-end;
}

.btn {
    border-radius:10px;
    font-weight:700;
}

.notice-box {
    background:#eff6ff;
    border:1px solid #bfdbfe;
    color:#1e40af;
    border-radius:16px;
    padding:14px 16px;
    margin-bottom:16px;
    line-height:1.7;
}

.critical-box {
    background:#fef2f2;
    border:1px solid #fecaca;
    color:#991b1b;
    border-radius:16px;
    padding:14px 16px;
    margin-bottom:16px;
    line-height:1.7;
    font-weight:700;
}

.summary-grid {
    display:grid;
    grid-template-columns:repeat(5, 1fr);
    gap:12px;
    margin-bottom:16px;
}

.summary-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:18px;
    padding:16px;
    box-shadow:0 4px 14px rgba(15,23,42,.05);
}

.summary-label {
    color:#6b7280;
    font-size:13px;
    font-weight:800;
    min-height:34px;
}

.summary-value {
    font-size:30px;
    font-weight:900;
    margin-top:4px;
    font-variant-numeric:tabular-nums;
}

.summary-danger .summary-value { color:#dc2626; }
.summary-warning .summary-value { color:#d97706; }
.summary-blue .summary-value { color:#2563eb; }
.summary-green .summary-value { color:#059669; }

.search-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:18px;
    padding:16px;
    box-shadow:0 4px 14px rgba(15,23,42,.05);
    margin-bottom:16px;
}

.search-row {
    display:grid;
    grid-template-columns:1fr auto auto;
    gap:10px;
}

.form-control {
    border-radius:10px;
}

.filter-row {
    display:flex;
    flex-wrap:wrap;
    gap:8px;
    margin-top:12px;
}

.filter-btn {
    display:inline-flex;
    align-items:center;
    gap:6px;
    text-decoration:none;
    background:#f9fafb;
    border:1px solid #e5e7eb;
    color:#374151;
    padding:8px 12px;
    border-radius:999px;
    font-weight:900;
    font-size:14px;
}

.filter-btn:hover {
    background:#eef2ff;
    color:#1d4ed8;
}

.active-filter,
.active-filter:hover {
    background:#2563eb;
    border-color:#2563eb;
    color:#ffffff;
}

.table-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:18px;
    margin-bottom:20px;
    overflow:hidden;
    box-shadow:0 4px 14px rgba(15,23,42,.05);
}

.table-card-header {
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:10px;
    flex-wrap:wrap;
    padding:16px 18px;
    border-bottom:1px solid #e5e7eb;
}

.table-card-title {
    font-size:18px;
    font-weight:900;
}

.table-card-help {
    color:#6b7280;
    font-size:13px;
    margin-top:4px;
}

.table-wrap {
    width:100%;
    overflow:auto;
}

.table-alert {
    width:100%;
    min-width:1050px;
    margin:0;
    border-collapse:collapse;
}

.table-alert thead th {
    background:#111827;
    color:#ffffff;
    padding:12px 10px;
    white-space:nowrap;
    font-size:13px;
}

.table-alert td {
    padding:12px 10px;
    border-bottom:1px solid #eef2f7;
    vertical-align:middle;
    white-space:nowrap;
}

.table-alert tbody tr:hover td {
    background:#f8fafc;
}

.num {
    text-align:right;
    font-variant-numeric:tabular-nums;
}

.status-badge {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    padding:7px 11px;
    border-radius:999px;
    font-size:13px;
    font-weight:900;
}

.status-danger {
    background:#fee2e2;
    color:#991b1b;
}

.status-warning {
    background:#fef3c7;
    color:#92400e;
}

.status-info {
    background:#dbeafe;
    color:#1d4ed8;
}

.status-ok {
    background:#dcfce7;
    color:#166534;
}

.empty-box {
    padding:34px 14px;
    text-align:center;
    color:#6b7280;
    font-weight:700;
}

.action-group {
    display:flex;
    gap:6px;
    flex-wrap:nowrap;
}

@media print {
    .sidebar-modern,
    .top-actions,
    .search-card,
    .btn,
    .breadcrumb-box {
        display:none !important;
    }

    .col-md-10 {
        width:100% !important;
        max-width:100% !important;
        flex:0 0 100% !important;
    }

    body {
        background:#ffffff;
    }

    .table-card,
    .summary-card {
        box-shadow:none;
    }
}

@media (max-width: 992px) {
    .page-header {
        flex-direction:column;
    }

    .top-actions {
        justify-content:flex-start;
    }

    .summary-grid {
        grid-template-columns:repeat(2, 1fr);
    }

    .search-row {
        grid-template-columns:1fr;
    }
}

@media (max-width: 576px) {
    .summary-grid {
        grid-template-columns:1fr;
    }
}

/* ===== ปรับปุ่มบนขวามือให้เล็กลงและอยู่แถวเดียวกัน ===== */
.page-header {
    display: flex !important;
    justify-content: space-between !important;
    align-items: flex-start !important;
    gap: 12px !important;
}

.page-header > div:first-child {
    flex: 1 1 auto !important;
    min-width: 0 !important;
}

.top-actions {
    display: flex !important;
    flex-direction: row !important;
    flex-wrap: nowrap !important;
    align-items: center !important;
    justify-content: flex-end !important;
    gap: 6px !important;
    white-space: nowrap !important;
    flex: 0 0 auto !important;
}

.top-actions .btn {
    min-height: 31px !important;
    padding: 5px 9px !important;
    font-size: 13px !important;
    line-height: 1.2 !important;
    border-radius: 8px !important;
    font-weight: 800 !important;
}

/* จอเล็กมากค่อยให้ปุ่มขึ้นบรรทัดใหม่ เพื่อไม่ให้หน้าแตก */
@media (max-width: 900px) {
    .page-header {
        flex-direction: column !important;
    }

    .top-actions {
        flex-wrap: wrap !important;
        justify-content: flex-start !important;
    }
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
<div class="container page-wrap mt-4 mb-4">

<div class="breadcrumb-box">
    <a href="index.php">ภาพรวมคลังสินค้า</a>
    / แจ้งเตือนสต๊อกและวันหมดอายุ
</div>

<div class="page-header">
    <div>
        <h1 class="page-title">แจ้งเตือนสต๊อกและวันหมดอายุ</h1>
        <div class="page-subtitle">
            หน้านี้รวมรายการที่ควรตรวจสอบก่อน เช่น สินค้าใกล้หมด สินค้าไม่มี LOT พร้อมขาย LOT ใกล้หมดอายุ และ LOT หมดอายุ
        </div>
    </div>

    <div class="top-actions">
        <a class="btn btn-primary" href="lots.php">ดูสต๊อกสินค้า / LOT</a>
        <a class="btn btn-success" href="receive.php">รับสินค้าเข้า</a>
        <button type="button" class="btn btn-outline-secondary" onclick="window.print()">พิมพ์หน้านี้</button>
        <a class="btn btn-outline-secondary" href="index.php">กลับ Dashboard</a>
    </div>
</div>

<div class="notice-box">
    ระบบคำนวณยอดแจ้งเตือนจาก <b>LOT จริง</b> โดยนับเฉพาะ LOT ที่ยังมีคงเหลือ และแยก LOT หมดอายุออกจาก LOT ที่พร้อมขาย
</div>

<?php if ($totalCritical > 0): ?>
    <div class="critical-box">
        มีรายการเร่งด่วน <?= number_format($totalCritical) ?> รายการ: สินค้าไม่มี LOT พร้อมขาย หรือ LOT หมดอายุแล้ว ควรตรวจสอบก่อนขายสินค้า
    </div>
<?php endif; ?>

<div class="summary-grid">
    <div class="summary-card summary-blue">
        <div class="summary-label">รายการที่ควรตรวจสอบทั้งหมด</div>
        <div class="summary-value"><?= number_format($totalNeedAction) ?></div>
    </div>

    <div class="summary-card summary-warning">
        <div class="summary-label">สินค้าใกล้หมด / หมดสต๊อก</div>
        <div class="summary-value"><?= number_format(count($lowStockProducts)) ?></div>
    </div>

    <div class="summary-card summary-danger">
        <div class="summary-label">สินค้าไม่มี LOT พร้อมขาย</div>
        <div class="summary-value"><?= number_format(count($noReadyLotProducts)) ?></div>
    </div>

    <div class="summary-card summary-warning">
        <div class="summary-label">LOT ใกล้หมดอายุ ภายใน 180 วัน</div>
        <div class="summary-value"><?= number_format(count($nearExpiryLots) - count($expiredLots)) ?></div>
    </div>

    <div class="summary-card summary-danger">
        <div class="summary-label">LOT หมดอายุแล้ว</div>
        <div class="summary-value"><?= number_format(count($expiredLots)) ?></div>
    </div>
</div>

<div class="search-card">
    <form method="get">
        <input type="hidden" name="filter" value="<?= e($filter) ?>">

        <div class="search-row">
            <input
                class="form-control"
                type="text"
                name="keyword"
                placeholder="ค้นหารหัสสินค้า / ชื่อสินค้า / LOT"
                value="<?= e($keyword) ?>">

            <button class="btn btn-primary" type="submit">ค้นหา</button>
            <a class="btn btn-outline-secondary" href="alerts.php">ล้างค้นหา</a>
        </div>
    </form>

    <div class="filter-row">
        <a class="filter-btn <?= activeFilter($filter, 'all') ?>" href="<?= filterUrl('all', $keyword) ?>">
            ทั้งหมด <?= number_format($totalNeedAction) ?>
        </a>

        <a class="filter-btn <?= activeFilter($filter, 'low_stock') ?>" href="<?= filterUrl('low_stock', $keyword) ?>">
            สินค้าใกล้หมด <?= number_format(count($lowStockProducts)) ?>
        </a>

        <a class="filter-btn <?= activeFilter($filter, 'no_ready') ?>" href="<?= filterUrl('no_ready', $keyword) ?>">
            ไม่มี LOT พร้อมขาย <?= number_format(count($noReadyLotProducts)) ?>
        </a>

        <a class="filter-btn <?= activeFilter($filter, 'urgent_expiry') ?>" href="<?= filterUrl('urgent_expiry', $keyword) ?>">
            หมดอายุใน 30 วัน <?= number_format(count($urgentExpiryLots)) ?>
        </a>

        <a class="filter-btn <?= activeFilter($filter, 'near_expiry') ?>" href="<?= filterUrl('near_expiry', $keyword) ?>">
            ใกล้หมดอายุ 31-180 วัน <?= number_format(count($warningExpiryLots)) ?>
        </a>

        <a class="filter-btn <?= activeFilter($filter, 'expired') ?>" href="<?= filterUrl('expired', $keyword) ?>">
            หมดอายุแล้ว <?= number_format(count($expiredLots)) ?>
        </a>
    </div>
</div>

<?php if ($filter === 'all' || $filter === 'low_stock' || $filter === 'no_ready'): ?>
<div class="table-card">
    <div class="table-card-header">
        <div>
            <div class="table-card-title">สินค้าใกล้หมด / ไม่มี LOT พร้อมขาย</div>
            <div class="table-card-help">
                คงเหลือพร้อมขาย = LOT ที่ยังมีจำนวนคงเหลือ และยังไม่หมดอายุ
            </div>
        </div>
    </div>

    <div class="table-wrap">
        <table class="table-alert">
            <thead>
            <tr>
                <th>รหัสสินค้า</th>
                <th>ชื่อสินค้า</th>
                <th class="text-end">คงเหลือพร้อมขาย</th>
                <th class="text-end">คงเหลือรวมทุก LOT</th>
                <th class="text-end">ขั้นต่ำ</th>
                <th class="text-end">LOT พร้อมขาย</th>
                <th>สถานะ</th>
                <th>จัดการ</th>
            </tr>
            </thead>

            <tbody>
            <?php if (count($visibleLowStockProducts) > 0): ?>
                <?php foreach($visibleLowStockProducts as $p): ?>
                    <?php
                        $readyBalance = (int)$p['ready_balance'];
                        $totalBalance = (int)$p['total_balance'];
                        $readyLotCount = (int)$p['ready_lot_count'];
                        $minStock = (int)$p['min_stock'];

                        $statusText = 'ใกล้หมด';
                        $statusClass = 'status-warning';

                        if ($readyLotCount <= 0) {
                            $statusText = 'ไม่มี LOT พร้อมขาย';
                            $statusClass = 'status-danger';
                        } elseif ($readyBalance <= 0) {
                            $statusText = 'หมดสต๊อก';
                            $statusClass = 'status-danger';
                        }
                    ?>
                    <tr>
                        <td><strong><?= e($p['code']) ?></strong></td>
                        <td><?= e($p['name']) ?></td>
                        <td class="num"><strong><?= number_format($readyBalance, 0) ?></strong></td>
                        <td class="num"><?= number_format($totalBalance, 0) ?></td>
                        <td class="num"><?= number_format($minStock, 0) ?></td>
                        <td class="num"><?= number_format($readyLotCount, 0) ?></td>
                        <td>
                            <span class="status-badge <?= $statusClass ?>">
                                <?= e($statusText) ?>
                            </span>
                        </td>
                        <td>
                            <div class="action-group">
                                <a class="btn btn-primary btn-sm" href="stock_card.php?product_id=<?= e($p['id']) ?>">
                                    Stock Card
                                </a>
                                <a class="btn btn-success btn-sm" href="add_stock_in.php?product_id=<?= e($p['id']) ?>">
                                    รับเข้า
                                </a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="8">
                        <div class="empty-box">
                            ไม่มีสินค้าใกล้หมด หรือไม่มี LOT พร้อมขายในเงื่อนไขนี้
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php if ($filter === 'all' || $filter === 'expired' || $filter === 'urgent_expiry' || $filter === 'near_expiry'): ?>
<div class="table-card">
    <div class="table-card-header">
        <div>
            <div class="table-card-title">LOT ใกล้หมดอายุ / หมดอายุ</div>
            <div class="table-card-help">
                แสดง LOT ที่มีคงเหลือและมีวันหมดอายุภายใน 180 วัน รวมถึง LOT ที่หมดอายุแล้ว
            </div>
        </div>
    </div>

    <div class="table-wrap">
        <table class="table-alert">
            <thead>
            <tr>
                <th>รหัสสินค้า</th>
                <th>สินค้า</th>
                <th>LOT</th>
                <th class="text-end">คงเหลือ</th>
                <th>วันที่รับเข้า</th>
                <th>วันหมดอายุ</th>
                <th>เหลืออีก</th>
                <th>สถานะ</th>
                <th>จัดการ</th>
            </tr>
            </thead>

            <tbody>
            <?php if (count($visibleNearExpiryLots) > 0): ?>
                <?php foreach($visibleNearExpiryLots as $lot): ?>
                    <?php
                        $daysLeft = (int)$lot['days_left'];
                        $statusText = 'ใกล้หมดอายุ';
                        $statusClass = 'status-warning';
                        $daysText = number_format($daysLeft) . ' วัน';

                        if ($daysLeft < 0) {
                            $statusText = 'หมดอายุ';
                            $statusClass = 'status-danger';
                            $daysText = 'หมดอายุแล้ว ' . number_format(abs($daysLeft)) . ' วัน';
                        } elseif ($daysLeft <= 30) {
                            $statusText = 'เร่งระบาย / ตรวจสอบ';
                            $statusClass = 'status-danger';
                        }
                    ?>
                    <tr>
                        <td><strong><?= e($lot['product_code']) ?></strong></td>
                        <td><?= e($lot['product_name']) ?></td>
                        <td><strong><?= e($lot['lot_no']) ?></strong></td>
                        <td class="num"><strong><?= number_format($lot['remain_qty'], 0) ?></strong></td>
                        <td><?= thaiDate($lot['received_date']) ?></td>
                        <td><?= thaiDate($lot['expiry_date']) ?></td>
                        <td><?= e($daysText) ?></td>
                        <td>
                            <span class="status-badge <?= $statusClass ?>">
                                <?= e($statusText) ?>
                            </span>
                        </td>
                        <td>
                            <div class="action-group">
                                <a class="btn btn-primary btn-sm" href="stock_card.php?product_id=<?= e($lot['product_id']) ?>">
                                    Stock Card
                                </a>
                                <a class="btn btn-warning btn-sm" href="edit_lot.php?id=<?= e($lot['lot_id']) ?>">
                                    แก้ LOT
                                </a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="9">
                        <div class="empty-box">
                            ไม่มี LOT ใกล้หมดอายุ หรือหมดอายุในเงื่อนไขนี้
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

</div>
</div>

</div>
</div>

</body>
</html>
