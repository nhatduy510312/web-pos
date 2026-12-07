<?php

require_once __DIR__ . '/recipe_helpers.php';

function cafeRawIngredients(mysqli $db): ?array
{
    try {
        $rows = $db->query('SELECT id, name, unit FROM cafe_raw_ingredients ORDER BY name, id')->fetch_all(MYSQLI_ASSOC);
        return array_column($rows, null, 'id');
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() !== 1146) {
            throw $e;
        }
        return null;
    }
}

function cafeRawIngredientSelection(array $post, ?array $catalog): ?array
{
    $rawId = $post['raw_ingredient_id'] ?? '';
    if ($rawId === '') {
        return null;
    }
    $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id || !isset($catalog[$id])) {
        throw new InvalidArgumentException('Chọn nguyên liệu thô có trong danh mục.');
    }

    $quantity = is_string($post['ingredient_quantity'] ?? null) ? trim($post['ingredient_quantity']) : '';
    $unit = is_string($post['ingredient_unit'] ?? null) ? trim($post['ingredient_unit']) : '';
    $unit = $unit === '' ? $catalog[$id]['unit'] : $unit;
    $quantity = str_replace(',', '.', $quantity);
    if (!preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,6})?$/D', $quantity) || (float)$quantity <= 0 || $unit === '' || mb_strlen($unit, 'UTF-8') > 30) {
        throw new InvalidArgumentException('Khoản mua nguyên liệu cần số lượng lớn hơn 0 và đơn vị mua.');
    }
    return ['id' => $id, 'quantity' => $quantity, 'unit' => $unit, 'name' => $catalog[$id]['name']];
}

function cafeIngredientOptions(array $rawIngredients, array $recipes): array
{
    $options = [];
    foreach ($rawIngredients as $id => $ingredient) {
        $options['raw:' . $id] = ['name' => $ingredient['name'], 'group' => 'Nguyên liệu thô'];
    }
    foreach ($recipes as $code => $recipe) {
        if (recipeIsCafeBase($recipe)) {
            $options['base:' . $code] = ['name' => $recipe['name'], 'group' => 'Nguyên liệu sơ chế'];
        }
    }
    return $options;
}

function cafeIngredientOptionTags(array $options, string $current): string
{
    $html = '<option value="">Theo tên nguyên liệu</option>';
    if ($current !== '' && !isset($options[$current])) {
        $html .= '<option value="' . htmlspecialchars($current, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" selected>Nguồn đã lưu</option>';
    }
    foreach ($options as $key => $option) {
        $label = $option['name'] . ' · ' . $option['group'];
        $html .= '<option value="' . htmlspecialchars($key, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"'
            . ($key === $current ? ' selected' : '') . '>' . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</option>';
    }
    return $html;
}

function cafeIngredientRecipeSource(array $posted, int $index, array $options, array $previous, string $name): string
{
    if (!array_key_exists($index, $posted)) {
        return ($previous['name'] ?? '') === $name ? (string)($previous['cost_source'] ?? '') : '';
    }
    $source = $posted[$index];
    if (!is_string($source) || ($source !== '' && !isset($options[$source]) && $source !== ($previous['cost_source'] ?? null))) {
        throw new InvalidArgumentException('Chọn nguồn nguyên liệu có trong danh mục.');
    }
    return $source;
}

function cafeRawIngredientOptionTags(?array $catalog, $selected): string
{
    $html = '<option value="">Khoản chi khác</option>';
    foreach ($catalog ?? [] as $id => $ingredient) {
        $html .= '<option value="' . (int)$id . '"'
            . ((string)$id === (string)$selected ? ' selected' : '') . '>'
            . htmlspecialchars($ingredient['name'] . ' · ' . $ingredient['unit'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</option>';
    }
    return $html;
}
