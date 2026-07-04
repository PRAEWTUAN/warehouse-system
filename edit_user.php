<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin']);

require_once "db.php";

if (file_exists("log_helper.php")) {
    require_once "log_helper.php";
}

date_default_timezone_set('Asia/Bangkok');

$id = (int)($_GET['id'] ?? 0);
$error = "";

if ($id <= 0) {
    header("Location: users.php");
    exit;
}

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

function thaiDateTime($value) {
    if (!$value || $value === '0000-00-00 00:00:00') {
        return '-';
    }

    $ts = strtotime($value);

    if (!$ts) {
        return '-';
    }

    return date('d/m/', $ts) . (date('Y', $ts) + 543) . date(' H:i', $ts) . ' น.';
}

$hasStatus = hasColumn($pdo, "users", "status");
$hasCreatedAt = hasColumn($pdo, "users", "created_at");
$hasUpdatedAt = hasColumn($pdo, "users", "updated_at");

$selectParts = [
    "id",
    "username",
    "password",
    "role"
];

if ($hasStatus) {
    $selectParts[] = "status";
} else {
    $selectParts[] = "'active' AS status";
}

if ($hasCreatedAt) {
    $selectParts[] = "created_at";
} else {
    $selectParts[] = "NULL AS created_at";
}

if ($hasUpdatedAt) {
    $selectParts[] = "updated_at";
} else {
    $selectParts[] = "NULL AS updated_at";
}

