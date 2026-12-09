<?php
/** Public customer order and inquiry form. It never changes stock. */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $name = trim($_POST['customer_name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $location = trim($_POST['delivery_location'] ?? '');
    $message = trim($_POST['message'] ?? '');
    $productIds = $_POST['product_id'] ?? [];
    $quantities = $_POST['quantity'] ?? [];
    $lines = [];
    foreach ($productIds as $i => $id) {
        $id = (int)$id;
        $quantity = (float)($quantities[$i] ?? 0);
        if ($id > 0 && $quantity > 0) $lines[$id] = ($lines[$id] ?? 0) + $quantity;
    }
    if ($name === '' || strlen($name) > 120 || strlen($phone) < 7 || strlen($phone) > 30
        || strlen($email) > 120 || strlen($location) > 200 || strlen($message) > 500 || !$lines) {
        set_flash('danger', 'Enter your name, a valid phone number, and at least one item with a quantity.');
    } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        set_flash('danger', 'Enter a valid email address or leave it blank.');
    } else {
        $conn->begin_transaction();
        try {
            $verified = [];
            foreach ($lines as $productId => $quantity) {
                $product = $conn->prepare("SELECT product_id, unit_price FROM products WHERE product_id=? AND status='active'");
                $product->bind_param('i', $productId);
                $product->execute();
                $row = $product->get_result()->fetch_assoc();
                if (!$row) throw new Exception('One of the selected products is unavailable. Please choose another item.');
                $verified[] = ['id' => $productId, 'quantity' => $quantity, 'price' => (float)$row['unit_price']];
            }
            $head = $conn->prepare('INSERT INTO customer_inquiries (customer_name, phone, email, delivery_location, message) VALUES (?,?,?,?,?)');
            $head->bind_param('sssss', $name, $phone, $email, $location, $message);
            $head->execute();
            $inquiryId = $conn->insert_id;
            $item = $conn->prepare('INSERT INTO customer_inquiry_items (inquiry_id, product_id, quantity, unit_price) VALUES (?,?,?,?)');
            foreach ($verified as $line) {
                $item->bind_param('iidd', $inquiryId, $line['id'], $line['quantity'], $line['price']);
                $item->execute();
            }
            $conn->commit();
            set_flash('success', "Thank you. Your request #$inquiryId has been received. Our team will contact you shortly.");
            redirect('order.php');
        } catch (Throwable $e) {
            $conn->rollback();
            set_flash('danger', 'We could not submit your request. Please try again.');
        }
    }
}

$products = $conn->query("SELECT product_id, product_name, sku, unit_of_measure, unit_price, quantity_in_stock FROM products WHERE status='active' AND quantity_in_stock > 0 ORDER BY product_name");
$page_title = 'Order or Inquiry';
include __DIR__ . '/includes/header.php';
?>
<div class="row justify-content-center"><div class="col-lg-9">
  <div class="d-flex justify-content-between align-items-center mb-3"><div><h3 class="mb-1"><i class="bi bi-chat-square-text"></i> Order or Inquiry</h3><p class="text-muted mb-0">Send us the items you need. We will confirm availability, price and delivery.</p></div><?php if (current_user()): ?><a href="index.php" class="btn btn-outline-secondary">Dashboard</a><?php else: ?><a href="login.php" class="btn btn-outline-secondary">Staff sign in</a><?php endif; ?></div>
  <form method="post" class="card"><div class="card-body p-4">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <h5>Your details</h5><div class="row g-3 mb-4">
      <div class="col-md-6"><label class="form-label">Full name *</label><input class="form-control" name="customer_name" maxlength="120" required></div>
      <div class="col-md-6"><label class="form-label">Phone number *</label><input class="form-control" name="phone" maxlength="30" required></div>
      <div class="col-md-6"><label class="form-label">Email</label><input type="email" class="form-control" name="email" maxlength="120"></div>
      <div class="col-md-6"><label class="form-label">Delivery location</label><input class="form-control" name="delivery_location" maxlength="200" placeholder="Town, estate or site"></div>
    </div>
    <div class="d-flex justify-content-between align-items-center"><h5 class="mb-2">Items needed</h5><button type="button" class="btn btn-sm btn-outline-primary" onclick="addItem()"><i class="bi bi-plus-lg"></i> Add item</button></div>
    <div class="table-responsive"><table class="table align-middle"><thead class="table-light"><tr><th>Product</th><th class="text-end">Price (incl. VAT)</th><th>Quantity</th><th></th></tr></thead><tbody id="itemRows"></tbody></table></div>
    <div class="mb-3"><label class="form-label">Extra message</label><textarea class="form-control" name="message" maxlength="500" rows="3" placeholder="For example: preferred delivery date or another item you need"></textarea></div>
    <button class="btn btn-primary"><i class="bi bi-send"></i> Send request</button>
  </div></form>
</div></div>
<template id="itemTemplate"><tr><td><select class="form-select product" name="product_id[]" required><option value="">Choose a product</option><?php $products->data_seek(0); while ($product = $products->fetch_assoc()): ?><option value="<?= (int)$product['product_id'] ?>" data-price="<?= e($product['unit_price'] + 0) ?>"><?= e($product['product_name']) ?> — <?= e($product['unit_of_measure']) ?> (<?= money($product['unit_price']) ?>)</option><?php endwhile; ?></select></td><td class="text-end price">—</td><td><input class="form-control" type="number" name="quantity[]" min="0.01" step="0.01" required></td><td><button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('tr').remove()"><i class="bi bi-x"></i></button></td></tr></template>
<script>
const rows = document.getElementById('itemRows'), template = document.getElementById('itemTemplate');
function addItem() { rows.appendChild(template.content.cloneNode(true)); }
rows.addEventListener('change', event => { if (event.target.matches('.product')) { const price = event.target.selectedOptions[0]?.dataset.price; event.target.closest('tr').querySelector('.price').textContent = price ? 'KES ' + Number(price).toLocaleString(undefined, {minimumFractionDigits:2}) : '—'; }});
addItem();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
