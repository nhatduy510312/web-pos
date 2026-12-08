<?php
include 'auth.php';
requireRole(['admin', 'staff', 'user']);
require_once __DIR__ . '/cafe_cost_helpers.php';
require_once __DIR__ . '/site/catalog.php';
require_once __DIR__ . '/account_security.php';

$isAdmin = ($_SESSION['role'] ?? '') === 'admin';
$error = '';
$saved = isset($_GET['saved']);
$deleted = isset($_GET['deleted']);
$deleting = ($_POST['material_action'] ?? '') === 'delete';
$materials = [];
$recipeData = null;
$editorRecipe = null;
$requestCode = $_POST['material_code'] ?? $_GET['edit'] ?? '';
$editCode = is_string($requestCode) ? $requestCode : '';
$ingredientOptions = [];
$ingredientDb = null;
$rawIngredients = null;
$purchaseLookup = null;
if ($isAdmin) {
    try {
        $ingredientDb = ghe_database();
        enforceAccountSession($ingredientDb);
        $isAdmin = ($_SESSION['role'] ?? '') === 'admin';
        if ($isAdmin) {
            $rawIngredients = cafeRawIngredients($ingredientDb);
            $timezone = new DateTimeZone(getenv('POS_TIMEZONE') ?: 'Asia/Ho_Chi_Minh');
            $today = (new DateTimeImmutable('today', $timezone))->format('Y-m-d');
        }
    } catch (Throwable $e) {
        error_log('Ingredient editor catalog: ' . $e->getMessage());
        $ingredientDb = null;
    }
}
$isNewEditor = $isAdmin && isset($_GET['new']);
$yieldUnits = cafeCostYieldUnits();

function materialAdminCleanSingleLine($value)
{
    return trim(preg_replace('/[\r\n\t]+/u', ' ', (string)$value));
}

function materialAdminPostedArray($key)
{
    return isset($_POST[$key]) && is_array($_POST[$key]) ? $_POST[$key] : [];
}

function materialDeletionReferences(array $data, string $code, array $context): array
{
    $reference = 'base:' . $code;
    $targetName = cafeCostIngredientName($data['recipes'][$code]['name']);
    $usesName = ($context['baseNames'][$targetName] ?? null) === $code
        && !isset($context['rawNames'][$targetName])
        && !isset($context['purchases'][cafeCostPurchaseReference('purchase', $targetName)]);
    $references = [];
    foreach ($data['product_map'] as $mapping) {
        if (($mapping['recipe_code'] ?? null) === $code) {
            array_push($references, ...($mapping['product_names'] ?? []));
        }
    }
    foreach ($data['recipes'] as $recipeCode => $recipe) {
        if ((string)$recipeCode === $code) {
            continue;
        }
        $occurrences = [];
        foreach ($recipe['ingredients'] ?? [] as $ingredient) {
            $name = (string)($ingredient['name'] ?? '');
            $lineKey = cafeCostLineSourceKey((string)$recipeCode, $ingredient, $occurrences);
            $recipeSource = $ingredient['cost_source'] ?? null;
            $source = $context['costOverrides'][$lineKey]['source_ref'] ?? $recipeSource ?? $context['links'][cafeCostIngredientKey($name)] ?? null;
            if ($recipeSource === $reference || $source === $reference || ($source === null && $usesName && cafeCostIngredientName($name) === $targetName)) {
                $references[] = $recipe['name'] ?? (string)$recipeCode;
                break;
            }
        }
    }
    return array_values(array_unique($references));
}

function materialDeleteForm(string $code, array $recipe): void
{
    ?>
    <form method="post" action="ingredients.php" class="material-delete-form no-print"
          data-material-name="<?= htmlspecialchars($recipe['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
          onsubmit="return confirm('Xóa nguyên liệu sơ chế “' + this.dataset.materialName + '”?')">
      <?= csrf_field() ?>
      <input type="hidden" name="material_code" value="<?= htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
      <input type="hidden" name="material_revision" value="<?= hash('sha256', serialize($recipe)) ?>">
      <button type="submit" class="btn btn-danger btn-sm" name="material_action" value="delete">Xóa</button>
    </form>
    <?php
}

