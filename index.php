<?php
include 'auth.php';
include 'config.php';

$products = $conn->query("
    SELECT p.*, c.name AS category_name
    FROM products p
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE p.status = 1
    ORDER BY
        c.name,
        CASE
            WHEN LOWER(TRIM(c.name))='bakery' AND p.name REGEXP '^[0-9]+[.]' THEN 0
            ELSE 1
        END,
        CASE
            WHEN LOWER(TRIM(c.name))='bakery' AND p.name REGEXP '^[0-9]+[.]'
                THEN CAST(SUBSTRING_INDEX(p.name, '.', 1) AS UNSIGNED)
            ELSE p.sort_order
        END,
        p.sort_order,
        p.name
");
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<link rel="icon" type="image/svg+xml" href="favicon.svg">
<title>POS — GHÉ Coffee</title>
<style>
/* ════════════════════════════════
   DESKTOP: 3-column grid
   ════════════════════════════════ */
.pos-wrap {
  display: grid;
  grid-template-columns: clamp(148px, 13vw, 190px) minmax(0, 1fr) clamp(285px, 24vw, 350px);
  gap: 16px;
  padding: 16px clamp(12px, 2vw, 30px);
  height: calc(100vh - var(--pos-nav-height));
  height: calc(100dvh - var(--pos-nav-height));
  overflow: hidden;
}

/* ── Tables column ── */
.col-tables {
  background: var(--white);
  border-radius: var(--r-lg);
  border: 1px solid var(--s200);
  box-shadow: var(--sh);
  overflow-y: auto;
  padding: 14px 12px;
  scrollbar-width: thin;
  scrollbar-color: var(--s200) transparent;
}
.pos-panel-heading { font: 400 21px/1.2 var(--pos-heading); color: var(--pos-ink); }
.col-tables-hdr { margin-bottom: 14px; padding-inline: 2px; }
.table-btn {
  width: 100%; border-radius: var(--r-sm);
  padding: 10px 12px; margin-bottom: 7px;
  cursor: pointer; text-align: left;
  border: 1px solid var(--s200); transition: var(--tr);
  user-select: none; font-family: inherit; min-width: 0;
}
.tbl-name, .tbl-badge, .tbl-cust { display: block; overflow-wrap: anywhere; }
.tbl-empty { background: var(--s50); color: var(--s700); }
.tbl-empty:hover { border-color: var(--p-bd); }
.tbl-occupied { background: var(--warn-lt); color: var(--warn); border-color: var(--warn-bd); }
.tbl-occupied:hover { border-color: var(--warn); }
.table-btn.selected { border-color: var(--p); box-shadow: inset 0 0 0 1px var(--p); }
.tbl-name  { font-size: 13px; font-weight: 700; }
.tbl-badge { font-size: 12px; margin-top: 3px; font-weight: 500; }
.tbl-cust  { font-size: 11px; margin-top: 2px; }

/* ── Products column ── */
.col-products {
  display: flex; flex-direction: column; gap: 10px; overflow: hidden; min-height: 0;
}
.catalog-tools { display:grid; gap:10px; flex-shrink:0; }
.catalog-tools .pos-panel-heading { margin: 2px 0; }
.prod-toolbar { display: flex; gap: 8px; flex-shrink: 0; }
.prod-search {
  flex: 1; min-width: 0; padding: 9px 14px;
  border: 1px solid var(--s300); border-radius: var(--r-sm);
  font-size: 14px; min-height: 44px; outline: none; background: var(--white);
  transition: var(--tr); font-family: var(--font);
}
.prod-search:focus { border-color: var(--p); box-shadow: 0 0 0 3px var(--p-lt); }
.cat-pills {
  display: flex; gap: 6px; flex-wrap: nowrap;
  overflow-x: auto; flex-shrink: 0; padding: 1px 0 6px;
  scrollbar-width: thin; scrollbar-color: var(--s300) transparent;
}
.cat-pill {
  flex-shrink: 0; font-size: 12px; font-weight: 600;
  padding: 7px 12px; border-radius: var(--r-sm);
  background: var(--white); color: var(--s500);
  border: 1px solid var(--s200); cursor: pointer; transition: var(--tr);
  white-space: nowrap;
}
.cat-pill:hover { background: var(--s100); color: var(--s700); }
.cat-pill.active { background: var(--p); color: #fff; border-color: var(--p); }
.prod-grid {
  display: grid;
  align-content: start;
  grid-template-columns: repeat(auto-fill, minmax(145px, 1fr));
  gap: 8px; overflow-y: auto; padding-right: 2px;
  scrollbar-width: thin; scrollbar-color: var(--s200) transparent;
}
.prod-card {
  position: relative; display: flex; flex-direction: column; align-items: flex-start;
  justify-content: space-between; gap: 8px; min-height: 78px;
  background: var(--white); border: 1px solid var(--s200);
  border-radius: var(--r-md); padding: 12px;
  cursor: pointer; transition: var(--tr); text-align: left; user-select: none;
  font-family: inherit; min-width: 0; overflow-wrap: anywhere;
}
.prod-card[hidden] { display: none; }
.prod-name, .prod-price { display: block; }
.prod-add { position:absolute; right:9px; bottom:9px; display:grid; place-items:center; width:22px; height:22px; border-radius:6px; background:var(--p-lt); color:var(--p); font-size:16px; }
.prod-empty { grid-column: 1 / -1; padding: 20px 8px; text-align: center; color: var(--s500); }
.prod-card:hover { border-color: var(--p); background: var(--p-lt); }
.prod-card:active { background: var(--p-bd); }
.prod-name  { font-size: 13px; font-weight: 650; color: var(--s900); line-height: 1.35; }
.prod-price { font-size: 14px; font-weight: 700; color: var(--p); padding-right: 24px; }
.cat-label { font-size: 13px; font-weight: 700; color: var(--s700); padding: 5px 0; border-bottom: 1px solid var(--s200); grid-column: 1/-1; }

/* ── Cart column ── */
.col-cart {
  background: var(--white); border-radius: var(--r-lg);
  border: 1px solid var(--s200); box-shadow: var(--sh);
  display: flex; flex-direction: column; overflow: auto;
}
.cart-hdr {
  padding: 14px 16px 10px;
  border-bottom: 1px solid var(--s200); flex-shrink: 0;
}
.customer-input {
  width: 100%; padding: 7px 10px; font-size: 12.5px;
  border: 1px solid var(--s200); border-radius: var(--r-sm);
  margin-top: 8px; outline: none; font-family: var(--font); transition: var(--tr);
}
.customer-input:focus { border-color: var(--p); box-shadow: 0 0 0 3px var(--p-lt); }
.customer-input::placeholder { color: var(--s400); }
.cart-items { flex: 1; min-height: 100px; overflow-y: auto; padding: 0 14px; scrollbar-width: thin; }
.cart-item { padding: 10px 0; border-bottom: 1px solid var(--s100); }
.cart-item:last-child { border-bottom: none; }
.cart-item-name { font-size: 13px; font-weight: 600; color: var(--s900); }
.cart-item-note {
  width: 100%; margin-top: 5px; padding: 5px 8px; font-size: 12px;
  border: 1px solid var(--s200); border-radius: var(--r-xs);
  color: var(--s700); outline: none; font-family: var(--font);
  background: var(--s50); transition: var(--tr);
}
.cart-item-note:focus { border-color: var(--p); background: var(--white); }
.cart-item-note::placeholder { color: var(--s400); }
.cart-item-row { display: flex; align-items: center; justify-content: space-between; margin-top: 6px; gap: 6px; }
.qty-ctrl { display: flex; align-items: center; gap: 4px; background: var(--s100); border-radius: 999px; padding: 2px; }
.qty-btn {
  width: 28px; height: 28px; border: none; border-radius: 50%;
  background: var(--white); font-size: 16px; font-weight: 700;
  display: flex; align-items: center; justify-content: center;
  cursor: pointer; color: var(--s700); box-shadow: var(--sh-sm); transition: var(--tr);
}
.qty-btn:hover { background: var(--p); color: #fff; }
.qty-num { font-size: 13px; font-weight: 700; min-width: 22px; text-align: center; color: var(--s900); }
.cart-item-price { font-size: 13px; font-weight: 600; color: var(--s700); }
.cart-empty { display: grid; place-items: center; min-height: 100px; color: var(--s500); font-size: 13px; }
.cart-footer { border-top: 1px solid var(--s200); padding: 10px 14px 14px; flex-shrink: 0; }
.total-row { display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 8px; }
.total-label { font-size: 12px; font-weight: 600; color: var(--s500); text-transform: uppercase; letter-spacing: .04em; }
.total-value { font-size: 22px; font-weight: 700; color: var(--p); letter-spacing: -.02em; }
.discount-row { display: flex; gap: 6px; margin-bottom: 6px; align-items: center; }
.discount-row select {
  flex: 1; padding: 7px 10px; font-size: 12px;
  border: 1px solid var(--s200); border-radius: var(--r-sm);
  outline: none; font-family: var(--font); appearance: none; background: var(--s50); cursor: pointer;
}
.discount-row input {
  width: 90px; padding: 7px 10px; font-size: 12px;
  border: 1px solid var(--s200); border-radius: var(--r-sm);
  text-align: right; outline: none; font-family: var(--font); background: var(--s50);
}
.discount-row select:focus, .discount-row input:focus { border-color: var(--p); background: var(--white); }
.discount-info { display: flex; justify-content: space-between; font-size: 12px; color: var(--s500); margin-bottom: 6px; }
.discount-info .d-val { color: var(--err); font-weight: 600; }
.final-total { display: flex; justify-content: space-between; align-items: baseline; gap:8px; padding: 10px 12px; background: var(--p-lt); border-radius: var(--r-sm); margin-bottom: 10px; }
.final-total-label { font-size: 13px; font-weight: 700; color: var(--p); }
.final-total-val { font-size: 20px; font-weight: 700; color: var(--p); letter-spacing: -.02em; }
.pay-methods { display: flex; gap: 5px; margin-bottom: 8px; }
.pay-method { flex: 1; padding: 7px 4px; text-align: center; font-size: 12px; font-weight: 600; border-radius: var(--r-sm); background: var(--s100); color: var(--s500); border: 2px solid transparent; cursor: pointer; transition: var(--tr); user-select: none; }
.pay-method.active { background: var(--p-lt); color: var(--p); border-color: var(--p); }
.pay-section { margin-bottom: 8px; }
.pay-input { width: 100%; padding: 8px 11px; font-size: 13px; border: 1px solid var(--s200); border-radius: var(--r-sm); outline: none; text-align: right; font-weight: 600; font-family: var(--font); background: var(--s50); transition: var(--tr); }
.pay-input:focus { border-color: var(--p); background: var(--white); box-shadow: 0 0 0 3px var(--p-lt); }
.pay-input::placeholder { text-align: left; font-weight: 400; color: var(--s400); }
.change-box { display: flex; justify-content: space-between; align-items: center; padding: 7px 10px; background: var(--ok-lt); border-radius: var(--r-sm); margin-bottom: 8px; font-size: 12px; }
.change-box .c-label { color: var(--ok); font-weight: 600; }
.change-box .c-val { font-size: 15px; font-weight: 700; color: var(--ok); }
.pay-row { display: flex; gap: 6px; margin-bottom: 6px; }
.pay-row label { font-size: 12px; color: var(--s500); font-weight: 600; margin-bottom: 4px; display: block; }
.pay-row > div { flex: 1; min-width: 0; }
.checkout-btn {
  width: 100%; padding: 13px; background: var(--p); color: #fff;
  font-size: 15px; font-weight: 700; border: none; border-radius: var(--r-md);
  cursor: pointer; transition: var(--tr); font-family: var(--font); letter-spacing: .01em;
}
.checkout-btn:hover { background: var(--p-dk); }
.checkout-btn:active { transform: scale(.99); }

/* ════════════════════════════════
   MOBILE: tab-based layout
   ════════════════════════════════ */
.mob-tab-bar { display: none; }

@media screen and (max-width: 900px) {
  /* Reset desktop layout */
  .pos-wrap {
    display: block;
    height: auto;
    overflow: visible;
    padding: 12px 12px calc(72px + env(safe-area-inset-bottom, 0px));
  }

  /* Each column becomes a panel, hidden by default */
  .col-tables,
  .col-products,
  .col-cart {
    display: none;
    border-radius: var(--r-lg);
    height: auto;
    overflow: visible;
    max-height: none;
  }

  /* Active panel is shown */
  .col-tables.mob-active,
  .col-products.mob-active,
  .col-cart.mob-active  { display: flex; flex-direction: column; }

  .col-tables.mob-active { display: block; }
  .catalog-tools { position:sticky; top:var(--pos-nav-height); z-index:10; background:var(--bg); padding-block:5px; }

  /* Products grid: 2 cols on mobile */
  .prod-grid {
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 145px), 1fr));
    overflow-y: visible;
    max-height: none;
  }

  .cart-items { overflow: visible; }

  /* Tab bar at bottom */
  .mob-tab-bar {
    display: flex;
    position: fixed;
    bottom: 0; left: 0; right: 0;
    background: var(--white);
    border-top: 1px solid var(--s200);
    box-shadow: 0 -4px 16px rgba(0,0,0,.08);
    z-index: 200;
    gap:6px;
    padding: 6px max(8px, env(safe-area-inset-right, 0px)) calc(6px + env(safe-area-inset-bottom, 0px)) max(8px, env(safe-area-inset-left, 0px));
  }
  .mob-tab {
    flex: 1; display: flex;
    align-items: center; justify-content: center;
    gap: 4px; min-height:44px; padding: 8px 4px;
    font-size: 13px; font-weight: 650; color: var(--s700);
    cursor: pointer; transition: var(--tr); position: relative;
    border: none; border-radius: var(--r-sm); background: none; font-family: var(--font);
  }
  .mob-tab.active { background: var(--p); color: #fff; }
  .mob-tab-badge {
    background: var(--pos-accent); color: var(--pos-ink);
    font-size: 10px; font-weight: 700;
    min-width: 16px; height: 16px;
    border-radius: 999px; display: none;
    align-items: center; justify-content: center;
    padding: 0 4px;
  }
  .mob-tab-badge.show { display: flex; }

  /* Bigger touch targets on mobile */
  .qty-btn { width: 44px; height: 44px; font-size: 18px; }
  .cat-pill, .pay-method { min-height: 44px; }
  .pos-wrap :is(input, select) { font-size: 16px; min-height: 44px; }
  .prod-card { padding: 11px; }
  .checkout-btn { padding: 15px; font-size: 16px; }

  /* Table grid: 2 cols */
  .col-tables { padding: 12px; }
  .table-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 132px), 1fr)); gap: 8px; }
  .table-btn { margin: 0; min-height: 64px; }
}
</style>
</head>
<body>
<?php include 'menu.php'; ?>

