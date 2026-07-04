<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'manager']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function thaiDate($date) {
    if (!$date || $date == '0000-00-00') return '-';
    $timestamp = strtotime($date);
    if (!$timestamp) return '-';
    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543);
}

function columnExists(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;

    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $stmt = $pdo->prepare("\n        SELECT COUNT(*)\n        FROM INFORMATION_SCHEMA.COLUMNS\n        WHERE TABLE_SCHEMA = DATABASE()\n          AND TABLE_NAME = ?\n          AND COLUMN_NAME = ?\n    ");
    $stmt->execute([$table, $column]);

    $cache[$key] = ((int)$stmt->fetchColumn() > 0);
    return $cache[$key];
}

function tableExists(PDO $pdo, string $table): bool {
    static $cache = [];

    if (isset($cache[$table])) {
        return $cache[$table];
    }

    $stmt = $pdo->prepare("\n        SELECT COUNT(*)\n        FROM INFORMATION_SCHEMA.TABLES\n        WHERE TABLE_SCHEMA = DATABASE()\n          AND TABLE_NAME = ?\n    ");
    $stmt->execute([$table]);

    $cache[$table] = ((int)$stmt->fetchColumn() > 0);
    return $cache[$table];
}

$start_date = $_GET['start_date'] ?? date('Y-m-01');
$end_date = $_GET['end_date'] ?? date('Y-m-d');

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)) {
    $start_date = date('Y-m-01');
}

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date)) {
    $end_date = date('Y-m-d');
}

if ($start_date > $end_date) {
    $temp = $start_date;
    $start_date = $end_date;
    $end_date = $temp;
}

$salePriceExpr = "0";
if (columnExists($pdo, 'sale_items', 'sale_price')) {
    $salePriceExpr = "COALESCE(si.sale_price, 0)";
} elseif (columnExists($pdo, 'sale_items', 'price')) {
    $salePriceExpr = "COALESCE(si.price, 0)";
}

$itemQtyExpr = columnExists($pdo, 'sale_items', 'qty') ? "COALESCE(si.qty, 0)" : "0";

$itemTotalSalesExpr = columnExists($pdo, 'sale_items', 'total_price')
    ? "COALESCE(si.total_price, 0)"
    : "({$itemQtyExpr} * {$salePriceExpr})";

$costPriceExpr = columnExists($pdo, 'sale_items', 'cost_price')
    ? "COALESCE(si.cost_price, 0)"
    : "0";

$itemTotalCostExpr = columnExists($pdo, 'sale_items', 'total_cost')
    ? "COALESCE(si.total_cost, 0)"
    : "({$itemQtyExpr} * {$costPriceExpr})";

$itemProfitExpr = columnExists($pdo, 'sale_items', 'profit')
    ? "COALESCE(si.profit, 0)"
    : "({$itemTotalSalesExpr} - {$itemTotalCostExpr})";

$itemAggSql = "\n    SELECT\n        si.sale_id,\n        COALESCE(SUM({$itemTotalSalesExpr}), 0) AS item_sales,\n        COALESCE(SUM({$itemTotalCostExpr}), 0) AS item_cost,\n        COALESCE(SUM({$itemProfitExpr}), 0) AS item_profit,\n        COALESCE(SUM({$itemQtyExpr}), 0) AS item_qty,\n        COUNT(*) AS item_lines\n    FROM sale_items si\n    GROUP BY si.sale_id\n";

$customerJoin = "";
$customerNameParts = [];
$customerCodeExpr = "'-'";
$customerPhoneExpr = "'-'";

if (tableExists($pdo, 'customers') && columnExists($pdo, 'sales', 'customer_id')) {
    $customerJoin = "LEFT JOIN customers c ON s.customer_id = c.id";

    if (columnExists($pdo, 'customers', 'customer_name')) {
        $customerNameParts[] = "NULLIF(c.customer_name, '')";
    }

    if (columnExists($pdo, 'customers', 'name')) {
        $customerNameParts[] = "NULLIF(c.name, '')";
    }

    if (columnExists($pdo, 'customers', 'customer_code')) {
        $customerCodeExpr = "COALESCE(NULLIF(c.customer_code, ''), '-')";
    }

    if (columnExists($pdo, 'customers', 'phone')) {
        $customerPhoneExpr = "COALESCE(NULLIF(c.phone, ''), '-')";
    }
}

