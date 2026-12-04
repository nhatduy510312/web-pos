<?php
include 'auth.php';
include 'config.php';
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

$today = $conn->query("
    SELECT COUNT(*) total_orders, IFNULL(SUM(total_amount),0) revenue
    FROM orders
    WHERE status='paid' AND paid_at>=CURDATE() AND paid_at<CURDATE()+INTERVAL 1 DAY
")->fetch_assoc();

$month = $conn->query("
    SELECT COUNT(*) total_orders, IFNULL(SUM(total_amount),0) revenue
    FROM orders WHERE status='paid'
    AND paid_at>=DATE_FORMAT(CURDATE(), '%Y-%m-01')
    AND paid_at<DATE_FORMAT(CURDATE()+INTERVAL 1 MONTH, '%Y-%m-01')
")->fetch_assoc();

$cash_today = $conn->query("
    SELECT IFNULL(SUM(cash_amount),0) t FROM orders
    WHERE status='paid' AND paid_at>=CURDATE() AND paid_at<CURDATE()+INTERVAL 1 DAY
")->fetch_assoc();

$bank_today = $conn->query("
    SELECT IFNULL(SUM(bank_amount),0) t FROM orders
    WHERE status='paid' AND paid_at>=CURDATE() AND paid_at<CURDATE()+INTERVAL 1 DAY
")->fetch_assoc();

$bakery_today = $conn->query("SELECT
    IFNULL(SUM($bakeryRevenueSql),0) revenue,
    IFNULL(SUM($bakeryCashSql),0) cash,
    IFNULL(SUM($bakeryBankSql),0) bank
    FROM orders o $bakeryOrderJoin
    WHERE o.status='paid' AND o.paid_at>=CURDATE() AND o.paid_at<CURDATE()+INTERVAL 1 DAY
")->fetch_assoc();

$bakery_month = $conn->query("SELECT IFNULL(SUM($bakeryRevenueSql),0) revenue
    FROM orders o $bakeryOrderJoin
    WHERE o.status='paid'
    AND o.paid_at>=DATE_FORMAT(CURDATE(), '%Y-%m-01')
    AND o.paid_at<DATE_FORMAT(CURDATE()+INTERVAL 1 MONTH, '%Y-%m-01')
")->fetch_assoc();

$cafe_today = [
    'revenue' => (float)$today['revenue'] - (float)$bakery_today['revenue'],
    'cash' => (float)$cash_today['t'] - (float)$bakery_today['cash'],
    'bank' => (float)$bank_today['t'] - (float)$bakery_today['bank'],
];
$cafe_month = (float)$month['revenue'] - (float)$bakery_month['revenue'];

$top_qty = $conn->query("
    SELECT p.name, SUM(oi.qty) qty
    FROM order_items oi
    JOIN products p ON oi.product_id=p.id
    JOIN orders o ON o.id=oi.order_id
    WHERE o.status='paid'
    GROUP BY p.id,p.name ORDER BY qty DESC LIMIT 10
");

$top_rev = $conn->query("
    SELECT p.name, SUM(oi.qty*oi.unit_price) revenue
    FROM order_items oi
    JOIN products p ON oi.product_id=p.id
    JOIN orders o ON o.id=oi.order_id
    WHERE o.status='paid'
    GROUP BY p.id,p.name ORDER BY revenue DESC LIMIT 10
");

$avg_today = $today['total_orders'] > 0 ? $today['revenue'] / $today['total_orders'] : 0;
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" type="image/svg+xml" href="favicon.svg">
<title>Dashboard — GHÉ Coffee</title>
<style>
.dashboard-section { margin-bottom: 24px; }
.dashboard-section h2 { margin-bottom: 12px; }
.dashboard-overview { display:grid; grid-template-columns:minmax(0,1.45fr) minmax(0,1fr); gap:12px; }
.dashboard-overview .card.dashboard-hero {
  display:grid;
  grid-template-columns:minmax(0,1.5fr) minmax(0,1fr);
  align-items:center;
  gap:22px;
  min-height:144px;
  padding:22px 24px;
  background:var(--pos-ink);
  color:var(--pos-on-ink);
  border-color:var(--pos-ink-line);
}
.dashboard-hero .stat-label, .dashboard-hero .stat-sub { color:var(--pos-ink-muted); }
.dashboard-overview .dashboard-hero .stat-value { --pos-money-base-size:clamp(30px,3.4vw,45px); font-weight:650; }
.dashboard-hero .dashboard-average { padding-left:22px; border-left:1px solid var(--pos-ink-line); }
.dashboard-overview .dashboard-average .stat-value { --pos-money-base-size:26px; color:var(--pos-accent); }
.dashboard-payments { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px; }
.dashboard-payments .stat-card { display:flex; flex-direction:column; justify-content:center; }
.dashboard-channels { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px; }
.dashboard-channels > .card.dashboard-channel { margin:0; }
.dashboard-channel h3 { font:400 22px/1.2 var(--pos-heading); margin-bottom:15px; }
.dashboard-channel-values { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; }
.dashboard-channel-values .stat-value { --pos-money-base-size:23px; }
.dashboard-channel-values > :not(:first-child) { border-left:1px solid var(--s200); padding-left:12px; }
.dashboard-section .dashboard-month { grid-template-columns:repeat(4,minmax(0,1fr)); }
.rank-item { display:flex; align-items:center; gap:12px; padding:10px 0; border-bottom:1px solid var(--s100); font-size:13px; }
.rank-item:last-child { border-bottom:none; }
.rank-num {
  width:25px; height:25px; border-radius:7px;
  background:var(--s100); color:var(--s500);
  display:grid; place-items:center;
  font-size:11px; font-weight:700; flex-shrink:0;
}
.rank-num.top { background:var(--p-lt); color:var(--p); }
.rank-name { flex:1; min-width:0; overflow-wrap:anywhere; color:var(--s900); }
.rank-val { font-weight:700; color:var(--s900); font-size:13px; white-space:nowrap; }
@media screen and (max-width:940px) {
  .dashboard-overview { grid-template-columns:minmax(0,1fr); }
}
@media screen and (max-width:700px) {
  .dashboard-channels { grid-template-columns:minmax(0,1fr); }
}
@media screen and (max-width:640px) {
  .dashboard-section { margin-bottom:20px; }
  .dashboard-overview .card.dashboard-hero { min-height:116px; gap:12px; padding:16px; }
  .dashboard-overview .dashboard-hero .stat-value { --pos-money-base-size:clamp(24px,7vw,32px); }
  .dashboard-hero .dashboard-average { padding-left:12px; }
  .dashboard-overview .dashboard-hero .dashboard-average .stat-value,
  .dashboard-channel .dashboard-channel-values .stat-value { --pos-money-base-size:17px; }
  .dashboard-channel h3 { font-size:20px; }
  .dashboard-channel-values { gap:8px; }
  .dashboard-channel-values > :not(:first-child) { padding-left:8px; }
  .dashboard-channel .stat-label { font-size:12px; }
  .dashboard-section .dashboard-month { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
</style>
</head>
<body>
<?php include 'menu.php'; ?>

<main class="page-content">
  <header class="page-hdr">
    <div class="page-hdr-left">
      <h1>Dashboard</h1>
      <p>Hoạt động của quán ngày <?= date('d/m/Y') ?></p>
    </div>
    <a href="report.php" class="btn btn-secondary">Báo cáo doanh thu <span aria-hidden="true">→</span></a>
  </header>

  <section class="dashboard-section" aria-labelledby="dashboard-today">
    <h2 id="dashboard-today" class="section-title">Hôm nay</h2>
    <div class="dashboard-overview">
      <div class="card dashboard-hero">
        <div>
          <div class="stat-label">Doanh thu hôm nay</div>
          <div class="stat-value money"><?= number_format($today['revenue']) ?>đ</div>
          <div class="stat-sub"><?= number_format($today['total_orders']) ?> hóa đơn</div>
        </div>
        <div class="dashboard-average">
          <div class="stat-label">Trung bình mỗi đơn</div>
          <div class="stat-value money"><?= number_format($avg_today) ?>đ</div>
        </div>
      </div>
      <div class="dashboard-payments">
        <div class="stat-card">
          <div class="stat-label">Tiền mặt</div>
          <div class="stat-value money"><?= number_format($cash_today['t']) ?>đ</div>
        </div>
        <div class="stat-card">
          <div class="stat-label">Chuyển khoản</div>
          <div class="stat-value money"><?= number_format($bank_today['t']) ?>đ</div>
        </div>
      </div>
    </div>
  </section>

  <section class="dashboard-section" aria-labelledby="dashboard-channels">
    <h2 id="dashboard-channels" class="section-title">Doanh thu theo khu vực hôm nay</h2>
    <div class="dashboard-channels">
      <?php foreach (['Bakery' => $bakery_today, 'Cafe' => $cafe_today] as $area => $figures): ?>
        <div class="card dashboard-channel">
          <h3><?= $area ?></h3>
          <div class="dashboard-channel-values">
            <div>
              <div class="stat-label">Doanh thu</div>
              <div class="stat-value c-green money"><?= number_format($figures['revenue']) ?>đ</div>
            </div>
            <div>
              <div class="stat-label">Tiền mặt</div>
              <div class="stat-value money"><?= number_format($figures['cash']) ?>đ</div>
            </div>
            <div>
              <div class="stat-label">Chuyển khoản</div>
              <div class="stat-value money"><?= number_format($figures['bank']) ?>đ</div>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="dashboard-section" aria-labelledby="dashboard-month">
    <h2 id="dashboard-month" class="section-title">Tháng <?= date('m/Y') ?></h2>
    <div class="stats-grid dashboard-month">
      <div class="stat-card">
        <div class="stat-label">Doanh thu tháng</div>
        <div class="stat-value c-green money"><?= number_format($month['revenue']) ?>đ</div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Số hóa đơn</div>
        <div class="stat-value"><?= number_format($month['total_orders']) ?></div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Doanh thu Bakery</div>
        <div class="stat-value money"><?= number_format($bakery_month['revenue']) ?>đ</div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Doanh thu Cafe</div>
        <div class="stat-value money"><?= number_format($cafe_month) ?>đ</div>
      </div>
    </div>
  </section>

  <div class="grid g2">
    <section class="card">
      <h2 class="section-title">10 món bán chạy nhất</h2>
      <?php $r = 1; while ($row = $top_qty->fetch_assoc()): ?>
        <div class="rank-item">
          <div class="rank-num <?= $r <= 3 ? 'top' : '' ?>"><?= $r++ ?></div>
          <span class="rank-name"><?= htmlspecialchars($row['name']) ?></span>
          <span class="rank-val"><?= number_format($row['qty']) ?></span>
        </div>
      <?php endwhile; ?>
    </section>
    <section class="card">
      <h2 class="section-title">10 món có doanh thu cao nhất</h2>
      <?php $r = 1; while ($row = $top_rev->fetch_assoc()): ?>
        <div class="rank-item">
          <div class="rank-num <?= $r <= 3 ? 'top' : '' ?>"><?= $r++ ?></div>
          <span class="rank-name"><?= htmlspecialchars($row['name']) ?></span>
          <span class="rank-val money"><?= number_format($row['revenue']) ?>đ</span>
        </div>
      <?php endwhile; ?>
    </section>
  </div>
</main>
</body>
</html>
