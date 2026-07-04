<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'sales', 'manager', 'warehouse']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function tableHasColumn(PDO $pdo, string $table, string $column): bool {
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

function thaiDate($date) {
    if (empty($date) || $date === '0000-00-00') {
        return '-';
    }

    $timestamp = strtotime($date);
    if (!$timestamp) {
        return '-';
    }

    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543);
}

function thaiDateTime($dateTime) {
    if (empty($dateTime) || $dateTime === '0000-00-00 00:00:00') {
        return '-';
    }

    /*
        หลายระบบ Docker/MySQL เก็บ created_at เป็น UTC
        จึงบวก 7 ชั่วโมงเพื่อแสดงเป็นเวลาไทยตามที่ใช้ในหน้ารายการขายเดิม
    */
    $timestamp = strtotime($dateTime . ' +7 hours');
    if (!$timestamp) {
        return '-';
    }

    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543) . date(' เวลา H:i:s น.', $timestamp);
}

function money($value) {
    return number_format((float)($value ?? 0), 2);
}

function qty($value) {
    return number_format((float)($value ?? 0), 0);
}

$id = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    header("Location: sales.php");
    exit;
}

$customerNameParts = [];
if (tableHasColumn($pdo, 'customers', 'customer_name')) {
    $customerNameParts[] = 'c.customer_name';
}
if (tableHasColumn($pdo, 'customers', 'name')) {
    $customerNameParts[] = 'c.name';
}
if (tableHasColumn($pdo, 'sales', 'customer_name')) {
    $customerNameParts[] = 's.customer_name';
}
if (count($customerNameParts) === 0) {
    $customerNameParts[] = "'ลูกค้าทั่วไป'";
}
$customerNameExpression = 'COALESCE(' . implode(', ', $customerNameParts) . ") AS real_customer_name";

$optionalCustomerColumns = [
    'customer_code',
    'phone',
    'address',
    'province',
    'district',
    'subdistrict',
    'zipcode'
];

$customerSelectParts = [];
foreach ($optionalCustomerColumns as $column) {
    if (tableHasColumn($pdo, 'customers', $column)) {
        $customerSelectParts[] = "c.`{$column}` AS `{$column}`";
    } else {
        $customerSelectParts[] = "NULL AS `{$column}`";
    }
}

$createdAtSelect = tableHasColumn($pdo, 'sales', 'created_at')
    ? 's.created_at AS created_at'
    : 'NULL AS created_at';

$paymentMethodSelect = tableHasColumn($pdo, 'sales', 'payment_method')
    ? 's.payment_method AS payment_method'
    : 'NULL AS payment_method';

$saleStmt = $pdo->prepare("\n    SELECT\n        s.*,\n        {$createdAtSelect},\n        {$paymentMethodSelect},\n        {$customerNameExpression},\n        " . implode(",\n        ", $customerSelectParts) . "\n    FROM sales s\n    LEFT JOIN customers c ON s.customer_id = c.id\n    WHERE s.id = ?\n    LIMIT 1\n");
$saleStmt->execute([$id]);
$sale = $saleStmt->fetch(PDO::FETCH_ASSOC);

if (!$sale) {
    header("Location: sales.php");
    exit;
}

/*
    ราคาขายในใบเสร็จ:
    1) ใช้ราคาที่ล็อกไว้ใน sale_items ตอนขายเป็นหลัก
    2) ถ้าบิลเก่าไม่มีราคาใน sale_items ให้ fallback ไปที่ product_lots.sale_price
    3) ถ้า LOT เก่ากว่านั้นไม่มี sale_price ให้ fallback ไปที่ products.sale_price / products.price
*/
$saleItemPriceExpr = tableHasColumn($pdo, 'sale_items', 'sale_price')
    ? 'si.sale_price'
    : (tableHasColumn($pdo, 'sale_items', 'price') ? 'si.price' : 'NULL');

$lotSalePriceExpr = tableHasColumn($pdo, 'product_lots', 'sale_price')
    ? 'pl.sale_price'
    : 'NULL';

