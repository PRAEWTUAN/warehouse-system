<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse', 'sales']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

/*
    print_barcode.php
    แก้ปัญหา JsBarcode สร้างบาร์โค้ดไม่สำเร็จ
    สาเหตุหลักมักเกิดจาก lot_barcode ว่าง หรือมีภาษาไทย/อักขระที่ CODE128 ไม่รองรับ
*/

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function columnExists(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
        $stmt->execute([$column]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return false;
    }
}

function normalizeSearch($value) {
    $value = trim((string)$value);
    $value = preg_replace('/\s+/', '', $value);
    return strtoupper($value);
}

/*
    CODE128 ของ JsBarcode ควรใช้รหัสอังกฤษ/ตัวเลข/สัญลักษณ์พื้นฐาน
    ห้ามเป็นภาษาไทย เช่น "ยอดยกมา" เพราะจะทำให้สร้างบาร์โค้ดล้มเหลว
*/
function isValidBarcodeText($value): bool {
    $value = trim((string)$value);

    if ($value === '') {
        return false;
    }

    return (bool)preg_match('/^[A-Z0-9._-]{3,100}$/', strtoupper($value));
}

function safeBarcodeText(array $lot): string {
    $lotBarcode = strtoupper(trim((string)($lot['lot_barcode'] ?? '')));
    $lotNo = strtoupper(trim((string)($lot['lot_no'] ?? '')));
    $productCode = strtoupper(trim((string)($lot['product_code'] ?? '')));

    if (isValidBarcodeText($lotBarcode)) {
        return $lotBarcode;
    }

    if (isValidBarcodeText($lotNo)) {
        return $lotNo;
    }

    /*
        fallback สำหรับ LOT เก่าที่ lot_no เป็นภาษาไทย เช่น "ยอดยกมา"
        สร้างรหัสชั่วคราวจากรหัสสินค้า + ID ของ LOT เพื่อไม่ให้ JsBarcode พัง
        แนะนำให้ไปแก้ LOT เก่าให้เป็นรหัสจริงภายหลัง
    */
    if (isValidBarcodeText($productCode)) {
        return $productCode . str_pad((string)($lot['lot_id'] ?? 0), 2, '0', STR_PAD_LEFT);
    }

    return 'LOT' . str_pad((string)($lot['lot_id'] ?? 0), 6, '0', STR_PAD_LEFT);
}

$hasLotBarcode = columnExists($pdo, 'product_lots', 'lot_barcode');
$hasProductBarcode = columnExists($pdo, 'products', 'barcode');
$hasProductStatus = columnExists($pdo, 'products', 'status');
$hasLotSalePrice = columnExists($pdo, 'product_lots', 'sale_price');
$hasProductSalePrice = columnExists($pdo, 'products', 'sale_price');
$hasProductPrice = columnExists($pdo, 'products', 'price');

$lot_id = (int)($_GET['lot_id'] ?? 0);
$product_id = (int)($_GET['product_id'] ?? 0);
$keyword = normalizeSearch($_GET['keyword'] ?? '');
$show_all = ($_GET['show_all'] ?? '') === '1';
$copies = (int)($_GET['copies'] ?? 1);

if ($copies < 1) {
    $copies = 1;
}
if ($copies > 20) {
    $copies = 20;
}

$lotBarcodeSelect = $hasLotBarcode
    ? "pl.lot_barcode"
    : "NULL AS lot_barcode";

$productBarcodeSelect = $hasProductBarcode
    ? "p.barcode AS product_barcode"
    : "p.code AS product_barcode";

$salePriceSelect = $hasLotSalePrice
    ? "pl.sale_price AS sale_price"
    : ($hasProductSalePrice ? "p.sale_price AS sale_price" : ($hasProductPrice ? "p.price AS sale_price" : "0 AS sale_price"));

$where = [];
$params = [];

/*
    ไม่กรอง p.status = active เพื่อให้พิมพ์บาร์โค้ด LOT เดิมได้
    แม้สินค้าแม่จะถูกปิดใช้งาน/inactive แล้ว
*/

