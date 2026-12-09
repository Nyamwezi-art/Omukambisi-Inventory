<?php
/**
 * purchases.php — purchase history with filters.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'storekeeper']);

$from     = trim($_GET['from'] ?? '');
$to       = trim($_GET['to'] ?? '');
$supplier = (int)($_GET['supplier'] ?? 0);

$where = []; $types = ''; $params = [];
if ($from !== '') { $where[] = 'p.purchase_date >= ?'; $types .= 's'; $params[] = $from . ' 00:00:00'; }
if ($to !== '')   { $where[] = 'p.purchase_date <= ?'; $types .= 's'; $params[] = $to . ' 23:59:59'; }
if ($supplier > 0){ $where[] = 'p.supplier_id = ?';    $types .= 'i'; $params[] = $supplier; }

$sql = "SELECT p.*, s.name AS supplier, u.full_name AS recorded_by,
        (SELECT COUNT(*) FROM purchase_items pi WHERE pi.purchase_id = p.purchase_id) AS item_count
        FROM purchases p
        JOIN suppliers s ON s.supplier_id = p.supplier_id
        JOIN users u ON u.user_id = p.user_id"
     . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
     . " ORDER BY p.purchase_date DESC";
$stmt = $conn->prepare($sql);
if ($types !== '') $stmt->bind_param($types, ...$params);
$stmt->execute();
$purchases = $stmt->get_result();

$suppliers = $conn->query("SELECT supplier_id, name FROM suppliers ORDER BY name");

$page_title = 'Purchases';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0"><i class="bi bi-journal-text"></i> Purchase History</h3>
  <a href="purchase_new.php" class="btn btn-primary" style="background:var(--omuk-blue);border-color:var(--omuk-blue)">
    <i class="bi bi-plus-lg"></i> New Purchase</a>
</div>

<form class="row g-2 mb-3" method="get">
  <div class="col-auto"><label class="col-form-label">From</label></div>
  <div class="col-auto"><input type="date" name="from" value="<?= e($from) ?>" class="form-control"></div>
  <div class="col-auto"><label class="col-form-label">To</label></div>
  <div class="col-auto"><input type="date" name="to" value="<?= e($to) ?>" class="form-control"></div>
  <div class="col-auto">
    <select name="supplier" class="form-select">
      <option value="0">All suppliers</option>
      <?php while ($s = $suppliers->fetch_assoc()): ?>
      <option value="<?= (int)$s['supplier_id'] ?>" <?= $supplier === (int)$s['supplier_id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option>
      <?php endwhile; ?>
    </select>
  </div>
  <div class="col-auto">
    <button class="btn btn-outline-primary"><i class="bi bi-funnel"></i> Filter</button>
    <a href="purchases.php" class="btn btn-outline-secondary">Clear</a>
  </div>
</form>

<div class="card">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr><th>#</th><th>Supplier</th><th>Supplier Ref</th><th>Date</th><th class="text-end">Items</th><th class="text-end">Total</th><th>Recorded By</th><th></th></tr>
      </thead>
      <tbody>
      <?php if ($purchases->num_rows === 0): ?>
        <tr><td colspan="8" class="text-center text-muted py-4">No purchases found.</td></tr>
      <?php endif; ?>
      <?php while ($p = $purchases->fetch_assoc()): ?>
        <tr>
          <td>PO-<?= (int)$p['purchase_id'] ?></td>
          <td><?= e($p['supplier']) ?></td>
          <td><?= e($p['reference_no'] ?: '—') ?></td>
          <td><?= e(date('d M Y H:i', strtotime($p['purchase_date']))) ?></td>
          <td class="text-end"><?= (int)$p['item_count'] ?></td>
          <td class="text-end"><strong><?= money($p['total_amount']) ?></strong></td>
          <td><small><?= e($p['recorded_by']) ?></small></td>
          <td class="text-end"><a class="btn btn-sm btn-outline-secondary" href="purchase_view.php?id=<?= (int)$p['purchase_id'] ?>"><i class="bi bi-eye"></i></a></td>
        </tr>
      <?php endwhile; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
