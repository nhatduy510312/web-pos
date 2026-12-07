<?php
require __DIR__ . '/site/admin-auth.php';
require_once __DIR__ . '/cafe_cost_helpers.php';
date_default_timezone_set(getenv('POS_TIMEZONE') ?: 'Asia/Ho_Chi_Minh');

function rawIngredientH($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$db = $websiteDb;
$ingredients = cafeRawIngredients($db);
$id = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$form = $ingredients[$id] ?? ['id' => 0, 'name' => '', 'unit' => ''];
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '');
    if ($ingredients === null) {
        http_response_code(503);
        $error = 'Chưa cài danh mục nguyên liệu thô.';
    } else {
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        $name = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
        $unit = is_string($_POST['unit'] ?? null) ? trim($_POST['unit']) : '';
        $form = compact('id', 'name', 'unit');
        try {
            if ($id === false || $id < 0 || ($id > 0 && !isset($ingredients[$id]))) {
                throw new InvalidArgumentException('Nguyên liệu cần sửa không hợp lệ.');
            }
            $keyName = recipeNormalizeProductName($name);
            if ($keyName === '' || mb_strlen($name, 'UTF-8') > 150 || cafeCostUnit($unit) === null || mb_strlen($unit, 'UTF-8') > 30) {
                throw new InvalidArgumentException('Nhập tên nguyên liệu và đơn vị hợp lệ, ví dụ kg, g, lít, ml hoặc hộp.');
            }
            $key = hash('sha256', $keyName);
            if ($id > 0) {
                $stmt = $db->prepare('UPDATE cafe_raw_ingredients SET name=?, name_key=?, unit=? WHERE id=?');
                $stmt->bind_param('sssi', $name, $key, $unit, $id);
            } else {
                $stmt = $db->prepare('INSERT INTO cafe_raw_ingredients (name, name_key, unit) VALUES (?, ?, ?)');
                $stmt->bind_param('sss', $name, $key, $unit);
            }
            $stmt->execute();
            header('Location: raw_ingredients.php?saved=1', true, 303);
            exit;
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            $error = $e->getMessage();
        } catch (mysqli_sql_exception $e) {
            $duplicate = (int)$e->getCode() === 1062;
            if (!$duplicate) {
                error_log('Cafe raw ingredient save: ' . $e->getMessage());
            }
            http_response_code($duplicate ? 409 : 503);
            $error = $duplicate ? 'Tên nguyên liệu đã có trong danh mục.' : 'Chưa lưu được nguyên liệu.';
        }
    }
}

