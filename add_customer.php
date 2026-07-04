<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'sales']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

$error = "";
$saved = isset($_GET['saved']);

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

function tableColumns(PDO $pdo, string $tableName): array {
    static $cache = [];

    if (isset($cache[$tableName])) {
        return $cache[$tableName];
    }

    $stmt = $pdo->prepare("SHOW COLUMNS FROM `$tableName`");
    $stmt->execute();

    $columns = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $columns[] = $row['Field'];
    }

    $cache[$tableName] = $columns;
    return $columns;
}

function hasColumn(array $columns, string $column): bool {
    return in_array($column, $columns, true);
}

function generateCustomerCode(PDO $pdo, array $customerColumns): string {
    if (!hasColumn($customerColumns, 'customer_code')) {
        return '';
    }

    $stmt = $pdo->query("
        SELECT customer_code
        FROM customers
        WHERE customer_code LIKE 'C%'
        ORDER BY CAST(SUBSTRING(customer_code, 2) AS UNSIGNED) DESC
        LIMIT 1
    ");

    $lastCode = $stmt->fetchColumn();
    $newNumber = 1;

    if ($lastCode) {
        $lastNumber = (int)substr($lastCode, 1);
        $newNumber = $lastNumber + 1;
    }

    return "C" . str_pad($newNumber, 5, "0", STR_PAD_LEFT);
}

function findDuplicatePhone(PDO $pdo, array $customerColumns, string $phone) {
    if ($phone === '' || !hasColumn($customerColumns, 'phone')) {
        return null;
    }

    $selectParts = ['id'];

    foreach (['customer_code', 'customer_name', 'name', 'phone'] as $col) {
        if (hasColumn($customerColumns, $col)) {
            $selectParts[] = $col;
        }
    }

    $sql = "SELECT " . implode(', ', $selectParts) . " FROM customers WHERE phone = ?";

    if (hasColumn($customerColumns, 'status')) {
        $sql .= " AND status = 'active'";
    }

    $sql .= " LIMIT 1";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$phone]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$customerColumns = tableColumns($pdo, 'customers');
$customer_code = generateCustomerCode($pdo, $customerColumns);

$old = [
    'customer_name' => '',
    'phone' => '',
    'address' => '',
    'province' => '',
    'district' => '',
    'subdistrict' => '',
    'zipcode' => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $old['customer_name'] = trim($_POST['customer_name'] ?? '');
    $old['phone'] = preg_replace('/[^0-9]/', '', trim($_POST['phone'] ?? ''));
    $old['address'] = trim($_POST['address'] ?? '');
    $old['province'] = trim($_POST['province'] ?? '');
    $old['district'] = trim($_POST['district'] ?? '');
    $old['subdistrict'] = trim($_POST['subdistrict'] ?? '');
    $old['zipcode'] = preg_replace('/[^0-9]/', '', trim($_POST['zipcode'] ?? ''));

    $duplicatePhone = findDuplicatePhone($pdo, $customerColumns, $old['phone']);

    if ($old['customer_name'] === '') {
        $error = "กรุณากรอกชื่อลูกค้า";
    } elseif (mb_strlen($old['customer_name'], 'UTF-8') < 2) {
        $error = "ชื่อลูกค้าสั้นเกินไป กรุณาตรวจสอบอีกครั้ง";
    } elseif ($old['phone'] !== '' && (strlen($old['phone']) < 8 || strlen($old['phone']) > 15)) {
        $error = "กรุณากรอกเบอร์โทรเป็นตัวเลข 8-15 หลัก";
    } elseif ($duplicatePhone) {
        $duplicateName = $duplicatePhone['customer_name'] ?? $duplicatePhone['name'] ?? 'ลูกค้ารายเดิม';
        $duplicateCode = $duplicatePhone['customer_code'] ?? ('ID: ' . $duplicatePhone['id']);
        $error = "พบเบอร์โทรนี้ในระบบแล้ว: {$duplicateCode} {$duplicateName}";
    } elseif ($old['province'] === '') {
        $error = "กรุณาเลือกจังหวัด";
    } elseif (!in_array($old['province'], $thaiProvinces, true)) {
        $error = "จังหวัดไม่ถูกต้อง กรุณาเลือกจากรายการ";
    } elseif ($old['zipcode'] !== '' && strlen($old['zipcode']) !== 5) {
        $error = "รหัสไปรษณีย์ต้องเป็นตัวเลข 5 หลัก";
    } else {
        try {
            $pdo->beginTransaction();

            $customer_code = generateCustomerCode($pdo, $customerColumns);

            $data = [];

            if (hasColumn($customerColumns, 'customer_code')) {
                $data['customer_code'] = $customer_code;
            }

            if (hasColumn($customerColumns, 'name')) {
                $data['name'] = $old['customer_name'];
            }

            if (hasColumn($customerColumns, 'customer_name')) {
                $data['customer_name'] = $old['customer_name'];
            }

            foreach (['phone', 'address', 'province', 'district', 'subdistrict', 'zipcode'] as $col) {
                if (hasColumn($customerColumns, $col)) {
                    $data[$col] = $old[$col];
                }
            }

            if (hasColumn($customerColumns, 'status')) {
                $data['status'] = 'active';
            }

            if (hasColumn($customerColumns, 'created_at')) {
                $data['created_at'] = date('Y-m-d H:i:s');
            }

            if (hasColumn($customerColumns, 'updated_at')) {
                $data['updated_at'] = date('Y-m-d H:i:s');
            }

            $columns = array_keys($data);
            $placeholders = array_fill(0, count($columns), '?');

            $sql = "INSERT INTO customers (`" . implode('`, `', $columns) . "`) VALUES (" . implode(', ', $placeholders) . ")";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_values($data));

            $newCustomerId = (int)$pdo->lastInsertId();

            $pdo->commit();

            $action = $_POST['submit_action'] ?? 'save';
            $currentFile = basename($_SERVER['PHP_SELF']);

            if ($action === 'save_continue') {
                header("Location: {$currentFile}?saved=1");
            } else {
                header("Location: customers.php?created=1&customer_id=" . $newCustomerId);
            }
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($e->getCode() == 23000) {
                $error = "ข้อมูลซ้ำในระบบ กรุณาตรวจสอบรหัสลูกค้าหรือเบอร์โทร แล้วลองบันทึกใหม่";
                $customer_code = generateCustomerCode($pdo, $customerColumns);
            } else {
                $error = "บันทึกไม่สำเร็จ: " . $e->getMessage();
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<title>เพิ่มลูกค้า | U.OK ERP</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background:#f3f4f6;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
    font-size:14px;
}
.main {
    padding:24px;
}
.page-wrap {
    max-width:980px;
    margin:auto;
}
.breadcrumb-mini {
    font-size:13px;
    margin-bottom:8px;
    color:#64748b;
}
.breadcrumb-mini a {
    color:#2563eb;
    text-decoration:none;
    font-weight:700;
}
.page-header {
    display:flex;
    justify-content:space-between;
    gap:12px;
    align-items:flex-start;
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
}
.header-actions {
    display:flex;
    gap:8px;
    flex-wrap:wrap;
    justify-content:flex-end;
}
.info-strip {
    background:#eff6ff;
    border:1px solid #bfdbfe;
    color:#1e3a8a;
    border-radius:14px;
    padding:10px 14px;
    margin-bottom:14px;
    font-weight:700;
}
.form-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:18px;
    padding:20px;
    box-shadow:0 8px 24px rgba(15,23,42,.06);
}
.section-title {
    font-size:16px;
    font-weight:900;
    margin:4px 0 12px;
}
.form-label {
    font-weight:800;
    margin-bottom:5px;
}
.form-control,
.form-select {
    border-radius:10px;
    min-height:42px;
}
.form-control:focus,
.form-select:focus {
    border-color:#2563eb;
    box-shadow:0 0 0 4px rgba(37,99,235,.12);
}
.form-control[readonly] {
    background:#f1f5f9;
    cursor:not-allowed;
    font-weight:800;
    color:#334155;
}
.help-text {
    color:#64748b;
    font-size:12px;
    margin-top:4px;
}
.required {
    color:#dc2626;
}
.preview-card {
    background:#f8fafc;
    border:1px dashed #cbd5e1;
    border-radius:14px;
    padding:14px;
    height:100%;
}
.preview-title {
    font-weight:900;
    margin-bottom:8px;
}
.preview-line {
    color:#475569;
    margin-bottom:5px;
}
.preview-line strong {
    color:#111827;
}
.alert {
    border-radius:14px;
}
.btn {
    border-radius:10px;
    font-weight:800;
    padding:9px 14px;
}
.actions {
    display:flex;
    gap:8px;
    flex-wrap:wrap;
    margin-top:16px;
    padding-top:14px;
    border-top:1px solid #e5e7eb;
}
.compact-note {
    background:#fff7ed;
    border:1px solid #fed7aa;
    color:#9a3412;
    border-radius:14px;
    padding:10px 14px;
    margin-bottom:14px;
    line-height:1.55;
}
@media (max-width: 768px) {
    .main {
        padding:16px;
    }
    .page-header {
        display:block;
    }
    .header-actions {
        justify-content:flex-start;
        margin-top:10px;
    }
}
</style>
</head>

<body>

<div class="container-fluid">
<div class="row">

<div class="col-md-2 p-0">
    <?php require_once "sidebar.php"; ?>
</div>

<div class="col-md-10 main">
<div class="page-wrap">

<div class="breadcrumb-mini">
    <a href="index.php">ภาพรวมคลังสินค้า</a> / <a href="customers.php">ลูกค้า</a> / เพิ่มลูกค้า
</div>

<div class="page-header">
    <div>
        <h1 class="page-title">เพิ่มลูกค้า</h1>
        <div class="page-subtitle">
            กรอกข้อมูลเท่าที่จำเป็นก่อนขายได้ทันที จังหวัดเป็นช่องบังคับเพื่อใช้ทำรายงานลูกค้าตามพื้นที่
        </div>
    </div>

    <div class="header-actions">
        <a class="btn btn-outline-secondary" href="customers.php">กลับหน้าลูกค้า</a>
    </div>
</div>

<?php if ($saved): ?>
    <div class="alert alert-success">
        บันทึกลูกค้าสำเร็จแล้ว สามารถเพิ่มลูกค้าคนถัดไปได้เลย
    </div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger">
        <?= e($error) ?>
    </div>
<?php endif; ?>

<div class="info-strip">
    รหัสลูกค้าใหม่: <?= e($customer_code ?: 'ระบบจะสร้างให้อัตโนมัติ') ?>
</div>

<div class="compact-note">
    <b>คำแนะนำ:</b> ช่องที่มี <span class="required">*</span> ต้องกรอกให้ครบ ส่วนอำเภอ ตำบล ที่อยู่ และรหัสไปรษณีย์สามารถมาแก้ไขเพิ่มเติมภายหลังได้
</div>

<form method="post" id="customerForm" onsubmit="return confirmSaveCustomer(event);">
<div class="form-card">

    <div class="section-title">ข้อมูลลูกค้า</div>

    <div class="row g-3">
        <div class="col-md-4">
            <label class="form-label">รหัสลูกค้า</label>
            <input
                type="text"
                class="form-control"
                value="<?= e($customer_code ?: 'AUTO') ?>"
                readonly>
            <div class="help-text">ระบบสร้างอัตโนมัติ กันรหัสซ้ำหลังลบข้อมูล</div>
        </div>

        <div class="col-md-8">
            <label class="form-label">ชื่อลูกค้า <span class="required">*</span></label>
            <input
                type="text"
                class="form-control"
                name="customer_name"
                id="customer_name"
                placeholder="เช่น นางสาวแพรว / ร้านค้า / บริษัท"
                value="<?= e($old['customer_name']) ?>"
                maxlength="255"
                required>
        </div>

        <div class="col-md-4">
            <label class="form-label">เบอร์โทร</label>
            <input
                type="text"
                class="form-control"
                name="phone"
                id="phone"
                inputmode="numeric"
                maxlength="15"
                placeholder="เช่น 0812345678"
                value="<?= e($old['phone']) ?>"
                oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,15)">
            <div class="help-text">ใช้ค้นหาลูกค้าตอนขายสินค้าได้</div>
        </div>

        <div class="col-md-4">
            <label class="form-label">จังหวัด <span class="required">*</span></label>
            <select class="form-select" name="province" id="province" required>
                <option value="">เลือกจังหวัด</option>
                <?php foreach ($thaiProvinces as $province): ?>
                    <option value="<?= e($province) ?>" <?= $old['province'] === $province ? 'selected' : '' ?>>
                        <?= e($province) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="col-md-4">
            <label class="form-label">รหัสไปรษณีย์</label>
            <input
                type="text"
                class="form-control"
                name="zipcode"
                id="zipcode"
                inputmode="numeric"
                maxlength="5"
                placeholder="เช่น 34000"
                value="<?= e($old['zipcode']) ?>"
                oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,5)">
        </div>
    </div>

    <hr class="my-3">

    <div class="section-title">ที่อยู่</div>

    <div class="row g-3">
        <div class="col-md-6">
            <label class="form-label">อำเภอ</label>
            <input
                type="text"
                class="form-control"
                name="district"
                id="district"
                placeholder="เช่น เมืองอุบลราชธานี"
                value="<?= e($old['district']) ?>">
        </div>

        <div class="col-md-6">
            <label class="form-label">ตำบล</label>
            <input
                type="text"
                class="form-control"
                name="subdistrict"
                id="subdistrict"
                placeholder="เช่น ในเมือง"
                value="<?= e($old['subdistrict']) ?>">
        </div>

        <div class="col-md-7">
            <label class="form-label">ที่อยู่เพิ่มเติม</label>
            <textarea
                class="form-control"
                name="address"
                id="address"
                rows="4"
                placeholder="บ้านเลขที่ หมู่ ถนน ซอย หรือรายละเอียดเพิ่มเติม"
            ><?= e($old['address']) ?></textarea>
        </div>

        <div class="col-md-5">
            <div class="preview-card">
                <div class="preview-title">ตัวอย่างข้อมูลที่จะบันทึก</div>
                <div class="preview-line">ชื่อ: <strong id="preview_name">-</strong></div>
                <div class="preview-line">เบอร์: <strong id="preview_phone">-</strong></div>
                <div class="preview-line">จังหวัด: <strong id="preview_province">-</strong></div>
                <div class="preview-line">ที่อยู่: <strong id="preview_address">-</strong></div>
            </div>
        </div>
    </div>

    <div class="actions">
        <button type="submit" name="submit_action" value="save" class="btn btn-primary">
            บันทึกลูกค้า
        </button>

        <button type="submit" name="submit_action" value="save_continue" class="btn btn-success">
            บันทึกแล้วเพิ่มต่อ
        </button>

        <a href="customers.php" class="btn btn-outline-secondary">
            ยกเลิก
        </a>
    </div>

