<?php

require_once __DIR__ . '/cafe_ingredient_catalog.php';

function cafeCostIngredientName(string $name): string
{
    return recipeNormalizeProductName(preg_replace('/^\s*\d+\.\s+/u', '', $name));
}

function cafeCostIngredientKey(string $name): string
{
    return hash('sha256', cafeCostIngredientName($name));
}

function cafeCostLineSourceKey(string $recipeCode, array $ingredient, array &$occurrences): string
{
    $signature = serialize(['line', $recipeCode, (string)($ingredient['name'] ?? ''), (string)($ingredient['amount'] ?? ''),
        (string)($ingredient['unit'] ?? ''), $ingredient['cost_source'] ?? null]);
    $occurrences[$signature] = ($occurrences[$signature] ?? 0) + 1;
    return $ingredient['cost_source_key'] ?? hash('sha256', $signature . ':' . $occurrences[$signature]);
}

function cafeCostPurchaseReference(string $source, string $name): string
{
    return $source . ':' . hash('sha256', recipeNormalizeProductName($name));
}

function cafeCostIsPurchaseReference(string $reference): bool
{
    return preg_match('/^(?:purchase|online|cash):[a-f0-9]{64}$/D', $reference) === 1;
}

function cafeCostMoney(float $amount, int $decimals = 0): string
{
    return number_format($amount, $decimals, ',', '.') . 'đ';
}

function cafeCostManualAmount($value): string
{
    $value = is_string($value) ? trim($value) : '';
    if (!preg_match('/^(?:[0-9]+|[0-9]{1,3}([.,])[0-9]{3}(?:\1[0-9]{3})*)$/D', $value)) {
        throw new InvalidArgumentException('Nhập cost bằng đồng, ví dụ 500 hoặc 15.000.');
    }
    $digits = ltrim(str_replace(['.', ','], '', $value), '0');
    if (strlen($digits) > 12) {
        throw new InvalidArgumentException('Cost có tối đa 12 chữ số.');
    }
    return $digits === '' ? '0' : $digits;
}

function cafeCostUnit(string $unit): ?array
{
    $unit = recipeNormalizeProductName($unit);
    return match ($unit) {
        'kg', 'ký', 'kí', 'kilôgam', 'kilogam' => ['mass', 1000.0],
        'g', 'gr', 'gam', 'gram' => ['mass', 1.0],
        'mg', 'miligam' => ['mass', 0.001],
        'l', 'lít', 'lit', 'ltr' => ['volume', 1000.0],
        'cl' => ['volume', 10.0],
        'ml', 'mililit', 'mililít' => ['volume', 1.0],
        'quả', 'trái' => ['quả', 1.0],
        'cái', 'chiếc' => ['cái', 1.0],
        'hũ', 'hủ' => ['hũ', 1.0],
        'viên', 'cây', 'hộp', 'gói', 'chai', 'lon', 'lát', 'phần', 'túi', 'hạt', 'lá', 'lọ', 'thùng', 'bịch' => [$unit, 1.0],
        default => null,
    };
}

function cafeCostMeasureParts(string $amount): ?array
{
    if (!preg_match('/^([0-9]+(?:[.,][0-9]+)?)(?:\s*([\p{L}]+(?:\s+[\p{L}]+)*))?$/uD', trim($amount), $parts)) {
        return null;
    }
    // An entry such as 1.000 could be either a decimal quantity or a grouped integer.
    if (preg_match('/^[1-9][0-9]{0,2}[.,][0-9]{3}$/D', $parts[1])) {
        return null;
    }
    return ['quantity' => $parts[1], 'unit' => $parts[2] ?? ''];
}

function cafeCostMeasure(string $amount, string $unit): ?array
{
    $parts = cafeCostMeasureParts($amount);
    if ($parts === null) {
        return null;
    }
    $inlineUnit = $parts['unit'];
    $declaredUnit = cafeCostUnit($unit);
    $measureUnit = $inlineUnit === '' ? $declaredUnit : cafeCostUnit($inlineUnit);
    if ($measureUnit === null || ($inlineUnit !== '' && trim($unit) !== '' && $declaredUnit !== $measureUnit)) {
        return null;
    }

    $baseQuantity = (float)str_replace(',', '.', $parts['quantity']) * $measureUnit[1];
    return is_finite($baseQuantity) ? ['dimension' => $measureUnit[0], 'base_quantity' => $baseQuantity] : null;
}

