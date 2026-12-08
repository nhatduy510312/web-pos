<section class="cost-insights" id="cost-sales" aria-labelledby="cost-sales-title">
  <div class="cost-insights-header">
    <div>
      <h2 class="section-title" id="cost-sales-title">Hiệu quả bán hàng</h2>
      <p class="text-muted text-sm"><?= date('d/m/Y', strtotime($salesFrom)) ?> – <?= date('d/m/Y', strtotime($salesTo)) ?> · Menu Cafe hiện tại</p>
    </div>
    <nav class="cost-insights-periods" aria-label="Kỳ bán hàng">
      <?php foreach ($salesPeriods as $key => $label): ?>
        <a class="btn btn-sm <?= $key === $salesPeriod ? 'btn-primary' : 'btn-secondary' ?>" href="?sales_period=<?= $key ?>#cost-sales"<?= $key === $salesPeriod ? ' aria-current="true"' : '' ?>><?= cafeCostH($label) ?></a>
      <?php endforeach; ?>
    </nav>
  </div>

  <?php if ($salesAnalysis === null): ?>
    <p class="alert alert-warn">Chưa tải được số liệu bán hàng cho kỳ này.</p>
  <?php else: ?>
    <?php $salesTotals = $salesAnalysis['totals']; ?>
    <div class="stats-grid">
      <div class="stat-card">
        <div class="stat-label">Số phần đã bán</div>
        <div class="stat-value"><?= number_format($salesTotals['qty'], 0, ',', '.') ?></div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Doanh thu sau giảm giá</div>
        <div class="stat-value money"><?= cafeCostMoney($salesTotals['revenue']) ?></div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Còn lại sau cost nguyên liệu</div>
        <div class="stat-value money"><?= $salesTotals['coveredQty'] > 0 ? cafeCostMoney($salesTotals['coveredRevenue'] - $salesTotals['ingredientCost']) : '—' ?></div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Tỷ lệ cost theo lượng bán</div>
        <div class="stat-value money"><?= cafeCostPercent($salesTotals['ingredientCost'], $salesTotals['coveredRevenue']) ?></div>
      </div>
    </div>
    <p class="cost-meta text-muted text-sm">
      Hai chỉ số cost dùng giá nguyên liệu hiện tại và doanh thu <?= cafeCostMoney($salesTotals['coveredRevenue']) ?> của <?= number_format($salesTotals['coveredQty'], 0, ',', '.') ?> / <?= number_format($salesTotals['qty'], 0, ',', '.') ?> phần có cost.
      <?php if ($salesTotals['estimatedVariantQty'] > 0): ?>
        <?= number_format($salesTotals['estimatedVariantQty'], 0, ',', '.') ?> phần dùng cost trung bình Nóng/Đá vì hóa đơn dùng chung mã bán.
      <?php endif; ?>
    </p>
    <?php if ($salesAnalysis['rows']): ?>
      <?php
      $salesGroups = [];
      foreach ($menuGroups as $categoryId => $group) {
          if (isset($salesAnalysis['groups'][$categoryId])) {
              $salesGroups[] = $salesAnalysis['groups'][$categoryId] + ['name' => $group['name'], 'href' => '#cost-category-' . $categoryId];
          }
      }
      ?>
      <?php foreach (['Theo danh mục' => $salesGroups, 'Theo món bán ra' => $salesAnalysis['rows']] as $label => $rows): ?>
        <details class="cost-insights-table"<?= $label === 'Theo danh mục' ? ' open' : '' ?>>
          <summary><?= $label ?></summary>
          <div class="tbl-wrap">
            <table class="tbl" data-pos-cards aria-label="<?= $label ?>">
              <thead><tr><th scope="col"><?= $label === 'Theo danh mục' ? 'Danh mục' : 'Món' ?></th><th scope="col">Số phần</th><th scope="col">Doanh thu</th><th scope="col">Phần có cost</th><th scope="col">Còn lại sau cost</th><th scope="col">Còn lại / phần</th><th scope="col">Tỷ lệ cost</th></tr></thead>
              <tbody>
                <?php foreach ($rows as $row): $remaining = $row['coveredRevenue'] - $row['ingredientCost']; ?>
                  <tr>
                    <td>
                      <?php $href = $row['href'] ?? ('?' . http_build_query($salesQuery + ['product' => $row['id']]) . '#cost-detail'); ?>
                      <a href="<?= cafeCostH($href) ?>"><?= cafeCostH($row['name']) ?></a>
                      <?php if (isset($row['categoryId'])): ?><div class="text-muted text-sm"><?= cafeCostH($menuGroups[$row['categoryId']]['name']) ?></div><?php endif; ?>
                    </td>
                    <td class="money"><?= number_format($row['qty'], 0, ',', '.') ?></td>
                    <td class="money"><?= cafeCostMoney($row['revenue']) ?></td>
                    <td class="money"><?= number_format($row['coveredQty'], 0, ',', '.') ?></td>
                    <td class="money"><?= $row['coveredQty'] > 0 ? cafeCostMoney($remaining) : '—' ?></td>
                    <td class="money"><?= $row['coveredQty'] > 0 ? cafeCostMoney($remaining / $row['coveredQty']) : '—' ?></td>
                    <td class="money"><?= cafeCostPercent($row['ingredientCost'], $row['coveredRevenue']) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </details>
      <?php endforeach; ?>
    <?php endif; ?>
  <?php endif; ?>

  <div class="cost-insights-priorities">
    <?php if ($salesAnalysis !== null): ?>
      <details class="card cost-insights-table">
        <summary>Món đã bán còn thiếu cost (<?= count($salesAnalysis['missing']) ?>)</summary>
        <?php if ($salesAnalysis['missing']): ?>
          <div class="tbl-wrap">
            <table class="tbl" aria-label="Món đã bán còn thiếu cost">
              <thead><tr><th scope="col">Món</th><th scope="col">Số phần</th><th scope="col">Doanh thu</th></tr></thead>
              <tbody>
                <?php foreach ($salesAnalysis['missing'] as $row): ?>
                  <tr>
                    <td><a href="?<?= cafeCostH(http_build_query($salesQuery + ['product' => $row['id']])) ?>#cost-detail"><?= cafeCostH($row['name']) ?></a></td>
                    <td class="money"><?= number_format($row['qty'], 0, ',', '.') ?></td>
                    <td class="money"><?= cafeCostMoney($row['revenue']) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php else: ?>
          <p class="cost-meta text-muted text-sm"><?= $salesTotals['qty'] > 0 ? 'Các món đã bán trong kỳ đều đủ cost.' : 'Chưa có phần Cafe nào được ghi nhận trong kỳ.' ?></p>
        <?php endif; ?>
      </details>
    <?php endif; ?>

    <details class="card cost-insights-table">
      <summary>Nguyên liệu tăng giá (<?= count($priceRises) ?>)</summary>
      <p class="cost-meta text-muted text-sm">So sánh giá mua mới nhất với lần mua trước có thể quy về cùng đơn vị, cho nguyên liệu đang dùng trong menu Cafe.</p>
      <?php if ($priceRises): ?>
        <div class="tbl-wrap">
          <table class="tbl" aria-label="Nguyên liệu tăng giá">
            <thead><tr><th scope="col">Nguyên liệu</th><th scope="col">Giá trước</th><th scope="col">Giá mới</th><th scope="col">Tăng</th></tr></thead>
            <tbody>
              <?php foreach ($priceRises as $change): ?>
                <tr>
                  <td><?= cafeCostH($change['name']) ?><div class="text-muted text-sm">Giá mỗi <?= cafeCostH($change['unit']) ?></div></td>
                  <?php foreach (['previous', 'current'] as $lot): ?>
                    <td class="money"><?= cafeCostMoney($change[$lot]['comparable_price'], 2) ?>
                      <div class="text-muted text-sm"><?= date('d/m/Y', strtotime($change[$lot]['purchase_date'])) ?> · <?= cafeCostH($change[$lot]['source_label']) ?></div>
                    </td>
                  <?php endforeach; ?>
                  <td class="money c-red">+<?= number_format($change['increase'], 2, ',', '.') ?>%</td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php else: ?>
        <p class="text-muted text-sm">Chưa ghi nhận mức tăng từ các lần mua có thể so sánh.</p>
      <?php endif; ?>
    </details>
  </div>
</section>