$suggestions = [];
$prices = [];
if ($ingredients !== null) {
    $catalog = loadRecipeCatalog();
    $known = [];
    foreach ($ingredients as $ingredient) {
        $known[cafeCostIngredientName($ingredient['name'])] = true;
    }
    $recipeCodes = [];
    foreach ($catalog['recipes'] as $key => $recipe) {
        if (recipeIsCafeBase($recipe)) {
            $recipeCodes[$key] = true;
            $known[cafeCostIngredientName($recipe['name'])] = true;
        }
    }
    foreach (ghe_catalog_rows($db) as $product) {
        if ((int)$product['status'] === 1 && !in_array(recipeNormalizeProductName($product['category_name'] ?? ''), ['bakery', 'croissant / cookie'], true)) {
            $mapping = $catalog['lookup'][recipeNormalizeProductName($product['name'])] ?? null;
            if ($mapping) {
                $recipeCodes[$mapping['recipe_code']] = true;
            }
        }
    }
    foreach (array_keys($recipeCodes) as $code) {
        foreach ($catalog['recipes'][$code]['ingredients'] ?? [] as $line) {
            $name = trim(preg_replace('/^\s*\d+\.\s+/u', '', (string)($line['name'] ?? '')));
            $normalized = cafeCostIngredientName($name);
            if ($normalized !== '' && !isset($known[$normalized]) && mb_strlen($name, 'UTF-8') <= 150
                && !preg_match('/[+\/]|^\d/u', $name)) {
                $suggestions[$normalized] ??= $name;
            }
        }
    }
    ksort($suggestions);
    try {
        $prices = cafeCostLatestPurchases($db, date('Y-m-d'), true)['lookup'];
    } catch (mysqli_sql_exception $e) {
        error_log('Cafe raw ingredient pricing: ' . $e->getMessage());
    }
}
?>
<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" href="favicon.svg">
<title>Nguyên liệu thô — GHÉ</title>
</head>
<body>
<?php require __DIR__ . '/menu.php'; ?>
<main class="page-content">
  <header class="page-hdr">
    <div class="page-hdr-left"><h1>Nguyên liệu thô</h1><p>Danh mục dùng chung cho các khoản mua và công thức Cafe.</p></div>
    <a href="ingredients.php" class="btn btn-secondary">Nguyên liệu sơ chế</a>
  </header>
  <?php if ($error !== ''): ?><div class="alert alert-err mt-8" role="alert"><?= rawIngredientH($error) ?></div><?php endif; ?>
  <?php if (isset($_GET['saved'])): ?><div class="alert alert-ok mt-8" role="status">Đã lưu nguyên liệu thô.</div><?php endif; ?>
  <?php if ($ingredients === null): ?>
  <div class="alert alert-warn mt-8">Chạy migration_cafe_ingredient_catalog.sql để bật danh mục.</div>
  <?php else: ?>
  <section class="card" aria-labelledby="raw-edit-title" style="margin-bottom:14px;">
    <h2 class="section-title" id="raw-edit-title"><?= $form['id'] ? 'Sửa nguyên liệu thô' : 'Thêm nguyên liệu thô' ?></h2>
    <form method="post" class="form-row">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
      <div class="form-group">
        <label class="form-label" for="raw-name">Tên nguyên liệu</label>
        <input type="text" class="form-input" id="raw-name" name="name" list="raw-candidates" maxlength="150" value="<?= rawIngredientH($form['name']) ?>" required>
        <datalist id="raw-candidates"><?php foreach ($suggestions as $name): ?><option value="<?= rawIngredientH($name) ?>"></option><?php endforeach; ?></datalist>
      </div>
      <div class="form-group">
        <label class="form-label" for="raw-unit">Đơn vị mua thường dùng</label>
        <input type="text" class="form-input" id="raw-unit" name="unit" maxlength="30" value="<?= rawIngredientH($form['unit']) ?>" placeholder="kg, lít, hộp…" required>
      </div>
      <button class="btn btn-primary" type="submit">Lưu nguyên liệu</button>
      <?php if ($form['id']): ?><a class="btn btn-secondary" href="raw_ingredients.php">Hủy</a><?php endif; ?>
    </form>
    <?php if ($suggestions): ?>
    <details class="mt-12">
      <summary>Tên trong công thức chưa có trong danh mục</summary>
      <p class="text-muted text-sm mt-8"><?= rawIngredientH(implode(' · ', $suggestions)) ?></p>
    </details>
    <?php endif; ?>
  </section>
  <div class="tbl-wrap">
    <table class="tbl" data-pos-cards>
      <thead><tr><th>Nguyên liệu</th><th>Đơn vị thường dùng</th><th>Giá mua đã ghép mới nhất</th><th>Thao tác</th></tr></thead>
      <tbody>
        <?php foreach ($ingredients as $ingredient): $price = $prices['raw:' . $ingredient['id']] ?? null; ?>
        <tr>
          <td><?= rawIngredientH($ingredient['name']) ?></td>
          <td><?= rawIngredientH($ingredient['unit']) ?></td>
          <td><?php if ($price && $price['unit_price'] !== null): ?>
            <span class="money"><?= number_format($price['unit_price'], 2, ',', '.') ?>đ / <?= rawIngredientH($price['unit']) ?></span>
            <span class="text-muted text-sm"> · <?= date('d/m/Y', strtotime($price['purchase_date'])) ?></span>
          <?php else: ?>—<?php endif; ?></td>
          <td><a href="?edit=<?= (int)$ingredient['id'] ?>" class="btn btn-secondary btn-sm">Sửa</a></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</main>
</body>
</html>
