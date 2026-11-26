<!-- Header -->
<div class="center">
  <div class="shop-name">GHÉ COFFEE AND TEA</div>
  <div class="inv-label">HÓA ĐƠN BÁN HÀNG</div>
  <div style="margin-top:4px;font-size:11px;">Mã HĐ: #<?= $id ?></div>
  <div style="font-size:11px;"><?= date('d/m/Y H:i', strtotime($order['paid_at'] ?? $order['created_at'])) ?></div>
  <?php if (!empty($order['customer_name'])): ?>
  <div style="font-size:11px;margin-top:2px;">👤 <?= htmlspecialchars($order['customer_name']) ?></div>
  <?php endif; ?>
</div>

<hr class="dashed">

<!-- Items -->
<table>
  <?php foreach ($items as $item):
    $amt = $item['qty'] * $item['unit_price'];
  ?>
  <tr class="item-row">
    <td>
      <span class="bold"><?= htmlspecialchars($item['name'] ?? 'Món #' . (int)$item['product_id']) ?></span><br>
      <span style="font-size:11px;"><?= $item['qty'] ?> x <?= number_format($item['unit_price']) ?>đ</span>
      <?php if (!empty($item['note'])): ?>
      <div class="item-note">↳ <?= htmlspecialchars($item['note']) ?></div>
      <?php endif; ?>
    </td>
    <td class="right bold"><?= number_format($amt) ?>đ</td>
  </tr>
  <?php endforeach; ?>
</table>

<hr class="dashed">

<!-- Totals -->
<table>
  <tr><td>Tổng tiền hàng</td><td class="right"><?= number_format($subtotal) ?>đ</td></tr>
  <?php if ($discount > 0): ?>
  <tr><td>Giảm giá<?= $order['discount_type']==='percent' ? ' ('.$order['discount_value'].'%)' : '' ?></td>
      <td class="right">- <?= number_format($discount) ?>đ</td></tr>
  <?php endif; ?>
</table>

<hr class="solid">

<table>
  <tr>
    <td class="bold lg">THANH TOÁN</td>
    <td class="right bold xl"><?= number_format($order['total_amount']) ?>đ</td>
  </tr>
</table>

<div style="margin-top:8px;font-size:11px;line-height:1.8;">
  <?php if ($order['payment_method'] === 'cash'): ?>
  💵 Tiền mặt: <b><?= number_format($order['cash_amount']) ?>đ</b>
  <?php elseif ($order['payment_method'] === 'bank'): ?>
  🏦 Chuyển khoản: <b><?= number_format($order['bank_amount']) ?>đ</b>
  <?php else: ?>
  💵 Tiền mặt: <b><?= number_format($order['cash_amount']) ?>đ</b><br>
  🏦 Chuyển khoản: <b><?= number_format($order['bank_amount']) ?>đ</b>
  <?php endif; ?>
</div>

<hr class="dashed">

<div class="footer">
  Cảm ơn quý khách!<br>
  Hẹn gặp lại 💚
</div>
