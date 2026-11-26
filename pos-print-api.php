<?php

define('API_REQUEST', true);
define('POS_PRINT_API', true);
require __DIR__ . '/auth.php';
require __DIR__ . '/config.php';
requireRole(['admin', 'staff', 'user']);
require __DIR__ . '/site/pos-receipt-print.php';

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$adminActions = ['station', 'pair', 'save', 'test'];
if (in_array($action, $adminActions, true)) {
    requireRole('admin');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    csrf_require(is_string($csrf) ? $csrf : '');
} elseif ($_SERVER['REQUEST_METHOD'] !== 'GET' || !in_array($action, ['station', 'status'], true)) {
    posPrintJson(['message' => 'Yêu cầu in không hợp lệ.'], 405);
}
session_write_close();

try {
    if ($action === 'station') {
        posPrintJson(posPrintPublicStation(posPrintStation($conn)));
    }

    if (!in_array($action, ['pair', 'save', 'status', 'test', 'receipt'], true)) {
        posPrintJson(['message' => 'Thao tác in không hợp lệ.'], 400);
    }
    if (in_array($action, ['status', 'test', 'receipt'], true)) {
        $batch = $_POST['batch'] ?? $_GET['batch'] ?? '';
        if (!is_string($batch) || !preg_match('/\A[a-f0-9]{32}\z/', $batch)) {
            posPrintJson(['message' => 'Mã lệnh in không hợp lệ.'], 400);
        }
        if ($action === 'status') {
            posPrintJson(['jobs' => posPrintBatchStatus($conn, $batch)]);
        }
    }

    if ($action === 'receipt') {
        $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $receipt = $orderId ? posPrintReceipt($conn, $orderId) : null;
        if (!$receipt || $receipt[0]['status'] !== 'paid') {
            posPrintJson(['message' => 'Chỉ gửi lệnh in cho hóa đơn đã thanh toán.'], 404);
        }
        [$order, $items] = $receipt;
        $destinations = posPrintDestinations($items);
        $lines = posPrintReceiptLines($order, $items);
    }

    $conn->begin_transaction();
    $station = posPrintStation($conn, true);
    if ($action === 'pair') {
        $token = bin2hex(random_bytes(32));
        $conn->execute_query(
            'UPDATE pos_print_station SET token_hash=?, printers=NULL, last_seen=NULL WHERE id=1',
            [hash('sha256', $token)]
        );
        $conn->execute_query(
            "UPDATE pos_print_jobs SET state='failed', payload=NULL, error_message=? WHERE state='queued'",
            ['Đã ghép nối lại máy Windows.']
        );
        $conn->commit();
        posPrintJson(['token' => $token]);
    }

    $destination = $_POST['destination'] ?? '';
    $printerColumns = ['counter' => 'counter_printer', 'bakery' => 'bakery_printer'];
    if ($action === 'receipt' || $action === 'test') {
        $existingJobs = posPrintBatchStatus($conn, $batch);
        if ($existingJobs) {
            $conn->commit();
            posPrintJson(['jobs' => $existingJobs]);
        }
    }
    if (!$station['online']) {
        $conn->rollback();
        posPrintJson(['message' => 'Máy Windows chưa kết nối. Kiểm tra tác vụ in trên máy quầy.'], 409);
    }
    if ($action === 'save') {
        $printer = $_POST['printer'] ?? '';
        if (!is_string($destination) || !isset($printerColumns[$destination])
            || !is_string($printer) || !in_array($printer, $station['printers'], true)) {
            $conn->rollback();
            posPrintJson(['message' => 'Chọn máy in từ danh sách của Windows.'], 422);
        }
        $other = $destination === 'counter' ? 'bakery' : 'counter';
        if ($printer === $station[$printerColumns[$other]]) {
            $conn->rollback();
            posPrintJson(['message' => 'Quầy pha chế và bếp bánh cần hai máy in khác nhau.'], 422);
        }
        $conn->execute_query('UPDATE pos_print_station SET ' . $printerColumns[$destination] . '=? WHERE id=1', [$printer]);
        $conn->commit();
        posPrintJson(posPrintPublicStation(posPrintStation($conn)));
    }

    if ($action === 'test') {
        if (!is_string($destination) || !isset($printerColumns[$destination])) {
            $conn->rollback();
            posPrintJson(['message' => 'Vị trí máy in không hợp lệ.'], 422);
        }
        $destinations = [$destination];
        $label = $destination === 'counter' ? 'Quầy pha chế' : 'Bếp bánh';
        $lines = [
            ['text' => 'GHÉ COFFEE AND TEA', 'style' => 'title'],
            ['text' => 'PHIẾU IN THỬ', 'style' => 'bold'],
            ['text' => $label],
            ['text' => date('d/m/Y H:i')],
        ];
    } elseif ($destination !== '') {
        if (!in_array($destination, $destinations, true)) {
            $conn->rollback();
            posPrintJson(['message' => 'Máy này không nhận hóa đơn đã chọn.'], 422);
        }
        $destinations = [$destination];
    }

    $payload = json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    foreach ($destinations as $target) {
        $printer = $station[$printerColumns[$target]];
        if (!$printer || !in_array($printer, $station['printers'], true)) {
            $conn->rollback();
            $label = $target === 'counter' ? 'quầy pha chế' : 'bếp bánh';
            posPrintJson(['message' => "Chưa có máy in $label trong danh sách Windows. Hãy kiểm tra Cài đặt máy in."], 409);
        }
        $conn->execute_query(
            "INSERT INTO pos_print_jobs (batch, destination, printer, payload, created_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP())",
            [$batch, $target, $printer, $payload]
        );
    }
    $conn->commit();
    posPrintJson(['jobs' => posPrintBatchStatus($conn, $batch)], 202);
} catch (Throwable $e) {
    $conn->rollback();
    error_log('POS print API: ' . $e->getMessage());
    posPrintJson(['message' => 'Không truy cập được dịch vụ in. Quản trị viên kiểm tra phần triển khai máy in.'], 503);
}
