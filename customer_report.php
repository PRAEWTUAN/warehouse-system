<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'sales', 'manager']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

$keyword = trim($_GET['keyword'] ?? '');
$provinceFilter = trim($_GET['province'] ?? '');
$startDate = trim($_GET['start_date'] ?? date('Y-m-01'));
$endDate = trim($_GET['end_date'] ?? date('Y-m-d'));
$customerType = trim($_GET['customer_type'] ?? 'buyers');
$sort = trim($_GET['sort'] ?? 'spent_desc');

$thaiProvinces = [
    "กรุงเทพมหานคร","กระบี่","กาญจนบุรี","กาฬสินธุ์","กำแพงเพชร","ขอนแก่น","จันทบุรี","ฉะเชิงเทรา",
    "ชลบุรี","ชัยนาท","ชัยภูมิ","ชุมพร","เชียงราย","เชียงใหม่","ตรัง","ตราด","ตาก","นครนายก",
    "นครปฐม","นครพนม","นครราชสีมา","นครศรีธรรมราช","นครสวรรค์","นนทบุรี","นราธิวาส","น่าน",
    "บึงกาฬ","บุรีรัมย์","ปทุมธานี","ประจวบคีรีขันธ์","ปราจีนบุรี","ปัตตานี","พระนครศรีอยุธยา",
    "พะเยา","พังงา","พัทลุง","พิจิตร","พิษณุโลก","เพชรบุรี","เพชรบูรณ์","แพร่","ภูเก็ต",
    "มหาสารคาม","มุกดาหาร","แม่ฮ่องสอน","ยโสธร","ยะลา","ร้อยเอ็ด","ระนอง","ระยอง","ราชบุรี",
    "ลพบุรี","ลำปาง","ลำพูน","เลย","ศรีสะเกษ","สกลนคร","สงขลา","สตูล","สมุทรปราการ",
    "สมุทรสงคราม","สมุทรสาคร","สระแก้ว","สระบุรี","สิงห์บุรี","สุโขทัย","สุพรรณบุรี",
    "สุราษฎร์ธานี","สุรินทร์","หนองคาย","หนองบัวลำภู","อ่างทอง","อำนาจเจริญ","อุดรธานี",
    "อุตรดิตถ์","อุทัยธานี","อุบลราชธานี"
];

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function tableColumns($pdo, $table) {
    static $cache = [];

    if (isset($cache[$table])) {
        return $cache[$table];
    }

    $cache[$table] = [];

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM {$table}");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cache[$table][$row['Field']] = true;
        }
    } catch (Exception $e) {
        $cache[$table] = [];
    }

    return $cache[$table];
}

function hasColumn($pdo, $table, $column) {
    $columns = tableColumns($pdo, $table);
    return isset($columns[$column]);
}

function thaiDate($date) {
    if (!$date || $date === '0000-00-00') {
        return '-';
    }

    $ts = strtotime($date);
    if (!$ts) {
        return '-';
    }

    return date('d/m/', $ts) . (date('Y', $ts) + 543);
}

function buildUrl($extra = []) {
    $params = array_merge($_GET, $extra);
    return 'customer_report.php?' . http_build_query($params);
}

function buildAddressText($row) {
    $parts = [];

    if (!empty($row['address'])) {
        $parts[] = $row['address'];
    }

    if (!empty($row['subdistrict'])) {
        $parts[] = 'ต.' . $row['subdistrict'];
    }

    if (!empty($row['district'])) {
        $parts[] = 'อ.' . $row['district'];
    }

    if (!empty($row['province'])) {
        $parts[] = 'จ.' . $row['province'];
    }

    if (!empty($row['zipcode'])) {
        $parts[] = $row['zipcode'];
    }

    return count($parts) > 0 ? implode(' ', $parts) : '-';
}

if ($startDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
    $startDate = date('Y-m-01');
}

if ($endDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
    $endDate = date('Y-m-d');
}

if ($startDate > $endDate) {
    $tmp = $startDate;
    $startDate = $endDate;
    $endDate = $tmp;
}

