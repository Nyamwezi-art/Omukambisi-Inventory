<?php
/**
 * header.php — shared page top: navbar + role-based sidebar.
 * Expects $page_title (optional). Relies on auth.php + functions.php + db.php.
 */
$current_page = basename($_SERVER['PHP_SELF']);
$user = current_user();
$unread_notifications = 0;
if ($user && has_role(['admin'])) {
    $noticeCount = $conn->prepare('SELECT COUNT(*) AS c FROM notifications WHERE recipient_user_id=? AND is_read=0');
    $noticeUserId = (int)$user['user_id'];
    $noticeCount->bind_param('i', $noticeUserId);
    $noticeCount->execute();
    $unread_notifications = (int)($noticeCount->get_result()->fetch_assoc()['c'] ?? 0);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($page_title ?? 'Dashboard') ?> — <?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="assets/css/bootstrap.min.css">
<link rel="stylesheet" href="assets/css/bootstrap-icons.min.css">
<link rel="stylesheet" href="assets/css/style.css?v=20261207-1">
</head>
<body>
<script src="assets/js/bootstrap.bundle.min.js"></script>

<!-- Top navigation bar -->
<nav class="navbar navbar-light bg-omuk sticky-top no-print">
  <div class="container-fluid">
    <span class="navbar-brand fw-bold d-flex align-items-center gap-2 text-dark">
      <img src="assets/img/omukambisi-logo.svg" class="brand-logo" alt="Omukambisi Logistics logo">
      <span><?= e(COMPANY_NAME) ?> <small class="fw-light d-none d-md-inline">— <?= e(COMPANY_LOCATION) ?></small></span>
    </span>
    <?php if ($user): ?>
    <div class="d-flex align-items-center text-dark">
      <button type="button" class="btn btn-outline-secondary btn-sm me-2" id="themeToggle" title="Switch light or dark mode" aria-label="Switch light or dark mode">
        <i class="bi bi-moon-stars"></i>
      </button>
      <?php if (has_role(['admin'])): ?>
      <a href="notifications.php" class="btn btn-outline-secondary btn-sm me-2 position-relative" title="Accountability alerts" aria-label="Accountability alerts">
        <i class="bi bi-bell"></i>
        <?php if ($unread_notifications > 0): ?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger"><?= $unread_notifications > 99 ? '99+' : $unread_notifications ?></span><?php endif; ?>
      </a>
      <?php endif; ?>
      <span class="me-3 d-none d-sm-inline">
        <i class="bi bi-person-circle"></i> <?= e($user['full_name']) ?>
        <span class="badge role-badge bg-light text-dark ms-1"><?= e(ucfirst($user['role'])) ?></span>
      </span>
      <a href="logout.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-box-arrow-right"></i> Logout</a>
    </div>
    <?php endif; ?>
  </div>
</nav>

<div class="container-fluid">
  <div class="row">

    <!-- Sidebar: menu items shown according to the user's role -->
    <?php if ($user): ?>
    <nav class="col-md-2 d-none d-md-block sidebar no-print">
      <div class="list-group list-group-flush">

        <a href="index.php" class="list-group-item <?= $current_page === 'index.php' ? 'active' : '' ?>">
          <i class="bi bi-speedometer2"></i> Dashboard</a>

        <?php if (has_role(['admin', 'sales'])): ?>
        <div class="sidebar-heading">Sales</div>
        <a href="sale_new.php"   class="list-group-item <?= $current_page === 'sale_new.php' ? 'active' : '' ?>">
          <i class="bi bi-cart-plus"></i> New Sale</a>
        <a href="sales.php"      class="list-group-item <?= $current_page === 'sales.php' ? 'active' : '' ?>">
          <i class="bi bi-receipt"></i> Sales History</a>
        <a href="customers.php"  class="list-group-item <?= $current_page === 'customers.php' ? 'active' : '' ?>">
          <i class="bi bi-people"></i> Customers</a>
        <a href="inquiries.php"  class="list-group-item <?= $current_page === 'inquiries.php' ? 'active' : '' ?>">
          <i class="bi bi-chat-square-text"></i> Orders &amp; Inquiries</a>
        <?php endif; ?>

        <?php if (has_role(['admin', 'storekeeper'])): ?>
        <div class="sidebar-heading">Stock &amp; Purchasing</div>
        <a href="purchase_new.php" class="list-group-item <?= $current_page === 'purchase_new.php' ? 'active' : '' ?>">
          <i class="bi bi-box-arrow-in-down"></i> New Purchase</a>
        <a href="purchases.php"  class="list-group-item <?= $current_page === 'purchases.php' ? 'active' : '' ?>">
          <i class="bi bi-journal-text"></i> Purchase History</a>
        <a href="suppliers.php"  class="list-group-item <?= $current_page === 'suppliers.php' ? 'active' : '' ?>">
          <i class="bi bi-building"></i> Suppliers</a>
        <?php endif; ?>

        <div class="sidebar-heading">Inventory</div>
        <a href="products.php"   class="list-group-item <?= $current_page === 'products.php' ? 'active' : '' ?>">
          <i class="bi bi-box-seam"></i> Products</a>
        <?php if (has_role(['admin', 'storekeeper'])): ?>
        <a href="categories.php" class="list-group-item <?= $current_page === 'categories.php' ? 'active' : '' ?>">
          <i class="bi bi-tags"></i> Categories</a>
        <?php endif; ?>
        <a href="inventory.php"  class="list-group-item <?= $current_page === 'inventory.php' ? 'active' : '' ?>">
          <i class="bi bi-clipboard-data"></i> Stock Levels</a>
        <?php if (has_role(['admin', 'storekeeper'])): ?>
        <a href="deliveries.php" class="list-group-item <?= $current_page === 'deliveries.php' ? 'active' : '' ?>">
          <i class="bi bi-truck"></i> Deliveries</a>
        <a href="fleet.php" class="list-group-item <?= $current_page === 'fleet.php' ? 'active' : '' ?>">
          <i class="bi bi-truck"></i> Fleet &amp; Costs</a>
        <?php endif; ?>

        <div class="sidebar-heading">Management</div>
        <?php if (has_role(['admin'])): ?>
        <a href="analysis.php" class="list-group-item <?= $current_page === 'analysis.php' ? 'active' : '' ?>">
          <i class="bi bi-graph-up-arrow"></i> Profit &amp; Analysis</a>
        <?php endif; ?>
        <a href="reports.php"    class="list-group-item <?= $current_page === 'reports.php' ? 'active' : '' ?>">
          <i class="bi bi-bar-chart"></i> Reports</a>
        <?php if (has_role(['admin'])): ?>
        <a href="notifications.php" class="list-group-item <?= $current_page === 'notifications.php' ? 'active' : '' ?>">
          <i class="bi bi-bell"></i> Alerts &amp; Accountability</a>
        <a href="users.php"      class="list-group-item <?= $current_page === 'users.php' ? 'active' : '' ?>">
          <i class="bi bi-person-gear"></i> Users</a>
        <?php endif; ?>

      </div>
    </nav>
    <?php endif; ?>

    <!-- Main content area -->
    <main class="<?= $user ? 'col-md-10' : 'col-12' ?> ms-sm-auto px-md-4 py-4 main-content">

    <?php foreach (get_flashes() as $f): ?>
      <div class="alert alert-<?= e($f['type']) ?> alert-dismissible fade show no-print">
        <?= e($f['message']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endforeach; ?>
