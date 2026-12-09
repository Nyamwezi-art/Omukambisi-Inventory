<?php
/** Delivery dispatch and tracking linked directly to completed sales. */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'storekeeper']);
$prefillSaleId = (int)($_GET['sale_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $saleId = (int)($_POST['sale_id'] ?? 0);
        $date = trim($_POST['delivery_date'] ?? '');
        $assetId = (int)($_POST['asset_id'] ?? 0);
        $driverId = (int)($_POST['driver_id'] ?? 0);
        $driver = trim($_POST['driver_name'] ?? '');
        $vehicle = strtoupper(trim($_POST['vehicle_reg'] ?? ''));
        $destination = trim($_POST['destination'] ?? '');
        $notes = trim($_POST['notes'] ?? '');
        $initialStatus = $_POST['initial_status'] ?? 'pending';

        if ($saleId < 1 || !valid_iso_date($date) || $date === '' || $destination === '' || strlen($destination) > 200
            || strlen($notes) > 255 || !in_array($initialStatus, ['pending', 'in_transit'], true)) {
            set_flash('danger', 'Complete the delivery details with valid values.');
            redirect('deliveries.php');
        }

        $saleLookup = $conn->prepare("SELECT sale_id, invoice_no FROM sales WHERE sale_id=? AND status='completed'");
        $saleLookup->bind_param('i', $saleId);
        $saleLookup->execute();
        $sale = $saleLookup->get_result()->fetch_assoc();
        if (!$sale) {
            set_flash('danger', 'Choose a completed sale for this delivery.');
            redirect('deliveries.php');
        }
        $alreadyDispatched = $conn->prepare("SELECT delivery_id FROM deliveries WHERE sale_id=? AND status <> 'cancelled' LIMIT 1");
        $alreadyDispatched->bind_param('i', $saleId);
        $alreadyDispatched->execute();
        if ($alreadyDispatched->get_result()->fetch_assoc()) {
            set_flash('warning', 'This sale already has an active delivery. Open the delivery list to update it.');
            redirect("sale_view.php?id=$saleId");
        }

        $assetId = $assetId > 0 ? $assetId : null;
        $driverId = $driverId > 0 ? $driverId : null;
        $asset = null;
        if ($assetId !== null) {
            $assetLookup = $conn->prepare(
                "SELECT a.*, d.full_name AS assigned_driver_name, d.driver_id AS assigned_driver_id
                 FROM fleet_assets a LEFT JOIN fleet_drivers d ON d.driver_id=a.driver_id
                 WHERE a.asset_id=? AND a.status <> 'inactive'"
            );
            $assetLookup->bind_param('i', $assetId);
            $assetLookup->execute();
            $asset = $assetLookup->get_result()->fetch_assoc();
            if (!$asset || ($initialStatus === 'in_transit' && $asset['status'] !== 'in_yard')) {
                set_flash('danger', 'Choose a vehicle that is currently available in the yard.');
                redirect("deliveries.php?sale_id=$saleId");
            }
            $vehicle = strtoupper(trim($asset['registration'] ?: $asset['asset_name']));
            if ($driverId === null && $asset['assigned_driver_id']) $driverId = (int)$asset['assigned_driver_id'];
            if ($driver === '' && ($asset['assigned_driver_name'] || $asset['driver_name'])) {
                $driver = trim($asset['assigned_driver_name'] ?: $asset['driver_name']);
            }
        }
        if ($driverId !== null) {
            $driverLookup = $conn->prepare("SELECT full_name FROM fleet_drivers WHERE driver_id=? AND status='active'");
            $driverLookup->bind_param('i', $driverId);
            $driverLookup->execute();
            $driverRow = $driverLookup->get_result()->fetch_assoc();
            if (!$driverRow) {
                set_flash('danger', 'Choose an active driver.');
                redirect("deliveries.php?sale_id=$saleId");
            }
            $driver = $driverRow['full_name'];
        }
        if ($driver === '' || strlen($driver) > 100 || $vehicle === '' || strlen($vehicle) > 30) {
            set_flash('danger', 'Choose or enter both the driver and vehicle.');
            redirect("deliveries.php?sale_id=$saleId");
        }

        $uid = (int)current_user()['user_id'];
        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare(
                "INSERT INTO deliveries (sale_id, delivery_date, driver_name, vehicle_reg, asset_id, driver_id, destination, status, notes, recorded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->bind_param('isssiisssi', $saleId, $date, $driver, $vehicle, $assetId, $driverId, $destination, $initialStatus, $notes, $uid);
            $stmt->execute();
            $deliveryId = $conn->insert_id;

            // Dispatching now creates the fleet OUT movement as part of the same record.
            if ($initialStatus === 'in_transit' && $assetId !== null) {
                $assetUpdate = $conn->prepare("UPDATE fleet_assets SET status='out', current_location=? WHERE asset_id=?");
                $assetUpdate->bind_param('si', $destination, $assetId);
                $assetUpdate->execute();
                $purpose = 'Delivery ' . $sale['invoice_no'];
                $out = $conn->prepare(
                    "INSERT INTO fleet_movements (asset_id, direction, location, movement_at, purpose, notes, recorded_by)
                     VALUES (?, 'out', ?, NOW(), ?, ?, ?)"
                );
                $out->bind_param('isssi', $assetId, $destination, $purpose, $notes, $uid);
                $out->execute();
            }
            $conn->commit();
            record_accountability_event($conn, 'created', 'delivery', $deliveryId, "Delivery {$sale['invoice_no']} was created for $destination.");
            set_flash('success', $initialStatus === 'in_transit' ? 'Delivery dispatched and vehicle movement recorded.' : 'Delivery scheduled.');
        } catch (Throwable $e) {
            $conn->rollback();
            set_flash('danger', 'Could not create the delivery. Please try again.');
        }
        redirect('deliveries.php');
    }

    if ($action === 'status') {
        $deliveryId = (int)($_POST['delivery_id'] ?? 0);
        $next = $_POST['status'] ?? '';
        $allowed = [
            'pending' => ['in_transit', 'cancelled'],
            'in_transit' => ['delivered', 'cancelled'],
            'delivered' => ['returned'],
            'returned' => [],
            'cancelled' => [],
        ];
        if ($deliveryId < 1 || !in_array($next, ['pending', 'in_transit', 'delivered', 'returned', 'cancelled'], true)) {
            set_flash('danger', 'Invalid delivery update.');
            redirect('deliveries.php');
        }
        $find = $conn->prepare("SELECT d.*, s.invoice_no FROM deliveries d JOIN sales s ON s.sale_id=d.sale_id WHERE d.delivery_id=?");
        $find->bind_param('i', $deliveryId);
        $find->execute();
        $current = $find->get_result()->fetch_assoc();
        if (!$current || !in_array($next, $allowed[$current['status']] ?? [], true)) {
            set_flash('danger', 'That delivery status change is not allowed.');
            redirect('deliveries.php');
        }
        $conn->begin_transaction();
        try {
            $update = $conn->prepare('UPDATE deliveries SET status=? WHERE delivery_id=? AND status=?');
            $update->bind_param('sis', $next, $deliveryId, $current['status']);
            $update->execute();
            if ($update->affected_rows !== 1) throw new RuntimeException('Delivery changed before it could be updated.');

            // If it leaves after being scheduled, record the fleet OUT movement automatically.
            if ($next === 'in_transit' && $current['asset_id']) {
                $assetId = (int)$current['asset_id'];
                $assetUpdate = $conn->prepare("UPDATE fleet_assets SET status='out', current_location=? WHERE asset_id=?");
                $assetUpdate->bind_param('si', $current['destination'], $assetId);
                $assetUpdate->execute();
                $purpose = 'Delivery ' . $current['invoice_no'];
                $out = $conn->prepare("INSERT INTO fleet_movements (asset_id, direction, location, movement_at, purpose, notes, recorded_by) VALUES (?, 'out', ?, NOW(), ?, ?, ?)");
                $uid = (int)current_user()['user_id'];
                $currentDestination = $current['destination'];
                $currentNotes = $current['notes'];
                $out->bind_param('isssi', $assetId, $currentDestination, $purpose, $currentNotes, $uid);
                $out->execute();
            }
            // Goods can be delivered while the truck is still away. Only the explicit
            // returned-to-yard action records the automatic IN movement.
            if ($next === 'returned' && $current['asset_id']) {
                $assetId = (int)$current['asset_id'];
                $returnLocation = 'Company yard';
                $assetUpdate = $conn->prepare("UPDATE fleet_assets SET status='in_yard', current_location=? WHERE asset_id=?");
                $assetUpdate->bind_param('si', $returnLocation, $assetId);
                $assetUpdate->execute();
                $purpose = 'Returned from delivery ' . $current['invoice_no'];
                $returnNotes = 'Automatically recorded when the vehicle was marked returned to yard.';
                $uid = (int)current_user()['user_id'];
                $in = $conn->prepare("INSERT INTO fleet_movements (asset_id, direction, location, movement_at, purpose, notes, recorded_by) VALUES (?, 'in', ?, NOW(), ?, ?, ?)");
                $in->bind_param('isssi', $assetId, $returnLocation, $purpose, $returnNotes, $uid);
                $in->execute();
            }
            $conn->commit();
            $verb = $next === 'cancelled' ? 'cancelled' : 'updated to ' . str_replace('_', ' ', $next);
            record_accountability_event($conn, $next, 'delivery', $deliveryId, "Delivery {$current['invoice_no']} was $verb.", $next === 'cancelled', 'deliveries.php');
            set_flash('success', $next === 'delivered' ? 'Goods marked delivered. The vehicle remains out until you mark it returned to yard.' : ($next === 'returned' && $current['asset_id'] ? 'Vehicle returned to yard and its return movement was recorded automatically.' : 'Delivery status updated.'));
        } catch (Throwable $e) {
            $conn->rollback();
            set_flash('danger', 'The delivery could not be updated. Refresh and try again.');
        }
        redirect('deliveries.php');
    }

    set_flash('danger', 'Unknown delivery action.');
    redirect('deliveries.php');
}

