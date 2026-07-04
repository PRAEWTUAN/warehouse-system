<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'manager', 'sales', 'warehouse']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

$role = $_SESSION['role'] ?? '';

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function tableExists(PDO $pdo, string $tableName): bool {
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$tableName]);
        return (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

function getColumns(PDO $pdo, string $tableName): array {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM {$tableName}");
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'Field');
    } catch (Exception $e) {
        return [];
    }
}

function hasColumn(array $columns, string $column): bool {
    return in_array($column, $columns, true);
}

function thaiDateShort($date): string {
    if (empty($date) || $date === '0000-00-00') {
        return '-';
    }

    $timestamp = strtotime($date);
    if (!$timestamp) {
        return '-';
    }

    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543);
}

function pickExistingPage(array $pages, string $fallback): string {
    foreach ($pages as $page) {
        if (file_exists($page)) {
            return $page;
        }
    }

    return $fallback;
}

$customerColumns = getColumns($pdo, 'customers');
$salesColumns = tableExists($pdo, 'sales') ? getColumns($pdo, 'sales') : [];

$hasStatus = hasColumn($customerColumns, 'status');
$hasCustomerName = hasColumn($customerColumns, 'customer_name');
$hasName = hasColumn($customerColumns, 'name');
$hasCustomerCode = hasColumn($customerColumns, 'customer_code');
$hasCreatedAt = hasColumn($customerColumns, 'created_at');

$addCustomerPage = pickExistingPage(['customer_add.php', 'add_customer.php'], 'customer_add.php');
$editCustomerPage = pickExistingPage(['customer_edit.php', 'edit_customer.php'], 'customer_edit.php');
$deleteCustomerPage = pickExistingPage(['delete_customer.php'], 'delete_customer.php');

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

$selectedProvince = trim($_GET['province'] ?? '');
$search = trim($_GET['search'] ?? '');
$sort = trim($_GET['sort'] ?? 'latest');

$baseWhere = [];
$baseParams = [];

if ($hasStatus) {
    $baseWhere[] = "c.status = 'active'";
}

$whereSql = count($baseWhere) > 0 ? 'WHERE ' . implode(' AND ', $baseWhere) : '';

$totalCustomersStmt = $pdo->prepare("SELECT COUNT(*) FROM customers c {$whereSql}");
$totalCustomersStmt->execute($baseParams);
$totalCustomers = (int)$totalCustomersStmt->fetchColumn();

$provinceCountSql = "
    SELECT c.province, COUNT(*) AS total_customers
    FROM customers c
    {$whereSql}
";

$provinceCountSql .= ($whereSql === '' ? 'WHERE' : 'AND') . " c.province IS NOT NULL AND c.province != ''
    GROUP BY c.province
";

$countStmt = $pdo->prepare($provinceCountSql);
$countStmt->execute($baseParams);

$dbCounts = [];
foreach ($countStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $dbCounts[$row['province']] = (int)$row['total_customers'];
}

$provinceSummary = [];
foreach ($thaiProvinces as $province) {
    $provinceSummary[] = [
        'province' => $province,
        'total_customers' => $dbCounts[$province] ?? 0
    ];
}

usort($provinceSummary, function($a, $b) {
    if ($a['total_customers'] === $b['total_customers']) {
        return strcmp($a['province'], $b['province']);
    }

    return $b['total_customers'] <=> $a['total_customers'];
});

$provinceWithCustomers = 0;
$topProvince = '-';
$topProvinceCount = 0;

foreach ($provinceSummary as $p) {
    if ($p['total_customers'] > 0) {
        $provinceWithCustomers++;
    }

    if ($p['total_customers'] > $topProvinceCount) {
        $topProvince = $p['province'];
        $topProvinceCount = $p['total_customers'];
    }
}

$nameExprParts = [];
if ($hasCustomerName) {
    $nameExprParts[] = "NULLIF(c.customer_name, '')";
}
if ($hasName) {
    $nameExprParts[] = "NULLIF(c.name, '')";
}

