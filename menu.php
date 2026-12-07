<?php
$_NAV_PAGE = basename($_SERVER['PHP_SELF']);
$_NAV_ROLE = $_SESSION['role'] ?? '';
?>
<link rel="stylesheet" href="assets/pos-theme.css?v=1">
<style>
/* ── Reset ── */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html { font-size: 14px; }
body {
  font-family: var(--font);
  background: var(--bg);
  color: var(--s900);
  line-height: 1.55;
  -webkit-font-smoothing: antialiased;
  min-height: 100vh;
}
a { text-decoration: none; color: inherit; }
img { max-width: 100%; display: block; }
button { font-family: inherit; cursor: pointer; }
input, select, textarea { font-family: inherit; font-size: inherit; }
h1,h2,h3,h4 { font-weight: 700; line-height: 1.2; }

/* ── Layout ── */
.page-content { padding: 28px clamp(18px, 2.6vw, 40px) 48px; }

/* ── Cards ── */
.card {
  background: var(--white);
  border-radius: var(--r-lg);
  padding: 20px;
  box-shadow: var(--sh);
  border: 1px solid var(--s200);
}
.card + .card { margin-top: 14px; }

/* ── Stat cards ── */
.stats-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
  gap: 12px;
}
.stat-card {
  background: var(--white);
  border-radius: var(--r-lg);
  padding: 18px 20px;
  box-shadow: var(--sh);
  border: 1px solid var(--s200);
}
.stat-label { font-size: 13px; font-weight: 600; color: var(--s500); }
.stat-value {
  --pos-money-base-size: 27px;
  font-size: var(--pos-money-base-size);
  font-weight: 700;
  margin-top: 7px;
  line-height: 1.15;
  letter-spacing: -.035em;
}
.stat-sub { font-size: 12px; color: var(--s500); margin-top: 7px; }
.c-blue   { color: var(--p); }
.c-green  { color: var(--ok); }
.c-red    { color: var(--err); }
.c-orange { color: var(--warn); }
.c-purple { color: var(--pos-transfer); }

/* ── Page header ── */
.page-hdr {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 22px;
  flex-wrap: wrap;
}
.page-hdr-left h1 {
  font: 400 clamp(25px, 3vw, 36px)/1.16 var(--pos-heading);
  letter-spacing: -.035em;
  color: var(--pos-ink);
}
.page-hdr-left p {
  font-size: 14px;
  color: var(--s500);
  margin-top: 6px;
}

/* ── Buttons ── */
.btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  font-size: 13px;
  font-weight: 600;
  min-height: 38px;
  padding: 8px 16px;
  border-radius: var(--r-sm);
  border: 1px solid transparent;
  transition: var(--tr);
  white-space: nowrap;
  cursor: pointer;
  line-height: 1.25;
  appearance: none;
}
.btn-primary  { background: var(--p);       color: #fff; border-color: var(--p); }
.btn-primary:hover  { background: var(--p-dk); border-color: var(--p-dk); }
.btn-secondary{ background: var(--white);   color: var(--s700); border-color: var(--s200); }
.btn-secondary:hover{ background: var(--s100); }
.btn-danger   { background: var(--err-lt);  color: var(--err); border-color: var(--err-bd); }
.btn-danger:hover   { background: var(--err-bd); }
.btn-success  { background: var(--ok-lt);   color: var(--ok); border-color: var(--ok-bd); }
.btn-success:hover  { background: var(--ok-bd); }
.btn-ghost    { background: transparent;    color: var(--s700); }
.btn-ghost:hover    { background: var(--s100); }
.btn-sm { font-size: 12px; min-height: 32px; padding: 5px 10px; }
.btn-lg { font-size: 15px; padding: 12px 24px; border-radius: var(--r-md); }
.btn-xl { font-size: 16px; padding: 14px 28px; border-radius: var(--r-md); font-weight: 700; }
.btn-block { width: 100%; justify-content: center; }
.btn:disabled { opacity: .45; cursor: not-allowed; pointer-events: none; }

/* ── Badges ── */
.badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 11px;
  font-weight: 700;
  padding: 3px 8px;
  border-radius: 999px;
  white-space: nowrap;
}
.badge-blue   { background: var(--p-lt);   color: var(--p); }
.badge-green  { background: var(--ok-lt);  color: var(--ok); }
.badge-red    { background: var(--err-lt); color: var(--err); }
.badge-yellow { background: var(--warn-lt);color: var(--warn); }
.badge-gray   { background: var(--s100);   color: var(--s500); }

