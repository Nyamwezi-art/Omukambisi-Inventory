<?php
/** Monthly profit, fleet performance and recorded market-price comparison. */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_role(['admin']);
$userId = (int)current_user()['user_id'];

$monthValue = $_GET['month'] ?? date('Y-m');
$month = is_string($monthValue) ? trim($monthValue) : date('Y-m');
$monthDate = DateTimeImmutable::createFromFormat('!Y-m', $month);
if (!$monthDate || $monthDate->format('Y-m') !== $month) $monthDate = new DateTimeImmutable('first day of this month');
$month = $monthDate->format('Y-m');
$monthStart = $monthDate->format('Y-m-01');
$monthEnd = $monthDate->modify('first day of next month')->format('Y-m-01');
$previousDate = $monthDate->modify('first day of previous month');
$previousStart = $previousDate->format('Y-m-01');
$previousEnd = $monthStart;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    if (($_POST['action'] ?? '') === 'add_market_check') {
        $organization = trim((string)($_POST['organization'] ?? ''));
        $productId = (int)($_POST['product_id'] ?? 0);
        $checkedOn = trim((string)($_POST['checked_on'] ?? ''));
        $price = (float)($_POST['unit_price'] ?? 0);
        $notes = trim((string)($_POST['notes'] ?? ''));
        if ($organization === '' || strlen($organization) > 120 || $productId < 1 || !valid_iso_date($checkedOn) || $price < 0 || strlen($notes) > 255) {
            set_flash('danger', 'Enter an organisation, product, checked date and valid market price.');
        } else {
            try {
                $insert = $conn->prepare('INSERT INTO market_price_checks (organization, product_id, checked_on, unit_price, notes, recorded_by) VALUES (?, ?, ?, ?, ?, ?)');
                $insert->bind_param('sisdsi', $organization, $productId, $checkedOn, $price, $notes, $userId);
                $insert->execute();
                set_flash('success', 'Market price saved. The comparison updates immediately.');
            } catch (Throwable $e) {
                set_flash('danger', 'Could not save that market price. Check that the selected product still exists.');
            }
        }
        redirect('analysis.php?month=' . rawurlencode($month));
    }
}

function analysis_totals(mysqli $conn, string $start, string $end): array {
    // These dates come from a validated month picker. Escaping keeps this route
    // compatible with the local MariaDB driver while avoiding failed prepared calls.
    $start = $conn->real_escape_string($start);
    $end = $conn->real_escape_string($end);
    // Revenue is deliberately separate: joining sale items would repeat a multi-item invoice.
    $salesData = $conn->query("SELECT COALESCE(SUM(total_amount),0) AS revenue FROM sales WHERE status='completed' AND sale_date>='$start' AND sale_date<'$end'")->fetch_assoc();
    $goodsData = $conn->query("SELECT COALESCE(SUM(si.quantity * p.cost_price),0) AS goods_cost FROM sale_items si JOIN sales s ON s.sale_id=si.sale_id JOIN products p ON p.product_id=si.product_id WHERE s.status='completed' AND s.sale_date>='$start' AND s.sale_date<'$end'")->fetch_assoc();
    $incomeData = $conn->query("SELECT COALESCE(SUM(amount),0) AS total FROM fleet_income WHERE income_date>='$start' AND income_date<'$end'")->fetch_assoc();
    $costData = $conn->query("SELECT COALESCE(SUM(amount),0) AS total FROM fleet_costs WHERE cost_date>='$start' AND cost_date<'$end'")->fetch_assoc();
    $revenue = (float)$salesData['revenue'];
    $goodsCost = (float)$goodsData['goods_cost'];
    $fleetIncome = (float)$incomeData['total'];
    $fleetCosts = (float)$costData['total'];
    return ['revenue' => $revenue, 'goods_cost' => $goodsCost, 'gross' => $revenue - $goodsCost, 'fleet_income' => $fleetIncome, 'fleet_costs' => $fleetCosts, 'fleet_net' => $fleetIncome - $fleetCosts, 'net' => $revenue - $goodsCost + $fleetIncome - $fleetCosts];
}

$current = analysis_totals($conn, $monthStart, $monthEnd);
$previous = analysis_totals($conn, $previousStart, $previousEnd);
$assets = $conn->prepare('SELECT a.asset_id, a.asset_name, a.registration, a.asset_type, a.status,
  COALESCE((SELECT SUM(i.amount) FROM fleet_income i WHERE i.asset_id=a.asset_id AND i.income_date>=? AND i.income_date<?),0) AS income,
  COALESCE((SELECT SUM(c.amount) FROM fleet_costs c WHERE c.asset_id=a.asset_id AND c.cost_date>=? AND c.cost_date<?),0) AS costs
  FROM fleet_assets a WHERE a.status <> \'inactive\' ORDER BY a.asset_name');
