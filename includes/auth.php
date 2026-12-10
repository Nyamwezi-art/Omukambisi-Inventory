<?php
/**
 * auth.php — session handling and access control helpers.
 * Every protected page includes this file first.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/** The currently logged-in user as an array, or null. */
function current_user(): ?array {
    $user = $_SESSION['user'] ?? null;
    if (!is_array($user)) {
        unset($_SESSION['user']);
        return null;
    }
    return $user;
}

/** Redirect to the login page when nobody is logged in. */
function require_login(): void {
    if (!current_user()) {
        header('Location: login.php');
        exit;
    }
}

/**
 * Restrict a page to specific role(s), enforced on the server side.
 * Usage: require_role(['admin']);  or  require_role(['admin','storekeeper']);
 */
function require_role(array $roles): void {
    require_login();
    if (!in_array(current_user()['role'], $roles, true)) {
        http_response_code(403);
        include __DIR__ . '/header.php';
        echo '<div class="alert alert-danger mt-4"><i class="bi bi-shield-lock"></i>
              <strong> Access denied.</strong> Your role is not allowed to open this page.</div>';
        include __DIR__ . '/footer.php';
        exit;
    }
}

/** True when the logged-in user has one of the given one of the given roles (for menus). */
function has_role(array $roles): bool {
    $u = current_user();
    return $u && in_array($u['role'], $roles, true);
}
