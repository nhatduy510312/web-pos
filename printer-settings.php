<?php
require __DIR__ . '/auth.php';
require __DIR__ . '/config.php';
requireRole(['admin', 'staff', 'user']);
?>
<!doctype html>
<html lang="vi">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Cài đặt máy in — GHÉ POS</title>
  <style>
    .windows-printers { max-width: 920px; margin: auto; }
    .printer-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 12px; }
    .printer-card summary { cursor: pointer; font-weight: 700; margin-top: 8px; }
    .printer-card select { margin-top: 10px; }
    .printer-feedback { margin-top: 10px; color: var(--s700); }
    .printer-feedback[data-error] { color: var(--err); }
    .print-pair-key { overflow-wrap: anywhere; margin-top: 10px; }
    .printer-card [data-selected-printer] { overflow-wrap: anywhere; }
    @media screen and (max-width: 640px) {
      .printer-card summary { min-height: 44px; line-height: 1.4; padding: 11px 0; }
    }
  </style>
</head>
<body>
<?php require __DIR__ . '/menu.php'; ?>
<main class="page-content windows-printers" id="windowsPrinterSetup" data-csrf="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
  <div class="page-hdr">
    <div class="page-hdr-left"><h1>🖨 Cài đặt máy in</h1><p>Chọn máy in Windows cho quầy pha chế và bếp bánh.</p></div>
  </div>
  <section class="card" style="margin-bottom:14px">
    <h2 class="section-title">Máy Windows tại quầy</h2>
    <p id="windowsPrinterConnection" role="status">Đang kiểm tra kết nối…</p>
    <div class="printer-actions">
      <button type="button" class="btn btn-secondary" id="windowsPrinterRefresh">Cập nhật danh sách</button>
      <button type="button" class="btn btn-secondary" id="windowsPrinterPair" disabled>Tạo mã ghép nối</button>
    </div>
    <div id="windowsPrinterPairResult" hidden class="print-pair-key">
      <label for="windowsPrinterKey">Dán mã này vào file thiết lập PowerShell trên máy quầy.</label>
      <input type="text" id="windowsPrinterKey" class="form-input" readonly spellcheck="false" autocomplete="off">
      <div class="printer-actions">
        <button type="button" id="windowsPrinterCopy" class="btn btn-secondary">Sao chép mã</button>
        <button type="button" id="windowsPrinterForget" class="btn btn-secondary">Ẩn mã</button>
      </div>
    </div>
    <p class="printer-feedback" id="windowsPrinterMessage" role="status"></p>
  </section>
  <div class="grid g2">
    <?php foreach (['counter' => 'quầy pha chế', 'bakery' => 'bếp bánh'] as $destination => $label): ?>
    <section class="card printer-card" data-printer-destination="<?= $destination ?>">
      <h2 class="section-title">Máy in <?= $label ?></h2>
      <p data-selected-printer>Chưa chọn máy</p>
      <details>
        <summary>Thêm hoặc đổi máy in <?= $label ?></summary>
        <select class="form-select" aria-label="Chọn máy in <?= $label ?>" disabled>
          <option value="">Chọn máy in Windows</option>
        </select>
        <div class="printer-actions">
          <button type="button" class="btn btn-primary" data-save-printer disabled>Lưu máy in</button>
        </div>
      </details>
      <div class="printer-actions">
        <button type="button" class="btn btn-secondary" data-test-printer disabled>In thử</button>
      </div>
      <p data-printer-feedback class="printer-feedback" role="status"></p>
    </section>
    <?php endforeach; ?>
  </div>
</main>
<script src="assets/pos-print-client.js?v=1" defer></script>
<script src="assets/pos-printer-settings.js?v=1" defer></script>
</body>
</html>
