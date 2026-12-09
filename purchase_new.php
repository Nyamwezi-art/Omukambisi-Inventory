<?php
/**
 * purchase_new.php — record a purchase from a supplier (stock comes IN).
 * Everything happens inside ONE database transaction:
 * purchase header + line items + stock increase + stock movements.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'storekeeper']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    $reference   = trim($_POST['reference_no'] ?? '');
    $dateRaw     = str_replace('T', ' ', trim($_POST['purchase_date'] ?? ''));
    $p_date      = date('Y-m-d H:i:s', strtotime($dateRaw) ?: time());

    // Build clean line items from the posted arrays
    $prodIds = $_POST['product_id'] ?? [];
    $qtys    = $_POST['quantity'] ?? [];
    $costs   = $_POST['unit_cost'] ?? [];
    $lines   = [];
    foreach ($prodIds as $i => $pid) {
        $pid = (int)$pid;
        $q   = (float)($qtys[$i] ?? 0);
        $c   = (float)($costs[$i] ?? -1);
        if ($pid > 0 && $q > 0 && $c >= 0) {
            // merge duplicate product rows
            if (isset($lines[$pid])) { $lines[$pid]['qty'] += $q; }
            else { $lines[$pid] = ['qty' => $q, 'cost' => $c]; }
        }
    }

    if ($supplier_id <= 0) {
        set_flash('danger', 'Please choose a supplier.');
    } elseif (count($lines) === 0) {
        set_flash('danger', 'Add at least one valid line item (product, quantity and cost).');
    } else {
        $conn->begin_transaction();
        try {
            $total = 0.0;
            $itemsData = [];
            foreach ($lines as $pid => $l) {
                // Lock the product row + confirm it exists and is active
                $ps = $conn->prepare("SELECT product_name, quantity_in_stock FROM products WHERE product_id = ? AND status='active' FOR UPDATE");
                $ps->bind_param('i', $pid);
                $ps->execute();
                $prod = $ps->get_result()->fetch_assoc();
                if (!$prod) throw new Exception("Product ID $pid was not found (or is deactivated).");
                $itemsData[$pid] = ['qty' => $l['qty'], 'cost' => $l['cost'], 'after' => $prod['quantity_in_stock'] + $l['qty']];
                $total += $l['qty'] * $l['cost'];
            }

            $uid = current_user()['user_id'];
            $stmt = $conn->prepare("INSERT INTO purchases (supplier_id, user_id, reference_no, purchase_date, total_amount) VALUES (?,?,?,?,?)");
            $stmt->bind_param('iissd', $supplier_id, $uid, $reference, $p_date, $total);
            $stmt->execute();
            $purchase_id = $conn->insert_id;

            $itemSql  = $conn->prepare("INSERT INTO purchase_items (purchase_id, product_id, quantity, unit_cost, subtotal) VALUES (?,?,?,?,?)");
            $stockSql = $conn->prepare("UPDATE products SET quantity_in_stock = quantity_in_stock + ?, cost_price = ? WHERE product_id = ?");
            $moveSql  = $conn->prepare("INSERT INTO stock_movements (product_id, movement_type, quantity, balance_after, reference_type, reference_id, user_id, notes) VALUES (?, 'in', ?, ?, 'purchase', ?, ?, ?)");

            foreach ($itemsData as $pid => $d) {
                $sub = $d['qty'] * $d['cost'];
                $itemSql->bind_param('iiddd', $purchase_id, $pid, $d['qty'], $d['cost'], $sub);
                $itemSql->execute();

                $stockSql->bind_param('ddi', $d['qty'], $d['cost'], $pid);
                $stockSql->execute();

                $note = 'Stock received from purchase';
                $moveSql->bind_param('iddiis', $pid, $d['qty'], $d['after'], $purchase_id, $uid, $note);
                $moveSql->execute();
            }

            $conn->commit();
            set_flash('success', "Purchase #$purchase_id recorded — stock updated.");
            redirect("purchase_view.php?id=$purchase_id");
        } catch (Throwable $e) {
            $conn->rollback();
            set_flash('danger', 'Purchase could not be saved: ' . e($e->getMessage()));
        }
    }
    redirect('purchase_new.php');
}

$suppliers = $conn->query("SELECT supplier_id, name FROM suppliers WHERE status='active' ORDER BY name");
$products  = $conn->query("SELECT product_id, product_name, sku, unit_of_measure, cost_price FROM products WHERE status='active' ORDER BY product_name");

$page_title = 'New Purchase';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0"><i class="bi bi-box-arrow-in-down"></i> Record Purchase (Stock In)</h3>
  <a href="purchases.php" class="btn btn-outline-secondary"><i class="bi bi-journal-text"></i> Purchase History</a>
</div>

<form method="post" id="purchaseForm">
  <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
<div class="row g-3">
  <div class="col-lg-8">
    <div class="card mb-3">
      <div class="card-header bg-white"><strong>Supplier &amp; Reference</strong></div>
      <div class="card-body row g-3">
        <div class="col-md-6">
          <label class="form-label">Supplier *</label>
          <select name="supplier_id" class="form-select" required>
            <option value="">— choose supplier —</option>
            <?php while ($s = $suppliers->fetch_assoc()): ?>
            <option value="<?= (int)$s['supplier_id'] ?>"><?= e($s['name']) ?></option>
            <?php endwhile; ?>
          </select>
        </div>
        <div class="col-md-3">
          <label class="form-label">Supplier Ref / Receipt No.</label>
          <input name="reference_no" class="form-control" placeholder="e.g. RCP-1042">
        </div>
        <div class="col-md-3">
          <label class="form-label">Date</label>
          <input type="datetime-local" name="purchase_date" class="form-control" value="<?= date('Y-m-d\TH:i') ?>">
        </div>
      </div>
    </div>

    <div class="card">
      <div class="card-header bg-white d-flex justify-content-between">
        <strong>Items Purchased</strong>
        <button type="button" class="btn btn-sm btn-outline-primary" onclick="addRow()"><i class="bi bi-plus-lg"></i> Add Item</button>
      </div>
      <div class="table-responsive">
        <table class="table align-middle mb-0" id="linesTable">
          <thead class="table-light">
            <tr><th style="width:42%">Product</th><th>Quantity</th><th>Unit Cost (KES)</th><th class="text-end">Subtotal</th><th></th></tr>
          </thead>
          <tbody id="linesBody"></tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="card">
      <div class="card-header bg-white"><strong>Summary</strong></div>
      <div class="card-body">
        <div class="d-flex justify-content-between fs-5">
          <span>Total:</span><strong id="grandTotal">KES 0.00</strong>
        </div>
        <hr>
        <p class="small text-muted">Saving this purchase increases stock immediately and logs stock movements.</p>
        <button class="btn btn-success w-100"><i class="bi bi-check-lg"></i> Save Purchase</button>
      </div>
    </div>
  </div>
</div>
</form>

<!-- Row template for JS cloning -->
<template id="rowTpl">
  <tr>
    <td>
      <select name="product_id[]" class="form-select prodSel" required>
        <option value="">— product —</option>
        <?php
        $products->data_seek(0);
        while ($p = $products->fetch_assoc()): ?>
        <option value="<?= (int)$p['product_id'] ?>" data-cost="<?= e($p['cost_price'] + 0) ?>">
          <?= e($p['product_name']) ?> (<?= e($p['sku']) ?>) — per <?= e($p['unit_of_measure']) ?>
        </option>
        <?php endwhile; ?>
      </select>
    </td>
    <td><input type="number" name="quantity[]" class="form-control qtyIn" step="0.01" min="0.01" required></td>
    <td><input type="number" name="unit_cost[]" class="form-control costIn" step="0.01" min="0" required></td>
    <td class="text-end subCell">0.00</td>
    <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="removeRow(this)"><i class="bi bi-x"></i></button></td>
  </tr>
</template>

<script>
const body = document.getElementById('linesBody');
const tpl  = document.getElementById('rowTpl');

function addRow() {
  const row = tpl.content.cloneNode(true);
  body.appendChild(row);
  recalc();
}
function removeRow(btn) {
  btn.closest('tr').remove();
  recalc();
}
function recalc() {
  let total = 0;
  body.querySelectorAll('tr').forEach(tr => {
    const q = parseFloat(tr.querySelector('.qtyIn').value) || 0;
    const c = parseFloat(tr.querySelector('.costIn').value) || 0;
    const sub = q * c;
    tr.querySelector('.subCell').textContent = sub.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
    total += sub;
  });
  document.getElementById('grandTotal').textContent = 'KES ' + total.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
}
body.addEventListener('input', recalc);
// When a product is picked, suggest its latest cost
body.addEventListener('change', e => {
  if (e.target.classList.contains('prodSel')) {
    const cost = e.target.selectedOptions[0]?.dataset.cost;
    if (cost !== undefined) { e.target.closest('tr').querySelector('.costIn').value = cost; recalc(); }
  }
});
addRow(); // start with one empty line
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