$stmt = $pdo->prepare("
    SELECT " . implode(", ", $selectParts) . "
    FROM users
    WHERE id = ?
    LIMIT 1
");
$stmt->execute([$id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    header("Location: users.php");
    exit;
}

$adminCountStmt = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'");
$adminCount = (int)$adminCountStmt->fetchColumn();

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$isCurrentUser = ((int)$user['id'] === $currentUserId);
$isLastAdmin = ($user['role'] === 'admin' && $adminCount <= 1);

$old = [
    "username" => $user["username"] ?? "",
    "role" => $user["role"] ?? "",
    "status" => $user["status"] ?? "active",
    "password" => "",
    "confirm_password" => ""
];

$originalUsername = $user["username"] ?? "";
$originalRole = $user["role"] ?? "";
$originalStatus = $user["status"] ?? "active";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $old["username"] = trim($_POST['username'] ?? '');
    $old["role"] = trim($_POST['role'] ?? '');
    $old["status"] = trim($_POST['status'] ?? 'active');
    $old["password"] = trim($_POST['password'] ?? '');
    $old["confirm_password"] = trim($_POST['confirm_password'] ?? '');

    if ($old["username"] === "" || $old["role"] === "") {
        $error = "กรุณากรอก Username และเลือก Role";
    } elseif (!preg_match('/^[a-zA-Z0-9_.-]{3,30}$/', $old["username"])) {
        $error = "Username ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-30 ตัว และใช้ได้เฉพาะ . _ -";
    } elseif (!array_key_exists($old["role"], $allowedRoles)) {
        $error = "สิทธิ์ผู้ใช้ไม่ถูกต้อง";
    } elseif ($isLastAdmin && $old["role"] !== "admin") {
        $error = "ไม่สามารถเปลี่ยนสิทธิ์ Admin คนสุดท้ายได้ เพราะระบบต้องมี Admin อย่างน้อย 1 คน";
    } elseif ($isLastAdmin && $hasStatus && $old["status"] !== "active") {
        $error = "ไม่สามารถปิดใช้งาน Admin คนสุดท้ายได้";
    } elseif ($old["password"] !== "" && mb_strlen($old["password"]) < 6) {
        $error = "รหัสผ่านใหม่ต้องมีอย่างน้อย 6 ตัวอักษร";
    } elseif ($old["password"] !== "" && $old["password"] !== $old["confirm_password"]) {
        $error = "รหัสผ่านใหม่และยืนยันรหัสผ่านไม่ตรงกัน";
    } else {
        try {
            $checkStmt = $pdo->prepare("
                SELECT id
                FROM users
                WHERE username = ?
                  AND id <> ?
                LIMIT 1
            ");
            $checkStmt->execute([$old["username"], $id]);
            $exists = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if ($exists) {
                $error = "Username นี้มีผู้ใช้อื่นใช้แล้ว";
            } else {
                $setParts = [
                    "username = ?",
                    "role = ?"
                ];

                $params = [
                    $old["username"],
                    $old["role"]
                ];

                if ($old["password"] !== "") {
                    $setParts[] = "password = ?";
                    $params[] = $old["password"];
                }

                if ($hasStatus) {
                    $setParts[] = "status = ?";
                    $params[] = $old["status"] === "inactive" ? "inactive" : "active";
                }

                if ($hasUpdatedAt) {
                    $setParts[] = "updated_at = NOW()";
                }

                $params[] = $id;

                $updateSql = "
                    UPDATE users
                    SET " . implode(", ", $setParts) . "
                    WHERE id = ?
                ";

                $updateStmt = $pdo->prepare($updateSql);
                $updateStmt->execute($params);

                if (function_exists("saveLog")) {
                    $changeText = [];
                    $changeText[] = "ผู้ใช้ {$originalUsername}";

                    if ($originalUsername !== $old["username"]) {
                        $changeText[] = "Username: {$originalUsername} -> {$old['username']}";
                    }

                    if ($originalRole !== $old["role"]) {
                        $changeText[] = "Role: {$originalRole} -> {$old['role']}";
                    }

                    if ($hasStatus && $originalStatus !== $old["status"]) {
                        $changeText[] = "Status: {$originalStatus} -> {$old['status']}";
                    }

                    if ($old["password"] !== "") {
                        $changeText[] = "เปลี่ยนรหัสผ่าน";
                    }

                    saveLog(
                        $pdo,
                        "แก้ไขผู้ใช้",
                        implode(" | ", $changeText)
                    );
                }

                header("Location: users.php?user_updated=1");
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
<title>แก้ไขผู้ใช้ | U.OK ERP</title>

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

.user-banner {
    background:linear-gradient(135deg,#0f172a,#1e293b);
    color:white;
    border-radius:16px;
    padding:16px 18px;
    margin-bottom:14px;
    display:grid;
    grid-template-columns:1fr auto;
    gap:14px;
    align-items:center;
    box-shadow:0 10px 24px rgba(15,23,42,.12);
}

.user-banner small {
    color:#cbd5e1;
    font-weight:700;
}

.user-banner h2 {
    margin:3px 0 0;
    font-weight:900;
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

.role-badge {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    padding:7px 11px;
    border-radius:999px;
    font-size:13px;
    font-weight:900;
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

.status-pill {
    display:inline-flex;
    align-items:center;
    padding:6px 10px;
    border-radius:999px;
    font-size:12px;
    font-weight:900;
}

.status-active {
    background:#dcfce7;
    color:#166534;
}

.status-inactive {
    background:#fee2e2;
    color:#991b1b;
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

.info-box {
    background:#eff6ff;
    border:1px solid #bfdbfe;
    color:#1e40af;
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

    .page-header,
    .user-banner {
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
        แก้ไขผู้ใช้
    </div>

    <div class="page-header">
        <div>
            <h1 class="page-title">แก้ไขผู้ใช้</h1>
            <div class="page-subtitle">
                แก้ไข Username, Role, สถานะ หรือเปลี่ยนรหัสผ่านผู้ใช้
            </div>
        </div>

        <div>
            <a href="users.php" class="btn btn-outline-secondary">
                กลับหน้าผู้ใช้
            </a>
        </div>
    </div>

    <div class="user-banner">
        <div>
            <small>กำลังแก้ไขผู้ใช้</small>
            <h2><?= e($originalUsername ?: '-') ?></h2>
        </div>

        <div>
            <small>สิทธิ์ปัจจุบัน</small><br>
            <span class="role-badge <?= e(roleClass($originalRole)) ?>">
                <?= e(roleShortLabel($originalRole)) ?>
            </span>
        </div>
    </div>

    <?php if ($isCurrentUser): ?>
        <div class="info-box">
            <strong>หมายเหตุ:</strong>
            นี่คือบัญชีที่กำลังใช้งานอยู่ หากเปลี่ยน Role หรือ Username อาจมีผลกับการใช้งานหลังจากเข้าสู่ระบบใหม่
        </div>
    <?php endif; ?>

    <?php if ($isLastAdmin): ?>
        <div class="warning-box">
            <strong>คำเตือน:</strong>
            ผู้ใช้นี้เป็น Admin คนสุดท้าย ระบบจะไม่อนุญาตให้เปลี่ยน Role หรือปิดใช้งาน เพื่อป้องกันระบบไม่มีผู้ดูแล
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <div class="row g-3">

        <div class="col-lg-7">
            <div class="form-card">

                <form method="post" id="editUserForm" onsubmit="return confirmEditUser();">

                    <div class="section-title">ข้อมูลผู้ใช้</div>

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
                            Role / สิทธิ์ผู้ใช้ <span class="required-mark">*</span>
                        </label>

                        <select
                            name="role"
                            id="role"
                            class="form-select"
                            required
                            <?= $isLastAdmin ? 'disabled' : '' ?>>
                            <?php foreach ($allowedRoles as $roleKey => $roleInfo): ?>
                                <option
                                    value="<?= e($roleKey) ?>"
                                    <?= $old['role'] === $roleKey ? 'selected' : '' ?>
                                    data-description="<?= e($roleInfo['description']) ?>">
                                    <?= e($roleInfo['label']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <?php if ($isLastAdmin): ?>
                            <input type="hidden" name="role" value="admin">
                            <div class="help text-danger fw-bold">
                                ล็อกไว้ เพราะเป็น Admin คนสุดท้าย
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if ($hasStatus): ?>
                        <div class="mb-3">
                            <label class="form-label">สถานะผู้ใช้</label>

                            <select
                                name="status"
                                id="status"
                                class="form-select"
                                <?= $isLastAdmin ? 'disabled' : '' ?>>
                                <option value="active" <?= $old['status'] === 'active' ? 'selected' : '' ?>>
                                    ใช้งาน
                                </option>
                                <option value="inactive" <?= $old['status'] === 'inactive' ? 'selected' : '' ?>>
                                    ปิดใช้งาน
                                </option>
                            </select>

                            <?php if ($isLastAdmin): ?>
                                <input type="hidden" name="status" value="active">
                                <div class="help text-danger fw-bold">
                                    ไม่สามารถปิดใช้งาน Admin คนสุดท้ายได้
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div class="section-title mt-4">เปลี่ยนรหัสผ่าน</div>

                    <div class="mb-3">
                        <label class="form-label">Password ใหม่</label>

                        <div class="password-wrap">
                            <input
                                type="password"
                                name="password"
                                id="password"
                                class="form-control"
                                placeholder="ไม่ต้องกรอก ถ้าไม่ต้องการเปลี่ยนรหัสผ่าน"
                                autocomplete="new-password">

                            <button type="button" class="password-toggle" onclick="togglePassword('password')">
                                ดู
                            </button>
                        </div>

                        <div class="help">
                            ปล่อยว่างไว้หากต้องการใช้รหัสผ่านเดิม ถ้ากรอกต้องมีอย่างน้อย 6 ตัวอักษร
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">ยืนยัน Password ใหม่</label>

                        <div class="password-wrap">
                            <input
                                type="password"
                                name="confirm_password"
                                id="confirm_password"
                                class="form-control"
                                placeholder="กรอกรหัสผ่านใหม่อีกครั้ง"
                                autocomplete="new-password">

                            <button type="button" class="password-toggle" onclick="togglePassword('confirm_password')">
                                ดู
                            </button>
                        </div>
                    </div>

                    <div class="actions">
                        <button type="submit" class="btn btn-primary">
                            บันทึกการแก้ไข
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

                <div class="preview-title">ตัวอย่างข้อมูลหลังแก้ไข</div>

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

                <div class="preview-row">
                    <div class="preview-label">สถานะ</div>
                    <div class="preview-value" id="previewStatus">
                        <?= $old['status'] === 'inactive'
                            ? '<span class="status-pill status-inactive">ปิดใช้งาน</span>'
                            : '<span class="status-pill status-active">ใช้งาน</span>'
                        ?>
                    </div>
                </div>

                <div class="preview-row">
                    <div class="preview-label">สร้างเมื่อ</div>
                    <div class="preview-value"><?= e(thaiDateTime($user['created_at'] ?? '')) ?></div>
                </div>

                <div class="preview-row">
                    <div class="preview-label">แก้ไขล่าสุด</div>
                    <div class="preview-value"><?= e(thaiDateTime($user['updated_at'] ?? '')) ?></div>
                </div>

                <div class="alert alert-info mt-3 mb-0">
                    ระบบนี้ยังใช้รูปแบบรหัสผ่านเดิมของระบบ เพื่อไม่ให้หน้า Login เดิมพัง
                    ถ้าต้องการเปลี่ยนเป็นเข้ารหัส Password ต้องแก้ `login.php` ร่วมด้วย
                </div>

            </div>
        </div>

    </div>

</div>
</div>

</div>
</div>

<script>
const originalUsername = <?= json_encode($originalUsername, JSON_UNESCAPED_UNICODE) ?>;
const originalRole = <?= json_encode($originalRole, JSON_UNESCAPED_UNICODE) ?>;
const isLastAdmin = <?= $isLastAdmin ? 'true' : 'false' ?>;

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

function getSelectedRole() {
    const roleSelect = document.getElementById("role");

    if (!roleSelect) {
        return "admin";
    }

    return roleSelect.value || "admin";
}

function updatePreview() {
    const username = document.getElementById("username").value.trim();
    const roleSelect = document.getElementById("role");
    const role = getSelectedRole();
    const selectedOption = roleSelect ? roleSelect.options[roleSelect.selectedIndex] : null;
    const description = selectedOption ? selectedOption.dataset.description || "-" : "-";

    document.getElementById("previewUsername").innerText = valueOrDash(username);

    const roleClass = roleClasses[role] || "role-default";
    const roleLabel = roleShortLabels[role] || "-";

    document.getElementById("previewRole").innerHTML =
        '<span class="role-badge ' + roleClass + '">' + roleLabel + '</span>';

    document.getElementById("previewDescription").innerText = description;

    const statusSelect = document.getElementById("status");

    if (statusSelect) {
        if (statusSelect.value === "inactive") {
            document.getElementById("previewStatus").innerHTML =
                '<span class="status-pill status-inactive">ปิดใช้งาน</span>';
        } else {
            document.getElementById("previewStatus").innerHTML =
                '<span class="status-pill status-active">ใช้งาน</span>';
        }
    }
}

function confirmEditUser() {
    const username = document.getElementById("username").value.trim();
    const role = getSelectedRole();
    const password = document.getElementById("password").value.trim();
    const confirmPassword = document.getElementById("confirm_password").value.trim();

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

    if (role === "") {
        alert("กรุณาเลือกสิทธิ์ผู้ใช้");
        document.getElementById("role").focus();
        return false;
    }

    if (isLastAdmin && role !== "admin") {
        alert("ไม่สามารถเปลี่ยนสิทธิ์ Admin คนสุดท้ายได้");
        return false;
    }

    if (password !== "" && password.length < 6) {
        alert("รหัสผ่านใหม่ต้องมีอย่างน้อย 6 ตัวอักษร");
        document.getElementById("password").focus();
        return false;
    }

    if (password !== "" && password !== confirmPassword) {
        alert("รหัสผ่านใหม่และยืนยันรหัสผ่านไม่ตรงกัน");
        document.getElementById("confirm_password").focus();
        return false;
    }

    let message =
        "ยืนยันการแก้ไขผู้ใช้นี้ใช่หรือไม่?\n\n" +
        "ผู้ใช้เดิม: " + originalUsername + "\n" +
        "Username ใหม่: " + username + "\n" +
        "Role เดิม: " + originalRole + "\n" +
        "Role ใหม่: " + role + "\n";

    if (password !== "") {
        message += "\nมีการเปลี่ยนรหัสผ่านใหม่";
    } else {
        message += "\nไม่มีการเปลี่ยนรหัสผ่าน";
    }

    return confirm(message);
}

["username", "role", "status"].forEach(function(id) {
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
