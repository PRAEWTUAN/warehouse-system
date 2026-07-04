<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

$keyword = trim($_GET['keyword'] ?? '');
$roleFilter = trim($_GET['role'] ?? 'all');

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

    return $labels[$role] ?? strtoupper($role);
}

function roleDescription($role) {
    $descriptions = [
        'admin' => 'ใช้งานได้ทุกเมนู รวมถึงผู้ใช้ Backup และ Restore',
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

$hasCreatedAt = hasColumn($pdo, 'users', 'created_at');
$hasUpdatedAt = hasColumn($pdo, 'users', 'updated_at');
$hasStatus = hasColumn($pdo, 'users', 'status');

$selectParts = [
    'id',
    'username',
    'role'
];

if ($hasStatus) {
    $selectParts[] = 'status';
} else {
    $selectParts[] = "'active' AS status";
}

if ($hasCreatedAt) {
    $selectParts[] = 'created_at';
} else {
    $selectParts[] = "NULL AS created_at";
}

if ($hasUpdatedAt) {
    $selectParts[] = 'updated_at';
} else {
    $selectParts[] = "NULL AS updated_at";
}

$sql = "
    SELECT " . implode(", ", $selectParts) . "
    FROM users
    WHERE 1 = 1
";

$params = [];

if ($keyword !== '') {
    $sql .= "
        AND (
            id LIKE ?
            OR username LIKE ?
            OR role LIKE ?
        )
    ";

    $search = "%{$keyword}%";
    $params[] = $search;
    $params[] = $search;
    $params[] = $search;
}

$allowedRoleFilters = ['all', 'admin', 'warehouse', 'sales', 'manager', 'viewer'];
if (!in_array($roleFilter, $allowedRoleFilters, true)) {
    $roleFilter = 'all';
}

if ($roleFilter !== 'all') {
    $sql .= " AND role = ? ";
    $params[] = $roleFilter;
}

$sql .= "
    ORDER BY
        CASE role
            WHEN 'admin' THEN 1
            WHEN 'manager' THEN 2
            WHEN 'warehouse' THEN 3
            WHEN 'sales' THEN 4
            WHEN 'viewer' THEN 5
            ELSE 9
        END,
        id ASC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

$allUsersStmt = $pdo->query("SELECT id, username, role FROM users");
$allUsers = $allUsersStmt->fetchAll(PDO::FETCH_ASSOC);

$summary = [
    'total' => count($allUsers),
    'admin' => 0,
    'manager' => 0,
    'warehouse' => 0,
    'sales' => 0,
    'viewer' => 0,
    'other' => 0
];

foreach ($allUsers as $user) {
    $role = $user['role'] ?? '';

    if (isset($summary[$role])) {
        $summary[$role]++;
    } else {
        $summary['other']++;
    }
}

$totalUsers = count($users);
$adminCount = $summary['admin'];
$currentUserId = (int)($_SESSION['user_id'] ?? 0);

$addUserFile = file_exists('add_user.php') ? 'add_user.php' : '#';
$editUserFile = file_exists('edit_user.php') ? 'edit_user.php' : '#';
$deleteUserFile = file_exists('delete_user.php') ? 'delete_user.php' : '#';

$roleFilters = [
    'all' => 'ทั้งหมด',
    'admin' => 'Admin',
    'manager' => 'Manager',
    'warehouse' => 'Warehouse',
    'sales' => 'Sales',
    'viewer' => 'Viewer'
];

function buildRoleUrl($role, $keyword) {
    return 'users.php?role=' . urlencode($role) . '&keyword=' . urlencode($keyword);
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<title>จัดการผู้ใช้ | U.OK ERP</title>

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
    max-width:1260px;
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

.summary-grid {
    display:grid;
    grid-template-columns:repeat(6, 1fr);
    gap:10px;
    margin-bottom:14px;
}

.summary-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:16px;
    padding:14px;
    box-shadow:0 4px 14px rgba(15,23,42,.04);
}

.summary-label {
    color:#64748b;
    font-size:12px;
    font-weight:800;
}

.summary-value {
    font-size:24px;
    font-weight:900;
    margin-top:4px;
}

.card-box {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:16px;
    padding:16px;
    box-shadow:0 6px 18px rgba(15,23,42,.05);
}

.filter-grid {
    display:grid;
    grid-template-columns:1fr 180px auto auto;
    gap:8px;
    align-items:end;
}

.form-label {
    font-weight:800;
    font-size:13px;
    margin-bottom:5px;
}

.form-control,
.form-select {
    border-radius:10px;
    min-height:40px;
}

.role-filter-row {
    display:flex;
    gap:7px;
    flex-wrap:wrap;
    margin-top:10px;
}

.role-filter {
    border:1px solid #e5e7eb;
    background:#f8fafc;
    color:#334155;
    padding:7px 10px;
    border-radius:999px;
    text-decoration:none;
    font-size:13px;
    font-weight:800;
}

.role-filter.active,
.role-filter:hover {
    background:#2563eb;
    border-color:#2563eb;
    color:#ffffff;
}

.role-help-grid {
    display:grid;
    grid-template-columns:repeat(5, 1fr);
    gap:10px;
    margin-bottom:14px;
}

.role-help-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:14px;
    padding:12px;
}

.role-help-title {
    font-weight:900;
    margin-bottom:4px;
}

.role-help-desc {
    color:#64748b;
    font-size:12px;
    line-height:1.45;
}

.table-scroll {
    width:100%;
    overflow:auto;
    border:1px solid #e5e7eb;
    border-radius:14px;
}

.table-scroll table {
    width:100%;
    min-width:980px;
    margin-bottom:0;
    border-collapse:separate;
    border-spacing:0;
}

.table-scroll thead th {
    position:sticky;
    top:0;
    z-index:10;
    background:#111827 !important;
    color:#ffffff !important;
    white-space:nowrap;
    font-size:13px;
    vertical-align:middle;
}

.table-scroll th,
.table-scroll td {
    white-space:nowrap;
    vertical-align:middle;
}

.table-scroll tbody td {
    background:#ffffff;
}

.id-badge {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    min-width:36px;
    padding:5px 8px;
    background:#f8fafc;
    border:1px solid #e5e7eb;
    border-radius:999px;
    color:#475569;
    font-weight:900;
}

.username-main {
    font-weight:900;
}

.username-sub {
    color:#64748b;
    font-size:12px;
    margin-top:2px;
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

.action-group {
    display:flex;
    gap:5px;
    flex-wrap:nowrap;
}

.action-group .btn {
    padding:5px 9px;
    font-size:12px;
    line-height:1.2;
    white-space:nowrap;
}

.lock-text {
    color:#64748b;
    font-size:12px;
    font-weight:800;
}

.empty-box {
    text-align:center;
    color:#64748b;
    padding:40px 14px;
    font-weight:800;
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

@media(max-width:1200px) {
    .summary-grid {
        grid-template-columns:repeat(3, 1fr);
    }

    .role-help-grid {
        grid-template-columns:repeat(2, 1fr);
    }

    .filter-grid {
        grid-template-columns:1fr 1fr;
    }
}

@media(max-width:768px) {
    .main {
        padding:16px;
    }

    .page-header {
        display:block;
    }

    .summary-grid,
    .role-help-grid,
    .filter-grid {
        grid-template-columns:1fr;
    }
}

@media print {
    .sidebar-col,
    .page-actions,
    .filter-card,
    .warning-box,
    .no-print {
        display:none !important;
    }

    body {
        background:white;
    }

    .page-wrap {
        max-width:100%;
    }

    .col-md-10 {
        width:100%;
    }

    .card-box,
    .summary-card,
    .role-help-card {
        box-shadow:none;
    }

    .table-scroll {
        overflow:visible;
        border:none;
    }

    .table-scroll table {
        min-width:100%;
        font-size:11px;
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
        ผู้ดูแลระบบ / 
        จัดการผู้ใช้
    </div>

    <div class="page-header">
        <div>
            <h1 class="page-title">จัดการผู้ใช้</h1>
            <div class="page-subtitle">
                เพิ่ม แก้ไข และตรวจสอบสิทธิ์ผู้ใช้งานในระบบ U.OK ERP
            </div>
        </div>

        <div class="page-actions d-flex gap-2 flex-wrap">
            <?php if ($addUserFile !== '#'): ?>
                <a href="<?= e($addUserFile) ?>" class="btn btn-primary">
                    + เพิ่มผู้ใช้
                </a>
            <?php endif; ?>

            <button class="btn btn-outline-secondary" onclick="window.print()">
                พิมพ์รายชื่อ
            </button>
        </div>
    </div>

    <div class="warning-box">
        <strong>คำแนะนำ:</strong>
        ไม่ควรลบผู้ใช้ที่เป็น Admin คนสุดท้าย และระบบจะไม่แสดงปุ่มลบบัญชีที่กำลังใช้งานอยู่
        เพื่อป้องกัน Admin หลุดออกจากระบบโดยไม่ตั้งใจ
    </div>

    <div class="summary-grid">
        <div class="summary-card">
            <div class="summary-label">ผู้ใช้ทั้งหมด</div>
            <div class="summary-value"><?= number_format($summary['total'], 0) ?></div>
        </div>

        <div class="summary-card">
            <div class="summary-label">Admin</div>
            <div class="summary-value"><?= number_format($summary['admin'], 0) ?></div>
        </div>

        <div class="summary-card">
            <div class="summary-label">Manager</div>
            <div class="summary-value"><?= number_format($summary['manager'], 0) ?></div>
        </div>

        <div class="summary-card">
            <div class="summary-label">Warehouse</div>
            <div class="summary-value"><?= number_format($summary['warehouse'], 0) ?></div>
        </div>

        <div class="summary-card">
            <div class="summary-label">Sales</div>
            <div class="summary-value"><?= number_format($summary['sales'], 0) ?></div>
        </div>

        <div class="summary-card">
            <div class="summary-label">รายการที่แสดง</div>
            <div class="summary-value"><?= number_format($totalUsers, 0) ?></div>
        </div>
    </div>

    <div class="role-help-grid no-print">
        <?php foreach (['admin', 'manager', 'warehouse', 'sales', 'viewer'] as $role): ?>
            <div class="role-help-card">
                <div class="role-help-title">
                    <span class="role-badge <?= e(roleClass($role)) ?>">
                        <?= e(strtoupper($role)) ?>
                    </span>
                </div>
                <div class="role-help-desc">
                    <?= e(roleDescription($role)) ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card-box filter-card mb-3">
        <form method="get">
            <div class="filter-grid">
                <div>
                    <label class="form-label">ค้นหา</label>
                    <input
                        type="text"
                        name="keyword"
                        class="form-control"
                        placeholder="ค้นหา ID / Username / Role"
                        value="<?= e($keyword) ?>">
                </div>

                <div>
                    <label class="form-label">บทบาท</label>
                    <select name="role" class="form-select">
                        <?php foreach ($roleFilters as $roleKey => $roleText): ?>
                            <option value="<?= e($roleKey) ?>" <?= $roleFilter === $roleKey ? 'selected' : '' ?>>
                                <?= e($roleText) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <button class="btn btn-primary w-100">
                        ค้นหา
                    </button>
                </div>

                <div>
                    <a class="btn btn-outline-secondary w-100" href="users.php">
                        รีเซ็ต
                    </a>
                </div>
            </div>
        </form>

        <div class="role-filter-row">
            <?php foreach ($roleFilters as $roleKey => $roleText): ?>
                <a
                    class="role-filter <?= $roleFilter === $roleKey ? 'active' : '' ?>"
                    href="<?= e(buildRoleUrl($roleKey, $keyword)) ?>">
                    <?= e($roleText) ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card-box">

        <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
            <div>
                <h5 class="mb-1 fw-bold">รายชื่อผู้ใช้งาน</h5>
                <div class="text-muted small">
                    แสดง <?= number_format($totalUsers, 0) ?> รายการ
                </div>
            </div>

            <div class="text-muted small no-print">
                ปุ่มลบจะถูกซ่อนเมื่อเป็นบัญชีของตัวเอง หรือเป็น Admin คนสุดท้าย
            </div>
        </div>

        <div class="table-scroll">
            <table class="table table-bordered table-hover align-middle">
                <thead>
                    <tr>
                        <th width="75" class="text-center">ID</th>
                        <th>ผู้ใช้</th>
                        <th width="190">บทบาท</th>
                        <th>สิทธิ์โดยสรุป</th>
                        <th width="150">สถานะ</th>
                        <th width="170">สร้างเมื่อ</th>
                        <th width="145" class="no-print">จัดการ</th>
                    </tr>
                </thead>

                <tbody>
                <?php foreach ($users as $user): ?>
                    <?php
                        $userId = (int)($user['id'] ?? 0);
                        $username = $user['username'] ?? '-';
                        $role = $user['role'] ?? '-';
                        $status = $user['status'] ?? 'active';

                        $isCurrentUser = $userId === $currentUserId;
                        $isLastAdmin = $role === 'admin' && $adminCount <= 1;
                    ?>
                    <tr>
                        <td class="text-center">
                            <span class="id-badge"><?= e($userId) ?></span>
                        </td>

                        <td>
                            <div class="username-main"><?= e($username ?: '-') ?></div>

                            <?php if ($isCurrentUser): ?>
                                <div class="username-sub">บัญชีที่กำลังใช้งานอยู่</div>
                            <?php endif; ?>
                        </td>

                        <td>
                            <span class="role-badge <?= e(roleClass($role)) ?>">
                                <?= e(strtoupper($role)) ?>
                            </span>
                        </td>

                        <td>
                            <?= e(roleDescription($role)) ?>
                        </td>

                        <td>
                            <?php if ($status === 'active'): ?>
                                <span class="status-pill status-active">ใช้งาน</span>
                            <?php else: ?>
                                <span class="status-pill status-inactive"><?= e($status ?: 'ไม่ใช้งาน') ?></span>
                            <?php endif; ?>
                        </td>

                        <td>
                            <?= e(thaiDateTime($user['created_at'] ?? '')) ?>
                        </td>

                        <td class="no-print">
                            <div class="action-group">
                                <?php if ($editUserFile !== '#'): ?>
                                    <a
                                        class="btn btn-sm btn-warning"
                                        href="<?= e($editUserFile) ?>?id=<?= urlencode((string)$userId) ?>">
                                        แก้
                                    </a>
                                <?php endif; ?>

                                <?php if ($deleteUserFile !== '#' && !$isCurrentUser && !$isLastAdmin): ?>
                                    <a
                                        class="btn btn-sm btn-danger"
                                        href="<?= e($deleteUserFile) ?>?id=<?= urlencode((string)$userId) ?>"
                                        onclick="return confirmDeleteUser('<?= e(addslashes($username)) ?>', '<?= e(addslashes($role)) ?>');">
                                        ลบ
                                    </a>
                                <?php else: ?>
                                    <span class="lock-text">
                                        <?= $isCurrentUser ? 'บัญชีตัวเอง' : ($isLastAdmin ? 'Admin สุดท้าย' : '') ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>

                <?php if ($totalUsers === 0): ?>
                    <tr>
                        <td colspan="7">
                            <div class="empty-box">
                                ไม่พบผู้ใช้งานตามเงื่อนไขที่เลือก
                            </div>
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

    </div>

</div>
</div>

</div>
</div>

<script>
function confirmDeleteUser(username, role) {
    return confirm(
        "ต้องการลบผู้ใช้นี้ใช่ไหม?\n\n" +
        "Username: " + username + "\n" +
        "Role: " + role + "\n\n" +
        "คำเตือน: เมื่อลบแล้วผู้ใช้นี้จะเข้าใช้งานระบบไม่ได้"
    );
}
</script>

</body>
</html>