$statusFilter = trim($_GET['status'] ?? '');
$statuses = ['pending', 'in_transit', 'delivered', 'returned', 'cancelled'];
$where = in_array($statusFilter, $statuses, true) ? 'WHERE d.status=?' : '';
$sql = "SELECT d.*, s.invoice_no, s.total_amount, IFNULL(c.name,'Walk-in Customer') AS customer, u.full_name AS recorded_by
        FROM deliveries d JOIN sales s ON s.sale_id=d.sale_id
        LEFT JOIN customers c ON c.customer_id=s.customer_id JOIN users u ON u.user_id=d.recorded_by
        $where ORDER BY d.delivery_date DESC, d.delivery_id DESC";
$stmt = $conn->prepare($sql);
if ($where !== '') $stmt->bind_param('s', $statusFilter);
$stmt->execute();
$deliveries = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$saleSearch = trim((string)($_GET['sale_q'] ?? ''));
$salesSql = "SELECT s.sale_id, s.invoice_no, s.sale_date, IFNULL(c.name,'Walk-in Customer') AS customer, c.address AS customer_address
             FROM sales s LEFT JOIN customers c ON c.customer_id=s.customer_id WHERE s.status='completed'";
if ($saleSearch !== '') {
    $salesSql .= ' AND (s.invoice_no LIKE ? OR c.name LIKE ?)';
    $saleStmt = $conn->prepare($salesSql . ' ORDER BY s.sale_date DESC LIMIT 200');
    $saleLike = "%$saleSearch%";
    $saleStmt->bind_param('ss', $saleLike, $saleLike);
    $saleStmt->execute();
    $sales = $saleStmt->get_result()->fetch_all(MYSQLI_ASSOC);
} else {
    $sales = $conn->query($salesSql . ' ORDER BY s.sale_date DESC LIMIT 200')->fetch_all(MYSQLI_ASSOC);
}
$prefillSale = null;
foreach ($sales as $oneSale) if ((int)$oneSale['sale_id'] === $prefillSaleId) { $prefillSale = $oneSale; break; }
if ($prefillSaleId > 0 && !$prefillSale) {
    $prefillStmt = $conn->prepare("SELECT s.sale_id, s.invoice_no, s.sale_date, IFNULL(c.name,'Walk-in Customer') AS customer, c.address AS customer_address FROM sales s LEFT JOIN customers c ON c.customer_id=s.customer_id WHERE s.sale_id=? AND s.status='completed'");
    $prefillStmt->bind_param('i', $prefillSaleId);
    $prefillStmt->execute();
    $prefillSale = $prefillStmt->get_result()->fetch_assoc();
    if ($prefillSale) array_unshift($sales, $prefillSale);
}
$drivers = $conn->query("SELECT driver_id, full_name, license_class FROM fleet_drivers WHERE status='active' ORDER BY full_name")->fetch_all(MYSQLI_ASSOC);
$assets = $conn->query("SELECT a.asset_id, a.asset_name, a.registration, a.driver_id, a.driver_name, d.full_name AS assigned_driver_name FROM fleet_assets a LEFT JOIN fleet_drivers d ON d.driver_id=a.driver_id WHERE a.status='in_yard' ORDER BY a.asset_name")->fetch_all(MYSQLI_ASSOC);
$defaultDestination = $prefillSale['customer_address'] ?? '';