if ($lot_id > 0) {
    $where[] = "pl.id = ?";
    $params[] = $lot_id;
}

if ($product_id > 0) {
    $where[] = "p.id = ?";
    $params[] = $product_id;
}

/*
    ถ้าเข้ามาแบบรวมทั้งหมด ให้แสดงเฉพาะ LOT ที่พร้อมพิมพ์เป็นค่าเริ่มต้น
    แต่ถ้าระบุ lot_id หรือ product_id มา ให้แสดง LOT นั้นเสมอ
*/
if (!$show_all && $lot_id <= 0 && $product_id <= 0) {
    $where[] = "pl.remain_qty > 0";
    $where[] = "(pl.expiry_date IS NULL OR pl.expiry_date >= CURDATE())";
}

if ($keyword !== '') {
    $keywordSqlParts = [
        "UPPER(REPLACE(p.code, ' ', '')) LIKE ?",
        "UPPER(REPLACE(p.name, ' ', '')) LIKE ?",
        "UPPER(REPLACE(pl.lot_no, ' ', '')) LIKE ?"
    ];

    $params[] = "%{$keyword}%";
    $params[] = "%{$keyword}%";
    $params[] = "%{$keyword}%";

    if ($hasLotBarcode) {
        $keywordSqlParts[] = "UPPER(REPLACE(pl.lot_barcode, ' ', '')) LIKE ?";
        $params[] = "%{$keyword}%";
    }

    if ($hasProductBarcode) {
        $keywordSqlParts[] = "UPPER(REPLACE(p.barcode, ' ', '')) LIKE ?";
        $params[] = "%{$keyword}%";
    }

    $where[] = "(" . implode(" OR ", $keywordSqlParts) . ")";
}

$whereSql = count($where) > 0
    ? "WHERE " . implode(" AND ", $where)
    : "";