function cafeCostVariantAmounts(string $amount): ?array
{
    // A comma separates variants only when followed by the next variant label.
    $parts = preg_split('/\s*[·,;]\s*(?=(?:Nóng|Đá)\s*:?)/iu', trim($amount));
    $amounts = [];
    foreach ($parts as $part) {
        if (!preg_match('/^(Nóng|Đá)\s*:?\s*(.*)$/iuD', $part, $matches)) {
            return null;
        }
        $key = recipeNormalizeProductName($matches[1]);
        if (array_key_exists($key, $amounts)) {
            return null;
        }
        $amounts[$key] = $matches[2];
    }
    return $amounts;
}

function cafeCostRecipeMeasure(string $amount, string $unit, string $variant): ?array
{
    if (!preg_match('/^\s*(Nóng|Đá)\s*:?/iu', $amount)) {
        return cafeCostMeasure($amount, $unit);
    }

    $amounts = cafeCostVariantAmounts($amount) ?? [];
    $unit = cafeCostSharedVariantUnit($amounts, $unit);
    $variant = recipeNormalizeProductName($variant);
    if (in_array($variant, ['nóng', 'đá'], true)) {
        if (isset($amounts[$variant])) {
            return cafeCostMeasure($amounts[$variant], $unit);
        }
        $other = $variant === 'nóng' ? 'đá' : 'nóng';
        $otherMeasure = isset($amounts[$other]) ? cafeCostMeasure($amounts[$other], $unit) : null;
        // A line assigned only to the opposite variant is not used in this one.
        return $otherMeasure === null ? null : ['dimension' => $otherMeasure['dimension'], 'base_quantity' => 0.0, 'unused' => true];
    }

    $hot = isset($amounts['nóng']) ? cafeCostMeasure($amounts['nóng'], $unit) : null;
    return $hot !== null && isset($amounts['đá']) && $hot === cafeCostMeasure($amounts['đá'], $unit) ? $hot : null;
}

function cafeCostSharedVariantUnit(array $amounts, string $unit): string
{
    $unit = trim($unit);
    if ($unit !== '' || !isset($amounts['nóng'], $amounts['đá'])) {
        return $unit;
    }
    $hot = cafeCostMeasureParts($amounts['nóng']);
    $iced = cafeCostMeasureParts($amounts['đá']);
    if ($hot !== null && $iced !== null && (($hot['unit'] === '') !== ($iced['unit'] === ''))) {
        $candidate = $hot['unit'] !== '' ? $hot['unit'] : $iced['unit'];
        if (cafeCostUnit($candidate) !== null) {
            return $candidate;
        }
    }
    return $unit;
}

function cafeCostUsesSharedVariants(array $catalog, array $product): bool
{
    $mapping = $catalog['lookup'][recipeNormalizeProductName($product['name'])] ?? null;
    if ($mapping === null || recipeNormalizeProductName($mapping['variant']) !== '' || (float)$product['bakery_revenue_amount'] > 0) {
        return false;
    }
    $labels = [];
    foreach ($catalog['recipes'][$mapping['recipe_code']]['ingredients'] ?? [] as $ingredient) {
        $labels += cafeCostVariantAmounts((string)($ingredient['amount'] ?? '')) ?? [];
        if (isset($labels['nóng'], $labels['đá'])) {
            return true;
        }
    }
    return false;
}

function cafeCostYieldUnits(): array
{
    return ['g' => 'g', 'kg' => 'kg', 'ml' => 'ml', 'l' => 'lít', 'phần' => 'phần', 'viên' => 'viên', 'hộp' => 'hộp'];
}

function cafeCostInputQuantity($value): string
{
    $number = is_string($value) ? str_replace(',', '.', trim($value)) : '';
    if (!preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,6})?$/D', $number)) {
        throw new InvalidArgumentException('Nhập số lượng, ví dụ 120 hoặc 12,5.');
    }
    return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
}