$customerHasName = hasColumn($pdo, 'customers', 'name');
$customerHasCustomerName = hasColumn($pdo, 'customers', 'customer_name');
$customerHasStatus = hasColumn($pdo, 'customers', 'status');

$nameParts = [];
if ($customerHasCustomerName) {
    $nameParts[] = "NULLIF(c.customer_name, '')";
}
if ($customerHasName) {
    $nameParts[] = "NULLIF(c.name, '')";
}

if (count($nameParts) > 0) {
    $customerNameExpr = "COALESCE(" . implode(", ", $nameParts) . ", '-')";
} else {
    $customerNameExpr = "'-'";
}

$selectColumns = [
    "c.id",
    hasColumn($pdo, 'customers', 'customer_code') ? "c.customer_code" : "CONCAT('C', LPAD(c.id, 5, '0')) AS customer_code",
    "{$customerNameExpr} AS real_customer_name",
    hasColumn($pdo, 'customers', 'phone') ? "c.phone" : "'' AS phone",
    hasColumn($pdo, 'customers', 'address') ? "c.address" : "'' AS address",
    hasColumn($pdo, 'customers', 'province') ? "c.province" : "'' AS province",
    hasColumn($pdo, 'customers', 'district') ? "c.district" : "'' AS district",
    hasColumn($pdo, 'customers', 'subdistrict') ? "c.subdistrict" : "'' AS subdistrict",
    hasColumn($pdo, 'customers', 'zipcode') ? "c.zipcode" : "'' AS zipcode",
    "COUNT(DISTINCT s.id) AS total_orders",
    "COALESCE(SUM(si.qty), 0) AS total_qty",
    "COALESCE(SUM(si.total_price), 0) AS total_spent",
    "COALESCE(SUM(si.total_cost), 0) AS total_cost",
    "COALESCE(SUM(si.profit), 0) AS total_profit",
    "MAX(s.sale_date) AS last_sale_date"
];

$sql = "
    SELECT
        " . implode(",\n        ", $selectColumns) . "
    FROM customers c
    LEFT JOIN sales s 
        ON c.id = s.customer_id
       AND DATE(s.sale_date) BETWEEN ? AND ?
    LEFT JOIN sale_items si 
        ON s.id = si.sale_id
    WHERE 1 = 1
";

$params = [$startDate, $endDate];

if ($customerHasStatus) {
    $sql .= " AND c.status = 'active' ";
}

if ($keyword !== '') {
    $keywordConditions = [];

    if (hasColumn($pdo, 'customers', 'customer_code')) {
        $keywordConditions[] = "c.customer_code LIKE ?";
    }

    if ($customerHasCustomerName) {
        $keywordConditions[] = "c.customer_name LIKE ?";
    }

    if ($customerHasName) {
        $keywordConditions[] = "c.name LIKE ?";
    }

    if (hasColumn($pdo, 'customers', 'phone')) {
        $keywordConditions[] = "c.phone LIKE ?";
    }

    if (hasColumn($pdo, 'customers', 'address')) {
        $keywordConditions[] = "c.address LIKE ?";
    }

    if (count($keywordConditions) > 0) {
        $sql .= " AND (" . implode(" OR ", $keywordConditions) . ") ";

        $search = "%{$keyword}%";
        foreach ($keywordConditions as $condition) {
            $params[] = $search;
        }
    }
}

if ($provinceFilter !== '' && hasColumn($pdo, 'customers', 'province')) {
    $sql .= " AND c.province = ? ";
    $params[] = $provinceFilter;
}

$groupBy = [
    "c.id",
    hasColumn($pdo, 'customers', 'customer_code') ? "c.customer_code" : "c.id"
];

foreach (['customer_name', 'name', 'phone', 'address', 'province', 'district', 'subdistrict', 'zipcode'] as $column) {
    if (hasColumn($pdo, 'customers', $column)) {
        $groupBy[] = "c.{$column}";
    }
}

$sql .= "
    GROUP BY " . implode(", ", array_unique($groupBy)) . "
";

