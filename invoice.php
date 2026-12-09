<?php
/** Public, read-only invoice page opened by a secure token. */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';

$token = trim((string)($_GET['token'] ?? ''));
if (!preg_match('/^[a-f0-9]{40}$/', $token)) { http_response_code(404); exit('Invoice not found.'); }

mysqli_report(MYSQLI_REPORT_OFF);
$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
if ($conn->connect_errno) { http_response_code(503); exit('Invoice service is temporarily unavailable.'); }
$conn->set_charset('utf8mb4');
$saleQuery = $conn->prepare("SELECT s.*, IFNULL(c.name,'Walk-in Customer') customer, c.address, c.phone FROM sales s LEFT JOIN customers c ON c.customer_id=s.customer_id WHERE s.share_token=? AND s.status='completed'");
$saleQuery->bind_param('s', $token);
$saleQuery->execute();
$sale = $saleQuery->get_result()->fetch_assoc();
if (!$sale) { http_response_code(404); exit('Invoice not found or no longer available.'); }
$itemsQuery = $conn->prepare("SELECT si.*, p.product_name, p.unit_of_measure FROM sale_items si JOIN products p ON p.product_id=si.product_id WHERE si.sale_id=?");
$itemsQuery->bind_param('i', $sale['sale_id']); $itemsQuery->execute(); $items = $itemsQuery->get_result();
$paidQuery = $conn->prepare('SELECT IFNULL(SUM(amount),0) paid FROM payments WHERE sale_id=?');
$paidQuery->bind_param('i', $sale['sale_id']); $paidQuery->execute(); $paid = (float)$paidQuery->get_result()->fetch_assoc()['paid'];
$balance = max(0, (float)$sale['total_amount'] - $paid);
$vatIncluded = (int)$sale['vat_inclusive'] === 1;
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Invoice <?= e($sale['invoice_no']) ?> | Omukambisi Logistics</title><link rel="stylesheet" href="assets/css/bootstrap.min.css"><link rel="stylesheet" href="assets/css/bootstrap-icons.min.css"><link rel="stylesheet" href="assets/css/style.css"></head><body class="public-invoice-page"><main class="container py-4 py-md-5"><div class="public-invoice-card mx-auto"><div class="d-flex justify-content-between align-items-start gap-3 mb-4"><div class="receipt-brand"><img src="assets/img/omukambisi-logo.svg" class="receipt-logo" alt="Omukambisi Logistics logo"><div><h3 class="mb-0">OMUKAMBISI LOGISTICS</h3><div class="receipt-tagline">Invoice statement</div></div></div><button onclick="window.print()" class="btn btn-outline-secondary no-print"><i class="bi bi-printer"></i> Print</button></div><div class="row border-top border-bottom py-3 mb-4"><div class="col-sm-6"><small class="text-muted d-block">BILLED TO</small><strong><?= e($sale['customer']) ?></strong><div class="small text-muted"><?= e($sale['address'] ?: '') ?></div></div><div class="col-sm-6 text-sm-end mt-3 mt-sm-0"><small class="text-muted d-block">INVOICE</small><strong><?= e($sale['invoice_no']) ?></strong><div class="small text-muted">Issued <?= e(date('d M Y', strtotime($sale['sale_date']))) ?></div></div></div><table class="table"><thead class="table-light"><tr><th>Item</th><th class="text-end">Qty</th><th class="text-end">Unit price</th><th class="text-end">Amount</th></tr></thead><tbody><?php while ($item=$items->fetch_assoc()): ?><tr><td><?= e($item['product_name']) ?></td><td class="text-end"><?= e($item['quantity']+0) ?> <?= e($item['unit_of_measure']) ?></td><td class="text-end"><?= money($item['unit_price']) ?></td><td class="text-end"><?= money($item['subtotal']) ?></td></tr><?php endwhile; ?></tbody></table><div class="invoice-totals ms-auto"><div><span>Invoice total</span><strong><?= money($sale['total_amount']) ?></strong></div><div><span>Amount paid</span><strong><?= money($paid) ?></strong></div><div class="invoice-balance"><span>Balance due</span><strong><?= money($balance) ?></strong></div><small><?= $vatIncluded ? 'Product prices include VAT.' : 'VAT is shown on the invoice total.' ?></small></div><p class="small text-muted text-center mt-5 mb-0">This is a read-only invoice statement from Omukambisi Logistics. Please contact us using the details on your receipt if you need assistance.</p></div></main></body></html>
