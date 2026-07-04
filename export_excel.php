<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'manager', 'sales', 'warehouse']);

require_once "db.php";

if (file_exists("log_helper.php")) {
    require_once "log_helper.php";
}

date_default_timezone_set('Asia/Bangkok');

$type = trim($_GET['type'] ?? '');
$date_from = trim($_GET['date_from'] ?? '');
$date_to = trim($_GET['date_to'] ?? '');

$role = $_SESSION['role'] ?? '';

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function validDate($date) {
    if ($date === '') {
        return '';
    }

    $dt = DateTime::createFromFormat('Y-m-d', $date);
    return ($dt && $dt->format('Y-m-d') === $date) ? $date : '';
}

function tableExists($pdo, $table) {
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$table]);
        return (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

function tableColumns($pdo, $table) {
    static $cache = [];

    if (isset($cache[$table])) {
        return $cache[$table];
    }

    $cache[$table] = [];

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM {$table}");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cache[$table][$row['Field']] = true;
        }
    } catch (Exception $e) {
        $cache[$table] = [];
    }

    return $cache[$table];
}

function hasColumn($pdo, $table, $column) {
    $columns = tableColumns($pdo, $table);
    return isset($columns[$column]);
}

function requireTable($pdo, $table) {
    if (!tableExists($pdo, $table)) {
        showError("Export ไม่สำเร็จ", "ไม่พบตาราง {$table} ในฐานข้อมูล");
    }
}

function canExportType($role, $type) {
    $permissions = [
        'customers' => ['admin', 'manager', 'sales'],
        'products' => ['admin', 'manager', 'warehouse'],
        'product_lots' => ['admin', 'manager', 'warehouse'],
        'sales' => ['admin', 'manager', 'sales'],
        'sale_items' => ['admin', 'manager', 'sales'],
        'sales_daily' => ['admin', 'manager', 'sales'],
        'sales_monthly' => ['admin', 'manager', 'sales'],
        'profit' => ['admin', 'manager'],
        'customer_report' => ['admin', 'manager', 'sales'],
        'activity_logs' => ['admin']
    ];

    return isset($permissions[$type]) && in_array($role, $permissions[$type], true);
}

