<?php
// Importación automática de los DBF del ERP.
// Llámalo desde la tarea programada de Arsys:
//   https://danbelgroup.com/clientes/cron_import.php?token=TU_INSTALL_TOKEN
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/import.php';
require __DIR__ . '/app/invoices.php';

// Protección: solo accesible con el install_token de config.php.
$token = (string) ($_REQUEST['token'] ?? '');
if ($token === '' || !hash_equals((string) config('install_token', ''), $token)) {
    http_response_code(403);
    exit('Token requerido.');
}

@set_time_limit(600);
header('Content-Type: text/plain; charset=utf-8');

$dataDir = __DIR__ . '/datos';
if (!is_dir($dataDir)) {
    echo 'ERROR: la carpeta /datos no existe en el servidor.' . "\n";
    exit;
}

// Descarga automática desde el ERP (si erp_ftp está configurado en config.php).
if (config('erp_ftp')) {
    require_once __DIR__ . '/app/ftp.php';
    try {
        $downloaded = download_erp_dbfs($dataDir);
        if ($downloaded) {
            echo 'DBF descargados del ERP: ' . implode(', ', $downloaded) . "\n";
        }
    } catch (Throwable $e) {
        echo 'ERROR descargando DBF del ERP: ' . $e->getMessage() . "\n";
        exit;
    }
}

$tables = find_erp_tables($dataDir);
$missing = array_diff_key(ERP_TABLES, $tables);
if ($missing) {
    echo 'ERROR: faltan los ficheros: ' . implode(', ', array_map('strtoupper', $missing)) . "\n";
    echo 'Revisa que están en /html/clientes/datos/' . "\n";
    exit;
}

try {
    $r = import_erp(db(), $tables, __DIR__ . '/img/products');
    $ts = date('Y-m-d H:i:s');
    $stockMsg = ($r['stock'] ?? 0) > 0 ? ", {$r['stock']} referencias con stock" : '';
    echo "OK [$ts] {$r['families']} familias, {$r['products']} artículos, {$r['customers']} clientes con descuento{$stockMsg}.\n";
} catch (Throwable $e) {
    echo 'ERROR: ' . $e->getMessage() . "\n";
}

// Facturas (FACTURAS_WEB.csv.gz y LINFAC_WEB.csv.gz): solo se reimportan si los ficheros han cambiado.
try {
    $msg = import_invoices_if_changed(db(), $dataDir, isset($_REQUEST['facturas']));
    if ($msg !== null) {
        echo 'OK [' . date('Y-m-d H:i:s') . "] $msg\n";
    }
} catch (Throwable $e) {
    echo 'ERROR facturas: ' . $e->getMessage() . "\n";
}