<!-- Mobile tab bar -->
<div class="mob-tab-bar" role="group" aria-label="Khu vực bán hàng">
  <button class="mob-tab active" id="tabTables" type="button" aria-controls="colTables" aria-pressed="true" onclick="mobTab('tables')">
    Bàn
  </button>
  <button class="mob-tab" id="tabProducts" type="button" aria-controls="colProducts" aria-pressed="false" onclick="mobTab('products')">
    Thực đơn
  </button>
  <button class="mob-tab" id="tabCart" type="button" aria-controls="colCart" aria-pressed="false" onclick="mobTab('cart')">
    Đơn hàng <span id="cartTabBadge" class="mob-tab-badge"></span>
  </button>
</div>

<main class="pos-wrap" aria-label="Bán hàng">

  <!-- ── Tables ── -->
  <div class="col-tables mob-active" id="colTables">
    <h2 class="col-tables-hdr pos-panel-heading">Bàn</h2>
    <div class="table-grid" id="tableGrid">
      <?php
      include 'inc_tables.php';
      renderTablesHtml($conn);
      ?>
    </div>
  </div>

  <!-- ── Products ── -->
  <div class="col-products" id="colProducts">
    <div class="catalog-tools">
      <h2 class="pos-panel-heading">Thực đơn</h2>
      <div class="prod-toolbar">
        <input type="search" id="search" class="prod-search" aria-label="Tìm món" placeholder="Tìm món theo tên">
      </div>

      <div class="cat-pills" id="catPills" role="group" aria-label="Nhóm món">
        <button type="button" class="cat-pill active" data-cat="all" aria-pressed="true">Tất cả</button>
        <?php
        $cats = $conn->query("SELECT * FROM categories ORDER BY name");
        while ($cat = $cats->fetch_assoc()):
        ?>
        <button type="button" class="cat-pill" data-cat="<?= (int)$cat['id'] ?>" aria-pressed="false">
          <?= htmlspecialchars($cat['name']) ?>
        </button>
        <?php endwhile; ?>
      </div>
    </div>

    <div class="prod-grid" id="prodGrid">
      <?php
      $curCat = '';
      while ($row = $products->fetch_assoc()):
        if ($curCat !== $row['category_name']) {
          $curCat = $row['category_name'];
          echo '<div class="cat-label" data-cat="' . (int)$row['category_id'] . '">' . htmlspecialchars($curCat) . '</div>';
        }
      ?>
      <button type="button" class="prod-card product-item"
              data-cat="<?= (int)$row['category_id'] ?>"
              data-name="<?= htmlspecialchars($row['name'], ENT_QUOTES) ?>"
              onclick="addItem(<?= (int)$row['id'] ?>)">
        <span class="prod-name"><?= htmlspecialchars($row['name']) ?></span>
        <span class="prod-price money"><?= number_format($row['price'], 0, ',', '.') ?>đ</span>
        <span class="prod-add" aria-hidden="true">+</span>
      </button>
      <?php endwhile; ?>
      <p class="prod-empty" id="prodEmpty" role="status" hidden>Không tìm thấy món phù hợp.</p>
    </div>
  </div>

  <!-- ── Cart ── -->
  <div class="col-cart" id="colCart">
    <div class="cart-hdr">
      <div class="flex-b">
        <h2 class="pos-panel-heading">Đơn hàng</h2>
        <span id="tableLabel" class="badge badge-gray">Chưa chọn bàn</span>
      </div>
      <input type="text" id="customerName" class="customer-input"
             aria-label="Tên khách" placeholder="Tên khách" oninput="saveCustomerName()">
    </div>

    <div class="cart-items" id="cartItems">
      <div class="cart-empty">Chưa có món nào</div>
    </div>

    <div class="cart-footer">
      <div class="total-row">
        <span class="total-label">Tổng</span>
        <span class="total-value money" id="total">0đ</span>
      </div>

      <div class="discount-row">
        <select id="discountType" aria-label="Kiểu giảm giá" onchange="calcDiscount()">
          <option value="amount">Giảm theo số tiền</option>
          <option value="percent">Giảm theo %</option>
        </select>
        <input type="number" id="discountValue" min="0" inputmode="decimal" aria-label="Mức giảm giá" placeholder="0" oninput="calcDiscount()">
      </div>
      <div class="discount-info">
        <span>Giảm giá</span>
        <span class="d-val money" id="discountAmt">0đ</span>
      </div>
      <div class="final-total">
        <span class="final-total-label">Thanh toán</span>
        <span class="final-total-val money" id="finalTotal">0đ</span>
      </div>

      <div class="pay-methods">
        <button type="button" class="pay-method active" data-val="cash" aria-pressed="true" onclick="selectPay('cash')">Tiền mặt</button>
        <button type="button" class="pay-method" data-val="bank" aria-pressed="false" onclick="selectPay('bank')">Chuyển khoản</button>
        <button type="button" class="pay-method" data-val="mixed" aria-pressed="false" onclick="selectPay('mixed')">Hỗn hợp</button>
      </div>

      <div class="pay-section" id="cashSection">
        <input type="text" id="cashReceived" class="pay-input"
               inputmode="numeric" data-money-input aria-label="Tiền khách đưa" placeholder="Tiền khách đưa">
        <div class="change-box mt-8">
          <span class="c-label">Tiền thừa</span>
          <span class="c-val money" id="changeAmt">0đ</span>
        </div>
      </div>

      <div class="pay-section" id="mixedSection" style="display:none">
        <div class="pay-row">
          <div>
            <label for="mixedCash">Tiền mặt</label>
            <input type="text" id="mixedCash" class="pay-input" inputmode="numeric" data-money-input placeholder="0">
          </div>
          <div>
            <label for="mixedBank">Chuyển khoản</label>
            <input type="text" id="mixedBank" class="pay-input" inputmode="numeric" data-money-input placeholder="0">
          </div>
        </div>
      </div>

      <button class="checkout-btn" onclick="checkout()">Thanh toán ›</button>
    </div>
  </div>

