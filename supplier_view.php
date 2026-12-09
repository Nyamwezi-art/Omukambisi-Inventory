<?php
/**
 * supplier_view.php — one supplier's details + purchase (restock) history.
 * Accessible to Admin and Storekeeper.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'storekeeper']);

$id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT * FROM suppliers WHERE supplier_id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$supplier = $stmt->get_result()->fetch_assoc();

$page_title = 'Supplier';
include __DIR__ . '/includes/header.php';

if (!$supplier): ?>
  <div class="alert alert-danger">Supplier not found. <a href="suppliers.php">Back to suppliers</a></div>
<?php include __DIR__ . '/includes/footer.php'; exit; endif;

$hist = $conn->prepare(
    "SELECT p.*, u.full_name AS recorded_by
     FROM purchases p JOIN users u ON u.user_id = p.user_id
     WHERE p.supplier_id = ? ORDER BY p.purchase_date DESC");
$hist->bind_param('i', $id);
$hist->execute();
$purchases = $hist->get_result();

$tot = $conn->prepare("SELECT COUNT(*) AS n, IFNULL(SUM(total_amount),0) AS spent FROM purchases WHERE supplier_id = ?");
$tot->bind_param('i', $id);
$tot->execute();
$totals = $tot->get_result()->fetch_assoc();
?>

<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0"><i class="bi bi-building"></i> <?= e($supplier['name']) ?></h3>
  <a href="suppliers.php" class="btn btn-outline-secondary no-print"><i class="bi bi-arrow-left"></i> Back</a>
</div>

<div class="row g-3 mb-3">
  <div class="col-md-5">
    <div class="card h-100">
      <div class="card-header bg-white"><strong>Contact Details</strong>
        <span class="badge bg-<?= $supplier['status'] === 'active' ? 'success' : 'secondary' ?> float-end"><?= e(ucfirst($supplier['status'])) ?></span>
      </div>
      <ul class="list-group list-group-flush">
        <li class="list-group-item"><i class="bi bi-person"></i> <?= e($supplier['contact_person'] ?: '—') ?></li>
        <li class="list-group-item"><i class="bi bi-telephone"></i> <?= e($supplier['phone'] ?: '—') ?></li>
        <li class="list-group-item"><i class="bi bi-envelope"></i> <?= e($supplier['email'] ?: '—') ?></li>
        <li class="list-group-item"><i class="bi bi-geo-alt"></i> <?= e($supplier['address'] ?: '—') ?></li>
      </ul>
    </div>
  </div>
  <div class="col-md-7">
    <div class="row g-3">
      <div class="col-6"><div class="card stat-card text-bg-primary h-100"><div class="card-body">
        <div class="stat-value"><?= (int)$totals['n'] ?></div><div>Purchases Recorded</div></div></div></div>
      <div class="col-6"><div class="card stat-card text-bg-secondary h-100"><div class="card-body">
        <div class="stat-value"><?= money($totals['spent']) ?></div><div>Total Bought From Supplier</div></div></div></div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-header bg-white"><i class="bi bi-journal-text"></i> Purchase History</div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr><th>#</th><th>Supplier Ref.</th><th>Date</th><th class="text-end">Total</th><th>Recorded By</th><th></th></tr>
      </thead>
      <tbody>
      <?php if ($purchases->num_rows === 0): ?>
        <tr><td colspan="6" class="text-center text-muted py-4">No purchases recorded from this supplier yet.</td></tr>
      <?php endif; ?>
      <?php while ($p = $purchases->fetch_assoc()): ?>
        <tr>
          <td>PO-<?= (int)$p['purchase_id'] ?></td>
          <td><?= e($p['reference_no'] ?: '—') ?></td>
          <td><?= e(date('d M Y', strtotime($p['purchase_date']))) ?></td>
          <td class="text-end"><?= money($p['total_amount']) ?></td>
          <td><small><?= e($p['recorded_by']) ?></small></td>
          <td class="text-end"><a class="btn btn-sm btn-outline-secondary" href="purchase_view.php?id=<?= (int)$p['purchase_id'] ?>"><i class="bi bi-eye"></i></a></td>
        </tr>
      <?php endwhile; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
