<?php
include 'auth.php';
include 'config.php';
requireRole(['admin', 'staff', 'user']);
require_once __DIR__ . '/revenue_split_helpers.php';

$bakeryGrossSql = revenueSplitBakeryGrossSql('oi', 'p', 'c');
$bakeryOrderJoin = "LEFT JOIN (
    SELECT oi.order_id,
           SUM($bakeryGrossSql) bakery_gross,
           SUM(oi.qty*oi.unit_price) order_gross
    FROM order_items oi
    JOIN products p ON p.id=oi.product_id
    LEFT JOIN categories c ON c.id=p.category_id
    GROUP BY oi.order_id
) bakery_items ON bakery_items.order_id=o.id";
$bakeryRevenueSql = "CASE WHEN COALESCE(bakery_items.order_gross,0)>0
    THEN GREATEST(0, bakery_items.bakery_gross - LEAST(bakery_items.bakery_gross,
         COALESCE(o.discount_amount,0)*bakery_items.bakery_gross/bakery_items.order_gross))
    ELSE 0 END";
$bakeryPaymentTotalSql = "(COALESCE(o.cash_amount,0)+COALESCE(o.bank_amount,0))";
$bakeryCashSql = "CASE WHEN $bakeryPaymentTotalSql>0
    THEN ($bakeryRevenueSql)*COALESCE(o.cash_amount,0)/$bakeryPaymentTotalSql
    WHEN o.payment_method='cash' THEN ($bakeryRevenueSql) ELSE 0 END";
$bakeryBankSql = "CASE WHEN $bakeryPaymentTotalSql>0
    THEN ($bakeryRevenueSql)*COALESCE(o.bank_amount,0)/$bakeryPaymentTotalSql
    WHEN o.payment_method='bank' THEN ($bakeryRevenueSql) ELSE 0 END";

/* ── Validate date / time inputs ── */
$period = $_GET['period'] ?? 'today';

switch ($period) {
    case 'week':  $from = date('Y-m-d', strtotime('monday this week')); $to = date('Y-m-d'); break;
    case 'month': $from = date('Y-m-01'); $to = date('Y-m-d'); break;
    case 'last_month':
        $last_month = strtotime('first day of last month');
        $from = date('Y-m-01', $last_month);
        $to = date('Y-m-t', $last_month);
        break;
    case 'year':  $from = date('Y-01-01'); $to = date('Y-m-d'); break;
    case 'last_year':
        $from = date('Y-01-01', strtotime('first day of january last year'));
        $to = date('Y-12-31', strtotime('last day of december last year'));
        break;
    case 'custom':
        $from = $_GET['from'] ?? date('Y-m-d');
        $to   = $_GET['to']   ?? date('Y-m-d');
        break;
    default: $from = $to = date('Y-m-d');
}

$from_time = $_GET['from_time'] ?? '00:00';
$to_time   = $_GET['to_time']   ?? '23:59';

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   $to   = date('Y-m-d');
if (!preg_match('/^\d{2}:\d{2}$/', $from_time))   $from_time = '00:00';
if (!preg_match('/^\d{2}:\d{2}$/', $to_time))     $to_time   = '23:59';

$dt_from = $from . ' ' . $from_time . ':00';
$dt_to   = $to   . ' ' . $to_time   . ':59';
$is_grouped = in_array($period, ['week', 'month', 'last_month', 'year', 'last_year'], true);
$group_by_month = in_array($period, ['year', 'last_year'], true);

