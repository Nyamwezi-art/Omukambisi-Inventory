<?php
/** Role-scoped, filterable and print-friendly management reports. */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();
$role = current_user()['role'];
$reportOptions = match ($role) {
    'admin' => ['sales' => 'Sales', 'purchases' => 'Purchases', 'stock' => 'Stock Valuation', 'low_stock' => 'Low Stock', 'movements' => 'Stock Movements', 'deliveries' => 'Deliveries'],
    'storekeeper' => ['stock' => 'Stock Valuation', 'low_stock' => 'Low Stock', 'movements' => 'Stock Movements', 'deliveries' => 'Deliveries'],
    default => ['sales' => 'My Sales'],
};
$typeValue = $_GET['type'] ?? array_key_first($reportOptions);
$type = is_string($typeValue) ? trim($typeValue) : array_key_first($reportOptions);
if (!isset($reportOptions[$type])) $type = array_key_first($reportOptions);
$fromValue = $_GET['from'] ?? '';
$toValue = $_GET['to'] ?? '';
$from = is_string($fromValue) ? trim($fromValue) : '';
$to = is_string($toValue) ? trim($toValue) : '';
$customerFilter = max(0, (int)($_GET['customer'] ?? 0));
$productFilter = max(0, (int)($_GET['product'] ?? 0));
$supplierFilter = max(0, (int)($_GET['supplier'] ?? 0));
$dateError = '';
if (!valid_iso_date($from) || !valid_iso_date($to)) {
    $dateError = 'Use valid dates in year-month-day format.';
    $from = $to = '';
} elseif ($from !== '' && $to !== '' && $from > $to) {
    $dateError = 'The start date must be on or before the end date.';
    $from = $to = '';
}

$dateParts = [];
$dateTypes = '';
$dateParams = [];
$dateColumn = match ($type) {
    'sales' => 's.sale_date',
    'purchases' => 'p.purchase_date',
    'movements' => 'm.movement_date',
    'deliveries' => 'd.delivery_date',
    default => null,
};
if ($dateColumn !== null && $from !== '') {
    $dateParts[] = "$dateColumn >= ?"; $dateTypes .= 's'; $dateParams[] = $dateColumn === 'd.delivery_date' ? $from : $from . ' 00:00:00';
}
if ($dateColumn !== null && $to !== '') {
    $endExclusive = (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d');
    $dateParts[] = "$dateColumn < ?"; $dateTypes .= 's'; $dateParams[] = $dateColumn === 'd.delivery_date' ? $endExclusive : $endExclusive . ' 00:00:00';
}
$rows = [];
$columns = [];
$currencyTotal = 0.0;
$quantityTotal = 0.0;
$bindTypes = $dateTypes;
$bindParams = $dateParams;

switch ($type) {
    case 'sales':
        $where = ["s.status='completed'"];
        if ($dateParts) $where = array_merge($where, $dateParts);
        if ($role === 'sales') { $where[] = 's.user_id=?'; $bindTypes .= 'i'; $bindParams[] = (int)current_user()['user_id']; }
        if ($customerFilter > 0) { $where[] = 's.customer_id=?'; $bindTypes .= 'i'; $bindParams[] = $customerFilter; }
        if ($productFilter > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM sale_items filter_si WHERE filter_si.sale_id=s.sale_id AND filter_si.product_id=?)';
            $bindTypes .= 'i'; $bindParams[] = $productFilter;
        }
        $sql = "SELECT s.invoice_no, s.sale_date, IFNULL(c.name,'Walk-in Customer') customer,
                       (SELECT IFNULL(SUM(si.quantity),0) FROM sale_items si WHERE si.sale_id=s.sale_id) quantity,
                       s.subtotal, s.vat_amount, s.total_amount,
                       IFNULL((SELECT SUM(p.amount) FROM payments p WHERE p.sale_id=s.sale_id),0) paid,
                       s.payment_status
                FROM sales s LEFT JOIN customers c ON c.customer_id=s.customer_id
                WHERE " . implode(' AND ', $where) . " ORDER BY s.sale_date DESC";
        $columns = ['invoice_no' => 'Invoice', 'sale_date' => 'Date', 'customer' => 'Customer', 'quantity' => 'Qty', 'subtotal' => 'Subtotal', 'vat_amount' => 'VAT', 'total_amount' => 'Total', 'paid' => 'Paid', 'payment_status' => 'Payment'];
        break;
    case 'purchases':
        $where = $dateParts;
        if ($supplierFilter > 0) { $where[] = 'p.supplier_id=?'; $bindTypes .= 'i'; $bindParams[] = $supplierFilter; }
        $sql = "SELECT p.purchase_id, p.purchase_date, p.reference_no, s.name supplier,
                       (SELECT IFNULL(SUM(pi.quantity),0) FROM purchase_items pi WHERE pi.purchase_id=p.purchase_id) quantity,
                       p.total_amount, u.full_name recorded_by
                FROM purchases p JOIN suppliers s ON s.supplier_id=p.supplier_id
                JOIN users u ON u.user_id=p.user_id"
              . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY p.purchase_date DESC";
        $columns = ['purchase_id' => 'Purchase', 'purchase_date' => 'Date', 'supplier' => 'Supplier', 'reference_no' => 'Supplier Ref', 'quantity' => 'Qty', 'total_amount' => 'Total cost', 'recorded_by' => 'Recorded by'];
        break;
    case 'stock':
    case 'low_stock':
        $where = $type === 'low_stock' ? "WHERE p.status='active' AND p.quantity_in_stock <= p.reorder_level" : '';
        $sql = "SELECT p.sku, p.product_name, c.category_name, p.unit_of_measure,
                       p.quantity_in_stock, p.reorder_level, p.cost_price,
                       (p.quantity_in_stock*p.cost_price) stock_value, p.status
                FROM products p JOIN categories c ON c.category_id=p.category_id
                $where ORDER BY (p.quantity_in_stock <= p.reorder_level) DESC, p.product_name";
        $columns = ['sku' => 'SKU', 'product_name' => 'Product', 'category_name' => 'Category', 'unit_of_measure' => 'Unit', 'quantity_in_stock' => 'On hand', 'reorder_level' => 'Reorder at', 'cost_price' => 'Unit cost', 'stock_value' => 'Stock value', 'status' => 'Status'];
        break;
    case 'movements':
        $sql = "SELECT m.movement_date, p.sku, p.product_name, m.movement_type, m.quantity,
                       m.balance_after, m.notes, u.full_name recorded_by
                FROM stock_movements m JOIN products p ON p.product_id=m.product_id
                JOIN users u ON u.user_id=m.user_id"
              . ($dateParts ? ' WHERE ' . implode(' AND ', $dateParts) : '')
              . " ORDER BY m.movement_date DESC, m.movement_id DESC";
        $columns = ['movement_date' => 'Date', 'sku' => 'SKU', 'product_name' => 'Product', 'movement_type' => 'Movement', 'quantity' => 'Change', 'balance_after' => 'Balance after', 'notes' => 'Reason / reference', 'recorded_by' => 'Recorded by'];
        break;
    case 'deliveries':
        $sql = "SELECT d.delivery_date, s.invoice_no, IFNULL(c.name,'Walk-in Customer') customer,
                       d.driver_name, d.vehicle_reg, d.destination, d.status, u.full_name recorded_by
                FROM deliveries d JOIN sales s ON s.sale_id=d.sale_id
                LEFT JOIN customers c ON c.customer_id=s.customer_id
                JOIN users u ON u.user_id=d.recorded_by"
              . ($dateParts ? ' WHERE ' . implode(' AND ', $dateParts) : '')
              . " ORDER BY d.delivery_date DESC, d.delivery_id DESC";
        $columns = ['delivery_date' => 'Date', 'invoice_no' => 'Invoice', 'customer' => 'Customer', 'driver_name' => 'Driver', 'vehicle_reg' => 'Vehicle', 'destination' => 'Destination', 'status' => 'Status', 'recorded_by' => 'Recorded by'];
        break;
}

