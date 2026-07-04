<?php
require_once "db.php";

header("Content-Type: text/csv; charset=utf-8");
header("Content-Disposition: attachment; filename=products.csv");

$output = fopen("php://output", "w");

fputcsv($output, ["ID", "Code", "Name", "Sale Price", "Qty"]);

$products = $pdo->query("
    SELECT * FROM products
    ORDER BY id ASC
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($products as $row) {
    fputcsv($output, [
        $row["id"],
        $row["code"],
        $row["name"],
        $row["sale_price"],
        $row["qty"]
    ]);
}

fclose($output);
exit;