/* ── BUG FIX: use prepared statements instead of interpolation ── */
$stmt = $conn->prepare("
    SELECT COUNT(*) total_orders, IFNULL(SUM(o.total_amount),0) revenue,
           IFNULL(SUM($bakeryRevenueSql),0) bakery_revenue,
           IFNULL(SUM($bakeryCashSql),0) bakery_cash,
           IFNULL(SUM($bakeryBankSql),0) bakery_bank
    FROM orders o $bakeryOrderJoin
    WHERE o.status='paid' AND o.paid_at BETWEEN ? AND ?
");
$stmt->bind_param("ss", $dt_from, $dt_to);
$stmt->execute();
$summary = $stmt->get_result()->fetch_assoc();
$cafeSummary = [
    'revenue' => (float)$summary['revenue'] - (float)$summary['bakery_revenue'],
    'cash' => 0.0,
    'bank' => 0.0,
];

$stmt = $conn->prepare("SELECT IFNULL(SUM(cash_amount),0) t FROM orders WHERE status='paid' AND paid_at BETWEEN ? AND ?");
$stmt->bind_param("ss", $dt_from, $dt_to);
$stmt->execute();
$cash = $stmt->get_result()->fetch_assoc();
$cafeSummary['cash'] = (float)$cash['t'] - (float)$summary['bakery_cash'];

$stmt = $conn->prepare("SELECT IFNULL(SUM(bank_amount),0) t FROM orders WHERE status='paid' AND paid_at BETWEEN ? AND ?");
$stmt->bind_param("ss", $dt_from, $dt_to);
$stmt->execute();
$bank = $stmt->get_result()->fetch_assoc();
$cafeSummary['bank'] = (float)$bank['t'] - (float)$summary['bakery_bank'];

$stmt = $conn->prepare("SELECT IFNULL(SUM(discount_amount),0) t FROM orders WHERE status='paid' AND paid_at BETWEEN ? AND ?");
$stmt->bind_param("ss", $dt_from, $dt_to);
$stmt->execute();
$disc_total = $stmt->get_result()->fetch_assoc();

/* Sort for invoice list */
$sort_map = ['payment' => 'o.payment_method ASC, o.id DESC', 'time' => 'o.paid_at DESC', 'id' => 'o.id DESC'];
$sort     = array_key_exists($_GET['sort'] ?? '', $sort_map) ? $_GET['sort'] : 'id';
$order_by = $sort_map[$sort];

$orders = null;
$revenue_groups = [];

if ($is_grouped) {
    $group_expression = $group_by_month ? "DATE_FORMAT(o.paid_at, '%Y-%m')" : 'DATE(o.paid_at)';
    $stmt = $conn->prepare("
        SELECT $group_expression period_key,
               COUNT(*) total_orders,
               IFNULL(SUM(o.total_amount), 0) revenue,
               IFNULL(SUM(o.cash_amount), 0) cash_total,
               IFNULL(SUM(o.bank_amount), 0) bank_total,
               IFNULL(SUM(o.discount_amount), 0) discount_total,
               IFNULL(SUM($bakeryRevenueSql),0) bakery_revenue,
               IFNULL(SUM($bakeryCashSql),0) bakery_cash,
               IFNULL(SUM($bakeryBankSql),0) bakery_bank
        FROM orders o $bakeryOrderJoin
        WHERE o.status='paid' AND o.paid_at BETWEEN ? AND ?
        GROUP BY period_key
        ORDER BY period_key ASC
    ");
    $stmt->bind_param("ss", $dt_from, $dt_to);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $row['cafe_revenue'] = (float)$row['revenue'] - (float)$row['bakery_revenue'];
        $row['cafe_cash'] = (float)$row['cash_total'] - (float)$row['bakery_cash'];
        $row['cafe_bank'] = (float)$row['bank_total'] - (float)$row['bakery_bank'];
        $revenue_groups[$row['period_key']] = $row;
    }

    $cursor = new DateTime($group_by_month ? date('Y-m-01', strtotime($from)) : $from);
    $end_cursor = new DateTime($group_by_month ? date('Y-m-01', strtotime($to)) : $to);
    $step = new DateInterval($group_by_month ? 'P1M' : 'P1D');
    while ($cursor <= $end_cursor) {
        $key = $cursor->format($group_by_month ? 'Y-m' : 'Y-m-d');
        if (!isset($revenue_groups[$key])) {
            $revenue_groups[$key] = [
                'period_key' => $key,
                'total_orders' => 0,
                'revenue' => 0,
                'cash_total' => 0,
                'bank_total' => 0,
                'discount_total' => 0,
                'bakery_revenue' => 0,
                'bakery_cash' => 0,
                'bakery_bank' => 0,
                'cafe_revenue' => 0,
                'cafe_cash' => 0,
                'cafe_bank' => 0,
            ];
        }
        $cursor->add($step);
    }
    ksort($revenue_groups);
} else {
    $stmt = $conn->prepare(
        "SELECT o.*, COALESCE(e.name, u.username) AS sold_by_name
         FROM orders o
         LEFT JOIN users u ON u.id = o.sold_by_user_id
         LEFT JOIN employees e ON e.id = u.employee_id
         WHERE o.status='paid' AND o.paid_at BETWEEN ? AND ?
         ORDER BY $order_by"
    );
    $stmt->bind_param("ss", $dt_from, $dt_to);
    $stmt->execute();
    $orders = $stmt->get_result();
}

$total_orders = $summary['total_orders'];
$revenue      = $summary['revenue'];
$avg_order    = $total_orders > 0 ? $revenue / $total_orders : 0;

/* ── Payment method label helper ── */
function pmLabel($m) {
    return match($m) {
        'cash'  => '<span class="badge badge-green">💵 Tiền mặt</span>',
        'bank'  => '<span class="badge badge-blue">🏦 Chuyển khoản</span>',
        'mixed' => '<span class="badge badge-yellow">🔀 Hỗn hợp</span>',
        default => '<span class="badge badge-gray">' . htmlspecialchars($m) . '</span>',
    };
}

/* Load one day's invoices on demand for the revenue accordion. */
if (isset($_GET['ajax_day'])) {
    $ajax_day = (string)$_GET['ajax_day'];
    $parsed_day = DateTime::createFromFormat('!Y-m-d', $ajax_day);
    if (!$parsed_day || $parsed_day->format('Y-m-d') !== $ajax_day) {
        http_response_code(400);
        echo '<div class="day-orders-error">Ngày không hợp lệ.</div>';
        exit;
    }

    $day_from = $ajax_day . ' 00:00:00';
    $day_to = (clone $parsed_day)->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
    $day_stmt = $conn->prepare(
        "SELECT o.*, COALESCE(e.name, u.username) AS sold_by_name
         FROM orders o
         LEFT JOIN users u ON u.id = o.sold_by_user_id
         LEFT JOIN employees e ON e.id = u.employee_id
         WHERE o.status='paid' AND o.paid_at >= ? AND o.paid_at < ?
         ORDER BY o.paid_at DESC, o.id DESC"
    );
    $day_stmt->bind_param('ss', $day_from, $day_to);
    $day_stmt->execute();
    $dayResult = $day_stmt->get_result();
    $dayOrders = [];
    while ($dayOrder = $dayResult->fetch_assoc()) {
        $dayOrders[] = $dayOrder;
    }

    // Lấy toàn bộ món trong ngày bằng một truy vấn, thay vì một
    // truy vấn cho mỗi hóa đơn (N+1).
    $dayItemsByOrder = [];
    if ($dayOrders) {
        $itemStmt = $conn->prepare(
            "SELECT oi.*,p.name
             FROM order_items oi
             JOIN orders o ON o.id=oi.order_id
             LEFT JOIN products p ON p.id=oi.product_id
             WHERE o.status='paid' AND o.paid_at>=? AND o.paid_at<?
             ORDER BY oi.order_id,oi.id"
        );
        $itemStmt->bind_param('ss', $day_from, $day_to);
        $itemStmt->execute();
        $itemResult = $itemStmt->get_result();
        while ($dayItem = $itemResult->fetch_assoc()) {
            $dayItemsByOrder[(int)$dayItem['order_id']][] = $dayItem;
        }
    }
    ?>
    <div class="day-orders-heading">
      <span>📋 Hóa đơn ngày <?= date('d/m/Y', strtotime($ajax_day)) ?></span>
      <span class="badge badge-blue"><?= number_format(count($dayOrders)) ?> hóa đơn</span>
    </div>
    <?php if (!$dayOrders): ?>
      <div class="day-orders-empty">Ngày này chưa có hóa đơn đã thanh toán.</div>
    <?php else: ?>
      <div class="day-orders-list">
      <?php foreach ($dayOrders as $day_order): ?>
        <div class="day-order-card">
          <div class="day-order-head">
            <div class="day-order-main">
              <a href="receipt.php?id=<?= (int)$day_order['id'] ?>" target="_blank" class="fw-600 c-blue">#<?= (int)$day_order['id'] ?></a>
              <span><?= $day_order['customer_name'] ? htmlspecialchars($day_order['customer_name']) : '—' ?></span>
              <span>👤 <?= htmlspecialchars($day_order['sold_by_name'] ?? '—') ?></span>
              <?= pmLabel($day_order['payment_method']) ?>
            </div>
            <div class="day-order-meta">
              <span><?= date('H:i', strtotime($day_order['paid_at'])) ?></span>
              <strong class="money"><?= number_format($day_order['total_amount']) ?>đ</strong>
            </div>
          </div>
          <div class="day-order-body">
            <div class="detail-tbl-wrap">
              <table class="detail-tbl">
                <thead><tr><th scope="col">Tên món</th><th scope="col">SL</th><th scope="col">Đơn giá</th><th scope="col" class="text-right">Thành tiền</th></tr></thead>
                <tbody>
                  <?php foreach ($dayItemsByOrder[(int)$day_order['id']] ?? [] as $day_item): ?>
                  <tr>
                    <td>
                      <?= htmlspecialchars($day_item['name'] ?? 'Món đã xóa') ?>
                      <?php if (!empty($day_item['note'])): ?><div class="text-muted text-sm">↳ <?= htmlspecialchars($day_item['note']) ?></div><?php endif; ?>
                    </td>
                    <td><?= number_format($day_item['qty']) ?></td>
                    <td class="money"><?= number_format($day_item['unit_price']) ?>đ</td>
                    <td class="text-right money fw-600"><?= number_format($day_item['qty'] * $day_item['unit_price']) ?>đ</td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <div class="day-order-totals">
              <span>💵 Tiền mặt: <b class="money"><?= number_format($day_order['cash_amount']) ?>đ</b></span>
              <span>🏦 Chuyển khoản: <b class="money"><?= number_format($day_order['bank_amount']) ?>đ</b></span>
              <?php if ((float)$day_order['discount_amount'] > 0): ?>
                <span class="c-red">🎁 Giảm giá: <b class="money">-<?= number_format($day_order['discount_amount']) ?>đ</b></span>
              <?php endif; ?>
              <span>✅ Tổng: <b class="money"><?= number_format($day_order['total_amount']) ?>đ</b></span>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php
    exit;
}

/* Load a month's daily revenue on demand for yearly reports. */
if (isset($_GET['ajax_month'])) {
    $ajax_month = (string)$_GET['ajax_month'];
    $parsed_month = DateTime::createFromFormat('!Y-m', $ajax_month);
    if (!$parsed_month || $parsed_month->format('Y-m') !== $ajax_month) {
        http_response_code(400);
        echo '<div class="day-orders-error">Tháng không hợp lệ.</div>';
        exit;
    }

    $month_start = (clone $parsed_month)->modify('first day of this month');
    $month_end = (clone $parsed_month)->modify('last day of this month');
    if ($ajax_month === date('Y-m')) {
        $month_end = new DateTime('today');
    }
    $month_from = $month_start->format('Y-m-d') . ' 00:00:00';
    $month_to = (clone $month_end)->modify('+1 day')->format('Y-m-d') . ' 00:00:00';

    $month_stmt = $conn->prepare("
        SELECT DATE(o.paid_at) period_key,
               COUNT(*) total_orders,
               IFNULL(SUM(o.total_amount), 0) revenue,
               IFNULL(SUM(o.cash_amount), 0) cash_total,
               IFNULL(SUM(o.bank_amount), 0) bank_total,
               IFNULL(SUM(o.discount_amount), 0) discount_total,
               IFNULL(SUM($bakeryRevenueSql),0) bakery_revenue,
               IFNULL(SUM($bakeryCashSql),0) bakery_cash,
               IFNULL(SUM($bakeryBankSql),0) bakery_bank
        FROM orders o $bakeryOrderJoin
        WHERE o.status='paid' AND o.paid_at >= ? AND o.paid_at < ?
        GROUP BY period_key
        ORDER BY period_key ASC
    ");
    $month_stmt->bind_param('ss', $month_from, $month_to);
    $month_stmt->execute();
    $month_result = $month_stmt->get_result();
    $month_days = [];
    while ($month_row = $month_result->fetch_assoc()) {
        $month_row['cafe_revenue'] = (float)$month_row['revenue'] - (float)$month_row['bakery_revenue'];
        $month_row['cafe_cash'] = (float)$month_row['cash_total'] - (float)$month_row['bakery_cash'];
        $month_row['cafe_bank'] = (float)$month_row['bank_total'] - (float)$month_row['bakery_bank'];
        $month_days[$month_row['period_key']] = $month_row;
    }

    $day_cursor = clone $month_start;
    while ($day_cursor <= $month_end) {
        $day_key = $day_cursor->format('Y-m-d');
        if (!isset($month_days[$day_key])) {
            $month_days[$day_key] = [
                'period_key' => $day_key,
                'total_orders' => 0,
                'revenue' => 0,
                'cash_total' => 0,
                'bank_total' => 0,
                'discount_total' => 0,
                'bakery_revenue' => 0,
                'bakery_cash' => 0,
                'bakery_bank' => 0,
                'cafe_revenue' => 0,
                'cafe_cash' => 0,
                'cafe_bank' => 0,
            ];
        }
        $day_cursor->modify('+1 day');
    }
    ksort($month_days);
    ?>
    <div class="day-orders-heading">
      <span>📊 Doanh thu từng ngày — Tháng <?= date('m/Y', strtotime($ajax_month . '-01')) ?></span>
      <span class="badge badge-blue"><?= number_format(count($month_days)) ?> ngày</span>
    </div>
    <div class="tbl-wrap month-days-wrap">
      <table class="tbl revenue-summary month-days-table" data-pos-cards>
        <thead>
          <tr><th>Ngày</th><th>Số hóa đơn</th><th>Doanh thu</th><th>Tiền mặt</th><th>Chuyển khoản</th><th>Bakery</th><th>Bakery tiền mặt</th><th>Bakery chuyển khoản</th><th>Cafe</th><th>Cafe tiền mặt</th><th>Cafe chuyển khoản</th><th>Giảm giá</th></tr>
        </thead>
        <tbody>
          <?php foreach ($month_days as $month_day): ?>
          <tr class="day-summary-row">
            <td>
              <button type="button" class="revenue-period-link day-toggle"
                      data-day="<?= htmlspecialchars($month_day['period_key']) ?>"
                      aria-expanded="false"
                      aria-controls="day-detail-<?= htmlspecialchars($month_day['period_key']) ?>">
                <?= date('d/m/Y', strtotime($month_day['period_key'])) ?>
              </button>
            </td>
            <td><?= number_format($month_day['total_orders']) ?></td>
            <td class="money fw-600 c-green"><?= number_format($month_day['revenue']) ?>đ</td>
            <td class="money"><?= number_format($month_day['cash_total']) ?>đ</td>
            <td class="money"><?= number_format($month_day['bank_total']) ?>đ</td>
            <td class="money fw-600 c-green"><?= number_format($month_day['bakery_revenue']) ?>đ</td>
            <td class="money"><?= number_format($month_day['bakery_cash']) ?>đ</td>
            <td class="money"><?= number_format($month_day['bakery_bank']) ?>đ</td>
            <td class="money fw-600 c-green"><?= number_format($month_day['cafe_revenue']) ?>đ</td>
            <td class="money"><?= number_format($month_day['cafe_cash']) ?>đ</td>
            <td class="money"><?= number_format($month_day['cafe_bank']) ?>đ</td>
            <td class="money c-red"><?= number_format($month_day['discount_total']) ?>đ</td>
          </tr>
          <tr class="day-detail-row" id="day-detail-<?= htmlspecialchars($month_day['period_key']) ?>" hidden>
            <td colspan="12"><div class="day-detail-content"></div></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
    exit;
}

$product_sort_labels = ['qty' => 'Số lượng', 'revenue' => 'Doanh thu'];
$product_sort = $_GET['product_sort'] ?? 'qty';
if (!in_array($product_sort, array_keys($product_sort_labels), true)) {
    $product_sort = 'qty';
}
$report_range_query = compact('period', 'from', 'to', 'from_time', 'to_time');

// Apply each order's discount proportionally to the Bakery and Cafe shares of its items.
$stmt = $conn->prepare("
    SELECT name,
           SUM(CASE WHEN bakery_gross>0 OR (line_gross=0 AND is_bakery) THEN qty ELSE 0 END) bakery_qty,
           SUM(CASE WHEN line_gross>bakery_gross OR (line_gross=0 AND NOT is_bakery) THEN qty ELSE 0 END) cafe_qty,
           SUM(bakery_gross - COALESCE(bakery_gross*order_discount/NULLIF(order_gross,0),0)) bakery_revenue,
           SUM((line_gross-bakery_gross) - COALESCE((line_gross-bakery_gross)*order_discount/NULLIF(order_gross,0),0)) cafe_revenue
    FROM (
        SELECT oi.product_id, COALESCE(p.name, CONCAT('Món #', oi.product_id)) name, oi.qty,
               oi.qty*oi.unit_price line_gross,
               LEAST(oi.qty*oi.unit_price, GREATEST(0, ($bakeryGrossSql))) bakery_gross,
               COALESCE(LOWER(TRIM(c.name))='bakery',0) is_bakery,
               order_totals.order_gross,
               LEAST(order_totals.order_gross, COALESCE(o.discount_amount,0)) order_discount
        FROM orders o
        JOIN order_items oi ON oi.order_id=o.id
        LEFT JOIN products p ON p.id=oi.product_id
        LEFT JOIN categories c ON c.id=p.category_id
        JOIN (
            SELECT order_id, SUM(qty*unit_price) order_gross
            FROM order_items GROUP BY order_id
        ) order_totals ON order_totals.order_id=o.id
        WHERE o.status='paid' AND o.paid_at BETWEEN ? AND ?
    ) item_sales
    GROUP BY product_id, name
    ORDER BY name, product_id
");
$stmt->bind_param("ss", $dt_from, $dt_to);
$stmt->execute();
$sold_products = $stmt->get_result();
$product_sales = ['bakery' => [], 'cafe' => []];
while ($row = $sold_products->fetch_assoc()) {
    foreach (array_keys($product_sales) as $area) {
        $qty = (int)$row[$area . '_qty'];
        if ($qty > 0) {
            $product_sales[$area][] = [
                'name' => $row['name'],
                'qty' => $qty,
                'revenue' => (float)$row[$area . '_revenue'],
            ];
        }
    }
}
foreach ($product_sales as $area => $sales) {
    usort($sales, static fn (array $a, array $b): int => $b[$product_sort] <=> $a[$product_sort]);
    $product_sales[$area] = $sales;
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<link rel="icon" type="image/svg+xml" href="favicon.svg">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Báo cáo — GHÉ Coffee</title>
<style>
.filter-pills { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:14px; }
.filter-pill {
  padding:8px 14px; border-radius:var(--r-sm); font-size:13px; font-weight:600;
  background:var(--white); color:var(--s500); border:1px solid var(--s200);
  cursor:pointer; transition:var(--tr); text-decoration:none; display:inline-block;
}
.filter-pill:hover { background:var(--s100); color:var(--s700); }
.filter-pill.active { background:var(--p); color:#fff; border-color:var(--p); }
.product-sales-header, .product-sales-sort { display:flex; align-items:center; flex-wrap:wrap; gap:8px; }
.product-sales-header { justify-content:space-between; }
.product-sales-header .section-title { margin:0; }
.product-sales-note { margin:8px 0 16px; }
.product-sales-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:16px; }
.product-sales-area h3 { margin:0 0 8px; font-size:15px; }
.product-sales-table { table-layout:fixed; min-width:16rem; }
.product-sales-table td:first-child { overflow-wrap:anywhere; }
.product-sales-table .product-sales-qty { width:7rem; text-align:center; }
.product-sales-table .product-sales-revenue { width:9rem; text-align:right; }
.product-sales-table td:is(.product-sales-qty,.product-sales-revenue) { white-space:nowrap; font-variant-numeric:tabular-nums; }
@media (max-width:900px) {
  .product-sales-grid { grid-template-columns:minmax(0,1fr); }
}
@media (max-width:540px) {
  .product-sales-table :is(thead th, tbody td) { padding-inline:8px; }
  .product-sales-table .product-sales-qty { width:4.75rem; }
  .product-sales-table .product-sales-revenue { width:7rem; }
}
.page-content .report-totals, .page-content .report-area-stats { grid-template-columns:repeat(3,minmax(0,1fr)); margin-bottom:22px; }
.report-totals > :first-child { background:var(--p-lt); border-color:var(--p-bd); }
@media screen and (min-width:1280px) {
  .page-content .report-totals { grid-template-columns:repeat(6,minmax(0,1fr)); }
}

.detail-row { background:var(--s50); }
.detail-row > td { padding:0 !important; }
.detail-inner { padding:14px 16px; border-top:1px solid var(--s200); }
.detail-tbl { width:100%; border-collapse:collapse; font-size:12px; }
.detail-tbl th { color:var(--s400); font-weight:700; text-transform:uppercase; letter-spacing:.04em; font-size:10px; padding:6px 0; border-bottom:1px solid var(--s200); }
.detail-tbl td { padding:7px 0; border-bottom:1px solid var(--s100); color:var(--s700); }
.detail-tbl tbody tr:last-child td { border:none; }
.detail-foot { margin-top:10px; font-size:12px; line-height:2; }
.revenue-summary { width:100%; min-width:1020px; table-layout:fixed; }
.revenue-summary > thead > tr > th,
.revenue-summary > tbody > tr > td { padding-inline:7px; text-align:center !important; vertical-align:middle; }
.revenue-summary > thead > tr > th { white-space:normal; }
.revenue-summary > tbody > tr.day-summary-row:hover,
.revenue-summary > tbody > tr.month-summary-row:hover { background:var(--s50); }
.revenue-period-link {
  color:var(--p); font-weight:700; text-decoration:none;
  display:inline-flex; align-items:center; justify-content:center;
  gap:6px; padding:5px 10px; border:0; border-radius:7px;
  background:transparent; font:inherit; cursor:pointer; transition:var(--tr);
}
.revenue-period-link:hover { background:var(--p50); text-decoration:underline; }
.revenue-period-link::after { content:'▾'; font-size:11px; transition:transform .2s ease; }
.revenue-period-link[aria-expanded="true"]::after { transform:rotate(180deg); }
.day-detail-row, .month-detail-row { background:var(--s50); }
.revenue-summary > tbody > tr.day-detail-row > td,
.revenue-summary > tbody > tr.month-detail-row > td { padding:0 !important; text-align:left !important; }
.day-detail-content { padding:14px; border-top:1px solid var(--s200); }
.month-detail-content { padding:14px; border-top:1px solid var(--s200); }
.month-days-wrap { margin:0; }
.month-days-table { background:var(--white); }
.day-orders-heading { display:flex; align-items:center; justify-content:space-between; gap:10px; margin-bottom:12px; font-weight:700; }
.day-orders-list { display:grid; gap:12px; }
.day-order-card { overflow:hidden; background:var(--white); border:1px solid var(--s200); border-radius:10px; }
.day-order-head { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:10px 12px; border-bottom:1px solid var(--s200); }
.day-order-main, .day-order-meta, .day-order-totals { display:flex; align-items:center; flex-wrap:wrap; gap:12px; }
.day-order-meta { justify-content:flex-end; color:var(--s500); }
.day-order-body { padding:10px 12px 12px; }
.day-order-totals { margin-top:10px; font-size:12px; }
.day-orders-empty, .day-orders-error { padding:18px; text-align:center; color:var(--s500); }
@media (max-width:700px) {
  .day-order-head { align-items:flex-start; flex-direction:column; }
  .day-order-meta { justify-content:flex-start; }
}
@media screen and (max-width:900px) {
  .filter-pill, .toggle-order { display:inline-flex; align-items:center; min-height:44px; }
  .revenue-summary .month-detail-content, .revenue-summary .day-detail-content,
  .detail-inner, .day-order-body { padding:8px; }
  .detail-tbl-wrap { overflow-x:auto; }
  .detail-tbl > :is(thead, tbody) > tr > :is(th, td) { padding:6px 4px; }
  .detail-tbl > :is(thead, tbody) > tr > :first-child { overflow-wrap:anywhere; }
  .detail-tbl > :is(thead, tbody) > tr > :not(:first-child) { width:1%; text-align:right; white-space:nowrap; }
  .detail-tbl > :is(thead, tbody) > tr > :nth-child(2) { text-align:center; font-variant-numeric:tabular-nums; }
}
</style>
</head>
<body>
<?php include 'menu.php'; ?>
<div class="page-content">

  <div class="page-hdr">
    <div class="page-hdr-left">
      <h1>Báo cáo doanh thu</h1>
      <p><?= date('d/m/Y H:i', strtotime($dt_from)) ?> → <?= date('d/m/Y H:i', strtotime($dt_to)) ?></p>
    </div>
    <a class="btn btn-secondary btn-sm no-print"
       href="export_excel.php?from=<?= urlencode($from) ?>&to=<?= urlencode($to) ?>">
      Xuất Excel
    </a>
  </div>

  <!-- Period pills -->
  <div class="filter-pills no-print">
    <?php foreach (['today'=>'Hôm nay','week'=>'Tuần này','month'=>'Tháng này','last_month'=>'Tháng trước','year'=>'Năm nay','last_year'=>'Năm trước'] as $k=>$v): ?>
    <a href="?period=<?= $k ?>&amp;product_sort=<?= $product_sort ?>" class="filter-pill <?= $period === $k ? 'active' : '' ?>"<?= $period === $k ? ' aria-current="page"' : '' ?>><?= $v ?></a>
    <?php endforeach; ?>
  </div>

  <!-- Custom date form -->
  <div class="card no-print" style="margin-bottom:16px;">
    <form method="get" class="form-row report-filters">
      <input type="hidden" name="period" value="custom">
      <input type="hidden" name="product_sort" value="<?= $product_sort ?>">
      <div class="form-group">
        <label class="form-label" for="report-from">Từ ngày</label>
        <input type="date" id="report-from" name="from" class="form-input" value="<?= $from ?>">
      </div>
      <div class="form-group">
        <label class="form-label" for="report-from-time">Giờ bắt đầu</label>
        <input type="time" id="report-from-time" name="from_time" class="form-input" value="<?= $from_time ?>">
      </div>
      <div class="form-group">
        <label class="form-label" for="report-to">Đến ngày</label>
        <input type="date" id="report-to" name="to" class="form-input" value="<?= $to ?>">
      </div>
      <div class="form-group">
        <label class="form-label" for="report-to-time">Giờ kết thúc</label>
        <input type="time" id="report-to-time" name="to_time" class="form-input" value="<?= $to_time ?>">
      </div>
      <button type="submit" class="btn btn-primary">Xem</button>
    </form>
  </div>

  <!-- Stats -->
  <div class="stats-grid report-totals">
    <div class="stat-card">
      <div class="stat-label">Doanh thu</div>
      <div class="stat-value c-green money"><?= number_format($revenue) ?>đ</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Số hóa đơn</div>
      <div class="stat-value c-blue"><?= number_format($total_orders) ?></div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Trung bình / đơn</div>
      <div class="stat-value money"><?= number_format($avg_order) ?>đ</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Tiền mặt</div>
      <div class="stat-value c-orange money"><?= number_format($cash['t']) ?>đ</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Chuyển khoản</div>
      <div class="stat-value c-purple money"><?= number_format($bank['t']) ?>đ</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Tổng giảm giá</div>
      <div class="stat-value c-red money"><?= number_format($disc_total['t']) ?>đ</div>
    </div>
  </div>

  <div class="section-title" style="margin-bottom:10px;">Doanh thu Bakery trong kỳ</div>
  <div class="stats-grid report-area-stats">
    <div class="stat-card">
      <div class="stat-label">Doanh thu Bakery</div>
      <div class="stat-value c-green money"><?= number_format($summary['bakery_revenue']) ?>đ</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Tiền mặt Bakery</div>
      <div class="stat-value c-orange money"><?= number_format($summary['bakery_cash']) ?>đ</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Chuyển khoản Bakery</div>
      <div class="stat-value c-purple money"><?= number_format($summary['bakery_bank']) ?>đ</div>
    </div>
  </div>

  <div class="section-title" style="margin-bottom:10px;">Doanh thu Cafe trong kỳ</div>
  <div class="stats-grid report-area-stats">
    <div class="stat-card">
      <div class="stat-label">Doanh thu Cafe</div>
      <div class="stat-value c-green money"><?= number_format($cafeSummary['revenue']) ?>đ</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Tiền mặt Cafe</div>
      <div class="stat-value c-orange money"><?= number_format($cafeSummary['cash']) ?>đ</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Chuyển khoản Cafe</div>
      <div class="stat-value c-purple money"><?= number_format($cafeSummary['bank']) ?>đ</div>
    </div>
  </div>

  <?php if ($is_grouped): ?>
  <!-- Revenue grouped by day/month -->
  <div class="flex-b no-print" style="margin-bottom:10px;">
    <div class="section-title" style="margin-bottom:0;">
      Doanh thu theo <?= $group_by_month ? 'tháng' : 'ngày' ?>
    </div>
  </div>

  <div class="tbl-wrap" style="margin-bottom:20px;">
    <table class="tbl revenue-summary" data-pos-cards>
      <thead>
        <tr>
          <th><?= $group_by_month ? 'Tháng' : 'Ngày' ?></th>
          <th class="text-right">Số hóa đơn</th>
          <th class="text-right">Doanh thu</th>
          <th class="text-right">Tiền mặt</th>
          <th class="text-right">Chuyển khoản</th>
          <th class="text-right">Bakery</th>
          <th class="text-right">Bakery tiền mặt</th>
          <th class="text-right">Bakery chuyển khoản</th>
          <th class="text-right">Cafe</th>
          <th class="text-right">Cafe tiền mặt</th>
          <th class="text-right">Cafe chuyển khoản</th>
          <th class="text-right">Giảm giá</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($revenue_groups as $group): ?>
        <tr class="<?= $group_by_month ? 'month-summary-row' : 'day-summary-row' ?>">
          <td class="fw-600">
            <?php if ($group_by_month): ?>
              <button type="button" class="revenue-period-link month-toggle"
                 data-month="<?= htmlspecialchars($group['period_key']) ?>"
                 aria-expanded="false"
                 aria-controls="month-detail-<?= htmlspecialchars($group['period_key']) ?>"
                 title="Xem doanh thu từng ngày trong tháng <?= date('m/Y', strtotime($group['period_key'] . '-01')) ?>">
                Tháng <?= date('m/Y', strtotime($group['period_key'] . '-01')) ?>
              </button>
            <?php else: ?>
              <button type="button" class="revenue-period-link day-toggle"
                 data-day="<?= htmlspecialchars($group['period_key']) ?>"
                 aria-expanded="false"
                 aria-controls="day-detail-<?= htmlspecialchars($group['period_key']) ?>"
                 title="Xem danh sách hóa đơn ngày <?= date('d/m/Y', strtotime($group['period_key'])) ?>">
                <?= date('d/m/Y', strtotime($group['period_key'])) ?>
              </button>
            <?php endif; ?>
          </td>
          <td class="text-right"><?= number_format($group['total_orders']) ?></td>
          <td class="text-right money fw-600 c-green"><?= number_format($group['revenue']) ?>đ</td>
          <td class="text-right money"><?= number_format($group['cash_total']) ?>đ</td>
          <td class="text-right money"><?= number_format($group['bank_total']) ?>đ</td>
          <td class="text-right money fw-600 c-green"><?= number_format($group['bakery_revenue']) ?>đ</td>
          <td class="text-right money"><?= number_format($group['bakery_cash']) ?>đ</td>
          <td class="text-right money"><?= number_format($group['bakery_bank']) ?>đ</td>
          <td class="text-right money fw-600 c-green"><?= number_format($group['cafe_revenue']) ?>đ</td>
          <td class="text-right money"><?= number_format($group['cafe_cash']) ?>đ</td>
          <td class="text-right money"><?= number_format($group['cafe_bank']) ?>đ</td>
          <td class="text-right money c-red"><?= number_format($group['discount_total']) ?>đ</td>
        </tr>
        <?php if ($group_by_month): ?>
        <tr class="month-detail-row" id="month-detail-<?= htmlspecialchars($group['period_key']) ?>" hidden>
          <td colspan="12"><div class="month-detail-content"></div></td>
        </tr>
        <?php else: ?>
        <tr class="day-detail-row" id="day-detail-<?= htmlspecialchars($group['period_key']) ?>" hidden>
          <td colspan="12"><div class="day-detail-content"></div></td>
        </tr>
        <?php endif; ?>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>

  <!-- Invoice table -->
  <div class="flex-b no-print" style="margin-bottom:10px;">
    <div class="section-title" style="margin-bottom:0;">Danh sách hóa đơn</div>
    <div class="flex gap-8">
      <span style="font-size:12px;color:var(--s500);font-weight:600;">Sắp xếp:</span>
      <select class="form-select" style="width:auto;padding:5px 28px 5px 10px;font-size:12px;"
              onchange="location.href=this.value">
        <?php foreach (['id' => 'Theo ID', 'payment' => 'Theo thanh toán', 'time' => 'Theo thời gian'] as $key => $label): ?>
        <option value="?<?= htmlspecialchars(http_build_query($report_range_query + ['sort' => $key, 'product_sort' => $product_sort])) ?>"<?= $sort === $key ? ' selected' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>

  <div class="tbl-wrap" style="margin-bottom:20px;">
    <table class="tbl" data-pos-cards>
      <thead>
        <tr>
          <th>ID</th>
          <th>Khách</th>
          <th>Nhân viên</th>
          <th>Tổng tiền</th>
          <th>Thanh toán</th>
          <th>Thời gian</th>
          <th class="no-print">Thao tác</th>
        </tr>
      </thead>
      <tbody>
        <?php while ($row = $orders->fetch_assoc()):
            $cname = $row['customer_name'] ? htmlspecialchars($row['customer_name']) : '—';
        ?>
        <tr>
          <td>
            <button type="button" class="revenue-period-link toggle-order" aria-expanded="false" aria-controls="detail-<?= $row['id'] ?>">
              #<?= $row['id'] ?>
            </button>
          </td>
          <td><?= $cname ?></td>
          <td class="fw-600"><?= htmlspecialchars($row['sold_by_name'] ?? '—') ?></td>
          <td class="money fw-600"><?= number_format($row['total_amount']) ?>đ</td>
          <td><?= pmLabel($row['payment_method']) ?></td>
          <td class="text-sm text-muted"><?= date('d/m H:i', strtotime($row['paid_at'])) ?></td>
          <td class="no-print">
            <div class="flex gap-4">
              <a href="receipt.php?id=<?= $row['id'] ?>" target="_blank" class="btn btn-sm btn-secondary" aria-label="In hóa đơn">🖨</a>
              <a href="order_action.php?action=edit&id=<?= $row['id'] ?>" class="btn btn-sm btn-secondary" aria-label="Sửa hóa đơn">✏️</a>
              <?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
              <a href="#" class="btn btn-sm btn-danger" aria-label="Hủy hóa đơn"
                 onclick="if(confirm('Huỷ hóa đơn #<?= $row['id'] ?>?')){
                   const f=document.createElement('form');f.method='post';
                   f.action='order_action.php?action=delete&id=<?= $row['id'] ?>';
                   const c=document.createElement('input');c.type='hidden';
                   c.name='csrf_token';c.value='<?= csrf_token() ?>';
                   f.appendChild(c);document.body.appendChild(f);f.submit();
                 }return false;">🗑</a>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <tr class="detail-row" id="detail-<?= $row['id'] ?>" hidden>
          <td colspan="7">
            <div class="detail-inner">
              <?php
              $stmt2 = $conn->prepare("SELECT oi.*,p.name FROM order_items oi LEFT JOIN products p ON p.id=oi.product_id WHERE oi.order_id=?");
              $stmt2->bind_param("i", $row['id']);
              $stmt2->execute();
              $items = $stmt2->get_result();
              ?>
              <div class="detail-tbl-wrap">
                <table class="detail-tbl">
                  <thead><tr><th scope="col">Tên món</th><th scope="col">SL</th><th scope="col">Đơn giá</th><th scope="col" class="text-right">Thành tiền</th></tr></thead>
                  <tbody>
                    <?php while ($item = $items->fetch_assoc()): ?>
                    <tr>
                      <td>
                        <?= htmlspecialchars($item['name'] ?? 'Món đã xóa') ?>
                        <?php if (!empty($item['note'])): ?>
                          <div class="text-muted text-sm">↳ <?= htmlspecialchars($item['note']) ?></div>
                        <?php endif; ?>
                      </td>
                      <td><?= $item['qty'] ?></td>
                      <td class="money"><?= number_format($item['unit_price']) ?>đ</td>
                      <td class="text-right money fw-600"><?= number_format($item['qty']*$item['unit_price']) ?>đ</td>
                    </tr>
                    <?php endwhile; ?>
                  </tbody>
                </table>
              </div>
              <div class="detail-foot">
                <div>💵 Tiền mặt: <b class="money"><?= number_format($row['cash_amount']) ?>đ</b></div>
                <div>🏦 Chuyển khoản: <b class="money"><?= number_format($row['bank_amount']) ?>đ</b></div>
                <?php if ((float)$row['discount_amount'] > 0): ?>
                <div style="color:var(--err);">🎁 Giảm giá: <b class="money">-<?= number_format($row['discount_amount']) ?>đ<?= $row['discount_type']==='percent' ? ' ('.$row['discount_value'].'%)' : '' ?></b></div>
                <?php endif; ?>
                <div><b>✅ Tổng: <span class="money"><?= number_format($row['total_amount']) ?>đ</span></b></div>
              </div>
            </div>
          </td>
        </tr>
        <?php endwhile; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

  <section id="sold-products" class="card" aria-labelledby="sold-products-title">
    <div class="product-sales-header">
      <h2 id="sold-products-title" class="section-title">Món đã bán trong kỳ</h2>
      <nav class="product-sales-sort no-print" aria-label="Sắp xếp các món đã bán">
        <span class="text-muted text-sm">Sắp xếp theo</span>
        <?php foreach ($product_sort_labels as $key => $label): ?>
        <a class="filter-pill<?= $product_sort === $key ? ' active' : '' ?>"
           href="?<?= htmlspecialchars(http_build_query($report_range_query + ['sort' => $sort, 'product_sort' => $key])) ?>#sold-products"<?= $product_sort === $key ? ' aria-current="true"' : '' ?>><?= $label ?></a>
        <?php endforeach; ?>
      </nav>
    </div>
    <p class="product-sales-note text-muted text-sm">Doanh thu đã trừ giảm giá. Combo Bakery + Cafe có mặt ở cả hai bảng với phần doanh thu tương ứng.</p>
    <div class="product-sales-grid">
      <?php foreach (['bakery' => 'Bakery', 'cafe' => 'Cafe'] as $area => $label): ?>
      <div class="product-sales-area">
        <h3 id="sold-products-<?= $area ?>"><?= $label ?></h3>
        <div class="tbl-wrap">
          <table class="tbl product-sales-table" aria-labelledby="sold-products-<?= $area ?>">
            <thead>
              <tr>
                <th scope="col">Tên món</th>
                <th scope="col" class="product-sales-qty"<?= $product_sort === 'qty' ? ' aria-sort="descending"' : '' ?>>Số lượng</th>
                <th scope="col" class="product-sales-revenue"<?= $product_sort === 'revenue' ? ' aria-sort="descending"' : '' ?>>Doanh thu</th>
              </tr>
            </thead>
            <tbody>
              <?php if (!$product_sales[$area]): ?>
              <tr><td colspan="3" class="day-orders-empty">Chưa có món được bán trong kỳ.</td></tr>
              <?php endif; ?>
              <?php foreach ($product_sales[$area] as $product): ?>
              <tr>
                <td><?= htmlspecialchars($product['name']) ?></td>
                <td class="product-sales-qty fw-600"><?= number_format($product['qty']) ?></td>
                <td class="product-sales-revenue money"><?= number_format($product['revenue']) ?>đ</td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </section>

</div>

<script>
document.querySelectorAll('.toggle-order').forEach(btn => {
  btn.addEventListener('click', () => {
    const row = document.getElementById(btn.getAttribute('aria-controls'));
    row.hidden = !row.hidden;
    btn.setAttribute('aria-expanded', String(!row.hidden));
  });
});

async function toggleRevenueDetail(btn, type) {
  const value = type === 'month' ? btn.dataset.month : btn.dataset.day;
  const row = document.getElementById(type + '-detail-' + value);
  const content = row.querySelector('.' + type + '-detail-content');
  row.hidden = !row.hidden;
  btn.setAttribute('aria-expanded', String(!row.hidden));
  if (row.hidden || row.dataset.loaded === 'true' || row.dataset.loading === 'true') return;
  row.dataset.loading = 'true';

  const loadingText = type === 'month'
    ? 'Đang tải doanh thu từng ngày...'
    : 'Đang tải danh sách hóa đơn...';
  content.innerHTML = '<div class="day-orders-empty">' + loadingText + '</div>';

  try {
    const parameter = type === 'month' ? 'ajax_month' : 'ajax_day';
    const response = await fetch('report.php?' + parameter + '=' + encodeURIComponent(value), {
      headers: {'X-Requested-With': 'XMLHttpRequest'}
    });
    if (!response.ok) throw new Error('HTTP ' + response.status);
    content.innerHTML = await response.text();
    row.dataset.loaded = 'true';
  } catch (error) {
    content.innerHTML = '<div class="day-orders-error">Không thể tải dữ liệu. Vui lòng thử lại.</div>';
  } finally {
    delete row.dataset.loading;
  }
}

document.addEventListener('click', event => {
  const dayBtn = event.target.closest('.day-toggle');
  if (dayBtn) {
    toggleRevenueDetail(dayBtn, 'day');
    return;
  }

  const monthBtn = event.target.closest('.month-toggle');
  if (monthBtn) toggleRevenueDetail(monthBtn, 'month');
});
</script>
</body>
</html>