$displayNameExpr = count($nameExprParts) > 0
    ? "COALESCE(" . implode(', ', $nameExprParts) . ", 'ไม่ระบุชื่อ')"
    : "'ไม่ระบุชื่อ'";

$customerCodeSelect = $hasCustomerCode
    ? "c.customer_code AS customer_code"
    : "CONCAT('C', LPAD(c.id, 5, '0')) AS customer_code";

$optionalSelects = [
    hasColumn($customerColumns, 'phone') ? "c.phone" : "'' AS phone",
    hasColumn($customerColumns, 'address') ? "c.address" : "'' AS address",
    hasColumn($customerColumns, 'province') ? "c.province" : "'' AS province",
    hasColumn($customerColumns, 'district') ? "c.district" : "'' AS district",
    hasColumn($customerColumns, 'subdistrict') ? "c.subdistrict" : "'' AS subdistrict",
    hasColumn($customerColumns, 'zipcode') ? "c.zipcode" : "'' AS zipcode",
    $hasCreatedAt ? "c.created_at" : "NULL AS created_at"
];

$canJoinSales = tableExists($pdo, 'sales')
    && hasColumn($salesColumns, 'customer_id')
    && hasColumn($salesColumns, 'id')
    && hasColumn($salesColumns, 'total_amount');

$salesJoin = "";
$salesSelect = "
    0 AS total_orders,
    0 AS total_purchase,
    NULL AS last_sale_date
";

if ($canJoinSales) {
    $lastSaleExpr = hasColumn($salesColumns, 'sale_date') ? "MAX(sale_date)" : "NULL";

    $salesJoin = "
        LEFT JOIN (
            SELECT
                customer_id,
                COUNT(id) AS total_orders,
                COALESCE(SUM(total_amount), 0) AS total_purchase,
                {$lastSaleExpr} AS last_sale_date
            FROM sales
            WHERE customer_id IS NOT NULL
            GROUP BY customer_id
        ) sale_sum ON sale_sum.customer_id = c.id
    ";

    $salesSelect = "
        COALESCE(sale_sum.total_orders, 0) AS total_orders,
        COALESCE(sale_sum.total_purchase, 0) AS total_purchase,
        sale_sum.last_sale_date AS last_sale_date
    ";
}

$listWhere = $baseWhere;
$listParams = $baseParams;

if ($selectedProvince !== '') {
    $listWhere[] = "c.province = ?";
    $listParams[] = $selectedProvince;
}

if ($search !== '') {
    $searchableColumns = [];
    foreach (['customer_code', 'customer_name', 'name', 'phone', 'address', 'subdistrict', 'district', 'province', 'zipcode'] as $column) {
        if (hasColumn($customerColumns, $column)) {
            $searchableColumns[] = "c.{$column} LIKE ?";
        }
    }

    if (count($searchableColumns) > 0) {
        $listWhere[] = '(' . implode(' OR ', $searchableColumns) . ')';
        $keyword = "%{$search}%";
        foreach ($searchableColumns as $_) {
            $listParams[] = $keyword;
        }
    }
}

$listWhereSql = count($listWhere) > 0 ? 'WHERE ' . implode(' AND ', $listWhere) : '';

$orderSql = "c.id DESC";
if ($sort === 'province') {
    $orderSql = "c.province ASC, customer_code ASC, c.id ASC";
} elseif ($sort === 'purchase') {
    $orderSql = "total_purchase DESC, total_orders DESC, c.id DESC";
} elseif ($sort === 'code') {
    $orderSql = "customer_code ASC, c.id ASC";
}

$limitSql = "";
if ($search === '' && $selectedProvince === '') {
    $limitSql = "LIMIT 50";
}

