<?php
// Historial de facturas: importación de los CSV que genera export_facturas.py en el servidor del ERP
// y consultas para las páginas facturas.php y factura.php.
declare(strict_types=1);

const INVOICE_FILES = ['heads' => 'FACTURAS_WEB.CSV.GZ', 'lines' => 'LINFAC_WEB.CSV.GZ'];

function ensure_invoice_tables(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS invoices (
        company VARCHAR(20) NOT NULL,
        serie VARCHAR(2) NOT NULL,
        year SMALLINT NOT NULL,
        number INT NOT NULL,
        date DATE NOT NULL,
        customer_code INT NOT NULL,
        name VARCHAR(150) NULL,
        base DECIMAL(12,2) NOT NULL DEFAULT 0,
        vat_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
        vat DECIMAL(12,2) NOT NULL DEFAULT 0,
        req_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
        req DECIMAL(12,2) NOT NULL DEFAULT 0,
        total DECIMAL(12,2) NOT NULL DEFAULT 0,
        payment VARCHAR(60) NULL,
        PRIMARY KEY (company, serie, year, number),
        KEY idx_invoices_customer (customer_code, date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $db->exec('CREATE TABLE IF NOT EXISTS invoice_lines (
        company VARCHAR(20) NOT NULL,
        serie VARCHAR(2) NOT NULL,
        year SMALLINT NOT NULL,
        number INT NOT NULL,
        line INT NOT NULL,
        code VARCHAR(20) NULL,
        description VARCHAR(150) NULL,
        qty DECIMAL(12,2) NOT NULL DEFAULT 0,
        price DECIMAL(14,3) NOT NULL DEFAULT 0,
        dto DECIMAL(6,2) NOT NULL DEFAULT 0,
        dto2 DECIMAL(6,2) NOT NULL DEFAULT 0,
        dto3 DECIMAL(6,2) NOT NULL DEFAULT 0,
        amount DECIMAL(14,3) NOT NULL DEFAULT 0,
        KEY idx_lines_invoice (company, serie, year, number, line)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}

/** Rutas de FACTURAS_WEB.csv.gz y LINFAC_WEB.csv.gz en la carpeta (sin distinguir mayúsculas). */
function find_invoice_files(string $dir): array
{
    $found = [];
    foreach (scandir($dir) ?: [] as $entry) {
        foreach (INVOICE_FILES as $key => $name) {
            if (strtoupper($entry) === $name) {
                $found[$key] = $dir . '/' . $entry;
            }
        }
    }
    return count($found) === 2 ? $found : [];
}

/** Lee un CSV (;) comprimido con gzip, con cabecera. Devuelve un generador de filas asociativas. */
function read_csv_gz(string $path): Generator
{
    $fh = gzopen($path, 'rb');
    if ($fh === false) {
        throw new RuntimeException('No se puede abrir ' . basename($path));
    }
    try {
        $header = fgetcsv($fh, 0, ';', '"', '');
        if (!$header) {
            return;
        }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        while (($row = fgetcsv($fh, 0, ';', '"', '')) !== false) {
            if ($row === [null] || count($row) !== count($header)) {
                continue;
            }
            yield array_combine($header, $row);
        }
    } finally {
        gzclose($fh);
    }
}

/**
 * Sustituye todas las facturas por las de los ficheros. En una transacción: si algo falla,
 * el portal sigue mostrando las anteriores.
 *
 * @return array{invoices:int,lines:int}
 */
function import_invoices(PDO $db, string $headsPath, string $linesPath): array
{
    @set_time_limit(600);
    ensure_invoice_tables($db);
    $cut = fn ($v, int $n) => ($v = trim((string) $v)) === '' ? null : mb_substr($v, 0, $n);

    $heads = [];
    foreach (read_csv_gz($headsPath) as $r) {
        $heads[] = [
            $cut($r['empresa'], 20), $cut($r['serie'], 2) ?? '', (int) $r['ejercicio'], (int) $r['numero'], $r['fecha'],
            (int) $r['cliente'], $cut($r['razon'], 150), (float) $r['base'], (float) $r['iva_pct'], (float) $r['iva'],
            (float) $r['rec_pct'], (float) $r['rec'], (float) $r['total'], $cut($r['forma_pago'], 60),
        ];
    }

    $db->beginTransaction();
    try {
        $db->exec('DELETE FROM invoices');
        $db->exec('DELETE FROM invoice_lines');
        insert_rows($db, 'invoices', ['company', 'serie', 'year', 'number', 'date', 'customer_code', 'name', 'base', 'vat_pct', 'vat', 'req_pct', 'req', 'total', 'payment'], $heads);
        $lines = 0;
        $batch = [];
        foreach (read_csv_gz($linesPath) as $r) {
            $batch[] = [
                $cut($r['empresa'], 20), $cut($r['serie'], 2) ?? '', (int) $r['ejercicio'], (int) $r['numero'], (int) $r['linea'],
                $cut($r['articulo'], 20), $cut($r['descripcion'], 150), (float) $r['cantidad'], (float) $r['precio'],
                (float) $r['dto'], (float) $r['dto2'], (float) $r['dto3'], (float) $r['importe'],
            ];
            if (count($batch) >= 2000) {
                insert_rows($db, 'invoice_lines', ['company', 'serie', 'year', 'number', 'line', 'code', 'description', 'qty', 'price', 'dto', 'dto2', 'dto3', 'amount'], $batch);
                $lines += count($batch);
                $batch = [];
            }
        }
        if ($batch) {
            insert_rows($db, 'invoice_lines', ['company', 'serie', 'year', 'number', 'line', 'code', 'description', 'qty', 'price', 'dto', 'dto2', 'dto3', 'amount'], $batch);
            $lines += count($batch);
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    return ['invoices' => count($heads), 'lines' => $lines];
}

/**
 * Importa las facturas de la carpeta /datos si los ficheros han cambiado desde la última importación.
 * Devuelve el mensaje para el registro, o null si no hay ficheros o no han cambiado.
 */
function import_invoices_if_changed(PDO $db, string $dataDir, bool $force = false): ?string
{
    $files = find_invoice_files($dataDir);
    if (!$files) {
        return null;
    }
    $stamp = $dataDir . '/.facturas_importadas';
    $signature = filemtime($files['heads']) . '|' . filesize($files['heads']) . '|' . filemtime($files['lines']) . '|' . filesize($files['lines']);
    if (!$force && is_file($stamp) && trim((string) file_get_contents($stamp)) === $signature) {
        return null;
    }
    $r = import_invoices($db, $files['heads'], $files['lines']);
    @file_put_contents($stamp, $signature);
    return "Facturas: {$r['invoices']} facturas, {$r['lines']} líneas.";
}

/** Facturas de un cliente (o de todos si $customer es null), más recientes primero. */
function customer_invoices(?string $customer, ?int $year, int $limit = 500): array
{
    ensure_invoice_tables(db());
    $where = [];
    $args = [];
    if ($customer !== null) {
        $where[] = 'customer_code = ?';
        $args[] = (int) $customer;
    }
    if ($year !== null) {
        $where[] = 'date >= ? AND date < ?';
        $args[] = "$year-01-01";
        $args[] = ($year + 1) . '-01-01';
    }
    $sql = 'SELECT company, serie, year, number, date, customer_code, name, base, vat, req, total FROM invoices'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY date DESC, company, serie, number DESC LIMIT ' . $limit;
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll();
}

/** Años con facturas para el cliente (o para todos). */
function invoice_years(?string $customer): array
{
    ensure_invoice_tables(db());
    $stmt = db()->prepare('SELECT DISTINCT YEAR(date) AS y FROM invoices' . ($customer !== null ? ' WHERE customer_code = ?' : '') . ' ORDER BY y DESC');
    $stmt->execute($customer !== null ? [(int) $customer] : []);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Una factura con sus líneas. Un cliente solo puede abrir las suyas ($customer obligatorio si no es admin). */
function find_invoice(string $company, string $serie, int $year, int $number, ?string $customer): ?array
{
    ensure_invoice_tables(db());
    $sql = 'SELECT * FROM invoices WHERE company = ? AND serie = ? AND year = ? AND number = ?';
    $args = [$company, $serie, $year, $number];
    if ($customer !== null) {
        $sql .= ' AND customer_code = ?';
        $args[] = (int) $customer;
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $invoice = $stmt->fetch();
    if (!$invoice) {
        return null;
    }
    $stmt = db()->prepare('SELECT line, code, description, qty, price, dto, dto2, dto3, amount FROM invoice_lines
        WHERE company = ? AND serie = ? AND year = ? AND number = ? ORDER BY line');
    $stmt->execute([$company, $serie, $year, $number]);
    $invoice['lines'] = $stmt->fetchAll();
    return $invoice;
}

/** Número de factura tal como se muestra: serie + número. */
function invoice_label(array $inv): string
{
    return trim($inv['serie'] . ' ' . $inv['number']);
}

function invoice_href(array $inv, ?string $preview): string
{
    $q = ['e' => $inv['company'], 's' => $inv['serie'], 'y' => $inv['year'], 'n' => $inv['number']];
    if ($preview !== null) {
        $q['cliente'] = $preview;
    }
    return 'factura.php?' . http_build_query($q);
}

function date_es(string $date): string
{
    $t = strtotime($date);
    return $t ? date('d/m/Y', $t) : $date;
}