$assets->bind_param('ssss', $monthStart, $monthEnd, $monthStart, $monthEnd); $assets->execute();
$assetRows = $assets->get_result()->fetch_all(MYSQLI_ASSOC);
$products = $conn->query("SELECT product_id, product_name, unit_price, unit_of_measure FROM products WHERE status='active' ORDER BY product_name")->fetch_all(MYSQLI_ASSOC);
$marketRows = $conn->query('SELECT m.*, p.product_name, p.unit_price AS our_price, p.unit_of_measure, u.full_name AS recorded_by FROM market_price_checks m JOIN products p ON p.product_id=m.product_id JOIN users u ON u.user_id=m.recorded_by ORDER BY m.checked_on DESC, m.check_id DESC LIMIT 30')->fetch_all(MYSQLI_ASSOC);
$chartMax = max(1, $current['revenue'], $current['gross'], abs($current['fleet_net']), $previous['revenue'], $previous['gross'], abs($previous['fleet_net']));
$page_title = 'Profit & Analysis';
include __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-4"><div><p class="dash-kicker mb-1">DECISION VIEW</p><h3 class="mb-1"><i class="bi bi-graph-up-arrow"></i> Profit &amp; Analysis</h3><p class="text-muted mb-0">Sales margin, truck income, service/fuel costs and recorded market prices.</p></div><form method="get" class="d-flex gap-2"><input class="form-control" type="month" name="month" value="<?= e($month) ?>"><button class="btn btn-outline-primary">Show month</button></form></div>

<div class="row g-3 mb-4">
  <div class="col-md-6 col-xl-3"><div class="card h-100"><div class="card-body"><small class="text-muted">Sales revenue</small><div class="fs-4 fw-bold"><?= money($current['revenue']) ?></div><small class="<?= $current['revenue'] >= $previous['revenue'] ? 'text-success' : 'text-danger' ?>">vs last month <?= money($current['revenue'] - $previous['revenue']) ?></small></div></div></div>
  <div class="col-md-6 col-xl-3"><div class="card h-100"><div class="card-body"><small class="text-muted">Estimated sales margin</small><div class="fs-4 fw-bold text-primary"><?= money($current['gross']) ?></div><small class="text-muted">Revenue less current product cost</small></div></div></div>
  <div class="col-md-6 col-xl-3"><div class="card h-100"><div class="card-body"><small class="text-muted">Fleet income / costs</small><div class="fs-5 fw-bold text-success"><?= money($current['fleet_income']) ?></div><small class="text-danger">Costs <?= money($current['fleet_costs']) ?> · service and fuel included</small></div></div></div>
  <div class="col-md-6 col-xl-3"><div class="card h-100"><div class="card-body"><small class="text-muted">Operating indicator</small><div class="fs-4 fw-bold <?= $current['net'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($current['net']) ?></div><small class="text-muted">Sales margin + fleet net</small></div></div></div>
</div>

<div class="row g-3 mb-4"><div class="col-lg-7"><div class="card h-100"><div class="card-header fw-semibold">Monthly comparison: <?= e($monthDate->format('F Y')) ?></div><div class="card-body"><p class="small text-muted">Current month is solid; last month is outlined. Service, fuel and other fleet costs reduce fleet net automatically.</p><?php foreach ([['Sales revenue','revenue','bg-primary'], ['Sales margin','gross','bg-info'], ['Fleet net','fleet_net',$current['fleet_net'] >= 0 ? 'bg-success' : 'bg-danger']] as [$label,$key,$class]): $currentWidth = min(100, abs($current[$key]) / $chartMax * 100); $previousWidth = min(100, abs($previous[$key]) / $chartMax * 100); ?><div class="analysis-chart-row"><div class="d-flex justify-content-between small"><strong><?= e($label) ?></strong><span><?= money($current[$key]) ?> <span class="text-muted">/ <?= money($previous[$key]) ?></span></span></div><div class="analysis-bar-track"><span class="analysis-bar <?= e($class) ?>" style="width:<?= e(number_format($currentWidth, 2, '.', '')) ?>%"></span><span class="analysis-bar analysis-bar-previous" style="width:<?= e(number_format($previousWidth, 2, '.', '')) ?>%"></span></div></div><?php endforeach; ?></div></div></div>
<div class="col-lg-5"><div class="card h-100"><div class="card-header fw-semibold">What the figures mean</div><div class="card-body small"><p><strong>Fleet net:</strong> fleet income minus fuel, maintenance, hire and other fleet costs.</p><p><strong>Service is negative:</strong> when you record maintenance in Fleet &amp; Costs, it reduces the vehicle and monthly profit automatically.</p><p class="mb-0"><strong>Sales margin is estimated:</strong> it uses the current stored cost price of sold products. It is useful for management, not a final audited account.</p></div></div></div></div>

