<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse']);

require_once "db.php";

if (file_exists("log_helper.php")) {
    require_once "log_helper.php";
}

date_default_timezone_set('Asia/Bangkok');

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function normalizeCode($value) {
    $value = trim((string)$value);
    $value = preg_replace('/\s+/', '', $value);
    return strtoupper($value);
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

function buildInsertSql(string $table, array $data): array {
    $columns = array_keys($data);
    $placeholders = array_fill(0, count($columns), '?');
    $sql = "INSERT INTO `{$table}` (`" . implode('`, `', $columns) . "`) VALUES (" . implode(', ', $placeholders) . ")";
    return [$sql, array_values($data)];
}

/*
    สร้างรหัส LOT แบบที่ต้องการ:
    รหัสสินค้า UOK690150
    LOT แรก   UOK69015001
    LOT ถัดไป UOK69015002
    LOT ถัดไป UOK69015003

    หลักการ:
    - ดู LOT ทั้งหมดของสินค้านี้
    - หาเลขท้ายที่เป็นตัวเลขหลังรหัสสินค้า
    - ถ้าเจอเลขท้ายสูงสุด ให้ +1
    - ถ้า LOT เก่าเป็นภาษาไทย เช่น "ยอดยกมา" ให้นับเป็น LOT เดิม 1 รายการ
      ดังนั้น LOT ถัดไปจะไม่กลับไปเป็น 01 ซ้ำ
*/
function nextLotBarcodeByProductCode(PDO $pdo, int $productId, string $productCode): string {
    $productCode = normalizeCode($productCode);

    $stmt = $pdo->prepare("
        SELECT
            id,
            lot_no,
            " . (columnExists($pdo, 'product_lots', 'lot_barcode') ? "lot_barcode" : "NULL AS lot_barcode") . "
        FROM product_lots
        WHERE product_id = ?
        ORDER BY received_date ASC, id ASC
    ");
    $stmt->execute([$productId]);
    $lots = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $maxSuffix = 0;
    $totalLots = count($lots);

    foreach ($lots as $lot) {
        $candidates = [
            normalizeCode($lot['lot_barcode'] ?? ''),
            normalizeCode($lot['lot_no'] ?? '')
        ];

        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }

            if (strpos($candidate, $productCode) === 0) {
                $suffix = substr($candidate, strlen($productCode));

                if (ctype_digit($suffix)) {
                    $maxSuffix = max($maxSuffix, (int)$suffix);
                }
            }
        }
    }

    /*
        ถ้า LOT เก่ายังไม่มีรหัสรูปแบบใหม่เลย แต่มี LOT อยู่แล้ว
        ให้ LOT ถัดไปนับต่อจากจำนวน LOT เดิม
        เช่นมี "ยอดยกมา" อยู่ 1 LOT แล้ว LOT ใหม่ต้องเป็น UOK69015002
    */
    $next = max($maxSuffix, $totalLots) + 1;

    do {
        $suffix = $next <= 99
            ? str_pad((string)$next, 2, '0', STR_PAD_LEFT)
            : (string)$next;

        $nextCode = $productCode . $suffix;

        if (columnExists($pdo, 'product_lots', 'lot_barcode')) {
            $check = $pdo->prepare("
                SELECT id
                FROM product_lots
                WHERE lot_barcode = ?
                LIMIT 1
            ");
            $check->execute([$nextCode]);
        } else {
            $check = $pdo->prepare("
                SELECT id
                FROM product_lots
                WHERE lot_no = ?
                LIMIT 1
            ");
            $check->execute([$nextCode]);
        }

        if (!$check->fetch()) {
            return $nextCode;
        }

        $next++;
    } while (true);
}

function syncProductQty(PDO $pdo, int $productId): void {
    if (!columnExists($pdo, 'products', 'qty')) {
        return;
    }

    $stmt = $pdo->prepare("
        UPDATE products
        SET qty = (
            SELECT COALESCE(SUM(remain_qty), 0)
            FROM product_lots
            WHERE product_id = ?
        )
        WHERE id = ?
    ");
    $stmt->execute([$productId, $productId]);
}

$product_id = (int)($_GET['product_id'] ?? 0);
$error = "";

if (!$product_id) {
    header("Location: index.php");
    exit;
}

$statusSql = columnExists($pdo, "products", "status")
    ? "AND status = 'active'"
    : "";

$productStmt = $pdo->prepare("
    SELECT *
    FROM products
    WHERE id = ?
    {$statusSql}
");
$productStmt->execute([$product_id]);
$product = $productStmt->fetch(PDO::FETCH_ASSOC);

if (!$product) {
    header("Location: index.php");
    exit;
}

$productCode = normalizeCode($product['code'] ?? '');
$today = date('Y-m-d');
$defaultLotBarcode = nextLotBarcodeByProductCode($pdo, $product_id, $productCode);

$movement_date = $_POST['movement_date'] ?? $today;

/*
    lot_barcode และ lot_no ให้เป็นค่าเดียวกัน
    เช่น UOK69015001
*/
$lot_barcode = normalizeCode($_POST['lot_barcode'] ?? $defaultLotBarcode);
$lot_no = normalizeCode($_POST['lot_no'] ?? $lot_barcode);

$cost_price = $_POST['cost_price'] ?? '';
$in_qty = $_POST['in_qty'] ?? '';
$expiry_date = $_POST['expiry_date'] ?? '';
$receive_doc_no = trim($_POST['receive_doc_no'] ?? '');
$supplier_name = trim($_POST['supplier_name'] ?? '');
$delivery_no = trim($_POST['delivery_no'] ?? '');
$description = trim($_POST['description'] ?? 'รับสินค้าเข้า');
$note = trim($_POST['note'] ?? '');
$submit_action = $_POST['submit_action'] ?? 'save';

$hasLotBarcode = columnExists($pdo, 'product_lots', 'lot_barcode');

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $expiryDateForDb = $expiry_date === '' ? null : $expiry_date;
    $costPriceFloat = (float)$cost_price;
    $inQtyInt = (int)$in_qty;

    if ($lot_no === "" && $lot_barcode !== "") {
        $lot_no = $lot_barcode;
    }

    if ($lot_barcode === "" && $lot_no !== "") {
        $lot_barcode = $lot_no;
    }

    if ($movement_date === '') {
        $error = "กรุณาเลือกวันที่รับเข้า";
    } elseif ($lot_no === "") {
        $error = "กรุณากรอกเลข LOT";
    } elseif ($lot_barcode === "") {
        $error = "กรุณากรอกรหัสบาร์โค้ด LOT";
    } elseif (!preg_match('/^[A-Z0-9._-]{3,100}$/', $lot_barcode)) {
        $error = "รหัสบาร์โค้ด LOT ต้องเป็นภาษาอังกฤษ/ตัวเลข และใช้ได้เฉพาะ . _ -";
    } elseif (strpos($lot_barcode, $productCode) !== 0) {
        $error = "รหัสบาร์โค้ด LOT ต้องขึ้นต้นด้วยรหัสสินค้า {$productCode} เช่น {$productCode}01";
    } elseif ($cost_price === '' || !is_numeric($cost_price) || $costPriceFloat < 0) {
        $error = "ต้นทุนต้องเป็นตัวเลข และต้องไม่ติดลบ";
    } elseif ($in_qty === '' || !is_numeric($in_qty) || $inQtyInt <= 0) {
        $error = "จำนวนรับเข้าต้องมากกว่า 0";
    } elseif ($expiryDateForDb && $expiryDateForDb < $movement_date) {
        $error = "วันหมดอายุต้องไม่น้อยกว่าวันรับเข้า";
    } else {
        $checkLotStmt = $pdo->prepare("
            SELECT id
            FROM product_lots
            WHERE product_id = ?
              AND lot_no = ?
            LIMIT 1
        ");
        $checkLotStmt->execute([$product_id, $lot_no]);

        if ($checkLotStmt->fetch(PDO::FETCH_ASSOC)) {
            $error = "LOT {$lot_no} มีอยู่แล้วในสินค้านี้ กรุณาใช้ LOT ใหม่";
        }
    }

    if ($error === "" && $hasLotBarcode) {
        $checkBarcodeStmt = $pdo->prepare("
            SELECT id
            FROM product_lots
            WHERE lot_barcode = ?
            LIMIT 1
        ");
        $checkBarcodeStmt->execute([$lot_barcode]);

        if ($checkBarcodeStmt->fetch(PDO::FETCH_ASSOC)) {
            $error = "รหัสบาร์โค้ด LOT {$lot_barcode} มีอยู่แล้ว กรุณาใช้รหัสอื่น";
        }
    }

    if ($error === "") {
        if (columnExists($pdo, 'products', 'barcode')) {
            $checkProductBarcode = $pdo->prepare("
                SELECT id
                FROM products
                WHERE code = ?
                   OR barcode = ?
                LIMIT 1
            ");
            $checkProductBarcode->execute([$lot_barcode, $lot_barcode]);
        } else {
            $checkProductBarcode = $pdo->prepare("
                SELECT id
                FROM products
                WHERE code = ?
                LIMIT 1
            ");
            $checkProductBarcode->execute([$lot_barcode]);
        }

        if ($checkProductBarcode->fetch()) {
            $error = "รหัสบาร์โค้ด LOT {$lot_barcode} ซ้ำกับรหัสสินค้า กรุณาใช้รหัสอื่น";
        }
    }

    if ($error === "") {
        try {
            $pdo->beginTransaction();

            $lotNoteParts = [];
            if ($receive_doc_no !== '') $lotNoteParts[] = "เลขที่รับเข้า: " . $receive_doc_no;
            if ($supplier_name !== '') $lotNoteParts[] = "ผู้ขาย/แหล่งที่มา: " . $supplier_name;
            if ($delivery_no !== '') $lotNoteParts[] = "เลขที่ใบส่งของ: " . $delivery_no;
            if ($note !== '') $lotNoteParts[] = "หมายเหตุ: " . $note;
            $fullNote = implode(" | ", $lotNoteParts);

            $lotData = [
                'product_id' => $product_id,
                'lot_no' => $lot_barcode,
                'cost_price' => $costPriceFloat,
                'qty' => $inQtyInt,
                'remain_qty' => $inQtyInt,
                'received_date' => $movement_date,
                'expiry_date' => $expiryDateForDb
            ];

            if ($hasLotBarcode) {
                $lotData['lot_barcode'] = $lot_barcode;
            }

            if (columnExists($pdo, 'product_lots', 'note')) {
                $lotData['note'] = $fullNote;
            }

            [$lotSql, $lotParams] = buildInsertSql('product_lots', $lotData);
            $lotStmt = $pdo->prepare($lotSql);
            $lotStmt->execute($lotParams);

            $lotId = (int)$pdo->lastInsertId();

            $movementDescription = $description !== '' ? $description : 'รับสินค้าเข้า';
            $movementDescription .= " / LOT: " . $lot_barcode . " / Barcode: " . $lot_barcode;

            $movementNoteParts = [];
            if ($receive_doc_no !== '') $movementNoteParts[] = "เลขที่รับเข้า: " . $receive_doc_no;
            if ($supplier_name !== '') $movementNoteParts[] = "ผู้ขาย/แหล่งที่มา: " . $supplier_name;
            if ($delivery_no !== '') $movementNoteParts[] = "เลขที่ใบส่งของ: " . $delivery_no;
            if ($expiryDateForDb) $movementNoteParts[] = "หมดอายุ: " . $expiryDateForDb;
            if ($note !== '') $movementNoteParts[] = $note;
            $movementNote = implode(" | ", $movementNoteParts);

            $movementData = [
                'product_id' => $product_id,
                'movement_date' => $movement_date,
                'description' => $movementDescription,
                'in_qty' => $inQtyInt,
                'out_qty' => 0,
                'note' => $movementNote,
                'movement_type' => 'IN'
            ];

            if (columnExists($pdo, 'stock_movements', 'lot_id')) {
                $movementData['lot_id'] = $lotId;
            }

            if (columnExists($pdo, 'stock_movements', 'unit_cost')) {
                $movementData['unit_cost'] = $costPriceFloat;
            }

            if (columnExists($pdo, 'stock_movements', 'total_cost')) {
                $movementData['total_cost'] = $costPriceFloat * $inQtyInt;
            }

            if (columnExists($pdo, 'stock_movements', 'unit_price')) {
                $movementData['unit_price'] = 0;
            }

            if (columnExists($pdo, 'stock_movements', 'total_price')) {
                $movementData['total_price'] = 0;
            }

            [$movementSql, $movementParams] = buildInsertSql('stock_movements', $movementData);
            $moveStmt = $pdo->prepare($movementSql);
            $moveStmt->execute($movementParams);

            syncProductQty($pdo, $product_id);

            if (function_exists("saveLog")) {
                saveLog(
                    $pdo,
                    "รับสินค้าเข้า",
                    "สินค้า {$productCode} {$product['name']} | LOT {$lot_barcode} | Barcode {$lot_barcode} | จำนวน {$inQtyInt} | ต้นทุน {$costPriceFloat}"
                );
            }

            $pdo->commit();

            if ($submit_action === 'save_print') {
                header("Location: print_barcode.php?lot_id=" . $lotId);
            } else {
                header("Location: stock_card.php?product_id=" . $product_id . "&stock_in=1");
            }
            exit;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = "บันทึกไม่สำเร็จ: " . $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>รับสินค้าเข้า / สร้าง LOT | U.OK ERP</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background:#f3f4f6;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}
.main-content { padding:24px; }
.page-wrap { max-width:1120px; margin:auto; }
.breadcrumb-text { color:#6b7280; font-size:14px; margin-bottom:12px; }
.breadcrumb-text a { color:#2563eb; text-decoration:none; font-weight:800; }
.hero {
    background:linear-gradient(135deg,#111827,#1f2937);
    color:#ffffff;
    border-radius:18px;
    padding:24px 28px;
    margin-bottom:16px;
    box-shadow:0 14px 32px rgba(15,23,42,.18);
    display:flex;
    justify-content:space-between;
    gap:14px;
    align-items:flex-start;
}
.hero h1 { font-size:28px; font-weight:900; margin:0 0 8px; }
.hero .meta { color:#cbd5e1; line-height:1.7; }
.product-code-pill {
    background:#2563eb;
    color:#ffffff;
    padding:8px 12px;
    border-radius:999px;
    font-weight:900;
    white-space:nowrap;
}
.form-card,
.preview-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:18px;
    padding:22px;
    box-shadow:0 8px 22px rgba(15,23,42,.06);
}
.preview-card { position:sticky; top:16px; }
.help-box {
    background:#ecfdf5;
    border:1px solid #bbf7d0;
    color:#166534;
    border-radius:14px;
    padding:14px 16px;
    font-size:14px;
    line-height:1.7;
    margin-bottom:14px;
}
.warning-box {
    background:#fff7ed;
    border:1px solid #fed7aa;
    color:#9a3412;
    border-radius:14px;
    padding:14px 16px;
    font-size:14px;
    line-height:1.7;
    margin-bottom:14px;
}
.danger-box {
    background:#fee2e2;
    border:1px solid #fecaca;
    color:#991b1b;
    border-radius:14px;
    padding:14px 16px;
    font-size:14px;
    line-height:1.7;
    margin-bottom:14px;
}
.section-title {
    font-size:17px;
    font-weight:900;
    margin:8px 0 14px;
    padding-bottom:8px;
    border-bottom:1px solid #e5e7eb;
}
.form-label { font-weight:800; color:#374151; margin-bottom:7px; }
.form-control {
    border-radius:12px;
    padding:11px 14px;
    border:1px solid #d1d5db;
}
.form-control:focus {
    border-color:#2563eb;
    box-shadow:0 0 0 4px rgba(37,99,235,.12);
}
.form-hint { font-size:12px; color:#6b7280; margin-top:5px; line-height:1.45; }
.summary-row {
    display:grid;
    grid-template-columns:repeat(3,1fr);
    gap:12px;
    margin:18px 0;
}
.summary-card {
    background:#f9fafb;
    border:1px solid #e5e7eb;
    border-radius:14px;
    padding:16px;
}
.summary-label { color:#6b7280; font-size:13px; margin-bottom:6px; font-weight:800; }
.summary-value { font-size:24px; font-weight:900; }
.btn { border-radius:12px; padding:10px 16px; font-weight:800; }
.action-bar { display:flex; flex-wrap:wrap; gap:10px; margin-top:22px; }
.required-mark { color:#dc2626; }
.preview-row { border-bottom:1px solid #eef2f7; padding:9px 0; }
.preview-row:last-child { border-bottom:0; }
.preview-label { color:#64748b; font-size:12px; font-weight:800; }
.preview-value { font-weight:900; margin-top:2px; word-break:break-word; }
.barcode-big {
    font-size:22px;
    letter-spacing:1px;
    background:#0f172a;
    color:#dbeafe;
    border-radius:14px;
    padding:12px;
    margin-top:6px;
}
.lot-example { display:grid; gap:7px; margin-top:8px; }
.lot-pill {
    display:inline-flex;
    width:max-content;
    align-items:center;
    background:#f8fafc;
    border:1px solid #e5e7eb;
    color:#111827;
    padding:7px 10px;
    border-radius:999px;
    font-size:13px;
    font-weight:900;
}
@media(max-width:900px) {
    .main-content { padding:16px; }
    .hero { display:block; }
    .product-code-pill { display:inline-flex; margin-top:10px; }
    .summary-row { grid-template-columns:1fr; }
    .preview-card { position:static; margin-top:14px; }
}
</style>
</head>

<body>

<div class="container-fluid">
<div class="row">

<div class="col-md-2 p-0">
    <?php include 'sidebar.php'; ?>
</div>

<div class="col-md-10 main-content">
<div class="page-wrap">

<div class="breadcrumb-text">
    <a href="index.php">ภาพรวมคลังสินค้า</a> &gt;
    <a href="stock_card.php?product_id=<?= (int)$product_id ?>">Stock Card</a> &gt;
    รับสินค้าเข้า / สร้าง LOT
</div>

<div class="hero">
    <div>
        <h1>รับสินค้าเข้า / สร้าง LOT</h1>
        <div class="meta">
            สินค้า: <?= h($product['name']) ?><br>
            รหัสสินค้า: <?= h($productCode) ?>
        </div>
    </div>

    <div class="product-code-pill">
        <?= h($productCode) ?>
    </div>
</div>

<?php if (!$hasLotBarcode): ?>
    <div class="danger-box">
        <strong>ยังไม่มีคอลัมน์ lot_barcode ในตาราง product_lots</strong><br>
        ให้รัน SQL นี้ก่อน:
        <pre class="mt-2 mb-0">ALTER TABLE product_lots ADD lot_barcode VARCHAR(100) NULL AFTER lot_no;</pre>
    </div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger">
        <?= h($error) ?>
    </div>
<?php endif; ?>

<div class="row g-3">

<div class="col-lg-8">
<div class="form-card">

<div class="help-box">
    <b>ระบบสร้างรหัส LOT ตามรหัสสินค้า + ลำดับ LOT</b><br>
    ตัวอย่าง: รหัสสินค้า <b><?= h($productCode) ?></b>
    → LOT แรก <b><?= h($productCode) ?>01</b>,
    LOT ถัดไป <b><?= h($productCode) ?>02</b>
</div>

<div class="warning-box">
    <b>สำคัญ:</b>
    ห้ามใส่รหัสแบบ <b><?= h($productCode) ?>-<?= h($productCode) ?>01</b>
    ให้ใช้แบบสั้นเท่านั้น เช่น <b><?= h($productCode) ?>01</b>
</div>

<form method="post" id="stockInForm" onsubmit="return confirmStockIn();">

    <div class="section-title">ข้อมูล LOT / บาร์โค้ด</div>

    <div class="row">
        <div class="col-md-4 mb-3">
            <label class="form-label">วันที่รับเข้า <span class="required-mark">*</span></label>
            <input class="form-control" type="date" name="movement_date" id="movement_date" value="<?= h($movement_date) ?>" required>
        </div>

        <div class="col-md-4 mb-3">
            <label class="form-label">รหัสบาร์โค้ด LOT <span class="required-mark">*</span></label>
            <input class="form-control" name="lot_barcode" id="lot_barcode" value="<?= h($lot_barcode) ?>" placeholder="<?= h($productCode) ?>01" required>
            <div class="form-hint">ใช้สำหรับสแกนขาย เช่น <?= h($productCode) ?>01</div>
        </div>

        <div class="col-md-4 mb-3">
            <label class="form-label">เลข LOT <span class="required-mark">*</span></label>
            <input class="form-control" name="lot_no" id="lot_no" value="<?= h($lot_no) ?>" placeholder="<?= h($productCode) ?>01" required>
            <div class="form-hint">ระบบตั้งให้เหมือนบาร์โค้ด LOT</div>
        </div>
    </div>

    <div class="row">
        <div class="col-md-4 mb-3">
            <label class="form-label">วันหมดอายุ</label>
            <input class="form-control" type="date" name="expiry_date" id="expiry_date" value="<?= h($expiry_date) ?>">
            <div class="form-hint">ถ้าไม่มีวันหมดอายุ เว้นว่างได้</div>
        </div>

        <div class="col-md-4 mb-3">
            <label class="form-label">ต้นทุนต่อชิ้น <span class="required-mark">*</span></label>
            <input class="form-control" type="number" name="cost_price" id="cost_price" min="0" step="0.01" value="<?= h($cost_price) ?>" placeholder="เช่น 25.00" required>
        </div>

        <div class="col-md-4 mb-3">
            <label class="form-label">จำนวนรับเข้า <span class="required-mark">*</span></label>
            <input class="form-control" type="number" name="in_qty" id="in_qty" min="1" step="1" value="<?= h($in_qty) ?>" placeholder="เช่น 500" required>
        </div>
    </div>

    <div class="summary-row">
        <div class="summary-card">
            <div class="summary-label">จำนวนรับเข้า</div>
            <div class="summary-value" id="previewQty">0</div>
        </div>
        <div class="summary-card">
            <div class="summary-label">ต้นทุนต่อชิ้น</div>
            <div class="summary-value" id="previewCost">0.00</div>
        </div>
        <div class="summary-card">
            <div class="summary-label">มูลค่ารวม LOT นี้</div>
            <div class="summary-value" id="previewTotal">0.00</div>
        </div>
    </div>

    <div class="section-title">ข้อมูลเอกสาร / ที่มา</div>

    <div class="row">
        <div class="col-md-4 mb-3">
            <label class="form-label">รายการ</label>
            <input class="form-control" name="description" id="description" value="<?= h($description) ?>" required>
        </div>

        <div class="col-md-4 mb-3">
            <label class="form-label">เลขที่เอกสารรับเข้า</label>
            <input class="form-control" name="receive_doc_no" id="receive_doc_no" value="<?= h($receive_doc_no) ?>" placeholder="เช่น RCV-20260629-001">
        </div>

        <div class="col-md-4 mb-3">
            <label class="form-label">เลขที่ใบส่งของ</label>
            <input class="form-control" name="delivery_no" id="delivery_no" value="<?= h($delivery_no) ?>" placeholder="เช่น DN-001">
        </div>
    </div>

    <div class="mb-3">
        <label class="form-label">ผู้ขาย / โรงงาน / แหล่งที่มา</label>
        <input class="form-control" name="supplier_name" id="supplier_name" value="<?= h($supplier_name) ?>" placeholder="เช่น โรงงานผลิต / Supplier A">
    </div>

    <div class="mb-3">
        <label class="form-label">หมายเหตุ</label>
        <textarea
            class="form-control"
            name="note"
            id="note"
            rows="3"
            placeholder="เช่น รับสินค้าจากโรงงาน / ซื้อเข้า / ผลิตเพิ่ม / ตรวจรับโดยใคร"
        ><?= h($note) ?></textarea>
    </div>

    <div class="action-bar">
        <button class="btn btn-success" type="submit" name="submit_action" value="save">
            บันทึกรับเข้า
        </button>

        <button class="btn btn-primary" type="submit" name="submit_action" value="save_print">
            บันทึกและพิมพ์บาร์โค้ด
        </button>

        <a class="btn btn-secondary" href="stock_card.php?product_id=<?= (int)$product_id ?>">
            กลับ Stock Card
        </a>
    </div>

</form>

</div>
</div>

<div class="col-lg-4">
<div class="preview-card">
    <div class="section-title">ตัวอย่าง LOT ที่จะบันทึก</div>

    <div class="preview-row">
        <div class="preview-label">สินค้า</div>
        <div class="preview-value"><?= h($productCode) ?> - <?= h($product['name']) ?></div>
    </div>

    <div class="preview-row">
        <div class="preview-label">รหัสบาร์โค้ด LOT</div>
        <div class="barcode-big" id="previewLotBarcode"><?= h($lot_barcode) ?></div>
    </div>

    <div class="preview-row">
        <div class="preview-label">เลข LOT</div>
        <div class="preview-value" id="previewLotNo"><?= h($lot_no) ?></div>
    </div>

    <div class="preview-row">
        <div class="preview-label">ตัวอย่างลำดับ LOT</div>
        <div class="lot-example">
            <span class="lot-pill"><?= h($productCode) ?>01</span>
            <span class="lot-pill"><?= h($productCode) ?>02</span>
            <span class="lot-pill"><?= h($productCode) ?>03</span>
        </div>
    </div>

    <div class="preview-row">
        <div class="preview-label">ตอนขายสินค้า</div>
        <div class="preview-value">
            สแกน <span id="previewScanLot"><?= h($lot_barcode) ?></span><br>
            ระบบจะตัด LOT นี้โดยตรง
        </div>
    </div>
</div>
</div>

</div>

</div>
</div>

</div>
</div>

<script>
const productCode = <?= json_encode($productCode, JSON_UNESCAPED_UNICODE) ?>;

function normalizeCodeClient(value) {
    return String(value || '').trim().replace(/\s+/g, '').toUpperCase();
}

function numberFormat(value, decimals = 2) {
    return Number(value || 0).toLocaleString('th-TH', {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals
    });
}

function updatePreview() {
    const qty = Number(document.getElementById('in_qty').value || 0);
    const cost = Number(document.getElementById('cost_price').value || 0);
    const total = qty * cost;

    const lotBarcodeInput = document.getElementById('lot_barcode');
    const lotNoInput = document.getElementById('lot_no');

    const lotBarcode = normalizeCodeClient(lotBarcodeInput.value);
    const lotNo = normalizeCodeClient(lotNoInput.value);

    document.getElementById('previewQty').innerText = qty.toLocaleString('th-TH');
    document.getElementById('previewCost').innerText = numberFormat(cost, 2);
    document.getElementById('previewTotal').innerText = numberFormat(total, 2);

    document.getElementById('previewLotBarcode').innerText = lotBarcode || '-';
    document.getElementById('previewLotNo').innerText = lotNo || '-';
    document.getElementById('previewScanLot').innerText = lotBarcode || '-';
}

function syncLotNoFromBarcode() {
    const lotBarcodeInput = document.getElementById('lot_barcode');
    const lotNoInput = document.getElementById('lot_no');

    const lotBarcode = normalizeCodeClient(lotBarcodeInput.value);
    lotBarcodeInput.value = lotBarcode;

    /*
        บังคับให้ lot_no เท่ากับ lot_barcode
        เพื่อไม่ให้เกิด UOK690150-UOK69015001
    */
    lotNoInput.value = lotBarcode;

    updatePreview();
}

function confirmStockIn() {
    const productName = <?= json_encode($product['name'], JSON_UNESCAPED_UNICODE) ?>;
    const date = document.getElementById('movement_date').value;

    const lotBarcodeInput = document.getElementById('lot_barcode');
    const lotNoInput = document.getElementById('lot_no');

    const lotBarcode = normalizeCodeClient(lotBarcodeInput.value);

    lotBarcodeInput.value = lotBarcode;
    lotNoInput.value = lotBarcode;

    const expiryDate = document.getElementById('expiry_date').value || '-';
    const qty = Number(document.getElementById('in_qty').value || 0);
    const cost = Number(document.getElementById('cost_price').value || 0);
    const total = qty * cost;
    const supplier = document.getElementById('supplier_name').value.trim() || '-';

    if (!lotBarcode || qty <= 0 || cost < 0) {
        alert('กรุณากรอกข้อมูลรับเข้าให้ครบถ้วน');
        return false;
    }

    if (!/^[A-Z0-9._-]{3,100}$/.test(lotBarcode)) {
        alert('รหัสบาร์โค้ด LOT ต้องเป็นภาษาอังกฤษ/ตัวเลข และใช้ได้เฉพาะ . _ -');
        lotBarcodeInput.focus();
        return false;
    }

    if (!lotBarcode.startsWith(productCode)) {
        alert('รหัสบาร์โค้ด LOT ต้องขึ้นต้นด้วยรหัสสินค้า ' + productCode + ' เช่น ' + productCode + '01');
        lotBarcodeInput.focus();
        return false;
    }

    if (lotBarcode.includes(productCode + '-')) {
        alert('รูปแบบ LOT ไม่ถูกต้อง\n\nให้ใช้ ' + productCode + '01 ไม่ใช่ ' + productCode + '-' + productCode + '01');
        lotBarcodeInput.focus();
        return false;
    }

    const message =
        'ยืนยันรับสินค้าเข้าใช่หรือไม่?\n\n' +
        'สินค้า: ' + productCode + ' - ' + productName + '\n' +
        'วันที่รับเข้า: ' + date + '\n' +
        'รหัสบาร์โค้ด LOT: ' + lotBarcode + '\n' +
        'เลข LOT: ' + lotBarcode + '\n' +
        'วันหมดอายุ: ' + expiryDate + '\n' +
        'จำนวนรับเข้า: ' + qty.toLocaleString('th-TH') + '\n' +
        'ต้นทุนต่อชิ้น: ' + numberFormat(cost, 2) + '\n' +
        'มูลค่ารวม: ' + numberFormat(total, 2) + '\n' +
        'ผู้ขาย/แหล่งที่มา: ' + supplier + '\n\n' +
        'หลังบันทึก ระบบจะสร้าง LOT ใหม่และเพิ่มยอดคงเหลือทันที';

    return confirm(message);
}

['in_qty', 'cost_price', 'lot_barcode', 'lot_no'].forEach(function(id) {
    const el = document.getElementById(id);

    if (el) {
        el.addEventListener('input', updatePreview);
        el.addEventListener('change', updatePreview);
    }
});

document.getElementById('lot_barcode').addEventListener('blur', syncLotNoFromBarcode);
document.getElementById('lot_no').addEventListener('blur', syncLotNoFromBarcode);

updatePreview();
</script>

</body>
</html>