if ($customerType === 'buyers') {
    $sql .= " HAVING total_orders > 0 ";
} elseif ($customerType === 'no_orders') {
    $sql .= " HAVING total_orders = 0 ";
} else {
    $customerType = 'all';
}

$orderByMap = [
    'spent_desc' => 'total_spent DESC, total_orders DESC',
    'orders_desc' => 'total_orders DESC, total_spent DESC',
    'profit_desc' => 'total_profit DESC, total_spent DESC',
    'last_sale_desc' => 'last_sale_date DESC, total_spent DESC',
    'code_asc' => 'customer_code ASC',
    'province_asc' => 'province ASC, customer_code ASC'
];

if (!isset($orderByMap[$sort])) {
    $sort = 'spent_desc';
}

$sql .= " ORDER BY {$orderByMap[$sort]} ";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalCustomers = count($customers);
$totalOrders = 0;
$totalQty = 0;
$totalSpent = 0;
$totalCost = 0;
$totalProfit = 0;
$buyingCustomers = 0;
$provinceMap = [];

foreach ($customers as $row) {
    $orders = (int)($row['total_orders'] ?? 0);
    $spent = (float)($row['total_spent'] ?? 0);
    $cost = (float)($row['total_cost'] ?? 0);
    $profit = (float)($row['total_profit'] ?? 0);
    $qty = (int)($row['total_qty'] ?? 0);

    $totalOrders += $orders;
    $totalQty += $qty;
    $totalSpent += $spent;
    $totalCost += $cost;
    $totalProfit += $profit;

    if ($orders > 0) {
        $buyingCustomers++;
    }

    $province = trim($row['province'] ?? '');
    if ($province !== '' && $orders > 0) {
        if (!isset($provinceMap[$province])) {
            $provinceMap[$province] = [
                'province' => $province,
                'total_customers' => 0,
                'total_orders' => 0,
                'total_spent' => 0
            ];
        }

        $provinceMap[$province]['total_customers']++;
        $provinceMap[$province]['total_orders'] += $orders;
        $provinceMap[$province]['total_spent'] += $spent;
    }
}

$avgSpentPerCustomer = $buyingCustomers > 0 ? $totalSpent / $buyingCustomers : 0;
$avgSpentPerBill = $totalOrders > 0 ? $totalSpent / $totalOrders : 0;

$topProvinces = array_values($provinceMap);
usort($topProvinces, function($a, $b) {
    return $b['total_spent'] <=> $a['total_spent'];
});
$topProvinces = array_slice($topProvinces, 0, 3);

$editFile = file_exists("customer_edit.php") ? "customer_edit.php" : "edit_customer.php";
$addFile = file_exists("customer_add.php") ? "customer_add.php" : (file_exists("add_customer.php") ? "add_customer.php" : "customer_add.php");

$exportUrl = "export_customer_report.php?keyword=" . urlencode($keyword)
    . "&province=" . urlencode($provinceFilter)
    . "&start_date=" . urlencode($startDate)
    . "&end_date=" . urlencode($endDate)
    . "&customer_type=" . urlencode($customerType)
    . "&sort=" . urlencode($sort);
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>รายงานลูกค้า</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background:#f3f4f6;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}

.page-wrap {
    max-width:1280px;
}

.breadcrumb-mini {
    color:#64748b;
    font-size:13px;
    margin-bottom:8px;
}

.breadcrumb-mini a {
    color:#2563eb;
    text-decoration:none;
    font-weight:700;
}

.page-header {
    display:flex;
    justify-content:space-between;
    align-items:flex-start;
    gap:12px;
    margin-bottom:14px;
}

.page-title {
    font-size:30px;
    font-weight:900;
    margin:0;
}

.page-subtitle {
    color:#6b7280;
    margin-top:4px;
    font-size:14px;
}

.btn {
    border-radius:10px;
    font-weight:800;
}

.card-box {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:16px;
    padding:16px;
    box-shadow:0 6px 18px rgba(15,23,42,.05);
}

.summary-grid {
    display:grid;
    grid-template-columns:repeat(6, 1fr);
    gap:10px;
    margin-bottom:14px;
}

