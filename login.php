<?php
session_start();
require_once "db.php";

$error = "";

function e($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function hasColumn($pdo, $table, $column) {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM {$table}");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['Field'] === $column) {
                return true;
            }
        }
    } catch (Exception $e) {}
    return false;
}

function checkPassword($inputPassword, $storedPassword) {
    $inputPassword = (string)$inputPassword;
    $storedPassword = (string)$storedPassword;

    if ($storedPassword === '') {
        return false;
    }

    // รองรับรหัสแบบเดิม เช่น admin, 1234 ก่อน
    if (hash_equals($storedPassword, $inputPassword)) {
        return true;
    }

    // รองรับรหัสแบบ password_hash() เผื่อใช้ในอนาคต
    if (
        str_starts_with($storedPassword, '$2y$') ||
        str_starts_with($storedPassword, '$2a$') ||
        str_starts_with($storedPassword, '$argon2i$') ||
        str_starts_with($storedPassword, '$argon2id$')
    ) {
        return password_verify($inputPassword, $storedPassword);
    }

    return false;
}

if (isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

$hasStatus = hasColumn($pdo, "users", "status");

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = "กรุณากรอกชื่อผู้ใช้และรหัสผ่าน";
    } else {
        $stmt = $pdo->prepare("
            SELECT *
            FROM users
            WHERE username = ?
            ORDER BY id ASC
            LIMIT 1
        ");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            $error = "ไม่พบชื่อผู้ใช้นี้ในระบบ";
        } elseif ($hasStatus && isset($user['status']) && $user['status'] !== 'active') {
            $error = "บัญชีนี้ถูกปิดใช้งาน กรุณาติดต่อผู้ดูแลระบบ";
        } elseif (checkPassword($password, $user['password'] ?? '')) {
            session_regenerate_id(true);

            $_SESSION['user_id'] = $user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['role'] = $user['role'];

            if (file_exists("log_helper.php")) {
                require_once "log_helper.php";
                if (function_exists("saveLog")) {
                    saveLog($pdo, "เข้าสู่ระบบ", "ผู้ใช้ {$user['username']} เข้าสู่ระบบ");
                }
            }

            header("Location: index.php");
            exit;
        } else {
            $error = "รหัสผ่านไม่ถูกต้อง";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>เข้าสู่ระบบ | U.OK ERP</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{
    min-height:100vh;
    margin:0;
    display:flex;
    justify-content:center;
    align-items:center;
    background:linear-gradient(135deg,#0f172a,#1e293b,#334155);
    font-family:"Segoe UI",Tahoma,sans-serif;
    padding:20px;
}
.login-layout{
    width:100%;
    max-width:980px;
    display:grid;
    grid-template-columns:1fr 420px;
    gap:24px;
    align-items:center;
}
.brand-panel{color:white;padding:28px}
.brand-badge{
    display:inline-block;
    background:rgba(255,255,255,.12);
    border:1px solid rgba(255,255,255,.18);
    color:#dbeafe;
    padding:8px 12px;
    border-radius:999px;
    font-size:13px;
    font-weight:800;
    margin-bottom:16px;
}
.brand-title{
    font-size:46px;
    line-height:1.05;
    font-weight:900;
    margin-bottom:12px;
}
.brand-subtitle{
    color:#cbd5e1;
    font-size:16px;
    line-height:1.7;
    max-width:460px;
}
.feature-list{margin-top:22px;display:grid;gap:10px}
.feature-item{color:#e5e7eb;font-size:14px}
.feature-item span{
    display:inline-flex;
    width:24px;
    height:24px;
    align-items:center;
    justify-content:center;
    background:#2563eb;
    color:white;
    border-radius:999px;
    font-size:12px;
    font-weight:900;
    margin-right:8px;
}
.login-card{
    width:100%;
    background:white;
    border-radius:24px;
    padding:34px;
    box-shadow:0 28px 70px rgba(0,0,0,.28);
}
.logo{text-align:center;margin-bottom:22px}
.logo-img-wrap{
    width:92px;
    height:92px;
    border-radius:24px;
    background:#f8fafc;
    border:1px solid #e5e7eb;
    margin:0 auto 12px;
    display:flex;
    align-items:center;
    justify-content:center;
    overflow:hidden;
}
.logo img{width:76px;height:76px;object-fit:contain}
.logo-fallback{font-size:26px;font-weight:900;color:#2563eb}
.logo-title{font-size:28px;font-weight:900;color:#111827}
.logo-sub{color:#6b7280;font-size:14px;margin-top:3px}
.alert{border-radius:14px;font-weight:700;font-size:14px}
.form-label{font-weight:800;color:#374151;margin-bottom:6px}
.form-control{height:50px;border-radius:14px}
.form-control:focus{border-color:#2563eb;box-shadow:0 0 0 4px rgba(37,99,235,.12)}
.password-wrap{position:relative}
.password-wrap .form-control{padding-right:70px}
.password-toggle{
    position:absolute;
    right:8px;
    top:50%;
    transform:translateY(-50%);
    border:0;
    background:#f1f5f9;
    color:#334155;
    border-radius:10px;
    font-size:12px;
    font-weight:800;
    padding:6px 10px;
}
.btn-login{
    height:50px;
    border-radius:14px;
    font-weight:900;
    background:#2563eb;
    border-color:#2563eb;
}
.login-help{
    display:flex;
    justify-content:space-between;
    gap:10px;
    align-items:center;
    margin-top:14px;
    font-size:14px;
    flex-wrap:wrap;
}
.login-help a{color:#2563eb;text-decoration:none;font-weight:800}
.system-note{
    margin-top:16px;
    background:#f8fafc;
    border:1px solid #e5e7eb;
    color:#475569;
    border-radius:14px;
    padding:12px;
    font-size:13px;
    line-height:1.6;
}
.footer{text-align:center;margin-top:22px;color:#94a3b8;font-size:13px}
@media(max-width:900px){
    .login-layout{grid-template-columns:1fr;max-width:460px}
    .brand-panel{display:none}
    .login-card{padding:26px}
}
</style>
</head>
<body>

<div class="login-layout">
    <section class="brand-panel">
        <div class="brand-badge">U.OK ERP Warehouse</div>
        <div class="brand-title">ระบบคลังสินค้า<br>ใช้งานง่ายขึ้น</div>
        <div class="brand-subtitle">
            จัดการสินค้า LOT, รับเข้า, ขายสินค้า, Stock Card, รายงานกำไร และแจ้งเตือนวันหมดอายุในที่เดียว
        </div>
        <div class="feature-list">
            <div class="feature-item"><span>1</span>ตัดสต๊อกตาม LOT และ FIFO เพื่อลดความผิดพลาด</div>
            <div class="feature-item"><span>2</span>ตรวจสอบประวัติการใช้งานย้อนหลังได้</div>
            <div class="feature-item"><span>3</span>แยกสิทธิ์ผู้ใช้ Admin, Warehouse, Sales และ Manager</div>
        </div>
    </section>

    <main class="login-card">
        <div class="logo">
            <div class="logo-img-wrap">
                <?php if (file_exists("assets/logo_1.png")): ?>
                    <img src="assets/logo_1.png?v=2" alt="Logo">
                <?php else: ?>
                    <div class="logo-fallback">U.OK</div>
                <?php endif; ?>
            </div>
            <div class="logo-title">U.OK ERP</div>
            <div class="logo-sub">Warehouse Management System</div>
        </div>

        <?php if($error): ?>
            <div class="alert alert-danger"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" autocomplete="off">
            <div class="mb-3">
                <label class="form-label">Username</label>
                <input
                    type="text"
                    name="username"
                    class="form-control"
                    placeholder="กรอกชื่อผู้ใช้"
                    value="<?= e($_POST['username'] ?? '') ?>"
                    autocomplete="username"
                    autofocus
                    required>
            </div>

            <div class="mb-3">
                <label class="form-label">Password</label>
                <div class="password-wrap">
                    <input
                        type="password"
                        name="password"
                        id="password"
                        class="form-control"
                        placeholder="กรอกรหัสผ่าน"
                        autocomplete="current-password"
                        required>
                    <button type="button" class="password-toggle" onclick="togglePassword()">ดู</button>
                </div>
            </div>

            <button class="btn btn-primary w-100 btn-login">เข้าสู่ระบบ</button>

            <div class="login-help">
                <?php if (file_exists("forgot_password.php")): ?>
                    <a href="forgot_password.php">ลืมรหัสผ่าน?</a>
                <?php endif; ?>
                <span class="text-muted">สำหรับผู้ใช้ภายในบริษัท</span>
            </div>
        </form>

        <div class="system-note">
            หากเข้าสู่ระบบไม่ได้ ให้ตรวจสอบ Username/Password หรือส่งคำขอรีเซ็ตรหัสผ่านให้ Admin อนุมัติ
        </div>

        <div class="footer">© <?= date('Y') ?> U.OK ERP</div>
    </main>
</div>

<script>
function togglePassword() {
    const input = document.getElementById("password");
    if (input) {
        input.type = input.type === "password" ? "text" : "password";
    }
}
</script>

</body>
</html>