$productSalePriceExpr = tableHasColumn($pdo, 'products', 'sale_price')
    ? 'p.sale_price'
    : (tableHasColumn($pdo, 'products', 'price') ? 'p.price' : '0');

$salePriceColumn = "COALESCE({$saleItemPriceExpr}, {$lotSalePriceExpr}, {$productSalePriceExpr}, 0)";

$totalPriceColumn = tableHasColumn($pdo, 'sale_items', 'total_price')
    ? 'si.total_price'
    : "(si.qty * {$salePriceColumn})";

$lotBarcodeSelect = tableHasColumn($pdo, 'product_lots', 'lot_barcode')
    ? 'pl.lot_barcode AS lot_barcode'
    : 'NULL AS lot_barcode';

$itemsStmt = $pdo->prepare("\n    SELECT\n        si.id,\n        si.sale_id,\n        si.product_id,\n        si.lot_id,\n        si.qty,\n        {$salePriceColumn} AS sale_price,\n        {$totalPriceColumn} AS total_price,\n        p.code,\n        p.name,\n        pl.lot_no,\n        {$lotBarcodeSelect}\n    FROM sale_items si\n    JOIN products p ON si.product_id = p.id\n    LEFT JOIN product_lots pl ON si.lot_id = pl.id\n    WHERE si.sale_id = ?\n    ORDER BY si.id ASC\n");
$itemsStmt->execute([$id]);
$items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

$customerName = trim($sale['real_customer_name'] ?? '');
if ($customerName === '') {
    $customerName = 'ลูกค้าทั่วไป';
}

$customerCode = trim($sale['customer_code'] ?? '');
$customerPhone = trim($sale['phone'] ?? '');

$addressParts = [];
if (!empty($sale['address'])) {
    $addressParts[] = $sale['address'];
}
if (!empty($sale['subdistrict'])) {
    $addressParts[] = 'ต.' . $sale['subdistrict'];
}
if (!empty($sale['district'])) {
    $addressParts[] = 'อ.' . $sale['district'];
}
if (!empty($sale['province'])) {
    $addressParts[] = 'จ.' . $sale['province'];
}
if (!empty($sale['zipcode'])) {
    $addressParts[] = $sale['zipcode'];
}
$customerAddress = count($addressParts) > 0 ? implode(' ', $addressParts) : '-';

$saleDateText = '-';
if (!empty($sale['created_at'])) {
    $saleDateText = thaiDateTime($sale['created_at']);
} elseif (!empty($sale['sale_date'])) {
    $saleDateText = thaiDate($sale['sale_date']);
}

$invoiceNo = 'INV' . str_pad((string)$sale['id'], 5, '0', STR_PAD_LEFT);

$itemQtyTotal = 0;
$itemTotalAmount = 0;

foreach ($items as $item) {
    $itemQtyTotal += (float)($item['qty'] ?? 0);
    $itemTotalAmount += (float)($item['total_price'] ?? 0);
}