function cafeCostIngredientEditFields(array $line): array
{
    $parts = cafeCostVariantAmounts($line['amount']);
    $amounts = ['common' => $parts === null ? $line['amount'] : '', 'hot' => $parts['nóng'] ?? '', 'iced' => $parts['đá'] ?? ''];
    $unit = cafeCostSharedVariantUnit($parts ?? [], trim($line['unit']));
    $inline = [];
    foreach ($amounts as $key => $amount) {
        if (preg_match('/^([0-9]+(?:[.,][0-9]+)?)\s*(\p{L}+)$/uD', trim($amount), $parts) && cafeCostUnit($parts[2]) !== null) {
            $inline[$key] = ['quantity' => $parts[1], 'unit' => $parts[2]];
        }
    }
    if ($unit === '' && $inline && count($inline) === count(array_filter($amounts, static fn ($amount) => $amount !== ''))) {
        $candidate = reset($inline)['unit'];
        if (count(array_filter($inline, static fn ($part) => cafeCostUnit($part['unit']) === cafeCostUnit($candidate))) === count($inline)) {
            $unit = $candidate;
        }
    }
    foreach ($inline as $key => $part) {
        if (cafeCostUnit($unit) === cafeCostUnit($part['unit'])) {
            $amounts[$key] = $part['quantity'];
        }
    }
    return $amounts + ['unit' => $unit];
}

function cafeCostPostedIngredientMeasure(array $post, bool $hasVariants): array
{
    $unit = is_string($post['recipe_unit'] ?? null) ? trim($post['recipe_unit']) : '';
    $amounts = [];
    foreach (['common', 'hot', 'iced'] as $field) {
        $value = $post['amount_' . $field] ?? '';
        $amounts[$field] = is_string($value) ? trim($value) : '';
    }
    $unit = cafeCostSharedVariantUnit(['nóng' => $amounts['hot'], 'đá' => $amounts['iced']], $unit);
    foreach ($amounts as $amount) {
        if (strlen($amount) > 60 || ($amount !== '' && cafeCostMeasure($amount, $unit) === null)) {
            throw new InvalidArgumentException('Nhập định lượng và đơn vị rõ ràng, ví dụ 80 ml, 20 g hoặc 2 viên.');
        }
    }
    $separate = $amounts['hot'] !== '' || $amounts['iced'] !== '';
    if (($separate && (!$hasVariants || $amounts['common'] !== '')) || (!$separate && $amounts['common'] === '')) {
        throw new InvalidArgumentException('Điền định lượng chung hoặc nhập riêng cho Nóng và Đá.');
    }
    // Use a decimal point so both the recipe viewer and cost parser read the full number.
    $amounts = str_replace(',', '.', $amounts);
    return ['amount' => recipeBuildAmountValue($amounts['common'], $amounts['hot'], $amounts['iced']), 'unit' => $unit];
}

function cafeCostPurchaseTitleMeasure(string $title): ?array
{
    if (!preg_match('/^(?:mua\s+)?([0-9]+(?:[.,][0-9]+)?)\s*([\p{L}]+)\s+(.+)$/iuD', trim($title), $parts)) {
        return null;
    }

    $itemName = trim(preg_replace('/^[-–—:]\s*/u', '', $parts[3]));
    // Only use single-item descriptions with an explicit total quantity.
    if (!preg_match('/^\p{L}[\p{L}\p{M}\s.-]*$/uD', $itemName)
        || preg_match('/(?<!\p{L})(?:và|kèm|cùng)(?!\p{L})/iu', $itemName)) {
        return null;
    }

    $measure = cafeCostMeasure($parts[1], $parts[2]);
    if ($measure === null || $measure['base_quantity'] <= 0) {
        return null;
    }
    return ['quantity' => (float)str_replace(',', '.', $parts[1]), 'unit' => $parts[2], 'item_name' => $itemName];
}

function cafeCostNewestFirst(array $a, array $b): int
{
    return strcmp($b['purchase_date'], $a['purchase_date'])
        ?: strcmp($b['created_at'], $a['created_at'])
        ?: ($b['id'] <=> $a['id']);
}

function cafeCostLegacyRawPurchase(array $raw, array $context): ?array
{
    $name = recipeNormalizeProductName($raw['name']);
    $names = [$name];
    if ($name === 'hạt cà phê') {
        $names = array_merge($names, ['cà phê hạt', 'hạt cafe', 'cafe hạt', 'hat ca phe', 'ca phe hat', 'hat cafe', 'cafe hat']);
    }

    $latest = null;
    foreach ($names as $name) {
        $namedRawId = $context['rawNames'][cafeCostIngredientName($name)] ?? (int)$raw['id'];
        if ($namedRawId !== (int)$raw['id']) {
            continue;
        }
        foreach (['purchase', 'online', 'cash'] as $source) {
            $purchase = $context['purchases'][cafeCostPurchaseReference($source, $name)] ?? null;
            if ($purchase !== null && empty($purchase['raw_ingredient_id'])
                && ($latest === null || cafeCostNewestFirst($purchase, $latest) < 0)) {
                $latest = $purchase;
            }
        }
    }
    return $latest;
}