if (columnExists($pdo, 'sales', 'customer_name')) {
    $customerNameParts[] = "NULLIF(s.customer_name, '')";
}

$customerNameExpr = count($customerNameParts) > 0
    ? "COALESCE(" . implode(', ', $customerNameParts) . ", 'ลูกค้าทั่วไป')"
    : "'ลูกค้าทั่วไป'";

$salesStmt = $pdo->prepare("\n    SELECT\n        s.id,\n        DATE(s.sale_date) AS sale_day,\n        s.sale_date,\n        {$customerNameExpr} AS real_customer_name,\n        {$customerCodeExpr} AS customer_code,\n        {$customerPhoneExpr} AS customer_phone,\n        COALESCE(agg.item_sales, 0) AS total_amount,\n        COALESCE(agg.item_cost, 0) AS total_cost,\n        COALESCE(agg.item_profit, 0) AS total_profit,\n        COALESCE(agg.item_qty, 0) AS total_qty,\n        COALESCE(agg.item_lines, 0) AS item_lines\n    FROM sales s\n    LEFT JOIN ({$itemAggSql}) agg ON s.id = agg.sale_id\n    {$customerJoin}\n    WHERE DATE(s.sale_date) BETWEEN ? AND ?\n    ORDER BY s.sale_date DESC, s.id DESC\n");
$salesStmt->execute([$start_date, $end_date]);
$sales = $salesStmt->fetchAll(PDO::FETCH_ASSOC);

$totalSales = 0;
$totalCost = 0;
$totalProfit = 0;
$totalQty = 0;
$totalLines = 0;

foreach ($sales as $s) {
    $totalSales += (float)$s['total_amount'];
    $totalCost += (float)$s['total_cost'];
    $totalProfit += (float)$s['total_profit'];
    $totalQty += (float)$s['total_qty'];
    $totalLines += (int)$s['item_lines'];
}

$totalBills = count($sales);
$avgBill = $totalBills > 0 ? $totalSales / $totalBills : 0;
$profitRate = $totalSales > 0 ? ($totalProfit / $totalSales) * 100 : 0;

$dailyStmt = $pdo->prepare("\n    SELECT\n        DATE(s.sale_date) AS sale_day,\n        COALESCE(SUM(agg.item_sales), 0) AS daily_sales,\n        COALESCE(SUM(agg.item_cost), 0) AS daily_cost,\n        COALESCE(SUM(agg.item_profit), 0) AS daily_profit,\n        COUNT(s.id) AS daily_bills\n    FROM sales s\n    LEFT JOIN ({$itemAggSql}) agg ON s.id = agg.sale_id\n    WHERE DATE(s.sale_date) BETWEEN ? AND ?\n    GROUP BY DATE(s.sale_date)\n    ORDER BY sale_day ASC\n");
$dailyStmt->execute([$start_date, $end_date]);
$dailyRows = $dailyStmt->fetchAll(PDO::FETCH_ASSOC);

$chartLabels = [];
$chartSales = [];
$chartCost = [];
$chartProfit = [];

foreach ($dailyRows as $row) {
    $chartLabels[] = thaiDate($row['sale_day']);
    $chartSales[] = (float)$row['daily_sales'];
    $chartCost[] = (float)$row['daily_cost'];
    $chartProfit[] = (float)$row['daily_profit'];
}

