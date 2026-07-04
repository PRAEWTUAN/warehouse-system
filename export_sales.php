<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'sales', 'manager', 'warehouse']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

$role = $_SESSION['role'] ?? '';
$canViewCostProfit = in_array($role, ['admin', 'manager'], true);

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

function thaiDate($date) {
    if (!$date || $date === '0000-00-00') {
        return '-';
    }

    $ts = strtotime($date);
    if (!$ts) {
        return '-';
    }

    return date('d/m/', $ts) . (date('Y', $ts) + 543);
}

function thaiDateTime($dateTime) {
    if (!$dateTime || $dateTime === '0000-00-00 00:00:00') {
        return '-';
    }

    $ts = strtotime($dateTime);
    if (!$ts) {
        return '-';
    }

    return date('d/m/', $ts) . (date('Y', $ts) + 543) . date(' H:i:s', $ts);
}

function cleanCsvValue($value) {
    $value = (string)($value ?? '');
    $value = str_replace(["\r", "\n", "\t"], ' ', $value);
    return trim($value);
}

$keyword = trim($_GET['keyword'] ?? '');
$start_date = trim($_GET['start_date'] ?? '');
$end_date = trim($_GET['end_date'] ?? '');

$hasCustomerName = columnExists($pdo, 'customers', 'customer_name');
$hasCustomerNameAlt = columnExists($pdo, 'customers', 'name');
$hasCustomerCode = columnExists($pdo, 'customers', 'customer_code');
$hasCustomerPhone = columnExists($pdo, 'customers', 'phone');

$hasSalesCreatedAt = columnExists($pdo, 'sales', 'created_at');
$hasSalesCustomerName = columnExists($pdo, 'sales', 'customer_name');
$hasSalesTotalAmount = columnExists($pdo, 'sales', 'total_amount');
$hasSalesTotalCost = columnExists($pdo, 'sales', 'total_cost');
$hasSalesTotalProfit = columnExists($pdo, 'sales', 'total_profit');

$hasSaleItemsQty = columnExists($pdo, 'sale_items', 'qty');
$hasSaleItemsTotalPrice = columnExists($pdo, 'sale_items', 'total_price');
$hasSaleItemsTotalCost = columnExists($pdo, 'sale_items', 'total_cost');
$hasSaleItemsProfit = columnExists($pdo, 'sale_items', 'profit');
$hasSaleItemsSalePrice = columnExists($pdo, 'sale_items', 'sale_price');
$hasSaleItemsPrice = columnExists($pdo, 'sale_items', 'price');
$hasSaleItemsCostPrice = columnExists($pdo, 'sale_items', 'cost_price');
$hasSaleItemsUnitCost = columnExists($pdo, 'sale_items', 'unit_cost');

$hasLotSalePrice = columnExists($pdo, 'product_lots', 'sale_price');
$hasLotCostPrice = columnExists($pdo, 'product_lots', 'cost_price');

$hasProductSalePrice = columnExists($pdo, 'products', 'sale_price');
$hasProductPrice = columnExists($pdo, 'products', 'price');

$customerNameParts = [];
if ($hasCustomerName) {
    $customerNameParts[] = 'c.customer_name';
}
if ($hasCustomerNameAlt) {
    $customerNameParts[] = 'c.name';
}
if ($hasSalesCustomerName) {
    $customerNameParts[] = 's.customer_name';
}

$customerNameExpr = count($customerNameParts) > 0
    ? 'COALESCE(' . implode(', ', $customerNameParts) . ", 'ลูกค้าทั่วไป')"
    : "'ลูกค้าทั่วไป'";

$customerCodeExpr = $hasCustomerCode ? 'c.customer_code' : "''";
$customerPhoneExpr = $hasCustomerPhone ? 'c.phone' : "''";
$createdAtExpr = $hasSalesCreatedAt ? 's.created_at' : 'NULL';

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

$totalQtyExpr = $hasSaleItemsQty ? 'COALESCE(SUM(si.qty), 0)' : '0';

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

$totalAmountExpr = $hasSalesTotalAmount
    ? "COALESCE({$itemsTotalPriceExpr}, s.total_amount, 0)"
    : "COALESCE({$itemsTotalPriceExpr}, 0)";

$totalCostExpr = $hasSalesTotalCost
    ? "COALESCE({$itemsTotalCostExpr}, s.total_cost, 0)"
    : "COALESCE({$itemsTotalCostExpr}, 0)";

$totalProfitExpr = $hasSalesTotalProfit
    ? "COALESCE({$itemsTotalProfitExpr}, s.total_profit, 0)"
    : "COALESCE({$itemsTotalProfitExpr}, 0)";

