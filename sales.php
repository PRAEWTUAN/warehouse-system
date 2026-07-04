<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'sales', 'manager', 'warehouse']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

$role = $_SESSION['role'] ?? '';
$canViewCostProfit = in_array($role, ['admin', 'manager'], true);

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function columnExists($pdo, $table, $column) {
    static $cache = [];
    $key = $table . '.' . $column;

    if (isset($cache[$key])) {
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

function thaiDate($date) {
    if (!$date || $date == '0000-00-00') {
        return '-';
    }

    $ts = strtotime($date);

    if (!$ts) {
        return '-';
    }

    return date('d/m/', $ts) . (date('Y', $ts) + 543);
}

function thaiDateTime($dateTime) {
    if (!$dateTime || $dateTime == '0000-00-00 00:00:00') {
        return '-';
    }

    $ts = strtotime($dateTime);

    if (!$ts) {
        return '-';
    }

    return date('d/m/', $ts) . (date('Y', $ts) + 543) . date(' H:i:s', $ts) . ' น.';
}

function money($value) {
    return number_format((float)($value ?? 0), 2);
}

function qtyText($value) {
    return number_format((float)($value ?? 0), 0);
}

$keyword = trim($_GET['keyword'] ?? '');
$start_date = trim($_GET['start_date'] ?? '');
$end_date = trim($_GET['end_date'] ?? '');

$hasCustomerName = columnExists($pdo, 'customers', 'customer_name');
$hasCustomerNameAlt = columnExists($pdo, 'customers', 'name');
$hasCustomerCode = columnExists($pdo, 'customers', 'customer_code');
$hasCustomerPhone = columnExists($pdo, 'customers', 'phone');

$hasSalesCreatedAt = columnExists($pdo, 'sales', 'created_at');
$hasSalesCustomerName = columnExists($pdo, 'sales', 'customer_name');
$hasSalesTotalAmount = columnExists($pdo, 'sales', 'total_amount');
$hasSalesTotalCost = columnExists($pdo, 'sales', 'total_cost');
$hasSalesTotalProfit = columnExists($pdo, 'sales', 'total_profit');

$hasSaleItemsQty = columnExists($pdo, 'sale_items', 'qty');
$hasSaleItemsTotalPrice = columnExists($pdo, 'sale_items', 'total_price');
$hasSaleItemsTotalCost = columnExists($pdo, 'sale_items', 'total_cost');
$hasSaleItemsProfit = columnExists($pdo, 'sale_items', 'profit');
$hasSaleItemsSalePrice = columnExists($pdo, 'sale_items', 'sale_price');
$hasSaleItemsPrice = columnExists($pdo, 'sale_items', 'price');
$hasSaleItemsCostPrice = columnExists($pdo, 'sale_items', 'cost_price');
$hasSaleItemsUnitCost = columnExists($pdo, 'sale_items', 'unit_cost');

$hasLotSalePrice = columnExists($pdo, 'product_lots', 'sale_price');
$hasLotCostPrice = columnExists($pdo, 'product_lots', 'cost_price');

$hasProductSalePrice = columnExists($pdo, 'products', 'sale_price');
$hasProductPrice = columnExists($pdo, 'products', 'price');

$customerNameParts = [];
if ($hasCustomerName) {
    $customerNameParts[] = 'c.customer_name';
}
if ($hasCustomerNameAlt) {
    $customerNameParts[] = 'c.name';
}
if ($hasSalesCustomerName) {
    $customerNameParts[] = 's.customer_name';
}

$customerNameExpr = count($customerNameParts) > 0
    ? 'COALESCE(' . implode(', ', $customerNameParts) . ", 'ลูกค้าทั่วไป')"
    : "'ลูกค้าทั่วไป'";

$customerCodeExpr = $hasCustomerCode ? 'c.customer_code' : "''";
$customerPhoneExpr = $hasCustomerPhone ? 'c.phone' : "''";
$createdAtExpr = $hasSalesCreatedAt ? 's.created_at' : 'NULL';

$salePriceParts = [];
if ($hasSaleItemsSalePrice) {
    $salePriceParts[] = 'si.sale_price';
}
if ($hasSaleItemsPrice) {
    $salePriceParts[] = 'si.price';
}
if ($hasLotSalePrice) {
    $salePriceParts[] = 'pl.sale_price';
}
if ($hasProductSalePrice) {
    $salePriceParts[] = 'p.sale_price';
}
if ($hasProductPrice) {
    $salePriceParts[] = 'p.price';
}
$salePriceParts[] = '0';
$unitSalePriceExpr = 'COALESCE(' . implode(', ', $salePriceParts) . ')';

$costPriceParts = [];
if ($hasSaleItemsCostPrice) {
    $costPriceParts[] = 'si.cost_price';
}
if ($hasSaleItemsUnitCost) {
    $costPriceParts[] = 'si.unit_cost';
}
if ($hasLotCostPrice) {
    $costPriceParts[] = 'pl.cost_price';
}
$costPriceParts[] = '0';
$unitCostExpr = 'COALESCE(' . implode(', ', $costPriceParts) . ')';

$totalQtyExpr = $hasSaleItemsQty ? 'COALESCE(SUM(si.qty), 0)' : '0';

if ($hasSaleItemsTotalPrice) {
    $itemsTotalPriceExpr = "SUM(COALESCE(si.total_price, si.qty * {$unitSalePriceExpr}, 0))";
} else {
    $itemsTotalPriceExpr = "SUM(COALESCE(si.qty * {$unitSalePriceExpr}, 0))";
}

if ($hasSaleItemsTotalCost) {
    $itemsTotalCostExpr = "SUM(COALESCE(si.total_cost, si.qty * {$unitCostExpr}, 0))";
} else {
    $itemsTotalCostExpr = "SUM(COALESCE(si.qty * {$unitCostExpr}, 0))";
}

if ($hasSaleItemsProfit) {
    $itemsTotalProfitExpr = "SUM(COALESCE(si.profit, (si.qty * {$unitSalePriceExpr}) - (si.qty * {$unitCostExpr}), 0))";
} else {
    $itemsTotalProfitExpr = "SUM(COALESCE((si.qty * {$unitSalePriceExpr}) - (si.qty * {$unitCostExpr}), 0))";
}

$totalAmountExpr = $hasSalesTotalAmount
    ? "COALESCE({$itemsTotalPriceExpr}, s.total_amount, 0)"
    : "COALESCE({$itemsTotalPriceExpr}, 0)";

$totalCostExpr = $hasSalesTotalCost
    ? "COALESCE({$itemsTotalCostExpr}, s.total_cost, 0)"
    : "COALESCE({$itemsTotalCostExpr}, 0)";

$totalProfitExpr = $hasSalesTotalProfit
    ? "COALESCE({$itemsTotalProfitExpr}, s.total_profit, 0)"
    : "COALESCE({$itemsTotalProfitExpr}, 0)";

$sql = "
    SELECT
        s.id,
        s.sale_date,
        {$createdAtExpr} AS created_at,
        {$customerCodeExpr} AS customer_code,
        {$customerPhoneExpr} AS customer_phone,
        {$customerNameExpr} AS real_customer_name,
        {$totalQtyExpr} AS total_qty,
        {$totalAmountExpr} AS total_amount,
        {$totalCostExpr} AS total_cost,
        {$totalProfitExpr} AS total_profit
    FROM sales s
    LEFT JOIN customers c ON s.customer_id = c.id
    LEFT JOIN sale_items si ON s.id = si.sale_id
    LEFT JOIN product_lots pl ON si.lot_id = pl.id
    LEFT JOIN products p ON si.product_id = p.id
    WHERE 1 = 1
";

$params = [];

if ($keyword !== '') {
    $searchParts = ["CAST(s.id AS CHAR) LIKE ?"];
    $params[] = "%{$keyword}%";

    if ($hasSalesCustomerName) {
        $searchParts[] = "s.customer_name LIKE ?";
        $params[] = "%{$keyword}%";
    }

    if ($hasCustomerCode) {
        $searchParts[] = "c.customer_code LIKE ?";
        $params[] = "%{$keyword}%";
    }

    if ($hasCustomerPhone) {
        $searchParts[] = "c.phone LIKE ?";
        $params[] = "%{$keyword}%";
    }

    if ($hasCustomerName) {
        $searchParts[] = "c.customer_name LIKE ?";
        $params[] = "%{$keyword}%";
    }

    if ($hasCustomerNameAlt) {
        $searchParts[] = "c.name LIKE ?";
        $params[] = "%{$keyword}%";
    }

    $sql .= " AND (" . implode(" OR ", $searchParts) . ")";
}

if ($start_date !== '') {
    $sql .= " AND s.sale_date >= ?";
    $params[] = $start_date;
}

if ($end_date !== '') {
    $sql .= " AND s.sale_date <= ?";
    $params[] = $end_date;
}

$sql .= "
    GROUP BY s.id
    ORDER BY s.sale_date DESC, s.id DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$sales = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalAmount = 0;
$totalCost = 0;
$totalProfit = 0;
$totalQty = 0;

foreach ($sales as $s) {
    $totalAmount += (float)($s['total_amount'] ?? 0);
    $totalCost += (float)($s['total_cost'] ?? 0);
    $totalProfit += (float)($s['total_profit'] ?? 0);
    $totalQty += (int)($s['total_qty'] ?? 0);
}

$totalBills = count($sales);
$avgPerBill = $totalBills > 0 ? $totalAmount / $totalBills : 0;
$profitRate = $totalAmount > 0 ? ($totalProfit / $totalAmount) * 100 : 0;

$queryBase = http_build_query([
    'keyword' => $keyword,
    'start_date' => $start_date,
    'end_date' => $end_date
]);

$today = date('Y-m-d');
$monthStart = date('Y-m-01');
$yearStart = date('Y-01-01');

$tableColspan = $canViewCostProfit ? 10 : 7;
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>ประวัติการขาย / ใบเสร็จ</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
* { box-sizing: border-box; }

body {
    background: #f3f4f6;
    color: #111827;
    font-family: "Segoe UI", Tahoma, sans-serif;
}

.page-wrap {
    max-width: 1320px;
}

.page-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 16px;
    margin-bottom: 18px;
}

.page-title {
    font-size: 34px;
    font-weight: 900;
    margin: 0;
    letter-spacing: -0.5px;
}

.page-subtitle {
    color: #6b7280;
    margin-top: 6px;
    line-height: 1.7;
}

.breadcrumb-mini {
    color: #6b7280;
    font-size: 14px;
    margin-bottom: 10px;
}

.breadcrumb-mini a {
    color: #2563eb;
    text-decoration: none;
    font-weight: 700;
}

.top-actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    justify-content: flex-end;
}

