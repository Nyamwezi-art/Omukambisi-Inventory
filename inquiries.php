<?php
/** Staff inbox for customer order and quotation requests. */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'sales']);

$statuses = ['new', 'contacted', 'confirmed', 'declined', 'converted'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $inquiryId = (int)($_POST['inquiry_id'] ?? 0);
    $status = $_POST['status'] ?? '';
    if ($inquiryId < 1 || !in_array($status, $statuses, true)) {
        set_flash('danger', 'Choose a valid inquiry status.');
    } else {
        $userId = (int)current_user()['user_id'];
        $update = $conn->prepare('UPDATE customer_inquiries SET status=?, handled_by=? WHERE inquiry_id=?');
        $update->bind_param('sii', $status, $userId, $inquiryId);
        $update->execute();
        set_flash($update->affected_rows === 1 ? 'success' : 'warning', $update->affected_rows === 1 ? 'Inquiry status updated.' : 'No inquiry was updated.');
    }
    redirect('inquiries.php');
}

$filter = trim($_GET['status'] ?? '');
$where = in_array($filter, $statuses, true) ? 'WHERE ci.status=?' : '';
$sql = "SELECT ci.*, u.full_name AS handled_by_name,
               GROUP_CONCAT(CONCAT(p.product_name, ' × ', TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM ci_items.quantity)), ' ', p.unit_of_measure) ORDER BY ci_items.inquiry_item_id SEPARATOR ' | ') AS items
        FROM customer_inquiries ci
        JOIN customer_inquiry_items ci_items ON ci_items.inquiry_id=ci.inquiry_id
        JOIN products p ON p.product_id=ci_items.product_id
        LEFT JOIN users u ON u.user_id=ci.handled_by
        $where
        GROUP BY ci.inquiry_id
        ORDER BY FIELD(ci.status, 'new','contacted','confirmed','converted','declined'), ci.created_at DESC";
$stmt = $conn->prepare($sql);
if ($where !== '') $stmt->bind_param('s', $filter);
$stmt->execute();
$inquiries = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$badge = ['new' => 'primary', 'contacted' => 'info text-dark', 'confirmed' => 'success', 'declined' => 'danger', 'converted' => 'secondary'];
$page_title = 'Orders & Inquiries';
include __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3"><div><h3 class="mb-1"><i class="bi bi-chat-square-text"></i> Orders &amp; Inquiries</h3><p class="text-muted mb-0">Customer requests. Confirm stock and pricing before recording a sale.</p></div><a href="order.php" target="_blank" class="btn btn-outline-primary"><i class="bi bi-box-arrow-up-right"></i> Open customer form</a></div>
<form method="get" class="d-flex gap-2 mb-3"><select name="status" class="form-select" style="max-width:220px"><option value="">All statuses</option><?php foreach ($statuses as $value): ?><option value="<?= e($value) ?>" <?= $filter === $value ? 'selected' : '' ?>><?= e(ucfirst($value)) ?></option><?php endforeach; ?></select><button class="btn btn-outline-primary">Filter</button><a class="btn btn-outline-secondary" href="inquiries.php">Clear</a></form>
<div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Received</th><th>Customer</th><th>Items requested</th><th>Location / Message</th><th>Status</th><th>Handled by</th><th>Update</th></tr></thead><tbody>
<?php if (!$inquiries): ?><tr><td colspan="7" class="text-center text-muted py-4">No customer inquiries found.</td></tr><?php endif; ?>
<?php foreach ($inquiries as $inquiry): ?><tr>
  <td><strong>#<?= (int)$inquiry['inquiry_id'] ?></strong><br><small><?= e(date('d M Y H:i', strtotime($inquiry['created_at']))) ?></small></td>
  <td><strong><?= e($inquiry['customer_name']) ?></strong><br><a href="tel:<?= e($inquiry['phone']) ?>" class="small"><?= e($inquiry['phone']) ?></a><?php if ($inquiry['email']): ?><br><small><?= e($inquiry['email']) ?></small><?php endif; ?></td>
  <td><small><?= e($inquiry['items']) ?></small></td>
  <td><small><?= e($inquiry['delivery_location'] ?: 'No location given') ?><?php if ($inquiry['message']): ?><br><span class="text-muted"><?= e($inquiry['message']) ?></span><?php endif; ?></small></td>
  <td><span class="badge bg-<?= e($badge[$inquiry['status']]) ?>"><?= e(ucfirst($inquiry['status'])) ?></span></td>
  <td><small><?= e($inquiry['handled_by_name'] ?: '—') ?></small></td>
  <td><div class="d-flex gap-1 mb-1"><form method="post" class="d-flex gap-1"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="inquiry_id" value="<?= (int)$inquiry['inquiry_id'] ?>"><select name="status" class="form-select form-select-sm"><?php foreach ($statuses as $value): ?><option value="<?= e($value) ?>" <?= $inquiry['status'] === $value ? 'selected' : '' ?>><?= e(ucfirst($value)) ?></option><?php endforeach; ?></select><button class="btn btn-sm btn-outline-primary">Save</button></form></div><?php if ($inquiry['status'] === 'confirmed'): ?><a class="btn btn-sm btn-success w-100" href="sale_new.php?inquiry_id=<?= (int)$inquiry['inquiry_id'] ?>"><i class="bi bi-cart-plus"></i> Create sale</a><?php elseif ($inquiry['status'] === 'converted' && $inquiry['sale_id']): ?><a class="btn btn-sm btn-outline-success w-100" href="sale_view.php?id=<?= (int)$inquiry['sale_id'] ?>"><i class="bi bi-receipt"></i> Receipt</a><?php endif; ?></td>
</tr><?php endforeach; ?>
</tbody></table></div></div>
<div class="alert alert-light border mt-3 mb-0"><i class="bi bi-info-circle"></i> Once confirmed, select <strong>Create sale</strong>. The sale form opens with the customer's requested items, then opens the receipt after completion.</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
