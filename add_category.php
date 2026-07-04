<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse']);

require_once "db.php";
require_once "log_helper.php";

$error = "";
$success = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $name = trim($_POST['name'] ?? '');

    if ($name === "") {
        $error = "กรุณากรอกชื่อหมวดหมู่สินค้า";
    } else {
        // ตรวจสอบชื่อหมวดหมู่ซ้ำ
        $checkStmt = $pdo->prepare("
            SELECT COUNT(*) 
            FROM categories 
            WHERE name = ?
        ");
        $checkStmt->execute([$name]);
        $exists = $checkStmt->fetchColumn();

        if ($exists > 0) {
            $error = "มีหมวดหมู่นี้อยู่ในระบบแล้ว";
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO categories (name)
                VALUES (?)
            ");
            $stmt->execute([$name]);

            saveLog($pdo, "เพิ่มหมวดหมู่", "ชื่อหมวดหมู่: {$name}");

            header("Location: categories.php");
            exit;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <title>เพิ่มหมวดหมู่สินค้า</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <style>
        * {
            box-sizing: border-box;
            font-family: "Segoe UI", Tahoma, sans-serif;
        }

        body {
            margin: 0;
            background: #f4f7fb;
            color: #111827;
        }

        /* แก้ปัญหา sidebar กินเต็มจอ */
        .sidebar,
        .sidebar-modern,
        aside {
            position: fixed !important;
            top: 0 !important;
            left: 0 !important;
            width: 260px !important;
            height: 100vh !important;
            overflow-y: auto !important;
            z-index: 1000 !important;
        }

        .main-content {
            margin-left: 260px;
            min-height: 100vh;
            padding: 32px;
        }

        .page-header {
            margin-bottom: 24px;
        }

        .page-header h1 {
            margin: 0;
            font-size: 30px;
            font-weight: 800;
            color: #111827;
        }

        .page-header p {
            margin: 8px 0 0;
            font-size: 15px;
            color: #6b7280;
        }

        .card {
            width: 100%;
            max-width: 680px;
            background: #ffffff;
            border-radius: 18px;
            padding: 28px;
            box-shadow: 0 12px 35px rgba(15, 23, 42, 0.08);
            border: 1px solid #e5e7eb;
        }

        .alert {
            padding: 14px 16px;
            border-radius: 12px;
            margin-bottom: 18px;
            font-size: 15px;
            font-weight: 600;
        }

        .alert-error {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }

        .form-group {
            margin-bottom: 22px;
        }

        label {
            display: block;
            font-size: 15px;
            font-weight: 700;
            margin-bottom: 8px;
            color: #374151;
        }

        input[type="text"] {
            width: 100%;
            height: 50px;
            padding: 0 15px;
            border: 1px solid #d1d5db;
            border-radius: 12px;
            font-size: 16px;
            outline: none;
            background: #ffffff;
            transition: 0.2s;
        }

        input[type="text"]:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.12);
        }

        .hint {
            margin-top: 8px;
            font-size: 13px;
            color: #6b7280;
        }

        .button-row {
            display: flex;
            gap: 12px;
            margin-top: 26px;
        }

        .btn {
            height: 46px;
            padding: 0 22px;
            border-radius: 12px;
            border: none;
            cursor: pointer;
            font-size: 15px;
            font-weight: 700;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: 0.2s;
        }

        .btn-primary {
            background: #2563eb;
            color: #ffffff;
        }

        .btn-primary:hover {
            background: #1d4ed8;
        }

        .btn-secondary {
            background: #e5e7eb;
            color: #374151;
        }

        .btn-secondary:hover {
            background: #d1d5db;
        }

        .info-box {
            margin-top: 24px;
            padding: 16px;
            background: #f9fafb;
            border: 1px dashed #d1d5db;
            border-radius: 14px;
            font-size: 14px;
            color: #4b5563;
            line-height: 1.7;
        }

        .info-box strong {
            color: #111827;
        }

        @media (max-width: 900px) {
            .sidebar,
            .sidebar-modern,
            aside {
                position: relative !important;
                width: 100% !important;
                height: auto !important;
            }

            .main-content {
                margin-left: 0;
                padding: 18px;
            }

            .button-row {
                flex-direction: column;
            }

            .btn {
                width: 100%;
            }
        }
    </style>
</head>
<body>

<?php include "sidebar.php"; ?>

<div class="main-content">

    <div class="page-header">
        <h1>เพิ่มหมวดหมู่สินค้า</h1>
        <p>ใช้สำหรับจัดกลุ่มสินค้า เช่น เครื่องดื่ม ขนม ของใช้ หรือสมุนไพร</p>
    </div>

    <div class="card">

        <?php if ($error !== ""): ?>
            <div class="alert alert-error">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <form method="post">

            <div class="form-group">
                <label for="name">ชื่อหมวดหมู่สินค้า</label>

                <input 
                    type="text" 
                    id="name" 
                    name="name"
                    placeholder="เช่น เครื่องดื่ม, ขนม, ของใช้"
                    value="<?= htmlspecialchars($_POST['name'] ?? '') ?>"
                    autofocus
                >

                <div class="hint">
                    แนะนำให้ตั้งชื่อสั้น เข้าใจง่าย และไม่ซ้ำกับหมวดหมู่เดิม
                </div>
            </div>

            <div class="button-row">
                <button type="submit" class="btn btn-primary">
                    บันทึกหมวดหมู่
                </button>

                <a href="categories.php" class="btn btn-secondary">
                    กลับหน้าหมวดหมู่
                </a>
            </div>

        </form>

        <div class="info-box">
            <strong>คำแนะนำ:</strong><br>
            หลังจากเพิ่มหมวดหมู่แล้ว สามารถนำหมวดหมู่นี้ไปใช้ตอนเพิ่มสินค้า เพื่อช่วยให้ค้นหาและจัดการสินค้าได้ง่ายขึ้น
        </div>

    </div>

</div>

</body>
</html>