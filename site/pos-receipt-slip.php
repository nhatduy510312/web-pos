<div class="receipt-paper">
  <?php foreach ($receiptLines as $line): ?>
    <?php $style = $line['style'] ?? ''; ?>
    <?php if ($style === 'rule'): ?>
      <hr class="receipt-rule">
    <?php else: ?>
      <div class="receipt-line<?= $style ? ' receipt-line--' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') : '' ?><?= ($line['align'] ?? '') === 'center' && !isset($line['right']) ? ' receipt-line--center' : '' ?>">
        <span class="receipt-line-text"><?= htmlspecialchars($line['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
        <?php if (isset($line['right'])): ?>
          <span class="receipt-line-amount"><?= htmlspecialchars($line['right'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  <?php endforeach; ?>
</div>
