<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin']);

require_once "db.php";

if (file_exists("log_helper.php")) {
    require_once "log_helper.php";
}

date_default_timezone_set('Asia/Bangkok');

$error = "";

$allowedRoles = [
    "admin" => [
        "label" => "Admin - ผู้ดูแลระบบทั้งหมด",
        "description" => "ใช้งานได้ทุกเมนู รวมถึงจัดการผู้ใช้ Backup และ Restore"
    ],
    "manager" => [
        "label" => "Manager - ดูรายงานและภาพรวม",
        "description" => "ดู Dashboard รายงาน กำไร และแจ้งเตือน"
    ],
    "warehouse" => [
        "label" => "Warehouse - จัดการสินค้าและคลัง",
        "description" => "รับเข้า LOT ปรับสต๊อก เบิกสินค้า และดูคลังสินค้า"
    ],
    "sales" => [
        "label" => "Sales - ขายสินค้าและลูกค้า",
        "description" => "ขายสินค้า ออกบิล จัดการลูกค้า และดูรายงานลูกค้า"
    ],
    "viewer" => [
        "label" => "Viewer - ดูข้อมูลอย่างเดียว",
        "description" => "ดูข้อมูลได้ แต่ไม่สามารถเพิ่ม แก้ไข หรือลบข้อมูล"
    ]
];

$old = [
    "username" => "",
    "password" => "",
    "confirm_password" => "",
    "role" => ""
];

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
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

function hasColumn($pdo, $table, $column) {
    $columns = tableColumns($pdo, $table);
    return isset($columns[$column]);
}

function roleClass($role) {
    $classes = [
        "admin" => "role-admin",
        "manager" => "role-manager",
        "warehouse" => "role-warehouse",
        "sales" => "role-sales",
        "viewer" => "role-viewer"
    ];

    return $classes[$role] ?? "role-default";
}