try {
    $recipeData = recipeReadDataFile();
    $ingredientOptions = cafeIngredientOptions($rawIngredients ?? [], $recipeData['recipes']);
    unset($ingredientOptions['base:' . $editCode]);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        requireRole('admin');
        csrf_require(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '');

        if ($deleting) {
            if (!recipeIsCafeBase($recipeData['recipes'][$editCode] ?? null)) {
                throw new InvalidArgumentException('Không tìm thấy nguyên liệu sơ chế cần xóa.');
            }
            if ($ingredientDb === null) {
                throw new RuntimeException('Chưa kiểm tra được các liên kết tính cost. Vui lòng thử lại.');
            }
            $purchaseLookup = cafeCostLatestPurchases($ingredientDb, $today, $rawIngredients !== null)['lookup'];
            $links = [];
            try {
                $links = cafeCostPurchaseLinks($ingredientDb);
            } catch (mysqli_sql_exception $e) {
                if ($e->getCode() !== 1146) {
                    throw $e;
                }
            }
            $costOverrides = cafeCostReadOverrides($ingredientDb) ?? [];
            $revision = $_POST['material_revision'] ?? '';
            recipeWriteDataFile(static function (array $data) use ($editCode, $revision, $purchaseLookup, $links, $rawIngredients, $costOverrides): array {
                $recipe = $data['recipes'][$editCode] ?? null;
                if (!recipeIsCafeBase($recipe) || $revision !== hash('sha256', serialize($recipe))) {
                    throw new InvalidArgumentException('Nguyên liệu đã thay đổi. Hãy mở lại danh sách để kiểm tra trước khi xóa.');
                }
                $context = cafeCostContext($data, $purchaseLookup, $links, [], $rawIngredients ?? [], $costOverrides);
                $references = materialDeletionReferences($data, $editCode, $context);
                if ($references) {
                    $names = implode(', ', array_slice($references, 0, 5));
                    $extra = count($references) > 5 ? ' và ' . (count($references) - 5) . ' mục khác' : '';
                    throw new InvalidArgumentException('Nguyên liệu đang được dùng trong ' . $names . $extra . '. Hãy gỡ liên kết trước khi xóa.');
                }
                unset($data['recipes'][$editCode]);
                $data['updated_at'] = date(DATE_ATOM);
                return $data;
            });
            header('Location: ingredients.php?deleted=1', true, 303);
            exit;
        }

        $materialName = materialAdminCleanSingleLine($_POST['material_name'] ?? '');
        $instructions = trim((string)($_POST['material_instructions'] ?? ''));
        $yieldQuantity = is_string($_POST['yield_quantity'] ?? null) ? trim($_POST['yield_quantity']) : '';
        $yieldUnit = is_string($_POST['yield_unit'] ?? null) ? $_POST['yield_unit'] : '';
        $ingredientNames = materialAdminPostedArray('material_ingredient_name');
        $ingredientAmounts = materialAdminPostedArray('material_ingredient_amount');
        $ingredientUnits = materialAdminPostedArray('material_ingredient_unit');
        $ingredientCosts = materialAdminPostedArray('material_ingredient_cost');
        $ingredientSources = materialAdminPostedArray('material_ingredient_source');
        $purchaseUnits = materialAdminPostedArray('material_purchase_unit');
        $purchaseQuantities = materialAdminPostedArray('material_purchase_quantity');
        $existingIngredients = $recipeData['recipes'][$editCode]['ingredients'] ?? [];
        $ingredients = [];

        $rowCount = min(count($ingredientNames), 100);
        for ($index = 0; $index < $rowCount; $index++) {
            $ingredientName = materialAdminCleanSingleLine($ingredientNames[$index] ?? '');
            $existingIngredient = $existingIngredients[$index] ?? [];
            $candidateSource = $ingredientSources[$index] ?? '';
            $rowOptions = $ingredientOptions;
            if (is_string($candidateSource) && cafeCostIsPurchaseReference($candidateSource)
                && $candidateSource !== ($existingIngredient['cost_source'] ?? null) && $ingredientDb !== null) {
                $purchaseLookup ??= cafeCostLatestPurchases($ingredientDb, $today, $rawIngredients !== null)['lookup'];
                if (isset($purchaseLookup[$candidateSource])) {
                    $rowOptions[$candidateSource] = ['name' => $purchaseLookup[$candidateSource]['item_name']];
                }
            }
            $costSource = cafeIngredientRecipeSource($ingredientSources, $index, $rowOptions, $existingIngredient, $ingredientName);
            if ($costSource === 'base:' . $editCode) {
                throw new InvalidArgumentException('Mẻ sơ chế không thể dùng chính thành phẩm của mẻ đó.');
            }
            if ($ingredientName === '') {
                $ingredientName = $rowOptions[$costSource]['name'] ?? '';
            }
            if ($ingredientName === '') {
                continue;
            }

            $amount = materialAdminCleanSingleLine($ingredientAmounts[$index] ?? '');
            $unit = materialAdminCleanSingleLine($ingredientUnits[$index] ?? '');

            if (
                strlen($ingredientName) > 500
                || strlen($amount) > 300
                || strlen($unit) > 100
            ) {
                throw new RuntimeException('Một dòng thành phần có nội dung quá dài.');
            }

            $ingredient = [
                'name' => $ingredientName,
                'amount' => $amount,
                'unit' => $unit,
                'sort_order' => count($ingredients) + 1,
            ];
            $manualCost = is_string($ingredientCosts[$index] ?? null) ? trim($ingredientCosts[$index]) : '';
            if ($costSource !== '') {
                $ingredient['cost_source'] = $costSource;
            }
            $purchaseUnit = materialAdminCleanSingleLine($purchaseUnits[$index] ?? '');
            $purchaseQuantity = str_replace(',', '.', materialAdminCleanSingleLine($purchaseQuantities[$index] ?? ''));
            if ($purchaseUnit !== '' || $purchaseQuantity !== '') {
                $from = cafeCostUnit($purchaseUnit);
                $to = cafeCostUnit($unit);
                if ($from === null || $to === null || $from[0] === $to[0] || in_array($from[0], ['mass', 'volume'], true)
                    || !preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,6})?$/D', $purchaseQuantity) || (float)$purchaseQuantity <= 0) {
                    throw new InvalidArgumentException('Quy đổi đơn vị mua cần một đơn vị đóng gói, đơn vị công thức khác với đơn vị mua và số lượng lớn hơn 0.');
                }
                $ingredient['purchase_conversion'] = ['purchase_unit' => $purchaseUnit, 'quantity' => $purchaseQuantity, 'recipe_unit' => $unit];
            } elseif (!array_key_exists($index, $purchaseUnits) && !array_key_exists($index, $purchaseQuantities)
                && ($existingIngredient['name'] ?? '') === $ingredientName && ($existingIngredient['unit'] ?? '') === $unit
                && isset($existingIngredient['purchase_conversion'])) {
                $ingredient['purchase_conversion'] = $existingIngredient['purchase_conversion'];
            }
            if ($manualCost !== '') {
                $ingredient['batch_cost_override'] = cafeCostManualAmount($manualCost);
            } elseif (!array_key_exists('material_ingredient_cost', $_POST) && isset($existingIngredient['batch_cost_override'])
                && $existingIngredient['name'] === $ingredientName && $existingIngredient['amount'] === $amount && $existingIngredient['unit'] === $unit) {
                $ingredient['batch_cost_override'] = $existingIngredient['batch_cost_override'];
            }
            $ingredients[] = recipeKeepIngredientCostKeys($ingredient, $existingIngredient);
        }

        $editorRecipe = [
            'name' => $materialName,
            'type' => 'base',
            'category' => 'NGUYÊN LIỆU',
            'instructions' => $instructions,
            'ingredients' => $ingredients,
        ];
        if ($yieldQuantity !== '' || $yieldUnit !== '') {
            $editorRecipe['yield'] = ['quantity' => $yieldQuantity, 'unit' => $yieldUnit];
            $decimal = str_replace(',', '.', $yieldQuantity);
            if (!isset($yieldUnits[$yieldUnit]) || !preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,6})?$/D', $decimal) || (float)$decimal <= 0) {
                throw new RuntimeException('Nhập lượng thành phẩm lớn hơn 0 và chọn đơn vị.');
            }
            $editorRecipe['yield']['quantity'] = str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
        }

        if ($materialName === '') {
            throw new RuntimeException('Vui lòng nhập tên nguyên liệu.');
        }
        if (strlen($materialName) > 360 || strlen($instructions) > 30000) {
            throw new RuntimeException('Tên hoặc cách chuẩn bị quá dài.');
        }
        if (!$ingredients && $instructions === '') {
            throw new RuntimeException('Vui lòng nhập thành phần hoặc cách chuẩn bị.');
        }

        $isNewMaterial = $editCode === '';
        if ($isNewMaterial) {
            do {
                $editCode = 'material-' . bin2hex(random_bytes(4));
            } while (isset($recipeData['recipes'][$editCode]));
            $source = ['sheet' => 'ADMIN', 'row' => null];
        } else {
            $existingRecipe = $recipeData['recipes'][$editCode] ?? null;
            if (!$existingRecipe || !recipeIsCafeBase($existingRecipe)) {
                throw new RuntimeException('Không tìm thấy nguyên liệu được phép chỉnh sửa.');
            }
            $source = $existingRecipe['source'];
            if (!array_key_exists('yield_quantity', $_POST) && isset($existingRecipe['yield'])) {
                $editorRecipe['yield'] = $existingRecipe['yield'];
            }
        }

        $editorRecipe['source'] = $source;
        $editorRecipe['updated_at'] = date(DATE_ATOM);
        $recipeData['recipes'][$editCode] = $editorRecipe;
        $recipeData['updated_at'] = date(DATE_ATOM);
        recipeWriteDataFile($recipeData);

        header('Location: ingredients.php?saved=1&edit=' . urlencode($editCode));
        exit;
    }

    foreach ($recipeData['recipes'] as $code => $recipe) {
        $source = isset($recipe['source']) && is_array($recipe['source'])
            ? $recipe['source']
            : [];

        if (!recipeIsCafeBase($recipe)) {
            continue;
        }

        $recipe['code'] = $code;
        $recipe['source_row'] = (int)($source['row'] ?? 0);
        $recipe['source_sheet'] = (string)($source['sheet'] ?? '');
        $recipe['sort_order'] = $recipe['source_row'] > 0
            ? $recipe['source_row']
            : 999999;
        $materials[] = $recipe;
    }

    usort($materials, function ($left, $right) {
        if ($left['sort_order'] === $right['sort_order']) {
            return strcmp((string)$left['name'], (string)$right['name']);
        }
        return $left['sort_order'] <=> $right['sort_order'];
    });
} catch (Throwable $e) {
    if ($deleting) {
        $editCode = '';
        http_response_code($e instanceof InvalidArgumentException ? 409 : 503);
    }
    if ($deleting && $e instanceof mysqli_sql_exception) {
        error_log('Ingredient delete links: ' . $e->getMessage());
        $error = 'Chưa kiểm tra được các liên kết tính cost. Vui lòng thử lại.';
    } else {
        $error = $e->getMessage();
    }
}

