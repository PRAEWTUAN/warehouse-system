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

$categoryWhere = hasCol($pdo, "categories", "status")
    ? "WHERE status = 'active'"
    : "";

$categories = $pdo->query("
    SELECT *
    FROM categories
    {$categoryWhere}
    ORDER BY name ASC
")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    // หน้านี้บันทึกเฉพาะข้อมูลสินค้าแม่เท่านั้น
    // รหัส LOT, ราคาต้นทุน, ราคาขาย, จำนวนรับเข้า ให้ไปกรอกที่หน้า รับสินค้าเข้า / เพิ่ม LOT
    $code = normCode($_POST['code'] ?? '');
    $name = trim($_POST['name'] ?? '');
    $category_id = $_POST['category_id'] ?? '';

    if ($code === "" || $name === "" || $category_id === "") {
        $error = "กรุณากรอกข้อมูลให้ครบ";
    } elseif (!preg_match('/^[A-Z0-9._-]{3,50}$/', $code)) {
        $error = "รหัสสินค้าต้องเป็นภาษาอังกฤษ/ตัวเลข 3-50 ตัว และใช้ได้เฉพาะ . _ - เช่น UOK690150";
    }

    if ($error === "") {
        $checkCode = $pdo->prepare("
            SELECT id
            FROM products
            WHERE code = ?
            LIMIT 1
        ");
        $checkCode->execute([$code]);

        if ($checkCode->fetch()) {
            $error = "รหัสสินค้า {$code} มีอยู่แล้ว กรุณาใช้รหัสอื่น";
        }
    }

    if ($error === "") {
        $statusSql = hasCol($pdo, "products", "status") ? "AND status = 'active'" : "";

        $checkName = $pdo->prepare("
            SELECT id
            FROM products
            WHERE name = ?
            {$statusSql}
            LIMIT 1
        ");
        $checkName->execute([$name]);

        if ($checkName->fetch()) {
            $error = "สินค้านี้มีอยู่แล้ว กรุณาเพิ่มรายการรับเข้าในคลังย่อย / LOT แทน";
        }
    }

    if ($error === "") {
        try {
            $columns = ["code"];
            $values = ["?"];
            $params = [$code];

            // ถ้าฐานข้อมูลยังมีคอลัมน์ barcode ให้ใช้รหัสสินค้าแม่เป็นค่าอัตโนมัติ
            // ไม่แสดงช่องนี้ในหน้าเพิ่มสินค้าแล้ว เพราะรหัส LOT จะไปกรอกที่หน้าเพิ่ม LOT
            if (hasCol($pdo, "products", "barcode")) {
                $columns[] = "barcode";
                $values[] = "?";
                $params[] = $code;
            }

            $columns[] = "name";
            $values[] = "?";
            $params[] = $name;

            if (hasCol($pdo, "products", "category_id")) {
                $columns[] = "category_id";
                $values[] = "?";
                $params[] = $category_id;
            }

            // ไม่ให้ผู้ใช้กรอกหน่วยนับในหน้านี้แล้ว
            // ถ้าตารางมี unit ให้กำหนดค่าเริ่มต้นเป็น "ชิ้น" เพื่อกัน error จาก NOT NULL
            if (hasCol($pdo, "products", "unit")) {
                $columns[] = "unit";
                $values[] = "?";
                $params[] = "ชิ้น";
            }

            // สินค้าแม่ไม่ควรมีจำนวนเอง จำนวนจริงจะรวมจาก product_lots.remain_qty
            if (hasCol($pdo, "products", "qty")) {
                $columns[] = "qty";
                $values[] = "0";
            }

            // ต้นทุนและราคาขายให้บันทึกที่ LOT เท่านั้น
            // ถ้าตาราง products ยังมีคอลัมน์พวกนี้ ให้ใส่ 0 เพื่อกัน error
            if (hasCol($pdo, "products", "cost_price")) {
                $columns[] = "cost_price";
                $values[] = "0";
            }

            if (hasCol($pdo, "products", "sale_price")) {
                $columns[] = "sale_price";
                $values[] = "0";
            } elseif (hasCol($pdo, "products", "price")) {
                $columns[] = "price";
                $values[] = "0";
            }

            if (hasCol($pdo, "products", "min_stock")) {
                $columns[] = "min_stock";
                $values[] = "0";
            }

            if (hasCol($pdo, "products", "low_stock_threshold")) {
                $columns[] = "low_stock_threshold";
                $values[] = "0";
            }

            if (hasCol($pdo, "products", "status")) {
                $columns[] = "status";
                $values[] = "'active'";
            }

            $sql = "
                INSERT INTO products
                (" . implode(", ", $columns) . ")
                VALUES (" . implode(", ", $values) . ")
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            if (function_exists("saveLog")) {
                saveLog(
                    $pdo,
                    "เพิ่มสินค้า",
                    "รหัสสินค้า {$code}, ชื่อ {$name}"
                );
            }

            header("Location: index.php");
            exit;

        } catch (Exception $e) {
            $error = "บันทึกสินค้าไม่สำเร็จ: " . $e->getMessage();
        }
    }
}

$postCode = normCode($_POST['code'] ?? '');
$postName = trim($_POST['name'] ?? '');
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>เพิ่มสินค้า | U.OK ERP</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background:#f3f4f6;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}

.page-wrap {
    max-width:1100px;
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
    line-height:1.6;
}

.form-card,
.preview-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:16px;
    box-shadow:0 6px 18px rgba(15,23,42,.05);
}

.form-card {
    padding:20px;
}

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

.warning-card {
    background:#fff7ed;
    border:1px solid #fed7aa;
    color:#9a3412;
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

.required-mark {
    color:#dc2626;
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

.help {
    color:#6b7280;
    font-size:12px;
    margin-top:4px;
    line-height:1.5;
}

.alert {
    border-radius:12px;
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
    padding:8px 0;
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

.lot-preview {
    display:grid;
    gap:6px;
    margin-top:8px;
}

.lot-pill {
    display:inline-flex;
    align-items:center;
    background:#f8fafc;
    border:1px solid #e5e7eb;
    color:#111827;
    padding:7px 10px;
    border-radius:999px;
    font-size:13px;
    font-weight:900;
}

.clean-list {
    margin:0;
    padding-left:18px;
    line-height:1.8;
}

@media(max-width:900px) {
    .page-header {
        display:block;
    }

    .preview-card {
        position:static;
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

    <div class="breadcrumb-mini">
        <a href="index.php">ภาพรวมคลังสินค้า</a> /
        เพิ่มสินค้า
    </div>

    <div class="page-header">
        <div>
            <h1 class="page-title">เพิ่มสินค้า</h1>
            <div class="page-subtitle">
                หน้านี้ใช้เพิ่มเฉพาะข้อมูลสินค้าแม่เท่านั้น เช่น <strong>UOK690150</strong>
                ส่วนรหัส LOT ราคา และจำนวน ให้ไปกรอกตอนรับสินค้าเข้า / เพิ่ม LOT
            </div>
        </div>

        <div class="d-flex gap-2 flex-wrap">
            <a class="btn btn-outline-secondary" href="index.php">
                กลับ Dashboard
            </a>

            <a class="btn btn-outline-primary" href="lots.php">
                ไปคลังย่อย / LOT
            </a>
        </div>
    </div>

    <div class="help-card">
        <strong>รูปแบบที่ต้องการ:</strong>
        เพิ่มสินค้าแม่เป็น <strong>UOK690150</strong> ก่อน
        แล้วค่อยไปเพิ่ม LOT เป็น <strong>UOK69015001</strong>,
        <strong>UOK69015002</strong>,
        <strong>UOK69015003</strong> ตามลำดับ
    </div>

    <div class="warning-card">
        <strong>หมายเหตุ:</strong>
        หน้านี้ไม่กรอกบาร์โค้ด LOT, ราคาต้นทุน, ราคาขาย และจำนวนสินค้าแล้ว
        ข้อมูลเหล่านั้นต้องกรอกที่หน้า “รับสินค้าเข้า / สร้าง LOT” เท่านั้น
    </div>

    <?php if ($error !== ""): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <div class="row g-3">

        <div class="col-lg-7">
            <div class="form-card">

                <form method="post" id="addProductForm" onsubmit="return confirmSaveProduct();">

                    <div class="section-title">ข้อมูลสินค้าแม่</div>

                    <div class="mb-3">
                        <label class="form-label">
                            รหัสสินค้า <span class="required-mark">*</span>
                        </label>
                        <input
                            class="form-control"
                            name="code"
                            id="code"
                            placeholder="เช่น UOK690150"
                            value="<?= e($postCode) ?>"
                            autocomplete="off"
                            required>
                        <div class="help">
                            กรอกเฉพาะรหัสสินค้าแม่ ไม่ต้องใส่เลข LOT ต่อท้าย เช่น ใส่แค่ UOK690150
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">
                            ชื่อสินค้า <span class="required-mark">*</span>
                        </label>
                        <input
                            class="form-control"
                            name="name"
                            id="name"
                            value="<?= e($postName) ?>"
                            placeholder="เช่น ยาสีฟันสมุนไพร สูตรเย็น"
                            required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">
                            หมวดหมู่สินค้า <span class="required-mark">*</span>
                        </label>

                        <select class="form-select" name="category_id" required>
                            <option value="">-- เลือกหมวดหมู่สินค้า --</option>

                            <?php foreach($categories as $cat): ?>
                                <option value="<?= e($cat['id']) ?>"
                                    <?= (($_POST['category_id'] ?? '') == $cat['id']) ? 'selected' : '' ?>>
                                    <?= e($cat['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <?php if (count($categories) === 0): ?>
                            <div class="help text-danger fw-bold">
                                ยังไม่มีหมวดหมู่สินค้า กรุณาเพิ่มหมวดหมู่ก่อน
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="actions">
                        <button class="btn btn-primary">
                            บันทึกสินค้า
                        </button>

                        <a class="btn btn-outline-secondary" href="index.php">
                            ยกเลิก
                        </a>
                    </div>

                </form>

            </div>
        </div>

        <div class="col-lg-5">
            <div class="preview-card">

                <div class="section-title">ตัวอย่างข้อมูลที่จะบันทึก</div>

                <div class="preview-row">
                    <div class="preview-label">รหัสสินค้าแม่</div>
                    <div class="preview-value" id="previewCode">-</div>
                </div>

                <div class="preview-row">
                    <div class="preview-label">ชื่อสินค้า</div>
                    <div class="preview-value" id="previewName">-</div>
                </div>

                <div class="preview-row">
                    <div class="preview-label">ตัวอย่างรหัส LOT ที่จะไปกรอกตอนรับสินค้าเข้า</div>
                    <div class="lot-preview">
                        <span class="lot-pill" id="previewLot1">-</span>
                        <span class="lot-pill" id="previewLot2">-</span>
                        <span class="lot-pill" id="previewLot3">-</span>
                    </div>
                </div>

                <div class="code-sample">
                    <strong>ตัวอย่างการใช้งาน:</strong><br>
                    1) เพิ่มสินค้าแม่: <strong id="productSample">UOK690150</strong><br>
                    2) เพิ่ม LOT 1: <strong id="lotSample1">UOK69015001</strong><br>
                    3) เพิ่ม LOT 2: <strong id="lotSample2">UOK69015002</strong><br>
                    <br>
                    ราคาต้นทุน / ราคาขาย / จำนวนรับเข้า ให้กรอกในหน้าเพิ่ม LOT เท่านั้น
                </div>

                <div class="mt-3">
                    <div class="preview-label mb-1">หน้านี้จะไม่บันทึก</div>
                    <ul class="clean-list">
                        <li>รหัส LOT</li>
                        <li>ราคาต้นทุน</li>
                        <li>ราคาขาย</li>
                        <li>จำนวนสินค้า</li>
                    </ul>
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

function makeLotCode(productCode, lotNumber) {
    if (!productCode) {
        return '-';
    }

    return productCode + String(lotNumber).padStart(2, '0');
}

function updatePreview() {
    const codeInput = document.getElementById('code');
    const code = normalizeCodeClient(codeInput.value);
    const name = document.getElementById('name').value.trim();

    document.getElementById('previewCode').innerText = code || '-';
    document.getElementById('previewName').innerText = name || '-';

    document.getElementById('previewLot1').innerText = makeLotCode(code, 1);
    document.getElementById('previewLot2').innerText = makeLotCode(code, 2);
    document.getElementById('previewLot3').innerText = makeLotCode(code, 3);

    document.getElementById('productSample').innerText = code || 'UOK690150';
    document.getElementById('lotSample1').innerText = makeLotCode(code || 'UOK690150', 1);
    document.getElementById('lotSample2').innerText = makeLotCode(code || 'UOK690150', 2);
}

function confirmSaveProduct() {
    const codeInput = document.getElementById('code');
    const nameInput = document.getElementById('name');

    const code = normalizeCodeClient(codeInput.value);
    const name = nameInput.value.trim();

    codeInput.value = code;

    if (!/^[A-Z0-9._-]{3,50}$/.test(code)) {
        alert('รหัสสินค้าต้องเป็นภาษาอังกฤษ/ตัวเลข 3-50 ตัว และใช้ได้เฉพาะ . _ - เช่น UOK690150');
        codeInput.focus();
        return false;
    }

    if (name === '') {
        alert('กรุณากรอกชื่อสินค้า');
        nameInput.focus();
        return false;
    }

    return confirm(
        'ยืนยันบันทึกสินค้าใช่หรือไม่?\n\n' +
        'รหัสสินค้าแม่: ' + code + '\n' +
        'ชื่อสินค้า: ' + name + '\n\n' +
        'LOT ต่อไปให้ไปกรอกที่หน้าเพิ่ม LOT เช่น:\n' +
        makeLotCode(code, 1) + ', ' + makeLotCode(code, 2)
    );
}

['code', 'name'].forEach(function(id) {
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