</main>

<script>
const CSRF = '<?= csrf_token() ?>';
let tableId = null;
let orderId = null;
let payMode = 'cash';
const isMobile = () => window.matchMedia('(max-width: 900px)').matches;

/* ── Mobile tabs ── */
function mobTab(tab) {
  const activeId = 'tab' + tab.charAt(0).toUpperCase() + tab.slice(1);
  document.querySelectorAll('.mob-tab').forEach(button => {
    const active = button.id === activeId;
    button.classList.toggle('active', active);
    button.setAttribute('aria-pressed', String(active));
  });
  document.getElementById('colTables').classList.toggle('mob-active', tab === 'tables');
  document.getElementById('colProducts').classList.toggle('mob-active', tab === 'products');
  document.getElementById('colCart').classList.toggle('mob-active', tab === 'cart');
  window.scrollTo(0, 0);
}

/* ── Helpers ── */
function esc(s) {
  const d = document.createElement('div');
  d.textContent = s ?? '';
  return d.innerHTML;
}
function fmt(n)  { return Number(n).toLocaleString('vi-VN'); }
function parseMoney(s) { return parseFloat(String(s).replace(/\./g,'').replace(/,/g,'')) || 0; }
function $id(id) { return document.getElementById(id); }

/* ── Update cart tab badge ── */
function updateCartBadge(count) {
  const badge = $id('cartTabBadge');
  if (!badge) return;
  badge.textContent = count > 0 ? count : '';
  badge.classList.toggle('show', count > 0);
}

