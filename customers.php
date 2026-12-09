<?php
/**
 * customers.php — customers list, search, add, edit, activate/deactivate.
 * Accessible to Admin and Sales Staff.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'sales']);

// ---------- Handle form submissions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id      = (int)($_POST['customer_id'] ?? 0);
        $name    = trim($_POST['name'] ?? '');
        $phone   = trim($_POST['phone'] ?? '');
        $email   = trim($_POST['email'] ?? '');
        $address = trim($_POST['address'] ?? '');

        if ($name === '') {
            set_flash('danger', 'Customer name is required.');
        } else {
            if ($id > 0) {
                $stmt = $conn->prepare("UPDATE customers SET name=?, phone=?, email=?, address=? WHERE customer_id=?");
                $stmt->bind_param('ssssi', $name, $phone, $email, $address, $id);
                $stmt->execute();
                set_flash('success', "Customer \"$name\" updated.");
            } else {
                $stmt = $conn->prepare("INSERT INTO customers (name, phone, email, address) VALUES (?,?,?,?)");
                $stmt->bind_param('ssss', $name, $phone, $email, $address);
                $stmt->execute();
                set_flash('success', "Customer \"$name\" registered.");
            }
        }
    } elseif ($action === 'toggle') {
        $id = (int)($_POST['customer_id'] ?? 0);
        $customer = $conn->query("SELECT name, status FROM customers WHERE customer_id=$id")->fetch_assoc();
        if ($customer) {
            $nextStatus = $customer['status'] === 'active' ? 'inactive' : 'active';
            $conn->query("UPDATE customers SET status='$nextStatus' WHERE customer_id=$id");
            $verb = $nextStatus === 'inactive' ? 'deactivated' : 'reactivated';
            record_accountability_event($conn, $verb, 'customer', $id, "Customer \"{$customer['name']}\" was $verb.", $nextStatus === 'inactive', 'customers.php');
            set_flash('success', 'Customer status changed.');
        }
    }
    redirect('customers.php');
}

// ---------- List with search ----------
$q = trim($_GET['q'] ?? '');
if ($q !== '') {
    $like = "%$q%";
    $stmt = $conn->prepare("SELECT * FROM customers WHERE name LIKE ? OR phone LIKE ? ORDER BY status='active' DESC, name");
    $stmt->bind_param('ss', $like, $like);
    $stmt->execute();
    $customers = $stmt->get_result();
} else {
    $customers = $conn->query("SELECT * FROM customers ORDER BY status='active' DESC, name");
}

$page_title = 'Customers';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0"><i class="bi bi-people"></i> Customers</h3>
  <button class="btn btn-primary" onclick="openAdd()" style="background:var(--omuk-blue);border-color:var(--omuk-blue)">
    <i class="bi bi-plus-lg"></i> New Customer</button>
</div>

<form class="row g-2 mb-3" method="get">
  <div class="col-md-5">
    <input type="text" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search by name or phone…">
  </div>
  <div class="col-md-3">
    <button class="btn btn-outline-primary"><i class="bi bi-search"></i> Search</button>
    <a href="customers.php" class="btn btn-outline-secondary">Clear</a>
  </div>
</form>

<div class="card">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr><th>Customer</th><th>Phone</th><th>Email</th><th>Address</th><th>Status</th><th class="text-end">Actions</th></tr>
      </thead>
      <tbody>
      <?php if ($customers->num_rows === 0): ?>
        <tr><td colspan="6" class="text-center text-muted py-4">No customers found.</td></tr>
      <?php endif; ?>
      <?php while ($c = $customers->fetch_assoc()): ?>
        <tr class="<?= $c['status'] === 'inactive' ? 'text-muted' : '' ?>">
          <td><strong><?= e($c['name']) ?></strong></td>
          <td><?= e($c['phone']) ?></td>
          <td><?= e($c['email']) ?></td>
          <td><?= e($c['address']) ?></td>
          <td><span class="badge bg-<?= $c['status'] === 'active' ? 'success' : 'secondary' ?>"><?= e(ucfirst($c['status'])) ?></span></td>
          <td class="text-end text-nowrap">
            <a href="customer_view.php?id=<?= (int)$c['customer_id'] ?>" class="btn btn-sm btn-outline-info" title="View history"><i class="bi bi-eye"></i></a>
            <button class="btn btn-sm btn-outline-primary" onclick="openEdit(this)"
              data-id="<?= (int)$c['customer_id'] ?>" data-name="<?= e($c['name']) ?>"
              data-phone="<?= e($c['phone']) ?>" data-email="<?= e($c['email']) ?>" data-address="<?= e($c['address']) ?>">
              <i class="bi bi-pencil"></i></button>
            <form method="post" class="d-inline">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="customer_id" value="<?= (int)$c['customer_id'] ?>">
              <button class="btn btn-sm btn-outline-<?= $c['status'] === 'active' ? 'warning' : 'success' ?>">
                <i class="bi bi-<?= $c['status'] === 'active' ? 'pause-circle' : 'play-circle' ?>"></i></button>
            </form>
          </td>
        </tr>
      <?php endwhile; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Add / Edit modal -->
<div class="modal fade" id="custModal" tabindex="-1">
  <div class="modal-dialog">
    <form class="modal-content" method="post">
      <div class="modal-header">
        <h5 class="modal-title" id="modalTitle">New Customer</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="customer_id" id="f_id" value="0">
        <div class="mb-3"><label class="form-label">Name *</label>
          <input name="name" id="f_name" class="form-control" required></div>
        <div class="mb-3"><label class="form-label">Phone</label>
          <input name="phone" id="f_phone" class="form-control" placeholder="07xx xxx xxx"></div>
        <div class="mb-3"><label class="form-label">Email (optional)</label>
          <input type="email" name="email" id="f_email" class="form-control"></div>
        <div class="mb-3"><label class="form-label">Address</label>
          <input name="address" id="f_address" class="form-control" placeholder="Town / area"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary" style="background:var(--omuk-blue);border-color:var(--omuk-blue)">
          <i class="bi bi-save"></i> Save Customer</button>
      </div>
    </form>
  </div>
</div>

<script>
const custModal = new bootstrap.Modal(document.getElementById('custModal'));
function openAdd() {
  document.getElementById('modalTitle').textContent = 'New Customer';
  document.getElementById('f_id').value = 0;
  ['f_name','f_phone','f_email','f_address'].forEach(id => document.getElementById(id).value = '');
  custModal.show();
}
function openEdit(btn) {
  const d = btn.dataset;
  document.getElementById('modalTitle').textContent = 'Edit Customer';
  document.getElementById('f_id').value = d.id;
  document.getElementById('f_name').value = d.name;
  document.getElementById('f_phone').value = d.phone;
  document.getElementById('f_email').value = d.email;
  document.getElementById('f_address').value = d.address;
  custModal.show();
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