if (is_array($recipeData) && !$materials) {
    foreach ($recipeData['recipes'] as $code => $recipe) {
        if (!recipeIsCafeBase($recipe)) {
            continue;
        }

        $source = isset($recipe['source']) && is_array($recipe['source'])
            ? $recipe['source']
            : [];
        $recipe['code'] = $code;
        $recipe['source_row'] = (int)($source['row'] ?? 0);
        $recipe['source_sheet'] = (string)($source['sheet'] ?? '');
        $recipe['sort_order'] = $recipe['source_row'] > 0
            ? $recipe['source_row']
            : 999999;
        $materials[] = $recipe;
    }

    usort($materials, function ($left, $right) {
        if ($left['sort_order'] === $right['sort_order']) {
            return strcmp((string)$left['name'], (string)$right['name']);
        }
        return $left['sort_order'] <=> $right['sort_order'];
    });
}

$materialCosts = [];
$materialCostsLoaded = false;
if ($isAdmin && $ingredientDb !== null && $materials) {
    try {
        $purchaseLookup ??= cafeCostLatestPurchases($ingredientDb, $today, $rawIngredients !== null)['lookup'];
        $links = [];
        $packageSizes = [];
        try {
            $links = cafeCostPurchaseLinks($ingredientDb);
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() !== 1146) {
                throw $e;
            }
        }
        try {
            $packageSizes = cafeCostPackageSizes($ingredientDb);
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() !== 1146) {
                throw $e;
            }
        }

        $costContext = cafeCostContext($recipeData, $purchaseLookup, $links, $packageSizes, $rawIngredients ?? [], cafeCostReadOverrides($ingredientDb) ?? []);
        foreach ($materials as $material) {
            $batch = cafeCostBaseBatch((string)$material['code'], $costContext);
            $materialCosts[$material['code']] = $batch['batch_cost'];
        }
        $materialCostsLoaded = true;
    } catch (Throwable $e) {
        error_log('Ingredient batch costs: ' . $e->getMessage());
    }
}
$ingredientDb?->close();
$missingCostLabel = $materialCostsLoaded ? 'Chưa có cost' : 'Chưa tải được';

