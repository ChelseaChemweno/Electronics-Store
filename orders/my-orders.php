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
define('ORDER_URL',     BASE_URL . '/orders/order-detail.php');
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
// LOAD THIS USER'S ORDERS (newest first)
// ======================================

$stmt = $conn->prepare(
    "SELECT orders.id, orders.total, orders.status, orders.payment_status, orders.created_at,
            COALESCE(SUM(order_items.quantity), 0) AS units
     FROM orders
     LEFT JOIN order_items ON order_items.order_id = orders.id
     WHERE orders.user_id = ?
     GROUP BY orders.id, orders.total, orders.status, orders.payment_status, orders.created_at
     ORDER BY orders.id DESC
     LIMIT 100"
);
$stmt->bind_param('i', $userId);
$stmt->execute();
$orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

/**
 * Label + colour for a payment status.
 */
function payBadge($status) {
    if ($status === 'paid')   { return ['Paid', 'badge-green']; }
    if ($status === 'failed') { return ['Payment failed', 'badge-red']; }
    return ['Awaiting payment', 'badge-amber'];
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Orders | TechWorld</title>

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
.header-actions a:hover, .header-actions a.active { background: rgba(180,154,106,.17); color: #d9bd8b; }

.cart-count {
    background: var(--gold); color: var(--dark); font-size: 10px; font-weight: 700;
    min-width: 18px; height: 18px; border-radius: 9px;
    display: grid; place-items: center; padding: 0 5px;
}

/* PAGE */
.container { max-width: 1000px; margin: 0 auto; padding: 36px 28px 60px; width: 100%; flex: 1; }

.page-heading { margin-bottom: 24px; }
.breadcrumb { font-size: 12px; color: var(--muted); margin-bottom: 12px; }
.breadcrumb a:hover { color: var(--gold-dark); }
.page-heading h1 { font-size: 30px; letter-spacing: -.8px; margin-bottom: 8px; }
.page-heading p { color: var(--muted); font-size: 13px; }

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

/* BADGES */
.badge {
    display: inline-block; padding: 5px 12px; border-radius: 20px;
    font-size: 11px; font-weight: 700; letter-spacing: .3px; white-space: nowrap;
}
.badge-green { background: #e8f5ee; color: #247d48; }
.badge-amber { background: #f9f1df; color: #a17a31; }
.badge-red   { background: #faeae7; color: var(--red); }
.badge-grey  { background: #f3efe7; color: #806e5e; }

/* ORDER LIST */
.order-list { display: flex; flex-direction: column; gap: 14px; }

.order-card {
    background: white; border: 1px solid var(--border); border-radius: 12px;
    padding: 20px 24px; transition: .2s;
    display: grid; grid-template-columns: 1fr auto auto; gap: 22px; align-items: center;
}
.order-card:hover { transform: translateY(-2px); box-shadow: 0 10px 28px rgba(0,0,0,.06); }

.order-id { font-size: 16px; font-weight: 700; margin-bottom: 6px; }
.order-meta { font-size: 12px; color: var(--muted); }

.order-badges { display: flex; flex-direction: column; gap: 6px; align-items: flex-start; }

.order-total { text-align: right; }
.order-total strong { display: block; font-size: 18px; margin-bottom: 8px; }

/* EMPTY */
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
}

@media (max-width: 700px) {
    .header-inner { padding: 14px 18px; }
    .container { padding: 26px 18px 50px; }
    .header-actions .label { display: none; }
    .order-card { grid-template-columns: 1fr; gap: 14px; }
    .order-badges { flex-direction: row; flex-wrap: wrap; }
    .order-total { text-align: left; display: flex; justify-content: space-between; align-items: center; }
    .order-total strong { margin: 0; }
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

            <a href="<?= e(MY_ORDERS_URL) ?>" class="active">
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

    <div class="page-heading">
        <div class="breadcrumb">
            <a href="<?= e(BASE_URL) ?>/index.php">Home</a> / My orders
        </div>

        <h1>My Orders</h1>
        <p>
            <?= $orders
                ? 'Everything you have ordered, newest first.'
                : 'You have not placed any orders yet.' ?>
        </p>
    </div>


    <?php if (!$orders): ?>

        <div class="empty">
            <i class="fa-solid fa-box-open"></i>
            <h3>No orders yet</h3>
            <p>When you place an order, it will show up here.</p>
            <a href="<?= e(SHOP_URL) ?>" class="btn btn-primary">Start shopping</a>
        </div>

    <?php else: ?>

        <div class="order-list">

            <?php foreach ($orders as $order): ?>

                <?php
                [$payLabel, $payClass] = payBadge($order['payment_status']);
                $units = (int)$order['units'];
                $link  = ORDER_URL . '?id=' . (int)$order['id'];
                ?>

                <a href="<?= e($link) ?>" class="order-card">

                    <div>
                        <div class="order-id">Order #<?= (int)$order['id'] ?></div>
                        <div class="order-meta">
                            <?= e(date('d M Y, g:i A', strtotime((string)$order['created_at']))) ?>
                            &middot; <?= $units ?> item<?= $units === 1 ? '' : 's' ?>
                        </div>
                    </div>

                    <div class="order-badges">
                        <span class="badge <?= e($payClass) ?>"><?= e($payLabel) ?></span>
                        <span class="badge badge-grey"><?= e(ucfirst((string)$order['status'])) ?></span>
                    </div>

                    <div class="order-total">
                        <strong>KSh <?= number_format((float)$order['total'], 2) ?></strong>
                        <span class="btn btn-secondary">
                            View <i class="fa-solid fa-arrow-right"></i>
                        </span>
                    </div>

                </a>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>

</main>


<!-- FOOTER -->
<footer class="site-footer">
    © <?= date('Y') ?> TechWorld. All rights reserved.
</footer>

</body>
</html>