function showError($title, $message) {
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
        .box{max-width:760px;margin:auto;background:#fff;border:1px solid #e5e7eb;border-radius:18px;padding:24px;box-shadow:0 6px 18px rgba(15,23,42,.06)}
        .btn{border-radius:10px;font-weight:800}
        </style>
    </head>
    <body>
        <div class="box">
            <h1 class="text-danger"><?= e($title) ?></h1>
            <p><?= e($message) ?></p>
            <a class="btn btn-primary" href="export_menu.php">กลับหน้า Export</a>
            <a class="btn btn-secondary" href="index.php">กลับ Dashboard</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

function excelValue($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function exportExcel($filename, $title, $headers, $rows, $date_from = '', $date_to = '') {
    if (ob_get_length()) {
        ob_end_clean();
    }

    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"" . basename($filename) . "\"");
    header("Pragma: no-cache");
    header("Expires: 0");

    echo "\xEF\xBB\xBF";
    ?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<style>
table {
    border-collapse: collapse;
    width: 100%;
    font-family: Tahoma, Arial, sans-serif;
    font-size: 12px;
}
th {
    background: #111827;
    color: #ffffff;
    font-weight: bold;
    border: 1px solid #999999;
    padding: 8px;
    text-align: center;
}
td {
    border: 1px solid #999999;
    padding: 6px;
    vertical-align: top;
}
.title {
    font-size: 18px;
    font-weight: bold;
    background: #dbeafe;
    color: #111827;
}
.subtitle {
    background: #f8fafc;
    color: #475569;
}
.text {
    mso-number-format:"\@";
}
.number {
    mso-number-format:"0.00";
    text-align: right;
}
.integer {
    mso-number-format:"0";
    text-align: right;
}
.date {
    mso-number-format:"yyyy-mm-dd";
}
</style>
</head>
<body>

<table>
    <tr>
        <td class="title" colspan="<?= count($headers) ?>">
            <?= excelValue($title) ?>
        </td>
    </tr>

    <?php if ($date_from !== '' || $date_to !== ''): ?>
    <tr>
        <td class="subtitle" colspan="<?= count($headers) ?>">
            ช่วงวันที่:
            <?= excelValue($date_from !== '' ? $date_from : '-') ?>
            ถึง
            <?= excelValue($date_to !== '' ? $date_to : '-') ?>
        </td>
    </tr>
    <?php endif; ?>

    <tr>
        <?php foreach ($headers as $header): ?>
            <th><?= excelValue($header) ?></th>
        <?php endforeach; ?>
    </tr>

    <?php foreach ($rows as $row): ?>
        <tr>
            <?php foreach ($row as $cell): ?>
                <?php
                    $value = $cell['value'] ?? '';
                    $class = $cell['class'] ?? 'text';
                ?>
                <td class="<?= excelValue($class) ?>"><?= excelValue($value) ?></td>
            <?php endforeach; ?>
        </tr>
    <?php endforeach; ?>

    <?php if (count($rows) === 0): ?>
        <tr>
            <td class="text" colspan="<?= count($headers) ?>">ไม่พบข้อมูล</td>
        </tr>
    <?php endif; ?>
</table>

</body>
</html>
    <?php
    exit;
}

function cell($value, $class = 'text') {
    return [
        'value' => $value,
        'class' => $class
    ];
}

function dateWhere($field, $date_from, $date_to, &$params) {
    $where = "WHERE 1 = 1";

    if ($date_from !== '') {
        $where .= " AND DATE({$field}) >= ?";
        $params[] = $date_from;
    }

    if ($date_to !== '') {
        $where .= " AND DATE({$field}) <= ?";
        $params[] = $date_to;
    }

    return $where;
}

function customerNameExpr($pdo, $alias = 'c') {
    $parts = [];

    if (hasColumn($pdo, 'customers', 'customer_name')) {
        $parts[] = "NULLIF({$alias}.customer_name, '')";
    }

    if (hasColumn($pdo, 'customers', 'name')) {
        $parts[] = "NULLIF({$alias}.name, '')";
    }

    if (count($parts) === 0) {
        return "'-'";
    }

    return "COALESCE(" . implode(", ", $parts) . ", '-')";
}

function saleItemSalePriceExpr($pdo, $alias = 'si') {
    if (hasColumn($pdo, 'sale_items', 'sale_price')) {
        return "{$alias}.sale_price";
    }

    if (hasColumn($pdo, 'sale_items', 'price')) {
        return "{$alias}.price";
    }

    return "0";
}

function saleItemTotalPriceExpr($pdo, $alias = 'si') {
    if (hasColumn($pdo, 'sale_items', 'total_price')) {
        return "{$alias}.total_price";
    }

    return "({$alias}.qty * " . saleItemSalePriceExpr($pdo, $alias) . ")";
}

function saleItemTotalCostExpr($pdo, $alias = 'si') {
    if (hasColumn($pdo, 'sale_items', 'total_cost')) {
        return "{$alias}.total_cost";
    }

    if (hasColumn($pdo, 'sale_items', 'cost_price')) {
        return "({$alias}.qty * {$alias}.cost_price)";
    }

    return "0";
}

function saleItemProfitExpr($pdo, $alias = 'si') {
    if (hasColumn($pdo, 'sale_items', 'profit')) {
        return "{$alias}.profit";
    }

    return "(" . saleItemTotalPriceExpr($pdo, $alias) . " - " . saleItemTotalCostExpr($pdo, $alias) . ")";
}

$date_from = validDate($date_from);
$date_to = validDate($date_to);

if ($date_from !== '' && $date_to !== '' && $date_from > $date_to) {
    $tmp = $date_from;
    $date_from = $date_to;
    $date_to = $tmp;
}

if ($type === '') {
    showError("Export ไม่สำเร็จ", "กรุณาเลือกประเภทข้อมูลที่ต้องการ Export");
}

if (!canExportType($role, $type)) {
    showError("ไม่มีสิทธิ์ Export", "บัญชีของคุณไม่มีสิทธิ์ Export ข้อมูลประเภทนี้");
}

try {

    if ($type === 'customers') {
        requireTable($pdo, 'customers');

        $nameExpr = customerNameExpr($pdo, 'c');

        $select = [
            hasColumn($pdo, 'customers', 'customer_code') ? "c.customer_code" : "CONCAT('C', LPAD(c.id, 5, '0')) AS customer_code",
            "{$nameExpr} AS real_customer_name",
            hasColumn($pdo, 'customers', 'phone') ? "c.phone" : "'' AS phone",
            hasColumn($pdo, 'customers', 'address') ? "c.address" : "'' AS address",
            hasColumn($pdo, 'customers', 'province') ? "c.province" : "'' AS province",
            hasColumn($pdo, 'customers', 'district') ? "c.district" : "'' AS district",
            hasColumn($pdo, 'customers', 'subdistrict') ? "c.subdistrict" : "'' AS subdistrict",
            hasColumn($pdo, 'customers', 'zipcode') ? "c.zipcode" : "'' AS zipcode",
            hasColumn($pdo, 'customers', 'status') ? "c.status" : "'active' AS status"
        ];

        $stmt = $pdo->query("
            SELECT " . implode(", ", $select) . "
            FROM customers c
            ORDER BY c.id ASC
        ");

        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rows = [];
        foreach ($data as $r) {
            $rows[] = [
                cell($r['customer_code']),
                cell($r['real_customer_name']),
                cell($r['phone']),
                cell($r['address']),
                cell($r['province']),
                cell($r['district']),
                cell($r['subdistrict']),
                cell($r['zipcode']),
                cell($r['status'])
            ];
        }

        exportExcel(
            "customers_" . date("Ymd_His") . ".xls",
            "รายชื่อลูกค้า",
            ["รหัสลูกค้า", "ชื่อลูกค้า", "เบอร์โทร", "ที่อยู่", "จังหวัด", "อำเภอ", "ตำบล", "รหัสไปรษณีย์", "สถานะ"],
            $rows
        );
    }

    if ($type === 'products') {
        requireTable($pdo, 'products');

        $salePriceExpr = hasColumn($pdo, 'products', 'sale_price')
            ? "p.sale_price"
            : (hasColumn($pdo, 'products', 'price') ? "p.price" : "0");

        $qtyExpr = hasColumn($pdo, 'products', 'qty') ? "p.qty" : "0";
        $statusExpr = hasColumn($pdo, 'products', 'status') ? "p.status" : "'active' AS status";
        $unitExpr = hasColumn($pdo, 'products', 'unit') ? "p.unit" : "'' AS unit";

        $stmt = $pdo->query("
            SELECT
                p.code,
                p.name,
                {$unitExpr},
                {$salePriceExpr} AS sale_price,
                {$qtyExpr} AS product_qty,
                {$statusExpr},
                COALESCE(SUM(pl.remain_qty), 0) AS lot_balance,
                COALESCE(SUM(pl.remain_qty * pl.cost_price), 0) AS stock_value
            FROM products p
            LEFT JOIN product_lots pl
                ON p.id = pl.product_id
               AND pl.remain_qty > 0
            GROUP BY p.id, p.code, p.name, unit, sale_price, product_qty, status
            ORDER BY p.code ASC
        ");

        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rows = [];
        foreach ($data as $r) {
            $rows[] = [
                cell($r['code']),
                cell($r['name']),
                cell($r['unit']),
                cell($r['sale_price'], 'number'),
                cell($r['product_qty'], 'integer'),
                cell($r['lot_balance'], 'integer'),
                cell($r['stock_value'], 'number'),
                cell($r['status'])
            ];
        }

        exportExcel(
            "products_" . date("Ymd_His") . ".xls",
            "รายการสินค้า",
            ["รหัสสินค้า / บาร์โค้ด", "ชื่อสินค้า", "หน่วย", "ราคาขาย", "จำนวนรวมใน products", "จำนวนคงเหลือตาม LOT", "มูลค่าสต๊อกคงเหลือ", "สถานะ"],
            $rows
        );
    }

    if ($type === 'product_lots') {
        requireTable($pdo, 'product_lots');
        requireTable($pdo, 'products');

        $stmt = $pdo->query("
            SELECT
                p.code,
                p.name,
                pl.lot_no,
                pl.cost_price,
                pl.qty,
                pl.remain_qty,
                pl.received_date,
                pl.expiry_date,
                (pl.remain_qty * pl.cost_price) AS lot_value
            FROM product_lots pl
            INNER JOIN products p ON pl.product_id = p.id
            ORDER BY p.code ASC, pl.received_date ASC, pl.id ASC
        ");

        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rows = [];
        foreach ($data as $r) {
            $rows[] = [
                cell($r['code']),
                cell($r['name']),
                cell($r['lot_no']),
                cell($r['cost_price'], 'number'),
                cell($r['qty'], 'integer'),
                cell($r['remain_qty'], 'integer'),
                cell($r['received_date'], 'date'),
                cell($r['expiry_date'], 'date'),
                cell($r['lot_value'], 'number')
            ];
        }

        exportExcel(
            "product_lots_" . date("Ymd_His") . ".xls",
            "รายการ LOT สินค้า",
            ["รหัสสินค้า", "ชื่อสินค้า", "LOT", "ต้นทุนต่อหน่วย", "จำนวนรับเข้า", "คงเหลือ", "วันที่รับเข้า", "วันหมดอายุ", "มูลค่าคงเหลือ"],
            $rows
        );
    }

    if ($type === 'sale_items') {
        requireTable($pdo, 'sale_items');
        requireTable($pdo, 'sales');
        requireTable($pdo, 'products');

        $params = [];
        $where = dateWhere("s.sale_date", $date_from, $date_to, $params);

        $salePriceExpr = saleItemSalePriceExpr($pdo, 'si');
        $totalPriceExpr = saleItemTotalPriceExpr($pdo, 'si');
        $totalCostExpr = saleItemTotalCostExpr($pdo, 'si');
        $profitExpr = saleItemProfitExpr($pdo, 'si');

        $customerJoin = tableExists($pdo, 'customers') ? "LEFT JOIN customers c ON s.customer_id = c.id" : "";
        $customerExpr = tableExists($pdo, 'customers')
            ? "COALESCE(" . customerNameExpr($pdo, 'c') . ", NULLIF(s.customer_name, ''), 'ลูกค้าทั่วไป')"
            : "COALESCE(NULLIF(s.customer_name, ''), 'ลูกค้าทั่วไป')";

        $stmt = $pdo->prepare("
            SELECT
                s.id AS sale_id,
                s.sale_date,
                {$customerExpr} AS real_customer_name,
                p.code AS product_code,
                p.name AS product_name,
                pl.lot_no,
                si.qty,
                si.cost_price,
                {$salePriceExpr} AS sale_price,
                {$totalCostExpr} AS total_cost,
                {$totalPriceExpr} AS total_price,
                {$profitExpr} AS profit
            FROM sale_items si
            INNER JOIN sales s ON si.sale_id = s.id
            INNER JOIN products p ON si.product_id = p.id
            LEFT JOIN product_lots pl ON si.lot_id = pl.id
            {$customerJoin}
            {$where}
            ORDER BY s.sale_date DESC, s.id DESC, si.id ASC
        ");

        $stmt->execute($params);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rows = [];
        foreach ($data as $r) {
            $rows[] = [
                cell($r['sale_id'], 'integer'),
                cell($r['sale_date'], 'date'),
                cell($r['real_customer_name']),
                cell($r['product_code']),
                cell($r['product_name']),
                cell($r['lot_no'] ?: '-'),
                cell($r['qty'], 'integer'),
                cell($r['cost_price'], 'number'),
                cell($r['sale_price'], 'number'),
                cell($r['total_cost'], 'number'),
                cell($r['total_price'], 'number'),
                cell($r['profit'], 'number')
            ];
        }

        exportExcel(
            "sale_items_" . date("Ymd_His") . ".xls",
            "รายละเอียดการขายรายสินค้า",
            ["เลขบิล", "วันที่ขาย", "ลูกค้า", "รหัสสินค้า / บาร์โค้ด", "ชื่อสินค้า", "LOT", "จำนวนขาย", "ต้นทุนต่อหน่วย", "ราคาขายต่อหน่วย", "ต้นทุนรวม", "ยอดขายรวม", "กำไร"],
            $rows,
            $date_from,
            $date_to
        );
    }

    if (in_array($type, ['sales', 'profit', 'sales_daily', 'sales_monthly'], true)) {
        requireTable($pdo, 'sales');

        $params = [];
        $where = dateWhere("s.sale_date", $date_from, $date_to, $params);

        $salesTotalCostExpr = hasColumn($pdo, 'sales', 'total_cost')
            ? "s.total_cost"
            : "COALESCE(items.total_cost, 0)";

        $salesTotalProfitExpr = hasColumn($pdo, 'sales', 'total_profit')
            ? "s.total_profit"
            : "(s.total_amount - COALESCE(items.total_cost, 0))";

        $itemsAggJoin = "
            LEFT JOIN (
                SELECT
                    sale_id,
                    SUM(" . saleItemTotalCostExpr($pdo, 'si') . ") AS total_cost,
                    SUM(" . saleItemProfitExpr($pdo, 'si') . ") AS total_profit
                FROM sale_items si
                GROUP BY sale_id
            ) items ON s.id = items.sale_id
        ";

        $customerJoin = tableExists($pdo, 'customers') ? "LEFT JOIN customers c ON s.customer_id = c.id" : "";
        $customerExpr = tableExists($pdo, 'customers')
            ? "COALESCE(" . customerNameExpr($pdo, 'c') . ", NULLIF(s.customer_name, ''), 'ลูกค้าทั่วไป')"
            : "COALESCE(NULLIF(s.customer_name, ''), 'ลูกค้าทั่วไป')";

        if ($type === 'sales' || $type === 'profit') {
            $stmt = $pdo->prepare("
                SELECT
                    s.id,
                    s.sale_date,
                    {$customerExpr} AS real_customer_name,
                    s.total_amount,
                    {$salesTotalCostExpr} AS total_cost,
                    {$salesTotalProfitExpr} AS total_profit
                FROM sales s
                {$itemsAggJoin}
                {$customerJoin}
                {$where}
                ORDER BY s.sale_date DESC, s.id DESC
            ");

            $stmt->execute($params);
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $rows = [];
            foreach ($data as $r) {
                $profitRate = ((float)$r['total_amount'] > 0)
                    ? (((float)$r['total_profit'] / (float)$r['total_amount']) * 100)
                    : 0;

                if ($type === 'profit') {
                    $rows[] = [
                        cell($r['id'], 'integer'),
                        cell($r['sale_date'], 'date'),
                        cell($r['real_customer_name']),
                        cell($r['total_amount'], 'number'),
                        cell($r['total_cost'], 'number'),
                        cell($r['total_profit'], 'number'),
                        cell(number_format($profitRate, 2), 'number')
                    ];
                } else {
                    $rows[] = [
                        cell($r['id'], 'integer'),
                        cell($r['sale_date'], 'date'),
                        cell($r['real_customer_name']),
                        cell($r['total_amount'], 'number'),
                        cell($r['total_cost'], 'number'),
                        cell($r['total_profit'], 'number')
                    ];
                }
            }

            if ($type === 'profit') {
                exportExcel(
                    "profit_report_" . date("Ymd_His") . ".xls",
                    "รายงานกำไร",
                    ["เลขบิล", "วันที่ขาย", "ลูกค้า", "ยอดขายรวม", "ต้นทุน LOT", "กำไรจริง", "อัตรากำไร (%)"],
                    $rows,
                    $date_from,
                    $date_to
                );
            }

            exportExcel(
                "sales_" . date("Ymd_His") . ".xls",
                "รายการขายทั้งหมด",
                ["เลขบิล", "วันที่ขาย", "ลูกค้า", "ยอดขายรวม", "ต้นทุนรวม", "กำไรรวม"],
                $rows,
                $date_from,
                $date_to
            );
        }

        if ($type === 'sales_daily') {
            $stmt = $pdo->prepare("
                SELECT
                    DATE(s.sale_date) AS sale_day,
                    COUNT(s.id) AS bill_count,
                    SUM(s.total_amount) AS total_amount,
                    SUM({$salesTotalCostExpr}) AS total_cost,
                    SUM({$salesTotalProfitExpr}) AS total_profit
                FROM sales s
                {$itemsAggJoin}
                {$where}
                GROUP BY DATE(s.sale_date)
                ORDER BY sale_day ASC
            ");

            $stmt->execute($params);
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $rows = [];
            foreach ($data as $r) {
                $rows[] = [
                    cell($r['sale_day'], 'date'),
                    cell($r['bill_count'], 'integer'),
                    cell($r['total_amount'], 'number'),
                    cell($r['total_cost'], 'number'),
                    cell($r['total_profit'], 'number')
                ];
            }

            exportExcel(
                "sales_daily_" . date("Ymd_His") . ".xls",
                "รายงานการขายรายวัน",
                ["วันที่", "จำนวนบิล", "ยอดขายรวม", "ต้นทุนรวม", "กำไรรวม"],
                $rows,
                $date_from,
                $date_to
            );
        }

        if ($type === 'sales_monthly') {
            $stmt = $pdo->prepare("
                SELECT
                    YEAR(s.sale_date) AS sale_year,
                    MONTH(s.sale_date) AS sale_month,
                    COUNT(s.id) AS bill_count,
                    SUM(s.total_amount) AS total_amount,
                    SUM({$salesTotalCostExpr}) AS total_cost,
                    SUM({$salesTotalProfitExpr}) AS total_profit
                FROM sales s
                {$itemsAggJoin}
                {$where}
                GROUP BY YEAR(s.sale_date), MONTH(s.sale_date)
                ORDER BY sale_year ASC, sale_month ASC
            ");

            $stmt->execute($params);
            $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $rows = [];
            foreach ($data as $r) {
                $monthText = str_pad($r['sale_month'], 2, "0", STR_PAD_LEFT) . "/" . $r['sale_year'];
                $rows[] = [
                    cell($monthText),
                    cell($r['bill_count'], 'integer'),
                    cell($r['total_amount'], 'number'),
                    cell($r['total_cost'], 'number'),
                    cell($r['total_profit'], 'number')
                ];
            }

            exportExcel(
                "sales_monthly_" . date("Ymd_His") . ".xls",
                "รายงานการขายรายเดือน",
                ["เดือน/ปี", "จำนวนบิล", "ยอดขายรวม", "ต้นทุนรวม", "กำไรรวม"],
                $rows,
                $date_from,
                $date_to
            );
        }
    }

    if ($type === 'customer_report') {
        requireTable($pdo, 'customers');
        requireTable($pdo, 'sales');

        $params = [];
        $whereSale = "";
        if ($date_from !== '') {
            $whereSale .= " AND DATE(s.sale_date) >= ?";
            $params[] = $date_from;
        }
        if ($date_to !== '') {
            $whereSale .= " AND DATE(s.sale_date) <= ?";
            $params[] = $date_to;
        }

        $nameExpr = customerNameExpr($pdo, 'c');
        $customerCodeExpr = hasColumn($pdo, 'customers', 'customer_code') ? "c.customer_code" : "CONCAT('C', LPAD(c.id, 5, '0'))";
        $phoneExpr = hasColumn($pdo, 'customers', 'phone') ? "c.phone" : "''";
        $provinceExpr = hasColumn($pdo, 'customers', 'province') ? "c.province" : "''";

        $stmt = $pdo->prepare("
            SELECT
                {$customerCodeExpr} AS customer_code,
                {$nameExpr} AS real_customer_name,
                {$phoneExpr} AS phone,
                {$provinceExpr} AS province,
                COUNT(DISTINCT s.id) AS total_orders,
                COALESCE(SUM(s.total_amount), 0) AS total_spent,
                COALESCE(SUM(s.total_profit), 0) AS total_profit,
                MAX(s.sale_date) AS last_sale_date
            FROM customers c
            LEFT JOIN sales s
                ON c.id = s.customer_id
                {$whereSale}
            GROUP BY c.id, customer_code, real_customer_name, phone, province
            HAVING total_orders > 0
            ORDER BY total_spent DESC, total_orders DESC
        ");

        $stmt->execute($params);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rows = [];
        foreach ($data as $r) {
            $rows[] = [
                cell($r['customer_code']),
                cell($r['real_customer_name']),
                cell($r['phone']),
                cell($r['province']),
                cell($r['total_orders'], 'integer'),
                cell($r['total_spent'], 'number'),
                cell($r['total_profit'], 'number'),
                cell($r['last_sale_date'], 'date')
            ];
        }

        exportExcel(
            "customer_report_" . date("Ymd_His") . ".xls",
            "รายงานลูกค้า",
            ["รหัสลูกค้า", "ชื่อลูกค้า", "เบอร์โทร", "จังหวัด", "จำนวนบิล", "ยอดซื้อรวม", "กำไร", "ซื้อล่าสุด"],
            $rows,
            $date_from,
            $date_to
        );
    }

    if ($type === 'activity_logs') {
        requireTable($pdo, 'activity_logs');

        $params = [];
        $where = dateWhere("created_at", $date_from, $date_to, $params);

        $stmt = $pdo->prepare("
            SELECT
                id,
                username,
                action,
                detail,
                created_at
            FROM activity_logs
            {$where}
            ORDER BY id DESC
        ");

        $stmt->execute($params);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rows = [];
        foreach ($data as $r) {
            $rows[] = [
                cell($r['id'], 'integer'),
                cell($r['username']),
                cell($r['action']),
                cell($r['detail']),
                cell($r['created_at'], 'date')
            ];
        }

        exportExcel(
            "activity_logs_" . date("Ymd_His") . ".xls",
            "ประวัติการใช้งาน",
            ["ID", "ผู้ใช้", "การกระทำ", "รายละเอียด", "เวลา"],
            $rows,
            $date_from,
            $date_to
        );
    }

    showError("Export ไม่สำเร็จ", "ไม่พบประเภทข้อมูลที่ต้องการ Export");

} catch (Exception $e) {
    showError("Export ไม่สำเร็จ", $e->getMessage());
}
