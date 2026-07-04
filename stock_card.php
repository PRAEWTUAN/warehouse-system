<?php
require_once "auth.php";
require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

$role = $_SESSION['role'] ?? '';
$canViewCostProfit = in_array($role, ['admin', 'manager'], true);

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function columnExists(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;

    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
        $stmt->execute([$column]);
        $cache[$key] = (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $cache[$key] = false;
    }

    return $cache[$key];
}

function tableExists(PDO $pdo, string $table): bool {
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$table]);
        return (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

function thaiDate($date) {
    if (!$date || $date == '0000-00-00') return '-';

    $timestamp = strtotime($date);
    if (!$timestamp) return '-';

    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543);
}

function thaiDateTimeNow() {
    return date('d/m/') . (date('Y') + 543) . ' เวลา ' . date('H:i:s') . ' น.';
}

function lotAge($date) {
    if (!$date || $date == '0000-00-00') return '-';

    $timestamp = strtotime($date);
    if (!$timestamp) return '-';

    $days = floor((strtotime(date('Y-m-d')) - $timestamp) / 86400);
    if ($days < 0) return '-';

    return number_format($days) . " วัน";
}

function getMovementLabel($row) {
    $type = strtoupper(trim($row['movement_type'] ?? ''));
    $inQty = (int)($row['in_qty'] ?? 0);
    $outQty = (int)($row['out_qty'] ?? 0);

    if ($type == 'OPENING') return 'ยอดยกมา';
    if ($type == 'IN' || $inQty > 0) return 'รับเข้า';
    if ($type == 'OUT' || $outQty > 0) return 'จ่ายออก';
    if ($type == 'ADJUST') return 'ปรับสต๊อก';

    return 'ปรับสต๊อก';
}

function getMovementBadgeClass($label) {
    if ($label == 'ยอดยกมา') return 'badge-opening';
    if ($label == 'รับเข้า') return 'badge-in';
    if ($label == 'จ่ายออก') return 'badge-out';
    return 'badge-adjust';
}

$product_id = (int)($_GET['product_id'] ?? 0);
$selectedLotNo = trim($_GET['lot_no'] ?? '');

if ($product_id <= 0) {
    header("Location: index.php");
    exit;
}

$productStmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
$productStmt->execute([$product_id]);
$product = $productStmt->fetch(PDO::FETCH_ASSOC);

if (!$product) {
    header("Location: index.php");
    exit;
}

$hasStockMovements = tableExists($pdo, 'stock_movements');
$hasLotBarcode = columnExists($pdo, 'product_lots', 'lot_barcode');
$hasLotSalePrice = columnExists($pdo, 'product_lots', 'sale_price');
$hasLotNote = columnExists($pdo, 'product_lots', 'note');

$movements = [];

