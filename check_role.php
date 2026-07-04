<?php

function allowRoles($roles)
{
    if (!isset($_SESSION['role'])) {
        header("Location: login.php");
        exit;
    }

    if (!in_array($_SESSION['role'], $roles)) {
        echo "<h2>ไม่มีสิทธิ์เข้าหน้านี้</h2>";
        echo "<a href='index.php'>กลับหน้าแรก</a>";
        exit;
    }
}