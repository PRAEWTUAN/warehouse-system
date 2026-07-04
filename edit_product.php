<?php

require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin','warehouse']);

require_once "db.php";

$id = $_GET['id'] ?? 0;

$stmt = $pdo->prepare("
    SELECT *
    FROM products
    WHERE id = ?
");
$stmt->execute([$id]);

$product = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$product) {
    header("Location:index.php");
    exit;
}

if ($_POST) {

    $code = trim($_POST['code'] ?? '');
    $name = trim($_POST['name'] ?? '');
    $min_stock = $_POST['min_stock'] ?? 0;

    if ($code == "" || $name == "") {
        $error = "กรุณากรอกข้อมูลให้ครบ";
    } else {

        $update = $pdo->prepare("
            UPDATE products
            SET
                code = ?,
                name = ?,
                min_stock = ?
            WHERE id = ?
        ");

        $update->execute([
            $code,
            $name,
            $min_stock,
            $id
        ]);

        header("Location:index.php");
        exit;
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>แก้ไขสินค้า</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background: #f5f6f8;
}

.form-card {
    background: #fff;
    border: 1px solid #ddd;
    border-radius: 8px;
    padding: 24px;
    max-width: 700px;
}

label {
    font-weight: 600;
    margin-bottom: 6px;
}
</style>

</head>

<body>

<div class="container mt-4">

    <h2 class="mb-4">แก้ไขสินค้า</h2>

    <div class="form-card">

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <form method="post">

            <div class="mb-3">
                <label>รหัสสินค้า</label>
                <input
                    class="form-control"
                    name="code"
                    value="<?= htmlspecialchars($product['code']) ?>"
                    required>
            </div>

            <div class="mb-3">
                <label>ชื่อสินค้า</label>
                <input
                    class="form-control"
                    name="name"
                    value="<?= htmlspecialchars($product['name']) ?>"
                    required>
            </div>

            <div class="mb-3">
                <label>จำนวนขั้นต่ำแจ้งเตือน</label>
                <input
                    class="form-control"
                    type="number"
                    min="0"
                    name="min_stock"
                    value="<?= htmlspecialchars($product['min_stock'] ?? 0) ?>">
            </div>

            <button class="btn btn-primary">
                บันทึกข้อมูล
            </button>

            <a class="btn btn-secondary" href="index.php">
                กลับ Dashboard
            </a>

        </form>

    </div>

</div>

</body>
</html>