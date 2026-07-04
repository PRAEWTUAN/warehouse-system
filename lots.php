<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'warehouse']);

require_once "db.php";

date_default_timezone_set('Asia/Bangkok');

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function thaiDate($date) {
    if (!$date || $date === '0000-00-00') {
        return '-';
    }

    $timestamp = strtotime($date);
    if (!$timestamp) {
        return '-';
    }

    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543);
}

function activeStatus($current, $target) {
    return $current === $target ? 'active-filter' : '';
}

function buildFilterUrl($status, $keyword, $fromDate, $toDate) {
    return 'lots.php?status=' . urlencode($status)
        . '&keyword=' . urlencode($keyword)
        . '&from_date=' . urlencode($fromDate)
        . '&to_date=' . urlencode($toDate);
}

function tableHasColumn(PDO $pdo, $tableName, $columnName) {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM {$tableName} LIKE ?");
        $stmt->execute([$columnName]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return false;
    }
}

$keyword = trim($_GET['keyword'] ?? '');
$statusFilter = trim($_GET['status'] ?? 'all');
$fromDate = trim($_GET['from_date'] ?? '');
$toDate = trim($_GET['to_date'] ?? '');

$allowedStatuses = ['all', 'ok', 'low', 'empty', 'expired', 'near_expired'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = 'all';
}

$hasLotBarcode = tableHasColumn($pdo, 'product_lots', 'lot_barcode');
$hasLotSalePrice = tableHasColumn($pdo, 'product_lots', 'sale_price');
$hasLotNote = tableHasColumn($pdo, 'product_lots', 'note');
$hasProductStatus = tableHasColumn($pdo, 'products', 'status');
$hasProductMinStock = tableHasColumn($pdo, 'products', 'min_stock');
$hasProductLowStock = tableHasColumn($pdo, 'products', 'low_stock_threshold');

$lotBarcodeSelect = $hasLotBarcode ? "pl.lot_barcode" : "pl.lot_no AS lot_barcode";
$lotSalePriceSelect = $hasLotSalePrice ? "pl.sale_price" : "0 AS sale_price";
$lotNoteSelect = $hasLotNote ? "pl.note" : "'' AS note";
$productStatusSql = "";

if ($hasProductMinStock) {
    $minStockSelect = "COALESCE(p.min_stock, 5) AS min_stock";
} elseif ($hasProductLowStock) {
    $minStockSelect = "COALESCE(p.low_stock_threshold, 5) AS min_stock";
} else {
    $minStockSelect = "5 AS min_stock";
}

$sql = "
    SELECT
        pl.id,
        pl.product_id,
        pl.lot_no,
        {$lotBarcodeSelect},
        {$lotNoteSelect},
        pl.cost_price,
        {$lotSalePriceSelect},
        pl.qty,
        pl.remain_qty,
        pl.received_date,
        pl.expiry_date,
        p.code AS product_code,
        p.name AS product_name,
        {$minStockSelect}
    FROM product_lots pl
    JOIN products p ON pl.product_id = p.id
    WHERE 1=1
      {$productStatusSql}
";

$params = [];