/* ── Table selection ── */
function showSelectedTable() {
  document.querySelectorAll('.table-btn').forEach(button => {
    const selected = button.id === 'table_' + tableId;
    button.classList.toggle('selected', selected);
    button.setAttribute('aria-pressed', String(selected));
  });
}

function selectTable(id) {
  tableId = id;
  showSelectedTable();
  const tableName = $id('table_' + id)?.querySelector('.tbl-name');
  $id('tableLabel').textContent = tableName?.textContent ?? ('Bàn ' + id);
  $id('tableLabel').className = 'badge badge-blue';

  fetch('api_order.php?action=get_or_create&table_id=' + id)
    .then(r => r.json())
    .then(d => {
      orderId = d.order_id;
      renderCart();
      // On mobile: switch to products tab after selecting a table
      if (isMobile()) mobTab('products');
    });
}

function refreshTables() {
  fetch('table_status.php?v=' + Date.now())
    .then(r => r.text())
    .then(html => {
      $id('tableGrid').innerHTML = html;
      showSelectedTable();
    });
}

/* ── Add item ── */
function addItem(pid) {
  if (!tableId) {
    if (isMobile()) {
      alert('Chọn bàn trước (tab Bàn)');
      mobTab('tables');
    } else {
      alert('Vui lòng chọn bàn trước');
    }
    return;
  }

  const doAdd = () => {
    fetch('api_order.php?action=add_item', {
      method: 'POST',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({ order_id: orderId, product_id: pid, csrf_token: CSRF })
    }).then(r => r.json()).then(() => { renderCart(); refreshTables(); });
  };

  if (!orderId) {
    fetch('api_order.php?action=create_order', {
      method: 'POST',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({ table_id: tableId, csrf_token: CSRF })
    }).then(r => r.json()).then(d => { orderId = d.order_id; doAdd(); });
  } else {
    doAdd();
  }
}

