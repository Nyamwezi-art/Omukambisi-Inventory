<?php
/**
 * categories.php — product categories: list (with usage count), add, rename, delete (guarded).
 * Accessible to Admin and Storekeeper.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'storekeeper']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id   = (int)($_POST['category_id'] ?? 0);
        $name = trim($_POST['category_name'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        if ($name === '') {
            set_flash('danger', 'Category name is required.');
        } elseif ($id > 0) {
            $stmt = $conn->prepare("UPDATE categories SET category_name=?, description=? WHERE category_id=?");
            $stmt->bind_param('ssi', $name, $desc, $id);
            if ($stmt->execute()) set_flash('success', "Category renamed to \"$name\".");
            elseif ($conn->errno === 1062) set_flash('danger', "Category \"$name\" already exists.");
        } else {
            $stmt = $conn->prepare("INSERT INTO categories (category_name, description) VALUES (?,?)");
            $stmt->bind_param('ss', $name, $desc);
            if ($stmt->execute()) set_flash('success', "Category \"$name\" created.");
            elseif ($conn->errno === 1062) set_flash('danger', "Category \"$name\" already exists.");
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['category_id'] ?? 0);
        $cnt = (int)$conn->query("SELECT COUNT(*) c FROM products WHERE category_id = $id")->fetch_assoc()['c'];
        if ($cnt > 0) {
            // Protect referential integrity: a category in use cannot be deleted
            set_flash('danger', "Cannot delete: $cnt product(s) still use this category. Reassign them first.");
        } else {
            $category = $conn->query("SELECT category_name FROM categories WHERE category_id=$id")->fetch_assoc();
            if ($category && $conn->query("DELETE FROM categories WHERE category_id = $id")) {
                record_accountability_event($conn, 'deleted', 'category', $id, "Category \"{$category['category_name']}\" was deleted.", true, 'categories.php');
                set_flash('success', 'Category deleted.');
            }
        }
    }
    redirect('categories.php');
}

$categories = $conn->query(
    "SELECT c.*, COUNT(p.product_id) AS product_count
     FROM categories c LEFT JOIN products p ON p.category_id = c.category_id
     GROUP BY c.category_id ORDER BY c.category_name");

$page_title = 'Categories';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0"><i class="bi bi-tags"></i> Product Categories</h3>
  <button class="btn btn-primary" onclick="openAdd()" style="background:var(--omuk-blue);border-color:var(--omuk-blue)">
    <i class="bi bi-plus-lg"></i> New Category</button>
</div>

<div class="card">
  <table class="table table-hover align-middle mb-0">
    <thead class="table-light">
      <tr><th>Category</th><th>Description</th><th class="text-end">Products</th><th class="text-end">Actions</th></tr>
    </thead>
    <tbody>
    <?php while ($c = $categories->fetch_assoc()): ?>
      <tr>
        <td><strong><?= e($c['category_name']) ?></strong></td>
        <td class="text-muted"><?= e($c['description']) ?></td>
        <td class="text-end"><span class="badge bg-light text-dark border"><?= (int)$c['product_count'] ?></span></td>
        <td class="text-end text-nowrap">
          <button class="btn btn-sm btn-outline-primary" onclick="openEdit(this)"
            data-id="<?= (int)$c['category_id'] ?>" data-name="<?= e($c['category_name']) ?>" data-desc="<?= e($c['description']) ?>">
            <i class="bi bi-pencil"></i></button>
          <form method="post" class="d-inline" onsubmit="return confirm('Delete category <?= e(addslashes($c['category_name'])) ?>?')">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="category_id" value="<?= (int)$c['category_id'] ?>">
            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
          </form>
        </td>
      </tr>
    <?php endwhile; ?>
    </tbody>
  </table>
</div>

<!-- Add / Edit modal -->
<div class="modal fade" id="catModal" tabindex="-1">
  <div class="modal-dialog">
    <form class="modal-content" method="post">
      <div class="modal-header">
        <h5 class="modal-title" id="modalTitle">New Category</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="category_id" id="f_id" value="0">
        <div class="mb-3"><label class="form-label">Category Name *</label>
          <input name="category_name" id="f_name" class="form-control" required></div>
        <div class="mb-3"><label class="form-label">Description</label>
          <input name="description" id="f_desc" class="form-control"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary" style="background:var(--omuk-blue);border-color:var(--omuk-blue)">
          <i class="bi bi-save"></i> Save</button>
      </div>
    </form>
  </div>
</div>

<script>
const catModal = new bootstrap.Modal(document.getElementById('catModal'));
function openAdd() {
  document.getElementById('modalTitle').textContent = 'New Category';
  document.getElementById('f_id').value = 0;
  document.getElementById('f_name').value = '';
  document.getElementById('f_desc').value = '';
  catModal.show();
}
function openEdit(btn) {
  document.getElementById('modalTitle').textContent = 'Edit Category';
  document.getElementById('f_id').value = btn.dataset.id;
  document.getElementById('f_name').value = btn.dataset.name;
  document.getElementById('f_desc').value = btn.dataset.desc;
  catModal.show();
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
