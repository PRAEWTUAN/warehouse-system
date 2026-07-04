<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'sales', 'warehouse']);

require_once "db.php";

if (file_exists("log_helper.php")) {
    require_once "log_helper.php";
}

date_default_timezone_set('Asia/Bangkok');

/*
    sell.php
    - สแกน lot_barcode เช่น UOK69015001 = ตัด LOT นั้นโดยตรง
    - สแกนรหัสสินค้า เช่น UOK690150 = ตัด FIFO ตามเดิม
    - ราคาขาย/ต้นทุนใช้จาก product_lots ตาม LOT จริง
    - ตรวจฝั่ง Server ไม่ให้ขายเกิน LOT จริง
*/

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function columnExists(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
        $stmt->execute([$column]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return false;
    }
}

function tableExists(PDO $pdo, string $table): bool {
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$table]);
        return (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

function buildInsertSql(string $table, array $data): array {
    $cols = array_keys($data);
    $marks = array_fill(0, count($cols), "?");
    $sql = "INSERT INTO `{$table}` (`" . implode("`, `", $cols) . "`) VALUES (" . implode(", ", $marks) . ")";
    return [$sql, array_values($data)];
}

function productSalePriceExpr(PDO $pdo, string $alias = "p"): string {
    $prefix = $alias !== "" ? "{$alias}." : "";
    if (columnExists($pdo, "products", "sale_price")) {
        return "{$prefix}sale_price";
    }
    if (columnExists($pdo, "products", "price")) {
        return "{$prefix}price";
    }
    return "0";
}

function lotSalePriceValue(PDO $pdo, array $lot, float $fallback = 0): float {
    if (columnExists($pdo, "product_lots", "sale_price")) {
        return (float)($lot['sale_price'] ?? 0);
    }

    return $fallback;
}

function customerNameExpr(PDO $pdo, string $alias = "c"): string {
    $parts = [];
    if (columnExists($pdo, "customers", "customer_name")) {
        $parts[] = "NULLIF({$alias}.customer_name, '')";
    }
    if (columnExists($pdo, "customers", "name")) {
        $parts[] = "NULLIF({$alias}.name, '')";
    }
    return count($parts) ? "COALESCE(" . implode(", ", $parts) . ", 'ลูกค้าทั่วไป')" : "'ลูกค้าทั่วไป'";
}

function syncProductQty(PDO $pdo, int $productId): void {
    if (!columnExists($pdo, "products", "qty")) {
        return;
    }

    $stmt = $pdo->prepare("
        UPDATE products
        SET qty = (
            SELECT COALESCE(SUM(remain_qty), 0)
            FROM product_lots
            WHERE product_id = ?
        )
        WHERE id = ?
    ");
    $stmt->execute([$productId, $productId]);
}

$productStatusWhere = columnExists($pdo, "products", "status") ? "WHERE p.status = 'active'" : "";
$salePriceExpr = productSalePriceExpr($pdo, "p");

if (columnExists($pdo, "product_lots", "sale_price")) {
    $fifoPriceExpr = "
        COALESCE(
            (
                SELECT pl2.sale_price
                FROM product_lots pl2
                WHERE pl2.product_id = p.id
                  AND pl2.remain_qty > 0
                  AND (pl2.expiry_date IS NULL OR pl2.expiry_date >= CURDATE())
                ORDER BY pl2.received_date ASC, pl2.id ASC
                LIMIT 1
            ),
            {$salePriceExpr},
            0
        )
    ";
} else {
    $fifoPriceExpr = "COALESCE({$salePriceExpr}, 0)";
}

$products = $pdo->query("
    SELECT
        p.id,
        p.code,
        p.name,
        {$fifoPriceExpr} AS sale_price,
        COALESCE(SUM(pl.remain_qty), 0) AS balance
    FROM products p
    LEFT JOIN product_lots pl
        ON p.id = pl.product_id
        AND pl.remain_qty > 0
        AND (pl.expiry_date IS NULL OR pl.expiry_date >= CURDATE())
    {$productStatusWhere}
    GROUP BY p.id, p.code, p.name, sale_price
    ORDER BY p.code ASC
")->fetchAll(PDO::FETCH_ASSOC);

$customerStatusWhere = columnExists($pdo, "customers", "status") ? "WHERE status = 'active'" : "";
$customers = $pdo->query("
    SELECT *
    FROM customers
    {$customerStatusWhere}
    ORDER BY id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $sale_date = $_POST['sale_date'] ?? date('Y-m-d');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sale_date)) {
        $sale_date = date('Y-m-d');
    }

    $customer_id = !empty($_POST['customer_id']) ? (int)$_POST['customer_id'] : null;
    $customer_name = "ลูกค้าทั่วไป";

    if ($customer_id) {
        $customerWhere = columnExists($pdo, "customers", "status")
            ? "AND status = 'active'"
            : "";

        $customerStmt = $pdo->prepare("
            SELECT *
            FROM customers
            WHERE id = ?
            {$customerWhere}
            LIMIT 1
        ");
        $customerStmt->execute([$customer_id]);
        $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);

        if ($customer) {
            if (!empty($customer['customer_name'])) {
                $customer_name = $customer['customer_name'];
            } elseif (!empty($customer['name'])) {
                $customer_name = $customer['name'];
            }
        } else {
            $customer_id = null;
        }
    }

    $product_ids = $_POST['product_id'] ?? [];
    $qtys = $_POST['qty'] ?? [];
    $scan_lot_ids = $_POST['scan_lot_id'] ?? [];

    try {
        $pdo->beginTransaction();

        $totalAmount = 0;
        $totalCost = 0;
        $totalProfit = 0;
        $validItems = [];

        foreach ($product_ids as $i => $product_id) {
            $product_id = (int)$product_id;
            $qty = (int)($qtys[$i] ?? 0);
            $scan_lot_id = (int)($scan_lot_ids[$i] ?? 0);

            if (!$product_id && $qty <= 0) {
                continue;
            }

            if (!$product_id || $qty <= 0) {
                continue;
            }

            $productActiveSql = columnExists($pdo, "products", "status") ? "AND status = 'active'" : "";
            $priceColumn = productSalePriceExpr($pdo, "");

            $productStmt = $pdo->prepare("
                SELECT
                    id,
                    code,
                    name,
                    {$priceColumn} AS product_sale_price
                FROM products
                WHERE id = ?
                {$productActiveSql}
                LIMIT 1
            ");
            $productStmt->execute([$product_id]);
            $product = $productStmt->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                throw new Exception("ไม่พบสินค้า หรือสินค้าถูกปิดใช้งานแล้ว");
            }

            $validItems[] = [
                'product_id' => $product_id,
                'code' => $product['code'],
                'name' => $product['name'],
                'qty' => $qty,
                'product_sale_price' => (float)($product['product_sale_price'] ?? 0),
                'sale_price' => 0,
                'scan_lot_id' => $scan_lot_id,
                'total_price' => 0,
                'total_cost' => 0,
                'profit' => 0,
                'lot_cuts' => []
            ];
        }

        if (count($validItems) === 0) {
            throw new Exception("กรุณาเลือกสินค้าอย่างน้อย 1 รายการ");
        }

        /*
            plannedLotRemain ใช้กันกรณีขายสินค้าตัวเดียวกันหลายแถวในบิลเดียว
            ไม่ให้รวมกันแล้วเกินยอด LOT จริง
        */
        $plannedLotRemain = [];

        foreach ($validItems as $key => $item) {
            $remainToCut = $item['qty'];
            $itemTotalPrice = 0;
            $itemTotalCost = 0;
            $lotCuts = [];

            if ($item['scan_lot_id'] > 0) {
                /*
                    สแกนบาร์โค้ด LOT: ตัด LOT นั้นโดยตรง
                */
                $lotsStmt = $pdo->prepare("
                    SELECT *
                    FROM product_lots
                    WHERE id = ?
                      AND product_id = ?
                    LIMIT 1
                    FOR UPDATE
                ");
                $lotsStmt->execute([$item['scan_lot_id'], $item['product_id']]);
                $lot = $lotsStmt->fetch(PDO::FETCH_ASSOC);

                if (!$lot) {
                    throw new Exception("ไม่พบ LOT ที่สแกน หรือ LOT ไม่ตรงกับสินค้า {$item['name']}");
                }

                $lotBarcodeText = $lot['lot_barcode'] ?? $lot['lot_no'];

                if (!empty($lot['expiry_date']) && $lot['expiry_date'] < $sale_date) {
                    throw new Exception("LOT {$lotBarcodeText} ของสินค้า {$item['name']} หมดอายุแล้ว ไม่สามารถขายได้");
                }

                $lotId = (int)$lot['id'];
                $available = array_key_exists($lotId, $plannedLotRemain)
                    ? (int)$plannedLotRemain[$lotId]
                    : (int)$lot['remain_qty'];

                if ($available <= 0) {
                    throw new Exception("LOT {$lotBarcodeText} ของสินค้า {$item['name']} ไม่มีสต๊อกคงเหลือ");
                }

                if ($item['qty'] > $available) {
                    throw new Exception("สินค้า {$item['name']} LOT {$lotBarcodeText} คงเหลือไม่พอ เหลือ {$available} ชิ้น");
                }

                $cutQty = $item['qty'];
                $costPrice = (float)$lot['cost_price'];
                $salePrice = lotSalePriceValue($pdo, $lot, (float)$item['product_sale_price']);

                if ($salePrice <= 0) {
                    throw new Exception("LOT {$lotBarcodeText} ของสินค้า {$item['name']} ยังไม่ได้กำหนดราคาขาย");
                }

                $lotCuts[] = [
                    'lot_id' => $lotId,
                    'lot_no' => $lot['lot_no'],
                    'lot_barcode' => $lotBarcodeText,
                    'qty' => $cutQty,
                    'cost_price' => $costPrice,
                    'sale_price' => $salePrice,
                    'total_cost' => $cutQty * $costPrice,
                    'total_price' => $cutQty * $salePrice,
                    'profit' => ($cutQty * $salePrice) - ($cutQty * $costPrice)
                ];

                $itemTotalPrice += $cutQty * $salePrice;
                $itemTotalCost += $cutQty * $costPrice;
                $plannedLotRemain[$lotId] = $available - $cutQty;
                $remainToCut = 0;

            } else {
                /*
                    สแกนรหัสสินค้า / เลือกสินค้า: ตัด FIFO
                */
                $lotsStmt = $pdo->prepare("
                    SELECT *
                    FROM product_lots
                    WHERE product_id = ?
                      AND remain_qty > 0
                      AND (expiry_date IS NULL OR expiry_date >= ?)
                    ORDER BY received_date ASC, id ASC
                    FOR UPDATE
                ");
                $lotsStmt->execute([$item['product_id'], $sale_date]);
                $lots = $lotsStmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($lots as $lot) {
                    if ($remainToCut <= 0) {
                        break;
                    }

                    $lotId = (int)$lot['id'];
                    $available = array_key_exists($lotId, $plannedLotRemain)
                        ? (int)$plannedLotRemain[$lotId]
                        : (int)$lot['remain_qty'];

                    if ($available <= 0) {
                        continue;
                    }

                    $cutQty = min($remainToCut, $available);
                    $costPrice = (float)$lot['cost_price'];
                    $salePrice = lotSalePriceValue($pdo, $lot, (float)$item['product_sale_price']);
                    $lotBarcodeText = $lot['lot_barcode'] ?? $lot['lot_no'];

                    if ($salePrice <= 0) {
                        throw new Exception("LOT {$lotBarcodeText} ของสินค้า {$item['name']} ยังไม่ได้กำหนดราคาขาย");
                    }

                    $lotCuts[] = [
                        'lot_id' => $lotId,
                        'lot_no' => $lot['lot_no'],
                        'lot_barcode' => $lotBarcodeText,
                        'qty' => $cutQty,
                        'cost_price' => $costPrice,
                        'sale_price' => $salePrice,
                        'total_cost' => $cutQty * $costPrice,
                        'total_price' => $cutQty * $salePrice,
                        'profit' => ($cutQty * $salePrice) - ($cutQty * $costPrice)
                    ];

                    $itemTotalPrice += $cutQty * $salePrice;
                    $itemTotalCost += $cutQty * $costPrice;
                    $plannedLotRemain[$lotId] = $available - $cutQty;
                    $remainToCut -= $cutQty;
                }
            }

            if ($remainToCut > 0) {
                throw new Exception("LOT ของสินค้า {$item['name']} ไม่พอ หรือหมดอายุแล้ว ขาดอีก {$remainToCut} ชิ้น");
            }

            $itemProfit = $itemTotalPrice - $itemTotalCost;

            $validItems[$key]['total_price'] = $itemTotalPrice;
            $validItems[$key]['total_cost'] = $itemTotalCost;
            $validItems[$key]['profit'] = $itemProfit;
            $validItems[$key]['sale_price'] = $item['qty'] > 0 ? ($itemTotalPrice / $item['qty']) : 0;
            $validItems[$key]['lot_cuts'] = $lotCuts;

            $totalAmount += $itemTotalPrice;
            $totalCost += $itemTotalCost;
            $totalProfit += $itemProfit;
        }

        $saleData = [
            'sale_date' => $sale_date,
            'customer_id' => $customer_id ?: null,
            'customer_name' => $customer_name,
            'total_amount' => $totalAmount
        ];

        if (columnExists($pdo, "sales", "total_cost")) {
            $saleData['total_cost'] = $totalCost;
        }

        if (columnExists($pdo, "sales", "total_profit")) {
            $saleData['total_profit'] = $totalProfit;
        }

        [$saleSql, $saleParams] = buildInsertSql("sales", $saleData);
        $saleStmt = $pdo->prepare($saleSql);
        $saleStmt->execute($saleParams);

        $sale_id = (int)$pdo->lastInsertId();

        foreach ($validItems as $item) {
            $usedLotTexts = [];

            foreach ($item['lot_cuts'] as $cut) {
                $updateLot = $pdo->prepare("
                    UPDATE product_lots
                    SET remain_qty = remain_qty - ?
                    WHERE id = ?
                      AND remain_qty >= ?
                ");
                $updateLot->execute([$cut['qty'], $cut['lot_id'], $cut['qty']]);

                if ($updateLot->rowCount() !== 1) {
                    throw new Exception("ไม่สามารถตัด LOT {$cut['lot_barcode']} ได้ เนื่องจากยอดคงเหลือเปลี่ยนไป กรุณาลองใหม่อีกครั้ง");
                }

                $saleItemData = [
                    'sale_id' => $sale_id,
                    'product_id' => $item['product_id'],
                    'lot_id' => $cut['lot_id'],
                    'qty' => $cut['qty'],
                    'cost_price' => $cut['cost_price']
                ];

                if (columnExists($pdo, "sale_items", "sale_price")) {
                    $saleItemData['sale_price'] = $cut['sale_price'];
                } elseif (columnExists($pdo, "sale_items", "price")) {
                    $saleItemData['price'] = $cut['sale_price'];
                }

                if (columnExists($pdo, "sale_items", "total_cost")) {
                    $saleItemData['total_cost'] = $cut['total_cost'];
                }

                if (columnExists($pdo, "sale_items", "total_price")) {
                    $saleItemData['total_price'] = $cut['total_price'];
                }

                if (columnExists($pdo, "sale_items", "profit")) {
                    $saleItemData['profit'] = $cut['profit'];
                }

                [$itemSql, $itemParams] = buildInsertSql("sale_items", $saleItemData);
                $itemStmt = $pdo->prepare($itemSql);
                $itemStmt->execute($itemParams);

                $usedLotTexts[] = $cut['lot_barcode'] . " จำนวน " . $cut['qty'];
            }

            $description = "ขายสินค้า";
            if ($customer_name !== "") {
                $description .= " - " . $customer_name;
            }

            $lotNote = "เลขบิล: {$sale_id} | LOT: " . implode(", ", $usedLotTexts);

            $avgCost = $item['qty'] > 0 ? $item['total_cost'] / $item['qty'] : 0;

            $movementData = [
                'product_id' => $item['product_id'],
                'movement_date' => $sale_date,
                'description' => $description,
                'in_qty' => 0,
                'out_qty' => $item['qty'],
                'note' => $lotNote,
                'movement_type' => 'OUT'
            ];

            if (columnExists($pdo, "stock_movements", "unit_cost")) {
                $movementData['unit_cost'] = $avgCost;
            }

            if (columnExists($pdo, "stock_movements", "unit_price")) {
                $movementData['unit_price'] = $item['qty'] > 0 ? ($item['total_price'] / $item['qty']) : 0;
            }

            if (columnExists($pdo, "stock_movements", "total_cost")) {
                $movementData['total_cost'] = $item['total_cost'];
            }

            if (columnExists($pdo, "stock_movements", "total_price")) {
                $movementData['total_price'] = $item['total_price'];
            }

            [$moveSql, $moveParams] = buildInsertSql("stock_movements", $movementData);
            $stockStmt = $pdo->prepare($moveSql);
            $stockStmt->execute($moveParams);

            syncProductQty($pdo, (int)$item['product_id']);

            if (function_exists("saveLog")) {
                saveLog($pdo, "ขายสินค้า", "สินค้า {$item['name']} จำนวน {$item['qty']} {$lotNote}");
            }
        }

        $pdo->commit();

        header("Location: sale_detail.php?id=" . $sale_id);
        exit;

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $error = $e->getMessage();
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>ขายสินค้า / ออกบิล | U.OK ERP</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
body {
    background:#f5f6f8;
    color:#111827;
    font-family:"Segoe UI", Tahoma, sans-serif;
}
.page-wrap {
    max-width:1180px;
}
.page-title {
    display:flex;
    align-items:flex-start;
    justify-content:space-between;
    gap:16px;
    margin-bottom:16px;
}
.page-title h1 {
    margin:0;
    font-size:32px;
    font-weight:900;
}
.page-title p {
    margin:6px 0 0;
    color:#6b7280;
}
.form-card {
    background:#fff;
    border:1px solid #d1d5db;
    border-radius:14px;
    padding:24px;
    box-shadow:0 8px 26px rgba(15,23,42,.06);
}
label {
    font-weight:800;
    margin-bottom:6px;
}
.table-responsive {
    border:1px solid #d1d5db;
    border-radius:12px;
    overflow:visible;
}
.table {
    margin-bottom:0;
}
.table thead th {
    background:#111827;
    color:white;
    white-space:nowrap;
    vertical-align:middle;
}
.table td {
    vertical-align:middle;
}
.btn {
    border-radius:9px;
    font-weight:800;
}
.help-box {
    background:#f8fafc;
    border:1px solid #e5e7eb;
    border-radius:12px;
    padding:14px 16px;
    color:#4b5563;
    font-size:14px;
}
.help-box strong {
    color:#111827;
}
.step-box {
    display:grid;
    grid-template-columns:repeat(4, 1fr);
    gap:10px;
    margin-bottom:16px;
}
.step-item {
    background:#eff6ff;
    border:1px solid #bfdbfe;
    color:#1e3a8a;
    border-radius:12px;
    padding:12px;
    font-size:13px;
}
.step-item strong {
    display:block;
    font-size:15px;
    margin-bottom:2px;
}
.barcode-box {
    background:#ecfdf5;
    border:1px solid #bbf7d0;
    border-radius:12px;
    padding:16px;
    margin-bottom:16px;
}
.barcode-title {
    font-weight:900;
    color:#166534;
}
.customer-search-box {
    position: relative;
}
.customer-result {
    position: absolute;
    top: 44px;
    left: 0;
    right: 0;
    background: #ffffff;
    border: 1px solid #d1d5db;
    border-radius: 8px;
    max-height: 260px;
    overflow-y: auto;
    z-index: 9999;
    display: none;
    box-shadow: 0 12px 30px rgba(0,0,0,.14);
}
.customer-item {
    padding: 10px 12px;
    cursor: pointer;
    border-bottom: 1px solid #e5e7eb;
    background: #ffffff;
}
.customer-item:hover {
    background: #eff6ff;
}
.customer-item strong {
    color: #111827;
}
.customer-item small {
    display: block;
    color: #6b7280;
    margin-top: 3px;
}
.selected-customer {
    margin-top: 8px;
    padding: 10px 12px;
    background: #f8fafc;
    border: 1px solid #d1d5db;
    border-radius: 8px;
    color: #111827;
    font-size: 14px;
}
.lot-scan-text {
    font-size: 13px;
    white-space: nowrap;
}
.lot-scan-badge {
    display:inline-block;
    background:#eef2ff;
    color:#3730a3;
    padding:4px 8px;
    border-radius:8px;
    font-weight:900;
}
.fifo-badge {
    display:inline-block;
    background:#f3f4f6;
    color:#4b5563;
    padding:4px 8px;
    border-radius:8px;
    font-weight:900;
}
.summary-grid {
    display:grid;
    grid-template-columns:repeat(3, minmax(0, 1fr));
    gap:12px;
    margin-top:18px;
}
.summary-box {
    border:1px solid #d1d5db;
    border-radius:12px;
    background:#f8fafc;
    padding:14px 16px;
}
.summary-box .label {
    color:#6b7280;
    font-size:13px;
    margin-bottom:4px;
}
.summary-box .value {
    font-size:24px;
    font-weight:900;
}
.summary-box.total {
    background:#111827;
    color:#ffffff;
    border-color:#111827;
}
.summary-box.total .label {
    color:#cbd5e1;
}
.quick-actions {
    display:flex;
    gap:8px;
    flex-wrap:wrap;
    margin-top:14px;
}
.form-control:focus,
.form-select:focus {
    border-color:#2563eb;
    box-shadow:0 0 0 .2rem rgba(37,99,235,.12);
}
.empty-row-note {
    font-size:13px;
    color:#6b7280;
}
@media (max-width: 992px) {
    .step-box,
    .summary-grid {
        grid-template-columns:1fr;
    }
}
@media print {
    /* ซ่อนเฉพาะเมนูซ้าย ไม่ซ่อนปุ่มบนหน้าขาย */
    .sidebar-modern,
    .customer-result {
        display:none !important;
    }

    .col-md-2 {
        display:none !important;
    }

    .col-md-10 {
        width:100% !important;
        max-width:100% !important;
        flex:0 0 100% !important;
    }

    body {
        background:#fff;
    }

    .form-card {
        box-shadow:none;
        border:1px solid #d1d5db;
    }

    .page-wrap {
        max-width:100% !important;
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

<div class="col-md-10">
<div class="container page-wrap mt-4 mb-5">

<div class="page-title">
    <div>
        <h1>ขายสินค้า / ออกบิล</h1>
        <p>สแกนบาร์โค้ด LOT เช่น UOK69015001 เพื่อตัด LOT นั้นโดยตรง หรือสแกนรหัสสินค้า UOK690150 เพื่อตัด FIFO</p>
    </div>
    <a class="btn btn-outline-secondary" href="index.php">กลับภาพรวมคลัง</a>
</div>

<div class="step-box">
    <div class="step-item"><strong>1. สแกน/เลือกสินค้า</strong>สแกนบาร์โค้ด LOT หรือพิมพ์รหัสสินค้า</div>
    <div class="step-item"><strong>2. เลือกลูกค้า</strong>ค้นหาด้วยเบอร์ ชื่อ หรือรหัสลูกค้า</div>
    <div class="step-item"><strong>3. ตรวจรายการ</strong>ดู LOT จำนวน และยอดรวมก่อนบันทึก</div>
    <div class="step-item"><strong>4. ยืนยันขาย</strong>ระบบจะตัด LOT และออกเลขบิลอัตโนมัติ</div>
</div>

<div class="form-card">

<?php if ($error): ?>
<div class="alert alert-danger fw-bold">
    <?= h($error) ?>
</div>
<?php endif; ?>

<div class="help-box mb-3">
    <strong>วิธีตัดสต๊อก:</strong>
    สแกน <strong>UOK69015001</strong> = ตัด LOT นั้นโดยตรง /
    สแกน <strong>UOK690150</strong> หรือเลือกสินค้าด้วยมือ = ตัด LOT เก่าก่อนแบบ FIFO
</div>

<form method="post" id="saleForm" onsubmit="return confirmSale();">

<div class="barcode-box">
    <label class="barcode-title">สแกนหรือพิมพ์บาร์โค้ดสินค้า / บาร์โค้ด LOT</label>

    <div class="input-group input-group-lg mt-2">
        <input
            type="text"
            id="barcode"
            class="form-control"
            placeholder="เช่น UOK69015001 หรือ UOK690150 แล้วกด Enter"
            autocomplete="off"
            autofocus
        >

        <button type="button" class="btn btn-success" onclick="searchBarcode()">
            เพิ่มสินค้า
        </button>
    </div>

    <small class="text-muted">
        ถ้าเป็นบาร์โค้ด LOT ระบบจะตัด LOT นั้นทันที ถ้าเป็นรหัสสินค้า ระบบจะตัด FIFO
    </small>
</div>

<div class="row">
    <div class="col-md-4 mb-3">
        <label>วันที่ขาย</label>
        <input class="form-control" type="date" name="sale_date" value="<?= date('Y-m-d') ?>" required>
    </div>

    <div class="col-md-8 mb-3">
        <label>ลูกค้า</label>

        <div class="customer-search-box">
            <input
                type="text"
                id="customer_phone"
                class="form-control"
                placeholder="ค้นหาลูกค้าด้วยเบอร์โทร ชื่อ หรือรหัสลูกค้า"
                autocomplete="off"
            >

            <input type="hidden" name="customer_id" id="customer_id" value="">

            <div id="customer_result" class="customer-result"></div>

            <div id="selected_customer" class="selected-customer" data-customer-text="ลูกค้าทั่วไป">
                ลูกค้าทั่วไป
            </div>

            <small class="text-muted">
                ถ้าไม่เลือกลูกค้า ระบบจะบันทึกเป็นลูกค้าทั่วไป
            </small>
        </div>
    </div>
</div>

<div class="table-responsive">
<table class="table table-bordered align-middle" id="saleTable">
<thead>
<tr>
    <th style="min-width:270px;">สินค้า</th>
    <th width="170">LOT ที่ขาย</th>
    <th width="120" class="text-end">คงเหลือ</th>
    <th width="130" class="text-end">ราคาขาย</th>
    <th width="130" class="text-end">จำนวนขาย</th>
    <th width="130" class="text-end">รวมขาย</th>
    <th width="80" class="text-center">ลบ</th>
</tr>
</thead>

<tbody>
<tr>
    <td>
        <select class="form-select product-select" name="product_id[]" onchange="updateRow(this)">
            <option value="">เลือกสินค้า</option>
            <?php foreach($products as $p): ?>
                <?php
                    $balance = (int)$p['balance'];
                    $optionText = $p['code'] . ' - ' . $p['name'] . ' | คงเหลือ ' . number_format($balance, 0) . ' | ราคา ' . number_format((float)$p['sale_price'], 2);
                ?>
                <option
                    value="<?= h($p['id']) ?>"
                    data-balance="<?= $balance ?>"
                    data-price="<?= h($p['sale_price']) ?>"
                    <?= $balance <= 0 ? 'disabled' : '' ?>
                >
                    <?= h($optionText) ?><?= $balance <= 0 ? ' (หมด)' : '' ?>
                </option>
            <?php endforeach; ?>
        </select>

        <input type="hidden" name="scan_lot_id[]" class="scan-lot-id" value="">
        <input type="hidden" class="scan-lot-barcode" value="">
        <input type="hidden" class="scan-lot-balance" value="">
        <div class="empty-row-note mt-1">เลือกสินค้าเอง = ระบบตัด FIFO ให้อัตโนมัติ</div>
    </td>

    <td class="lot-scan-text">
        <span class="fifo-badge">FIFO</span>
    </td>

    <td class="balance-text text-end">0</td>
    <td class="price-text text-end">0.00</td>

    <td>
        <input class="form-control qty-input text-end" type="number" name="qty[]" min="1" step="1" oninput="updateTotal(this)">
    </td>

    <td class="row-total text-end fw-bold">0.00</td>

    <td class="text-center">
        <button type="button" class="btn btn-danger btn-sm" onclick="removeRow(this)">
            ลบ
        </button>
    </td>
</tr>
</tbody>
</table>
</div>

<div class="quick-actions">
    <button type="button" class="btn btn-secondary" onclick="addRow()">
        เพิ่มแถวสินค้า
    </button>

    <button type="button" class="btn btn-outline-danger" onclick="clearAllRows()">
        ล้างรายการทั้งหมด
    </button>

    <a class="btn btn-outline-primary" href="customers.php">
        จัดการลูกค้า
    </a>
</div>

<div class="summary-grid">
    <div class="summary-box">
        <div class="label">จำนวนรายการ</div>
        <div class="value" id="itemCount">0</div>
    </div>
    <div class="summary-box">
        <div class="label">จำนวนชิ้นรวม</div>
        <div class="value" id="totalQty">0</div>
    </div>
    <div class="summary-box total">
        <div class="label">ยอดขายรวม</div>
        <div class="value" id="grandTotal">0.00</div>
    </div>
</div>

<div class="d-flex gap-2 flex-wrap mt-4">
    <button type="submit" class="btn btn-primary btn-lg">
        ยืนยันและบันทึกการขาย
    </button>

    <button type="button" class="btn btn-outline-secondary btn-lg" onclick="window.print()">
        พิมพ์หน้านี้เพื่อตรวจรายการ
    </button>

    <a class="btn btn-outline-secondary btn-lg" href="index.php">
        ยกเลิก / กลับภาพรวมคลัง
    </a>
</div>

</form>

</div>

</div>
</div>

</div>
</div>

<script>
const customers = <?= json_encode($customers, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

const customerPhoneInput = document.getElementById("customer_phone");
const customerIdInput = document.getElementById("customer_id");
const customerResultBox = document.getElementById("customer_result");
const selectedCustomerBox = document.getElementById("selected_customer");
const barcodeInput = document.getElementById("barcode");

function escapeHtml(value) {
    return String(value ?? "")
        .replaceAll("&", "&amp;")
        .replaceAll("<", "&lt;")
        .replaceAll(">", "&gt;")
        .replaceAll('"', "&quot;")
        .replaceAll("'", "&#039;");
}

function resetCustomerToGeneral() {
    if (customerIdInput) {
        customerIdInput.value = "";
    }

    if (selectedCustomerBox) {
        selectedCustomerBox.dataset.customerText = "ลูกค้าทั่วไป";
        selectedCustomerBox.innerHTML = "ลูกค้าทั่วไป";
    }
}

function hideCustomerResult() {
    if (customerResultBox) {
        customerResultBox.style.display = "none";
    }
}

function selectCustomer(customer) {
    let customerId = customer.id ?? "";
    let customerCode = customer.customer_code ?? customer.code ?? "-";
    let customerName = customer.customer_name ?? customer.name ?? "-";
    let customerPhone = customer.phone ?? "-";

    customerIdInput.value = customerId;
    customerPhoneInput.value = customerPhone === "-" ? "" : customerPhone;

    let customerText = customerCode + " - " + customerName + " | " + customerPhone;
    selectedCustomerBox.dataset.customerText = customerText;

    selectedCustomerBox.innerHTML =
        "เลือกลูกค้า: <strong>" + escapeHtml(customerName) + "</strong><br>" +
        "<small>รหัสลูกค้า: " + escapeHtml(customerCode) + " | เบอร์: " + escapeHtml(customerPhone) + "</small>";

    hideCustomerResult();

    if (barcodeInput) {
        barcodeInput.focus();
    }
}

function searchCustomer() {
    if (!customerPhoneInput || !customerResultBox) {
        return;
    }

    let keyword = customerPhoneInput.value.trim().toLowerCase();

    resetCustomerToGeneral();

    if (keyword.length < 2) {
        customerResultBox.innerHTML = "";
        hideCustomerResult();
        return;
    }

    let matchedCustomers = customers.filter(customer => {
        let phone = String(customer.phone ?? "").toLowerCase();
        let name = String(customer.customer_name ?? customer.name ?? "").toLowerCase();
        let code = String(customer.customer_code ?? customer.code ?? "").toLowerCase();

        return phone.includes(keyword) || name.includes(keyword) || code.includes(keyword);
    }).slice(0, 10);

    customerResultBox.innerHTML = "";

    if (matchedCustomers.length === 0) {
        customerResultBox.innerHTML =
            '<div class="customer-item">' +
            '<strong>ไม่พบลูกค้าจากข้อมูลนี้</strong>' +
            '<small>ระบบจะบันทึกเป็นลูกค้าทั่วไป หรือไปเพิ่มข้อมูลลูกค้าก่อนขายได้</small>' +
            '</div>';
        customerResultBox.style.display = "block";
        return;
    }

    matchedCustomers.forEach(customer => {
        let customerCode = customer.customer_code ?? customer.code ?? "-";
        let customerName = customer.customer_name ?? customer.name ?? "-";
        let customerPhone = customer.phone ?? "-";
        let province = customer.province ?? "";
        let district = customer.district ?? "";
        let subdistrict = customer.subdistrict ?? "";

        let item = document.createElement("div");
        item.className = "customer-item";
        item.innerHTML =
            "<strong>" + escapeHtml(customerName) + "</strong>" +
            "<small>รหัส: " + escapeHtml(customerCode) + " | เบอร์: " + escapeHtml(customerPhone) + "</small>" +
            "<small>" + escapeHtml((subdistrict + " " + district + " " + province).trim()) + "</small>";

        item.addEventListener("click", function() {
            selectCustomer(customer);
        });

        customerResultBox.appendChild(item);
    });

    customerResultBox.style.display = "block";
}

if (customerPhoneInput) {
    customerPhoneInput.addEventListener("input", searchCustomer);

    customerPhoneInput.addEventListener("keydown", function(e) {
        if (e.key === "Escape") {
            hideCustomerResult();
        }
    });
}

document.addEventListener("click", function(e) {
    if (!e.target.closest(".customer-search-box")) {
        hideCustomerResult();
    }
});

if (barcodeInput) {
    barcodeInput.addEventListener("keydown", function(e) {
        if (e.key === "Enter") {
            e.preventDefault();
            searchBarcode();
        }
    });
}

window.addEventListener("load", function() {
    if (barcodeInput) {
        barcodeInput.focus();
    }
    updateGrandTotal();
});

function searchBarcode() {
    if (!barcodeInput) {
        return;
    }

    let barcode = barcodeInput.value.trim();

    if (barcode === "") {
        alert("กรุณาสแกนหรือพิมพ์รหัสสินค้า");
        barcodeInput.focus();
        return;
    }

    fetch("find_product_by_barcode.php?barcode=" + encodeURIComponent(barcode))
        .then(response => response.json())
        .then(data => {
            if (!data.success) {
                alert(data.message || "ไม่พบสินค้า");
                barcodeInput.value = "";
                barcodeInput.focus();
                return;
            }

            addProductFromBarcode(data.product);

            barcodeInput.value = "";
            barcodeInput.focus();
        })
        .catch(error => {
            console.error(error);
            alert("เกิดข้อผิดพลาดในการค้นหาสินค้า กรุณาตรวจสอบไฟล์ find_product_by_barcode.php");
            barcodeInput.value = "";
            barcodeInput.focus();
        });
}

function addProductFromBarcode(product) {
    let rows = document.querySelectorAll("#saleTable tbody tr");

    let scannedLotId = product.lot_id ? String(product.lot_id) : "";

    for (let row of rows) {
        let select = row.querySelector(".product-select");
        let qtyInput = row.querySelector(".qty-input");
        let rowLotId = row.querySelector(".scan-lot-id").value || "";

        if (select.value == product.id && rowLotId == scannedLotId) {
            let balance = getRowBalance(row);
            let currentQty = Number(qtyInput.value || 0);

            if (currentQty + 1 > balance) {
                alert("จำนวนขายเกินสินค้าคงเหลือ");
                return;
            }

            qtyInput.value = currentQty + 1;
            updateTotal(qtyInput);
            return;
        }
    }

    let targetRow = null;

    for (let row of rows) {
        let select = row.querySelector(".product-select");
        let qtyInput = row.querySelector(".qty-input");

        if (select.value === "" && qtyInput.value === "") {
            targetRow = row;
            break;
        }
    }

    if (!targetRow) {
        addRow();
        let allRows = document.querySelectorAll("#saleTable tbody tr");
        targetRow = allRows[allRows.length - 1];
    }

    let select = targetRow.querySelector(".product-select");
    let qtyInput = targetRow.querySelector(".qty-input");

    let foundOption = false;

    for (let i = 0; i < select.options.length; i++) {
        if (select.options[i].value == product.id) {
            if (select.options[i].disabled) {
                alert("สินค้านี้ไม่มี LOT ที่พร้อมขาย หรือสต๊อกหมดแล้ว");
                return;
            }
            select.selectedIndex = i;
            foundOption = true;
            break;
        }
    }

    if (!foundOption) {
        alert("พบสินค้าในระบบ แต่ไม่มี LOT ที่พร้อมขาย หรือสินค้าไม่อยู่ในรายการขาย");
        return;
    }

    clearScanLot(targetRow);
    updateRow(select);

    if (scannedLotId !== "") {
        setScanLot(targetRow, product);
    }

    qtyInput.value = 1;
    updateTotal(qtyInput);
}

function clearScanLot(row) {
    row.querySelector(".scan-lot-id").value = "";
    row.querySelector(".scan-lot-barcode").value = "";
    row.querySelector(".scan-lot-balance").value = "";
    row.querySelector(".lot-scan-text").innerHTML = '<span class="fifo-badge">FIFO</span>';
}

function setScanLot(row, product) {
    let lotId = product.lot_id ? String(product.lot_id) : "";
    let lotNo = product.lot_no || "-";
    let lotBarcode = product.lot_barcode || "";
    let lotBalance = Number(product.stock_qty || 0);

    row.querySelector(".scan-lot-id").value = lotId;
    row.querySelector(".scan-lot-barcode").value = lotBarcode;
    row.querySelector(".scan-lot-balance").value = lotBalance;

    row.querySelector(".lot-scan-text").innerHTML =
        '<span class="lot-scan-badge">' + escapeHtml(lotNo) + '</span>' +
        '<br><small class="text-muted">' + escapeHtml(lotBarcode) + '</small>';

    row.querySelector(".balance-text").innerText = lotBalance.toLocaleString("th-TH");

    let select = row.querySelector(".product-select");
    let option = select.options[select.selectedIndex];
    let salePrice = Number(product.sale_price || product.price || option.dataset.price || 0);

    if (salePrice > 0) {
        option.dataset.price = salePrice;
        row.querySelector(".price-text").innerText = salePrice.toFixed(2);
    }

    let qtyInput = row.querySelector(".qty-input");
    qtyInput.max = lotBalance;
}

function getRowBalance(row) {
    let lotId = row.querySelector(".scan-lot-id").value || "";

    if (lotId !== "") {
        return Number(row.querySelector(".scan-lot-balance").value || 0);
    }

    let select = row.querySelector(".product-select");
    let option = select.options[select.selectedIndex];

    return Number(option.dataset.balance || 0);
}

function updateRow(select) {
    let row = select.closest("tr");
    let option = select.options[select.selectedIndex];

    clearScanLot(row);

    let balance = Number(option.dataset.balance || 0);
    let price = Number(option.dataset.price || 0);

    row.querySelector(".balance-text").innerText = balance.toLocaleString("th-TH");
    row.querySelector(".price-text").innerText = price.toFixed(2);

    let qtyInput = row.querySelector(".qty-input");
    qtyInput.max = balance;

    if (select.value !== "" && balance > 0 && Number(qtyInput.value || 0) <= 0) {
        qtyInput.value = 1;
    }

    if (select.value === "") {
        qtyInput.value = "";
        qtyInput.removeAttribute("max");
    }

    updateTotal(qtyInput);
}

function updateTotal(input) {
    let row = input.closest("tr");
    let select = row.querySelector(".product-select");
    let option = select.options[select.selectedIndex];

    let price = Number(option.dataset.price || 0);
    let qty = Number(input.value || 0);
    let balance = getRowBalance(row);

    if (select.value && qty > balance) {
        input.value = balance;
        qty = balance;
        alert("จำนวนขายมากกว่าสินค้าคงเหลือ ระบบปรับให้เท่ากับจำนวนคงเหลือแล้ว");
    }

    if (select.value && qty < 1) {
        input.value = 1;
        qty = 1;
    }

    row.querySelector(".row-total").innerText = (price * qty).toFixed(2);

    updateGrandTotal();
}

function updateGrandTotal() {
    let total = 0;
    let itemCount = 0;
    let totalQty = 0;

    document.querySelectorAll("#saleTable tbody tr").forEach(row => {
        let select = row.querySelector(".product-select");
        let qtyInput = row.querySelector(".qty-input");
        let qty = Number(qtyInput.value || 0);
        let rowTotal = Number(row.querySelector(".row-total").innerText || 0);

        if (select.value && qty > 0) {
            itemCount += 1;
            totalQty += qty;
            total += rowTotal;
        }
    });

    document.getElementById("itemCount").innerText = itemCount.toLocaleString("th-TH");
    document.getElementById("totalQty").innerText = totalQty.toLocaleString("th-TH");
    document.getElementById("grandTotal").innerText = total.toFixed(2);
}

function addRow() {
    let table = document.querySelector("#saleTable tbody");
    let firstRow = table.querySelector("tr");
    let newRow = firstRow.cloneNode(true);

    newRow.querySelector(".product-select").selectedIndex = 0;
    newRow.querySelector(".qty-input").value = "";
    newRow.querySelector(".qty-input").removeAttribute("max");
    clearScanLot(newRow);

    newRow.querySelector(".balance-text").innerText = "0";
    newRow.querySelector(".price-text").innerText = "0.00";
    newRow.querySelector(".row-total").innerText = "0.00";

    table.appendChild(newRow);
    updateGrandTotal();

    let select = newRow.querySelector(".product-select");
    if (select) {
        select.focus();
    }
}

function rowHasData(row) {
    let select = row.querySelector(".product-select");
    let qtyInput = row.querySelector(".qty-input");
    return select.value !== "" || qtyInput.value !== "";
}

function resetRow(row) {
    row.querySelector(".product-select").selectedIndex = 0;
    row.querySelector(".qty-input").value = "";
    row.querySelector(".qty-input").removeAttribute("max");
    clearScanLot(row);
    row.querySelector(".balance-text").innerText = "0";
    row.querySelector(".price-text").innerText = "0.00";
    row.querySelector(".row-total").innerText = "0.00";
}

function removeRow(btn) {
    let row = btn.closest("tr");
    let table = document.querySelector("#saleTable tbody");

    if (rowHasData(row)) {
        if (!confirm("ต้องการลบรายการสินค้านี้ออกจากบิลใช่หรือไม่?")) {
            return;
        }
    }

    if (table.rows.length > 1) {
        row.remove();
    } else {
        resetRow(row);
    }

    updateGrandTotal();

    if (barcodeInput) {
        barcodeInput.focus();
    }
}

function clearAllRows() {
    if (!confirm("ต้องการล้างรายการสินค้าทั้งหมดในบิลนี้ใช่หรือไม่?")) {
        return;
    }

    let table = document.querySelector("#saleTable tbody");

    while (table.rows.length > 1) {
        table.deleteRow(1);
    }

    resetRow(table.rows[0]);
    updateGrandTotal();

    if (barcodeInput) {
        barcodeInput.focus();
    }
}

function confirmSale() {
    let customerText = "ลูกค้าทั่วไป";

    if (selectedCustomerBox && selectedCustomerBox.dataset.customerText) {
        customerText = selectedCustomerBox.dataset.customerText;
    }

    let saleDateInput = document.querySelector('input[name="sale_date"]');
    let saleDate = saleDateInput ? saleDateInput.value : "";

    let total = document.getElementById("grandTotal").innerText;
    let itemCount = document.getElementById("itemCount").innerText;
    let totalQty = document.getElementById("totalQty").innerText;

    let rows = document.querySelectorAll("#saleTable tbody tr");
    let itemTexts = [];
    let hasValidItem = false;

    for (let row of rows) {
        let productSelect = row.querySelector(".product-select");
        let qtyInput = row.querySelector(".qty-input");

        let productId = productSelect.value;
        let qty = Number(qtyInput.value || 0);

        if (productId && qty > 0) {
            hasValidItem = true;

            let productText = productSelect.options[productSelect.selectedIndex].text.trim();
            let balance = getRowBalance(row);
            let price = Number(productSelect.options[productSelect.selectedIndex].dataset.price || 0);
            let lotText = row.querySelector(".lot-scan-text").innerText.trim() || "FIFO";
            let rowTotal = price * qty;

            if (qty > balance) {
                alert("จำนวนขายมากกว่าสินค้าคงเหลือ\n\nสินค้า: " + productText);
                qtyInput.focus();
                return false;
            }

            itemTexts.push(
                "- " + productText +
                "\n  LOT ที่ขาย: " + lotText +
                "\n  จำนวนขาย: " + qty +
                "\n  ราคาขาย: " + price.toFixed(2) +
                "\n  รวม: " + rowTotal.toFixed(2)
            );
        }
    }

    if (!hasValidItem) {
        alert("กรุณาเลือกสินค้าและกรอกจำนวนขายก่อนบันทึกการขาย");
        return false;
    }

    let message =
        "ยืนยันการขายใช่หรือไม่?\n\n" +
        "วันที่ขาย: " + saleDate + "\n" +
        "ลูกค้า: " + customerText + "\n" +
        "จำนวนรายการ: " + itemCount + " รายการ\n" +
        "จำนวนชิ้นรวม: " + totalQty + " ชิ้น\n\n" +
        "รายการสินค้า:\n" +
        itemTexts.join("\n\n") +
        "\n\nยอดขายรวม: " + total + " บาท\n\n" +
        "เมื่อกดยืนยัน ระบบจะตัด LOT ทันที และบันทึกบิลขาย";

    return confirm(message);
}
</script>

</body>
</html>
