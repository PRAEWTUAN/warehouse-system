<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin']);

date_default_timezone_set('Asia/Bangkok');
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>Restore Database | U.OK ERP</title>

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
    max-width:920px;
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
    background:linear-gradient(135deg,#991b1b,#dc2626);
    color:#ffffff;
    border-radius:18px;
    padding:22px;
    margin-bottom:14px;
    box-shadow:0 10px 26px rgba(220,38,38,.18);
}

.page-title {
    font-size:30px;
    font-weight:900;
    margin:0;
}

.page-subtitle {
    color:#fee2e2;
    margin-top:4px;
    font-size:14px;
}

.card-box {
    background:#ffffff;
    border:1px solid #e5e7eb;
    border-radius:18px;
    padding:22px;
    box-shadow:0 6px 18px rgba(15,23,42,.05);
}

.warning-box {
    background:#fff7ed;
    border:1px solid #fed7aa;
    color:#9a3412;
    border-radius:14px;
    padding:14px 16px;
    line-height:1.65;
    margin-bottom:16px;
}

.danger-box {
    background:#fee2e2;
    border:1px solid #fecaca;
    color:#991b1b;
    border-radius:14px;
    padding:14px 16px;
    line-height:1.65;
    margin-bottom:16px;
}

.info-grid {
    display:grid;
    grid-template-columns:repeat(3,1fr);
    gap:10px;
    margin-bottom:16px;
}

.info-item {
    background:#f8fafc;
    border:1px solid #e5e7eb;
    border-radius:14px;
    padding:13px 14px;
}

.info-label {
    color:#64748b;
    font-size:12px;
    font-weight:800;
}

.info-value {
    font-size:15px;
    font-weight:900;
    margin-top:3px;
}

.form-label {
    font-weight:800;
    margin-bottom:6px;
    font-size:14px;
}

.form-control {
    border-radius:10px;
    min-height:42px;
}

.btn {
    border-radius:10px;
    font-weight:800;
}

.actions {
    display:flex;
    gap:8px;
    flex-wrap:wrap;
    margin-top:16px;
}

.help {
    color:#6b7280;
    font-size:12px;
    margin-top:5px;
}

@media(max-width:900px) {
    .main {
        padding:16px;
    }

    .info-grid {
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
        <a href="index.php">ภาพรวมคลังสินค้า</a> / 
        ผู้ดูแลระบบ / 
        Restore Database
    </div>

    <div class="page-header">
        <h1 class="page-title">Restore Database</h1>
        <div class="page-subtitle">
            กู้คืนฐานข้อมูลจากไฟล์ Backup .sql
        </div>
    </div>

    <div class="danger-box">
        <strong>คำเตือนสำคัญ:</strong><br>
        การ Restore อาจเขียนทับข้อมูลปัจจุบันในระบบ เช่น สินค้า LOT การขาย ลูกค้า ผู้ใช้ และรายงาน
        ควรทำเฉพาะเมื่อมั่นใจว่าไฟล์ Backup ถูกต้อง
    </div>

    <div class="warning-box">
        <strong>ก่อน Restore ควรทำอะไร?</strong><br>
        1. Backup ฐานข้อมูลปัจจุบันก่อนทุกครั้ง<br>
        2. ตรวจสอบว่าไฟล์ที่เลือกเป็นไฟล์ `.sql` จากระบบนี้<br>
        3. ห้ามปิดหน้าเว็บระหว่าง Restore
    </div>

    <div class="info-grid">
        <div class="info-item">
            <div class="info-label">ชนิดไฟล์ที่รองรับ</div>
            <div class="info-value">.sql</div>
        </div>

        <div class="info-item">
            <div class="info-label">สิทธิ์ที่ใช้งานได้</div>
            <div class="info-value">Admin เท่านั้น</div>
        </div>

        <div class="info-item">
            <div class="info-label">คำยืนยัน</div>
            <div class="info-value">RESTORE</div>
        </div>
    </div>

    <div class="card-box">

        <form method="post"
              action="restore_process.php"
              enctype="multipart/form-data"
              onsubmit="return confirmRestore();">

            <div class="mb-3">
                <label class="form-label">เลือกไฟล์ Backup .sql</label>
                <input
                    class="form-control"
                    type="file"
                    name="backup_file"
                    accept=".sql"
                    required>
                <div class="help">
                    เลือกไฟล์ Backup ที่ดาวน์โหลดจากหน้า Backup Database เท่านั้น
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label">
                    พิมพ์คำว่า RESTORE เพื่อยืนยัน
                </label>
                <input
                    class="form-control"
                    type="text"
                    name="confirm_text"
                    id="confirm_text"
                    placeholder="RESTORE"
                    autocomplete="off"
                    required>
                <div class="help">
                    ระบบจะไม่ Restore ถ้าพิมพ์คำยืนยันไม่ตรง
                </div>
            </div>

            <div class="actions">
                <button class="btn btn-danger" type="submit">
                    Restore Database
                </button>

                <a class="btn btn-outline-secondary" href="index.php">
                    ยกเลิก / กลับ Dashboard
                </a>

                <a class="btn btn-success" href="backup.php">
                    Backup ก่อน Restore
                </a>
            </div>

        </form>

    </div>

</div>
</div>

</div>
</div>

<script>
function confirmRestore() {
    const confirmText = document.getElementById("confirm_text").value.trim();

    if (confirmText !== "RESTORE") {
        alert("กรุณาพิมพ์คำว่า RESTORE ให้ถูกต้อง");
        document.getElementById("confirm_text").focus();
        return false;
    }

    return confirm(
        "ยืนยัน Restore Database ใช่หรือไม่?\\n\\n" +
        "คำเตือน: ข้อมูลปัจจุบันอาจถูกเขียนทับจากไฟล์ Backup ที่เลือก\\n" +
        "ควร Backup ข้อมูลปัจจุบันก่อนทำรายการ"
    );
}
</script>

</body>
</html>
