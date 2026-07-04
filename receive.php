<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse']);

require_once "db.php";

if (file_exists("log_helper.php")) {
    require_once "log_helper.php";
}

date_default_timezone_set('Asia/Bangkok');

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function normCode($value) {
    $value = trim((string)$value);
    $value = preg_replace('/\s+/', '', $value);
    return strtoupper($value);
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

function buildInsertSql(string $table, array $data): array {
    $columns = array_keys($data);
    $marks = array_fill(0, count($columns), "?");

    $sql = "INSERT INTO `{$table}` (`" . implode("`, `", $columns) . "`) VALUES (" . implode(", ", $marks) . ")";

    return [$sql, array_values($data)];
}

$hasProductStatus = tableHasColumn($pdo, "products", "status");
$hasProductQty = tableHasColumn($pdo, "products", "qty");

$hasLotBarcode = tableHasColumn($pdo, "product_lots", "lot_barcode");
$hasLotSalePrice = tableHasColumn($pdo, "product_lots", "sale_price");

$productWhere = $hasProductStatus ? "WHERE status = 'active'" : "";

$products = $pdo->query("
    SELECT *
    FROM products
    {$productWhere}
    ORDER BY code ASC
")->fetchAll(PDO::FETCH_ASSOC);

$error = "";

$postProductId = $_POST['product_id'] ?? ($_GET['product_id'] ?? '');
$postLotNo = normCode($_POST['lot_no'] ?? '');
$postLotBarcode = normCode($_POST['lot_barcode'] ?? '');
$postCostPrice = trim($_POST['cost_price'] ?? '');
$postSalePrice = trim($_POST['sale_price'] ?? '');
$postQty = trim($_POST['qty'] ?? '');
$postReceivedDate = trim($_POST['received_date'] ?? date('Y-m-d'));
$postExpiryDate = trim($_POST['expiry_date'] ?? '');

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $product_id = (int)($_POST['product_id'] ?? 0);
    $lot_no = normCode($_POST['lot_no'] ?? '');
    $lot_barcode = normCode($_POST['lot_barcode'] ?? '');
    $cost_price_raw = trim($_POST['cost_price'] ?? '');
    $sale_price_raw = trim($_POST['sale_price'] ?? '');
    $qty_raw = trim($_POST['qty'] ?? '');
    $received_date = trim($_POST['received_date'] ?? date('Y-m-d'));
    $expiry_date = trim($_POST['expiry_date'] ?? '');

    if ($lot_barcode === "" && $lot_no !== "") {
        $lot_barcode = $lot_no;
    }

    if ($product_id <= 0 || $lot_no === "" || $cost_price_raw === "" || $sale_price_raw === "" || $qty_raw === "" || $received_date === "") {
        $error = "กรุณากรอกข้อมูลให้ครบ";
    } elseif (!preg_match('/^[A-Z0-9._-]{3,100}$/', $lot_no)) {
        $error = "รหัส LOT ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-100 ตัว และใช้ได้เฉพาะ . _ - เช่น UOK69015001";
    } elseif (!preg_match('/^[A-Z0-9._-]{3,100}$/', $lot_barcode)) {
        $error = "บาร์โค้ด LOT ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-100 ตัว และใช้ได้เฉพาะ . _ -";
    } elseif (!is_numeric($cost_price_raw) || (float)$cost_price_raw < 0) {
        $error = "ต้นทุนต้องเป็นตัวเลข และห้ามติดลบ";
    } elseif (!is_numeric($sale_price_raw) || (float)$sale_price_raw <= 0) {
        $error = "ราคาขายต้องเป็นตัวเลข และมากกว่า 0";
    } elseif (!is_numeric($qty_raw) || (int)$qty_raw <= 0) {
        $error = "จำนวนรับเข้าต้องเป็นตัวเลข และมากกว่า 0";
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $received_date)) {
        $error = "วันที่รับเข้าไม่ถูกต้อง";
    } elseif ($expiry_date !== "" && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry_date)) {
        $error = "วันหมดอายุไม่ถูกต้อง";
    } elseif ($expiry_date !== "" && $expiry_date < $received_date) {
        $error = "วันหมดอายุต้องไม่น้อยกว่าวันรับเข้า";
    }

    if ($error === "") {
        try {
            $pdo->beginTransaction();

            $productStatusSql = $hasProductStatus ? "AND status = 'active'" : "";

            $productStmt = $pdo->prepare("
                SELECT *
                FROM products
                WHERE id = ?
                {$productStatusSql}
                LIMIT 1
                FOR UPDATE
            ");
            $productStmt->execute([$product_id]);
            $product = $productStmt->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                throw new Exception("ไม่พบสินค้า หรือสินค้านี้ถูกปิดการใช้งานแล้ว");
            }

            $productCode = normCode($product['code'] ?? '');

            /*
                ระบบใหม่: LOT ต้องเป็นรหัสเต็ม เช่น
                สินค้า UOK690150
                LOT 1 = UOK69015001
                LOT 2 = UOK69015002
            */
            if ($productCode !== "" && strpos($lot_no, $productCode) !== 0) {
                throw new Exception("รหัส LOT ควรขึ้นต้นด้วยรหัสสินค้า {$productCode} เช่น {$productCode}01");
            }

            $checkLot = $pdo->prepare("
                SELECT id
                FROM product_lots
                WHERE product_id = ?
                  AND lot_no = ?
                LIMIT 1
            ");
            $checkLot->execute([$product_id, $lot_no]);

            if ($checkLot->fetch(PDO::FETCH_ASSOC)) {
                throw new Exception("รหัส LOT นี้มีอยู่แล้วในสินค้านี้: {$lot_no}");
            }

            if ($hasLotBarcode) {
                $checkBarcode = $pdo->prepare("
                    SELECT id
                    FROM product_lots
                    WHERE lot_barcode = ?
                    LIMIT 1
                ");
                $checkBarcode->execute([$lot_barcode]);

                if ($checkBarcode->fetch(PDO::FETCH_ASSOC)) {
                    throw new Exception("บาร์โค้ด LOT นี้มีอยู่แล้ว: {$lot_barcode}");
                }
            } else {
                $checkBarcode = $pdo->prepare("
                    SELECT id
                    FROM product_lots
                    WHERE lot_no = ?
                    LIMIT 1
                ");
                $checkBarcode->execute([$lot_barcode]);

                if ($checkBarcode->fetch(PDO::FETCH_ASSOC)) {
                    throw new Exception("รหัส LOT นี้มีอยู่แล้ว: {$lot_barcode}");
                }
            }

            $cost_price = (float)$cost_price_raw;
            $sale_price = (float)$sale_price_raw;
            $qty = (int)$qty_raw;

            $lotData = [
                "product_id" => $product_id,
                "lot_no" => $lot_no,
                "cost_price" => $cost_price,
                "qty" => $qty,
                "remain_qty" => $qty,
                "received_date" => $received_date,
                "expiry_date" => $expiry_date !== "" ? $expiry_date : null
            ];

            if ($hasLotBarcode) {
                $lotData = [
                    "product_id" => $product_id,
                    "lot_no" => $lot_no,
                    "lot_barcode" => $lot_barcode,
                    "cost_price" => $cost_price,
                ] + ($hasLotSalePrice ? ["sale_price" => $sale_price] : []) + [
                    "qty" => $qty,
                    "remain_qty" => $qty,
                    "received_date" => $received_date,
                    "expiry_date" => $expiry_date !== "" ? $expiry_date : null
                ];
            } elseif ($hasLotSalePrice) {
                $lotData = [
                    "product_id" => $product_id,
                    "lot_no" => $lot_no,
                    "cost_price" => $cost_price,
                    "sale_price" => $sale_price,
                    "qty" => $qty,
                    "remain_qty" => $qty,
                    "received_date" => $received_date,
                    "expiry_date" => $expiry_date !== "" ? $expiry_date : null
                ];
            }

            [$lotSql, $lotParams] = buildInsertSql("product_lots", $lotData);
            $stmt = $pdo->prepare($lotSql);
            $stmt->execute($lotParams);

            $lotId = (int)$pdo->lastInsertId();

            if ($hasProductQty) {
                $syncQty = $pdo->prepare("
                    UPDATE products
                    SET qty = (
                        SELECT COALESCE(SUM(remain_qty), 0)
                        FROM product_lots
                        WHERE product_id = ?
                    )
                    WHERE id = ?
                ");
                $syncQty->execute([$product_id, $product_id]);
            }

            /*
                บันทึก stock_movements ถ้ามีตารางนี้
            */
            try {
                $checkMovementTable = $pdo->query("SHOW TABLES LIKE 'stock_movements'")->fetchColumn();

                if ($checkMovementTable) {
                    $movementData = [
                        "product_id" => $product_id,
                        "movement_date" => $received_date,
                        "description" => "รับสินค้าเข้า LOT {$lot_no}",
                        "in_qty" => $qty,
                        "out_qty" => 0,
                        "note" => "LOT: {$lot_no} | Barcode: {$lot_barcode} | ต้นทุน: {$cost_price} | ราคาขาย: {$sale_price}",
                        "movement_type" => "IN"
                    ];

                    if (tableHasColumn($pdo, "stock_movements", "lot_id")) {
                        $movementData["lot_id"] = $lotId;
                    }

                    if (tableHasColumn($pdo, "stock_movements", "unit_cost")) {
                        $movementData["unit_cost"] = $cost_price;
                    }

                    if (tableHasColumn($pdo, "stock_movements", "unit_price")) {
                        $movementData["unit_price"] = $sale_price;
                    }

                    if (tableHasColumn($pdo, "stock_movements", "total_cost")) {
                        $movementData["total_cost"] = $cost_price * $qty;
                    }

                    if (tableHasColumn($pdo, "stock_movements", "total_price")) {
                        $movementData["total_price"] = $sale_price * $qty;
                    }

                    [$moveSql, $moveParams] = buildInsertSql("stock_movements", $movementData);
                    $moveStmt = $pdo->prepare($moveSql);
                    $moveStmt->execute($moveParams);
                }
            } catch (Exception $ignore) {
                /*
                    ถ้าตาราง stock_movements ไม่มี หรือ schema ไม่ตรง
                    ไม่ให้กระทบการรับสินค้าเข้า LOT
                */
            }

            if (function_exists("saveLog")) {
                saveLog(
                    $pdo,
                    "รับสินค้าเข้า",
                    "สินค้า: {$product['code']} - {$product['name']}, LOT: {$lot_no}, Barcode: {$lot_barcode}, จำนวน: {$qty}, ต้นทุน: {$cost_price}, ราคาขาย: {$sale_price}"
                );
            }

            $pdo->commit();

            header("Location: lots.php?received=1");
            exit;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = "เกิดข้อผิดพลาด: " . $e->getMessage();
        }
    }

    $postProductId = $product_id;
    $postLotNo = $lot_no;
    $postLotBarcode = $lot_barcode;
    $postCostPrice = $cost_price_raw;
    $postSalePrice = $sale_price_raw;
    $postQty = $qty_raw;
    $postReceivedDate = $received_date;
    $postExpiryDate = $expiry_date;
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>รับสินค้าเข้า / เพิ่ม LOT</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background:#f5f6f8;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}

.page-wrap {
    max-width:1050px;
}

.form-card,
.preview-card {
    background:#ffffff;
    border:1px solid #d1d5db;
    border-radius:16px;
    padding:22px;
    box-shadow:0 6px 18px rgba(15,23,42,.05);
}

.page-title {
    font-size:30px;
    font-weight:900;
    margin:0;
}

.page-subtitle {
    color:#6b7280;
    margin-top:6px;
    line-height:1.7;
}

label {
    font-weight:800;
    margin-bottom:6px;
}

.help-box {
    background:#eff6ff;
    border:1px solid #bfdbfe;
    color:#1e3a8a;
    border-radius:12px;
    padding:13px 15px;
    margin-bottom:14px;
    line-height:1.7;
}

.warning-box {
    background:#fff7ed;
    border:1px solid #fed7aa;
    color:#9a3412;
    border-radius:12px;
    padding:13px 15px;
    margin-bottom:14px;
    line-height:1.7;
}

.form-control,
.form-select {
    border-radius:10px;
    min-height:42px;
}

.form-control:focus,
.form-select:focus {
    border-color:#2563eb;
    box-shadow:0 0 0 3px rgba(37,99,235,.12);
}

.btn {
    border-radius:10px;
    font-weight:800;
}

.required {
    color:#dc2626;
}

.small-help {
    font-size:12px;
    color:#6b7280;
    margin-top:4px;
    line-height:1.5;
}

.preview-row {
    border-bottom:1px solid #eef2f7;
    padding:10px 0;
}

.preview-row:last-child {
    border-bottom:0;
}

.preview-label {
    color:#64748b;
    font-size:12px;
    font-weight:800;
}

.preview-value {
    font-weight:900;
    margin-top:3px;
    word-break:break-word;
}

.code-example {
    background:#0f172a;
    color:#dbeafe;
    border-radius:14px;
    padding:13px 15px;
    margin-top:14px;
    line-height:1.7;
    font-size:13px;
}

@media(max-width:900px) {
    .preview-card {
        margin-top:14px;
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

<div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
    <div>
        <h1 class="page-title">รับสินค้าเข้า / เพิ่ม LOT</h1>
        <div class="page-subtitle">
            เพิ่มสต๊อกสินค้าโดยแยกตาม LOT เช่น <strong>UOK69015001</strong>, <strong>UOK69015002</strong>
        </div>
    </div>

    <div class="d-flex gap-2 flex-wrap">
        <a href="add_product.php" class="btn btn-outline-primary">เพิ่มสินค้าแม่</a>
    </div>
</div>

<?php if (!$hasLotSalePrice): ?>
    <div class="warning-box">
        <strong>ตาราง product_lots ยังไม่มีคอลัมน์ sale_price</strong><br>
        ให้รัน SQL นี้ใน phpMyAdmin ก่อน เพื่อให้ราคาขายผูกกับ LOT:
        <pre class="mb-0 mt-2">ALTER TABLE product_lots ADD COLUMN sale_price DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER cost_price;</pre>
    </div>
<?php endif; ?>

<?php if (!$hasLotBarcode): ?>
    <div class="warning-box">
        <strong>ตาราง product_lots ยังไม่มีคอลัมน์ lot_barcode</strong><br>
        ให้รัน SQL นี้ใน phpMyAdmin ก่อน เพื่อให้สแกนขายตาม LOT ได้:
        <pre class="mb-0 mt-2">ALTER TABLE product_lots ADD COLUMN lot_barcode VARCHAR(100) NULL AFTER lot_no;</pre>
    </div>
<?php endif; ?>

<div class="help-box">
    <strong>รูปแบบใหม่:</strong>
    รหัสสินค้าแม่ใส่ที่หน้าเพิ่มสินค้า เช่น <strong>UOK690150</strong>
    ส่วนหน้านี้ให้กรอกรหัส LOT เต็ม เช่น <strong>UOK69015001</strong>, <strong>UOK69015002</strong>
    ไม่ต้องใส่แบบ <strong>UOK690150-LOT01</strong>
</div>

<?php if ($error): ?>
    <div class="alert alert-danger fw-bold">
        <?= e($error) ?>
    </div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="form-card">
            <form method="post" id="receiveForm" onsubmit="return confirmReceive();">

                <div class="mb-3">
                    <label>สินค้า <span class="required">*</span></label>
                    <select name="product_id" id="product_id" class="form-select" required>
                        <option value="">เลือกสินค้า</option>

                        <?php foreach($products as $p): ?>
                            <option
                                value="<?= e($p['id']) ?>"
                                data-code="<?= e($p['code']) ?>"
                                data-name="<?= e($p['name']) ?>"
                                <?= (string)$postProductId === (string)$p['id'] ? 'selected' : '' ?>>
                                <?= e($p['code']) ?> - <?= e($p['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <?php if (count($products) === 0): ?>
                        <div class="small-help text-danger fw-bold">
                            ยังไม่มีสินค้า active ให้รับเข้า กรุณาเพิ่มสินค้าแม่ก่อน
                        </div>
                    <?php endif; ?>
                </div>

                <div class="mb-3">
                    <label>รหัส LOT <span class="required">*</span></label>
                    <input
                        name="lot_no"
                        id="lot_no"
                        class="form-control"
                        value="<?= e($postLotNo) ?>"
                        placeholder="เช่น UOK69015001"
                        autocomplete="off"
                        required>
                    <div class="small-help">
                        กรอกเป็นรหัสเต็ม เช่น สินค้า UOK690150 → LOT แรก UOK69015001, LOT สอง UOK69015002
                    </div>
                </div>

                <div class="mb-3">
                    <label>บาร์โค้ด LOT</label>
                    <input
                        name="lot_barcode"
                        id="lot_barcode"
                        class="form-control"
                        value="<?= e($postLotBarcode) ?>"
                        placeholder="ถ้าไม่กรอก ระบบจะใช้รหัส LOT"
                        autocomplete="off">
                    <div class="small-help">
                        แนะนำให้ใช้ค่าเดียวกับรหัส LOT เพื่อให้สแกนขายได้ตรง LOT
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label>ต้นทุน/ชิ้น <span class="required">*</span></label>
                        <input
                            name="cost_price"
                            id="cost_price"
                            class="form-control"
                            type="number"
                            min="0"
                            step="0.01"
                            placeholder="เช่น 90.00"
                            value="<?= e($postCostPrice) ?>"
                            required>
                    </div>

                    <div class="col-md-6 mb-3">
                        <label>ราคาขาย/ชิ้น <span class="required">*</span></label>
                        <input
                            name="sale_price"
                            id="sale_price"
                            class="form-control"
                            type="number"
                            min="0.01"
                            step="0.01"
                            placeholder="เช่น 150.00"
                            value="<?= e($postSalePrice) ?>"
                            required>
                    </div>
                </div>

                <div class="mb-3">
                    <label>จำนวนรับเข้า <span class="required">*</span></label>
                    <input
                        name="qty"
                        id="qty"
                        class="form-control"
                        type="number"
                        min="1"
                        step="1"
                        placeholder="เช่น 100"
                        value="<?= e($postQty) ?>"
                        required>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label>วันที่รับเข้า <span class="required">*</span></label>
                        <input
                            type="date"
                            name="received_date"
                            id="received_date"
                            class="form-control"
                            value="<?= e($postReceivedDate) ?>"
                            required>
                    </div>

                    <div class="col-md-6 mb-3">
                        <label>วันหมดอายุ</label>
                        <input
                            type="date"
                            name="expiry_date"
                            id="expiry_date"
                            class="form-control"
                            value="<?= e($postExpiryDate) ?>">
                        <div class="small-help">
                            ถ้าไม่มีวันหมดอายุ สามารถเว้นว่างได้
                        </div>
                    </div>
                </div>

                <div class="d-flex gap-2 flex-wrap">
                    <button class="btn btn-primary">
                        บันทึกรับสินค้าเข้า
                    </button>

                    <a href="lots.php" class="btn btn-outline-secondary">
                        กลับหน้า LOT
                    </a>
                </div>

            </form>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="preview-card">
            <h5 class="fw-bold mb-3">ตัวอย่างข้อมูลที่จะบันทึก</h5>

            <div class="preview-row">
                <div class="preview-label">สินค้าแม่</div>
                <div class="preview-value" id="previewProduct">-</div>
            </div>

            <div class="preview-row">
                <div class="preview-label">รหัส LOT</div>
                <div class="preview-value" id="previewLot">-</div>
            </div>

            <div class="preview-row">
                <div class="preview-label">บาร์โค้ด LOT</div>
                <div class="preview-value" id="previewBarcode">-</div>
            </div>

            <div class="preview-row">
                <div class="preview-label">ต้นทุน/ชิ้น</div>
                <div class="preview-value"><span id="previewCost">0.00</span> บาท</div>
            </div>

            <div class="preview-row">
                <div class="preview-label">ราคาขาย/ชิ้น</div>
                <div class="preview-value"><span id="previewPrice">0.00</span> บาท</div>
            </div>

            <div class="preview-row">
                <div class="preview-label">จำนวนรับเข้า</div>
                <div class="preview-value"><span id="previewQty">0</span> ชิ้น</div>
            </div>

            <div class="code-example">
                ตัวอย่าง:<br>
                สินค้าแม่ <strong>UOK690150</strong><br>
                LOT 1 <strong>UOK69015001</strong><br>
                LOT 2 <strong>UOK69015002</strong><br>
                สแกน <strong>UOK69015001</strong> = ตัด LOT นั้นโดยตรง
            </div>
        </div>
    </div>
</div>

</div>
</div>

</div>
</div>

<script>
function normalizeCodeClient(value) {
    return String(value || '').trim().replace(/\s+/g, '').toUpperCase();
}

function formatMoney(value) {
    return Number(value || 0).toLocaleString('th-TH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });
}

function updatePreview() {
    const productSelect = document.getElementById('product_id');
    const option = productSelect.options[productSelect.selectedIndex];

    const productCode = option ? (option.dataset.code || '') : '';
    const productName = option ? (option.dataset.name || '') : '';

    const lotNo = normalizeCodeClient(document.getElementById('lot_no').value);
    const lotBarcode = normalizeCodeClient(document.getElementById('lot_barcode').value) || lotNo;

    const cost = document.getElementById('cost_price').value;
    const price = document.getElementById('sale_price').value;
    const qty = document.getElementById('qty').value;

    document.getElementById('previewProduct').innerText =
        productCode ? productCode + ' - ' + productName : '-';

    document.getElementById('previewLot').innerText = lotNo || '-';
    document.getElementById('previewBarcode').innerText = lotBarcode || '-';
    document.getElementById('previewCost').innerText = formatMoney(cost);
    document.getElementById('previewPrice').innerText = formatMoney(price);
    document.getElementById('previewQty').innerText = Number(qty || 0).toLocaleString('th-TH');
}

function confirmReceive() {
    const productSelect = document.getElementById('product_id');
    const option = productSelect.options[productSelect.selectedIndex];

    const productCode = option ? normalizeCodeClient(option.dataset.code || '') : '';
    const lotNoInput = document.getElementById('lot_no');
    const lotBarcodeInput = document.getElementById('lot_barcode');

    const lotNo = normalizeCodeClient(lotNoInput.value);
    const lotBarcode = normalizeCodeClient(lotBarcodeInput.value) || lotNo;

    lotNoInput.value = lotNo;
    lotBarcodeInput.value = lotBarcode;

    const cost = Number(document.getElementById('cost_price').value || 0);
    const price = Number(document.getElementById('sale_price').value || 0);
    const qty = Number(document.getElementById('qty').value || 0);

    if (!productSelect.value) {
        alert('กรุณาเลือกสินค้า');
        productSelect.focus();
        return false;
    }

    if (!/^[A-Z0-9._-]{3,100}$/.test(lotNo)) {
        alert('รหัส LOT ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-100 ตัว และใช้ได้เฉพาะ . _ - เช่น UOK69015001');
        lotNoInput.focus();
        return false;
    }

    if (!lotNo.startsWith(productCode)) {
        alert('รหัส LOT ควรขึ้นต้นด้วยรหัสสินค้า ' + productCode + '\\nเช่น ' + productCode + '01');
        lotNoInput.focus();
        return false;
    }

    if (cost < 0) {
        alert('ต้นทุนต้องไม่ติดลบ');
        return false;
    }

    if (price <= 0) {
        alert('ราคาขายต้องมากกว่า 0');
        return false;
    }

    if (qty <= 0) {
        alert('จำนวนรับเข้าต้องมากกว่า 0');
        return false;
    }

    return confirm(
        'ยืนยันรับสินค้าเข้าใช่หรือไม่?\\n\\n' +
        'สินค้า: ' + productCode + '\\n' +
        'รหัส LOT: ' + lotNo + '\\n' +
        'บาร์โค้ด LOT: ' + lotBarcode + '\\n' +
        'ต้นทุน/ชิ้น: ' + cost.toFixed(2) + '\\n' +
        'ราคาขาย/ชิ้น: ' + price.toFixed(2) + '\\n' +
        'จำนวนรับเข้า: ' + qty
    );
}

['product_id', 'lot_no', 'lot_barcode', 'cost_price', 'sale_price', 'qty'].forEach(function(id) {
    const el = document.getElementById(id);

    if (el) {
        el.addEventListener('input', updatePreview);
        el.addEventListener('change', updatePreview);
    }
});

updatePreview();
</script>

</body>
</html>