.summary-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:16px;
    padding:14px;
    box-shadow:0 4px 14px rgba(15,23,42,.04);
}

.summary-label {
    color:#64748b;
    font-size:12px;
    font-weight:800;
}

.summary-value {
    font-size:23px;
    font-weight:900;
    margin-top:4px;
}

.filter-grid {
    display:grid;
    grid-template-columns:1.5fr 160px 145px 145px 155px 160px;
    gap:8px;
    align-items:end;
}

.form-label {
    font-weight:800;
    font-size:13px;
    margin-bottom:5px;
}

.form-control,
.form-select {
    border-radius:10px;
    min-height:40px;
}

.quick-filter {
    display:flex;
    gap:7px;
    flex-wrap:wrap;
    margin-top:10px;
}

.filter-pill {
    border:1px solid #e5e7eb;
    background:#f8fafc;
    color:#334155;
    padding:7px 10px;
    border-radius:999px;
    text-decoration:none;
    font-size:13px;
    font-weight:800;
}

.filter-pill.active,
.filter-pill:hover {
    background:#2563eb;
    border-color:#2563eb;
    color:white;
}

.province-grid {
    display:grid;
    grid-template-columns:repeat(3,1fr);
    gap:10px;
}

.province-card {
    border:1px solid #e5e7eb;
    background:#f8fafc;
    border-radius:14px;
    padding:12px;
}

.province-rank {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    width:28px;
    height:28px;
    border-radius:999px;
    background:#2563eb;
    color:white;
    font-weight:900;
    margin-right:6px;
}

.province-name {
    font-weight:900;
}

.province-sub {
    color:#64748b;
    font-size:13px;
    margin-top:4px;
}

.table-scroll {
    width:100%;
    max-height:480px;
    overflow:auto;
    border:1px solid #e5e7eb;
    border-radius:14px;
}

.table-scroll table {
    width:100%;
    min-width:1180px;
    margin-bottom:0;
    border-collapse:separate;
    border-spacing:0;
}

.table-scroll thead th {
    position:sticky;
    top:0;
    z-index:10;
    background:#111827 !important;
    color:#ffffff !important;
    white-space:nowrap;
    font-size:13px;
    vertical-align:middle;
}

.table-scroll th,
.table-scroll td {
    white-space:nowrap;
    vertical-align:middle;
}

.table-scroll tbody td {
    background:#ffffff;
}

.customer-name {
    font-weight:900;
}

.customer-sub {
    color:#64748b;
    font-size:12px;
    margin-top:2px;
}

.address-cell {
    max-width:280px;
    overflow:hidden;
    text-overflow:ellipsis;
}

.num {
    text-align:right;
    white-space:nowrap;
    font-variant-numeric:tabular-nums;
}

.rank-badge {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    min-width:30px;
    padding:5px 7px;
    background:#eef2ff;
    color:#3730a3;
    border-radius:999px;
    font-weight:900;
    font-size:12px;
}

.action-group {
    display:flex;
    gap:5px;
    flex-wrap:nowrap;
}

.action-group .btn {
    padding:5px 9px;
    font-size:12px;
    line-height:1.2;
    white-space:nowrap;
}

.empty-box {
    text-align:center;
    color:#64748b;
    padding:40px 14px;
    font-weight:800;
}

.print-only {
    display:none;
}

@media(max-width:1200px) {
    .summary-grid {
        grid-template-columns:repeat(3, 1fr);
    }

    .filter-grid {
        grid-template-columns:1fr 1fr;
    }

    .province-grid {
        grid-template-columns:1fr;
    }
}

@media(max-width:768px) {
    .page-header {
        display:block;
    }

    .summary-grid {
        grid-template-columns:1fr 1fr;
    }

    .filter-grid {
        grid-template-columns:1fr;
    }
}

@media print {
    .sidebar-col,
    .page-actions,
    .filter-card,
    .no-print {
        display:none !important;
    }

    .print-only {
        display:block;
    }

    body {
        background:white;
    }

    .page-wrap {
        max-width:100%;
    }

    .col-md-10 {
        width:100%;
    }

    .card-box,
    .summary-card {
        box-shadow:none;
    }

    .table-scroll {
        max-height:none;
        overflow:visible;
        border:none;
    }

    .table-scroll table {
        min-width:100%;
        font-size:11px;
    }
}
</style>
</head>

