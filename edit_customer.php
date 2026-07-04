<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'sales']);

require_once "db.php";

if (file_exists("log_helper.php")) {
    require_once "log_helper.php";
}

date_default_timezone_set('Asia/Bangkok');

$id = (int)($_GET['id'] ?? 0);
$error = "";

if ($id <= 0) {
    header("Location: customers.php");
    exit;
}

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

function getCustomerName($customer) {
    $name = trim($customer['customer_name'] ?? '');
    if ($name === '') {
        $name = trim($customer['name'] ?? '');
    }
    return $name;
}

function getCustomerColumns($pdo) {
    static $columns = null;

    if ($columns !== null) {
        return $columns;
    }

    $columns = [];

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM customers");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $columns[$row['Field']] = true;
        }
    } catch (Exception $e) {
        $columns = [];
    }

    return $columns;
}

function hasCustomerColumn($pdo, $column) {
    $columns = getCustomerColumns($pdo);
    return isset($columns[$column]);
}

function buildAddressText($customer) {
    $parts = [];

    if (!empty($customer['address'])) {
        $parts[] = $customer['address'];
    }

    if (!empty($customer['subdistrict'])) {
        $parts[] = "ต." . $customer['subdistrict'];
    }

    if (!empty($customer['district'])) {
        $parts[] = "อ." . $customer['district'];
    }

    if (!empty($customer['province'])) {
        $parts[] = "จ." . $customer['province'];
    }

    if (!empty($customer['zipcode'])) {
        $parts[] = $customer['zipcode'];
    }

    return count($parts) > 0 ? implode(" ", $parts) : "-";
}

$stmt = $pdo->prepare("SELECT * FROM customers WHERE id = ?");
$stmt->execute([$id]);
$customer = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$customer) {
    header("Location: customers.php");
    exit;
}

$oldCustomerName = getCustomerName($customer);
$customerCode = $customer['customer_code'] ?? "-";

$old = [
    "customer_name" => $oldCustomerName,
    "phone" => $customer['phone'] ?? "",
    "address" => $customer['address'] ?? "",
    "province" => $customer['province'] ?? "",
    "district" => $customer['district'] ?? "",
    "subdistrict" => $customer['subdistrict'] ?? "",
    "zipcode" => $customer['zipcode'] ?? ""
];

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $old["customer_name"] = trim($_POST['customer_name'] ?? '');
    $old["phone"] = preg_replace('/[^0-9]/', '', $_POST['phone'] ?? '');
    $old["address"] = trim($_POST['address'] ?? '');
    $old["province"] = trim($_POST['province'] ?? '');
    $old["district"] = trim($_POST['district'] ?? '');
    $old["subdistrict"] = trim($_POST['subdistrict'] ?? '');
    $old["zipcode"] = preg_replace('/[^0-9]/', '', $_POST['zipcode'] ?? '');

    if ($old["customer_name"] === "") {
        $error = "กรุณากรอกชื่อลูกค้า";
    } elseif ($old["phone"] !== "" && !preg_match('/^[0-9]{9,10}$/', $old["phone"])) {
        $error = "เบอร์โทรควรเป็นตัวเลข 9-10 หลัก";
    } elseif ($old["province"] === "") {
        $error = "กรุณาเลือกจังหวัด";
    } elseif ($old["zipcode"] !== "" && !preg_match('/^[0-9]{5}$/', $old["zipcode"])) {
        $error = "รหัสไปรษณีย์ต้องเป็นตัวเลข 5 หลัก";
    } else {
        try {
            if ($old["phone"] !== "" && hasCustomerColumn($pdo, "phone")) {
                $checkPhone = $pdo->prepare("
                    SELECT id, customer_code, COALESCE(customer_name, name) AS customer_name
                    FROM customers
                    WHERE phone = ?
                      AND id <> ?
                    LIMIT 1
                ");
                $checkPhone->execute([$old["phone"], $id]);
                $duplicatePhone = $checkPhone->fetch(PDO::FETCH_ASSOC);

                if ($duplicatePhone) {
                    $error = "เบอร์โทรนี้มีอยู่แล้วในลูกค้า {$duplicatePhone['customer_code']} {$duplicatePhone['customer_name']}";
                }
            }

            if ($error === "") {
                $setParts = [];
                $params = [];

                if (hasCustomerColumn($pdo, "name")) {
                    $setParts[] = "name = ?";
                    $params[] = $old["customer_name"];
                }

                if (hasCustomerColumn($pdo, "customer_name")) {
                    $setParts[] = "customer_name = ?";
                    $params[] = $old["customer_name"];
                }

                foreach (["phone", "address", "province", "district", "subdistrict", "zipcode"] as $column) {
                    if (hasCustomerColumn($pdo, $column)) {
                        $setParts[] = "{$column} = ?";
                        $params[] = $old[$column];
                    }
                }

                if (hasCustomerColumn($pdo, "updated_at")) {
                    $setParts[] = "updated_at = NOW()";
                }

                if (count($setParts) === 0) {
                    throw new Exception("ไม่พบคอลัมน์ที่สามารถแก้ไขได้ในตาราง customers");
                }

                $params[] = $id;

                $updateSql = "
                    UPDATE customers
                    SET " . implode(", ", $setParts) . "
                    WHERE id = ?
                ";

                $updateStmt = $pdo->prepare($updateSql);
                $updateStmt->execute($params);

                if (function_exists("saveLog")) {
                    saveLog(
                        $pdo,
                        "แก้ไขลูกค้า",
                        "รหัสลูกค้า {$customerCode} | ชื่อเดิม {$oldCustomerName} | ชื่อใหม่ {$old['customer_name']}"
                    );
                }

                header("Location: customers.php?updated=1");
                exit;
            }

        } catch (Exception $e) {
            $error = "บันทึกไม่สำเร็จ: " . $e->getMessage();
        }
    }
}