$customersSql = "
    SELECT
        c.id,
        {$customerCodeSelect},
        {$displayNameExpr} AS display_name,
        " . implode(",\n        ", $optionalSelects) . ",
        {$salesSelect}
    FROM customers c
    {$salesJoin}
    {$listWhereSql}
    ORDER BY {$orderSql}
    {$limitSql}
";

$stmt = $pdo->prepare($customersSql);
$stmt->execute($listParams);
$customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

$visibleCustomerCount = count($customers);

function buildUrl(array $params): string {
    $query = array_merge($_GET, $params);

    foreach ($query as $key => $value) {
        if ($value === '' || $value === null) {
            unset($query[$key]);
        }
    }

    return 'customers.php' . (count($query) > 0 ? '?' . http_build_query($query) : '');
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>ลูกค้า</title>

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

.breadcrumb-text {
    color:#6b7280;
    font-size:13px;
    margin-bottom:8px;
}

.breadcrumb-text a {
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
}

.page-subtitle {
    color:#6b7280;
    margin-top:6px;
    line-height:1.6;
}

.top-actions {
    display:flex;
    gap:8px;
    flex-wrap:wrap;
    justify-content:flex-end;
}

.card-box,
.summary-card,
.table-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:18px;
    box-shadow:0 6px 18px rgba(15,23,42,.05);
}

.card-box,
.table-card {
    padding:12px;
}

.summary-grid {
    display:grid;
    grid-template-columns:repeat(4, 1fr);
    gap:10px;
    margin-bottom:10px;
}

.summary-card {
    padding:12px;
}

.summary-label {
    color:#6b7280;
    font-size:13px;
    font-weight:800;
}

.summary-value {
    font-size:24px;
    font-weight:900;
    margin-top:2px;
}

.search-row {
    display:grid;
    grid-template-columns:1fr 180px auto auto;
    gap:10px;
    align-items:end;
}

.form-control,
.form-select,
.btn {
    border-radius:10px;
}

.btn {
    font-weight:700;
}

.province-grid {
    display:grid;
    grid-template-columns:repeat(11, 1fr);
    gap:6px;
    max-height:190px;
    overflow:auto;
    padding-right:4px;
}

.province-card {
    display:block;
    text-decoration:none;
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:10px;
    padding:7px 8px;
    color:#111827;
    transition:.15s;
    height:100%;
}

.province-card:hover {
    transform:translateY(-2px);
    box-shadow:0 8px 20px rgba(15,23,42,.08);
}

.province-card.active {
    border:2px solid #2563eb;
    background:#eff6ff;
}

.province-name {
    font-weight:800;
    font-size:12px;
    min-height:0;
    white-space:nowrap;
    overflow:hidden;
    text-overflow:ellipsis;
}

.customer-count {
    font-size:18px;
    font-weight:900;
    margin-top:1px;
    line-height:1.1;
}

.province-card .text-muted {
    font-size:11px;
    line-height:1.1;
}

.table-wrap {
    width:100%;
    overflow:auto;
    border:1px solid #e5e7eb;
    border-radius:14px;
    max-height:500px;
}

.customer-table {
    width:100%;
    min-width:1120px;
    margin:0;
    font-size:13px;
}

.customer-table thead th {
    position:sticky;
    top:0;
    z-index:5;
    background:#111827;
    color:#ffffff;
    white-space:nowrap;
    vertical-align:middle;
}

.customer-table th,
.customer-table td {
    padding:7px 8px;
}

.customer-table td {
    vertical-align:middle;
    background:#ffffff;
}

.customer-main {
    font-weight:900;
    color:#111827;
}

.customer-sub {
    font-size:13px;
    color:#6b7280;
    margin-top:3px;
}

.address-text {
    max-width:320px;
    white-space:normal;
    line-height:1.3;
}

.num {
    text-align:right;
    white-space:nowrap;
    font-variant-numeric:tabular-nums;
}

.pill {
    display:inline-flex;
    align-items:center;
    gap:4px;
    border-radius:999px;
    padding:4px 8px;
    font-size:12px;
    font-weight:900;
}