/* ── Render cart ── */
function renderCart() {
  if (!orderId) {
    $id('cartItems').innerHTML = '<div class="cart-empty">Chưa có món nào</div>';
    $id('total').textContent = '0đ';
    $id('customerName').value = '';
    updateCartBadge(0);
    calcDiscount();
    return;
  }

  fetch('api_order.php?action=load&order_id=' + orderId)
    .then(r => r.json())
    .then(data => {
      $id('customerName').value = data.customer_name || '';

      if (!data.items.length) {
        $id('cartItems').innerHTML = '<div class="cart-empty">Chưa có món nào</div>';
        updateCartBadge(0);
      } else {
        $id('cartItems').innerHTML = data.items.map(item => `
          <div class="cart-item">
            <div class="cart-item-name">${esc(item.name)}</div>
            <input class="cart-item-note" type="text"
                   aria-label="Ghi chú món" placeholder="Ghi chú..."
                   value="${esc(item.note ?? '')}"
                   onchange="updateNote(${item.id},this.value)">
            <div class="cart-item-row">
              <div class="qty-ctrl">
                <button type="button" class="qty-btn" aria-label="Giảm số lượng" onclick="updateQty(${item.id},'minus')">−</button>
                <span class="qty-num">${item.qty}</span>
                <button type="button" class="qty-btn" aria-label="Tăng số lượng" onclick="updateQty(${item.id},'plus')">+</button>
              </div>
              <span class="cart-item-price money">${fmt(item.qty * item.unit_price)}đ</span>
            </div>
          </div>
        `).join('');
        const totalQty = data.items.reduce((s, i) => s + i.qty, 0);
        updateCartBadge(totalQty);
      }

      $id('total').textContent = fmt(data.total) + 'đ';
      calcDiscount();
    });
}