if ($keyword !== '') {
    $sql .= "
        AND (
            p.code LIKE ?
            OR p.name LIKE ?
            OR pl.lot_no LIKE ?
    ";

    $search = "%{$keyword}%";
    $params[] = $search;
    $params[] = $search;
    $params[] = $search;

    if ($hasLotBarcode) {
        $sql .= " OR pl.lot_barcode LIKE ? ";
        $params[] = $search;
    }

    $sql .= " ) ";
}

if ($fromDate !== '') {
    $sql .= " AND pl.received_date >= ? ";
    $params[] = $fromDate;
}

if ($toDate !== '') {
    $sql .= " AND pl.received_date <= ? ";
    $params[] = $toDate;
}

$sql .= " ORDER BY p.code ASC, pl.received_date ASC, pl.id ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rawLots = $stmt->fetchAll(PDO::FETCH_ASSOC);

$today = date('Y-m-d');
$nearExpireDate = date('Y-m-d', strtotime('+6 months'));

$lots = [];

$summary = [
    'all' => 0,
    'ok' => 0,
    'low' => 0,
    'empty' => 0,
    'expired' => 0,
    'near_expired' => 0,
    'total_qty' => 0,
    'total_remain' => 0,
    'total_stock_value' => 0,
    'total_sale_value' => 0
];

foreach ($rawLots as $lot) {
    $remainQty = (int)($lot['remain_qty'] ?? 0);
    $qty = (int)($lot['qty'] ?? 0);
    $minStock = (int)($lot['min_stock'] ?? 5);
    $costPrice = (float)($lot['cost_price'] ?? 0);
    $salePrice = (float)($lot['sale_price'] ?? 0);
    $expiryDate = $lot['expiry_date'] ?? '';

    $soldQty = max(0, $qty - $remainQty);
    $stockValue = $remainQty * $costPrice;
    $saleValue = $remainQty * $salePrice;

    $statusText = 'พร้อมขาย';
    $statusClass = 'status-ok';
    $statusKey = 'ok';
    $statusHelp = 'LOT นี้ยังมีสินค้าและยังไม่หมดอายุ';

    if ($remainQty <= 0) {
        $statusText = 'หมดสต๊อก';
        $statusClass = 'status-empty';
        $statusKey = 'empty';
        $statusHelp = 'LOT นี้ถูกใช้หมดแล้ว';
    } elseif (!empty($expiryDate) && $expiryDate < $today) {
        $statusText = 'หมดอายุ';
        $statusClass = 'status-expired';
        $statusKey = 'expired';
        $statusHelp = 'LOT นี้หมดอายุแล้ว ไม่ควรนำไปขาย';
    } elseif (!empty($expiryDate) && $expiryDate <= $nearExpireDate) {
        $statusText = 'ใกล้หมดอายุ';
        $statusClass = 'status-near-expired';
        $statusKey = 'near_expired';
        $statusHelp = 'LOT นี้จะหมดอายุภายใน 6 เดือน';
    } elseif ($remainQty <= $minStock) {
        $statusText = 'ใกล้หมด';
        $statusClass = 'status-low';
        $statusKey = 'low';
        $statusHelp = 'จำนวนคงเหลือต่ำกว่าหรือเท่ากับขั้นต่ำที่ตั้งไว้';
    }

    $summary['all']++;
    $summary[$statusKey]++;
    $summary['total_qty'] += $qty;
    $summary['total_remain'] += $remainQty;
    $summary['total_stock_value'] += $stockValue;
    $summary['total_sale_value'] += $saleValue;

    $lot['status_text'] = $statusText;
    $lot['status_class'] = $statusClass;
    $lot['status_key'] = $statusKey;
    $lot['status_help'] = $statusHelp;

    $lot['qty_num'] = $qty;
    $lot['remain_qty_num'] = $remainQty;
    $lot['sold_qty_num'] = $soldQty;
    $lot['cost_price_num'] = $costPrice;
    $lot['sale_price_num'] = $salePrice;
    $lot['stock_value_num'] = $stockValue;
    $lot['sale_value_num'] = $saleValue;

    $lot['qty_text'] = number_format($qty);
    $lot['remain_qty_text'] = number_format($remainQty);
    $lot['sold_qty_text'] = number_format($soldQty);
    $lot['cost_price_text'] = number_format($costPrice, 2);
    $lot['sale_price_text'] = number_format($salePrice, 2);
    $lot['stock_value_text'] = number_format($stockValue, 2);
    $lot['sale_value_text'] = number_format($saleValue, 2);
    $lot['received_date_text'] = thaiDate($lot['received_date'] ?? null);
    $lot['expiry_date_text'] = thaiDate($expiryDate);

    $lot['lot_barcode_text'] = trim((string)($lot['lot_barcode'] ?? ''));
    if ($lot['lot_barcode_text'] === '') {
        $lot['lot_barcode_text'] = 'ยังไม่มีบาร์โค้ด';
    }

    if ($statusFilter === 'all' || $statusFilter === $statusKey) {
        $lots[] = $lot;
    }
}

$groupedLots = [];

foreach ($lots as $lot) {
    $productId = (int)$lot['product_id'];

    if (!isset($groupedLots[$productId])) {
        $groupedLots[$productId] = [
            'product_id' => $productId,
            'product_code' => $lot['product_code'] ?? '',
            'product_name' => $lot['product_name'] ?? '',
            'total_qty' => 0,
            'total_sold' => 0,
            'total_remain' => 0,
            'total_stock_value' => 0,
    'total_sale_value' => 0,
            'lots' => []
        ];
    }

    $groupedLots[$productId]['lots'][] = $lot;
    $groupedLots[$productId]['total_qty'] += (int)$lot['qty_num'];
    $groupedLots[$productId]['total_sold'] += (int)$lot['sold_qty_num'];
    $groupedLots[$productId]['total_remain'] += (int)$lot['remain_qty_num'];
    $groupedLots[$productId]['total_stock_value'] += (float)$lot['stock_value_num'];
    $groupedLots[$productId]['total_sale_value'] += (float)$lot['sale_value_num'];
}

$totalVisibleLots = count($lots);
$totalVisibleProducts = count($groupedLots);
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<title>สต๊อกสินค้า / LOT</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
* { box-sizing: border-box; }
body {
    background: #f6f7fb;
    color: #111827;
    font-family: "Segoe UI", Tahoma, sans-serif;
    font-size: 16px;
}
.page-wrap { max-width: 1180px; }
.breadcrumb-soft {
    color: #64748b;
    font-size: 15px;
    font-weight: 700;
    margin-bottom: 10px;
}
.page-header {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    align-items: flex-start;
    margin-bottom: 12px;
}
.page-title {
    font-size: 32px;
    font-weight: 900;
    margin: 0;
    letter-spacing: -0.5px;
}
.page-subtitle {
    color: #6b7280;
    margin-top: 6px;
    line-height: 1.7;
}
.action-toolbar {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 14px;
}
.action-buttons {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    justify-content: flex-end;
}
.btn {
    border-radius: 8px;
    font-weight: 800;
    min-height: 36px;
    padding: 8px 12px;
    font-size: 16px;
}
.empty-actions {
    display:flex;
    gap:8px;
    justify-content:center;
    flex-wrap:wrap;
    margin-top:14px;
}
.help-card,
.search-card,
.summary-card,
.empty-box,
.alert-card {
    background: #ffffff;
    border: 1px solid #e5e7eb;
    border-radius: 14px;
    box-shadow: 0 2px 8px rgba(15, 23, 42, .04);
}
.help-card {
    padding: 14px 16px;
    margin-bottom: 14px;
    color: #475569;
    line-height: 1.7;
}
.help-card strong { color: #111827; }
.alert-card {
    padding: 14px 16px;
    margin-bottom: 14px;
    background: #fff7ed;
    border-color: #fed7aa;
    color: #9a3412;
    line-height: 1.7;
}
.summary-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 12px;
    margin-bottom: 14px;
}
.summary-card {
    padding: 12px 14px;
}
.summary-label {
    color: #6b7280;
    font-size: 15px;
    font-weight: 800;
}
.summary-value {
    font-size: 24px;
    font-weight: 900;
    margin-top: 4px;
    font-variant-numeric: tabular-nums;
}
.summary-value.green { color: #059669; }
.summary-value.orange { color: #d97706; }
.summary-value.red { color: #dc2626; }
.summary-value.blue { color: #2563eb; }
.search-card {
    padding: 12px 14px;
    margin-bottom: 14px;
}
.search-row {
    display: grid;
    grid-template-columns: 1fr auto auto;
    gap: 10px;
}
.form-control {
    min-height: 46px;
    font-size: 16px;
}
.summary-grid .summary-card:nth-child(3),
.summary-grid .summary-card:nth-child(5),
.summary-grid .summary-card:nth-child(7) {
    display: none;
}
.form-control { border-radius: 10px; }
.filter-row {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin-top: 12px;
}
.filter-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 12px;
    border-radius: 999px;
    text-decoration: none;
    color: #374151;
    border: 1px solid #e5e7eb;
    background: #f9fafb;
    font-size: 16px;
    font-weight: 900;
}
.filter-btn:hover {
    background: #eef2ff;
    color: #1d4ed8;
}
.active-filter {
    background: #2563eb;
    color: #ffffff;
    border-color: #2563eb;
}
.active-filter:hover {
    background: #1d4ed8;
    color: #ffffff;
}
.result-info {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
    align-items: center;
    margin-bottom: 12px;
    color: #4b5563;
    font-weight: 700;
}
.view-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: #eff6ff;
    color: #1d4ed8;
    border: 1px solid #bfdbfe;
    padding: 8px 12px;
    border-radius: 999px;
    font-size: 15px;
    font-weight: 900;
}
.product-lot-card {
    background: #ffffff;
    border: 1px solid #d1d5db;
    border-radius: 18px;
    margin-bottom: 18px;
    box-shadow: 0 4px 14px rgba(15, 23, 42, .06);
    overflow: hidden;
}
.product-lot-header {
    background: linear-gradient(135deg, #0f172a, #1f2937);
    color: #ffffff;
    padding: 16px 18px;
    display: flex;
    justify-content: space-between;
    gap: 14px;
    align-items: center;
}
.product-title-wrap { min-width: 0; }
.product-title {
    font-size: 18px;
    font-weight: 900;
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.product-code-pill {
    display: inline-flex;
    align-items: center;
    background: #2563eb;
    color: #ffffff;
    border-radius: 999px;
    padding: 6px 12px;
    font-size: 15px;
    font-weight: 900;
}
.product-name-text { word-break: break-word; }
.product-help {
    margin-top: 5px;
    color: #cbd5e1;
    font-size: 15px;
    font-weight: 600;
}
.product-summary {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    justify-content: flex-end;
}
.product-summary-pill {
    background: rgba(255, 255, 255, .12);
    border: 1px solid rgba(255, 255, 255, .18);
    color: #ffffff;
    padding: 8px 11px;
    border-radius: 999px;
    font-size: 15px;
    font-weight: 800;
    white-space: nowrap;
}
.lot-table-wrap {
    width: 100%;
    overflow: auto;
}
.lot-table {
    width: 100%;
    min-width: 1420px;
    border-collapse: collapse;
    margin: 0;
}
.lot-table thead th {
    background: #f8fafc;
    color: #334155;
    white-space: nowrap;
    font-size: 15px;
    padding: 14px 12px;
    border-bottom: 1px solid #e5e7eb;
    font-weight: 900;
    position: sticky;
    top: 0;
    z-index: 2;
}
.lot-table td {
    vertical-align: middle;
    white-space: nowrap;
    padding: 14px 12px;
    border-bottom: 1px solid #eef2f7;
    font-size: 16px;
}
.lot-table tbody tr:hover { background: #f8fafc; }
.lot-table tbody tr:last-child td { border-bottom: 0; }
.fifo-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: #f1f5f9;
    color: #475569;
    border: 1px solid #e2e8f0;
    min-width: 36px;
    padding: 6px 8px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 900;
}
.lot-no,
.lot-barcode {
    display: inline-block;
    padding: 8px 12px;
    border-radius: 999px;
    font-weight: 900;
    font-size: 15px;
}
.lot-no { background: #eef2ff; color: #3730a3; }
.lot-barcode {
    background: #ecfdf5;
    color: #166534;
    border: 1px solid #bbf7d0;
}
.status-ok,
.status-low,
.status-empty,
.status-expired,
.status-near-expired {
    display: inline-block;
    padding: 8px 12px;
    border-radius: 999px;
    font-weight: 900;
    font-size: 15px;
}
.status-ok { background: #dcfce7; color: #166534; }
.status-low { background: #ffedd5; color: #9a3412; }
.status-empty { background: #fee2e2; color: #991b1b; }
.status-expired { background: #fecaca; color: #7f1d1d; }
.status-near-expired { background: #fef3c7; color: #92400e; }
.num {
    text-align: right;
    font-variant-numeric: tabular-nums;
}
.manage-actions {
    display: flex;
    gap: 6px;
    flex-wrap: nowrap;
}
.empty-box {
    padding: 42px 16px;
    text-align: center;
    color: #6b7280;
    font-weight: 700;
}
.empty-title {
    font-size: 20px;
    color: #111827;
    font-weight: 900;
    margin-bottom: 8px;
}
@media print {
    /* ซ่อนเฉพาะเมนูซ้ายและช่องค้นหา แต่ไม่ซ่อนปุ่ม */
    .sidebar-modern,
    .search-card {
        display: none !important;
    }

    /* ให้ปุ่มด้านบนและปุ่มจัดการยังแสดงตอนพิมพ์ */
    .action-toolbar,
    .action-toolbar .btn,
    .manage-actions,
    .manage-actions .btn {
        display: flex !important;
        visibility: visible !important;
    }

    .col-md-2 { display: none !important; }
    .col-md-10 { width: 100% !important; max-width: 100% !important; flex: 0 0 100% !important; }
    body { background: #ffffff; }
    .product-lot-card,
    .summary-card,
    .help-card,
    .alert-card { box-shadow: none; }
}
@media (max-width: 1200px) {
    .summary-grid { grid-template-columns: repeat(3, 1fr); }
    .search-row { grid-template-columns: 1fr 1fr; }
}
@media (max-width: 768px) {
    .page-header { flex-direction: column; }
    .action-toolbar { justify-content: flex-start; }
    .action-toolbar .btn { flex: 1 1 auto; }
    .summary-grid { grid-template-columns: repeat(2, 1fr); }
    .search-row { grid-template-columns: 1fr; }
    .product-lot-header { flex-direction: column; align-items: flex-start; }
    .product-summary { justify-content: flex-start; }
}
@media (max-width: 576px) {
    .summary-grid { grid-template-columns: 1fr; }
}
</style>

<style>
/* โหมดใช้งานง่ายสำหรับหน้า LOT */
.page-wrap {
    max-width: 1100px !important;
}

.page-header {
    align-items: flex-start !important;
    gap: 12px !important;
}

.page-title {
    font-size: 30px !important;
}

.page-subtitle {
    font-size: 15px !important;
    line-height: 1.6 !important;
}

.action-toolbar {
    display: flex !important;
    gap: 8px !important;
    flex-wrap: wrap !important;
    justify-content: flex-end !important;
}

.action-toolbar .btn {
    min-height: 42px !important;
    padding: 8px 14px !important;
    font-size: 15px !important;
}

.help-card {
    padding: 12px 14px !important;
    font-size: 15px !important;
}

.summary-grid {
    grid-template-columns: repeat(4, 1fr) !important;
    gap: 10px !important;
}

.summary-grid .summary-card:nth-child(n+5) {
    display: none !important;
}

.summary-card {
    padding: 13px 14px !important;
}

.summary-label,
.summary-card .label {
    font-size: 14px !important;
}

.summary-value,
.summary-card .value {
    font-size: 26px !important;
}

.search-card {
    padding: 12px !important;
}

.search-row {
    display: grid !important;
    grid-template-columns: 1fr auto auto !important;
    gap: 10px !important;
}

.search-row input[type="date"] {
    display: none !important;
}

.search-row .form-control {
    min-height: 44px !important;
    font-size: 16px !important;
}

.search-row .btn {
    min-height: 44px !important;
    font-size: 16px !important;
    padding: 8px 18px !important;
}

.filter-chips {
    display: flex !important;
    gap: 8px !important;
    flex-wrap: wrap !important;
    margin-top: 10px !important;
}

.filter-chips a {
    min-height: 38px !important;
    padding: 7px 13px !important;
    border-radius: 999px !important;
    font-size: 14px !important;
}

.result-info {
    font-size: 15px !important;
    margin: 12px 0 !important;
}

.result-info > div:nth-child(2) {
    display: none !important;
}

/* เปลี่ยนตาราง LOT เป็นการ์ดที่อ่านง่าย */
.product-lot-card {
    border-radius: 14px !important;
    margin-bottom: 14px !important;
    overflow: hidden !important;
}

.product-lot-header {
    background: #ffffff !important;
    color: #111827 !important;
    border-bottom: 1px solid #e5e7eb !important;
    padding: 14px 16px !important;
}

.product-title {
    font-size: 18px !important;
}

.product-code-pill {
    background: #2563eb !important;
    color: #ffffff !important;
    border-radius: 999px !important;
    padding: 6px 12px !important;
}

.product-help {
    display: none !important;
}

.product-summary {
    gap: 6px !important;
}

.product-summary-pill {
    background: #f8fafc !important;
    color: #111827 !important;
    border: 1px solid #dbe2ea !important;
    border-radius: 999px !important;
    padding: 6px 10px !important;
    font-size: 13px !important;
}

.product-summary-pill:nth-child(2),
.product-summary-pill:nth-child(3),
.product-summary-pill:nth-child(5) {
    display: none !important;
}

.lot-table-wrap,
.table-scroll,
.table-responsive {
    overflow: visible !important;
}

.lot-table,
.product-lot-card table {
    display: block !important;
    min-width: 0 !important;
    width: 100% !important;
}

.lot-table thead,
.product-lot-card table thead {
    display: none !important;
}

.lot-table tbody,
.product-lot-card table tbody {
    display: grid !important;
    gap: 10px !important;
    padding: 12px !important;
}

.lot-table tr,
.product-lot-card table tbody tr {
    display: grid !important;
    grid-template-columns: 1.2fr .8fr .8fr .9fr 1fr auto !important;
    gap: 8px !important;
    align-items: center !important;
    border: 1px solid #e5e7eb !important;
    border-radius: 12px !important;
    background: #ffffff !important;
    padding: 10px !important;
}

.lot-table td,
.product-lot-card table tbody td {
    display: block !important;
    border: 0 !important;
    padding: 0 !important;
    white-space: normal !important;
    background: transparent !important;
    font-size: 15px !important;
}

/* ซ่อนคอลัมน์ที่ทำให้รก เหลือเฉพาะ LOT, บาร์โค้ด, ราคาขาย, คงเหลือ, สถานะ, จัดการ */
.lot-table td:nth-child(1),
.product-lot-card table tbody td:nth-child(1),
.lot-table td:nth-child(4),
.product-lot-card table tbody td:nth-child(4),
.lot-table td:nth-child(6),
.product-lot-card table tbody td:nth-child(6),
.lot-table td:nth-child(7),
.product-lot-card table tbody td:nth-child(7),
.lot-table td:nth-child(8),
.product-lot-card table tbody td:nth-child(8),
.lot-table td:nth-child(10),
.product-lot-card table tbody td:nth-child(10),
.lot-table td:nth-child(11),
.product-lot-card table tbody td:nth-child(11) {
    display: none !important;
}

.lot-table td:nth-child(2)::before,
.product-lot-card table tbody td:nth-child(2)::before {
    content: "LOT";
    display: block;
    color: #64748b;
    font-size: 12px;
    font-weight: 800;
    margin-bottom: 2px;
}

.lot-table td:nth-child(3)::before,
.product-lot-card table tbody td:nth-child(3)::before {
    content: "บาร์โค้ด";
    display: block;
    color: #64748b;
    font-size: 12px;
    font-weight: 800;
    margin-bottom: 2px;
}

.lot-table td:nth-child(5)::before,
.product-lot-card table tbody td:nth-child(5)::before {
    content: "ราคาขาย";
    display: block;
    color: #64748b;
    font-size: 12px;
    font-weight: 800;
    margin-bottom: 2px;
}

.lot-table td:nth-child(9)::before,
.product-lot-card table tbody td:nth-child(9)::before {
    content: "คงเหลือ";
    display: block;
    color: #64748b;
    font-size: 12px;
    font-weight: 800;
    margin-bottom: 2px;
}

.lot-table td:nth-child(12)::before,
.product-lot-card table tbody td:nth-child(12)::before {
    content: "สถานะ";
    display: block;
    color: #64748b;
    font-size: 12px;
    font-weight: 800;
    margin-bottom: 2px;
}

.lot-table td:nth-child(13),
.product-lot-card table tbody td:nth-child(13) {
    display: flex !important;
    gap: 6px !important;
    flex-wrap: wrap !important;
    justify-content: flex-end !important;
}

.lot-table td:nth-child(13)::before,
.product-lot-card table tbody td:nth-child(13)::before {
    content: "";
    display: none;
}

.manage-actions,
.action-buttons-row {
    display: flex !important;
    gap: 6px !important;
    flex-wrap: wrap !important;
}

.manage-actions .btn,
.product-lot-card table .btn {
    min-height: 36px !important;
    padding: 6px 10px !important;
    font-size: 14px !important;
    border-radius: 9px !important;
}

.lot-badge,
.barcode-badge {
    font-size: 15px !important;
    padding: 6px 10px !important;
}

.status-badge,
.status-ready,
.status-expired,
.status-empty,
.status-warning {
    font-size: 14px !important;
    padding: 6px 10px !important;
}

@media (max-width: 900px) {
    .summary-grid {
        grid-template-columns: repeat(2, 1fr) !important;
    }

    .search-row {
        grid-template-columns: 1fr !important;
    }

    .action-toolbar {
        justify-content: flex-start !important;
    }

    .lot-table tr,
    .product-lot-card table tbody tr {
        grid-template-columns: 1fr 1fr !important;
    }

    .lot-table td:nth-child(13),
    .product-lot-card table tbody td:nth-child(13) {
        justify-content: flex-start !important;
        grid-column: 1 / -1 !important;
    }
}

@media (max-width: 560px) {
    .summary-grid {
        grid-template-columns: 1fr !important;
    }

    .lot-table tr,
    .product-lot-card table tbody tr {
        grid-template-columns: 1fr !important;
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
<div class="container page-wrap mt-4 mb-4">

<div class="breadcrumb-soft">
    ภาพรวมคลังสินค้า &gt; สต๊อกสินค้า / LOT
</div>

<div class="page-header">
    <div>
        <h1 class="page-title">สต๊อกสินค้า / LOT</h1>
        <div class="page-subtitle">
            ดูสินค้าแยกตาม LOT แบบตารางง่าย เห็น LOT คงเหลือ ราคา และสถานะชัดเจน
        </div>
    </div>

    <div class="action-toolbar">
        <a class="btn btn-primary" href="receive.php">+ รับเข้า</a>
        <a class="btn btn-success" href="print_barcode.php">พิมพ์บาร์โค้ด</a>
        <button class="btn btn-outline-secondary" type="button" onclick="window.print()">พิมพ์</button>
        <a class="btn btn-outline-secondary" href="index.php">กลับหน้าแรก</a>
    </div>
</div>

<?php if (isset($_GET['lot_updated'])): ?>
    <div class="alert alert-success">
        แก้ LOTข้อมูล LOT เรียบร้อยแล้ว
    </div>
<?php endif; ?>

<div class="help-card">
    <strong>LOT คือรอบรับสินค้า</strong> เช่น สินค้ารุ่นเดียวกันแต่รับเข้าคนละวัน ให้แยกเป็นคนละ LOT เพื่อรู้ว่าสินค้าชุดไหนเหลือเท่าไร
</div>

<?php if (!$hasLotSalePrice): ?>
    <div class="alert-card">
        ตาราง <strong>product_lots</strong> ยังไม่มีคอลัมน์ <strong>sale_price</strong> แนะนำให้เพิ่มคอลัมน์นี้ เพื่อให้ราคาขายผูกกับ LOT จริง แต่หน้านี้ยังแสดง LOT ได้ตามปกติ
    </div>
<?php endif; ?>

<?php if (($summary['expired'] + $summary['near_expired'] + $summary['empty'] + $summary['low']) > 0): ?>
    <div class="alert-card">
        พบ LOT ที่ควรตรวจสอบ:
        ใกล้หมด <?= number_format($summary['low']) ?> LOT,
        ใกล้หมดอายุ <?= number_format($summary['near_expired']) ?> LOT,
        หมดอายุ <?= number_format($summary['expired']) ?> LOT,
        หมดสต๊อก <?= number_format($summary['empty']) ?> LOT
    </div>
<?php endif; ?>

<div class="summary-grid">
    <div class="summary-card">
        <div class="summary-label">LOT ทั้งหมด</div>
        <div class="summary-value blue"><?= number_format($summary['all']) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">พร้อมขาย</div>
        <div class="summary-value green"><?= number_format($summary['ok']) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">ใกล้หมด</div>
        <div class="summary-value orange"><?= number_format($summary['low']) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">ใกล้หมดอายุ</div>
        <div class="summary-value orange"><?= number_format($summary['near_expired']) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">หมดอายุ / หมดสต๊อก</div>
        <div class="summary-value red"><?= number_format($summary['expired'] + $summary['empty']) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">มูลค่าสต๊อกคงเหลือ</div>
        <div class="summary-value"><?= number_format($summary['total_stock_value'], 2) ?></div>
    </div>

    <div class="summary-card">
        <div class="summary-label">มูลค่าขายคงเหลือ</div>
        <div class="summary-value green"><?= number_format($summary['total_sale_value'], 2) ?></div>
    </div>
</div>

<div class="search-card">
    <form method="get">
        <input type="hidden" name="status" value="<?= e($statusFilter) ?>">

        <div class="search-row">
            <input
                class="form-control"
                type="text"
                name="keyword"
                placeholder="ค้นหาสินค้า หรือรหัส LOT"
                value="<?= e($keyword) ?>">

            <input
                class="form-control"
                type="date"
                name="from_date"
                value="<?= e($fromDate) ?>"
                title="วันที่รับเข้าเริ่มต้น">

            <input
                class="form-control"
                type="date"
                name="to_date"
                value="<?= e($toDate) ?>"
                title="วันที่รับเข้าสิ้นสุด">

            <button class="btn btn-primary" type="submit">
                ค้นหา
            </button>

            <a class="btn btn-outline-secondary" href="lots.php">
                ล้าง
            </a>
        </div>
    </form>

    <div class="filter-row">
        <a class="filter-btn <?= activeStatus($statusFilter, 'all') ?>" href="<?= buildFilterUrl('all', $keyword, $fromDate, $toDate) ?>">
            ทั้งหมด <?= number_format($summary['all']) ?>
        </a>

        <a class="filter-btn <?= activeStatus($statusFilter, 'ok') ?>" href="<?= buildFilterUrl('ok', $keyword, $fromDate, $toDate) ?>">
            พร้อมขาย <?= number_format($summary['ok']) ?>
        </a>

        <a class="filter-btn <?= activeStatus($statusFilter, 'low') ?>" href="<?= buildFilterUrl('low', $keyword, $fromDate, $toDate) ?>">
            ใกล้หมด <?= number_format($summary['low']) ?>
        </a>

        <a class="filter-btn <?= activeStatus($statusFilter, 'near_expired') ?>" href="<?= buildFilterUrl('near_expired', $keyword, $fromDate, $toDate) ?>">
            ใกล้หมดอายุ <?= number_format($summary['near_expired']) ?>
        </a>

        <a class="filter-btn <?= activeStatus($statusFilter, 'expired') ?>" href="<?= buildFilterUrl('expired', $keyword, $fromDate, $toDate) ?>">
            หมดอายุ <?= number_format($summary['expired']) ?>
        </a>

        <a class="filter-btn <?= activeStatus($statusFilter, 'empty') ?>" href="<?= buildFilterUrl('empty', $keyword, $fromDate, $toDate) ?>">
            หมดสต๊อก <?= number_format($summary['empty']) ?>
        </a>
    </div>
</div>

<div class="result-info">
    <div>
        แสดงแบบตารางแยกสินค้า:
        <span class="view-badge"><?= number_format($totalVisibleProducts) ?> สินค้า</span>
        <span class="view-badge"><?= number_format($totalVisibleLots) ?> LOT</span>
    </div>

    <div>
        เรียงตามรหัสสินค้าและวันที่รับเข้า เพื่อดู FIFO ได้ง่าย
    </div>
</div>

<?php if (count($groupedLots) === 0): ?>

    <div class="empty-box">
        <div class="empty-title">ไม่พบข้อมูล LOT สินค้า</div>
        <div>ไม่พบ LOT ตามที่ค้นหา</div>
        <div class="empty-actions">
            <a class="btn btn-primary" href="receive.php">รับเข้า</a>
            <a class="btn btn-outline-secondary" href="lots.php">ล้าง</a>
            <a class="btn btn-outline-secondary" href="index.php">กลับหน้าแรก</a>
        </div>
    </div>

<?php else: ?>

    <?php foreach ($groupedLots as $product): ?>
        <div class="product-lot-card">

            <div class="product-lot-header">
                <div class="product-title-wrap">
                    <div class="product-title">
                        <span class="product-code-pill"><?= e($product['product_code']) ?></span>
                        <span class="product-name-text"><?= e($product['product_name']) ?></span>
                    </div>

                    <div class="product-help">
                        กล่องนี้รวมทุก LOT ของสินค้านี้ เพื่อดูคงเหลือและลำดับ FIFO ได้ชัดเจน
                    </div>
                </div>

                <div class="product-summary">
                    <span class="product-summary-pill">จำนวน LOT: <?= number_format(count($product['lots'])) ?></span>
                    <span class="product-summary-pill">รับเข้ารวม: <?= number_format($product['total_qty']) ?></span>
                    <span class="product-summary-pill">ขาย/จ่ายออกแล้ว: <?= number_format($product['total_sold']) ?></span>
                    <span class="product-summary-pill">คงเหลือรวม: <?= number_format($product['total_remain']) ?></span>
                    <span class="product-summary-pill">มูลค่าทุน: <?= number_format($product['total_stock_value'], 2) ?></span>
                    <span class="product-summary-pill">มูลค่าขาย: <?= number_format($product['total_sale_value'], 2) ?></span>
                </div>
            </div>

            <div class="lot-table-wrap">
                <table class="lot-table">
                    <thead>
                        <tr>
                            <th>FIFO</th>
                            <th>LOT</th>
                            <th>บาร์โค้ด</th>
                            <th class="text-end">ต้นทุน</th>
                            <th class="text-end">ราคาขาย</th>
                            <th class="text-end">รับเข้า</th>
                            <th class="text-end">ขายแล้ว</th>
                            <th class="text-end">คงเหลือ</th>
                            <th class="text-end">มูลค่าคงเหลือ</th>
                            <th>วันที่รับเข้า</th>
                            <th>วันหมดอายุ</th>
                            <th>สถานะ</th>
                            <th>จัดการ</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($product['lots'] as $index => $lot): ?>
                            <tr title="<?= e($lot['status_help']) ?>">
                                <td><span class="fifo-pill">#<?= $index + 1 ?></span></td>

                                <td>
                                    <span class="lot-no"><?= e($lot['lot_no']) ?></span>
                                </td>

                                <td>
                                    <span class="lot-barcode"><?= e($lot['lot_barcode_text']) ?></span>
                                </td>

                                <td class="num"><?= e($lot['cost_price_text']) ?></td>
                                <td class="num"><strong><?= e($lot['sale_price_text']) ?></strong></td>
                                <td class="num"><?= e($lot['qty_text']) ?></td>
                                <td class="num"><?= e($lot['sold_qty_text']) ?></td>
                                <td class="num"><strong><?= e($lot['remain_qty_text']) ?></strong></td>
                                <td class="num"><?= e($lot['stock_value_text']) ?></td>
                                <td><?= e($lot['received_date_text']) ?></td>
                                <td><?= e($lot['expiry_date_text']) ?></td>

                                <td>
                                    <span class="<?= e($lot['status_class']) ?>">
                                        <?= e($lot['status_text']) ?>
                                    </span>
                                </td>

                                <td>
                                    <div class="manage-actions">
                                        <a class="btn btn-primary btn-sm" href="stock_card.php?product_id=<?= e($lot['product_id']) ?>">
                                            ดูประวัติ
                                        </a>

                                        <a class="btn btn-warning btn-sm" href="edit_lot.php?id=<?= e($lot['id']) ?>">
                                            แก้ LOT
                                        </a>

                                        <a class="btn btn-success btn-sm" href="print_barcode.php?lot_id=<?= e($lot['id']) ?>">
                                            พิมพ์
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        </div>
    <?php endforeach; ?>

<?php endif; ?>

</div>
</div>

</div>
</div>


<style>
/* ตาราง LOT แบบง่าย: อ่านเป็นแถวเดียว ไม่ซับซ้อน */
.product-lot-card {
    border-radius: 14px !important;
    overflow: hidden !important;
}

.product-lot-header {
    padding: 12px 14px !important;
    background: #ffffff !important;
    color: #111827 !important;
    border-bottom: 1px solid #e5e7eb !important;
}

.product-summary-pill:nth-child(2),
.product-summary-pill:nth-child(3),
.product-summary-pill:nth-child(5) {
    display: none !important;
}

/* กลับมาเป็นตารางจริง */
.product-lot-card table,
.lot-table {
    display: table !important;
    width: 100% !important;
    min-width: 0 !important;
    border-collapse: collapse !important;
}

.product-lot-card thead,
.lot-table thead {
    display: table-header-group !important;
}

.product-lot-card tbody,
.lot-table tbody {
    display: table-row-group !important;
    padding: 0 !important;
}

.product-lot-card tr,
.lot-table tr {
    display: table-row !important;
    border: 0 !important;
    padding: 0 !important;
    background: #ffffff !important;
}

.product-lot-card th,
.product-lot-card td,
.lot-table th,
.lot-table td {
    display: table-cell !important;
    padding: 12px 10px !important;
    border-bottom: 1px solid #e5e7eb !important;
    vertical-align: middle !important;
    white-space: nowrap !important;
    font-size: 15px !important;
}

/* ซ่อนคอลัมน์ที่ไม่จำเป็น ให้เหลือ: LOT, บาร์โค้ด, ราคาขาย, คงเหลือ, สถานะ, จัดการ */
.product-lot-card th:nth-child(1),
.product-lot-card td:nth-child(1),
.product-lot-card th:nth-child(4),
.product-lot-card td:nth-child(4),
.product-lot-card th:nth-child(6),
.product-lot-card td:nth-child(6),
.product-lot-card th:nth-child(7),
.product-lot-card td:nth-child(7),
.product-lot-card th:nth-child(8),
.product-lot-card td:nth-child(8),
.product-lot-card th:nth-child(10),
.product-lot-card td:nth-child(10),
.product-lot-card th:nth-child(11),
.product-lot-card td:nth-child(11),
.lot-table th:nth-child(1),
.lot-table td:nth-child(1),
.lot-table th:nth-child(4),
.lot-table td:nth-child(4),
.lot-table th:nth-child(6),
.lot-table td:nth-child(6),
.lot-table th:nth-child(7),
.lot-table td:nth-child(7),
.lot-table th:nth-child(8),
.lot-table td:nth-child(8),
.lot-table th:nth-child(10),
.lot-table td:nth-child(10),
.lot-table th:nth-child(11),
.lot-table td:nth-child(11) {
    display: none !important;
}

.product-lot-card th,
.lot-table th {
    background: #f8fafc !important;
    color: #334155 !important;
    font-weight: 900 !important;
}

.product-lot-card td::before,
.lot-table td::before {
    content: none !important;
}

/* ปรับช่องจัดการให้เป็นปุ่มเรียงในแถว */
.product-lot-card td:last-child,
.lot-table td:last-child {
    text-align: right !important;
}

.product-lot-card td:last-child .btn,
.lot-table td:last-child .btn,
.manage-actions .btn {
    min-height: 34px !important;
    padding: 6px 10px !important;
    font-size: 14px !important;
    border-radius: 8px !important;
}

/* ปรับป้าย LOT และสถานะให้อ่านง่าย */
.lot-badge,
.barcode-badge,
.product-lot-card .badge,
.lot-table .badge {
    font-size: 14px !important;
    padding: 6px 10px !important;
    border-radius: 999px !important;
}

.status-badge,
.status-ready,
.status-expired,
.status-empty,
.status-warning {
    font-size: 14px !important;
    padding: 6px 10px !important;
}

/* ไม่ให้เกิด scrollbar ในกรณีจอปกติ */
.table-responsive,
.table-scroll,
.lot-table-wrap {
    overflow-x: visible !important;
}

/* มือถือค่อยให้เลื่อนนิดหน่อย เพื่อไม่แตก */
@media (max-width: 850px) {
    .table-responsive,
    .table-scroll,
    .lot-table-wrap {
        overflow-x: auto !important;
    }

    .product-lot-card table,
    .lot-table {
        min-width: 720px !important;
    }
}
</style>

</body>
</html>

<style>
.product-summary-pill:nth-child(2),
.product-summary-pill:nth-child(3),
.product-summary-pill:nth-child(5),
.product-help,
.result-info > div:nth-child(2) {
    display: none !important;
}
.product-lot-header {
    background: #ffffff !important;
    color: #111827 !important;
    border-bottom: 1px solid #e5e7eb;
}
.product-code-pill {
    background: #2563eb !important;
    color: #ffffff !important;
}
.product-summary-pill {
    background: #f1f5f9 !important;
    color: #111827 !important;
    border: 1px solid #d1d5db !important;
}
.lot-table {
    min-width: 880px !important;
}
.lot-table th:nth-child(1),
.lot-table td:nth-child(1),
.lot-table th:nth-child(8),
.lot-table td:nth-child(8),
.lot-table th:nth-child(9),
.lot-table td:nth-child(9) {
    display: none;
}
.manage-actions .btn {
    min-height: 38px;
    padding: 7px 10px;
    font-size: 14px;
}
@media (max-width: 768px) {
    .summary-grid { grid-template-columns: 1fr 1fr !important; }
    .search-row { grid-template-columns: 1fr !important; }
}
</style>
