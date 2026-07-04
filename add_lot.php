<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse']);

require_once "db.php";

if (file_exists("log_helper.php")) {
    require_once "log_helper.php";
}

$error = "";

function e($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function normCode($v) {
    $v = trim((string)$v);
    $v = preg_replace('/\s+/', '', $v);
    return strtoupper($v);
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

function hasCol($pdo, $table, $col) {
    $cols = tableColumns($pdo, $table);
    return isset($cols[$col]);
}

$productStatusWhere = hasCol($pdo, "products", "status") ? "WHERE status = 'active'" : "";
$products = $pdo->query("
    SELECT *
    FROM products
    {$productStatusWhere}
    ORDER BY code ASC
")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $product_id = $_POST['product_id'] ?? '';
    $lot_no = normCode($_POST['lot_no'] ?? '');
    $lot_barcode = normCode($_POST['lot_barcode'] ?? '');
    $cost_price_raw = trim($_POST['cost_price'] ?? '');
    $sale_price_raw = trim($_POST['sale_price'] ?? '');
    $qty_raw = trim($_POST['qty'] ?? '');
    $received_date = trim($_POST['received_date'] ?? date('Y-m-d'));
    $expiry_date = trim($_POST['expiry_date'] ?? '');

    if ($lot_barcode === "") {
        $lot_barcode = $lot_no;
    }

    if ($product_id === "" || $lot_no === "" || $cost_price_raw === "" || $sale_price_raw === "" || $qty_raw === "" || $received_date === "") {
        $error = "กรุณากรอกข้อมูลให้ครบ";
    } elseif (!preg_match('/^[A-Z0-9._-]{3,100}$/', $lot_no)) {
        $error = "รหัส LOT ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-100 ตัว และใช้ได้เฉพาะ . _ - เช่น UOK69015001";
    } elseif (!preg_match('/^[A-Z0-9._-]{3,100}$/', $lot_barcode)) {
        $error = "บาร์โค้ด LOT ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-100 ตัว และใช้ได้เฉพาะ . _ -";
    } elseif (!is_numeric($cost_price_raw) || (float)$cost_price_raw < 0) {
        $error = "ต้นทุนต่อชิ้นต้องเป็นตัวเลข และห้ามติดลบ";
    } elseif (!is_numeric($sale_price_raw) || (float)$sale_price_raw <= 0) {
        $error = "ราคาขายต่อชิ้นต้องเป็นตัวเลข และมากกว่า 0";
    } elseif (!ctype_digit($qty_raw) || (int)$qty_raw <= 0) {
        $error = "จำนวนรับเข้าต้องเป็นตัวเลขจำนวนเต็ม และมากกว่า 0";
    } elseif ($expiry_date !== "" && $expiry_date < $received_date) {
        $error = "วันหมดอายุต้องไม่ก่อนวันที่รับเข้า";
    }

    if ($error === "") {
        $productStmt = $pdo->prepare("SELECT * FROM products WHERE id = ? LIMIT 1");
        $productStmt->execute([$product_id]);
        $product = $productStmt->fetch(PDO::FETCH_ASSOC);

        if (!$product) {
            $error = "ไม่พบสินค้า กรุณาเลือกสินค้าใหม่";
        }
    }

    if ($error === "") {
        $checkSql = "SELECT id FROM product_lots WHERE lot_no = ?";
        $checkParams = [$lot_no];

        if (hasCol($pdo, "product_lots", "lot_barcode")) {
            $checkSql .= " OR lot_barcode = ?";
            $checkParams[] = $lot_barcode;
        }

        $checkSql .= " LIMIT 1";
        $checkLot = $pdo->prepare($checkSql);
        $checkLot->execute($checkParams);

        if ($checkLot->fetch()) {
            $error = "รหัส LOT / บาร์โค้ด LOT นี้มีอยู่แล้ว กรุณาใช้รหัสอื่น";
        }
    }

    if ($error === "") {
        try {
            $pdo->beginTransaction();

            $cost_price = (float)$cost_price_raw;
            $sale_price = (float)$sale_price_raw;
            $qty = (int)$qty_raw;
            $expiryValue = $expiry_date === "" ? null : $expiry_date;

            $columns = ["product_id", "lot_no"];
            $values = ["?", "?"];
            $params = [$product_id, $lot_no];

            if (hasCol($pdo, "product_lots", "lot_barcode")) {
                $columns[] = "lot_barcode";
                $values[] = "?";
                $params[] = $lot_barcode;
            }

            $columns[] = "cost_price";
            $values[] = "?";
            $params[] = $cost_price;

            if (hasCol($pdo, "product_lots", "sale_price")) {
                $columns[] = "sale_price";
                $values[] = "?";
                $params[] = $sale_price;
            }

            $columns[] = "qty";
            $values[] = "?";
            $params[] = $qty;

            $columns[] = "remain_qty";
            $values[] = "?";
            $params[] = $qty;

            $columns[] = "received_date";
            $values[] = "?";
            $params[] = $received_date;

            $columns[] = "expiry_date";
            $values[] = "?";
            $params[] = $expiryValue;

            $sql = "
                INSERT INTO product_lots
                (" . implode(", ", $columns) . ")
                VALUES (" . implode(", ", $values) . ")
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            if (hasCol($pdo, "products", "qty")) {
                $update = $pdo->prepare("
                    UPDATE products
                    SET qty = qty + ?
                    WHERE id = ?
                ");
                $update->execute([$qty, $product_id]);
            }

            // เก็บราคาขายล่าสุดไว้ที่ products ด้วย เผื่อหน้าเดิมบางหน้ายังดึงราคาจาก products
            if (hasCol($pdo, "products", "sale_price")) {
                $updatePrice = $pdo->prepare("UPDATE products SET sale_price = ? WHERE id = ?");
                $updatePrice->execute([$sale_price, $product_id]);
            } elseif (hasCol($pdo, "products", "price")) {
                $updatePrice = $pdo->prepare("UPDATE products SET price = ? WHERE id = ?");
                $updatePrice->execute([$sale_price, $product_id]);
            }

            if (function_exists("saveLog")) {
                saveLog(
                    $pdo,
                    "เพิ่ม LOT สินค้า",
                    "สินค้า ID: {$product_id}, LOT: {$lot_no}, บาร์โค้ด LOT: {$lot_barcode}, ต้นทุน: {$cost_price}, ราคาขาย: {$sale_price}, จำนวน: {$qty}"
                );
            }

            $pdo->commit();

            header("Location: lots.php");
            exit;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = "บันทึก LOT ไม่สำเร็จ: " . $e->getMessage();
        }
    }
}

$postProductId = $_POST['product_id'] ?? '';
$postLotNo = normCode($_POST['lot_no'] ?? '');
$postLotBarcode = normCode($_POST['lot_barcode'] ?? '');
$postCostPrice = trim($_POST['cost_price'] ?? '');
$postSalePrice = trim($_POST['sale_price'] ?? '');
$postQty = trim($_POST['qty'] ?? '');
$postReceivedDate = trim($_POST['received_date'] ?? date('Y-m-d'));
$postExpiryDate = trim($_POST['expiry_date'] ?? '');
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>เพิ่ม LOT สินค้า | U.OK ERP</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
body {
    background:#f3f4f6;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}
.page-wrap { max-width:1100px; }
.page-header {
    display:flex;
    justify-content:space-between;
    align-items:flex-start;
    gap:12px;
    margin-bottom:16px;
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
.form-card,
.preview-card {
    background:#fff;
    border:1px solid #e5e7eb;
    border-radius:16px;
    box-shadow:0 6px 18px rgba(15,23,42,.05);
}
.form-card { padding:20px; }
.preview-card {
    padding:16px;
    position:sticky;
    top:16px;
}
.help-card {
    background:#eff6ff;
    border:1px solid #bfdbfe;
    color:#1e40af;
    border-radius:14px;
    padding:13px 15px;
    line-height:1.65;
    margin-bottom:14px;
    font-size:14px;
}
.section-title {
    font-size:16px;
    font-weight:900;
    margin:2px 0 12px;
    padding-bottom:8px;
    border-bottom:1px solid #e5e7eb;
}
.form-label {
    font-weight:800;
    margin-bottom:6px;
    font-size:14px;
}
.required-mark { color:#dc2626; }
.form-control,
.form-select {
    border-radius:10px;
    min-height:42px;
}
.help {
    color:#6b7280;
    font-size:12px;
    margin-top:4px;
    line-height:1.5;
}
.btn {
    border-radius:10px;
    font-weight:800;
}
.actions {
    display:flex;
    gap:8px;
    flex-wrap:wrap;
    margin-top:16px;
}
.preview-row {
    border-bottom:1px solid #eef2f7;
    padding:9px 0;
}
.preview-label {
    color:#64748b;
    font-size:12px;
    font-weight:800;
}
.preview-value {
    font-weight:900;
    margin-top:2px;
    word-break:break-word;
}
.code-sample {
    background:#0f172a;
    color:#dbeafe;
    border-radius:14px;
    padding:13px 15px;
    font-size:13px;
    line-height:1.75;
    margin-top:12px;
}
@media(max-width:900px) {
    .page-header { display:block; }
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

<div class="col-md-10">
<div class="container page-wrap mt-4 mb-4">

    <div class="page-header">
        <div>
            <h1 class="page-title">เพิ่ม LOT สินค้า</h1>
            <div class="page-subtitle">
                เลือกสินค้าแม่ แล้วคีย์รหัส LOT เอง เช่น สินค้า <strong>UOK690150</strong> → LOT 1 <strong>UOK69015001</strong>, LOT 2 <strong>UOK69015002</strong>
            </div>
        </div>

        <div class="d-flex gap-2 flex-wrap">
            <a class="btn btn-outline-secondary" href="index.php">กลับ Dashboard</a>
            <a class="btn btn-outline-primary" href="lots.php">ดูคลังย่อย / LOT</a>
        </div>
    </div>

    <div class="help-card">
        <strong>หน้านี้ใช้สำหรับรับสินค้าเข้า LOT:</strong>
        รหัส LOT, ต้นทุน, ราคาขาย และจำนวนรับเข้า จะถูกบันทึกที่ LOT นี้โดยตรง
    </div>

    <?php if ($error !== ""): ?>
        <div class="alert alert-danger rounded-3">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <div class="row g-3">
        <div class="col-lg-7">
            <div class="form-card">
                <form method="post" id="addLotForm" onsubmit="return confirmSaveLot();">
                    <div class="section-title">ข้อมูล LOT</div>

                    <div class="mb-3">
                        <label class="form-label">สินค้าแม่ <span class="required-mark">*</span></label>
                        <select class="form-select" name="product_id" id="product_id" required>
                            <option value="">-- เลือกสินค้า --</option>
                            <?php foreach ($products as $product): ?>
                                <option
                                    value="<?= e($product['id']) ?>"
                                    data-code="<?= e($product['code'] ?? '') ?>"
                                    data-name="<?= e($product['name'] ?? '') ?>"
                                    <?= ($postProductId == $product['id']) ? 'selected' : '' ?>>
                                    <?= e($product['code'] ?? '') ?> - <?= e($product['name'] ?? '') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="help">เลือกสินค้าที่เพิ่มไว้ในหน้าเพิ่มสินค้า</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">รหัส LOT / เลข LOT <span class="required-mark">*</span></label>
                        <input class="form-control" name="lot_no" id="lot_no" placeholder="เช่น UOK69015001" value="<?= e($postLotNo) ?>" autocomplete="off" required>
                        <div class="help">คีย์เองตามรหัสสินค้า + เลขท้าย เช่น UOK69015001, UOK69015002</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">บาร์โค้ด LOT</label>
                        <input class="form-control" name="lot_barcode" id="lot_barcode" placeholder="ถ้าไม่กรอก ระบบจะใช้รหัส LOT" value="<?= e($postLotBarcode) ?>" autocomplete="off">
                        <div class="help">ใช้สำหรับพิมพ์บาร์โค้ดและสแกนขาย ถ้าเว้นว่างจะใช้ค่าเดียวกับรหัส LOT</div>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">ต้นทุนต่อชิ้น <span class="required-mark">*</span></label>
                            <input type="number" step="0.01" min="0" class="form-control" name="cost_price" id="cost_price" placeholder="เช่น 50.00" value="<?= e($postCostPrice) ?>" required>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">ราคาขายต่อชิ้น <span class="required-mark">*</span></label>
                            <input type="number" step="0.01" min="0.01" class="form-control" name="sale_price" id="sale_price" placeholder="เช่น 120.00" value="<?= e($postSalePrice) ?>" required>
                        </div>
                    </div>

                    <div class="mb-3 mt-3">
                        <label class="form-label">จำนวนรับเข้า <span class="required-mark">*</span></label>
                        <input type="number" min="1" class="form-control" name="qty" id="qty" placeholder="เช่น 100" value="<?= e($postQty) ?>" required>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">วันที่รับเข้า <span class="required-mark">*</span></label>
                            <input type="date" class="form-control" name="received_date" id="received_date" value="<?= e($postReceivedDate) ?>" required>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">วันหมดอายุ</label>
                            <input type="date" class="form-control" name="expiry_date" id="expiry_date" value="<?= e($postExpiryDate) ?>">
                        </div>
                    </div>

                    <div class="actions">
                        <button class="btn btn-primary">บันทึก LOT</button>
                        <a class="btn btn-outline-secondary" href="index.php">ยกเลิก</a>
                    </div>
                </form>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="preview-card">
                <div class="section-title">ตัวอย่างข้อมูลที่จะบันทึก</div>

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
                    <div class="preview-label">ต้นทุน / ราคาขาย</div>
                    <div class="preview-value">
                        <span id="previewCost">0.00</span> / <span id="previewSale">0.00</span> บาท
                    </div>
                </div>

                <div class="preview-row">
                    <div class="preview-label">จำนวนรับเข้า</div>
                    <div class="preview-value"><span id="previewQty">0</span> ชิ้น</div>
                </div>

                <div class="code-sample">
                    ตัวอย่าง:<br>
                    สแกนรหัสสินค้าแม่ = ตัด FIFO จาก LOT เก่าก่อน<br>
                    สแกนรหัส LOT = ตัด LOT นั้นโดยตรง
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

function getSelectedProduct() {
    const select = document.getElementById('product_id');
    const option = select.options[select.selectedIndex];

    if (!option || !option.value) {
        return {id:'', code:'', name:''};
    }

    return {
        id: option.value,
        code: option.getAttribute('data-code') || '',
        name: option.getAttribute('data-name') || ''
    };
}

function updatePreview() {
    const product = getSelectedProduct();
    const lotNo = normalizeCodeClient(document.getElementById('lot_no').value);
    const lotBarcode = normalizeCodeClient(document.getElementById('lot_barcode').value) || lotNo;
    const cost = document.getElementById('cost_price').value;
    const sale = document.getElementById('sale_price').value;
    const qty = document.getElementById('qty').value;

    document.getElementById('previewProduct').innerText = product.code ? product.code + ' - ' + product.name : '-';
    document.getElementById('previewLot').innerText = lotNo || '-';
    document.getElementById('previewBarcode').innerText = lotBarcode || '-';
    document.getElementById('previewCost').innerText = formatMoney(cost);
    document.getElementById('previewSale').innerText = formatMoney(sale);
    document.getElementById('previewQty').innerText = qty || '0';
}

function confirmSaveLot() {
    const product = getSelectedProduct();
    const lotInput = document.getElementById('lot_no');
    const barcodeInput = document.getElementById('lot_barcode');
    const receivedInput = document.getElementById('received_date');
    const expiryInput = document.getElementById('expiry_date');

    const lotNo = normalizeCodeClient(lotInput.value);
    const lotBarcode = normalizeCodeClient(barcodeInput.value) || lotNo;

    lotInput.value = lotNo;
    barcodeInput.value = lotBarcode;

    if (!product.id) {
        alert('กรุณาเลือกสินค้าแม่');
        document.getElementById('product_id').focus();
        return false;
    }

    if (!/^[A-Z0-9._-]{3,100}$/.test(lotNo)) {
        alert('รหัส LOT ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-100 ตัว และใช้ได้เฉพาะ . _ - เช่น UOK69015001');
        lotInput.focus();
        return false;
    }

    if (!lotNo.startsWith(product.code)) {
        const ok = confirm(
            'รหัส LOT ไม่ได้ขึ้นต้นด้วยรหัสสินค้าแม่\n\n' +
            'รหัสสินค้าแม่: ' + product.code + '\n' +
            'รหัส LOT ที่กรอก: ' + lotNo + '\n\n' +
            'ต้องการบันทึกต่อหรือไม่?'
        );

        if (!ok) {
            lotInput.focus();
            return false;
        }
    }

    if (expiryInput.value && receivedInput.value && expiryInput.value < receivedInput.value) {
        alert('วันหมดอายุต้องไม่ก่อนวันที่รับเข้า');
        expiryInput.focus();
        return false;
    }

    return confirm(
        'ยืนยันบันทึก LOT ใช่หรือไม่?\n\n' +
        'สินค้าแม่: ' + product.code + ' - ' + product.name + '\n' +
        'รหัส LOT: ' + lotNo + '\n' +
        'บาร์โค้ด LOT: ' + lotBarcode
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
