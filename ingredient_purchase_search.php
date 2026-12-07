<?php
define('API_REQUEST', true);
require __DIR__ . '/site/admin-auth.php';
require_once __DIR__ . '/site/expense-report.php';
require_once __DIR__ . '/cafe_cost_helpers.php';

header('Content-Type: application/json; charset=utf-8');
$query = is_string($_GET['q'] ?? null) ? trim(mb_substr($_GET['q'], 0, 150, 'UTF-8')) : '';
$pageSize = 15;
$page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, $pageSize)],
]) ?: 1;

try {
    $catalog = cafeRawIngredients($websiteDb);
    $timezone = new DateTimeZone(getenv('POS_TIMEZONE') ?: 'Asia/Ho_Chi_Minh');
    $today = (new DateTimeImmutable('today', $timezone))->format('Y-m-d');
    $history = expenseReportIngredientHistory($websiteDb, $query, $catalog, $page, $pageSize, $today);
    $sources = ['outsource' => 'purchase', 'counter' => 'cash', 'online' => 'online'];
    $labels = ['purchase' => 'Mua hàng outsource', 'cash' => 'Chi tại quầy', 'online' => 'Đặt online'];
    $rows = [];
    foreach ($history['rows'] as $row) {
        $source = $sources[$row['source']];
        $title = trim($row['item_name']);
        $rawName = $row['ingredient_name'];
        $measure = $source === 'purchase' || $row['raw_ingredient_id'] ? null : cafeCostPurchaseTitleMeasure($title);
        $purchaseName = $measure['item_name'] ?? $title;
        $quantity = $measure['quantity'] ?? $row['quantity'];
        $unit = $measure['unit'] ?? $row['unit'];
        $rows[] = [
            'reference' => $rawName !== '' ? 'raw:' . $row['raw_ingredient_id'] : cafeCostPurchaseReference($source, $purchaseName),
            'name' => $rawName !== '' ? $rawName : $purchaseName,
            'title' => $title,
            'source' => $labels[$source],
            'date' => (new DateTimeImmutable($row['entry_date']))->format('d/m/Y'),
            'quantity' => $quantity === null ? '' : trim(rtrim(rtrim(number_format((float)$quantity, 6, ',', ''), '0'), ',') . ' ' . $unit),
            'amount' => expenseReportMoney(expenseReportCents((string)$row['amount'])),
        ];
    }
    echo json_encode(['rows' => $rows, 'has_next' => $history['has_next']], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('Ingredient purchase search: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['message' => 'Chưa tải được lịch sử mua. Vui lòng thử lại.'], JSON_UNESCAPED_UNICODE);
}
