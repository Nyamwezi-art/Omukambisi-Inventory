<?php
/**
 * sale_new.php — record a customer sale (stock goes OUT).
 * One DB transaction: invoice number + sale header + items + stock decrease
 * + movements + first payment. Prices are ALWAYS taken from the database
 * (never from the browser) so a manipulated page cannot change prices.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'sales']);

$requestedInquiryId = (int)($_GET['inquiry_id'] ?? $_POST['inquiry_id'] ?? 0);
$inquiry = null;
$prefillLines = [];
if ($requestedInquiryId > 0) {
    $inquiryStmt = $conn->prepare("SELECT * FROM customer_inquiries WHERE inquiry_id=? AND status='confirmed'");
    $inquiryStmt->bind_param('i', $requestedInquiryId);
    $inquiryStmt->execute();
    $inquiry = $inquiryStmt->get_result()->fetch_assoc();
    if ($inquiry) {
        $lineStmt = $conn->prepare('SELECT product_id, quantity FROM customer_inquiry_items WHERE inquiry_id=?');
        $lineStmt->bind_param('i', $requestedInquiryId);
        $lineStmt->execute();
        $prefillLines = $lineStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $customer_id = (int)($_POST['customer_id'] ?? 0);        // 0 = walk-in
    $pay_amount  = (float)($_POST['amount_paid'] ?? 0);
    $pay_method  = $_POST['method'] ?? 'cash';
    $pay_ref     = trim($_POST['reference'] ?? '');

    $prodIds = $_POST['product_id'] ?? [];
    $qtys    = $_POST['quantity'] ?? [];

    // Merge duplicate product rows
    $lines = [];
    foreach ($prodIds as $i => $pid) {
        $pid = (int)$pid;
        $q   = (float)($qtys[$i] ?? 0);
        if ($pid > 0 && $q > 0) {
            if (isset($lines[$pid])) $lines[$pid] += $q; else $lines[$pid] = $q;
        }
    }

    if (count($lines) === 0) {
        set_flash('danger', 'Add at least one product with a quantity.');
    } elseif (!in_array($pay_method, ['cash', 'mpesa', 'bank'], true)) {
        set_flash('danger', 'Invalid payment method.');
    } else {
        $conn->begin_transaction();
        try {
            $grossTotal = 0.0;
            $itemsData = [];
            foreach ($lines as $pid => $q) {
                // Lock each product row: check it is sellable and has enough stock
                $ps = $conn->prepare(
                    "SELECT product_name, unit_price, quantity_in_stock FROM products
                     WHERE product_id = ? AND status='active' FOR UPDATE");
                $ps->bind_param('i', $pid);
                $ps->execute();
                $prod = $ps->get_result()->fetch_assoc();
                if (!$prod) throw new Exception("A selected product no longer exists or is deactivated.");
                if ($q > (float)$prod['quantity_in_stock']) {
                    throw new Exception("Not enough stock for \"{$prod['product_name']}\" — only "
                        . ($prod['quantity_in_stock'] + 0) . " available, you asked for " . ($q + 0) . ".");
                }
                $price = (float)$prod['unit_price'];           // authoritative VAT-inclusive price
                $lineTotal = round($q * $price, 2);
                $itemsData[$pid] = [
                    'qty' => $q,
                    'price' => $price,
                    'subtotal' => $lineTotal,
                    'after' => $prod['quantity_in_stock'] - $q,
                ];
                $grossTotal += $lineTotal;
            }

            // Product prices already include VAT: extract the tax from the customer total.
            $total    = round($grossTotal, 2);
            $subtotal = round($total / (1 + VAT_RATE), 2);
            $vat      = round($total - $subtotal, 2);

            if ($pay_amount < 0 || $pay_amount > $total + 0.001) {
                throw new Exception('Amount paid cannot exceed the sale total of ' . money($total) . '.');
            }

            $uid    = current_user()['user_id'];
            $inv    = generate_invoice_no($conn);
            $shareToken = bin2hex(random_bytes(20));
            $custId = $customer_id > 0 ? $customer_id : null;

            // A confirmed inquiry becomes a named customer on its first completed sale.
            if ($inquiry) {
                $findCustomer = $conn->prepare('SELECT customer_id FROM customers WHERE phone=? LIMIT 1');
                $findCustomer->bind_param('s', $inquiry['phone']);
                $findCustomer->execute();
                $existingCustomer = $findCustomer->get_result()->fetch_assoc();
                if ($existingCustomer) {
                    $custId = (int)$existingCustomer['customer_id'];
                } else {
                    $createCustomer = $conn->prepare('INSERT INTO customers (name, phone, email, address) VALUES (?,?,?,?)');
                    $inquiryName = $inquiry['customer_name'];
                    $inquiryPhone = $inquiry['phone'];
                    $inquiryEmail = $inquiry['email'];
                    $inquiryLocation = $inquiry['delivery_location'];
                    $createCustomer->bind_param('ssss', $inquiryName, $inquiryPhone, $inquiryEmail, $inquiryLocation);
                    $createCustomer->execute();
                    $custId = $conn->insert_id;
                }
            }

            $stmt = $conn->prepare(
                "INSERT INTO sales (invoice_no, customer_id, user_id, subtotal, vat_amount, total_amount, vat_inclusive, share_token)
                 VALUES (?,?,?,?,?,?,1,?)");
            $stmt->bind_param('siiddds', $inv, $custId, $uid, $subtotal, $vat, $total, $shareToken);
            $stmt->execute();
            $sale_id = $conn->insert_id;

            $itemSql  = $conn->prepare("INSERT INTO sale_items (sale_id, product_id, quantity, unit_price, subtotal) VALUES (?,?,?,?,?)");
            $stockSql = $conn->prepare("UPDATE products SET quantity_in_stock = quantity_in_stock - ? WHERE product_id = ?");
            $moveSql  = $conn->prepare("INSERT INTO stock_movements (product_id, movement_type, quantity, balance_after, reference_type, reference_id, user_id, notes) VALUES (?, 'out', ?, ?, 'sale', ?, ?, ?)");

            foreach ($itemsData as $pid => $d) {
                $sub = $d['subtotal'];
                $itemSql->bind_param('iiddd', $sale_id, $pid, $d['qty'], $d['price'], $sub);
                $itemSql->execute();

                $stockSql->bind_param('di', $d['qty'], $pid);
                $stockSql->execute();

                $note = "Sold on invoice $inv";
                $moveSql->bind_param('iddiis', $pid, $d['qty'], $d['after'], $sale_id, $uid, $note);
                $moveSql->execute();
            }

            // First payment (may be 0 for a fully-credit sale)
            if ($pay_amount > 0) {
                $pay = $conn->prepare("INSERT INTO payments (sale_id, amount, method, reference, received_by) VALUES (?,?,?,?,?)");
                $pay->bind_param('idssi', $sale_id, $pay_amount, $pay_method, $pay_ref, $uid);
                $pay->execute();
            }
            recalc_payment_status($conn, $sale_id);

            if ($inquiry) {
                $convert = $conn->prepare("UPDATE customer_inquiries SET status='converted', handled_by=?, sale_id=? WHERE inquiry_id=? AND status='confirmed'");
                $convert->bind_param('iii', $uid, $sale_id, $requestedInquiryId);
                $convert->execute();
                if ($convert->affected_rows !== 1) throw new Exception('This inquiry was already converted. Refresh the inquiry list.');
            }

            $conn->commit();
            set_flash('success', "Sale recorded — Invoice $inv");
            redirect("sale_view.php?id=$sale_id");
        } catch (Throwable $e) {
            $conn->rollback();
            set_flash('danger', $e->getMessage());
        }
    }
    redirect('sale_new.php');
}

$customers = $conn->query("SELECT customer_id, name, phone FROM customers WHERE status='active' ORDER BY name");
$products  = $conn->query("SELECT product_id, product_name, sku, unit_of_measure, unit_price, quantity_in_stock FROM products WHERE status='active' ORDER BY product_name");

$page_title = 'New Sale';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0"><i class="bi bi-cart-plus"></i> Record a Sale</h3>
  <a href="sales.php" class="btn btn-outline-secondary"><i class="bi bi-receipt"></i> Sales History</a>
</div>

<?php if ($requestedInquiryId > 0 && !$inquiry): ?>
<div class="alert alert-warning">This inquiry is not confirmed or was already converted. Open it from <a href="inquiries.php">Orders &amp; Inquiries</a>.</div>
<?php elseif ($inquiry): ?>
<div class="alert alert-info"><i class="bi bi-chat-square-text"></i> Creating a sale from inquiry #<?= (int)$requestedInquiryId ?> for <strong><?= e($inquiry['customer_name']) ?></strong>. The customer and requested items are filled in below.</div>
<?php endif; ?>

<form method="post" id="saleForm" onsubmit="return validateSale()">
<input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
<?php if ($inquiry): ?><input type="hidden" name="inquiry_id" value="<?= (int)$requestedInquiryId ?>"><?php endif; ?>
<div class="row g-3">
  <div class="col-lg-8">
    <div class="card mb-3">
      <div class="card-header bg-white"><strong>Customer</strong></div>
      <div class="card-body">
        <select name="customer_id" class="form-select">
          <option value="0">Walk-in Customer (no name recorded)</option>
          <?php while ($c = $customers->fetch_assoc()): ?>
          <option value="<?= (int)$c['customer_id'] ?>"><?= e($c['name']) ?><?= $c['phone'] ? ' — ' . e($c['phone']) : '' ?></option>
          <?php endwhile; ?>
        </select>
        <small class="text-muted">Missing customer? Add them under <a href="customers.php">Customers</a> first.</small>
      </div>
    </div>

    <div class="card">
      <div class="card-header bg-white d-flex justify-content-between">
        <strong>Items Sold</strong>
        <button type="button" class="btn btn-sm btn-outline-primary" onclick="addRow()"><i class="bi bi-plus-lg"></i> Add Item</button>
      </div>
      <div class="table-responsive">
        <table class="table align-middle mb-0">
          <thead class="table-light">
            <tr><th style="width:40%">Product</th><th class="text-end">Available</th><th>Qty</th><th class="text-end">Price (incl. VAT)</th><th class="text-end">Line total (incl. VAT)</th><th></th></tr>
          </thead>
          <tbody id="linesBody"></tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="card mb-3">
      <div class="card-header bg-white"><strong>Totals</strong></div>
      <div class="card-body">
        <div class="d-flex justify-content-between"><span>Subtotal before VAT:</span><strong id="subOut">KES 0.00</strong></div>
        <div class="d-flex justify-content-between"><span>VAT included (16%):</span><strong id="vatOut">KES 0.00</strong></div>
        <hr>
        <div class="d-flex justify-content-between fs-5"><span>TOTAL (incl. VAT):</span><strong id="totOut">KES 0.00</strong></div>
      </div>
    </div>

    <div class="card">
      <div class="card-header bg-white"><strong>Payment Received Now</strong></div>
      <div class="card-body">
        <div class="mb-2">
          <label class="form-label">Amount paid (KES)</label>
          <input type="number" step="0.01" min="0" name="amount_paid" id="paidIn" class="form-control" value="0">
          <div class="form-text">Enter 0 for a full credit sale, or part of the total for a deposit.</div>
        </div>
        <div class="mb-2">
          <label class="form-label">Method</label>
          <div class="btn-group w-100" role="group">
            <input type="radio" class="btn-check" name="method" id="m_cash" value="cash" checked>
            <label class="btn btn-outline-success" for="m_cash"><i class="bi bi-cash"></i> Cash</label>
            <input type="radio" class="btn-check" name="method" id="m_mpesa" value="mpesa">
            <label class="btn btn-outline-success" for="m_mpesa"><i class="bi bi-phone"></i> M-Pesa</label>
            <input type="radio" class="btn-check" name="method" id="m_bank" value="bank">
            <label class="btn btn-outline-success" for="m_bank"><i class="bi bi-bank"></i> Bank</label>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label">Reference (e.g. M-Pesa code)</label>
          <input name="reference" class="form-control" placeholder="optional">
        </div>
        <div class="d-flex justify-content-between mb-3">
          <span>Balance after this payment:</span><strong id="balOut" class="text-danger">KES 0.00</strong>
        </div>
        <button class="btn btn-success w-100 btn-lg"><i class="bi bi-check-lg"></i> Complete Sale</button>
      </div>
    </div>
  </div>
</div>
</form>

<template id="rowTpl">
  <tr>
    <td>
      <select name="product_id[]" class="form-select prodSel" required>
        <option value="">— product —</option>
        <?php
        $products->data_seek(0);
        while ($p = $products->fetch_assoc()): ?>
        <option value="<?= (int)$p['product_id'] ?>"
                data-price="<?= e($p['unit_price'] + 0) ?>"
                data-stock="<?= e($p['quantity_in_stock'] + 0) ?>"
                data-unit="<?= e($p['unit_of_measure']) ?>"
                <?= $p['quantity_in_stock'] <= 0 ? 'disabled' : '' ?>>
          <?= e($p['product_name']) ?> (<?= e($p['sku']) ?>)<?= $p['quantity_in_stock'] <= 0 ? ' — OUT OF STOCK' : '' ?>
        </option>
        <?php endwhile; ?>
      </select>
    </td>
    <td class="text-end stockCell text-muted">—</td>
    <td><input type="number" name="quantity[]" class="form-control qtyIn" step="0.01" min="0.01" required></td>
    <td class="text-end priceCell">0.00</td>
    <td class="text-end subCell">0.00</td>
    <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="removeRow(this)"><i class="bi bi-x"></i></button></td>
  </tr>
</template>

<script>
const VAT = <?= VAT_RATE ?>;
const inquiryLines = <?= json_encode($prefillLines, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const body = document.getElementById('linesBody');
const tpl  = document.getElementById('rowTpl');
const fmt  = n => 'KES ' + n.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});

function addRow()   { body.appendChild(tpl.content.cloneNode(true)); recalc(); }
function removeRow(b){ b.closest('tr').remove(); recalc(); }

function recalc() {
  let grossTotal = 0;
  body.querySelectorAll('tr').forEach(tr => {
    const sel = tr.querySelector('.prodSel');
    const opt = sel.selectedOptions[0];
    const price = parseFloat(opt?.dataset.price) || 0;
    const stock = parseFloat(opt?.dataset.stock);
    tr.querySelector('.priceCell').textContent = price.toLocaleString(undefined,{minimumFractionDigits:2});
    tr.querySelector('.stockCell').textContent = isNaN(stock) ? '—' : stock + ' ' + (opt?.dataset.unit || '');
    const qty = parseFloat(tr.querySelector('.qtyIn').value) || 0;
    const sub = Math.round(qty * price * 100) / 100;
    tr.querySelector('.subCell').textContent = sub.toLocaleString(undefined,{minimumFractionDigits:2, maximumFractionDigits:2});
    grossTotal += sub;
  });
  grossTotal = Math.round(grossTotal * 100) / 100;
  const subtotal = Math.round((grossTotal / (1 + VAT)) * 100) / 100;
  const vat = Math.round((grossTotal - subtotal) * 100) / 100;
  const total = grossTotal;
  const paid  = parseFloat(document.getElementById('paidIn').value) || 0;
  document.getElementById('subOut').textContent = fmt(subtotal);
  document.getElementById('vatOut').textContent = fmt(vat);
  document.getElementById('totOut').textContent = fmt(total);
  document.getElementById('balOut').textContent = fmt(Math.max(0, total - paid));
}

function validateSale() {
  // Friendly client-side check (server re-validates everything again)
  let ok = true;
  body.querySelectorAll('tr').forEach(tr => {
    const opt = tr.querySelector('.prodSel').selectedOptions[0];
    const qty = parseFloat(tr.querySelector('.qtyIn').value) || 0;
    if (opt && parseFloat(opt.dataset.stock) < qty) ok = false;
  });
  if (!ok) alert('One of the quantities is higher than the available stock. Please correct it.');
  return ok;
}

document.getElementById('paidIn').addEventListener('input', recalc);
body.addEventListener('input', recalc);
body.addEventListener('change', recalc);
if (inquiryLines.length) {
  inquiryLines.forEach(line => {
    addRow();
    const row = body.lastElementChild;
    row.querySelector('.prodSel').value = String(line.product_id);
    row.querySelector('.qtyIn').value = Number(line.quantity);
  });
  recalc();
} else {
  addRow();
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
