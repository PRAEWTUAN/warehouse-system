<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

$keyword = trim($_GET['keyword'] ?? '');
$usernameFilter = trim($_GET['username'] ?? '');
$actionFilter = trim($_GET['action'] ?? '');
$startDate = trim($_GET['start_date'] ?? date('Y-m-d', strtotime('-30 days')));
$endDate = trim($_GET['end_date'] ?? date('Y-m-d'));
$limit = (int)($_GET['limit'] ?? 300);

if ($limit <= 0) {
    $limit = 300;
}

if ($limit > 1000) {
    $limit = 1000;
}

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

function thaiDateTime($value) {
    if (!$value || $value === '0000-00-00 00:00:00') {
        return '-';
    }

    $ts = strtotime($value);

    if (!$ts) {
        return '-';
    }

    return date('d/m/', $ts) . (date('Y', $ts) + 543) . date(' เวลา H:i:s น.', $ts);
}

function getActionClass($action) {
    $action = (string)$action;

    if (strpos($action, 'ขาย') !== false) {
        return 'action-sale';
    }

    if (strpos($action, 'รับ') !== false || strpos($action, 'เพิ่ม') !== false) {
        return 'action-in';
    }

    if (strpos($action, 'จ่าย') !== false || strpos($action, 'เบิก') !== false || strpos($action, 'ลบ') !== false) {
        return 'action-out';
    }

    if (strpos($action, 'ปรับ') !== false || strpos($action, 'แก้') !== false) {
        return 'action-adjust';
    }

    if (strpos($action, 'Backup') !== false || strpos($action, 'Restore') !== false || strpos($action, 'รีเซ็ต') !== false) {
        return 'action-admin';
    }

    return 'action-default';
}

function buildUrl($extra = []) {
    $params = array_merge($_GET, $extra);
    return 'activity_logs.php?' . http_build_query($params);
}

$hasLogsTable = true;
try {
    $pdo->query("SELECT 1 FROM activity_logs LIMIT 1");
} catch (Exception $e) {
    $hasLogsTable = false;
}

$logs = [];
$actions = [];
$usernames = [];
$summary = [
    'total' => 0,
    'sale' => 0,
    'stock' => 0,
    'adjust' => 0,
    'admin' => 0
];

$todayCount = 0;
$latestTime = '-';

