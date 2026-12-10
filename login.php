<?php
/**
 * login.php — authenticates a user and starts their session.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

// Already logged in? Go straight to the dashboard.
if (current_user()) {
    redirect('index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    // Look up the user (prepared statement prevents SQL injection)
    $stmt = $conn->prepare("SELECT user_id, full_name, username, password_hash, role, status
                            FROM users WHERE username = ?");
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();

    if ($user && $user['status'] === 'inactive') {
        set_flash('danger', 'This account has been deactivated. Please contact the administrator.');
    } elseif ($user && password_verify($password, $user['password_hash'])) {
        // Success: store only safe details in the session (never the hash)
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'user_id'   => (int)$user['user_id'],
            'full_name' => $user['full_name'],
            'username'  => $user['username'],
            'role'      => $user['role'],
        ];
        redirect('index.php');
    } else {
        set_flash('danger', 'Invalid username or password.');
    }
    redirect('login.php');
}

$page_title = 'Sign In';
include __DIR__ . '/includes/header.php';
?>
<div class="card login-card">
  <div class="card-body p-4">
    <div class="text-center mb-4">
      <img src="assets/img/omukambisi-logo.svg" class="login-logo" alt="Omukambisi Logistics logo">
      <h4 class="mt-2 mb-0"><?= e(COMPANY_NAME) ?></h4>
      <small class="text-muted">Inventory, Sales &amp; Logistics System</small>
    </div>

    <form method="post" action="login.php" autocomplete="off">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <div class="mb-3">
        <label class="form-label">Username or email</label>
        <div class="input-group">
          <span class="input-group-text"><i class="bi bi-person"></i></span>
          <input type="text" name="username" class="form-control" required autofocus>
        </div>
      </div>
      <div class="mb-4">
        <label class="form-label">Password</label>
        <div class="input-group">
          <span class="input-group-text"><i class="bi bi-lock"></i></span>
          <input type="password" name="password" class="form-control" required>
        </div>
      </div>
      <button type="submit" class="btn btn-primary w-100" style="background:var(--omuk-blue);border-color:var(--omuk-blue)">
        <i class="bi bi-box-arrow-in-right"></i> Sign In
      </button>
    </form>
    <div class="text-center mt-3"><a href="order.php" class="small"><i class="bi bi-chat-square-text"></i> Customer order or inquiry</a></div>

  </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>

