<?php
/** Light, action-first management dashboard. */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();

$totalProducts = (int)$conn->query("SELECT COUNT(*) c FROM products WHERE status='active'")->fetch_assoc()['c'];
$stockValue = (float)$conn->query("SELECT IFNULL(SUM(quantity_in_stock * cost_price),0) v FROM products WHERE status='active'")->fetch_assoc()['v'];
$todaySales = (float)$conn->query("SELECT IFNULL(SUM(total_amount),0) t FROM sales WHERE status='completed' AND DATE(sale_date)=CURDATE()")->fetch_assoc()['t'];
$monthSales = (float)$conn->query("SELECT IFNULL(SUM(total_amount),0) t FROM sales WHERE status='completed' AND YEAR(sale_date)=YEAR(CURDATE()) AND MONTH(sale_date)=MONTH(CURDATE())")->fetch_assoc()['t'];
$lowStock = (int)$conn->query("SELECT COUNT(*) c FROM products WHERE status='active' AND quantity_in_stock<=reorder_level")->fetch_assoc()['c'];
$pendingDeliveries = (int)$conn->query("SELECT COUNT(*) c FROM deliveries WHERE status='pending'")->fetch_assoc()['c'];
$inTransit = (int)$conn->query("SELECT COUNT(*) c FROM deliveries WHERE status='in_transit'")->fetch_assoc()['c'];
$openInquiries = (int)$conn->query("SELECT COUNT(*) c FROM customer_inquiries WHERE status IN ('new','contacted','confirmed')")->fetch_assoc()['c'];
$vehiclesOut = (int)$conn->query("SELECT COUNT(*) c FROM fleet_assets WHERE status='out'")->fetch_assoc()['c'];

$outstandingSummary = $conn->query("SELECT COUNT(*) c, IFNULL(SUM(s.total_amount - IFNULL((SELECT SUM(p.amount) FROM payments p WHERE p.sale_id=s.sale_id),0)),0) amount FROM sales s WHERE s.status='completed' AND s.payment_status IN ('partial','unpaid')")->fetch_assoc();
$outstandingCount = (int)$outstandingSummary['c'];
$outstandingAmount = (float)$outstandingSummary['amount'];
$recentSales = $conn->query("SELECT s.sale_id, s.invoice_no, s.sale_date, s.total_amount, s.payment_status, IFNULL(c.name,'Walk-in Customer') customer FROM sales s LEFT JOIN customers c ON c.customer_id=s.customer_id WHERE s.status='completed' ORDER BY s.sale_date DESC LIMIT 5");
$unpaidInvoices = $conn->query("SELECT s.sale_id, s.invoice_no, s.sale_date, s.total_amount, s.payment_status, IFNULL(c.name,'Walk-in Customer') customer, IFNULL((SELECT SUM(p.amount) FROM payments p WHERE p.sale_id=s.sale_id),0) paid FROM sales s LEFT JOIN customers c ON c.customer_id=s.customer_id WHERE s.status='completed' AND s.payment_status IN ('partial','unpaid') ORDER BY s.sale_date ASC LIMIT 5");

$page_title = 'Dashboard';
include __DIR__ . '/includes/header.php';
?>
<div class="dash-titlebar mb-4">
  <div><p class="dash-kicker mb-1">OPERATIONS OVERVIEW</p><h2 class="mb-1">Good <?= date('H') < 12 ? 'morning' : (date('H') < 17 ? 'afternoon' : 'evening') ?>, <?= e(explode(' ', current_user()['full_name'])[0]) ?>.</h2><p class="text-muted mb-0">A clear view of sales, dispatches and money to follow up.</p></div>
  <div class="dash-actions no-print">
    <?php if (has_role(['admin','sales'])): ?><a class="btn btn-primary" href="sale_new.php"><i class="bi bi-plus-lg"></i> New sale</a><?php endif; ?>
    <?php if (has_role(['admin','storekeeper'])): ?><a class="btn btn-outline-primary" href="deliveries.php"><i class="bi bi-truck"></i> Dispatch delivery</a><?php endif; ?>
  </div>
</div>

<section class="dash-metric-grid mb-4">
  <a href="sales.php" class="dash-metric-card"><span class="dash-icon icon-blue"><i class="bi bi-graph-up-arrow"></i></span><span><small>Sales today</small><strong><?= money($todaySales) ?></strong><em>This month <?= money($monthSales) ?></em></span></a>
  <a href="sales.php" class="dash-metric-card"><span class="dash-icon icon-orange"><i class="bi bi-wallet2"></i></span><span><small>Outstanding invoices</small><strong><?= money($outstandingAmount) ?></strong><em><?= $outstandingCount ?> invoice<?= $outstandingCount === 1 ? '' : 's' ?> awaiting payment</em></span></a>
  <a href="deliveries.php" class="dash-metric-card"><span class="dash-icon icon-purple"><i class="bi bi-truck"></i></span><span><small>Dispatch activity</small><strong><?= $pendingDeliveries + $inTransit ?></strong><em><?= $pendingDeliveries ?> scheduled · <?= $inTransit ?> on the road</em></span></a>
  <a href="inventory.php" class="dash-metric-card"><span class="dash-icon icon-red"><i class="bi bi-box-seam"></i></span><span><small>Stock attention</small><strong><?= $lowStock ?></strong><em><?= $totalProducts ?> products · <?= money($stockValue) ?> at cost</em></span></a>
