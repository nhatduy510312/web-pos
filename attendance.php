<?php
include 'auth.php';
include 'config.php';
requireRole(['admin', 'staff', 'user']);
requireCsrfForFormPost();

$isAdmin = ($_SESSION['role'] ?? '') === 'admin';
$today = date('Y-m-d');
$error = '';
$success = isset($_GET['saved']) ? 'Đã lưu ca làm việc.' : (isset($_GET['deleted']) ? 'Đã xóa ca làm việc.' : '');
$userId = (int)($_SESSION['user_id'] ?? 0);
$stmt = $conn->prepare(
    "SELECT e.id, e.name, e.employee_type
     FROM users u
     JOIN employees e ON e.id = u.employee_id
     WHERE u.id = ? LIMIT 1"
);
$stmt->bind_param('i', $userId);
$stmt->execute();
$currentEmployee = $stmt->get_result()->fetch_assoc();
$employeeId = (int)($currentEmployee['id'] ?? 0);

if (isset($_POST['delete'])) {
    $attendanceId = (int)$_POST['delete'];

    if ($isAdmin) {
        $stmt = $conn->prepare("DELETE FROM attendance WHERE id = ?");
        $stmt->bind_param('i', $attendanceId);
    } elseif ($currentEmployee) {
        $stmt = $conn->prepare("DELETE FROM attendance WHERE id = ? AND employee_id = ? AND work_date >= ?");
        $stmt->bind_param('iis', $attendanceId, $employeeId, $today);
    } else {
        $stmt = null;
        $error = 'Tài khoản chưa được liên kết với nhân viên nên không thể sửa chấm công.';
    }

    if ($stmt) {
        $stmt->execute();
        if ($isAdmin || $stmt->affected_rows > 0) {
            header('Location: attendance.php?deleted=1');
            exit;
        }
        $error = 'Bạn chỉ có thể xóa ca của mình khi ngày làm chưa kết thúc.';
    }
} elseif (isset($_POST['save']) || isset($_POST['save_makeup'])) {
    $isMakeup = isset($_POST['save_makeup']);
    $attendanceEmployee = $currentEmployee;
    if ($isMakeup) {
        requireRole('admin');
        $targetId = (int)filter_var($_POST['employee_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $stmt = $conn->prepare("SELECT id, employee_type FROM employees WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $targetId);
        $stmt->execute();
        $attendanceEmployee = $stmt->get_result()->fetch_assoc();
    }

    $workDate = $_POST['work_date'] ?? '';
    $checkIn = $_POST['check_in'] ?? '';
    $checkOut = $_POST['check_out'] ?? '';
    $parsedWorkDate = is_string($workDate) && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $workDate)
        ? DateTimeImmutable::createFromFormat('!Y-m-d', $workDate)
        : false;

    if (!$attendanceEmployee) {
        $error = $isMakeup ? 'Vui lòng chọn nhân viên hợp lệ.' : 'Tài khoản chưa được liên kết với nhân viên.';
    } elseif (!$parsedWorkDate || $parsedWorkDate->format('Y-m-d') !== $workDate) {
        $error = 'Ngày làm việc không hợp lệ.';
    } elseif ($isMakeup && $workDate >= $today) {
        $error = 'Ca bù chỉ áp dụng cho ngày làm việc đã kết thúc.';
    } elseif (!$isMakeup && $workDate < $today) {
        $error = 'Ngày làm việc đã kết thúc. Bạn không thể chấm công bù.';
    } elseif (!is_string($checkIn) || !is_string($checkOut)
        || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d\z/', $checkIn)
        || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d\z/', $checkOut)) {
        $error = 'Giờ vào hoặc giờ ra không hợp lệ.';
    } else {
        $startAt = strtotime($workDate . ' ' . $checkIn);
        $endAt = strtotime($workDate . ' ' . $checkOut);

        if ($endAt <= $startAt) {
            $error = 'Giờ ra phải sau giờ vào.';
        } else {
            $attendanceEmployeeId = (int)$attendanceEmployee['id'];
            $workHours = round(($endAt - $startAt) / 3600, 2);
            $hourSalary = $attendanceEmployee['employee_type'] === 'official' ? 25000 : 20000;
            $salary = $workHours * $hourSalary;
            $stmt = $conn->prepare(
                "INSERT INTO attendance(employee_id, work_date, check_in, check_out, work_hours, salary)
                 VALUES(?, ?, ?, ?, ?, ?)"
            );
            $stmt->bind_param('isssdd', $attendanceEmployeeId, $workDate, $checkIn, $checkOut, $workHours, $salary);
            $stmt->execute();
            header('Location: attendance.php?saved=1');
            exit;
        }
    }
}

if ($isAdmin) {
    $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
    $employees = $conn->query("SELECT id, name FROM employees ORDER BY name, id");
    $list = $conn->query(
        "SELECT a.*, e.name AS emp_name, e.employee_type
         FROM attendance a
         LEFT JOIN employees e ON a.employee_id = e.id
         ORDER BY a.work_date DESC, a.id DESC"
    );
} elseif ($currentEmployee) {
    $stmt = $conn->prepare(
        "SELECT a.*, e.name AS emp_name, e.employee_type
         FROM attendance a
         JOIN employees e ON a.employee_id = e.id
         WHERE a.employee_id = ?
         ORDER BY a.work_date DESC, a.id DESC"
    );
    $stmt->bind_param('i', $employeeId);
    $stmt->execute();
    $list = $stmt->get_result();
} else {
    $list = null;
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" type="image/svg+xml" href="favicon.svg">
<title>Chấm công — GHÉ Coffee</title>
</head>
<body>
<?php include 'menu.php'; ?>
<div class="page-content">

  <div class="page-hdr">
    <div class="page-hdr-left">
      <h1>Chấm công</h1>
      <p><?= $isAdmin ? 'Quản lý giờ làm việc của tất cả nhân viên' : 'Chỉ ghi nhận và xem giờ làm việc của chính bạn' ?></p>
    </div>
    <?php if ($isAdmin): ?>
    <a href="salary_report.php" class="btn btn-secondary btn-sm">💰 Xem báo cáo lương</a>
    <?php endif; ?>
  </div>

  <?php if ($error): ?>
  <div class="alert alert-err" style="margin-bottom:14px;">⚠️ <?= htmlspecialchars($error) ?></div>
  <?php endif; ?>
  <?php if ($success): ?>
  <div class="alert alert-ok" style="margin-bottom:14px;">✅ <?= htmlspecialchars($success) ?></div>
  <?php endif; ?>

  <?php if (!$isAdmin && !$currentEmployee): ?>
  <div class="alert alert-warn">
    ⚠️ Tài khoản này chưa được liên kết với hồ sơ nhân viên. Vui lòng nhờ admin vào mục Tài khoản để tạo tài khoản Nhân viên POS riêng.
  </div>
  <?php endif; ?>
  <?php if ($currentEmployee): ?>
  <div class="card" style="margin-bottom:14px;">
    <div class="section-title">Chấm công cho <?= htmlspecialchars($currentEmployee['name']) ?></div>
    <p class="text-muted text-sm" style="margin-bottom:12px;">Khi ngày làm kết thúc, hệ thống sẽ khóa chấm công cho ngày đó.</p>
    <form method="post">
      <?= csrf_field() ?>
      <div class="form-row">
        <div class="form-group">
          <label class="form-label" for="attendance-date">Ngày làm</label>
          <input type="date" id="attendance-date" name="work_date" class="form-input" value="<?= $today ?>" min="<?= $today ?>" required>
        </div>
        <div class="form-group">
          <label class="form-label" for="attendance-check-in">Giờ vào</label>
          <input type="time" id="attendance-check-in" name="check_in" class="form-input" required>
        </div>
        <div class="form-group">
          <label class="form-label" for="attendance-check-out">Giờ ra</label>
          <input type="time" id="attendance-check-out" name="check_out" class="form-input" required>
        </div>
        <button type="submit" name="save" class="btn btn-primary">Lưu ca</button>
      </div>
    </form>
  </div>
  <?php endif; ?>

  <?php if ($isAdmin): ?>
  <div class="card" style="margin-bottom:14px;">
    <div class="section-title">Thêm ca bù cho nhân viên</div>
    <form method="post">
      <?= csrf_field() ?>
      <div class="form-row">
        <div class="form-group" style="flex:2;">
          <label class="form-label" for="makeup-employee">Nhân viên</label>
          <select id="makeup-employee" name="employee_id" class="form-select" required>
            <option value="">Chọn nhân viên</option>
            <?php while ($employee = $employees->fetch_assoc()): ?>
            <option value="<?= (int)$employee['id'] ?>"><?= htmlspecialchars($employee['name']) ?></option>
            <?php endwhile; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label" for="makeup-date">Ngày làm</label>
          <input type="date" id="makeup-date" name="work_date" class="form-input" value="<?= $yesterday ?>" max="<?= $yesterday ?>" required>
        </div>
        <div class="form-group">
          <label class="form-label" for="makeup-check-in">Giờ vào</label>
          <input type="time" id="makeup-check-in" name="check_in" class="form-input" required>
        </div>
        <div class="form-group">
          <label class="form-label" for="makeup-check-out">Giờ ra</label>
          <input type="time" id="makeup-check-out" name="check_out" class="form-input" required>
        </div>
        <button type="submit" name="save_makeup" class="btn btn-primary">Lưu ca bù</button>
      </div>
    </form>
  </div>
  <?php endif; ?>

  <?php if ($isAdmin || $currentEmployee): ?>
  <div class="tbl-wrap">
    <table class="tbl" data-pos-cards>
      <thead>
        <tr>
          <th>Ngày</th>
          <?php if ($isAdmin): ?><th>Nhân viên</th><?php endif; ?>
          <th>Loại</th>
          <th>Giờ vào</th>
          <th>Giờ ra</th>
          <th class="text-right">Số giờ</th>
          <th>Thao tác</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$list || $list->num_rows === 0): ?>
        <tr><td colspan="<?= $isAdmin ? 7 : 6 ?>"><div class="empty-state"><div class="empty-state-icon">🕒</div>Chưa có dữ liệu chấm công</div></td></tr>
        <?php else: while ($row = $list->fetch_assoc()): ?>
        <tr>
          <td class="fw-600"><?= date('d/m/Y', strtotime($row['work_date'])) ?></td>
          <?php if ($isAdmin): ?><td><?= htmlspecialchars($row['emp_name'] ?? '—') ?></td><?php endif; ?>
          <td>
            <?php if ($row['employee_type'] === 'official'): ?>
            <span class="badge badge-green">Chính thức</span>
            <?php else: ?>
            <span class="badge badge-yellow">Thử việc</span>
            <?php endif; ?>
          </td>
          <td><?= substr($row['check_in'], 0, 5) ?></td>
          <td><?= substr($row['check_out'], 0, 5) ?></td>
          <td class="text-right"><?= number_format($row['work_hours'], 1) ?>h</td>
          <td>
            <?php if (!$isAdmin && $row['work_date'] < $today): ?>
            <span class="badge badge-gray">Đã khóa</span>
            <?php else: ?>
            <form method="post" onsubmit="return confirm('Xóa ca này?')" style="margin:0;">
              <?= csrf_field() ?>
              <button type="submit" name="delete" value="<?= (int)$row['id'] ?>" class="btn btn-sm btn-danger" aria-label="Xóa ca">🗑</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
        <?php endwhile; endif; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

</div>
</body>
</html>