if ($isAdmin && $editorRecipe === null) {
    if ($isNewEditor) {
        $editorRecipe = [
            'name' => '',
            'instructions' => '',
            'ingredients' => [],
        ];
        $editCode = '';
    } elseif ($editCode !== '' && isset($recipeData['recipes'][$editCode])) {
        $candidate = $recipeData['recipes'][$editCode];
        if (recipeIsCafeBase($candidate)) {
            $editorRecipe = $candidate;
        }
    }
}

$editorIngredientRows = [];
if ($editorRecipe !== null) {
    foreach (($editorRecipe['ingredients'] ?? []) as $ingredient) {
        $source = (string)($ingredient['cost_source'] ?? '');
        $rowOptions = $ingredientOptions;
        if (cafeCostIsPurchaseReference($source) && isset($purchaseLookup[$source])) {
            $purchase = $purchaseLookup[$source];
            $rowOptions[$source] = ['name' => $purchase['item_name'], 'group' => $purchase['source_label']];
        }
        $editorIngredientRows[] = [
            'name' => (string)($ingredient['name'] ?? ''),
            'amount' => (string)($ingredient['amount'] ?? ''),
            'unit' => (string)($ingredient['unit'] ?? ''),
            'cost' => (string)($ingredient['batch_cost_override'] ?? ''),
            'source' => $source,
            'options' => $rowOptions,
            'conversion' => $ingredient['purchase_conversion'] ?? [],
        ];
    }
    if (!$editorIngredientRows) {
        $editorIngredientRows[] = ['name' => '', 'amount' => '', 'unit' => '', 'cost' => '', 'source' => '', 'options' => $ingredientOptions, 'conversion' => []];
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" type="image/svg+xml" href="favicon.svg">
<title>Nguyên liệu — GHÉ Coffee</title>
<style>
.page-content { width:100%; max-width:1320px; margin:0 auto; }
.material-toolbar {
  display:flex;
  align-items:center;
  gap:10px;
  margin-bottom:14px;
  flex-wrap:wrap;
}
.material-search { width:100%; max-width:360px; }
.material-count { color:var(--s500); font-size:12px; }
.material-table { min-width:940px; table-layout:fixed; }
.material-table.has-cost { min-width:1020px; }
.material-table .number-col { width:54px; text-align:center; }
.material-table .name-col { width:210px; }
.material-table .formula-col { width:330px; }
.material-table .steps-col { width:auto; }
.material-table .batch-cost-col { width:122px; text-align:right; }
.material-table .action-col { width:90px; text-align:center; }
.material-batch-cost { font-weight:700; color:var(--s900); white-space:nowrap; }
.material-card .material-batch-cost { margin-top:5px; }
table.material-table > tbody > tr > td {
  vertical-align:top;
  line-height:1.55;
}
.material-name {
  color:var(--s900);
  font-size:13px;
  font-weight:750;
}
.material-source {
  margin-top:4px;
  color:var(--s400);
  font-size:10.5px;
}
.material-ingredients {
  width:100%;
  border-collapse:collapse;
}
table.material-table .material-ingredients td,
.material-card .material-ingredients td {
  padding:3px 0;
  border:0;
  font-size:12.5px;
}
table.material-table .material-ingredients td:last-child,
.material-card .material-ingredients td:last-child {
  width:105px;
  padding-left:12px;
  color:var(--s900);
  text-align:right;
  font-weight:650;
  white-space:nowrap;
}
.material-steps {
  color:var(--s700);
  font-size:12.5px;
  white-space:pre-line;
}
.material-empty { color:var(--s400); font-style:italic; }
.material-mobile { display:none; }
.material-card {
  background:var(--white);
  border:1px solid var(--s200);
  border-radius:var(--r-lg);
  box-shadow:var(--sh);
  overflow:hidden;
}
.material-card + .material-card { margin-top:10px; }
.material-card-head {
  display:flex;
  align-items:flex-start;
  justify-content:space-between;
  gap:10px;
  padding:13px 14px;
  background:var(--s50);
  border-bottom:1px solid var(--s200);
}
.material-card-body { padding:13px 14px 15px; }
.material-card-section + .material-card-section { margin-top:13px; }
.material-card-label {
  margin-bottom:5px;
  color:var(--s500);
  font-size:10px;
  font-weight:750;
  letter-spacing:.05em;
  text-transform:uppercase;
}
.material-admin-card {
  width:100%;
  max-width:960px;
  margin-bottom:16px;
}
.material-form-grid {
  display:grid;
  grid-template-columns:minmax(280px, 420px) 1fr;
  gap:14px;
  align-items:start;
}
.material-edit-table {
  width:700px;
  min-width:700px;
  table-layout:fixed;
  border-collapse:collapse;
}
.material-edit-table th {
  padding:7px 5px;
  color:var(--s500);
  background:var(--s50);
  border-bottom:1px solid var(--s200);
  font-size:10px;
  text-align:left;
  text-transform:uppercase;
}
.material-edit-table td { padding:5px; border-bottom:1px solid var(--s100); }
.material-edit-table .form-input { padding:7px 8px; }
.material-edit-table .ingredient-col { width:390px; }
.material-edit-table .amount-col { width:140px; }
.material-edit-table .unit-col { width:100px; }
.material-edit-table .cost-col { width:125px; }
.material-edit-table .remove-col { width:46px; text-align:center; }
.material-editor-actions {
  display:flex;
  justify-content:flex-end;
  gap:8px;
  margin-top:14px;
}
.material-card-actions { display:flex; align-items:center; justify-content:flex-end; flex-wrap:wrap; gap:7px; }
.material-delete-form { display:inline-block; margin-top:4px; }
.material-card-actions .material-delete-form { margin-top:0; }
.material-purchase-dialog {
  width:min(600px, calc(100% - 24px));
  max-height:85vh;
  margin:auto;
  padding:16px;
  color:var(--s900);
  background:var(--white);
  border:1px solid var(--s200);
  border-radius:var(--r-lg);
}
.material-purchase-dialog::backdrop { background:rgba(0,0,0,.38); }
.material-purchase-dialog [hidden] { display:none; }
.material-purchase-bar { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.material-purchase-bar h2, .material-purchase-bar input { flex:1; min-width:0; }
.material-purchase-dialog form { margin-top:8px; }
.material-purchase-results { display:grid; gap:6px; margin:10px 0; }
.material-purchase-conversion { margin-top:6px; }
.material-purchase-conversion summary { cursor:pointer; }
.material-purchase-conversion .material-purchase-bar { align-items:end; }
.material-purchase-conversion label { flex:1 1 120px; }
.material-purchase-result {
  display:grid;
  gap:3px;
  width:100%;
  text-align:left;
  white-space:normal;
  overflow-wrap:anywhere;
}
@media (max-width:760px) {
  .material-desktop { display:none; }
  .material-mobile { display:block; }
  .material-form-grid { grid-template-columns:1fr; }
  .material-editor-actions { flex-direction:column-reverse; }
  .material-editor-actions .btn { width:100%; }
}
@media print {
  .material-toolbar, .material-admin-card { display:none; }
  .material-table.has-cost { min-width:940px; }
  .material-desktop { display:block; }
  .material-mobile { display:none; }
}
</style>
</head>
<body>
<?php include 'menu.php'; ?>
<div class="page-content">
  <div class="page-hdr">
    <div class="page-hdr-left">
      <h1>Nguyên liệu sơ chế</h1>
      <p>
        Công thức nguyên liệu nền từ sheet ĐỒ UỐNG ·
        <?= $isAdmin ? 'Admin được thêm, chỉnh sửa và xóa' : 'Chỉ xem' ?>
      </p>
    </div>
    <div class="flex no-print">
      <?php if ($isAdmin): ?>
      <a href="raw_ingredients.php" class="btn btn-secondary">Nguyên liệu thô</a>
      <a href="ingredients.php?new=1" class="btn btn-primary">＋ Thêm nguyên liệu</a>
      <?php endif; ?>
      <button type="button" class="btn btn-secondary" onclick="window.print()">🖨 In bảng</button>
    </div>
  </div>

  <?php if ($deleted): ?>
  <div class="alert alert-ok" role="status" style="margin-bottom:14px;">Đã xóa nguyên liệu sơ chế.</div>
  <?php elseif ($saved): ?>
  <div class="alert alert-ok" style="margin-bottom:14px;">
    ✅ Đã lưu nguyên liệu vào file JSON. Danh sách của nhân viên đã được cập nhật.
  </div>
  <?php endif; ?>

  <?php if ($error !== ''): ?>
  <div class="alert alert-err" style="margin-bottom:14px;">
    ⚠️ <?= htmlspecialchars($error) ?>
  </div>
  <?php endif; ?>

  <?php if ($isAdmin && $editorRecipe !== null): ?>
  <section class="card material-admin-card no-print">
    <div class="flex-b" style="gap:10px;flex-wrap:wrap;margin-bottom:14px;">
      <div>
        <div class="section-title" style="margin-bottom:2px;">
          <?= $editCode === '' ? '＋ Thêm nguyên liệu mới' : '✏️ Sửa nguyên liệu' ?>
        </div>
        <div class="text-sm text-muted">
          Thành phần và cách chuẩn bị sẽ được lưu trực tiếp vào data/recipes.json.
        </div>
      </div>
      <?php if ($editCode !== ''): ?>
      <span class="badge badge-blue">
        <?= (($editorRecipe['source']['sheet'] ?? '') === 'ADMIN') ? 'Tạo bởi admin' : 'Nguồn ĐỒ UỐNG' ?>
      </span>
      <?php endif; ?>
    </div>

    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="material_code" value="<?= htmlspecialchars($editCode, ENT_QUOTES) ?>">

      <div class="form-group" style="max-width:420px;">
        <label class="form-label">Tên nguyên liệu</label>
        <input
          type="text"
          name="material_name"
          class="form-input"
          value="<?= htmlspecialchars($editorRecipe['name'] ?? '') ?>"
          placeholder="VD: Cốt trà nhài"
          required
        >
      </div>

      <div class="form-row" style="max-width:420px;margin-bottom:14px;">
        <div class="form-group">
          <label class="form-label" for="yield-quantity">Lượng thành phẩm mỗi mẻ</label>
          <input type="text" id="yield-quantity" name="yield_quantity" class="form-input" inputmode="decimal"
                 maxlength="16" value="<?= htmlspecialchars((string)($editorRecipe['yield']['quantity'] ?? '')) ?>" placeholder="VD: 850">
        </div>
        <div class="form-group">
          <label class="form-label" for="yield-unit">Đơn vị thành phẩm</label>
          <select id="yield-unit" name="yield_unit" class="form-select">
            <option value="">Chọn đơn vị</option>
            <?php foreach ($yieldUnits as $unit => $label): ?>
            <option value="<?= $unit ?>"<?= ($editorRecipe['yield']['unit'] ?? '') === $unit ? ' selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div class="flex-b" style="gap:10px;flex-wrap:wrap;margin-bottom:8px;">
        <div>
          <div class="section-title" style="margin-bottom:1px;">Thành phần · định lượng</div>
          <div class="text-sm text-muted">Chọn nguồn từ danh mục để tự tính. Cost tay áp dụng cho toàn bộ lượng trên dòng đó trong một mẻ.</div>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" onclick="addMaterialIngredientRow()">＋ Thêm dòng</button>
      </div>

      <div class="tbl-wrap" style="max-width:880px;">
        <table class="material-edit-table pos-input-table" data-pos-cards>
          <thead>
            <tr>
              <th class="ingredient-col">Thành phần</th>
              <th class="amount-col">Định lượng</th>
              <th class="unit-col">Đơn vị</th>
              <th class="cost-col">Cost tay (đ)</th>
              <th class="remove-col"></th>
            </tr>
          </thead>
          <tbody id="materialIngredientRows">
            <?php foreach ($editorIngredientRows as $row): ?>
            <tr>
              <td>
                <select class="form-select" name="material_ingredient_source[]" aria-label="Nguồn thành phần"><?= cafeIngredientOptionTags($row['options'], $row['source']) ?></select>
                <button class="btn btn-secondary btn-sm mt-4" type="button" data-material-purchase-search>Tìm khoản đã mua</button>
                <input type="text" name="material_ingredient_name[]" class="form-input mt-4" value="<?= htmlspecialchars($row['name']) ?>" placeholder="Tên hiển thị (tùy chọn khi đã chọn nguồn)">
                <details class="material-purchase-conversion"<?= $row['conversion'] ? ' open' : '' ?>>
                  <summary class="text-sm">Quy đổi đơn vị mua</summary>
                  <div class="material-purchase-bar">
                    <label class="text-sm">Đơn vị mua<input class="form-input" name="material_purchase_unit[]" maxlength="30" placeholder="Ví dụ hộp" value="<?= htmlspecialchars($row['conversion']['purchase_unit'] ?? '') ?>"></label>
                    <label class="text-sm">Số đơn vị công thức trong 1 đơn vị mua<input class="form-input" name="material_purchase_quantity[]" inputmode="decimal" maxlength="16" placeholder="Ví dụ 25" value="<?= htmlspecialchars($row['conversion']['quantity'] ?? '') ?>"></label>
                  </div>
                </details>
              </td>
              <td><input type="text" name="material_ingredient_amount[]" class="form-input" value="<?= htmlspecialchars($row['amount']) ?>" placeholder="VD: 200"></td>
              <td><input type="text" name="material_ingredient_unit[]" class="form-input" value="<?= htmlspecialchars($row['unit']) ?>" placeholder="ml, g..."></td>
              <td><input type="text" name="material_ingredient_cost[]" class="form-input" inputmode="numeric" value="<?= htmlspecialchars($row['cost']) ?>"></td>
              <td class="remove-col">
                <button type="button" class="btn btn-danger btn-sm" onclick="removeMaterialIngredientRow(this)" title="Xóa dòng">×</button>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="form-group" style="max-width:700px;margin-top:14px;">
        <label class="form-label">Cách chuẩn bị</label>
        <textarea
          name="material_instructions"
          class="form-textarea"
          rows="7"
          placeholder="Nhập công thức hoặc từng bước chuẩn bị..."
        ><?= htmlspecialchars($editorRecipe['instructions'] ?? '') ?></textarea>
      </div>

      <div class="material-editor-actions" style="max-width:700px;">
        <a href="ingredients.php" class="btn btn-secondary">Hủy</a>
        <button type="submit" class="btn btn-primary">💾 Lưu nguyên liệu</button>
      </div>
    </form>
  </section>
  <?php endif; ?>

  <div class="material-toolbar no-print">
    <input
      type="search"
      id="materialSearch"
      class="form-input material-search"
      placeholder="🔍 Tìm tên hoặc thành phần..."
      oninput="filterMaterials()"
    >
    <span class="material-count" id="materialCount"><?= count($materials) ?> công thức</span>
  </div>

  <?php if (!$materials && $error === ''): ?>
  <div class="card empty-state">
    <div class="empty-state-icon">🧪</div>
    <div>Chưa có dữ liệu nguyên liệu từ sheet ĐỒ UỐNG.</div>
  </div>
  <?php else: ?>
  <div class="tbl-wrap material-desktop">
    <table class="tbl material-table<?= $isAdmin ? ' has-cost' : '' ?>">
      <thead>
        <tr>
          <th class="number-col">STT</th>
          <th class="name-col">Tên nguyên liệu</th>
          <th class="formula-col">Thành phần · định lượng</th>
          <th class="steps-col">Cách chuẩn bị</th>
          <?php if ($isAdmin): ?>
          <th class="batch-cost-col no-print" scope="col">Cost mỗi mẻ</th>
          <th class="action-col no-print">Thao tác</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($materials as $index => $material):
          $ingredients = isset($material['ingredients']) && is_array($material['ingredients'])
              ? $material['ingredients']
              : [];
          $searchText = recipeNormalizeProductName(
              ($material['name'] ?? '') . ' '
              . implode(' ', array_column($ingredients, 'name')) . ' '
              . ($material['instructions'] ?? '')
          );
        ?>
        <tr class="material-row" data-search="<?= htmlspecialchars($searchText, ENT_QUOTES) ?>">
          <td class="number-col"><?= $index + 1 ?></td>
          <td>
            <div class="material-name"><?= htmlspecialchars($material['name'] ?? '') ?></div>
            <div class="material-source">
              <?php if ((int)$material['source_row'] > 0): ?>
              Dòng <?= (int)$material['source_row'] ?> · ĐỒ UỐNG
              <?php else: ?>
              Tạo bởi admin
              <?php endif; ?>
            </div>
            <?php if (isset($material['yield'])): ?>
            <div class="material-source">Mỗi mẻ thu được <?= htmlspecialchars((string)$material['yield']['quantity']) ?> <?= htmlspecialchars($material['yield']['unit']) ?></div>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($ingredients): ?>
            <table class="material-ingredients">
              <?php foreach ($ingredients as $ingredient):
                $measure = trim(
                    (string)($ingredient['amount'] ?? '')
                    . ' '
                    . (string)($ingredient['unit'] ?? '')
                );
              ?>
              <tr>
                <td><?= htmlspecialchars($ingredient['name'] ?? '') ?></td>
                <td><?= $measure !== '' ? htmlspecialchars($measure) : '—' ?></td>
              </tr>
              <?php endforeach; ?>
            </table>
            <?php else: ?>
            <span class="material-empty">Xem nội dung cách chuẩn bị</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if (!empty($material['instructions'])): ?>
            <div class="material-steps"><?= htmlspecialchars($material['instructions']) ?></div>
            <?php else: ?>
            <span class="material-empty">Không có hướng dẫn riêng</span>
            <?php endif; ?>
          </td>
          <?php if ($isAdmin): ?>
          <?php $batchCost = $materialCostsLoaded ? ($materialCosts[$material['code']] ?? null) : null; ?>
          <td class="batch-cost-col no-print">
            <?php if ($batchCost !== null): ?>
            <span class="material-batch-cost money"><?= cafeCostMoney($batchCost) ?></span>
            <?php else: ?>
            <span class="badge badge-yellow"><?= $missingCostLabel ?></span>
            <?php endif; ?>
          </td>
          <td class="action-col no-print">
            <a href="ingredients.php?edit=<?= urlencode($material['code']) ?>" class="btn btn-secondary btn-sm">✏️ Sửa</a>
            <a href="cafe_cost.php?base=<?= rawurlencode($material['code']) ?>#cost-detail" class="btn btn-secondary btn-sm mt-4">Xem cost</a>
            <?php materialDeleteForm((string)$material['code'], $recipeData['recipes'][$material['code']]); ?>
          </td>
          <?php endif; ?>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="material-mobile">
    <?php foreach ($materials as $index => $material):
      $ingredients = isset($material['ingredients']) && is_array($material['ingredients'])
          ? $material['ingredients']
          : [];
      $searchText = recipeNormalizeProductName(
          ($material['name'] ?? '') . ' '
          . implode(' ', array_column($ingredients, 'name')) . ' '
          . ($material['instructions'] ?? '')
      );
    ?>
    <article class="material-card material-row" data-search="<?= htmlspecialchars($searchText, ENT_QUOTES) ?>">
      <div class="material-card-head">
        <div>
          <div class="material-name"><?= ($index + 1) ?>. <?= htmlspecialchars($material['name'] ?? '') ?></div>
          <div class="material-source">
            <?php if ((int)$material['source_row'] > 0): ?>
            Dòng <?= (int)$material['source_row'] ?> · ĐỒ UỐNG
            <?php else: ?>
            Tạo bởi admin
            <?php endif; ?>
          </div>
          <?php if (isset($material['yield'])): ?>
          <div class="material-source">Mỗi mẻ thu được <?= htmlspecialchars((string)$material['yield']['quantity']) ?> <?= htmlspecialchars($material['yield']['unit']) ?></div>
          <?php endif; ?>
          <?php if ($isAdmin): ?>
          <?php $batchCost = $materialCostsLoaded ? ($materialCosts[$material['code']] ?? null) : null; ?>
          <div class="material-batch-cost">
            <?php if ($batchCost !== null): ?>
            <span class="money"><?= cafeCostMoney($batchCost) ?></span> / mẻ
            <?php else: ?>
            <span class="badge badge-yellow"><?= $missingCostLabel ?></span>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </div>
        <div class="material-card-actions">
          <?php if ($isAdmin): ?>
          <a href="ingredients.php?edit=<?= urlencode($material['code']) ?>" class="btn btn-secondary btn-sm">✏️ Sửa</a>
          <a href="cafe_cost.php?base=<?= rawurlencode($material['code']) ?>#cost-detail" class="btn btn-secondary btn-sm">Xem cost</a>
          <?php materialDeleteForm((string)$material['code'], $recipeData['recipes'][$material['code']]); ?>
          <?php endif; ?>
          <span class="badge badge-blue">Nguyên liệu</span>
        </div>
      </div>
      <div class="material-card-body">
        <?php if ($ingredients): ?>
        <div class="material-card-section">
          <div class="material-card-label">Thành phần · định lượng</div>
          <table class="material-ingredients">
            <?php foreach ($ingredients as $ingredient):
              $measure = trim(
                  (string)($ingredient['amount'] ?? '')
                  . ' '
                  . (string)($ingredient['unit'] ?? '')
              );
            ?>
            <tr>
              <td><?= htmlspecialchars($ingredient['name'] ?? '') ?></td>
              <td><?= $measure !== '' ? htmlspecialchars($measure) : '—' ?></td>
            </tr>
            <?php endforeach; ?>
          </table>
        </div>
        <?php endif; ?>

        <div class="material-card-section">
          <div class="material-card-label">Cách chuẩn bị</div>
          <?php if (!empty($material['instructions'])): ?>
          <div class="material-steps"><?= htmlspecialchars($material['instructions']) ?></div>
          <?php else: ?>
          <span class="material-empty">Không có hướng dẫn riêng</span>
          <?php endif; ?>
        </div>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<?php if ($isAdmin && $editorRecipe !== null): ?>
<template id="materialIngredientRowTemplate">
  <tr>
    <td>
      <select class="form-select" name="material_ingredient_source[]" aria-label="Nguồn thành phần"><?= cafeIngredientOptionTags($ingredientOptions, '') ?></select>
      <button class="btn btn-secondary btn-sm mt-4" type="button" data-material-purchase-search>Tìm khoản đã mua</button>
      <input type="text" name="material_ingredient_name[]" class="form-input mt-4" placeholder="Tên hiển thị (tùy chọn khi đã chọn nguồn)">
      <details class="material-purchase-conversion">
        <summary class="text-sm">Quy đổi đơn vị mua</summary>
        <div class="material-purchase-bar">
          <label class="text-sm">Đơn vị mua<input class="form-input" name="material_purchase_unit[]" maxlength="30" placeholder="Ví dụ hộp"></label>
          <label class="text-sm">Số đơn vị công thức trong 1 đơn vị mua<input class="form-input" name="material_purchase_quantity[]" inputmode="decimal" maxlength="16" placeholder="Ví dụ 25"></label>
        </div>
      </details>
    </td>
    <td><input type="text" name="material_ingredient_amount[]" class="form-input" placeholder="VD: 200"></td>
    <td><input type="text" name="material_ingredient_unit[]" class="form-input" placeholder="ml, g..."></td>
    <td><input type="text" name="material_ingredient_cost[]" class="form-input" inputmode="numeric"></td>
    <td class="remove-col">
      <button type="button" class="btn btn-danger btn-sm" onclick="removeMaterialIngredientRow(this)" title="Xóa dòng">×</button>
    </td>
  </tr>
</template>
<dialog class="material-purchase-dialog" id="materialPurchaseDialog" aria-labelledby="materialPurchaseTitle">
  <div class="material-purchase-bar">
    <h2 id="materialPurchaseTitle" class="section-title">Tìm khoản đã mua</h2>
    <button class="btn btn-secondary btn-sm" type="button" id="materialPurchaseClose">Đóng</button>
  </div>
  <p class="text-muted text-sm">Giá tính cost cập nhật theo khoản mua mới nhất của nguồn đã chọn.</p>
  <form id="materialPurchaseForm" class="material-purchase-bar" role="search">
    <input class="form-input" type="search" id="materialPurchaseQuery" aria-label="Tên nguyên liệu hoặc nội dung mua" placeholder="Gõ tên có dấu hoặc không dấu" maxlength="150" required>
    <button class="btn btn-primary" type="submit">Tìm</button>
  </form>
  <p id="materialPurchaseStatus" class="text-muted text-sm mt-8" role="status"></p>
  <div class="material-purchase-results" id="materialPurchaseResults"></div>
  <button class="btn btn-secondary btn-sm" id="materialPurchaseMore" type="button" hidden>Xem thêm</button>
</dialog>
<?php endif; ?>

<script>
function addMaterialIngredientRow() {
  const template = document.getElementById('materialIngredientRowTemplate');
  const rows = document.getElementById('materialIngredientRows');
  if (!template || !rows) return;
  rows.appendChild(template.content.cloneNode(true));
  rows.lastElementChild.querySelector('input').focus();
}

function removeMaterialIngredientRow(button) {
  const rows = document.getElementById('materialIngredientRows');
  if (!rows) return;
  if (rows.children.length === 1) {
    rows.querySelectorAll('input, select').forEach(input => input.value = '');
    return;
  }
  button.closest('tr').remove();
}

function filterMaterials() {
  const query = document.getElementById('materialSearch').value.trim().toLocaleLowerCase('vi');
  const rows = document.querySelectorAll('.material-row');
  let visibleDesktop = 0;

  rows.forEach(row => {
    const show = query === '' || row.dataset.search.includes(query);
    row.hidden = !show;
    if (show && row.tagName === 'TR') visibleDesktop++;
  });

  document.getElementById('materialCount').textContent = visibleDesktop + ' công thức';
}

const purchaseDialog = document.getElementById('materialPurchaseDialog');
if (purchaseDialog) {
  const queryInput = document.getElementById('materialPurchaseQuery');
  const results = document.getElementById('materialPurchaseResults');
  const status = document.getElementById('materialPurchaseStatus');
  const more = document.getElementById('materialPurchaseMore');
  let targetRow;
  let request;
  let query = '';
  let nextPage = 1;

  function pickPurchase(purchase) {
    const select = targetRow.querySelector('select[name="material_ingredient_source[]"]');
    const nameInput = targetRow.querySelector('input[name="material_ingredient_name[]"]');
    let option = Array.from(select.options).find(item => item.value === purchase.reference);
    if (!option) {
      option = new Option(purchase.name + ' · ' + purchase.source, purchase.reference);
      select.add(option);
    }
    select.value = option.value;
    if (nameInput.value.trim() === '') nameInput.value = purchase.name;
    purchaseDialog.close();
  }

  async function loadPurchasePage() {
    request?.abort();
    const activeRequest = new AbortController();
    request = activeRequest;
    const page = nextPage;
    more.hidden = true;
    status.textContent = 'Đang tìm khoản mua…';
    try {
      const params = new URLSearchParams({q: query, page: String(page)});
      const response = await fetch('ingredient_purchase_search.php?' + params, {signal: activeRequest.signal});
      if (!response.ok) throw new Error('Purchase history request failed');
      const data = await response.json();
      if (request !== activeRequest || activeRequest.signal.aborted) return;
      for (const purchase of data.rows) {
        const button = document.createElement('button');
        button.className = 'btn btn-secondary material-purchase-result';
        button.type = 'button';
        const title = document.createElement('strong');
        title.textContent = purchase.title;
        const details = document.createElement('small');
        details.textContent = [purchase.source, purchase.date, purchase.quantity, purchase.amount].filter(Boolean).join(' · ');
        button.append(title, details);
        button.addEventListener('click', () => pickPurchase(purchase));
        results.appendChild(button);
      }
      nextPage = page + 1;
      more.hidden = !data.has_next;
      status.textContent = results.children.length ? results.children.length + ' khoản mua' : 'Không tìm thấy khoản mua phù hợp.';
    } catch (error) {
      if (request !== activeRequest || activeRequest.signal.aborted) return;
      status.textContent = 'Chưa tải được lịch sử mua. Vui lòng thử lại.';
      more.hidden = page === 1;
    }
  }

  function searchPurchases() {
    request?.abort();
    query = queryInput.value.trim();
    nextPage = 1;
    results.replaceChildren();
    more.hidden = true;
    if (query) {
      loadPurchasePage();
    } else {
      status.textContent = 'Nhập tên nguyên liệu hoặc nội dung mua.';
    }
  }

  document.getElementById('materialIngredientRows').addEventListener('click', event => {
    const button = event.target.closest('[data-material-purchase-search]');
    if (!button) return;
    targetRow = button.closest('tr');
    queryInput.value = targetRow.querySelector('input[name="material_ingredient_name[]"]').value.slice(0, 150);
    purchaseDialog.showModal();
    queryInput.focus();
    searchPurchases();
  });
  document.getElementById('materialPurchaseForm').addEventListener('submit', event => {
    event.preventDefault();
    searchPurchases();
  });
  document.getElementById('materialPurchaseClose').addEventListener('click', () => purchaseDialog.close());
  purchaseDialog.addEventListener('close', () => request?.abort());
  more.addEventListener('click', loadPurchasePage);
}
</script>
</body>
</html>