$customerOptions = [];
$productOptions = [];
$supplierOptions = [];
if ($type === 'sales') {
    $customerOptions = $conn->query("SELECT customer_id, name FROM customers ORDER BY name")->fetch_all(MYSQLI_ASSOC);
    $productOptions = $conn->query("SELECT product_id, product_name, sku FROM products ORDER BY product_name")->fetch_all(MYSQLI_ASSOC);
} elseif ($type === 'purchases') {
    $supplierOptions = $conn->query("SELECT supplier_id, name FROM suppliers ORDER BY name")->fetch_all(MYSQLI_ASSOC);
}

$stmt = $conn->prepare($sql);
if ($bindTypes !== '') $stmt->bind_param($bindTypes, ...$bindParams);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
foreach ($rows as $row) {
    if (isset($row['total_amount'])) $currencyTotal += (float)$row['total_amount'];
    if (isset($row['quantity'])) $quantityTotal += (float)$row['quantity'];
    if (isset($row['stock_value'])) $currencyTotal += (float)$row['stock_value'];
}

$page_title = $reportOptions[$type] . ' Report';
include __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div><h3 class="mb-1"><i class="bi bi-bar-chart"></i> <?= e($reportOptions[$type]) ?> Report</h3><p class="text-muted mb-0">Report data is calculated from the current system records.</p></div>
  <button class="btn btn-outline-secondary no-print" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
