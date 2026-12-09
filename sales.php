<?php
/**
 * sales.php — sales history with filters.
 * Admin sees all sales; Sales Staff see only the ones they recorded (SRS FR-SAL-05).
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'sales']);

$from  = trim($_GET['from'] ?? '');
$to    = trim($_GET['to'] ?? '');
$q     = trim($_GET['q'] ?? '');
$payst = trim($_GET['payment'] ?? '');

$where = []; $types = ''; $params = [];
if ($from !== '') { $where[] = 's.sale_date >= ?'; $types .= 's'; $params[] = $from . ' 00:00:00'; }
if ($to !== '')   { $where[] = 's.sale_date <= ?'; $types .= 's'; $params[] = $to . ' 23:59:59'; }
if ($q !== '')    { $where[] = '(s.invoice_no LIKE ? OR c.name LIKE ?)'; $types .= 'ss'; $params[] = "%$q%"; $params[] = "%$q%"; }
if (in_array($payst, ['paid','partial','unpaid'], true)) { $where[] = 's.payment_status = ?'; $types .= 's'; $params[] = $payst; }

// Sales staff only see their own sales
if (current_user()['role'] === 'sales') {
    $where[] = 's.user_id = ?';
    $types  .= 'i';
    $params[] = current_user()['user_id'];
}

$sql = "SELECT s.*, IFNULL(c.name,'Walk-in Customer') AS customer, u.full_name AS recorded_by,
        IFNULL((SELECT SUM(p.amount) FROM payments p WHERE p.sale_id = s.sale_id),0) AS paid
        FROM sales s
        LEFT JOIN customers c ON c.customer_id = s.customer_id
        JOIN users u ON u.user_id = s.user_id"
     . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
     . " ORDER BY s.sale_date DESC";
$stmt = $conn->prepare($sql);
if ($types !== '') $stmt->bind_param($types, ...$params);
$stmt->execute();
$sales = $stmt->get_result();

$page_title = 'Sales History';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0"><i class="bi bi-receipt"></i> Sales History</h3>
  <a href="sale_new.php" class="btn btn-primary" style="background:var(--omuk-blue);border-color:var(--omuk-blue)">
    <i class="bi bi-plus-lg"></i> New Sale</a>
</div>

<form class="row g-2 mb-3" method="get">
  <div class="col-auto"><input type="date" name="from" value="<?= e($from) ?>" class="form-control" title="From"></div>
  <div class="col-auto"><input type="date" name="to" value="<?= e($to) ?>" class="form-control" title="To"></div>
  <div class="col-auto">
    <select name="payment" class="form-select">
      <option value="">All payment states</option>
      <?php foreach (['paid','partial','unpaid'] as $ps): ?>
      <option value="<?= $ps ?>" <?= $payst === $ps ? 'selected' : '' ?>><?= ucfirst($ps) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="col-auto"><input name="q" value="<?= e($q) ?>" class="form-control" placeholder="Invoice or customer…"></div>
  <div class="col-auto">
    <button class="btn btn-outline-primary"><i class="bi bi-funnel"></i> Filter</button>
    <a href="sales.php" class="btn btn-outline-secondary">Clear</a>
  </div>
</form>

<div class="card">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr><th>Invoice</th><th>Customer</th><th>Date</th><th class="text-end">Total</th><th class="text-end">Paid</th><th class="text-end">Balance</th><th>Payment</th><th>Status</th><th>By</th><th></th></tr>
      </thead>
      <tbody>
      <?php if ($sales->num_rows === 0): ?>
        <tr><td colspan="10" class="text-center text-muted py-4">No sales found.</td></tr>
      <?php endif; ?>
      <?php while ($s = $sales->fetch_assoc()): $bal = $s['total_amount'] - $s['paid']; ?>
        <tr class="<?= $s['status'] === 'cancelled' ? 'text-muted' : '' ?>">
          <td><a href="sale_view.php?id=<?= (int)$s['sale_id'] ?>"><strong><?= e($s['invoice_no']) ?></strong></a></td>
          <td><?= e($s['customer']) ?></td>
          <td><?= e(date('d M Y H:i', strtotime($s['sale_date']))) ?></td>
          <td class="text-end"><?= money($s['total_amount']) ?></td>
          <td class="text-end"><?= money($s['paid']) ?></td>
          <td class="text-end"><?= $s['status'] === 'cancelled' ? '—' : money(max(0,$bal)) ?></td>
          <td><span class="badge bg-<?= payment_badge($s['payment_status']) ?>"><?= e(ucfirst($s['payment_status'])) ?></span></td>
          <td><span class="badge bg-<?= $s['status'] === 'completed' ? 'success' : 'danger' ?>"><?= e(ucfirst($s['status'])) ?></span></td>
          <td><small><?= e($s['recorded_by']) ?></small></td>
          <td class="text-end"><a class="btn btn-sm btn-outline-secondary" href="sale_view.php?id=<?= (int)$s['sale_id'] ?>"><i class="bi bi-eye"></i></a></td>
        </tr>
      <?php endwhile; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
