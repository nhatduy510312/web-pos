<?php

function posPrintJson(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function posPrintReceipt(mysqli $db, int $id): ?array
{
    $order = $db->execute_query('SELECT * FROM orders WHERE id=?', [$id])->fetch_assoc();
    if (!$order) {
        return null;
    }
    $items = $db->execute_query(
        'SELECT oi.*, p.name, c.name AS category_name
         FROM order_items oi
         LEFT JOIN products p ON p.id=oi.product_id
         LEFT JOIN categories c ON c.id=p.category_id
         WHERE oi.order_id=? ORDER BY oi.id',
        [$id]
    )->fetch_all(MYSQLI_ASSOC);
    return [$order, $items];
}

function posPrintDestinations(array $items): array
{
    foreach ($items as $item) {
        if ((float)$item['qty'] > 0 && (
            (float)($item['bakery_revenue_amount'] ?? 0) > 0
            || strtolower(trim((string)($item['category_name'] ?? ''))) === 'bakery'
        )) {
            return ['counter', 'bakery'];
        }
    }
    return ['counter'];
}

function posPrintReceiptLines(array $order, array $items): array
{
    $money = static fn($amount) => number_format((float)$amount) . 'đ';
    $discount = (float)($order['discount_amount'] ?? 0);
    $lines = [
        ['text' => 'GHÉ COFFEE AND TEA', 'style' => 'title', 'align' => 'center'],
        ['text' => 'HÓA ĐƠN BÁN HÀNG', 'style' => 'bold', 'align' => 'center'],
        ['text' => 'Mã HĐ: #' . $order['id'], 'align' => 'center'],
        ['text' => date('d/m/Y H:i', strtotime($order['paid_at'] ?? $order['created_at'])), 'align' => 'center'],
    ];
    if (!empty($order['customer_name'])) {
        $lines[] = ['text' => 'Khách: ' . $order['customer_name'], 'align' => 'center'];
    }
    $lines[] = ['style' => 'rule'];
    foreach ($items as $item) {
        $lines[] = [
            'text' => $item['name'] ?? 'Món #' . $item['product_id'],
            'right' => $money($item['qty'] * $item['unit_price']),
            'style' => 'bold',
        ];
        $lines[] = ['text' => $item['qty'] . ' x ' . $money($item['unit_price'])];
        if (!empty($item['note'])) {
            $lines[] = ['text' => 'Ghi chú: ' . $item['note']];
        }
    }
    $lines[] = ['style' => 'rule'];
    $lines[] = ['text' => 'Tổng tiền hàng', 'right' => $money($order['total_amount'] + $discount)];
    if ($discount > 0) {
        $label = 'Giảm giá';
        if (($order['discount_type'] ?? '') === 'percent') {
            $label .= ' (' . (float)$order['discount_value'] . '%)';
        }
        $lines[] = ['text' => $label, 'right' => '− ' . $money($discount)];
    }
    $lines[] = ['style' => 'rule'];
    $lines[] = ['text' => 'THANH TOÁN', 'right' => $money($order['total_amount']), 'style' => 'bold'];
    if ($order['payment_method'] !== 'bank') {
        $lines[] = ['text' => 'Tiền mặt', 'right' => $money($order['cash_amount'])];
    }
    if ($order['payment_method'] !== 'cash') {
        $lines[] = ['text' => 'Chuyển khoản', 'right' => $money($order['bank_amount'])];
    }
    $lines[] = ['style' => 'rule'];
    $lines[] = ['text' => 'Cảm ơn quý khách!', 'align' => 'center'];
    $lines[] = ['text' => 'Hẹn gặp lại', 'align' => 'center'];
    $lines[] = ['text' => 'Pass WiFi: xincamon', 'style' => 'bold', 'align' => 'center'];
    return $lines;
}

function posPrintStation(mysqli $db, bool $lock = false): array
{
    $row = $db->query(
        'SELECT *, last_seen >= UTC_TIMESTAMP() - INTERVAL 45 SECOND AS online
         FROM pos_print_station WHERE id=1' . ($lock ? ' FOR UPDATE' : '')
    )->fetch_assoc();
    if (!$row) {
        throw new RuntimeException('Print station is missing.');
    }
    $row['printers'] = json_decode($row['printers'] ?? '[]', true) ?: [];
    $row['online'] = (bool)$row['online'];
    return $row;
}

function posPrintPublicStation(array $station): array
{
    return [
        'paired' => !empty($station['token_hash']),
        'online' => $station['online'],
        'printers' => $station['printers'],
        'counter' => $station['counter_printer'],
        'bakery' => $station['bakery_printer'],
    ];
}

function posPrintBatchStatus(mysqli $db, string $batch): array
{
    return $db->execute_query(
        "SELECT destination,
            CASE
                WHEN state='queued' AND created_at < UTC_TIMESTAMP() - INTERVAL 90 SECOND THEN 'expired'
                WHEN state='claimed' AND claimed_at < UTC_TIMESTAMP() - INTERVAL 90 SECOND THEN 'unknown'
                ELSE state
            END AS state,
            error_message
         FROM pos_print_jobs WHERE batch=? ORDER BY id",
        [$batch]
    )->fetch_all(MYSQLI_ASSOC);
}
