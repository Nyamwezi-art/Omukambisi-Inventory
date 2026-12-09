<?php
/**
 * products.php — product list, search/filter, add, edit, activate/deactivate.
 * All roles may view (sales need to check availability/prices);
 * only Admin and Storekeeper may modify.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();
$canManage = has_role(['admin', 'storekeeper']);

// ---------- Handle form submissions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Server-side role enforcement (never trust hidden buttons alone!)
    if (!$canManage) {
        http_response_code(403);
        exit('Access denied: your role cannot modify products.');
    }
    require_valid_csrf();

    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id       = (int)($_POST['product_id'] ?? 0);
        $name     = trim($_POST['product_name'] ?? '');
        $sku      = strtoupper(trim($_POST['sku'] ?? ''));
        $category = (int)($_POST['category_id'] ?? 0);
        $unit     = trim($_POST['unit_of_measure'] ?? '');
        $price    = (float)($_POST['unit_price'] ?? -1);
        $cost     = (float)($_POST['cost_price'] ?? -1);
        $reorder  = (float)($_POST['reorder_level'] ?? -1);
        $opening  = max(0, (float)($_POST['opening_qty'] ?? 0));

        if ($name === '' || $sku === '' || $category <= 0 || $unit === ''
            || $price < 0 || $cost < 0 || $reorder < 0) {
            set_flash('danger', 'Please fill all required fields with valid values (numbers may not be negative).');
            redirect('products.php');
        }

        if ($id > 0) {
            // ---- Update existing product ----
            $stmt = $conn->prepare(
                "UPDATE products SET product_name=?, sku=?, category_id=?, unit_of_measure=?,
                 unit_price=?, cost_price=?, reorder_level=? WHERE product_id=?");
            $stmt->bind_param('ssisdddi', $name, $sku, $category, $unit, $price, $cost, $reorder, $id);
            if ($stmt->execute()) {
                set_flash('success', "Product \"$name\" updated.");
            } elseif ($conn->errno === 1062) {
                set_flash('danger', "A product with SKU \"$sku\" already exists.");
            } else {
                set_flash('danger', 'Could not update product. Please try again.');
            }
        } else {
            // ---- Create new product (+ optional opening stock) in ONE transaction ----
            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare(
                    "INSERT INTO products (product_name, sku, category_id, unit_of_measure,
                     unit_price, cost_price, quantity_in_stock, reorder_level)
                     VALUES (?,?,?,?,?,?,?,?)");
                $stmt->bind_param('ssisdddd', $name, $sku, $category, $unit, $price, $cost, $opening, $reorder);
                $stmt->execute();
                $newId = $conn->insert_id;

                if ($opening > 0) {
                    $uid = current_user()['user_id'];
                    $note = 'Opening stock on product registration';
                    $mv = $conn->prepare(
                        "INSERT INTO stock_movements (product_id, movement_type, quantity, balance_after,
                         reference_type, reference_id, user_id, notes) VALUES (?, 'in', ?, ?, 'adjustment', 0, ?, ?)");
                    $mv->bind_param('iddis', $newId, $opening, $opening, $uid, $note);
                    $mv->execute();
                }
                $conn->commit();
                set_flash('success', "Product \"$name\" registered successfully.");
            } catch (Throwable $e) {
                $conn->rollback();
                set_flash('danger', $conn->errno === 1062
                    ? "A product with SKU \"$sku\" already exists."
                    : 'Could not save product. Please try again.');
            }
        }
    } elseif ($action === 'toggle') {
        // Activate / deactivate (we deactivate instead of deleting to protect history)
        $id = (int)($_POST['product_id'] ?? 0);
        $product = $conn->query("SELECT product_name, status FROM products WHERE product_id=$id")->fetch_assoc();
        if ($product) {
            $nextStatus = $product['status'] === 'active' ? 'inactive' : 'active';
            $conn->query("UPDATE products SET status='$nextStatus' WHERE product_id=$id");
            $verb = $nextStatus === 'inactive' ? 'deactivated' : 'reactivated';
            record_accountability_event($conn, $verb, 'product', $id, "Product \"{$product['product_name']}\" was $verb.", $nextStatus === 'inactive', 'products.php');
            set_flash('success', 'Product status changed.');
        }
    }
    redirect('products.php');
}

// ---------- Filters ----------
$q   = trim($_GET['q'] ?? '');
$cat = (int)($_GET['category'] ?? 0);

$where = []; $types = ''; $params = [];
if ($q !== '') {
    $where[] = '(p.product_name LIKE ? OR p.sku LIKE ?)';
    $types  .= 'ss';
    $params[] = "%$q%"; $params[] = "%$q%";
}
if ($cat > 0) {
    $where[] = 'p.category_id = ?';
    $types  .= 'i';
    $params[] = $cat;
}
$sql = "SELECT p.*, c.category_name FROM products p
        JOIN categories c ON c.category_id = p.category_id"
     . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
     . " ORDER BY p.status = 'active' DESC, p.product_name";
$stmt = $conn->prepare($sql);
if ($types !== '') $stmt->bind_param($types, ...$params);
$stmt->execute();
$products = $stmt->get_result();

$categories = $conn->query("SELECT * FROM categories ORDER BY category_name");

$page_title = 'Products';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0"><i class="bi bi-box-seam"></i> Products</h3>
  <?php if ($canManage): ?>
  <button class="btn btn-primary" onclick="openAdd()" style="background:var(--omuk-blue);border-color:var(--omuk-blue)">
    <i class="bi bi-plus-lg"></i> New Product
  </button>
  <?php endif; ?>
</div>

<!-- Search / filter bar -->
<form class="row g-2 mb-3" method="get">
  <div class="col-md-5">
    <input type="text" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search by product name or SKU…">
  </div>
  <div class="col-md-4">
    <select name="category" class="form-select">
      <option value="0">All categories</option>
      <?php while ($c = $categories->fetch_assoc()): ?>
      <option value="<?= (int)$c['category_id'] ?>" <?= $cat === (int)$c['category_id'] ? 'selected' : '' ?>>
        <?= e($c['category_name']) ?></option>
      <?php endwhile; ?>
    </select>
  </div>
  <div class="col-md-3">
    <button class="btn btn-outline-primary"><i class="bi bi-search"></i> Filter</button>
    <a href="products.php" class="btn btn-outline-secondary">Clear</a>
  </div>
</form>

<div class="card">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr>
          <th>Product</th><th>Category</th><th>Unit</th>
          <th class="text-end">Selling Price (incl. VAT)</th>
          <?php if ($canManage): ?><th class="text-end">Cost</th><?php endif; ?>
          <th class="text-end">In Stock</th><th>Status</th>
          <?php if ($canManage): ?><th class="text-end">Actions</th><?php endif; ?>
        </tr>
      </thead>
      <tbody>
      <?php if ($products->num_rows === 0): ?>
        <tr><td colspan="8" class="text-center text-muted py-4">No products found.</td></tr>
      <?php endif; ?>
      <?php while ($p = $products->fetch_assoc()):
        $low = $p['status'] === 'active' && $p['quantity_in_stock'] <= $p['reorder_level']; ?>
        <tr class="<?= $p['status'] === 'inactive' ? 'text-muted' : '' ?> <?= $low ? 'row-low-stock' : '' ?>">
          <td>
            <strong><?= e($p['product_name']) ?></strong>
            <?php if ($low): ?><span class="badge bg-danger ms-1">LOW STOCK</span><?php endif; ?>
            <br><small class="text-muted">SKU: <?= e($p['sku']) ?></small>
          </td>
          <td><?= e($p['category_name']) ?></td>
          <td><?= e($p['unit_of_measure']) ?></td>
          <td class="text-end"><?= money($p['unit_price']) ?></td>
          <?php if ($canManage): ?><td class="text-end"><?= money($p['cost_price']) ?></td><?php endif; ?>
          <td class="text-end">
            <strong><?= e($p['quantity_in_stock'] + 0) ?></strong>
            <br><small class="text-muted">reorder at <?= e($p['reorder_level'] + 0) ?></small>
          </td>
          <td><span class="badge bg-<?= $p['status'] === 'active' ? 'success' : 'secondary' ?>"><?= e(ucfirst($p['status'])) ?></span></td>
          <?php if ($canManage): ?>
          <td class="text-end text-nowrap">
            <button class="btn btn-sm btn-outline-primary" onclick="openEdit(this)"
              data-id="<?= (int)$p['product_id'] ?>"
              data-name="<?= e($p['product_name']) ?>"
              data-sku="<?= e($p['sku']) ?>"
              data-cat="<?= (int)$p['category_id'] ?>"
              data-unit="<?= e($p['unit_of_measure']) ?>"
              data-price="<?= e($p['unit_price'] + 0) ?>"
              data-cost="<?= e($p['cost_price'] + 0) ?>"
              data-reorder="<?= e($p['reorder_level'] + 0) ?>">
              <i class="bi bi-pencil"></i></button>
            <form method="post" class="d-inline" onsubmit="return confirm('Change status of <?= e(addslashes($p['product_name'])) ?>?')">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="product_id" value="<?= (int)$p['product_id'] ?>">
              <button class="btn btn-sm btn-outline-<?= $p['status'] === 'active' ? 'warning' : 'success' ?>" title="<?= $p['status'] === 'active' ? 'Deactivate' : 'Activate' ?>">
                <i class="bi bi-<?= $p['status'] === 'active' ? 'pause-circle' : 'play-circle' ?>"></i></button>
            </form>
          </td>
          <?php endif; ?>
        </tr>
      <?php endwhile; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Add / Edit modal -->
<div class="modal fade" id="productModal" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <form class="modal-content" method="post">
      <div class="modal-header">
        <h5 class="modal-title" id="modalTitle">New Product</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="product_id" id="f_id" value="0">
        <div class="row g-3">
          <div class="col-md-8">
            <label class="form-label">Product Name *</label>
            <input name="product_name" id="f_name" class="form-control" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">SKU *</label>
            <input name="sku" id="f_sku" class="form-control" required placeholder="e.g. CEM-003">
          </div>
          <div class="col-md-6">
            <label class="form-label">Category *</label>
            <select name="category_id" id="f_cat" class="form-select" required>
              <option value="">— choose —</option>
              <?php
              $cats2 = $conn->query("SELECT * FROM categories ORDER BY category_name");
              while ($c = $cats2->fetch_assoc()): ?>
              <option value="<?= (int)$c['category_id'] ?>"><?= e($c['category_name']) ?></option>
              <?php endwhile; ?>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label">Unit of Measure * (bag, piece, kg, sheet…)</label>
            <input name="unit_of_measure" id="f_unit" class="form-control" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">Selling Price (KES, VAT included) *</label>
            <input type="number" step="0.01" min="0" name="unit_price" id="f_price" class="form-control" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">Latest Cost (KES) *</label>
            <input type="number" step="0.01" min="0" name="cost_price" id="f_cost" class="form-control" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">Reorder Level *</label>
            <input type="number" step="0.01" min="0" name="reorder_level" id="f_reorder" class="form-control" required>
          </div>
          <div class="col-md-4" id="openingWrap">
            <label class="form-label">Opening Stock (qty)</label>
            <input type="number" step="0.01" min="0" name="opening_qty" id="f_opening" class="form-control" value="0">
            <small class="text-muted">Recorded as an opening-stock movement.</small>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary" style="background:var(--omuk-blue);border-color:var(--omuk-blue)">
          <i class="bi bi-save"></i> Save Product</button>
      </div>
    </form>
  </div>
</div>

<script>
const productModal = new bootstrap.Modal(document.getElementById('productModal'));
function openAdd() {
  document.getElementById('modalTitle').textContent = 'New Product';
  document.getElementById('f_id').value = 0;
  ['f_name','f_sku','f_unit','f_price','f_cost','f_reorder'].forEach(id => document.getElementById(id).value = '');
  document.getElementById('f_cat').value = '';
  document.getElementById('f_opening').value = 0;
  document.getElementById('openingWrap').style.display = 'block';
  productModal.show();
}
function openEdit(btn) {
  const d = btn.dataset;
  document.getElementById('modalTitle').textContent = 'Edit Product';
  document.getElementById('f_id').value = d.id;
  document.getElementById('f_name').value = d.name;
  document.getElementById('f_sku').value = d.sku;
  document.getElementById('f_cat').value = d.cat;
  document.getElementById('f_unit').value = d.unit;
  document.getElementById('f_price').value = d.price;
  document.getElementById('f_cost').value = d.cost;
  document.getElementById('f_reorder').value = d.reorder;
  document.getElementById('openingWrap').style.display = 'none'; // opening stock only when creating
  productModal.show();
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
