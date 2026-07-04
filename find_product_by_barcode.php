<?php
require_once "auth.php";
require_once "check_role.php";
allowRoles(['admin', 'sales', 'warehouse']);

require_once "db.php";

header("Content-Type: application/json; charset=utf-8");

date_default_timezone_set('Asia/Bangkok');

function jsonResponse(array $data) {
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function normalizeBarcode($value) {
    $value = trim((string)$value);
    $value = preg_replace('/\s+/', '', $value);
    return strtoupper($value);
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

$barcode = normalizeBarcode($_GET['barcode'] ?? '');

if ($barcode === "") {
    jsonResponse([
        "success" => false,
        "message" => "กรุณากรอกรหัสสินค้า หรือบาร์โค้ด LOT"
    ]);
}

$today = date('Y-m-d');

$hasLotBarcode     = columnExists($pdo, "product_lots", "lot_barcode");
$hasLotSalePrice   = columnExists($pdo, "product_lots", "sale_price");
$hasProductBarcode = columnExists($pdo, "products", "barcode");
$hasProductStatus  = columnExists($pdo, "products", "status");

$productStatusSql = $hasProductStatus ? "AND p.status = 'active'" : "";

/*
    ราคาขายที่ถูกต้องตามระบบใหม่:
    - ถ้าตาราง product_lots มี sale_price ให้ใช้ราคาจาก LOT
    - ถ้ายังไม่ได้เพิ่มคอลัมน์ sale_price ใน product_lots จะ fallback ไป products.sale_price / products.price ชั่วคราว
*/
$lotSalePriceExpr = $hasLotSalePrice
    ? "pl.sale_price"
    : (columnExists($pdo, "products", "sale_price")
        ? "p.sale_price"
        : (columnExists($pdo, "products", "price") ? "p.price" : "0"));

try {
    /*
        1) ค้นหาแบบ LOT ก่อน
        ตัวอย่าง: UOK69015001
        ถ้าเจอ จะส่ง lot_id กลับไปให้ sell.php ตัด LOT นั้นโดยตรง
    */
    $lotConditions = ["UPPER(REPLACE(pl.lot_no, ' ', '')) = ?"];
    $lotParams = [$barcode];

    if ($hasLotBarcode) {
        $lotConditions[] = "UPPER(REPLACE(pl.lot_barcode, ' ', '')) = ?";
        $lotParams[] = $barcode;
    }

    $lotSql = "
        SELECT
            p.id AS product_id,
            p.code,
            p.name,
            {$lotSalePriceExpr} AS sale_price,
            pl.id AS lot_id,
            pl.lot_no,
            " . ($hasLotBarcode ? "pl.lot_barcode" : "pl.lot_no AS lot_barcode") . ",
            pl.remain_qty AS stock_qty,
            pl.expiry_date
        FROM product_lots pl
        JOIN products p ON pl.product_id = p.id
        WHERE (" . implode(" OR ", $lotConditions) . ")
          {$productStatusSql}
        LIMIT 1
    ";

    $lotStmt = $pdo->prepare($lotSql);
    $lotStmt->execute($lotParams);
    $lot = $lotStmt->fetch(PDO::FETCH_ASSOC);

    if ($lot) {
        $lotBarcodeText = $lot['lot_barcode'] ?: $lot['lot_no'];

        if ((int)$lot['stock_qty'] <= 0) {
            jsonResponse([
                "success" => false,
                "message" => "LOT {$lotBarcodeText} คงเหลือ 0 ไม่สามารถขายได้"
            ]);
        }

        if (!empty($lot['expiry_date']) && $lot['expiry_date'] < $today) {
            jsonResponse([
                "success" => false,
                "message" => "LOT {$lotBarcodeText} หมดอายุแล้ว ไม่สามารถขายได้"
            ]);
        }

        if ((float)$lot['sale_price'] <= 0) {
            jsonResponse([
                "success" => false,
                "message" => "LOT {$lotBarcodeText} ยังไม่ได้กำหนดราคาขาย กรุณาแก้ไข LOT ก่อนขาย"
            ]);
        }

        jsonResponse([
            "success" => true,
            "mode" => "lot",
            "product" => [
                "id" => (int)$lot['product_id'],
                "code" => $lot['code'],
                "name" => $lot['name'],
                "sale_price" => (float)$lot['sale_price'],
                "lot_id" => (int)$lot['lot_id'],
                "lot_no" => $lot['lot_no'],
                "lot_barcode" => $lotBarcodeText,
                "stock_qty" => (int)$lot['stock_qty']
            ]
        ]);
    }

    /*
        2) ค้นหาแบบรหัสสินค้าแม่
        ตัวอย่าง: UOK690150
        ถ้าเจอ จะให้ sell.php ตัด FIFO จาก LOT ที่เก่าก่อน

        หมายเหตุ: ราคาที่ส่งกลับหน้าเว็บเป็นราคาของ LOT เก่าสุดที่พร้อมขาย
        ตอนบันทึกจริง sell.php จะคำนวณราคา/ต้นทุนจาก LOT จริงอีกครั้ง
    */
    $productConditions = ["UPPER(REPLACE(p.code, ' ', '')) = ?"];
    $productParams = [$barcode];

    if ($hasProductBarcode) {
        $productConditions[] = "UPPER(REPLACE(p.barcode, ' ', '')) = ?";
        $productParams[] = $barcode;
    }

    $productSql = "
        SELECT
            p.id AS product_id,
            p.code,
            p.name,
            COALESCE(SUM(
                CASE
                    WHEN pl.remain_qty > 0
                     AND (pl.expiry_date IS NULL OR pl.expiry_date >= CURDATE())
                    THEN pl.remain_qty
                    ELSE 0
                END
            ), 0) AS stock_qty
        FROM products p
        LEFT JOIN product_lots pl ON p.id = pl.product_id
        WHERE (" . implode(" OR ", $productConditions) . ")
          {$productStatusSql}
        GROUP BY p.id, p.code, p.name
        LIMIT 1
    ";

    $productStmt = $pdo->prepare($productSql);
    $productStmt->execute($productParams);
    $product = $productStmt->fetch(PDO::FETCH_ASSOC);

    if ($product) {
        if ((int)$product['stock_qty'] <= 0) {
            jsonResponse([
                "success" => false,
                "message" => "สินค้า {$product['code']} ไม่มี LOT ที่พร้อมขาย หรือสต๊อกหมด"
            ]);
        }

        $fifoPriceSql = "
            SELECT
                {$lotSalePriceExpr} AS sale_price,
                pl.lot_no,
                " . ($hasLotBarcode ? "pl.lot_barcode" : "pl.lot_no AS lot_barcode") . "
            FROM product_lots pl
            JOIN products p ON pl.product_id = p.id
            WHERE pl.product_id = ?
              AND pl.remain_qty > 0
              AND (pl.expiry_date IS NULL OR pl.expiry_date >= CURDATE())
            ORDER BY pl.received_date ASC, pl.id ASC
            LIMIT 1
        ";

        $fifoPriceStmt = $pdo->prepare($fifoPriceSql);
        $fifoPriceStmt->execute([(int)$product['product_id']]);
        $fifoLot = $fifoPriceStmt->fetch(PDO::FETCH_ASSOC);

        $displaySalePrice = $fifoLot ? (float)$fifoLot['sale_price'] : 0;

        if ($displaySalePrice <= 0) {
            jsonResponse([
                "success" => false,
                "message" => "สินค้า {$product['code']} มี LOT พร้อมขาย แต่ยังไม่ได้กำหนดราคาขาย กรุณาแก้ไข LOT ก่อนขาย"
            ]);
        }

        jsonResponse([
            "success" => true,
            "mode" => "product_fifo",
            "product" => [
                "id" => (int)$product['product_id'],
                "code" => $product['code'],
                "name" => $product['name'],
                "sale_price" => $displaySalePrice,
                "lot_id" => null,
                "lot_no" => null,
                "lot_barcode" => null,
                "stock_qty" => (int)$product['stock_qty']
            ]
        ]);
    }

    jsonResponse([
        "success" => false,
        "message" => "ไม่พบรหัสสินค้า/บาร์โค้ด LOT นี้ในระบบ: {$barcode}"
    ]);

} catch (Exception $e) {
    jsonResponse([
        "success" => false,
        "message" => "ค้นหาไม่สำเร็จ: " . $e->getMessage()
    ]);
}
