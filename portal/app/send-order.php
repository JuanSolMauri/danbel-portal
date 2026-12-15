<?php
// Endpoint AJAX: recibe el pedido, genera un Excel y lo envía por correo.
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/xlsx.php';

header('Content-Type: application/json; charset=utf-8');

$user = current_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['error' => 'not_authenticated']);
    exit;
}

$body = json_decode((string) file_get_contents('php://input'), true) ?? [];

if (!hash_equals(csrf_token(), (string) ($body['csrf'] ?? ''))) {
    http_response_code(400);
    echo json_encode(['error' => 'csrf']);
    exit;
}

$rawItems = (array) ($body['items'] ?? []);
$notes    = trim((string) ($body['notes'] ?? ''));

$items = [];
foreach ($rawItems as $code => $qty) {
    $q = max(0, (int) $qty);
    if ($q > 0) {
        $items[(string) $code] = $q;
    }
}

if (!$items) {
    echo json_encode(['error' => 'empty']);
    exit;
}

$access    = resolve_access($user);
$customer  = $access['customer'];
$discounts = $customer !== null ? customer_discounts($customer) : [];
$record    = $customer !== null ? customer_record($customer) : null;
$dto1      = (float) ($record['dto1'] ?? 0);
$dto2      = (float) ($record['dto2'] ?? 0);

$codes = array_keys($items);
$ph    = implode(',', array_fill(0, count($codes), '?'));
$stmt  = db()->prepare(
    "SELECT p.code, p.name, p.ean, p.pvp, p.base_price, p.tester, p.family, p.obsolete, f.name AS family_name,
            COALESCE(s.qty, 0) AS stock
     FROM products p JOIN families f ON f.code = p.family
     LEFT JOIN stock s ON s.code = p.code
     WHERE p.code IN ($ph)"
);
$stmt->execute($codes);

$round = fn(float $v) => round($v * 100) / 100;

$lines = [];
foreach ($stmt->fetchAll() as $p) {
    $family   = $p['family'];
    $discount = isset($discounts[$family]) ? (float) $discounts[$family] : 0.0;
    $base     = (float) $p['base_price'];
    $tester   = (bool) $p['tester'];
    $outlet   = (bool) $p['obsolete'];
    $net      = $tester ? (float) $p['pvp'] : ($outlet ? $round($base * 0.60 + PHP_FLOAT_EPSILON) : $round($base * (1 - $discount / 100) + PHP_FLOAT_EPSILON));
    $qty      = $items[$p['code']];
    $stock    = (int) $p['stock'];
    $lines[]  = [
        'family_name' => $p['family_name'],
        'code'        => $p['code'],
        'ean'         => $p['ean'] ?? '',
        'name'        => $p['name'],
        'type'        => $tester ? 'T' : 'P',
        'tariff'      => $tester ? (float) $p['pvp'] : $base,
        'discount'    => $tester ? 0.0 : ($outlet ? 40.0 : $discount),
        'net'         => $net,
        'qty'         => $qty,
        'total'       => $round($net * $qty),
        'stock'       => $stock,
        'served'      => min($qty, max(0, $stock)),
    ];
}

usort($lines, fn($a, $b) => strcmp($a['family_name'], $b['family_name']) ?: strcmp($a['name'], $b['name']));

$products_sum = $round(array_sum(array_map(fn($l) => $l['type'] === 'P' ? $l['total'] : 0, $lines)));
$testers_sum  = $round(array_sum(array_map(fn($l) => $l['type'] === 'T' ? $l['total'] : 0, $lines)));
$free         = $round(min($testers_sum, $products_sum * 0.1));
$subtotal     = $round($products_sum + $testers_sum - $free);
$d1           = $round($subtotal * $dto1 / 100);
$d2           = $round(($subtotal - $d1) * $dto2 / 100);
$total        = $round($subtotal - $d1 - $d2);

// Nivel de servicio: unidades que se pueden servir con el stock actual (almacén 1).
$units_ordered = array_sum(array_column($lines, 'qty'));
$units_served  = array_sum(array_column($lines, 'served'));
$lines_full    = count(array_filter($lines, fn($l) => $l['served'] >= $l['qty']));
$service_pct   = $units_ordered > 0 ? round($units_served * 100 / $units_ordered, 1) : 0.0;
$service       = compact('units_ordered', 'units_served', 'lines_full', 'service_pct') + ['lines' => count($lines)];

$sums = compact('products_sum', 'testers_sum', 'free', 'subtotal', 'd1', 'd2', 'dto1', 'dto2', 'total');

// Destinatarios: dirección de pedidos (config.php), comercial del cliente y copias fijas (Administración).
$recipients = parse_emails((string) config('order_email', ''));
$repEmail   = '';
if ($record !== null && ($record['sales_rep_code'] ?? '') !== '') {
    $stmt = db()->prepare('SELECT email FROM sales_reps WHERE code = ?');
    $stmt->execute([$record['sales_rep_code']]);
    $repEmail = (string) ($stmt->fetchColumn() ?: '');
}
$recipients = array_values(array_unique(array_merge($recipients, parse_emails($repEmail), parse_emails(setting('order_notify')))));
if (!$recipients) {
    echo json_encode(['error' => 'mail_failed']);
    exit;
}
$to = implode(', ', $recipients);