$previewCustomer = [
    'address' => $old['address'],
    'subdistrict' => $old['subdistrict'],
    'district' => $old['district'],
    'province' => $old['province'],
    'zipcode' => $old['zipcode']
];

$backUrl = "customers.php";
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<title>แก้ไขลูกค้า | U.OK ERP</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background:#f3f4f6;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}

.main {
    padding:24px;
}

.page-wrap {
    max-width:1080px;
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
    align-items:flex-start;
    gap:12px;
    margin-bottom:14px;
}

.page-title {
    font-size:28px;
    font-weight:900;
    margin:0;
}

.page-subtitle {
    color:#6b7280;
    font-size:14px;
    margin-top:4px;
}

.btn {
    border-radius:10px;
    font-weight:800;
}

.customer-banner {
    background:linear-gradient(135deg,#0f172a,#1e293b);
    color:#ffffff;
    border-radius:16px;
    padding:16px 18px;
    margin-bottom:14px;
    display:grid;
    grid-template-columns:1fr auto;
    gap:14px;
    align-items:center;
    box-shadow:0 10px 24px rgba(15,23,42,.12);
}

.customer-banner small {
    color:#cbd5e1;
    font-weight:700;
}

.customer-banner h2,
.customer-banner h3 {
    margin:3px 0 0;
    font-weight:900;
}

.customer-code-pill {
    background:#2563eb;
    color:white;
    border-radius:999px;
    padding:8px 12px;
    font-weight:900;
    display:inline-block;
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

.form-control[readonly] {
    background:#e5e7eb;
    cursor:not-allowed;
}

textarea.form-control {
    min-height:86px;
}

.help {
    color:#6b7280;
    font-size:12px;
    margin-top:4px;
}

.alert {
    border-radius:12px;
}

.old-name-box {
    background:#eff6ff;
    border:1px solid #bfdbfe;
    color:#1e40af;
    border-radius:10px;
    padding:9px 11px;
    margin-top:8px;
    font-size:13px;
}

.preview-title {
    font-weight:900;
    margin-bottom:10px;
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
    font-weight:800;
    margin-top:2px;
    word-break:break-word;
}

.actions {
    display:flex;
    gap:8px;
    flex-wrap:wrap;
    margin-top:16px;
}

.required-mark {
    color:#dc2626;
}

@media(max-width:900px) {
    .main {
        padding:16px;
    }

    .page-header,
    .customer-banner {
        display:block;
    }

    .customer-code-pill {
        margin-top:10px;
    }

    .preview-card {
        position:static;
        margin-top:14px;
    }
}

@media print {
    .sidebar-col,
    .actions,
    .page-actions {
        display:none !important;
    }

    .main {
        width:100% !important;
        padding:0;
    }
}
</style>
</head>

<body>

<div class="container-fluid">
<div class="row">

<div class="col-md-2 p-0 sidebar-col">
    <?php require_once "sidebar.php"; ?>
</div>

<div class="col-md-10 main">
<div class="page-wrap">

    <div class="breadcrumb-mini">
        <a href="index.php">ภาพรวมคลังสินค้า</a> / 
        <a href="customers.php">ลูกค้า</a> / 
        แก้ไขลูกค้า
    </div>

    <div class="page-header">
        <div>
            <h1 class="page-title">แก้ไขลูกค้า</h1>
            <div class="page-subtitle">
                ตรวจสอบข้อมูลเดิมก่อนแก้ไข ระบบจะไม่ให้แก้รหัสลูกค้าเพื่อป้องกันข้อมูลซ้ำ
            </div>
        </div>

        <div class="page-actions">
            <a class="btn btn-outline-secondary" href="<?= e($backUrl) ?>">
                กลับหน้าลูกค้า
            </a>
        </div>
    </div>

    <div class="customer-banner">
        <div>
            <small>กำลังแก้ไขลูกค้า</small>
            <h2><?= e($oldCustomerName ?: '-') ?></h2>
        </div>

        <div>
            <small>รหัสลูกค้า</small><br>
            <span class="customer-code-pill"><?= e($customerCode ?: '-') ?></span>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <div class="row g-3">

        <div class="col-lg-8">
            <div class="form-card">

                <form method="post" id="customerEditForm" onsubmit="return confirmSaveCustomer();">

                    <div class="section-title">ข้อมูลลูกค้า</div>

                    <div class="row g-3">

                        <div class="col-md-4">
                            <label class="form-label">รหัสลูกค้า</label>
                            <input
                                type="text"
                                class="form-control"
                                value="<?= e($customerCode) ?>"
                                readonly>
                            <div class="help">ระบบล็อกไว้ ไม่ให้แก้ไข</div>
                        </div>

                        <div class="col-md-8">
                            <label class="form-label">
                                ชื่อลูกค้า <span class="required-mark">*</span>
                            </label>
                            <input
                                type="text"
                                class="form-control"
                                name="customer_name"
                                id="customer_name"
                                value="<?= e($old['customer_name']) ?>"
                                required>

                            <div class="old-name-box">
                                ชื่อเดิม: <strong><?= e($oldCustomerName ?: '-') ?></strong>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">เบอร์โทร</label>
                            <input
                                type="text"
                                class="form-control"
                                name="phone"
                                id="phone"
                                value="<?= e($old['phone']) ?>"
                                placeholder="เช่น 0812345678"
                                inputmode="numeric"
                                maxlength="10"
                                oninput="this.value=this.value.replace(/[^0-9]/g,'')">
                            <div class="help">กรอกเฉพาะตัวเลข 9-10 หลัก</div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">
                                จังหวัด <span class="required-mark">*</span>
                            </label>
                            <select class="form-select" name="province" id="province" required>
                                <option value="">เลือกจังหวัด</option>
                                <?php foreach ($thaiProvinces as $province): ?>
                                    <option
                                        value="<?= e($province) ?>"
                                        <?= $old['province'] === $province ? 'selected' : '' ?>>
                                        <?= e($province) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                    </div>

                    <div class="section-title mt-4">ที่อยู่ลูกค้า</div>

                    <div class="row g-3">

                        <div class="col-12">
                            <label class="form-label">รายละเอียดที่อยู่</label>
                            <textarea
                                class="form-control"
                                name="address"
                                id="address"
                                placeholder="บ้านเลขที่ หมู่ ถนน ซอย หรือรายละเอียดเพิ่มเติม"
                            ><?= e($old['address']) ?></textarea>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">ตำบล</label>
                            <input
                                type="text"
                                class="form-control"
                                name="subdistrict"
                                id="subdistrict"
                                value="<?= e($old['subdistrict']) ?>"
                                placeholder="เช่น ในเมือง">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">อำเภอ</label>
                            <input
                                type="text"
                                class="form-control"
                                name="district"
                                id="district"
                                value="<?= e($old['district']) ?>"
                                placeholder="เช่น เมืองอุบลราชธานี">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">รหัสไปรษณีย์</label>
                            <input
                                type="text"
                                class="form-control"
                                name="zipcode"
                                id="zipcode"
                                value="<?= e($old['zipcode']) ?>"
                                placeholder="เช่น 34000"
                                inputmode="numeric"
                                maxlength="5"
                                oninput="this.value=this.value.replace(/[^0-9]/g,'')">
                        </div>

                    </div>

                    <div class="actions">
                        <button type="submit" class="btn btn-primary">
                            บันทึกการแก้ไข
                        </button>

                        <a href="<?= e($backUrl) ?>" class="btn btn-outline-secondary">
                            ยกเลิก
                        </a>
                    </div>

                </form>

            </div>
        </div>

        <div class="col-lg-4">
            <div class="preview-card">
                <div class="preview-title">ตัวอย่างข้อมูลหลังแก้ไข</div>

                <div class="preview-row">
                    <div class="preview-label">รหัสลูกค้า</div>
                    <div class="preview-value"><?= e($customerCode ?: '-') ?></div>
                </div>

                <div class="preview-row">
                    <div class="preview-label">ชื่อลูกค้า</div>
                    <div class="preview-value" id="previewName"><?= e($old['customer_name'] ?: '-') ?></div>
                </div>

                <div class="preview-row">
                    <div class="preview-label">เบอร์โทร</div>
                    <div class="preview-value" id="previewPhone"><?= e($old['phone'] ?: '-') ?></div>
                </div>

                <div class="preview-row">
                    <div class="preview-label">ที่อยู่</div>
                    <div class="preview-value" id="previewAddress"><?= e(buildAddressText($previewCustomer)) ?></div>
                </div>

                <div class="alert alert-info mt-3 mb-0">
                    หลังบันทึก ข้อมูลลูกค้าจะถูกนำไปใช้ในใบเสร็จและรายงานลูกค้า
                </div>
            </div>
        </div>

    </div>

</div>
</div>

</div>
</div>

<script>
function valueOrDash(value) {
    value = String(value || "").trim();
    return value === "" ? "-" : value;
}

function buildAddressPreview() {
    const address = document.getElementById("address").value.trim();
    const subdistrict = document.getElementById("subdistrict").value.trim();
    const district = document.getElementById("district").value.trim();
    const province = document.getElementById("province").value.trim();
    const zipcode = document.getElementById("zipcode").value.trim();

    let parts = [];

    if (address !== "") parts.push(address);
    if (subdistrict !== "") parts.push("ต." + subdistrict);
    if (district !== "") parts.push("อ." + district);
    if (province !== "") parts.push("จ." + province);
    if (zipcode !== "") parts.push(zipcode);

    return parts.length > 0 ? parts.join(" ") : "-";
}

function updatePreview() {
    document.getElementById("previewName").innerText = valueOrDash(document.getElementById("customer_name").value);
    document.getElementById("previewPhone").innerText = valueOrDash(document.getElementById("phone").value);
    document.getElementById("previewAddress").innerText = buildAddressPreview();
}

["customer_name", "phone", "address", "subdistrict", "district", "province", "zipcode"].forEach(function(id) {
    const el = document.getElementById(id);

    if (el) {
        el.addEventListener("input", updatePreview);
        el.addEventListener("change", updatePreview);
    }
});

function confirmSaveCustomer() {
    const name = document.getElementById("customer_name").value.trim();
    const phone = document.getElementById("phone").value.trim();
    const province = document.getElementById("province").value.trim();
    const zipcode = document.getElementById("zipcode").value.trim();

    if (name === "") {
        alert("กรุณากรอกชื่อลูกค้า");
        document.getElementById("customer_name").focus();
        return false;
    }

    if (phone !== "" && !/^[0-9]{9,10}$/.test(phone)) {
        alert("เบอร์โทรควรเป็นตัวเลข 9-10 หลัก");
        document.getElementById("phone").focus();
        return false;
    }

    if (province === "") {
        alert("กรุณาเลือกจังหวัด");
        document.getElementById("province").focus();
        return false;
    }

    if (zipcode !== "" && !/^[0-9]{5}$/.test(zipcode)) {
        alert("รหัสไปรษณีย์ต้องเป็นตัวเลข 5 หลัก");
        document.getElementById("zipcode").focus();
        return false;
    }

    let message =
        "ยืนยันการแก้ไขข้อมูลลูกค้านี้ใช่หรือไม่?\n\n" +
        "รหัสลูกค้า: <?= addslashes($customerCode ?: '-') ?>\n" +
        "ชื่อลูกค้า: " + name + "\n" +
        "เบอร์โทร: " + (phone || "-") + "\n" +
        "ที่อยู่: " + buildAddressPreview();

    return confirm(message);
}

updatePreview();
</script>

</body>
</html>