$page_title = 'Deliveries';
include __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div><h3 class="mb-1"><i class="bi bi-truck"></i> Deliveries</h3><p class="text-muted mb-0">Mark goods delivered first, then mark the vehicle returned when it reaches the yard.</p></div>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#deliveryModal" style="background:var(--omuk-blue);border-color:var(--omuk-blue)"><i class="bi bi-plus-lg"></i> New Delivery</button>
</div>
<form method="get" class="row g-2 mb-3 no-print"><div class="col-auto"><select name="status" class="form-select"><option value="">All statuses</option><?php foreach ($statuses as $status): ?><option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(ucwords(str_replace('_', ' ', $status))) ?></option><?php endforeach; ?></select></div><div class="col-md-4"><input name="sale_q" value="<?= e($saleSearch) ?>" class="form-control" placeholder="Invoice/customer to find a sale"></div><div class="col-auto"><button class="btn btn-outline-primary"><i class="bi bi-funnel"></i> Filter</button><a class="btn btn-outline-secondary" href="deliveries.php">Clear</a></div><div class="col text-end"><button type="button" class="btn btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button></div></form>

<div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Date</th><th>Sale / Customer</th><th>Driver &amp; Vehicle</th><th>Destination</th><th>Status</th><th>Recorded by</th><th class="no-print">Update</th></tr></thead><tbody>
<?php if (!$deliveries): ?><tr><td colspan="7" class="text-center text-muted py-4">No deliveries found.</td></tr><?php endif; ?>
<?php foreach ($deliveries as $d): $nextStatuses = ['pending' => ['in_transit', 'cancelled'], 'in_transit' => ['delivered', 'cancelled'], 'delivered' => ['returned']][$d['status']] ?? []; $statusLabel = match ($d['status']) { 'delivered' => 'Delivered to customer', 'returned' => 'Vehicle returned', 'in_transit' => 'On the road', default => ucwords(str_replace('_', ' ', $d['status'])) }; ?>
<tr><td><?= e(date('d M Y', strtotime($d['delivery_date']))) ?></td><td><a href="sale_view.php?id=<?= (int)$d['sale_id'] ?>"><strong><?= e($d['invoice_no']) ?></strong></a><br><small><?= e($d['customer']) ?></small></td><td><?= e($d['driver_name']) ?><br><small class="text-muted"><?= e($d['vehicle_reg']) ?></small></td><td><?= e($d['destination']) ?><?php if ($d['notes']): ?><br><small class="text-muted"><?= e($d['notes']) ?></small><?php endif; ?></td><td><span class="badge bg-<?= delivery_badge($d['status']) ?>"><?= e($statusLabel) ?></span></td><td><?= e($d['recorded_by']) ?></td><td class="no-print"><?php if ($nextStatuses): ?><form method="post" class="d-flex gap-1"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="status"><input type="hidden" name="delivery_id" value="<?= (int)$d['delivery_id'] ?>"><select name="status" class="form-select form-select-sm" required><option value="">Choose</option><?php foreach ($nextStatuses as $next): ?><option value="<?= e($next) ?>"><?= e($next === 'returned' ? 'Vehicle returned to yard' : ($next === 'delivered' ? 'Delivered to customer' : ucwords(str_replace('_', ' ', $next)))) ?></option><?php endforeach; ?></select><button class="btn btn-sm btn-outline-primary">Save</button></form><?php else: ?><span class="text-muted">—</span><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div></div>