$name  = $record !== null ? (string) ($record['trade_name'] ?: $record['fiscal_name'] ?: '') : '';
$label = 'Cliente ' . ($customer ?? 'Admin') . ($name !== '' ? " · {$name}" : '');
$repLine = $record !== null && ($record['sales_rep'] ?? '') !== '' ? "Comercial: {$record['sales_rep']}" : '';
$date  = date('Y-m-d');

if (xlsx_available()) {
    $attachData = order_xlsx($lines, $sums, $notes, $label, $service, $repLine);
    $attachMime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    $fname      = 'pedido-' . ($customer ?? 'admin') . '-' . $date . '.xlsx';
} else {
    $attachData = order_csv($lines, $sums, $notes, $label, $service);
    $attachMime = 'text/csv; charset=UTF-8';
    $fname      = 'pedido-' . ($customer ?? 'admin') . '-' . $date . '.csv';
}

$subject  = '=?UTF-8?B?' . base64_encode("Pedido Danbel · {$label}") . '?=';
$boundary = 'DBL' . md5(uniqid('', true));
$custEmail = parse_emails((string) ($record['email'] ?? ''));
$headers  = implode("\r\n", array_filter([
    'From: Portal Danbel <noreply@danbelgroup.com>',
    $custEmail ? 'Reply-To: ' . $custEmail[0] : '',
    'MIME-Version: 1.0',
    'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
]));

$message = "--{$boundary}\r\n"
    . "Content-Type: text/plain; charset=UTF-8\r\n"
    . "Content-Transfer-Encoding: 8bit\r\n\r\n"
    . order_text($lines, $sums, $notes, $label, $service, $repLine)
    . "\r\n\r\n--{$boundary}\r\n"
    . "Content-Type: {$attachMime}; name=\"{$fname}\"\r\n"
    . "Content-Transfer-Encoding: base64\r\n"
    . "Content-Disposition: attachment; filename=\"{$fname}\"\r\n\r\n"
    . chunk_split(base64_encode($attachData))
    . "\r\n--{$boundary}--";

$ok = @mail($to, $subject, $message, $headers);
echo json_encode($ok ? ['ok' => true] : ['error' => 'mail_failed']);

// ---- helpers ----

function order_text(array $lines, array $sums, string $notes, string $label, array $service, string $repLine): string
{
    $fmt = fn(float $v) => number_format($v, 2, ',', '.') . ' €';
    $out = "PEDIDO DANBEL · {$label}\n" . ($repLine !== '' ? "{$repLine}\n" : '') . str_repeat('-', 60) . "\n";
    $out .= service_summary($service) . "\n" . str_repeat('-', 60) . "\n";
    $curFamily = null;
    foreach ($lines as $l) {
        if ($l['family_name'] !== $curFamily) {
            $curFamily = $l['family_name'];
            $out .= "\n{$curFamily}\n";
        }
        $suffix = $l['type'] === 'T' ? ' [T]' : '';
        $out .= sprintf("  %-16s %-36s %3d ud × %s = %s · stock %d%s\n",
            $l['code'] . $suffix,
            mb_substr($l['name'], 0, 36),
            $l['qty'],
            $fmt($l['net']),
            $fmt($l['total']),
            $l['stock'],
            $l['served'] < $l['qty'] ? ' · FALTAN ' . ($l['qty'] - $l['served']) : ''
        );
    }
    $out .= "\n" . str_repeat('-', 60) . "\n";
    $out .= "Productos:          " . $fmt($sums['products_sum']) . "\n";
    $out .= "Testers:            " . $fmt($sums['testers_sum']) . "\n";
    if ($sums['free'] > 0) {
        $out .= "Rappel gratuito:   -" . $fmt($sums['free']) . "\n";
    }
    if ($sums['dto1'] > 0) {
        $out .= "Dto. {$sums['dto1']}%:          -" . $fmt($sums['d1']) . "\n";
    }
    if ($sums['dto2'] > 0) {
        $out .= "Dto. {$sums['dto2']}%:          -" . $fmt($sums['d2']) . "\n";
    }
    $out .= "TOTAL (sin IVA):    " . $fmt($sums['total']) . "\n";
    if ($notes !== '') {
        $out .= "\nObservaciones: {$notes}\n";
    }
    $out .= "\nIVA y transporte según condiciones comerciales acordadas.";
    return $out;
}

function service_summary(array $s): string
{
    $pct = number_format($s['service_pct'], 1, ',', '.');
    return "NIVEL DE SERVICIO (stock actual): {$pct}% · {$s['units_served']} de {$s['units_ordered']} unidades disponibles · "
        . "{$s['lines_full']} de {$s['lines']} líneas completas";
}

/**
 * Pedido en Excel (.xlsx). Columnas en el mismo orden que el CSV que usa Danbel:
 * Código · EAN · Descripción · Tarifa · Dto · Precio neto · Uds. · Total · Stock · Servibles · Faltan · Tipo · Marca
 */
