<?php
/**
 * functions.php — small reusable helpers used across the whole system.
 */

/** Escape any value before printing it in HTML (prevents XSS). */
function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Format an amount as money, e.g. KES 1,250.00 */
function money($amount): string {
    return CURRENCY . ' ' . number_format((float)$amount, 2);
}

/** Store a one-time message to show on the next page (flash message). */
function set_flash(string $type, string $message): void {
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/** Read and clear the flash messages. */
function get_flashes(): array {
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/** Redirect helper. */
function redirect(string $url): void {
    header("Location: $url");
    exit;
}

/** Return the session's CSRF token, creating it on first use. */
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Reject a state-changing request without a valid session token. */
function require_valid_csrf(): void {
    $sent = $_POST['csrf_token'] ?? '';
    $known = $_SESSION['csrf_token'] ?? '';
    if (!is_string($sent) || !is_string($known) || $known === '' || !hash_equals($known, $sent)) {
        http_response_code(403);
        exit('Invalid or expired form token. Please return to the page and try again.');
    }
}

/** Validate an optional date string in ISO format (YYYY-MM-DD). */
function valid_iso_date(string $value): bool {
    if ($value === '') return true;
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

/**
 * Generate the next invoice number in the format INV-YYYY-NNNN.
 * Called inside the sales transaction, right before inserting the sale.
 */
function generate_invoice_no(mysqli $conn): string {
    $year = date('Y');
    $result = $conn->query(
        "SELECT invoice_no FROM sales
         WHERE invoice_no LIKE 'INV-$year-%'
         ORDER BY invoice_no DESC LIMIT 1");
    $next = 1;
    if ($row = $result->fetch_assoc()) {
        $next = (int)substr($row['invoice_no'], -4) + 1;
    }
    return sprintf('INV-%s-%04d', $year, $next);
}

/**
 * Recalculate and store a sale's payment_status (paid / partial / unpaid)
 * from the rows in the payments table. Called after every payment change.
 */
function recalc_payment_status(mysqli $conn, int $sale_id): void {
    $stmt = $conn->prepare(
        "SELECT s.total_amount,
                IFNULL((SELECT SUM(p.amount) FROM payments p WHERE p.sale_id = s.sale_id), 0) AS paid
         FROM sales s WHERE s.sale_id = ?");
    $stmt->bind_param('i', $sale_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) return;

    if ($row['paid'] >= $row['total_amount'])      $status = 'paid';
    elseif ($row['paid'] > 0)                      $status = 'partial';
    else                                           $status = 'unpaid';

    $upd = $conn->prepare("UPDATE sales SET payment_status = ? WHERE sale_id = ?");
    $upd->bind_param('si', $status, $sale_id);
    $upd->execute();
}

/** Bootstrap badge class for a payment status. */
function payment_badge(string $status): string {
    return match ($status) {
        'paid'    => 'success',
        'partial' => 'warning text-dark',
        default   => 'danger',
    };
}

/** Bootstrap badge class for a delivery status. */
function delivery_badge(string $status): string {
    return match ($status) {
        'delivered'  => 'success',
        'returned'   => 'primary',
        'in_transit' => 'info text-dark',
        'cancelled'  => 'danger',
        default      => 'warning text-dark',
    };
}

/**
 * Store an accountable activity record.  For actions that remove, cancel or
 * deactivate a record, a non-admin actor also creates an in-app alert for
 * every active administrator.  The helper is intentionally called by server
 * side actions only, never by browser JavaScript.
 */
function record_accountability_event(
    mysqli $conn,
    string $action,
    string $entityType,
    int $entityId,
    string $details,
    bool $notifyAdmins = false,
    string $link = ''
): void {
    $actor = current_user();
    if (!$actor) return;

    $actorId = (int)$actor['user_id'];
    $log = $conn->prepare(
        'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, details) VALUES (?,?,?,?,?)'
    );
    $log->bind_param('issis', $actorId, $action, $entityType, $entityId, $details);
    $log->execute();

    // Administrators already performed the action themselves.  They do not
    // need a duplicate alert, but their action remains in the audit log.
    if (!$notifyAdmins || ($actor['role'] ?? '') === 'admin') return;

    $admins = $conn->query("SELECT user_id FROM users WHERE role='admin' AND status='active'");
    $title = 'Accountability alert';
    $message = ($actor['full_name'] ?? 'A staff member') . ': ' . $details;
    $notice = $conn->prepare(
        'INSERT INTO notifications (recipient_user_id, actor_user_id, notification_type, title, message, link) VALUES (?,?,?,?,?,?)'
    );
    while ($admin = $admins->fetch_assoc()) {
        $recipientId = (int)$admin['user_id'];
        $type = 'accountability';
        $notice->bind_param('iissss', $recipientId, $actorId, $type, $title, $message, $link);
        $notice->execute();
    }
}