</div>
<?php if ($dateError): ?><div class="alert alert-warning no-print"><?= e($dateError) ?></div><?php endif; ?>
<form method="get" class="row g-2 mb-3 no-print">
  <div class="col-md-4"><label class="form-label">Report</label><select class="form-select" name="type"><?php foreach ($reportOptions as $key => $label): ?><option value="<?= e($key) ?>" <?= $type === $key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
  <?php if ($dateColumn !== null): ?><div class="col-md-3"><label class="form-label">From</label><input type="date" class="form-control" name="from" value="<?= e($from) ?>"></div><div class="col-md-3"><label class="form-label">To</label><input type="date" class="form-control" name="to" value="<?= e($to) ?>"></div><?php endif; ?>
  <?php if ($type === 'sales'): ?><div class="col-md-4"><label class="form-label">Customer</label><select class="form-select" name="customer"><option value="0">All customers</option><?php foreach ($customerOptions as $customer): ?><option value="<?= (int)$customer['customer_id'] ?>" <?= $customerFilter === (int)$customer['customer_id'] ? 'selected' : '' ?>><?= e($customer['name']) ?></option><?php endforeach; ?></select></div><div class="col-md-4"><label class="form-label">Product</label><select class="form-select" name="product"><option value="0">All products</option><?php foreach ($productOptions as $product): ?><option value="<?= (int)$product['product_id'] ?>" <?= $productFilter === (int)$product['product_id'] ? 'selected' : '' ?>><?= e($product['product_name'] . ' — ' . $product['sku']) ?></option><?php endforeach; ?></select></div><?php elseif ($type === 'purchases'): ?><div class="col-md-4"><label class="form-label">Supplier</label><select class="form-select" name="supplier"><option value="0">All suppliers</option><?php foreach ($supplierOptions as $supplier): ?><option value="<?= (int)$supplier['supplier_id'] ?>" <?= $supplierFilter === (int)$supplier['supplier_id'] ? 'selected' : '' ?>><?= e($supplier['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
  <div class="col-auto align-self-end"><button class="btn btn-outline-primary"><i class="bi bi-funnel"></i> Run Report</button></div>
</form>

<?php if (in_array($type, ['sales', 'purchases', 'stock', 'low_stock'], true)): ?>
<div class="row g-3 mb-3"><div class="col-sm-4"><div class="card stat-card"><div class="card-body"><small class="text-muted"><?= in_array($type, ['sales','purchases'], true) ? 'Transactions' : 'Products' ?></small><div class="fs-4 fw-bold"><?= count($rows) ?></div></div></div></div>
<?php if (in_array($type, ['sales', 'purchases'], true)): ?><div class="col-sm-4"><div class="card stat-card"><div class="card-body"><small class="text-muted"><?= $type === 'sales' ? 'Sales total (incl. VAT)' : 'Purchase total' ?></small><div class="fs-4 fw-bold"><?= money($currencyTotal) ?></div></div></div></div><div class="col-sm-4"><div class="card stat-card"><div class="card-body"><small class="text-muted">Quantity across transactions</small><div class="fs-4 fw-bold"><?= e($quantityTotal + 0) ?></div></div></div></div>
<?php elseif (in_array($type, ['stock', 'low_stock'], true)): ?><div class="col-sm-4"><div class="card stat-card"><div class="card-body"><small class="text-muted">Stock valuation at latest unit cost</small><div class="fs-4 fw-bold"><?= money($currencyTotal) ?></div></div></div></div><?php endif; ?></div>
<?php endif; ?>

<div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><?php foreach ($columns as $label): ?><th><?= e($label) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php if (!$rows): ?><tr><td colspan="<?= count($columns) ?>" class="text-center text-muted py-4">No records match this report.</td></tr><?php endif; ?>
<?php foreach ($rows as $row): ?><tr><?php foreach ($columns as $key => $label): $value = $row[$key] ?? ''; ?>
<td class="<?= in_array($key, ['subtotal','vat_amount','total_amount','paid','quantity','quantity_in_stock','reorder_level','cost_price','stock_value','balance_after'], true) ? 'text-end' : '' ?>">
<?php if (in_array($key, ['sale_date','purchase_date','movement_date'], true)): ?><?= e(date('d M Y H:i', strtotime($value))) ?>
<?php elseif ($key === 'delivery_date'): ?><?= e(date('d M Y', strtotime($value))) ?>
<?php elseif ($key === 'purchase_id'): ?>PO-<?= (int)$value ?>
<?php elseif ($key === 'payment_status'): ?><span class="badge bg-<?= payment_badge((string)$value) ?>"><?= e(ucfirst((string)$value)) ?></span>
<?php elseif ($key === 'status' && $type === 'deliveries'): ?><span class="badge bg-<?= delivery_badge((string)$value) ?>"><?= e(ucwords(str_replace('_', ' ', (string)$value))) ?></span>
<?php elseif (in_array($key, ['subtotal','vat_amount','total_amount','paid','cost_price','stock_value'], true)): ?><?= money($value) ?>
<?php elseif ($key === 'quantity' && $type === 'movements'): ?><?= (float)$value > 0 ? '+' : '' ?><?= e($value + 0) ?>
<?php elseif (in_array($key, ['quantity','quantity_in_stock','reorder_level','balance_after'], true)): ?><?= e($value + 0) ?>
<?php else: ?><?= e($value !== '' ? $value : '—') ?><?php endif; ?></td>
<?php endforeach; ?></tr><?php endforeach; ?>
</tbody></table></div></div>
<?php include __DIR__ . '/includes/footer.php'; ?>
