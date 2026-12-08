<?php

require_once __DIR__ . '/../revenue_split_helpers.php';

function cafeCostSalesDates(string $today, string $period): array
{
    $date = new DateTimeImmutable($today);
    if ($period === 'last_month') {
        return [$date->modify('first day of last month')->format('Y-m-d'), $date->modify('last day of last month')->format('Y-m-d')];
    }
    $start = match ($period) {
        '7d' => $date->modify('-6 days'),
        'month' => $date->modify('first day of this month'),
        default => $date->modify('-29 days'),
    };
    return [$start->format('Y-m-d'), $today];
}

function cafeCostSalesTotals(array $rows): array
{
    return [
        'qty' => array_sum(array_column($rows, 'qty')),
        'revenue' => array_sum(array_column($rows, 'revenue')),
        'coveredQty' => array_sum(array_column($rows, 'coveredQty')),
        'coveredRevenue' => array_sum(array_column($rows, 'coveredRevenue')),
        'ingredientCost' => array_sum(array_column($rows, 'ingredientCost')),
        'estimatedVariantQty' => array_sum(array_column($rows, 'estimatedVariantQty')),
    ];
}

function cafeCostSalesAnalysis(mysqli $db, array $products, array $productCosts, string $from, string $to): array
{
    $sales = revenueSplitProductSales($db, $from . ' 00:00:00', $to . ' 23:59:59');
    $rows = [];
    while ($sale = $sales->fetch_assoc()) {
        $id = (int)$sale['product_id'];
        $qty = (int)$sale['cafe_qty'];
        if ($qty <= 0 || !isset($products[$id])) {
            continue;
        }
        $product = $products[$id];
        $cost = $productCosts[$id]['cost'];
        $revenue = (float)$sale['cafe_revenue'];
        $rows[] = [
            'id' => $id,
            'name' => $product['name'],
            'categoryId' => (int)$product['category_id'],
            'qty' => $qty,
            'revenue' => $revenue,
            'coveredQty' => $cost !== null ? $qty : 0,
            'coveredRevenue' => $cost !== null ? $revenue : 0.0,
            'ingredientCost' => $cost !== null ? $cost * $qty : 0.0,
            'estimatedVariantQty' => $productCosts[$id]['estimated'] ? $qty : 0,
        ];
    }
    usort($rows, static fn (array $a, array $b): int => ($b['qty'] <=> $a['qty']) ?: ($b['revenue'] <=> $a['revenue']) ?: ($a['id'] <=> $b['id']));
    $byCategory = [];
    $missing = [];
    foreach ($rows as $row) {
        $byCategory[$row['categoryId']][] = $row;
        if ($row['coveredQty'] === 0) {
            $missing[] = $row;
        }
    }
    return ['totals' => cafeCostSalesTotals($rows), 'rows' => $rows, 'groups' => array_map('cafeCostSalesTotals', $byCategory), 'missing' => $missing];
}
