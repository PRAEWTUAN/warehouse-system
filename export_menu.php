<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'manager', 'sales', 'warehouse']);

date_default_timezone_set('Asia/Bangkok');

$role = $_SESSION['role'] ?? '';

$defaultDateFrom = date('Y-m-01');
$defaultDateTo = date('Y-m-d');

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function canExportType($role, $type) {
    $permissions = [
        'customers' => ['admin', 'manager', 'sales'],
        'products' => ['admin', 'manager', 'warehouse'],
        'product_lots' => ['admin', 'manager', 'warehouse'],
        'sales' => ['admin', 'manager', 'sales'],
        'sale_items' => ['admin', 'manager', 'sales'],
        'sales_daily' => ['admin', 'manager', 'sales'],
        'sales_monthly' => ['admin', 'manager', 'sales'],
        'profit' => ['admin', 'manager'],
        'customer_report' => ['admin', 'manager', 'sales'],
        'activity_logs' => ['admin']
    ];

    if (!isset($permissions[$type])) {
        return false;
    }

    return in_array($role, $permissions[$type], true);
}

$exportItems = [
    [
        'type' => 'customers',
        'title' => 'รายชื่อลูกค้า',
        'description' => 'รหัสลูกค้า ชื่อ เบอร์โทร ที่อยู่ จังหวัด อำเภอ ตำบล และรหัสไปรษณีย์',
        'group' => 'ข้อมูลหลัก',
        'icon' => '👥',
        'date_required' => false,
        'button' => 'Export ลูกค้า',
        'color' => 'primary'
    ],
    [
        'type' => 'products',
        'title' => 'รายการสินค้า',
        'description' => 'รหัสสินค้า ชื่อสินค้า หมวดหมู่ หน่วย ราคาขาย และจำนวนคงเหลือ',
        'group' => 'ข้อมูลหลัก',
        'icon' => '📦',
        'date_required' => false,
        'button' => 'Export สินค้า',
        'color' => 'primary'
    ],
    [
        'type' => 'product_lots',
        'title' => 'LOT สินค้า',
        'description' => 'เลข LOT ต้นทุน วันที่รับเข้า วันหมดอายุ จำนวนรับเข้า จำนวนคงเหลือ และมูลค่า LOT',
        'group' => 'ข้อมูลคลัง',
        'icon' => '🏷️',
        'date_required' => false,
        'button' => 'Export LOT',
        'color' => 'primary'
    ],
    [
        'type' => 'sales',
        'title' => 'รายการขายทั้งหมด',
        'description' => 'เลขบิล วันที่ขาย ลูกค้า ยอดขาย ต้นทุน LOT และกำไรจริงตามช่วงวันที่',
        'group' => 'การขาย',
        'icon' => '🧾',
        'date_required' => true,
        'button' => 'Export รายการขาย',
        'color' => 'success'
    ],
    [
        'type' => 'sale_items',
        'title' => 'รายละเอียดขายรายสินค้า',
        'description' => 'สินค้า LOT จำนวนขาย ต้นทุนต่อหน่วย ราคาขาย ยอดรวม และกำไรต่อรายการ',
        'group' => 'การขาย',
        'icon' => '🛒',
        'date_required' => true,
        'button' => 'Export รายละเอียดขาย',
        'color' => 'success'
    ],
    [
        'type' => 'sales_daily',
        'title' => 'รายงานขายรายวัน',
        'description' => 'สรุปยอดขาย ต้นทุน กำไร และจำนวนบิล แยกตามวัน',
        'group' => 'รายงาน',
        'icon' => '📅',
        'date_required' => true,
        'button' => 'Export รายวัน',
        'color' => 'success'
    ],
    [
        'type' => 'sales_monthly',
        'title' => 'รายงานขายรายเดือน',
        'description' => 'สรุปยอดขาย ต้นทุน กำไร และจำนวนบิล แยกตามเดือน',
        'group' => 'รายงาน',
        'icon' => '📊',
        'date_required' => true,
        'button' => 'Export รายเดือน',
        'color' => 'success'
    ],
    [
        'type' => 'profit',
        'title' => 'รายงานกำไร',
        'description' => 'ยอดขาย ต้นทุน LOT กำไรจริง อัตรากำไร และรายละเอียดตามบิล',
        'group' => 'รายงานผู้บริหาร',
        'icon' => '💰',
        'date_required' => true,
        'button' => 'Export กำไร',
        'color' => 'warning'
    ],
    [
        'type' => 'customer_report',
        'title' => 'รายงานลูกค้า',
        'description' => 'ลูกค้าซื้อสูงสุด จำนวนบิล ยอดซื้อรวม กำไร และซื้อล่าสุด',
        'group' => 'รายงานลูกค้า',
        'icon' => '📇',
        'date_required' => true,
        'button' => 'Export รายงานลูกค้า',
        'color' => 'info'
    ],
    [
        'type' => 'activity_logs',
        'title' => 'ประวัติการใช้งาน',
        'description' => 'ประวัติผู้ใช้ การกระทำ รายละเอียด และเวลาที่ทำรายการ',
        'group' => 'ผู้ดูแลระบบ',
        'icon' => '🧭',
        'date_required' => true,
        'button' => 'Export Logs',
        'color' => 'secondary'
    ]
];

