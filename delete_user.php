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
$blocked = false;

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

function roleLabel($role) {
    $labels = [
        'admin' => 'ผู้ดูแลระบบ',
        'warehouse' => 'คลังสินค้า',
        'sales' => 'ฝ่ายขาย',
        'manager' => 'ผู้จัดการ',
        'viewer' => 'ดูข้อมูลอย่างเดียว'
    ];

    return $labels[$role] ?? strtoupper((string)$role);
}

function roleDescription($role) {
    $descriptions = [
        'admin' => 'ใช้งานได้ทุกเมนู รวมถึงจัดการผู้ใช้ Backup และ Restore',
        'warehouse' => 'รับเข้า LOT ปรับสต๊อก เบิกสินค้า และดูคลัง',
        'sales' => 'ขายสินค้า ออกบิล และจัดการลูกค้า',
        'manager' => 'ดู Dashboard และรายงาน',
        'viewer' => 'ดูข้อมูลอย่างเดียว ไม่แก้ไขข้อมูล'
    ];

    return $descriptions[$role] ?? '-';
}

function roleClass($role) {
    $classes = [
        'admin' => 'role-admin',
        'warehouse' => 'role-warehouse',
        'sales' => 'role-sales',
        'manager' => 'role-manager',
        'viewer' => 'role-viewer'
    ];

    return $classes[$role] ?? 'role-default';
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

if ($id <= 0) {
    header("Location: users.php");
    exit;
}

$hasStatus = hasColumn($pdo, "users", "status");
$hasCreatedAt = hasColumn($pdo, "users", "created_at");
$hasUpdatedAt = hasColumn($pdo, "users", "updated_at");

$selectParts = [
    "id",
    "username",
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
$isLastAdmin = (($user['role'] ?? '') === 'admin' && $adminCount <= 1);

if ($isCurrentUser) {
    $blocked = true;
    $error = "ไม่สามารถลบบัญชีที่กำลังใช้งานอยู่ได้";
} elseif ($isLastAdmin) {
    $blocked = true;
    $error = "ไม่สามารถลบ Admin คนสุดท้ายได้ เพราะระบบต้องมีผู้ดูแลอย่างน้อย 1 คน";
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (isset($_POST['cancel'])) {
        header("Location: users.php");
        exit;
    }

    if (!$blocked && isset($_POST['confirm_delete'])) {
        $confirmUsername = trim($_POST['confirm_username'] ?? '');

        if ($confirmUsername !== ($user['username'] ?? '')) {
            $error = "กรุณาพิมพ์ Username ให้ตรงกับผู้ใช้ที่ต้องการลบ";
        } else {
            try {
                $pdo->beginTransaction();

                $lockStmt = $pdo->prepare("
                    SELECT id, username, role
                    FROM users
                    WHERE id = ?
                    FOR UPDATE
                ");
                $lockStmt->execute([$id]);
                $lockedUser = $lockStmt->fetch(PDO::FETCH_ASSOC);

                if (!$lockedUser) {
                    throw new Exception("ไม่พบผู้ใช้นี้ในระบบ");
                }

                if ((int)$lockedUser['id'] === $currentUserId) {
                    throw new Exception("ไม่สามารถลบบัญชีที่กำลังใช้งานอยู่ได้");
                }

                if (($lockedUser['role'] ?? '') === 'admin') {
                    $adminCheckStmt = $pdo->query("
                        SELECT COUNT(*)
                        FROM users
                        WHERE role = 'admin'
                        FOR UPDATE
                    ");
                    $lockedAdminCount = (int)$adminCheckStmt->fetchColumn();

                    if ($lockedAdminCount <= 1) {
                        throw new Exception("ไม่สามารถลบ Admin คนสุดท้ายได้");
                    }
                }

                $deleteStmt = $pdo->prepare("
                    DELETE FROM users
                    WHERE id = ?
                    LIMIT 1
                ");
                $deleteStmt->execute([$id]);

                if (function_exists("saveLog")) {
                    saveLog(
                        $pdo,
                        "ลบผู้ใช้",
                        "ลบผู้ใช้ {$lockedUser['username']} สิทธิ์ {$lockedUser['role']}"
                    );
                }

                $pdo->commit();

                header("Location: users.php?user_deleted=1");
                exit;

            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $error = "ลบผู้ใช้ไม่สำเร็จ: " . $e->getMessage();
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<title>ลบผู้ใช้ | U.OK ERP</title>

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
    max-width:980px;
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
    background:linear-gradient(135deg,#991b1b,#dc2626);
    color:#ffffff;
    border-radius:18px;
    padding:22px;
    margin-bottom:14px;
    box-shadow:0 10px 26px rgba(220,38,38,.18);
}

.page-title {
    font-size:30px;
    font-weight:900;
    margin:0;
}

.page-subtitle {
    color:#fee2e2;
    margin-top:4px;
    font-size:14px;
}

.card-box {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:18px;
    padding:22px;
    box-shadow:0 6px 18px rgba(15,23,42,.05);
}

.warning-icon {
    font-size:44px;
    line-height:1;
    margin-bottom:8px;
}

.warning-title {
    font-size:24px;
    font-weight:900;
    margin-bottom:4px;
}

.warning-subtitle {
    color:#6b7280;
    line-height:1.6;
}

.alert {
    border-radius:14px;
}

.info-grid {
    display:grid;
    grid-template-columns:repeat(2,1fr);
    gap:10px;
    margin:16px 0;
}

.info-item {
    background:#f8fafc;
    border:1px solid #e5e7eb;
    border-radius:14px;
    padding:13px 14px;
}

.info-label {
    color:#64748b;
    font-size:12px;
    font-weight:800;
}

.info-value {
    font-size:16px;
    font-weight:900;
    margin-top:3px;
    word-break:break-word;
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

.confirm-box {
    background:#fff7ed;
    border:1px solid #fed7aa;
    color:#9a3412;
    border-radius:14px;
    padding:14px 16px;
    margin-top:16px;
    line-height:1.65;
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

.blocked-box {
    background:#fee2e2;
    border:1px solid #fecaca;
    color:#991b1b;
    border-radius:14px;
    padding:14px 16px;
    line-height:1.65;
}

@media(max-width:900px) {
    .main {
        padding:16px;
    }

    .info-grid {
        grid-template-columns:1fr;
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
        ลบผู้ใช้
    </div>

    <div class="page-header">
        <h1 class="page-title">ลบผู้ใช้</h1>
        <div class="page-subtitle">
            ตรวจสอบข้อมูลให้ถูกต้องก่อนยืนยันการลบผู้ใช้งาน
        </div>
    </div>

    <div class="card-box">

        <?php if ($error): ?>
            <div class="alert alert-danger">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <div class="warning-icon">⚠️</div>

        <div class="warning-title">
            ยืนยันการลบผู้ใช้งาน
        </div>

        <div class="warning-subtitle">
            เมื่อลบแล้ว ผู้ใช้นี้จะไม่สามารถเข้าสู่ระบบได้อีก และไม่สามารถกู้คืนจากหน้านี้ได้
        </div>

        <div class="info-grid">
            <div class="info-item">
                <div class="info-label">ID</div>
                <div class="info-value">#<?= e($user['id'] ?? '-') ?></div>
            </div>

            <div class="info-item">
                <div class="info-label">Username</div>
                <div class="info-value"><?= e($user['username'] ?? '-') ?></div>
            </div>

            <div class="info-item">
                <div class="info-label">Role</div>
                <div class="info-value">
                    <span class="role-badge <?= e(roleClass($user['role'] ?? '')) ?>">
                        <?= e(strtoupper($user['role'] ?? '-')) ?>
                    </span>
                    <div class="text-muted small mt-1">
                        <?= e(roleLabel($user['role'] ?? '')) ?> - <?= e(roleDescription($user['role'] ?? '')) ?>
                    </div>
                </div>
            </div>

            <div class="info-item">
                <div class="info-label">สถานะ / เวลา</div>
                <div class="info-value">
                    <?php if (($user['status'] ?? 'active') === 'active'): ?>
                        <span class="status-pill status-active">ใช้งาน</span>
                    <?php else: ?>
                        <span class="status-pill status-inactive"><?= e($user['status'] ?? 'ไม่ใช้งาน') ?></span>
                    <?php endif; ?>

                    <div class="text-muted small mt-2">
                        สร้างเมื่อ: <?= e(thaiDateTime($user['created_at'] ?? '')) ?><br>
                        แก้ไขล่าสุด: <?= e(thaiDateTime($user['updated_at'] ?? '')) ?>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($blocked): ?>

            <div class="blocked-box">
                <strong>ไม่สามารถลบผู้ใช้นี้ได้</strong><br>
                <?= e($error) ?>
            </div>

            <div class="actions">
                <a href="users.php" class="btn btn-secondary">
                    กลับหน้าจัดการผู้ใช้
                </a>
            </div>

        <?php else: ?>

            <div class="confirm-box">
                เพื่อป้องกันการลบผิด กรุณาพิมพ์ Username นี้ให้ตรงกันก่อนลบ:
                <strong><?= e($user['username'] ?? '-') ?></strong>
            </div>

            <form method="post" onsubmit="return confirmDeleteUser();">

                <div class="mt-3">
                    <label class="form-label">
                        พิมพ์ Username เพื่อยืนยัน
                    </label>
                    <input
                        type="text"
                        name="confirm_username"
                        id="confirm_username"
                        class="form-control"
                        placeholder="พิมพ์ <?= e($user['username'] ?? '') ?>"
                        autocomplete="off"
                        required>
                </div>

                <div class="actions">
                    <button type="submit" name="confirm_delete" class="btn btn-danger">
                        ยืนยันลบผู้ใช้
                    </button>

                    <button type="submit" name="cancel" class="btn btn-outline-secondary">
                        ยกเลิก
                    </button>

                    <a href="users.php" class="btn btn-secondary">
                        กลับหน้าจัดการผู้ใช้
                    </a>
                </div>

            </form>

        <?php endif; ?>

    </div>

</div>
</div>

</div>
</div>

<script>
function confirmDeleteUser() {
    const expected = <?= json_encode($user['username'] ?? '', JSON_UNESCAPED_UNICODE) ?>;
    const typed = document.getElementById("confirm_username").value.trim();

    if (typed !== expected) {
        alert("กรุณาพิมพ์ Username ให้ตรงกับผู้ใช้ที่ต้องการลบ");
        document.getElementById("confirm_username").focus();
        return false;
    }

    return confirm(
        "ยืนยันลบผู้ใช้นี้ใช่หรือไม่?\n\n" +
        "Username: " + expected + "\n\n" +
        "เมื่อลบแล้ว ผู้ใช้นี้จะไม่สามารถเข้าสู่ระบบได้อีก"
    );
}
</script>

</body>
</html>
