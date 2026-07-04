<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin']);

require_once "db.php";

if (file_exists("log_helper.php")) {
    require_once "log_helper.php";
}

date_default_timezone_set('Asia/Bangkok');

/*
    backup.php
    กดแล้วดาวน์โหลดไฟล์ .sql ทันที

    หมายเหตุ Docker:
    - host mysql คือชื่อ service ใน docker-compose
    - user/root/password/database ต้องตรงกับ docker-compose ของระบบ
*/

$dbHost = "mysql";
$dbUser = "root";
$dbPass = "root";
$dbName = "warehouse";

$backupDir = __DIR__ . "/backups";

if (!is_dir($backupDir)) {
    mkdir($backupDir, 0775, true);
}

if (!is_writable($backupDir)) {
    http_response_code(500);
    echo "<h2>Backup ไม่สำเร็จ</h2>";
    echo "<p>โฟลเดอร์ backups ไม่สามารถเขียนไฟล์ได้</p>";
    echo "<p>Path: " . htmlspecialchars($backupDir) . "</p>";
    exit;
}

$filename = "uok_erp_backup_" . date("Y-m-d_H-i-s") . ".sql";
$backupPath = $backupDir . "/" . $filename;
$errorPath = $backupDir . "/backup_error_" . date("Y-m-d_H-i-s") . ".txt";

$mysqldumpPath = "/usr/bin/mysqldump";

if (!file_exists($mysqldumpPath)) {
    http_response_code(500);
    echo "<h2>Backup ไม่สำเร็จ</h2>";
    echo "<p>ไม่พบคำสั่ง mysqldump ที่ {$mysqldumpPath}</p>";
    echo "<p>ให้เข้า container app แล้วตรวจสอบด้วยคำสั่ง <code>which mysqldump</code></p>";
    exit;
}

/*
    ใช้ MYSQL_PWD แทน -p ใน command เพื่อลดการโชว์ password ใน process list
    --single-transaction ช่วย backup ตาราง InnoDB โดยไม่ล็อกตารางนาน
    --routines --triggers เก็บ Stored routines / triggers ถ้ามี
    --default-character-set=utf8mb4 กันภาษาไทยเพี้ยน
*/
$command =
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
    " > " . escapeshellarg($backupPath) .
    " 2> " . escapeshellarg($errorPath);

exec($command, $output, $returnCode);

$errorText = "";
if (file_exists($errorPath)) {
    $errorText = trim(file_get_contents($errorPath));
}

if ($returnCode !== 0) {
    if (file_exists($backupPath)) {
        @unlink($backupPath);
    }

    http_response_code(500);
    echo "<h2>Backup ไม่สำเร็จ</h2>";
    echo "<p>mysqldump ทำงานไม่สำเร็จ รหัสข้อผิดพลาด: " . htmlspecialchars($returnCode) . "</p>";

    if ($errorText !== "") {
        echo "<pre style='white-space:pre-wrap;background:#fee2e2;color:#991b1b;padding:12px;border-radius:8px;'>";
        echo htmlspecialchars($errorText);
        echo "</pre>";
    }

    echo "<p><a href='index.php'>กลับ Dashboard</a></p>";
    exit;
}

if (!file_exists($backupPath) || filesize($backupPath) <= 0) {
    http_response_code(500);
    echo "<h2>Backup ไม่สำเร็จ</h2>";
    echo "<p>ไฟล์ Backup ว่าง หรือไม่ถูกสร้าง</p>";

    if ($errorText !== "") {
        echo "<pre style='white-space:pre-wrap;background:#fee2e2;color:#991b1b;padding:12px;border-radius:8px;'>";
        echo htmlspecialchars($errorText);
        echo "</pre>";
    }

    echo "<p><a href='index.php'>กลับ Dashboard</a></p>";
    exit;
}

if (function_exists("saveLog")) {
    saveLog(
        $pdo,
        "Backup Database",
        "ผู้ใช้ " . ($_SESSION['username'] ?? '-') . " สำรองฐานข้อมูลเป็นไฟล์ {$filename}"
    );
}

/*
    ป้องกันปัญหา header already sent จาก buffer ที่อาจค้างอยู่
*/
if (ob_get_length()) {
    ob_end_clean();
}

header("Content-Type: application/sql; charset=utf-8");
header("Content-Disposition: attachment; filename=\"" . basename($filename) . "\"");
header("Content-Length: " . filesize($backupPath));
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

readfile($backupPath);
exit;
