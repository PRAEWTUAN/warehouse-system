<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse']);

require_once "db.php";
if (file_exists("log_helper.php")) {
    require_once "log_helper.php";
}

date_default_timezone_set('Asia/Bangkok');

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function thaiDate($date) {
    if (!$date || $date === '0000-00-00') {
        return '-';
    }

    $timestamp = strtotime($date);
    if (!$timestamp) {
        return '-';
    }

    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543);
}

function tableColumnExists(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
        $stmt->execute([$column]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return false;
    }
}

function normalDateValue($value) {
    return ($value === '' || $value === null || $value === '0000-00-00') ? null : $value;
}

function normCode($value) {
    $value = trim((string)$value);
    $value = preg_replace('/\s+/', '', $value);
    return strtoupper($value);
}

function validCode($value, int $min = 3, int $max = 100): bool {
    $value = normCode($value);
    return (bool)preg_match('/^[A-Z0-9._-]{' . $min . ',' . $max . '}$/', $value);
}

function buildUpdateSql(string $table, array $data, string $where): array {
    $sets = [];
    foreach (array_keys($data) as $col) {
        $sets[] = "`{$col}` = ?";
    }

    $sql = "UPDATE `{$table}` SET " . implode(", ", $sets) . " {$where}";
    return [$sql, array_values($data)];
}

$id = (int)($_GET['id'] ?? 0);
$error = "";

if ($id <= 0) {
    header("Location: lots.php");
    exit;
}

$hasLotBarcodeColumn = tableColumnExists($pdo, 'product_lots', 'lot_barcode');
$hasSalePriceColumn = tableColumnExists($pdo, 'product_lots', 'sale_price');
$hasLotNoteColumn = tableColumnExists($pdo, 'product_lots', 'note');
$hasProductStatusColumn = tableColumnExists($pdo, 'products', 'status');

$productStatusSql = $hasProductStatusColumn ? "AND p.status = 'active'" : "";

$stmt = $pdo->prepare("
    SELECT
        pl.*,
        p.name AS product_name,
        p.code AS product_code
    FROM product_lots pl
    JOIN products p ON pl.product_id = p.id
    WHERE pl.id = ?
    {$productStatusSql}
    LIMIT 1
");
$stmt->execute([$id]);
$lot = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$lot) {
    header("Location: lots.php");
    exit;
}

/*
    ถ้า LOT เก่ายังไม่มี lot_barcode ให้ตั้งค่าเริ่มต้นจาก lot_no ก่อน
    ถ้า lot_no ใช้ทำบาร์โค้ดไม่ได้ ให้ใช้รหัสสินค้า + id ชั่วคราว
    หลังจากนั้นผู้ใช้สามารถแก้เป็น UOK69015001 ได้ในฟอร์มนี้
*/
if ($hasLotBarcodeColumn && trim((string)($lot['lot_barcode'] ?? '')) === '') {
    $candidate = normCode($lot['lot_no'] ?? '');
    if (!validCode($candidate)) {
        $candidate = normCode($lot['product_code']) . str_pad((string)$lot['id'], 2, '0', STR_PAD_LEFT);
    }

    $updateBarcode = $pdo->prepare("UPDATE product_lots SET lot_barcode = ? WHERE id = ?");
    $updateBarcode->execute([$candidate, $lot['id']]);
    $lot['lot_barcode'] = $candidate;
}

$soldQty = max(0, (int)$lot['qty'] - (int)$lot['remain_qty']);
$costPrice = (float)($lot['cost_price'] ?? 0);
$salePrice = $hasSalePriceColumn ? (float)($lot['sale_price'] ?? 0) : 0;
$stockValue = (int)$lot['remain_qty'] * $costPrice;
$saleValue = (int)$lot['remain_qty'] * $salePrice;

$statusText = "พร้อมขาย";
$statusClass = "status-good";

