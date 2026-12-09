<?php
/**
 * sale_view.php — printable receipt/invoice for one sale.
 * Also hosts: recording extra payments (credit follow-up) and,
 * for Admin only, cancelling a sale (which restores stock).
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'sales', 'storekeeper']); // storekeeper may view (for delivery prep)

$id = (int)($_GET['id'] ?? $_POST['sale_id'] ?? 0);

// ---------- POST actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = $_POST['action'] ?? '';

    // Load the sale we are acting on
    $chk = $conn->prepare("SELECT * FROM sales WHERE sale_id = ?");
    $chk->bind_param('i', $id);
    $chk->execute();
    $sale = $chk->get_result()->fetch_assoc();
    if (!$sale) { set_flash('danger', 'Sale not found.'); redirect('sales.php'); }

    if ($action === 'add_payment') {
        require_role(['admin', 'sales']);
        $amount = (float)($_POST['amount'] ?? 0);
        $method = $_POST['method'] ?? 'cash';
        $ref    = trim($_POST['reference'] ?? '');

        if ($sale['status'] !== 'completed') {
            set_flash('danger', 'Payments cannot be added to a cancelled sale.');
        } else {
            $paidRow = $conn->query("SELECT IFNULL(SUM(amount),0) p FROM payments WHERE sale_id = $id")->fetch_assoc();
            $balance = $sale['total_amount'] - (float)$paidRow['p'];
            if ($amount <= 0) {
                set_flash('danger', 'Payment amount must be greater than zero.');
            } elseif (!in_array($method, ['cash','mpesa','bank'], true)) {
                set_flash('danger', 'Invalid payment method.');
            } elseif ($amount > $balance + 0.001) {
                set_flash('danger', 'Amount exceeds the outstanding balance of ' . money(max(0,$balance)) . '.');
            } else {
                $uid = current_user()['user_id'];
                $stmt = $conn->prepare("INSERT INTO payments (sale_id, amount, method, reference, received_by) VALUES (?,?,?,?,?)");
                $stmt->bind_param('idssi', $id, $amount, $method, $ref, $uid);
                $stmt->execute();
                recalc_payment_status($conn, $id);
                set_flash('success', 'Payment of ' . money($amount) . ' recorded.');
            }
        }
        redirect("sale_view.php?id=$id");
    }

    if ($action === 'share_invoice') {
        require_role(['admin', 'sales']);
        if ($sale['status'] !== 'completed') {
            set_flash('danger', 'A cancelled sale cannot be shared as an invoice.');
        } else {
            if (empty($sale['share_token'])) {
                $token = bin2hex(random_bytes(20));
                $share = $conn->prepare('UPDATE sales SET share_token=? WHERE sale_id=?');
                $share->bind_param('si', $token, $id);
                $share->execute();
                record_accountability_event($conn, 'shared', 'invoice', $id, "Invoice {$sale['invoice_no']} secure customer link was created.");
            }
            set_flash('success', 'Secure customer invoice link is ready to share.');
        }
        redirect("sale_view.php?id=$id&share=1");
    }

    if ($action === 'cancel_sale') {
        if (!has_role(['admin'])) { http_response_code(403); exit('Only Admin can cancel a sale.'); }
        if ($sale['status'] !== 'completed') {
            set_flash('danger', 'This sale is already cancelled.');
            redirect("sale_view.php?id=$id");
        }
        $conn->begin_transaction();
        try {
            $uid = current_user()['user_id'];
            $items = $conn->query("SELECT product_id, quantity FROM sale_items WHERE sale_id = $id");
            $mv = $conn->prepare("INSERT INTO stock_movements (product_id, movement_type, quantity, balance_after, reference_type, reference_id, user_id, notes) VALUES (?, 'in', ?, ?, 'sale', ?, ?, ?)");
            while ($it = $items->fetch_assoc()) {
                // Return the sold quantity to stock
                $conn->query("UPDATE products SET quantity_in_stock = quantity_in_stock + {$it['quantity']} WHERE product_id = {$it['product_id']}");
                $bal = (float)$conn->query("SELECT quantity_in_stock q FROM products WHERE product_id = {$it['product_id']}")->fetch_assoc()['q'];
                $note = 'Stock restored — cancellation of ' . $sale['invoice_no'];
                $mv->bind_param('iddiis', $it['product_id'], $it['quantity'], $bal, $id, $uid, $note);
                $mv->execute();
            }
            $conn->query("UPDATE sales SET status='cancelled' WHERE sale_id = $id");
            $conn->commit();
            set_flash('success', "Sale {$sale['invoice_no']} cancelled and stock restored. Payments recorded remain on file for audit.");
        } catch (Throwable $e) {
            $conn->rollback();
            set_flash('danger', 'Could not cancel the sale.');
        }
        redirect("sale_view.php?id=$id");
    }
}

// ---------- Load sale for display ----------
$stmt = $conn->prepare(
    "SELECT s.*, IFNULL(c.name,'Walk-in Customer') AS customer, c.phone AS cust_phone, c.email AS cust_email, c.address AS cust_addr,
            u.full_name AS recorded_by
     FROM sales s
     LEFT JOIN customers c ON c.customer_id = s.customer_id
     JOIN users u ON u.user_id = s.user_id
     WHERE s.sale_id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$sale = $stmt->get_result()->fetch_assoc();

$page_title = 'Receipt';
include __DIR__ . '/includes/header.php';

if (!$sale): ?>
  <div class="alert alert-danger">Sale not found. <a href="sales.php">Back to sales</a></div>
<?php include __DIR__ . '/includes/footer.php'; exit; endif;

$itemsRes = $conn->prepare(
    "SELECT si.*, p.product_name, p.sku, p.unit_of_measure
     FROM sale_items si JOIN products p ON p.product_id = si.product_id
     WHERE si.sale_id = ?");
$itemsRes->bind_param('i', $id);
$itemsRes->execute();
$items = $itemsRes->get_result();

$pmts = $conn->prepare(
    "SELECT p.*, u.full_name AS received_by FROM payments p JOIN users u ON u.user_id = p.received_by
     WHERE p.sale_id = ? ORDER BY p.payment_date");
$pmts->bind_param('i', $id);
$pmts->execute();
$payments = $pmts->get_result();
$totalPaid = 0.0;
$payRows = [];
while ($p = $payments->fetch_assoc()) { $totalPaid += $p['amount']; $payRows[] = $p; }
$balance = $sale['total_amount'] - $totalPaid;
$vatIncluded = (int)($sale['vat_inclusive'] ?? 0) === 1;
$methodIcons = ['cash' => 'cash', 'mpesa' => 'phone', 'bank' => 'bank'];
$showShareLink = isset($_GET['share']) && $_GET['share'] === '1';
$shareUrl = '';
$whatsAppUrl = '';
$emailUrl = '';
if (!empty($sale['share_token'])) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
    $shareUrl = $scheme . '://' . $_SERVER['HTTP_HOST'] . ($basePath === '/' ? '' : $basePath) . '/invoice.php?token=' . rawurlencode($sale['share_token']);
    $rawPhone = preg_replace('/\D+/', '', (string)($sale['cust_phone'] ?? ''));
    if (str_starts_with($rawPhone, '0')) $rawPhone = '254' . substr($rawPhone, 1);
    if (strlen($rawPhone) === 9 && str_starts_with($rawPhone, '7')) $rawPhone = '254' . $rawPhone;
    if ($rawPhone !== '') {
        $shareMessage = 'Hello ' . $sale['customer'] . ', your Omukambisi Logistics invoice ' . $sale['invoice_no'] . ' has an outstanding balance of ' . money(max(0, $balance)) . '. View it here: ' . $shareUrl;
        $whatsAppUrl = 'https://wa.me/' . $rawPhone . '?text=' . rawurlencode($shareMessage);
    }
    $emailSubject = 'Invoice ' . $sale['invoice_no'] . ' — Omukambisi Logistics';
    $emailMessage = 'Hello ' . $sale['customer'] . ",\r\n\r\nYour Omukambisi Logistics invoice " . $sale['invoice_no'] . ' has a current balance of ' . money(max(0, $balance)) . ".\r\n\r\nView or print your invoice here: " . $shareUrl . "\r\n\r\nThank you.";
    $emailUrl = 'mailto:' . rawurlencode((string)($sale['cust_email'] ?? '')) . '?subject=' . rawurlencode($emailSubject) . '&body=' . rawurlencode($emailMessage);
}
$deliveryLookup = $conn->prepare("SELECT delivery_id, status FROM deliveries WHERE sale_id=? AND status <> 'cancelled' ORDER BY delivery_id DESC LIMIT 1");
$deliveryLookup->bind_param('i', $id);
$deliveryLookup->execute();
$linkedDelivery = $deliveryLookup->get_result()->fetch_assoc();
?>

<div class="d-flex justify-content-between align-items-center mb-3 no-print">
  <h3 class="mb-0"><i class="bi bi-receipt"></i> <?= e($sale['invoice_no']) ?></h3>
  <div>
    <button onclick="window.print()" class="btn btn-outline-primary"><i class="bi bi-printer"></i> Print Invoice</button>
    <?php if ($sale['status'] === 'completed' && has_role(['admin','storekeeper'])): ?>
      <?php if ($linkedDelivery): ?><a href="deliveries.php" class="btn btn-outline-success"><i class="bi bi-truck"></i> Delivery <?= e(ucwords(str_replace('_', ' ', $linkedDelivery['status']))) ?></a>
      <?php else: ?><a href="deliveries.php?sale_id=<?= (int)$sale['sale_id'] ?>" class="btn btn-success"><i class="bi bi-truck"></i> Dispatch Delivery</a><?php endif; ?>
    <?php endif; ?>
    <a href="sales.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back</a>
  </div>
</div>

<?php if ($sale['status'] === 'cancelled'): ?>
<div class="alert alert-danger"><i class="bi bi-x-octagon"></i> <strong>This sale was cancelled.</strong> Stock was restored. Record kept for audit only.</div>
<?php endif; ?>

<div class="receipt-box mx-auto" id="receipt">
  <div class="text-center mb-4">
    <div class="receipt-brand mb-2"><img src="assets/img/omukambisi-logo.svg" class="receipt-logo" alt="Omukambisi Logistics logo"><div><h4 class="mb-0">OMUKAMBISI LOGISTICS</h4><div class="receipt-tagline">Reliable materials and logistics</div></div></div>
    <small><?= e(COMPANY_LOCATION) ?> · <?= e(COMPANY_TEL) ?><br>
    <?= e(COMPANY_ADDRESS) ?> · <?= e(COMPANY_EMAIL) ?></small>
    <hr>
    <h5 class="text-uppercase">Sales Receipt / Tax Invoice</h5>
  </div>

  <div class="row mb-3">
    <div class="col-6">
      <strong>Sold to:</strong><br>
      <?= e($sale['customer']) ?><br>
      <small class="text-muted"><?= e(trim(($sale['cust_phone'] ?? '') . ' ' . ($sale['cust_addr'] ?? ''))) ?></small>
    </div>
    <div class="col-6 text-end">
      <strong>Invoice:</strong> <?= e($sale['invoice_no']) ?><br>
      <strong>Date:</strong> <?= e(date('d M Y H:i', strtotime($sale['sale_date']))) ?><br>
      <strong>Served by:</strong> <?= e($sale['recorded_by']) ?><br>
      <strong>Status:</strong>
      <span class="badge bg-<?= $sale['status'] === 'completed' ? 'success' : 'danger' ?>"><?= e(ucfirst($sale['status'])) ?></span>
    </div>
  </div>

  <table class="table table-bordered">
    <thead class="table-light">
      <tr><th>#</th><th>Item</th><th class="text-end">Qty</th><th class="text-end">Unit Price <?= $vatIncluded ? '(incl. VAT)' : '(before VAT)' ?></th><th class="text-end">Line total <?= $vatIncluded ? '(incl. VAT)' : '(before VAT)' ?></th></tr>
    </thead>
    <tbody>
    <?php $n = 1; while ($r = $items->fetch_assoc()): ?>
      <tr>
        <td><?= $n++ ?></td>
        <td><?= e($r['product_name']) ?> <small class="text-muted">(<?= e($r['sku']) ?>)</small></td>
        <td class="text-end"><?= e($r['quantity'] + 0) ?> <?= e($r['unit_of_measure']) ?></td>
        <td class="text-end"><?= money($r['unit_price']) ?></td>
        <td class="text-end"><?= money($r['subtotal']) ?></td>
      </tr>
    <?php endwhile; ?>
    </tbody>
    <tfoot>
      <tr><td colspan="4" class="text-end">Subtotal before VAT</td><td class="text-end"><?= money($sale['subtotal']) ?></td></tr>
      <tr><td colspan="4" class="text-end"><?= $vatIncluded ? 'VAT already included in item prices (16%)' : 'VAT (16%)' ?></td><td class="text-end"><?= money($sale['vat_amount']) ?></td></tr>
      <tr class="table-light"><td colspan="4" class="text-end"><strong>TOTAL</strong></td>
          <td class="text-end"><strong><?= money($sale['total_amount']) ?></strong></td></tr>
    </tfoot>
  </table>

  <h6 class="mt-4">Payments</h6>
  <table class="table table-sm">
    <thead><tr><th>Date</th><th>Method</th><th>Reference</th><th>Received By</th><th class="text-end">Amount</th></tr></thead>
    <tbody>
    <?php if (count($payRows) === 0): ?>
      <tr><td colspan="5" class="text-muted">No payments recorded yet — full amount on credit.</td></tr>
    <?php endif; ?>
    <?php foreach ($payRows as $p): ?>
      <tr>
        <td><?= e(date('d M Y H:i', strtotime($p['payment_date']))) ?></td>
        <td><i class="bi bi-<?= $methodIcons[$p['method']] ?? 'cash' ?>"></i> <?= e(ucfirst($p['method'])) ?></td>
        <td><?= e($p['reference'] ?: '—') ?></td>
        <td><?= e($p['received_by']) ?></td>
        <td class="text-end"><?= money($p['amount']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr><td colspan="4" class="text-end">Total Paid</td><td class="text-end"><?= money($totalPaid) ?></td></tr>
      <tr class="<?= $balance > 0.001 && $sale['status']==='completed' ? 'table-danger' : '' ?>">
        <td colspan="4" class="text-end"><strong>Balance Due</strong></td>
        <td class="text-end"><strong><?= money(max(0, $balance)) ?></strong></td></tr>
    </tfoot>
  </table>

  <p class="small text-muted text-center mt-3 mb-0"><strong>OMUKAMBISI LOGISTICS</strong> &middot; Official sales receipt<br>Thank you for your business. Goods once sold are not returnable unless agreed.</p>
</div>

<!-- Actions: add payment / cancel sale (not printed) -->
<div class="row g-3 mt-3 no-print">
  <?php if ($sale['status'] === 'completed' && has_role(['admin','sales'])): ?>
  <div class="col-md-6 mx-auto">
    <div class="card border-primary">
      <div class="card-body">
        <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap"><div><strong><i class="bi bi-send"></i> Send customer invoice</strong><div class="small text-muted">The shared invoice is read-only and always reflects payments already recorded.</div></div><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="share_invoice"><input type="hidden" name="sale_id" value="<?= (int)$sale['sale_id'] ?>"><button class="btn btn-primary"><i class="bi bi-link-45deg"></i> Create or show link</button></form></div>
        <?php if ($showShareLink && $shareUrl): ?><div class="mt-3"><label class="form-label small fw-bold">Secure invoice link</label><div class="input-group"><input id="invoiceShareLink" class="form-control" value="<?= e($shareUrl) ?>" readonly><button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('invoiceShareLink').value).then(()=>this.innerHTML='<i class=\'bi bi-check\'></i> Copied')"><i class="bi bi-clipboard"></i> Copy</button><?php if ($whatsAppUrl): ?><a class="btn btn-success" target="_blank" rel="noopener" href="<?= e($whatsAppUrl) ?>"><i class="bi bi-whatsapp"></i> WhatsApp</a><?php endif; ?><a class="btn btn-outline-primary" href="<?= e($emailUrl) ?>"><i class="bi bi-envelope"></i> Email</a></div><small class="text-muted d-block mt-2">WhatsApp opens with the customer’s saved phone. Email opens a ready message; if no email is saved, choose the recipient there.</small></div><?php endif; ?>
      </div>
    </div>
  </div>
  <?php endif; ?>
  <?php if ($sale['status'] === 'completed' && $balance > 0.001 && has_role(['admin','sales'])): ?>
  <div class="col-md-6 mx-auto">
    <div class="card">
      <div class="card-header bg-white"><strong>Record a Payment</strong> (balance <?= money($balance) ?>)</div>
      <div class="card-body">
        <form method="post" class="row g-2">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="add_payment">
          <input type="hidden" name="sale_id" value="<?= (int)$sale['sale_id'] ?>">
          <div class="col-md-4"><input type="number" step="0.01" min="0.01" max="<?= e($balance) ?>" name="amount" class="form-control" placeholder="Amount" required></div>
          <div class="col-md-3">
            <select name="method" class="form-select">
              <option value="cash">Cash</option><option value="mpesa">M-Pesa</option><option value="bank">Bank</option>
            </select>
          </div>
          <div class="col-md-3"><input name="reference" class="form-control" placeholder="Ref (optional)"></div>
          <div class="col-md-2"><button class="btn btn-success w-100"><i class="bi bi-check"></i></button></div>
        </form>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($sale['status'] === 'completed' && has_role(['admin'])): ?>
  <div class="col-md-6 mx-auto">
    <div class="card border-danger">
      <div class="card-body d-flex justify-content-between align-items-center">
        <span class="text-danger"><i class="bi bi-exclamation-triangle"></i> Cancel this sale (stock will be restored)</span>
        <form method="post" onsubmit="return confirm('Cancel sale <?= e($sale['invoice_no']) ?>? Stock will be restored. This cannot be undone.')">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="cancel_sale">
          <input type="hidden" name="sale_id" value="<?= (int)$sale['sale_id'] ?>">
          <button class="btn btn-danger"><i class="bi bi-x-octagon"></i> Cancel Sale</button>
        </form>
      </div>
    </div>
  </div>
  <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
