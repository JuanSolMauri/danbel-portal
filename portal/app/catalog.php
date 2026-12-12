<?php
// Catálogo por cliente: solo las familias con descuento, precio neto = tarifa menos el % de la familia.
// Los testers no llevan descuento: se cobran a PVP.
declare(strict_types=1);

function brand_info(): array
{
    static $brands = null;
    if ($brands === null) {
        $brands = json_decode((string) file_get_contents(APP_DIR . '/brands.json'), true) ?: [];
    }
    return $brands;
}

/** Ficha del cliente cargada de TCLIENT.DBF, o null si no está. */
function customer_record(string $customer): ?array
{
    $stmt = db()->prepare('SELECT * FROM customers WHERE code = ?');
    $stmt->execute([(int) $customer]);
    return $stmt->fetch() ?: null;
}

/** @return array<string, float> familia => % de descuento */
function customer_discounts(string $customer): array
{
    $stmt = db()->prepare('SELECT family, dto FROM discounts WHERE customer_code = ?');
    $stmt->execute([(int) $customer]);
    return array_map('floatval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
}

/**
 * Familias visibles con su número de artículos. Sin cliente (vista de administrador) se muestran todas.
 * @return array<int, array{code:string,name:string,count:int,discount:?float}>
 */
function visible_families(?string $customer): array
{
    $rows = db()->query('SELECT f.code, f.name, COUNT(*) AS count FROM families f JOIN products p ON p.family = f.code WHERE p.obsolete = 0 GROUP BY f.code, f.name ORDER BY f.name')->fetchAll();
    $discounts = $customer !== null ? customer_discounts($customer) : null;
    $out = [];
    foreach ($rows as $row) {
        $discount = $discounts === null ? null : ($discounts[$row['code']] ?? 0.0);
        if ($discounts !== null && $discount <= 0) {
            continue;
        }
        $out[] = ['code' => $row['code'], 'name' => $row['name'], 'count' => (int) $row['count'], 'discount' => $discount];
    }

    // Familia virtual: artículos obsoletos con stock disponible.
    $liqCount = (int) db()->query('SELECT COUNT(*) FROM products p JOIN stock s ON s.code = p.code WHERE p.obsolete = 1 AND s.qty > 0')->fetchColumn();
    if ($liqCount > 0) {
        $out[] = ['code' => '_LIQUIDACION', 'name' => 'OUTLET', 'count' => $liqCount, 'discount' => 40.0];
    }

    return $out;
}

/** Artículos de PRODUCTOS OUTLET: obsoletos con stock, siempre con un 40% de descuento sobre la tarifa. */
function liquidation_catalog(?string $customer): array
{
    $stmt = db()->query(
        'SELECT p.code, p.line_name, p.name, p.ean, p.pvp, p.base_price, p.tester, p.family,
                f.name AS family_name, COALESCE(s.qty, 0) AS stock
         FROM products p
         JOIN families f ON f.code = p.family
         JOIN stock s ON s.code = p.code
         WHERE p.obsolete = 1 AND s.qty > 0
         ORDER BY f.name, CASE WHEN p.ordre > 0 THEN p.ordre ELSE 9999 END, p.name'
    );
    $photos = [];
    foreach (glob(__DIR__ . '/../img/products/*') ?: [] as $file) {
        $photos[pathinfo($file, PATHINFO_FILENAME)] = 'img/products/' . basename($file);
    }
    $products = [];
    $byFamily = [];
    foreach ($stmt->fetchAll() as $p) {
        $base = (float) $p['base_price'];
        $tester = (bool) $p['tester'];
        $ean = $p['ean'] ?? '';
        $products[$p['code']] = [
            'code'   => $p['code'],
            'line'   => $p['line_name'],
            'name'   => $p['name'],
            'ean'    => $p['ean'],
            'pvp'    => $p['pvp'] !== null ? (float) $p['pvp'] : null,
            'base'   => $base,
            'net'    => $tester ? (float) $p['pvp'] : round($base * 0.60 + PHP_FLOAT_EPSILON, 2),
            'image'  => $ean !== '' ? ($photos[$ean] ?? null) : null,
            'stock'  => (int) $p['stock'],
            'tester' => $tester,
        ];
        $byFamily[$p['family']] ??= ['name' => $p['family_name'], 'codes' => []];
        $byFamily[$p['family']]['codes'][] = $p['code'];
    }
    $sections = [];
    foreach ($byFamily as $fd) {
        $sections[] = ['name' => $fd['name'], 'images' => [], 'codes' => $fd['codes']];
    }
    return ['logo' => null, 'products' => $products, 'sections' => $sections];
}

/** Artículos de una familia con su precio neto, agrupados en secciones. */
function family_catalog(string $family, float $discount): array
{
    $stmt = db()->prepare('SELECT p.code, p.line_name, p.name, p.ean, p.pvp, p.base_price, p.tester, p.ordre, COALESCE(s.qty, 0) AS stock FROM products p LEFT JOIN stock s ON s.code = p.code WHERE p.family = ? AND p.obsolete = 0 ORDER BY p.line_name, CASE WHEN p.ordre > 0 THEN p.ordre ELSE 9999 END, p.name');
    $stmt->execute([$family]);

    // Escanea img/products/ una sola vez para mapear EAN → ruta relativa.
    $photos = [];
    foreach (glob(__DIR__ . '/../img/products/*') ?: [] as $file) {
        $photos[pathinfo($file, PATHINFO_FILENAME)] = 'img/products/' . basename($file);
    }

    $products = [];
    foreach ($stmt->fetchAll() as $p) {
        $base = (float) $p['base_price'];
        $tester = (bool) $p['tester'];
        $ean = $p['ean'] ?? '';
        $products[$p['code']] = [
            'code' => $p['code'],
            'line' => $p['line_name'],
            'name' => $p['name'],
            'ean' => $p['ean'],
            'pvp' => $p['pvp'] !== null ? (float) $p['pvp'] : null,
            'base' => $base,
            'net' => $tester ? (float) $p['pvp'] : round($base * (1 - $discount / 100) + PHP_FLOAT_EPSILON, 2),
            'image' => $ean !== '' ? ($photos[$ean] ?? null) : null,
            'stock' => (int) $p['stock'],
            'tester' => $tester,
            'ordre' => (int) $p['ordre'],
        ];
    }

    $brand = brand_info()[$family] ?? ['logo' => null, 'sections' => []];
    $sections = [];
    $placed = [];
    $lineSection = [];
    // Primero las secciones preparadas para la marca (con sus fotos), luego el resto por subfamilia del ERP.
    foreach ($brand['sections'] as $section) {
        $codes = array_values(array_filter($section['codes'], fn ($c) => isset($products[$c])));
        if ($codes) {
            $sections[] = ['name' => $section['name'], 'images' => $section['images'], 'codes' => $codes];
            foreach ($codes as $c) {
                $placed[$c] = true;
                if ($products[$c]['line'] !== null) {
                    $lineSection[$products[$c]['line']] ??= count($sections) - 1;
                }
            }
        }
    }
    $byLine = [];
    foreach ($products as $code => $p) {
        if (isset($placed[$code])) {
            continue;
        }
        // Los artículos que no están en una sección preparada (p. ej. los testers) van con su subfamilia.
        if ($p['line'] !== null && isset($lineSection[$p['line']])) {
            $sections[$lineSection[$p['line']]]['codes'][] = $code;
        } else {
            $byLine[$p['line'] ?? ($sections ? 'Otras referencias' : 'Referencias')][] = $code;
        }
    }
    // Ordenar secciones por el primer número que aparece en el nombre de la subfamilia (NOMSFAM).
    // Ejemplo: "10 Dark Amber" → 10, "20 Black Collection" → 20. Sin número → al final, alfabético.
    $sectionKey = static function (string $name): array {
        return preg_match('/(\d+)/', $name, $m) ? [(int) $m[1], $name] : [PHP_INT_MAX, $name];
    };
    uksort($byLine, static function ($nameA, $nameB) use ($sectionKey) {
        [$numA, $strA] = $sectionKey($nameA);
        [$numB, $strB] = $sectionKey($nameB);
        return $numA !== $numB ? $numA <=> $numB : strcmp($strA, $strB);
    });
    foreach ($byLine as $name => $codes) {
        $sections[] = ['name' => $name, 'images' => [], 'codes' => $codes];
    }
    // Si algún artículo de la sección tiene ORDRE asignado, ordenar toda la sección por ORDRE.
    // Si ninguno tiene ORDRE, comportamiento original: productos primero y testers al final.
    foreach ($sections as &$section) {
        $hasOrdre = array_filter($section['codes'], fn ($c) => ($products[$c]['ordre'] ?? 0) > 0);
        if ($hasOrdre) {
            usort($section['codes'], function ($a, $b) use ($products) {
                $oa = ($products[$a]['ordre'] ?? 0) > 0 ? $products[$a]['ordre'] : 9999;
                $ob = ($products[$b]['ordre'] ?? 0) > 0 ? $products[$b]['ordre'] : 9999;
                return $oa !== $ob ? $oa <=> $ob : strcmp($products[$a]['name'], $products[$b]['name']);
            });
        } else {
            $section['codes'] = array_merge(
                array_values(array_filter($section['codes'], fn ($c) => !$products[$c]['tester'])),
                array_values(array_filter($section['codes'], fn ($c) => $products[$c]['tester'])),
            );
        }
    }
    unset($section);

    // Subfamilias de NOVEDAD: si el nombre de la subfamilia (TSUBFAM.DESCRIPCIO) contiene
    // "Novedad" / "Novedades" / "Novetat", la sección entera sube al principio y se destaca en un recuadro.
    $isNovelty = static fn (?string $name): bool => $name !== null && preg_match('/nove(dad|tat)/iu', $name) === 1;
    $novelties = [];
    $others = [];
    foreach ($sections as $section) {
        $section['novelty'] = $isNovelty($section['name'])
            || (bool) array_filter($section['codes'], fn ($c) => $isNovelty($products[$c]['line']));
        if ($section['novelty']) {
            $novelties[] = $section;
        } else {
            $others[] = $section;
        }
    }
    $sections = array_merge($novelties, $others);

    return ['logo' => $brand['logo'], 'products' => $products, 'sections' => $sections];
}
