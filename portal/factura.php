<?php
// Detalle de una factura con sus líneas. Un cliente solo puede abrir sus propias facturas.
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/layout.php';
require __DIR__ . '/app/invoices.php';

$user = require_user();
$access = resolve_access($user);
$company = (string) ($_GET['e'] ?? '');
$serie = (string) ($_GET['s'] ?? '');
$year = (int) ($_GET['y'] ?? 0);
$number = (int) ($_GET['n'] ?? 0);
// El administrador puede abrir cualquier factura; el cliente, solo las de su código.
$owner = $access['admin'] ? null : $access['customer'];
$inv = (!$access['admin'] && $owner === null) ? null : find_invoice($company, $serie, $year, $number, $owner);
$back = 'facturas.php' . ($access['preview'] ? '?cliente=' . urlencode($access['preview']) : '');

page_start(($inv ? 'Factura ' . invoice_label($inv) : 'Factura') . ' · Danbel');
site_header('facturas', $access, $user);
?>
<main class="main customer-page">
  <div class="breadcrumb"><a href="<?= e($back) ?>">Facturas</a><span>/</span><?= $inv ? e(invoice_label($inv)) : 'No encontrada' ?></div>
  <?php if (!$inv): ?>
  <div class="empty">No se ha encontrado esta factura. <a href="<?= e($back) ?>">Volver a las facturas</a></div>
  <?php else: ?>
  <div class="intro">
    <div><p class="eyebrow">FACTURA · <?= e(strtoupper($inv['company'])) ?></p>
      <h1>Factura <?= e(invoice_label($inv)) ?></h1>
      <p><?= e(date_es($inv['date'])) ?> · Cliente <?= (int) $inv['customer_code'] ?><?= $inv['name'] ? ' · ' . e($inv['name']) : '' ?><?= $inv['payment'] ? ' · ' . e($inv['payment']) : '' ?></p></div>
    <div class="invoice-actions"><button type="button" class="btn btn-outline" onclick="window.print()">Imprimir</button><a class="btn btn-outline" href="<?= e($back) ?>">Volver</a></div>
  </div>
  <section class="customer-panel customer-tariff invoices">
    <div class="customer-tariff-table"><table>
      <thead><tr><th>Artículo</th><th>Descripción</th><th class="num">Unidades</th><th class="num">Precio</th><th class="num">Dto.</th><th class="num">Importe</th></tr></thead>
      <tbody>
      <?php foreach ($inv['lines'] as $l):
          $dtos = array_filter([(float) $l['dto'], (float) $l['dto2'], (float) $l['dto3']], fn ($d) => $d != 0);
          $textOnly = (float) $l['qty'] == 0 && (float) $l['amount'] == 0 && trim((string) $l['code']) === ''; ?>
        <tr<?= $textOnly ? ' class="text-line"' : '' ?>>
          <td><?= e($l['code']) ?></td>
          <td><?= e($l['description']) ?></td>
          <td class="num"><?= $textOnly ? '' : e(rtrim(rtrim(number_format((float) $l['qty'], 2, ',', '.'), '0'), ',')) ?></td>
          <td class="num"><?= $textOnly ? '' : e(number_format((float) $l['price'], 2, ',', '.')) ?></td>
          <td class="num"><?= e(implode(' + ', array_map('percent', $dtos))) ?></td>
          <td class="num"><?= $textOnly ? '' : e(euro((float) $l['amount'])) ?></td>
        </tr>
      <?php endforeach ?>
      <?php if (!$inv['lines']): ?><tr><td colspan="6" class="muted">Esta factura no tiene líneas.</td></tr><?php endif ?>
      </tbody>
    </table></div>
    <dl class="invoice-totals">
      <div><dt>Base imponible</dt><dd><?= e(euro((float) $inv['base'])) ?></dd></div>
      <div><dt>IVA <?= e(percent((float) $inv['vat_pct'])) ?></dt><dd><?= e(euro((float) $inv['vat'])) ?></dd></div>
      <?php if ((float) $inv['req'] != 0): ?><div><dt>Recargo de equivalencia <?= e(percent((float) $inv['req_pct'])) ?></dt><dd><?= e(euro((float) $inv['req'])) ?></dd></div><?php endif ?>
      <div class="grand"><dt>Total factura</dt><dd><?= e(euro((float) $inv['total'])) ?></dd></div>
    </dl>
  </section>
  <?php endif ?>
</main>
<?php
page_end();
