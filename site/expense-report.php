<?php
function expenseReportMonth($value): DateTimeImmutable {
    if (!is_string($value) || !preg_match('/^(?:[1-9][0-9]{3})-(?:0[1-9]|1[0-2])$/D', $value)) throw new InvalidArgumentException('Tháng không hợp lệ. Vui lòng chọn tháng theo định dạng YYYY-MM.');
    return new DateTimeImmutable($value.'-01', new DateTimeZone('Asia/Ho_Chi_Minh'));
}
// Sum DECIMAL(10,2) as integer hundredths, not floating point.
function expenseReportCents(string $amount): int {
    if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/D', $amount, $parts)) throw new RuntimeException('Số tiền không hợp lệ.');
    $cents=(int)$parts[2]*100+(int)str_pad($parts[3]??'',2,'0');
    return $parts[1]==='-' ? -$cents : $cents;
}
function expenseReportMoney(int $cents): string {
    $absolute=abs($cents);
    return ($cents<0?'-':'').number_format(intdiv($absolute,100),0,',','.').($absolute%100 ? ','.str_pad((string)($absolute%100),2,'0',STR_PAD_LEFT) : '').'đ';
}

function expenseReportIngredientSearchKey(string $value): string
{
    $value = mb_strtolower($value, 'UTF-8');
    $value = preg_replace(
        ['/[àáảãạăằắẳẵặâầấẩẫậ]/u', '/[èéẻẽẹêềếểễệ]/u', '/[ìíỉĩị]/u',
         '/[òóỏõọôồốổỗộơờớởỡợ]/u', '/[ùúủũụưừứửữự]/u', '/[ỳýỷỹỵ]/u', '/đ/u', '/\p{M}+/u'],
        ['a', 'e', 'i', 'o', 'u', 'y', 'd', ''],
        $value
    );
    return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value ?? '') ?? '');
}

function expenseReportIngredientHistory(mysqli $db, string $query, ?array $catalog, int $page, int $pageSize, ?string $costDate = null): array
{
    $history = ['rows' => [], 'has_next' => false];
    $key = expenseReportIngredientSearchKey($query);
    if ($key === '') {
        return $history;
    }

    $rawId = $catalog !== null ? 'raw_ingredient_id' : 'NULL AS raw_ingredient_id';
    $quantity = $catalog !== null ? 'ingredient_quantity, ingredient_unit' : 'NULL, NULL';
    $purchases = "SELECT 'outsource' AS source, id AS record_id, purchase_date AS entry_date, created_at,
                         item_name, note, total_amount AS amount, quantity, unit, $rawId
                  FROM purchase_entries
                  UNION ALL
                  SELECT 'counter', id, expense_date, created_at, note, NULL, amount, $quantity, $rawId
                  FROM cash_expenses";
    $online = " UNION ALL
                SELECT 'online', id, paid_date, created_at, item_name, note, amount, $quantity, $rawId
                FROM expense_online_orders WHERE deleted_at IS NULL";
    $order = ' ORDER BY entry_date DESC, created_at DESC, source, record_id DESC';
    try {
        $result = $db->query($purchases . $online . $order, MYSQLI_USE_RESULT);
    } catch (mysqli_sql_exception $error) {
        if ($error->getCode() !== 1146) {
            throw $error;
        }
        $result = $db->query($purchases . $order, MYSQLI_USE_RESULT);
    }

    $terms = explode(' ', $key);
    $skip = ($page - 1) * $pageSize;
    try {
        while ($row = $result->fetch_assoc()) {
            if ($costDate !== null && ($row['entry_date'] > $costDate || (float)$row['amount'] <= 0 || trim($row['item_name'] ?? '') === '')) {
                continue;
            }
            $row['ingredient_name'] = $catalog[$row['raw_ingredient_id']]['name'] ?? '';
            $text = expenseReportIngredientSearchKey(implode(' ', [$row['ingredient_name'], $row['item_name'], $row['note']]));
            foreach ($terms as $term) {
                if (!str_contains($text, $term)) {
                    continue 2;
                }
            }
            if ($skip > 0) {
                $skip--;
                continue;
            }
            if (count($history['rows']) === $pageSize) {
                $history['has_next'] = true;
                break;
            }
            $history['rows'][] = $row;
        }
    } finally {
        $result->free();
    }
    return $history;
}