/* ── Qty / Note ── */
function updateQty(itemId, mode) {
  fetch('api_order.php?action=update_qty', {
    method: 'POST',
    headers: {'Content-Type': 'application/json'},
    body: JSON.stringify({ item_id: itemId, mode, csrf_token: CSRF })
  }).then(r => r.json()).then(() => { renderCart(); refreshTables(); });
}

function updateNote(itemId, note) {
  fetch('api_order.php?action=update_note', {
    method: 'POST',
    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
    body: 'item_id=' + itemId + '&note=' + encodeURIComponent(note) + '&csrf_token=' + encodeURIComponent(CSRF)
  });
}

function saveCustomerName() {
  if (!orderId) return;
  const name = $id('customerName').value;
  fetch('api_order.php?action=update_customer', {
    method: 'POST',
    headers: {'Content-Type': 'application/json'},
    body: JSON.stringify({ order_id: orderId, customer_name: name, csrf_token: CSRF })
  }).then(r => r.json()).then(refreshTables);
}

/* ── Payment ── */
function selectPay(mode) {
  payMode = mode;
  document.querySelectorAll('.pay-method').forEach(e => {
    e.classList.toggle('active', e.dataset.val === mode);
    e.setAttribute('aria-pressed', String(e.dataset.val === mode));
  });
  $id('cashSection').style.display  = mode === 'cash'  ? 'block' : 'none';
  $id('mixedSection').style.display = mode === 'mixed' ? 'block' : 'none';
}