function order_xlsx(array $lines, array $sums, string $notes, string $label, array $service, string $repLine): string
{
    $H = fn(string $t) => ['v' => $t, 's' => 2];
    $E = fn(float $v) => ['v' => $v, 's' => 3];

    $rows   = [];
    $rows[] = [['v' => "PEDIDO DANBEL · {$label}", 's' => 6]];
    $rows[] = [$repLine !== '' ? $repLine . ' · Fecha: ' . date('d/m/Y') : 'Fecha: ' . date('d/m/Y')];
    $rows[] = [['v' => service_summary($service), 's' => 1]];
    $rows[] = [];
    $header = ['Código', 'EAN', 'Descripción', 'Tarifa', 'Dto', 'Precio neto', 'Uds.', 'Total', 'Stock', 'Servibles', 'Faltan', 'Tipo', 'Marca'];
    $rows[] = array_map($H, $header);
    $headerRow = count($rows);

    foreach ($lines as $l) {
        $rows[] = [
            (string) $l['code'],
            (string) $l['ean'],
            (string) $l['name'],
            $E((float) $l['tariff']),
            ['v' => (float) $l['discount'], 's' => 4],
            $E((float) $l['net']),
            (int) $l['qty'],
            $E((float) $l['total']),
            (int) $l['stock'],
            (int) $l['served'],
            (int) ($l['qty'] - $l['served']),
            $l['type'] === 'T' ? 'Tester' : 'Producto',
            (string) $l['family_name'],
        ];
    }
    $lastLine = count($rows);

    $rows[] = [];
    $totals = [['Productos', $sums['products_sum']], ['Testers', $sums['testers_sum']]];
    if ($sums['free'] > 0) $totals[] = ['Rappel gratuito testers', -$sums['free']];
    if ($sums['dto1'] > 0) $totals[] = ["Dto. {$sums['dto1']}%", -$sums['d1']];
    if ($sums['dto2'] > 0) $totals[] = ["Dto. {$sums['dto2']}%", -$sums['d2']];
    foreach ($totals as [$tLabel, $tVal]) {
        $rows[] = ['', '', '', '', '', '', ['v' => $tLabel, 's' => 7], $E((float) $tVal)];
    }
    $rows[] = ['', '', '', '', '', '', ['v' => 'TOTAL (sin IVA)', 's' => 7], ['v' => (float) $sums['total'], 's' => 5]];

    if ($notes !== '') {
        $rows[] = [];
        $rows[] = [['v' => 'Observaciones', 's' => 1], $notes];
    }
    $rows[] = [];
    $rows[] = ['IVA y transporte según condiciones comerciales acordadas.'];

    $widths = [16, 15, 46, 11, 7, 12, 7, 12, 8, 10, 8, 10, 22];
    return xlsx_build($rows, $widths, [
        'sheet'      => 'Pedido',
        'freeze_row' => $headerRow,
        'autofilter' => 'A' . $headerRow . ':M' . max($headerRow, $lastLine),
    ]);
}

function order_csv(array $lines, array $sums, string $notes, string $label, array $service): string
{
    $row = fn(array $f): string => implode(';', array_map(
        fn($v) => '"' . str_replace('"', '""', (string) $v) . '"', $f
    )) . "\r\n";
    $fmt = fn(float $v): string => number_format($v, 2, ',', '.');

    $out = "\xEF\xBB\xBF" // UTF-8 BOM para Excel
        . $row(["PEDIDO DANBEL · {$label}"])
        . $row([service_summary($service)])
        . $row([])
        . $row(['Marca', 'Código', 'EAN', 'Descripción', 'Tipo', 'Precio neto', 'Uds.', 'Total', 'Stock', 'Servibles', 'Faltan']);

    foreach ($lines as $l) {
        $out .= $row([
            $l['family_name'], $l['code'], $l['ean'], $l['name'],
            $l['type'] === 'T' ? 'Tester' : 'Producto',
            $fmt($l['net']), $l['qty'], $fmt($l['total']),
            $l['stock'], $l['served'], $l['qty'] - $l['served'],
        ]);
    }

    $out .= $row([]);
    $totals = [['Productos', $fmt($sums['products_sum'])], ['Testers', $fmt($sums['testers_sum'])]];
    if ($sums['free'] > 0)  $totals[] = ['Rappel gratuito testers', '-' . $fmt($sums['free'])];
    if ($sums['dto1'] > 0)  $totals[] = ["Dto. {$sums['dto1']}%", '-' . $fmt($sums['d1'])];
    if ($sums['dto2'] > 0)  $totals[] = ["Dto. {$sums['dto2']}%", '-' . $fmt($sums['d2'])];
    $totals[] = ['TOTAL (sin IVA)', $fmt($sums['total'])];
    foreach ($totals as [$tLabel, $tVal]) {
        $out .= $row(['', '', '', '', '', '', $tLabel, $tVal]);
    }

    if ($notes !== '') {
        $out .= $row([]) . $row(['Observaciones', $notes]);
    }
    return $out;
}
