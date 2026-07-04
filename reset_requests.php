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
$success = "";

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function tableExists($pdo, $table) {
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$table]);
        return (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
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

function thDateTime($value) {
    if (!$value) {
        return "-";
    }

    $timestamp = strtotime($value);

    if (!$timestamp) {
        return "-";
    }

    $months = [
        1 => "ม.ค.", 2 => "ก.พ.", 3 => "มี.ค.", 4 => "เม.ย.",
        5 => "พ.ค.", 6 => "มิ.ย.", 7 => "ก.ค.", 8 => "ส.ค.",
        9 => "ก.ย.", 10 => "ต.ค.", 11 => "พ.ย.", 12 => "ธ.ค."
    ];

    $day = date("d", $timestamp);
    $month = $months[(int)date("m", $timestamp)];
    $year = (int)date("Y", $timestamp) + 543;
    $time = date("H:i", $timestamp);

    return "{$day} {$month} {$year} {$time}";
}

function updateResetRequestStatus($pdo, $requestId, $status, $adminId) {
    $sets = ["status = ?"];
    $params = [$status];

    if (hasColumn($pdo, "password_reset_requests", "handled_by")) {
        $sets[] = "handled_by = ?";
        $params[] = $adminId ?: null;
    }

    if (hasColumn($pdo, "password_reset_requests", "handled_at")) {
        $sets[] = "handled_at = NOW()";
    }

    $params[] = $requestId;

    $sql = "
        UPDATE password_reset_requests
        SET " . implode(", ", $sets) . "
        WHERE id = ?
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
}

$hasResetTable = tableExists($pdo, "password_reset_requests");
$hasUsersTable = tableExists($pdo, "users");

$adminId = $_SESSION['user_id'] ?? null;
$adminUsername = $_SESSION['username'] ?? 'admin';

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = $_POST['action'] ?? '';
    $requestId = (int)($_POST['request_id'] ?? 0);

    if (!$hasResetTable) {
        $error = "ยังไม่พบตาราง password_reset_requests";
    } elseif (!$hasUsersTable) {
        $error = "ยังไม่พบตาราง users";
    } elseif ($requestId <= 0) {
        $error = "ไม่พบรหัสคำขอ";
    } else {
        try {
            $stmt = $pdo->prepare("
                SELECT *
                FROM password_reset_requests
                WHERE id = ?
                LIMIT 1
            ");
            $stmt->execute([$requestId]);
            $request = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$request) {
                $error = "ไม่พบคำขอนี้ในระบบ";
            } elseif (($request['status'] ?? '') !== 'pending') {
                $error = "คำขอนี้ถูกดำเนินการแล้ว ไม่สามารถทำซ้ำได้";
            } else {
                $username = trim($request['username'] ?? '');

                $userStmt = $pdo->prepare("
                    SELECT *
                    FROM users
                    WHERE username = ?
                    LIMIT 1
                ");
                $userStmt->execute([$username]);
                $user = $userStmt->fetch(PDO::FETCH_ASSOC);

                if (!$user) {
                    $error = "ไม่พบผู้ใช้ {$username} ในตาราง users";
                } elseif ($action === "approve") {
                    $newPassword = trim($_POST['new_password'] ?? '');
                    $confirmPassword = trim($_POST['confirm_password'] ?? '');

                    if ($newPassword === "" || $confirmPassword === "") {
                        $error = "กรุณากรอกรหัสผ่านใหม่ และยืนยันรหัสผ่าน";
                    } elseif ($newPassword !== $confirmPassword) {
                        $error = "รหัสผ่านใหม่กับยืนยันรหัสผ่านไม่ตรงกัน";
                    } elseif (mb_strlen($newPassword) < 4) {
                        $error = "รหัสผ่านใหม่ควรมีอย่างน้อย 4 ตัวอักษร";
                    } else {
                        $pdo->beginTransaction();

                        /*
                            หมายเหตุ:
                            ระบบเดิมของโปรเจกต์นี้มักตรวจรหัสผ่านแบบตรง ๆ จากคอลัมน์ users.password
                            จึงอัปเดตเป็นข้อความธรรมดาเพื่อให้ login.php เดิมใช้งานต่อได้ทันที

                            ถ้าในอนาคตแก้ login.php ให้ใช้ password_verify()
                            ค่อยเปลี่ยนบรรทัดนี้เป็น:
                            $passwordToSave = password_hash($newPassword, PASSWORD_DEFAULT);
                        */
                        $passwordToSave = $newPassword;

                        $updateUser = $pdo->prepare("
                            UPDATE users
                            SET password = ?
                            WHERE username = ?
                        ");
                        $updateUser->execute([$passwordToSave, $username]);

                        updateResetRequestStatus($pdo, $requestId, "approved", $adminId);

                        $pdo->commit();

                        if (function_exists("saveLog")) {
                            saveLog(
                                $pdo,
                                "อนุมัติรีเซ็ตรหัสผ่าน",
                                "Admin {$adminUsername} อนุมัติรีเซ็ตรหัสผ่านให้ผู้ใช้ {$username}"
                            );
                        }

                        $success = "อนุมัติคำขอและตั้งรหัสผ่านใหม่ให้ {$username} เรียบร้อยแล้ว";
                    }
                } elseif ($action === "reject") {
                    $pdo->beginTransaction();

                    updateResetRequestStatus($pdo, $requestId, "rejected", $adminId);

                    $pdo->commit();

                    if (function_exists("saveLog")) {
                        saveLog(
                            $pdo,
                            "ปฏิเสธคำขอรีเซ็ตรหัสผ่าน",
                            "Admin {$adminUsername} ปฏิเสธคำขอรีเซ็ตรหัสผ่านของผู้ใช้ {$username}"
                        );
                    }

                    $success = "ปฏิเสธคำขอของ {$username} เรียบร้อยแล้ว";
                } else {
                    $error = "คำสั่งไม่ถูกต้อง";
                }
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = "ดำเนินการไม่สำเร็จ: " . $e->getMessage();
        }
    }
}

$statusFilter = $_GET['status'] ?? 'pending';
$allowStatus = ['all', 'pending', 'approved', 'rejected'];

if (!in_array($statusFilter, $allowStatus, true)) {
    $statusFilter = 'pending';
}

$requests = [];
$countAll = 0;
$countPending = 0;
$countApproved = 0;
$countRejected = 0;

if ($hasResetTable) {
    try {
        $countAll = (int)$pdo->query("SELECT COUNT(*) FROM password_reset_requests")->fetchColumn();
        $countPending = (int)$pdo->query("SELECT COUNT(*) FROM password_reset_requests WHERE status = 'pending'")->fetchColumn();
        $countApproved = (int)$pdo->query("SELECT COUNT(*) FROM password_reset_requests WHERE status = 'approved'")->fetchColumn();
        $countRejected = (int)$pdo->query("SELECT COUNT(*) FROM password_reset_requests WHERE status = 'rejected'")->fetchColumn();

        $orderColumn = hasColumn($pdo, "password_reset_requests", "created_at") ? "created_at" : "id";

        $sql = "
            SELECT *
            FROM password_reset_requests
        ";

        $params = [];

        if ($statusFilter !== 'all') {
            $sql .= " WHERE status = ? ";
            $params[] = $statusFilter;
        }

        $sql .= " ORDER BY {$orderColumn} DESC, id DESC ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $error = "โหลดคำขอไม่สำเร็จ: " . $e->getMessage();
    }
}

function statusBadge($status) {
    if ($status === 'pending') {
        return '<span class="badge badge-pending">รออนุมัติ</span>';
    }

    if ($status === 'approved') {
        return '<span class="badge badge-approved">อนุมัติแล้ว</span>';
    }

    if ($status === 'rejected') {
        return '<span class="badge badge-rejected">ปฏิเสธแล้ว</span>';
    }

    return '<span class="badge badge-muted">' . e($status) . '</span>';
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<title>คำขอรีเซ็ตรหัสผ่าน | U.OK ERP</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: #f3f4f6;
    color: #111827;
    font-family: "Segoe UI", Tahoma, sans-serif;
}

.layout {
    display: flex;
    min-height: 100vh;
}

.sidebar-wrap {
    width: 260px;
    flex-shrink: 0;
}

.main {
    flex: 1;
    padding: 28px;
    min-width: 0;
}

.page-header {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    align-items: flex-start;
    margin-bottom: 20px;
}

.page-title {
    font-size: 30px;
    font-weight: 900;
    margin: 0;
    color: #0f172a;
}

.page-subtitle {
    color: #64748b;
    margin-top: 6px;
    font-size: 14px;
}

.header-actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.btn-soft {
    border: 1px solid #dbe3ef;
    background: #ffffff;
    color: #334155;
    border-radius: 12px;
    padding: 10px 14px;
    text-decoration: none;
    font-weight: 800;
    font-size: 14px;
}

.btn-soft:hover {
    background: #f8fafc;
    color: #0f172a;
}

.stats-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 18px;
}

.stat-card {
    background: #ffffff;
    border: 1px solid #e5e7eb;
    border-radius: 18px;
    padding: 18px;
    box-shadow: 0 10px 24px rgba(15, 23, 42, .05);
}

.stat-label {
    color: #64748b;
    font-size: 13px;
    font-weight: 800;
}

.stat-value {
    font-size: 32px;
    line-height: 1;
    font-weight: 900;
    margin-top: 8px;
}

.filter-card,
.table-card {
    background: #ffffff;
    border-radius: 20px;
    border: 1px solid #e5e7eb;
    box-shadow: 0 10px 24px rgba(15, 23, 42, .05);
}

.filter-card {
    padding: 14px;
    margin-bottom: 18px;
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.filter-link {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 14px;
    border-radius: 12px;
    text-decoration: none;
    color: #334155;
    background: #f8fafc;
    border: 1px solid #e5e7eb;
    font-weight: 800;
    font-size: 14px;
}

.filter-link.active {
    color: #ffffff;
    background: #2563eb;
    border-color: #2563eb;
}

.table-card {
    overflow: hidden;
}

.table {
    margin: 0;
    vertical-align: middle;
}

.table th {
    background: #f8fafc;
    color: #334155;
    font-size: 13px;
    white-space: nowrap;
}

.table td {
    font-size: 14px;
}

.badge {
    border-radius: 999px;
    padding: 7px 10px;
    font-size: 12px;
    font-weight: 900;
}

.badge-pending {
    background: #fef3c7;
    color: #92400e;
}

.badge-approved {
    background: #dcfce7;
    color: #166534;
}

.badge-rejected {
    background: #fee2e2;
    color: #991b1b;
}

.badge-muted {
    background: #e5e7eb;
    color: #374151;
}

.note-box {
    max-width: 330px;
    white-space: pre-wrap;
    color: #475569;
    line-height: 1.55;
}

.action-form {
    min-width: 300px;
}

.password-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
    margin-bottom: 8px;
}

.form-control {
    border-radius: 12px;
    border-color: #d1d5db;
    font-size: 14px;
}

.btn-approve,
.btn-reject {
    border: none;
    border-radius: 12px;
    padding: 8px 12px;
    font-weight: 900;
    font-size: 13px;
}

.btn-approve {
    background: #16a34a;
    color: #ffffff;
}

.btn-approve:hover {
    background: #15803d;
}

.btn-reject {
    background: #ef4444;
    color: #ffffff;
}

.btn-reject:hover {
    background: #dc2626;
}

.action-buttons {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}

.empty-state {
    text-align: center;
    padding: 48px 20px;
    color: #64748b;
}

.empty-state strong {
    display: block;
    color: #0f172a;
    font-size: 20px;
    margin-bottom: 6px;
}

.sql-box {
    background: #0f172a;
    color: #dbeafe;
    border-radius: 14px;
    padding: 14px;
    font-size: 13px;
    overflow: auto;
}

.alert {
    border-radius: 14px;
    font-weight: 700;
}

@media (max-width: 1100px) {
    .stats-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .password-row {
        grid-template-columns: 1fr;
    }
}

@media (max-width: 800px) {
    .layout {
        display: block;
    }

    .sidebar-wrap {
        width: 100%;
    }

    .main {
        padding: 18px;
    }

    .page-header {
        display: block;
    }

    .header-actions {
        margin-top: 12px;
    }

    .stats-grid {
        grid-template-columns: 1fr;
    }
}
</style>
</head>

<body>

<div class="layout">

    <?php if (file_exists("sidebar.php")): ?>
        <div class="sidebar-wrap">
            <?php require "sidebar.php"; ?>
        </div>
    <?php endif; ?>

    <main class="main">

        <div class="page-header">
            <div>
                <h1 class="page-title">คำขอรีเซ็ตรหัสผ่าน</h1>
                <div class="page-subtitle">
                    สำหรับ Admin ตรวจสอบ อนุมัติ ปฏิเสธ และตั้งรหัสผ่านใหม่ให้ผู้ใช้
                </div>
            </div>

            <div class="header-actions">
                <a class="btn-soft" href="index.php">กลับ Dashboard</a>
                <a class="btn-soft" href="forgot_password.php" target="_blank">หน้าแจ้งลืมรหัส</a>
            </div>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success">
                <?= e($success) ?>
            </div>
        <?php endif; ?>

        <?php if (!$hasResetTable): ?>

            <div class="alert alert-warning">
                ยังไม่พบตาราง password_reset_requests กรุณาสร้างตารางนี้ในฐานข้อมูลก่อน
            </div>

            <div class="sql-box">
CREATE TABLE password_reset_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL,
    note TEXT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    handled_by INT NULL,
    handled_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
            </div>

        <?php else: ?>

            <section class="stats-grid">
                <div class="stat-card">
                    <div class="stat-label">คำขอทั้งหมด</div>
                    <div class="stat-value"><?= number_format($countAll) ?></div>
                </div>

                <div class="stat-card">
                    <div class="stat-label">รออนุมัติ</div>
                    <div class="stat-value"><?= number_format($countPending) ?></div>
                </div>

                <div class="stat-card">
                    <div class="stat-label">อนุมัติแล้ว</div>
                    <div class="stat-value"><?= number_format($countApproved) ?></div>
                </div>

                <div class="stat-card">
                    <div class="stat-label">ปฏิเสธแล้ว</div>
                    <div class="stat-value"><?= number_format($countRejected) ?></div>
                </div>
            </section>

            <section class="filter-card">
                <a class="filter-link <?= $statusFilter === 'pending' ? 'active' : '' ?>" href="reset_requests.php?status=pending">
                    รออนุมัติ <?= number_format($countPending) ?>
                </a>

                <a class="filter-link <?= $statusFilter === 'approved' ? 'active' : '' ?>" href="reset_requests.php?status=approved">
                    อนุมัติแล้ว <?= number_format($countApproved) ?>
                </a>

                <a class="filter-link <?= $statusFilter === 'rejected' ? 'active' : '' ?>" href="reset_requests.php?status=rejected">
                    ปฏิเสธแล้ว <?= number_format($countRejected) ?>
                </a>

                <a class="filter-link <?= $statusFilter === 'all' ? 'active' : '' ?>" href="reset_requests.php?status=all">
                    ทั้งหมด <?= number_format($countAll) ?>
                </a>
            </section>

            <section class="table-card">
                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead>
                            <tr>
                                <th style="width:70px;">#</th>
                                <th>Username</th>
                                <th>หมายเหตุ</th>
                                <th>สถานะ</th>
                                <th>วันที่ส่งคำขอ</th>
                                <th style="width:360px;">จัดการ</th>
                            </tr>
                        </thead>

                        <tbody>
                        <?php if (count($requests) === 0): ?>
                            <tr>
                                <td colspan="6">
                                    <div class="empty-state">
                                        <strong>ยังไม่มีคำขอในสถานะนี้</strong>
                                        เมื่อผู้ใช้ส่งคำขอจากหน้า “ลืมรหัสผ่าน” รายการจะแสดงที่นี่
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($requests as $row): ?>
                                <tr>
                                    <td><?= (int)$row['id'] ?></td>

                                    <td>
                                        <strong><?= e($row['username'] ?? '-') ?></strong>
                                    </td>

                                    <td>
                                        <div class="note-box">
                                            <?= e($row['note'] ?? '-') ?>
                                        </div>
                                    </td>

                                    <td>
                                        <?= statusBadge($row['status'] ?? '') ?>
                                    </td>

                                    <td>
                                        <?= thDateTime($row['created_at'] ?? null) ?>
                                    </td>

                                    <td>
                                        <?php if (($row['status'] ?? '') === 'pending'): ?>
                                            <form method="post" class="action-form" onsubmit="return confirmApprove(this);">
                                                <input type="hidden" name="request_id" value="<?= (int)$row['id'] ?>">
                                                <input type="hidden" name="action" value="approve">

                                                <div class="password-row">
                                                    <input
                                                        type="password"
                                                        name="new_password"
                                                        class="form-control"
                                                        placeholder="รหัสผ่านใหม่"
                                                        required>

                                                    <input
                                                        type="password"
                                                        name="confirm_password"
                                                        class="form-control"
                                                        placeholder="ยืนยันรหัสผ่าน"
                                                        required>
                                                </div>

                                                <div class="action-buttons">
                                                    <button class="btn-approve" type="submit">
                                                        อนุมัติ / ตั้งรหัสใหม่
                                                    </button>

                                                    <button
                                                        class="btn-reject"
                                                        type="submit"
                                                        name="action"
                                                        value="reject"
                                                        formnovalidate
                                                        onclick="return confirmReject('<?= e($row['username'] ?? '') ?>');">
                                                        ปฏิเสธ
                                                    </button>
                                                </div>
                                            </form>
                                        <?php else: ?>
                                            <span class="text-muted">ดำเนินการแล้ว</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

        <?php endif; ?>

    </main>

</div>

<script>
function confirmApprove(form) {
    const newPassword = form.querySelector('input[name="new_password"]').value.trim();
    const confirmPassword = form.querySelector('input[name="confirm_password"]').value.trim();

    if (newPassword === "" || confirmPassword === "") {
        alert("กรุณากรอกรหัสผ่านใหม่และยืนยันรหัสผ่าน");
        return false;
    }

    if (newPassword !== confirmPassword) {
        alert("รหัสผ่านใหม่กับยืนยันรหัสผ่านไม่ตรงกัน");
        return false;
    }

    if (newPassword.length < 4) {
        alert("รหัสผ่านใหม่ควรมีอย่างน้อย 4 ตัวอักษร");
        return false;
    }

    return confirm("ยืนยันอนุมัติคำขอ และตั้งรหัสผ่านใหม่ใช่หรือไม่?");
}

function confirmReject(username) {
    return confirm("ยืนยันปฏิเสธคำขอรีเซ็ตรหัสผ่านของ " + username + " ใช่หรือไม่?");
}
</script>

</body>
</html>