$netTotal = count($items) > 0 ? $itemTotalAmount : (isset($sale['total_amount']) ? (float)$sale['total_amount'] : $itemTotalAmount);
$paymentMethod = trim($sale['payment_method'] ?? '');
if ($paymentMethod === '') {
    $paymentMethod = '-';
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ใบเสร็จ <?= e($invoiceNo) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
@page {
    size: A4;
    margin: 10mm;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: #e9edf3;
    color: #111827;
    font-family: "Segoe UI", Tahoma, sans-serif;
    font-size: 14px;
}

.receipt-sheet {
    width: 210mm;
    min-height: 297mm;
    margin: 16px auto;
    background: #ffffff;
    border: 1px solid #d5dbe5;
    box-shadow: 0 14px 36px rgba(15, 23, 42, .12);
    padding: 14mm 14mm 18mm;
}

.receipt-top {
    display: grid;
    grid-template-columns: 1fr 260px;
    gap: 18px;
    align-items: start;
    border-bottom: 2px solid #0f172a;
    padding-bottom: 14px;
    margin-bottom: 14px;
}

.company-name {
    font-size: 30px;
    font-weight: 900;
    letter-spacing: .2px;
    line-height: 1.15;
}

.company-sub {
    margin-top: 5px;
    color: #475569;
    line-height: 1.6;
    font-size: 13px;
}

.doc-box {
    border: 1px solid #cfd8e3;
    border-radius: 14px;
    overflow: hidden;
}

.doc-box-head {
    background: #0f172a;
    color: #ffffff;
    text-align: center;
    font-size: 24px;
    font-weight: 900;
    padding: 14px 12px 10px;
    line-height: 1.2;
}

.doc-box-sub {
    display: block;
    font-size: 12px;
    font-weight: 700;
    opacity: .9;
    margin-top: 3px;
}

.doc-box-body {
    padding: 12px 14px;
    background: #f8fafc;
}

.doc-line {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    padding: 5px 0;
    border-bottom: 1px dashed #d8dee7;
}

.doc-line:last-child {
    border-bottom: 0;
}

.doc-line span:first-child {
    color: #475569;
    font-weight: 700;
}

.doc-line span:last-child {
    font-weight: 900;
    text-align: right;
}

.party-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 14px;
    margin-bottom: 14px;
}

.party-card {
    border: 1px solid #dbe2ea;
    border-radius: 14px;
    overflow: hidden;
    background: #ffffff;
}

.party-title {
    background: #f8fafc;
    border-bottom: 1px solid #dbe2ea;
    padding: 10px 14px;
    font-size: 16px;
    font-weight: 900;
}

.party-body {
    padding: 12px 14px;
    line-height: 1.75;
}

.party-body .name {
    font-size: 17px;
    font-weight: 900;
    color: #111827;
}

.party-body .muted {
    color: #64748b;
    font-size: 13px;
}

.mini-summary {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 10px;
    margin-bottom: 14px;
}

.mini-box {
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 10px 12px;
    text-align: center;
    background: #f8fafc;
}

.mini-label {
    color: #64748b;
    font-size: 12px;
    font-weight: 700;
    margin-bottom: 4px;
}

.mini-value {
    font-size: 22px;
    font-weight: 900;
    line-height: 1.15;
}

.item-table-wrap {
    border: 1px solid #dbe2ea;
    border-radius: 14px;
    overflow: hidden;
}

.item-table {
    width: 100%;
    border-collapse: collapse;
}

.item-table thead th {
    background: #0f172a;
    color: #ffffff;
    font-size: 13px;
    font-weight: 900;
    padding: 11px 10px;
    border-right: 1px solid rgba(255,255,255,.08);
    white-space: nowrap;
}

.item-table thead th:last-child {
    border-right: 0;
}

.item-table tbody td {
    padding: 12px 10px;
    border-top: 1px solid #e5e7eb;
    vertical-align: top;
}

.item-table tbody tr:nth-child(even) td {
    background: #fcfcfd;
}

.text-num {
    text-align: right;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}

.text-center {
    text-align: center;
}

.product-code {
    color: #64748b;
    font-size: 12px;
    display: block;
    margin-bottom: 2px;
}

.product-name {
    color: #111827;
    font-weight: 900;
    line-height: 1.45;
}

.lot-tag {
    display: inline-block;
    padding: 4px 9px;
    border-radius: 999px;
    background: #eef2ff;
    color: #3730a3;
    border: 1px solid #c7d2fe;
    font-size: 12px;
    font-weight: 900;
}

.lot-sub {
    display: block;
    color: #64748b;
    font-size: 11px;
    margin-top: 4px;
    line-height: 1.4;
}

.bottom-grid {
    display: grid;
    grid-template-columns: 1fr 310px;
    gap: 14px;
    align-items: start;
    margin-top: 14px;
}

.note-card {
    border: 1px dashed #cbd5e1;
    border-radius: 12px;
    padding: 12px 14px;
    color: #475569;
    background: #fafcff;
    line-height: 1.7;
    min-height: 100px;
}