function expenseReportPurchaseAccount(array &$accounts, array $row): int
{
    $id = (int)$row['created_by'];
    $accounts[$id] ??= [
        'username' => $row['username'],
        'opening' => 0,
        'advanced' => 0,
        'spent' => 0,
    ];
    return $id;
}

function expenseReportOnlineRows(mysqli $db, string $from, string $until, bool $hasRawCatalog = false): ?array
{
    try {
        $statement = $db->prepare(
            'SELECT id, paid_date, item_name, amount, revision'
             . ($hasRawCatalog ? ', raw_ingredient_id, ingredient_quantity, ingredient_unit' : '') . '
             FROM expense_online_orders
             WHERE paid_date BETWEEN ? AND ? AND deleted_at IS NULL
             ORDER BY paid_date, id'
        );
    } catch (mysqli_sql_exception $error) {
        if ($error->getCode() === 1146) return null; // The migration has not been run yet.
        throw $error;
    }
    $statement->bind_param('ss', $from, $until);
    $statement->execute();
    return $statement->get_result()->fetch_all(MYSQLI_ASSOC);
}

function expenseReportValidateOnline(array $form): string
{
    $date = $form['paid_date'];
    if (!preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
        || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
        throw new InvalidArgumentException('Ngày thanh toán không hợp lệ.');
    }

    if ($form['item_name'] === '' || mb_strlen($form['item_name'], 'UTF-8') > 150) {
        throw new InvalidArgumentException('Vui lòng nhập nội dung mua hàng, tối đa 150 ký tự.');
    }
    $raw = $form['amount'];
    if (!preg_match('/^(?:[0-9]+|[0-9]{1,3}([.,])[0-9]{3}(?:\1[0-9]{3})*)$/D', $raw)) {
        throw new InvalidArgumentException('Nhập số tiền bằng đồng, ví dụ 150000 hoặc 150.000.');
    }
    $digits = ltrim(str_replace(['.', ','], '', $raw), '0');
    if ($digits === '' || strlen($digits) > 10) {
        throw new InvalidArgumentException('Số tiền phải lớn hơn 0 và có tối đa 10 chữ số.');
    }
    return $digits;
}

function expenseReportSaveOnline(mysqli $db, array $form, int $adminId, ?array $ingredient = null, bool $writeIngredient = false): void
{
    $amount = expenseReportValidateOnline($form);
    if ($form['id'] === 0) {
        if (!preg_match('/^[a-f0-9]{32}$/D', $form['request_key'])) {
            throw new InvalidArgumentException('Biểu mẫu đã hết hạn. Vui lòng thử lưu lại.');
        }
        $columns = $writeIngredient ? ', raw_ingredient_id, ingredient_quantity, ingredient_unit' : '';
        $params = $writeIngredient ? ', ?, ?, ?' : '';
        $statement = $db->prepare(
            "INSERT INTO expense_online_orders (paid_date, item_name, amount, created_by, request_key$columns)
             VALUES (?, ?, ?, ?, ?$params) ON DUPLICATE KEY UPDATE id = id"
        );
        $types = 'sssis';
        $values = [$form['paid_date'], $form['item_name'], $amount, $adminId, $form['request_key']];
    } else {
        $params = $writeIngredient ? ', raw_ingredient_id = ?, ingredient_quantity = ?, ingredient_unit = ?' : '';
        $statement = $db->prepare(
            "UPDATE expense_online_orders SET paid_date = ?, item_name = ?, amount = ?, revision = revision + 1$params
             WHERE id = ? AND revision = ? AND deleted_at IS NULL"
        );
        $types = 'sss';
        $values = [$form['paid_date'], $form['item_name'], $amount];
    }
    if ($writeIngredient) {
        $types .= 'iss';
        array_push($values, $ingredient['id'] ?? null, $ingredient['quantity'] ?? null, $ingredient['unit'] ?? null);
    }
    if ($form['id'] > 0) {
        $types .= 'ii';
        array_push($values, $form['id'], $form['revision']);
    }
    $statement->bind_param($types, ...$values);
    $statement->execute();
    if ($form['id'] > 0 && $statement->affected_rows !== 1) {
        throw new DomainException('Khoản chi đã được thay đổi. Hãy mở lại khoản chi trước khi lưu.');
    }
}

