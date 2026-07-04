<?php
require_once "db.php";

$message = "";
$error = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $username = trim($_POST['username'] ?? '');
    $note = trim($_POST['note'] ?? '');

    if ($username == "") {
        $error = "กรุณากรอก Username";
    } else {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            $error = "ไม่พบชื่อผู้ใช้นี้";
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO password_reset_requests (username, note)
                VALUES (?, ?)
            ");
            $stmt->execute([$username, $note]);

            $message = "ส่งคำขอรีเซ็ตรหัสผ่านแล้ว กรุณารอแอดมินยืนยัน";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <title>ลืมรหัสผ่าน | U.OK ERP</title>
    <style>
        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: linear-gradient(135deg, #111827, #24364d);
            height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
        }

        .box {
            width: 380px;
            background: #ffffff;
            padding: 35px;
            border-radius: 18px;
            box-shadow: 0 20px 50px rgba(0,0,0,0.25);
        }

        h2 {
            text-align: center;
            margin-bottom: 8px;
            color: #111827;
        }

        .desc {
            text-align: center;
            color: #6b7280;
            font-size: 14px;
            margin-bottom: 25px;
        }

        label {
            display: block;
            margin-top: 15px;
            margin-bottom: 6px;
            color: #111827;
            font-size: 14px;
        }

        input, textarea {
            width: 100%;
            padding: 12px;
            border-radius: 10px;
            border: 1px solid #d1d5db;
            box-sizing: border-box;
            font-size: 14px;
        }

        textarea {
            min-height: 90px;
            resize: vertical;
        }

        button {
            width: 100%;
            margin-top: 20px;
            padding: 13px;
            border: none;
            border-radius: 10px;
            background: #2563eb;
            color: white;
            font-weight: bold;
            font-size: 15px;
            cursor: pointer;
        }

        button:hover {
            background: #1d4ed8;
        }

        .error {
            background: #f8d7da;
            color: #842029;
            padding: 12px;
            border-radius: 10px;
            margin-bottom: 15px;
            font-size: 14px;
        }

        .success {
            background: #d1e7dd;
            color: #0f5132;
            padding: 12px;
            border-radius: 10px;
            margin-bottom: 15px;
            font-size: 14px;
        }

        .back {
            display: block;
            text-align: center;
            margin-top: 18px;
            color: #2563eb;
            text-decoration: none;
            font-size: 14px;
        }

        .back:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>

<div class="box">
    <h2>ลืมรหัสผ่าน</h2>
    <div class="desc">ส่งคำขอให้แอดมินยืนยันการเปลี่ยนรหัสผ่าน</div>

    <?php if ($error): ?>
        <div class="error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <?php if ($message): ?>
        <div class="success"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <form method="post">
        <label>Username</label>
        <input type="text" name="username" required>

        <label>หมายเหตุ</label>
        <textarea name="note" placeholder="เช่น ลืมรหัสผ่าน ต้องการให้แอดมินรีเซ็ต"></textarea>

        <button type="submit">ส่งคำขอรีเซ็ตรหัสผ่าน</button>
    </form>

    <a class="back" href="login.php">กลับไปหน้าเข้าสู่ระบบ</a>
</div>

</body>
</html>