$stmt = $pdo->prepare("
    SELECT
        pl.id AS lot_id,
        pl.lot_no,
        {$lotBarcodeSelect},
        pl.cost_price,
        pl.qty,
        pl.remain_qty,
        pl.received_date,
        pl.expiry_date,

        p.id AS product_id,
        p.code AS product_code,
        {$productBarcodeSelect},
        p.name AS product_name,
        {$salePriceSelect}
    FROM product_lots pl
    JOIN products p ON pl.product_id = p.id
    {$whereSql}
    ORDER BY p.code ASC, pl.received_date ASC, pl.id ASC
");
$stmt->execute($params);
$lots = $stmt->fetchAll(PDO::FETCH_ASSOC);

$printLots = [];
foreach ($lots as $lot) {
    $lot['print_barcode'] = safeBarcodeText($lot);
    $lot['barcode_warning'] = '';

    $original = strtoupper(trim((string)($lot['lot_barcode'] ?? '')));

    if ($original !== '' && $original !== $lot['print_barcode']) {
        $lot['barcode_warning'] = 'รหัสเดิมไม่เหมาะสำหรับบาร์โค้ด';
    } elseif ($original === '') {
        $lot['barcode_warning'] = 'LOT เก่ายังไม่มี lot_barcode';
    }

    for ($i = 1; $i <= $copies; $i++) {
        $printLots[] = $lot;
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>พิมพ์บาร์โค้ด LOT สินค้า | U.OK ERP</title>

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
    font-weight:800;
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
    line-height:1.6;
}

.card-box {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:16px;
    padding:16px;
    box-shadow:0 6px 18px rgba(15,23,42,.05);
}

.help-box {
    background:#eff6ff;
    border:1px solid #bfdbfe;
    color:#1e40af;
    border-radius:14px;
    padding:13px 15px;
    line-height:1.65;
    margin-bottom:14px;
    font-size:14px;
}

.warning-box {
    background:#fff7ed;
    border:1px solid #fed7aa;
    color:#9a3412;
    border-radius:14px;
    padding:13px 15px;
    line-height:1.65;
    margin-bottom:14px;
    font-size:14px;
}

.danger-box {
    background:#fee2e2;
    border:1px solid #fecaca;
    color:#991b1b;
    border-radius:14px;
    padding:13px 15px;
    line-height:1.65;
    margin-bottom:14px;
    font-size:14px;
}

.filter-grid {
    display:grid;
    grid-template-columns:1fr 120px auto auto;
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

.btn {
    border-radius:10px;
    font-weight:800;
}

.barcode-grid {
    display:grid;
    grid-template-columns:repeat(3, 1fr);
    gap:12px;
}

.barcode-card {
    background:#ffffff;
    border:1px dashed #94a3b8;
    border-radius:10px;
    padding:12px;
    text-align:center;
    min-height:230px;
    page-break-inside:avoid;
}

.product-name {
    font-size:14px;
    font-weight:900;
    margin-bottom:4px;
    color:#111827;
    min-height:20px;
}

.product-code {
    font-size:12px;
    color:#475569;
    margin-bottom:4px;
}

.barcode-code {
    font-size:18px;
    font-weight:900;
    color:#000000;
    margin-top:2px;
    letter-spacing:.5px;
}

.lot-text {
    font-size:12px;
    color:#374151;
    margin-top:3px;
}

.product-price {
    font-size:12px;
    color:#111827;
    margin-top:2px;
}

.status-pill {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    padding:4px 8px;
    border-radius:999px;
    font-size:11px;
    font-weight:900;
    margin-top:5px;
}

.status-ready {
    background:#dcfce7;
    color:#166534;
}

.status-expired {
    background:#fee2e2;
    color:#991b1b;
}

.status-empty {
    background:#f1f5f9;
    color:#475569;
}

.warn-small {
    color:#b45309;
    font-size:11px;
    font-weight:800;
    margin-top:3px;
}

.no-print {
    display:block;
}

@media(max-width:1000px) {
    .filter-grid {
        grid-template-columns:1fr 1fr;
    }

    .barcode-grid {
        grid-template-columns:repeat(2, 1fr);
    }
}

@media(max-width:700px) {
    .page-header {
        display:block;
    }

    .filter-grid {
        grid-template-columns:1fr;
    }

    .barcode-grid {
        grid-template-columns:1fr;
    }
}

@media print {
    @page {
        size:A4;
        margin:8mm;
    }

    body {
        background:white;
        color:#000000;
    }

    .no-print,
    .sidebar-area {
        display:none !important;
    }

    .col-md-10 {
        width:100% !important;
        max-width:100% !important;
        flex:0 0 100% !important;
    }

    .container,
    .page-wrap {
        max-width:100% !important;
        width:100% !important;
        margin:0 !important;
        padding:0 !important;
    }

    .card-box {
        border:0;
        box-shadow:none;
        padding:0;
    }

    .barcode-grid {
        grid-template-columns:repeat(3, 1fr);
        gap:7px;
    }

    .barcode-card {
        border:1px dashed #333333;
        border-radius:6px;
        min-height:210px;
        padding:8px;
    }

    .product-name {
        font-size:12px;
    }

    .barcode-code {
        font-size:16px;
    }

    .lot-text,
    .product-price,
    .product-code {
        font-size:10px;
    }

    .warn-small {
        display:none;
    }
}
</style>
</head>

<body>

<div class="container-fluid">
<div class="row">

<div class="col-md-2 p-0 sidebar-area">
    <?php include 'sidebar.php'; ?>
</div>

<div class="col-md-10">
<div class="container page-wrap mt-4 mb-4">

<div class="breadcrumb-mini no-print">
    <a href="index.php">ภาพรวมคลังสินค้า</a> /
    พิมพ์บาร์โค้ด LOT สินค้า
</div>

<div class="page-header no-print">
    <div>
        <h1 class="page-title">พิมพ์บาร์โค้ด LOT สินค้า</h1>
        <div class="page-subtitle">
            ใช้บาร์โค้ด LOT เช่น <strong>UOK69015001</strong>, <strong>UOK69015002</strong>
            เพื่อให้สแกนแล้วตัด LOT ได้ตรง
        </div>
    </div>

    <div class="d-flex gap-2 flex-wrap">
        <button class="btn btn-primary" onclick="window.print()">
            พิมพ์บาร์โค้ด
        </button>

        <a class="btn btn-outline-secondary" href="sell.php">
            กลับหน้าขาย
        </a>
    </div>
</div>

<?php if (!$hasLotBarcode): ?>
    <div class="danger-box no-print">
        <strong>ยังไม่มีคอลัมน์ lot_barcode</strong><br>
        ให้รัน SQL นี้ก่อน:
        <pre class="mb-0 mt-2">ALTER TABLE product_lots ADD lot_barcode VARCHAR(100) NULL AFTER lot_no;</pre>
    </div>
<?php endif; ?>

<?php if (!$hasLotSalePrice): ?>
    <div class="danger-box no-print">
        <strong>ยังไม่มีคอลัมน์ sale_price ใน product_lots</strong><br>
        ระบบใหม่ต้องเก็บราคาขายในแต่ละ LOT ให้รัน SQL นี้ก่อน:
        <pre class="mb-0 mt-2">ALTER TABLE product_lots ADD sale_price DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER cost_price;</pre>
    </div>
<?php endif; ?>

<div class="help-box no-print">
    <strong>แก้ปัญหาสร้างบาร์โค้ดไม่สำเร็จแล้ว:</strong>
    ถ้า LOT เก่ามีชื่อเป็นภาษาไทย เช่น “ยอดยกมา” ระบบจะใช้รหัสสำรองจากรหัสสินค้าแทน เพื่อไม่ให้ JsBarcode พัง
</div>

<div class="warning-box no-print">
    แนะนำให้ LOT ใหม่ใช้รูปแบบจริง เช่น <strong>UOK69015001</strong>
    และถ้า LOT เก่ายังเป็นภาษาไทย ควรแก้ที่หน้าแก้ไข LOT ให้เป็นรหัสใหม่ภายหลัง
</div>

<div class="card-box mb-3 no-print">
    <form method="get">
        <div class="filter-grid">
            <div>
                <label class="form-label">ค้นหา</label>
                <input
                    class="form-control"
                    type="text"
                    name="keyword"
                    value="<?= h($keyword) ?>"
                    placeholder="ค้นหาจากรหัสสินค้า ชื่อสินค้า LOT หรือบาร์โค้ด LOT">
            </div>

            <div>
                <label class="form-label">จำนวนซ้ำ/LOT</label>
                <input
                    class="form-control"
                    type="number"
                    name="copies"
                    min="1"
                    max="20"
                    value="<?= (int)$copies ?>">
            </div>

            <div class="form-check mt-4">
                <input
                    class="form-check-input"
                    type="checkbox"
                    name="show_all"
                    value="1"
                    id="show_all"
                    <?= $show_all ? 'checked' : '' ?>>
                <label class="form-check-label fw-bold" for="show_all">
                    แสดง LOT หมด/หมดอายุด้วย
                </label>
            </div>

            <button class="btn btn-success">
                ค้นหา / เตรียมพิมพ์
            </button>
        </div>

        <?php if ($lot_id > 0): ?>
            <input type="hidden" name="lot_id" value="<?= (int)$lot_id ?>">
        <?php endif; ?>

        <?php if ($product_id > 0): ?>
            <input type="hidden" name="product_id" value="<?= (int)$product_id ?>">
        <?php endif; ?>
    </form>
</div>

<div class="card-box">

<?php if (count($lots) == 0): ?>
    <div class="alert alert-warning no-print">
        ยังไม่มี LOT ที่พร้อมพิมพ์ หรือไม่พบข้อมูลตามที่ค้นหา ถ้าต้องการพิมพ์ LOT ที่หมดสต๊อก/หมดอายุ ให้ติ๊ก “แสดง LOT หมด/หมดอายุด้วย”
    </div>
<?php else: ?>
    <div class="text-muted mb-3 no-print">
        พบ <?= number_format(count($lots), 0) ?> LOT,
        พิมพ์รวม <?= number_format(count($printLots), 0) ?> ดวง
    </div>
<?php endif; ?>

<div class="barcode-grid">

<?php foreach ($printLots as $lot): ?>
    <?php
        $lotBarcode = $lot['print_barcode'];

        $expiryText = '-';
        $daysLeft = null;

        if (!empty($lot['expiry_date'])) {
            $expiryText = date('d/m/Y', strtotime($lot['expiry_date']));
            $daysLeft = floor((strtotime($lot['expiry_date']) - strtotime(date('Y-m-d'))) / 86400);
        }

        $statusClass = 'status-ready';
        $statusText = 'พร้อมขาย';

        if ((int)$lot['remain_qty'] <= 0) {
            $statusClass = 'status-empty';
            $statusText = 'คงเหลือ 0';
        } elseif ($daysLeft !== null && $daysLeft < 0) {
            $statusClass = 'status-expired';
            $statusText = 'หมดอายุ';
        }
    ?>

    <div class="barcode-card">
        <div class="product-name">
            <?= h($lot['product_name']) ?>
        </div>

        <div class="product-code">
            รหัสสินค้า: <?= h($lot['product_code']) ?>
        </div>

        <svg
            class="barcode"
            data-barcode="<?= h($lotBarcode) ?>"
            jsbarcode-format="CODE128"
            jsbarcode-value="<?= h($lotBarcode) ?>"
            jsbarcode-textmargin="0"
            jsbarcode-fontoptions="bold"
            jsbarcode-width="2"
            jsbarcode-height="56"
            jsbarcode-displayvalue="true">
        </svg>

        <div class="barcode-code">
            <?= h($lotBarcode) ?>
        </div>

        <?php if (!empty($lot['barcode_warning'])): ?>
            <div class="warn-small no-print">
                <?= h($lot['barcode_warning']) ?>
            </div>
        <?php endif; ?>

        <div class="lot-text">
            LOT: <?= h($lot['lot_no']) ?>
        </div>

        <div class="product-price">
            ราคา: <?= number_format((float)$lot['sale_price'], 2) ?> บาท
        </div>

        <div class="product-price">
            คงเหลือ LOT: <?= number_format((int)$lot['remain_qty'], 0) ?>
        </div>

        <div class="product-price">
            หมดอายุ: <?= h($expiryText) ?>
        </div>

        <span class="status-pill <?= h($statusClass) ?>">
            <?= h($statusText) ?>
        </span>
    </div>
<?php endforeach; ?>

</div>

</div>

</div>
</div>

</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.6/dist/JsBarcode.all.min.js"></script>

<script>
document.addEventListener("DOMContentLoaded", function() {
    if (typeof JsBarcode === "undefined") {
        alert("โหลด JsBarcode ไม่สำเร็จ กรุณาตรวจสอบอินเทอร์เน็ต หรือไฟล์ CDN");
        return;
    }

    document.querySelectorAll(".barcode").forEach(function(svg) {
        const value = svg.getAttribute("data-barcode") || "";

        if (!/^[A-Z0-9._-]{3,100}$/.test(value)) {
            console.warn("Invalid barcode skipped:", value);
            return;
        }

        try {
            JsBarcode(svg, value, {
                format: "CODE128",
                textMargin: 0,
                fontOptions: "bold",
                width: 2,
                height: 56,
                displayValue: true
            });
        } catch (e) {
            console.error("Barcode error:", value, e);
            const text = document.createElementNS("http://www.w3.org/2000/svg", "text");
            text.setAttribute("x", "10");
            text.setAttribute("y", "30");
            text.setAttribute("font-size", "12");
            text.textContent = value;
            svg.appendChild(text);
        }
    });
});
</script>

</body>
</html>
