<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse']);

require_once "db.php";
require_once "log_helper.php";

date_default_timezone_set('Asia/Bangkok');

function tableColumnExists(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;

    if (isset($cache[$key])) {
        return $cache[$key];
    }

    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $stmt->execute([$column]);
        $cache[$key] = (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $cache[$key] = false;
    }

    return $cache[$key];
}

function syncProductQtyFromLots(PDO $pdo, int $productId): void {
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(remain_qty), 0)
        FROM product_lots
        WHERE product_id = ?
    ");
    $stmt->execute([$productId]);
    $realQty = (int)$stmt->fetchColumn();

    $update = $pdo->prepare("
        UPDATE products
        SET qty = ?
        WHERE id = ?
    ");
    $update->execute([$realQty, $productId]);
}

function thaiDate($date): string {
    if (!$date || $date == '0000-00-00') {
        return '-';
    }

    $timestamp = strtotime($date);
    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543);
}

$product_id = (int)($_GET['product_id'] ?? 0);
$error = "";

if (!$product_id) {
    header("Location: index.php");
    exit;
}

$productStmt = $pdo->prepare("
    SELECT *
    FROM products
    WHERE id = ?
      AND status = 'active'
");
$productStmt->execute([$product_id]);
$product = $productStmt->fetch(PDO::FETCH_ASSOC);

if (!$product) {
    header("Location: index.php");
    exit;
}

$balanceStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(remain_qty), 0) AS all_balance,
        COALESCE(SUM(CASE
            WHEN remain_qty > 0
             AND (expiry_date IS NULL OR expiry_date >= CURDATE())
            THEN remain_qty ELSE 0
        END), 0) AS usable_balance,
        COALESCE(SUM(CASE
            WHEN remain_qty > 0
             AND expiry_date IS NOT NULL
             AND expiry_date < CURDATE()
            THEN remain_qty ELSE 0
        END), 0) AS expired_balance
    FROM product_lots
    WHERE product_id = ?
");
$balanceStmt->execute([$product_id]);
$balanceInfo = $balanceStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$currentBalance = (int)($balanceInfo['usable_balance'] ?? 0);
$allBalance = (int)($balanceInfo['all_balance'] ?? 0);
$expiredBalance = (int)($balanceInfo['expired_balance'] ?? 0);