<div class="modal fade no-print" id="deliveryModal" tabindex="-1"><div class="modal-dialog modal-lg"><form method="post" class="modal-content"><div class="modal-header"><div><h5 class="modal-title">Dispatch or Schedule Delivery</h5><small class="text-muted">The sale is carried from the receipt; select the driver and vehicle once.</small></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="create"><div class="row g-3">
<div class="col-12"><label class="form-label">Completed sale *</label><select class="form-select" name="sale_id" required><option value="">Choose a sale</option><?php foreach ($sales as $sale): ?><option value="<?= (int)$sale['sale_id'] ?>" <?= $prefillSaleId === (int)$sale['sale_id'] ? 'selected' : '' ?>><?= e($sale['invoice_no'] . ' — ' . $sale['customer'] . ' (' . date('d M Y', strtotime($sale['sale_date'])) . ')') ?></option><?php endforeach; ?></select></div>
<div class="col-md-4"><label class="form-label">Delivery date *</label><input type="date" class="form-control" name="delivery_date" value="<?= e(date('Y-m-d')) ?>" required></div><div class="col-md-4"><label class="form-label">Vehicle status *</label><select class="form-select" name="initial_status"><option value="pending">Schedule for dispatch</option><option value="in_transit">Leaving now</option></select></div><div class="col-md-4"><label class="form-label">Destination *</label><input class="form-control" name="destination" maxlength="200" value="<?= e($defaultDestination) ?>" required></div>
<div class="col-md-6"><label class="form-label">Company vehicle or equipment</label><select class="form-select" name="asset_id" id="asset_id"><option value="">Use manual vehicle details</option><?php foreach ($assets as $asset): ?><option value="<?= (int)$asset['asset_id'] ?>" data-registration="<?= e($asset['registration'] ?: $asset['asset_name']) ?>" data-driver-id="<?= (int)($asset['driver_id'] ?? 0) ?>" data-driver-name="<?= e($asset['assigned_driver_name'] ?: $asset['driver_name']) ?>"><?= e($asset['asset_name'] . ($asset['registration'] ? ' — ' . $asset['registration'] : '')) ?></option><?php endforeach; ?></select><small class="text-muted">Only vehicles currently in the yard are listed.</small></div>
<div class="col-md-6"><label class="form-label">Driver</label><select class="form-select" name="driver_id" id="driver_id"><option value="">Use manual driver name</option><?php foreach ($drivers as $driverRow): ?><option value="<?= (int)$driverRow['driver_id'] ?>"><?= e($driverRow['full_name'] . ($driverRow['license_class'] ? ' — ' . $driverRow['license_class'] : '')) ?></option><?php endforeach; ?></select></div>
<div class="col-md-6"><label class="form-label">Driver name *</label><input class="form-control" name="driver_name" id="driver_name" maxlength="100" required></div><div class="col-md-6"><label class="form-label">Vehicle registration *</label><input class="form-control" name="vehicle_reg" id="vehicle_reg" maxlength="30" required></div><div class="col-12"><label class="form-label">Notes</label><textarea class="form-control" name="notes" maxlength="255" placeholder="Loading details, contact person, delivery instructions"></textarea></div>
</div></div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save Delivery</button></div></form></div></div>
<script>
const assetPicker = document.getElementById('asset_id');
assetPicker.addEventListener('change', () => {
  const choice = assetPicker.options[assetPicker.selectedIndex];
  if (choice.value) {
    document.getElementById('vehicle_reg').value = choice.dataset.registration || '';
    document.getElementById('driver_name').value = choice.dataset.driverName || '';
    if (choice.dataset.driverId && choice.dataset.driverId !== '0') document.getElementById('driver_id').value = choice.dataset.driverId;
  }
});
document.getElementById('driver_id').addEventListener('change', (event) => {
  const selected = event.target.options[event.target.selectedIndex];
  if (selected.value) document.getElementById('driver_name').value = selected.text.split(' — ')[0];
});
<?php if ($prefillSale): ?>new bootstrap.Modal(document.getElementById('deliveryModal')).show();<?php endif; ?>
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