if ($hasStockMovements) {
    $movementsStmt = $pdo->prepare("
        SELECT *
        FROM stock_movements
        WHERE product_id = ?
        ORDER BY movement_date ASC, id ASC
    ");
    $movementsStmt->execute([$product_id]);
    $movements = $movementsStmt->fetchAll(PDO::FETCH_ASSOC);
}

$lotSelectParts = [
    "pl.id",
    "pl.product_id",
    "pl.lot_no",
    $hasLotBarcode ? "pl.lot_barcode" : "NULL AS lot_barcode",
    "pl.cost_price",
    $hasLotSalePrice ? "pl.sale_price" : "0 AS sale_price",
    "pl.qty",
    "pl.remain_qty",
    "pl.received_date",
    "pl.expiry_date",
    $hasLotNote ? "pl.note" : "NULL AS note"
];

$lotsStmt = $pdo->prepare("
    SELECT " . implode(", ", $lotSelectParts) . "
    FROM product_lots pl
    WHERE pl.product_id = ?
    ORDER BY pl.received_date ASC, pl.id ASC
");
$lotsStmt->execute([$product_id]);
$lots = $lotsStmt->fetchAll(PDO::FETCH_ASSOC);

$openingQty = 0;
$stockInQty = 0;
$totalOut = 0;
$hasOpening = false;
$movementBalance = 0;

foreach ($movements as $m) {
    $inQty = (int)($m['in_qty'] ?? 0);
    $outQty = (int)($m['out_qty'] ?? 0);

    if (($m['movement_type'] ?? '') == 'OPENING') {
        $hasOpening = true;
        $openingQty += $inQty;
    } elseif ($inQty > 0) {
        $stockInQty += $inQty;
    }

    $totalOut += $outQty;
    $movementBalance += $inQty - $outQty;
}

/*
    รวมยอดรับเข้าจากประวัติการเคลื่อนไหว
    ต้องประกาศตัวแปรนี้ก่อนนำไปใช้ในแถว "รวมทั้งหมด"
*/
$totalIn = $openingQty + $stockInQty;

/*
    ใช้ LOT เป็นแหล่งข้อมูลหลักของยอดคงเหลือ เพื่อป้องกัน Dashboard / Stock Card / FIFO เพี้ยน
*/
$lotBalance = 0;
$stockValue = 0;
$saleValueRemain = 0;
$availableLotCount = 0;
$emptyLotCount = 0;
$warningLotCount = 0;
$expiredLotCount = 0;
$totalLotCount = count($lots);
$today = date('Y-m-d');
$warningDate = date('Y-m-d', strtotime('+6 months'));

foreach ($lots as $lot) {
    $remainQty = (int)($lot['remain_qty'] ?? 0);
    $costPrice = (float)($lot['cost_price'] ?? 0);
    $salePrice = (float)($lot['sale_price'] ?? 0);

    $lotBalance += $remainQty;
    $stockValue += $remainQty * $costPrice;
    $saleValueRemain += $remainQty * $salePrice;

    $isExpired = !empty($lot['expiry_date']) && $lot['expiry_date'] < $today;
    $isWarning = !empty($lot['expiry_date']) && $lot['expiry_date'] >= $today && $lot['expiry_date'] <= $warningDate;

    if ($remainQty <= 0) {
        $emptyLotCount++;
    } elseif ($isExpired) {
        $expiredLotCount++;
    } elseif ($isWarning) {
        $warningLotCount++;
        $availableLotCount++;
    } else {
        $availableLotCount++;
    }
}

$currentBalance = $lotBalance;
$balanceDiff = $currentBalance - $movementBalance;

$lotNos = array_values(array_unique(array_filter(array_map(function($lot) {
    return $lot['lot_no'] ?? '';
}, $lots))));

$movementTableColspan = 7;
$lotTableColspan = $canViewCostProfit ? 13 : 10;
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>Stock Card / สต๊อกสินค้า LOT</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background: #f3f4f6;
    color: #111827;
    font-family: "Segoe UI", Tahoma, sans-serif;
    font-size: 14px;
}

.main { padding: 28px; }
.page-wrap { max-width: 1260px; margin: auto; }

.breadcrumb-soft {
    color: #6b7280;
    font-size: 13px;
    margin-bottom: 10px;
}
.breadcrumb-soft a {
    color: #2563eb;
    text-decoration: none;
    font-weight: 700;
}

.hero {
    background: linear-gradient(135deg, #111827, #1e293b);
    color: #ffffff;
    border-radius: 18px;
    padding: 24px 28px;
    margin-bottom: 18px;
    box-shadow: 0 12px 28px rgba(15, 23, 42, .18);
}
.hero h1 {
    font-size: 26px;
    font-weight: 800;
    margin: 0 0 8px;
}
.hero .meta { color: #d1d5db; line-height: 1.7; }
.hero .code-pill {
    display:inline-flex;
    align-items:center;
    gap:6px;
    background:rgba(255,255,255,.12);
    border:1px solid rgba(255,255,255,.16);
    color:#fff;
    border-radius:999px;
    padding:5px 10px;
    font-size:13px;
    font-weight:800;
}

.notice {
    background: #fff7ed;
    border: 1px solid #fed7aa;
    color: #9a3412;
    border-radius: 14px;
    padding: 14px 16px;
    margin-bottom: 18px;
    line-height: 1.7;
}
.notice.info {
    background: #eff6ff;
    border-color: #bfdbfe;
    color: #1e40af;
}
.notice.danger {
    background:#fef2f2;
    border-color:#fecaca;
    color:#991b1b;
}

.summary-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 14px;
    margin-bottom: 20px;
}
.summary-card {
    background: #ffffff;
    border: 1px solid #e5e7eb;
    border-radius: 16px;
    padding: 18px;
    box-shadow: 0 8px 22px rgba(15, 23, 42, .06);
}
.summary-card .label { color: #6b7280; font-size: 13px; margin-bottom: 8px; font-weight:800; }
.summary-card .value { font-size: 28px; font-weight: 800; line-height:1.15; }
.summary-card .hint { color:#6b7280; font-size:12px; margin-top:6px; }
.blue { color: #2563eb; }
.green { color: #059669; }
.red { color: #dc2626; }
.orange { color:#d97706; }
.dark { color: #111827; }

.action-bar {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 18px;
}
.btn { border-radius: 10px; font-weight: 700; padding: 9px 15px; }

.filter-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:16px;
    padding:16px;
    margin-bottom:18px;
    box-shadow:0 8px 22px rgba(15,23,42,.05);
}
.filter-card label {
    font-weight:800;
    color:#374151;
    margin-bottom:6px;
    font-size:13px;
}

.panel {
    background: #ffffff;
    border: 1px solid #e5e7eb;
    border-radius: 18px;
    margin-bottom: 22px;
    overflow: hidden;
    box-shadow: 0 8px 22px rgba(15, 23, 42, .06);
}
.panel-header {
    padding: 15px 18px;
    font-size: 16px;
    font-weight: 800;
    border-bottom: 1px solid #e5e7eb;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:12px;
}
.panel-subtitle {
    padding: 0 18px 14px;
    color:#6b7280;
    font-size:13px;
    border-bottom: 1px solid #e5e7eb;
}

.table-wrap {
    margin: 14px;
    padding: 0;
    max-height: 450px;
    overflow-x: auto;
    overflow-y: auto;
    border: 1px solid #e5e7eb;
    border-radius: 14px;
}
.table-wrap table {
    width: 100%;
    min-width: 1160px;
    border-collapse: collapse;
}
.table-wrap th, .table-wrap td { white-space: nowrap; }
.table-wrap thead th {
    position: sticky;
    top: 0;
    z-index: 5;
    background: #111827;
    color: #ffffff;
    padding: 12px 10px;
    font-size: 13px;
    white-space: nowrap;
}
.total-row td {
    position: sticky;
    bottom: 0;
    z-index: 4;
    background: #e5e7eb !important;
    font-weight: 800;
}
tbody td {
    padding: 12px 10px;
    border-bottom: 1px solid #e5e7eb;
    vertical-align: middle;
    background: #ffffff;
}
tbody tr:hover td { background: #f9fafb; }
.num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
.center { text-align: center; }
.balance { background: #fff1e6 !important; font-weight: 800; }
.muted { color:#6b7280; }

.badge-soft {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 999px;
    font-weight: 800;
    font-size: 12px;
}
.badge-opening { background: #dbeafe; color: #1d4ed8; }
.badge-in { background: #dcfce7; color: #15803d; }
.badge-out { background: #fee2e2; color: #b91c1c; }
.badge-adjust { background: #fef3c7; color: #92400e; }
.lot-badge { background: #eef2ff; color: #3730a3; }
.status-good { color: #16a34a; font-weight: 800; }
.status-warning { color: #d97706; font-weight: 800; }
.status-expired { color: #dc2626; font-weight: 800; }
.status-empty { color:#6b7280; font-weight:800; }

.empty-state {
    padding: 38px 16px !important;
    color:#6b7280;
    text-align:center;
    line-height:1.8;
}

.table-wrap::-webkit-scrollbar { width: 10px; height: 10px; }
.table-wrap::-webkit-scrollbar-track { background: #f1f5f9; border-radius: 999px; }
.table-wrap::-webkit-scrollbar-thumb { background: #94a3b8; border-radius: 999px; }
.table-wrap::-webkit-scrollbar-thumb:hover { background: #64748b; }

@media print {
    /* ซ่อนเฉพาะเมนูซ้ายและตัวกรอง แต่ไม่ซ่อนปุ่มพิมพ์/ปุ่มด้านบน */
    .sidebar-modern,
    .filter-card,
    .no-print:not(.keep-print) {
        display:none !important;
    }

    .col-md-2 { display:none !important; }
    .col-md-10 { width:100% !important; max-width:100% !important; flex:0 0 100% !important; }

    body { background:#fff; }
    .main { padding:0; }
    .hero { color:#111827; background:#fff; border:1px solid #d1d5db; box-shadow:none; }
    .hero .meta, .hero .code-pill { color:#111827; }
    .panel, .summary-card, .notice { box-shadow:none; }
    .table-wrap { max-height:none; overflow:visible; }
    .table-wrap table { min-width:100%; font-size:12px; }

    /* ให้แถบปุ่มยังเห็นตอน Print Preview */
    .action-bar.keep-print {
        display:flex !important;
        gap:8px !important;
        margin-bottom:12px !important;
    }

    .action-bar.keep-print .btn {
        display:inline-block !important;
        border:1px solid #111827 !important;
        color:#111827 !important;
        background:#ffffff !important;
        box-shadow:none !important;
        padding:6px 10px !important;
        font-size:12px !important;
    }
}

@media (max-width: 1000px) {
    .summary-grid { grid-template-columns: repeat(2, 1fr); }
    .main { padding: 18px; }
    .table-wrap { max-height: 360px; }
}
@media (max-width: 576px) {
    .summary-grid { grid-template-columns: 1fr; }
}
</style>

<style>
/* ปรับแบบปลอดภัย: ไม่เปลี่ยนโครงสร้างหน้าเดิมมาก แค่ลดความรกในตาราง LOT */
#lotTable {
    min-width: 760px !important;
}

#lotTable th,
#lotTable td {
    padding: 10px 8px !important;
    font-size: 14px;
}

/* ซ่อนคอลัมน์รองที่ทำให้ต้องเลื่อนเยอะ */
#lotTable th:nth-child(2),
#lotTable td:nth-child(2),
#lotTable th:nth-child(3),
#lotTable td:nth-child(3),
#lotTable th:nth-child(4),
#lotTable td:nth-child(4),
#lotTable th:nth-child(6),
#lotTable td:nth-child(6),
#lotTable th:nth-child(8),
#lotTable td:nth-child(8),
#lotTable th:nth-child(10),
#lotTable td:nth-child(10) {
    display: none;
}

#lotTable th:nth-child(1)::after {
    content: " / บาร์โค้ด";
    font-weight: 700;
    opacity: .85;
}

.lot-badge {
    font-size: 14px !important;
    padding: 6px 10px !important;
}

.btn {
    border-radius: 9px !important;
    font-weight: 800 !important;
}

.table-wrap {
    overflow-x: auto;
    max-height: none !important;
}

/* ลดขนาดกล่องด้านบนเล็กน้อย แต่ยังหน้าตาเดิม */
.summary-grid {
    gap: 10px !important;
    margin-bottom: 14px !important;
}

.summary-card {
    padding: 14px !important;
}

.summary-card .value {
    font-size: 24px !important;
}

.action-bar .btn {
    min-height: 38px;
    padding: 7px 12px;
}

/* มือถือให้ยังอ่านง่าย */
@media (max-width: 768px) {
    #lotTable {
        min-width: 620px !important;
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

<div class="col-md-10 main">
<div class="page-wrap">

<div class="breadcrumb-soft no-print">
    <a href="index.php">ภาพรวมคลังสินค้า</a> &gt; สต๊อกสินค้า / LOT &gt; <?= h($product['name']) ?>
</div>

<div class="hero">
    <h1>Stock Card / สต๊อกสินค้า LOT</h1>
    <div class="meta">
        สินค้า: <b><?= h($product['name']) ?></b><br>
        <span class="code-pill">รหัสสินค้า: <?= h($product['code']) ?></span><br>
        <span id="liveDateTime">วันที่: <?= h(thaiDateTimeNow()) ?></span>
    </div>
</div>

<div class="notice info">
    <b>หน้านี้ใช้ดูอะไร?</b><br>
    ใช้ตรวจสอบการเคลื่อนไหวของสินค้าแต่ละตัว เช่น รับเข้า จ่ายออก ขายออก และยอดคงเหลือ โดยยอดคงเหลือหลักอ้างอิงจาก <b>LOT จริง</b> หน้านี้เน้นดูข้อมูล ไม่ใช้เพิ่มยอดยกมาหรือรับสินค้าเข้า
    <?php if (!$canViewCostProfit): ?>
        <br>สิทธิ์นี้ไม่แสดงต้นทุน มูลค่าทุน และราคาขาย LOT
    <?php endif; ?>
</div>

<?php if ($hasStockMovements && $balanceDiff != 0): ?>
<div class="notice danger">
    <b>แจ้งเตือน:</b> ยอดคงเหลือจากประวัติการเคลื่อนไหวไม่ตรงกับยอดคงเหลือใน LOT จริง<br>
    ยอดจาก LOT จริง: <?= number_format($currentBalance, 0) ?> | ยอดจากประวัติ: <?= number_format((float)($movementBalance ?? 0), 0) ?> | ส่วนต่าง: <?= number_format($balanceDiff, 0) ?><br>
    แนะนำให้ตรวจสอบรายการขาย/รับเข้า/ปรับสต๊อกล่าสุด เพื่อป้องกันยอดเพี้ยน
</div>
<?php endif; ?>

<?php if (!$hasStockMovements): ?>
<div class="notice danger">
    <b>ไม่พบตาราง stock_movements:</b> หน้านี้ยังแสดง LOT ได้ตามปกติ แต่รายการเคลื่อนไหวจะว่าง
</div>
<?php endif; ?>

<?php if (isset($_GET['delete_blocked'])): ?>
    <div class="alert alert-danger">
        ไม่สามารถลบรายการเคลื่อนไหวได้ เพราะอาจทำให้ LOT / FIFO / กำไร เพี้ยน
    </div>
<?php endif; ?>

<?php if (isset($_GET['lot_updated'])): ?>
    <div class="alert alert-success">
        แก้ไขข้อมูล LOT เรียบร้อยแล้ว
    </div>
<?php endif; ?>

<div class="summary-grid">
    <div class="summary-card">
        <div class="label">ยอดยกมา</div>
        <div class="value blue"><?= number_format($openingQty, 0) ?></div>
        <div class="hint">ของเดิมก่อนเริ่มใช้ระบบ</div>
    </div>

    <div class="summary-card">
        <div class="label">รับเข้าเพิ่ม</div>
        <div class="value green"><?= number_format($stockInQty, 0) ?></div>
        <div class="hint">รับเข้าใหม่หลังเริ่มใช้ระบบ</div>
    </div>

    <div class="summary-card">
        <div class="label">จ่ายออกทั้งหมด</div>
        <div class="value red"><?= number_format((float)($totalOut ?? 0), 0) ?></div>
        <div class="hint">ขายออก / เบิกออก / ปรับลด</div>
    </div>

    <div class="summary-card">
        <div class="label">คงเหลือในคลัง</div>
        <div class="value dark"><?= number_format($currentBalance, 0) ?></div>
        <div class="hint">คำนวณจาก LOT จริง</div>
    </div>
</div>

<div class="summary-grid">
    <?php if ($canViewCostProfit): ?>
        <div class="summary-card">
            <div class="label">มูลค่าทุนคงเหลือ</div>
            <div class="value dark"><?= number_format($stockValue, 2) ?></div>
            <div class="hint">คงเหลือ LOT × ต้นทุน</div>
        </div>

        <div class="summary-card">
            <div class="label">มูลค่าขายคงเหลือ</div>
            <div class="value green"><?= number_format($saleValueRemain, 2) ?></div>
            <div class="hint">คงเหลือ LOT × ราคาขาย LOT</div>
        </div>
    <?php else: ?>
        <div class="summary-card">
            <div class="label">จำนวน LOT ทั้งหมด</div>
            <div class="value blue"><?= number_format($totalLotCount, 0) ?></div>
            <div class="hint">รวมทุก LOT ของสินค้านี้</div>
        </div>

        <div class="summary-card">
            <div class="label">LOT พร้อมขาย</div>
            <div class="value green"><?= number_format($availableLotCount, 0) ?></div>
            <div class="hint">ยังมีคงเหลือและไม่หมดอายุ</div>
        </div>
    <?php endif; ?>

    <div class="summary-card">
        <div class="label">จำนวน LOT ทั้งหมด</div>
        <div class="value blue"><?= number_format($totalLotCount, 0) ?></div>
        <div class="hint">รวมทุก LOT ของสินค้านี้</div>
    </div>

    <div class="summary-card">
        <div class="label">LOT ใกล้หมดอายุ / หมดอายุ</div>
        <div class="value orange"><?= number_format($warningLotCount, 0) ?> / <span class="red"><?= number_format($expiredLotCount, 0) ?></span></div>
        <div class="hint">ใกล้หมดอายุภายใน 6 เดือน</div>
    </div>
</div>

<div class="action-bar keep-print">
    <a class="btn btn-secondary" href="index.php">กลับคลัง</a>

    <?php if (!$hasOpening && file_exists("add_opening_balance.php")): ?>
        <a class="btn btn-outline-primary" href="add_opening_balance.php?product_id=<?= h($product_id) ?>">
            เพิ่มยอดยกมา
        </a>
    <?php endif; ?>

    <?php if (file_exists("receive.php")): ?>
        <a class="btn btn-success" href="receive.php?product_id=<?= h($product_id) ?>">รับสินค้าเข้า / เพิ่ม LOT</a>
    <?php elseif (file_exists("add_stock_in.php")): ?>
        <a class="btn btn-success" href="add_stock_in.php?product_id=<?= h($product_id) ?>">รับสินค้าเข้า</a>
    <?php endif; ?>

    <?php if (file_exists("add_stock_out.php")): ?>
        <a class="btn btn-danger" href="add_stock_out.php?product_id=<?= h($product_id) ?>">ตัดสต๊อก</a>
    <?php endif; ?>

    <?php if (file_exists("adjust_stock.php")): ?>
        <a class="btn btn-warning" href="adjust_stock.php?product_id=<?= h($product_id) ?>">ปรับสต๊อก</a>
    <?php endif; ?>

    <button type="button" class="btn btn-outline-dark" onclick="window.print()">พิมพ์หน้านี้</button>
    <button type="button" class="btn btn-outline-success" onclick="exportVisibleTableToExcel('movementTable', 'stock_card_<?= h($product['code']) ?>')">Export</button>
</div>

<div class="filter-card no-print">
    <div class="row g-3 align-items-end">
        <div class="col-md-3">
            <label>ค้นหา</label>
            <input type="text" id="filterKeyword" class="form-control" placeholder="ค้นหารายการ / หมายเหตุ / LOT">
        </div>
        <div class="col-md-2">
            <label>วันที่เริ่มต้น</label>
            <input type="date" id="filterDateFrom" class="form-control">
        </div>
        <div class="col-md-2">
            <label>วันที่สิ้นสุด</label>
            <input type="date" id="filterDateTo" class="form-control">
        </div>
        <div class="col-md-2">
            <label>ประเภท</label>
            <select id="filterType" class="form-select">
                <option value="">ทั้งหมด</option>
                <option value="ยอดยกมา">ยอดยกมา</option>
                <option value="รับเข้า">รับเข้า</option>
                <option value="จ่ายออก">จ่ายออก</option>
                <option value="ปรับสต๊อก">ปรับสต๊อก</option>
            </select>
        </div>
        <div class="col-md-2">
            <label>LOT</label>
            <select id="filterLot" class="form-select">
                <option value="">ทุก LOT</option>
                <?php foreach ($lotNos as $lotNo): ?>
                    <option value="<?= h($lotNo) ?>" <?= $selectedLotNo === $lotNo ? 'selected' : '' ?>><?= h($lotNo) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-1 d-grid">
            <button type="button" class="btn btn-outline-secondary" onclick="resetFilters()">ล้าง</button>
        </div>
    </div>
    <div class="text-muted mt-2" style="font-size:13px;">
        ใช้ตัวกรองเพื่อดูเฉพาะวันที่ ประเภทการเคลื่อนไหว หรือ LOT ที่ต้องการตรวจสอบ
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <span>รายการเคลื่อนไหวสินค้า</span>
        <span class="muted no-print" style="font-size:13px;">คงเหลือหลังทำรายการ = ยอดสะสมตามประวัติ</span>
    </div>
    <div class="panel-subtitle">
        รายการนี้ช่วยดูว่าสินค้าเข้าหรือออกเมื่อไหร่ และเหลือเท่าไหร่หลังทำรายการแต่ละครั้ง
    </div>

    <div class="table-wrap">
        <table id="movementTable">
            <thead>
                <tr>
                    <th class="center">วันที่</th>
                    <th class="center">ประเภท</th>
                    <th>รายการ</th>
                    <th class="center">รับเข้า</th>
                    <th class="center">จ่ายออก</th>
                    <th class="center">คงเหลือหลังทำรายการ</th>
                    <th>หมายเหตุ</th>
                </tr>
            </thead>

            <tbody>
            <?php $runningBalance = 0; ?>

            <?php if(count($movements) > 0): ?>
                <?php foreach($movements as $row): ?>
                    <?php
                        $runningBalance += (int)($row['in_qty'] ?? 0) - (int)($row['out_qty'] ?? 0);
                        $movementLabel = getMovementLabel($row);
                        $badgeClass = getMovementBadgeClass($movementLabel);
                        $description = $row['description'] ?? '';

                        if (($row['movement_type'] ?? '') == 'OPENING') {
                            $description = "ยอดตั้งต้นก่อนเริ่มใช้ระบบ";
                        }

                        $noteText = $row['note'] ?? '';
                        $lotMatchText = '';

                        foreach ($lotNos as $lotNo) {
                            if ($lotNo !== '' && (stripos($noteText, $lotNo) !== false || stripos($description, $lotNo) !== false)) {
                                $lotMatchText .= ' ' . $lotNo;
                            }
                        }
                    ?>

                    <tr class="movement-row"
                        data-search="<?= h($movementLabel . ' ' . $description . ' ' . $noteText . ' ' . $lotMatchText) ?>"
                        data-date="<?= h($row['movement_date'] ?? '') ?>"
                        data-type="<?= h($movementLabel) ?>"
                        data-lot="<?= h(trim($lotMatchText)) ?>">
                        <td class="center"><?= thaiDate($row['movement_date'] ?? '') ?></td>
                        <td class="center"><span class="badge-soft <?= h($badgeClass) ?>"><?= h($movementLabel) ?></span></td>
                        <td><?= h($description) ?></td>
                        <td class="num"><?= (int)($row['in_qty'] ?? 0) > 0 ? number_format((int)$row['in_qty'], 0) : '-' ?></td>
                        <td class="num"><?= (int)($row['out_qty'] ?? 0) > 0 ? number_format((int)$row['out_qty'], 0) : '-' ?></td>
                        <td class="num balance"><?= number_format($runningBalance, 0) ?></td>
                        <td><?= h($noteText ?: '-') ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="<?= $movementTableColspan ?>" class="empty-state">
                        ยังไม่มีรายการเคลื่อนไหวสินค้า<br>
                        ระบบยังสามารถอ้างอิงยอดคงเหลือจาก LOT จริงได้ตามปกติ
                    </td>
                </tr>
            <?php endif; ?>

            <tr class="total-row summary-total-row">
                <td colspan="3" class="center">รวมทั้งหมด</td>
                <td class="num"><?= number_format((float)($totalIn ?? 0), 0) ?></td>
                <td class="num"><?= number_format((float)($totalOut ?? 0), 0) ?></td>
                <td class="num balance"><?= number_format((float)($movementBalance ?? 0), 0) ?></td>
                <td></td>
            </tr>
            </tbody>
        </table>
    </div>
</div>

<div class="panel">
    <div class="panel-header">
        <span>รายละเอียด LOT สินค้า</span>
        <span class="muted no-print" style="font-size:13px;">LOT = รอบรับสินค้า / ชุดสินค้า</span>
    </div>
    <div class="panel-subtitle">
        แสดงข้อมูล LOT แบบย่อให้อ่านง่าย หากต้องการดูข้อมูลเต็มให้กดปุ่มดู
    </div>

    <div class="table-wrap">
        <table id="lotTable">
            <thead>
                <tr>
                    <th class="center">LOT</th>
                    <th class="center">บาร์โค้ด LOT</th>
                    <th class="center">วันที่รับเข้า</th>
                    <th class="center">อายุ LOT</th>
                    <th class="center">วันหมดอายุ</th>
                    <?php if ($canViewCostProfit): ?>
                        <th class="center">ต้นทุน/ชิ้น</th>
                        <th class="center">ราคาขาย/ชิ้น</th>
                    <?php endif; ?>
                    <th class="center">รับเข้า</th>
                    <th class="center">ขายแล้ว</th>
                    <th class="center">คงเหลือ</th>
                    <?php if ($canViewCostProfit): ?>
                        <th class="center">มูลค่าทุนคงเหลือ</th>
                    <?php endif; ?>
                    <th class="center">สถานะ</th>
                    <th class="center no-print">จัดการ</th>
                </tr>
            </thead>

            <tbody>
            <?php if(count($lots) > 0): ?>
                <?php foreach($lots as $lot): ?>
                    <?php
                        $statusText = "พร้อมขาย";
                        $statusClass = "status-good";
                        $remainQty = (int)($lot['remain_qty'] ?? 0);
                        $qty = (int)($lot['qty'] ?? 0);
                        $soldQty = max(0, $qty - $remainQty);
                        $costPrice = (float)($lot['cost_price'] ?? 0);
                        $salePrice = (float)($lot['sale_price'] ?? 0);
                        $lotValue = $remainQty * $costPrice;

                        if (!empty($lot['expiry_date'])) {
                            if ($lot['expiry_date'] < $today) {
                                $statusText = "หมดอายุ";
                                $statusClass = "status-expired";
                            } elseif ($lot['expiry_date'] <= $warningDate) {
                                $statusText = "ใกล้หมดอายุ";
                                $statusClass = "status-warning";
                            }
                        }

                        if ($remainQty <= 0) {
                            $statusText = "หมด LOT";
                            $statusClass = "status-empty";
                        }

                        $lotBarcode = $lot['lot_barcode'] ?? '';
                    ?>

                    <tr class="lot-row"
                        data-lot="<?= h($lot['lot_no'] ?? '') ?>"
                        data-search="<?= h(($lot['lot_no'] ?? '') . ' ' . $lotBarcode . ' ' . $statusText) ?>">
                        <td class="center">
                            <span class="badge-soft lot-badge"><?= h($lot['lot_no'] ?? '') ?></span>
                        </td>
                        <td class="center"><?= h($lotBarcode ?: '-') ?></td>
                        <td class="center"><?= thaiDate($lot['received_date'] ?? '') ?></td>
                        <td class="center"><?= lotAge($lot['received_date'] ?? '') ?></td>
                        <td class="center"><?= thaiDate($lot['expiry_date'] ?? '') ?></td>
                        <?php if ($canViewCostProfit): ?>
                            <td class="num"><?= number_format($costPrice, 2) ?></td>
                            <td class="num"><?= number_format($salePrice, 2) ?></td>
                        <?php endif; ?>
                        <td class="num"><?= number_format($qty, 0) ?></td>
                        <td class="num"><?= number_format($soldQty, 0) ?></td>
                        <td class="num balance"><?= number_format($remainQty, 0) ?></td>
                        <?php if ($canViewCostProfit): ?>
                            <td class="num"><?= number_format($lotValue, 2) ?></td>
                        <?php endif; ?>
                        <td class="center">
                            <span class="<?= h($statusClass) ?>"><?= h($statusText) ?></span>
                        </td>
                        <td class="center no-print">
                            <a class="btn btn-outline-primary btn-sm"
                               href="stock_card.php?product_id=<?= h($product_id) ?>&lot_no=<?= urlencode($lot['lot_no'] ?? '') ?>">
                                ดู
                            </a>
                            <?php if (in_array($role, ['admin', 'warehouse'], true)): ?>
                                <a class="btn btn-warning btn-sm"
                                   href="edit_lot.php?id=<?= h($lot['id'] ?? '') ?>">
                                    แก้ LOT
                                </a>
                            <?php endif; ?>
                            <a class="btn btn-success btn-sm"
                               href="print_barcode.php?lot_id=<?= h($lot['id'] ?? '') ?>">
                                พิมพ์
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="<?= $lotTableColspan ?>" class="empty-state">
                        ยังไม่มีข้อมูล LOT ของสินค้านี้<br>
                        กด “รับสินค้าเข้า” เพื่อสร้าง LOT แรก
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

<script>
function updateClock() {
    const el = document.getElementById("liveDateTime");
    if (!el) return;

    const now = new Date();
    const day = String(now.getDate()).padStart(2, '0');
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const year = now.getFullYear() + 543;
    const hour = String(now.getHours()).padStart(2, '0');
    const minute = String(now.getMinutes()).padStart(2, '0');
    const second = String(now.getSeconds()).padStart(2, '0');

    el.innerHTML = `วันที่: ${day}/${month}/${year} เวลา: ${hour}:${minute}:${second} น.`;
}

function normalizeText(value) {
    return String(value || '').toLowerCase().trim();
}

function applyFilters() {
    const keyword = normalizeText(document.getElementById('filterKeyword')?.value);
    const dateFrom = document.getElementById('filterDateFrom')?.value || '';
    const dateTo = document.getElementById('filterDateTo')?.value || '';
    const type = document.getElementById('filterType')?.value || '';
    const lot = document.getElementById('filterLot')?.value || '';

    document.querySelectorAll('.movement-row').forEach(row => {
        const rowSearch = normalizeText(row.dataset.search);
        const rowDate = row.dataset.date || '';
        const rowType = row.dataset.type || '';
        const rowLot = row.dataset.lot || '';

        let show = true;

        if (keyword && !rowSearch.includes(keyword)) show = false;
        if (dateFrom && rowDate < dateFrom) show = false;
        if (dateTo && rowDate > dateTo) show = false;
        if (type && rowType !== type) show = false;
        if (lot && !rowLot.includes(lot)) show = false;

        row.style.display = show ? '' : 'none';
    });

    document.querySelectorAll('.lot-row').forEach(row => {
        const rowSearch = normalizeText(row.dataset.search);
        const rowLot = row.dataset.lot || '';

        let show = true;

        if (keyword && !rowSearch.includes(keyword) && !rowLot.toLowerCase().includes(keyword)) show = false;
        if (lot && rowLot !== lot) show = false;

        row.style.display = show ? '' : 'none';
    });
}

function resetFilters() {
    const ids = ['filterKeyword', 'filterDateFrom', 'filterDateTo', 'filterType', 'filterLot'];
    ids.forEach(id => {
        const el = document.getElementById(id);
        if (el) el.value = '';
    });
    applyFilters();
}

function exportVisibleTableToExcel(tableId, fileName) {
    const table = document.getElementById(tableId);
    if (!table) return;

    const clone = table.cloneNode(true);

    clone.querySelectorAll('tr').forEach(row => {
        if (row.style.display === 'none') {
            row.remove();
        }
    });

    clone.querySelectorAll('.no-print').forEach(el => el.remove());

    const html = '\ufeff' + `
        <html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">
        <head><meta charset="utf-8">
<style>
/* ปรับแบบปลอดภัย: ไม่เปลี่ยนโครงสร้างหน้าเดิมมาก แค่ลดความรกในตาราง LOT */
#lotTable {
    min-width: 760px !important;
}

#lotTable th,
#lotTable td {
    padding: 10px 8px !important;
    font-size: 14px;
}

/* ซ่อนคอลัมน์รองที่ทำให้ต้องเลื่อนเยอะ */
#lotTable th:nth-child(2),
#lotTable td:nth-child(2),
#lotTable th:nth-child(3),
#lotTable td:nth-child(3),
#lotTable th:nth-child(4),
#lotTable td:nth-child(4),
#lotTable th:nth-child(6),
#lotTable td:nth-child(6),
#lotTable th:nth-child(8),
#lotTable td:nth-child(8),
#lotTable th:nth-child(10),
#lotTable td:nth-child(10) {
    display: none;
}

#lotTable th:nth-child(1)::after {
    content: " / บาร์โค้ด";
    font-weight: 700;
    opacity: .85;
}

.lot-badge {
    font-size: 14px !important;
    padding: 6px 10px !important;
}

.btn {
    border-radius: 9px !important;
    font-weight: 800 !important;
}

.table-wrap {
    overflow-x: auto;
    max-height: none !important;
}

/* ลดขนาดกล่องด้านบนเล็กน้อย แต่ยังหน้าตาเดิม */
.summary-grid {
    gap: 10px !important;
    margin-bottom: 14px !important;
}

.summary-card {
    padding: 14px !important;
}

.summary-card .value {
    font-size: 24px !important;
}

.action-bar .btn {
    min-height: 38px;
    padding: 7px 12px;
}

/* มือถือให้ยังอ่านง่าย */
@media (max-width: 768px) {
    #lotTable {
        min-width: 620px !important;
    }
}
</style>

</head>
        <body>${clone.outerHTML}</body></html>`;

    const blob = new Blob([html], { type: 'application/vnd.ms-excel;charset=utf-8;' });
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = fileName + '.xls';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

['filterKeyword', 'filterDateFrom', 'filterDateTo', 'filterType', 'filterLot'].forEach(id => {
    const el = document.getElementById(id);
    if (el) {
        el.addEventListener('input', applyFilters);
        el.addEventListener('change', applyFilters);
    }
});

updateClock();
setInterval(updateClock, 1000);
applyFilters();
</script>

</body>
</html>
