<?php
/**
 * customer_view.php — one customer's details + full purchase history + balances.
 * Accessible to Admin and Sales Staff.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'sales']);

$id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT * FROM customers WHERE customer_id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$customer = $stmt->get_result()->fetch_assoc();

$page_title = 'Customer';
include __DIR__ . '/includes/header.php';

if (!$customer): ?>
  <div class="alert alert-danger">Customer not found. <a href="customers.php">Back to customers</a></div>
<?php include __DIR__ . '/includes/footer.php'; exit; endif;

// Purchase history with amount paid so far
$hist = $conn->prepare(
    "SELECT s.*, IFNULL((SELECT SUM(p.amount) FROM payments p WHERE p.sale_id = s.sale_id),0) AS paid
     FROM sales s WHERE s.customer_id = ? ORDER BY s.sale_date DESC");
$hist->bind_param('i', $id);
$hist->execute();
$sales = $hist->get_result();

// Totals (completed sales only)
$tot = $conn->prepare(
    "SELECT COUNT(*) AS n, IFNULL(SUM(total_amount),0) AS bought
     FROM sales WHERE customer_id = ? AND status='completed'");
$tot->bind_param('i', $id);
$tot->execute();
$totals = $tot->get_result()->fetch_assoc();

$owed = 0.0;
$rows = [];
while ($s = $sales->fetch_assoc()) {
    if ($s['status'] === 'completed') $owed += max(0, $s['total_amount'] - $s['paid']);
    $rows[] = $s;
}
?>

<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0"><i class="bi bi-person"></i> <?= e($customer['name']) ?></h3>
  <a href="customers.php" class="btn btn-outline-secondary no-print"><i class="bi bi-arrow-left"></i> Back</a>
</div>

<div class="row g-3 mb-3">
  <div class="col-md-5">
    <div class="card h-100">
      <div class="card-header bg-white"><strong>Contact Details</strong>
        <span class="badge bg-<?= $customer['status'] === 'active' ? 'success' : 'secondary' ?> float-end"><?= e(ucfirst($customer['status'])) ?></span>
      </div>
      <ul class="list-group list-group-flush">
        <li class="list-group-item"><i class="bi bi-telephone"></i> <?= e($customer['phone'] ?: '—') ?></li>
        <li class="list-group-item"><i class="bi bi-envelope"></i> <?= e($customer['email'] ?: '—') ?></li>
        <li class="list-group-item"><i class="bi bi-geo-alt"></i> <?= e($customer['address'] ?: '—') ?></li>
        <li class="list-group-item"><i class="bi bi-calendar"></i> Customer since <?= e(date('d M Y', strtotime($customer['created_at']))) ?></li>
      </ul>
    </div>
  </div>
  <div class="col-md-7">
    <div class="row g-3">
      <div class="col-6 col-md-4"><div class="card stat-card text-bg-primary h-100"><div class="card-body">
        <div class="stat-value"><?= (int)$totals['n'] ?></div><div>Completed Sales</div></div></div></div>
      <div class="col-6 col-md-4"><div class="card stat-card text-bg-success h-100"><div class="card-body">
        <div class="stat-value"><?= money($totals['bought']) ?></div><div>Total Purchases</div></div></div></div>
      <div class="col-6 col-md-4"><div class="card stat-card text-bg-<?= $owed > 0 ? 'danger' : 'secondary' ?> h-100"><div class="card-body">
        <div class="stat-value"><?= money($owed) ?></div><div>Outstanding Balance</div></div></div></div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-header bg-white"><i class="bi bi-receipt"></i> Purchase History</div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr><th>Invoice</th><th>Date</th><th class="text-end">Total</th><th class="text-end">Paid</th><th class="text-end">Balance</th><th>Payment</th><th>Status</th><th></th></tr>
      </thead>
      <tbody>
      <?php if (count($rows) === 0): ?>
        <tr><td colspan="8" class="text-center text-muted py-4">No purchases yet.</td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $s): $bal = $s['total_amount'] - $s['paid']; ?>
        <tr class="<?= $s['status'] === 'cancelled' ? 'text-muted' : '' ?>">
          <td><?= e($s['invoice_no']) ?></td>
          <td><?= e(date('d M Y', strtotime($s['sale_date']))) ?></td>
          <td class="text-end"><?= money($s['total_amount']) ?></td>
          <td class="text-end"><?= money($s['paid']) ?></td>
          <td class="text-end"><?= $s['status'] === 'cancelled' ? '—' : money(max(0, $bal)) ?></td>
          <td><span class="badge bg-<?= payment_badge($s['payment_status']) ?>"><?= e(ucfirst($s['payment_status'])) ?></span></td>
          <td><span class="badge bg-<?= $s['status'] === 'completed' ? 'success' : 'danger' ?>"><?= e(ucfirst($s['status'])) ?></span></td>
          <td class="text-end"><a class="btn btn-sm btn-outline-secondary" href="sale_view.php?id=<?= (int)$s['sale_id'] ?>"><i class="bi bi-eye"></i></a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