<body>

<div class="container-fluid">
<div class="row">

<div class="col-md-2 p-0 sidebar-col">
    <?php include 'sidebar.php'; ?>
</div>

<div class="col-md-10">
<div class="container page-wrap mt-4 mb-4">

<div class="breadcrumb-mini">
    <a href="index.php">ภาพรวมคลังสินค้า</a> / 
    <a href="customers.php">ลูกค้า</a> / 
    รายงานลูกค้า
</div>

<div class="page-header">
    <div>
        <h1 class="page-title">รายงานลูกค้า</h1>
        <div class="page-subtitle">
            วิเคราะห์ลูกค้าที่ซื้อสินค้า ยอดซื้อรวม จำนวนบิล กำไร และจังหวัดที่สร้างยอดขาย
        </div>
    </div>

    <div class="page-actions d-flex gap-2 flex-wrap">
        <a class="btn btn-primary" href="<?= e($addFile) ?>">
            + เพิ่มลูกค้า
        </a>

        <?php if (file_exists("export_customer_report.php")): ?>
            <a class="btn btn-success" href="<?= e($exportUrl) ?>">
                Export Excel
            </a>
        <?php endif; ?>

        <button class="btn btn-outline-secondary" onclick="window.print()">
            พิมพ์รายงาน
        </button>
    </div>
</div>

<div class="summary-grid">
    <div class="summary-card">
        <div class="summary-label">รายการลูกค้าที่แสดง</div>
        <div class="summary-value"><?= number_format($totalCustomers, 0) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">ลูกค้าที่มีการซื้อ</div>
        <div class="summary-value"><?= number_format($buyingCustomers, 0) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">จำนวนบิลรวม</div>
        <div class="summary-value"><?= number_format($totalOrders, 0) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">ยอดซื้อรวม</div>
        <div class="summary-value"><?= number_format($totalSpent, 2) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">กำไรรวม</div>
        <div class="summary-value <?= $totalProfit >= 0 ? 'text-success' : 'text-danger' ?>">
            <?= number_format($totalProfit, 2) ?>
        </div>
    </div>

    <div class="summary-card">
        <div class="summary-label">เฉลี่ยต่อบิล</div>
        <div class="summary-value"><?= number_format($avgSpentPerBill, 2) ?></div>
    </div>
</div>

