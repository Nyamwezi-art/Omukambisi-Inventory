<?php
/**
 * purchase_view.php — details of one purchase (goods received note style).
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'storekeeper']);

$id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare(
    "SELECT p.*, s.name AS supplier, s.phone AS supplier_phone, u.full_name AS recorded_by
     FROM purchases p
     JOIN suppliers s ON s.supplier_id = p.supplier_id
     JOIN users u ON u.user_id = p.user_id
     WHERE p.purchase_id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$purchase = $stmt->get_result()->fetch_assoc();

$page_title = 'Purchase Details';
include __DIR__ . '/includes/header.php';

if (!$purchase): ?>
  <div class="alert alert-danger">Purchase not found. <a href="purchases.php">Back</a></div>
<?php include __DIR__ . '/includes/footer.php'; exit; endif;

$items = $conn->prepare(
    "SELECT pi.*, pr.product_name, pr.sku, pr.unit_of_measure
     FROM purchase_items pi JOIN products pr ON pr.product_id = pi.product_id
     WHERE pi.purchase_id = ?");
$items->bind_param('i', $id);
$items->execute();
$rows = $items->get_result();
?>

<div class="d-flex justify-content-between align-items-center mb-3 no-print">
  <h3 class="mb-0"><i class="bi bi-journal-text"></i> Purchase PO-<?= (int)$purchase['purchase_id'] ?></h3>
  <div>
    <button onclick="window.print()" class="btn btn-outline-primary"><i class="bi bi-printer"></i> Print</button>
    <a href="purchases.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back</a>
  </div>
</div>

<div class="receipt-box mx-auto">
  <div class="text-center mb-4">
    <h4 class="mb-0"><?= e(COMPANY_NAME) ?></h4>
    <small><?= e(COMPANY_LOCATION) ?> · <?= e(COMPANY_TEL) ?><br>
    <?= e(COMPANY_ADDRESS) ?> · <?= e(COMPANY_EMAIL) ?></small>
    <hr>
    <h5 class="text-uppercase">Goods Received Note</h5>
  </div>

  <div class="row mb-3">
    <div class="col-6">
      <strong>Supplier:</strong><br><?= e($purchase['supplier']) ?><br>
      <small class="text-muted"><?= e($purchase['supplier_phone'] ?: '') ?></small>
    </div>
    <div class="col-6 text-end">
      <strong>PO No:</strong> PO-<?= (int)$purchase['purchase_id'] ?><br>
      <strong>Supplier Ref:</strong> <?= e($purchase['reference_no'] ?: '—') ?><br>
      <strong>Date:</strong> <?= e(date('d M Y H:i', strtotime($purchase['purchase_date']))) ?><br>
      <strong>Received by:</strong> <?= e($purchase['recorded_by']) ?>
    </div>
  </div>

  <table class="table table-bordered">
    <thead class="table-light">
      <tr><th>#</th><th>Product</th><th class="text-end">Qty</th><th class="text-end">Unit Cost</th><th class="text-end">Subtotal</th></tr>
    </thead>
    <tbody>
    <?php $n = 1; while ($r = $rows->fetch_assoc()): ?>
      <tr>
        <td><?= $n++ ?></td>
        <td><?= e($r['product_name']) ?> <small class="text-muted">(<?= e($r['sku']) ?>)</small></td>
        <td class="text-end"><?= e($r['quantity'] + 0) ?> <?= e($r['unit_of_measure']) ?></td>
        <td class="text-end"><?= money($r['unit_cost']) ?></td>
        <td class="text-end"><?= money($r['subtotal']) ?></td>
      </tr>
    <?php endwhile; ?>
    </tbody>
    <tfoot>
      <tr class="table-light"><td colspan="4" class="text-end"><strong>TOTAL</strong></td>
        <td class="text-end"><strong><?= money($purchase['total_amount']) ?></strong></td></tr>
    </tfoot>
  </table>

  <?php if ($purchase['notes']): ?><p><strong>Notes:</strong> <?= e($purchase['notes']) ?></p><?php endif; ?>
  <p class="small text-muted mt-3">Stock for the items above was increased automatically when this purchase was saved.</p>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
