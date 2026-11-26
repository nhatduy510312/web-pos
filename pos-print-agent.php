<?php

require __DIR__ . '/site/pos-receipt-print.php';
require __DIR__ . '/db_config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    posPrintJson(['message' => 'POST required.'], 405);
}
$token = (string)($_SERVER['HTTP_X_POS_PRINT_KEY'] ?? '');
if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {
    posPrintJson(['message' => 'Invalid pairing key.'], 401);
}
$body = file_get_contents('php://input', false, null, 0, 32769);
$input = is_string($body) && strlen($body) <= 32768 ? json_decode($body, true, 8) : null;
$action = $input['action'] ?? '';
if (!in_array($action, ['hello', 'pull', 'ack'], true)) {
    posPrintJson(['message' => 'Invalid request.'], 400);
}

$printers = null;
if (isset($input['printers'])) {
    $printers = $input['printers'];
    if (!is_array($printers) || !array_is_list($printers) || count($printers) > 128) {
        posPrintJson(['message' => 'Invalid printer list.'], 400);
    }
    foreach ($printers as $name) {
        if (!is_string($name) || $name === '' || strlen($name) > 1020
            || mb_strlen($name, 'UTF-8') > 255 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            posPrintJson(['message' => 'Invalid printer name.'], 400);
        }
    }
}

$db = null;
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $config = posDatabaseSettings();
    $db = new mysqli($config['host'], $config['user'], $config['password'], $config['name'], $config['port']);
    $db->set_charset('utf8mb4');
    $db->begin_transaction();
    $station = posPrintStation($db, true);
    if (!hash_equals($station['token_hash'] ?? '', hash('sha256', $token))) {
        $db->rollback();
        posPrintJson(['message' => 'Invalid pairing key.'], 401);
    }

    if ($printers !== null) {
        $db->execute_query(
            'UPDATE pos_print_station SET printers=?, last_seen=UTC_TIMESTAMP() WHERE id=1',
            [json_encode($printers, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]
        );
    }
    if (!$station['last_cleanup'] || strtotime($station['last_cleanup'] . ' UTC') < time() - 86400) {
        $db->query('DELETE FROM pos_print_jobs WHERE created_at < UTC_TIMESTAMP() - INTERVAL 7 DAY');
        $db->query('UPDATE pos_print_jobs SET payload=NULL WHERE payload IS NOT NULL AND created_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
        $db->query('UPDATE pos_print_station SET last_cleanup=UTC_TIMESTAMP() WHERE id=1');
    }

    if ($action === 'ack') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $state = $input['state'] ?? '';
        if (!$id || !in_array($state, ['sent', 'failed'], true)) {
            $db->rollback();
            posPrintJson(['message' => 'Invalid print result.'], 400);
        }
        $error = $state === 'failed' ? 'Windows báo lỗi khi gửi lệnh in.' : null;
        // Acknowledgments can be sent again safely if the HTTP response was interrupted.
        $db->execute_query(
            "UPDATE pos_print_jobs SET state=?, error_message=?, payload=NULL WHERE id=? AND state='claimed'",
            [$state, $error, $id]
        );
        $db->commit();
        posPrintJson(['ok' => true]);
    }

    $job = null;
    if ($action === 'pull') {
        $job = $db->query(
            "SELECT id, printer, payload FROM pos_print_jobs
             WHERE state='queued' AND created_at >= UTC_TIMESTAMP() - INTERVAL 90 SECOND
             ORDER BY created_at, id LIMIT 1"
        )->fetch_assoc();
        if ($job) {
            $db->execute_query("UPDATE pos_print_jobs SET state='claimed', claimed_at=UTC_TIMESTAMP() WHERE id=?", [$job['id']]);
            $job['lines'] = json_decode($job['payload'], true, 8, JSON_THROW_ON_ERROR);
            unset($job['payload']);
        }
    }
    $db->commit();
    posPrintJson(['ok' => true, 'job' => $job]);
} catch (Throwable $e) {
    $db?->rollback();
    error_log('POS print worker API: ' . $e->getMessage());
    posPrintJson(['message' => 'Print queue unavailable.'], 503);
}
