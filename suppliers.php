<?php
/**
 * suppliers.php — suppliers list, search, add, edit, activate/deactivate.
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
        $id      = (int)($_POST['supplier_id'] ?? 0);
        $name    = trim($_POST['name'] ?? '');
        $contact = trim($_POST['contact_person'] ?? '');
        $phone   = trim($_POST['phone'] ?? '');
        $email   = trim($_POST['email'] ?? '');
        $address = trim($_POST['address'] ?? '');

        if ($name === '') {
            set_flash('danger', 'Supplier name is required.');
        } else {
            if ($id > 0) {
                $stmt = $conn->prepare("UPDATE suppliers SET name=?, contact_person=?, phone=?, email=?, address=? WHERE supplier_id=?");
                $stmt->bind_param('sssssi', $name, $contact, $phone, $email, $address, $id);
                $stmt->execute();
                set_flash('success', "Supplier \"$name\" updated.");
            } else {
                $stmt = $conn->prepare("INSERT INTO suppliers (name, contact_person, phone, email, address) VALUES (?,?,?,?,?)");
                $stmt->bind_param('sssss', $name, $contact, $phone, $email, $address);
                $stmt->execute();
                set_flash('success', "Supplier \"$name\" registered.");
            }
        }
    } elseif ($action === 'toggle') {
        $id = (int)($_POST['supplier_id'] ?? 0);
        $supplier = $conn->query("SELECT name, status FROM suppliers WHERE supplier_id=$id")->fetch_assoc();
        if ($supplier) {
            $nextStatus = $supplier['status'] === 'active' ? 'inactive' : 'active';
            $conn->query("UPDATE suppliers SET status='$nextStatus' WHERE supplier_id=$id");
            $verb = $nextStatus === 'inactive' ? 'deactivated' : 'reactivated';
            record_accountability_event($conn, $verb, 'supplier', $id, "Supplier \"{$supplier['name']}\" was $verb.", $nextStatus === 'inactive', 'suppliers.php');
            set_flash('success', 'Supplier status changed.');
        }
    }
    redirect('suppliers.php');
}

$q = trim($_GET['q'] ?? '');
if ($q !== '') {
    $like = "%$q%";
    $stmt = $conn->prepare("SELECT * FROM suppliers WHERE name LIKE ? OR phone LIKE ? OR contact_person LIKE ? ORDER BY status='active' DESC, name");
    $stmt->bind_param('sss', $like, $like, $like);
    $stmt->execute();
    $suppliers = $stmt->get_result();
} else {
    $suppliers = $conn->query("SELECT * FROM suppliers ORDER BY status='active' DESC, name");
}

$page_title = 'Suppliers';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0"><i class="bi bi-building"></i> Suppliers</h3>
  <button class="btn btn-primary" onclick="openAdd()" style="background:var(--omuk-blue);border-color:var(--omuk-blue)">
    <i class="bi bi-plus-lg"></i> New Supplier</button>
</div>

<form class="row g-2 mb-3" method="get">
  <div class="col-md-5">
    <input type="text" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search by name, contact or phone…">
  </div>
  <div class="col-md-3">
    <button class="btn btn-outline-primary"><i class="bi bi-search"></i> Search</button>
    <a href="suppliers.php" class="btn btn-outline-secondary">Clear</a>
  </div>
</form>

<div class="card">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead class="table-light">
        <tr><th>Supplier</th><th>Contact Person</th><th>Phone</th><th>Email</th><th>Address</th><th>Status</th><th class="text-end">Actions</th></tr>
      </thead>
      <tbody>
      <?php if ($suppliers->num_rows === 0): ?>
        <tr><td colspan="7" class="text-center text-muted py-4">No suppliers found.</td></tr>
      <?php endif; ?>
      <?php while ($s = $suppliers->fetch_assoc()): ?>
        <tr class="<?= $s['status'] === 'inactive' ? 'text-muted' : '' ?>">
          <td><strong><?= e($s['name']) ?></strong></td>
          <td><?= e($s['contact_person']) ?></td>
          <td><?= e($s['phone']) ?></td>
          <td><?= e($s['email']) ?></td>
          <td><?= e($s['address']) ?></td>
          <td><span class="badge bg-<?= $s['status'] === 'active' ? 'success' : 'secondary' ?>"><?= e(ucfirst($s['status'])) ?></span></td>
          <td class="text-end text-nowrap">
            <a href="supplier_view.php?id=<?= (int)$s['supplier_id'] ?>" class="btn btn-sm btn-outline-info" title="View history"><i class="bi bi-eye"></i></a>
            <button class="btn btn-sm btn-outline-primary" onclick="openEdit(this)"
              data-id="<?= (int)$s['supplier_id'] ?>" data-name="<?= e($s['name']) ?>"
              data-contact="<?= e($s['contact_person']) ?>" data-phone="<?= e($s['phone']) ?>"
              data-email="<?= e($s['email']) ?>" data-address="<?= e($s['address']) ?>">
              <i class="bi bi-pencil"></i></button>
            <form method="post" class="d-inline">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">
              <button class="btn btn-sm btn-outline-<?= $s['status'] === 'active' ? 'warning' : 'success' ?>">
                <i class="bi bi-<?= $s['status'] === 'active' ? 'pause-circle' : 'play-circle' ?>"></i></button>
            </form>
          </td>
        </tr>
      <?php endwhile; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Add / Edit modal -->
<div class="modal fade" id="supModal" tabindex="-1">
  <div class="modal-dialog">
    <form class="modal-content" method="post">
      <div class="modal-header">
        <h5 class="modal-title" id="modalTitle">New Supplier</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="supplier_id" id="f_id" value="0">
        <div class="mb-3"><label class="form-label">Supplier Name *</label>
          <input name="name" id="f_name" class="form-control" required></div>
        <div class="mb-3"><label class="form-label">Contact Person</label>
          <input name="contact_person" id="f_contact" class="form-control"></div>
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
          <i class="bi bi-save"></i> Save Supplier</button>
      </div>
    </form>
  </div>
</div>

<script>
const supModal = new bootstrap.Modal(document.getElementById('supModal'));
function openAdd() {
  document.getElementById('modalTitle').textContent = 'New Supplier';
  document.getElementById('f_id').value = 0;
  ['f_name','f_contact','f_phone','f_email','f_address'].forEach(id => document.getElementById(id).value = '');
  supModal.show();
}
function openEdit(btn) {
  const d = btn.dataset;
  document.getElementById('modalTitle').textContent = 'Edit Supplier';
  document.getElementById('f_id').value = d.id;
  document.getElementById('f_name').value = d.name;
  document.getElementById('f_contact').value = d.contact;
  document.getElementById('f_phone').value = d.phone;
  document.getElementById('f_email').value = d.email;
  document.getElementById('f_address').value = d.address;
  supModal.show();
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