<div class="card-box filter-card mb-3">
    <form method="get">

        <div class="filter-grid">
            <div>
                <label class="form-label">ค้นหา</label>
                <input
                    type="text"
                    name="keyword"
                    class="form-control"
                    placeholder="รหัสลูกค้า / ชื่อ / เบอร์โทร / ที่อยู่"
                    value="<?= e($keyword) ?>">
            </div>

            <div>
                <label class="form-label">จังหวัด</label>
                <select name="province" class="form-select">
                    <option value="">ทุกจังหวัด</option>
                    <?php foreach ($thaiProvinces as $province): ?>
                        <option value="<?= e($province) ?>" <?= $provinceFilter === $province ? 'selected' : '' ?>>
                            <?= e($province) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="form-label">วันที่เริ่มต้น</label>
                <input type="date" name="start_date" class="form-control" value="<?= e($startDate) ?>">
            </div>

            <div>
                <label class="form-label">วันที่สิ้นสุด</label>
                <input type="date" name="end_date" class="form-control" value="<?= e($endDate) ?>">
            </div>

            <div>
                <label class="form-label">ประเภทลูกค้า</label>
                <select name="customer_type" class="form-select">
                    <option value="buyers" <?= $customerType === 'buyers' ? 'selected' : '' ?>>เฉพาะที่ซื้อแล้ว</option>
                    <option value="all" <?= $customerType === 'all' ? 'selected' : '' ?>>ลูกค้าทั้งหมด</option>
                    <option value="no_orders" <?= $customerType === 'no_orders' ? 'selected' : '' ?>>ยังไม่เคยซื้อ</option>
                </select>
            </div>

            <div>
                <label class="form-label">เรียงลำดับ</label>
                <select name="sort" class="form-select">
                    <option value="spent_desc" <?= $sort === 'spent_desc' ? 'selected' : '' ?>>ยอดซื้อสูงสุด</option>
                    <option value="orders_desc" <?= $sort === 'orders_desc' ? 'selected' : '' ?>>จำนวนบิลสูงสุด</option>
                    <option value="profit_desc" <?= $sort === 'profit_desc' ? 'selected' : '' ?>>กำไรสูงสุด</option>
                    <option value="last_sale_desc" <?= $sort === 'last_sale_desc' ? 'selected' : '' ?>>ซื้อล่าสุด</option>
                    <option value="code_asc" <?= $sort === 'code_asc' ? 'selected' : '' ?>>รหัสลูกค้า</option>
                    <option value="province_asc" <?= $sort === 'province_asc' ? 'selected' : '' ?>>จังหวัด</option>
                </select>
            </div>
        </div>

        <div class="d-flex gap-2 flex-wrap mt-3">
            <button class="btn btn-primary">
                ค้นหา
            </button>

            <a class="btn btn-outline-secondary" href="customer_report.php">
                รีเซ็ต
            </a>
        </div>

    </form>

    <div class="quick-filter">
        <a class="filter-pill" href="<?= e(buildUrl(['start_date' => date('Y-m-d'), 'end_date' => date('Y-m-d')])) ?>">
            วันนี้
        </a>

        <a class="filter-pill" href="<?= e(buildUrl(['start_date' => date('Y-m-01'), 'end_date' => date('Y-m-d')])) ?>">
            เดือนนี้
        </a>

        <a class="filter-pill" href="<?= e(buildUrl(['start_date' => date('Y-01-01'), 'end_date' => date('Y-m-d')])) ?>">
            ปีนี้
        </a>

        <a class="filter-pill <?= $customerType === 'buyers' ? 'active' : '' ?>" href="<?= e(buildUrl(['customer_type' => 'buyers'])) ?>">
            ลูกค้าที่ซื้อแล้ว
        </a>

        <a class="filter-pill <?= $customerType === 'no_orders' ? 'active' : '' ?>" href="<?= e(buildUrl(['customer_type' => 'no_orders'])) ?>">
            ยังไม่เคยซื้อ
        </a>
    </div>
</div>