<div class="card mb-4"><div class="card-header fw-semibold"><i class="bi bi-truck"></i> Vehicle contribution — <?= e($monthDate->format('F Y')) ?></div><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Vehicle / equipment</th><th>Status</th><th class="text-end">Income</th><th class="text-end">Fuel, service &amp; costs</th><th class="text-end">Net contribution</th></tr></thead><tbody><?php if (!$assetRows): ?><tr><td colspan="5" class="text-center text-muted py-4">Add company trucks or equipment in Fleet &amp; Costs to see their contribution.</td></tr><?php endif; ?><?php foreach ($assetRows as $asset): $net = (float)$asset['income'] - (float)$asset['costs']; ?><tr><td><strong><?= e($asset['asset_name']) ?></strong><div class="small text-muted"><?= e(($asset['registration'] ? $asset['registration'] . ' · ' : '') . ucwords($asset['asset_type'])) ?></div></td><td><span class="badge bg-<?= $asset['status'] === 'maintenance' ? 'danger' : ($asset['status'] === 'out' ? 'warning text-dark' : 'success') ?>"><?= e(ucwords(str_replace('_',' ',$asset['status']))) ?></span></td><td class="text-end text-success"><?= money($asset['income']) ?></td><td class="text-end text-danger"><?= money($asset['costs']) ?></td><td class="text-end fw-bold <?= $net >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($net) ?></td></tr><?php endforeach; ?></tbody></table></div></div>

<div class="row g-3"><div class="col-lg-4"><div class="card h-100"><div class="card-header fw-semibold"><i class="bi bi-shop"></i> Add market price</div><form method="post"><div class="card-body"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_market_check"><label class="form-label">Organisation / competitor *</label><input class="form-control mb-2" name="organization" maxlength="120" placeholder="e.g. competitor or supplier" required><label class="form-label">Your product *</label><select class="form-select mb-2" name="product_id" required><option value="">Choose product</option><?php foreach ($products as $product): ?><option value="<?= (int)$product['product_id'] ?>"><?= e($product['product_name']) ?></option><?php endforeach; ?></select><div class="row g-2"><div class="col-6"><label class="form-label">Checked on *</label><input class="form-control" type="date" name="checked_on" value="<?= e(date('Y-m-d')) ?>" required></div><div class="col-6"><label class="form-label">Their price *</label><input class="form-control" type="number" name="unit_price" min="0" step="0.01" required></div></div><label class="form-label mt-2">Source / notes</label><input class="form-control" name="notes" maxlength="255" placeholder="Quote, website, call, location"></div><div class="card-footer bg-white"><button class="btn btn-primary w-100">Save comparison</button></div></form></div></div>
<div class="col-lg-8"><div class="card h-100"><div class="card-header fw-semibold">Market price comparison</div><div class="card-body py-2"><p class="small text-muted mb-2">Record a competitor price from a quote, call or approved source. Live online prices need a trusted data source/API; this avoids unreliable guessing.</p></div><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead class="table-light"><tr><th>Checked</th><th>Organisation / product</th><th class="text-end">Our price</th><th class="text-end">Market price</th><th class="text-end">Difference</th></tr></thead><tbody><?php if (!$marketRows): ?><tr><td colspan="5" class="text-center text-muted py-4">No market prices recorded yet.</td></tr><?php endif; ?><?php foreach ($marketRows as $row): $difference = (float)$row['unit_price'] - (float)$row['our_price']; ?><tr><td><?= e(date('d M Y', strtotime($row['checked_on']))) ?></td><td><strong><?= e($row['organization']) ?></strong><div class="small text-muted"><?= e($row['product_name']) ?><?= $row['notes'] ? ' · ' . e($row['notes']) : '' ?></div></td><td class="text-end"><?= money($row['our_price']) ?></td><td class="text-end"><?= money($row['unit_price']) ?></td><td class="text-end <?= $difference >= 0 ? 'text-success' : 'text-danger' ?>"><?= $difference >= 0 ? '+' : '' ?><?= money($difference) ?></td></tr><?php endforeach; ?></tbody></table></div></div></div></div>
<?php include __DIR__ . '/includes/footer.php'; ?>
