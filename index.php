<?php
require_once "auth.php";
require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

$role = $_SESSION['role'] ?? '';
$canViewCostProfit = in_array($role, ['admin', 'manager'], true);

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function columnExists(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;

    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
        $stmt->execute([$column]);
        $cache[$key] = (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $cache[$key] = false;
    }

    return $cache[$key];
}

$hasProductStatus = columnExists($pdo, 'products', 'status');
$hasProductMinStock = columnExists($pdo, 'products', 'min_stock');
$hasProductLowStock = columnExists($pdo, 'products', 'low_stock_threshold');

$hasSaleItemsQty = columnExists($pdo, 'sale_items', 'qty');
$hasSaleItemsTotalPrice = columnExists($pdo, 'sale_items', 'total_price');
$hasSaleItemsTotalCost = columnExists($pdo, 'sale_items', 'total_cost');
$hasSaleItemsProfit = columnExists($pdo, 'sale_items', 'profit');
$hasSaleItemsSalePrice = columnExists($pdo, 'sale_items', 'sale_price');
$hasSaleItemsPrice = columnExists($pdo, 'sale_items', 'price');
$hasSaleItemsCostPrice = columnExists($pdo, 'sale_items', 'cost_price');
$hasSaleItemsUnitCost = columnExists($pdo, 'sale_items', 'unit_cost');

$hasSalesTotalAmount = columnExists($pdo, 'sales', 'total_amount');
$hasSalesTotalCost = columnExists($pdo, 'sales', 'total_cost');
$hasSalesTotalProfit = columnExists($pdo, 'sales', 'total_profit');

$hasLotSalePrice = columnExists($pdo, 'product_lots', 'sale_price');
$hasLotCostPrice = columnExists($pdo, 'product_lots', 'cost_price');

$hasProductSalePrice = columnExists($pdo, 'products', 'sale_price');
$hasProductPrice = columnExists($pdo, 'products', 'price');

$minStockExpr = "0";
if ($hasProductMinStock && $hasProductLowStock) {
    $minStockExpr = "COALESCE(p.min_stock, p.low_stock_threshold, 0)";
} elseif ($hasProductMinStock) {
    $minStockExpr = "COALESCE(p.min_stock, 0)";
} elseif ($hasProductLowStock) {
    $minStockExpr = "COALESCE(p.low_stock_threshold, 0)";
}

$productStatusWhere = $hasProductStatus ? "WHERE p.status = 'active'" : "";