.total-card {
    border: 1px solid #cfd8e3;
    border-radius: 14px;
    overflow: hidden;
}

.total-row {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    padding: 10px 14px;
    border-bottom: 1px solid #e5e7eb;
    background: #ffffff;
}

.total-row span:first-child {
    color: #475569;
    font-weight: 700;
}

.total-row strong {
    font-weight: 900;
}

.total-row:last-child {
    border-bottom: 0;
}

.total-row.net {
    background: #0f172a;
    color: #ffffff;
}

.total-row.net span:first-child {
    color: #ffffff;
}

.sign-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 70px;
    margin-top: 54px;
    text-align: center;
}

.sign-box {
    padding-top: 34px;
    border-top: 1px solid #0f172a;
    font-weight: 800;
}

.footer-note {
    text-align: center;
    color: #64748b;
    font-size: 12px;
    margin-top: 16px;
}

.action-bar {
    width: 210mm;
    margin: 0 auto 24px;
    display: flex;
    justify-content: center;
    gap: 8px;
    flex-wrap: wrap;
}

.btn {
    border-radius: 10px;
    font-weight: 800;
    min-height: 42px;
}

.empty-row {
    color: #64748b;
    text-align: center;
    padding: 24px !important;
}

@media print {
    body {
        background: #ffffff;
    }

    .action-bar,
    .no-print {
        display: none !important;
    }

    .receipt-sheet {
        width: auto;
        min-height: auto;
        margin: 0;
        padding: 0;
        border: 0;
        box-shadow: none;
    }

    .doc-box-head,
    .item-table thead th,
    .total-row.net {
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
}

@media (max-width: 900px) {
    .receipt-sheet,
    .action-bar {
        width: auto;
        margin-left: 12px;
        margin-right: 12px;
    }

    .receipt-sheet {
        padding: 20px;
    }

    .receipt-top,
    .party-grid,
    .mini-summary,
    .bottom-grid,
    .sign-row {
        grid-template-columns: 1fr;
    }

    .doc-box {
        max-width: 100%;
    }
}
</style>
</head>

<body>

<div class="receipt-sheet">
    <div class="receipt-top">
        <div>
            <div class="company-name">U.OK ERP</div>
            <div class="company-sub">
                ระบบคลังสินค้าและการขาย<br>
                เอกสารฉบับนี้ใช้เป็นหลักฐานการขายสินค้า
            </div>
        </div>

        <div class="doc-box">
            <div class="doc-box-head">
                ใบเสร็จรับเงิน
                <span class="doc-box-sub">SALES RECEIPT</span>
            </div>
            <div class="doc-box-body">
                <div class="doc-line">
                    <span>เลขที่บิล</span>
                    <span><?= e($invoiceNo) ?></span>
                </div>
                <div class="doc-line">
                    <span>วันที่ขาย</span>
                    <span><?= e($saleDateText) ?></span>
                </div>
                <div class="doc-line">
                    <span>ชำระเงิน</span>
                    <span><?= e($paymentMethod) ?></span>
                </div>
            </div>
        </div>
    </div>

    <div class="party-grid">
        <div class="party-card">
            <div class="party-title">ผู้ขาย</div>
            <div class="party-body">
                <div class="name">บริษัท ยู.โอเค จำกัด</div>
                <div>ชื่อเอกสาร: ใบเสร็จรับเงิน / ใบขายสินค้า</div>
                <div>ระบบ: U.OK ERP</div>
                <div class="muted">เอกสารจากระบบคลังสินค้าและการขาย</div>
            </div>
        </div>

        <div class="party-card">
            <div class="party-title">ผู้ซื้อ</div>
            <div class="party-body">
                <div class="name"><?= e($customerName) ?></div>
                <div><strong>รหัสลูกค้า:</strong> <?= e($customerCode !== '' ? $customerCode : '-') ?></div>
                <div><strong>เบอร์โทร:</strong> <?= e($customerPhone !== '' ? $customerPhone : '-') ?></div>
                <div><strong>ที่อยู่:</strong> <?= e($customerAddress) ?></div>
                <?php if (empty($sale['customer_id'])): ?>
                    <div class="muted">บิลนี้บันทึกเป็นลูกค้าทั่วไป</div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="mini-summary">
        <div class="mini-box">
            <div class="mini-label">จำนวนรายการ</div>
            <div class="mini-value"><?= number_format(count($items)) ?></div>
        </div>
        <div class="mini-box">
            <div class="mini-label">จำนวนชิ้นรวม</div>
            <div class="mini-value"><?= qty($itemQtyTotal) ?></div>
        </div>
        <div class="mini-box">
            <div class="mini-label">ยอดสุทธิ</div>
            <div class="mini-value"><?= money($netTotal) ?></div>
        </div>
    </div>

    <div class="item-table-wrap">
        <table class="item-table">
            <thead>
                <tr>
                    <th style="width:54px;" class="text-center">ลำดับ</th>
                    <th>รายการสินค้า</th>
                    <th style="width:160px;">LOT</th>
                    <th style="width:85px;" class="text-num">จำนวน</th>
                    <th style="width:120px;" class="text-num">ราคา/ชิ้น</th>
                    <th style="width:130px;" class="text-num">จำนวนเงิน</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $index => $item): ?>
                    <tr>
                        <td class="text-center"><?= number_format($index + 1) ?></td>
                        <td>
                            <span class="product-code"><?= e($item['code']) ?></span>
                            <span class="product-name"><?= e($item['name']) ?></span>
                        </td>
                        <td>
                            <?php if (!empty($item['lot_no'])): ?>
                                <span class="lot-tag"><?= e($item['lot_no']) ?></span>
                                <?php if (!empty($item['lot_barcode'])): ?>
                                    <span class="lot-sub">Barcode: <?= e($item['lot_barcode']) ?></span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="text-muted">ไม่ระบุ LOT</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-num"><?= qty($item['qty']) ?></td>
                        <td class="text-num"><?= money($item['sale_price']) ?></td>
                        <td class="text-num"><?= money($item['total_price']) ?></td>
                    </tr>
                <?php endforeach; ?>

                <?php if (count($items) === 0): ?>
                    <tr>
                        <td colspan="6" class="empty-row">ไม่พบรายการสินค้าในบิลนี้</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="bottom-grid">
        <div class="note-card">
            <strong>หมายเหตุ</strong><br>
            ใบเสร็จนี้อ้างอิงรายการขายจริงจากระบบ และแสดง LOT ของสินค้าที่ถูกตัดออกจากคลังจริง
            เพื่อใช้ตรวจสอบย้อนหลังได้ว่าแต่ละรายการขายออกจาก LOT ใด
        </div>

        <div class="total-card">
            <div class="total-row">
                <span>รวมจำนวนสินค้า</span>
                <strong><?= qty($itemQtyTotal) ?> ชิ้น</strong>
            </div>
            <div class="total-row">
                <span>ยอดรวมสินค้า</span>
                <strong><?= money($itemTotalAmount) ?> บาท</strong>
            </div>
            <div class="total-row">
                <span>ส่วนลด</span>
                <strong>0.00 บาท</strong>
            </div>
            <div class="total-row net">
                <span>ยอดสุทธิ</span>
                <strong><?= money($netTotal) ?> บาท</strong>
            </div>
        </div>
    </div>

    <div class="sign-row">
        <div class="sign-box">ผู้รับเงิน / ผู้ขาย</div>
        <div class="sign-box">ผู้ซื้อสินค้า</div>
    </div>

    <div class="footer-note">
        เอกสารนี้พิมพ์จากระบบ U.OK ERP
    </div>
</div>

<div class="action-bar no-print">
    <button class="btn btn-primary" onclick="window.print()">พิมพ์ใบเสร็จ</button>
    <a class="btn btn-outline-secondary" href="sale_detail.php?id=<?= e($sale['id']) ?>">กลับรายละเอียดบิล</a>
    <a class="btn btn-outline-dark" href="sales.php">กลับประวัติการขาย</a>
</div>

</body>
</html>
