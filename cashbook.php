<?php
include 'auth.php';
include 'config.php';
requireRole(['admin', 'staff', 'user']);
requireCsrfForFormPost();
require_once __DIR__ . '/revenue_split_helpers.php';
require_once __DIR__ . '/cafe_ingredient_catalog.php';

$rawIngredients = cafeRawIngredients($conn);

$today = $_GET['date'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $today)) $today = date('Y-m-d');

/* ── BUG FIX: use prepared statements throughout ── */
function cbQuery($conn, $sql, $types, ...$params) {
    $stmt = $conn->prepare($sql);
    if ($params) $stmt->bind_param($types, ...$params);
    $stmt->execute();
    return $stmt->get_result();
}

$closedShift = cbQuery($conn, "SELECT opening_cash FROM cashbook_history WHERE report_date=? LIMIT 1", 's', $today)->fetch_assoc();
$closed = $closedShift !== null;
$reopened = !$closed && shiftIsReopened($conn, $today);

/* ── POST handlers ── */
if (isset($_POST['delete_expense']) && !$closed) {
    $id = (int)$_POST['delete_expense'];
    $stmt = $conn->prepare("DELETE FROM cash_expenses WHERE id=?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    header("Location: cashbook.php?date=$today"); exit;
}

if (isset($_POST['delete_deposit']) && !$closed) {
    $id = (int)$_POST['delete_deposit'];
    $stmt = $conn->prepare("DELETE FROM cash_deposit WHERE id=?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    header("Location: cashbook.php?date=$today"); exit;
}

$amount = null;
$amountError = '';
if (!$closed && (isset($_POST['add_expense']) || isset($_POST['add_deposit']))) {
    $rawAmount = is_string($_POST['amount'] ?? null) ? trim($_POST['amount']) : '';
    if (preg_match('/^(?:[0-9]+|[0-9]{1,3}([.,])[0-9]{3}(?:\1[0-9]{3})*)$/D', $rawAmount)) {
        $amount = (float)str_replace(['.', ','], '', $rawAmount);
    } else {
        $amountError = 'Nhập số tiền bằng đồng, ví dụ 150000 hoặc 150.000.';
    }
}

if (isset($_POST['add_expense']) && $amount !== null) {
    try {
        $ingredient = cafeRawIngredientSelection($_POST, $rawIngredients);
        $note = is_string($_POST['note'] ?? null) ? trim($_POST['note']) : '';
        if ($ingredient) {
            if ($amount <= 0) {
                throw new InvalidArgumentException('Số tiền mua nguyên liệu phải lớn hơn 0.');
            }
            $note = $note === '' ? $ingredient['name'] : $note;
            $stmt = $conn->prepare(
                'INSERT INTO cash_expenses(expense_date,amount,note,raw_ingredient_id,ingredient_quantity,ingredient_unit) VALUES(?,?,?,?,?,?)'
            );
            $stmt->bind_param('sdsiss', $today, $amount, $note, $ingredient['id'], $ingredient['quantity'], $ingredient['unit']);
        } else {
            $stmt = $conn->prepare('INSERT INTO cash_expenses(expense_date,amount,note) VALUES(?,?,?)');
            $stmt->bind_param('sds', $today, $amount, $note);
        }
        $stmt->execute();
    } catch (InvalidArgumentException $exception) {
        $amountError = $exception->getMessage();
    }
}

if (isset($_POST['add_deposit']) && $amount !== null) {
    $note   = trim($_POST['note']);
    $stmt = $conn->prepare("INSERT INTO cash_deposit(deposit_date,amount,note) VALUES(?,?,?)");
    $stmt->bind_param("sds", $today, $amount, $note);
    $stmt->execute();
}

if (isset($_POST['reopen_day'])) {
    requireRole('admin');
    if (!$closed) {
        header("Location: cashbook.php?date=$today"); exit;
    }
    shiftEnsureReopenStorage($conn);
    $reopenedByUserId = (int)($_SESSION['user_id'] ?? 0);
    $reopenedByUserId = $reopenedByUserId > 0 ? $reopenedByUserId : null;

    $conn->begin_transaction();
    try {
        markShiftReopened($conn, $today, $reopenedByUserId);
        $stmt = $conn->prepare("DELETE FROM cashbook_history WHERE report_date=?");
        $stmt->bind_param("s", $today);
        $stmt->execute();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    header("Location: cashbook.php?date=$today"); exit;
}

if (isset($_POST['close_day']) && !$closed) {
    closeShiftSnapshot($conn, $today);
    header("Location: cashbook.php?date=$today"); exit;
}

/* ── Fetch data ── */
$recordedOpeningCash = $closed ? (float)$closedShift['opening_cash'] : shiftOpeningCash($conn, $today);
$openingCash = $recordedOpeningCash ?? 0.0;

$nextDay = date('Y-m-d', strtotime($today . ' +1 day'));
$cashRevenue = (float)(cbQuery(
    $conn,
    "SELECT IFNULL(SUM(cash_amount),0) s FROM orders WHERE status='paid' AND paid_at>=? AND paid_at<?",
    'ss',
    $today,
    $nextDay
)->fetch_assoc()['s']);
$transferRevenue = (float)(cbQuery(
    $conn,
    "SELECT IFNULL(SUM(bank_amount),0) s FROM orders WHERE status='paid' AND paid_at>=? AND paid_at<?",
    'ss',
    $today,
    $nextDay
)->fetch_assoc()['s']);
$expenses        = (float)(cbQuery($conn, "SELECT IFNULL(SUM(amount),0) s FROM cash_expenses WHERE expense_date=?", "s", $today)->fetch_assoc()['s']);
$deposits        = (float)(cbQuery($conn, "SELECT IFNULL(SUM(amount),0) s FROM cash_deposit WHERE deposit_date=?", "s", $today)->fetch_assoc()['s']);
$totalRevenue    = $cashRevenue + $transferRevenue;
$closingCash     = $openingCash + $cashRevenue - $expenses - $deposits;

/* Phân tách doanh thu Bakery/Cafe giống Dashboard để nhân viên đối soát ca. */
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

$shiftOrderSummary = cbQuery(
    $conn,
    "SELECT COUNT(*) total_orders FROM orders WHERE status='paid' AND paid_at>=? AND paid_at<?",
    'ss',
    $today,
    $nextDay
)->fetch_assoc();
$totalOrders = (int)($shiftOrderSummary['total_orders'] ?? 0);
$averageOrder = $totalOrders > 0 ? $totalRevenue / $totalOrders : 0;

$bakerySummary = cbQuery(
    $conn,
    "SELECT IFNULL(SUM($bakeryRevenueSql),0) revenue,
            IFNULL(SUM($bakeryCashSql),0) cash,
            IFNULL(SUM($bakeryBankSql),0) bank
     FROM orders o $bakeryOrderJoin
     WHERE o.status='paid' AND o.paid_at>=? AND o.paid_at<?",
    'ss',
    $today,
    $nextDay
)->fetch_assoc();
$bakeryRevenue = (float)($bakerySummary['revenue'] ?? 0);
$bakeryCash = (float)($bakerySummary['cash'] ?? 0);
$bakeryTransfer = (float)($bakerySummary['bank'] ?? 0);
$cafeRevenue = $totalRevenue - $bakeryRevenue;
$cafeCash = $cashRevenue - $bakeryCash;
$cafeTransfer = $transferRevenue - $bakeryTransfer;

$listExpense = cbQuery($conn, "SELECT * FROM cash_expenses WHERE expense_date=? ORDER BY id DESC", "s", $today);
$listDeposit = cbQuery($conn, "SELECT * FROM cash_deposit WHERE deposit_date=? ORDER BY id DESC", "s", $today);

/* ── Date nav ── */
$prevDay = date('Y-m-d', strtotime($today . ' -1 day'));
$nextDay = date('Y-m-d', strtotime($today . ' +1 day'));
$isToday = $today === date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" type="image/svg+xml" href="favicon.svg">
<title>Chốt ca — GHÉ Coffee</title>
<style>
.cb-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:14px; }
.cb-summary { display:grid; grid-template-columns:repeat(auto-fill,minmax(160px,1fr)); gap:10px; margin-bottom:14px; }
.sum-item { background:var(--white); border-radius:var(--r-md); padding:14px; border:1px solid var(--s200); }
.sum-label { font-size:12px; font-weight:650; color:var(--s500); }
.sum-val { font-size:18px; font-weight:700; margin-top:4px; overflow-wrap:anywhere; }
.cb-section-title {
  margin:20px 0 11px;color:var(--s900);font-size:16px;font-weight:700;
}
.locked-banner {
  display:flex;align-items:center;gap:10px;
  background:var(--ok-lt);color:var(--ok);
  border:1px solid var(--ok-bd);
  border-radius:var(--r-sm);padding:10px 14px;
  font-size:13px;font-weight:600;margin-bottom:14px;
}
.inline-form { display:flex; gap:8px; align-items:flex-end; flex-wrap:wrap; margin-top:12px; }
.inline-form .form-input { width:auto; }
.money-input { text-align:right; font-weight:600; }
.list-item {
  display:flex;align-items:center;justify-content:space-between;
  padding:9px 0;border-bottom:1px solid var(--s100);
  font-size:13px;gap:10px;
}
.list-item:last-child { border-bottom:none; }
.li-amt { font-weight:700;color:var(--s900);white-space:nowrap; }
.li-note { color:var(--s500);flex:1;min-width:0;overflow-wrap:anywhere; }
.cb-actions { display:flex; flex-wrap:wrap; gap:8px; }
.date-nav { display:flex;align-items:center;gap:8px; }
.date-nav form { margin:0; min-width:0; }
.date-nav a {
  padding:5px 10px;border-radius:var(--r-sm);background:var(--white);
  border:1px solid var(--s200);color:var(--s700);font-size:12px;
  font-weight:600;transition:var(--tr);
}
.date-nav a:hover { background:var(--s100); }
.cb-transaction-form { display:grid; grid-template-columns:minmax(95px,130px) minmax(100px,1fr) auto; }
.cb-transaction-form .form-input { width:100%; }
@media screen and (max-width:900px) {
  .date-nav a { display:inline-flex;align-items:center;min-height:44px; }
}
@media screen and (max-width:680px) {
  .cb-grid { grid-template-columns:minmax(0,1fr); }
  .cb-summary { grid-template-columns:repeat(2,minmax(0,1fr)); gap:8px; }
  .sum-item { padding:10px; }
  .cb-transaction-form { grid-template-columns:minmax(88px,1fr) minmax(0,1.5fr); }
  .cb-transaction-form .btn { grid-column:1/-1; }
  .date-nav { flex-wrap:wrap; }
  .date-nav a { padding-inline:8px; }
}
</style>
</head>
<body>
<?php include 'menu.php'; ?>
<div class="page-content">
  <?php if ($amountError !== ''): ?>
  <div class="alert alert-err" role="alert"><?= htmlspecialchars($amountError) ?></div>
  <?php endif; ?>

  <!-- Header -->
  <div class="page-hdr">
    <div class="page-hdr-left">
      <h1>
        Chốt ca — <?= date('d/m/Y', strtotime($today)) ?>
        <?php if ($closed): ?>
        <span class="badge badge-green" style="font-size:12px;vertical-align:middle;">✅ Đã chốt</span>
        <?php endif; ?>
      </h1>
    </div>
    <div class="cb-actions">
      <div class="date-nav" role="group" aria-label="Chọn ngày chốt ca">
        <a href="?date=<?= $prevDay ?>">‹ Hôm trước</a>
        <form method="get">
          <input type="date" name="date" class="form-input" aria-label="Ngày chốt ca"
                 value="<?= $today ?>" onchange="this.form.submit()">
        </form>
        <?php if (!$isToday): ?>
        <a href="?date=<?= $nextDay ?>">Hôm sau ›</a>
        <?php endif; ?>
      </div>
      <a href="cashbook_history.php?month=<?= substr($today, 0, 7) ?>" class="btn btn-secondary btn-sm">📚 Lịch sử</a>
    </div>
  </div>

  <?php if ($closed): ?>
  <div class="locked-banner">🔒 Ca này đã được chốt. Dữ liệu chỉ đọc.</div>
  <?php elseif ($reopened): ?>
  <div class="alert alert-warn" style="margin-bottom:14px;">
    🔓 Admin đã mở lại ca. Ca sẽ giữ trạng thái mở cho đến khi nhân viên bấm <b>Chốt ca ngày này</b>.
  </div>
  <?php elseif ($isToday): ?>
  <div class="alert alert-warn" style="margin-bottom:14px;">
    ⏰ Nếu nhân viên chưa chốt, hệ thống sẽ tự động chốt ca lúc <?= htmlspecialchars(shiftAutoCloseTime()) ?>.
  </div>
  <?php endif; ?>

  <!-- Closing reconciliation -->
  <div class="cb-section-title">Đối soát cuối ca</div>
  <div class="cb-summary">
    <div class="sum-item">
      <div class="sum-label">Tiền mặt đầu ca</div>
      <div class="sum-val money"><?= number_format($openingCash) ?>đ</div>
    </div>
    <div class="sum-item">
      <div class="sum-label">Chi tiền</div>
      <div class="sum-val c-red money"><?= number_format($expenses) ?>đ</div>
    </div>
    <div class="sum-item">
      <div class="sum-label">Nộp doanh thu</div>
      <div class="sum-val c-orange money"><?= number_format($deposits) ?>đ</div>
    </div>
    <div class="sum-item" style="background:var(--p-lt);border-color:var(--p-bd);">
      <div class="sum-label" style="color:var(--p);">Tiền mặt cuối ca</div>
      <div class="sum-val c-blue money"><?= number_format($closingCash) ?>đ</div>
    </div>
  </div>

  <!-- Revenue details -->
  <div class="cb-section-title">Tổng doanh thu trong ca</div>
  <div class="cb-summary">
    <div class="sum-item">
      <div class="sum-label">Tổng doanh thu</div>
      <div class="sum-val c-green money"><?= number_format($totalRevenue) ?>đ</div>
    </div>
    <div class="sum-item">
      <div class="sum-label">Tiền mặt</div>
      <div class="sum-val c-orange money"><?= number_format($cashRevenue) ?>đ</div>
    </div>
    <div class="sum-item">
      <div class="sum-label">Chuyển khoản</div>
      <div class="sum-val c-purple money"><?= number_format($transferRevenue) ?>đ</div>
    </div>
    <div class="sum-item">
      <div class="sum-label">Số hóa đơn</div>
      <div class="sum-val c-blue"><?= number_format($totalOrders) ?></div>
    </div>
    <div class="sum-item">
      <div class="sum-label">Trung bình / đơn</div>
      <div class="sum-val c-blue money"><?= number_format($averageOrder) ?>đ</div>
    </div>
  </div>

  <div class="cb-section-title">Bakery — trong ca</div>
  <div class="cb-summary">
    <div class="sum-item">
      <div class="sum-label">Doanh thu Bakery</div>
      <div class="sum-val c-green money"><?= number_format($bakeryRevenue) ?>đ</div>
    </div>
    <div class="sum-item">
      <div class="sum-label">Tiền mặt Bakery</div>
      <div class="sum-val c-orange money"><?= number_format($bakeryCash) ?>đ</div>
    </div>
    <div class="sum-item">
      <div class="sum-label">Chuyển khoản Bakery</div>
      <div class="sum-val c-purple money"><?= number_format($bakeryTransfer) ?>đ</div>
    </div>
  </div>

  <div class="cb-section-title">Cafe — trong ca</div>
  <div class="cb-summary">
    <div class="sum-item">
      <div class="sum-label">Doanh thu Cafe</div>
      <div class="sum-val c-green money"><?= number_format($cafeRevenue) ?>đ</div>
    </div>
    <div class="sum-item">
      <div class="sum-label">Tiền mặt Cafe</div>
      <div class="sum-val c-orange money"><?= number_format($cafeCash) ?>đ</div>
    </div>
    <div class="sum-item">
      <div class="sum-label">Chuyển khoản Cafe</div>
      <div class="sum-val c-purple money"><?= number_format($cafeTransfer) ?>đ</div>
    </div>
  </div>

  <div class="cb-grid">

    <!-- Opening cash -->
    <div class="card">
      <div class="section-title">💵 Tiền mặt đầu ca</div>
      <div class="fw-700 money" style="font-size:18px;"><?= number_format($openingCash) ?>đ</div>
      <?php if (!$closed): ?>
      <p class="text-muted text-sm mt-4"><?= $recordedOpeningCash === null ? 'Chưa có bản chốt ca ngày' : 'Lấy từ tiền mặt cuối ca ngày' ?> <?= date('d/m/Y', strtotime($prevDay)) ?>.</p>
      <?php endif; ?>
    </div>

    <!-- Actions -->
    <div class="card" style="display:flex;flex-direction:column;justify-content:center;align-items:center;gap:10px;">
      <?php if (!$closed): ?>
      <form method="post" onsubmit="return confirm('Chốt ca ngày <?= date('d/m/Y', strtotime($today)) ?>?')">
        <button type="submit" name="close_day" class="btn btn-success btn-lg">
          📒 Chốt ca ngày này
        </button>
      </form>
      <p class="text-muted text-sm">TM cuối ca sẽ được ghi lại</p>
      <?php elseif (($_SESSION['role'] ?? '') === 'admin'): ?>
      <form method="post" onsubmit="return confirm('Mở lại để chỉnh sửa?')">
        <button type="submit" name="reopen_day" class="btn btn-danger btn-lg">🔓 Mở lại ca</button>
      </form>
      <p class="text-muted text-sm">Ca sẽ mở đến khi nhân viên chốt lại</p>
      <?php else: ?>
      <span class="badge badge-green">✅ Ca đã hoàn tất</span>
      <?php endif; ?>
    </div>
  </div>

  <!-- Expenses & Deposits -->
  <div class="cb-grid">

    <!-- Expenses -->
    <div class="card">
      <div class="section-title">💸 Chi tiền</div>
      <?php if ($listExpense->num_rows > 0): ?>
      <?php while ($e = $listExpense->fetch_assoc()): ?>
      <?php $material = $rawIngredients[$e['raw_ingredient_id'] ?? 0] ?? null; ?>
      <div class="list-item">
        <span class="li-amt money"><?= number_format($e['amount']) ?>đ</span>
        <span class="li-note"><?= htmlspecialchars($e['note']) ?></span>
        <?php if ($material): ?>
        <span class="text-muted text-sm"><?= htmlspecialchars($material['name']) ?> · <?= htmlspecialchars(rtrim(rtrim($e['ingredient_quantity'], '0'), '.')) ?> <?= htmlspecialchars($e['ingredient_unit']) ?></span>
        <?php endif; ?>
        <?php if (!$closed): ?>
        <form method="post" onsubmit="return confirm('Xóa khoản này?')" style="margin:0;">
          <input type="hidden" name="delete_expense" value="<?= $e['id'] ?>">
          <button type="submit" class="btn btn-sm btn-danger">🗑</button>
        </form>
        <?php else: ?>
        <span class="badge badge-gray">🔒</span>
        <?php endif; ?>
      </div>
      <?php endwhile; ?>
      <?php else: ?>
      <div class="text-muted text-sm" style="padding:8px 0;">Chưa có khoản chi</div>
      <?php endif; ?>

      <?php if (!$closed): ?>
      <form method="post" class="inline-form cb-transaction-form" style="border-top:1px solid var(--s100);margin-top:10px;padding-top:10px;">
        <?php if ($rawIngredients !== null): ?>
        <div>
          <select class="form-select" name="raw_ingredient_id" aria-label="Nguyên liệu thô của khoản chi"><?= cafeRawIngredientOptionTags($rawIngredients, is_string($_POST['raw_ingredient_id'] ?? null) && $amountError !== '' ? $_POST['raw_ingredient_id'] : '') ?></select>
        </div>
        <div>
          <input type="text" name="ingredient_quantity" class="form-input" inputmode="decimal" maxlength="16" aria-label="Số lượng mua" placeholder="Số lượng mua">
        </div>
        <div>
          <input type="text" name="ingredient_unit" class="form-input" maxlength="30" aria-label="Đơn vị mua" placeholder="Đơn vị (theo danh mục)">
        </div>
        <?php endif; ?>
        <div>
          <input type="text" name="amount" class="form-input money-input" inputmode="numeric" data-money-input aria-label="Số tiền chi" placeholder="Số tiền" required>
        </div>
        <div>
          <input type="text" name="note" class="form-input" aria-label="Nội dung chi" placeholder="Nội dung chi">
        </div>
        <button type="submit" name="add_expense" class="btn btn-primary">+ Thêm</button>
      </form>
      <?php else: ?>
      <div class="alert alert-warn mt-8">🔒 Ca đã chốt, không thể thêm</div>
      <?php endif; ?>
    </div>

    <!-- Deposits -->
    <div class="card">
      <div class="section-title">🏦 Nộp doanh thu</div>
      <?php if ($listDeposit->num_rows > 0): ?>
      <?php while ($d = $listDeposit->fetch_assoc()): ?>
      <div class="list-item">
        <span class="li-amt money"><?= number_format($d['amount']) ?>đ</span>
        <span class="li-note"><?= htmlspecialchars($d['note']) ?></span>
        <?php if (!$closed): ?>
        <form method="post" onsubmit="return confirm('Xóa khoản này?')" style="margin:0;">
          <input type="hidden" name="delete_deposit" value="<?= $d['id'] ?>">
          <button type="submit" class="btn btn-sm btn-danger">🗑</button>
        </form>
        <?php else: ?>
        <span class="badge badge-gray">🔒</span>
        <?php endif; ?>
      </div>
      <?php endwhile; ?>
      <?php else: ?>
      <div class="text-muted text-sm" style="padding:8px 0;">Chưa có khoản nộp</div>
      <?php endif; ?>

      <?php if (!$closed): ?>
      <form method="post" class="inline-form cb-transaction-form" style="border-top:1px solid var(--s100);margin-top:10px;padding-top:10px;">
        <div>
          <input type="text" name="amount" class="form-input money-input" inputmode="numeric" data-money-input aria-label="Số tiền nộp" placeholder="Số tiền" required>
        </div>
        <div>
          <input type="text" name="note" class="form-input" aria-label="Nội dung nộp" placeholder="Nội dung nộp">
        </div>
        <button type="submit" name="add_deposit" class="btn btn-primary">+ Thêm</button>
      </form>
      <?php else: ?>
      <div class="alert alert-warn mt-8">🔒 Ca đã chốt, không thể thêm</div>
      <?php endif; ?>
    </div>

  </div>
</div>

</body>
</html>