$sql = "
    SELECT
        s.id,
        s.sale_date,
        {$createdAtExpr} AS created_at,
        {$customerCodeExpr} AS customer_code,
        {$customerPhoneExpr} AS customer_phone,
        {$customerNameExpr} AS customer_name,
        {$totalQtyExpr} AS total_qty,
        {$totalAmountExpr} AS total_amount,
        {$totalCostExpr} AS total_cost,
        {$totalProfitExpr} AS total_profit
    FROM sales s
    LEFT JOIN customers c ON s.customer_id = c.id
    LEFT JOIN sale_items si ON s.id = si.sale_id
    LEFT JOIN product_lots pl ON si.lot_id = pl.id
    LEFT JOIN products p ON si.product_id = p.id
    WHERE 1 = 1
";

$params = [];

if ($keyword !== '') {
    $searchParts = ["CAST(s.id AS CHAR) LIKE ?"];
    $params[] = "%{$keyword}%";

    if ($hasSalesCustomerName) {
        $searchParts[] = "s.customer_name LIKE ?";
        $params[] = "%{$keyword}%";
    }

    if ($hasCustomerCode) {
        $searchParts[] = "c.customer_code LIKE ?";
        $params[] = "%{$keyword}%";
    }

    if ($hasCustomerPhone) {
        $searchParts[] = "c.phone LIKE ?";
        $params[] = "%{$keyword}%";
    }

    if ($hasCustomerName) {
        $searchParts[] = "c.customer_name LIKE ?";
        $params[] = "%{$keyword}%";
    }

    if ($hasCustomerNameAlt) {
        $searchParts[] = "c.name LIKE ?";
        $params[] = "%{$keyword}%";
    }

    $sql .= " AND (" . implode(" OR ", $searchParts) . ")";
}

if ($start_date !== '') {
    $sql .= " AND s.sale_date >= ?";
    $params[] = $start_date;
}

if ($end_date !== '') {
    $sql .= " AND s.sale_date <= ?";
    $params[] = $end_date;
}

$sql .= "
    GROUP BY s.id
    ORDER BY s.sale_date DESC, s.id DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$sales = $stmt->fetchAll(PDO::FETCH_ASSOC);

$filename = "sales_report_" . date('Ymd_His') . ".csv";

header("Content-Type: text/csv; charset=utf-8");
header("Content-Disposition: attachment; filename={$filename}");
header("Pragma: no-cache");
header("Expires: 0");

$output = fopen("php://output", "w");

/*
    ใส่ UTF-8 BOM เพื่อให้ Excel เปิดภาษาไทยไม่เพี้ยน
*/
fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

$header = [
    "เลขที่บิล",
    "วันที่ขาย",
    "บันทึกเมื่อ",
    "รหัสลูกค้า",
    "ชื่อลูกค้า",
    "เบอร์โทร",
    "จำนวนชิ้น",
    "ยอดขายรวม"
];

if ($canViewCostProfit) {
    $header[] = "ต้นทุนจาก LOT";
    $header[] = "กำไรจริง";
    $header[] = "กำไร %";
}

fputcsv($output, $header);

$totalQty = 0;
$totalAmount = 0;
$totalCost = 0;
$totalProfit = 0;

foreach ($sales as $row) {
    $rowAmount = (float)($row['total_amount'] ?? 0);
    $rowCost = (float)($row['total_cost'] ?? 0);
    $rowProfit = (float)($row['total_profit'] ?? 0);
    $rowProfitRate = $rowAmount > 0 ? ($rowProfit / $rowAmount) * 100 : 0;

    $totalQty += (float)($row['total_qty'] ?? 0);
    $totalAmount += $rowAmount;
    $totalCost += $rowCost;
    $totalProfit += $rowProfit;

    $csvRow = [
        $row['id'],
        thaiDate($row['sale_date'] ?? ''),
        thaiDateTime($row['created_at'] ?? ''),
        cleanCsvValue($row['customer_code'] ?? ''),
        cleanCsvValue($row['customer_name'] ?? 'ลูกค้าทั่วไป'),
        cleanCsvValue($row['customer_phone'] ?? ''),
        (float)($row['total_qty'] ?? 0),
        number_format($rowAmount, 2, '.', '')
    ];

    if ($canViewCostProfit) {
        $csvRow[] = number_format($rowCost, 2, '.', '');
        $csvRow[] = number_format($rowProfit, 2, '.', '');
        $csvRow[] = number_format($rowProfitRate, 2, '.', '');
    }

    fputcsv($output, $csvRow);
}

$totalProfitRate = $totalAmount > 0 ? ($totalProfit / $totalAmount) * 100 : 0;

$summaryRow = [
    "รวมทั้งหมด",
    "",
    "",
    "",
    "",
    "",
    $totalQty,
    number_format($totalAmount, 2, '.', '')
];

if ($canViewCostProfit) {
    $summaryRow[] = number_format($totalCost, 2, '.', '');
    $summaryRow[] = number_format($totalProfit, 2, '.', '');
    $summaryRow[] = number_format($totalProfitRate, 2, '.', '');
}

fputcsv($output, []);
fputcsv($output, $summaryRow);

fclose($output);
exit;