$productsStmt = $pdo->query("
    SELECT
        p.id,
        p.code,
        p.name,
        {$minStockExpr} AS min_stock,
        COALESCE(SUM(pl.qty), 0) AS total_in,
        COALESCE(SUM(pl.qty - pl.remain_qty), 0) AS total_out,
        COALESCE(SUM(pl.remain_qty), 0) AS balance_qty,
        COALESCE(SUM(pl.remain_qty * pl.cost_price), 0) AS stock_value
    FROM products p
    LEFT JOIN product_lots pl ON p.id = pl.product_id
    {$productStatusWhere}
    GROUP BY p.id, p.code, p.name, min_stock
    ORDER BY p.code ASC, p.id ASC
");
$products = $productsStmt->fetchAll(PDO::FETCH_ASSOC);

$productCount = count($products);
$totalIn = array_sum(array_column($products, 'total_in'));
$totalOut = array_sum(array_column($products, 'total_out'));
$totalRemain = array_sum(array_column($products, 'balance_qty'));
$totalStockValue = array_sum(array_column($products, 'stock_value'));

$lowStockCount = 0;
$outOfStockCount = 0;
$productsWithStockCount = 0;

foreach ($products as $p) {
    $balanceQty = (float)($p['balance_qty'] ?? 0);
    $minStock = (float)($p['min_stock'] ?? 0);

    if ($balanceQty > 0) {
        $productsWithStockCount++;
    }

    if ($balanceQty <= 0) {
        $outOfStockCount++;
    }

    if ($minStock > 0 && $balanceQty > 0 && $balanceQty <= $minStock) {
        $lowStockCount++;
    }
}

$salePriceParts = [];
if ($hasSaleItemsSalePrice) {
    $salePriceParts[] = 'si.sale_price';
}
if ($hasSaleItemsPrice) {
    $salePriceParts[] = 'si.price';
}
if ($hasLotSalePrice) {
    $salePriceParts[] = 'pl.sale_price';
}
if ($hasProductSalePrice) {
    $salePriceParts[] = 'p.sale_price';
}
if ($hasProductPrice) {
    $salePriceParts[] = 'p.price';
}
$salePriceParts[] = '0';
$unitSalePriceExpr = 'COALESCE(' . implode(', ', $salePriceParts) . ')';

$costPriceParts = [];
if ($hasSaleItemsCostPrice) {
    $costPriceParts[] = 'si.cost_price';
}
if ($hasSaleItemsUnitCost) {
    $costPriceParts[] = 'si.unit_cost';
}
if ($hasLotCostPrice) {
    $costPriceParts[] = 'pl.cost_price';
}
$costPriceParts[] = '0';
$unitCostExpr = 'COALESCE(' . implode(', ', $costPriceParts) . ')';

if ($hasSaleItemsTotalPrice) {
    $itemsTotalPriceExpr = "SUM(COALESCE(si.total_price, si.qty * {$unitSalePriceExpr}, 0))";
} else {
    $itemsTotalPriceExpr = "SUM(COALESCE(si.qty * {$unitSalePriceExpr}, 0))";
}

if ($hasSaleItemsTotalCost) {
    $itemsTotalCostExpr = "SUM(COALESCE(si.total_cost, si.qty * {$unitCostExpr}, 0))";
} else {
    $itemsTotalCostExpr = "SUM(COALESCE(si.qty * {$unitCostExpr}, 0))";
}

if ($hasSaleItemsProfit) {
    $itemsTotalProfitExpr = "SUM(COALESCE(si.profit, (si.qty * {$unitSalePriceExpr}) - (si.qty * {$unitCostExpr}), 0))";
} else {
    $itemsTotalProfitExpr = "SUM(COALESCE((si.qty * {$unitSalePriceExpr}) - (si.qty * {$unitCostExpr}), 0))";
}

$totalQtyExpr = $hasSaleItemsQty ? "COALESCE(SUM(si.qty), 0)" : "0";

$totalAmountFallback = $hasSalesTotalAmount ? "s.total_amount" : "0";
$totalCostFallback = $hasSalesTotalCost ? "s.total_cost" : "0";
$totalProfitFallback = $hasSalesTotalProfit ? "s.total_profit" : "0";

$saleSummaryStmt = $pdo->query("
    SELECT
        COALESCE(SUM(bill.total_amount), 0) AS total_sales,
        COALESCE(SUM(bill.total_cost), 0) AS total_cost,
        COALESCE(SUM(bill.total_profit), 0) AS total_profit,
        COALESCE(SUM(bill.total_qty), 0) AS total_qty,
        COUNT(*) AS total_bills
    FROM (
        SELECT
            s.id,
            COALESCE({$itemsTotalPriceExpr}, {$totalAmountFallback}, 0) AS total_amount,
            COALESCE({$itemsTotalCostExpr}, {$totalCostFallback}, 0) AS total_cost,
            COALESCE({$itemsTotalProfitExpr}, {$totalProfitFallback}, 0) AS total_profit,
            {$totalQtyExpr} AS total_qty
        FROM sales s
        LEFT JOIN sale_items si ON s.id = si.sale_id
        LEFT JOIN product_lots pl ON si.lot_id = pl.id
        LEFT JOIN products p ON si.product_id = p.id
        GROUP BY s.id
    ) bill
");
$saleSummary = $saleSummaryStmt->fetch(PDO::FETCH_ASSOC);

$todaySummaryStmt = $pdo->query("
    SELECT
        COALESCE(SUM(bill.total_amount), 0) AS today_sales,
        COALESCE(SUM(bill.total_cost), 0) AS today_cost,
        COALESCE(SUM(bill.total_profit), 0) AS today_profit,
        COALESCE(SUM(bill.total_qty), 0) AS today_qty,
        COUNT(*) AS today_bills
    FROM (
        SELECT
            s.id,
            COALESCE({$itemsTotalPriceExpr}, {$totalAmountFallback}, 0) AS total_amount,
            COALESCE({$itemsTotalCostExpr}, {$totalCostFallback}, 0) AS total_cost,
            COALESCE({$itemsTotalProfitExpr}, {$totalProfitFallback}, 0) AS total_profit,
            {$totalQtyExpr} AS total_qty
        FROM sales s
        LEFT JOIN sale_items si ON s.id = si.sale_id
        LEFT JOIN product_lots pl ON si.lot_id = pl.id
        LEFT JOIN products p ON si.product_id = p.id
        WHERE DATE(s.sale_date) = CURDATE()
        GROUP BY s.id
    ) bill
");
$todaySummary = $todaySummaryStmt->fetch(PDO::FETCH_ASSOC);

$monthSummaryStmt = $pdo->query("
    SELECT
        COALESCE(SUM(bill.total_amount), 0) AS month_sales,
        COALESCE(SUM(bill.total_cost), 0) AS month_cost,
        COALESCE(SUM(bill.total_profit), 0) AS month_profit,
        COALESCE(SUM(bill.total_qty), 0) AS month_qty,
        COUNT(*) AS month_bills
    FROM (
        SELECT
            s.id,
            COALESCE({$itemsTotalPriceExpr}, {$totalAmountFallback}, 0) AS total_amount,
            COALESCE({$itemsTotalCostExpr}, {$totalCostFallback}, 0) AS total_cost,
            COALESCE({$itemsTotalProfitExpr}, {$totalProfitFallback}, 0) AS total_profit,
            {$totalQtyExpr} AS total_qty
        FROM sales s
        LEFT JOIN sale_items si ON s.id = si.sale_id
        LEFT JOIN product_lots pl ON si.lot_id = pl.id
        LEFT JOIN products p ON si.product_id = p.id
        WHERE YEAR(s.sale_date) = YEAR(CURDATE())
          AND MONTH(s.sale_date) = MONTH(CURDATE())
        GROUP BY s.id
    ) bill
");
$monthSummary = $monthSummaryStmt->fetch(PDO::FETCH_ASSOC);

$lotProductStatusJoin = $hasProductStatus ? "INNER JOIN products p ON p.id = pl.product_id AND p.status = 'active'" : "INNER JOIN products p ON p.id = pl.product_id";

$lotSummary = $pdo->query("
    SELECT
        COUNT(*) AS total_lots,

        COALESCE(SUM(CASE
            WHEN pl.remain_qty > 0
             AND (pl.expiry_date IS NULL OR pl.expiry_date >= CURDATE())
            THEN 1 ELSE 0
        END), 0) AS active_lots,

        COALESCE(SUM(CASE
            WHEN pl.remain_qty <= 0
            THEN 1 ELSE 0
        END), 0) AS empty_lots,

        COALESCE(SUM(CASE
            WHEN pl.remain_qty > 0
             AND pl.expiry_date IS NOT NULL
             AND pl.expiry_date < CURDATE()
            THEN 1 ELSE 0
        END), 0) AS expired_lots,

        COALESCE(SUM(CASE
            WHEN pl.remain_qty > 0
             AND pl.expiry_date IS NOT NULL
             AND pl.expiry_date >= CURDATE()
             AND pl.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 6 MONTH)
            THEN 1 ELSE 0
        END), 0) AS warning_lots
    FROM product_lots pl
    {$lotProductStatusJoin}
")->fetch(PDO::FETCH_ASSOC);

$topProductsStmt = $pdo->query("
    SELECT
        p.id,
        p.code,
        p.name,
        COALESCE(SUM(si.qty), 0) AS sold_qty,
        COALESCE(SUM(COALESCE(si.total_price, si.qty * {$unitSalePriceExpr}, 0)), 0) AS sold_amount
    FROM sale_items si
    JOIN products p ON si.product_id = p.id
    LEFT JOIN product_lots pl ON si.lot_id = pl.id
    GROUP BY p.id, p.code, p.name
    ORDER BY sold_qty DESC, sold_amount DESC
    LIMIT 5
");
$topProducts = $topProductsStmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ภาพรวมคลังสินค้า | U.OK ERP</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background:#f5f6f8;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}
.page-wrap {
    max-width:1320px;
    margin:0 auto;
}
.page-title {
    font-size:30px;
    font-weight:900;
    margin:0;
}
.page-subtitle {
    color:#6b7280;
    font-size:14px;
    margin-top:6px;
    line-height:1.7;
}
.dashboard-time {
    background:#ffffff;
    border:1px solid #d1d5db;
    border-radius:12px;
    padding:12px 16px;
    color:#374151;
    box-shadow:0 2px 8px rgba(0,0,0,.04);
}
.help-box {
    background:#eff6ff;
    border:1px solid #bfdbfe;
    color:#1e3a8a;
    border-radius:12px;
    padding:14px 16px;
    font-size:14px;
    line-height:1.7;
}
.summary-card {
    background:#fff;
    border:1px solid #d1d5db;
    border-radius:14px;
    box-shadow:0 2px 8px rgba(0,0,0,.04);
    height:100%;
}
.summary-card h5 {
    font-size:14px;
    color:#6b7280;
    margin-bottom:8px;
    font-weight:800;
}
.summary-card h2 {
    font-size:27px;
    font-weight:900;
    margin:0;
}
.summary-note {
    font-size:12px;
    color:#6b7280;
    margin-top:6px;
    line-height:1.5;
}
.table-card {
    background:#fff;
    border:1px solid #d1d5db;
    border-radius:14px;
    overflow:hidden;
    box-shadow:0 2px 8px rgba(0,0,0,.04);
}
.table-card-header {
    background:#ffffff;
    border-bottom:1px solid #e5e7eb;
    padding:16px;
}
.table thead th {
    background:#212529;
    color:#fff;
    white-space:nowrap;
    vertical-align:middle;
}
.table tbody td {
    vertical-align:middle;
}
.low-stock {
    background:#fff7ed;
}
.out-stock {
    background:#fff1f2;
}
.badge-status {
    display:inline-block;
    padding:6px 10px;
    border-radius:999px;
    font-size:12px;
    font-weight:800;
    white-space:nowrap;
}
.badge-normal {
    background:#dcfce7;
    color:#166534;
}
.badge-low {
    background:#fef3c7;
    color:#92400e;
}
.badge-out {
    background:#fee2e2;
    color:#991b1b;
}
.num {
    text-align:right;
    white-space:nowrap;
    font-variant-numeric:tabular-nums;
}
.btn {
    border-radius:8px;
    font-weight:800;
}
.search-input {
    max-width:420px;
}
.empty-state {
    padding:34px 16px;
    text-align:center;
    color:#6b7280;
}
.role-note {
    color:#64748b;
    font-size:13px;
}
@media (max-width: 768px) {
    .page-title { font-size:24px; }
    .summary-card h2 { font-size:23px; }
}
</style>
</head>

<body>

<div class="container-fluid">
<div class="row">

<div class="col-md-2 p-0">
    <?php include 'sidebar.php'; ?>
</div>

<div class="col-md-10 py-4">
<div class="page-wrap px-3 px-md-4">

<div class="d-flex flex-column flex-lg-row justify-content-between gap-3 mb-3">
    <div>
        <h1 class="page-title">ภาพรวมคลังสินค้า</h1>
        <div class="page-subtitle">
            สรุปยอดขาย สต๊อกคงเหลือ มูลค่าสต๊อก และสถานะ LOT ทั้งหมด
        </div>
    </div>
    <div id="clock" class="dashboard-time"></div>
</div>

<div class="help-box mb-4">
    <strong>หมายเหตุ:</strong>
    ตัวเลขรับเข้า จ่ายออก คงเหลือ และมูลค่าสต๊อก คำนวณจาก LOT จริงเท่านั้น
    ยอดขายคำนวณจากรายการขายที่ตัด LOT จริง เพื่อให้ตรงกับ Stock Card และ FIFO เมนูเพิ่มสินค้า รับเข้า ขาย และพิมพ์บาร์โค้ดอยู่ในแถบด้านซ้ายแล้ว
    <?php if (!$canViewCostProfit): ?>
        <br><span class="role-note">สิทธิ์นี้จะแสดงยอดขายและสต๊อก แต่ไม่แสดงต้นทุน/กำไร</span>
    <?php endif; ?>
</div>

<div class="row g-3 mb-3">

    <div class="col-md-3">
        <div class="card summary-card">
            <div class="card-body">
                <h5>ยอดขายรวม</h5>
                <h2><?= number_format($saleSummary['total_sales'] ?? 0, 2) ?></h2>
                <div class="summary-note">รวมจากรายการขายทั้งหมด</div>
            </div>
        </div>
    </div>

    <?php if ($canViewCostProfit): ?>
        <div class="col-md-3">
            <div class="card summary-card">
                <div class="card-body">
                    <h5>กำไรรวมจริง</h5>
                    <h2 class="<?= ($saleSummary['total_profit'] ?? 0) >= 0 ? 'text-success' : 'text-danger' ?>">
                        <?= number_format($saleSummary['total_profit'] ?? 0, 2) ?>
                    </h2>
                    <div class="summary-note">คำนวณจากต้นทุน LOT จริง</div>
                </div>
            </div>
        </div>
    <?php else: ?>
        <div class="col-md-3">
            <div class="card summary-card">
                <div class="card-body">
                    <h5>จำนวนบิลขาย</h5>
                    <h2><?= number_format($saleSummary['total_bills'] ?? 0, 0) ?></h2>
                    <div class="summary-note">บิลขายทั้งหมดในระบบ</div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="col-md-3">
        <div class="card summary-card">
            <div class="card-body">
                <h5>มูลค่าสต๊อกคงเหลือตาม LOT</h5>
                <h2><?= number_format($totalStockValue, 2) ?></h2>
                <div class="summary-note">คงเหลือ × ต้นทุนต่อชิ้น</div>
            </div>
        </div>
    </div>

    <div class="col-md-3">
        <div class="card summary-card">
            <div class="card-body">
                <h5>จำนวนรายการสินค้า</h5>
                <h2><?= number_format($productCount, 0) ?></h2>
                <div class="summary-note">เฉพาะสินค้าที่ใช้งานอยู่</div>
            </div>
        </div>
    </div>

</div>

<div class="row g-3 mb-3">

    <div class="col-md-3">
        <div class="card summary-card">
            <div class="card-body">
                <h5>ยอดขายวันนี้</h5>
                <h2><?= number_format($todaySummary['today_sales'] ?? 0, 2) ?></h2>
                <div class="summary-note">จำนวนบิลวันนี้ <?= number_format($todaySummary['today_bills'] ?? 0, 0) ?> บิล</div>
            </div>
        </div>
    </div>

    <?php if ($canViewCostProfit): ?>
        <div class="col-md-3">
            <div class="card summary-card">
                <div class="card-body">
                    <h5>กำไรวันนี้</h5>
                    <h2 class="<?= ($todaySummary['today_profit'] ?? 0) >= 0 ? 'text-success' : 'text-danger' ?>">
                        <?= number_format($todaySummary['today_profit'] ?? 0, 2) ?>
                    </h2>
                    <div class="summary-note">จาก LOT ที่ขายวันนี้</div>
                </div>
            </div>
        </div>
    <?php else: ?>
        <div class="col-md-3">
            <div class="card summary-card">
                <div class="card-body">
                    <h5>จำนวนชิ้นขายวันนี้</h5>
                    <h2><?= number_format($todaySummary['today_qty'] ?? 0, 0) ?></h2>
                    <div class="summary-note">รวมจำนวนสินค้าที่ขายวันนี้</div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="col-md-3">
        <div class="card summary-card">
            <div class="card-body">
                <h5>ยอดขายเดือนนี้</h5>
                <h2><?= number_format($monthSummary['month_sales'] ?? 0, 2) ?></h2>
                <div class="summary-note">จำนวนบิลเดือนนี้ <?= number_format($monthSummary['month_bills'] ?? 0, 0) ?> บิล</div>
            </div>
        </div>
    </div>

    <?php if ($canViewCostProfit): ?>
        <div class="col-md-3">
            <div class="card summary-card">
                <div class="card-body">
                    <h5>กำไรเดือนนี้</h5>
                    <h2 class="<?= ($monthSummary['month_profit'] ?? 0) >= 0 ? 'text-success' : 'text-danger' ?>">
                        <?= number_format($monthSummary['month_profit'] ?? 0, 2) ?>
                    </h2>
                    <div class="summary-note">จาก LOT ที่ขายเดือนนี้</div>
                </div>
            </div>
        </div>
    <?php else: ?>
        <div class="col-md-3">
            <div class="card summary-card">
                <div class="card-body">
                    <h5>จำนวนชิ้นขายเดือนนี้</h5>
                    <h2><?= number_format($monthSummary['month_qty'] ?? 0, 0) ?></h2>
                    <div class="summary-note">รวมจำนวนสินค้าที่ขายเดือนนี้</div>
                </div>
            </div>
        </div>
    <?php endif; ?>

</div>

<div class="row g-3 mb-4">

    <div class="col-md-3">
        <div class="card summary-card">
            <div class="card-body">
                <h5>จำนวนคงเหลือในคลัง</h5>
                <h2 class="text-primary"><?= number_format($totalRemain, 0) ?></h2>
                <div class="summary-note">รวมคงเหลือจากทุก LOT</div>
            </div>
        </div>
    </div>

    <div class="col-md-3">
        <div class="card summary-card">
            <div class="card-body">
                <h5>สินค้าใกล้หมด</h5>
                <h2 class="text-warning"><?= number_format($lowStockCount, 0) ?></h2>
                <div class="summary-note">คงเหลือน้อยกว่าหรือเท่าขั้นต่ำ</div>
            </div>
        </div>
    </div>

    <div class="col-md-3">
        <div class="card summary-card">
            <div class="card-body">
                <h5>LOT พร้อมขาย</h5>
                <h2 class="text-success"><?= number_format($lotSummary['active_lots'] ?? 0, 0) ?></h2>
                <div class="summary-note">มีคงเหลือและยังไม่หมดอายุ</div>
            </div>
        </div>
    </div>

    <div class="col-md-3">
        <div class="card summary-card">
            <div class="card-body">
                <h5>LOT ใกล้หมดอายุ / หมดอายุ</h5>
                <h2>
                    <span class="text-warning"><?= number_format($lotSummary['warning_lots'] ?? 0, 0) ?></span>
                    <span class="text-muted">/</span>
                    <span class="text-danger"><?= number_format($lotSummary['expired_lots'] ?? 0, 0) ?></span>
                </h2>
                <div class="summary-note">ใกล้หมดอายุใน 6 เดือน / หมดอายุแล้ว</div>
            </div>
        </div>
    </div>

</div>

<div class="row g-3 mb-4">
    <div class="col-lg-8">
        <div class="card table-card h-100">
            <div class="table-card-header">
                <div class="d-flex flex-column flex-lg-row justify-content-between gap-3 align-items-lg-center">
                    <div>
                        <h5 class="mb-1 fw-bold">คลังรวมจาก LOT</h5>
                        <div class="text-muted small">
                            ตารางนี้แสดงยอดรับเข้า จ่ายออก คงเหลือ และมูลค่าสต๊อกของแต่ละสินค้า
                        </div>
                    </div>
                    <input type="text" id="tableSearch" class="form-control search-input" placeholder="ค้นหารหัสสินค้า หรือชื่อสินค้า">
                </div>
            </div>

            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-bordered table-hover align-middle mb-0" id="stockTable">
                        <thead>
                            <tr>
                                <th>ลำดับ</th>
                                <th>รหัสสินค้า</th>
                                <th>รายการสินค้า</th>
                                <th class="text-end">รับเข้า</th>
                                <th class="text-end">จ่ายออก</th>
                                <th class="text-end">คงเหลือ</th>
                                <th class="text-end">มูลค่าสต๊อก</th>
                                <th>สถานะ</th>
                                <th>จัดการ</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach($products as $index => $row): ?>
                                <?php
                                    $balanceQty = (float)$row['balance_qty'];
                                    $minStock = (float)$row['min_stock'];
                                    $isOut = $balanceQty <= 0;
                                    $isLow = !$isOut && $minStock > 0 && $balanceQty <= $minStock;
                                    $rowClass = $isOut ? 'out-stock' : ($isLow ? 'low-stock' : '');
                                ?>
                                <tr class="<?= $rowClass ?> stock-row" data-filter="<?= h($row['code'] . ' ' . $row['name']) ?>">
                                    <td><?= $index + 1 ?></td>
                                    <td class="fw-bold"><?= h($row['code']) ?></td>
                                    <td><?= h($row['name']) ?></td>
                                    <td class="num text-success fw-semibold"><?= number_format($row['total_in'], 0) ?></td>
                                    <td class="num text-danger fw-semibold"><?= number_format($row['total_out'], 0) ?></td>
                                    <td class="num fw-bold"><?= number_format($row['balance_qty'], 0) ?></td>
                                    <td class="num fw-semibold"><?= number_format($row['stock_value'], 2) ?></td>
                                    <td>
                                        <?php if($isOut): ?>
                                            <span class="badge-status badge-out">ไม่มีสต๊อก</span>
                                        <?php elseif($isLow): ?>
                                            <span class="badge-status badge-low">ใกล้หมด</span>
                                        <?php else: ?>
                                            <span class="badge-status badge-normal">ปกติ</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap">
                                        <a class="btn btn-primary btn-sm" href="stock_card.php?product_id=<?= $row['id'] ?>">
                                            Stock Card
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if(count($products) == 0): ?>
                                <tr>
                                    <td colspan="9">
                                        <div class="empty-state">
                                            ยังไม่มีสินค้าในระบบ<br>
                                            กดปุ่ม “เพิ่มข้อมูลสินค้า” เพื่อเริ่มใช้งาน
                                        </div>
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <tr id="noResultRow" style="display:none;">
                                <td colspan="9">
                                    <div class="empty-state">
                                        ไม่พบสินค้าที่ค้นหา
                                    </div>
                                </td>
                            </tr>

                            <?php if(count($products) > 0): ?>
                                <tr class="table-secondary fw-bold">
                                    <td colspan="3">รวมทั้งหมด</td>
                                    <td class="num"><?= number_format($totalIn, 0) ?></td>
                                    <td class="num"><?= number_format($totalOut, 0) ?></td>
                                    <td class="num"><?= number_format($totalRemain, 0) ?></td>
                                    <td class="num"><?= number_format($totalStockValue, 2) ?></td>
                                    <td colspan="2"></td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card table-card h-100">
            <div class="table-card-header">
                <h5 class="mb-1 fw-bold">Top 5 สินค้าขายดี</h5>
                <div class="text-muted small">เรียงจากจำนวนขายรวมใน sale_items</div>
            </div>

            <div class="card-body p-0">
                <table class="table table-bordered align-middle mb-0">
                    <thead>
                        <tr>
                            <th>สินค้า</th>
                            <th class="text-end">จำนวนขาย</th>
                            <th class="text-end">ยอดขาย</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($topProducts as $tp): ?>
                            <tr>
                                <td>
                                    <div class="fw-bold"><?= h($tp['code']) ?></div>
                                    <div class="small text-muted"><?= h($tp['name']) ?></div>
                                </td>
                                <td class="num"><?= number_format($tp['sold_qty'], 0) ?></td>
                                <td class="num"><?= number_format($tp['sold_amount'], 2) ?></td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if(count($topProducts) == 0): ?>
                            <tr>
                                <td colspan="3">
                                    <div class="empty-state">
                                        ยังไม่มีข้อมูลการขาย
                                    </div>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

</div>
</div>

</div>
</div>

<script>
function updateClock() {
    const now = new Date();

    const day = String(now.getDate()).padStart(2, '0');
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const year = now.getFullYear() + 543;
    const time = now.toLocaleTimeString('th-TH');

    const clock = document.getElementById('clock');
    if (clock) {
        clock.innerHTML = `วันที่ ${day}/${month}/${year} เวลา ${time} น.`;
    }
}

const searchInput = document.getElementById('tableSearch');
if (searchInput) {
    searchInput.addEventListener('input', function () {
        const keyword = this.value.toLowerCase().trim();
        const rows = document.querySelectorAll('.stock-row');
        const noResultRow = document.getElementById('noResultRow');
        let visibleCount = 0;

        rows.forEach(row => {
            const text = (row.dataset.filter || '').toLowerCase();
            const show = text.includes(keyword);
            row.style.display = show ? '' : 'none';
            if (show) visibleCount++;
        });

        if (noResultRow) {
            noResultRow.style.display = visibleCount === 0 && rows.length > 0 ? '' : 'none';
        }
    });
}

setInterval(updateClock, 1000);
updateClock();
</script>

</body>
</html>