function cafeCostComparablePurchasePrice(array $purchase, array $packageSizes): ?array
{
    $packages = $packageSizes[$purchase['source']][$purchase['id']] ?? [];
    $package = $packages['mass'] ?? $packages['volume'] ?? reset($packages);
    $packageUnit = $package ? cafeCostUnit($package['unit']) : null;
    $dimension = $purchase['dimension'];
    $basePrice = $purchase['base_unit_price'];
    if (!in_array($dimension, ['mass', 'volume'], true) && $packageUnit !== null && (float)$package['quantity'] > 0) {
        $price = trim($purchase['unit']) === '' ? null : $purchase['unit_price'];
        $dimension = $packageUnit[0];
        $basePrice = ($price ?? (float)$purchase['total_amount']) / ((float)$package['quantity'] * $packageUnit[1]);
    }
    if ($dimension === null || $basePrice === null || $basePrice <= 0) {
        return null;
    }
    return match ($dimension) {
        'mass' => ['unit' => 'kg', 'price' => $basePrice * 1000],
        'volume' => ['unit' => 'lít', 'price' => $basePrice * 1000],
        default => ['unit' => $dimension, 'price' => $basePrice],
    };
}

function cafeCostLatestPurchases(mysqli $db, string $today, bool $hasRawCatalog = false, ?array $comparisonPackages = null): array
{
    $rawId = $hasRawCatalog ? 'raw_ingredient_id' : 'NULL AS raw_ingredient_id';
    $quantity = $hasRawCatalog ? 'ingredient_quantity AS quantity' : 'NULL AS quantity';
    $unit = $hasRawCatalog ? "COALESCE(ingredient_unit, '') AS unit" : "'' AS unit";
    $sources = [
        'purchase' => ['Mua hàng',
            "SELECT id, item_name, purchase_date, created_at, quantity, unit, total_amount, $rawId
             FROM purchase_entries WHERE purchase_date <= ?"],
        'online' => ['Đặt online',
            "SELECT id, item_name, paid_date AS purchase_date, created_at, $quantity, $unit, amount AS total_amount, $rawId
             FROM expense_online_orders WHERE paid_date <= ? AND deleted_at IS NULL"],
        'cash' => ['Chi tại quầy',
            "SELECT id, note AS item_name, expense_date AS purchase_date, created_at, $quantity, $unit, amount AS total_amount, $rawId
             FROM cash_expenses WHERE expense_date <= ? AND TRIM(note) <> ''"],
    ];
    $latest = [];
    $aliases = [];
    $rawPrices = [];
    $recentComparable = [];
    foreach ($sources as $source => [$label, $sql]) {
        try {
            $stmt = $db->prepare($sql . ' ORDER BY purchase_date DESC, created_at DESC, id DESC');
            $stmt->bind_param('s', $today);
            $stmt->execute();
            $rows = $stmt->get_result();
            while ($row = $rows->fetch_assoc()) {
                $rawReference = $row['raw_ingredient_id'] ? 'raw:' . $row['raw_ingredient_id'] : null;
                $latestRaw = $rawReference !== null
                    && (!isset($rawPrices[$rawReference]) || cafeCostNewestFirst($row, $rawPrices[$rawReference]) < 0);
                $titleMeasure = $source === 'purchase' || $rawReference !== null ? null : cafeCostPurchaseTitleMeasure($row['item_name']);
                $key = cafeCostPurchaseReference($source, $titleMeasure['item_name'] ?? $row['item_name']);
                if ($titleMeasure !== null) {
                    $aliases[cafeCostPurchaseReference($source, $row['item_name'])] = $key;
                }
                $latestName = trim($row['item_name']) !== '' && !isset($latest[$key]);
                if (!$latestName && !$latestRaw && $comparisonPackages === null) {
                    continue;
                }

                if ($titleMeasure !== null) {
                    $row['quantity'] = $titleMeasure['quantity'];
                    $row['unit'] = $titleMeasure['unit'];
                }
                $quantity = (float)$row['quantity'];
                $amount = (float)$row['total_amount'];
                $unit = cafeCostUnit($row['unit']);
                $row['source'] = $source;
                $row['source_label'] = $label;
                $row['reference'] = $key;
                $row['quantity_from_name'] = $titleMeasure !== null;
                $row['unit_price'] = $quantity > 0 && $amount > 0 ? $amount / $quantity : null;
                $row['dimension'] = $unit[0] ?? null;
                $row['base_unit_price'] = $row['unit_price'] !== null && $unit !== null ? $row['unit_price'] / $unit[1] : null;
                if ($latestName) {
                    $latest[$key] = $row;
                }
                if ($latestRaw) {
                    $rawPrices[$rawReference] = $row;
                }
                $comparable = $comparisonPackages !== null ? cafeCostComparablePurchasePrice($row, $comparisonPackages) : null;
                if ($comparable !== null) {
                    foreach ($rawReference === null ? [$key] : [$key, $rawReference] as $series) {
                        $lots = $recentComparable[$series][$comparable['unit']] ?? [];
                        $lots[] = $row + ['comparable_price' => $comparable['price']];
                        usort($lots, 'cafeCostNewestFirst');
                        $recentComparable[$series][$comparable['unit']] = array_slice($lots, 0, 2);
                    }
                }
            }
        } catch (mysqli_sql_exception $exception) {
            // Optional expense modules may not have been installed on older POS databases.
            if ($exception->getCode() !== 1146) {
                throw $exception;
            }
        }
    }

    uasort($latest, 'cafeCostNewestFirst');
    $lookup = $latest + $rawPrices;
    foreach ($aliases as $alias => $key) {
        $lookup[$alias] ??= $latest[$key];
    }
    $priceChanges = [];
    if ($comparisonPackages !== null) {
        foreach ($latest + $rawPrices as $series => $current) {
            $comparable = cafeCostComparablePurchasePrice($current, $comparisonPackages);
            $lots = $comparable === null ? [] : ($recentComparable[$series][$comparable['unit']] ?? []);
            if (count($lots) !== 2 || $lots[0]['source'] !== $current['source'] || $lots[0]['id'] !== $current['id']
                || round($lots[0]['comparable_price'], 2) <= round($lots[1]['comparable_price'], 2)) {
                continue;
            }
            $priceChanges[$series] = ['current' => $lots[0], 'previous' => $lots[1], 'unit' => $comparable['unit'],
                'increase' => 100 * ($lots[0]['comparable_price'] / $lots[1]['comparable_price'] - 1)];
        }
    }
    return ['options' => $latest, 'lookup' => $lookup, 'price_changes' => $priceChanges];
}

function cafeCostPurchaseLinks(mysqli $db): array
{
    $rows = $db->query('SELECT ingredient_key, purchase_name FROM cafe_cost_purchase_links');
    return array_column($rows->fetch_all(MYSQLI_ASSOC), 'purchase_name', 'ingredient_key');
}

function cafeCostPackageSizes(mysqli $db): array
{
    $sizes = [];
    $rows = $db->query('SELECT purchase_source, purchase_id, quantity, unit FROM cafe_purchase_package_sizes ORDER BY unit');
    while ($row = $rows->fetch_assoc()) {
        $unit = cafeCostUnit($row['unit']);
        if ($unit !== null) {
            $sizes[$row['purchase_source']][$row['purchase_id']][$unit[0]] = $row;
        }
    }
    return $sizes;
}

function cafeCostPackageUnits(?array $purchase, ?array $measure): array
{
    if ($purchase === null || (float)$purchase['total_amount'] <= 0) {
        return [];
    }

    $dimension = $measure['dimension'] ?? null;
    $purchaseDimension = $purchase['dimension'];
    $purchaseIsMeasured = in_array($purchaseDimension, ['mass', 'volume'], true);
    return match (true) {
        $dimension !== null && $dimension === $purchaseDimension => [],
        $dimension === 'mass' => ['g' => 'g', 'kg' => 'kg'],
        $dimension === 'volume' => ['ml' => 'ml', 'l' => 'lít'],
        $dimension === null => $purchaseIsMeasured ? [] : ['g' => 'g', 'kg' => 'kg', 'ml' => 'ml', 'l' => 'lít'],
        default => [$dimension => $dimension],
    };
}

function cafeCostReadOverrides(mysqli $db): ?array
{
    try {
        $rows = $db->query('SELECT target_key, source_ref, quantity, unit FROM cafe_cost_recipe_overrides');
        return array_column($rows->fetch_all(MYSQLI_ASSOC), null, 'target_key');
    } catch (mysqli_sql_exception $error) {
        if ($error->getCode() === 1146) {
            return null;
        }
        throw $error;
    }
}

function cafeCostContext(array $catalog, array $purchases, array $links, array $packageSizes, array $rawIngredients = [], array $costOverrides = []): array
{
    $bases = array_filter($catalog['recipes'], 'recipeIsCafeBase');
    $baseNames = [];
    foreach ($bases as $code => $base) {
        $name = cafeCostIngredientName((string)($base['name'] ?? ''));
        if ($name !== '') {
            $baseNames[$name] = array_key_exists($name, $baseNames) ? null : (string)$code;
        }
    }
    $rawNames = [];
    foreach ($rawIngredients as $id => $ingredient) {
        $rawNames[cafeCostIngredientName($ingredient['name'])] = (int)$id;
    }
    return compact('bases', 'baseNames', 'purchases', 'links', 'packageSizes', 'rawIngredients', 'rawNames', 'costOverrides');
}

function cafeCostCalculate(array $catalog, array $product, array $context, array $lineOverrides = [], ?string $costVariant = null): array
{
    $mapping = $catalog['lookup'][recipeNormalizeProductName($product['name'])] ?? null;
    $recipeCode = (string)($mapping['recipe_code'] ?? '');
    $recipe = $catalog['recipes'][$recipeCode] ?? [];
    $variant = (string)($mapping['variant'] ?? '');
    if ((float)$product['bakery_revenue_amount'] > 0) {
        return [
            'cost' => null, 'reason' => 'Combo có phần Bakery. Nhập cost riêng của phần Cafe.',
            'recipe' => $recipe['name'] ?? '', 'variant' => $variant, 'lines' => [], 'has_manual_lines' => false,
        ];
    }
    return cafeCostRecipe($recipeCode, $recipe, $costVariant ?? $variant, $context, $lineOverrides, [], $costVariant === null ? null : $variant);
}

function cafeCostBaseBatch(string $code, array $context, array $path = []): array
{
    $base = $context['bases'][$code] ?? null;
    if (!$base) {
        return ['cost' => null, 'yield' => null, 'reason' => 'Nguyên liệu sơ chế đã ghép không còn trong danh sách.'];
    }
    if (isset($path[$code])) {
        return ['cost' => null, 'yield' => null, 'reason' => 'Các nguyên liệu đang liên kết vòng với nhau.'];
    }
    if (count($path) >= 12) {
        return ['cost' => null, 'yield' => null, 'reason' => 'Chuỗi nguyên liệu sơ chế có quá nhiều cấp.'];
    }

    $path[$code] = true;
    $result = cafeCostRecipe($code, $base, '', $context, [], $path);
    $quantity = (string)($base['yield']['quantity'] ?? '');
    $unit = (string)($base['yield']['unit'] ?? '');
    $yieldUnit = cafeCostUnit($unit);
    $baseQuantity = $yieldUnit !== null && is_numeric($quantity) ? (float)$quantity * $yieldUnit[1] : 0.0;
    $result['batch_cost'] = $result['cost'];
    $result['yield'] = null;
    $result['yield_override_key'] = null;
    $result['yield_from_cost'] = false;
    if (!is_finite($baseQuantity) || $baseQuantity <= 0) {
        $result['yield_override_key'] = hash('sha256', serialize(['yield', $code, $base['yield'] ?? null]));
        $override = $context['costOverrides'][$result['yield_override_key']] ?? [];
        if (isset($override['quantity'], $override['unit']) && (float)$override['quantity'] > 0) {
            $quantity = rtrim(rtrim($override['quantity'], '0'), '.');
            $unit = $override['unit'];
            $yieldUnit = cafeCostUnit($unit);
            if ($yieldUnit !== null) {
                $baseQuantity = (float)$quantity * $yieldUnit[1];
                $result['yield_from_cost'] = true;
            }
        }
    }
    if (!is_finite($baseQuantity) || $baseQuantity <= 0) {
        $result['cost'] = null;
        $result['reason'] = 'Chưa nhập lượng thành phẩm thu được sau khi sơ chế.';
    } else {
        $result['yield'] = ['dimension' => $yieldUnit[0], 'base_quantity' => $baseQuantity, 'quantity' => $quantity, 'unit' => $unit];
    }
    return $result;
}

function cafeCostRecipe(string $recipeCode, array $recipe, string $variant, array $context, array $lineOverrides, array $path = [], ?string $manualFallbackVariant = null): array
{
    $result = [
        'cost' => null, 'reason' => '', 'recipe' => $recipe['name'] ?? '', 'variant' => $variant,
        'lines' => [], 'has_manual_lines' => false, 'purchase_series' => [],
    ];

    if (empty($recipe['ingredients'])) {
        $result['reason'] = $path ? 'Mẻ sơ chế chưa có thành phần định lượng.' : 'Món chưa có công thức định lượng.';
        return $result;
    }

    $total = 0.0;
    $occurrences = [];
    $sourceOccurrences = [];
    foreach ($recipe['ingredients'] as $recipeIndex => $ingredient) {
        $name = (string)($ingredient['name'] ?? '');
        $amount = (string)($ingredient['amount'] ?? '');
        $unit = (string)($ingredient['unit'] ?? '');
        $key = cafeCostIngredientKey($name);
        $original = $ingredient['cost_measure_before_edit'] ?? [];
        $fingerprint = [$recipeCode, $variant, $key, trim($original['amount'] ?? $amount), trim($original['unit'] ?? $unit)];
        $signature = serialize($fingerprint);
        $occurrences[$signature] = ($occurrences[$signature] ?? 0) + 1;
        $lineInstance = $ingredient['cost_line_instance'] ?? $occurrences[$signature];
        $lineKey = hash('sha256', $signature . ':' . $lineInstance);
        $manualLineKey = $lineKey;
        if ($manualFallbackVariant !== null && !isset($lineOverrides[$lineKey])) {
            $fingerprint[1] = $manualFallbackVariant;
            $fallbackKey = hash('sha256', serialize($fingerprint) . ':' . $lineInstance);
            if (isset($lineOverrides[$fallbackKey])) {
                $manualLineKey = $fallbackKey;
            }
        }
        $manual = $path ? ($ingredient['batch_cost_override'] ?? null) : ($lineOverrides[$manualLineKey] ?? null);
        // The source belongs to a recipe line shared by its hot and iced products.
        $overrideKey = cafeCostLineSourceKey($recipeCode, $ingredient, $sourceOccurrences);
        $override = $context['costOverrides'][$overrideKey] ?? [];
        $sourceOverride = $override['source_ref'] ?? null;
        $link = $sourceOverride ?? $ingredient['cost_source'] ?? $context['links'][$key] ?? null;
        $explicitBase = $link !== null && str_starts_with($link, 'base:');
        $nameKey = cafeCostIngredientName($name);
        $rawId = $link !== null && str_starts_with($link, 'raw:')
            ? (int)substr($link, 4)
            : ($link === null ? ($context['rawNames'][$nameKey] ?? null) : null);
        $raw = $context['rawIngredients'][$rawId] ?? null;
        // Existing links stored the purchase name, while new links also identify the source.
        $purchaseKey = $link !== null && cafeCostIsPurchaseReference($link)
            ? $link
            : cafeCostPurchaseReference('purchase', $raw['name'] ?? $link ?? $nameKey);
        $purchases = $context['purchases'];
        $purchase = null;
        $purchaseSeries = null;
        if ($raw !== null) {
            $rawReference = 'raw:' . $rawId;
            $purchase = $purchases[$rawReference] ?? cafeCostLegacyRawPurchase($raw, $context);
            $purchaseSeries = isset($purchases[$rawReference]) ? $rawReference : ($purchase['reference'] ?? null);
        } elseif (!$explicitBase) {
            $purchase = $purchases[$purchaseKey] ?? null;
            $purchaseSeries = $purchase['reference'] ?? null;
        }
        $baseCode = $explicitBase ? substr($link, 5) : null;
        if ($link === null && $purchase === null && $rawId === null) {
            $baseCode = $context['baseNames'][$nameKey] ?? null;
        }
        $measure = cafeCostRecipeMeasure($amount, $unit, $variant);
        if ($purchaseSeries !== null && ($measure['base_quantity'] ?? null) !== 0.0) {
            $result['purchase_series'][$purchaseSeries] = true;
        }
        $unusedInVariant = $measure['unused'] ?? false;
        if ($unusedInVariant) {
            $manual = null;
        }
        $base = null;
        if ($baseCode !== null) {
            $batch = cafeCostBaseBatch($baseCode, $context, $path);
            if (($measure['base_quantity'] ?? null) !== 0.0) {
                $result['purchase_series'] += $batch['purchase_series'] ?? [];
            }
            $base = [
                'code' => $baseCode, 'name' => $context['bases'][$baseCode]['name'] ?? null,
                'cost' => $batch['cost'], 'yield' => $batch['yield'], 'reason' => $batch['reason'],
                'yield_override_key' => $batch['yield_override_key'] ?? null,
                'yield_from_cost' => $batch['yield_from_cost'] ?? false,
                'has_manual_lines' => $batch['has_manual_lines'] ?? false,
            ];
        }
        $packageUnits = cafeCostPackageUnits($purchase, $measure);
        $packages = $packageUnits ? ($context['packageSizes'][$purchase['source']][$purchase['id']] ?? []) : [];
        $package = $packages[$measure['dimension'] ?? ''] ?? null;
        if ($measure === null) {
            $package = $packages['mass'] ?? $packages['volume'] ?? null;
        }
        $packageUnit = $package !== null ? cafeCostUnit($package['unit']) : null;
        $packageWholePurchase = $packageUnits && ($purchase['unit_price'] === null || trim($purchase['unit']) === '');
        $conversion = $ingredient['purchase_conversion'] ?? [];
        $conversionFrom = cafeCostUnit((string)($conversion['purchase_unit'] ?? ''));
        $conversionTo = cafeCostUnit((string)($conversion['recipe_unit'] ?? ''));
        $conversionQuantity = (float)($conversion['quantity'] ?? 0);
        $cost = null;
        if ($manual !== null) {
            $cost = (float)$manual;
            $result['has_manual_lines'] = true;
            $issue = '';
        } elseif ($measure === null) {
            $issue = 'Định lượng hoặc đơn vị chưa rõ';
        } elseif ($measure['base_quantity'] === 0.0) {
            $cost = 0.0;
            $issue = '';
        } elseif ($base !== null) {
            $issue = $base['reason'];
            if ($base['cost'] !== null) {
                if ($base['yield']['dimension'] === $measure['dimension']) {
                    $cost = $base['cost'] * $measure['base_quantity'] / $base['yield']['base_quantity'];
                    $result['has_manual_lines'] = $result['has_manual_lines'] || $base['has_manual_lines'];
                } else {
                    $issue = 'Đơn vị thành phẩm sơ chế và công thức chưa quy đổi được.';
                }
            }
        } elseif ($purchase === null) {
            $issue = $raw ? 'Chưa có khoản mua cho nguyên liệu thô này' : 'Chưa có khoản mua khớp tên';
        } elseif ($packageUnit !== null && $packageUnit[0] === $measure['dimension'] && (float)$package['quantity'] > 0) {
            $packagePrice = $packageWholePurchase ? (float)$purchase['total_amount'] : $purchase['unit_price'];
            $cost = $measure['base_quantity'] * $packagePrice / ((float)$package['quantity'] * $packageUnit[1]);
            $issue = '';
        } elseif ($purchase['unit_price'] !== null && $conversionQuantity > 0
            && $conversionFrom !== null && $conversionFrom === cafeCostUnit($purchase['unit'])
            && $conversionTo !== null && $conversionTo[0] === $measure['dimension'] && $conversionTo[0] !== $purchase['dimension']) {
            $cost = $measure['base_quantity'] * $purchase['unit_price'] / ($conversionQuantity * $conversionTo[1]);
            $issue = '';
        } elseif ($purchase['unit_price'] === null) {
            $issue = 'Khoản mua mới nhất thiếu số lượng hoặc số tiền';
        } elseif ($purchase['base_unit_price'] === null || $purchase['dimension'] !== $measure['dimension']) {
            $issue = 'Đơn vị mua và công thức chưa quy đổi được';
        } else {
            $cost = $measure['base_quantity'] * $purchase['base_unit_price'];
            $issue = '';
        }

        if ($cost === null) {
            if ($base !== null && $issue !== '') {
                $result['reason'] = $issue;
            } elseif ($result['reason'] === '') {
                $result['reason'] = 'Công thức còn thiếu dữ liệu để tính cost.';
            }
        } else {
            $total += $cost;
        }
        $result['lines'][] = compact(
            'key', 'lineKey', 'name', 'amount', 'unit', 'link', 'purchase', 'cost', 'issue', 'manual',
            'package', 'packageUnits', 'packageWholePurchase', 'base', 'raw',
            'overrideKey', 'sourceOverride', 'unusedInVariant', 'recipeIndex', 'lineInstance', 'manualLineKey'
        );
    }

    if ($result['reason'] === '') {
        $result['cost'] = $total;
    }
    return $result;
}
