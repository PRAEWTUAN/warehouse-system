<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'manager']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function validDateOrDefault($date, $default) {
    if (!$date) return $default;

    $dt = DateTime::createFromFormat('Y-m-d', $date);
    if (!$dt || $dt->format('Y-m-d') !== $date) {
        return $default;
    }

    return $date;
}

function thaiDate($date) {
    if (!$date || $date === '0000-00-00') return '-';
    $timestamp = strtotime($date);
    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543);
}

function money($value) {
    return number_format((float)$value, 2);
}

$defaultStartDate = date('Y-m-01');
$defaultEndDate = date('Y-m-d');

$startDate = validDateOrDefault($_GET['start_date'] ?? '', $defaultStartDate);
$endDate = validDateOrDefault($_GET['end_date'] ?? '', $defaultEndDate);

if ($startDate > $endDate) {
    $tmp = $startDate;
    $startDate = $endDate;
    $endDate = $tmp;
}

$rangeParams = [$startDate, $endDate];

$todaySummaryStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(total_amount), 0) AS total_sales,
        COALESCE(SUM(total_cost), 0) AS total_cost,
        COALESCE(SUM(total_profit), 0) AS total_profit,
        COUNT(id) AS total_bills
    FROM sales
    WHERE DATE(sale_date) = CURDATE()
");
$todaySummaryStmt->execute();
$todaySummary = $todaySummaryStmt->fetch(PDO::FETCH_ASSOC);

$rangeSummaryStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(total_amount), 0) AS total_sales,
        COALESCE(SUM(total_cost), 0) AS total_cost,
        COALESCE(SUM(total_profit), 0) AS total_profit,
        COUNT(id) AS total_bills,
        COALESCE(AVG(total_amount), 0) AS avg_bill
    FROM sales
    WHERE DATE(sale_date) BETWEEN ? AND ?
");
$rangeSummaryStmt->execute($rangeParams);
$rangeSummary = $rangeSummaryStmt->fetch(PDO::FETCH_ASSOC);