.pill-blue { background:#eff6ff; color:#1d4ed8; }
.pill-green { background:#dcfce7; color:#166534; }
.pill-gray { background:#f3f4f6; color:#4b5563; }

.empty-box {
    text-align:center;
    padding:44px 16px;
    color:#6b7280;
    font-weight:700;
}

.action-col {
    width:148px;
    min-width:148px;
    max-width:148px;
}

.actions {
    display:flex;
    align-items:center;
    gap:4px;
    width:100%;
    flex-wrap:nowrap;
}

.actions .btn {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    width:auto;
    min-width:38px;
    padding:4px 7px;
    font-size:11px;
    line-height:1.1;
    white-space:nowrap;
    text-align:center;
}

.notice-box {
    background:#f8fafc;
    border:1px solid #e5e7eb;
    color:#4b5563;
    border-radius:14px;
    padding:10px 12px;
    line-height:1.45;
    margin-bottom:10px;
}

.compact-note {
    font-size:13px;
}

@media print {
    .no-print,
    .sidebar-modern,
    .col-md-2 {
        display:none !important;
    }

    .col-md-10 {
        width:100% !important;
    }

    body {
        background:#ffffff;
    }

    .table-wrap {
        max-height:none;
        overflow:visible;
        border:0;
    }
}

@media (max-width:1200px) {
    .province-grid {
        grid-template-columns:repeat(7, 1fr);
    }
}

@media (max-width:992px) {
    .page-header,
    .search-row {
        grid-template-columns:1fr;
        flex-direction:column;
    }

    .summary-grid {
        grid-template-columns:repeat(2, 1fr);
    }

    .province-grid {
        grid-template-columns:repeat(4, 1fr);
    }
}

@media (max-width:576px) {
    .summary-grid,
    .province-grid {
        grid-template-columns:1fr;
    }
}
</style>
</head>

<body>

<div class="container-fluid">
<div class="row">

<div class="col-md-2 p-0 no-print">
    <?php include 'sidebar.php'; ?>
</div>

<div class="col-md-10">
<div class="container page-wrap mt-3 mb-4">

<div class="breadcrumb-text no-print">
    <a href="index.php">ภาพรวมคลังสินค้า</a> / ลูกค้า
</div>

<div class="page-header">
    <div>
        <h1 class="page-title">ลูกค้า</h1>
        <div class="page-subtitle">
            ค้นหาลูกค้าด้วยชื่อ เบอร์โทร รหัสลูกค้า หรือจังหวัด และดูจำนวนลูกค้าแยกตาม 77 จังหวัด
        </div>
    </div>

    <div class="top-actions no-print">
        <a class="btn btn-primary" href="<?= e($addCustomerPage) ?>">
            + เพิ่มลูกค้า
        </a>

        <button class="btn btn-outline-secondary" onclick="window.print()">
            พิมพ์หน้านี้
        </button>

        <a class="btn btn-outline-secondary" href="index.php">
            กลับ Dashboard
        </a>
    </div>
</div>

<div class="summary-grid">
    <div class="summary-card">
        <div class="summary-label">ลูกค้าทั้งหมด</div>
        <div class="summary-value"><?= number_format($totalCustomers) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">จังหวัดที่มีลูกค้า</div>
        <div class="summary-value"><?= number_format($provinceWithCustomers) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">จังหวัดลูกค้ามากสุด</div>
        <div class="summary-value" style="font-size:22px;"><?= e($topProvince) ?></div>
        <div class="text-muted"><?= number_format($topProvinceCount) ?> ลูกค้า</div>
    </div>

    <div class="summary-card">
        <div class="summary-label">รายการที่แสดง</div>
        <div class="summary-value"><?= number_format($visibleCustomerCount) ?></div>
    </div>
</div>

<div class="notice-box no-print compact-note">
    หน้านี้ใช้สำหรับค้นหาลูกค้า ดูลูกค้าตามจังหวัด และเข้าดูประวัติการซื้อได้เร็วขึ้น
    ถ้ายังไม่เลือกจังหวัดหรือค้นหา ระบบจะแสดงลูกค้าล่าสุด 50 รายการก่อน
</div>

<div class="card-box mb-4 no-print">
    <form method="get">
        <div class="search-row">
            <div>
                <label class="fw-bold mb-2">ค้นหาลูกค้า</label>
                <input
                    type="text"
                    name="search"
                    class="form-control"
                    placeholder="ค้นหาจากรหัสลูกค้า ชื่อ เบอร์โทร ที่อยู่ ตำบล อำเภอ จังหวัด"
                    value="<?= e($search) ?>">
            </div>

            <div>
                <label class="fw-bold mb-2">เรียงลำดับ</label>
                <select class="form-select" name="sort">
                    <option value="latest" <?= $sort === 'latest' ? 'selected' : '' ?>>ล่าสุดก่อน</option>
                    <option value="code" <?= $sort === 'code' ? 'selected' : '' ?>>รหัสลูกค้า</option>
                    <option value="province" <?= $sort === 'province' ? 'selected' : '' ?>>จังหวัด</option>
                    <option value="purchase" <?= $sort === 'purchase' ? 'selected' : '' ?>>ยอดซื้อสูงสุด</option>
                </select>
            </div>

            <button class="btn btn-primary" type="submit">
                ค้นหา
            </button>

            <a class="btn btn-outline-secondary" href="customers.php">
                ล้างค้นหา
            </a>
        </div>

        <?php if ($selectedProvince !== ''): ?>
            <input type="hidden" name="province" value="<?= e($selectedProvince) ?>">
        <?php endif; ?>
    </form>
</div>

<div class="card-box mb-4 no-print">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <h5 class="mb-1">จังหวัดทั้งหมด</h5>
            <div class="text-muted">กดจังหวัดเพื่อดูรายชื่อลูกค้า จังหวัดที่มีลูกค้าเยอะจะแสดงก่อน</div>
        </div>

        <span class="pill pill-blue">77 จังหวัด</span>
    </div>

    <div class="province-grid">
        <?php foreach($provinceSummary as $p): ?>
            <a
                class="province-card <?= $selectedProvince === $p['province'] ? 'active' : '' ?>"
                href="<?= e(buildUrl(['province' => $p['province']])) ?>#customer-list">
                <div class="province-name"><?= e($p['province']) ?></div>
                <div class="customer-count"><?= number_format($p['total_customers']) ?></div>
                <div class="text-muted">ลูกค้า</div>
            </a>
        <?php endforeach; ?>
    </div>
</div>

<div class="table-card" id="customer-list">
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
        <div>
            <h5 class="mb-1">
                <?php if ($search !== ''): ?>
                    ผลการค้นหา: <?= e($search) ?>
                <?php elseif ($selectedProvince !== ''): ?>
                    รายชื่อลูกค้าจังหวัด <?= e($selectedProvince) ?>
                <?php else: ?>
                    ลูกค้าล่าสุด
                <?php endif; ?>
            </h5>

            <div class="text-muted">
                แสดง <?= number_format($visibleCustomerCount) ?> รายการ
                <?php if ($search === '' && $selectedProvince === ''): ?>
                    จากลูกค้าล่าสุด 50 รายการ
                <?php endif; ?>
            </div>
        </div>

        <div class="no-print d-flex gap-2 flex-wrap">
            <?php if ($selectedProvince !== '' || $search !== ''): ?>
                <a class="btn btn-outline-secondary btn-sm" href="customers.php#customer-list">
                    ดูลูกค้าล่าสุด
                </a>
            <?php endif; ?>

            <a class="btn btn-primary btn-sm" href="<?= e($addCustomerPage) ?>">
                + เพิ่มลูกค้า
            </a>
        </div>
    </div>

    <div class="table-wrap">
        <table class="table table-bordered table-hover customer-table align-middle">
            <thead>
                <tr>
                    <th>รหัสลูกค้า</th>
                    <th>ชื่อลูกค้า</th>
                    <th>เบอร์โทร</th>
                    <th>ที่อยู่</th>
                    <th>จังหวัด</th>
                    <th class="text-end">จำนวนบิล</th>
                    <th class="text-end">ยอดซื้อรวม</th>
                    <th>ซื้อล่าสุด</th>
                    <th class="no-print action-col">จัดการ</th>
                </tr>
            </thead>

            <tbody>
                <?php foreach($customers as $c): ?>
                    <?php
                        $addressParts = [];
                        if (!empty($c['address'])) $addressParts[] = $c['address'];
                        if (!empty($c['subdistrict'])) $addressParts[] = 'ต.' . $c['subdistrict'];
                        if (!empty($c['district'])) $addressParts[] = 'อ.' . $c['district'];
                        if (!empty($c['province'])) $addressParts[] = 'จ.' . $c['province'];
                        if (!empty($c['zipcode'])) $addressParts[] = $c['zipcode'];

                        $addressText = count($addressParts) > 0 ? implode(' ', $addressParts) : '-';
                        $salesKeyword = !empty($c['phone']) ? $c['phone'] : $c['customer_code'];
                    ?>

                    <tr>
                        <td>
                            <span class="pill pill-gray"><?= e($c['customer_code']) ?></span>
                        </td>

                        <td>
                            <div class="customer-main"><?= e($c['display_name']) ?></div>
                            <div class="customer-sub">ID: <?= e($c['id']) ?></div>
                        </td>

                        <td><?= !empty($c['phone']) ? e($c['phone']) : '-' ?></td>

                        <td class="address-text"><?= e($addressText) ?></td>

                        <td>
                            <?php if (!empty($c['province'])): ?>
                                <a class="pill pill-blue text-decoration-none" href="<?= e(buildUrl(['province' => $c['province'], 'search' => ''])) ?>#customer-list">
                                    <?= e($c['province']) ?>
                                </a>
                            <?php else: ?>
                                <span class="text-muted">ไม่ระบุ</span>
                            <?php endif; ?>
                        </td>

                        <td class="num"><?= number_format((int)($c['total_orders'] ?? 0)) ?></td>

                        <td class="num">
                            <strong><?= number_format((float)($c['total_purchase'] ?? 0), 2) ?></strong>
                        </td>

                        <td><?= thaiDateShort($c['last_sale_date'] ?? null) ?></td>

                        <td class="no-print action-col">
                            <div class="actions">
                                <a class="btn btn-primary btn-sm" title="ดูประวัติซื้อ" href="sales.php?keyword=<?= urlencode($salesKeyword) ?>">
                                    ซื้อ
                                </a>

                                <a class="btn btn-warning btn-sm" title="แก้ไขลูกค้า" href="<?= e($editCustomerPage) ?>?id=<?= e($c['id']) ?>">
                                    แก้
                                </a>

                                <?php if ($role === 'admin' && file_exists($deleteCustomerPage)): ?>
                                    <a
                                        class="btn btn-outline-danger btn-sm"
                                        href="<?= e($deleteCustomerPage) ?>?id=<?= e($c['id']) ?>"
                                        onclick="return confirm('ต้องการลบหรือปิดใช้งานลูกค้านี้ใช่ไหม? การลบอาจกระทบประวัติการขาย ควรใช้การปิดใช้งานแทนถ้าระบบรองรับ')" title="ลบลูกค้า">
                                        ลบ
                                    </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>

                <?php if(count($customers) === 0): ?>
                    <tr>
                        <td colspan="9" class="empty-box">
                            ไม่พบข้อมูลลูกค้า<br>
                            <span class="text-muted">ลองเปลี่ยนคำค้นหา เลือกจังหวัดอื่น หรือเพิ่มลูกค้าใหม่</span>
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