/* ── Forms ── */
.form-group { margin-bottom: 14px; }
.form-label {
  display: block;
  font-size: 12px;
  font-weight: 650;
  color: var(--s700);
  margin-bottom: 6px;
}
.form-input,
.form-select,
.form-textarea {
  width: 100%;
  padding: 9px 12px;
  font-size: 13.5px;
  color: var(--s900);
  background: var(--white);
  border: 1px solid var(--s300);
  border-radius: var(--r-sm);
  transition: border-color var(--tr), box-shadow var(--tr);
  outline: none;
}
.form-input:focus,
.form-select:focus,
.form-textarea:focus {
  border-color: var(--p);
  box-shadow: 0 0 0 3px var(--p-lt);
}
.form-input::placeholder, .form-textarea::placeholder { color: var(--s400); }
.form-select {
  appearance: none;
  background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20' fill='%2394a3b8'%3E%3Cpath fill-rule='evenodd' d='M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z' clip-rule='evenodd'/%3E%3C/svg%3E");
  background-repeat: no-repeat;
  background-position: right 10px center;
  background-size: 16px;
  padding-right: 32px;
  cursor: pointer;
}
.form-row {
  display: flex;
  gap: 10px;
  align-items: flex-end;
  flex-wrap: wrap;
}
.form-row .form-group { flex: 1; min-width: 120px; margin-bottom: 0; }
.form-row .btn { flex-shrink: 0; height: 38px; }

/* ── Tables ── */
.tbl-wrap {
  border-radius: var(--r-lg);
  border: 1px solid var(--s200);
  overflow: hidden;
  overflow-x: auto;
}
.tbl {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
  background: var(--white);
}
.tbl thead th {
  background: var(--s50);
  color: var(--s500);
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: .05em;
  padding: 10px 14px;
  text-align: left;
  border-bottom: 1px solid var(--s200);
  white-space: nowrap;
}
.tbl td {
  padding: 11px 14px;
  border-bottom: 1px solid var(--s100);
  color: var(--s700);
  vertical-align: middle;
}
.tbl tbody tr:last-child td { border-bottom: none; }
.tbl tbody tr:hover { background: var(--s50); }

/* ── Divider ── */
.divider { height: 1px; background: var(--s200); margin: 16px 0; }

/* ── Section title ── */
.section-title {
  font-size: 16px;
  font-weight: 700;
  color: var(--s900);
  margin-bottom: 12px;
}

/* ── Alerts ── */
.alert {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 11px 16px;
  border-radius: var(--r-sm);
  font-size: 13px;
  font-weight: 500;
  border: 1px solid transparent;
}
.alert-err  { background: var(--err-lt); color: var(--err); border-color: var(--err-bd); }
.alert-ok   { background: var(--ok-lt);  color: var(--ok);  border-color: var(--ok-bd); }
.alert-info { background: var(--p-lt);   color: var(--p);   border-color: var(--p-bd); }
.alert-warn { background: var(--warn-lt);color: var(--warn);border-color: var(--warn-bd); }