function expenseReportRemoveOnline(mysqli $db, int $id, int $revision): void
{
    $statement = $db->prepare(
        'UPDATE expense_online_orders SET deleted_at = CURRENT_TIMESTAMP, revision = revision + 1
         WHERE id = ? AND revision = ? AND deleted_at IS NULL'
    );
    $statement->bind_param('ii', $id, $revision);
    $statement->execute();
    if ($statement->affected_rows !== 1) {
        throw new DomainException('Khoản chi đã được thay đổi hoặc xóa. Vui lòng kiểm tra lại danh sách.');
    }
}

function expenseReportRead(mysqli $db, DateTimeImmutable $month, bool $hasRawCatalog = false): array {
    // These database columns are DATE, so an inclusive last day also handles 9999-12.
    $from=$month->format('Y-m-d'); $until=$month->format('Y-m-t');
    $days=[]; $pending=[]; $cashTotal=0; $purchaseTotal=0; $pendingTotal=0; $itemCount=0; $purchaseCount=0;
    $accounts = []; $advances = []; $advanceTotal = 0; $onlineTotal = 0; $onlineById = [];
    $emptyDay=function(): array {
        return [
            'has_closed_shift'=>false,
            'cash_amount'=>0,
            'cash_detail_total'=>0,
            'cash_items'=>[],
            'purchase_total'=>0,
            'purchase_items'=>[],
            'online_total'=>0,
            'online_items'=>[],
            'amount'=>0,
        ];
    };
    // Consistent reads even when a shift is closed/reopened during this request.
    $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        $statement=$db->prepare('SELECT report_date, expenses FROM cashbook_history WHERE report_date >= ? AND report_date <= ? ORDER BY report_date');
        $statement->bind_param('ss',$from,$until); $statement->execute();
        foreach($statement->get_result() as $row) {
            $amount=expenseReportCents((string)$row['expenses']);
            $days[$row['report_date']]=$emptyDay();
            $days[$row['report_date']]['has_closed_shift']=true;
            $days[$row['report_date']]['cash_amount']=$amount;
            $cashTotal+=$amount;
        }
        $statement->close();
        $statement=$db->prepare('SELECT id, expense_date, amount, note FROM cash_expenses WHERE expense_date >= ? AND expense_date <= ? ORDER BY expense_date, id');
        $statement->bind_param('ss',$from,$until); $statement->execute();
        foreach($statement->get_result() as $row) {
            $row['cents']=expenseReportCents((string)$row['amount']);
            if(isset($days[$row['expense_date']]) && $days[$row['expense_date']]['has_closed_shift']) {
                $days[$row['expense_date']]['cash_items'][]=$row;
                $days[$row['expense_date']]['cash_detail_total']+=$row['cents']; $itemCount++;
            } else { $pending[]=$row; $pendingTotal+=$row['cents']; }
        }
        $statement->close();

        $statement=$db->prepare(
            "SELECT p.id, p.purchase_date, p.created_by, p.supplier, p.item_name, p.quantity, p.unit,
                    p.total_amount, p.note, u.username
             FROM purchase_entries p
             INNER JOIN users u ON u.id = p.created_by
             WHERE p.purchase_date >= ? AND p.purchase_date <= ?
             ORDER BY p.purchase_date, p.id"
        );
        $statement->bind_param('ss',$from,$until); $statement->execute();
        foreach($statement->get_result() as $row) {
            $date=$row['purchase_date'];
            if(!isset($days[$date])) $days[$date]=$emptyDay();
            $row['cents']=expenseReportCents((string)$row['total_amount']);
            $days[$date]['purchase_items'][]=$row;
            $days[$date]['purchase_total']+=$row['cents'];
            $purchaseTotal+=$row['cents']; $purchaseCount++;
            $accountId = expenseReportPurchaseAccount($accounts, $row);
            $accounts[$accountId]['spent'] += $row['cents'];
        }
        $statement->close();

        $statement = $db->prepare(
            'SELECT movements.created_by, u.username, SUM(movements.delta) AS opening
             FROM (
                 SELECT created_by, SUM(amount) AS delta FROM purchase_advances WHERE advance_date < ? GROUP BY created_by
                 UNION ALL
                 SELECT created_by, -SUM(total_amount) AS delta FROM purchase_entries WHERE purchase_date < ? GROUP BY created_by
             ) movements
             JOIN users u ON u.id = movements.created_by
             GROUP BY movements.created_by, u.username
             HAVING SUM(movements.delta) <> 0'
        );
        $statement->bind_param('ss', $from, $from);
        $statement->execute();
        foreach ($statement->get_result() as $row) {
            $accountId = expenseReportPurchaseAccount($accounts, $row);
            $accounts[$accountId]['opening'] = expenseReportCents($row['opening']);
        }
        $statement->close();

        $statement = $db->prepare(
            'SELECT a.advance_date, a.amount, a.note, a.created_by, u.username
             FROM purchase_advances a
             JOIN users u ON u.id = a.created_by
             WHERE a.advance_date BETWEEN ? AND ?
             ORDER BY a.advance_date DESC, a.id DESC'
        );
        $statement->bind_param('ss', $from, $until);
        $statement->execute();
        foreach ($statement->get_result() as $row) {
            $row['cents'] = expenseReportCents($row['amount']);
            $advances[] = $row;
            $advanceTotal += $row['cents'];
            $accountId = expenseReportPurchaseAccount($accounts, $row);
            $accounts[$accountId]['advanced'] += $row['cents'];
        }
        $statement->close();

        $onlineRows = expenseReportOnlineRows($db, $from, $until, $hasRawCatalog);
        foreach ($onlineRows ?? [] as $row) {
            $date = $row['paid_date'];
            $days[$date] ??= $emptyDay();
            $row['cents'] = expenseReportCents($row['amount']);
            $days[$date]['online_items'][] = $row;
            $days[$date]['online_total'] += $row['cents'];
            $onlineTotal += $row['cents'];
            $onlineById[(int)$row['id']] = $row;
        }

        foreach($days as &$day) $day['amount']=$day['cash_amount']+$day['purchase_total']+$day['online_total'];
        unset($day);
        ksort($days);
        $db->commit();
    } catch(Throwable $error) { $db->rollback(); throw $error; }
    uasort($accounts, fn(array $a, array $b): int => strcasecmp($a['username'], $b['username']));
    $openingTotal = array_sum(array_column($accounts, 'opening'));
    foreach ($accounts as &$account) {
        $account['remaining'] = $account['opening'] + $account['advanced'] - $account['spent'];
    }
    unset($account);
    return [
        'days'=>$days,
        'total'=>$cashTotal+$purchaseTotal+$onlineTotal,
        'cash_total'=>$cashTotal,
        'purchase_total'=>$purchaseTotal,
        'item_count'=>$itemCount,
        'purchase_count'=>$purchaseCount,
        'purchase_accounts'=>$accounts,
        'purchase_opening'=>$openingTotal,
        'purchase_advances'=>$advances,
        'purchase_advanced'=>$advanceTotal,
        'purchase_remaining'=>$openingTotal+$advanceTotal-$purchaseTotal,
        'online_available'=>$onlineRows !== null,
        'online_items'=>$onlineById,
        'online_total'=>$onlineTotal,
        'pending'=>$pending,
        'pending_total'=>$pendingTotal,
    ];
}