if ($hasLogsTable) {
    $createdAtColumn = hasColumn($pdo, 'activity_logs', 'created_at') ? 'created_at' : null;
    $usernameColumn = hasColumn($pdo, 'activity_logs', 'username') ? 'username' : null;
    $actionColumn = hasColumn($pdo, 'activity_logs', 'action') ? 'action' : null;
    $detailColumn = hasColumn($pdo, 'activity_logs', 'detail') ? 'detail' : null;

    if ($actionColumn) {
        $actionRows = $pdo->query("
            SELECT DISTINCT action
            FROM activity_logs
            WHERE action IS NOT NULL
              AND action != ''
            ORDER BY action ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($actionRows as $row) {
            $actions[] = $row['action'];
        }
    }

    if ($usernameColumn) {
        $userRows = $pdo->query("
            SELECT DISTINCT username
            FROM activity_logs
            WHERE username IS NOT NULL
              AND username != ''
            ORDER BY username ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($userRows as $row) {
            $usernames[] = $row['username'];
        }
    }

    $selectParts = [
        hasColumn($pdo, 'activity_logs', 'id') ? "id" : "0 AS id",
        $usernameColumn ? "username" : "'-' AS username",
        $actionColumn ? "action" : "'-' AS action",
        $detailColumn ? "detail" : "'-' AS detail",
        $createdAtColumn ? "created_at" : "NULL AS created_at"
    ];

    $sql = "
        SELECT " . implode(", ", $selectParts) . "
        FROM activity_logs
        WHERE 1 = 1
    ";

    $params = [];

    if ($createdAtColumn) {
        if ($startDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            $sql .= " AND DATE(created_at) >= ? ";
            $params[] = $startDate;
        }

        if ($endDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            $sql .= " AND DATE(created_at) <= ? ";
            $params[] = $endDate;
        }
    }

    if ($usernameFilter !== '' && $usernameColumn) {
        $sql .= " AND username = ? ";
        $params[] = $usernameFilter;
    }

    if ($actionFilter !== '' && $actionColumn) {
        $sql .= " AND action = ? ";
        $params[] = $actionFilter;
    }

    if ($keyword !== '') {
        $keywordConditions = [];

        if ($usernameColumn) {
            $keywordConditions[] = "username LIKE ?";
        }

        if ($actionColumn) {
            $keywordConditions[] = "action LIKE ?";
        }

        if ($detailColumn) {
            $keywordConditions[] = "detail LIKE ?";
        }

        if (hasColumn($pdo, 'activity_logs', 'id')) {
            $keywordConditions[] = "id LIKE ?";
        }

        if (count($keywordConditions) > 0) {
            $sql .= " AND (" . implode(" OR ", $keywordConditions) . ") ";
            $search = "%{$keyword}%";

            foreach ($keywordConditions as $condition) {
                $params[] = $search;
            }
        }
    }

    $sql .= hasColumn($pdo, 'activity_logs', 'id')
        ? " ORDER BY id DESC "
        : (($createdAtColumn) ? " ORDER BY created_at DESC " : "");

    $sql .= " LIMIT {$limit} ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($logs as $log) {
        $summary['total']++;

        $action = (string)($log['action'] ?? '');

        if (strpos($action, 'ขาย') !== false) {
            $summary['sale']++;
        }

        if (
            strpos($action, 'รับ') !== false ||
            strpos($action, 'จ่าย') !== false ||
            strpos($action, 'เบิก') !== false ||
            strpos($action, 'LOT') !== false
        ) {
            $summary['stock']++;
        }

        if (strpos($action, 'ปรับ') !== false || strpos($action, 'แก้') !== false) {
            $summary['adjust']++;
        }

        if (
            strpos($action, 'Backup') !== false ||
            strpos($action, 'Restore') !== false ||
            strpos($action, 'รีเซ็ต') !== false ||
            strpos($action, 'ผู้ใช้') !== false
        ) {
            $summary['admin']++;
        }

        if (!empty($log['created_at']) && date('Y-m-d', strtotime($log['created_at'])) === date('Y-m-d')) {
            $todayCount++;
        }
    }

    if ($createdAtColumn) {
        $latestStmt = $pdo->query("
            SELECT created_at
            FROM activity_logs
            WHERE created_at IS NOT NULL
            ORDER BY created_at DESC
            LIMIT 1
        ");
        $latestTime = thaiDateTime($latestStmt->fetchColumn());
    }
}

$exportUrl = "export_activity_logs.php?keyword=" . urlencode($keyword)
    . "&username=" . urlencode($usernameFilter)
    . "&action=" . urlencode($actionFilter)
    . "&start_date=" . urlencode($startDate)
    . "&end_date=" . urlencode($endDate)
    . "&limit=" . urlencode((string)$limit);
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>ประวัติการใช้งาน</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background:#f3f4f6;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}

.page-wrap {
    max-width:1280px;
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

.card-box {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:16px;
    padding:16px;
    box-shadow:0 6px 18px rgba(15,23,42,.05);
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
    font-size:23px;
    font-weight:900;
    margin-top:4px;
}

.filter-grid {
    display:grid;
    grid-template-columns:1.4fr 145px 145px 170px 170px 120px;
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

.quick-filter {
    display:flex;
    gap:7px;
    flex-wrap:wrap;
    margin-top:10px;
}

.filter-pill {
    border:1px solid #e5e7eb;
    background:#f8fafc;
    color:#334155;
    padding:7px 10px;
    border-radius:999px;
    text-decoration:none;
    font-size:13px;
    font-weight:800;
}

.filter-pill:hover {
    background:#2563eb;
    border-color:#2563eb;
    color:white;
}

.table-scroll {
    width:100%;
    max-height:560px;
    overflow:auto;
    border:1px solid #e5e7eb;
    border-radius:14px;
}

.table-scroll table {
    width:100%;
    min-width:1080px;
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

.detail-cell {
    max-width:520px;
    white-space:normal !important;
    word-break:break-word;
    line-height:1.55;
}

.user-pill {
    display:inline-flex;
    align-items:center;
    gap:5px;
    background:#f1f5f9;
    color:#334155;
    border:1px solid #e2e8f0;
    padding:6px 10px;
    border-radius:999px;
    font-weight:900;
    font-size:13px;
}

.action-badge {
    display:inline-block;
    padding:7px 11px;
    border-radius:999px;
    font-weight:900;
    font-size:13px;
}

.action-sale {
    background:#dbeafe;
    color:#1d4ed8;
}

.action-in {
    background:#dcfce7;
    color:#166534;
}

.action-out {
    background:#fee2e2;
    color:#991b1b;
}

.action-adjust {
    background:#fef3c7;
    color:#92400e;
}

.action-admin {
    background:#f3e8ff;
    color:#6b21a8;
}

.action-default {
    background:#eef2ff;
    color:#3730a3;
}

.time-text {
    color:#475569;
    font-weight:700;
    white-space:nowrap;
}

.id-badge {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    background:#f8fafc;
    border:1px solid #e5e7eb;
    border-radius:999px;
    min-width:38px;
    padding:5px 8px;
    font-weight:900;
    color:#475569;
}

.empty-box {
    text-align:center;
    color:#64748b;
    padding:42px 14px;
    font-weight:800;
}

.alert-missing {
    background:#fff7ed;
    border:1px solid #fed7aa;
    color:#9a3412;
    border-radius:14px;
    padding:14px 16px;
    line-height:1.65;
}

@media(max-width:1200px) {
    .summary-grid {
        grid-template-columns:repeat(3, 1fr);
    }

    .filter-grid {
        grid-template-columns:1fr 1fr;
    }
}

@media(max-width:768px) {
    .page-header {
        display:block;
    }

    .summary-grid {
        grid-template-columns:1fr 1fr;
    }

    .filter-grid {
        grid-template-columns:1fr;
    }
}

@media print {
    .sidebar-col,
    .page-actions,
    .filter-card,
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
    .summary-card {
        box-shadow:none;
    }

    .table-scroll {
        max-height:none;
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
    <?php include 'sidebar.php'; ?>
</div>

<div class="col-md-10">
<div class="container page-wrap mt-4 mb-4">

<div class="breadcrumb-mini">
    <a href="index.php">ภาพรวมคลังสินค้า</a> / 
    ผู้ดูแลระบบ / 
    ประวัติการใช้งาน
</div>

<div class="page-header">
    <div>
        <h1 class="page-title">ประวัติการใช้งาน</h1>
        <div class="page-subtitle">
            ตรวจสอบย้อนหลังว่าใครทำอะไรในระบบ เช่น ขายสินค้า รับเข้า LOT ปรับสต๊อก แก้ไขข้อมูล หรือสำรองข้อมูล
        </div>
    </div>

    <div class="page-actions d-flex gap-2 flex-wrap">
        <?php if (file_exists("export_activity_logs.php")): ?>
            <a class="btn btn-success" href="<?= e($exportUrl) ?>">
                Export Excel
            </a>
        <?php endif; ?>

        <button class="btn btn-outline-secondary" onclick="window.print()">
            พิมพ์รายงาน
        </button>

        <a class="btn btn-secondary" href="index.php">
            กลับ Dashboard
        </a>
    </div>
</div>

<?php if (!$hasLogsTable): ?>

    <div class="alert-missing">
        <strong>ยังไม่พบตาราง activity_logs</strong><br>
        กรุณาตรวจสอบฐานข้อมูล หรือสร้างตารางประวัติการใช้งานก่อนใช้งานหน้านี้
    </div>

<?php else: ?>

<div class="summary-grid">
    <div class="summary-card">
        <div class="summary-label">รายการที่แสดง</div>
        <div class="summary-value"><?= number_format($summary['total'], 0) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">รายการวันนี้</div>
        <div class="summary-value"><?= number_format($todayCount, 0) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">ขายสินค้า</div>
        <div class="summary-value"><?= number_format($summary['sale'], 0) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">งานคลัง / LOT</div>
        <div class="summary-value"><?= number_format($summary['stock'], 0) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">แก้ไข / ปรับสต๊อก</div>
        <div class="summary-value"><?= number_format($summary['adjust'], 0) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">ล่าสุด</div>
        <div class="summary-value" style="font-size:13px;line-height:1.45;">
            <?= e($latestTime) ?>
        </div>
    </div>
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
                    placeholder="ค้นหา ID / ผู้ใช้ / การกระทำ / รายละเอียด"
                    value="<?= e($keyword) ?>">
            </div>

            <div>
                <label class="form-label">วันที่เริ่มต้น</label>
                <input type="date" name="start_date" class="form-control" value="<?= e($startDate) ?>">
            </div>

            <div>
                <label class="form-label">วันที่สิ้นสุด</label>
                <input type="date" name="end_date" class="form-control" value="<?= e($endDate) ?>">
            </div>

            <div>
                <label class="form-label">ผู้ใช้งาน</label>
                <select name="username" class="form-select">
                    <option value="">ทุกคน</option>
                    <?php foreach ($usernames as $username): ?>
                        <option value="<?= e($username) ?>" <?= $usernameFilter === $username ? 'selected' : '' ?>>
                            <?= e($username) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="form-label">การกระทำ</label>
                <select name="action" class="form-select">
                    <option value="">ทุกประเภท</option>
                    <?php foreach ($actions as $action): ?>
                        <option value="<?= e($action) ?>" <?= $actionFilter === $action ? 'selected' : '' ?>>
                            <?= e($action) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="form-label">จำนวนแสดง</label>
                <select name="limit" class="form-select">
                    <?php foreach ([100, 300, 500, 1000] as $limitOption): ?>
                        <option value="<?= $limitOption ?>" <?= $limit === $limitOption ? 'selected' : '' ?>>
                            <?= number_format($limitOption) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="d-flex gap-2 flex-wrap mt-3">
            <button class="btn btn-primary">
                ค้นหา
            </button>

            <a class="btn btn-outline-secondary" href="activity_logs.php">
                รีเซ็ต
            </a>
        </div>

    </form>

    <div class="quick-filter">
        <a class="filter-pill" href="<?= e(buildUrl(['start_date' => date('Y-m-d'), 'end_date' => date('Y-m-d')])) ?>">
            วันนี้
        </a>

        <a class="filter-pill" href="<?= e(buildUrl(['start_date' => date('Y-m-d', strtotime('-7 days')), 'end_date' => date('Y-m-d')])) ?>">
            7 วันล่าสุด
        </a>

        <a class="filter-pill" href="<?= e(buildUrl(['start_date' => date('Y-m-01'), 'end_date' => date('Y-m-d')])) ?>">
            เดือนนี้
        </a>

        <a class="filter-pill" href="<?= e(buildUrl(['keyword' => 'ขายสินค้า'])) ?>">
            ขายสินค้า
        </a>

        <a class="filter-pill" href="<?= e(buildUrl(['keyword' => 'ปรับ'])) ?>">
            ปรับสต๊อก
        </a>

        <a class="filter-pill" href="<?= e(buildUrl(['keyword' => 'LOT'])) ?>">
            LOT
        </a>
    </div>
</div>

<div class="card-box">

    <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
        <div>
            <h5 class="mb-1 fw-bold">รายการประวัติ</h5>
            <div class="text-muted small">
                แสดงสูงสุด <?= number_format($limit, 0) ?> รายการ ตามเงื่อนไขที่เลือก
            </div>
        </div>

        <div class="text-muted small no-print">
            ใช้สำหรับตรวจสอบย้อนหลัง ห้ามแก้ไขประวัติการใช้งาน
        </div>
    </div>

    <div class="table-scroll">
        <table class="table table-bordered table-hover align-middle">
            <thead>
                <tr>
                    <th width="70" class="text-center">ID</th>
                    <th width="150">ผู้ใช้</th>
                    <th width="190">การกระทำ</th>
                    <th>รายละเอียด</th>
                    <th width="210">เวลา</th>
                </tr>
            </thead>

            <tbody>
            <?php foreach($logs as $log): ?>
                <tr>
                    <td class="text-center">
                        <span class="id-badge"><?= e($log['id'] ?? '-') ?></span>
                    </td>

                    <td>
                        <span class="user-pill">
                            👤 <?= e(($log['username'] ?? '') !== '' ? $log['username'] : '-') ?>
                        </span>
                    </td>

                    <td>
                        <span class="action-badge <?= e(getActionClass($log['action'] ?? '')) ?>">
                            <?= e(($log['action'] ?? '') !== '' ? $log['action'] : '-') ?>
                        </span>
                    </td>

                    <td class="detail-cell">
                        <?= nl2br(e(($log['detail'] ?? '') !== '' ? $log['detail'] : '-')) ?>
                    </td>

                    <td class="time-text">
                        <?= e(thaiDateTime($log['created_at'] ?? '')) ?>
                    </td>
                </tr>
            <?php endforeach; ?>

            <?php if(count($logs) === 0): ?>
                <tr>
                    <td colspan="5">
                        <div class="empty-box">
                            ไม่พบประวัติการใช้งานตามเงื่อนไขที่เลือก
                        </div>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

</div>

<?php endif; ?>

</div>
</div>

</div>
</div>

</body>
</html>