function roleShortLabel($role) {
    $labels = [
        "admin" => "ADMIN",
        "manager" => "MANAGER",
        "warehouse" => "WAREHOUSE",
        "sales" => "SALES",
        "viewer" => "VIEWER"
    ];

    return $labels[$role] ?? strtoupper($role);
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $old["username"] = trim($_POST['username'] ?? '');
    $old["password"] = trim($_POST['password'] ?? '');
    $old["confirm_password"] = trim($_POST['confirm_password'] ?? '');
    $old["role"] = trim($_POST['role'] ?? '');

    if ($old["username"] === "" || $old["password"] === "" || $old["confirm_password"] === "" || $old["role"] === "") {
        $error = "กรุณากรอกข้อมูลให้ครบ";
    } elseif (!preg_match('/^[a-zA-Z0-9_.-]{3,30}$/', $old["username"])) {
        $error = "Username ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-30 ตัว และใช้ได้เฉพาะ . _ -";
    } elseif (mb_strlen($old["password"]) < 6) {
        $error = "รหัสผ่านต้องมีอย่างน้อย 6 ตัวอักษร";
    } elseif ($old["password"] !== $old["confirm_password"]) {
        $error = "รหัสผ่านและยืนยันรหัสผ่านไม่ตรงกัน";
    } elseif (!array_key_exists($old["role"], $allowedRoles)) {
        $error = "สิทธิ์ผู้ใช้ไม่ถูกต้อง";
    } else {
        try {
            $checkStmt = $pdo->prepare("
                SELECT id
                FROM users
                WHERE username = ?
                LIMIT 1
            ");
            $checkStmt->execute([$old["username"]]);
            $exists = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if ($exists) {
                $error = "Username นี้มีอยู่แล้ว กรุณาใช้ชื่ออื่น";
            } else {
                $columns = ["username", "password", "role"];
                $placeholders = ["?", "?", "?"];
                $params = [
                    $old["username"],
                    $old["password"],
                    $old["role"]
                ];

                if (hasColumn($pdo, "users", "status")) {
                    $columns[] = "status";
                    $placeholders[] = "?";
                    $params[] = "active";
                }

                if (hasColumn($pdo, "users", "created_at")) {
                    $columns[] = "created_at";
                    $placeholders[] = "NOW()";
                }

                if (hasColumn($pdo, "users", "updated_at")) {
                    $columns[] = "updated_at";
                    $placeholders[] = "NOW()";
                }

                $sql = "
                    INSERT INTO users (" . implode(", ", $columns) . ")
                    VALUES (" . implode(", ", $placeholders) . ")
                ";

                $insertStmt = $pdo->prepare($sql);
                $insertStmt->execute($params);

                if (function_exists("saveLog")) {
                    saveLog(
                        $pdo,
                        "เพิ่มผู้ใช้",
                        "เพิ่มผู้ใช้ {$old['username']} สิทธิ์ {$old['role']}"
                    );
                }

                header("Location: users.php?user_added=1");
                exit;
            }

        } catch (Exception $e) {
            $error = "บันทึกไม่สำเร็จ: " . $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<title>เพิ่มผู้ใช้ | U.OK ERP</title>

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
}

.btn {
    border-radius:10px;
    font-weight:800;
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

.help {
    color:#6b7280;
    font-size:12px;
    margin-top:4px;
}

.alert {
    border-radius:12px;
}

.required-mark {
    color:#dc2626;
}

.password-wrap {
    position:relative;
}

.password-toggle {
    position:absolute;
    right:8px;
    top:50%;
    transform:translateY(-50%);
    border:0;
    background:#f1f5f9;
    color:#334155;
    border-radius:8px;
    font-size:12px;
    font-weight:800;
    padding:5px 8px;
}

.role-guide {
    display:grid;
    grid-template-columns:1fr;
    gap:8px;
}

.role-guide-item {
    border:1px solid #e5e7eb;
    background:#f8fafc;
    border-radius:12px;
    padding:10px 12px;
}

.role-badge {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    padding:7px 11px;
    border-radius:999px;
    font-size:13px;
    font-weight:900;
    margin-bottom:6px;
}

.role-admin {
    background:#fef3c7;
    color:#92400e;
}

.role-sales {
    background:#dbeafe;
    color:#1d4ed8;
}

.role-warehouse {
    background:#dcfce7;
    color:#166534;
}

.role-manager {
    background:#ede9fe;
    color:#6d28d9;
}

.role-viewer {
    background:#f1f5f9;
    color:#334155;
}

.role-default {
    background:#eef2ff;
    color:#3730a3;
}

.role-desc {
    color:#475569;
    font-size:13px;
    line-height:1.45;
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
    font-weight:900;
    margin-top:2px;
    word-break:break-word;
}

.actions {
    display:flex;
    gap:8px;
    flex-wrap:wrap;
    margin-top:16px;
}

.warning-box {
    background:#fff7ed;
    border:1px solid #fed7aa;
    color:#9a3412;
    border-radius:14px;
    padding:13px 15px;
    line-height:1.6;
    margin-bottom:14px;
    font-size:14px;
}

@media(max-width:900px) {
    .main {
        padding:16px;
    }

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
    <?php require_once "sidebar.php"; ?>
</div>

<div class="col-md-10 main">
<div class="page-wrap">

    <div class="breadcrumb-mini">
        <a href="index.php">ภาพรวมคลังสินค้า</a> / 
        <a href="users.php">จัดการผู้ใช้</a> / 
        เพิ่มผู้ใช้
    </div>

    <div class="page-header">
        <div>
            <h1 class="page-title">เพิ่มผู้ใช้</h1>
            <div class="page-subtitle">
                สร้างบัญชีผู้ใช้งานใหม่ และกำหนดสิทธิ์การเข้าใช้งานระบบ
            </div>
        </div>

        <div>
            <a href="users.php" class="btn btn-outline-secondary">
                กลับหน้าผู้ใช้
            </a>
        </div>
    </div>

    <div class="warning-box">
        <strong>คำแนะนำ:</strong>
        ตั้ง Username ให้จำง่าย เช่น <b>sales01</b>, <b>warehouse01</b>
        และควรให้ผู้ใช้เปลี่ยนรหัสผ่านหลังเข้าสู่ระบบครั้งแรก
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <div class="row g-3">

        <div class="col-lg-7">
            <div class="form-card">

                <form method="post" id="addUserForm" onsubmit="return confirmAddUser();">

                    <div class="section-title">ข้อมูลเข้าสู่ระบบ</div>

                    <div class="mb-3">
                        <label class="form-label">
                            Username <span class="required-mark">*</span>
                        </label>
                        <input
                            type="text"
                            name="username"
                            id="username"
                            class="form-control"
                            placeholder="เช่น admin2, sales01, warehouse01"
                            value="<?= e($old['username']) ?>"
                            autocomplete="off"
                            required>
                        <div class="help">
                            ใช้ภาษาอังกฤษ/ตัวเลข 3-30 ตัว และใช้สัญลักษณ์ได้เฉพาะ . _ -
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">
                            Password <span class="required-mark">*</span>
                        </label>

                        <div class="password-wrap">
                            <input
                                type="password"
                                name="password"
                                id="password"
                                class="form-control"
                                placeholder="กำหนดรหัสผ่านเริ่มต้น"
                                autocomplete="new-password"
                                required>

                            <button type="button" class="password-toggle" onclick="togglePassword('password')">
                                ดู
                            </button>
                        </div>

                        <div class="help">
                            อย่างน้อย 6 ตัวอักษร
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">
                            ยืนยัน Password <span class="required-mark">*</span>
                        </label>

                        <div class="password-wrap">
                            <input
                                type="password"
                                name="confirm_password"
                                id="confirm_password"
                                class="form-control"
                                placeholder="กรอกรหัสผ่านอีกครั้ง"
                                autocomplete="new-password"
                                required>

                            <button type="button" class="password-toggle" onclick="togglePassword('confirm_password')">
                                ดู
                            </button>
                        </div>
                    </div>

                    <div class="section-title mt-4">สิทธิ์ผู้ใช้</div>

                    <div class="mb-3">
                        <label class="form-label">
                            Role / สิทธิ์ผู้ใช้ <span class="required-mark">*</span>
                        </label>

                        <select name="role" id="role" class="form-select" required>
                            <option value="">-- เลือกสิทธิ์ผู้ใช้ --</option>

                            <?php foreach ($allowedRoles as $roleKey => $roleInfo): ?>
                                <option
                                    value="<?= e($roleKey) ?>"
                                    <?= $old['role'] === $roleKey ? 'selected' : '' ?>
                                    data-description="<?= e($roleInfo['description']) ?>">
                                    <?= e($roleInfo['label']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="actions">
                        <button type="submit" class="btn btn-primary">
                            บันทึกผู้ใช้
                        </button>

                        <a href="users.php" class="btn btn-outline-secondary">
                            ยกเลิก
                        </a>
                    </div>

                </form>

            </div>
        </div>

        <div class="col-lg-5">
            <div class="preview-card">

                <div class="preview-title">ตัวอย่างบัญชีที่จะสร้าง</div>

                <div class="preview-row">
                    <div class="preview-label">Username</div>
                    <div class="preview-value" id="previewUsername">-</div>
                </div>

                <div class="preview-row">
                    <div class="preview-label">Role</div>
                    <div class="preview-value" id="previewRole">
                        <span class="role-badge role-default">-</span>
                    </div>
                </div>

                <div class="preview-row">
                    <div class="preview-label">สิทธิ์โดยสรุป</div>
                    <div class="preview-value" id="previewDescription">-</div>
                </div>

                <div class="alert alert-info mt-3 mb-0">
                    ระบบนี้ยังใช้รูปแบบรหัสผ่านเดิมของระบบ เพื่อไม่ให้หน้า Login เดิมพัง
                    ถ้าต้องการเปลี่ยนเป็นเข้ารหัส Password ต้องแก้ `login.php` ร่วมด้วย
                </div>

            </div>

            <div class="preview-card mt-3">
                <div class="preview-title">คำอธิบายสิทธิ์</div>

                <div class="role-guide">
                    <?php foreach ($allowedRoles as $roleKey => $roleInfo): ?>
                        <div class="role-guide-item">
                            <span class="role-badge <?= e(roleClass($roleKey)) ?>">
                                <?= e(roleShortLabel($roleKey)) ?>
                            </span>

                            <div class="role-desc">
                                <?= e($roleInfo['description']) ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

    </div>

</div>
</div>

</div>
</div>

<script>
const roleClasses = {
    admin: "role-admin",
    manager: "role-manager",
    warehouse: "role-warehouse",
    sales: "role-sales",
    viewer: "role-viewer"
};

const roleShortLabels = {
    admin: "ADMIN",
    manager: "MANAGER",
    warehouse: "WAREHOUSE",
    sales: "SALES",
    viewer: "VIEWER"
};

function valueOrDash(value) {
    value = String(value || "").trim();
    return value === "" ? "-" : value;
}

function togglePassword(id) {
    const input = document.getElementById(id);

    if (!input) {
        return;
    }

    input.type = input.type === "password" ? "text" : "password";
}

function updatePreview() {
    const username = document.getElementById("username").value.trim();
    const roleSelect = document.getElementById("role");
    const role = roleSelect.value;
    const selectedOption = roleSelect.options[roleSelect.selectedIndex];
    const description = selectedOption ? selectedOption.dataset.description || "-" : "-";

    document.getElementById("previewUsername").innerText = valueOrDash(username);

    const roleClass = roleClasses[role] || "role-default";
    const roleLabel = roleShortLabels[role] || "-";

    document.getElementById("previewRole").innerHTML =
        '<span class="role-badge ' + roleClass + '">' + roleLabel + '</span>';

    document.getElementById("previewDescription").innerText = description;
}

function confirmAddUser() {
    const username = document.getElementById("username").value.trim();
    const password = document.getElementById("password").value.trim();
    const confirmPassword = document.getElementById("confirm_password").value.trim();
    const role = document.getElementById("role").value.trim();

    if (username === "") {
        alert("กรุณากรอก Username");
        document.getElementById("username").focus();
        return false;
    }

    if (!/^[a-zA-Z0-9_.-]{3,30}$/.test(username)) {
        alert("Username ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-30 ตัว และใช้ได้เฉพาะ . _ -");
        document.getElementById("username").focus();
        return false;
    }

    if (password.length < 6) {
        alert("รหัสผ่านต้องมีอย่างน้อย 6 ตัวอักษร");
        document.getElementById("password").focus();
        return false;
    }

    if (password !== confirmPassword) {
        alert("รหัสผ่านและยืนยันรหัสผ่านไม่ตรงกัน");
        document.getElementById("confirm_password").focus();
        return false;
    }

    if (role === "") {
        alert("กรุณาเลือกสิทธิ์ผู้ใช้");
        document.getElementById("role").focus();
        return false;
    }

    return confirm(
        "ยืนยันการเพิ่มผู้ใช้นี้ใช่หรือไม่?\n\n" +
        "Username: " + username + "\n" +
        "Role: " + role + "\n\n" +
        "หลังบันทึก ผู้ใช้นี้จะสามารถเข้าสู่ระบบได้ทันที"
    );
}

["username", "role"].forEach(function(id) {
    const el = document.getElementById(id);

    if (el) {
        el.addEventListener("input", updatePreview);
        el.addEventListener("change", updatePreview);
    }
});

updatePreview();
</script>

</body>
</html>
