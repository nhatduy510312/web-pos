<?php
require __DIR__ . '/site/admin-auth.php';
require_once __DIR__ . '/cafe_cost_helpers.php';
require_once __DIR__ . '/site/cafe-cost-analytics.php';
date_default_timezone_set(getenv('POS_TIMEZONE') ?: 'Asia/Ho_Chi_Minh');

function cafeCostH($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cafeCostPercent(?float $numerator, float $denominator): string
{
    return $numerator === null || $denominator <= 0 ? '—' : number_format(100 * $numerator / $denominator, 2, ',', '.') . '%';
}

function cafeCostYieldForm(string $selectionField, $selectionValue, string $overrideKey, string $lineKey = '', string $unit = '', ?string $quantity = null): void
{
    $id = 'cost-yield-' . $lineKey;
    ?>
    <form method="post" class="mt-8">
      <?= csrf_field() ?>
      <input type="hidden" name="<?= $selectionField ?>" value="<?= cafeCostH($selectionValue) ?>">
      <input type="hidden" name="line_key" value="<?= cafeCostH($lineKey) ?>">
      <input type="hidden" name="override_key" value="<?= cafeCostH($overrideKey) ?>">
      <label class="form-label" for="<?= $id ?>">Lượng thành phẩm dùng để tính cost</label>
      <div class="cost-inline-form">
        <input class="form-input" type="text" id="<?= $id ?>" name="quantity" inputmode="decimal" maxlength="16" placeholder="Số lượng" value="<?= cafeCostH($quantity ?? '') ?>" required>
        <select class="form-select" name="unit" aria-label="Đơn vị thành phẩm" required>
          <option value="">Đơn vị</option>
          <?php foreach (cafeCostYieldUnits() as $value => $name): ?>
          <option value="<?= $value ?>"<?= $unit === $value ? ' selected' : '' ?>><?= $name ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-secondary btn-sm" name="action" value="save_batch_yield">Lưu định lượng</button>
        <?php if ($quantity !== null): ?>
        <button class="btn btn-secondary btn-sm" name="action" value="clear_batch_yield" formnovalidate>Bỏ định lượng</button>
        <?php endif; ?>
      </div>
    </form>
    <?php
}

$db = $websiteDb;
$today = date('Y-m-d');
$salesPeriods = ['7d' => '7 ngày', '30d' => '30 ngày', 'month' => 'Tháng này', 'last_month' => 'Tháng trước'];
$requestedPeriod = $_GET['sales_period'] ?? '';
$salesPeriod = is_string($requestedPeriod) && isset($salesPeriods[$requestedPeriod]) ? $requestedPeriod : '30d';
$salesQuery = $salesPeriod === '30d' ? [] : ['sales_period' => $salesPeriod];
[$salesFrom, $salesTo] = cafeCostSalesDates($today, $salesPeriod);
$statusLabels = ['auto' => 'Tự tính', 'lines' => 'Theo từng dòng', 'manual' => 'Nhập tay', 'missing' => 'Thiếu dữ liệu'];
$statusClasses = ['auto' => 'badge-green', 'lines' => 'badge-blue', 'manual' => 'badge-blue', 'missing' => 'badge-yellow'];
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost) {
    csrf_require(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '');
}
$selectedId = filter_var(($isPost ? $_POST['product_id'] ?? null : $_GET['product'] ?? null), FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
$error = '';
$warnings = [];
$products = [];
$purchases = [];
$purchaseLookup = [];
$priceChanges = [];
$rawIngredients = null;
$overrides = [];
$links = [];
$lineCosts = [];
$packageSizes = [];
$storageReady = false;
$ingredientStorageReady = false;
$costOverrides = null;

try {
    $rows = $db->query(
        "SELECT p.id, p.name, p.price, p.bakery_revenue_amount, COALESCE(c.id, 0) AS category_id, c.name AS category_name
         FROM products p LEFT JOIN categories c ON c.id = p.category_id
         WHERE p.status = 1
           AND COALESCE(LOWER(TRIM(c.name)), '') NOT IN ('bakery', 'croissant / cookie', 'thêm', 'combo')
           AND (COALESCE(p.bakery_revenue_amount, 0) = 0 OR p.bakery_revenue_amount < p.price)
         ORDER BY c.name, p.sort_order, p.name, p.id"
    );
    while ($product = $rows->fetch_assoc()) {
        $products[(int)$product['id']] = $product;
    }
} catch (mysqli_sql_exception $exception) {
    error_log('Cafe cost menu: ' . $exception->getMessage());
    http_response_code(503);
    $error = 'Chưa tải được menu Cafe. Vui lòng thử lại.';
}

try {
    $packageSizes = cafeCostPackageSizes($db);
    $lineRows = $db->query('SELECT product_id, ingredient_line_key, amount FROM cafe_product_ingredient_costs');
    while ($row = $lineRows->fetch_assoc()) {
        $lineCosts[(int)$row['product_id']][$row['ingredient_line_key']] = $row['amount'];
    }
    $ingredientStorageReady = true;
} catch (mysqli_sql_exception $exception) {
    error_log('Cafe cost ingredient storage: ' . $exception->getMessage());
    $warnings[] = $exception->getCode() === 1146
        ? 'Chạy migration_cafe_cost_ingredients.sql để lưu cost từng dòng và khối lượng đóng gói.'
        : 'Chưa đọc được cost từng dòng và khối lượng đóng gói đã lưu.';
}

try {
    $rawIngredients = cafeRawIngredients($db);
    $purchaseData = cafeCostLatestPurchases($db, $today, $rawIngredients !== null, $isPost ? null : $packageSizes);
    $purchases = $purchaseData['options'];
    $purchaseLookup = $purchaseData['lookup'];
    $priceChanges = $purchaseData['price_changes'];
} catch (mysqli_sql_exception $exception) {
    error_log('Cafe cost purchases: ' . $exception->getMessage());
    $warnings[] = 'Chưa đọc được các khoản mua trong Báo cáo tiền chi.';
}

try {
    $links = cafeCostPurchaseLinks($db);
    $overrides = $db->query('SELECT product_id, amount, note, updated_at FROM cafe_product_costs')->fetch_all(MYSQLI_ASSOC);
    $overrides = array_column($overrides, null, 'product_id');
    $storageReady = true;
} catch (mysqli_sql_exception $exception) {
    error_log('Cafe cost storage: ' . $exception->getMessage());
    $warnings[] = $exception->getCode() === 1146
        ? 'Chạy migration_cafe_cost.sql để bật lưu cost nhập tay và liên kết giá.'
        : 'Chưa đọc được cost nhập tay và liên kết giá đã lưu.';
}

try {
    $costOverrides = cafeCostReadOverrides($db);
    if ($costOverrides === null) {
        $warnings[] = 'Chạy migration_cafe_cost_overrides.sql để chọn nguồn và nhập định lượng ngay trên bảng tính cost.';
    }
} catch (mysqli_sql_exception $exception) {
    error_log('Cafe cost overrides: ' . $exception->getMessage());
    $warnings[] = 'Chưa đọc được nguồn và định lượng đã lưu riêng cho tính cost.';
}

$catalog = loadRecipeCatalog();
if (!$catalog['recipes']) {
    $warnings[] = 'Chưa đọc được dữ liệu công thức. Bạn vẫn có thể quản lý cost nhập tay.';
}
$costContext = cafeCostContext($catalog, $purchaseLookup, $links, $packageSizes, $rawIngredients ?? [], $costOverrides ?? []);
$baseOptions = [];
$rawOptions = [];
foreach ($rawIngredients ?? [] as $id => $ingredient) {
    $rawOptions['raw:' . $id] = $ingredient['name'];
}
foreach ($costContext['bases'] as $code => $base) {
    $ref = 'base:' . $code;
    if (strlen($ref) <= 150) {
        $baseOptions[$ref] = $base['name'];
    }
}
$requestedBase = $isPost ? ($_POST['base'] ?? null) : ($_GET['base'] ?? null);
$baseCode = is_string($requestedBase) && isset($costContext['bases'][$requestedBase]) ? $requestedBase : '';
$selectedBase = $baseCode !== '' ? $costContext['bases'][$baseCode] : null;
$selectedProduct = $selectedBase ? null : ($products[$selectedId] ?? null);
$sharedLabels = ['hot' => 'Nóng', 'iced' => 'Đá'];
$sharedVariant = null;
if ($selectedProduct && cafeCostUsesSharedVariants($catalog, $selectedProduct)) {
    $requestedVariant = $_GET['cost_variant'] ?? '';
    $sharedVariant = is_string($requestedVariant) && isset($sharedLabels[$requestedVariant]) ? $requestedVariant : 'hot';
}
$selected = null;
if ($selectedBase) {
    $selected = cafeCostBaseBatch($baseCode, $costContext);
} elseif ($selectedProduct) {
    $selected = cafeCostCalculate($catalog, $selectedProduct, $costContext, $lineCosts[$selectedId] ?? [], $sharedLabels[$sharedVariant] ?? null);
}
$selectionField = $selectedBase ? 'base' : 'product_id';
$selectionValue = $selectedBase ? $baseCode : $selectedId;
$selectionQuery = $selectedBase ? ['base' => $baseCode] : ['product' => $selectedId];
if ($sharedVariant !== null) {
    $selectionQuery['cost_variant'] = $sharedVariant;
}
$selectedLines = $selected ? array_column($selected['lines'], null, 'lineKey') : [];
$productMapping = $selectedProduct ? ($catalog['lookup'][recipeNormalizeProductName($selectedProduct['name'])] ?? null) : null;
$editableCode = $selectedBase ? $baseCode : ($productMapping['recipe_code'] ?? '');
$editableRecipe = $editableCode !== '' ? ($catalog['recipes'][$editableCode] ?? null) : null;
if ($selectedProduct && ((float)$selectedProduct['bakery_revenue_amount'] > 0 || recipeIsCafeBase($editableRecipe))) {
    $editableRecipe = null;
}
$recipeRevision = $editableRecipe === null ? '' : hash('sha256', serialize([$editableCode, $editableRecipe['ingredients'] ?? []]));
$recipeHasVariants = in_array(recipeNormalizeProductName($productMapping['variant'] ?? ''), ['nóng', 'đá'], true);
foreach ($editableRecipe['ingredients'] ?? [] as $ingredient) {
    if (cafeCostVariantAmounts((string)($ingredient['amount'] ?? '')) !== null) {
        $recipeHasVariants = true;
        break;
    }
}
$manual = $selectedProduct ? ($overrides[$selectedId] ?? null) : null;
$manualAmount = $manual ? number_format((float)$manual['amount'], 0, ',', '.') : '';
$manualNote = $manual['note'] ?? '';

if ($isPost && $error === '') {
    $action = $_POST['action'] ?? '';
    try {
        if (!$selected) {
            throw new InvalidArgumentException('Chọn một món Cafe hoặc nguyên liệu sơ chế.');
        }
        $recipeEdit = in_array($action, ['add_recipe_ingredient', 'update_recipe_ingredient', 'delete_recipe_ingredient'], true);
        $overrideEdit = in_array($action, ['save_cost_source', 'save_batch_yield', 'clear_batch_yield'], true);
        if ($overrideEdit && $costOverrides === null) {
            throw new RuntimeException('Chưa sẵn sàng lưu thiết lập riêng cho tính cost.');
        }
        if (!$recipeEdit && !$overrideEdit && !$storageReady) {
            throw new RuntimeException('Chưa thể lưu dữ liệu tính cost.');
        }

        if (!$selectedProduct && in_array($action, ['save_manual', 'clear_manual', 'save_line_cost', 'clear_line_cost'], true)) {
            throw new InvalidArgumentException('Cost nhập tay áp dụng cho món Cafe.');
        }
        $saved = 'manual';
        if ($recipeEdit) {
            $add = $action === 'add_recipe_ingredient';
            $remove = $action === 'delete_recipe_ingredient';
            $lineKey = is_string($_POST['line_key'] ?? null) ? $_POST['line_key'] : '';
            $line = $selectedLines[$lineKey] ?? null;
            if ($editableRecipe === null || $recipeRevision !== ($_POST['recipe_revision'] ?? null) || (!$add && !$line)) {
                throw new InvalidArgumentException('Công thức đã thay đổi. Mở lại trang để xem bản mới nhất.');
            }
            $measure = $remove ? [] : cafeCostPostedIngredientMeasure($_POST, $recipeHasVariants);
            $name = $add && is_string($_POST['ingredient_name'] ?? null) ? trim($_POST['ingredient_name']) : '';
            if ($add && ($name === '' || strlen($name) > 360 || preg_match('/[\x00-\x1f]/', $name))) {
                throw new InvalidArgumentException('Nhập tên nguyên liệu trên một dòng.');
            }

            recipeWriteDataFile(static function (array $data) use ($editableCode, $recipeRevision, $selectedBase, $selectedProduct, $selectedLines, $line, $measure, $name, $add, $remove): array {
                $recipe = $data['recipes'][$editableCode] ?? null;
                $currentMapping = $selectedProduct ? recipeFindProductMappingInData($data, $selectedProduct['name']) : null;
                $items = $recipe['ingredients'] ?? [];
                if (!is_array($recipe) || ($selectedBase && !recipeIsCafeBase($recipe))
                    || ($selectedProduct && (recipeIsCafeBase($recipe) || ($currentMapping['recipe_code'] ?? null) !== $editableCode))
                    || hash('sha256', serialize([$editableCode, $items])) !== $recipeRevision) {
                    throw new InvalidArgumentException('Công thức đã thay đổi. Mở lại trang để xem bản mới nhất.');
                }
                if ($add && count($items) >= 100) {
                    throw new InvalidArgumentException('Công thức có tối đa 100 dòng nguyên liệu.');
                }
                // Pin existing keys so deleting one of two identical rows never moves its cost to the other.
                foreach ($selectedLines as $itemLine) {
                    $index = $itemLine['recipeIndex'];
                    $items[$index]['cost_source_key'] ??= $itemLine['overrideKey'];
                    $items[$index]['cost_line_instance'] ??= $itemLine['lineInstance'];
                }
                if ($add) {
                    $items[] = $measure + ['name' => $name, 'cost_source_key' => bin2hex(random_bytes(32)), 'cost_line_instance' => bin2hex(random_bytes(16))];
                } elseif ($remove) {
                    unset($items[$line['recipeIndex']]);
                } else {
                    $index = $line['recipeIndex'];
                    if (($items[$index]['amount'] ?? '') !== $measure['amount'] || ($items[$index]['unit'] ?? '') !== $measure['unit']) {
                        $items[$index]['cost_measure_before_edit'] ??= ['amount' => $items[$index]['amount'] ?? '', 'unit' => $items[$index]['unit'] ?? ''];
                        $items[$index] = $measure + $items[$index];
                    }
                }
                $items = array_values($items);
                foreach ($items as $index => &$item) {
                    $item['sort_order'] = $index + 1;
                }
                unset($item);
                $data['recipes'][$editableCode]['ingredients'] = $items;
                $data['recipes'][$editableCode]['updated_at'] = $data['updated_at'] = date(DATE_ATOM);
                return $data;
            });
            $saved = $remove ? 'ingredient_deleted' : 'ingredient_saved';
        } elseif ($overrideEdit) {
            $lineKey = is_string($_POST['line_key'] ?? null) ? $_POST['line_key'] : '';
            $overrideKey = is_string($_POST['override_key'] ?? null) ? $_POST['override_key'] : '';
            $line = $selectedLines[$lineKey] ?? null;
            $batchEdit = in_array($action, ['save_batch_yield', 'clear_batch_yield'], true);
            $batch = $lineKey === '' && $selectedBase ? $selected : ($line['base'] ?? null);
            $expectedKey = $batchEdit ? ($batch['yield_override_key'] ?? null) : ($line['overrideKey'] ?? null);
            if ($expectedKey === null || $overrideKey !== $expectedKey) {
                throw new InvalidArgumentException('Công thức đã thay đổi. Mở lại trang để xem bản mới nhất.');
            }

            if ($action === 'save_cost_source') {
                $reference = $_POST['purchase_ref'] ?? null;
                if (!is_string($reference) || ($reference !== '' && !isset($baseOptions[$reference]) && !isset($rawOptions[$reference])
                    && !(cafeCostIsPurchaseReference($reference) && isset($purchaseLookup[$reference])))) {
                    throw new InvalidArgumentException('Chọn nguồn cost trong danh sách.');
                }
                if ($selectedBase && $reference === 'base:' . $baseCode) {
                    throw new InvalidArgumentException('Một mẻ sơ chế không thể dùng chính thành phẩm của mẻ đó.');
                }
                $source = $reference === '' ? null : $reference;
                $stmt = $db->prepare('INSERT INTO cafe_cost_recipe_overrides (target_key, source_ref) VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE source_ref=VALUES(source_ref)');
                $stmt->bind_param('ss', $overrideKey, $source);
                $saved = $source === null ? 'source_cleared' : 'source';
            } else {
                $clear = $action === 'clear_batch_yield';
                $quantity = null;
                $unit = null;
                if (!$clear) {
                    $quantity = cafeCostInputQuantity($_POST['quantity'] ?? null);
                    $unit = is_string($_POST['unit'] ?? null) ? trim($_POST['unit']) : '';
                    if ((float)$quantity <= 0 || !isset(cafeCostYieldUnits()[$unit])) {
                        throw new InvalidArgumentException('Nhập lượng thành phẩm lớn hơn 0 và chọn đơn vị.');
                    }
                }
                $stmt = $db->prepare('INSERT INTO cafe_cost_recipe_overrides (target_key, quantity, unit) VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE quantity=VALUES(quantity), unit=VALUES(unit)');
                $stmt->bind_param('sss', $overrideKey, $quantity, $unit);
                $saved = $clear ? 'quantity_cleared' : 'yield';
            }
        } elseif ($action === 'save_manual') {
            $manualAmount = is_string($_POST['amount'] ?? null) ? trim($_POST['amount']) : '';
            $manualNote = is_string($_POST['note'] ?? null) ? trim($_POST['note']) : '';
            $amount = cafeCostManualAmount($manualAmount);
            if (mb_strlen($manualNote, 'UTF-8') > 250) {
                throw new InvalidArgumentException('Ghi chú có tối đa 250 ký tự.');
            }
            $stmt = $db->prepare(
                'INSERT INTO cafe_product_costs (product_id, amount, note) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE amount=VALUES(amount), note=VALUES(note)'
            );
            $stmt->bind_param('iss', $selectedId, $amount, $manualNote);
        } elseif ($action === 'clear_manual') {
            $stmt = $db->prepare('DELETE FROM cafe_product_costs WHERE product_id = ?');
            $stmt->bind_param('i', $selectedId);
            $saved = 'cleared';
        } elseif (in_array($action, ['save_line_cost', 'clear_line_cost', 'save_package', 'clear_package'], true)) {
            if (!$ingredientStorageReady) {
                throw new RuntimeException('Kho lưu cost từng dòng chưa sẵn sàng.');
            }
            $lineKey = is_string($_POST['line_key'] ?? null) ? $_POST['line_key'] : '';
            $line = $selectedLines[$lineKey] ?? null;
            if (!$line) {
                throw new InvalidArgumentException('Công thức đã thay đổi. Mở lại món rồi nhập cost.');
            }

            if ($action === 'save_line_cost') {
                $amount = cafeCostManualAmount($_POST['amount'] ?? null);
                $stmt = $db->prepare(
                    'INSERT INTO cafe_product_ingredient_costs (product_id, ingredient_line_key, amount) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE amount=VALUES(amount)'
                );
                $stmt->bind_param('iss', $selectedId, $lineKey, $amount);
                $saved = 'line';
            } elseif ($action === 'clear_line_cost') {
                $stmt = $db->prepare('DELETE FROM cafe_product_ingredient_costs WHERE product_id = ? AND ingredient_line_key = ?');
                $manualLineKey = $line['manualLineKey'];
                $stmt->bind_param('is', $selectedId, $manualLineKey);
                $saved = 'line_cleared';
            } else {
                $purchase = $line['purchase'];
                if (!$line['packageUnits'] || ($purchase['source'] . ':' . $purchase['id']) !== ($_POST['purchase_record'] ?? null)) {
                    throw new InvalidArgumentException('Khoản mua đã thay đổi. Mở lại món rồi nhập quy đổi.');
                }
                $source = $purchase['source'];
                $purchaseId = (string)$purchase['id'];
                if ($action === 'save_package') {
                    $quantity = cafeCostInputQuantity($_POST['quantity'] ?? null);
                    $unit = is_string($_POST['unit'] ?? null) ? $_POST['unit'] : '';
                    if (!isset($line['packageUnits'][$unit]) || (float)$quantity <= 0) {
                        throw new InvalidArgumentException('Nhập số lượng quy đổi lớn hơn 0 và chọn đúng đơn vị.');
                    }
                    [$dimension] = cafeCostUnit($unit);
                    $stmt = $db->prepare(
                        'INSERT INTO cafe_purchase_package_sizes (purchase_source, purchase_id, dimension, quantity, unit) VALUES (?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE quantity=VALUES(quantity), unit=VALUES(unit)'
                    );
                    $stmt->bind_param('sssss', $source, $purchaseId, $dimension, $quantity, $unit);
                    $saved = 'package';
                } else {
                    $dimension = cafeCostUnit($line['package']['unit'] ?? '')[0] ?? null;
                    if ($dimension === null || $dimension !== ($_POST['package_dimension'] ?? null)) {
                        throw new InvalidArgumentException('Quy đổi đã thay đổi. Mở lại món rồi bỏ quy đổi.');
                    }
                    $stmt = $db->prepare('DELETE FROM cafe_purchase_package_sizes WHERE purchase_source = ? AND purchase_id = ? AND dimension = ?');
                    $stmt->bind_param('sss', $source, $purchaseId, $dimension);
                    $saved = 'package_cleared';
                }
            }
        } else {
            throw new InvalidArgumentException('Thao tác không hợp lệ.');
        }
        if (!$recipeEdit) {
            $stmt->execute();
        }
        header('Location: cafe_cost.php?' . http_build_query($salesQuery + $selectionQuery + ['saved' => $saved]) . '#cost-detail', true, 303);
        exit;
    } catch (InvalidArgumentException $exception) {
        http_response_code(422);
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Cafe cost update: ' . $exception->getMessage());
        http_response_code(503);
        $error = in_array($action, ['save_package', 'clear_package'], true) && $exception instanceof mysqli_sql_exception && $exception->getCode() === 1054
            ? 'Chạy migration_cafe_cost_package_dimensions.sql để lưu quy đổi theo từng loại đơn vị.'
            : 'Chưa lưu được thay đổi. Vui lòng thử lại.';
    }
}

$saveMessages = [
    'manual' => 'Đã lưu cost nhập tay.',
    'cleared' => 'Đã bỏ cost nhập tay.',
    'source' => 'Đã lưu nguồn riêng cho dòng tính cost.',
    'source_cleared' => 'Đã dùng lại nguồn cost mặc định.',
    'line' => 'Đã lưu cost cho dòng nguyên liệu.',
    'line_cleared' => 'Đã bỏ cost nhập tay của dòng nguyên liệu.',
    'package' => 'Đã lưu quy đổi cho khoản mua.',
    'package_cleared' => 'Đã bỏ quy đổi của khoản mua.',
    'yield' => 'Đã lưu lượng thành phẩm dùng để tính cost.',
    'quantity_cleared' => 'Đã bỏ định lượng riêng cho tính cost.',
    'ingredient_saved' => 'Đã lưu nguyên liệu vào công thức và tính lại cost.',
    'ingredient_deleted' => 'Đã xóa nguyên liệu khỏi công thức và tính lại cost.',
];
$saved = $_GET['saved'] ?? '';
$success = !$isPost && is_string($saved) ? ($saveMessages[$saved] ?? '') : '';
$variantSummary = [];
if ($selectedProduct && $sharedVariant === null) {
    $variantLabels = ['nóng' => 'Nóng', 'đá' => 'Đá'];
    $activeVariant = recipeNormalizeProductName($selected['variant']);
    $activeMapping = $productMapping;
    if (isset($variantLabels[$activeVariant], $activeMapping['recipe_code'])) {
        $pairedProducts = [$activeVariant => $selectedProduct];
        foreach ($products as $candidate) {
            $mapping = $catalog['lookup'][recipeNormalizeProductName($candidate['name'])] ?? null;
            $variant = recipeNormalizeProductName($mapping['variant'] ?? '');
            if (($mapping['recipe_code'] ?? '') === $activeMapping['recipe_code'] && isset($variantLabels[$variant])) {
                $pairedProducts[$variant] ??= $candidate;
            }
        }
        if (count($pairedProducts) === 2) {
            foreach ($variantLabels as $variant => $label) {
                $product = $pairedProducts[$variant];
                $id = (int)$product['id'];
                $cost = $id === $selectedId ? $selected : cafeCostCalculate($catalog, $product, $costContext, $lineCosts[$id] ?? []);
                $variantSummary[] = ['query' => ['product' => $id], 'label' => $label, 'cost' => $overrides[$id]['amount'] ?? $cost['cost'], 'active' => $id === $selectedId];
            }
        }
    }
}
$menuGroups = [];
$menuWithCost = 0;
$menuCostSum = 0.0;
$costsForSales = [];
$usedPurchaseSeries = [];
foreach ($products as $id => $product) {
    $active = $selectedProduct && $id === $selectedId;
    $manualCost = $overrides[$id]['amount'] ?? null;
    $variantCosts = [];
    if ($active ? $sharedVariant !== null : cafeCostUsesSharedVariants($catalog, $product)) {
        $hasManualLines = false;
        foreach ($sharedLabels as $variant => $label) {
            $isCurrent = $active && $sharedVariant === $variant;
            $calculated = $isCurrent ? $selected : cafeCostCalculate($catalog, $product, $costContext, $lineCosts[$id] ?? [], $label);
            $usedPurchaseSeries += $calculated['purchase_series'] ?? [];
            $variantCosts[$label] = $manualCost ?? $calculated['cost'];
            $hasManualLines = $hasManualLines || $calculated['has_manual_lines'];
            if ($active) {
                $variantSummary[] = ['query' => ['product' => $id, 'cost_variant' => $variant], 'label' => $label, 'cost' => $variantCosts[$label], 'active' => $isCurrent];
            }
        }
        $cost = null;
        $missing = in_array(null, $variantCosts, true);
    } else {
        $calculated = $active ? $selected : cafeCostCalculate($catalog, $product, $costContext, $lineCosts[$id] ?? []);
        $usedPurchaseSeries += $calculated['purchase_series'] ?? [];
        $cost = $manualCost ?? $calculated['cost'];
        $hasManualLines = $calculated['has_manual_lines'];
        $missing = $cost === null;
    }
    $status = $manualCost !== null ? 'manual' : ($missing ? 'missing' : ($hasManualLines ? 'lines' : 'auto'));
    $categoryId = (int)$product['category_id'];
    $sellingPrice = (float)$product['price'] - (float)$product['bakery_revenue_amount'];
    $menuGroups[$categoryId] ??= ['name' => $product['category_name'] ?: 'Chưa phân loại', 'rows' => [],
        'withCost' => 0, 'costSum' => 0.0, 'withRatio' => 0, 'ratioSum' => 0.0];
    $menuGroups[$categoryId]['rows'][] = compact('id', 'product', 'cost', 'status', 'variantCosts', 'sellingPrice');
    $productCost = $missing ? null : ($variantCosts ? array_sum($variantCosts) / count($variantCosts) : (float)$cost);
    $costsForSales[$id] = ['cost' => $productCost,
        'estimated' => $productCost !== null && $variantCosts && min($variantCosts) != max($variantCosts)];
    if (!$missing) {
        $menuWithCost++;
        $menuCostSum += $productCost;
        $menuGroups[$categoryId]['withCost']++;
        $menuGroups[$categoryId]['costSum'] += $productCost;
        if ($sellingPrice > 0) {
            $menuGroups[$categoryId]['withRatio']++;
            $menuGroups[$categoryId]['ratioSum'] += $productCost / $sellingPrice;
        }
    }
}
$menuTotal = count($products);
$salesAnalysis = null;
try {
    $salesAnalysis = cafeCostSalesAnalysis($db, $products, $costsForSales, $salesFrom, $salesTo);
} catch (mysqli_sql_exception $exception) {
    error_log('Cafe cost sales analytics: ' . $exception->getMessage());
}
$priceRises = [];
foreach (array_intersect_key($priceChanges, $usedPurchaseSeries) as $series => $change) {
    $current = $change['current'];
    $lot = $current['source'] . ':' . $current['id'];
    $rawId = str_starts_with($series, 'raw:') ? (int)substr($series, 4) : null;
    if (!isset($priceRises[$lot]) || $rawId !== null) {
        $priceRises[$lot] = $change + ['name' => $rawIngredients[$rawId]['name'] ?? $current['item_name']];
    }
}
usort($priceRises, static fn (array $a, array $b): int => ($b['increase'] <=> $a['increase']) ?: strcmp($a['name'], $b['name']));
?>
<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" href="favicon.svg">
<title>Tính cost Cafe — GHÉ</title>
<style>
.cost-detail { scroll-margin-top:calc(var(--pos-nav-height, 64px) + 12px); }
.cost-detail-head { display:flex; justify-content:space-between; flex-wrap:wrap; gap:12px; margin-bottom:14px; }
.cost-detail-head h2, .cost-manual h3 { margin-bottom:6px; }
.cost-price { font-size:22px; font-weight:700; }
.cost-lines th, .cost-lines td { vertical-align:top; }
.cost-lines .text-right { text-align:right; white-space:nowrap; }
.cost-lines { min-width:630px; }
.cost-inline-form { display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin-top:6px; }
.cost-inline-form .form-input { width:7rem; }
.cost-inline-form .form-select { width:auto; }
.cost-line-form { justify-content:flex-end; }
@media screen and (max-width:900px) {
  .cost-lines[data-pos-ready] > tbody > tr > td:nth-child(n+3) { grid-column:1 / -1; }
  .cost-line-form { justify-content:flex-start; }
}
.cost-tags { display:block; margin-top:4px; }
.cost-source-dialog { width:min(560px, calc(100% - 24px)); max-height:85vh; margin:auto; padding:18px; border:1px solid var(--s200); border-radius:var(--r-lg); background:var(--white); color:var(--s900); }
.cost-source-dialog::backdrop { background:rgba(0,0,0,.38); }
.cost-source-dialog [hidden] { display:none; }
.cost-source-header { display:flex; justify-content:space-between; align-items:start; gap:12px; }
.cost-recipe-actions { display:flex; flex-wrap:wrap; gap:6px; margin-top:6px; }
.cost-recipe-quantities { display:grid; grid-template-columns:repeat(auto-fit,minmax(110px,1fr)); gap:8px; }
.cost-product-details { overflow-anchor:none; }
.cost-product-details > td { padding:0; }
.cost-product-details .cost-detail { box-shadow:none; margin:0; }
.cost-source-results { display:grid; gap:6px; margin:10px 0; }
.cost-source-results .btn { justify-content:start; width:100%; text-align:left; white-space:normal; overflow-wrap:anywhere; }
.cost-variant-summary { display:flex; flex-wrap:wrap; gap:8px; }
.cost-variant-summary > * { display:grid; gap:4px; min-width:110px; padding:8px 12px; border:1px solid var(--s200); border-radius:var(--r-sm); }
.cost-variant-summary [aria-current="true"] { background:var(--p-lt); border-color:var(--p); }
.cost-meta { margin:8px 0; }
.cost-manual { margin-top:16px; }
.cost-overview { margin-bottom:18px; }
.cost-overview .section-title { margin-bottom:10px; }
.page-content .cost-overview .stats-grid { grid-template-columns:repeat(3,minmax(0,1fr)); }
.cost-overview .tbl-wrap { margin-top:12px; }
.cost-overview-table th[scope="row"] { padding:10px 14px; text-align:left; border-bottom:1px solid var(--s100); }
.cost-overview-table tbody tr:last-child th { border-bottom:0; }
.cost-overview-table .overview-number { text-align:right; white-space:nowrap; }
.cost-insights { margin-bottom:20px; scroll-margin-top:calc(var(--pos-nav-height, 64px) + 12px); }
.cost-insights-header, .cost-insights-periods { display:flex; align-items:center; flex-wrap:wrap; gap:8px; }
.cost-insights-header { justify-content:space-between; margin-bottom:12px; }
.page-content .cost-insights .stats-grid { grid-template-columns:repeat(4,minmax(0,1fr)); }
.cost-insights-table { margin-top:10px; }
.cost-insights-table summary { cursor:pointer; font-weight:700; }
.cost-insights-table .tbl-wrap { margin-top:8px; }
.cost-insights-priorities { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,380px),1fr)); align-items:start; gap:12px; }
.cost-insights-priorities > .card { margin-top:12px; }
.cost-insights-priorities th[scope="col"] { white-space:normal; }
@media screen and (max-width:900px) {
  .page-content .cost-insights .stats-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
.cost-category-heading { scroll-margin-top:calc(var(--pos-nav-height, 64px) + 12px); }
.cost-category-heading > th { padding:9px 14px; text-align:left; background:var(--p-lt); color:var(--p); font-weight:750; }
@media screen and (max-width:600px) {
  .page-content .cost-overview .stats-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .cost-overview .stat-card:last-child { grid-column:1 / -1; }
  .cost-overview-table th[scope="col"] { white-space:normal; }
}
@media screen and (max-width:900px) {
  #cost-menu-table[data-pos-ready] > tbody > .cost-category-heading[data-pos-record] { border:0; padding:0; box-shadow:none; }
  #cost-menu-table[data-pos-ready] > tbody > .cost-category-heading > th { padding:9px 14px; border-radius:var(--r-sm); }
}
.cost-notice { margin-bottom:12px; }
</style>
</head>
<body>
<?php require __DIR__ . '/menu.php'; ?>
<main class="page-content">
  <header class="page-hdr">
    <div class="page-hdr-left">
      <h1>Tính cost Cafe</h1>
      <p>Chi phí nguyên liệu mỗi phần, theo giá mua mới nhất có trong Báo cáo tiền chi.</p>
    </div>
    <div class="cost-insights-periods">
      <a class="btn btn-secondary" href="#cost-menu-table">Danh sách món</a>
      <a class="btn btn-secondary" href="expense_report.php">Báo cáo tiền chi</a>
    </div>
  </header>

  <?php foreach ($warnings as $warning): ?>
  <div class="alert alert-warn cost-notice"><?= cafeCostH($warning) ?></div>
  <?php endforeach; ?>
  <?php if ($error !== '' && !$selected): ?>
  <div class="alert alert-err cost-notice" role="alert"><?= cafeCostH($error) ?></div>
  <?php endif; ?>

  <?php if ($products || $error === ''): ?>
  <section class="cost-overview" aria-labelledby="cost-overview-title">
    <h2 class="section-title" id="cost-overview-title">Tổng hợp cost Cafe</h2>
    <div class="stats-grid">
      <div class="stat-card">
        <div class="stat-label">Tổng số món</div>
        <div class="stat-value"><?= $menuTotal ?></div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Món đã đủ cost</div>
        <div class="stat-value c-green"><?= $menuWithCost ?></div>
        <div class="stat-sub"><?= $menuTotal - $menuWithCost ?> món còn thiếu cost</div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Cost trung bình toàn menu</div>
        <div class="stat-value money"><?= $menuWithCost > 0 ? cafeCostMoney($menuCostSum / $menuWithCost) : '—' ?></div>
        <div class="stat-sub">Tính trên món đã đủ cost</div>
      </div>
    </div>
    <?php if ($menuGroups): ?>
    <p class="cost-meta text-muted text-sm">Mỗi mã món có trọng số như nhau. Với một mã dùng chung cho Nóng và Đá, lấy trung bình hai phiên bản khi cả hai đã có cost. Tỷ lệ trung bình tính trên các món đủ cost và có giá bán phần Cafe lớn hơn 0.</p>
    <div class="tbl-wrap">
      <table class="tbl cost-overview-table" aria-label="Cost trung bình theo danh mục">
        <thead><tr><th scope="col">Danh mục</th><th scope="col" class="overview-number">Đủ cost / Tổng món</th><th scope="col" class="overview-number">Cost trung bình</th><th scope="col" class="overview-number">Cost / Giá bán trung bình</th></tr></thead>
        <tbody>
          <?php foreach ($menuGroups as $categoryId => $group): ?>
          <tr>
            <th scope="row"><a href="#cost-category-<?= $categoryId ?>"><?= cafeCostH($group['name']) ?></a></th>
            <td class="overview-number money"><?= $group['withCost'] ?> / <?= count($group['rows']) ?></td>
            <td class="overview-number money"><?= $group['withCost'] > 0 ? cafeCostMoney($group['costSum'] / $group['withCost']) : '—' ?></td>
            <td class="overview-number money"><?= cafeCostPercent($group['ratioSum'], $group['withRatio']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </section>
  <?php endif; ?>
  <?php require __DIR__ . '/site/cafe-cost-analytics-panel.php'; ?>

  <?php $detailHtml = ''; if ($selected): ob_start(); ?>
  <section class="card cost-detail" id="cost-detail" aria-labelledby="cost-detail-title">
    <?php if ($error !== ''): ?>
    <div class="alert alert-err cost-notice" role="alert"><?= cafeCostH($error) ?></div>
    <?php elseif ($success !== ''): ?>
    <div class="alert alert-ok cost-notice" role="status"><?= cafeCostH($success) ?></div>
    <?php endif; ?>
    <?php $activeCost = $selectedBase ? $selected['batch_cost'] : ($manual['amount'] ?? $selected['cost']); ?>
    <div class="cost-detail-head">
      <div>
        <h2 id="cost-detail-title" class="section-title"><?= cafeCostH($selectedBase['name'] ?? $selectedProduct['name']) ?></h2>
        <?php if ($selectedBase): ?>
        <?php if ($selected['yield'] !== null): ?>
        <p class="text-muted text-sm">Mỗi mẻ thu được <?= cafeCostH($selected['yield']['quantity'] . ' ' . $selected['yield']['unit']) ?><?= $selected['yield_from_cost'] ? ' · Chỉ dùng tính cost' : '' ?></p>
        <?php endif; ?>
        <?php if ($costOverrides !== null && isset($selected['yield_override_key'])): ?>
        <?php cafeCostYieldForm($selectionField, $selectionValue, $selected['yield_override_key'], '', $selected['yield']['unit'] ?? '', $selected['yield']['quantity'] ?? null); ?>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm mt-4" href="ingredients.php?edit=<?= rawurlencode($baseCode) ?>">Sửa công thức và sản lượng mẻ</a>
        <?php elseif ($selected['recipe'] !== ''): ?>
        <p class="text-muted text-sm"><?= cafeCostH($selected['recipe']) ?><?= $selected['variant'] !== '' ? ' · ' . cafeCostH($selected['variant']) : '' ?></p>
        <?php endif; ?>
        <?php if ($editableRecipe !== null): ?>
        <button type="button" class="btn btn-secondary btn-sm mt-4" data-cost-recipe-action="add" aria-haspopup="dialog">＋ Thêm nguyên liệu</button>
        <?php elseif ($selectedProduct && $editableCode === '' && (float)$selectedProduct['bakery_revenue_amount'] === 0.0): ?>
        <a class="btn btn-secondary btn-sm mt-4" href="recipes.php?product_id=<?= (int)$selectedId ?>">Mở Công thức</a>
        <?php endif; ?>
      </div>
      <div>
        <?php if ($variantSummary): ?>
        <nav class="cost-variant-summary" aria-label="Cost Nóng và Đá">
          <?php foreach ($variantSummary as $variant): ?>
          <a href="?<?= cafeCostH(http_build_query($salesQuery + $variant['query'])) ?>#cost-detail"<?= isset($variant['query']['cost_variant']) ? ' data-view-cost-variant' : '' ?><?= $variant['active'] ? ' aria-current="true"' : '' ?>>
            <span class="text-sm">Cost <?= cafeCostH($variant['label']) ?></span>
            <strong class="money"><?= $variant['cost'] !== null ? cafeCostMoney((float)$variant['cost']) : 'Chưa có cost' ?></strong>
          </a>
          <?php endforeach; ?>
        </nav>
        <?php else: ?>
        <div class="cost-price money"><?= $activeCost !== null ? cafeCostMoney((float)$activeCost) : 'Chưa có cost' ?></div>
        <?php endif; ?>
        <?php if ($selectedBase): ?>
        <span class="badge badge-blue">Cost mỗi mẻ sơ chế</span>
        <?php elseif ($manual): ?>
        <span class="badge badge-blue">Nhập tay</span>
        <?php elseif ($selected['cost'] !== null): ?>
        <span class="badge <?= $selected['has_manual_lines'] ? 'badge-blue' : 'badge-green' ?>"><?= $selected['has_manual_lines'] ? 'Theo từng dòng' : 'Tự tính' ?></span>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($selected['reason'] !== ''): ?>
    <p class="cost-meta text-muted"><?= cafeCostH($selected['reason']) ?></p>
    <?php elseif ($manual): ?>
    <p class="cost-meta text-muted">Cost theo công thức <?= cafeCostMoney($selected['cost']) ?>.</p>
    <?php endif; ?>

    <?php if ($selected['lines']): ?>
    <div class="tbl-wrap">
      <table class="tbl cost-lines" data-pos-cards>
        <thead><tr><th scope="col">Nguyên liệu</th><th scope="col">Định lượng</th><th scope="col">Nguồn cost</th><th scope="col" class="text-right">Cost</th></tr></thead>
        <tbody>
          <?php foreach ($selected['lines'] as $line): ?>
          <tr>
            <td><?= cafeCostH($line['name']) ?></td>
            <td>
              <?= cafeCostH(trim($line['amount'] . ' ' . $line['unit'])) ?>
              <?php if ($line['unusedInVariant']): ?><div class="text-muted text-sm">Không dùng cho bản <?= cafeCostH($selected['variant']) ?></div><?php endif; ?>
              <?php if ($editableRecipe !== null): ?>
              <div class="cost-recipe-actions">
                <button type="button" class="btn btn-secondary btn-sm" data-cost-recipe-action="update" data-line-key="<?= $line['lineKey'] ?>"
                        data-name="<?= cafeCostH($line['name']) ?>" data-fields="<?= cafeCostH(json_encode(cafeCostIngredientEditFields($line), JSON_INVALID_UTF8_SUBSTITUTE)) ?>"
                        aria-label="Sửa định lượng <?= cafeCostH($line['name']) ?>" aria-haspopup="dialog">Sửa</button>
                <button type="button" class="btn btn-secondary btn-sm" data-cost-recipe-action="delete" data-line-key="<?= $line['lineKey'] ?>"
                        data-name="<?= cafeCostH($line['name']) ?>" aria-label="Xóa <?= cafeCostH($line['name']) ?> khỏi công thức" aria-haspopup="dialog">Xóa</button>
              </div>
              <?php endif; ?>
            </td>
            <td>
              <?php if ($line['raw']): ?>
              <div class="text-sm text-muted">Nguyên liệu thô · <?= cafeCostH($line['raw']['name']) ?></div>
              <?php endif; ?>
              <?php if ($line['base'] !== null): $base = $line['base']; ?>
              <?php if ($base['name'] !== null): ?>
              <a class="fw-600" href="?<?= cafeCostH(http_build_query($salesQuery + ['base' => $base['code']])) ?>#cost-detail"><?= cafeCostH($base['name']) ?></a>
              <div class="text-sm text-muted">
                Mẻ sơ chế
                <?php if ($base['cost'] !== null): ?>
                · <?= cafeCostMoney($base['cost']) ?> / <?= cafeCostH($base['yield']['quantity'] . ' ' . $base['yield']['unit']) ?>
                <?php endif; ?>
                <?= $base['yield_from_cost'] ? ' · Định lượng riêng cho cost' : '' ?>
              </div>
              <?php endif; ?>
              <?php elseif ($line['purchase']): $purchase = $line['purchase']; ?>
              <strong><?= cafeCostH($purchase['item_name']) ?></strong>
              <div class="text-sm text-muted">
                <?= cafeCostH($purchase['source_label']) ?> · <a href="expense_report.php?month=<?= rawurlencode(substr($purchase['purchase_date'], 0, 7)) ?>"><?= date('d/m/Y', strtotime($purchase['purchase_date'])) ?></a>
                <?php if ($purchase['unit_price'] !== null): ?>
                · <?= cafeCostMoney($purchase['unit_price'], 2) ?><?= $purchase['unit'] !== '' ? ' / ' . cafeCostH($purchase['unit']) : '' ?>
                <?php else: ?>
                · Tổng chi <?= cafeCostMoney((float)$purchase['total_amount']) ?>
                <?php endif; ?>
              </div>
              <?php if ($purchase['quantity_from_name']): ?>
              <div class="text-muted text-sm">Đọc từ tên khoản mua: <?= rtrim(rtrim(number_format((float)$purchase['quantity'], 6, ',', '.'), '0'), ',') ?> <?= cafeCostH($purchase['unit']) ?></div>
              <?php endif; ?>
              <?php if ($ingredientStorageReady && $line['packageUnits']): ?>
              <?php
              $packageUnits = $line['packageUnits'];
              $countUnit = count($packageUnits) === 1 ? array_key_first($packageUnits) : null;
              $packageLabel = $countUnit !== null
                  ? 'Số ' . $countUnit . ($line['packageWholePurchase'] ? ' trong cả khoản mua' : ' trong 1 ' . $purchase['unit'])
                  : ($line['packageWholePurchase'] ? 'Khối lượng hoặc thể tích cả khoản mua' : 'Khối lượng hoặc thể tích mỗi ' . $purchase['unit']);
              $savedUnit = cafeCostUnit($line['package']['unit'] ?? '');
              $selectedUnit = $countUnit;
              foreach ($packageUnits as $unit => $label) {
                  if ($savedUnit === cafeCostUnit($unit)) {
                      $selectedUnit = $unit;
                      break;
                  }
              }
              ?>
              <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="<?= $selectionField ?>" value="<?= cafeCostH($selectionValue) ?>">
                <input type="hidden" name="line_key" value="<?= $line['lineKey'] ?>">
                <input type="hidden" name="purchase_record" value="<?= cafeCostH($purchase['source'] . ':' . $purchase['id']) ?>">
                <?php if ($savedUnit !== null): ?>
                <input type="hidden" name="package_dimension" value="<?= cafeCostH($savedUnit[0]) ?>">
                <?php endif; ?>
                <label class="form-label mt-8" for="package-<?= $line['lineKey'] ?>"><?= cafeCostH($packageLabel) ?></label>
                <div class="cost-inline-form">
                  <input class="form-input" type="text" id="package-<?= $line['lineKey'] ?>" name="quantity" inputmode="decimal" maxlength="16" placeholder="Số lượng" required value="<?= $savedUnit !== null ? cafeCostH(rtrim(rtrim($line['package']['quantity'], '0'), '.')) : '' ?>">
                  <select class="form-select" name="unit" aria-label="Đơn vị quy đổi" required>
                    <option value="">Đơn vị</option>
                    <?php foreach ($packageUnits as $unit => $label): ?>
                    <option value="<?= cafeCostH($unit) ?>"<?= $selectedUnit === $unit ? ' selected' : '' ?>><?= cafeCostH($label) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <button class="btn btn-secondary btn-sm" type="submit" name="action" value="save_package">Lưu quy đổi</button>
                  <?php if ($line['package']): ?>
                  <button class="btn btn-secondary btn-sm" type="submit" name="action" value="clear_package" formnovalidate>Bỏ quy đổi</button>
                  <?php endif; ?>
                </div>
              </form>
              <?php endif; ?>
              <?php elseif ($line['raw'] !== null && $line['cost'] === null): ?>
              <a class="text-sm" href="expense_report.php">Mở Báo cáo tiền chi</a>
              <div class="text-muted text-sm">Chọn nguyên liệu thô này trên khoản mua và điền số lượng, đơn vị mua.</div>
              <?php elseif ($line['raw'] === null && $line['link'] !== null): ?>
              <span class="text-muted">Khoản mua đã ghép hiện không còn trong danh sách.</span>
              <?php endif; ?>
              <?php if ($line['issue'] !== ''): ?>
              <span class="cost-tags text-muted text-sm"><?= cafeCostH($line['issue']) ?></span>
              <?php endif; ?>
              <?php if ($costOverrides !== null && isset($line['base']['yield_override_key'])): ?>
              <?php cafeCostYieldForm($selectionField, $selectionValue, $line['base']['yield_override_key'], $line['lineKey'], $line['base']['yield']['unit'] ?? '', $line['base']['yield']['quantity'] ?? null); ?>
              <?php endif; ?>
              <?php if ($costOverrides !== null): ?>
              <div class="cost-inline-form">
                <button type="button" class="btn btn-secondary btn-sm" aria-haspopup="dialog" data-cost-source-picker
                        data-line-key="<?= $line['lineKey'] ?>" data-override-key="<?= $line['overrideKey'] ?>"
                        data-ingredient="<?= cafeCostH($line['name']) ?>" data-current-source="<?= cafeCostH($line['sourceOverride'] ?? '') ?>">Tìm nguồn cost</button>
                <?php if ($line['sourceOverride'] !== null): ?><span class="text-muted text-sm">Nguồn riêng cho cost</span><?php endif; ?>
              </div>
              <?php endif; ?>
            </td>
            <td class="text-right">
              <?php if ($line['cost'] !== null): ?>
              <span class="money"><?= cafeCostMoney($line['cost'], 2) ?></span>
              <?php else: ?>
              <span class="text-muted">—</span>
              <?php endif; ?>
              <?php if ($selectedProduct && $ingredientStorageReady && ($line['cost'] === null || $line['manual'] !== null)): ?>
              <form method="post" class="cost-inline-form cost-line-form">
                <?= csrf_field() ?>
                <input type="hidden" name="product_id" value="<?= (int)$selectedId ?>">
                <input type="hidden" name="line_key" value="<?= $line['lineKey'] ?>">
                <input class="form-input money" type="text" name="amount" inputmode="numeric" data-money-input data-money-max-digits="12"
                       aria-label="Cost mỗi phần của <?= cafeCostH($line['name']) ?>" placeholder="Cost mỗi phần" required value="<?= $line['manual'] !== null ? number_format((float)$line['manual'], 0, ',', '.') : '' ?>">
                <button class="btn btn-secondary btn-sm" type="submit" name="action" value="save_line_cost">Lưu cost</button>
                <?php if ($line['manual'] !== null): ?>
                <button class="btn btn-secondary btn-sm" type="submit" name="action" value="clear_line_cost" formnovalidate>Bỏ cost tay</button>
                <?php endif; ?>
              </form>
              <?php endif; ?>
              <?php if ($line['manual'] !== null): ?>
              <span class="cost-tags text-muted text-sm"><?= $selectedBase ? 'Nhập tay cho mẻ sơ chế' : 'Nhập tay mỗi phần' ?></span>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($costOverrides !== null): ?>
    <dialog class="cost-source-dialog" id="cost-source-dialog" aria-labelledby="cost-source-title">
      <div class="cost-source-header">
        <h3 class="section-title" id="cost-source-title">Tìm nguồn cost</h3>
        <button type="button" id="cost-source-close" class="btn btn-secondary btn-sm">Đóng</button>
      </div>
      <form method="post" id="cost-source-form">
        <?= csrf_field() ?>
        <input type="hidden" name="<?= $selectionField ?>" value="<?= cafeCostH($selectionValue) ?>">
        <input type="hidden" name="action" value="save_cost_source">
        <input type="hidden" name="line_key" value="">
        <input type="hidden" name="override_key" value="">
        <input class="form-input" type="search" id="cost-source-query" aria-label="Tên nguyên liệu hoặc khoản mua" placeholder="Gõ tên có dấu hoặc không dấu" maxlength="150" autocomplete="off">
        <div id="cost-source-results" class="cost-source-results">
          <?php foreach ($rawOptions as $ref => $name): ?>
          <button class="btn btn-secondary btn-sm" name="purchase_ref" value="<?= cafeCostH($ref) ?>"><?= cafeCostH($name) ?> · Nguyên liệu thô</button>
          <?php endforeach; ?>
          <?php foreach ($baseOptions as $ref => $name): ?>
          <?php if ($selectedBase && $ref === 'base:' . $baseCode) continue; ?>
          <button class="btn btn-secondary btn-sm" name="purchase_ref" value="<?= cafeCostH($ref) ?>"><?= cafeCostH($name) ?> · Nguyên liệu sơ chế</button>
          <?php endforeach; ?>
          <?php foreach ($purchases as $ref => $purchase): ?>
          <button class="btn btn-secondary btn-sm" name="purchase_ref" value="<?= cafeCostH($ref) ?>"><?= cafeCostH($purchase['item_name']) ?> · <?= cafeCostH($purchase['source_label']) ?> · <?= date('d/m/Y', strtotime($purchase['purchase_date'])) ?></button>
          <?php endforeach; ?>
        </div>
        <p id="cost-source-status" class="text-muted text-sm" role="status"></p>
        <div class="cost-inline-form">
          <button type="button" class="btn btn-secondary btn-sm" id="cost-source-more" hidden>Xem thêm</button>
          <button class="btn btn-secondary btn-sm" name="purchase_ref" value="" id="cost-source-reset" hidden>Dùng nguồn mặc định</button>
        </div>
      </form>
    </dialog>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($editableRecipe !== null): ?>
    <dialog class="cost-source-dialog" id="cost-recipe-dialog" aria-labelledby="cost-recipe-title">
      <div class="cost-source-header">
        <h3 class="section-title" id="cost-recipe-title">Nguyên liệu công thức</h3>
        <button type="button" class="btn btn-secondary btn-sm" data-cost-recipe-close>Đóng</button>
      </div>
      <form method="post" id="cost-recipe-form">
        <?= csrf_field() ?>
        <input type="hidden" name="<?= $selectionField ?>" value="<?= cafeCostH($selectionValue) ?>">
        <input type="hidden" name="line_key" value="">
        <input type="hidden" name="recipe_revision" value="<?= $recipeRevision ?>">
        <p class="text-sm text-muted cost-meta" data-cost-recipe-message></p>
        <div data-cost-recipe-fields>
          <label class="form-label" for="cost-recipe-name">Tên nguyên liệu</label>
          <input class="form-input" id="cost-recipe-name" name="ingredient_name" maxlength="120" required>
          <div class="cost-recipe-quantities mt-8">
            <label class="form-label">Định lượng<?= $recipeHasVariants ? ' chung' : '' ?><input class="form-input" name="amount_common" inputmode="decimal" maxlength="60"></label>
            <?php if ($recipeHasVariants): ?>
            <label class="form-label">Nóng<input class="form-input" name="amount_hot" inputmode="decimal" maxlength="60"></label>
            <label class="form-label">Đá<input class="form-input" name="amount_iced" inputmode="decimal" maxlength="60"></label>
            <?php endif; ?>
            <label class="form-label">Đơn vị<input class="form-input" name="recipe_unit" maxlength="30" placeholder="g, ml, viên…"></label>
          </div>
        </div>
        <div class="cost-recipe-actions">
          <button class="btn btn-primary" type="submit" name="action" value="add_recipe_ingredient" data-cost-recipe-save>Lưu vào công thức</button>
          <button class="btn btn-danger" type="submit" name="action" value="delete_recipe_ingredient" formnovalidate data-cost-recipe-delete hidden>Xóa khỏi công thức</button>
        </div>
      </form>
    </dialog>
    <?php endif; ?>

    <?php if ($selectedProduct && $storageReady): ?>
    <div class="cost-manual">
      <h3 class="section-title">Nhập cost thủ công</h3>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="product_id" value="<?= (int)$selectedId ?>">
        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="manual-cost">Cost mỗi phần (đ)</label>
            <input class="form-input" type="text" id="manual-cost" name="amount" inputmode="numeric" data-money-input data-money-max-digits="12" value="<?= cafeCostH($manualAmount) ?>" required>
          </div>
          <div class="form-group">
            <label class="form-label" for="manual-cost-note">Ghi chú</label>
            <input class="form-input" id="manual-cost-note" name="note" maxlength="250" value="<?= cafeCostH($manualNote) ?>">
          </div>
          <button class="btn btn-primary" type="submit" name="action" value="save_manual">Lưu cost</button>
          <?php if ($manual): ?>
          <button class="btn btn-secondary" type="submit" name="action" value="clear_manual" formnovalidate>Bỏ cost nhập tay</button>
          <?php endif; ?>
        </div>
      </form>
      <?php if ($manual): ?>
      <p class="cost-meta text-muted text-sm">Cost nhập tay được ưu tiên. Cập nhật <?= date('d/m/Y H:i', strtotime($manual['updated_at'])) ?>.</p>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </section>
  <?php $detailHtml = ob_get_clean(); endif; ?>
  <?php if ($selectedBase): ?><?= $detailHtml ?><?php endif; ?>

  <div class="tbl-wrap">
    <table class="tbl" id="cost-menu-table" data-pos-cards aria-label="Cost menu Cafe">
      <thead><tr><th scope="col">Món</th><th scope="col">Giá bán phần Cafe</th><th scope="col">Cost mỗi phần</th><th scope="col">Cost / Giá bán</th><th scope="col">Trạng thái</th><th scope="col">Chi tiết</th></tr></thead>
      <?php if (!$menuGroups): ?>
      <tbody>
        <tr><td colspan="6" class="empty-state">Không có món phù hợp.</td></tr>
      </tbody>
      <?php endif; ?>
      <?php foreach ($menuGroups as $categoryId => $group): ?>
      <tbody>
        <tr class="cost-category-heading" id="cost-category-<?= $categoryId ?>"><th colspan="6" scope="rowgroup"><?= cafeCostH($group['name']) ?></th></tr>
        <?php foreach ($group['rows'] as $row):
            $product = $row['product'];
            $open = $selectedProduct && $row['id'] === $selectedId;
            $sellingPrice = $row['sellingPrice'];
        ?>
        <tr id="cost-product-<?= $row['id'] ?>">
          <td><strong><?= cafeCostH($product['name']) ?></strong></td>
          <td class="money"><?= cafeCostMoney($sellingPrice) ?></td>
          <td class="money fw-700">
            <?php if ($row['variantCosts']): ?>
              <?php foreach ($row['variantCosts'] as $label => $amount): ?>
                <div><?= cafeCostH($label) ?> · <?= $amount !== null ? cafeCostMoney((float)$amount) : '—' ?></div>
              <?php endforeach; ?>
            <?php else: ?>
              <?= $row['cost'] !== null ? cafeCostMoney((float)$row['cost']) : '—' ?>
            <?php endif; ?>
          </td>
          <td class="money">
            <?php if ($row['variantCosts']): ?>
              <?php foreach ($row['variantCosts'] as $label => $amount): ?>
                <div><?= cafeCostH($label) ?> · <?= cafeCostPercent($amount, $sellingPrice) ?></div>
              <?php endforeach; ?>
            <?php else: ?>
              <?= cafeCostPercent($row['cost'], $sellingPrice) ?>
            <?php endif; ?>
          </td>
          <td><span class="badge <?= $statusClasses[$row['status']] ?>"><?= $statusLabels[$row['status']] ?></span></td>
          <td><a class="btn btn-secondary btn-sm" data-view-cost aria-expanded="<?= $open ? 'true' : 'false' ?>" href="?<?= cafeCostH(http_build_query($salesQuery + ['product' => $row['id']])) ?>#cost-detail"><?= $open ? 'Thu gọn' : 'Xem cost' ?></a></td>
        </tr>
        <?php if ($open): ?>
        <tr class="cost-product-details" data-cost-detail-row><td colspan="6"><?= $detailHtml ?></td></tr>
        <?php endif; ?>
        <?php endforeach; ?>
      </tbody>
      <?php endforeach; ?>
    </table>
  </div>
</main>
<script>
(() => {
  function initCostSource(root) {
    const dialog = root.querySelector('#cost-source-dialog');
    if (!dialog) return;

    const form = root.querySelector('#cost-source-form');
    const query = root.querySelector('#cost-source-query');
    const results = root.querySelector('#cost-source-results');
    const status = root.querySelector('#cost-source-status');
    const more = root.querySelector('#cost-source-more');
    const reset = root.querySelector('#cost-source-reset');
    const normalize = text => text.toLowerCase().normalize('NFD').replace(/\p{M}/gu, '').replace(/đ/g, 'd').trim();
    const options = Array.from(results.children, button => ({button, text: normalize(button.textContent)}));
    let limit = 15;

    function filter() {
      const terms = normalize(query.value).split(/\s+/);
      let count = 0;
      for (const {button, text} of options) {
        const matches = terms.every(term => text.includes(term));
        if (matches) count++;
        button.hidden = !matches || count > limit;
      }
      more.hidden = count <= limit;
      status.textContent = count ? count + ' nguồn phù hợp' : 'Không tìm thấy nguồn cost.';
    }

    root.querySelectorAll('[data-cost-source-picker]').forEach(button => {
      button.addEventListener('click', () => {
        form.elements.line_key.value = button.dataset.lineKey;
        form.elements.override_key.value = button.dataset.overrideKey;
        reset.hidden = !button.dataset.currentSource;
        for (const option of options) {
          const current = option.button.value === button.dataset.currentSource;
          option.button.classList.toggle('btn-primary', current);
          option.button.classList.toggle('btn-secondary', !current);
        }
        query.value = button.dataset.ingredient.slice(0, 150);
        limit = 15;
        filter();
        dialog.showModal();
        query.focus();
        query.select();
      });
    });
    root.querySelector('#cost-source-close').addEventListener('click', () => dialog.close());
    query.addEventListener('input', () => {
      limit = 15;
      filter();
    });
    query.addEventListener('keydown', event => {
      if (event.key !== 'Enter' || event.isComposing) return;
      event.preventDefault();
      results.querySelector('button:not([hidden])')?.focus();
    });
    more.addEventListener('click', () => {
      limit += 15;
      filter();
    });
  }

  function initRecipeEditor(root) {
    const dialog = root.querySelector('#cost-recipe-dialog');
    if (!dialog) return;
    const form = root.querySelector('#cost-recipe-form');
    const fields = form.querySelector('[data-cost-recipe-fields]');
    const save = form.querySelector('[data-cost-recipe-save]');
    const remove = form.querySelector('[data-cost-recipe-delete]');
    const name = form.elements.ingredient_name;
    root.querySelector('[data-cost-recipe-close]').addEventListener('click', () => dialog.close());

    root.querySelectorAll('[data-cost-recipe-action]').forEach(button => {
      button.addEventListener('click', () => {
        const mode = button.dataset.costRecipeAction;
        const values = button.dataset.fields ? JSON.parse(button.dataset.fields) : {};
        const deleting = mode === 'delete';
        root.querySelector('#cost-recipe-title').textContent = {
          add: 'Thêm nguyên liệu', update: 'Sửa định lượng', delete: 'Xóa nguyên liệu'
        }[mode];
        form.querySelector('[data-cost-recipe-message]').textContent = deleting
          ? 'Xóa “' + button.dataset.name + '” khỏi công thức dùng chung?'
          : 'Dữ liệu được lưu vào công thức dùng chung.';
        form.elements.line_key.value = button.dataset.lineKey || '';
        name.value = button.dataset.name || '';
        name.readOnly = mode !== 'add';
        fields.hidden = deleting;
        save.hidden = deleting;
        save.disabled = deleting;
        remove.hidden = !deleting;
        remove.disabled = !deleting;
        save.value = mode === 'add' ? 'add_recipe_ingredient' : 'update_recipe_ingredient';
        for (const field of ['common', 'hot', 'iced']) {
          const input = form.elements['amount_' + field];
          if (input) input.value = values[field] || '';
        }
        form.elements.recipe_unit.value = values.unit || '';
        dialog.showModal();
        (deleting ? root.querySelector('[data-cost-recipe-close]') : mode === 'add' ? name : form.elements.amount_common).focus();
      });
    });
  }

  function initCostDetail(root) {
    if (!root) return;
    initCostSource(root);
    initRecipeEditor(root);
  }

  initCostDetail(document.getElementById('cost-detail'));

  const table = document.getElementById('cost-menu-table');
  let activeLink = table.querySelector('[data-view-cost][aria-expanded="true"]');
  let pending;

  function showExpanded(link, expanded) {
    if (!link) return;
    link.setAttribute('aria-expanded', String(expanded));
    link.textContent = expanded ? 'Thu gọn' : 'Xem cost';
  }

  function closeCostDetail() {
    const panel = document.getElementById('cost-detail');
    (panel?.closest('[data-cost-detail-row]') || panel)?.remove();
    showExpanded(activeLink, false);
    activeLink = null;
  }

  table.addEventListener('click', async event => {
    const trigger = event.target.closest('[data-view-cost], [data-view-cost-variant]');
    if (!trigger || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const changingVariant = trigger.hasAttribute('data-view-cost-variant');
    const link = changingVariant ? activeLink : trigger;
    if (!link) return;
    event.preventDefault();
    if (pending) {
      pending.controller.abort();
      pending.link.removeAttribute('aria-busy');
      showExpanded(pending.link, pending.link === activeLink);
      pending = null;
    }

    if (changingVariant && trigger.hasAttribute('aria-current')) return;
    const url = new URL(trigger.href);
    if (!changingVariant && link === activeLink) {
      closeCostDetail();
      url.searchParams.delete('product');
      url.hash = '';
      history.replaceState(null, '', url);
      return;
    }

    const row = link.closest('tr');
    const request = {link, controller: new AbortController()};
    pending = request;
    link.setAttribute('aria-busy', 'true');
    link.textContent = 'Đang tải…';
    try {
      const response = await fetch(url, {signal: request.controller.signal});
      if (!response.ok) throw new Error('Cost detail request failed');
      const page = new DOMParser().parseFromString(await response.text(), 'text/html');
      if (pending !== request) return;
      const returnedRow = page.querySelector('[data-cost-detail-row]');
      if (!returnedRow) throw new Error('Cost detail row is missing');
      const detailRow = document.importNode(returnedRow, true);
      const top = row.getBoundingClientRect().top;
      closeCostDetail();
      row.after(detailRow);
      window.scrollBy({top: row.getBoundingClientRect().top - top, behavior: 'instant'});
      activeLink = link;
      showExpanded(link, true);
      history.replaceState(null, '', url);
      initCostDetail(detailRow.querySelector('#cost-detail'));
      document.dispatchEvent(new CustomEvent('pos-money-init', {detail: detailRow}));
      if (changingVariant) {
        detailRow.querySelector('[data-view-cost-variant][aria-current]')?.focus({preventScroll: true});
      }
    } catch (error) {
      if (pending === request && !request.controller.signal.aborted) window.location.assign(url);
    } finally {
      if (pending === request) {
        link.removeAttribute('aria-busy');
        showExpanded(link, link === activeLink);
        pending = null;
      }
    }
  });
})();
</script>
</body>
</html>
