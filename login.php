<?php
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}
require 'config.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/login_rate_limit.php';

$error = isset($_GET['reason']) ? 'Phiên đăng nhập đã hết hiệu lực. Vui lòng đăng nhập lại.' : '';

if (isset($_POST['login'])) {
    csrf_require($_POST['csrf_token'] ?? '');
    $username = substr(trim((string)($_POST['username'] ?? '')), 0, 50);
    $password = (string)($_POST['password'] ?? '');

    if (loginIsRateLimited($username)) {
        recordLoginHistory($conn, null, $username, 'rate_limited');
        $error = 'Đăng nhập sai quá nhiều lần. Vui lòng thử lại sau 15 phút.';
    } else {

    $stmt = $conn->prepare(
        "SELECT u.id, u.username, u.password, u.role, u.employee_id, u.is_active,
                u.must_change_password, u.session_version,
                e.is_active AS employee_active
         FROM users u
         LEFT JOIN employees e ON e.id = u.employee_id
         WHERE LOWER(u.username)=LOWER(?) LIMIT 1"
    );
    $stmt->bind_param("s", $username);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();

    $employeeIsActive = $row
        && ($row['employee_id'] === null || (int)$row['employee_active'] === 1);
    $passwordMatches = $row && password_verify($password, $row['password']);
    if ($row && ($row['role'] ?? '') === 'purchaser' && (int)$row['is_active'] === 1
        && $passwordMatches) {
        clearLoginFailures($username);
        recordLoginHistory($conn, (int)$row['id'], $row['username'], 'wrong_portal');
        $error = 'Đây là tài khoản mua hàng. Vui lòng đăng nhập tại trang mua hàng riêng.';
    } elseif ($row && ($row['role'] ?? '') === 'bakery_admin' && (int)$row['is_active'] === 1
        && $passwordMatches) {
        clearLoginFailures($username);
        recordLoginHistory($conn, (int)$row['id'], $row['username'], 'wrong_bakery_portal');
        $error = 'Đây là tài khoản quản lý bếp bánh. Vui lòng đăng nhập tại trang bếp bánh riêng.';
    } elseif ($row && (int)$row['is_active'] === 1 && $employeeIsActive
        && in_array($row['role'] ?? 'staff', ['admin', 'staff', 'user'], true)
        && $passwordMatches) {
        clearLoginFailures($username);
        session_regenerate_id(true);
        $_SESSION['logged_in'] = true;
        $_SESSION['user_id']   = $row['id'];
        $_SESSION['username']  = $row['username'];
        $_SESSION['role']      = $row['role'] ?? 'staff';
        $_SESSION['employee_id'] = $row['employee_id'] !== null ? (int)$row['employee_id'] : null;
        $_SESSION['must_change_password'] = (int)$row['must_change_password'];
        $_SESSION['session_version'] = (int)$row['session_version'];

        $userId = (int)$row['id'];
        $stmt = $conn->prepare("UPDATE users SET last_login_at = NOW() WHERE id = ?");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        recordLoginHistory($conn, $userId, $row['username'], 'success');

        header('Location: ' . ((int)$row['must_change_password'] === 1
            ? 'change_password.php?required=1'
            : 'index.php'));
        exit;
    } else {
        recordLoginFailure($username);
        $historyUserId = $row ? (int)$row['id'] : null;
        $inactive = $row && (!(int)$row['is_active'] || !$employeeIsActive);
        recordLoginHistory($conn, $historyUserId, $username, $inactive ? 'inactive' : 'failed');
        $error = 'Sai tài khoản hoặc mật khẩu.';
    }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" type="image/svg+xml" href="favicon.svg">
<title>Đăng nhập — GHÉ Coffee</title>
<link rel="stylesheet" href="assets/pos-theme.css?v=1">
<style>
*, *::before, *::after { box-sizing:border-box; margin:0; padding:0; }
body {
  display:grid;
  place-items:center;
  min-height:100vh;
  min-height:100dvh;
  padding:24px;
  background:var(--bg);
  color:var(--s900);
  font:14px/1.5 var(--font);
}
.login-shell {
  display:grid;
  grid-template-columns:minmax(0,1fr) minmax(0,1fr);
  width:min(100%, 860px);
  border:1px solid var(--s200);
  border-radius:var(--r-xl);
  background:var(--white);
  box-shadow:var(--sh-md);
  overflow:hidden;
}
.login-brand {
  display:flex;
  flex-direction:column;
  justify-content:center;
  align-items:flex-start;
  min-height:410px;
  padding:36px;
  background:var(--pos-ink);
  color:var(--pos-on-ink);
}
.login-brand img { width:52px; height:52px; margin-bottom:20px; }
.login-brand h1 { font:400 clamp(28px,4.3vw,44px)/1.14 var(--pos-heading); letter-spacing:-.045em; }
.login-brand p { margin-top:10px; color:var(--pos-ink-muted); }
.login-card { padding:36px; }
.login-card h2 { margin-bottom:20px; font:400 28px/1.2 var(--pos-heading); color:var(--pos-ink); }
.field { margin-bottom:14px; }
label { display:block; margin-bottom:5px; color:var(--s700); font-weight:650; }
input {
  width:100%;
  min-height:46px;
  padding:10px 12px;
  border:1px solid var(--s300);
  border-radius:var(--r-sm);
  background:var(--white);
  color:var(--s900);
  font:inherit;
}
input::placeholder { color:var(--s400); }
:focus-visible { outline:2px solid var(--p); outline-offset:2px; }
.error {
  margin-bottom:14px;
  padding:10px 12px;
  border:1px solid var(--err-bd);
  border-radius:var(--r-sm);
  background:var(--err-lt);
  color:var(--err);
}
.submit {
  width:100%;
  min-height:48px;
  border:0;
  border-radius:var(--r-sm);
  background:var(--p);
  color:#fff;
  font:650 14px var(--font);
  cursor:pointer;
}
.submit:hover { background:var(--p-dk); }
.login-links { display:grid; margin-top:18px; padding-top:10px; border-top:1px solid var(--s200); }
.login-links a { display:flex; align-items:center; min-height:38px; color:var(--p); font-size:13px; font-weight:600; text-decoration:none; }
.login-links a:hover { text-decoration:underline; }
@media screen and (max-width: 640px) {
  body { padding:14px; }
  .login-shell { grid-template-columns:minmax(0,1fr); max-width:440px; }
  .login-brand { min-height:auto; padding:22px; }
  .login-brand img { width:36px; height:36px; margin-bottom:10px; }
  .login-brand p { margin-top:5px; }
  .login-card { padding:22px; }
  .login-card h2 { font-size:23px; margin-bottom:15px; }
  input { font-size:16px; }
  .login-links a { min-height:40px; }
}
</style>
</head>
<body>
<main class="login-shell">
  <header class="login-brand">
    <img src="favicon.svg" width="52" height="52" alt="">
    <h1>GHÉ Coffee &amp; Tea</h1>
    <p>Hệ thống bán hàng</p>
  </header>

  <section class="login-card" aria-labelledby="login-heading">
    <h2 id="login-heading">Đăng nhập</h2>
    <?php if ($error): ?>
    <div class="error" role="alert"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="post" autocomplete="on">
      <?= csrf_field() ?>
      <div class="field">
        <label for="username">Tài khoản</label>
        <input type="text" id="username" name="username" autocomplete="username" autocapitalize="none"
               spellcheck="false" required value="<?= htmlspecialchars($_POST['username'] ?? '') ?>">
      </div>
      <div class="field">
        <label for="password">Mật khẩu</label>
        <input type="password" id="password" name="password" autocomplete="current-password" required>
      </div>
      <button class="submit" type="submit" name="login">Đăng nhập</button>
    </form>
    <nav class="login-links" aria-label="Khu vực khác">
      <a href="purchase_login.php">Đăng nhập khu vực Mua hàng <span aria-hidden="true">&nbsp;→</span></a>
      <a href="bakery_login.php">Đăng nhập khu vực Bakery <span aria-hidden="true">&nbsp;→</span></a>
      <a href="menu-khach.php">Xem thực đơn tại quán <span aria-hidden="true">&nbsp;→</span></a>
    </nav>
  </section>
</main>
</body>
</html>
