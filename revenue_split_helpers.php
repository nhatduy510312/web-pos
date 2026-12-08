<?php

/**
 * SQL tính phần doanh thu Bakery trước giảm giá của một dòng hóa đơn.
 *
 * - Dòng hóa đơn mới: dùng phần Bakery đã lưu tại thời điểm bán.
 * - Dữ liệu cũ có bakery_revenue_amount trên món: phân bổ theo tỷ lệ cấu hình.
 * - Món thường: tiếp tục xác định toàn bộ doanh thu theo danh mục Bakery như cũ.
 */
function revenueSplitBakeryGrossSql(
    string $itemAlias = 'oi',
    string $productAlias = 'p',
    string $categoryAlias = 'c'
): string {
    $configuredBakery = "COALESCE($productAlias.bakery_revenue_amount,0)";
    $productPrice = "COALESCE($productAlias.price,0)";

    return "CASE
        WHEN $itemAlias.bakery_revenue_amount IS NOT NULL
            THEN $itemAlias.qty*$itemAlias.bakery_revenue_amount
        WHEN $productAlias.bakery_revenue_amount IS NOT NULL THEN
            CASE WHEN $productPrice>0
                THEN $itemAlias.qty*$itemAlias.unit_price*$configuredBakery/$productPrice
                ELSE 0 END
        WHEN LOWER(TRIM($categoryAlias.name))='bakery' THEN $itemAlias.qty*$itemAlias.unit_price
        ELSE 0
    END";
}

/** SQL nhận diện sản phẩm có đóng góp doanh thu cho Bakery. */
function revenueSplitHasBakerySql(
    string $productAlias = 'p',
    string $categoryAlias = 'c'
): string {
    return "(
        COALESCE($productAlias.bakery_revenue_amount,0)>0
        OR (
            $productAlias.bakery_revenue_amount IS NULL
            AND LOWER(TRIM($categoryAlias.name))='bakery'
        )
    )";
}

/** Sales by product, with order discounts distributed across all lines and both areas. */
function revenueSplitProductSales(mysqli $db, string $from, string $until): mysqli_result
{
    $bakeryGross = revenueSplitBakeryGrossSql('oi', 'p', 'c');
    $stmt = $db->prepare("
        SELECT product_id, name,
               SUM(CASE WHEN bakery_gross>0 OR (line_gross=0 AND is_bakery) THEN qty ELSE 0 END) bakery_qty,
               SUM(CASE WHEN line_gross>bakery_gross OR (line_gross=0 AND NOT is_bakery) THEN qty ELSE 0 END) cafe_qty,
               SUM(bakery_gross - COALESCE(bakery_gross*order_discount/NULLIF(order_gross,0),0)) bakery_revenue,
               SUM((line_gross-bakery_gross) - COALESCE((line_gross-bakery_gross)*order_discount/NULLIF(order_gross,0),0)) cafe_revenue
        FROM (
            SELECT oi.product_id, COALESCE(p.name, CONCAT('Món #', oi.product_id)) name, oi.qty,
                   oi.qty*oi.unit_price line_gross,
                   LEAST(oi.qty*oi.unit_price, GREATEST(0, ($bakeryGross))) bakery_gross,
                   COALESCE(LOWER(TRIM(c.name))='bakery',0) is_bakery,
                   totals.order_gross,
                   LEAST(totals.order_gross, COALESCE(o.discount_amount,0)) order_discount
            FROM orders o
            JOIN order_items oi ON oi.order_id=o.id
            LEFT JOIN products p ON p.id=oi.product_id
            LEFT JOIN categories c ON c.id=p.category_id
            JOIN (
                SELECT oi.order_id, SUM(oi.qty*oi.unit_price) order_gross
                FROM orders paid JOIN order_items oi ON oi.order_id=paid.id
                WHERE paid.status='paid' AND paid.paid_at BETWEEN ? AND ?
                GROUP BY oi.order_id
            ) totals ON totals.order_id=o.id
            WHERE o.status='paid' AND o.paid_at BETWEEN ? AND ?
        ) item_sales
        GROUP BY product_id, name
        ORDER BY name, product_id
    ");
    try {
        $stmt->bind_param('ssss', $from, $until, $from, $until);
        $stmt->execute();
        return $stmt->get_result();
    } finally {
        $stmt->close();
    }
}

