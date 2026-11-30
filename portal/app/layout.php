<?php
declare(strict_types=1);

require_once __DIR__ . '/catalog.php';

function page_start(string $title): void
{
    ?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?></title>
<link rel="icon" href="img/favicon.svg">
<link rel="stylesheet" href="assets/portal.css?v=6">
</head>
<body>
<?php
}

function page_end(): void
{
    echo "</body>\n</html>\n";
}

/** Cabecera del portal. $query conserva ?cliente= cuando el administrador ve un cliente. */
function site_header(string $active, array $access, array $user): void
{
    $query = $access['preview'] ? '?cliente=' . urlencode($access['preview']) : '';
    $account = $access['admin']
        ? ($access['preview'] ? 'Administrador · viendo cliente ' . $access['preview'] : 'Administrador')
        : 'Cliente ' . ($access['customer'] ?? '');
    ?>
<header class="header">
  <div class="logo">DANBEL<span>DISTRIBUCIONES EXCLUSIVAS</span></div>
  <nav class="nav">
    <a class="<?= $active === 'catalogo' ? 'active' : '' ?>" href="index.php<?= e($query) ?>">Catálogo</a>
    <a class="<?= $active === 'tarifa' ? 'active' : '' ?>" href="tarifa.php<?= e($query) ?>">Mi tarifa</a>
    <a class="<?= $active === 'facturas' ? 'active' : '' ?>" href="facturas.php<?= e($query) ?>"><?= $access['admin'] && !$access['preview'] ? 'Facturas' : 'Mis facturas' ?></a>
    <?php if ($access['admin']): ?><a class="<?= $active === 'admin' ? 'active' : '' ?>" href="admin.php">Administración</a><?php endif ?>
  </nav>
  <div class="header-right">
    <span class="sample-tag">Catálogo privado</span>
    <span class="account"><?= e($account) ?></span>
    <?php if ($access['customer'] !== null): ?><button type="button" class="btn btn-outline btn-sm" data-open="customer-data">Datos Cliente</button><?php endif ?>
    <button type="button" class="btn btn-outline btn-sm" id="excel-download" hidden title="Descargar en Excel lo que se ve en esta página">Descargar Excel</button>
    <a class="btn btn-outline btn-sm" href="cambiar-clave.php">Contraseña</a>
    <form action="logout.php" method="post"><?= csrf_field() ?><button type="submit" class="btn btn-outline btn-sm">Salir</button></form>
  </div>
</header>
<script src="assets/excel.js?v=1" defer></script>
<?php
    if ($access['customer'] !== null) {
        customer_data_dialog($access['customer']);
    }
}

/** Ventana "Datos Cliente": ficha del cliente (TCLIENT del ERP) y sus descuentos por familia. */
function customer_data_dialog(string $customer): void
{
    $c = customer_record($customer);
    $stmt = db()->prepare('SELECT COALESCE(f.name, d.family) AS name, d.dto FROM discounts d JOIN families f ON f.code = d.family WHERE d.customer_code = ? AND d.dto > 0 ORDER BY f.name');
    $stmt->execute([(int) $customer]);
    $families = $stmt->fetchAll();
    $value = fn ($v) => $v === null || $v === '' ? '<span class="muted">—</span>' : e((string) $v);
    $city = $c ? trim(($c['postcode'] ?? '') . ' ' . ($c['city'] ?? '')) : '';
    $facts = [
        'Código de cliente' => $customer,
        'Nombre fiscal' => $c['fiscal_name'] ?? null,
        'Nombre comercial' => $c['trade_name'] ?? null,
        'Dirección' => $c['address'] ?? null,
        'Población' => $city,
        'Provincia' => $c['province'] ?? null,
        'NIF' => $c['nif'] ?? null,
        'Teléfono' => $c['phone'] ?? null,
        'Email' => $c['email'] ?? null,
        'Cuenta' => $c['account'] ?? null,
        'IVA' => isset($c['vat']) ? percent((float) $c['vat']) : null,
        'Recargo de equivalencia' => isset($c['req']) ? percent((float) $c['req']) : null,
        'Comercial' => $c['sales_rep'] ?? null,
        'Descuento 1' => $c ? percent((float) $c['dto1']) : null,
        'Descuento 2' => $c ? percent((float) $c['dto2']) : null,
    ];
    ?>
<div class="modal" id="customer-data" hidden role="dialog" aria-modal="true" aria-labelledby="customer-data-title">
  <div class="modal-box">
    <button type="button" class="modal-close" data-close aria-label="Cerrar">×</button>
    <p class="eyebrow">DATOS CLIENTE</p>
    <h2 id="customer-data-title"><?= e($c['trade_name'] ?? $c['fiscal_name'] ?? 'Cliente ' . $customer) ?></h2>
    <?php if (!$c): ?><p class="muted">No hay ficha de este cliente en los datos cargados del ERP.</p><?php endif ?>
    <dl class="customer-facts">
      <?php foreach ($facts as $label => $v): ?><div><dt><?= e($label) ?></dt><dd><?= $value($v) ?></dd></div><?php endforeach ?>
    </dl>
    <h3>Familias con descuento (<?= count($families) ?>)</h3>
    <ul class="customer-families">
      <?php foreach ($families as $f): ?><li><span><?= e($f['name']) ?></span><strong><?= e(percent((float) $f['dto'])) ?></strong></li><?php endforeach ?>
    </ul>
  </div>
</div>
<script>
(function () {
  var modal = document.getElementById("customer-data");
  var opener = document.querySelector('[data-open="customer-data"]');
  var close = function () { modal.hidden = true; opener.focus(); };
  opener.addEventListener("click", function () { modal.hidden = false; modal.querySelector("[data-close]").focus(); });
  modal.addEventListener("click", function (ev) { if (ev.target === modal || ev.target.closest("[data-close]")) close(); });
  document.addEventListener("keydown", function (ev) { if (ev.key === "Escape" && !modal.hidden) close(); });
})();
</script>
<?php
}