$totalQtyStmt = $pdo->prepare("
    SELECT COALESCE(SUM(si.qty), 0)
    FROM sale_items si
    JOIN sales s ON si.sale_id = s.id
    WHERE DATE(s.sale_date) BETWEEN ? AND ?
");
$totalQtyStmt->execute($rangeParams);
$totalSoldQty = (int)$totalQtyStmt->fetchColumn();

$stockValue = $pdo->query("
    SELECT COALESCE(SUM(remain_qty * cost_price), 0)
    FROM product_lots
")->fetchColumn();

$stockRemainQty = $pdo->query("
    SELECT COALESCE(SUM(remain_qty), 0)
    FROM product_lots
")->fetchColumn();

$activeProductCount = $pdo->query("
    SELECT COUNT(*)
    FROM products
    WHERE status = 'active'
")->fetchColumn();

$topProductsStmt = $pdo->prepare("
    SELECT 
        p.id,
        p.code,
        p.name,
        COALESCE(SUM(si.qty), 0) AS total_qty,
        COALESCE(SUM(si.total_price), 0) AS total_sales,
        COALESCE(SUM(si.profit), 0) AS total_profit
    FROM sale_items si
    JOIN sales s ON si.sale_id = s.id
    JOIN products p ON si.product_id = p.id
    WHERE DATE(s.sale_date) BETWEEN ? AND ?
    GROUP BY p.id, p.code, p.name
    ORDER BY total_qty DESC, total_sales DESC
    LIMIT 10
");
$topProductsStmt->execute($rangeParams);
$topProducts = $topProductsStmt->fetchAll(PDO::FETCH_ASSOC);

$topCustomersStmt = $pdo->prepare("
    SELECT
        COALESCE(c.customer_code, '-') AS customer_code,
        COALESCE(c.customer_name, s.customer_name, 'ลูกค้าทั่วไป') AS customer_name,
        COALESCE(c.phone, '-') AS phone,
        COUNT(DISTINCT s.id) AS total_orders,
        COALESCE(SUM(s.total_amount), 0) AS total_sales,
        COALESCE(SUM(s.total_profit), 0) AS total_profit
    FROM sales s
    LEFT JOIN customers c ON s.customer_id = c.id
    WHERE DATE(s.sale_date) BETWEEN ? AND ?
    GROUP BY COALESCE(c.customer_code, '-'), COALESCE(c.customer_name, s.customer_name, 'ลูกค้าทั่วไป'), COALESCE(c.phone, '-')
    ORDER BY total_sales DESC, total_orders DESC
    LIMIT 10
");
$topCustomersStmt->execute($rangeParams);
$topCustomers = $topCustomersStmt->fetchAll(PDO::FETCH_ASSOC);

$topProvinces = $pdo->query("
    SELECT
        province,
        COUNT(*) AS total_customers
    FROM customers
    WHERE status = 'active'
      AND province IS NOT NULL
      AND province != ''
    GROUP BY province
    ORDER BY total_customers DESC, province ASC
    LIMIT 3
")->fetchAll(PDO::FETCH_ASSOC);

$salesChartStmt = $pdo->prepare("
    SELECT
        DATE(sale_date) AS sale_day,
        COALESCE(SUM(total_amount), 0) AS total_sales,
        COALESCE(SUM(total_profit), 0) AS total_profit,
        COUNT(id) AS total_bills
    FROM sales
    WHERE DATE(sale_date) BETWEEN ? AND ?
    GROUP BY DATE(sale_date)
    ORDER BY sale_day ASC
");
$salesChartStmt->execute($rangeParams);
$salesChart = $salesChartStmt->fetchAll(PDO::FETCH_ASSOC);

$labels = [];
$salesValues = [];
$profitValues = [];
$billValues = [];

foreach ($salesChart as $row) {
    $labels[] = thaiDate($row['sale_day']);
    $salesValues[] = (float)$row['total_sales'];
    $profitValues[] = (float)$row['total_profit'];
    $billValues[] = (int)$row['total_bills'];
}

$recentSalesStmt = $pdo->prepare("
    SELECT
        s.id,
        s.sale_date,
        COALESCE(c.customer_code, '-') AS customer_code,
        COALESCE(c.customer_name, s.customer_name, 'ลูกค้าทั่วไป') AS customer_name,
        s.total_amount,
        s.total_profit
    FROM sales s
    LEFT JOIN customers c ON s.customer_id = c.id
    WHERE DATE(s.sale_date) BETWEEN ? AND ?
    ORDER BY s.id DESC
    LIMIT 10
");
$recentSalesStmt->execute($rangeParams);
$recentSales = $recentSalesStmt->fetchAll(PDO::FETCH_ASSOC);

$provincePageExists = file_exists('customers_by_province.php');
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>รายงานรวม</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
* { box-sizing: border-box; }
body {
    background:#f3f4f6;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}
.page-wrap { max-width:1320px; }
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
.breadcrumb-text {
    font-size:13px;
    color:#6b7280;
    margin-bottom:8px;
}
.breadcrumb-text a {
    color:#2563eb;
    text-decoration:none;
    font-weight:700;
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
.filter-card,
.summary-card,
.chart-card,
.table-card,
.province-rank-card,
.help-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:16px;
    box-shadow:0 4px 14px rgba(15,23,42,.05);
}
.filter-card {
    padding:16px;
    margin-bottom:16px;
}
.filter-grid {
    display:grid;
    grid-template-columns:1fr 1fr auto auto;
    gap:10px;
    align-items:end;
}
.form-control {
    border-radius:10px;
}
.form-label {
    font-weight:800;
    color:#374151;
    font-size:13px;
}
.summary-grid {
    display:grid;
    grid-template-columns:repeat(4, 1fr);
    gap:12px;
    margin-bottom:16px;
}
.summary-card {
    padding:18px;
    min-height:118px;
}
.summary-label {
    color:#6b7280;
    font-size:13px;
    font-weight:800;
    margin-bottom:8px;
}
.summary-value {
    font-size:30px;
    font-weight:900;
    line-height:1.1;
}
.summary-help {
    color:#94a3b8;
    font-size:12px;
    margin-top:7px;
}
.value-sales { color:#2563eb; }
.value-profit { color:#059669; }
.value-danger { color:#dc2626; }
.value-dark { color:#111827; }
.chart-card,
.table-card,
.help-card {
    padding:18px;
    margin-bottom:18px;
}
.section-title {
    font-size:18px;
    font-weight:900;
    margin:0 0 12px;
}
.section-subtitle {
    color:#6b7280;
    font-size:13px;
    margin-top:-6px;
    margin-bottom:12px;
}
.table-wrap {
    width:100%;
    overflow:auto;
    border:1px solid #e5e7eb;
    border-radius:14px;
}
.table {
    margin:0;
    min-width:760px;
}
.table thead th {
    background:#111827;
    color:white;
    white-space:nowrap;
    font-size:13px;
}
.table td {
    vertical-align:middle;
    white-space:nowrap;
}
.num {
    text-align:right;
    font-variant-numeric:tabular-nums;
}
.rank-pill {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    min-width:34px;
    height:34px;
    border-radius:999px;
    background:#eef2ff;
    color:#3730a3;
    font-weight:900;
}
.province-rank-card {
    padding:18px;
    text-align:center;
    height:100%;
}
.province-rank-card .medal {
    font-size:38px;
    margin-bottom:8px;
}
.province-rank-card h5 {
    margin-bottom:8px;
    font-weight:900;
}
.province-rank-card h3 {
    margin:0;
    font-weight:900;
}
.province-link {
    text-decoration:none;
    color:inherit;
}
.empty-text {
    text-align:center;
    color:#6b7280;
    padding:28px 12px;
    font-weight:700;
}
.help-card {
    background:#fff7ed;
    border-color:#fed7aa;
    color:#9a3412;
    line-height:1.7;
}
.badge-soft {
    display:inline-flex;
    align-items:center;
    padding:5px 9px;
    border-radius:999px;
    background:#f1f5f9;
    color:#475569;
    font-size:12px;
    font-weight:800;
}

/* ===== ตาราง Top 10 แบบไม่ต้องเลื่อนซ้าย-ขวา ===== */
.compact-rank-wrap {
    overflow-x: visible !important;
    overflow-y: visible !important;
}

.compact-rank-table {
    width: 100% !important;
    min-width: 0 !important;
    table-layout: fixed !important;
    font-size: 13px !important;
}

.compact-rank-table th,
.compact-rank-table td {
    white-space: normal !important;
    word-break: break-word !important;
    padding: 8px 7px !important;
    line-height: 1.25 !important;
    vertical-align: middle !important;
}

.compact-rank-table .num {
    white-space: nowrap !important;
    font-size: 13px !important;
}

.compact-rank-table .rank-pill {
    min-width: 28px !important;
    height: 28px !important;
    font-size: 12px !important;
}

/* ตารางสินค้าขายดี Top 10 */
.compact-product-table th:nth-child(1),
.compact-product-table td:nth-child(1) {
    width: 42px !important;
}

.compact-product-table th:nth-child(2),
.compact-product-table td:nth-child(2) {
    width: 86px !important;
}

.compact-product-table th:nth-child(3),
.compact-product-table td:nth-child(3) {
    width: auto !important;
}

.compact-product-table th:nth-child(4),
.compact-product-table td:nth-child(4) {
    width: 76px !important;
}

.compact-product-table th:nth-child(5),
.compact-product-table td:nth-child(5),
.compact-product-table th:nth-child(6),
.compact-product-table td:nth-child(6) {
    width: 86px !important;
}

/* ตารางลูกค้าซื้อสูงสุด Top 10 */
.compact-customer-table th:nth-child(1),
.compact-customer-table td:nth-child(1) {
    width: 42px !important;
}

.compact-customer-table th:nth-child(2),
.compact-customer-table td:nth-child(2) {
    width: auto !important;
}

.compact-customer-table th:nth-child(3),
.compact-customer-table td:nth-child(3) {
    width: 105px !important;
}

.compact-customer-table th:nth-child(4),
.compact-customer-table td:nth-child(4) {
    width: 64px !important;
}

.compact-customer-table th:nth-child(5),
.compact-customer-table td:nth-child(5),
.compact-customer-table th:nth-child(6),
.compact-customer-table td:nth-child(6) {
    width: 84px !important;
}

.compact-customer-table .badge-soft {
    font-size: 11px !important;
    padding: 3px 7px !important;
}

/* จอเล็กมากค่อยให้เลื่อนเพื่อไม่ให้ตารางแตก */
@media (max-width: 900px) {
    .compact-rank-wrap {
        overflow-x: auto !important;
    }

    .compact-rank-table {
        min-width: 680px !important;
    }
}

@media (max-width:1100px) {
    .summary-grid { grid-template-columns:repeat(2, 1fr); }
    .filter-grid { grid-template-columns:1fr 1fr; }
}
@media (max-width:768px) {
    .page-header { flex-direction:column; }
    .top-actions { justify-content:flex-start; }
    .summary-grid { grid-template-columns:1fr; }
    .filter-grid { grid-template-columns:1fr; }
}
@media print {
    .col-md-2,
    .top-actions,
    .filter-card,
    .btn,
    .breadcrumb-text { display:none !important; }
    .col-md-10 { width:100% !important; max-width:100% !important; flex:0 0 100% !important; }
    body { background:white; }
    .page-wrap { max-width:100%; }
    .chart-card,
    .table-card,
    .summary-card,
    .province-rank-card,
    .help-card { box-shadow:none; }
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

<div class="breadcrumb-text">
    <a href="index.php">ภาพรวมคลังสินค้า</a> / รายงานรวม
</div>

<div class="page-header">
    <div>
        <h1 class="page-title">รายงานรวม</h1>
        <div class="page-subtitle">
            สรุปยอดขาย กำไร สินค้าขายดี ลูกค้าซื้อสูงสุด และจังหวัดลูกค้าจากข้อมูลขายจริงในระบบ
        </div>
    </div>

    <div class="top-actions">
        <button class="btn btn-outline-secondary" type="button" onclick="window.print()">
            พิมพ์รายงาน
        </button>

        <a class="btn btn-success" href="export_menu.php">
            Export Excel
        </a>

        <a class="btn btn-outline-primary" href="profit_report.php">
            รายงานกำไรละเอียด
        </a>

        <a class="btn btn-outline-secondary" href="index.php">
            กลับ Dashboard
        </a>
    </div>
</div>

<div class="filter-card">
    <form method="get">
        <div class="filter-grid">
            <div>
                <label class="form-label">วันที่เริ่มต้น</label>
                <input class="form-control" type="date" name="start_date" value="<?= e($startDate) ?>" required>
            </div>

            <div>
                <label class="form-label">วันที่สิ้นสุด</label>
                <input class="form-control" type="date" name="end_date" value="<?= e($endDate) ?>" required>
            </div>

            <button class="btn btn-primary" type="submit">
                ดูรายงาน
            </button>

            <a class="btn btn-outline-secondary" href="reports.php">
                เดือนนี้
            </a>
        </div>
    </form>
</div>

<div class="help-card">
    <b>ช่วงรายงาน:</b> <?= thaiDate($startDate) ?> ถึง <?= thaiDate($endDate) ?><br>
    ยอดขายและกำไรอ้างอิงจากบิลขาย ส่วนมูลค่าสต๊อกอ้างอิงจากยอดคงเหลือของ LOT จริง
</div>

<div class="summary-grid">
    <div class="summary-card">
        <div class="summary-label">ยอดขายวันนี้</div>
        <div class="summary-value value-sales"><?= money($todaySummary['total_sales'] ?? 0) ?></div>
        <div class="summary-help">จำนวนบิลวันนี้ <?= number_format($todaySummary['total_bills'] ?? 0) ?> บิล</div>
    </div>

    <div class="summary-card">
        <div class="summary-label">ยอดขายช่วงที่เลือก</div>
        <div class="summary-value value-sales"><?= money($rangeSummary['total_sales'] ?? 0) ?></div>
        <div class="summary-help">จำนวนบิล <?= number_format($rangeSummary['total_bills'] ?? 0) ?> บิล</div>
    </div>

    <div class="summary-card">
        <div class="summary-label">กำไรช่วงที่เลือก</div>
        <div class="summary-value <?= ($rangeSummary['total_profit'] ?? 0) >= 0 ? 'value-profit' : 'value-danger' ?>">
            <?= money($rangeSummary['total_profit'] ?? 0) ?>
        </div>
        <div class="summary-help">ต้นทุนรวม <?= money($rangeSummary['total_cost'] ?? 0) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">จำนวนสินค้าที่ขายออก</div>
        <div class="summary-value value-dark"><?= number_format($totalSoldQty) ?></div>
        <div class="summary-help">ยอดเฉลี่ย/บิล <?= money($rangeSummary['avg_bill'] ?? 0) ?></div>
    </div>
</div>

<div class="summary-grid">
    <div class="summary-card">
        <div class="summary-label">รายการสินค้า Active</div>
        <div class="summary-value value-dark"><?= number_format($activeProductCount) ?></div>
        <div class="summary-help">จำนวนสินค้าในระบบที่ยังใช้งานอยู่</div>
    </div>

    <div class="summary-card">
        <div class="summary-label">คงเหลือในคลังจาก LOT</div>
        <div class="summary-value value-dark"><?= number_format($stockRemainQty) ?></div>
        <div class="summary-help">รวม remain_qty ทุก LOT</div>
    </div>

    <div class="summary-card">
        <div class="summary-label">มูลค่าสต๊อกคงเหลือ</div>
        <div class="summary-value value-profit"><?= money($stockValue) ?></div>
        <div class="summary-help">remain_qty × cost_price</div>
    </div>

    <div class="summary-card">
        <div class="summary-label">กำไรวันนี้</div>
        <div class="summary-value <?= ($todaySummary['total_profit'] ?? 0) >= 0 ? 'value-profit' : 'value-danger' ?>">
            <?= money($todaySummary['total_profit'] ?? 0) ?>
        </div>
        <div class="summary-help">ต้นทุนวันนี้ <?= money($todaySummary['total_cost'] ?? 0) ?></div>
    </div>
</div>

<div class="chart-card">
    <h5 class="section-title">กราฟยอดขายและกำไรรายวัน</h5>
    <div class="section-subtitle">แสดงเฉพาะข้อมูลในช่วงวันที่ที่เลือก</div>

    <?php if (count($labels) > 0): ?>
        <canvas id="salesChart" height="90"></canvas>
    <?php else: ?>
        <div class="empty-text">ยังไม่มีข้อมูลขายในช่วงวันที่ที่เลือก</div>
    <?php endif; ?>
</div>

<div class="row">
    <div class="col-lg-6 mb-4">
        <div class="table-card h-100">
            <h5 class="section-title">สินค้าขายดี Top 10</h5>
            <div class="section-subtitle">เรียงจากจำนวนขายมากที่สุด</div>

            <div class="table-wrap compact-rank-wrap">
                <table class="table table-bordered table-hover align-middle compact-rank-table compact-product-table">
                    <thead>
                    <tr>
                        <th class="text-center">อันดับ</th>
                        <th>รหัสสินค้า</th>
                        <th>สินค้า</th>
                        <th class="num">จำนวนขาย</th>
                        <th class="num">ยอดขาย</th>
                        <th class="num">กำไร</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php foreach($topProducts as $index => $p): ?>
                    <tr>
                        <td class="text-center"><span class="rank-pill">#<?= $index + 1 ?></span></td>
                        <td><?= e($p['code']) ?></td>
                        <td><?= e($p['name']) ?></td>
                        <td class="num"><?= number_format($p['total_qty'], 0) ?></td>
                        <td class="num"><?= money($p['total_sales']) ?></td>
                        <td class="num"><?= money($p['total_profit']) ?></td>
                    </tr>
                    <?php endforeach; ?>

                    <?php if(count($topProducts) == 0): ?>
                    <tr>
                        <td colspan="6" class="empty-text">ยังไม่มีข้อมูลขายสินค้าในช่วงวันที่นี้</td>
                    </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6 mb-4">
        <div class="table-card h-100">
            <h5 class="section-title">ลูกค้าซื้อสูงสุด Top 10</h5>
            <div class="section-subtitle">อ้างอิงจากยอดซื้อในช่วงวันที่ที่เลือก</div>

            <div class="table-wrap compact-rank-wrap">
                <table class="table table-bordered table-hover align-middle compact-rank-table compact-customer-table">
                    <thead>
                    <tr>
                        <th class="text-center">อันดับ</th>
                        <th>ลูกค้า</th>
                        <th>เบอร์</th>
                        <th class="num">จำนวนบิล</th>
                        <th class="num">ยอดซื้อ</th>
                        <th class="num">กำไร</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php foreach($topCustomers as $index => $c): ?>
                    <tr>
                        <td class="text-center"><span class="rank-pill">#<?= $index + 1 ?></span></td>
                        <td>
                            <strong><?= e($c['customer_name'] ?: 'ลูกค้าทั่วไป') ?></strong><br>
                            <span class="badge-soft">รหัส: <?= e($c['customer_code']) ?></span>
                        </td>
                        <td><?= e($c['phone']) ?></td>
                        <td class="num"><?= number_format($c['total_orders'], 0) ?></td>
                        <td class="num"><?= money($c['total_sales']) ?></td>
                        <td class="num"><?= money($c['total_profit']) ?></td>
                    </tr>
                    <?php endforeach; ?>

                    <?php if(count($topCustomers) == 0): ?>
                    <tr>
                        <td colspan="6" class="empty-text">ยังไม่มีข้อมูลลูกค้าในช่วงวันที่นี้</td>
                    </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="table-card">
    <h5 class="section-title">จังหวัดที่มีลูกค้าในระบบมากที่สุด Top 3</h5>
    <div class="section-subtitle">นับจากฐานข้อมูลลูกค้าที่ Active ทั้งหมด</div>

    <div class="row">
        <?php foreach($topProvinces as $index => $p): ?>
        <div class="col-md-4 mb-3">
            <?php if ($provincePageExists): ?>
                <a class="province-link" href="customers_by_province.php?province=<?= urlencode($p['province']) ?>">
            <?php endif; ?>

            <div class="province-rank-card">
                <div class="medal">
                    <?= $index == 0 ? '🥇' : ($index == 1 ? '🥈' : '🥉') ?>
                </div>

                <h5><?= e($p['province']) ?></h5>
                <h3><?= number_format($p['total_customers'], 0) ?></h3>
                <div class="text-muted">ลูกค้า</div>
                <?php if ($provincePageExists): ?>
                    <div class="mt-2 text-primary fw-bold">คลิกดูรายชื่อลูกค้า</div>
                <?php endif; ?>
            </div>

            <?php if ($provincePageExists): ?>
                </a>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>

        <?php if(count($topProvinces) == 0): ?>
        <div class="col-12">
            <div class="empty-text">ยังไม่มีข้อมูลจังหวัดลูกค้า</div>
        </div>
        <?php endif; ?>
    </div>
</div>

<div class="table-card">
    <h5 class="section-title">บิลขายล่าสุดในช่วงที่เลือก</h5>
    <div class="section-subtitle">แสดง 10 บิลล่าสุด เพื่อช่วยตรวจสอบรายงาน</div>

    <div class="table-wrap">
        <table class="table table-bordered table-hover align-middle">
            <thead>
            <tr>
                <th>เลขบิล</th>
                <th>วันที่ขาย</th>
                <th>ลูกค้า</th>
                <th class="num">ยอดขาย</th>
                <th class="num">กำไร</th>
                <th>จัดการ</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($recentSales as $sale): ?>
                <tr>
                    <td>#<?= e($sale['id']) ?></td>
                    <td><?= thaiDate(substr($sale['sale_date'], 0, 10)) ?></td>
                    <td>
                        <strong><?= e($sale['customer_name']) ?></strong><br>
                        <span class="badge-soft">รหัส: <?= e($sale['customer_code']) ?></span>
                    </td>
                    <td class="num"><?= money($sale['total_amount']) ?></td>
                    <td class="num"><?= money($sale['total_profit']) ?></td>
                    <td>
                        <a class="btn btn-primary btn-sm" href="sale_detail.php?id=<?= e($sale['id']) ?>">
                            ดูบิล
                        </a>
                    </td>
                </tr>
            <?php endforeach; ?>

            <?php if(count($recentSales) == 0): ?>
                <tr>
                    <td colspan="6" class="empty-text">ยังไม่มีบิลขายในช่วงวันที่นี้</td>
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

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<?php if (count($labels) > 0): ?>
<script>
const ctx = document.getElementById('salesChart');

new Chart(ctx, {
    type: 'line',
    data: {
        labels: <?= json_encode($labels, JSON_UNESCAPED_UNICODE) ?>,
        datasets: [
            {
                label: 'ยอดขาย',
                data: <?= json_encode($salesValues) ?>,
                borderWidth: 3,
                tension: 0.3
            },
            {
                label: 'กำไร',
                data: <?= json_encode($profitValues) ?>,
                borderWidth: 3,
                tension: 0.3
            },
            {
                label: 'จำนวนบิล',
                data: <?= json_encode($billValues) ?>,
                borderWidth: 2,
                tension: 0.3,
                yAxisID: 'y1'
            }
        ]
    },
    options: {
        responsive: true,
        interaction: {
            mode: 'index',
            intersect: false
        },
        scales: {
            y: {
                beginAtZero: true
            },
            y1: {
                beginAtZero: true,
                position: 'right',
                grid: {
                    drawOnChartArea: false
                }
            }
        }
    }
});
</script>
<?php endif; ?>

</body>
</html>
