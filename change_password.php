<?php
require_once "auth.php";
require_once "db.php";

if (file_exists("log_helper.php")) {
    require_once "log_helper.php";
}

date_default_timezone_set('Asia/Bangkok');

$user_id = (int)($_SESSION['user_id'] ?? 0);
$username = $_SESSION['username'] ?? '';

$error = "";
$success = "";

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

function verifyPassword($inputPassword, $storedPassword) {
    $storedPassword = (string)$storedPassword;

    if ($storedPassword === '') {
        return false;
    }

    /*
        รองรับทั้ง:
        1) password แบบข้อความธรรมดาของระบบเดิม
        2) password_hash() เผื่ออัปเกรดในอนาคต
    */
    if (password_get_info($storedPassword)['algo'] !== 0) {
        return password_verify($inputPassword, $storedPassword);
    }

    return hash_equals($storedPassword, $inputPassword);
}

if ($user_id <= 0) {
    header("Location: login.php");
    exit;
}

$userStmt = $pdo->prepare("
    SELECT *
    FROM users
    WHERE id = ?
    LIMIT 1
");
$userStmt->execute([$user_id]);
$currentUser = $userStmt->fetch(PDO::FETCH_ASSOC);

if (!$currentUser) {
    session_destroy();
    header("Location: login.php");
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $current_password = trim($_POST['current_password'] ?? '');
    $new_password = trim($_POST['new_password'] ?? '');
    $confirm_password = trim($_POST['confirm_password'] ?? '');

    if ($current_password === "" || $new_password === "" || $confirm_password === "") {
        $error = "กรุณากรอกรหัสผ่านให้ครบ";
    } elseif (!verifyPassword($current_password, $currentUser['password'] ?? '')) {
        $error = "รหัสผ่านเดิมไม่ถูกต้อง";
    } elseif (mb_strlen($new_password) < 6) {
        $error = "รหัสผ่านใหม่ต้องมีอย่างน้อย 6 ตัวอักษร";
    } elseif ($new_password !== $confirm_password) {
        $error = "รหัสผ่านใหม่และยืนยันรหัสผ่านไม่ตรงกัน";
    } elseif (verifyPassword($new_password, $currentUser['password'] ?? '')) {
        $error = "รหัสผ่านใหม่ต้องไม่ซ้ำกับรหัสผ่านเดิม";
    } else {
        try {
            /*
                เพื่อไม่ให้หน้า login.php เดิมพัง ยังคงบันทึกรหัสผ่านแบบเดิมเป็นข้อความธรรมดา
                ถ้าต้องการอัปเกรดเป็น password_hash() ให้แก้ add_user.php, edit_user.php และ login.php พร้อมกัน
            */
            $setParts = ["password = ?"];
            $params = [$new_password];

            if (hasColumn($pdo, "users", "updated_at")) {
                $setParts[] = "updated_at = NOW()";
            }

            $params[] = $user_id;

            $updateStmt = $pdo->prepare("
                UPDATE users
                SET " . implode(", ", $setParts) . "
                WHERE id = ?
            ");
            $updateStmt->execute($params);

            if (function_exists("saveLog")) {
                saveLog($pdo, "เปลี่ยนรหัสผ่าน", "ผู้ใช้ {$username} เปลี่ยนรหัสผ่านของตนเอง");
            }

            $success = "เปลี่ยนรหัสผ่านสำเร็จ กรุณาใช้รหัสผ่านใหม่ในการเข้าสู่ระบบครั้งถัดไป";

            $_POST = [];

        } catch (Exception $e) {
            $error = "เปลี่ยนรหัสผ่านไม่สำเร็จ: " . $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>เปลี่ยนรหัสผ่าน | U.OK ERP</title>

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
    max-width:920px;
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
.help-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:16px;
    box-shadow:0 6px 18px rgba(15,23,42,.05);
}

.form-card {
    padding:20px;
}

.help-card {
    padding:16px;
    position:sticky;
    top:16px;
}

.user-banner {
    background:linear-gradient(135deg,#0f172a,#1e293b);
    color:#ffffff;
    border-radius:16px;
    padding:16px 18px;
    margin-bottom:14px;
    display:flex;
    justify-content:space-between;
    gap:12px;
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

.role-pill {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    padding:7px 11px;
    border-radius:999px;
    background:#eef2ff;
    color:#3730a3;
    font-size:13px;
    font-weight:900;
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

.form-control {
    border-radius:10px;
    min-height:42px;
}

.form-control:focus {
    border-color:#2563eb;
    box-shadow:0 0 0 3px rgba(37,99,235,.12);
}

.password-wrap {
    position:relative;
}

.password-wrap .form-control {
    padding-right:70px;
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

.actions {
    display:flex;
    gap:8px;
    flex-wrap:wrap;
    margin-top:16px;
}

.rule-list {
    display:grid;
    gap:9px;
}

.rule-item {
    background:#f8fafc;
    border:1px solid #e5e7eb;
    border-radius:12px;
    padding:10px 12px;
    color:#475569;
    font-size:13px;
    line-height:1.5;
}

.rule-item strong {
    color:#111827;
}

.strength-box {
    margin-top:8px;
    font-size:13px;
    font-weight:800;
}

.strength-weak {
    color:#dc2626;
}

.strength-normal {
    color:#d97706;
}

.strength-good {
    color:#15803d;
}

@media(max-width:900px) {
    .main {
        padding:16px;
    }

    .page-header,
    .user-banner {
        display:block;
    }

    .help-card {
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

<div class="col-md-10 main">
<div class="page-wrap">

    <div class="breadcrumb-mini">
        <a href="index.php">ภาพรวมคลังสินค้า</a> / 
        เปลี่ยนรหัสผ่าน
    </div>

    <div class="page-header">
        <div>
            <h1 class="page-title">เปลี่ยนรหัสผ่าน</h1>
            <div class="page-subtitle">
                เพื่อความปลอดภัย กรุณากรอกรหัสผ่านเดิมก่อนเปลี่ยนรหัสผ่านใหม่
            </div>
        </div>

        <div>
            <a class="btn btn-outline-secondary" href="index.php">
                กลับ Dashboard
            </a>
        </div>
    </div>

    <div class="user-banner">
        <div>
            <small>ผู้ใช้ที่กำลังเปลี่ยนรหัสผ่าน</small>
            <h2><?= e($username ?: ($currentUser['username'] ?? '-')) ?></h2>
        </div>

        <div>
            <small>สิทธิ์</small><br>
            <span class="role-pill"><?= e(strtoupper($currentUser['role'] ?? '-')) ?></span>
        </div>
    </div>

    <?php if($error): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <?php if($success): ?>
        <div class="alert alert-success">
            <?= e($success) ?>
        </div>
    <?php endif; ?>

    <div class="row g-3">

        <div class="col-lg-7">
            <div class="form-card">

                <form method="post" id="changePasswordForm" onsubmit="return confirmChangePassword();">

                    <div class="section-title">ข้อมูลรหัสผ่าน</div>

                    <div class="mb-3">
                        <label class="form-label">
                            รหัสผ่านเดิม <span class="required-mark">*</span>
                        </label>

                        <div class="password-wrap">
                            <input
                                class="form-control"
                                type="password"
                                name="current_password"
                                id="currentPassword"
                                autocomplete="current-password"
                                required>

                            <button type="button" class="password-toggle" onclick="togglePassword('currentPassword')">
                                ดู
                            </button>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">
                            รหัสผ่านใหม่ <span class="required-mark">*</span>
                        </label>

                        <div class="password-wrap">
                            <input
                                class="form-control"
                                type="password"
                                name="new_password"
                                id="newPassword"
                                autocomplete="new-password"
                                required
                                oninput="checkStrength()">

                            <button type="button" class="password-toggle" onclick="togglePassword('newPassword')">
                                ดู
                            </button>
                        </div>

                        <div class="help">
                            ต้องมีอย่างน้อย 6 ตัวอักษร และต้องไม่ซ้ำกับรหัสผ่านเดิม
                        </div>

                        <div id="strengthText" class="strength-box"></div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">
                            ยืนยันรหัสผ่านใหม่ <span class="required-mark">*</span>
                        </label>

                        <div class="password-wrap">
                            <input
                                class="form-control"
                                type="password"
                                name="confirm_password"
                                id="confirmPassword"
                                autocomplete="new-password"
                                required>

                            <button type="button" class="password-toggle" onclick="togglePassword('confirmPassword')">
                                ดู
                            </button>
                        </div>
                    </div>

                    <div class="actions">
                        <button class="btn btn-primary">
                            บันทึกรหัสผ่าน
                        </button>

                        <a class="btn btn-outline-secondary" href="index.php">
                            ยกเลิก
                        </a>
                    </div>

                </form>

            </div>
        </div>

        <div class="col-lg-5">
            <div class="help-card">
                <div class="section-title">คำแนะนำรหัสผ่าน</div>

                <div class="rule-list">
                    <div class="rule-item">
                        <strong>1. อย่าใช้รหัสผ่านสั้นเกินไป</strong><br>
                        ระบบกำหนดขั้นต่ำ 6 ตัวอักษร
                    </div>

                    <div class="rule-item">
                        <strong>2. ควรใช้ตัวอักษรและตัวเลขร่วมกัน</strong><br>
                        เช่น uok2026 หรือ warehouse01
                    </div>

                    <div class="rule-item">
                        <strong>3. อย่าแชร์รหัสผ่านให้ผู้อื่น</strong><br>
                        เพราะระบบมี Activity Log ตรวจสอบการใช้งานย้อนหลัง
                    </div>

                    <div class="rule-item">
                        <strong>4. หากลืมรหัสผ่าน</strong><br>
                        ให้ส่งคำขอรีเซ็ตรหัสผ่านให้ Admin อนุมัติ
                    </div>
                </div>

                <div class="alert alert-info mt-3 mb-0">
                    ระบบยังใช้รูปแบบรหัสผ่านเดิมเพื่อไม่ให้ Login พัง
                    ถ้าต้องการเข้ารหัส Password ต้องแก้ `login.php`, `add_user.php`, `edit_user.php` พร้อมกัน
                </div>
            </div>
        </div>

    </div>

</div>
</div>

</div>
</div>

<script>
function togglePassword(id) {
    const input = document.getElementById(id);

    if (!input) {
        return;
    }

    input.type = input.type === "password" ? "text" : "password";
}

function checkStrength() {
    const password = document.getElementById("newPassword").value;
    const strengthText = document.getElementById("strengthText");

    if (!strengthText) {
        return;
    }

    if (password.length === 0) {
        strengthText.innerText = "";
        strengthText.className = "strength-box";
        return;
    }

    let score = 0;

    if (password.length >= 6) score++;
    if (password.length >= 10) score++;
    if (/[0-9]/.test(password)) score++;
    if (/[a-zA-Z]/.test(password)) score++;
    if (/[^a-zA-Z0-9]/.test(password)) score++;

    if (score <= 2) {
        strengthText.innerText = "ความปลอดภัยรหัสผ่าน: ต่ำ";
        strengthText.className = "strength-box strength-weak";
    } else if (score <= 4) {
        strengthText.innerText = "ความปลอดภัยรหัสผ่าน: ปานกลาง";
        strengthText.className = "strength-box strength-normal";
    } else {
        strengthText.innerText = "ความปลอดภัยรหัสผ่าน: ดี";
        strengthText.className = "strength-box strength-good";
    }
}

function confirmChangePassword() {
    const currentPassword = document.getElementById("currentPassword").value.trim();
    const newPassword = document.getElementById("newPassword").value.trim();
    const confirmPassword = document.getElementById("confirmPassword").value.trim();

    if (currentPassword === "") {
        alert("กรุณากรอกรหัสผ่านเดิม");
        document.getElementById("currentPassword").focus();
        return false;
    }

    if (newPassword.length < 6) {
        alert("รหัสผ่านใหม่ต้องมีอย่างน้อย 6 ตัวอักษร");
        document.getElementById("newPassword").focus();
        return false;
    }

    if (newPassword !== confirmPassword) {
        alert("รหัสผ่านใหม่และยืนยันรหัสผ่านไม่ตรงกัน");
        document.getElementById("confirmPassword").focus();
        return false;
    }

    return confirm(
        "ยืนยันการเปลี่ยนรหัสผ่านใช่หรือไม่?\n\n" +
        "หลังจากบันทึก กรุณาใช้รหัสผ่านใหม่ในการเข้าสู่ระบบครั้งถัดไป"
    );
}
</script>

</body>
</html>