<?php if (count($topProvinces) > 0): ?>
<div class="card-box mb-3">
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h5 class="mb-0 fw-bold">จังหวัดที่สร้างยอดซื้อสูงสุด Top 3</h5>
        <span class="text-muted small">คิดจากช่วงวันที่ที่เลือก</span>
    </div>

    <div class="province-grid">
        <?php foreach ($topProvinces as $index => $province): ?>
            <div class="province-card">
                <div>
                    <span class="province-rank"><?= $index + 1 ?></span>
                    <span class="province-name"><?= e($province['province']) ?></span>
                </div>

                <div class="province-sub">
                    ลูกค้า <?= number_format($province['total_customers'], 0) ?> ราย |
                    บิล <?= number_format($province['total_orders'], 0) ?> |
                    ยอดซื้อ <?= number_format($province['total_spent'], 2) ?> บาท
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div class="card-box">

    <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
        <div>
            <h5 class="mb-1 fw-bold">รายละเอียดลูกค้า</h5>
            <div class="text-muted small">
                แสดง <?= number_format($totalCustomers, 0) ?> รายการ |
                ช่วงวันที่ <?= e(thaiDate($startDate)) ?> - <?= e(thaiDate($endDate)) ?>
            </div>
        </div>

        <div class="text-muted small no-print">
            ปุ่ม “ซื้อ” จะพาไปดูประวัติขายของลูกค้ารายนั้น
        </div>
    </div>

    <div class="table-scroll">
        <table class="table table-bordered table-hover align-middle">
            <thead>
                <tr>
                    <th class="text-center">อันดับ</th>
                    <th>รหัสลูกค้า</th>
                    <th>ลูกค้า</th>
                    <th>จังหวัด</th>
                    <th class="text-end">จำนวนบิล</th>
                    <th class="text-end">จำนวนชิ้น</th>
                    <th class="text-end">ยอดซื้อรวม</th>
                    <th class="text-end">ต้นทุน LOT</th>
                    <th class="text-end">กำไร</th>
                    <th class="text-end">เฉลี่ย/บิล</th>
                    <th>ซื้อล่าสุด</th>
                    <th width="135" class="no-print">จัดการ</th>
                </tr>
            </thead>

            <tbody>
            <?php foreach($customers as $index => $c): ?>
                <?php
                    $orders = (int)($c['total_orders'] ?? 0);
                    $spent = (float)($c['total_spent'] ?? 0);
                    $profit = (float)($c['total_profit'] ?? 0);
                    $avgPerBill = $orders > 0 ? $spent / $orders : 0;
                    $saleKeyword = trim(($c['customer_code'] ?? '') ?: ($c['phone'] ?? ''));
                ?>
                <tr>
                    <td class="text-center">
                        <span class="rank-badge">#<?= $index + 1 ?></span>
                    </td>

                    <td><?= e($c['customer_code'] ?? '-') ?></td>

                    <td>
                        <div class="customer-name"><?= e($c['real_customer_name'] ?: '-') ?></div>
                        <div class="customer-sub">
                            เบอร์: <?= e(($c['phone'] ?? '') !== '' ? $c['phone'] : '-') ?>
                        </div>
                        <div class="customer-sub address-cell" title="<?= e(buildAddressText($c)) ?>">
                            <?= e(buildAddressText($c)) ?>
                        </div>
                    </td>

                    <td><?= e(($c['province'] ?? '') !== '' ? $c['province'] : '-') ?></td>

                    <td class="num"><?= number_format($orders, 0) ?></td>
                    <td class="num"><?= number_format((int)($c['total_qty'] ?? 0), 0) ?></td>
                    <td class="num"><?= number_format($spent, 2) ?></td>
                    <td class="num"><?= number_format((float)($c['total_cost'] ?? 0), 2) ?></td>

                    <td class="num">
                        <span class="<?= $profit >= 0 ? 'text-success fw-bold' : 'text-danger fw-bold' ?>">
                            <?= number_format($profit, 2) ?>
                        </span>
                    </td>

                    <td class="num"><?= number_format($avgPerBill, 2) ?></td>

                    <td><?= e(thaiDate($c['last_sale_date'] ?? '')) ?></td>

                    <td class="no-print">
                        <div class="action-group">
                            <a
                                class="btn btn-sm btn-outline-primary"
                                href="sales.php?keyword=<?= urlencode($saleKeyword) ?>">
                                ซื้อ
                            </a>

                            <a
                                class="btn btn-sm btn-warning"
                                href="<?= e($editFile) ?>?id=<?= urlencode($c['id']) ?>">
                                แก้
                            </a>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>

            <?php if(count($customers) === 0): ?>
                <tr>
                    <td colspan="12">
                        <div class="empty-box">
                            ไม่พบรายงานลูกค้าตามเงื่อนไขที่เลือก
                        </div>
                    </td>
                </tr>
            <?php endif; ?>

            <?php if(count($customers) > 0): ?>
                <tr class="table-secondary fw-bold">
                    <td colspan="4" class="text-center">รวม</td>
                    <td class="num"><?= number_format($totalOrders, 0) ?></td>
                    <td class="num"><?= number_format($totalQty, 0) ?></td>
                    <td class="num"><?= number_format($totalSpent, 2) ?></td>
                    <td class="num"><?= number_format($totalCost, 2) ?></td>
                    <td class="num <?= $totalProfit >= 0 ? 'text-success' : 'text-danger' ?>">
                        <?= number_format($totalProfit, 2) ?>
                    </td>
                    <td class="num"><?= number_format($avgSpentPerBill, 2) ?></td>
                    <td colspan="2"></td>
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
