<?php
/** Admin-only staff account management. */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin']);
$roles = ['admin', 'storekeeper', 'sales'];
$selfId = (int)current_user()['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id = (int)($_POST['user_id'] ?? 0);
        $name = trim($_POST['full_name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        $role = trim($_POST['role'] ?? '');
        $password = $_POST['password'] ?? '';
        if ($id === $selfId) $role = 'admin';

        if ($name === '' || strlen($name) > 100 || !preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)
            || !in_array($role, $roles, true) || ($id === 0 && strlen($password) < 8)
            || ($password !== '' && strlen($password) < 8)) {
            set_flash('danger', 'Enter a name, a 3–50 character username, a valid role, and a password of at least 8 characters for new accounts.');
            redirect('users.php');
        }

        if ($id > 0) {
            $oldStmt = $conn->prepare("SELECT role, status FROM users WHERE user_id=?");
            $oldStmt->bind_param('i', $id);
            $oldStmt->execute();
            $oldUser = $oldStmt->get_result()->fetch_assoc();
            if (!$oldUser) {
                set_flash('danger', 'The selected user could not be found.');
                redirect('users.php');
            }
            if ($oldUser['role'] === 'admin' && $oldUser['status'] === 'active' && $role !== 'admin') {
                $count = $conn->query("SELECT COUNT(*) c FROM users WHERE role='admin' AND status='active'")->fetch_assoc();
                if ((int)$count['c'] <= 1) {
                    set_flash('danger', 'At least one active administrator account must remain.');
                    redirect('users.php');
                }
            }
            if ($password !== '') {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $conn->prepare("UPDATE users SET full_name=?, username=?, role=?, password_hash=? WHERE user_id=?");
                $stmt->bind_param('ssssi', $name, $username, $role, $hash, $id);
            } else {
                $stmt = $conn->prepare("UPDATE users SET full_name=?, username=?, role=? WHERE user_id=?");
                $stmt->bind_param('sssi', $name, $username, $role, $id);
            }
            if ($stmt->execute()) {
                if ($id === $selfId) {
                    $_SESSION['user']['full_name'] = $name;
                    $_SESSION['user']['username'] = $username;
                    $_SESSION['user']['role'] = 'admin';
                }
                set_flash('success', 'User account updated.');
            } else {
                set_flash('danger', $conn->errno === 1062 ? 'That username is already in use.' : 'Could not update the user account.');
            }
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare("INSERT INTO users (full_name, username, password_hash, role) VALUES (?, ?, ?, ?)");
            $stmt->bind_param('ssss', $name, $username, $hash, $role);
            if ($stmt->execute()) set_flash('success', 'User account created.');
            else set_flash('danger', $conn->errno === 1062 ? 'That username is already in use.' : 'Could not create the user account.');
        }
        redirect('users.php');
    }

    if ($action === 'toggle') {
        $id = (int)($_POST['user_id'] ?? 0);
        if ($id < 1 || $id === $selfId) {
            set_flash('danger', 'You cannot deactivate your own account.');
            redirect('users.php');
        }
        $find = $conn->prepare("SELECT role, status FROM users WHERE user_id=?");
        $find->bind_param('i', $id);
        $find->execute();
        $target = $find->get_result()->fetch_assoc();
        if (!$target) {
            set_flash('danger', 'The selected user could not be found.');
            redirect('users.php');
        }
        if ($target['role'] === 'admin' && $target['status'] === 'active') {
            $count = $conn->query("SELECT COUNT(*) c FROM users WHERE role='admin' AND status='active'")->fetch_assoc();
            if ((int)$count['c'] <= 1) {
                set_flash('danger', 'At least one active administrator account must remain.');
                redirect('users.php');
            }
        }
        $update = $conn->prepare("UPDATE users SET status=IF(status='active','inactive','active') WHERE user_id=?");
        $update->bind_param('i', $id);
        if ($update->execute()) set_flash('success', 'User account status changed.');
        else set_flash('danger', 'Could not change user status.');
        redirect('users.php');
    }

    set_flash('danger', 'Unknown user action.');
    redirect('users.php');
}

$users = $conn->query("SELECT user_id, full_name, username, role, status, created_at FROM users ORDER BY status='active' DESC, full_name")->fetch_all(MYSQLI_ASSOC);
$page_title = 'User Management';
include __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div><h3 class="mb-1"><i class="bi bi-person-gear"></i> User Management</h3><p class="text-muted mb-0">Create staff accounts, assign roles, and deactivate access when needed.</p></div>
  <button class="btn btn-primary" onclick="openAdd()" style="background:var(--omuk-blue);border-color:var(--omuk-blue)"><i class="bi bi-person-plus"></i> New User</button>