$productProfitStmt = $pdo->prepare("\n    SELECT\n        p.id AS product_id,\n        p.code,\n        p.name,\n        COALESCE(SUM({$itemQtyExpr}), 0) AS total_qty,\n        COALESCE(SUM({$itemTotalSalesExpr}), 0) AS total_sales,\n        COALESCE(SUM({$itemTotalCostExpr}), 0) AS total_cost,\n        COALESCE(SUM({$itemProfitExpr}), 0) AS total_profit\n    FROM sale_items si\n    JOIN sales s ON si.sale_id = s.id\n    JOIN products p ON si.product_id = p.id\n    WHERE DATE(s.sale_date) BETWEEN ? AND ?\n    GROUP BY p.id, p.code, p.name\n    ORDER BY total_profit DESC, total_sales DESC\n    LIMIT 10\n");
$productProfitStmt->execute([$start_date, $end_date]);
$productProfits = $productProfitStmt->fetchAll(PDO::FETCH_ASSOC);

$lowProfitStmt = $pdo->prepare("\n    SELECT\n        p.id AS product_id,\n        p.code,\n        p.name,\n        COALESCE(SUM({$itemQtyExpr}), 0) AS total_qty,\n        COALESCE(SUM({$itemTotalSalesExpr}), 0) AS total_sales,\n        COALESCE(SUM({$itemTotalCostExpr}), 0) AS total_cost,\n        COALESCE(SUM({$itemProfitExpr}), 0) AS total_profit\n    FROM sale_items si\n    JOIN sales s ON si.sale_id = s.id\n    JOIN products p ON si.product_id = p.id\n    WHERE DATE(s.sale_date) BETWEEN ? AND ?\n    GROUP BY p.id, p.code, p.name\n    HAVING total_sales > 0\n    ORDER BY total_profit ASC, total_sales DESC\n    LIMIT 10\n");
$lowProfitStmt->execute([$start_date, $end_date]);
$lowProfits = $lowProfitStmt->fetchAll(PDO::FETCH_ASSOC);