function calcDiscount() {
  const raw   = parseMoney($id('total').textContent);
  const type  = $id('discountType').value;
  const val   = parseFloat($id('discountValue').value) || 0;
  let disc    = type === 'percent' ? raw * val / 100 : val;
  if (disc > raw) disc = raw;
  const final = raw - disc;
  $id('discountAmt').textContent = fmt(Math.round(disc)) + 'đ';
  $id('finalTotal').textContent  = fmt(Math.round(final)) + 'đ';
}

function calcChange() {
  const total = parseMoney($id('finalTotal').textContent);
  const input = $id('cashReceived');
  const recv  = input.validity.valid ? parseMoney(input.value) : 0;
  $id('changeAmt').textContent = fmt(Math.max(0, recv - total)) + 'đ';
}
$id('cashReceived').addEventListener('pos-money-input', calcChange);

/* ── Search & filter ── */
function removeAccents(s) {
  return s.normalize('NFD').replace(/[\u0300-\u036f]/g,'')
          .replace(/đ/g,'d').replace(/Đ/g,'D').toLowerCase();
}
let activeCategory = 'all';
const productButtons = document.querySelectorAll('.product-item');
const categoryLabels = document.querySelectorAll('.cat-label');
const categoryButtons = document.querySelectorAll('.cat-pill');

