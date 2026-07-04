<?php
$role = $_SESSION['role'] ?? '';
$username = $_SESSION['username'] ?? '';

$currentPage = basename($_SERVER['PHP_SELF']);

$resetPendingCount = 0;

if ($role === 'admin') {
    require_once "db.php";

    try {
        $stmt = $pdo->query("
            SELECT COUNT(*)
            FROM password_reset_requests
            WHERE status = 'pending'
        ");
        $resetPendingCount = (int)$stmt->fetchColumn();
    } catch (Exception $e) {
        $resetPendingCount = 0;
    }
}

if (!function_exists('activeMenu')) {
    function activeMenu($pages) {
        global $currentPage;
        return in_array($currentPage, $pages, true) ? 'active' : '';
    }
}

function showFor($allowedRoles) {
    global $role;
    return in_array($role, $allowedRoles, true);
}
?>

<style>
.sidebar-modern {
    min-height: 100vh;
    max-height: 100vh;
    overflow-y: auto;
    background: #0f172a;
    color: #f8fafc;
    padding: 22px 16px;
    position: sticky;
    top: 0;
}

.sidebar-modern::-webkit-scrollbar {
    width: 6px;
}
.sidebar-modern::-webkit-scrollbar-thumb {
    background: rgba(148,163,184,.35);
    border-radius: 999px;
}

.sidebar-brand {
    margin-bottom: 18px;
}
.sidebar-logo {
    font-size: 22px;
    font-weight: 800;
    letter-spacing: .4px;
}
.sidebar-subtitle {
    font-size: 12px;
    color: #94a3b8;
    margin-top: 2px;
}

.sidebar-user {
    background: rgba(255,255,255,.06);
    border: 1px solid rgba(255,255,255,.08);
    border-radius: 14px;
    padding: 14px;
    margin-bottom: 14px;
}
.sidebar-user-name {
    font-weight: 700;
    font-size: 14px;
}
.sidebar-user-role {
    color: #94a3b8;
    font-size: 12px;
    margin-top: 3px;
}

.sidebar-actions {
    display: grid;
    gap: 8px;
    margin-bottom: 20px;
}
.sidebar-action-btn {
    border-radius: 10px;
    padding: 9px 10px;
    font-size: 14px;
    font-weight: 700;
}

.sidebar-section {
    font-size: 11px;
    color: #94a3b8;
    margin: 22px 0 8px;
    text-transform: uppercase;
    letter-spacing: .08em;
    font-weight: 800;
}

.sidebar-link {
    display: flex;
    align-items: center;
    gap: 10px;
    color: #cbd5e1;
    text-decoration: none;
    padding: 10px 12px;
    border-radius: 10px;
    margin-bottom: 5px;
    transition: .15s ease;
    font-size: 14px;
    font-weight: 600;
    line-height: 1.25;
}
.sidebar-link:hover {
    background: rgba(255,255,255,.08);
    color: #ffffff;
}
.sidebar-link.active {
    background: #2563eb;
    color: #ffffff;
}
.sidebar-link.admin {
    color: #fde68a;
}
.sidebar-link.admin.active {
    background: #ca8a04;
    color: #ffffff;
}
.sidebar-icon {
    width: 24px;
    min-width: 24px;
    text-align: center;
    opacity: .95;
}

.sidebar-help {
    background: rgba(37,99,235,.12);
    border: 1px solid rgba(96,165,250,.25);
    color: #bfdbfe;
    border-radius: 12px;
    padding: 10px 12px;
    font-size: 12px;
    line-height: 1.5;
    margin-top: 16px;
}

.sidebar-link.reset-alert {
    background: linear-gradient(135deg, #dc2626, #f97316);
    color: #ffffff;
    box-shadow: 0 8px 20px rgba(220,38,38,.35);
    animation: pulseReset 1.5s infinite;
}
.sidebar-link.reset-alert:hover {
    background: linear-gradient(135deg, #b91c1c, #ea580c);
    color: #ffffff;
}
.reset-badge {
    margin-left: auto;
    background: #ffffff;
    color: #dc2626;
    min-width: 24px;
    height: 24px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 800;
    display: flex;
    align-items: center;
    justify-content: center;
}
@keyframes pulseReset {
    0% { box-shadow: 0 0 0 0 rgba(220,38,38,.45); }
    70% { box-shadow: 0 0 0 10px rgba(220,38,38,0); }
    100% { box-shadow: 0 0 0 0 rgba(220,38,38,0); }
}

.sidebar-footer {
    margin-top: 18px;
    padding-top: 14px;
    border-top: 1px solid rgba(255,255,255,.08);
    color: #64748b;
    font-size: 12px;
}

/* ===== Compact Sidebar: ให้เมนูอยู่ในหน้าเดียว ไม่ต้องเลื่อน ===== */
.sidebar-modern {
    height: 100vh;
    min-height: 100vh;
    max-height: 100vh;
    overflow: hidden;
    padding: 10px 10px;
    display: flex;
    flex-direction: column;
}

.sidebar-modern::-webkit-scrollbar {
    display: none;
}

.sidebar-brand {
    margin-bottom: 8px;
}

.sidebar-logo {
    font-size: 19px;
    line-height: 1.05;
}

.sidebar-subtitle {
    font-size: 10.5px;
    line-height: 1.2;
    margin-top: 2px;
}

.sidebar-user {
    padding: 8px 10px;
    margin-bottom: 8px;
    border-radius: 10px;
}

.sidebar-user-name {
    font-size: 13px;
    line-height: 1.15;
}

.sidebar-user-role {
    font-size: 10.5px;
    margin-top: 2px;
    line-height: 1.1;
}

.sidebar-actions {
    gap: 5px;
    margin-bottom: 8px;
}

.sidebar-action-btn {
    min-height: 29px;
    padding: 5px 8px;
    font-size: 12px;
    border-radius: 8px;
    line-height: 1.2;
}

.sidebar-section {
    font-size: 9.5px;
    margin: 7px 0 3px;
    line-height: 1;
    letter-spacing: .06em;
}

.sidebar-link {
    min-height: 25px;
    padding: 5px 8px;
    margin-bottom: 2px;
    gap: 6px;
    border-radius: 8px;
    font-size: 12px;
    line-height: 1.15;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.sidebar-icon {
    width: 17px;
    min-width: 17px;
    font-size: 11px;
}

.reset-badge {
    min-width: 19px;
    height: 19px;
    font-size: 10px;
}

.sidebar-help,
.sidebar-footer {
    display: none;
}

/* จอเตี้ยมาก ให้ย่ออีกนิด */
@media (max-height: 760px) {
    .sidebar-modern {
        padding: 8px 9px;
    }

    .sidebar-brand {
        margin-bottom: 6px;
    }

    .sidebar-logo {
        font-size: 18px;
    }

    .sidebar-subtitle {
        font-size: 10px;
    }

    .sidebar-user {
        padding: 7px 9px;
        margin-bottom: 6px;
    }

    .sidebar-actions {
        gap: 4px;
        margin-bottom: 6px;
    }

    .sidebar-action-btn {
        min-height: 27px;
        padding: 4px 7px;
        font-size: 11.5px;
    }

    .sidebar-section {
        margin: 6px 0 2px;
        font-size: 9px;
    }

    .sidebar-link {
        min-height: 23px;
        padding: 4px 7px;
        margin-bottom: 1px;
        font-size: 11.5px;
    }

    .sidebar-icon {
        width: 16px;
        min-width: 16px;
        font-size: 10.5px;
    }
}


/* เปลี่ยนเฉพาะสีฟอนต์เมนูขายสินค้า / ออกบิล */
.sidebar-link.sell-font,
.sidebar-link.sell-font .sidebar-icon {
    color: #38bdf8 !important;
}

/* ตอนอยู่หน้า sell.php เปลี่ยนเฉพาะสีตัวอักษรให้เด่นขึ้น */
.sidebar-link.sell-font.active,
.sidebar-link.sell-font.active .sidebar-icon {
    color: #facc15 !important;
}

</style>

<div class="sidebar-modern">

    <div class="sidebar-brand">
        <div class="sidebar-logo">U.OK ERP</div>
        <div class="sidebar-subtitle">ระบบคลังสินค้าและการขาย</div>
    </div>

    <div class="sidebar-user">
        <div class="sidebar-user-name">
            <?= htmlspecialchars($username ?: 'ผู้ใช้งาน') ?>
        </div>
        <div class="sidebar-user-role">
            สิทธิ์: <?= htmlspecialchars(strtoupper($role ?: '-')) ?>
        </div>
    </div>

    <div class="sidebar-actions">
        <a class="btn btn-danger sidebar-action-btn"
           href="logout.php"
           onclick="return confirm('ต้องการออกจากระบบใช่หรือไม่?')">
            ออกจากระบบ
        </a>

        <a class="btn btn-secondary sidebar-action-btn" href="change_password.php">
            เปลี่ยนรหัสผ่าน
        </a>
    </div>

    <?php if (showFor(['admin', 'warehouse', 'sales'])): ?>

        <div class="sidebar-section">ภาพรวม</div>

        <a class="sidebar-link <?= activeMenu(['index.php']) ?>" href="index.php" title="ดูยอดขาย สต๊อกคงเหลือ และสถานะ LOT ทั้งหมด">
            <span class="sidebar-icon">▦</span>
            ภาพรวมคลังสินค้า
        </a>

    <?php endif; ?>

    <?php if (showFor(['admin', 'warehouse'])): ?>

        <div class="sidebar-section">จัดการสินค้า</div>

        <a class="sidebar-link <?= activeMenu(['add_product.php']) ?>" href="add_product.php" title="เพิ่มรหัสสินค้า ชื่อสินค้า หมวดหมู่ และหน่วยนับ">
            <span class="sidebar-icon">＋</span>
            เพิ่มข้อมูลสินค้า
        </a>

        <a class="sidebar-link <?= activeMenu([
            'stock_card.php',
            'add_stock_in.php',
            'add_stock_out.php',
            'adjust_stock.php',
            'edit_stock_movement.php',
            'lots.php',
            'receive.php',
            'edit_lot.php'
        ]) ?>" href="lots.php" title="ดูสต๊อกแยกตาม LOT รับเข้า จ่ายออก และปรับยอดจากการตรวจนับ">
            <span class="sidebar-icon">▣</span>
            สต๊อกสินค้า / LOT
        </a>

        <a class="sidebar-link <?= activeMenu(['categories.php', 'add_category.php', 'edit_category.php']) ?>" href="categories.php" title="จัดกลุ่มสินค้า เช่น เครื่องสำอาง อาหารเสริม หรือสินค้าอื่น ๆ">
            <span class="sidebar-icon">□</span>
            หมวดหมู่สินค้า
        </a>

        <a class="sidebar-link <?= activeMenu(['print_barcode.php']) ?>" href="print_barcode.php" title="พิมพ์บาร์โค้ดสำหรับสแกนขายและตรวจนับ LOT">
            <span class="sidebar-icon">🏷️</span>
            พิมพ์บาร์โค้ด LOT
        </a>

    <?php endif; ?>

    <?php if (showFor(['admin', 'sales'])): ?>

        <div class="sidebar-section">ขายและลูกค้า</div>

        <a class="sidebar-link sell-font <?= activeMenu(['sell.php']) ?>" href="sell.php" title="ขายสินค้า ออกบิล และตัดสต๊อกตาม FIFO อัตโนมัติ">
            <span class="sidebar-icon">●</span>
            ขายสินค้า / ออกบิล
        </a>

        <?php if ($role === 'sales'): ?>
            <a class="sidebar-link <?= activeMenu(['print_barcode.php']) ?>" href="print_barcode.php" title="พิมพ์บาร์โค้ด LOT สำหรับใช้หน้าขายสินค้า">
                <span class="sidebar-icon">🏷️</span>
                พิมพ์บาร์โค้ด LOT
            </a>
        <?php endif; ?>

        <a class="sidebar-link <?= activeMenu(['sales.php', 'sale_detail.php', 'print_invoice.php']) ?>" href="sales.php" title="ดูประวัติการขายและพิมพ์ใบเสร็จย้อนหลัง">
            <span class="sidebar-icon">▤</span>
            ประวัติการขาย / ใบเสร็จ
        </a>

        <a class="sidebar-link <?= activeMenu(['customers.php', 'customer_add.php', 'customer_edit.php', 'add_customer.php', 'edit_customer.php']) ?>" href="customers.php" title="เพิ่ม แก้ไข ค้นหา และดูข้อมูลลูกค้า">
            <span class="sidebar-icon">◉</span>
            ข้อมูลลูกค้า
        </a>

        <a class="sidebar-link <?= activeMenu(['customer_report.php']) ?>" href="customer_report.php" title="ดูสรุปลูกค้า จังหวัด และประวัติการซื้อ">
            <span class="sidebar-icon">◎</span>
            รายงานลูกค้า
        </a>

    <?php endif; ?>

    <?php if (showFor(['admin', 'manager'])): ?>

        <div class="sidebar-section">รายงาน</div>

        <?php if ($role === 'manager'): ?>
            <a class="sidebar-link <?= activeMenu(['customer_report.php']) ?>" href="customer_report.php" title="ดูสรุปลูกค้า จังหวัด และประวัติการซื้อ">
                <span class="sidebar-icon">◎</span>
                รายงานลูกค้า
            </a>
        <?php endif; ?>

        <a class="sidebar-link <?= activeMenu(['alerts.php']) ?>" href="alerts.php" title="ดูสินค้าใกล้หมด LOT ใกล้หมดอายุ และ LOT หมดอายุ">
            <span class="sidebar-icon">!</span>
            แจ้งเตือนสต๊อก / วันหมดอายุ
        </a>

        <a class="sidebar-link <?= activeMenu(['profit_report.php']) ?>" href="profit_report.php" title="ดูรายงานกำไรจากต้นทุน LOT จริง">
            <span class="sidebar-icon">↗</span>
            รายงานกำไร
        </a>

        <a class="sidebar-link <?= activeMenu(['reports.php']) ?>" href="reports.php" title="ดูรายงานรวมของยอดขาย สต๊อก และสินค้า">
            <span class="sidebar-icon">▥</span>
            รายงานรวม
        </a>

        <a class="sidebar-link <?= activeMenu(['export_menu.php', 'export_excel.php']) ?>" href="export_menu.php" title="ส่งออกรายงานเป็นไฟล์ Excel">
            <span class="sidebar-icon">⇱</span>
            ส่งออก Excel
        </a>

    <?php endif; ?>

    <?php if ($role === 'admin'): ?>

        <div class="sidebar-section">ผู้ดูแลระบบ</div>

        <a class="sidebar-link admin <?= activeMenu(['inactive_products.php']) ?>" href="inactive_products.php" title="ดูสินค้าที่ปิดใช้งานและกู้คืนสินค้า">
            <span class="sidebar-icon">↺</span>
            สินค้าที่ปิดใช้งาน
        </a>

        <a class="sidebar-link admin <?= activeMenu(['users.php']) ?>" href="users.php" title="เพิ่ม แก้ไข และจัดการสิทธิ์ผู้ใช้งาน">
            <span class="sidebar-icon">◇</span>
            จัดการผู้ใช้
        </a>

        <a class="sidebar-link admin <?= activeMenu(['activity_logs.php']) ?>" href="activity_logs.php" title="ตรวจสอบว่าใครทำรายการอะไร เวลาไหน">
            <span class="sidebar-icon">☰</span>
            ประวัติการใช้งาน
        </a>

        <a class="sidebar-link admin <?= activeMenu(['backup.php']) ?>" href="backup.php" title="ดาวน์โหลดไฟล์สำรองฐานข้อมูล">
            <span class="sidebar-icon">⇩</span>
            สำรองข้อมูล
        </a>

        <a class="sidebar-link admin <?= activeMenu(['restore.php']) ?>" href="restore.php" title="กู้คืนฐานข้อมูลจากไฟล์สำรอง ควรใช้อย่างระวัง">
            <span class="sidebar-icon">⇧</span>
            กู้คืนข้อมูล
        </a>

        <a class="sidebar-link admin <?= activeMenu(['reset_requests.php']) ?> <?= $resetPendingCount > 0 ? 'reset-alert' : '' ?>" href="reset_requests.php" title="อนุมัติหรือปฏิเสธคำขอเปลี่ยนรหัสผ่าน">
            <span class="sidebar-icon">🔐</span>
            คำขอเปลี่ยนรหัสผ่าน

            <?php if ($resetPendingCount > 0): ?>
                <span class="reset-badge"><?= number_format($resetPendingCount, 0) ?></span>
            <?php endif; ?>
        </a>

    <?php endif; ?>

    <div class="sidebar-help">
        <strong>คำแนะนำ:</strong><br>
        LOT คือรอบรับสินค้าแต่ละครั้ง ใช้แยกต้นทุน วันหมดอายุ และตัดสต๊อกแบบ FIFO
    </div>

    <div class="sidebar-footer">
        U.OK ERP v2.0
    </div>

</div>
