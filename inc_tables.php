<?php
/**
 * renderTablesHtml($conn)
 * Renders the table-selection grid used in index.php + table_status.php.
 * Uses one JOIN query to avoid N+1 and escapes all output.
 */
function renderTablesHtml($conn)
{
    $tables = $conn->query("
        SELECT
            t.id, t.table_name,
            o.customer_name,
            o.total_amount,
            (SELECT SUM(qty) FROM order_items WHERE order_id = o.id) AS total_items
        FROM tables t
        LEFT JOIN orders o ON o.table_id = t.id AND o.status = 'open'
        ORDER BY t.id
    ");

    while ($t = $tables->fetch_assoc()) {
        $items = (int)($t['total_items'] ?? 0);
        $busy  = $items > 0;
        $id    = (int)$t['id'];
        $name  = htmlspecialchars($t['table_name'], ENT_QUOTES);
        $cname = htmlspecialchars($t['customer_name'] ?? '', ENT_QUOTES);
        $amt   = $busy ? number_format($t['total_amount'], 0, ',', '.') : '';

        $stateClass = $busy ? 'tbl-occupied' : 'tbl-empty';
        ?>
        <button type="button" class="table-btn <?= $stateClass ?>"
             id="table_<?= $id ?>"
             aria-pressed="false"
             onclick="selectTable(<?= $id ?>)">
          <span class="tbl-name"><?= $name ?></span>
          <?php if ($busy): ?>
            <span class="tbl-badge"><?= $items ?> món · <?= $amt ?>đ</span>
            <?php if ($cname): ?>
              <span class="tbl-cust">👤 <?= $cname ?></span>
            <?php endif; ?>
          <?php else: ?>
            <span class="tbl-badge">Trống</span>
          <?php endif; ?>
        </button>
        <?php
    }
}
