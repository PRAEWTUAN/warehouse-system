<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'sales', 'warehouse', 'manager']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

$role = $_SESSION['role'] ?? '';
$canViewCostProfit = in_array($role, ['admin', 'manager'], true);

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money($value) {
    return number_format((float)($value ?? 0), 2);
}

function qtyText($value) {
    return number_format((float)($value ?? 0), 0);
}

function thaiDateTimeText($dateValue) {
    if (empty($dateValue) || $dateValue === '0000-00-00' || $dateValue === '0000-00-00 00:00:00') {
        return '-';
    }

    $timestamp = strtotime($dateValue);

    if (!$timestamp) {
        return '-';
    }

    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543) . date(' เวลา H:i:s น.', $timestamp);
}

function thaiDateText($dateValue) {
    if (empty($dateValue) || $dateValue === '0000-00-00') {
        return '-';
    }

    $timestamp = strtotime($dateValue);

    if (!$timestamp) {
        return '-';
    }

    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543);
}

function tableColumnExists($pdo, $tableName, $columnName) {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$tableName` LIKE ?");
        $stmt->execute([$columnName]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return false;
    }
}

function sqlColumnOrNull($pdo, $tableName, $columnName, $alias, $tableAlias = '') {
    if (tableColumnExists($pdo, $tableName, $columnName)) {
        $prefix = $tableAlias !== '' ? $tableAlias . '.' : '';
        return $prefix . '`' . $columnName . '` AS `' . $alias . '`';
    }

    return 'NULL AS `' . $alias . '`';
}

$id = $_GET['id'] ?? null;

if (!$id) {
    header("Location: sales.php");
    exit;
}

$customerNameParts = [];
if (tableColumnExists($pdo, 'customers', 'customer_name')) {
    $customerNameParts[] = 'c.`customer_name`';
}
if (tableColumnExists($pdo, 'customers', 'name')) {
    $customerNameParts[] = 'c.`name`';
}
if (tableColumnExists($pdo, 'sales', 'customer_name')) {
    $customerNameParts[] = 's.`customer_name`';
}

$customerNameSql = count($customerNameParts) > 0
    ? 'COALESCE(' . implode(', ', $customerNameParts) . ', \'ลูกค้าทั่วไป\') AS real_customer_name'
    : '\'ลูกค้าทั่วไป\' AS real_customer_name';

$createdAtSql = tableColumnExists($pdo, 'sales', 'created_at')
    ? 's.`created_at` AS created_at'
    : 'NULL AS created_at';

$saleSelectParts = [
    's.*',
    $createdAtSql,
    $customerNameSql,
    sqlColumnOrNull($pdo, 'customers', 'customer_code', 'customer_code', 'c'),
    sqlColumnOrNull($pdo, 'customers', 'phone', 'phone', 'c'),
    sqlColumnOrNull($pdo, 'customers', 'address', 'address', 'c'),
    sqlColumnOrNull($pdo, 'customers', 'province', 'province', 'c'),
    sqlColumnOrNull($pdo, 'customers', 'district', 'district', 'c'),
    sqlColumnOrNull($pdo, 'customers', 'subdistrict', 'subdistrict', 'c'),
    sqlColumnOrNull($pdo, 'customers', 'zipcode', 'zipcode', 'c')
];

$saleStmt = $pdo->prepare("
    SELECT
        " . implode(",\n        ", $saleSelectParts) . "
    FROM sales s
    LEFT JOIN customers c ON s.customer_id = c.id
    WHERE s.id = ?
    LIMIT 1
");
$saleStmt->execute([$id]);
$sale = $saleStmt->fetch(PDO::FETCH_ASSOC);

if (!$sale) {
    header("Location: sales.php");
    exit;
}

$lotBarcodeSql = tableColumnExists($pdo, 'product_lots', 'lot_barcode')
    ? 'pl.`lot_barcode` AS lot_barcode'
    : 'NULL AS lot_barcode';

$lotSalePriceSql = tableColumnExists($pdo, 'product_lots', 'sale_price')
    ? 'pl.`sale_price` AS lot_sale_price'
    : 'NULL AS lot_sale_price';

$lotCostPriceSql = tableColumnExists($pdo, 'product_lots', 'cost_price')
    ? 'pl.`cost_price` AS lot_cost_price'
    : 'NULL AS lot_cost_price';

$itemsStmt = $pdo->prepare("
    SELECT 
        si.*,
        p.code,
        p.name,
        pl.lot_no,
        {$lotBarcodeSql},
        {$lotSalePriceSql},
        {$lotCostPriceSql}
    FROM sale_items si
    JOIN products p ON si.product_id = p.id
    LEFT JOIN product_lots pl ON si.lot_id = pl.id
    WHERE si.sale_id = ?
    ORDER BY si.id ASC
");
$itemsStmt->execute([$id]);
$items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

$customerName = trim($sale['real_customer_name'] ?? '');
if ($customerName === '') {
    $customerName = 'ลูกค้าทั่วไป';
}

$customerCode = trim($sale['customer_code'] ?? '');
$customerPhone = trim($sale['phone'] ?? '');
$customerAddress = trim($sale['address'] ?? '');
$customerProvince = trim($sale['province'] ?? '');
$customerDistrict = trim($sale['district'] ?? '');
$customerSubdistrict = trim($sale['subdistrict'] ?? '');
$customerZipcode = trim($sale['zipcode'] ?? '');

$saleDateText = '-';

if (!empty($sale['created_at'])) {
    $saleDateText = thaiDateTimeText($sale['created_at']);
} elseif (!empty($sale['sale_date'])) {
    $saleDateText = thaiDateText($sale['sale_date']);
}

$totalQty = 0;
$totalItemSales = 0;
$totalItemCost = 0;
$totalItemProfit = 0;

foreach ($items as $index => $item) {
    $qty = (float)($item['qty'] ?? 0);
    $costPrice = (float)($item['cost_price'] ?? $item['unit_cost'] ?? $item['lot_cost_price'] ?? 0);

    /*
        ใช้ราคาขายจาก sale_items เป็นหลัก เพราะเป็นราคาที่ถูกล็อกไว้ตอนขายจริง
        ถ้าบิลเก่าไม่มี sale_items.sale_price / price ให้ fallback ไปใช้ product_lots.sale_price
    */
    $salePrice = (float)($item['sale_price'] ?? $item['price'] ?? $item['unit_price'] ?? $item['lot_sale_price'] ?? 0);
    $totalCost = isset($item['total_cost']) ? (float)$item['total_cost'] : ($qty * $costPrice);
    $totalPrice = isset($item['total_price']) ? (float)$item['total_price'] : ($qty * $salePrice);
    $profit = isset($item['profit']) ? (float)$item['profit'] : ($totalPrice - $totalCost);

    $items[$index]['_qty'] = $qty;
    $items[$index]['_cost_price'] = $costPrice;
    $items[$index]['_sale_price'] = $salePrice;
    $items[$index]['_total_cost'] = $totalCost;
    $items[$index]['_total_price'] = $totalPrice;
    $items[$index]['_profit'] = $profit;
    $items[$index]['_profit_percent'] = $totalPrice > 0 ? ($profit / $totalPrice) * 100 : 0;

    $totalQty += $qty;
    $totalItemSales += $totalPrice;
    $totalItemCost += $totalCost;
    $totalItemProfit += $profit;
}

$saleTotalAmount = (float)($sale['total_amount'] ?? $totalItemSales);
$saleTotalCost = (float)($sale['total_cost'] ?? $totalItemCost);
$saleTotalProfit = (float)($sale['total_profit'] ?? $totalItemProfit);

/* ถ้ามีรายละเอียดสินค้า ให้ใช้ยอดรวมจาก sale_items เป็นหลัก เพราะเป็นยอดตาม LOT จริง */
if (count($items) > 0) {
    $displayTotalAmount = $totalItemSales;
    $displayTotalCost = $totalItemCost;
    $displayTotalProfit = $totalItemProfit;
} else {
    $displayTotalAmount = $saleTotalAmount;
    $displayTotalCost = $saleTotalCost;
    $displayTotalProfit = $saleTotalProfit;
}

$profitPercent = $displayTotalAmount > 0 ? ($displayTotalProfit / $displayTotalAmount) * 100 : 0;
$hasSummaryMismatch = count($items) > 0 && (
    abs($saleTotalAmount - $totalItemSales) > 0.01 ||
    abs($saleTotalCost - $totalItemCost) > 0.01 ||
    abs($saleTotalProfit - $totalItemProfit) > 0.01
);
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>รายละเอียดบิลขาย #<?= e($sale['id']) ?></title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background:#f3f4f6;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}
.page-wrap {
    max-width:1220px;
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
.header-card {
    background:linear-gradient(135deg, #0f172a, #1f2937);
    color:white;
    border-radius:18px;
    padding:24px;
    margin-bottom:18px;
    box-shadow:0 14px 30px rgba(15,23,42,.16);
}
.header-title {
    font-size:30px;
    font-weight:900;
    margin:0;
}
.header-subtitle {
    color:#cbd5e1;
    margin-top:8px;
    line-height:1.7;
}
.card-box,
.info-card,
.table-card,
.summary-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:16px;
    box-shadow:0 8px 22px rgba(15,23,42,.06);
}
.card-box,
.table-card {
    padding:20px;
    margin-bottom:18px;
}
.info-grid {
    display:grid;
    grid-template-columns:repeat(3, 1fr);
    gap:14px;
    margin-bottom:18px;
}
.info-card {
    padding:16px;
}
.info-title {
    font-size:13px;
    color:#6b7280;
    margin-bottom:5px;
    font-weight:700;
}
.info-value {
    font-size:17px;
    font-weight:900;
    color:#111827;
}
.customer-box {
    background:#eff6ff;
    border:1px solid #bfdbfe;
    border-radius:16px;
    padding:16px;
    margin-bottom:18px;
}
.customer-main {
    font-size:20px;
    font-weight:900;
    color:#1e3a8a;
}
.customer-detail {
    color:#374151;
    font-size:14px;
    margin-top:5px;
    line-height:1.7;
}
.help-box {
    background:#f8fafc;
    border:1px solid #e5e7eb;
    color:#4b5563;
    border-radius:14px;
    padding:13px 15px;
    line-height:1.7;
    margin-bottom:18px;
}
.summary-grid {
    display:grid;
    grid-template-columns:repeat(4, 1fr);
    gap:14px;
    margin-bottom:18px;
}
.summary-card {
    padding:16px;
}
.summary-label {
    color:#6b7280;
    font-size:13px;
    font-weight:800;
}
.summary-value {
    font-size:26px;
    font-weight:900;
    margin-top:4px;
}
.profit-plus {
    color:#15803d;
}
.profit-minus {
    color:#dc2626;
}
.table-wrap {
    width:100%;
    overflow:auto;
    border:1px solid #e5e7eb;
    border-radius:14px;
}
.table-wrap table {
    min-width:1120px;
    margin-bottom:0;
}
.table thead th {
    background:#111827;
    color:white;
    white-space:nowrap;
    vertical-align:middle;
}
.table td {
    vertical-align:middle;
    white-space:nowrap;
}
.product-name {
    font-weight:800;
}
.product-code {
    color:#6b7280;
    font-size:13px;
}
.lot-badge {
    display:inline-block;
    background:#eef2ff;
    color:#3730a3;
    padding:6px 10px;
    border-radius:999px;
    font-weight:900;
    font-size:13px;
}
.lot-barcode {
    color:#166534;
    font-size:12px;
    margin-top:4px;
    font-weight:700;
}
.no-lot {
    color:#dc2626;
    font-size:13px;
    font-weight:800;
}
.num {
    text-align:right;
    white-space:nowrap;
    font-variant-numeric:tabular-nums;
}
.total-row td {
    background:#f1f5f9 !important;
    font-weight:900;
}
.action-bar {
    display:flex;
    gap:10px;
    flex-wrap:wrap;
    margin-top:18px;
}
.btn {
    border-radius:10px;
    font-weight:800;
}
.print-only {
    display:none;
}
@media print {
    .col-md-2,
    .breadcrumb-box,
    .action-bar,
    .btn,
    .no-print {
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
    .header-card,
    .card-box,
    .table-card,
    .summary-card,
    .info-card,
    .customer-box {
        box-shadow:none !important;
    }
    .header-card {
        background:#ffffff !important;
        color:#111827 !important;
        border:1px solid #e5e7eb;
    }
    .header-subtitle {
        color:#374151 !important;
    }
    .print-only {
        display:block;
    }
}
@media (max-width: 992px) {
    .info-grid,
    .summary-grid {
        grid-template-columns:repeat(2, 1fr);
    }
}
@media (max-width: 576px) {
    .info-grid,
    .summary-grid {
        grid-template-columns:1fr;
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
    / <a href="sales.php">ประวัติการขาย / ใบเสร็จ</a>
    / รายละเอียดบิล #<?= e($sale['id']) ?>
</div>

<div class="header-card">
    <h1 class="header-title">รายละเอียดบิลขาย #<?= e($sale['id']) ?></h1>
    <div class="header-subtitle">
        ตรวจสอบรายการสินค้าที่ขาย, LOT ที่ถูกตัดจริง, ยอดขาย และ<?= $canViewCostProfit ? 'กำไรจากต้นทุน LOT' : 'ยอดรวมใบเสร็จ' ?>
    </div>
</div>

<?php if ($hasSummaryMismatch && $canViewCostProfit): ?>
    <div class="alert alert-warning">
        <strong>พบยอดรวมไม่ตรงกัน:</strong>
        ยอดในตาราง sales ไม่ตรงกับผลรวมจาก sale_items เล็กน้อย ระบบหน้านี้แสดงยอดจากรายการสินค้าเป็นหลัก
        เพราะเป็นยอดที่ผูกกับ LOT จริง
    </div>
<?php endif; ?>

<div class="info-grid">
    <div class="info-card">
        <div class="info-title">เลขที่บิล</div>
        <div class="info-value">#<?= e($sale['id']) ?></div>
    </div>

    <div class="info-card">
        <div class="info-title">วันที่ขาย</div>
        <div class="info-value"><?= e($saleDateText) ?></div>
    </div>

    <div class="info-card">
        <div class="info-title">จำนวนสินค้าในบิล</div>
        <div class="info-value"><?= number_format(count($items)) ?> รายการ / <?= qtyText($totalQty) ?> ชิ้น</div>
    </div>
</div>

<div class="customer-box">
    <div class="info-title">ข้อมูลลูกค้า</div>

    <div class="customer-main"><?= e($customerName) ?></div>

    <?php if ($customerCode !== '' || $customerPhone !== ''): ?>
        <div class="customer-detail">
            <?php if ($customerCode !== ''): ?>
                <strong>รหัสลูกค้า:</strong> <?= e($customerCode) ?>
            <?php endif; ?>

            <?php if ($customerPhone !== ''): ?>
                <?php if ($customerCode !== ''): ?> | <?php endif; ?>
                <strong>เบอร์โทร:</strong> <?= e($customerPhone) ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($customerAddress !== '' || $customerProvince !== '' || $customerDistrict !== '' || $customerSubdistrict !== '' || $customerZipcode !== ''): ?>
        <div class="customer-detail">
            <strong>ที่อยู่:</strong>
            <?= e($customerAddress) ?>
            <?= $customerSubdistrict !== '' ? ' ต.' . e($customerSubdistrict) : '' ?>
            <?= $customerDistrict !== '' ? ' อ.' . e($customerDistrict) : '' ?>
            <?= $customerProvince !== '' ? ' จ.' . e($customerProvince) : '' ?>
            <?= $customerZipcode !== '' ? ' ' . e($customerZipcode) : '' ?>
        </div>
    <?php endif; ?>

    <?php if (empty($sale['customer_id'])): ?>
        <div class="customer-detail text-muted">
            บิลนี้บันทึกเป็นลูกค้าทั่วไป ไม่ได้ผูกกับข้อมูลสมาชิก
        </div>
    <?php endif; ?>
</div>

<div class="summary-grid">
    <div class="summary-card">
        <div class="summary-label">ยอดขายรวม</div>
        <div class="summary-value"><?= money($displayTotalAmount) ?></div>
    </div>

    <?php if ($canViewCostProfit): ?>
        <div class="summary-card">
            <div class="summary-label">ต้นทุนรวมจาก LOT</div>
            <div class="summary-value"><?= money($displayTotalCost) ?></div>
        </div>

        <div class="summary-card">
            <div class="summary-label">กำไรจริง</div>
            <div class="summary-value <?= $displayTotalProfit >= 0 ? 'profit-plus' : 'profit-minus' ?>">
                <?= money($displayTotalProfit) ?>
            </div>
        </div>

        <div class="summary-card">
            <div class="summary-label">อัตรากำไร</div>
            <div class="summary-value <?= $profitPercent >= 0 ? 'profit-plus' : 'profit-minus' ?>">
                <?= number_format($profitPercent, 2) ?>%
            </div>
        </div>
    <?php else: ?>
        <div class="summary-card">
            <div class="summary-label">จำนวนรายการ</div>
            <div class="summary-value"><?= number_format(count($items)) ?></div>
        </div>

        <div class="summary-card">
            <div class="summary-label">จำนวนชิ้นรวม</div>
            <div class="summary-value"><?= qtyText($totalQty) ?></div>
        </div>

        <div class="summary-card">
            <div class="summary-label">สถานะบิล</div>
            <div class="summary-value profit-plus">บันทึกแล้ว</div>
        </div>
    <?php endif; ?>
</div>

<div class="help-box">
    <strong>วิธีอ่าน:</strong>
    LOT คือรอบรับสินค้า/ชุดสินค้า ระบบบันทึก LOT ที่ถูกตัดจริงไว้ในแต่ละแถว
    <?php if ($canViewCostProfit): ?>
        ต้นทุน ราคาขาย และกำไรในหน้านี้คำนวณจาก LOT ที่ขายจริง ไม่ใช่ราคากลางจากหน้าสินค้า
    <?php endif; ?>
</div>

<div class="table-card">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <h5 class="m-0 fw-bold">รายการสินค้าในบิล</h5>
        <span class="text-muted">แสดง LOT ที่ถูกตัดจริงจากการขาย</span>
    </div>

    <div class="table-wrap">
        <table class="table table-bordered table-hover align-middle">
            <thead>
            <tr>
                <th class="text-center">ลำดับ</th>
                <th>สินค้า</th>
                <th>LOT ที่ตัด</th>
                <th class="text-end">จำนวน</th>
                <?php if ($canViewCostProfit): ?>
                    <th class="text-end">ต้นทุน/หน่วย</th>
                <?php endif; ?>
                <th class="text-end">ราคาขาย/หน่วย</th>
                <?php if ($canViewCostProfit): ?>
                    <th class="text-end">ต้นทุนรวม</th>
                <?php endif; ?>
                <th class="text-end">ยอดขายรวม</th>
                <?php if ($canViewCostProfit): ?>
                    <th class="text-end">กำไร</th>
                    <th class="text-end">กำไร %</th>
                <?php endif; ?>
            </tr>
            </thead>

            <tbody>
            <?php foreach($items as $index => $item): ?>
                <tr>
                    <td class="text-center"><?= $index + 1 ?></td>

                    <td>
                        <div class="product-name"><?= e($item['name']) ?></div>
                        <div class="product-code">รหัสสินค้า: <?= e($item['code']) ?></div>
                    </td>

                    <td>
                        <?php if (!empty($item['lot_no'])): ?>
                            <span class="lot-badge"><?= e($item['lot_no']) ?></span>
                            <?php if (!empty($item['lot_barcode'])): ?>
                                <div class="lot-barcode">Barcode: <?= e($item['lot_barcode']) ?></div>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="no-lot">ไม่พบ LOT</span>
                            <div class="text-muted small">ควรตรวจสอบ sale_items.lot_id</div>
                        <?php endif; ?>
                    </td>

                    <td class="num"><?= qtyText($item['_qty']) ?></td>

                    <?php if ($canViewCostProfit): ?>
                        <td class="num"><?= money($item['_cost_price']) ?></td>
                    <?php endif; ?>

                    <td class="num"><?= money($item['_sale_price']) ?></td>

                    <?php if ($canViewCostProfit): ?>
                        <td class="num"><?= money($item['_total_cost']) ?></td>
                    <?php endif; ?>

                    <td class="num"><?= money($item['_total_price']) ?></td>

                    <?php if ($canViewCostProfit): ?>
                        <td class="num <?= $item['_profit'] >= 0 ? 'profit-plus' : 'profit-minus' ?> fw-bold">
                            <?= money($item['_profit']) ?>
                        </td>

                        <td class="num <?= $item['_profit_percent'] >= 0 ? 'profit-plus' : 'profit-minus' ?> fw-bold">
                            <?= number_format($item['_profit_percent'], 2) ?>%
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>

            <?php if(count($items) == 0): ?>
                <tr>
                    <td colspan="<?= $canViewCostProfit ? 10 : 6 ?>" class="text-center text-muted py-4">
                        ไม่พบรายการสินค้าในบิลนี้
                    </td>
                </tr>
            <?php endif; ?>

            <tr class="total-row">
                <td colspan="<?= $canViewCostProfit ? 3 : 3 ?>" class="text-center">รวม</td>
                <td class="num"><?= qtyText($totalQty) ?></td>
                <?php if ($canViewCostProfit): ?>
                    <td></td>
                <?php endif; ?>
                <td></td>
                <?php if ($canViewCostProfit): ?>
                    <td class="num"><?= money($displayTotalCost) ?></td>
                <?php endif; ?>
                <td class="num"><?= money($displayTotalAmount) ?></td>
                <?php if ($canViewCostProfit): ?>
                    <td class="num <?= $displayTotalProfit >= 0 ? 'profit-plus' : 'profit-minus' ?>">
                        <?= money($displayTotalProfit) ?>
                    </td>
                    <td></td>
                <?php endif; ?>
            </tr>
            </tbody>
        </table>
    </div>
</div>

<div class="action-bar">
    <a class="btn btn-secondary" href="sales.php">กลับประวัติการขาย</a>

    <a class="btn btn-primary" href="print_invoice.php?id=<?= e($sale['id']) ?>" target="_blank">
        พิมพ์ใบเสร็จ
    </a>

    <button class="btn btn-outline-dark no-print" type="button" onclick="window.print()">
        พิมพ์รายละเอียดบิล
    </button>
</div>

</div>
</div>

</div>
</div>

</body>
</html>
