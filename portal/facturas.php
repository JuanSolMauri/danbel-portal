<?php
// Historial de facturas del cliente. El administrador puede ver las de cualquiera con ?cliente=CODIGO.
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/layout.php';
require __DIR__ . '/app/invoices.php';

$user = require_user();
$access = resolve_access($user);
$customer = $access['customer'];
$years = ($customer !== null || $access['admin']) ? invoice_years($customer) : [];
$year = isset($_GET['anio']) && preg_match('/^\d{4}$/', (string) $_GET['anio']) ? (int) $_GET['anio'] : ($years[0] ?? null);
if ($year !== null && !in_array($year, $years, true)) {
    $year = $years[0] ?? null;
}
// Sin cliente, el administrador ve las últimas facturas de todos los clientes.
$invoices = ($customer !== null || $access['admin']) && $years ? customer_invoices($customer, $customer !== null ? $year : null, $customer !== null ? 1000 : 100) : [];
$query = fn (array $extra = []) => '?' . http_build_query(array_filter(['cliente' => $access['preview']] + $extra, fn ($v) => $v !== null));
$sum = fn (string $k) => array_sum(array_map(fn ($i) => (float) $i[$k], $invoices));

page_start('Mis facturas · Danbel');
site_header('facturas', $access, $user);
?>
<main class="main customer-page">
  <div class="breadcrumb"><a href="index.php<?= e($access['preview'] ? $query() : '') ?>">Catálogo</a><span>/</span>Facturas</div>
  <div class="intro">
    <div><p class="eyebrow">PORTAL PROFESIONAL · DANBEL</p>
      <h1><?= $customer !== null ? ($access['admin'] ? 'Facturas del cliente ' . e($customer) : 'Mis facturas') : 'Facturas de clientes' ?></h1>
      <p>Facturas emitidas en los últimos años por las empresas del grupo. Pulsa una factura para ver sus líneas.</p></div>
  </div>
  <?php if ($access['admin']): ?>
  <form action="facturas.php" method="get" class="customer-picker">
    <label for="customer-code">Consultar cliente</label>
    <div><input class="input" id="customer-code" name="cliente" placeholder="Código de cliente" value="<?= e($access['preview'] ?? '') ?>" required pattern="[0-9]{1,6}" inputmode="numeric"><button type="submit" class="btn">Ver facturas</button></div>
  </form>
  <?php endif ?>
  <?php if ($customer === null && !$access['admin']): ?>
  <div class="empty">Tu cuenta no está asociada a un código de cliente. Contacta con Danbel.</div>
  <?php elseif (!$invoices): ?>
  <div class="empty"><?= $customer !== null ? 'No hay facturas de este cliente en el periodo disponible.' : 'Todavía no se han cargado facturas.' ?></div>
  <?php else: ?>
  <section class="customer-panel customer-tariff invoices">
    <div class="invoices-head">
      <h2><?= $customer !== null ? 'Facturas de ' . e((string) $year) : 'Últimas ' . count($invoices) . ' facturas' ?></h2>
      <?php if ($customer !== null && count($years) > 1): ?>
      <nav class="year-tabs"><?php foreach ($years as $y): ?><a class="<?= $y === $year ? 'active' : '' ?>" href="facturas.php<?= e($query(['anio' => $y])) ?>"><?= $y ?></a><?php endforeach ?></nav>
      <?php endif ?>
    </div>
    <div class="customer-tariff-table"><table>
      <thead><tr><th>Fecha</th><th>Factura</th><th>Empresa</th><?php if ($customer === null): ?><th>Cliente</th><?php endif ?><th class="num">Base imponible</th><th class="num">IVA + Rec.</th><th class="num">Total</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($invoices as $inv): $href = invoice_href($inv, $customer === null ? null : $access['preview']); ?>
        <tr>
          <td><?= e(date_es($inv['date'])) ?></td>
          <td><a href="<?= e($href) ?>"><?= e(invoice_label($inv)) ?></a></td>
          <td><?= e($inv['company']) ?></td>
          <?php if ($customer === null): ?><td><a href="facturas.php?cliente=<?= (int) $inv['customer_code'] ?>"><?= (int) $inv['customer_code'] ?></a> <?= e($inv['name']) ?></td><?php endif ?>
          <td class="num"><?= e(euro((float) $inv['base'])) ?></td>
          <td class="num"><?= e(euro((float) $inv['vat'] + (float) $inv['req'])) ?></td>
          <td class="num"><strong><?= e(euro((float) $inv['total'])) ?></strong></td>
          <td><a class="btn btn-outline btn-sm" href="<?= e($href) ?>">Ver</a></td>
        </tr>
      <?php endforeach ?>
      </tbody>
      <?php if ($customer !== null): ?>
      <tfoot><tr><th colspan="3">Total <?= e((string) $year) ?> (<?= count($invoices) ?> facturas)</th><th class="num"><?= e(euro($sum('base'))) ?></th><th class="num"><?= e(euro($sum('vat') + $sum('req'))) ?></th><th class="num"><?= e(euro($sum('total'))) ?></th><th></th></tr></tfoot>
      <?php endif ?>
    </table></div>
  </section>
  <?php endif ?>
</main>
<?php
page_end();
