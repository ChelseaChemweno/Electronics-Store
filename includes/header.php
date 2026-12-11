<?php
require_once __DIR__ . '/auth.php';

if (!defined('BASE_URL')) {
    define('BASE_URL', '/ElectronicShop');
}

$shopUrl = BASE_URL . '/shop/products.php';
?>

<header>

    <h2>TECHWORLD</h2>

    <nav>
        <a href="<?php echo BASE_URL; ?>/index.php">Home</a>
        <a href="<?php echo $shopUrl; ?>">Shop</a>
        <a href="<?php echo $shopUrl; ?>?sort=newest">New Arrivals</a>
        <a href="<?php echo $shopUrl; ?>?deals=1">Deals</a>
    </nav>

    <div class="icons">
        <a href="<?php echo BASE_URL; ?>/cart/cart.php">🛒</a>
        <a href="<?php echo BASE_URL; ?>/auth/login.php">♡</a>
        <a href="<?php echo BASE_URL; ?>/auth/login.php">👤</a>
    </div>

</header>