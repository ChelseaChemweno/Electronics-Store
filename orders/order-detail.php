<?php

error_reporting(E_ALL);
ini_set('display_errors', 1);

session_start();

require_once __DIR__ . '/../config/db.php';

// ======================================
// BASE URL  (e.g. /ElectronicShop)
// ======================================

if (!defined('BASE_URL')) {
    define('BASE_URL', rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/\\'));
}

define('SHOP_URL',      BASE_URL . '/shop/products.php');
define('CART_URL',      BASE_URL . '/cart/cart.php');
define('MY_ORDERS_URL', BASE_URL . '/orders/my-orders.php');
define('LOGIN_URL',     BASE_URL . '/account/login.php');
define('LOGOUT_URL',    BASE_URL . '/account/logout.php');

// ======================================
// HELPERS
// ======================================

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// ======================================
// MUST BE LOGGED IN
// ======================================

if (!isset($_SESSION['user_id'])) {
    header('Location: ' . LOGIN_URL);
    exit;
}

$userId   = (int)$_SESSION['user_id'];
$userName = $_SESSION['full_name'] ?? 'Account';

$cartCount = 0;
if (!empty($_SESSION['cart']) && is_array($_SESSION['cart'])) {
    $cartCount = (int)array_sum($_SESSION['cart']);
}

// ======================================
// LOAD THE ORDER
// A shopper can only open their OWN orders (user_id must match),
// so changing the number in the address bar shows nothing.
// ======================================

$orderId = (int)($_GET['id'] ?? 0);

// place-order.php adds &placed=1 right after checkout, which shows the "thank you" banner.
// Opening the order later from My Orders shows a plain order page instead.
$justPlaced = !empty($_GET['placed']);

$order   = null;
$items   = [];

if ($orderId > 0) {

    $stmt = $conn->prepare("SELECT * FROM orders WHERE id = ? AND user_id = ? LIMIT 1");
    $stmt->bind_param('ii', $orderId, $userId);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();

    if ($order) {
        $stmt = $conn->prepare(
            "SELECT order_items.product_id, order_items.product_name, order_items.unit_price,
                    order_items.quantity, order_items.line_total, products.image
             FROM order_items
             LEFT JOIN products ON products.id = order_items.product_id
             WHERE order_items.order_id = ?
             ORDER BY order_items.id ASC"
        );
        $stmt->bind_param('i', $orderId);
        $stmt->execute();
        $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}

// ======================================
// PAGE VALUES
// ======================================

$payStatus   = $order['payment_status'] ?? 'unpaid';
$orderStatus = $order['status'] ?? 'pending';

if ($payStatus === 'paid') {
    $payLabel = 'Paid';
    $payClass = 'badge-green';
    $heading  = 'Thank you, your order is confirmed!';
    $subtext  = 'We have received your payment and are getting your order ready.';
} elseif ($payStatus === 'failed') {
    $payLabel = 'Payment failed';
    $payClass = 'badge-red';
    $heading  = 'Your order was placed, but payment failed';
    $subtext  = 'Your order is saved. The M-Pesa payment did not go through.';
} else {
    $payLabel = 'Awaiting payment';
    $payClass = 'badge-amber';
    $heading  = 'Your order has been placed';
    $subtext  = 'Payment is still pending. An M-Pesa prompt will be sent to your phone to complete it.';
}

$statusLabel = ucfirst((string)$orderStatus);

$subtotal    = (float)($order['subtotal'] ?? 0);
$deliveryFee = (float)($order['delivery_fee'] ?? 0);
$total       = (float)($order['total'] ?? 0);

// Orders saved before the subtotal column existed show 0: fall back to the total
if ($order && $subtotal <= 0) {
    $subtotal = $total - $deliveryFee;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Order Details | TechWorld</title>

<link rel="stylesheet"
href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>
:root {
    --gold: #b49a6a;
    --gold-dark: #92784e;
    --dark: #282722;
    --background: #f6f4f0;
    --white: #ffffff;
    --muted: #89867f;
    --border: #eeece6;
    --green-btn: #2e9e5b;
    --green-btn-dark: #247d48;
    --red: #b65c4c;
}

* { margin: 0; padding: 0; box-sizing: border-box; }

body {
    font-family: 'Segoe UI', Arial, sans-serif;
    background: var(--background);
    color: var(--dark);
    min-height: 100vh;
    display: flex;
    flex-direction: column;
}

a { text-decoration: none; color: inherit; }

/* HEADER */
.site-header { background: var(--dark); position: sticky; top: 0; z-index: 20; }
.header-inner {
    max-width: 1240px; margin: 0 auto; padding: 16px 28px;
    display: flex; align-items: center; justify-content: space-between; gap: 24px;
}
.logo { color: white; font-size: 22px; font-weight: 750; letter-spacing: -.7px; }
.logo span { color: var(--gold); }

.main-nav { display: flex; gap: 6px; flex-wrap: wrap; }
.main-nav a { color: #c4c2b9; font-size: 13px; padding: 10px 14px; border-radius: 8px; transition: .2s; }
.main-nav a:hover { background: rgba(180,154,106,.17); color: #d9bd8b; }

.header-actions { display: flex; align-items: center; gap: 8px; }
.header-actions a {
    color: #c4c2b9; font-size: 13px; padding: 10px 14px; border-radius: 8px;
    transition: .2s; display: flex; align-items: center; gap: 8px;
}
.header-actions a:hover { background: rgba(180,154,106,.17); color: #d9bd8b; }

.cart-count {
    background: var(--gold); color: var(--dark); font-size: 10px; font-weight: 700;
    min-width: 18px; height: 18px; border-radius: 9px;
    display: grid; place-items: center; padding: 0 5px;
}

/* PAGE */
.container { max-width: 1000px; margin: 0 auto; padding: 36px 28px 60px; width: 100%; flex: 1; }

.breadcrumb { font-size: 12px; color: var(--muted); margin-bottom: 18px; }
.breadcrumb a:hover { color: var(--gold-dark); }

/* BUTTONS */
.btn {
    padding: 11px 18px; border-radius: 8px; font-size: 12px; font-weight: 600;
    border: none; cursor: pointer; transition: .2s; font-family: inherit;
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
}
.btn-primary { background: var(--dark); color: white; }
.btn-primary:hover { background: var(--gold-dark); }
.btn-secondary { background: #f3efe7; color: #806e5e; }
.btn-secondary:hover { background: #ebe5d8; }

/* PLAIN PAGE HEADING (when opened from My Orders) */
.page-head { margin-bottom: 24px; }
.page-head h1 { font-size: 30px; letter-spacing: -.8px; margin-bottom: 10px; }
.page-head .meta { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; font-size: 13px; color: var(--muted); }

/* HERO */
.hero {
    background: white; border: 1px solid var(--border); border-radius: 12px;
    padding: 36px 28px; text-align: center; margin-bottom: 24px;
}
.hero .icon {
    width: 64px; height: 64px; border-radius: 50%; margin: 0 auto 18px;
    display: grid; place-items: center; font-size: 28px;
}
.icon-green { background: #e8f5ee; color: var(--green-btn); }
.icon-amber { background: #f9f1df; color: #a17a31; }
.icon-red   { background: #faeae7; color: var(--red); }

.hero h1 { font-size: 26px; letter-spacing: -.6px; margin-bottom: 10px; }
.hero p { color: var(--muted); font-size: 14px; max-width: 520px; margin: 0 auto 18px; line-height: 1.6; }
.order-number {
    display: inline-block; background: #f8f6f2; border: 1px solid var(--border);
    border-radius: 8px; padding: 8px 16px; font-size: 13px;
}
.order-number strong { font-size: 15px; }

/* BADGES */
.badge {
    display: inline-block; padding: 5px 12px; border-radius: 20px;
    font-size: 11px; font-weight: 700; letter-spacing: .3px;
}
.badge-green { background: #e8f5ee; color: #247d48; }
.badge-amber { background: #f9f1df; color: #a17a31; }
.badge-red   { background: #faeae7; color: var(--red); }
.badge-grey  { background: #f3efe7; color: #806e5e; }

/* LAYOUT */
.grid { display: grid; grid-template-columns: 1fr 340px; gap: 24px; align-items: start; }

.box {
    background: white; border: 1px solid var(--border); border-radius: 12px;
    padding: 24px; margin-bottom: 20px;
}
.box:last-child { margin-bottom: 0; }

.box-title {
    font-size: 11px; text-transform: uppercase; letter-spacing: 1.4px;
    color: var(--muted); margin-bottom: 18px;
}

/* ITEMS */
.item {
    display: grid; grid-template-columns: 56px 1fr auto; gap: 14px; align-items: center;
    padding: 12px 0; border-bottom: 1px solid var(--border);
}
.item:first-of-type { padding-top: 0; }
.item:last-of-type { border-bottom: none; padding-bottom: 0; }
.item-thumb { width: 56px; height: 56px; border-radius: 8px; overflow: hidden; background: #f3efe7; }
.item-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
.item-thumb .no-image { width: 100%; height: 100%; display: grid; place-items: center; color: #d6c6a5; }
.item-name { font-size: 14px; font-weight: 600; margin-bottom: 4px; line-height: 1.35; }
.item-meta { font-size: 12px; color: var(--muted); }
.item-line { font-size: 14px; font-weight: 700; white-space: nowrap; }

/* DETAILS */
.detail { display: flex; justify-content: space-between; gap: 14px; font-size: 13px; margin-bottom: 12px; }
.detail:last-child { margin-bottom: 0; }
.detail span:first-child { color: var(--muted); flex-shrink: 0; }
.detail span:last-child { text-align: right; word-break: break-word; }

.address-block { font-size: 13px; line-height: 1.7; }
.address-block strong { display: block; margin-bottom: 2px; }
.address-block .note { margin-top: 10px; color: var(--muted); font-size: 12px; }

/* TOTALS */
.totals { margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--border); }
.totals .row { display: flex; justify-content: space-between; font-size: 14px; margin-bottom: 10px; }
.totals .row span:first-child { color: var(--muted); }
.totals .grand {
    display: flex; justify-content: space-between; align-items: baseline;
    margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--border); font-weight: 700;
}
.totals .grand .amount { font-size: 22px; }
.free { color: var(--green-btn); font-weight: 600; }

.actions { display: flex; gap: 10px; flex-wrap: wrap; justify-content: center; margin-top: 8px; }

/* NOT FOUND */
.empty {
    background: white; border: 1px solid var(--border); border-radius: 12px;
    padding: 70px 20px; text-align: center; color: var(--muted);
}
.empty i { font-size: 40px; color: #d6c6a5; display: block; margin-bottom: 16px; }
.empty h3 { color: var(--dark); margin-bottom: 8px; font-size: 17px; }
.empty .btn { margin-top: 20px; }

/* FOOTER */
.site-footer { background: var(--dark); color: #85847c; text-align: center; font-size: 12px; padding: 26px; }

/* RESPONSIVE */
@media (max-width: 900px) {
    .main-nav { display: none; }
    .grid { grid-template-columns: 1fr; }
}

@media (max-width: 600px) {
    .header-inner { padding: 14px 18px; }
    .container { padding: 26px 18px 50px; }
    .header-actions .label { display: none; }
    .hero { padding: 28px 18px; }
    .hero h1 { font-size: 22px; }
}
</style>
</head>

<body>

<!-- HEADER -->
<header class="site-header">
    <div class="header-inner">

        <a href="<?= e(BASE_URL) ?>/index.php" class="logo">Tech<span>World.</span></a>

        <nav class="main-nav">
            <a href="<?= e(BASE_URL) ?>/index.php">Home</a>
            <a href="<?= e(SHOP_URL) ?>">Shop</a>
            <a href="<?= e(SHOP_URL) ?>?sort=newest">New Arrivals</a>
            <a href="<?= e(SHOP_URL) ?>?deals=1">Deals</a>
            <a href="#">About</a>
            <a href="#">Contact</a>
        </nav>

        <div class="header-actions">

            <a href="<?= e(MY_ORDERS_URL) ?>">
                <i class="fa-solid fa-box"></i>
                <span class="label">My Orders</span>
            </a>

            <a href="<?= e(LOGOUT_URL) ?>" title="Log out">
                <i class="fa-solid fa-user"></i>
                <span class="label"><?= e($userName) ?></span>
            </a>

            <a href="<?= e(CART_URL) ?>">
                <i class="fa-solid fa-cart-shopping"></i>
                <span class="label">Cart</span>
                <span class="cart-count"><?= (int)$cartCount ?></span>
            </a>

        </div>
    </div>
</header>


<!-- CONTENT -->
<main class="container">

<?php if (!$order): ?>

    <div class="empty">
        <i class="fa-solid fa-box-open"></i>
        <h3>Order not found</h3>
        <p>We could not find that order on your account.</p>
        <a href="<?= e(SHOP_URL) ?>" class="btn btn-primary">Continue shopping</a>
    </div>

<?php else: ?>

    <div class="breadcrumb">
        <a href="<?= e(BASE_URL) ?>/index.php">Home</a> /
        <a href="<?= e(MY_ORDERS_URL) ?>">My orders</a> / Order #<?= (int)$order['id'] ?>
    </div>

    <?php if ($justPlaced): ?>

    <!-- HERO (only right after checkout) -->
    <section class="hero">

        <?php if ($payStatus === 'paid'): ?>
            <div class="icon icon-green"><i class="fa-solid fa-check"></i></div>
        <?php elseif ($payStatus === 'failed'): ?>
            <div class="icon icon-red"><i class="fa-solid fa-xmark"></i></div>
        <?php else: ?>
            <div class="icon icon-amber"><i class="fa-regular fa-clock"></i></div>
        <?php endif; ?>

        <h1><?= e($heading) ?></h1>
        <p><?= e($subtext) ?></p>

        <span class="order-number">
            Order number <strong>#<?= (int)$order['id'] ?></strong>
        </span>

    </section>

    <?php else: ?>

    <!-- PLAIN HEADING (opened from My Orders) -->
    <div class="page-head">
        <h1>Order #<?= (int)$order['id'] ?></h1>
        <div class="meta">
            <span>Placed <?= e(date('d M Y, g:i A', strtotime((string)$order['created_at']))) ?></span>
            <span class="badge <?= e($payClass) ?>"><?= e($payLabel) ?></span>
        </div>
    </div>

    <?php endif; ?>


    <div class="grid">

        <!-- LEFT: ITEMS + TOTALS -->
        <div>
            <section class="box">

                <div class="box-title">Items in this order</div>

                <?php foreach ($items as $item): ?>
                    <div class="item">

                        <div class="item-thumb">
                            <?php if (!empty($item['image'])): ?>
                                <img src="<?= e(BASE_URL) ?>/<?= e($item['image']) ?>"
                                     alt="<?= e($item['product_name']) ?>" loading="lazy">
                            <?php else: ?>
                                <div class="no-image"><i class="fa-regular fa-image"></i></div>
                            <?php endif; ?>
                        </div>

                        <div>
                            <div class="item-name"><?= e($item['product_name']) ?></div>
                            <div class="item-meta">
                                <?= (int)$item['quantity'] ?> &times; KSh <?= number_format((float)$item['unit_price'], 2) ?>
                            </div>
                        </div>

                        <div class="item-line">KSh <?= number_format((float)$item['line_total'], 2) ?></div>

                    </div>
                <?php endforeach; ?>

                <div class="totals">
                    <div class="row">
                        <span>Subtotal</span>
                        <span>KSh <?= number_format($subtotal, 2) ?></span>
                    </div>

                    <div class="row">
                        <span>Delivery</span>
                        <?php if ($deliveryFee > 0): ?>
                            <span>KSh <?= number_format($deliveryFee, 2) ?></span>
                        <?php else: ?>
                            <span class="free">Free</span>
                        <?php endif; ?>
                    </div>

                    <div class="grand">
                        <span>Total</span>
                        <span class="amount">KSh <?= number_format($total, 2) ?></span>
                    </div>
                </div>

            </section>
        </div>


        <!-- RIGHT: DETAILS -->
        <aside>

            <section class="box">
                <div class="box-title">Order details</div>

                <div class="detail">
                    <span>Placed on</span>
                    <span><?= e(date('d M Y, g:i A', strtotime((string)$order['created_at']))) ?></span>
                </div>

                <div class="detail">
                    <span>Order status</span>
                    <span><span class="badge badge-grey"><?= e($statusLabel) ?></span></span>
                </div>

                <div class="detail">
                    <span>Payment</span>
                    <span><span class="badge <?= e($payClass) ?>"><?= e($payLabel) ?></span></span>
                </div>

                <div class="detail">
                    <span>Method</span>
                    <span>M-Pesa</span>
                </div>

                <?php if (!empty($order['mpesa_receipt'])): ?>
                    <div class="detail">
                        <span>M-Pesa receipt</span>
                        <span><strong><?= e($order['mpesa_receipt']) ?></strong></span>
                    </div>
                <?php endif; ?>
            </section>

            <section class="box">
                <div class="box-title">Delivery to</div>

                <div class="address-block">
                    <strong><?= e($order['full_name'] ?: $userName) ?></strong>
                    <?= e($order['phone']) ?><br>
                    <?= e($order['address']) ?><br>
                    <?= e(trim(($order['town'] ?? '') . ', ' . ($order['county'] ?? ''), ', ')) ?>

                    <?php if (!empty($order['notes'])): ?>
                        <div class="note">
                            <i class="fa-regular fa-note-sticky"></i>
                            <?= e($order['notes']) ?>
                        </div>
                    <?php endif; ?>
                </div>
            </section>

        </aside>

    </div>

    <div class="actions">
        <a href="<?= e(MY_ORDERS_URL) ?>" class="btn btn-secondary">
            <i class="fa-solid fa-box"></i> All my orders
        </a>
        <a href="<?= e(SHOP_URL) ?>" class="btn btn-primary">
            <i class="fa-solid fa-bag-shopping"></i> Continue shopping
        </a>
    </div>

<?php endif; ?>

</main>


<!-- FOOTER -->
<footer class="site-footer">
    © <?= date('Y') ?> TechWorld. All rights reserved.
</footer>

</body>
</html>