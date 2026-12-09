<?php
/**
 * inventory.php — current stock, low-stock flags, movement history and adjustments.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();
$canAdjust = has_role(['admin', 'storekeeper']);
$canSeeCost = has_role(['admin', 'storekeeper']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canAdjust) {
        http_response_code(403);
        exit('Access denied: your role cannot adjust stock.');
    }
    require_valid_csrf();

    $productId = (int)($_POST['product_id'] ?? 0);
    $mode = $_POST['adjustment_mode'] ?? '';
    $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_FLOAT);
    $reason = trim($_POST['reason'] ?? '');
    if ($productId < 1 || !in_array($mode, ['in', 'out', 'set'], true)
        || $amount === false || $amount < 0 || ($mode !== 'set' && $amount <= 0)
        || $reason === '' || strlen($reason) > 255) {
        set_flash('danger', 'Enter a valid product, adjustment, and reason (up to 255 characters).');
        redirect('inventory.php');
    }

    $conn->begin_transaction();
    try {
        $lock = $conn->prepare("SELECT quantity_in_stock FROM products WHERE product_id=? AND status='active' FOR UPDATE");
        $lock->bind_param('i', $productId);
        $lock->execute();
        $product = $lock->get_result()->fetch_assoc();
        if (!$product) throw new RuntimeException('The selected product could not be found.');

        $before = (float)$product['quantity_in_stock'];
        $after = match ($mode) {
            'in' => $before + (float)$amount,
            'out' => $before - (float)$amount,
            default => (float)$amount,
        };
        $delta = $after - $before;
        if ($after < 0) throw new RuntimeException('The adjustment cannot reduce stock below zero.');
        if (abs($delta) < 0.000001) throw new RuntimeException('The adjustment does not change the current stock.');

        $update = $conn->prepare("UPDATE products SET quantity_in_stock=? WHERE product_id=?");
        $update->bind_param('di', $after, $productId);
        $update->execute();

        $uid = (int)current_user()['user_id'];
        $movement = $conn->prepare(
            "INSERT INTO stock_movements (product_id, movement_type, quantity, balance_after,
             reference_type, reference_id, user_id, notes)
             VALUES (?, 'adjustment', ?, ?, 'adjustment', 0, ?, ?)"
        );
        $movement->bind_param('iddis', $productId, $delta, $after, $uid, $reason);
        $movement->execute();
        $conn->commit();
        set_flash('success', 'Stock adjusted and movement history updated.');
    } catch (Throwable $e) {
        $conn->rollback();
        set_flash('danger', $e instanceof RuntimeException ? $e->getMessage() : 'The stock adjustment could not be saved.');
    }
    redirect('inventory.php');
}

$qValue = $_GET['q'] ?? '';
$q = is_string($qValue) ? trim($qValue) : '';
$lowOnly = ($_GET['low'] ?? '') === '1';
$productWhere = [];
$productTypes = '';
$productParams = [];
if ($q !== '') {
    $productWhere[] = '(p.product_name LIKE ? OR p.sku LIKE ?)';
    $productTypes .= 'ss';
    $productParams[] = "%$q%";
    $productParams[] = "%$q%";
}
if ($lowOnly) $productWhere[] = "p.status='active' AND p.quantity_in_stock <= p.reorder_level";
$productSql = "SELECT p.product_id, p.product_name, p.sku, p.unit_of_measure,
                      p.quantity_in_stock, p.reorder_level, p.cost_price, p.status,
                      c.category_name
               FROM products p JOIN categories c ON c.category_id=p.category_id"
             . ($productWhere ? ' WHERE ' . implode(' AND ', $productWhere) : '')
             . " ORDER BY (p.status='active') DESC, p.product_name";
$productStmt = $conn->prepare($productSql);
if ($productTypes !== '') $productStmt->bind_param($productTypes, ...$productParams);
$productStmt->execute();
$products = $productStmt->get_result()->fetch_all(MYSQLI_ASSOC);

$movementProduct = (int)($_GET['product'] ?? 0);
$movementTypes = '';
$movementParams = [];
$movementWhere = '';
if ($movementProduct > 0) {
    $movementWhere = 'WHERE m.product_id=?';
    $movementTypes = 'i';
    $movementParams[] = $movementProduct;
}
$movementSql = "SELECT m.*, p.product_name, p.sku, u.full_name
                FROM stock_movements m
                JOIN products p ON p.product_id=m.product_id
                JOIN users u ON u.user_id=m.user_id
                $movementWhere
                ORDER BY m.movement_date DESC, m.movement_id DESC LIMIT 100";
$movementStmt = $conn->prepare($movementSql);
if ($movementTypes !== '') $movementStmt->bind_param($movementTypes, ...$movementParams);
$movementStmt->execute();
$movements = $movementStmt->get_result()->fetch_all(MYSQLI_ASSOC);

$page_title = 'Stock Levels';
include __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div><h3 class="mb-1"><i class="bi bi-clipboard-data"></i> Stock Levels</h3><p class="text-muted mb-0">Current quantities, reorder alerts, and stock movement history.</p></div>
  <?php if ($canAdjust): ?><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#adjustModal" style="background:var(--omuk-blue);border-color:var(--omuk-blue)"><i class="bi bi-sliders"></i> Adjust Stock</button><?php endif; ?>
</div>

<form method="get" class="row g-2 mb-3 no-print">
  <div class="col-md-5"><input class="form-control" name="q" value="<?= e($q) ?>" placeholder="Search product or SKU"></div>
  <div class="col-auto form-check align-self-center ms-2"><input class="form-check-input" type="checkbox" name="low" value="1" id="lowOnly" <?= $lowOnly ? 'checked' : '' ?>><label class="form-check-label" for="lowOnly">Low stock only</label></div>
  <div class="col-auto"><button class="btn btn-outline-primary"><i class="bi bi-funnel"></i> Filter</button> <a class="btn btn-outline-secondary" href="inventory.php">Clear</a></div>
</form>

<div class="card mb-4"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
  <thead class="table-light"><tr><th>Product</th><th>Category</th><th>Unit</th><th class="text-end">On hand</th><th class="text-end">Reorder at</th><?php if ($canSeeCost): ?><th class="text-end">Stock value</th><?php endif; ?><th>Status</th><th class="no-print"></th></tr></thead>
  <tbody>
  <?php if (!$products): ?><tr><td colspan="<?= $canSeeCost ? 8 : 7 ?>" class="text-center text-muted py-4">No products found.</td></tr><?php endif; ?>
  <?php foreach ($products as $p): $isLow = $p['status'] === 'active' && (float)$p['quantity_in_stock'] <= (float)$p['reorder_level']; ?>
  <tr class="<?= $isLow ? 'row-low-stock' : '' ?> <?= $p['status'] === 'inactive' ? 'text-muted' : '' ?>">
    <td><strong><?= e($p['product_name']) ?></strong><br><small class="text-muted">SKU <?= e($p['sku']) ?></small><?php if ($isLow): ?> <span class="badge bg-danger">LOW</span><?php endif; ?></td>
    <td><?= e($p['category_name']) ?></td><td><?= e($p['unit_of_measure']) ?></td>
    <td class="text-end fw-semibold"><?= e($p['quantity_in_stock'] + 0) ?></td><td class="text-end"><?= e($p['reorder_level'] + 0) ?></td>
    <?php if ($canSeeCost): ?><td class="text-end"><?= money((float)$p['quantity_in_stock'] * (float)$p['cost_price']) ?></td><?php endif; ?>
    <td><span class="badge bg-<?= $p['status'] === 'active' ? 'success' : 'secondary' ?>"><?= e(ucfirst($p['status'])) ?></span></td>
    <td class="text-end no-print"><a href="inventory.php?product=<?= (int)$p['product_id'] ?>#movements" class="btn btn-sm btn-outline-secondary">History</a></td>
  </tr><?php endforeach; ?>
  </tbody></table></div></div>

<div id="movements" class="d-flex justify-content-between align-items-center mb-2"><h4 class="mb-0">Recent Stock Movements</h4><button class="btn btn-sm btn-outline-secondary no-print" onclick="window.print()"><i class="bi bi-printer"></i> Print</button></div>
<div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Date</th><th>Product</th><th>Movement</th><th class="text-end">Change</th><th class="text-end">Balance after</th><th>Reason / reference</th><th>Recorded by</th></tr></thead><tbody>
<?php if (!$movements): ?><tr><td colspan="7" class="text-center text-muted py-4">No stock movements found.</td></tr><?php endif; ?>
<?php foreach ($movements as $m): $qty = (float)$m['quantity']; ?>
<tr><td><?= e(date('d M Y H:i', strtotime($m['movement_date']))) ?></td><td><?= e($m['product_name']) ?><br><small class="text-muted"><?= e($m['sku']) ?></small></td>
<td><?= e(ucfirst($m['movement_type'])) ?></td><td class="text-end <?= $qty < 0 ? 'text-danger' : 'text-success' ?>"><?= $qty > 0 ? '+' : '' ?><?= e($qty) ?></td><td class="text-end"><?= e($m['balance_after'] + 0) ?></td>
<td><?= e($m['notes'] ?: ($m['reference_type'] . ' #' . $m['reference_id'])) ?></td><td><?= e($m['full_name']) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div></div>

<?php if ($canAdjust): ?>
<div class="modal fade no-print" id="adjustModal" tabindex="-1"><div class="modal-dialog"><form method="post" class="modal-content">
  <div class="modal-header"><h5 class="modal-title">Adjust Stock</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <div class="mb-3"><label class="form-label">Product</label><select class="form-select" name="product_id" required><option value="">Choose a product</option><?php foreach ($products as $p): if ($p['status'] !== 'active') continue; ?><option value="<?= (int)$p['product_id'] ?>"><?= e($p['product_name'] . ' — ' . $p['sku'] . ' (on hand: ' . ($p['quantity_in_stock'] + 0) . ')') ?></option><?php endforeach; ?></select></div>
    <div class="mb-3"><label class="form-label">Adjustment type</label><select class="form-select" name="adjustment_mode" required><option value="in">Add quantity</option><option value="out">Remove quantity</option><option value="set">Set physical count</option></select></div>
    <div class="mb-3"><label class="form-label">Quantity / physical count</label><input class="form-control" type="number" step="0.01" min="0" name="amount" required></div>
    <div><label class="form-label">Reason *</label><textarea class="form-control" name="reason" maxlength="255" required placeholder="For example: damaged stock or stock-take correction"></textarea></div>
  </div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save Adjustment</button></div>
</form></div></div>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