.summary-grid {
    display: grid;
    grid-template-columns: <?= $canViewCostProfit ? 'repeat(6, 1fr)' : 'repeat(4, 1fr)' ?>;
    gap: 12px;
    margin-bottom: 16px;
}

.summary-card,
.filter-card,
.table-card,
.help-card {
    background: #ffffff;
    border: 1px solid #e5e7eb;
    border-radius: 16px;
    box-shadow: 0 4px 14px rgba(15, 23, 42, .05);
}

.summary-card {
    padding: 16px;
}

.summary-label {
    color: #6b7280;
    font-size: 13px;
    font-weight: 800;
    margin-bottom: 6px;
}

.summary-value {
    font-size: 25px;
    font-weight: 900;
    line-height: 1.2;
}

.filter-card,
.table-card,
.help-card {
    padding: 18px;
    margin-bottom: 16px;
}

.help-card {
    background: #eff6ff;
    border-color: #bfdbfe;
    color: #1e3a8a;
    line-height: 1.8;
}

.filter-grid {
    display: grid;
    grid-template-columns: 1.4fr .8fr .8fr auto auto;
    gap: 10px;
    align-items: end;
}

.quick-row {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin-top: 12px;
}

.btn,
.form-control {
    border-radius: 10px;
}

.btn {
    font-weight: 800;
}

