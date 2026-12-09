<?php
/** Fleet register, vehicle movement log, and operating cost records. */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin', 'storekeeper']);

$assetTypes = [
    'lorry' => 'Lorry', 'tipper' => 'Tipper', 'trailer' => 'Trailer',
    'pickup' => 'Pickup', 'canter' => 'Canter', 'caterpillar' => 'Caterpillar', 'other' => 'Other equipment',
];
$costTypes = [
    'fuel' => 'Fuel', 'maintenance' => 'Maintenance', 'other' => 'Other cost',
    'caterpillar_hire' => 'Caterpillar hire (hourly)',
];
$incomeTypes = ['delivery' => 'Delivery income', 'hire' => 'Hire income', 'other' => 'Other income'];
$userId = (int)current_user()['user_id'];

function fleet_valid_datetime(string $value): bool {
    $date = DateTime::createFromFormat('!Y-m-d\\TH:i', $value);
    return $date !== false && $date->format('Y-m-d\\TH:i') === $value;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = $_POST['action'] ?? '';

    if (in_array($action, ['add_driver', 'edit_driver'], true)) {
        $driverId = (int)($_POST['driver_id'] ?? 0);
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? ''));
        $nationalId = trim((string)($_POST['national_id'] ?? ''));
        $licenseNumber = strtoupper(trim((string)($_POST['license_number'] ?? '')));
        $licenseClass = trim((string)($_POST['license_class'] ?? ''));
        $licenseExpiry = trim((string)($_POST['license_expiry'] ?? ''));
        $emergencyName = trim((string)($_POST['emergency_contact_name'] ?? ''));
        $emergencyPhone = trim((string)($_POST['emergency_contact_phone'] ?? ''));
        $address = trim((string)($_POST['address'] ?? ''));
        $notes = trim((string)($_POST['driver_notes'] ?? ''));
        if ($fullName === '' || strlen($fullName) > 120 || $phone === '' || strlen($phone) > 30
            || strlen($nationalId) > 30 || $licenseNumber === '' || strlen($licenseNumber) > 50
            || strlen($licenseClass) > 60 || ($licenseExpiry !== '' && !valid_iso_date($licenseExpiry))
            || strlen($emergencyName) > 120 || strlen($emergencyPhone) > 30
            || strlen($address) > 180 || strlen($notes) > 255
            || ($action === 'edit_driver' && $driverId < 1)) {
            set_flash('danger', 'Enter the driver name, phone, and licence number. Check the other details and try again.');
            redirect('fleet.php#drivers');
        }
        $nationalIdValue = $nationalId === '' ? null : $nationalId;
        $licenseClassValue = $licenseClass === '' ? null : $licenseClass;
        $licenseExpiryValue = $licenseExpiry === '' ? null : $licenseExpiry;
        $emergencyNameValue = $emergencyName === '' ? null : $emergencyName;
        $emergencyPhoneValue = $emergencyPhone === '' ? null : $emergencyPhone;
        $addressValue = $address === '' ? null : $address;
        $notesValue = $notes === '' ? null : $notes;
        try {
            if ($action === 'add_driver') {
                $stmt = $conn->prepare(
                    'INSERT INTO fleet_drivers (full_name, phone, national_id, license_number, license_class,
                     license_expiry, emergency_contact_name, emergency_contact_phone, address, notes, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->bind_param('ssssssssssi', $fullName, $phone, $nationalIdValue, $licenseNumber, $licenseClassValue,
                    $licenseExpiryValue, $emergencyNameValue, $emergencyPhoneValue, $addressValue, $notesValue, $userId);
                $stmt->execute();
                set_flash('success', 'Driver details saved. You can now assign this driver to a vehicle.');
            } else {
                $stmt = $conn->prepare(
                    'UPDATE fleet_drivers SET full_name=?, phone=?, national_id=?, license_number=?, license_class=?,
                     license_expiry=?, emergency_contact_name=?, emergency_contact_phone=?, address=?, notes=? WHERE driver_id=?'
                );
                $stmt->bind_param('ssssssssssi', $fullName, $phone, $nationalIdValue, $licenseNumber, $licenseClassValue,
                    $licenseExpiryValue, $emergencyNameValue, $emergencyPhoneValue, $addressValue, $notesValue, $driverId);
                $stmt->execute();
                $sync = $conn->prepare('UPDATE fleet_assets SET driver_name=? WHERE driver_id=?');
                $sync->bind_param('si', $fullName, $driverId);
                $sync->execute();
                set_flash('success', 'Driver details updated.');
            }
        } catch (mysqli_sql_exception $e) {
            set_flash('danger', $e->getCode() === 1062 ? 'That licence number is already assigned to another driver.' : 'Could not save the driver details. Please try again.');
        }
        redirect('fleet.php#drivers');
    }

    if ($action === 'driver_status') {
        $driverId = (int)($_POST['driver_id'] ?? 0);
        $nextStatus = (string)($_POST['status'] ?? '');
        if ($driverId < 1 || !in_array($nextStatus, ['active', 'inactive'], true)) {
            set_flash('danger', 'Choose a valid driver status.');
            redirect('fleet.php#drivers');
        }
        if ($nextStatus === 'inactive') {
            $assigned = $conn->prepare('SELECT COUNT(*) AS total FROM fleet_assets WHERE driver_id=?');
            $assigned->bind_param('i', $driverId);
            $assigned->execute();
            if ((int)$assigned->get_result()->fetch_assoc()['total'] > 0) {
                set_flash('warning', 'Assign the driver’s vehicle to someone else before marking this driver inactive.');
                redirect('fleet.php#drivers');
            }
        }
        $stmt = $conn->prepare('UPDATE fleet_drivers SET status=? WHERE driver_id=?');
        $stmt->bind_param('si', $nextStatus, $driverId);
        $stmt->execute();
        set_flash('success', $nextStatus === 'active' ? 'Driver reactivated.' : 'Driver marked inactive.');
        redirect('fleet.php#drivers');
    }

    if ($action === 'assign_driver') {
        $assetId = (int)($_POST['asset_id'] ?? 0);
        $driverId = (int)($_POST['driver_id'] ?? 0);
        if ($assetId < 1) {
            set_flash('danger', 'Choose a valid vehicle.');
            redirect('fleet.php');
        }
        $driverIdValue = null;
        $driverNameValue = null;
        if ($driverId > 0) {
            $driverStmt = $conn->prepare("SELECT full_name FROM fleet_drivers WHERE driver_id=? AND status='active'");
            $driverStmt->bind_param('i', $driverId);
            $driverStmt->execute();
            $driver = $driverStmt->get_result()->fetch_assoc();
            if (!$driver) {
                set_flash('danger', 'Choose an active driver.');
                redirect('fleet.php');
            }
            $driverIdValue = $driverId;
            $driverNameValue = $driver['full_name'];
        }
        $stmt = $conn->prepare("UPDATE fleet_assets SET driver_id=?, driver_name=? WHERE asset_id=? AND status <> 'inactive'");
        $stmt->bind_param('isi', $driverIdValue, $driverNameValue, $assetId);
        $stmt->execute();
        set_flash($stmt->affected_rows === 1 ? 'success' : 'info', $stmt->affected_rows === 1 ? 'Vehicle driver assignment updated.' : 'No vehicle assignment was changed.');
        redirect('fleet.php');
    }

    if ($action === 'add_asset') {
        $name = trim((string)($_POST['asset_name'] ?? ''));
        $registration = strtoupper(trim((string)($_POST['registration'] ?? '')));
        $type = (string)($_POST['asset_type'] ?? '');
        $ownership = (string)($_POST['ownership'] ?? 'company');
        $driverId = (int)($_POST['driver_id'] ?? 0);
        $status = (string)($_POST['status'] ?? 'in_yard');
        $location = trim((string)($_POST['current_location'] ?? ''));
        if ($name === '' || strlen($name) > 120 || strlen($registration) > 30
            || !isset($assetTypes[$type]) || !in_array($ownership, ['company', 'hired'], true)
            || !in_array($status, ['in_yard', 'out', 'maintenance'], true)
            || $location === '' || strlen($location) > 150) {
            set_flash('danger', 'Enter a name, equipment type, and current location. Check the other fields and try again.');
            redirect('fleet.php');
        }
        $registrationValue = $registration === '' ? null : $registration;
        $driverIdValue = null;
        $driverNameValue = null;
        if ($driverId > 0) {
            $driverStmt = $conn->prepare("SELECT full_name FROM fleet_drivers WHERE driver_id=? AND status='active'");
            $driverStmt->bind_param('i', $driverId);
            $driverStmt->execute();
            $selectedDriver = $driverStmt->get_result()->fetch_assoc();
            if (!$selectedDriver) {
                set_flash('danger', 'Choose an active driver for the vehicle.');
                redirect('fleet.php');
            }
            $driverIdValue = $driverId;
            $driverNameValue = $selectedDriver['full_name'];
        }
        $stmt = $conn->prepare(
            'INSERT INTO fleet_assets (asset_name, registration, asset_type, ownership, driver_id, driver_name, status, current_location, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('ssssisssi', $name, $registrationValue, $type, $ownership, $driverIdValue, $driverNameValue, $status, $location, $userId);
        try {
            $stmt->execute();
            set_flash('success', 'Vehicle or equipment added to the fleet register.');
        } catch (mysqli_sql_exception $e) {
            set_flash('danger', $e->getCode() === 1062 ? 'That registration is already in the fleet register.' : 'Could not add the vehicle. Please try again.');
        }
        redirect('fleet.php');
    }

    if ($action === 'record_movement') {
        $assetId = (int)($_POST['asset_id'] ?? 0);
        $direction = (string)($_POST['direction'] ?? '');
        $location = trim((string)($_POST['location'] ?? ''));
        $movementAt = trim((string)($_POST['movement_at'] ?? ''));
        $purpose = trim((string)($_POST['purpose'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));
        if ($assetId < 1 || !in_array($direction, ['out', 'in'], true) || $location === ''
            || strlen($location) > 150 || !fleet_valid_datetime($movementAt)
            || strlen($purpose) > 150 || strlen($notes) > 255) {
            set_flash('danger', 'Enter a vehicle, in/out direction, location, and valid time.');
            redirect('fleet.php');
        }
        $movementAt = str_replace('T', ' ', $movementAt) . ':00';
        $conn->begin_transaction();
        try {
            $assetStmt = $conn->prepare("SELECT asset_id FROM fleet_assets WHERE asset_id=? AND status <> 'inactive' FOR UPDATE");
            $assetStmt->bind_param('i', $assetId);
            $assetStmt->execute();
            if (!$assetStmt->get_result()->fetch_assoc()) throw new RuntimeException('Choose an active vehicle or equipment record.');

            $purposeValue = $purpose === '' ? null : $purpose;
            $notesValue = $notes === '' ? null : $notes;
            $insert = $conn->prepare(
                'INSERT INTO fleet_movements (asset_id, direction, location, movement_at, purpose, notes, recorded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->bind_param('isssssi', $assetId, $direction, $location, $movementAt, $purposeValue, $notesValue, $userId);
            $insert->execute();

            $nextStatus = $direction === 'out' ? 'out' : 'in_yard';
            $update = $conn->prepare('UPDATE fleet_assets SET status=?, current_location=? WHERE asset_id=?');
            $update->bind_param('ssi', $nextStatus, $location, $assetId);
            $update->execute();
            $conn->commit();
            set_flash('success', 'Movement saved; the fleet register now shows the latest status and location.');
        } catch (Throwable $e) {
            $conn->rollback();
            set_flash('danger', $e instanceof RuntimeException ? $e->getMessage() : 'Could not save the movement. Please try again.');
        }
        redirect('fleet.php');
    }

    if ($action === 'add_cost') {
        $type = (string)($_POST['cost_type'] ?? '');
        $assetId = (int)($_POST['asset_id'] ?? 0);
        $description = trim((string)($_POST['description'] ?? ''));
        $costDate = trim((string)($_POST['cost_date'] ?? ''));
        $details = trim((string)($_POST['details'] ?? ''));
        $amountInput = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_FLOAT);
        $litresInput = trim((string)($_POST['litres'] ?? ''));
        $hoursInput = filter_var($_POST['hours'] ?? null, FILTER_VALIDATE_FLOAT);
        $rateInput = filter_var($_POST['rate_per_hour'] ?? null, FILTER_VALIDATE_FLOAT);
        $litres = $litresInput === '' ? null : filter_var($litresInput, FILTER_VALIDATE_FLOAT);
        $isHire = $type === 'caterpillar_hire';
        $validDate = valid_iso_date($costDate) && $costDate !== '';
        $validLitres = $litresInput === '' || ($litres !== false && $litres >= 0);
        $validAmount = $isHire
            ? ($hoursInput !== false && $hoursInput > 0 && $rateInput !== false && $rateInput > 0)
            : ($amountInput !== false && $amountInput > 0);
        $assetRequired = !$isHire;
        if (!isset($costTypes[$type]) || $description === '' || strlen($description) > 160
            || strlen($details) > 255 || !$validDate || !$validLitres || !$validAmount
            || ($assetRequired && $assetId < 1) || (!$isHire && $litresInput !== '' && $type !== 'fuel')) {
            set_flash('danger', 'Check the cost type, vehicle, date, amount, and any hours or fuel litres, then try again.');
            redirect('fleet.php');
        }
        if ($assetId > 0) {
            $assetCheck = $conn->prepare("SELECT asset_id FROM fleet_assets WHERE asset_id=? AND status <> 'inactive'");
            $assetCheck->bind_param('i', $assetId);
            $assetCheck->execute();
            if (!$assetCheck->get_result()->fetch_assoc()) {
                set_flash('danger', 'Choose an active vehicle or equipment record.');
                redirect('fleet.php');
            }
        }
        $assetValue = $assetId > 0 ? $assetId : null;
        $litresValue = $type === 'fuel' && $litres !== false ? $litres : null;
        $hoursValue = $isHire ? (float)$hoursInput : null;
        $rateValue = $isHire ? (float)$rateInput : null;
        $amount = $isHire ? round($hoursValue * $rateValue, 2) : (float)$amountInput;
        $detailsValue = $details === '' ? null : $details;
        $stmt = $conn->prepare(
            'INSERT INTO fleet_costs (asset_id, cost_type, description, cost_date, litres, hours, rate_per_hour, amount, details, recorded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('isssddddsi', $assetValue, $type, $description, $costDate, $litresValue, $hoursValue, $rateValue, $amount, $detailsValue, $userId);
        $stmt->execute();
        set_flash('success', $isHire
            ? 'Caterpillar hire saved. Total charge: ' . money($amount) . '.'
            : 'Fleet cost saved.');
        redirect('fleet.php');
    }

    if ($action === 'add_income') {
        require_role(['admin']);
        $assetId = (int)($_POST['asset_id'] ?? 0);
        $type = (string)($_POST['income_type'] ?? '');
        $description = trim((string)($_POST['description'] ?? ''));
        $date = trim((string)($_POST['income_date'] ?? ''));
        $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_FLOAT);
        $details = trim((string)($_POST['details'] ?? ''));
        if (!isset($incomeTypes[$type]) || $description === '' || strlen($description) > 160 || !valid_iso_date($date) || $date === '' || $amount === false || $amount <= 0 || strlen($details) > 255) {
            set_flash('danger', 'Enter a valid income type, description, date and amount.'); redirect('fleet.php');
        }
        $assetValue = $assetId > 0 ? $assetId : null;
        if ($assetValue !== null) {
            $check = $conn->prepare("SELECT asset_id FROM fleet_assets WHERE asset_id=? AND status <> 'inactive'"); $check->bind_param('i', $assetValue); $check->execute();
            if (!$check->get_result()->fetch_assoc()) { set_flash('danger', 'Choose an active vehicle or equipment record.'); redirect('fleet.php'); }
        }
        $detailsValue = $details === '' ? null : $details;
        $stmt = $conn->prepare('INSERT INTO fleet_income (asset_id, income_type, description, income_date, amount, details, recorded_by) VALUES (?,?,?,?,?,?,?)');
        $stmt->bind_param('isssdsi', $assetValue, $type, $description, $date, $amount, $detailsValue, $userId);
        $stmt->execute();
        set_flash('success', 'Fleet income recorded. Vehicle profit updates automatically.'); redirect('fleet.php');
    }

    set_flash('danger', 'Unknown fleet action.');
    redirect('fleet.php');
}

$monthValue = $_GET['month'] ?? date('Y-m');
$month = is_string($monthValue) ? trim($monthValue) : date('Y-m');
$monthDate = DateTimeImmutable::createFromFormat('!Y-m', $month);
if (!$monthDate || $monthDate->format('Y-m') !== $month) $monthDate = new DateTimeImmutable('first day of this month');
$month = $monthDate->format('Y-m');
$monthStart = $monthDate->format('Y-m-01');
$monthEnd = $monthDate->modify('first day of next month')->format('Y-m-01');

$drivers = $conn->query(
    "SELECT d.*,
       (SELECT COUNT(*) FROM fleet_assets a WHERE a.driver_id=d.driver_id) AS assigned_assets
     FROM fleet_drivers d ORDER BY FIELD(d.status,'active','inactive'), d.full_name"
)->fetch_all(MYSQLI_ASSOC);
$activeDrivers = array_values(array_filter($drivers, static fn($d) => $d['status'] === 'active'));
$editDriverId = max(0, (int)($_GET['edit_driver'] ?? 0));
$driverForm = [
    'driver_id' => 0, 'full_name' => '', 'phone' => '', 'national_id' => '', 'license_number' => '',
    'license_class' => '', 'license_expiry' => '', 'emergency_contact_name' => '',
    'emergency_contact_phone' => '', 'address' => '', 'notes' => '',
];
if ($editDriverId > 0) {
    $editStmt = $conn->prepare('SELECT * FROM fleet_drivers WHERE driver_id=?');
    $editStmt->bind_param('i', $editDriverId);
    $editStmt->execute();
    $editRow = $editStmt->get_result()->fetch_assoc();
    if ($editRow) $driverForm = array_merge($driverForm, $editRow);
}

$assets = $conn->query(
    "SELECT a.*, d.full_name AS linked_driver_name, d.phone AS driver_phone, d.license_number AS driver_license,
      CASE a.asset_type WHEN 'lorry' THEN 'Lorry' WHEN 'tipper' THEN 'Tipper'
      WHEN 'trailer' THEN 'Trailer' WHEN 'pickup' THEN 'Pickup' WHEN 'canter' THEN 'Canter'
      WHEN 'caterpillar' THEN 'Caterpillar' ELSE 'Other equipment' END AS type_label
     FROM fleet_assets a LEFT JOIN fleet_drivers d ON d.driver_id=a.driver_id
     ORDER BY FIELD(a.status,'out','maintenance','in_yard','inactive'), a.asset_name"
)->fetch_all(MYSQLI_ASSOC);
$activeAssets = array_values(array_filter($assets, static fn($a) => $a['status'] !== 'inactive'));
$assetCount = count($activeAssets);
$outCount = count(array_filter($activeAssets, static fn($a) => $a['status'] === 'out'));
$maintenanceCount = count(array_filter($activeAssets, static fn($a) => $a['status'] === 'maintenance'));

$totalsStmt = $conn->prepare(
    'SELECT cost_type, COUNT(*) entries, COALESCE(SUM(amount),0) total
     FROM fleet_costs WHERE cost_date>=? AND cost_date<? GROUP BY cost_type'
);
$totalsStmt->bind_param('ss', $monthStart, $monthEnd);
$totalsStmt->execute();
$costTotals = ['fuel' => 0.0, 'maintenance' => 0.0, 'other' => 0.0, 'caterpillar_hire' => 0.0];
$costEntries = 0;
foreach ($totalsStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
    $costTotals[$row['cost_type']] = (float)$row['total'];
    $costEntries += (int)$row['entries'];
}
$monthTotal = array_sum($costTotals);
$monthIncome = 0.0;
$monthProfit = 0.0;
if (has_role(['admin'])) {
    $incomeStmt = $conn->prepare('SELECT COALESCE(SUM(amount),0) AS total FROM fleet_income WHERE income_date>=? AND income_date<?');
    $incomeStmt->bind_param('ss', $monthStart, $monthEnd); $incomeStmt->execute();
    $monthIncome = (float)$incomeStmt->get_result()->fetch_assoc()['total'];
    $monthProfit = $monthIncome - $monthTotal;
}

$costStmt = $conn->prepare(
    'SELECT c.*, a.asset_name, a.registration, u.full_name AS recorded_by
     FROM fleet_costs c LEFT JOIN fleet_assets a ON a.asset_id=c.asset_id
     JOIN users u ON u.user_id=c.recorded_by
     WHERE c.cost_date>=? AND c.cost_date<? ORDER BY c.cost_date DESC, c.cost_id DESC'
);
$costStmt->bind_param('ss', $monthStart, $monthEnd);
$costStmt->execute();
$costRows = $costStmt->get_result()->fetch_all(MYSQLI_ASSOC);

$fuelStmt = $conn->prepare(
    "SELECT c.cost_date, a.asset_name, a.registration, COUNT(*) AS entries,
            COALESCE(SUM(c.litres),0) AS litres, SUM(c.amount) AS amount
     FROM fleet_costs c JOIN fleet_assets a ON a.asset_id=c.asset_id
     WHERE c.cost_type='fuel' AND c.cost_date>=? AND c.cost_date<?
     GROUP BY c.cost_date, c.asset_id, a.asset_name, a.registration
     ORDER BY c.cost_date DESC, a.asset_name"
);
$fuelStmt->bind_param('ss', $monthStart, $monthEnd);
$fuelStmt->execute();
$dailyFuelRows = $fuelStmt->get_result()->fetch_all(MYSQLI_ASSOC);

$movementRows = $conn->query(
    "SELECT m.*, a.asset_name, a.registration, u.full_name AS recorded_by
     FROM fleet_movements m JOIN fleet_assets a ON a.asset_id=m.asset_id
     JOIN users u ON u.user_id=m.recorded_by
     ORDER BY m.movement_at DESC, m.movement_id DESC LIMIT 30"
)->fetch_all(MYSQLI_ASSOC);

$page_title = 'Fleet & Costs';
include __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
  <div><h3 class="mb-1"><i class="bi bi-truck-front"></i> Fleet &amp; Costs</h3><p class="text-muted mb-0">Track vehicles, locations, trips, fuel and hourly equipment hire.</p></div>
  <form method="get" class="d-flex align-items-end gap-2 no-print"><div><label class="form-label mb-1" for="month">Cost month</label><input class="form-control" type="month" id="month" name="month" value="<?= e($month) ?>"></div><button class="btn btn-outline-primary">Show</button></form>
</div>

<div class="row g-3 mb-4">
  <div class="col-sm-6 col-xl-3"><div class="card stat-card h-100"><div class="card-body"><small class="text-muted">Active fleet &amp; equipment</small><div class="fs-4 fw-bold"><?= $assetCount ?></div></div></div></div>
  <div class="col-sm-6 col-xl-3"><div class="card stat-card h-100"><div class="card-body"><small class="text-muted">Currently out</small><div class="fs-4 fw-bold"><?= $outCount ?></div></div></div></div>
  <div class="col-sm-6 col-xl-3"><div class="card stat-card h-100"><div class="card-body"><small class="text-muted">In maintenance</small><div class="fs-4 fw-bold"><?= $maintenanceCount ?></div></div></div></div>
  <?php if (has_role(['admin'])): ?><div class="col-sm-6 col-xl-3"><div class="card stat-card h-100"><div class="card-body"><small class="text-muted">Fleet income / profit</small><div class="fs-4 fw-bold text-success"><?= money($monthIncome) ?></div><small class="text-muted">Costs <?= money($monthTotal) ?> · <strong class="<?= $monthProfit >= 0 ? 'text-success' : 'text-danger' ?>">Profit <?= money($monthProfit) ?></strong></small></div></div></div><?php else: ?><div class="col-sm-6 col-xl-3"><div class="card stat-card h-100"><div class="card-body"><small class="text-muted">Fleet costs this month</small><div class="fs-4 fw-bold text-danger"><?= money($monthTotal) ?></div><small class="text-muted">Income and profit are Admin-only.</small></div></div></div><?php endif; ?>
</div>

<div class="row g-3 mb-4" id="drivers">
  <div class="col-lg-5"><div class="card h-100"><div class="card-header fw-semibold"><i class="bi bi-person-vcard"></i> <?= $editDriverId > 0 && (int)$driverForm['driver_id'] > 0 ? 'Edit driver details' : 'Register a driver' ?></div><form method="post"><div class="card-body">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="<?= $editDriverId > 0 && (int)$driverForm['driver_id'] > 0 ? 'edit_driver' : 'add_driver' ?>">
    <?php if ($editDriverId > 0 && (int)$driverForm['driver_id'] > 0): ?><input type="hidden" name="driver_id" value="<?= (int)$driverForm['driver_id'] ?>"><?php endif; ?>
    <div class="row g-2"><div class="col-md-7"><label class="form-label">Full name *</label><input class="form-control" name="full_name" maxlength="120" value="<?= e($driverForm['full_name']) ?>" required></div><div class="col-md-5"><label class="form-label">Phone *</label><input class="form-control" name="phone" maxlength="30" value="<?= e($driverForm['phone']) ?>" required></div></div>
    <div class="row g-2 mt-0"><div class="col-md-5"><label class="form-label">National ID</label><input class="form-control" name="national_id" maxlength="30" value="<?= e($driverForm['national_id']) ?>"></div><div class="col-md-7"><label class="form-label">Driving licence number *</label><input class="form-control" name="license_number" maxlength="50" value="<?= e($driverForm['license_number']) ?>" required></div></div>
    <div class="row g-2 mt-0"><div class="col-md-7"><label class="form-label">Licence class</label><input class="form-control" name="license_class" maxlength="60" value="<?= e($driverForm['license_class']) ?>" placeholder="As shown on licence"></div><div class="col-md-5"><label class="form-label">Licence expiry</label><input class="form-control" type="date" name="license_expiry" value="<?= e($driverForm['license_expiry']) ?>"></div></div>
    <div class="row g-2 mt-0"><div class="col-md-6"><label class="form-label">Emergency contact</label><input class="form-control" name="emergency_contact_name" maxlength="120" value="<?= e($driverForm['emergency_contact_name']) ?>"></div><div class="col-md-6"><label class="form-label">Emergency phone</label><input class="form-control" name="emergency_contact_phone" maxlength="30" value="<?= e($driverForm['emergency_contact_phone']) ?>"></div></div>
    <div class="row g-2 mt-0"><div class="col-md-6"><label class="form-label">Address / area</label><input class="form-control" name="address" maxlength="180" value="<?= e($driverForm['address']) ?>"></div><div class="col-md-6"><label class="form-label">Notes</label><input class="form-control" name="driver_notes" maxlength="255" value="<?= e($driverForm['notes']) ?>"></div></div>
  </div><div class="card-footer bg-white d-flex gap-2"><button class="btn btn-primary flex-grow-1"><?= $editDriverId > 0 && (int)$driverForm['driver_id'] > 0 ? 'Save driver changes' : 'Save driver' ?></button><?php if ($editDriverId > 0 && (int)$driverForm['driver_id'] > 0): ?><a class="btn btn-outline-secondary" href="fleet.php#drivers">Cancel</a><?php endif; ?></div></form></div></div>
  <div class="col-lg-7"><div class="card h-100"><div class="card-header fw-semibold">Driver directory</div><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Driver / contact</th><th>Licence</th><th>Expiry</th><th>Vehicles</th><th>Status</th><th></th></tr></thead><tbody>
    <?php if (!$drivers): ?><tr><td colspan="6" class="text-center text-muted py-4">No drivers registered yet.</td></tr><?php endif; ?>
    <?php foreach ($drivers as $driver): $expired = $driver['license_expiry'] && $driver['license_expiry'] < date('Y-m-d'); ?><tr><td class="fw-semibold"><?= e($driver['full_name']) ?><div class="small text-muted"><?= e($driver['phone']) ?><?= $driver['national_id'] ? ' · ID ' . e($driver['national_id']) : '' ?></div><?php if ($driver['emergency_contact_phone']): ?><div class="small text-muted">Emergency: <?= e($driver['emergency_contact_name'] ?: 'Contact') ?> <?= e($driver['emergency_contact_phone']) ?></div><?php endif; ?></td><td><?= e($driver['license_number']) ?><?php if ($driver['license_class']): ?><div class="small text-muted">Class: <?= e($driver['license_class']) ?></div><?php endif; ?></td><td><?php if ($driver['license_expiry']): ?><span class="badge bg-<?= $expired ? 'danger' : 'light text-dark' ?>"><?= $expired ? 'Expired ' : '' ?><?= e(date('d M Y', strtotime($driver['license_expiry']))) ?></span><?php else: ?>—<?php endif; ?></td><td><?= (int)$driver['assigned_assets'] ?></td><td><span class="badge bg-<?= $driver['status'] === 'active' ? 'success' : 'secondary' ?>"><?= e(ucfirst($driver['status'])) ?></span></td><td class="text-nowrap"><a class="btn btn-sm btn-outline-primary" href="fleet.php?edit_driver=<?= (int)$driver['driver_id'] ?>&amp;month=<?= e($month) ?>#drivers">Edit</a><form method="post" class="d-inline"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="driver_status"><input type="hidden" name="driver_id" value="<?= (int)$driver['driver_id'] ?>"><input type="hidden" name="status" value="<?= $driver['status'] === 'active' ? 'inactive' : 'active' ?>"><button class="btn btn-sm btn-outline-secondary" <?= $driver['status'] === 'active' && (int)$driver['assigned_assets'] > 0 ? 'disabled title="Reassign the vehicle first"' : '' ?>><?= $driver['status'] === 'active' ? 'Deactivate' : 'Reactivate' ?></button></form></td></tr><?php endforeach; ?>
  </tbody></table></div></div></div>
</div>

<div class="row g-3 mb-4">
  <div class="col-lg-4"><div class="card h-100"><div class="card-header fw-semibold"><i class="bi bi-plus-circle"></i> Add a vehicle or equipment</div><form method="post"><div class="card-body">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_asset">
    <label class="form-label">Name / fleet number *</label><input class="form-control mb-2" name="asset_name" maxlength="120" placeholder="e.g. Main tipper or KDA 123A" required>
    <div class="row g-2"><div class="col-6"><label class="form-label">Type *</label><select class="form-select" name="asset_type" required><option value="">Choose</option><?php foreach ($assetTypes as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select></div><div class="col-6"><label class="form-label">Ownership</label><select class="form-select" name="ownership"><option value="company">Company</option><option value="hired">Hired</option></select></div></div>
    <div class="row g-2 mt-0"><div class="col-6"><label class="form-label">Registration</label><input class="form-control" name="registration" maxlength="30" placeholder="If applicable"></div><div class="col-6"><label class="form-label">Assigned driver</label><select class="form-select" name="driver_id"><option value="0">No driver assigned</option><?php foreach ($activeDrivers as $driver): ?><option value="<?= (int)$driver['driver_id'] ?>"><?= e($driver['full_name'] . ' — ' . $driver['phone']) ?></option><?php endforeach; ?></select></div></div>
    <div class="row g-2 mt-0"><div class="col-6"><label class="form-label">Current status</label><select class="form-select" name="status"><option value="in_yard">In yard</option><option value="out">Out</option><option value="maintenance">Maintenance</option></select></div><div class="col-6"><label class="form-label">Current location *</label><input class="form-control" name="current_location" maxlength="150" value="Company yard" required></div></div>
  </div><div class="card-footer bg-white"><button class="btn btn-primary w-100">Add to fleet</button></div></form></div></div>

  <div class="col-lg-4"><div class="card h-100"><div class="card-header fw-semibold"><i class="bi bi-arrow-left-right"></i> Record vehicle in / out</div><form method="post"><div class="card-body">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="record_movement">
    <label class="form-label">Vehicle or equipment *</label><select class="form-select mb-2" name="asset_id" required><option value="">Choose</option><?php foreach ($activeAssets as $asset): ?><option value="<?= (int)$asset['asset_id'] ?>"><?= e($asset['asset_name'] . ($asset['registration'] ? ' — ' . $asset['registration'] : '')) ?></option><?php endforeach; ?></select>
    <div class="row g-2"><div class="col-5"><label class="form-label">Direction *</label><select class="form-select" name="direction" required><option value="out">Going out</option><option value="in">Coming in</option></select></div><div class="col-7"><label class="form-label">Date and time *</label><input class="form-control" type="datetime-local" name="movement_at" value="<?= e(date('Y-m-d\\TH:i')) ?>" required></div></div>
    <label class="form-label mt-2">Location *</label><input class="form-control mb-2" name="location" maxlength="150" placeholder="Destination or return location" required>
    <label class="form-label">Purpose / job</label><input class="form-control mb-2" name="purpose" maxlength="150" placeholder="Optional">
    <label class="form-label">Notes</label><input class="form-control" name="notes" maxlength="255" placeholder="Optional">
  </div><div class="card-footer bg-white"><button class="btn btn-primary w-100" <?= !$activeAssets ? 'disabled' : '' ?>>Save movement</button></div></form></div></div>

  <div class="col-lg-4"><div class="card h-100"><div class="card-header fw-semibold"><i class="bi bi-cash-coin"></i> Record fuel or other cost</div><form method="post"><div class="card-body">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_cost">
    <label class="form-label">Cost type *</label><select class="form-select mb-2" name="cost_type" id="fleet-cost-type" required><?php foreach ($costTypes as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select>
    <label class="form-label">Vehicle or equipment <span id="fleet-asset-required">*</span></label><select class="form-select mb-2" name="asset_id" id="fleet-cost-asset"><option value="0">Select vehicle</option><?php foreach ($activeAssets as $asset): ?><option value="<?= (int)$asset['asset_id'] ?>"><?= e($asset['asset_name'] . ($asset['registration'] ? ' — ' . $asset['registration'] : '')) ?></option><?php endforeach; ?></select>
    <label class="form-label">Description *</label><input class="form-control mb-2" name="description" maxlength="160" placeholder="e.g. Diesel or Caterpillar at site" required>
    <div class="row g-2"><div class="col-6"><label class="form-label">Date *</label><input class="form-control" type="date" name="cost_date" value="<?= e(date('Y-m-d')) ?>" required></div><div class="col-6" id="fleet-amount-wrap"><label class="form-label">Total cost (KES) *</label><input class="form-control" type="number" name="amount" min="0.01" step="0.01"></div></div>
    <div class="row g-2 mt-0" id="fleet-fuel-wrap"><div class="col-6"><label class="form-label">Fuel litres</label><input class="form-control" type="number" name="litres" min="0" step="0.01" placeholder="Optional"></div><div class="col-6 d-flex align-items-end pb-2"><small class="text-muted">Enter total fuel cost above.</small></div></div>
    <div class="row g-2 mt-0 d-none" id="fleet-hire-wrap"><div class="col-6"><label class="form-label">Hours *</label><input class="form-control" type="number" name="hours" id="fleet-hours" min="0.01" step="0.01"></div><div class="col-6"><label class="form-label">Rate per hour (KES) *</label><input class="form-control" type="number" name="rate_per_hour" id="fleet-rate" min="0.01" step="0.01"></div><div class="col-12"><small class="text-muted">The system calculates hours × rate as the hire total.</small></div></div>
    <label class="form-label mt-2">Notes</label><input class="form-control" name="details" maxlength="255" placeholder="Receipt, site, or other details">
  </div><div class="card-footer bg-white"><button class="btn btn-primary w-100">Save cost</button></div></form></div></div>
</div>

<?php if (has_role(['admin'])): ?><div class="card mb-4"><div class="card-header fw-semibold"><i class="bi bi-cash-stack"></i> Record fleet income</div><form method="post"><div class="card-body"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_income"><div class="row g-2"><div class="col-md-3"><label class="form-label">Income type *</label><select class="form-select" name="income_type" required><?php foreach ($incomeTypes as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label">Truck or equipment</label><select class="form-select" name="asset_id"><option value="0">General / no vehicle</option><?php foreach ($activeAssets as $asset): ?><option value="<?= (int)$asset['asset_id'] ?>"><?= e($asset['asset_name'] . ($asset['registration'] ? ' — ' . $asset['registration'] : '')) ?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label">Date *</label><input class="form-control" type="date" name="income_date" value="<?= e(date('Y-m-d')) ?>" required></div><div class="col-md-3"><label class="form-label">Amount earned (KES) *</label><input class="form-control" type="number" name="amount" min="0.01" step="0.01" required></div><div class="col-md-7"><label class="form-label">Job or description *</label><input class="form-control" name="description" maxlength="160" placeholder="e.g. Delivery to Webuye or tipper hire at site" required></div><div class="col-md-5"><label class="form-label">Notes</label><input class="form-control" name="details" maxlength="255" placeholder="Customer, invoice, site or receipt reference"></div></div></div><div class="card-footer bg-white text-end"><button class="btn btn-success"><i class="bi bi-plus-lg"></i> Save income</button></div></form></div><?php endif; ?>

<div class="card mb-4"><div class="card-header fw-semibold">Fleet and equipment — current location</div><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Name / registration</th><th>Type</th><th>Ownership</th><th>Assigned driver</th><th>Status</th><th>Current location</th></tr></thead><tbody>
<?php if (!$assets): ?><tr><td colspan="6" class="text-center text-muted py-4">No fleet vehicles or equipment have been added yet.</td></tr><?php endif; ?>
<?php foreach ($assets as $asset): $statusBadge = match ($asset['status']) { 'out' => 'warning text-dark', 'maintenance' => 'danger', 'inactive' => 'secondary', default => 'success' }; ?><tr><td class="fw-semibold"><?= e($asset['asset_name']) ?><?php if ($asset['registration']): ?><div class="small text-muted"><?= e($asset['registration']) ?></div><?php endif; ?></td><td><?= e($asset['type_label']) ?></td><td><?= e(ucfirst($asset['ownership'])) ?></td><td><?php $shownDriver = $asset['linked_driver_name'] ?: $asset['driver_name']; ?><div class="fw-semibold"><?= e($shownDriver ?: 'No driver assigned') ?></div><?php if ($asset['driver_phone']): ?><div class="small text-muted">Phone: <?= e($asset['driver_phone']) ?></div><?php endif; ?><?php if ($asset['driver_license']): ?><div class="small text-muted">Licence: <?= e($asset['driver_license']) ?></div><?php endif; ?><form method="post" class="d-flex gap-1 mt-1 no-print"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="assign_driver"><input type="hidden" name="asset_id" value="<?= (int)$asset['asset_id'] ?>"><select class="form-select form-select-sm" name="driver_id" aria-label="Assign driver"><option value="0">No driver</option><?php foreach ($activeDrivers as $driver): ?><option value="<?= (int)$driver['driver_id'] ?>" <?= (int)$asset['driver_id'] === (int)$driver['driver_id'] ? 'selected' : '' ?>><?= e($driver['full_name']) ?></option><?php endforeach; ?></select><button class="btn btn-sm btn-outline-primary">Save</button></form></td><td><span class="badge bg-<?= e($statusBadge) ?>"><?= e(ucwords(str_replace('_', ' ', $asset['status']))) ?></span></td><td><?= e($asset['current_location']) ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>

<div class="card mb-4"><div class="card-header fw-semibold">Costs for <?= e($monthDate->format('F Y')) ?></div><div class="row g-0 border-bottom">
<?php foreach ($costTypes as $key => $label): ?><div class="col-6 col-lg-3 p-3 border-end"><small class="text-muted"><?= e($label) ?></small><div class="fw-bold"><?= money($costTotals[$key] ?? 0) ?></div></div><?php endforeach; ?>
</div><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Date</th><th>Cost</th><th>Vehicle / equipment</th><th>Fuel / hire details</th><th class="text-end">Amount</th><th>Recorded by</th></tr></thead><tbody>
<?php if (!$costRows): ?><tr><td colspan="6" class="text-center text-muted py-4">No costs recorded for this month.</td></tr><?php endif; ?>
<?php foreach ($costRows as $cost): $costLabel = $costTypes[$cost['cost_type']] ?? 'Other cost'; ?><tr><td><?= e(date('d M Y', strtotime($cost['cost_date']))) ?></td><td><?= e($costLabel) ?><div class="small text-muted"><?= e($cost['description']) ?></div></td><td><?= e($cost['asset_name'] ? $cost['asset_name'] . ($cost['registration'] ? ' — ' . $cost['registration'] : '') : 'Hired equipment') ?></td><td><?php if ($cost['cost_type'] === 'caterpillar_hire'): ?><?= e(number_format((float)$cost['hours'], 2)) ?> hours × <?= money($cost['rate_per_hour']) ?><?php elseif ($cost['cost_type'] === 'fuel' && $cost['litres'] !== null): ?><?= e(number_format((float)$cost['litres'], 2)) ?> litres<?php else: ?>—<?php endif; ?><?php if ($cost['details']): ?><div class="small text-muted"><?= e($cost['details']) ?></div><?php endif; ?></td><td class="text-end fw-semibold"><?= money($cost['amount']) ?></td><td><?= e($cost['recorded_by']) ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>

<div class="card mb-4"><div class="card-header fw-semibold">Daily fuel by vehicle — <?= e($monthDate->format('F Y')) ?></div><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Date</th><th>Vehicle</th><th>Fuel entries</th><th class="text-end">Litres</th><th class="text-end">Total for the day</th></tr></thead><tbody>
<?php if (!$dailyFuelRows): ?><tr><td colspan="5" class="text-center text-muted py-4">No fuel expenses recorded for this month.</td></tr><?php endif; ?>
<?php foreach ($dailyFuelRows as $fuelRow): ?><tr><td><?= e(date('d M Y', strtotime($fuelRow['cost_date']))) ?></td><td><?= e($fuelRow['asset_name'] . ($fuelRow['registration'] ? ' — ' . $fuelRow['registration'] : '')) ?></td><td><?= (int)$fuelRow['entries'] ?></td><td class="text-end"><?= e(number_format((float)$fuelRow['litres'], 2)) ?></td><td class="text-end fw-semibold"><?= money($fuelRow['amount']) ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>

<div class="card"><div class="card-header fw-semibold">Latest vehicle movements <span class="text-muted fw-normal">(most recent 30)</span></div><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Date and time</th><th>Vehicle / equipment</th><th>Direction</th><th>Location</th><th>Purpose</th><th>Recorded by</th></tr></thead><tbody>
<?php if (!$movementRows): ?><tr><td colspan="6" class="text-center text-muted py-4">No in/out movements have been recorded.</td></tr><?php endif; ?>
<?php foreach ($movementRows as $movement): ?><tr><td><?= e(date('d M Y H:i', strtotime($movement['movement_at']))) ?></td><td><?= e($movement['asset_name'] . ($movement['registration'] ? ' — ' . $movement['registration'] : '')) ?></td><td><span class="badge bg-<?= $movement['direction'] === 'out' ? 'warning text-dark' : 'success' ?>"><?= $movement['direction'] === 'out' ? 'Going out' : 'Coming in' ?></span></td><td><?= e($movement['location']) ?></td><td><?= e($movement['purpose'] ?: '—') ?><?php if ($movement['notes']): ?><div class="small text-muted"><?= e($movement['notes']) ?></div><?php endif; ?></td><td><?= e($movement['recorded_by']) ?></td></tr><?php endforeach; ?>
</tbody></table></div></div>

<script>
(() => {
  const type = document.getElementById('fleet-cost-type');
  const hire = document.getElementById('fleet-hire-wrap');
  const fuel = document.getElementById('fleet-fuel-wrap');
  const amountWrap = document.getElementById('fleet-amount-wrap');
  const amount = document.querySelector('[name="amount"]');
  const hours = document.getElementById('fleet-hours');
  const rate = document.getElementById('fleet-rate');
  const asset = document.getElementById('fleet-cost-asset');
  const assetRequired = document.getElementById('fleet-asset-required');
  function updateCostFields() {
    const isHire = type.value === 'caterpillar_hire';
    if (type.value !== 'fuel') document.querySelector('[name="litres"]').value = '';
    hire.classList.toggle('d-none', !isHire);
    fuel.classList.toggle('d-none', type.value !== 'fuel');
    amountWrap.classList.toggle('d-none', isHire);
    amount.required = !isHire;
    hours.required = isHire;
    rate.required = isHire;
    asset.required = !isHire;
    assetRequired.textContent = isHire ? '(optional for hired equipment)' : '*';
  }
  type.addEventListener('change', updateCostFields);
  updateCostFields();
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
