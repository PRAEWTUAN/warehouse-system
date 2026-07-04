<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin']);

require_once "db.php";

if (file_exists("log_helper.php")) {
    require_once "log_helper.php";
}

date_default_timezone_set('Asia/Bangkok');

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function failPage($title, $message, $detail = "") {
    http_response_code(400);
    ?>
    <!DOCTYPE html>
    <html lang="th">
    <head>
    <meta charset="utf-8">
    <title><?= e($title) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
    body{background:#f3f4f6;font-family:"Segoe UI",Tahoma,sans-serif;color:#111827;padding:28px}
    .box{max-width:860px;margin:auto;background:#fff;border:1px solid #e5e7eb;border-radius:18px;padding:24px;box-shadow:0 6px 18px rgba(15,23,42,.06)}
    pre{white-space:pre-wrap;background:#fee2e2;color:#991b1b;padding:14px;border-radius:12px}
    .btn{border-radius:10px;font-weight:800}
    </style>
    </head>
    <body>
    <div class="box">
        <h1 class="text-danger"><?= e($title) ?></h1>
        <p><?= e($message) ?></p>

        <?php if ($detail !== ""): ?>
            <pre><?= e($detail) ?></pre>
        <?php endif; ?>

        <a class="btn btn-secondary" href="restore.php">กลับหน้า Restore</a>
        <a class="btn btn-primary" href="index.php">กลับ Dashboard</a>
    </div>
    </body>
    </html>
    <?php
    exit;
}

function successPage($filename, $backupBeforeFile) {
    ?>
    <!DOCTYPE html>
    <html lang="th">
    <head>
    <meta charset="utf-8">
    <title>Restore สำเร็จ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
    body{background:#f3f4f6;font-family:"Segoe UI",Tahoma,sans-serif;color:#111827;padding:28px}
    .box{max-width:860px;margin:auto;background:#fff;border:1px solid #e5e7eb;border-radius:18px;padding:24px;box-shadow:0 6px 18px rgba(15,23,42,.06)}
    .success{background:#dcfce7;border:1px solid #bbf7d0;color:#166534;border-radius:14px;padding:14px 16px;line-height:1.7}
    .info{background:#f8fafc;border:1px solid #e5e7eb;border-radius:14px;padding:14px 16px;line-height:1.7;margin-top:14px}
    .btn{border-radius:10px;font-weight:800}
    </style>
    </head>
    <body>
    <div class="box">
        <h1 class="text-success">Restore Database สำเร็จ</h1>

        <div class="success">
            ระบบกู้คืนฐานข้อมูลจากไฟล์ <strong><?= e($filename) ?></strong> เรียบร้อยแล้ว
        </div>

        <?php if ($backupBeforeFile): ?>
            <div class="info">
                ระบบได้ Backup ฐานข้อมูลปัจจุบันก่อน Restore ไว้ที่ไฟล์:<br>
                <strong><?= e($backupBeforeFile) ?></strong>
            </div>
        <?php endif; ?>

        <div class="mt-3 d-flex gap-2 flex-wrap">
            <a class="btn btn-primary" href="index.php">กลับ Dashboard</a>
            <a class="btn btn-secondary" href="restore.php">กลับหน้า Restore</a>
        </div>
    </div>
    </body>
    </html>
    <?php
    exit;
}

$dbHost = "mysql";
$dbUser = "root";
$dbPass = "root";
$dbName = "warehouse";

$mysqlPath = "/usr/bin/mysql";
$mysqldumpPath = "/usr/bin/mysqldump";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: restore.php");
    exit;
}

$confirmText = trim($_POST['confirm_text'] ?? "");

if ($confirmText !== "RESTORE") {
    failPage("Restore ไม่สำเร็จ", "คำยืนยันไม่ถูกต้อง กรุณาพิมพ์ RESTORE");
}

if (!isset($_FILES['backup_file']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
    failPage("Restore ไม่สำเร็จ", "กรุณาเลือกไฟล์ Backup .sql");
}

$file = $_FILES['backup_file'];
$originalName = $file['name'] ?? "backup.sql";
$tmpName = $file['tmp_name'] ?? "";
$fileSize = (int)($file['size'] ?? 0);
$extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

if ($extension !== "sql") {
    failPage("Restore ไม่สำเร็จ", "รองรับเฉพาะไฟล์นามสกุล .sql เท่านั้น");
}

if ($fileSize <= 0) {
    failPage("Restore ไม่สำเร็จ", "ไฟล์ Backup ว่าง");
}

if ($fileSize > 200 * 1024 * 1024) {
    failPage("Restore ไม่สำเร็จ", "ไฟล์มีขนาดใหญ่เกิน 200MB");
}

if (!file_exists($mysqlPath)) {
    failPage("Restore ไม่สำเร็จ", "ไม่พบคำสั่ง mysql ที่ {$mysqlPath}", "ให้เข้า container app แล้วตรวจสอบด้วยคำสั่ง which mysql");
}

$restoreDir = __DIR__ . "/restores";
$backupDir = __DIR__ . "/backups";

if (!is_dir($restoreDir)) {
    mkdir($restoreDir, 0775, true);
}

if (!is_dir($backupDir)) {
    mkdir($backupDir, 0775, true);
}

if (!is_writable($restoreDir)) {
    failPage("Restore ไม่สำเร็จ", "โฟลเดอร์ restores ไม่สามารถเขียนไฟล์ได้", $restoreDir);
}

if (!is_writable($backupDir)) {
    failPage("Restore ไม่สำเร็จ", "โฟลเดอร์ backups ไม่สามารถเขียนไฟล์ได้", $backupDir);
}

$safeOriginalName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $originalName);
$restoreFileName = "restore_upload_" . date("Y-m-d_H-i-s") . "_" . $safeOriginalName;
$restorePath = $restoreDir . "/" . $restoreFileName;

if (!move_uploaded_file($tmpName, $restorePath)) {
    failPage("Restore ไม่สำเร็จ", "อัปโหลดไฟล์ไม่สำเร็จ");
}

/*
    Backup ฐานข้อมูลปัจจุบันก่อน Restore
*/
$backupBeforeFile = null;

if (file_exists($mysqldumpPath)) {
    $backupBeforeFile = "before_restore_" . date("Y-m-d_H-i-s") . ".sql";
    $backupBeforePath = $backupDir . "/" . $backupBeforeFile;
    $backupErrorPath = $backupDir . "/before_restore_error_" . date("Y-m-d_H-i-s") . ".txt";

    $backupCommand =
        "MYSQL_PWD=" . escapeshellarg($dbPass) . " " .
        escapeshellcmd($mysqldumpPath) .
        " --ssl=0" .
        " --single-transaction" .
        " --routines" .
        " --triggers" .
        " --default-character-set=utf8mb4" .
        " -h " . escapeshellarg($dbHost) .
        " -u " . escapeshellarg($dbUser) .
        " " . escapeshellarg($dbName) .
        " > " . escapeshellarg($backupBeforePath) .
        " 2> " . escapeshellarg($backupErrorPath);

    exec($backupCommand, $backupOutput, $backupReturnCode);

    if ($backupReturnCode !== 0 || !file_exists($backupBeforePath) || filesize($backupBeforePath) <= 0) {
        $backupError = file_exists($backupErrorPath) ? file_get_contents($backupErrorPath) : "";
        failPage(
            "Restore ถูกยกเลิก",
            "ระบบ Backup ฐานข้อมูลปัจจุบันก่อน Restore ไม่สำเร็จ จึงยกเลิกเพื่อความปลอดภัย",
            $backupError
        );
    }
}

/*
    Restore จากไฟล์ SQL
*/
$restoreErrorPath = $restoreDir . "/restore_error_" . date("Y-m-d_H-i-s") . ".txt";

$restoreCommand =
    "MYSQL_PWD=" . escapeshellarg($dbPass) . " " .
    escapeshellcmd($mysqlPath) .
    " --default-character-set=utf8mb4" .
    " -h " . escapeshellarg($dbHost) .
    " -u " . escapeshellarg($dbUser) .
    " " . escapeshellarg($dbName) .
    " < " . escapeshellarg($restorePath) .
    " 2> " . escapeshellarg($restoreErrorPath);

exec($restoreCommand, $restoreOutput, $restoreReturnCode);

$restoreError = file_exists($restoreErrorPath) ? trim(file_get_contents($restoreErrorPath)) : "";

if ($restoreReturnCode !== 0) {
    failPage(
        "Restore ไม่สำเร็จ",
        "คำสั่ง mysql ทำงานไม่สำเร็จ รหัสข้อผิดพลาด: {$restoreReturnCode}",
        $restoreError
    );
}

if (function_exists("saveLog")) {
    saveLog(
        $pdo,
        "Restore Database",
        "ผู้ใช้ " . ($_SESSION['username'] ?? '-') . " Restore ฐานข้อมูลจากไฟล์ {$originalName}"
    );
}

successPage($originalName, $backupBeforeFile);