.num {
    text-align: right;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}

.customer-general {
    display: inline-flex;
    background: #f3f4f6;
    color: #6b7280;
    border: 1px solid #e5e7eb;
    padding: 6px 10px;
    border-radius: 999px;
    font-weight: 800;
    font-style: italic;
}

.customer-name {
    font-weight: 900;
    color: #111827;
}

.customer-sub {
    color: #6b7280;
    font-size: 13px;
    margin-top: 2px;
}

.profit-plus { color: #15803d; font-weight: 900; }
.profit-minus { color: #dc2626; font-weight: 900; }

.status-paid {
    display: inline-flex;
    background: #dcfce7;
    color: #166534;
    padding: 6px 10px;
    border-radius: 999px;
    font-size: 13px;
    font-weight: 900;
}

.table-scroll {
    width: 100%;
    max-height: 560px;
    overflow-y: auto;
    overflow-x: auto;
    border: 1px solid #e5e7eb;
    border-radius: 14px;
}

.table-scroll table {
    width: 100%;
    min-width: <?= $canViewCostProfit ? '1180px' : '900px' ?>;
    margin-bottom: 0;
    border-collapse: separate;
    border-spacing: 0;
}

.table-scroll th,
.table-scroll td {
    white-space: nowrap;
    vertical-align: middle;
}

.table-scroll thead th {
    position: sticky;
    top: 0;
    z-index: 20;
    background: #111827 !important;
    color: #ffffff !important;
    border-color: #111827 !important;
}

.table-scroll tfoot td {
    position: sticky;
    bottom: 0;
    z-index: 10;
    background: #e5e7eb !important;
    font-weight: 900;
}

.customer-col {
    max-width: 270px;
    overflow: hidden;
    text-overflow: ellipsis;
}

.empty-box {
    padding: 46px 16px;
    text-align: center;
    color: #6b7280;
    font-weight: 800;
}

.table-scroll::-webkit-scrollbar {
    width: 10px;
    height: 10px;
}

.table-scroll::-webkit-scrollbar-track {
    background: #f1f5f9;
    border-radius: 999px;
}

.table-scroll::-webkit-scrollbar-thumb {
    background: #94a3b8;
    border-radius: 999px;
}

.table-scroll::-webkit-scrollbar-thumb:hover {
    background: #64748b;
}

@media print {
    /* ตอนพิมพ์: ซ่อนเฉพาะเมนูซ้ายและช่องค้นหา แต่ไม่ซ่อนปุ่ม */
    .col-md-2,
    .sidebar-modern,
    .filter-card,
    .help-card {
        display: none !important;
    }

    .col-md-10 {
        width: 100% !important;
        max-width: 100% !important;
        flex: 0 0 100% !important;
    }

    .top-actions {
        display: flex !important;
    }

    .table th.no-print,
    .table td.no-print {
        display: table-cell !important;
    }

    body {
        background: #ffffff;
    }

    .table-scroll {
        max-height: none;
        overflow: visible;
        border: 0;
    }

    .table-scroll table {
        min-width: 0;
        font-size: 12px;
    }
}

@media (max-width: 1100px) {
    .summary-grid {
        grid-template-columns: repeat(2, 1fr);
    }

    .filter-grid {
        grid-template-columns: 1fr;
    }
}

@media (max-width: 700px) {
    .summary-grid {
        grid-template-columns: 1fr;
    }

    .page-header {
        flex-direction: column;
    }

    .top-actions {
        justify-content: flex-start;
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

<div class="breadcrumb-mini">
    <a href="index.php">ภาพรวมคลังสินค้า</a> &gt; ประวัติการขาย / ใบเสร็จ
</div>

<div class="page-header">
    <div>
        <h1 class="page-title">ประวัติการขาย / ใบเสร็จ</h1>
        <div class="page-subtitle">
            ใช้ตรวจสอบบิลขายย้อนหลัง ค้นหาลูกค้าหรือเลขบิล และเปิดพิมพ์ใบเสร็จได้ทันที
        </div>
    </div>

    <div class="top-actions no-print">
        <?php if (in_array($_SESSION['role'] ?? '', ['admin', 'sales', 'warehouse'], true)): ?>
            <a class="btn btn-primary" href="sell.php">+ ขายสินค้า / ออกบิล</a>
        <?php endif; ?>

        <?php if (file_exists('export_sales.php')): ?>
            <a class="btn btn-success" href="export_sales.php?<?= e($queryBase) ?>">Export Excel</a>
        <?php endif; ?>

        <button class="btn btn-outline-secondary" type="button" onclick="window.print()">พิมพ์หน้านี้</button>
        <a class="btn btn-outline-secondary" href="index.php">กลับ Dashboard</a>
    </div>
</div>

<div class="help-card no-print">
    <b>วิธีอ่านหน้านี้:</b>
    ยอดขายในหน้านี้อ้างอิงจากรายการขายที่บันทึกไว้ในแต่ละบิล และผูกกับ LOT ที่ถูกตัดจริงตอนขายสินค้า
    <?php if ($canViewCostProfit): ?>
        โดยต้นทุนและกำไรจะแสดงเฉพาะผู้ดูแล/ผู้จัดการเท่านั้น
    <?php else: ?>
        หน้านี้ไม่แสดงต้นทุนและกำไรสำหรับสิทธิ์นี้
    <?php endif; ?>
</div>

<div class="summary-grid">
    <div class="summary-card">
        <div class="summary-label">จำนวนบิล</div>
        <div class="summary-value"><?= number_format($totalBills) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">จำนวนชิ้นที่ขาย</div>
        <div class="summary-value"><?= number_format($totalQty) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">ยอดขายรวม</div>
        <div class="summary-value"><?= money($totalAmount) ?></div>
    </div>

    <?php if ($canViewCostProfit): ?>
        <div class="summary-card">
            <div class="summary-label">ต้นทุนจาก LOT</div>
            <div class="summary-value"><?= money($totalCost) ?></div>
        </div>

        <div class="summary-card">
            <div class="summary-label">กำไรรวมจริง</div>
            <div class="summary-value <?= $totalProfit >= 0 ? 'profit-plus' : 'profit-minus' ?>">
                <?= money($totalProfit) ?>
            </div>
        </div>

        <div class="summary-card">
            <div class="summary-label">เฉลี่ยต่อบิล</div>
            <div class="summary-value"><?= money($avgPerBill) ?></div>
            <small class="text-muted">กำไร <?= number_format($profitRate, 2) ?>%</small>
        </div>
    <?php else: ?>
        <div class="summary-card">
            <div class="summary-label">เฉลี่ยต่อบิล</div>
            <div class="summary-value"><?= money($avgPerBill) ?></div>
        </div>
    <?php endif; ?>
</div>

<div class="filter-card no-print">
    <form method="get">
        <div class="filter-grid">
            <div>
                <label class="form-label fw-bold">ค้นหา</label>
                <input
                    type="text"
                    name="keyword"
                    class="form-control"
                    placeholder="ค้นหาเลขบิล ชื่อลูกค้า รหัสลูกค้า หรือเบอร์โทร"
                    value="<?= e($keyword) ?>">
            </div>

            <div>
                <label class="form-label fw-bold">วันที่เริ่มต้น</label>
                <input class="form-control" type="date" name="start_date" value="<?= e($start_date) ?>">
            </div>

            <div>
                <label class="form-label fw-bold">วันที่สิ้นสุด</label>
                <input class="form-control" type="date" name="end_date" value="<?= e($end_date) ?>">
            </div>

            <button class="btn btn-primary" type="submit">ค้นหา</button>

            <a class="btn btn-outline-secondary" href="sales.php">ล้างค้นหา</a>
        </div>
    </form>

    <div class="quick-row">
        <a class="btn btn-sm btn-outline-primary" href="sales.php?start_date=<?= e($today) ?>&end_date=<?= e($today) ?>">วันนี้</a>
        <a class="btn btn-sm btn-outline-primary" href="sales.php?start_date=<?= e($monthStart) ?>&end_date=<?= e($today) ?>">เดือนนี้</a>
        <a class="btn btn-sm btn-outline-primary" href="sales.php?start_date=<?= e($yearStart) ?>&end_date=<?= e($today) ?>">ปีนี้</a>
    </div>
</div>

<div class="table-card">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h5 class="mb-1 fw-bold">รายการบิลขาย</h5>
            <div class="text-muted">
                แสดง <?= number_format($totalBills) ?> บิล
                <?php if ($start_date || $end_date || $keyword): ?>
                    จากเงื่อนไขที่ค้นหา
                <?php endif; ?>
            </div>
        </div>

        <span class="status-paid">บิลขายที่บันทึกแล้ว</span>
    </div>

    <div class="table-scroll">
        <table class="table table-bordered table-hover align-middle">
            <thead>
                <tr>
                    <th>เลขที่บิล</th>
                    <th>วันที่ขาย</th>
                    <th>บันทึกเมื่อ</th>
                    <th>ลูกค้า</th>
                    <th class="text-end">จำนวนชิ้น</th>
                    <th class="text-end">ยอดขาย</th>
                    <?php if ($canViewCostProfit): ?>
                        <th class="text-end">ต้นทุน LOT</th>
                        <th class="text-end">กำไร</th>
                        <th class="text-end">กำไร %</th>
                    <?php endif; ?>
                    <th width="190" class="no-print">จัดการ</th>
                </tr>
            </thead>

            <tbody>
            <?php foreach($sales as $row): ?>
                <?php
                    $rowAmount = (float)($row['total_amount'] ?? 0);
                    $rowCost = (float)($row['total_cost'] ?? 0);
                    $rowProfit = (float)($row['total_profit'] ?? 0);
                    $rowProfitRate = $rowAmount > 0 ? ($rowProfit / $rowAmount) * 100 : 0;

                    $customerName = trim($row['real_customer_name'] ?? '');
                    $customerCode = trim($row['customer_code'] ?? '');
                    $customerPhone = trim($row['customer_phone'] ?? '');

                    if ($customerName === '' || $customerName === 'ลูกค้าทั่วไป') {
                        $customerName = 'ลูกค้าทั่วไป';
                    }
                ?>

                <tr>
                    <td><strong>#<?= e($row['id']) ?></strong></td>

                    <td><?= thaiDate($row['sale_date'] ?? '') ?></td>

                    <td><?= thaiDateTime($row['created_at'] ?? '') ?></td>

                    <td class="customer-col">
                        <?php if ($customerName === 'ลูกค้าทั่วไป'): ?>
                            <span class="customer-general">ลูกค้าทั่วไป</span>
                        <?php else: ?>
                            <div class="customer-name"><?= e($customerName) ?></div>

                            <?php if ($customerCode !== '' || $customerPhone !== ''): ?>
                                <div class="customer-sub">
                                    <?php if ($customerCode !== ''): ?>
                                        รหัส: <?= e($customerCode) ?>
                                    <?php endif; ?>

                                    <?php if ($customerPhone !== ''): ?>
                                        <?= $customerCode !== '' ? ' | ' : '' ?>เบอร์: <?= e($customerPhone) ?>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>

                    <td class="num"><?= number_format((int)($row['total_qty'] ?? 0)) ?></td>
                    <td class="num"><?= money($rowAmount) ?></td>

                    <?php if ($canViewCostProfit): ?>
                        <td class="num"><?= money($rowCost) ?></td>
                        <td class="num <?= $rowProfit >= 0 ? 'profit-plus' : 'profit-minus' ?>">
                            <?= money($rowProfit) ?>
                        </td>
                        <td class="num <?= $rowProfitRate >= 0 ? 'profit-plus' : 'profit-minus' ?>">
                            <?= number_format($rowProfitRate, 2) ?>%
                        </td>
                    <?php endif; ?>

                    <td class="no-print">
                        <a class="btn btn-primary btn-sm" href="sale_detail.php?id=<?= e($row['id']) ?>">
                            รายละเอียด
                        </a>

                        <a class="btn btn-success btn-sm" href="print_invoice.php?id=<?= e($row['id']) ?>" target="_blank">
                            ใบเสร็จ
                        </a>
                    </td>
                </tr>
            <?php endforeach; ?>

            <?php if(count($sales) == 0): ?>
                <tr>
                    <td colspan="<?= $tableColspan ?>">
                        <div class="empty-box">
                            ไม่พบรายการขายตามเงื่อนไขที่ค้นหา<br>
                            <a class="btn btn-primary btn-sm mt-3" href="sell.php">ไปขายสินค้า / ออกบิล</a>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>

            <?php if(count($sales) > 0): ?>
            <tfoot>
                <tr>
                    <td colspan="4" class="text-end">รวมทั้งหมด</td>
                    <td class="num"><?= number_format($totalQty) ?></td>
                    <td class="num"><?= money($totalAmount) ?></td>

                    <?php if ($canViewCostProfit): ?>
                        <td class="num"><?= money($totalCost) ?></td>
                        <td class="num <?= $totalProfit >= 0 ? 'profit-plus' : 'profit-minus' ?>">
                            <?= money($totalProfit) ?>
                        </td>
                        <td class="num <?= $profitRate >= 0 ? 'profit-plus' : 'profit-minus' ?>">
                            <?= number_format($profitRate, 2) ?>%
                        </td>
                    <?php endif; ?>

                    <td class="no-print"></td>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>

</div>
</div>

</div>
</div>

</body>
</html>
