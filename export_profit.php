<?php
require_once "db.php";

header("Content-Type: text/csv; charset=utf-8");
header("Content-Disposition: attachment; filename=profit_report.csv");

$output = fopen("php://output", "w");

fputcsv($output, ["Date", "Total Sales", "Total Cost", "Profit"]);

$reports = $pdo->query("
    SELECT 
        DATE(sales.sale_date) AS sale_day,
        SUM(sale_items.price * sale_items.qty) AS total_sales,
        SUM(sale_items.cost_price * sale_items.qty) AS total_cost,
        SUM((sale_items.price - sale_items.cost_price) * sale_items.qty) AS profit
    FROM sale_items
    JOIN sales ON sale_items.sale_id = sales.id
    GROUP BY DATE(sales.sale_date)
    ORDER BY sale_day DESC
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($reports as $row) {
    fputcsv($output, [
        $row["sale_day"],
        $row["total_sales"],
        $row["total_cost"],
        $row["profit"]
    ]);
}

fclose($output);
exit;