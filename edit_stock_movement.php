<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse']);

require_once "db.php";
require_once "log_helper.php";

$id = $_GET['id'] ?? null;

if (!$id) {
    header("Location: index.php");
    exit;
}

$stmt = $pdo->prepare("
    SELECT stock_movements.*, products.name AS product_name, products.code AS product_code
    FROM stock_movements
    JOIN products ON stock_movements.product_id = products.id
    WHERE stock_movements.id = ?
");
$stmt->execute([$id]);
$movement = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$movement) {
    header("Location: index.php");
    exit;
}

$error = "";

if ($_POST) {
    $movement_date = $_POST['movement_date'];
    $description = trim($_POST['description']);
    $note = trim($_POST['note']);

    if ($movement_date == "") {
        $error = "กรุณาเลือกวันที่";
    } elseif ($description == "") {
        $error = "กรุณากรอกรายการ";
    } else {
        $update = $pdo->prepare("
            UPDATE stock_movements
            SET movement_date = ?,
                description = ?,
                note = ?
            WHERE id = ?
        ");

        $update->execute([
            $movement_date,
            $description,
            $note,
            $id
        ]);

        saveLog($pdo, "แก้ไขรายการคลังย่อย", "Movement ID: {$id}");

        header("Location: stock_card.php?product_id=" . $movement['product_id']);
        exit;
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>แก้ไขรายการคลังย่อย</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background: #f5f6f8;
    color: #111827;
}
.page-wrap {
    max-width: 760px;
}
.form-card {
    background: #ffffff;
    border: 1px solid #d1d5db;
    border-radius: 12px;
    padding: 24px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.04);
}
.page-title {
    font-size: 28px;
    font-weight: 600;
    margin-bottom: 4px;
}
.page-subtitle {
    color: #6b7280;
    font-size: 14px;
    margin-bottom: 20px;
}
label {
    font-weight: 500;
    margin-bottom: 6px;
}
.form-control {
    border-radius: 8px;
}
.btn {
    border-radius: 8px;
}
.readonly-box {
    background:#f9fafb;
    border:1px solid #e5e7eb;
    border-radius:8px;
    padding:10px 12px;
    font-weight:600;
}
.warning-box {
    background:#fff7ed;
    border:1px solid #fed7aa;
    color:#9a3412;
    border-radius:10px;
    padding:12px;
    font-size:14px;
    margin-bottom:18px;
}
</style>
</head>

<body>

<div class="container-fluid">
<div class="row">

<div class="col-md-2 p-0">
    <?php include 'sidebar.php'; ?>
</div>

<div class="col-md-10">
<div class="container page-wrap mt-4">

<div class="form-card">

<h1 class="page-title">แก้ไขรายการคลังย่อย</h1>

<div class="page-subtitle">
    สินค้า: <?= htmlspecialchars($movement['product_name']) ?><br>
    รหัสสินค้า: <?= htmlspecialchars($movement['product_code']) ?>
</div>

<div class="warning-box">
    ระบบนี้ใช้ LOT แล้ว จึงไม่ให้แก้จำนวนรับเข้า/จ่ายออกโดยตรง  
    ถ้าจำนวนผิด ให้ลบรายการนี้แล้วบันทึกรายการใหม่ เพื่อให้ LOT ถูกต้อง
</div>

<?php if ($error): ?>
    <div class="alert alert-danger">
        <?= htmlspecialchars($error) ?>
    </div>
<?php endif; ?>

<form method="post">

    <div class="mb-3">
        <label>วันที่</label>
        <input
            class="form-control"
            type="date"
            name="movement_date"
            value="<?= htmlspecialchars($movement['movement_date']) ?>"
            required
        >
    </div>

    <div class="mb-3">
        <label>รายการ</label>
        <input
            class="form-control"
            name="description"
            value="<?= htmlspecialchars($movement['description']) ?>"
            required
        >
    </div>

    <div class="row mb-3">
        <div class="col-md-6">
            <label>จำนวนรับเข้า</label>
            <div class="readonly-box">
                <?= number_format($movement['in_qty'], 0) ?>
            </div>
        </div>

        <div class="col-md-6">
            <label>จำนวนจ่ายออก</label>
            <div class="readonly-box">
                <?= number_format($movement['out_qty'], 0) ?>
            </div>
        </div>
    </div>

    <div class="mb-3">
        <label>หมายเหตุ</label>
        <textarea
            class="form-control"
            name="note"
            rows="3"
        ><?= htmlspecialchars($movement['note']) ?></textarea>
    </div>

    <div class="d-flex gap-2">
        <button class="btn btn-primary">
            บันทึกข้อมูล
        </button>

        <a class="btn btn-secondary"
           href="stock_card.php?product_id=<?= $movement['product_id'] ?>">
            กลับคลังย่อย
        </a>
    </div>

</form>

</div>

</div>
</div>

</div>
</div>

</body>
</html>