</div>
<div class="alert alert-info">Passwords are stored as secure hashes. New passwords must contain at least 8 characters. The last active administrator account cannot be deactivated or changed to another role.</div>
<div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Name</th><th>Username</th><th>Role</th><th>Status</th><th>Created</th><th class="text-end">Actions</th></tr></thead><tbody>
<?php foreach ($users as $u): ?><tr class="<?= $u['status'] === 'inactive' ? 'text-muted' : '' ?>"><td><strong><?= e($u['full_name']) ?></strong><?= (int)$u['user_id'] === $selfId ? ' <span class="badge bg-secondary">You</span>' : '' ?></td><td><?= e($u['username']) ?></td><td><?= e(ucfirst($u['role'])) ?></td><td><span class="badge bg-<?= $u['status'] === 'active' ? 'success' : 'secondary' ?>"><?= e(ucfirst($u['status'])) ?></span></td><td><?= e(date('d M Y', strtotime($u['created_at']))) ?></td><td class="text-end text-nowrap"><button class="btn btn-sm btn-outline-primary" onclick="openEdit(this)" data-id="<?= (int)$u['user_id'] ?>" data-name="<?= e($u['full_name']) ?>" data-username="<?= e($u['username']) ?>" data-role="<?= e($u['role']) ?>"><i class="bi bi-pencil"></i> Edit</button><?php if ((int)$u['user_id'] !== $selfId): ?><form method="post" class="d-inline" onsubmit="return confirm('Change account status for this user?')"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>"><button class="btn btn-sm btn-outline-<?= $u['status'] === 'active' ? 'warning' : 'success' ?>"><i class="bi bi-<?= $u['status'] === 'active' ? 'pause-circle' : 'play-circle' ?>"></i> <?= $u['status'] === 'active' ? 'Deactivate' : 'Reactivate' ?></button></form><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>

<div class="modal fade" id="userModal" tabindex="-1"><div class="modal-dialog"><form method="post" class="modal-content">
<div class="modal-header"><h5 class="modal-title" id="userModalTitle">New User</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
<div class="modal-body"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="user_id" id="user_id" value="0">
<div class="mb-3"><label class="form-label">Full name *</label><input class="form-control" name="full_name" id="full_name" maxlength="100" required></div>
<div class="mb-3"><label class="form-label">Username *</label><input class="form-control" name="username" id="username" minlength="3" maxlength="50" pattern="[A-Za-z0-9._-]+" required></div>
<div class="mb-3"><label class="form-label">Role *</label><select class="form-select" name="role" id="role" required><?php foreach ($roles as $role): ?><option value="<?= e($role) ?>"><?= e(ucfirst($role)) ?></option><?php endforeach; ?></select></div>
<div><label class="form-label" id="passwordLabel">Password *</label><input class="form-control" type="password" name="password" id="password" minlength="8" autocomplete="new-password"><small class="text-muted" id="passwordHelp">At least 8 characters.</small></div>
</div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save User</button></div>
</form></div></div>
<script>
const userModal = new bootstrap.Modal(document.getElementById('userModal'));
function openAdd() {
  document.getElementById('userModalTitle').textContent = 'New User';
  document.getElementById('user_id').value = '0';
  document.getElementById('full_name').value = '';
  document.getElementById('username').value = '';
  document.getElementById('role').value = 'sales';
  document.getElementById('role').disabled = false;
  document.getElementById('password').value = '';
  document.getElementById('password').required = true;
  document.getElementById('passwordLabel').textContent = 'Password *';
  document.getElementById('passwordHelp').textContent = 'At least 8 characters.';
  userModal.show();
}
function openEdit(button) {
  const user = button.dataset;
  document.getElementById('userModalTitle').textContent = 'Edit User';
  document.getElementById('user_id').value = user.id;
  document.getElementById('full_name').value = user.name;
  document.getElementById('username').value = user.username;
  document.getElementById('role').value = user.role;
  document.getElementById('role').disabled = Number(user.id) === <?= $selfId ?>;
  document.getElementById('password').value = '';
  document.getElementById('password').required = false;
  document.getElementById('passwordLabel').textContent = 'New password';
  document.getElementById('passwordHelp').textContent = 'Leave blank to keep the current password; a replacement must be at least 8 characters.';
  userModal.show();
}
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
