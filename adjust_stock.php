<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse']);

require_once "db.php";
require_once "log_helper.php";

date_default_timezone_set('Asia/Bangkok');

function thaiDate($date) {
    if (!$date || $date === '0000-00-00') {
        return '-';
    }

    $timestamp = strtotime($date);
    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543);
}

function tableHasColumn(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;

    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
        $stmt->execute([$column]);
        $cache[$key] = (bool)$stmt->fetch(PDO::FETCH_ASSOC);
        return $cache[$key];
    } catch (Exception $e) {
        $cache[$key] = false;
        return false;
    }
}

function syncProductQty(PDO $pdo, int $productId): void {
    $stmt = $pdo->prepare("
        UPDATE products
        SET qty = (
            SELECT COALESCE(SUM(remain_qty), 0)
            FROM product_lots
            WHERE product_id = ?
        )
        WHERE id = ?
    ");
    $stmt->execute([$productId, $productId]);
}

function insertStockMovement(PDO $pdo, array $data): void {
    $columns = [
        'product_id',
        'movement_date',
        'description',
        'in_qty',
        'out_qty',
        'note',
        'movement_type'
    ];

    $values = [
        $data['product_id'],
        $data['movement_date'],
        $data['description'],
        $data['in_qty'],
        $data['out_qty'],
        $data['note'],
        $data['movement_type']
    ];

    if (tableHasColumn($pdo, 'stock_movements', 'lot_id')) {
        $columns[] = 'lot_id';
        $values[] = $data['lot_id'];
    }

    if (tableHasColumn($pdo, 'stock_movements', 'unit_cost')) {
        $columns[] = 'unit_cost';
        $values[] = $data['unit_cost'];
    }

    if (tableHasColumn($pdo, 'stock_movements', 'unit_price')) {
        $columns[] = 'unit_price';
        $values[] = 0;
    }

    if (tableHasColumn($pdo, 'stock_movements', 'total_cost')) {
        $columns[] = 'total_cost';
        $values[] = $data['total_cost'];
    }

    if (tableHasColumn($pdo, 'stock_movements', 'total_price')) {
        $columns[] = 'total_price';
        $values[] = 0;
    }

    $columnSql = implode(', ', $columns);
    $placeholderSql = implode(', ', array_fill(0, count($columns), '?'));

    $stmt = $pdo->prepare("
        INSERT INTO stock_movements ({$columnSql})
        VALUES ({$placeholderSql})
    ");
    $stmt->execute($values);
}

$product_id = isset($_GET['product_id']) ? (int)$_GET['product_id'] : 0;
$error = "";
$formData = [
    'adjust_date' => date('Y-m-d'),
    'adjust_type' => '',
    'lot_id' => $_GET['lot_id'] ?? '',
    'qty' => '',
    'reason' => '',
    'note' => ''
];

if (!$product_id) {
    header("Location: index.php");
    exit;
}

$productStmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
$productStmt->execute([$product_id]);
$product = $productStmt->fetch(PDO::FETCH_ASSOC);

if (!$product) {
    header("Location: index.php");
    exit;
}

$currentBalanceStmt = $pdo->prepare("
    SELECT COALESCE(SUM(remain_qty), 0)
    FROM product_lots
    WHERE product_id = ?
");
$currentBalanceStmt->execute([$product_id]);
$currentBalance = (int)$currentBalanceStmt->fetchColumn();

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $formData = [
        'adjust_date' => $_POST['adjust_date'] ?? '',
        'adjust_type' => $_POST['adjust_type'] ?? '',
        'lot_id' => $_POST['lot_id'] ?? '',
        'qty' => $_POST['qty'] ?? '',
        'reason' => trim($_POST['reason'] ?? ''),
        'note' => trim($_POST['note'] ?? '')
    ];

    $adjust_date = $formData['adjust_date'];
    $adjust_type = $formData['adjust_type'];
    $lot_id = (int)$formData['lot_id'];
    $qty = (int)$formData['qty'];
    $reason = $formData['reason'];
    $note = $formData['note'];

    if ($adjust_date === "") {
        $error = "กรุณาเลือกวันที่ปรับสต๊อก";
    } elseif (!in_array($adjust_type, ['IN', 'OUT'], true)) {
        $error = "กรุณาเลือกประเภทการปรับสต๊อก";
    } elseif ($lot_id <= 0) {
        $error = "กรุณาเลือก LOT ที่ต้องการปรับ";
    } elseif ($qty <= 0) {
        $error = "จำนวนที่ปรับต้องมากกว่า 0";
    } elseif ($reason === "") {
        $error = "กรุณากรอกเหตุผลการปรับสต๊อก";
    } else {
        try {
            $pdo->beginTransaction();

            $lotStmt = $pdo->prepare("
                SELECT *
                FROM product_lots
                WHERE id = ?
                  AND product_id = ?
                LIMIT 1
                FOR UPDATE
            ");
            $lotStmt->execute([$lot_id, $product_id]);
            $lot = $lotStmt->fetch(PDO::FETCH_ASSOC);

            if (!$lot) {
                throw new Exception("ไม่พบ LOT ที่เลือก หรือ LOT ไม่ตรงกับสินค้า");
            }

            $oldQty = (int)$lot['qty'];
            $oldRemain = (int)$lot['remain_qty'];
            $unitCost = (float)($lot['cost_price'] ?? 0);
            $lotNo = $lot['lot_no'] ?? '-';

            if ($adjust_type === 'OUT' && $qty > $oldRemain) {
                throw new Exception("ปรับลดไม่ได้ เพราะ LOT {$lotNo} คงเหลือแค่ " . number_format($oldRemain, 0));
            }

            if ($adjust_type === 'IN') {
                $newQty = $oldQty + $qty;
                $newRemain = $oldRemain + $qty;
                $movementType = 'ADJUST_IN';
                $description = "ปรับเพิ่มสต๊อกจากการตรวจนับ / LOT: {$lotNo}";
                $inQty = $qty;
                $outQty = 0;

                $updateLot = $pdo->prepare("
                    UPDATE product_lots
                    SET qty = ?,
                        remain_qty = ?
                    WHERE id = ?
                ");
                $updateLot->execute([$newQty, $newRemain, $lot_id]);

                $logAction = "ปรับเพิ่มสต๊อก";
            } else {
                $newQty = $oldQty;
                $newRemain = $oldRemain - $qty;
                $movementType = 'ADJUST_OUT';
                $description = "ปรับลดสต๊อกจากการตรวจนับ / LOT: {$lotNo}";
                $inQty = 0;
                $outQty = $qty;

                $updateLot = $pdo->prepare("
                    UPDATE product_lots
                    SET remain_qty = ?
                    WHERE id = ?
                ");
                $updateLot->execute([$newRemain, $lot_id]);

                $logAction = "ปรับลดสต๊อก";
            }

            $movementNote = "เหตุผล: {$reason}";
            if ($note !== '') {
                $movementNote .= " | หมายเหตุ: {$note}";
            }
            $movementNote .= " | ก่อนปรับ LOT: " . number_format($oldRemain, 0);
            $movementNote .= " | หลังปรับ LOT: " . number_format($newRemain, 0);

            insertStockMovement($pdo, [
                'product_id' => $product_id,
                'movement_date' => $adjust_date,
                'description' => $description,
                'in_qty' => $inQty,
                'out_qty' => $outQty,
                'note' => $movementNote,
                'movement_type' => $movementType,
                'lot_id' => $lot_id,
                'unit_cost' => $unitCost,
                'total_cost' => $qty * $unitCost
            ]);

            syncProductQty($pdo, $product_id);

            saveLog(
                $pdo,
                $logAction,
                "สินค้า {$product['code']} {$product['name']} | LOT {$lotNo} | จำนวน {$qty} | ก่อนปรับ {$oldRemain} | หลังปรับ {$newRemain} | เหตุผล: {$reason}"
            );

            $pdo->commit();

            header("Location: stock_card.php?product_id=" . $product_id . "&stock_adjusted=1");
            exit;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = "บันทึกไม่สำเร็จ: " . $e->getMessage();
        }
    }
}

$lotsStmt = $pdo->prepare("
    SELECT *
    FROM product_lots
    WHERE product_id = ?
    ORDER BY received_date ASC, id ASC
");
$lotsStmt->execute([$product_id]);
$lots = $lotsStmt->fetchAll(PDO::FETCH_ASSOC);

$lotSummary = [
    'total_lots' => count($lots),
    'active_lots' => 0,
    'empty_lots' => 0,
    'expired_lots' => 0,
    'stock_value' => 0
];

foreach ($lots as $lot) {
    $remain = (int)$lot['remain_qty'];
    $lotSummary['stock_value'] += $remain * (float)($lot['cost_price'] ?? 0);

    if ($remain <= 0) {
        $lotSummary['empty_lots']++;
    } elseif (!empty($lot['expiry_date']) && $lot['expiry_date'] < date('Y-m-d')) {
        $lotSummary['expired_lots']++;
    } else {
        $lotSummary['active_lots']++;
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>แก้ยอดสต๊อกจากการตรวจนับ</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background:#f3f4f6;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}
.main {
    padding:28px;
}
.page-wrap {
    max-width:1040px;
    margin:auto;
}
.breadcrumb-mini {
    color:#6b7280;
    font-size:13px;
    margin-bottom:10px;
}
.breadcrumb-mini a {
    color:#2563eb;
    text-decoration:none;
    font-weight:700;
}
.hero {
    background:linear-gradient(135deg, #111827, #1f2937);
    color:white;
    border-radius:18px;
    padding:24px 28px;
    margin-bottom:18px;
    box-shadow:0 14px 32px rgba(15,23,42,.18);
}
.hero h1 {
    font-size:28px;
    font-weight:800;
    margin:0 0 8px;
}
.hero .meta {
    color:#cbd5e1;
    line-height:1.7;
}
.notice-box {
    background:#fff7ed;
    border:1px solid #fed7aa;
    color:#9a3412;
    border-radius:14px;
    padding:14px 16px;
    margin-bottom:18px;
    line-height:1.7;
}
.danger-box {
    background:#fef2f2;
    border:1px solid #fecaca;
    color:#991b1b;
    border-radius:14px;
    padding:14px 16px;
    margin-bottom:18px;
    line-height:1.7;
}
.summary-grid {
    display:grid;
    grid-template-columns:repeat(4, 1fr);
    gap:14px;
    margin-bottom:18px;
}
.summary-card {
    background:white;
    border:1px solid #e5e7eb;
    border-radius:16px;
    padding:16px;
    box-shadow:0 8px 22px rgba(15,23,42,.06);
}
.summary-card .label {
    color:#6b7280;
    font-size:13px;
    margin-bottom:6px;
}
.summary-card .value {
    font-size:26px;
    font-weight:800;
}
.form-card {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:18px;
    padding:26px;
    box-shadow:0 10px 28px rgba(15,23,42,.08);
    margin-bottom:20px;
}
.section-title {
    font-size:17px;
    font-weight:800;
    margin-bottom:14px;
}
label {
    font-weight:700;
    margin-bottom:6px;
}
.form-control,
.form-select,
.btn {
    border-radius:10px;
}
.btn {
    font-weight:700;
    padding:10px 16px;
}
.preview-grid {
    display:grid;
    grid-template-columns:repeat(3, 1fr);
    gap:12px;
    margin:14px 0 4px;
}
.preview-card {
    background:#f9fafb;
    border:1px solid #e5e7eb;
    border-radius:14px;
    padding:14px;
}
.preview-label {
    color:#6b7280;
    font-size:13px;
    margin-bottom:4px;
}
.preview-value {
    font-size:24px;
    font-weight:800;
}
.text-green { color:#059669; }
.text-red { color:#dc2626; }
.text-blue { color:#2563eb; }
.text-orange { color:#d97706; }
.table-card {
    background:white;
    border:1px solid #e5e7eb;
    border-radius:18px;
    overflow:hidden;
    box-shadow:0 8px 22px rgba(15,23,42,.06);
}
.table-card-header {
    padding:15px 18px;
    border-bottom:1px solid #e5e7eb;
    font-size:16px;
    font-weight:800;
}
.table-wrap {
    overflow:auto;
    max-height:360px;
}
.table {
    margin-bottom:0;
    min-width:900px;
}
.table thead th {
    position:sticky;
    top:0;
    z-index:2;
    background:#111827;
    color:white;
    white-space:nowrap;
}
.num {
    text-align:right;
    white-space:nowrap;
}
.badge-soft {
    display:inline-block;
    padding:5px 9px;
    border-radius:999px;
    font-weight:800;
    font-size:12px;
}
.badge-good { background:#dcfce7; color:#15803d; }
.badge-warning { background:#fef3c7; color:#92400e; }
.badge-danger { background:#fee2e2; color:#b91c1c; }
.badge-lot { background:#eef2ff; color:#3730a3; }
@media (max-width: 900px) {
    .summary-grid,
    .preview-grid {
        grid-template-columns:repeat(2, 1fr);
    }
}
@media (max-width: 576px) {
    .main { padding:18px; }
    .summary-grid,
    .preview-grid {
        grid-template-columns:1fr;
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
    <a href="index.php">ภาพรวมคลังสินค้า</a>
    &gt; <a href="stock_card.php?product_id=<?= (int)$product_id ?>">Stock Card</a>
    &gt; แก้ยอดสต๊อกจากการตรวจนับ
</div>

<div class="hero">
    <h1>แก้ยอดสต๊อกจากการตรวจนับ</h1>
    <div class="meta">
        สินค้า: <?= htmlspecialchars($product['name']) ?><br>
        รหัสสินค้า: <?= htmlspecialchars($product['code']) ?>
    </div>
</div>

<div class="notice-box">
    <b>หน้านี้ใช้เมื่อยอดในระบบไม่ตรงกับของจริง</b> เช่น นับสต๊อกแล้วเกิน/ขาด, กรอกจำนวนผิด, พบของชำรุด หรือของหาย<br>
    ทุกการปรับจะถูกบันทึกในประวัติ Stock Card และ Activity Log เพื่อให้ตรวจสอบย้อนหลังได้
</div>

<div class="danger-box">
    <b>ข้อควรระวัง:</b> อย่าใช้หน้านี้แทนการขายสินค้า ถ้าต้องขายให้ไปที่เมนู <b>ขายสินค้า / ออกบิล</b><br>
    การปรับลดจะลดเฉพาะยอดคงเหลือของ LOT ไม่ลบประวัติรับเข้าเดิม เพื่อไม่ให้ประวัติคลังเพี้ยน
</div>

<div class="summary-grid">
    <div class="summary-card">
        <div class="label">คงเหลือจาก LOT ทั้งหมด</div>
        <div class="value text-blue"><?= number_format($currentBalance, 0) ?></div>
    </div>
    <div class="summary-card">
        <div class="label">จำนวน LOT ทั้งหมด</div>
        <div class="value"><?= number_format($lotSummary['total_lots'], 0) ?></div>
    </div>
    <div class="summary-card">
        <div class="label">LOT พร้อมใช้งาน</div>
        <div class="value text-green"><?= number_format($lotSummary['active_lots'], 0) ?></div>
    </div>
    <div class="summary-card">
        <div class="label">มูลค่าสต๊อกคงเหลือ</div>
        <div class="value"><?= number_format($lotSummary['stock_value'], 2) ?></div>
    </div>
</div>

<div class="form-card">

    <?php if ($error): ?>
        <div class="alert alert-danger">
            <?= htmlspecialchars($error) ?>
        </div>
    <?php endif; ?>

    <form method="post" id="adjustForm" onsubmit="return confirmAdjustStock();">

        <div class="section-title">ข้อมูลการปรับสต๊อก</div>

        <div class="row">
            <div class="col-md-4 mb-3">
                <label>วันที่ปรับสต๊อก</label>
                <input
                    class="form-control"
                    type="date"
                    name="adjust_date"
                    value="<?= htmlspecialchars($formData['adjust_date']) ?>"
                    required>
            </div>

            <div class="col-md-4 mb-3">
                <label>เลือก LOT ที่ต้องการปรับ</label>
                <select class="form-select" name="lot_id" id="lot_id" required onchange="updatePreview();">
                    <option value="">เลือก LOT</option>
                    <?php foreach ($lots as $lot): ?>
                        <?php
                            $remain = (int)$lot['remain_qty'];
                            $statusText = 'พร้อมใช้งาน';
                            $statusClass = 'badge-good';

                            if ($remain <= 0) {
                                $statusText = 'หมด LOT';
                                $statusClass = 'badge-danger';
                            } elseif (!empty($lot['expiry_date']) && $lot['expiry_date'] < date('Y-m-d')) {
                                $statusText = 'หมดอายุ';
                                $statusClass = 'badge-danger';
                            } elseif (!empty($lot['expiry_date']) && $lot['expiry_date'] <= date('Y-m-d', strtotime('+6 months'))) {
                                $statusText = 'ใกล้หมดอายุ';
                                $statusClass = 'badge-warning';
                            }
                        ?>
                        <option
                            value="<?= (int)$lot['id'] ?>"
                            data-lot-no="<?= htmlspecialchars($lot['lot_no']) ?>"
                            data-remain="<?= (int)$lot['remain_qty'] ?>"
                            data-qty="<?= (int)$lot['qty'] ?>"
                            data-cost="<?= htmlspecialchars($lot['cost_price']) ?>"
                            data-status="<?= htmlspecialchars($statusText) ?>"
                            <?= (string)$formData['lot_id'] === (string)$lot['id'] ? 'selected' : '' ?>
                        >
                            <?= htmlspecialchars($lot['lot_no']) ?>
                            | รับเข้า <?= number_format($lot['qty'], 0) ?>
                            | คงเหลือ <?= number_format($lot['remain_qty'], 0) ?>
                            | <?= $statusText ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-md-4 mb-3">
                <label>ประเภทการปรับ</label>
                <select class="form-select" name="adjust_type" id="adjust_type" required onchange="updatePreview();">
                    <option value="">เลือกประเภท</option>
                    <option value="IN" <?= $formData['adjust_type'] === 'IN' ? 'selected' : '' ?>>ปรับเพิ่ม - ของจริงมากกว่าระบบ</option>
                    <option value="OUT" <?= $formData['adjust_type'] === 'OUT' ? 'selected' : '' ?>>ปรับลด - ของจริงน้อยกว่าระบบ</option>
                </select>
            </div>
        </div>

        <div class="row">
            <div class="col-md-4 mb-3">
                <label>จำนวนที่ต้องการปรับ</label>
                <input
                    class="form-control"
                    type="number"
                    name="qty"
                    id="qty"
                    min="1"
                    step="1"
                    value="<?= htmlspecialchars($formData['qty']) ?>"
                    required
                    oninput="updatePreview();">
                <small class="text-muted">ใส่เฉพาะจำนวนที่ขาดหรือเกิน ไม่ใช่ยอดคงเหลือใหม่</small>
            </div>

            <div class="col-md-8 mb-3">
                <label>เหตุผล</label>
                <input
                    class="form-control"
                    name="reason"
                    id="reason"
                    value="<?= htmlspecialchars($formData['reason']) ?>"
                    placeholder="เช่น นับสต๊อกจริงแล้วขาด / พบสินค้าชำรุด / กรอกจำนวนรับเข้าผิด"
                    required>
            </div>
        </div>

        <div class="mb-3">
            <label>หมายเหตุเพิ่มเติม</label>
            <textarea
                class="form-control"
                name="note"
                id="note"
                rows="3"
                placeholder="รายละเอียดเพิ่มเติมถ้ามี เช่น ผู้ตรวจนับ, เลขเอกสาร, จุดที่พบปัญหา"
            ><?= htmlspecialchars($formData['note']) ?></textarea>
        </div>

        <div class="section-title mt-3">ตรวจสอบก่อนบันทึก</div>

        <div class="preview-grid">
            <div class="preview-card">
                <div class="preview-label">คงเหลือ LOT ก่อนปรับ</div>
                <div class="preview-value" id="previewBefore">-</div>
            </div>
            <div class="preview-card">
                <div class="preview-label">จำนวนที่จะปรับ</div>
                <div class="preview-value text-orange" id="previewAdjust">-</div>
            </div>
            <div class="preview-card">
                <div class="preview-label">คงเหลือ LOT หลังปรับ</div>
                <div class="preview-value text-blue" id="previewAfter">-</div>
            </div>
        </div>

        <div class="alert alert-info mt-3 mb-0" id="previewText">
            เลือก LOT, ประเภทการปรับ และจำนวน เพื่อดูยอดก่อน-หลัง
        </div>

        <div class="d-flex gap-2 flex-wrap mt-4">
            <button class="btn btn-warning">
                บันทึกปรับสต๊อก
            </button>

            <a class="btn btn-secondary" href="stock_card.php?product_id=<?= (int)$product_id ?>">
                กลับ Stock Card
            </a>
        </div>

    </form>
</div>

<div class="table-card">
    <div class="table-card-header">LOT ทั้งหมดของสินค้านี้</div>
    <div class="table-wrap">
        <table class="table table-bordered table-hover align-middle">
            <thead>
                <tr>
                    <th>LOT</th>
                    <th class="text-center">วันที่รับเข้า</th>
                    <th class="text-center">วันหมดอายุ</th>
                    <th class="num">รับเข้า</th>
                    <th class="num">คงเหลือ</th>
                    <th class="num">ต้นทุน/ชิ้น</th>
                    <th class="text-center">สถานะ</th>
                </tr>
            </thead>
            <tbody>
            <?php if (count($lots) > 0): ?>
                <?php foreach ($lots as $lot): ?>
                    <?php
                        $remain = (int)$lot['remain_qty'];
                        $statusText = 'พร้อมใช้งาน';
                        $statusClass = 'badge-good';

                        if ($remain <= 0) {
                            $statusText = 'หมด LOT';
                            $statusClass = 'badge-danger';
                        } elseif (!empty($lot['expiry_date']) && $lot['expiry_date'] < date('Y-m-d')) {
                            $statusText = 'หมดอายุ';
                            $statusClass = 'badge-danger';
                        } elseif (!empty($lot['expiry_date']) && $lot['expiry_date'] <= date('Y-m-d', strtotime('+6 months'))) {
                            $statusText = 'ใกล้หมดอายุ';
                            $statusClass = 'badge-warning';
                        }
                    ?>
                    <tr>
                        <td><span class="badge-soft badge-lot"><?= htmlspecialchars($lot['lot_no']) ?></span></td>
                        <td class="text-center"><?= thaiDate($lot['received_date'] ?? null) ?></td>
                        <td class="text-center"><?= thaiDate($lot['expiry_date'] ?? null) ?></td>
                        <td class="num"><?= number_format($lot['qty'], 0) ?></td>
                        <td class="num fw-bold"><?= number_format($lot['remain_qty'], 0) ?></td>
                        <td class="num"><?= number_format($lot['cost_price'], 2) ?></td>
                        <td class="text-center"><span class="badge-soft <?= $statusClass ?>"><?= $statusText ?></span></td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="7" class="text-center text-muted p-4">
                        ยังไม่มี LOT สำหรับสินค้านี้ ให้รับสินค้าเข้าก่อน จึงจะปรับสต๊อกได้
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
function numberFormat(value) {
    return Number(value || 0).toLocaleString('th-TH');
}

function getSelectedLotOption() {
    const lotSelect = document.getElementById('lot_id');
    if (!lotSelect || lotSelect.selectedIndex <= 0) {
        return null;
    }
    return lotSelect.options[lotSelect.selectedIndex];
}

function updatePreview() {
    const lotOption = getSelectedLotOption();
    const adjustType = document.getElementById('adjust_type').value;
    const qtyInput = document.getElementById('qty');
    const qty = Number(qtyInput.value || 0);

    const previewBefore = document.getElementById('previewBefore');
    const previewAdjust = document.getElementById('previewAdjust');
    const previewAfter = document.getElementById('previewAfter');
    const previewText = document.getElementById('previewText');

    if (!lotOption || !adjustType || qty <= 0) {
        previewBefore.innerText = '-';
        previewAdjust.innerText = '-';
        previewAfter.innerText = '-';
        previewText.className = 'alert alert-info mt-3 mb-0';
        previewText.innerText = 'เลือก LOT, ประเภทการปรับ และจำนวน เพื่อดูยอดก่อน-หลัง';
        return;
    }

    const lotNo = lotOption.dataset.lotNo || '-';
    const before = Number(lotOption.dataset.remain || 0);
    let after = before;
    let adjustText = '';

    if (adjustType === 'IN') {
        after = before + qty;
        adjustText = '+' + numberFormat(qty);
    } else {
        after = before - qty;
        adjustText = '-' + numberFormat(qty);
    }

    previewBefore.innerText = numberFormat(before);
    previewAdjust.innerText = adjustText;
    previewAfter.innerText = numberFormat(after);

    if (after < 0) {
        previewText.className = 'alert alert-danger mt-3 mb-0';
        previewText.innerText = 'ปรับลดไม่ได้ เพราะจำนวนที่ปรับมากกว่ายอดคงเหลือใน LOT นี้';
    } else {
        previewText.className = 'alert alert-success mt-3 mb-0';
        previewText.innerText = 'LOT ' + lotNo + ' จะเปลี่ยนจาก ' + numberFormat(before) + ' เป็น ' + numberFormat(after) + ' ชิ้น';
    }
}

function confirmAdjustStock() {
    const lotOption = getSelectedLotOption();
    const adjustType = document.getElementById('adjust_type').value;
    const qty = Number(document.getElementById('qty').value || 0);
    const reason = document.getElementById('reason').value.trim();

    if (!lotOption || !adjustType || qty <= 0 || reason === '') {
        alert('กรุณากรอกข้อมูลการปรับสต๊อกให้ครบ');
        return false;
    }

    const lotNo = lotOption.dataset.lotNo || '-';
    const before = Number(lotOption.dataset.remain || 0);
    const after = adjustType === 'IN' ? before + qty : before - qty;
    const typeText = adjustType === 'IN' ? 'ปรับเพิ่ม' : 'ปรับลด';

    if (after < 0) {
        alert('ปรับลดไม่ได้ เพราะจำนวนที่ปรับมากกว่ายอดคงเหลือใน LOT นี้');
        return false;
    }

    const message =
        'ยืนยันการปรับสต๊อกใช่หรือไม่?\n\n' +
        'สินค้า: <?= addslashes($product['code'] . ' - ' . $product['name']) ?>\n' +
        'LOT: ' + lotNo + '\n' +
        'ประเภท: ' + typeText + '\n' +
        'จำนวนที่ปรับ: ' + numberFormat(qty) + '\n' +
        'คงเหลือก่อนปรับ: ' + numberFormat(before) + '\n' +
        'คงเหลือหลังปรับ: ' + numberFormat(after) + '\n' +
        'เหตุผล: ' + reason + '\n\n' +
        'รายการนี้จะถูกบันทึกใน Stock Card และ Activity Log ทันที';

    return confirm(message);
}

updatePreview();
</script>

</body>
</html>
