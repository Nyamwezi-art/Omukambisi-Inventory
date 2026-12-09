<?php
/** In-app accountability alerts for administrators. */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin']);
$adminId = (int)current_user()['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'read_all') {
        $mark = $conn->prepare('UPDATE notifications SET is_read=1, read_at=NOW() WHERE recipient_user_id=? AND is_read=0');
        $mark->bind_param('i', $adminId);
        $mark->execute();
        set_flash('success', 'All accountability alerts were marked as read.');
    } elseif ($action === 'read_one') {
        $noticeId = (int)($_POST['notification_id'] ?? 0);
        $mark = $conn->prepare('UPDATE notifications SET is_read=1, read_at=NOW() WHERE notification_id=? AND recipient_user_id=?');
        $mark->bind_param('ii', $noticeId, $adminId);
        $mark->execute();
    }
    redirect('notifications.php');
}

$alerts = $conn->prepare(
    "SELECT n.*, u.full_name AS actor_name
     FROM notifications n
     LEFT JOIN users u ON u.user_id=n.actor_user_id
     WHERE n.recipient_user_id=?
     ORDER BY n.is_read ASC, n.created_at DESC
     LIMIT 100"
);
$alerts->bind_param('i', $adminId);
$alerts->execute();
$alertRows = $alerts->get_result()->fetch_all(MYSQLI_ASSOC);

$audit = $conn->query(
    "SELECT a.*, u.full_name AS actor_name
     FROM audit_logs a
     LEFT JOIN users u ON u.user_id=a.actor_user_id
     ORDER BY a.created_at DESC, a.audit_id DESC
     LIMIT 100"
)->fetch_all(MYSQLI_ASSOC);

$page_title = 'Alerts and Accountability';
include __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div><h3 class="mb-1"><i class="bi bi-bell"></i> Alerts &amp; Accountability</h3><p class="text-muted mb-0">You are alerted when a non-admin deletes, cancels, or deactivates a record.</p></div>
  <?php if ($alertRows): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="read_all"><button class="btn btn-outline-secondary"><i class="bi bi-check2-all"></i> Mark all read</button></form><?php endif; ?>
</div>

<div class="card mb-4"><div class="card-header bg-white"><strong>Administrator alerts</strong></div><div class="list-group list-group-flush">
<?php if (!$alertRows): ?><div class="p-4 text-muted text-center">No accountability alerts yet.</div><?php endif; ?>
<?php foreach ($alertRows as $alert): ?>
  <div class="list-group-item <?= !$alert['is_read'] ? 'notification-unread' : '' ?> d-flex justify-content-between gap-3">
    <div><strong><?= e($alert['title']) ?></strong><div><?= e($alert['message']) ?></div><small class="text-muted"><?= e(date('d M Y H:i', strtotime($alert['created_at']))) ?></small></div>
    <div class="text-nowrap">
      <?php if ($alert['link']): ?><a class="btn btn-sm btn-outline-primary" href="<?= e($alert['link']) ?>">Open</a><?php endif; ?>
      <?php if (!$alert['is_read']): ?><form method="post" class="d-inline"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="read_one"><input type="hidden" name="notification_id" value="<?= (int)$alert['notification_id'] ?>"><button class="btn btn-sm btn-outline-secondary" title="Mark read"><i class="bi bi-check"></i></button></form><?php endif; ?>
    </div>
  </div>
<?php endforeach; ?>
</div></div>

<div class="card"><div class="card-header bg-white"><strong>Recent activity log</strong></div><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>When</th><th>Staff member</th><th>Action</th><th>Record</th><th>Details</th></tr></thead><tbody>
<?php if (!$audit): ?><tr><td colspan="5" class="text-center text-muted py-4">No accountable activities recorded yet.</td></tr><?php endif; ?>
<?php foreach ($audit as $entry): ?><tr><td><?= e(date('d M Y H:i', strtotime($entry['created_at']))) ?></td><td><?= e($entry['actor_name'] ?: 'System') ?></td><td><span class="badge text-bg-secondary"><?= e(ucwords(str_replace('_', ' ', $entry['action']))) ?></span></td><td><?= e(ucfirst($entry['entity_type'])) ?> #<?= (int)$entry['entity_id'] ?></td><td><?= e($entry['details']) ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>
<?php include __DIR__ . '/includes/footer.php'; ?>