</div>
</form>

</div>
</div>

</div>
</div>

<script>
function textValue(id) {
    const el = document.getElementById(id);
    return el ? el.value.trim() : '';
}

function setText(id, value) {
    const el = document.getElementById(id);
    if (el) {
        el.textContent = value || '-';
    }
}

function updatePreview() {
    const name = textValue('customer_name');
    const phone = textValue('phone');
    const province = textValue('province');
    const addressParts = [
        textValue('address'),
        textValue('subdistrict') ? 'ต.' + textValue('subdistrict') : '',
        textValue('district') ? 'อ.' + textValue('district') : '',
        province ? 'จ.' + province : '',
        textValue('zipcode')
    ].filter(Boolean);

    setText('preview_name', name);
    setText('preview_phone', phone);
    setText('preview_province', province);
    setText('preview_address', addressParts.join(' '));
}

['customer_name', 'phone', 'province', 'address', 'subdistrict', 'district', 'zipcode'].forEach(id => {
    const el = document.getElementById(id);
    if (el) {
        el.addEventListener('input', updatePreview);
        el.addEventListener('change', updatePreview);
    }
});

function confirmSaveCustomer(event) {
    const submitter = event.submitter;
    const actionText = submitter && submitter.value === 'save_continue'
        ? 'บันทึกแล้วเพิ่มลูกค้าต่อ'
        : 'บันทึกลูกค้าแล้วกลับหน้าลูกค้า';

    const name = textValue('customer_name');
    const phone = textValue('phone') || '-';
    const province = textValue('province') || '-';

    if (!name) {
        alert('กรุณากรอกชื่อลูกค้า');
        document.getElementById('customer_name').focus();
        return false;
    }

    if (!textValue('province')) {
        alert('กรุณาเลือกจังหวัด');
        document.getElementById('province').focus();
        return false;
    }

    return confirm(
        'ยืนยันการบันทึกลูกค้าใช่หรือไม่?\n\n' +
        'การทำงาน: ' + actionText + '\n' +
        'ชื่อลูกค้า: ' + name + '\n' +
        'เบอร์โทร: ' + phone + '\n' +
        'จังหวัด: ' + province
    );
}

updatePreview();
</script>

</body>
</html>