/* ── Grids / helpers ── */
.grid   { display: grid; gap: 14px; }
.g2     { grid-template-columns: repeat(2, 1fr); }
.g3     { grid-template-columns: repeat(3, 1fr); }
.g4     { grid-template-columns: repeat(4, 1fr); }
.g-auto { grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); }
.flex   { display: flex; gap: 8px; align-items: center; }
.flex-b { display: flex; justify-content: space-between; align-items: center; }
.flex-e { display: flex; justify-content: flex-end; align-items: center; gap: 8px; }
.gap-4  { gap: 4px; } .gap-8 { gap: 8px; } .gap-12 { gap: 12px; }
.mt-4   { margin-top: 4px; }
.mt-8   { margin-top: 8px; }
.mt-12  { margin-top: 12px; }
.mt-16  { margin-top: 16px; }
.mt-20  { margin-top: 20px; }
.text-sm    { font-size: 12px; }
.text-muted { color: var(--s500); }
.text-right { text-align: right; }
.fw-600 { font-weight: 600; }
.fw-700 { font-weight: 700; }

/* ── Money display ── */
.money { font-feature-settings: "tnum"; font-variant-numeric: tabular-nums; }

/* ── Payment method pills ── */
.pm-cash   { color: var(--ok);   background: var(--ok-lt);  }
.pm-bank   { color: var(--p);    background: var(--p-lt);   }
.pm-mixed  { color: var(--warn); background: var(--warn-lt);}

/* ── Empty state ── */
.empty-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 48px 24px;
  color: var(--s400);
  font-size: 13px;
  gap: 8px;
}
.empty-state-icon { font-size: 36px; }

/* ── Responsive ── */
@media (max-width: 900px) {
  .g3, .g4 { grid-template-columns: repeat(2, 1fr); }
}
@media (max-width: 640px) {
  .g2, .g3, .g4 { grid-template-columns: 1fr; }
  .page-content  { padding: 18px 12px 28px; }
}
/* ── Print ── */
@media print {
  .nav, .no-print { display: none !important; }
  body { background: white; }
}
</style>
<link rel="stylesheet" href="assets/pos-nav.css?v=3">
<link rel="stylesheet" href="assets/pos-responsive.css?v=3">