$availableLotsStmt = $pdo->prepare("
    SELECT
        id,
        lot_no,
        lot_barcode,
        remain_qty,
        cost_price,
        received_date,
        expiry_date
    FROM product_lots
    WHERE product_id = ?
      AND remain_qty > 0
      AND (expiry_date IS NULL OR expiry_date >= CURDATE())
    ORDER BY received_date ASC, id ASC
");
$availableLotsStmt->execute([$product_id]);
$availableLots = $availableLotsStmt->fetchAll(PDO::FETCH_ASSOC);

$movementReasons = [
    'เบิกใช้ภายใน',
    'สินค้าชำรุด',
    'ของหาย',
    'คืนโรงงาน/ซัพพลายเออร์',
    'ตัวอย่างสินค้า',
    'โอนออก',
    'อื่น ๆ'
];

$form = [
    'movement_date' => date('Y-m-d'),
    'reason_type' => '',
    'out_qty' => '',
    'requester' => '',
    'document_no' => '',
    'note' => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form['movement_date'] = $_POST['movement_date'] ?? date('Y-m-d');
    $form['reason_type'] = trim($_POST['reason_type'] ?? '');
    $form['out_qty'] = $_POST['out_qty'] ?? '';
    $form['requester'] = trim($_POST['requester'] ?? '');
    $form['document_no'] = trim($_POST['document_no'] ?? '');
    $form['note'] = trim($_POST['note'] ?? '');

    $movement_date = $form['movement_date'];
    $reason_type = $form['reason_type'];
    $out_qty = (int)$form['out_qty'];
    $requester = $form['requester'];
    $document_no = $form['document_no'];
    $note = $form['note'];

    if ($movement_date === '') {
        $error = "กรุณาเลือกวันที่จ่ายออก";
    } elseif ($reason_type === '') {
        $error = "กรุณาเลือกประเภทการจ่ายออก";
    } elseif (!in_array($reason_type, $movementReasons, true)) {
        $error = "ประเภทการจ่ายออกไม่ถูกต้อง";
    } elseif ($out_qty <= 0) {
        $error = "กรุณากรอกจำนวนจ่ายออกให้ถูกต้อง";
    } elseif ($out_qty > $currentBalance) {
        $error = "จ่ายออกไม่ได้ เพราะ LOT ที่พร้อมใช้มีคงเหลือแค่ " . number_format($currentBalance, 0);
    } elseif ($note === '') {
        $error = "กรุณากรอกหมายเหตุ เพื่อให้ตรวจสอบย้อนหลังได้";
    } else {
        try {
            $pdo->beginTransaction();

            $lockBalanceStmt = $pdo->prepare("
                SELECT COALESCE(SUM(remain_qty), 0)
                FROM product_lots
                WHERE product_id = ?
                  AND remain_qty > 0
                  AND (expiry_date IS NULL OR expiry_date >= CURDATE())
                FOR UPDATE
            ");
            $lockBalanceStmt->execute([$product_id]);
            $lockedBalance = (int)$lockBalanceStmt->fetchColumn();

            if ($out_qty > $lockedBalance) {
                throw new Exception("จ่ายออกไม่ได้ เพราะยอดคงเหลือมีการเปลี่ยนแปลง เหลือพร้อมใช้ " . number_format($lockedBalance, 0));
            }

            $remainToCut = $out_qty;
            $usedLots = [];
            $totalCost = 0;

            $lotsStmt = $pdo->prepare("
                SELECT *
                FROM product_lots
                WHERE product_id = ?
                  AND remain_qty > 0
                  AND (expiry_date IS NULL OR expiry_date >= CURDATE())
                ORDER BY received_date ASC, id ASC
                FOR UPDATE
            ");
            $lotsStmt->execute([$product_id]);
            $lots = $lotsStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($lots as $lot) {
                if ($remainToCut <= 0) {
                    break;
                }

                $cutQty = min($remainToCut, (int)$lot['remain_qty']);
                $costPrice = (float)$lot['cost_price'];
                $cutCost = $cutQty * $costPrice;

                $updateLot = $pdo->prepare("
                    UPDATE product_lots
                    SET remain_qty = remain_qty - ?
                    WHERE id = ?
                      AND remain_qty >= ?
                ");
                $updateLot->execute([$cutQty, $lot['id'], $cutQty]);

                if ($updateLot->rowCount() !== 1) {
                    throw new Exception("ตัด LOT {$lot['lot_no']} ไม่สำเร็จ กรุณาลองใหม่อีกครั้ง");
                }

                $usedLots[] = [
                    'lot_id' => (int)$lot['id'],
                    'lot_no' => $lot['lot_no'],
                    'qty' => $cutQty,
                    'cost_price' => $costPrice,
                    'total_cost' => $cutCost
                ];

                $totalCost += $cutCost;
                $remainToCut -= $cutQty;
            }

            if ($remainToCut > 0) {
                throw new Exception("LOT ที่พร้อมใช้งานไม่พอ หรือมี LOT หมดอายุ");
            }

            $usedLotTexts = array_map(function ($item) {
                return $item['lot_no'] . " จำนวน " . $item['qty'];
            }, $usedLots);

            $description = "ตัดสต๊อกนอกการขาย - " . $reason_type;
            $noteParts = [];

            if ($document_no !== '') {
                $noteParts[] = "เลขเอกสาร: " . $document_no;
            }

            if ($requester !== '') {
                $noteParts[] = "ผู้เบิก/ผู้รับผิดชอบ: " . $requester;
            }

            $noteParts[] = "หมายเหตุ: " . $note;
            $noteParts[] = "ตัดจาก LOT: " . implode(", ", $usedLotTexts);

            $finalNote = implode(" | ", $noteParts);
            $avgCost = $out_qty > 0 ? $totalCost / $out_qty : 0;

            $columns = [
                'product_id',
                'movement_date',
                'description',
                'in_qty',
                'out_qty',
                'note',
                'movement_type'
            ];

            $placeholders = ['?', '?', '?', '0', '?', '?', "'OUT'"];
            $values = [
                $product_id,
                $movement_date,
                $description,
                $out_qty,
                $finalNote
            ];

            if (tableColumnExists($pdo, 'stock_movements', 'unit_cost')) {
                $columns[] = 'unit_cost';
                $placeholders[] = '?';
                $values[] = $avgCost;
            }

            if (tableColumnExists($pdo, 'stock_movements', 'total_cost')) {
                $columns[] = 'total_cost';
                $placeholders[] = '?';
                $values[] = $totalCost;
            }

            if (tableColumnExists($pdo, 'stock_movements', 'unit_price')) {
                $columns[] = 'unit_price';
                $placeholders[] = '?';
                $values[] = 0;
            }

            if (tableColumnExists($pdo, 'stock_movements', 'total_price')) {
                $columns[] = 'total_price';
                $placeholders[] = '?';
                $values[] = 0;
            }

            $moveSql = "
                INSERT INTO stock_movements
                (" . implode(', ', $columns) . ")
                VALUES (" . implode(', ', $placeholders) . ")
            ";

            $stmt = $pdo->prepare($moveSql);
            $stmt->execute($values);

            syncProductQtyFromLots($pdo, $product_id);

            saveLog(
                $pdo,
                "จ่ายออก",
                "สินค้า {$product['code']} {$product['name']} | ประเภท {$reason_type} | จำนวน {$out_qty} | " . implode(", ", $usedLotTexts)
            );

            $pdo->commit();

            header("Location: stock_card.php?product_id=" . $product_id . "&stock_out=1");
            exit;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = "บันทึกไม่สำเร็จ: " . $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>ตัดสต๊อกนอกการขาย</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background: #f3f4f6;
    color: #111827;
    font-family: "Segoe UI", Tahoma, sans-serif;
}
.main-content {
    padding: 28px;
}
.page-wrap {
    max-width: 980px;
    margin: auto;
}
.header-box {
    background: linear-gradient(135deg, #7f1d1d, #991b1b);
    color: white;
    border-radius: 18px;
    padding: 24px 28px;
    margin-bottom: 18px;
    box-shadow: 0 14px 34px rgba(127, 29, 29, .22);
}
.header-box h1 {
    font-size: 28px;
    font-weight: 800;
    margin: 0 0 8px;
}
.header-box .meta {
    color: #fee2e2;
    line-height: 1.7;
}
.warning-box {
    background: #fff7ed;
    border: 1px solid #fed7aa;
    color: #9a3412;
    border-radius: 14px;
    padding: 14px 16px;
    margin-bottom: 18px;
    line-height: 1.7;
}
.form-card, .side-card {
    background: #ffffff;
    border: 1px solid #e5e7eb;
    border-radius: 18px;
    padding: 22px;
    box-shadow: 0 8px 22px rgba(15, 23, 42, .06);
}
.balance-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 12px;
    margin-bottom: 18px;
}
.balance-card {
    background: #f9fafb;
    border: 1px solid #e5e7eb;
    border-radius: 14px;
    padding: 14px;
}
.balance-label {
    color: #6b7280;
    font-size: 13px;
    margin-bottom: 6px;
}
.balance-number {
    font-size: 25px;
    font-weight: 800;
}
.green { color: #059669; }
.red { color: #dc2626; }
.dark { color: #111827; }
label, .form-label {
    font-weight: 700;
    margin-bottom: 6px;
    color: #374151;
}
.form-control, .form-select {
    border-radius: 12px;
    padding: 10px 13px;
    border: 1px solid #d1d5db;
}
.form-control:focus, .form-select:focus {
    border-color: #dc2626;
    box-shadow: 0 0 0 4px rgba(220, 38, 38, .10);
}
.btn {
    border-radius: 12px;
    padding: 10px 16px;
    font-weight: 700;
}
.preview-box {
    background: #f8fafc;
    border: 1px dashed #cbd5e1;
    border-radius: 14px;
    padding: 14px;
    margin-top: 14px;
}
.preview-row {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 6px 0;
    border-bottom: 1px solid #e5e7eb;
}
.preview-row:last-child {
    border-bottom: 0;
}
.preview-value {
    font-weight: 800;
}
.lot-list {
    max-height: 270px;
    overflow-y: auto;
    border: 1px solid #e5e7eb;
    border-radius: 14px;
}
.lot-item {
    padding: 11px 13px;
    border-bottom: 1px solid #e5e7eb;
}
.lot-item:last-child {
    border-bottom: 0;
}
.lot-no {
    font-weight: 800;
    color: #3730a3;
}
.small-muted {
    color: #6b7280;
    font-size: 13px;
}
@media (max-width: 900px) {
    .balance-grid {
        grid-template-columns: 1fr;
    }
    .main-content {
        padding: 18px;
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

<div class="col-md-10 main-content">
<div class="page-wrap">

<div class="header-box">
    <h1>ตัดสต๊อกนอกการขาย</h1>
    <div class="meta">
        ใช้สำหรับของเสีย สินค้าชำรุด เบิกใช้ภายใน ของหาย คืนโรงงาน หรือโอนออก ไม่ใช่การขายสินค้า<br>
        สินค้า: <?= htmlspecialchars($product['name']) ?> | รหัสสินค้า: <?= htmlspecialchars($product['code']) ?>
    </div>
</div>

<div class="warning-box">
    <b>ข้อควรระวัง:</b> หน้านี้จะตัดจำนวนสินค้าออกจาก LOT จริงทันที โดยระบบจะตัด LOT เก่าก่อนแบบ FIFO และไม่ตัด LOT ที่หมดอายุแล้ว<br>
    ถ้าเป็นการขายสินค้า ให้ไปที่เมนู <b>ขายสินค้า / ออกบิล</b> แทน เพื่อให้ระบบออกบิลและคำนวณกำไรให้ถูกต้อง
</div>

<?php if ($error): ?>
    <div class="alert alert-danger">
        <?= htmlspecialchars($error) ?>
    </div>
<?php endif; ?>

<div class="balance-grid">
    <div class="balance-card">
        <div class="balance-label">คงเหลือทั้งหมดจาก LOT</div>
        <div class="balance-number dark"><?= number_format($allBalance, 0) ?></div>
    </div>

    <div class="balance-card">
        <div class="balance-label">LOT ที่พร้อมตัดออก</div>
        <div class="balance-number green"><?= number_format($currentBalance, 0) ?></div>
    </div>

    <div class="balance-card">
        <div class="balance-label">ค้างใน LOT หมดอายุ</div>
        <div class="balance-number red"><?= number_format($expiredBalance, 0) ?></div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="form-card">
            <form method="post" id="stockOutForm" onsubmit="return confirmStockOut();">

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">วันที่จ่ายออก</label>
                        <input class="form-control" type="date" name="movement_date" value="<?= htmlspecialchars($form['movement_date']) ?>" required>
                    </div>

                    <div class="col-md-6 mb-3">
                        <label class="form-label">ประเภทการจ่ายออก</label>
                        <select class="form-select" name="reason_type" id="reason_type" required>
                            <option value="">เลือกประเภท</option>
                            <?php foreach ($movementReasons as $reason): ?>
                                <option value="<?= htmlspecialchars($reason) ?>" <?= $form['reason_type'] === $reason ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($reason) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">จำนวนจ่ายออก</label>
                        <input
                            class="form-control"
                            type="number"
                            name="out_qty"
                            id="out_qty"
                            min="1"
                            step="1"
                            max="<?= $currentBalance ?>"
                            value="<?= htmlspecialchars((string)$form['out_qty']) ?>"
                            required
                            oninput="updatePreview()"
                        >
                        <small class="text-muted">ห้ามจ่ายออกเกิน LOT ที่พร้อมตัดออก</small>
                    </div>

                    <div class="col-md-6 mb-3">
                        <label class="form-label">ผู้เบิก / ผู้รับผิดชอบ</label>
                        <input
                            class="form-control"
                            name="requester"
                            id="requester"
                            value="<?= htmlspecialchars($form['requester']) ?>"
                            placeholder="เช่น คุณสมชาย / แผนกผลิต"
                        >
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">เลขเอกสารอ้างอิง</label>
                    <input
                        class="form-control"
                        name="document_no"
                        id="document_no"
                        value="<?= htmlspecialchars($form['document_no']) ?>"
                        placeholder="เช่น OUT-20260629-001 หรือเลขใบเบิก"
                    >
                    <small class="text-muted">เว้นว่างได้ ถ้ายังไม่มีเลขเอกสาร</small>
                </div>

                <div class="mb-3">
                    <label class="form-label">หมายเหตุ / เหตุผลเพิ่มเติม</label>
                    <textarea
                        class="form-control"
                        name="note"
                        id="note"
                        rows="4"
                        placeholder="เช่น สินค้าชำรุดจากการขนส่ง / เบิกไปใช้จัดกิจกรรม / คืนของให้โรงงาน"
                        required
                    ><?= htmlspecialchars($form['note']) ?></textarea>
                    <small class="text-muted">บังคับกรอก เพื่อให้ตรวจสอบย้อนหลังได้</small>
                </div>

                <div class="preview-box">
                    <div class="preview-row">
                        <span>คงเหลือก่อนจ่ายออก</span>
                        <span class="preview-value" id="beforeQty"><?= number_format($currentBalance, 0) ?></span>
                    </div>
                    <div class="preview-row">
                        <span>จำนวนที่จะจ่ายออก</span>
                        <span class="preview-value red" id="cutQtyPreview">0</span>
                    </div>
                    <div class="preview-row">
                        <span>คงเหลือหลังจ่ายออก</span>
                        <span class="preview-value green" id="afterQtyPreview"><?= number_format($currentBalance, 0) ?></span>
                    </div>
                </div>

                <div class="d-flex gap-2 flex-wrap mt-4">
                    <button class="btn btn-danger" <?= $currentBalance <= 0 ? 'disabled' : '' ?>>
                        บันทึกตัดสต๊อก
                    </button>

                    <a class="btn btn-secondary" href="stock_card.php?product_id=<?= $product_id ?>">
                        กลับ Stock Card
                    </a>
                </div>

            </form>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="side-card">
            <h5 class="fw-bold mb-2">LOT ที่จะถูกตัดแบบ FIFO</h5>
            <div class="small-muted mb-3">
                ระบบจะเริ่มตัดจาก LOT ที่รับเข้าก่อน และข้าม LOT หมดอายุ
            </div>

            <div class="lot-list">
                <?php if (count($availableLots) > 0): ?>
                    <?php foreach ($availableLots as $lot): ?>
                        <div class="lot-item">
                            <div class="lot-no"><?= htmlspecialchars($lot['lot_no']) ?></div>
                            <div class="small-muted">
                                คงเหลือ <?= number_format($lot['remain_qty'], 0) ?> ชิ้น |
                                รับเข้า <?= thaiDate($lot['received_date']) ?> |
                                หมดอายุ <?= thaiDate($lot['expiry_date']) ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="lot-item text-muted">
                        ไม่มี LOT ที่พร้อมตัดออก
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

</div>
</div>

</div>
</div>

<script>
const usableBalance = <?= (int)$currentBalance ?>;

function formatNumber(value) {
    return Number(value || 0).toLocaleString('th-TH');
}

function updatePreview() {
    const qtyInput = document.getElementById('out_qty');
    let qty = Number(qtyInput.value || 0);

    if (qty < 0) {
        qty = 0;
        qtyInput.value = '';
    }

    if (qty > usableBalance) {
        qty = usableBalance;
        qtyInput.value = usableBalance;
        alert('จำนวนจ่ายออกเกิน LOT ที่พร้อมตัดออก ระบบปรับให้เท่ากับยอดคงเหลือแล้ว');
    }

    const afterQty = Math.max(usableBalance - qty, 0);

    document.getElementById('cutQtyPreview').innerText = formatNumber(qty);
    document.getElementById('afterQtyPreview').innerText = formatNumber(afterQty);
}

function confirmStockOut() {
    const reason = document.getElementById('reason_type').value;
    const qty = Number(document.getElementById('out_qty').value || 0);
    const requester = document.getElementById('requester').value.trim() || '-';
    const documentNo = document.getElementById('document_no').value.trim() || '-';
    const note = document.getElementById('note').value.trim();

    if (!reason) {
        alert('กรุณาเลือกประเภทการจ่ายออก');
        return false;
    }

    if (qty <= 0) {
        alert('กรุณากรอกจำนวนจ่ายออกให้ถูกต้อง');
        return false;
    }

    if (qty > usableBalance) {
        alert('จำนวนจ่ายออกเกิน LOT ที่พร้อมตัดออก');
        return false;
    }

    if (!note) {
        alert('กรุณากรอกหมายเหตุ เพื่อให้ตรวจสอบย้อนหลังได้');
        return false;
    }

    const afterQty = usableBalance - qty;

    const message =
        'ยืนยันตัดสต๊อกนอกการขายใช่หรือไม่?\n\n' +
        'สินค้า: <?= addslashes($product['code'] . ' - ' . $product['name']) ?>\n' +
        'ประเภท: ' + reason + '\n' +
        'จำนวนจ่ายออก: ' + formatNumber(qty) + '\n' +
        'คงเหลือก่อนจ่ายออก: ' + formatNumber(usableBalance) + '\n' +
        'คงเหลือหลังจ่ายออก: ' + formatNumber(afterQty) + '\n' +
        'ผู้เบิก/ผู้รับผิดชอบ: ' + requester + '\n' +
        'เลขเอกสาร: ' + documentNo + '\n\n' +
        'เมื่อกดยืนยัน ระบบจะตัด LOT จริงทันทีและบันทึกประวัติไว้';

    return confirm(message);
}

updatePreview();
</script>

</body>
</html>