$visibleItems = [];
foreach ($exportItems as $item) {
    if (canExportType($role, $item['type'])) {
        $visibleItems[] = $item;
    }
}

$exportExcelExists = file_exists('export_excel.php');
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<title>Export Excel | U.OK ERP</title>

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
    line-height:1.65;
}

.btn {
    border-radius:10px;
    font-weight:800;
}

.card-box,
.export-card,
.help-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:16px;
    box-shadow:0 6px 18px rgba(15,23,42,.05);
}

.card-box {
    padding:16px;
}

.help-card {
    padding:14px 16px;
    background:#eff6ff;
    border-color:#bfdbfe;
    color:#1e40af;
    line-height:1.65;
    margin-bottom:14px;
}

.filter-grid {
    display:grid;
    grid-template-columns:1fr 160px 160px auto auto;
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

.quick-row {
    display:flex;
    gap:7px;
    flex-wrap:wrap;
    margin-top:10px;
}

.quick-btn {
    border:1px solid #e5e7eb;
    background:#f8fafc;
    color:#334155;
    padding:7px 10px;
    border-radius:999px;
    text-decoration:none;
    font-size:13px;
    font-weight:800;
    cursor:pointer;
}

.quick-btn:hover {
    background:#2563eb;
    color:#ffffff;
    border-color:#2563eb;
}

.group-title {
    font-size:18px;
    font-weight:900;
    margin:22px 0 10px;
}

.export-grid {
    display:grid;
    grid-template-columns:repeat(3, 1fr);
    gap:12px;
}

.export-card {
    padding:16px;
    height:100%;
    display:flex;
    flex-direction:column;
}

.export-icon {
    width:42px;
    height:42px;
    border-radius:14px;
    display:flex;
    align-items:center;
    justify-content:center;
    background:#f1f5f9;
    font-size:22px;
    margin-bottom:10px;
}

.export-title {
    font-size:17px;
    font-weight:900;
    margin-bottom:5px;
}

.export-desc {
    color:#64748b;
    font-size:13px;
    line-height:1.55;
    flex:1;
}

.export-meta {
    display:flex;
    gap:6px;
    flex-wrap:wrap;
    margin:10px 0 12px;
}

.meta-pill {
    display:inline-flex;
    align-items:center;
    padding:5px 8px;
    border-radius:999px;
    background:#f8fafc;
    color:#475569;
    border:1px solid #e5e7eb;
    font-size:12px;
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

.disabled-note {
    background:#fee2e2;
    border:1px solid #fecaca;
    color:#991b1b;
    border-radius:14px;
    padding:13px 15px;
    line-height:1.6;
    margin-bottom:14px;
    font-size:14px;
}

@media(max-width:1150px) {
    .filter-grid,
    .export-grid {
        grid-template-columns:1fr 1fr;
    }
}

@media(max-width:768px) {
    .page-header {
        display:block;
    }

    .filter-grid,
    .export-grid {
        grid-template-columns:1fr;
    }
}

@media print {
    .col-md-2,
    .top-actions,
    .card-box,
    .btn,
    .quick-row {
        display:none !important;
    }

    body {
        background:white;
    }

    .col-md-10 {
        width:100% !important;
    }

    .export-card {
        box-shadow:none;
    }
}


/* ===== Compact Export Page: ใช้งานง่าย ไม่ต้องเลื่อนหลายหน้า ===== */
.page-wrap {
    max-width: 1180px !important;
}

.container.page-wrap {
    margin-top: 16px !important;
    margin-bottom: 16px !important;
}

.breadcrumb-mini {
    margin-bottom: 4px !important;
    font-size: 12px !important;
}

.page-header {
    align-items: center !important;
    margin-bottom: 8px !important;
}

.page-title {
    font-size: 26px !important;
    line-height: 1.1 !important;
}

.page-subtitle {
    font-size: 12.5px !important;
    line-height: 1.35 !important;
    margin-top: 3px !important;
}

.top-actions {
    flex-wrap: nowrap !important;
    gap: 6px !important;
    white-space: nowrap !important;
}

.top-actions .btn,
.btn {
    min-height: 31px !important;
    padding: 5px 10px !important;
    font-size: 12.5px !important;
    border-radius: 8px !important;
}

.help-card,
.warning-box,
.disabled-note {
    padding: 8px 11px !important;
    font-size: 12px !important;
    line-height: 1.35 !important;
    margin-bottom: 8px !important;
    border-radius: 10px !important;
}

.card-box {
    padding: 10px !important;
    margin-bottom: 10px !important;
    border-radius: 12px !important;
}

.filter-grid {
    grid-template-columns: 1.4fr 145px 145px auto auto !important;
    gap: 7px !important;
}

.form-label {
    font-size: 11.5px !important;
    margin-bottom: 3px !important;
}

.form-control,
.form-select {
    min-height: 32px !important;
    height: 32px !important;
    padding: 4px 8px !important;
    font-size: 12.5px !important;
    border-radius: 8px !important;
}

.quick-row {
    gap: 5px !important;
    margin-top: 7px !important;
}

.quick-btn {
    padding: 4px 9px !important;
    font-size: 11.5px !important;
}

.export-list-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin: 4px 0 8px;
}

.group-title {
    font-size: 16px !important;
    margin: 0 !important;
}

.export-count-badge {
    background: #eff6ff;
    color: #1d4ed8;
    border: 1px solid #bfdbfe;
    border-radius: 999px;
    padding: 5px 10px;
    font-size: 12px;
    font-weight: 900;
    white-space: nowrap;
}

.compact-export-grid {
    display: grid !important;
    grid-template-columns: repeat(4, minmax(0, 1fr)) !important;
    gap: 9px !important;
}

.compact-export-card {
    padding: 10px !important;
    border-radius: 12px !important;
    min-height: 132px !important;
    height: auto !important;
}

.export-card-top {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
}

.export-icon {
    width: 30px !important;
    height: 30px !important;
    min-width: 30px !important;
    border-radius: 10px !important;
    font-size: 16px !important;
    margin-bottom: 0 !important;
}

.export-title-wrap {
    min-width: 0;
}

.export-title {
    font-size: 14px !important;
    line-height: 1.2 !important;
    margin-bottom: 1px !important;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.export-group-mini {
    color: #64748b;
    font-size: 10.5px;
    font-weight: 800;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.export-desc {
    font-size: 11.5px !important;
    line-height: 1.3 !important;
    margin: 7px 0 0 !important;
    min-height: 31px;
    flex: 0 !important;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
}

.export-meta {
    margin: 7px 0 7px !important;
}

.meta-pill {
    font-size: 10.5px !important;
    padding: 3px 7px !important;
}

.export-now-btn {
    margin-top: auto !important;
    min-height: 29px !important;
    font-size: 12px !important;
    padding: 4px 8px !important;
}

@media (max-width: 1250px) {
    .compact-export-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
    }
}

@media (max-width: 950px) {
    .page-header {
        align-items: flex-start !important;
    }

    .top-actions {
        flex-wrap: wrap !important;
        justify-content: flex-start !important;
    }

    .filter-grid,
    .compact-export-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
    }
}

@media (max-width: 650px) {
    .filter-grid,
    .compact-export-grid {
        grid-template-columns: 1fr !important;
    }
}
</style>
</head>

<body>

<div class="container-fluid">
<div class="row">

<div class="col-md-2 p-0">
    <?php include "sidebar.php"; ?>
</div>

<div class="col-md-10">
<div class="container page-wrap mt-4 mb-4">

    <div class="breadcrumb-mini">
        <a href="index.php">ภาพรวมคลังสินค้า</a> / 
        Export Excel
    </div>

    <div class="page-header">
        <div>
            <h1 class="page-title">Export Excel</h1>
            <div class="page-subtitle">
                ดาวน์โหลดข้อมูลจากระบบเป็นไฟล์ Excel/CSV สำหรับตรวจสอบ ส่งต่อ หรือทำรายงานภายนอกระบบ
            </div>
        </div>

        <div class="top-actions d-flex gap-2 flex-wrap">
            <button class="btn btn-outline-secondary" onclick="window.print()">
                พิมพ์หน้านี้
            </button>

            <a class="btn btn-outline-secondary" href="index.php">
                กลับ Dashboard
            </a>
        </div>
    </div>

    <?php if (!$exportExcelExists): ?>
        <div class="disabled-note">
            <strong>ยังไม่พบไฟล์ export_excel.php</strong><br>
            หน้าเมนูนี้พร้อมใช้งานแล้ว แต่ปุ่ม Export จะทำงานได้เมื่อมีไฟล์ `export_excel.php`
        </div>
    <?php endif; ?>

    <div class="help-card">
        <strong>วิธีใช้งาน:</strong>
        เลือกช่วงวันที่สำหรับรายงานขาย/กำไร แล้วเลือกประเภทข้อมูลที่ต้องการ Export
        ส่วนข้อมูลหลัก เช่น ลูกค้า สินค้า LOT สามารถ Export ได้ทันที
    </div>

    <div class="warning-box">
        <strong>คำแนะนำ:</strong>
        ถ้าเปิดไฟล์ใน Excel แล้วภาษาไทยเพี้ยน ควรแก้ที่ไฟล์ `export_excel.php`
        ให้ส่งออกแบบ UTF-8 BOM หรือใช้รูปแบบ `.xlsx`
    </div>

    <div class="card-box mb-3">
        <form method="get" action="export_excel.php" id="exportForm">
            <div class="filter-grid">
                <div>
                    <label class="form-label">ประเภทข้อมูล</label>
                    <select name="type" id="exportType" class="form-select" required>
                        <option value="">เลือกข้อมูลที่ต้องการ Export</option>
                        <?php foreach ($visibleItems as $item): ?>
                            <option value="<?= e($item['type']) ?>">
                                <?= e($item['title']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="form-label">วันที่เริ่มต้น</label>
                    <input
                        type="date"
                        name="date_from"
                        id="dateFrom"
                        class="form-control"
                        value="<?= e($defaultDateFrom) ?>">
                </div>

                <div>
                    <label class="form-label">วันที่สิ้นสุด</label>
                    <input
                        type="date"
                        name="date_to"
                        id="dateTo"
                        class="form-control"
                        value="<?= e($defaultDateTo) ?>">
                </div>

                <button class="btn btn-success" <?= !$exportExcelExists ? 'disabled' : '' ?>>
                    Export ตามที่เลือก
                </button>

                <button type="button" class="btn btn-outline-secondary" onclick="resetDateRange()">
                    รีเซ็ตวันที่
                </button>
            </div>
        </form>

        <div class="quick-row">
            <button class="quick-btn" type="button" onclick="setToday()">วันนี้</button>
            <button class="quick-btn" type="button" onclick="setThisMonth()">เดือนนี้</button>
            <button class="quick-btn" type="button" onclick="setThisYear()">ปีนี้</button>
        </div>
    </div>

    <div class="export-list-head">
        <div>
            <h2 class="group-title mb-1">รายการ Export ทั้งหมด</h2>
            <div class="small text-muted">เลือกจากการ์ดด้านล่างได้ทันที ไม่ต้องเลื่อนแยกหลายหมวด</div>
        </div>
        <div class="export-count-badge">
            <?= number_format(count($visibleItems)) ?> รายการ
        </div>
    </div>

    <div class="export-grid compact-export-grid">
        <?php foreach ($visibleItems as $item): ?>
            <div class="export-card compact-export-card">
                <div class="export-card-top">
                    <div class="export-icon"><?= e($item['icon']) ?></div>

                    <div class="export-title-wrap">
                        <div class="export-title"><?= e($item['title']) ?></div>
                        <div class="export-group-mini"><?= e($item['group']) ?></div>
                    </div>
                </div>

                <div class="export-desc">
                    <?= e($item['description']) ?>
                </div>

                <div class="export-meta">
                    <span class="meta-pill">
                        <?= $item['date_required'] ? 'ใช้ช่วงวันที่' : 'Export ได้ทันที' ?>
                    </span>
                </div>

                <button
                    type="button"
                    class="btn btn-<?= e($item['color']) ?> w-100 export-now-btn"
                    onclick="quickExport('<?= e($item['type']) ?>', <?= $item['date_required'] ? 'true' : 'false' ?>)"
                    <?= !$exportExcelExists ? 'disabled' : '' ?>>
                    <?= e($item['button']) ?>
                </button>
            </div>
        <?php endforeach; ?>
    </div>

</div>
</div>

</div>
</div>

<script>
function pad(number) {
    return String(number).padStart(2, "0");
}

function formatDate(date) {
    return date.getFullYear() + "-" + pad(date.getMonth() + 1) + "-" + pad(date.getDate());
}

function setToday() {
    const now = new Date();
    document.getElementById("dateFrom").value = formatDate(now);
    document.getElementById("dateTo").value = formatDate(now);
}

function setThisMonth() {
    const now = new Date();
    const first = new Date(now.getFullYear(), now.getMonth(), 1);
    document.getElementById("dateFrom").value = formatDate(first);
    document.getElementById("dateTo").value = formatDate(now);
}

function setThisYear() {
    const now = new Date();
    const first = new Date(now.getFullYear(), 0, 1);
    document.getElementById("dateFrom").value = formatDate(first);
    document.getElementById("dateTo").value = formatDate(now);
}

function resetDateRange() {
    setThisMonth();
}

function quickExport(type, dateRequired) {
    const form = document.getElementById("exportForm");
    const typeSelect = document.getElementById("exportType");
    const dateFrom = document.getElementById("dateFrom");
    const dateTo = document.getElementById("dateTo");

    typeSelect.value = type;

    if (dateRequired && (dateFrom.value === "" || dateTo.value === "")) {
        alert("กรุณาเลือกวันที่เริ่มต้นและวันที่สิ้นสุด");
        return;
    }

    if (dateFrom.value !== "" && dateTo.value !== "" && dateFrom.value > dateTo.value) {
        alert("วันที่เริ่มต้นต้องไม่มากกว่าวันที่สิ้นสุด");
        return;
    }

    form.submit();
}
</script>

</body>
</html>