$exportUrl = 'export_profit_report.php?start_date=' . urlencode($start_date) . '&end_date=' . urlencode($end_date);
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>รายงานกำไร</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
* { box-sizing: border-box; }
body {
    background:#f3f4f6;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}
.main { padding: 28px; }
.page-wrap { max-width: 1320px; margin: auto; }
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
.breadcrumb-mini {
    display:flex;
    gap:8px;
    flex-wrap:wrap;
    color:#64748b;
    font-size:13px;
    font-weight:700;
    margin-bottom:10px;
}
.breadcrumb-mini a { color:#2563eb; text-decoration:none; }
.top-actions {
    display:flex;
    flex-wrap:wrap;
    gap:8px;
    justify-content:flex-end;
}
.btn {
    border-radius:10px;
    font-weight:800;
}
.info-box {
    background:#eff6ff;
    border:1px solid #bfdbfe;
    color:#1e3a8a;
    border-radius:16px;
    padding:14px 16px;
    margin-bottom:18px;
    line-height:1.7;
}
.filter-card,
.summary-card,
.chart-card,
.table-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:18px;
    box-shadow:0 8px 22px rgba(15, 23, 42, .06);
}
.filter-card,
.chart-card,
.table-card { padding:18px; }
.filter-card { margin-bottom:18px; }
.form-control { border-radius:10px; }
.summary-grid {
    display:grid;
    grid-template-columns: repeat(6, 1fr);
    gap:12px;
    margin-bottom:18px;
}
.summary-card {
    padding:18px;
}
.summary-label {
    color:#6b7280;
    font-size:13px;
    font-weight:800;
    margin-bottom:6px;
}
.summary-value {
    font-size:26px;
    font-weight:900;
    line-height:1.2;
}
.summary-help {
    color:#94a3b8;
    font-size:12px;
    margin-top:6px;
}
.num {
    text-align:right;
    white-space:nowrap;
    font-variant-numeric:tabular-nums;
}
.profit-plus { color:#15803d; font-weight:900; }
.profit-minus { color:#dc2626; font-weight:900; }
.profit-neutral { color:#475569; font-weight:900; }
.badge-soft {
    display:inline-flex;
    align-items:center;
    padding:6px 10px;
    border-radius:999px;
    font-size:12px;
    font-weight:900;
}
.badge-profit { background:#dcfce7; color:#166534; }
.badge-loss { background:#fee2e2; color:#991b1b; }
.badge-zero { background:#f1f5f9; color:#475569; }
.table-wrap {
    width:100%;
    overflow:auto;
    border:1px solid #e5e7eb;
    border-radius:14px;
}
.table {
    margin-bottom:0;
    min-width:980px;
}
.table thead th {
    background:#111827;
    color:#ffffff;
    white-space:nowrap;
    font-size:13px;
    vertical-align:middle;
}
.table td {
    vertical-align:middle;
    white-space:nowrap;
}

/* ตาราง Top 10 แบบกะทัดรัด: ให้เห็นข้อมูลครบ ไม่ต้องเลื่อนซ้าย-ขวา */
.top-profit-section .table-wrap {
    overflow-x: visible !important;
}

.top-profit-section .table {
    min-width: 0 !important;
    width: 100% !important;
    table-layout: fixed !important;
}

.top-profit-section .table th,
.top-profit-section .table td {
    white-space: normal !important;
    word-break: break-word;
    padding: 8px 6px !important;
    font-size: 12.5px !important;
    line-height: 1.35;
}

.top-profit-section .table th:nth-child(1),
.top-profit-section .table td:nth-child(1) {
    width: 15%;
}

.top-profit-section .table th:nth-child(2),
.top-profit-section .table td:nth-child(2) {
    width: 29%;
}

.top-profit-section .table th:nth-child(3),
.top-profit-section .table td:nth-child(3) {
    width: 10%;
}

.top-profit-section .table th:nth-child(4),
.top-profit-section .table td:nth-child(4),
.top-profit-section .table th:nth-child(5),
.top-profit-section .table td:nth-child(5),
.top-profit-section .table th:nth-child(6),
.top-profit-section .table td:nth-child(6) {
    width: 12%;
}

.top-profit-section .table th:nth-child(7),
.top-profit-section .table td:nth-child(7) {
    width: 10%;
}

.top-profit-section .section-title {
    margin-bottom: 10px;
}

.top-profit-section .text-muted {
    font-size: 13px;
    margin-bottom: 10px !important;
}

@media (max-width: 1100px) {
    .top-profit-section > div {
        width: 100%;
    }

    .top-profit-section .table th,
    .top-profit-section .table td {
        font-size: 13px !important;
    }
}
.section-title {
    font-size:18px;
    font-weight:900;
    margin:0 0 14px;
}
.search-input {
    max-width:360px;
}
.empty-box {
    text-align:center;
    color:#6b7280;
    padding:34px 12px;
    font-weight:700;
}
@media (max-width: 1200px) {
    .summary-grid { grid-template-columns: repeat(3, 1fr); }
}
@media (max-width: 768px) {
    .main { padding:18px; }
    .page-header { flex-direction:column; }
    .top-actions { justify-content:flex-start; }
    .summary-grid { grid-template-columns: repeat(2, 1fr); }
}
@media print {
    .sidebar-modern,
    .filter-card,
    .top-actions,
    .btn,
    .search-input { display:none !important; }
    .col-md-2 { display:none !important; }
    .col-md-10 { width:100% !important; max-width:100% !important; flex:0 0 100% !important; }
    .main { padding:0; }
    body { background:#ffffff; }
    .table-card,
    .summary-card,
    .chart-card,
    .info-box { box-shadow:none; }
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

<div class="breadcrumb-mini">
    <a href="index.php">ภาพรวมคลังสินค้า</a>
    <span>/</span>
    <span>รายงานกำไร</span>
</div>

<div class="page-header">
    <div>
        <h1 class="page-title">รายงานกำไร</h1>
        <div class="page-subtitle">
            ตรวจสอบยอดขาย ต้นทุนจาก LOT จริง และกำไรของแต่ละบิลในช่วงวันที่ที่เลือก
        </div>
    </div>

    <div class="top-actions">
        <?php if (file_exists('export_profit_report.php')): ?>
            <a class="btn btn-success" href="<?= e($exportUrl) ?>">Export Excel</a>
        <?php endif; ?>

        <button class="btn btn-outline-primary" type="button" onclick="window.print()">
            พิมพ์รายงาน
        </button>

        <a class="btn btn-outline-secondary" href="reports.php">
            รายงานรวม
        </a>
    </div>
</div>

<div class="info-box">
    <b>วิธีอ่านรายงาน:</b> ยอดขายคือราคาขายรวม, ต้นทุนคือราคาทุนที่ตัดจาก LOT จริง, กำไร = ยอดขาย - ต้นทุน LOT<br>
    ถ้ากำไรติดลบ แสดงว่าสินค้านั้นขายต่ำกว่าต้นทุน หรือข้อมูลต้นทุน LOT ต้องตรวจสอบ
</div>

<div class="filter-card">
    <form method="get" class="row align-items-end g-3">
        <div class="col-md-3">
            <label class="form-label fw-bold">วันที่เริ่มต้น</label>
            <input class="form-control" type="date" name="start_date" value="<?= e($start_date) ?>">
        </div>

        <div class="col-md-3">
            <label class="form-label fw-bold">วันที่สิ้นสุด</label>
            <input class="form-control" type="date" name="end_date" value="<?= e($end_date) ?>">
        </div>

        <div class="col-md-6">
            <button class="btn btn-primary">ค้นหา</button>
            <a class="btn btn-outline-secondary" href="profit_report.php">เดือนนี้</a>
            <a class="btn btn-outline-secondary" href="profit_report.php?start_date=<?= e(date('Y-m-d')) ?>&end_date=<?= e(date('Y-m-d')) ?>">วันนี้</a>
            <a class="btn btn-outline-secondary" href="profit_report.php?start_date=<?= e(date('Y-01-01')) ?>&end_date=<?= e(date('Y-m-d')) ?>">ปีนี้</a>
        </div>
    </form>
</div>

<div class="summary-grid">
    <div class="summary-card">
        <div class="summary-label">ยอดขายรวม</div>
        <div class="summary-value"><?= number_format($totalSales, 2) ?></div>
        <div class="summary-help">ราคาขายรวมทุกบิล</div>
    </div>

    <div class="summary-card">
        <div class="summary-label">ต้นทุนรวมจาก LOT</div>
        <div class="summary-value"><?= number_format($totalCost, 2) ?></div>
        <div class="summary-help">ต้นทุน FIFO / LOT จริง</div>
    </div>

    <div class="summary-card">
        <div class="summary-label">กำไรรวมจริง</div>
        <div class="summary-value <?= $totalProfit > 0 ? 'profit-plus' : ($totalProfit < 0 ? 'profit-minus' : 'profit-neutral') ?>">
            <?= number_format($totalProfit, 2) ?>
        </div>
        <div class="summary-help">ยอดขาย - ต้นทุน</div>
    </div>

    <div class="summary-card">
        <div class="summary-label">อัตรากำไร</div>
        <div class="summary-value <?= $profitRate > 0 ? 'profit-plus' : ($profitRate < 0 ? 'profit-minus' : 'profit-neutral') ?>">
            <?= number_format($profitRate, 2) ?>%
        </div>
        <div class="summary-help">เทียบกับยอดขาย</div>
    </div>

    <div class="summary-card">
        <div class="summary-label">จำนวนบิล</div>
        <div class="summary-value"><?= number_format($totalBills, 0) ?></div>
        <div class="summary-help">บิลในช่วงวันที่</div>
    </div>

    <div class="summary-card">
        <div class="summary-label">ยอดเฉลี่ยต่อบิล</div>
        <div class="summary-value"><?= number_format($avgBill, 2) ?></div>
        <div class="summary-help">ยอดขาย / จำนวนบิล</div>
    </div>
</div>

<div class="chart-card mb-4">
    <div class="section-title">กราฟยอดขาย ต้นทุน และกำไรรายวัน</div>
    <?php if (count($dailyRows) > 0): ?>
        <canvas id="profitChart" height="90"></canvas>
    <?php else: ?>
        <div class="empty-box">ยังไม่มีข้อมูลสำหรับแสดงกราฟในช่วงวันที่นี้</div>
    <?php endif; ?>
</div>

<div class="row top-profit-section">
    <div class="col-lg-6 mb-4">
        <div class="table-card h-100">
            <div class="section-title">สินค้าที่ทำกำไรสูงสุด Top 10</div>
            <div class="table-wrap">
                <table class="table table-bordered table-hover align-middle">
                    <thead>
                        <tr>
                            <th>รหัส</th>
                            <th>สินค้า</th>
                            <th class="text-end">จำนวนขาย</th>
                            <th class="text-end">ยอดขาย</th>
                            <th class="text-end">ต้นทุน</th>
                            <th class="text-end">กำไร</th>
                            <th class="text-end">%</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($productProfits as $p): ?>
                        <?php $margin = ((float)$p['total_sales'] > 0) ? ((float)$p['total_profit'] / (float)$p['total_sales']) * 100 : 0; ?>
                        <tr>
                            <td><?= e($p['code']) ?></td>
                            <td><?= e($p['name']) ?></td>
                            <td class="num"><?= number_format($p['total_qty'], 0) ?></td>
                            <td class="num"><?= number_format($p['total_sales'], 2) ?></td>
                            <td class="num"><?= number_format($p['total_cost'], 2) ?></td>
                            <td class="num <?= $p['total_profit'] >= 0 ? 'profit-plus' : 'profit-minus' ?>"><?= number_format($p['total_profit'], 2) ?></td>
                            <td class="num"><?= number_format($margin, 2) ?>%</td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (count($productProfits) == 0): ?>
                        <tr><td colspan="7" class="empty-box">ยังไม่มีข้อมูลสินค้าในช่วงวันที่นี้</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6 mb-4">
        <div class="table-card h-100">
            <div class="section-title">รายการที่ควรตรวจสอบ Top 10</div>
            <div class="text-muted mb-3">เรียงจากกำไรต่ำสุดขึ้นมา ใช้ดูสินค้าที่อาจขายต่ำกว่าทุน</div>
            <div class="table-wrap">
                <table class="table table-bordered table-hover align-middle">
                    <thead>
                        <tr>
                            <th>รหัส</th>
                            <th>สินค้า</th>
                            <th class="text-end">จำนวนขาย</th>
                            <th class="text-end">ยอดขาย</th>
                            <th class="text-end">ต้นทุน</th>
                            <th class="text-end">กำไร</th>
                            <th class="text-end">%</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($lowProfits as $p): ?>
                        <?php $margin = ((float)$p['total_sales'] > 0) ? ((float)$p['total_profit'] / (float)$p['total_sales']) * 100 : 0; ?>
                        <tr>
                            <td><?= e($p['code']) ?></td>
                            <td><?= e($p['name']) ?></td>
                            <td class="num"><?= number_format($p['total_qty'], 0) ?></td>
                            <td class="num"><?= number_format($p['total_sales'], 2) ?></td>
                            <td class="num"><?= number_format($p['total_cost'], 2) ?></td>
                            <td class="num <?= $p['total_profit'] >= 0 ? 'profit-plus' : 'profit-minus' ?>"><?= number_format($p['total_profit'], 2) ?></td>
                            <td class="num"><?= number_format($margin, 2) ?>%</td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (count($lowProfits) == 0): ?>
                        <tr><td colspan="7" class="empty-box">ยังไม่มีข้อมูลให้ตรวจสอบ</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="table-card mb-4">
    <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
        <div>
            <div class="section-title mb-1">รายละเอียดกำไรตามบิล</div>
            <div class="text-muted">แสดงทุกบิลในช่วงวันที่ที่เลือก</div>
        </div>

        <input
            type="text"
            id="billSearch"
            class="form-control search-input"
            placeholder="ค้นหาเลขบิล / ลูกค้า / เบอร์โทร">
    </div>

    <div class="table-wrap">
        <table class="table table-bordered table-hover align-middle" id="billTable">
            <thead>
                <tr>
                    <th>เลขที่บิล</th>
                    <th>วันที่ขาย</th>
                    <th>ลูกค้า</th>
                    <th>เบอร์โทร</th>
                    <th class="text-end">จำนวนชิ้น</th>
                    <th class="text-end">รายการ</th>
                    <th class="text-end">ยอดขาย</th>
                    <th class="text-end">ต้นทุน LOT</th>
                    <th class="text-end">กำไรจริง</th>
                    <th class="text-end">อัตรากำไร</th>
                    <th>สถานะ</th>
                    <th>จัดการ</th>
                </tr>
            </thead>

            <tbody>
            <?php foreach ($sales as $row): ?>
                <?php
                    $rowSales = (float)$row['total_amount'];
                    $rowProfit = (float)$row['total_profit'];
                    $rowMargin = $rowSales > 0 ? ($rowProfit / $rowSales) * 100 : 0;
                    $badgeClass = $rowProfit > 0 ? 'badge-profit' : ($rowProfit < 0 ? 'badge-loss' : 'badge-zero');
                    $badgeText = $rowProfit > 0 ? 'มีกำไร' : ($rowProfit < 0 ? 'ขาดทุน' : 'เท่าทุน');
                ?>
                <tr>
                    <td>#<?= e($row['id']) ?></td>
                    <td><?= e(thaiDate($row['sale_day'])) ?></td>
                    <td><?= e($row['real_customer_name'] ?: 'ลูกค้าทั่วไป') ?></td>
                    <td><?= e($row['customer_phone'] ?: '-') ?></td>
                    <td class="num"><?= number_format($row['total_qty'], 0) ?></td>
                    <td class="num"><?= number_format($row['item_lines'], 0) ?></td>
                    <td class="num"><?= number_format($row['total_amount'], 2) ?></td>
                    <td class="num"><?= number_format($row['total_cost'], 2) ?></td>
                    <td class="num <?= $rowProfit >= 0 ? 'profit-plus' : 'profit-minus' ?>"><?= number_format($rowProfit, 2) ?></td>
                    <td class="num"><?= number_format($rowMargin, 2) ?>%</td>
                    <td><span class="badge-soft <?= $badgeClass ?>"><?= $badgeText ?></span></td>
                    <td>
                        <?php if (file_exists('sale_detail.php')): ?>
                            <a class="btn btn-primary btn-sm" href="sale_detail.php?id=<?= e($row['id']) ?>">ดูรายละเอียด</a>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>

            <?php if (count($sales) == 0): ?>
                <tr>
                    <td colspan="12" class="empty-box">
                        ไม่พบข้อมูลกำไรในช่วงวันที่นี้
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<a class="btn btn-secondary mb-4" href="index.php">
    กลับภาพรวมคลังสินค้า
</a>

</div>
</div>

</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
const profitChartElement = document.getElementById('profitChart');

if (profitChartElement) {
    new Chart(profitChartElement, {
        type: 'line',
        data: {
            labels: <?= json_encode($chartLabels, JSON_UNESCAPED_UNICODE) ?>,
            datasets: [
                {
                    label: 'ยอดขาย',
                    data: <?= json_encode($chartSales) ?>,
                    borderWidth: 3,
                    tension: 0.3
                },
                {
                    label: 'ต้นทุน LOT',
                    data: <?= json_encode($chartCost) ?>,
                    borderWidth: 3,
                    tension: 0.3
                },
                {
                    label: 'กำไร',
                    data: <?= json_encode($chartProfit) ?>,
                    borderWidth: 3,
                    tension: 0.3
                }
            ]
        },
        options: {
            responsive: true,
            plugins: {
                legend: {
                    position: 'bottom'
                }
            },
            scales: {
                y: {
                    beginAtZero: true
                }
            }
        }
    });
}

const billSearch = document.getElementById('billSearch');
const billTable = document.getElementById('billTable');

if (billSearch && billTable) {
    billSearch.addEventListener('input', function() {
        const keyword = this.value.toLowerCase().trim();
        const rows = billTable.querySelectorAll('tbody tr');

        rows.forEach(row => {
            const text = row.innerText.toLowerCase();
            row.style.display = text.includes(keyword) ? '' : 'none';
        });
    });
}
</script>

</body>
</html>