</section>

<div class="row g-3 mb-3">
  <div class="col-lg-8"><details class="dash-disclosure"><summary><span><i class="bi bi-receipt me-2"></i>Recent sales</span></summary><section class="dash-panel"><div class="dash-panel-head"><div><h5>Latest invoices</h5><p>Open a receipt to record payment, print, share an invoice or dispatch.</p></div><a href="sales.php" class="btn btn-sm btn-light border">All sales <i class="bi bi-arrow-right"></i></a></div><div class="table-responsive"><table class="table dash-table align-middle mb-0"><thead><tr><th>Invoice</th><th>Customer</th><th>When</th><th class="text-end">Total</th><th>Payment</th></tr></thead><tbody>
  <?php if ($recentSales->num_rows === 0): ?><tr><td colspan="5" class="text-center text-muted py-5">No sales have been recorded yet.</td></tr><?php endif; ?>
  <?php while ($sale = $recentSales->fetch_assoc()): ?><tr><td><a href="sale_view.php?id=<?= (int)$sale['sale_id'] ?>" class="invoice-link"><?= e($sale['invoice_no']) ?></a></td><td><?= e($sale['customer']) ?></td><td><small><?= e(date('d M, H:i', strtotime($sale['sale_date']))) ?></small></td><td class="text-end fw-semibold"><?= money($sale['total_amount']) ?></td><td><span class="badge bg-<?= payment_badge($sale['payment_status']) ?>"><?= e(ucfirst($sale['payment_status'])) ?></span></td></tr><?php endwhile; ?>
</tbody></table></div></section></details></div>
  <div class="col-lg-4"><section class="dash-panel h-100"><div class="dash-panel-head"><div><h5>Fleet snapshot</h5><p>Availability and work in progress.</p></div><a href="fleet.php" class="btn btn-sm btn-light border"><i class="bi bi-arrow-up-right"></i></a></div><div class="fleet-summary"><div><span class="fleet-number"><?= $vehiclesOut ?></span><small>Vehicles currently out</small></div><div><span class="fleet-number"><?= $inTransit ?></span><small>Deliveries in transit</small></div><div><span class="fleet-number"><?= $openInquiries ?></span><small>Customer inquiries</small></div></div><div class="px-3 pb-3"><a href="deliveries.php" class="btn btn-outline-primary w-100"><i class="bi bi-truck"></i> Open dispatch board</a></div></section></div>
</div>

<div class="row g-3">
  <div class="col-lg-7"><section class="dash-panel h-100"><div class="dash-panel-head"><div><h5>Payment follow-up</h5><p>Oldest unpaid or partly paid invoices.</p></div><a href="sales.php" class="btn btn-sm btn-light border">View invoices</a></div><div class="list-group list-group-flush">
<?php if ($unpaidInvoices->num_rows === 0): ?><div class="text-center text-muted py-4"><i class="bi bi-check-circle-fill text-success me-1"></i> No outstanding invoices.</div><?php endif; ?>
<?php while ($invoice = $unpaidInvoices->fetch_assoc()): $due = (float)$invoice['total_amount'] - (float)$invoice['paid']; ?><a href="sale_view.php?id=<?= (int)$invoice['sale_id'] ?>" class="list-group-item list-group-item-action unpaid-row"><span><strong><?= e($invoice['invoice_no']) ?></strong><small><?= e($invoice['customer']) ?> · <?= e(date('d M Y', strtotime($invoice['sale_date']))) ?></small></span><span class="text-end"><b><?= money($due) ?></b><small><?= e(ucfirst($invoice['payment_status'])) ?> payment</small></span></a><?php endwhile; ?>
</div></section></div>
  <div class="col-lg-5"><section class="dash-panel h-100"><div class="dash-panel-head"><div><h5>Today’s priorities</h5><p>Work that needs action now.</p></div></div><div class="priority-list">
  <a href="deliveries.php"><span class="priority-dot dot-purple"></span><span><strong><?= $pendingDeliveries ?> delivery<?= $pendingDeliveries === 1 ? '' : 'ies' ?> waiting for dispatch</strong><small>Assign driver and vehicle once from the sale receipt.</small></span><i class="bi bi-chevron-right"></i></a>
  <a href="inquiries.php"><span class="priority-dot dot-blue"></span><span><strong><?= $openInquiries ?> customer inquiry<?= $openInquiries === 1 ? '' : 'ies' ?></strong><small>Confirm, then customer and products flow into the sale automatically.</small></span><i class="bi bi-chevron-right"></i></a>
  <a href="inventory.php"><span class="priority-dot dot-red"></span><span><strong><?= $lowStock ?> low-stock product<?= $lowStock === 1 ? '' : 's' ?></strong><small>Use purchasing to restock before sales are interrupted.</small></span><i class="bi bi-chevron-right"></i></a>
</div></section></div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