if ((int)$lot['remain_qty'] <= 0) {
    $statusText = "หมด LOT";
    $statusClass = "status-danger";
} elseif (!empty($lot['expiry_date'])) {
    $today = date('Y-m-d');
    $warningDate = date('Y-m-d', strtotime('+6 months'));

    if ($lot['expiry_date'] < $today) {
        $statusText = "หมดอายุ";
        $statusClass = "status-danger";
    } elseif ($lot['expiry_date'] <= $warningDate) {
        $statusText = "ใกล้หมดอายุ";
        $statusClass = "status-warning";
    }
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $lot_no = normCode($_POST['lot_no'] ?? '');
    $lot_barcode = $hasLotBarcodeColumn ? normCode($_POST['lot_barcode'] ?? '') : '';
    $cost_price_raw = trim($_POST['cost_price'] ?? '');
    $sale_price_raw = trim($_POST['sale_price'] ?? '');
    $received_date = trim($_POST['received_date'] ?? '');
    $expiry_date = normalDateValue(trim($_POST['expiry_date'] ?? ''));
    $note = trim($_POST['note'] ?? '');

    if ($hasLotBarcodeColumn && $lot_barcode === '') {
        $lot_barcode = $lot_no;
    }

    if ($lot_no === "") {
        $error = "กรุณากรอกรหัส LOT เช่น UOK69015001";
    } elseif (!validCode($lot_no, 3, 100)) {
        $error = "รหัส LOT ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-100 ตัว และใช้ได้เฉพาะ . _ - เช่น UOK69015001";
    } elseif ($hasLotBarcodeColumn && !validCode($lot_barcode, 3, 100)) {
        $error = "บาร์โค้ด LOT ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-100 ตัว และใช้ได้เฉพาะ . _ -";
    } elseif ($cost_price_raw === '' || !is_numeric($cost_price_raw) || (float)$cost_price_raw < 0) {
        $error = "ต้นทุนต่อชิ้นต้องเป็นตัวเลข และห้ามติดลบ";
    } elseif ($hasSalePriceColumn && ($sale_price_raw === '' || !is_numeric($sale_price_raw) || (float)$sale_price_raw <= 0)) {
        $error = "ราคาขายต่อชิ้นต้องเป็นตัวเลข และมากกว่า 0";
    } elseif ($received_date === "") {
        $error = "กรุณาเลือกวันที่รับเข้า";
    } elseif ($expiry_date && $expiry_date < $received_date) {
        $error = "วันหมดอายุต้องไม่น้อยกว่าวันรับเข้า";
    }

    if ($error === "") {
        $checkStmt = $pdo->prepare("
            SELECT id
            FROM product_lots
            WHERE product_id = ?
              AND lot_no = ?
              AND id <> ?
            LIMIT 1
        ");
        $checkStmt->execute([(int)$lot['product_id'], $lot_no, $id]);

        if ($checkStmt->fetch(PDO::FETCH_ASSOC)) {
            $error = "รหัส LOT นี้มีอยู่แล้วในสินค้านี้ กรุณาใช้รหัสอื่น";
        }
    }

    if ($error === "" && $hasLotBarcodeColumn) {
        $checkBarcodeStmt = $pdo->prepare("
            SELECT id
            FROM product_lots
            WHERE lot_barcode = ?
              AND id <> ?
            LIMIT 1
        ");
        $checkBarcodeStmt->execute([$lot_barcode, $id]);

        if ($checkBarcodeStmt->fetch(PDO::FETCH_ASSOC)) {
            $error = "บาร์โค้ด LOT {$lot_barcode} มีอยู่แล้ว กรุณาใช้รหัสอื่น";
        }
    }

    if ($error === "") {
        try {
            $pdo->beginTransaction();

            $updateData = [
                'lot_no' => $lot_no,
                'cost_price' => (float)$cost_price_raw,
                'received_date' => $received_date,
                'expiry_date' => $expiry_date
            ];

            if ($hasLotBarcodeColumn) {
                $updateData['lot_barcode'] = $lot_barcode;
            }

            if ($hasSalePriceColumn) {
                $updateData['sale_price'] = (float)$sale_price_raw;
            }

            if ($hasLotNoteColumn) {
                $updateData['note'] = $note;
            }

            [$sql, $params] = buildUpdateSql('product_lots', $updateData, 'WHERE id = ?');
            $params[] = $id;

            $updateStmt = $pdo->prepare($sql);
            $updateStmt->execute($params);

            $changes = [];

            if ((string)$lot['lot_no'] !== (string)$lot_no) {
                $changes[] = "รหัส LOT {$lot['lot_no']} เป็น {$lot_no}";
            }

            if ($hasLotBarcodeColumn && (string)($lot['lot_barcode'] ?? '') !== (string)$lot_barcode) {
                $changes[] = "Barcode " . (($lot['lot_barcode'] ?? '') ?: '-') . " เป็น {$lot_barcode}";
            }

            if ((float)($lot['cost_price'] ?? 0) !== (float)$cost_price_raw) {
                $changes[] = "ต้นทุน " . number_format((float)($lot['cost_price'] ?? 0), 2) . " เป็น " . number_format((float)$cost_price_raw, 2);
            }

            if ($hasSalePriceColumn && (float)($lot['sale_price'] ?? 0) !== (float)$sale_price_raw) {
                $changes[] = "ราคาขาย " . number_format((float)($lot['sale_price'] ?? 0), 2) . " เป็น " . number_format((float)$sale_price_raw, 2);
            }

            if ((string)$lot['received_date'] !== (string)$received_date) {
                $changes[] = "วันที่รับเข้า " . thaiDate($lot['received_date']) . " เป็น " . thaiDate($received_date);
            }

            if (normalDateValue($lot['expiry_date'] ?? null) !== normalDateValue($expiry_date)) {
                $changes[] = "วันหมดอายุ " . thaiDate($lot['expiry_date'] ?? null) . " เป็น " . thaiDate($expiry_date);
            }

            if ($hasLotNoteColumn && (string)($lot['note'] ?? '') !== (string)$note) {
                $changes[] = "แก้ไขหมายเหตุ LOT";
            }

            $changeText = count($changes) > 0 ? implode(" | ", $changes) : "เปิดบันทึกโดยไม่มีการเปลี่ยนแปลงข้อมูลสำคัญ";

            if (function_exists('saveLog')) {
                saveLog(
                    $pdo,
                    "แก้ไข LOT",
                    "สินค้า {$lot['product_code']} {$lot['product_name']} | {$changeText}"
                );
            }

            $pdo->commit();

            header("Location: lots.php?lot_updated=1&keyword=" . urlencode($lot_no));
            exit;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = "บันทึกไม่สำเร็จ: " . $e->getMessage();
        }
    }
}

$postLotNo = normCode($_POST['lot_no'] ?? $lot['lot_no']);
$postLotBarcode = $hasLotBarcodeColumn ? normCode($_POST['lot_barcode'] ?? ($lot['lot_barcode'] ?? $lot['lot_no'])) : '';
$postCostPrice = trim($_POST['cost_price'] ?? (string)($lot['cost_price'] ?? '0'));
$postSalePrice = trim($_POST['sale_price'] ?? (string)($lot['sale_price'] ?? ''));
$postReceivedDate = trim($_POST['received_date'] ?? (string)($lot['received_date'] ?? date('Y-m-d')));
$postExpiryDate = trim($_POST['expiry_date'] ?? (string)($lot['expiry_date'] ?? ''));
$postNote = trim($_POST['note'] ?? (string)($lot['note'] ?? ''));
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>แก้ไขข้อมูล LOT | U.OK ERP</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body { background:#f3f4f6; color:#111827; font-family:"Segoe UI", Tahoma, sans-serif; font-size:14px; }
.main-content { padding:28px; }
.page-wrap { max-width:1120px; margin:auto; }
.breadcrumb-text { color:#6b7280; font-size:13px; margin-bottom:10px; }
.header-box { background:linear-gradient(135deg,#111827,#1f2937); color:white; border-radius:20px; padding:26px 30px; margin-bottom:20px; box-shadow:0 18px 40px rgba(15,23,42,.18); }
.page-title { font-size:30px; font-weight:900; margin:0; }
.page-subtitle { color:#cbd5e1; font-size:14px; margin-top:8px; line-height:1.7; }
.badge-pill { display:inline-block; padding:7px 12px; border-radius:999px; font-weight:900; margin-top:14px; margin-right:8px; font-size:13px; }
.badge-lot { background:#facc15; color:#111827; }
.badge-barcode { background:#22c55e; color:#ffffff; }
.badge-status { background:#e0e7ff; color:#3730a3; }
.form-card, .panel-card { background:#fff; border:1px solid #e5e7eb; border-radius:18px; padding:24px; box-shadow:0 12px 28px rgba(15,23,42,.06); margin-bottom:20px; }
.warning-box { background:#fff7ed; border:1px solid #fed7aa; color:#9a3412; border-radius:14px; padding:14px 16px; line-height:1.7; margin-bottom:16px; }
.success-box { background:#ecfdf5; border:1px solid #bbf7d0; color:#166534; border-radius:14px; padding:14px 16px; line-height:1.7; margin-bottom:16px; }
.lock-box { background:#f8fafc; border:1px dashed #cbd5e1; color:#475569; border-radius:14px; padding:14px 16px; line-height:1.7; margin-top:12px; }
.section-title { font-size:18px; font-weight:900; margin-bottom:14px; }
.form-label { font-weight:800; color:#374151; }
.form-control, .form-select { border-radius:12px; padding:11px 14px; border:1px solid #d1d5db; }
.form-control:focus { border-color:#2563eb; box-shadow:0 0 0 4px rgba(37,99,235,.12); }
.form-control[readonly], .form-control:disabled { background:#f3f4f6; color:#6b7280; cursor:not-allowed; }
.help { color:#6b7280; font-size:12px; margin-top:5px; line-height:1.5; }
.stat-grid { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:14px; }
.stat-card { background:#f9fafb; border:1px solid #e5e7eb; border-radius:16px; padding:16px; height:100%; }
.stat-label { color:#6b7280; font-size:13px; margin-bottom:6px; }
.stat-value { font-size:25px; font-weight:900; color:#111827; }
.green { color:#059669; } .red { color:#dc2626; } .blue { color:#2563eb; } .orange { color:#d97706; }
.status-good { color:#16a34a; font-weight:900; } .status-warning { color:#d97706; font-weight:900; } .status-danger { color:#dc2626; font-weight:900; }
.btn { border-radius:12px; padding:10px 16px; font-weight:800; }
.action-row { display:flex; flex-wrap:wrap; gap:10px; }
@media(max-width:900px){ .stat-grid{ grid-template-columns:repeat(2,minmax(0,1fr)); } .main-content{ padding:18px; } }
@media(max-width:576px){ .stat-grid{ grid-template-columns:1fr; } }
</style>
</head>

<body>

<div class="container-fluid">
<div class="row">

<div class="col-md-2 p-0">
    <?php include 'sidebar.php'; ?>
</div>

<div class="col-md-10 main-content">
<div class="page-wrap">

    <div class="breadcrumb-text">
        ภาพรวมคลังสินค้า &gt; สต๊อกสินค้า / LOT &gt; แก้ไขข้อมูล LOT
    </div>

    <div class="header-box">
        <h1 class="page-title">แก้ไขข้อมูล LOT</h1>
        <div class="page-subtitle">
            สินค้า: <?= h($lot['product_name']) ?><br>
            รหัสสินค้าแม่: <?= h($lot['product_code']) ?><br>
            ตัวอย่างที่ถูกต้อง: รหัสสินค้า <?= h($lot['product_code']) ?> แล้ว LOT ควรเป็น <?= h($lot['product_code']) ?>01, <?= h($lot['product_code']) ?>02
        </div>

        <div>
            <span class="badge-pill badge-lot">LOT ปัจจุบัน: <?= h($lot['lot_no']) ?></span>
            <?php if ($hasLotBarcodeColumn): ?>
                <span class="badge-pill badge-barcode">Barcode: <?= h($lot['lot_barcode'] ?? '-') ?></span>
            <?php endif; ?>
            <span class="badge-pill badge-status">สถานะ: <span class="<?= h($statusClass) ?>"><?= h($statusText) ?></span></span>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger fw-bold"><?= h($error) ?></div>
    <?php endif; ?>

    <?php if (!$hasLotBarcodeColumn || !$hasSalePriceColumn): ?>
        <div class="alert alert-danger">
            <strong>ตาราง product_lots ยังไม่ครบ</strong><br>
            <?php if (!$hasLotBarcodeColumn): ?>
                ให้รัน: <code>ALTER TABLE product_lots ADD COLUMN lot_barcode VARCHAR(100) NULL AFTER lot_no;</code><br>
            <?php endif; ?>
            <?php if (!$hasSalePriceColumn): ?>
                ให้รัน: <code>ALTER TABLE product_lots ADD COLUMN sale_price DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER cost_price;</code>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="warning-box">
        <b>ข้อควรระวัง:</b> หน้านี้แก้รหัส LOT, บาร์โค้ด LOT, ต้นทุน, ราคาขาย และวันที่ได้ แต่ระบบยังล็อก <b>จำนวนรับเข้า/จำนวนคงเหลือ</b> เพื่อไม่ให้ FIFO และยอดสต๊อกเพี้ยน
    </div>

    <div class="success-box">
        <b>กรณีจำนวนสินค้าไม่ตรง:</b> อย่าแก้จำนวนในหน้านี้ ให้ใช้ปุ่ม <b>ปรับสต๊อก LOT นี้</b> เพื่อให้มีประวัติการปรับย้อนหลัง
    </div>

    <form method="post" id="editLotForm" onsubmit="return confirmSaveLot();">

        <div class="form-card">
            <div class="section-title">ข้อมูล LOT ที่แก้ไขได้</div>

            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">รหัส LOT <span class="text-danger">*</span></label>
                    <input class="form-control" name="lot_no" id="lot_no" value="<?= h($postLotNo) ?>" placeholder="เช่น <?= h($lot['product_code']) ?>01" required>
                    <div class="help">ควรขึ้นต้นด้วยรหัสสินค้าแม่ เช่น <?= h($lot['product_code']) ?>01</div>
                </div>

                <?php if ($hasLotBarcodeColumn): ?>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">บาร์โค้ด LOT <span class="text-danger">*</span></label>
                        <input class="form-control" name="lot_barcode" id="lot_barcode" value="<?= h($postLotBarcode) ?>" placeholder="เช่น <?= h($lot['product_code']) ?>01" required>
                        <div class="help">ถ้าไม่แน่ใจ ให้ใช้ค่าเดียวกับรหัส LOT</div>
                    </div>
                <?php endif; ?>

                <div class="col-md-4 mb-3">
                    <label class="form-label">ต้นทุน/ชิ้น <span class="text-danger">*</span></label>
                    <input class="form-control" type="number" step="0.01" min="0" name="cost_price" id="cost_price" value="<?= h($postCostPrice) ?>" required>
                    <div class="help">ใช้คำนวณมูลค่าสต๊อกคงเหลือ และต้นทุนตอนขาย LOT นี้</div>
                </div>

                <?php if ($hasSalePriceColumn): ?>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">ราคาขาย/ชิ้น <span class="text-danger">*</span></label>
                        <input class="form-control" type="number" step="0.01" min="0.01" name="sale_price" id="sale_price" value="<?= h($postSalePrice) ?>" required>
                        <div class="help">ใช้เป็นราคาขายจริงของ LOT นี้</div>
                    </div>
                <?php endif; ?>

                <div class="col-md-4 mb-3">
                    <label class="form-label">วันที่รับเข้า <span class="text-danger">*</span></label>
                    <input class="form-control" type="date" name="received_date" id="received_date" value="<?= h($postReceivedDate) ?>" required>
                </div>

                <div class="col-md-4 mb-3">
                    <label class="form-label">วันหมดอายุ</label>
                    <input class="form-control" type="date" name="expiry_date" id="expiry_date" value="<?= h($postExpiryDate) ?>">
                    <div class="help">เว้นว่างได้ ถ้าสินค้าไม่มีวันหมดอายุ</div>
                </div>

                <?php if ($hasLotNoteColumn): ?>
                    <div class="col-md-12 mb-3">
                        <label class="form-label">หมายเหตุ LOT</label>
                        <textarea class="form-control" name="note" rows="3" placeholder="เช่น แก้รหัส LOT / แก้ราคาจากเอกสารรับเข้า"><?= h($postNote) ?></textarea>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="panel-card">
            <div class="section-title">ข้อมูลที่ระบบล็อกไว้</div>

            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label">จำนวนรับเข้า</label>
                    <input class="form-control" value="<?= number_format((int)$lot['qty'], 0) ?>" readonly>
                </div>

                <div class="col-md-3 mb-3">
                    <label class="form-label">จำนวนคงเหลือ</label>
                    <input class="form-control" value="<?= number_format((int)$lot['remain_qty'], 0) ?>" readonly>
                </div>

                <div class="col-md-3 mb-3">
                    <label class="form-label">ขาย/จ่ายออกแล้ว</label>
                    <input class="form-control" value="<?= number_format($soldQty, 0) ?>" readonly>
                </div>

                <div class="col-md-3 mb-3">
                    <label class="form-label">สถานะ</label>
                    <input class="form-control" value="<?= h($statusText) ?>" readonly>
                </div>
            </div>

            <div class="lock-box">
                จำนวนรับเข้าและคงเหลือห้ามแก้ตรงนี้ เพราะถ้าแก้ตรง ๆ ประวัติขายและ FIFO จะไม่ตรงกัน<br>
                หากต้องการเพิ่ม/ลดคงเหลือจริง ให้ใช้หน้า <b>ปรับสต๊อก</b>
            </div>
        </div>

        <div class="panel-card">
            <div class="section-title">สรุป LOT นี้</div>

            <div class="stat-grid">
                <div class="stat-card">
                    <div class="stat-label">รับเข้า</div>
                    <div class="stat-value green"><?= number_format((int)$lot['qty'], 0) ?></div>
                </div>

                <div class="stat-card">
                    <div class="stat-label">ขาย/จ่ายออกแล้ว</div>
                    <div class="stat-value red"><?= number_format($soldQty, 0) ?></div>
                </div>

                <div class="stat-card">
                    <div class="stat-label">คงเหลือ</div>
                    <div class="stat-value blue"><?= number_format((int)$lot['remain_qty'], 0) ?></div>
                </div>

                <div class="stat-card">
                    <div class="stat-label">ทุนคงเหลือ</div>
                    <div class="stat-value orange"><?= number_format($stockValue, 2) ?></div>
                </div>
            </div>

            <?php if ($hasSalePriceColumn): ?>
                <div class="row mt-3">
                    <div class="col-md-4 mb-2"><b>ราคาขายเดิม:</b> <?= number_format($salePrice, 2) ?> บาท</div>
                    <div class="col-md-4 mb-2"><b>มูลค่าขายคงเหลือ:</b> <?= number_format($saleValue, 2) ?> บาท</div>
                    <div class="col-md-4 mb-2"><b>สถานะปัจจุบัน:</b> <span class="<?= h($statusClass) ?>"><?= h($statusText) ?></span></div>
                </div>
            <?php endif; ?>
        </div>

        <div class="action-row mb-4">
            <button class="btn btn-primary" type="submit">บันทึกข้อมูล LOT</button>

            <a class="btn btn-warning" href="adjust_stock.php?product_id=<?= (int)$lot['product_id'] ?>">ปรับสต๊อก LOT นี้</a>
            <a class="btn btn-success" href="print_barcode.php?lot_id=<?= (int)$lot['id'] ?>">พิมพ์บาร์โค้ด LOT</a>
            <a class="btn btn-secondary" href="stock_card.php?product_id=<?= (int)$lot['product_id'] ?>">กลับ Stock Card</a>
            <a class="btn btn-outline-secondary" href="lots.php">กลับรายการ LOT ทั้งหมด</a>
        </div>

    </form>

</div>
</div>
</div>
</div>

<script>
const productCode = <?= json_encode($lot['product_code'], JSON_UNESCAPED_UNICODE) ?>;

function normalizeCodeClient(value) {
    return String(value || '').trim().replace(/\s+/g, '').toUpperCase();
}

function syncBarcodeFromLot() {
    const lotInput = document.getElementById('lot_no');
    const barcodeInput = document.getElementById('lot_barcode');

    if (!lotInput || !barcodeInput) return;

    const lotValue = normalizeCodeClient(lotInput.value);
    const barcodeValue = normalizeCodeClient(barcodeInput.value);

    if (barcodeValue === '' || barcodeValue === normalizeCodeClient(barcodeInput.defaultValue)) {
        barcodeInput.value = lotValue;
    }
}

const lotInput = document.getElementById('lot_no');
if (lotInput) {
    lotInput.addEventListener('blur', function() {
        this.value = normalizeCodeClient(this.value);
        syncBarcodeFromLot();
    });
}

const barcodeInput = document.getElementById('lot_barcode');
if (barcodeInput) {
    barcodeInput.addEventListener('blur', function() {
        this.value = normalizeCodeClient(this.value);
    });
}

function confirmSaveLot() {
    const lotNoInput = document.getElementById('lot_no');
    const barcodeInput = document.getElementById('lot_barcode');
    const costInput = document.getElementById('cost_price');
    const saleInput = document.getElementById('sale_price');
    const receivedInput = document.getElementById('received_date');
    const expiryInput = document.getElementById('expiry_date');

    const lotNo = normalizeCodeClient(lotNoInput.value);
    const barcode = barcodeInput ? normalizeCodeClient(barcodeInput.value || lotNo) : lotNo;
    const cost = Number(costInput.value || 0);
    const sale = saleInput ? Number(saleInput.value || 0) : 0;
    const receivedDate = receivedInput.value;
    const expiryDate = expiryInput.value || 'ไม่มีวันหมดอายุ';

    lotNoInput.value = lotNo;
    if (barcodeInput) barcodeInput.value = barcode;

    if (!/^[A-Z0-9._-]{3,100}$/.test(lotNo)) {
        alert('รหัส LOT ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-100 ตัว และใช้ได้เฉพาะ . _ - เช่น ' + productCode + '01');
        lotNoInput.focus();
        return false;
    }

    if (barcodeInput && !/^[A-Z0-9._-]{3,100}$/.test(barcode)) {
        alert('บาร์โค้ด LOT ต้องเป็นภาษาอังกฤษ/ตัวเลข 3-100 ตัว และใช้ได้เฉพาะ . _ -');
        barcodeInput.focus();
        return false;
    }

    if (cost < 0) {
        alert('ต้นทุนห้ามติดลบ');
        costInput.focus();
        return false;
    }

    if (saleInput && sale <= 0) {
        alert('ราคาขายต้องมากกว่า 0');
        saleInput.focus();
        return false;
    }

    if (!lotNo.startsWith(productCode)) {
        if (!confirm('รหัส LOT ไม่ได้ขึ้นต้นด้วยรหัสสินค้าแม่ ' + productCode + '\n\nยังต้องการบันทึกต่อหรือไม่?')) {
            lotNoInput.focus();
            return false;
        }
    }

    const message =
        'ยืนยันการบันทึกข้อมูล LOT ใช่หรือไม่?\n\n' +
        'รหัส LOT: ' + lotNo + '\n' +
        'บาร์โค้ด LOT: ' + barcode + '\n' +
        'ต้นทุน/ชิ้น: ' + cost.toFixed(2) + '\n' +
        (saleInput ? 'ราคาขาย/ชิ้น: ' + sale.toFixed(2) + '\n' : '') +
        'วันที่รับเข้า: ' + receivedDate + '\n' +
        'วันหมดอายุ: ' + expiryDate + '\n\n' +
        'ระบบจะไม่แก้จำนวนรับเข้าและจำนวนคงเหลือ เพื่อป้องกันยอดสต๊อกเพี้ยน';

    return confirm(message);
}
</script>

</body>
</html>
