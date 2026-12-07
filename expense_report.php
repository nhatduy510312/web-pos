<?php
// Use admin-auth directly so opening this report does not auto-close shifts.
require __DIR__ . '/site/admin-auth.php';
require_once __DIR__ . '/site/expense-report.php';
require_once __DIR__ . '/cafe_ingredient_catalog.php';
date_default_timezone_set(getenv('POS_TIMEZONE') ?: 'Asia/Ho_Chi_Minh');
$rawIngredients = cafeRawIngredients($websiteDb);

function er_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function er_date(string $date): string
{
    return (new DateTimeImmutable($date))->format('d/m/Y');
}

$error = '';
$onlineError = '';
$report = null;
$today = date('Y-m-d');
try {
    $selectedMonth = expenseReportMonth($_GET['month'] ?? substr($today, 0, 7));
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    $error = $exception->getMessage();
    $selectedMonth = expenseReportMonth(substr($today, 0, 7));
}
$month = $selectedMonth->format('Y-m');
$ingredientQuery = is_string($_GET['ingredient_search'] ?? null)
    ? trim(mb_substr($_GET['ingredient_search'], 0, 150, 'UTF-8'))
    : '';
$ingredientPageSize = 25;
$ingredientPage = filter_input(INPUT_GET, 'ingredient_page', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, $ingredientPageSize)],
]) ?: 1;
$ingredientHistory = null;
$ingredientSearchError = '';
$ingredientSources = ['outsource' => 'Mua hàng outsource', 'counter' => 'Chi tại quầy', 'online' => 'Đặt online'];
$ingredientHistoryUrl = 'expense_report.php?' . http_build_query([
    'month' => $month,
    'ingredient_search' => $ingredientQuery,
]);

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$onlineForm = [
    'id' => 0,
    'revision' => 1,
    'request_key' => bin2hex(random_bytes(16)),
    'paid_date' => substr($today, 0, 7) === $month ? $today : '',
    'item_name' => '',
    'raw_ingredient_id' => '',
    'ingredient_quantity' => '',
    'ingredient_unit' => '',
    'amount' => '',
];
if ($isPost && $error === '') {
    csrf_require(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '');
    $action = $_POST['action'] ?? null;
    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $revision = filter_input(INPUT_POST, 'revision', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $returnMonth = $month;

    try {
        if ($action === 'save_online') {
            foreach (['paid_date', 'item_name', 'amount', 'request_key', 'raw_ingredient_id', 'ingredient_quantity', 'ingredient_unit'] as $field) {
                $onlineForm[$field] = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
            }
            if ($id === false || $id === null || ($id > 0 && !$revision)) {
                throw new InvalidArgumentException('Khoản chi không hợp lệ. Vui lòng mở lại biểu mẫu.');
            }
            $onlineForm['id'] = $id;
            $onlineForm['revision'] = $revision;
            $ingredient = cafeRawIngredientSelection($_POST, $rawIngredients);
            if ($ingredient && $onlineForm['item_name'] === '') {
                $onlineForm['item_name'] = $ingredient['name'];
            }
            $writeIngredient = $rawIngredients !== null && array_key_exists('raw_ingredient_id', $_POST);
            expenseReportSaveOnline($websiteDb, $onlineForm, (int)$_SESSION['user_id'], $ingredient, $writeIngredient);
            $_SESSION['expense_online_status'] = $id ? 'Đã cập nhật khoản chi online.' : 'Đã lưu khoản chi online.';
            $returnMonth = substr($onlineForm['paid_date'], 0, 7);
        } elseif ($action === 'remove_online' && $id && $revision) {
            expenseReportRemoveOnline($websiteDb, $id, $revision);
            $_SESSION['expense_online_status'] = 'Đã xóa khoản chi online khỏi báo cáo.';
        } else {
            throw new InvalidArgumentException('Thao tác không hợp lệ.');
        }

        $anchor = $action === 'save_online' ? '#online-expense' : '';
        header('Location: expense_report.php?month=' . rawurlencode($returnMonth) . $anchor, true, 303);
        exit;
    } catch (InvalidArgumentException | DomainException $exception) {
        http_response_code($exception instanceof DomainException ? 409 : 422);
        $onlineError = $exception->getMessage();
        if (!preg_match('/^[a-f0-9]{32}$/D', $onlineForm['request_key'])) {
            $onlineForm['request_key'] = bin2hex(random_bytes(16));
        }
    } catch (mysqli_sql_exception $exception) {
        error_log('Expense online order: ' . $exception->getMessage());
        http_response_code(503);
        $onlineError = $exception->getCode() === 1146
            ? 'Cần cập nhật cơ sở dữ liệu để ghi khoản chi online.'
            : 'Chưa lưu được thay đổi. Vui lòng thử lại.';
    }
}

$success = $_SESSION['expense_online_status'] ?? '';
unset($_SESSION['expense_online_status']);

if ($error === '') {
    try {
        $report = expenseReportRead($websiteDb, $selectedMonth, $rawIngredients !== null);
    } catch (Throwable $exception) {
        error_log('Expense report: ' . $exception->getMessage());
        http_response_code(503);
        $error = 'Chưa tải được báo cáo tiền chi. Vui lòng thử lại sau.';
    }
}
if ($ingredientQuery !== '') {
    try {
        $ingredientHistory = expenseReportIngredientHistory($websiteDb, $ingredientQuery, $rawIngredients, $ingredientPage, $ingredientPageSize);
    } catch (mysqli_sql_exception $exception) {
        error_log('Expense ingredient history: ' . $exception->getMessage());
        $ingredientSearchError = 'Chưa tìm được lịch sử mua nguyên liệu. Vui lòng thử lại.';
    }
}
if ($report && !$isPost && isset($_GET['edit'])) {
    $editId = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $item = $report['online_items'][$editId] ?? null;
    if ($item) {
        $onlineForm = array_replace($onlineForm, $item, ['amount' => number_format(intdiv($item['cents'], 100), 0, ',', '.')]);
    } else {
        http_response_code(404);
        $onlineError = 'Khoản chi không có trong tháng đang xem hoặc đã được xóa.';
    }
}
$mismatch = $report ? count(array_filter($report['days'], fn(array $day): bool =>
    $day['has_closed_shift'] && $day['cash_amount'] !== $day['cash_detail_total'])) : 0;
?>
<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<link rel="icon" href="favicon.svg">
<title>Báo cáo tiền chi tháng <?= er_h($selectedMonth->format('m/Y')) ?> — GHÉ</title>
<style>
.expense-report { max-width:1280px; margin:auto; }
.expense-report .stats-grid { grid-template-columns:repeat(4,minmax(0,1fr)); margin-bottom:18px; }
.expense-report .alert { margin-bottom:14px; }
.expense-report .filters { display:flex; gap:8px; flex-wrap:wrap; align-items:end; }
.expense-report .filters input { width:auto; min-height:38px; }
.expense-report .filters .btn { min-height:38px; }
.expense-report .tbl { min-width:900px; }
.expense-report .tbl thead th { white-space:normal; }
.expense-report .tbl .amount { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
.expense-report .tbl td { vertical-align:top; }
.expense-report .date { white-space:nowrap; }
.expense-report .detail { min-width:300px; overflow-wrap:anywhere; }
.expense-section { margin:18px 0; }
.expense-report summary { cursor:pointer; padding:6px 0; }
.expense-section summary { font-weight:600; }
.expense-section .tbl-wrap { margin-top:8px; }
.expense-form { margin-top:12px; }
.expense-form-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:0 14px; }
.expense-form-wide { grid-column:1/-1; }
.expense-actions { display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
.expense-actions a, .expense-actions button { white-space:nowrap; }
.expense-group + .expense-group { margin-top:10px; }
.expense-group-title { font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--s500); }
.expense-lines { list-style:none; margin-top:5px; }
.expense-lines li { display:grid; grid-template-columns:minmax(0,1fr) auto; align-items:start; gap:6px 14px; padding:7px 0; border-bottom:1px dashed var(--s200); }
.expense-lines .note { white-space:pre-wrap; overflow-wrap:anywhere; min-width:0; }
.expense-lines .expense-actions { grid-column:1/-1; }
.expense-report tfoot { font-weight:700; background:var(--s50); }
.expense-report tfoot th, .expense-report tbody th { padding:11px 14px; text-align:left; }
.expense-report .reconcile { margin-top:8px; color:var(--warn); font-size:12px; }
.expense-report .footnote { margin:14px 0; color:var(--s500); font-size:12px; }
#online-expense { scroll-margin-top:85px; }
.ingredient-history { margin:18px 0; scroll-margin-top:85px; }
.ingredient-history .filters { margin-top:12px; }
.ingredient-history .filters > div { flex:1 1 240px; }
.ingredient-history .filters input[type="search"] { width:100%; }
.expense-report .ingredient-history .tbl { min-width:0; }
.ingredient-history .tbl-wrap, .ingredient-history .expense-actions { margin-top:12px; }
.ingredient-history .ingredient-name { overflow-wrap:anywhere; }
.ingredient-history .history-detail { display:block; color:var(--s500); margin-top:3px; }
@media screen and (max-width:900px) {
  .expense-report .filters :is(input, .btn), .expense-report summary { min-height:44px; }
  .expense-report .stats-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
@media screen and (max-width:520px) {
  .expense-report .filters { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); }
  .expense-report .filters > div { grid-column:1/-1; }
  .expense-report .filters input { width:100%; }
  .expense-form-grid { grid-template-columns:minmax(0,1fr); }
  .ingredient-history .filters .btn { white-space:normal; }
  .ingredient-history .tbl :is(th, td) { padding:8px 6px; }
}
@media print {
  .expense-report { max-width:none; padding:0; }
  .expense-report .tbl { min-width:0; }
  .expense-report .tbl-wrap { overflow:visible; }
  .expense-report .detail { min-width:0; }
  .expense-report tr { break-inside:avoid; }
  .expense-report details>ul, .expense-report details>.tbl-wrap { display:block!important; }
  .expense-report .card { box-shadow:none; }
}
</style>
</head>
<body>
<?php require __DIR__ . '/menu.php'; ?>
<main class="page-content expense-report">
  <header class="page-hdr">
    <div class="page-hdr-left">
      <h1>Báo cáo tiền chi theo tháng</h1>
      <p>Tháng <?= er_h($selectedMonth->format('m/Y')) ?> · Chỉ dành cho admin</p>
    </div>
    <a href="cashbook_history.php?month=<?= er_h($month) ?>" class="btn btn-secondary no-print">Lịch sử chốt ca</a>
  </header>

  <form method="get" class="card filters no-print">
    <?php if ($ingredientQuery !== ''): ?><input type="hidden" name="ingredient_search" value="<?= er_h($ingredientQuery) ?>"><?php endif; ?>
    <div>
      <label class="form-label" for="expense-month">Tháng báo cáo</label>
      <input class="form-input" type="month" id="expense-month" name="month" value="<?= er_h($month) ?>" min="1000-01" max="9999-12" required>
    </div>
    <button class="btn btn-primary">Xem báo cáo</button>
    <a class="btn btn-secondary" href="expense_report.php">Tháng hiện tại</a>
    <?php if ($report): ?>
      <button class="btn btn-secondary" type="button" onclick="document.querySelectorAll('.expense-report details:not(.no-print)').forEach(d => d.open = true); window.print()">In báo cáo</button>
    <?php endif; ?>
  </form>

  <section class="card ingredient-history no-print" id="ingredient-purchase-history" aria-labelledby="ingredient-history-title">
    <h2 id="ingredient-history-title">Lịch sử mua nguyên liệu</h2>
    <form method="get" action="expense_report.php#ingredient-purchase-history" class="filters" role="search" aria-labelledby="ingredient-history-title">
      <input type="hidden" name="month" value="<?= er_h($month) ?>">
      <div>
        <label class="form-label" for="ingredient-search">Tên nguyên liệu thô hoặc nội dung mua</label>
        <input class="form-input" type="search" id="ingredient-search" name="ingredient_search" maxlength="150" placeholder="Ví dụ sữa đặc hoặc sua dac" value="<?= er_h($ingredientQuery) ?>" required>
      </div>
      <button class="btn btn-primary">Tìm tất cả các tháng</button>
      <?php if ($ingredientQuery !== ''): ?>
        <a class="btn btn-secondary" href="expense_report.php?month=<?= er_h($month) ?>#ingredient-purchase-history">Xóa tìm kiếm</a>
      <?php endif; ?>
    </form>
    <?php if ($ingredientSearchError !== ''): ?>
      <p class="footnote" role="alert"><?= er_h($ingredientSearchError) ?></p>
    <?php elseif ($ingredientHistory !== null): ?>
      <?php if ($ingredientHistory['rows'] === []): ?>
        <p class="footnote" role="status"><?= $ingredientPage === 1 ? 'Không tìm thấy khoản mua phù hợp.' : 'Không có khoản mua phù hợp trên trang này.' ?></p>
      <?php else: ?>
        <div class="tbl-wrap">
          <table class="tbl" aria-labelledby="ingredient-history-title">
            <thead><tr><th scope="col">Ngày mua</th><th scope="col">Nguyên liệu</th><th scope="col" class="amount">Số lượng</th><th scope="col" class="amount">Số tiền</th></tr></thead>
            <tbody>
              <?php foreach ($ingredientHistory['rows'] as $item): ?>
                <?php
                $name = $item['ingredient_name'] !== '' ? $item['ingredient_name'] : $item['item_name'];
                $details = array_unique(array_filter([$item['item_name'], $item['note']], fn($text) => $text !== null && $text !== '' && $text !== $name));
                $quantity = $item['quantity'] === null ? '—' : trim(rtrim(rtrim($item['quantity'], '0'), '.') . ' ' . $item['unit']);
                ?>
                <tr>
                  <td><span class="date"><?= er_date($item['entry_date']) ?></span><span class="history-detail"><?= er_h($ingredientSources[$item['source']]) ?></span></td>
                  <td class="ingredient-name">
                    <strong><?= er_h($name) ?></strong>
                    <?php foreach ($details as $detail): ?><span class="history-detail"><?= er_h($detail) ?></span><?php endforeach; ?>
                  </td>
                  <td class="amount"><?= er_h($quantity) ?></td>
                  <td class="amount"><?= expenseReportMoney(expenseReportCents((string)$item['amount'])) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
      <?php if ($ingredientPage > 1 || $ingredientHistory['has_next']): ?>
        <nav class="expense-actions" aria-label="Trang lịch sử mua nguyên liệu">
          <?php if ($ingredientPage > 1): ?>
            <a class="btn btn-secondary" href="<?= er_h($ingredientHistoryUrl . '&ingredient_page=' . ($ingredientPage - 1)) ?>#ingredient-purchase-history">Trang trước</a>
          <?php endif; ?>
          <span>Trang <?= $ingredientPage ?></span>
          <?php if ($ingredientHistory['has_next']): ?>
            <a class="btn btn-secondary" href="<?= er_h($ingredientHistoryUrl . '&ingredient_page=' . ($ingredientPage + 1)) ?>#ingredient-purchase-history">Trang sau</a>
          <?php endif; ?>
        </nav>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <?php if ($error !== ''): ?>
    <div class="alert alert-err" role="alert"><?= er_h($error) ?></div>
  <?php else: ?>
    <p class="footnote">Tổng thực chi gồm chi tại quầy đã chốt, mua hàng outsource và khoản đặt online bạn đã thanh toán. Tiền ứng được theo dõi ở phần đối soát.</p>
    <section class="stats-grid" aria-label="Tổng hợp tháng">
      <div class="stat-card">
        <div class="stat-label">Tổng thực chi</div>
        <div class="stat-value c-red money" id="expense-total"><?= expenseReportMoney($report['total']) ?></div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Chi tại quầy đã chốt</div>
        <div class="stat-value c-orange money"><?= expenseReportMoney($report['cash_total']) ?></div>
        <div class="stat-sub"><?= $report['item_count'] ?> khoản có chi tiết</div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Mua hàng outsource</div>
        <div class="stat-value c-purple money"><?= expenseReportMoney($report['purchase_total']) ?></div>
        <div class="stat-sub"><?= $report['purchase_count'] ?> khoản mua</div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Đặt online · Chủ quán trả</div>
        <?php if ($report['online_available']): ?>
          <div class="stat-value c-blue money" id="expense-online-total"><?= expenseReportMoney($report['online_total']) ?></div>
          <div class="stat-sub"><?= count($report['online_items']) ?> khoản đã thanh toán</div>
        <?php else: ?>
          <div class="stat-sub">Cần cập nhật cơ sở dữ liệu</div>
        <?php endif; ?>
      </div>
    </section>

    <div id="online-expense" class="no-print">
      <?php if ($success !== ''): ?><div class="alert alert-ok" role="status"><?= er_h($success) ?></div><?php endif; ?>
      <?php if ($onlineError !== ''): ?><div class="alert alert-err" role="alert"><?= er_h($onlineError) ?></div><?php endif; ?>
      <?php if ($report['online_available']): ?>
      <section class="card expense-section" aria-labelledby="online-expense-title">
        <h2 class="section-title" id="online-expense-title"><?= $onlineForm['id'] ? 'Sửa khoản chi online' : 'Ghi khoản đặt online' ?></h2>
        <form class="expense-form" method="post" action="?month=<?= er_h($month) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="save_online">
          <input type="hidden" name="id" value="<?= (int)$onlineForm['id'] ?>">
          <input type="hidden" name="revision" value="<?= (int)$onlineForm['revision'] ?>">
          <input type="hidden" name="request_key" value="<?= er_h($onlineForm['request_key']) ?>">
          <div class="expense-form-grid">
            <div class="form-group">
              <label class="form-label" for="online-date">Ngày thanh toán</label>
              <input class="form-input" type="date" id="online-date" name="paid_date" min="1000-01-01" max="9999-12-31" value="<?= er_h($onlineForm['paid_date']) ?>" required>
            </div>
            <div class="form-group">
              <label class="form-label" for="online-amount">Số tiền đã trả (đ)</label>
              <input class="form-input" type="text" inputmode="numeric" data-money-input data-money-positive data-money-max-digits="10"
                     id="online-amount" name="amount" value="<?= er_h($onlineForm['amount']) ?>" placeholder="150.000" required>
            </div>
            <div class="form-group expense-form-wide">
              <label class="form-label" for="online-item">Nội dung mua hàng</label>
              <input class="form-input" id="online-item" name="item_name" maxlength="150" value="<?= er_h($onlineForm['item_name']) ?>"<?= $rawIngredients === null ? ' required' : '' ?>>
            </div>
            <?php if ($rawIngredients !== null): ?>
            <div class="form-group expense-form-wide">
              <label class="form-label" for="online-ingredient">Nguyên liệu thô</label>
              <select class="form-select" id="online-ingredient" name="raw_ingredient_id"><?= cafeRawIngredientOptionTags($rawIngredients, $onlineForm['raw_ingredient_id'] ?? '') ?></select>
            </div>
            <div class="form-group">
              <label class="form-label" for="online-quantity">Số lượng mua</label>
              <input class="form-input" id="online-quantity" name="ingredient_quantity" inputmode="decimal" maxlength="16" value="<?= er_h($onlineForm['ingredient_quantity']) ?>">
            </div>
            <div class="form-group">
              <label class="form-label" for="online-unit">Đơn vị mua</label>
              <input class="form-input" id="online-unit" name="ingredient_unit" maxlength="30" value="<?= er_h($onlineForm['ingredient_unit']) ?>" placeholder="Mặc định theo danh mục">
            </div>
            <?php endif; ?>
          </div>
          <div class="expense-actions">
            <button class="btn btn-primary" type="submit">Lưu khoản chi</button>
            <?php if ($onlineForm['id']): ?><a class="btn btn-secondary" href="?month=<?= er_h($month) ?>#online-expense">Hủy sửa</a><?php endif; ?>
          </div>
        </form>
      </section>
      <?php endif; ?>
    </div>

    <section class="expense-section" aria-labelledby="expense-advances-title">
      <h2 class="section-title" id="expense-advances-title">Đối soát tiền ứng mua hàng outsource</h2>
      <p class="footnote">Số dư cuối kỳ = số dư đầu kỳ + tiền ứng trong tháng − tiền mua hàng trong tháng. Số âm là phần đã chi vượt tiền ứng.</p>
      <div class="tbl-wrap">
        <table class="tbl" data-pos-cards>
          <thead>
            <tr><th scope="col">Tài khoản mua hàng</th><th scope="col" class="amount">Số dư đầu kỳ</th><th scope="col" class="amount">Ứng trong tháng</th><th scope="col" class="amount">Đã chi trong tháng</th><th scope="col" class="amount">Số dư cuối kỳ</th></tr>
          </thead>
          <tbody>
          <?php if (!$report['purchase_accounts']): ?>
            <tr><td colspan="5"><div class="empty-state">Chưa có tiền ứng, khoản mua hoặc số dư trong kỳ.</div></td></tr>
          <?php endif; ?>
          <?php foreach ($report['purchase_accounts'] as $accountId => $account): ?>
            <tr data-purchase-account="<?= (int)$accountId ?>">
              <th scope="row"><?= er_h($account['username']) ?></th>
              <td class="amount"><?= expenseReportMoney($account['opening']) ?></td>
              <td class="amount"><?= expenseReportMoney($account['advanced']) ?></td>
              <td class="amount"><?= expenseReportMoney($account['spent']) ?></td>
              <td class="amount fw-700 <?= $account['remaining'] < 0 ? 'c-red' : 'c-green' ?>"><?= expenseReportMoney($account['remaining']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr>
              <th scope="row">Tổng cộng</th>
              <td class="amount"><?= expenseReportMoney($report['purchase_opening']) ?></td>
              <td class="amount"><?= expenseReportMoney($report['purchase_advanced']) ?></td>
              <td class="amount"><?= expenseReportMoney($report['purchase_total']) ?></td>
              <td class="amount <?= $report['purchase_remaining'] < 0 ? 'c-red' : 'c-green' ?>"><?= expenseReportMoney($report['purchase_remaining']) ?></td>
            </tr>
          </tfoot>
        </table>
      </div>
      <?php if ($report['purchase_advances']): ?>
        <details class="card expense-section">
          <summary>Lịch sử ứng trong tháng · <?= count($report['purchase_advances']) ?> khoản</summary>
          <div class="tbl-wrap">
            <table class="tbl" data-pos-cards>
              <thead><tr><th scope="col">Ngày ứng</th><th scope="col">Tài khoản mua hàng</th><th scope="col">Ghi chú</th><th scope="col" class="amount">Tiền ứng</th></tr></thead>
              <tbody>
              <?php foreach ($report['purchase_advances'] as $advance): ?>
                <tr>
                  <td><?= er_h(er_date($advance['advance_date'])) ?></td>
                  <td><?= er_h($advance['username']) ?></td>
                  <td class="detail"><?= er_h($advance['note'] !== '' ? $advance['note'] : '—') ?></td>
                  <td class="amount"><?= expenseReportMoney($advance['cents']) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </details>
      <?php endif; ?>
    </section>

    <?php if ($mismatch): ?>
      <div class="alert alert-warn" role="status">Có <?= $mismatch ?> ngày có tổng chi tiết khác số đã chốt. Báo cáo vẫn dùng số trong lịch sử. Xem từng ngày để đối chiếu.</div>
    <?php endif; ?>
    <div class="tbl-wrap">
      <table class="tbl" data-pos-cards>
        <caption class="section-title" style="text-align:left;padding:14px">Tiền chi theo ngày — <?= er_h($selectedMonth->format('m/Y')) ?></caption>
        <thead>
          <tr><th scope="col">Ngày</th><th scope="col">Chi tiết</th><th scope="col" class="amount">Chi tại quầy</th><th scope="col" class="amount">Mua hàng outsource</th><th scope="col" class="amount">Đặt online</th><th scope="col" class="amount">Tổng cộng</th></tr>
        </thead>
        <tbody>
        <?php if (!$report['days']): ?><tr><td colspan="6"><div class="empty-state">Chưa có khoản chi trong tháng này.</div></td></tr><?php endif; ?>
        <?php foreach ($report['days'] as $date => $day): ?>
          <tr data-expense-day="<?= er_h($date) ?>">
            <th scope="row" class="date"><a class="c-blue" href="cashbook.php?date=<?= er_h($date) ?>"><?= er_h(er_date($date)) ?></a></th>
            <td class="detail">
              <?php if ($day['has_closed_shift']): ?>
                <div class="expense-group">
                  <div class="expense-group-title">Chi tại quầy</div>
                  <?php if ($day['cash_items']): ?>
                    <details>
                      <summary><?= count($day['cash_items']) ?> khoản · Xem nội dung</summary>
                      <ul class="expense-lines">
                      <?php foreach ($day['cash_items'] as $item): ?>
                        <li><span class="note"><?= er_h(trim($item['note'] ?? '') !== '' ? $item['note'] : 'Không có ghi chú') ?> <small class="text-muted">#<?= (int)$item['id'] ?></small></span><span class="amount"><?= expenseReportMoney($item['cents']) ?></span></li>
                      <?php endforeach; ?>
                      </ul>
                    </details>
                  <?php else: ?><span class="text-muted">Không có dòng chi tiết.</span><?php endif; ?>
                </div>
              <?php endif; ?>
              <?php if ($day['purchase_items']): ?>
                <div class="expense-group">
                  <div class="expense-group-title">Mua hàng outsource</div>
                  <details>
                    <summary><?= count($day['purchase_items']) ?> khoản · Xem nội dung</summary>
                    <ul class="expense-lines">
                    <?php foreach ($day['purchase_items'] as $item): ?>
                      <li>
                        <span class="note"><strong><?= er_h($item['item_name']) ?></strong> · <?= er_h(rtrim(rtrim((string)$item['quantity'], '0'), '.')) ?> <?= er_h($item['unit']) ?><?= $item['supplier'] !== '' ? ' · ' . er_h($item['supplier']) : '' ?> <small class="text-muted">· <?= er_h($item['username']) ?> · #<?= (int)$item['id'] ?></small><?php if (trim($item['note']) !== ''): ?><br><small><?= er_h($item['note']) ?></small><?php endif; ?></span>
                        <span class="amount"><?= expenseReportMoney($item['cents']) ?></span>
                      </li>
                    <?php endforeach; ?>
                    </ul>
                  </details>
                </div>
              <?php endif; ?>
              <?php if ($day['online_items']): ?>
                <div class="expense-group">
                  <div class="expense-group-title">Đặt online · Chủ quán trả</div>
                  <details>
                    <summary><?= count($day['online_items']) ?> khoản · Xem nội dung</summary>
                    <ul class="expense-lines">
                    <?php foreach ($day['online_items'] as $item): ?>
                      <li data-online-item="<?= (int)$item['id'] ?>">
                        <span class="note"><strong><?= er_h($item['item_name']) ?></strong></span>
                        <span class="amount"><?= expenseReportMoney($item['cents']) ?></span>
                        <div class="expense-actions no-print">
                          <a class="btn btn-sm btn-secondary" href="?month=<?= er_h($month) ?>&amp;edit=<?= (int)$item['id'] ?>#online-expense">Sửa</a>
                          <form method="post" action="?month=<?= er_h($month) ?>" onsubmit="return confirm('Xóa khoản chi online này khỏi báo cáo?')">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="remove_online">
                            <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                            <input type="hidden" name="revision" value="<?= (int)$item['revision'] ?>">
                            <button class="btn btn-sm btn-danger" type="submit">Xóa</button>
                          </form>
                        </div>
                      </li>
                    <?php endforeach; ?>
                    </ul>
                  </details>
                </div>
              <?php endif; ?>
              <?php if ($day['has_closed_shift'] && $day['cash_amount'] !== $day['cash_detail_total']): ?>
                <p class="reconcile">Chi tiết tại quầy <?= expenseReportMoney($day['cash_detail_total']) ?>. Chênh lệch so với số đã chốt <?= expenseReportMoney($day['cash_amount'] - $day['cash_detail_total']) ?>.</p>
              <?php endif; ?>
            </td>
            <td class="amount"><?= $day['has_closed_shift'] ? expenseReportMoney($day['cash_amount']) : '—' ?></td>
            <td class="amount c-purple"><?= expenseReportMoney($day['purchase_total']) ?></td>
            <td class="amount c-blue"><?= $report['online_available'] ? expenseReportMoney($day['online_total']) : '—' ?></td>
            <td class="amount fw-700 c-red"><?= expenseReportMoney($day['amount']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr>
            <th scope="row" colspan="2">Tổng tháng <?= er_h($selectedMonth->format('m/Y')) ?></th>
            <td class="amount"><?= expenseReportMoney($report['cash_total']) ?></td>
            <td class="amount"><?= expenseReportMoney($report['purchase_total']) ?></td>
            <td class="amount"><?= $report['online_available'] ? expenseReportMoney($report['online_total']) : '—' ?></td>
            <td class="amount"><?= expenseReportMoney($report['total']) ?></td>
          </tr>
        </tfoot>
      </table>
    </div>
    <?php if ($report['pending']): ?>
      <details class="card expense-section">
        <summary>Chi tại quầy chưa tính vào tổng · <?= count($report['pending']) ?> khoản · <?= expenseReportMoney($report['pending_total']) ?></summary>
        <p class="footnote">Các ngày này chưa có bản chốt trong lịch sử hoặc đã mở lại ca.</p>
        <div class="tbl-wrap">
          <table class="tbl" data-pos-cards>
            <thead><tr><th scope="col">Ngày</th><th scope="col">Nội dung</th><th scope="col" class="amount">Số tiền</th></tr></thead>
            <tbody>
            <?php foreach ($report['pending'] as $item): ?>
              <tr>
                <td class="date"><a class="c-blue" href="cashbook.php?date=<?= er_h($item['expense_date']) ?>"><?= er_h(er_date($item['expense_date'])) ?></a></td>
                <td class="detail"><?= er_h(trim($item['note'] ?? '') !== '' ? $item['note'] : 'Không có ghi chú') ?></td>
                <td class="amount"><?= expenseReportMoney($item['cents']) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </details>
    <?php endif; ?>
  <?php endif; ?>
</main>
</body>
</html>