<?php
$financePages = ['cashbook_history.php', 'expense_report.php'];
$productPages = ['products.php', 'categories.php', 'recipes.php', 'ingredients.php', 'raw_ingredients.php', 'cafe_cost.php'];
$peoplePages = ['attendance.php', 'salary_report.php', 'account_management.php'];
$accountPages = ['change_password.php', 'printer-settings.php'];
$navUsername = (string)($_SESSION['username'] ?? ($_SESSION['name'] ?? 'Tài khoản'));
?>
<nav class="nav" aria-label="Menu chính" data-pos-navigation data-csrf-token="<?= htmlspecialchars(csrf_token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
  <a class="nav-brand" href="index.php" aria-label="GHÉ POS">
    <img src="favicon.svg" width="32" height="32" alt="">
    <span>GHÉ</span>
  </a>
  <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="posNavigationMenu" data-nav-toggle><span class="nav-toggle-icon" aria-hidden="true">☰</span> Menu</button>

  <div class="nav-menu" id="posNavigationMenu">
    <a href="index.php" <?= $_NAV_PAGE === 'index.php' ? 'class="active" aria-current="page"' : '' ?>>Bán hàng</a>
    <a href="dashboard.php" <?= $_NAV_PAGE === 'dashboard.php' ? 'class="active" aria-current="page"' : '' ?>>Dashboard</a>
    <a href="report.php" <?= $_NAV_PAGE === 'report.php' ? 'class="active" aria-current="page"' : '' ?>>Báo cáo doanh thu</a>
    <a href="cashbook.php" <?= $_NAV_PAGE === 'cashbook.php' ? 'class="active" aria-current="page"' : '' ?>>Chốt ca</a>

    <details class="nav-group <?= in_array($_NAV_PAGE, $financePages, true) ? 'active' : '' ?>">
      <summary>Tài chính</summary>
      <div class="nav-dropdown">
        <a href="cashbook_history.php" <?= $_NAV_PAGE === 'cashbook_history.php' ? 'class="active" aria-current="page"' : '' ?>>Lịch sử chốt ca</a>
        <?php if ($_NAV_ROLE === 'admin'): ?>
        <a href="expense_report.php" <?= $_NAV_PAGE === 'expense_report.php' ? 'class="active" aria-current="page"' : '' ?>>Báo cáo tiền chi</a>
        <?php endif; ?>
      </div>
    </details>

    <details class="nav-group <?= in_array($_NAV_PAGE, $productPages, true) ? 'active' : '' ?>">
      <summary>Hàng hóa</summary>
      <div class="nav-dropdown">
        <?php if ($_NAV_ROLE === 'admin'): ?>
        <a href="products.php" <?= $_NAV_PAGE === 'products.php' ? 'class="active" aria-current="page"' : '' ?>>Thực đơn</a>
        <a href="categories.php" <?= $_NAV_PAGE === 'categories.php' ? 'class="active" aria-current="page"' : '' ?>>Danh mục</a>
        <?php endif; ?>
        <a href="recipes.php" <?= $_NAV_PAGE === 'recipes.php' ? 'class="active" aria-current="page"' : '' ?>>Công thức</a>
        <a href="ingredients.php" <?= $_NAV_PAGE === 'ingredients.php' ? 'class="active" aria-current="page"' : '' ?>>Nguyên liệu</a>
        <?php if ($_NAV_ROLE === 'admin'): ?>
        <a href="cafe_cost.php" <?= $_NAV_PAGE === 'cafe_cost.php' ? 'class="active" aria-current="page"' : '' ?>>Tính cost</a>
        <?php endif; ?>
      </div>
    </details>

    <details class="nav-group <?= in_array($_NAV_PAGE, $peoplePages, true) ? 'active' : '' ?>">
      <summary>Nhân sự</summary>
      <div class="nav-dropdown">
        <a href="attendance.php" <?= $_NAV_PAGE === 'attendance.php' ? 'class="active" aria-current="page"' : '' ?>>Chấm công</a>
        <?php if ($_NAV_ROLE === 'admin'): ?>
        <a href="salary_report.php" <?= $_NAV_PAGE === 'salary_report.php' ? 'class="active" aria-current="page"' : '' ?>>Lương</a>
        <a href="account_management.php" <?= $_NAV_PAGE === 'account_management.php' ? 'class="active" aria-current="page"' : '' ?>>Tài khoản</a>
        <?php endif; ?>
      </div>
    </details>

    <?php if ($_NAV_ROLE === 'admin'): ?>
    <a href="website-admin.php" <?= $_NAV_PAGE === 'website-admin.php' ? 'class="active" aria-current="page"' : '' ?>>Website</a>
    <?php endif; ?>

    <div class="nav-spacer"></div>
    <span class="nav-time" id="navClock" aria-label="Thời gian hiện tại"></span>
    <details class="nav-account <?= in_array($_NAV_PAGE, $accountPages, true) ? 'active' : '' ?>">
      <summary><span class="nav-user-name"><?= htmlspecialchars($navUsername, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span></summary>
      <div class="nav-dropdown">
        <?php if (in_array($_NAV_ROLE, ['admin', 'staff', 'user'], true)): ?>
        <a href="printer-settings.php" <?= $_NAV_PAGE === 'printer-settings.php' ? 'class="active" aria-current="page"' : '' ?>>Cài đặt máy in</a>
        <?php endif; ?>
        <a href="change_password.php" <?= $_NAV_PAGE === 'change_password.php' ? 'class="active" aria-current="page"' : '' ?>>Đổi mật khẩu</a>
        <a href="logout.php" class="logout-link" onclick="return confirm('Đăng xuất khỏi hệ thống?')">Đăng xuất</a>
      </div>
    </details>
  </div>
</nav>
<script src="assets/pos-nav.js?v=2" defer></script>
<script src="assets/pos-responsive.js?v=2" defer></script>
<script src="assets/pos-money-input.js?v=2" defer></script>