function filterProducts() {
  const keyword = removeAccents($id('search').value.trim());
  const visibleCategories = new Set();
  productButtons.forEach(button => {
    const inCategory = activeCategory === 'all' || button.dataset.cat === activeCategory;
    const matches = inCategory && removeAccents(button.dataset.name).includes(keyword);
    button.hidden = !matches;
    if (matches) visibleCategories.add(button.dataset.cat);
  });
  categoryLabels.forEach(label => { label.hidden = !visibleCategories.has(label.dataset.cat); });
  $id('prodEmpty').hidden = visibleCategories.size > 0;
}
$id('search').addEventListener('input', filterProducts);
categoryButtons.forEach(button => button.addEventListener('click', () => {
  activeCategory = button.dataset.cat;
  categoryButtons.forEach(candidate => {
    candidate.classList.toggle('active', candidate === button);
    candidate.setAttribute('aria-pressed', String(candidate === button));
  });
  filterProducts();
}));
filterProducts();

/* ── Checkout ── */
function checkout() {
  if (!orderId) {
    alert('Vui lòng chọn bàn trước');
    if (isMobile()) mobTab('tables');
    return;
  }

  const raw  = parseMoney($id('total').textContent);
  const type = $id('discountType').value;
  const dVal = parseFloat($id('discountValue').value) || 0;
  let disc   = type === 'percent' ? raw * dVal / 100 : dVal;
  if (disc > raw) disc = raw;
  const total = raw - disc;

  let cash = 0, bank = 0;
  if (payMode === 'cash') {
    if (!$id('cashReceived').reportValidity()) return;
    cash = total;
  }
  else if (payMode === 'bank') { bank = total; }
  else {
    const cashInput = $id('mixedCash');
    const bankInput = $id('mixedBank');
    if (!cashInput.reportValidity() || !bankInput.reportValidity()) return;
    cash = parseMoney(cashInput.value);
    bank = parseMoney(bankInput.value);
    if (cash + bank < total) { alert('Chưa đủ số tiền thanh toán'); return; }
  }

  fetch('checkout_v3.php', {
    method: 'POST',
    headers: {'Content-Type': 'application/json'},
    body: JSON.stringify({
      order_id: orderId, payment_method: payMode,
      cash_amount: cash, bank_amount: bank,
      discount_type: type, discount_value: dVal,
      discount_amount: Math.round(disc), csrf_token: CSRF
    })
  })
  .then(r => r.json())
  .then(d => {
    if (d.success) window.location.href = 'receipt.php?id=' + d.order_id;
    else alert('Lỗi: ' + (d.message || 'Không thể thanh toán'));
  })
  .catch(() => alert('Lỗi kết nối'));
}
</script>
</body>
</html>
