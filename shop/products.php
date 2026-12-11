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

// The one and only address of the shop page
define('SHOP_URL', BASE_URL . '/shop/products.php');

// Login / register / logout all live in the account folder
define('LOGIN_URL',    BASE_URL . '/account/login.php');
define('REGISTER_URL', BASE_URL . '/account/register.php');
define('LOGOUT_URL',   BASE_URL . '/account/logout.php');

// ======================================
// HELPERS
// ======================================

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$isLoggedIn = isset($_SESSION['user_id']);
$userName   = $_SESSION['full_name'] ?? 'Account';

$cartCount = 0;
if (!empty($_SESSION['cart']) && is_array($_SESSION['cart'])) {
    $cartCount = (int)array_sum($_SESSION['cart']);
}

// ======================================
// FILTERS: SEARCH, CATEGORY, DEALS, SORT, PAGE
// ======================================

$search     = trim($_GET['q'] ?? '');
$categoryId = (int)($_GET['category'] ?? 0);
$onlyDeals  = !empty($_GET['deals']);
$sort       = $_GET['sort'] ?? 'newest';
$page       = max(1, (int)($_GET['page'] ?? 1));
$perPage    = 12;

$sortOptions = [
    'newest'     => ['label' => 'Newest first',       'sql' => 'products.id DESC'],
    'price_asc'  => ['label' => 'Price: low to high', 'sql' => 'COALESCE(NULLIF(products.sale_price, 0), products.price) ASC'],
    'price_desc' => ['label' => 'Price: high to low', 'sql' => 'COALESCE(NULLIF(products.sale_price, 0), products.price) DESC'],
    'name'       => ['label' => 'Name: A to Z',       'sql' => 'products.name ASC'],
];

if (!isset($sortOptions[$sort])) {
    $sort = 'newest';
}

$where  = [];
$types  = '';
$params = [];

if ($search !== '') {
    $like    = '%' . $search . '%';
    $where[] = "(products.name LIKE ? OR products.description LIKE ?)";
    $types  .= 'ss';
    array_push($params, $like, $like);
}

if ($categoryId > 0) {
    $where[]  = "products.category_id = ?";
    $types   .= 'i';
    $params[] = $categoryId;
}

if ($onlyDeals) {
    $where[] = "(products.sale_price IS NOT NULL AND products.sale_price > 0 AND products.sale_price < products.price)";
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// ======================================
// COUNT + FETCH PRODUCTS
// ======================================

$stmt = $conn->prepare("SELECT COUNT(*) AS total FROM products $whereSql");
if ($params) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$totalProducts = (int)$stmt->get_result()->fetch_assoc()['total'];
$stmt->close();

$totalPages = max(1, (int)ceil($totalProducts / $perPage));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * $perPage;

$sql = "SELECT products.*, categories.name AS category_name
        FROM products
        LEFT JOIN categories ON products.category_id = categories.id
        $whereSql
        ORDER BY {$sortOptions[$sort]['sql']}
        LIMIT ? OFFSET ?";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types . 'ii', ...array_merge($params, [$perPage, $offset]));
$stmt->execute();
$products = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// ======================================
// CATEGORIES (WITH PRODUCT COUNTS)
// ======================================

$categories = [];
$catResult  = $conn->query(
    "SELECT categories.id, categories.name, COUNT(products.id) AS total
     FROM categories
     LEFT JOIN products ON products.category_id = categories.id
     GROUP BY categories.id, categories.name
     ORDER BY categories.name ASC"
);

if ($catResult) {
    while ($row = $catResult->fetch_assoc()) {
        $categories[] = $row;
    }
}

// ======================================
// URL BUILDER (always points at products.php)
// ======================================

function buildUrl($overrides = []) {
    $query = array_merge($_GET, $overrides);

    foreach ($query as $key => $value) {
        if ($value === '' || $value === null || $value === 0 || $value === '0') {
            unset($query[$key]);
        }
    }

    if (($query['sort'] ?? '') === 'newest') {
        unset($query['sort']);
    }

    return SHOP_URL . ($query ? '?' . http_build_query($query) : '');
}

// Where the shopper returns to after a Buy Now action
$returnPath = buildUrl();

// Login and register links (account folder)
$loginUrl    = LOGIN_URL;
$registerUrl = REGISTER_URL;

$activeCategory = null;
foreach ($categories as $cat) {
    if ((int)$cat['id'] === $categoryId) {
        $activeCategory = $cat['name'];
    }
}

$hasFilters = ($search !== '' || $categoryId > 0 || $onlyDeals);

// Which nav item is highlighted
$navShop  = !$onlyDeals;
$navDeals = $onlyDeals;

$pageTitle = $onlyDeals ? 'Deals' : ($activeCategory ?: 'All Products');

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($pageTitle) ?> | TechWorld</title>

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
    --green: #4d9270;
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
.main-nav a:hover, .main-nav a.active { background: rgba(180,154,106,.17); color: #d9bd8b; }

.header-actions { display: flex; align-items: center; gap: 8px; }
.header-actions a {
    color: #c4c2b9; font-size: 13px; padding: 10px 14px; border-radius: 8px;
    transition: .2s; display: flex; align-items: center; gap: 8px;
}
.header-actions a:hover { background: rgba(180,154,106,.17); color: #d9bd8b; }
.header-actions a.register-link { background: var(--gold); color: var(--dark); font-weight: 600; }
.header-actions a.register-link:hover { background: #c4ab7a; color: var(--dark); }

.cart-count {
    background: var(--gold); color: var(--dark); font-size: 10px; font-weight: 700;
    min-width: 18px; height: 18px; border-radius: 9px;
    display: grid; place-items: center; padding: 0 5px;
}

/* PAGE */
.container { max-width: 1240px; margin: 0 auto; padding: 36px 28px 60px; width: 100%; flex: 1; }

.page-heading { margin-bottom: 24px; }
.breadcrumb { font-size: 12px; color: var(--muted); margin-bottom: 12px; }
.breadcrumb a:hover { color: var(--gold-dark); }
.page-heading h1 { font-size: 30px; letter-spacing: -.8px; margin-bottom: 8px; }
.page-heading p { color: var(--muted); font-size: 13px; }

/* GUEST NOTICE */
.guest-notice {
    display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap;
    background: #f9f1df; border: 1px solid #efe0bb; color: #7d5f22;
    padding: 14px 18px; border-radius: 10px; font-size: 13px; margin-bottom: 26px;
}
.guest-notice i { margin-right: 8px; }
.guest-notice a { font-weight: 700; text-decoration: underline; }

.layout { display: grid; grid-template-columns: 240px 1fr; gap: 28px; align-items: start; }

/* SIDEBAR FILTERS */
.filter-box {
    background: white; border: 1px solid var(--border);
    border-radius: 12px; padding: 20px; position: sticky; top: 90px;
}
.filter-box h3 {
    font-size: 11px; text-transform: uppercase; letter-spacing: 1.4px;
    color: var(--muted); margin-bottom: 14px;
}
.category-list { list-style: none; }
.category-list a {
    display: flex; justify-content: space-between; align-items: center;
    padding: 10px 12px; border-radius: 8px; font-size: 13px; transition: .2s;
}
.category-list a:hover { background: #f8f6f2; }
.category-list a.active { background: rgba(180,154,106,.17); color: var(--gold-dark); font-weight: 600; }
.category-list small { color: var(--muted); font-size: 11px; }

/* TOOLBAR */
.toolbar {
    display: flex; justify-content: space-between; align-items: center;
    gap: 14px; margin-bottom: 22px; flex-wrap: wrap;
}
.toolbar form { display: flex; gap: 10px; flex-wrap: wrap; }

.toolbar input[type="text"], .toolbar select {
    padding: 11px 14px; font: inherit; font-size: 13px;
    border: 1px solid #e3e0d8; border-radius: 8px; background: white; color: var(--dark);
}
.toolbar input[type="text"] { min-width: 260px; }
.toolbar input:focus, .toolbar select:focus {
    outline: none; border-color: var(--gold);
    box-shadow: 0 0 0 3px rgba(180,154,106,.15);
}

.result-count { font-size: 12px; color: var(--muted); }

.btn {
    padding: 11px 18px; border-radius: 8px; font-size: 12px; font-weight: 600;
    border: none; cursor: pointer; transition: .2s; font-family: inherit;
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
}
.btn-primary { background: var(--dark); color: white; }
.btn-primary:hover { background: var(--gold-dark); }
.btn-secondary { background: #f3efe7; color: #806e5e; }
.btn-secondary:hover { background: #ebe5d8; }

/* PRODUCT GRID */
.product-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; }

.product-card {
    background: white; border: 1px solid var(--border); border-radius: 12px;
    overflow: hidden; display: flex; flex-direction: column; transition: .2s;
}
.product-card:hover { transform: translateY(-3px); box-shadow: 0 10px 28px rgba(0,0,0,.06); }

.product-image {
    position: relative; aspect-ratio: 1 / 1; background: #f3efe7;
    display: block; overflow: hidden;
}
.product-image img { width: 100%; height: 100%; object-fit: cover; display: block; }
.no-image { width: 100%; height: 100%; display: grid; place-items: center; color: #d6c6a5; font-size: 40px; }

.tag {
    position: absolute; top: 12px; padding: 5px 10px; border-radius: 20px;
    font-size: 10px; font-weight: 700; letter-spacing: .3px;
}
.tag-sale { left: 12px; background: var(--red); color: white; }
.tag-stock { right: 12px; background: #f9f1df; color: #a17a31; }
.tag-out { right: 12px; background: #faeae7; color: var(--red); }

.product-info { padding: 18px; display: flex; flex-direction: column; flex: 1; }
.product-category {
    font-size: 10px; text-transform: uppercase; letter-spacing: 1px;
    color: var(--gold-dark); font-weight: 600; margin-bottom: 8px;
}
.product-name { font-size: 15px; font-weight: 600; margin-bottom: 12px; line-height: 1.35; }
.product-name a:hover { color: var(--gold-dark); }

.price-row { display: flex; align-items: baseline; gap: 10px; margin-bottom: 16px; margin-top: auto; }
.price { font-size: 18px; font-weight: 700; }
.price.sale { color: var(--red); }
.old-price { font-size: 12px; color: var(--muted); text-decoration: line-through; }

/* CARD ACTIONS: main button stretches, eye button is a fixed square, both same height */
.card-actions {
    display: flex; align-items: stretch; gap: 8px;
}
.card-actions form { flex: 1; display: flex; margin: 0; }
.card-actions .btn { height: 42px; padding-top: 0; padding-bottom: 0; }
.card-actions form .btn,
.card-actions > .btn:not(.btn-view) { width: 100%; flex: 1; }

.buy-link { flex: 1; }

/* GREEN BUY NOW BUTTON (used for both guests and logged-in users) */
.btn-buy { background: var(--green-btn); color: white; }
.btn-buy:hover { background: var(--green-btn-dark); }

/* EYE / VIEW BUTTON: square, centered icon, same height as the buy button */
.btn-view {
    flex: 0 0 42px; width: 42px; height: 42px; padding: 0;
    background: #f8f6f2; color: var(--dark); border: 1px solid #e3e0d8;
    font-size: 14px;
}
.btn-view:hover { border-color: var(--gold); background: #f4f0e7; color: var(--gold-dark); }

.btn:disabled { background: #e3e0d8; color: var(--muted); cursor: not-allowed; }

/* EMPTY + PAGINATION */
.empty {
    background: white; border: 1px solid var(--border); border-radius: 12px;
    padding: 70px 20px; text-align: center; color: var(--muted);
}
.empty i { font-size: 40px; color: #d6c6a5; display: block; margin-bottom: 16px; }
.empty h3 { color: var(--dark); margin-bottom: 8px; font-size: 17px; }
.empty .btn { margin-top: 20px; }

.pagination { display: flex; justify-content: center; gap: 6px; margin-top: 34px; flex-wrap: wrap; }
.pagination a, .pagination span {
    min-width: 38px; height: 38px; display: grid; place-items: center; padding: 0 12px;
    border-radius: 8px; font-size: 12px; font-weight: 600;
    background: white; border: 1px solid var(--border);
}
.pagination a:hover { border-color: var(--gold); }
.pagination .current { background: var(--dark); color: white; border-color: var(--dark); }
.pagination .disabled { color: #c9c6bd; }

/* FOOTER */
.site-footer { background: var(--dark); color: #85847c; text-align: center; font-size: 12px; padding: 26px; }

/* RESPONSIVE */
@media (max-width: 1000px) {
    .product-grid { grid-template-columns: repeat(2, 1fr); }
}

@media (max-width: 900px) {
    .main-nav { display: none; }
}

@media (max-width: 800px) {
    .layout { grid-template-columns: 1fr; }
    .filter-box { position: static; }
    .category-list { display: flex; flex-wrap: wrap; gap: 6px; }
    .category-list a { padding: 8px 12px; background: #f8f6f2; }
    .header-inner { padding: 14px 18px; }
    .container { padding: 26px 18px 50px; }
    .toolbar input[type="text"] { min-width: 0; width: 100%; }
    .toolbar form { width: 100%; }
}

@media (max-width: 520px) {
    .product-grid { grid-template-columns: 1fr; }
    .header-actions .label { display: none; }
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
            <a href="<?= e(SHOP_URL) ?>" class="<?= $navShop ? 'active' : '' ?>">Shop</a>
            <a href="<?= e(SHOP_URL) ?>?sort=newest">New Arrivals</a>
            <a href="<?= e(SHOP_URL) ?>?deals=1" class="<?= $navDeals ? 'active' : '' ?>">Deals</a>
            <a href="#">About</a>
            <a href="#">Contact</a>
        </nav>

        <div class="header-actions">

            <?php if ($isLoggedIn): ?>

                <a href="<?= e(LOGOUT_URL) ?>" title="Log out">
                    <i class="fa-solid fa-user"></i>
                    <span class="label"><?= e($userName) ?></span>
                </a>

                <a href="<?= e(BASE_URL) ?>/cart/cart.php">
                    <i class="fa-solid fa-cart-shopping"></i>
                    <span class="label">Cart</span>
                    <span class="cart-count"><?= $cartCount ?></span>
                </a>

            <?php else: ?>

                <a href="<?= e($loginUrl) ?>">
                    <i class="fa-regular fa-user"></i>
                    <span class="label">Login</span>
                </a>

                <a href="<?= e($registerUrl) ?>" class="register-link">
                    <span class="label">Create account</span>
                    <i class="fa-solid fa-user-plus"></i>
                </a>

            <?php endif; ?>

        </div>
    </div>
</header>


<!-- CONTENT -->
<main class="container">

    <div class="page-heading">
        <div class="breadcrumb">
            <a href="<?= e(BASE_URL) ?>/index.php">Home</a> /
            <?php if ($activeCategory): ?>
                <a href="<?= e(SHOP_URL) ?>">Shop</a> / <?= e($activeCategory) ?>
            <?php elseif ($onlyDeals): ?>
                <a href="<?= e(SHOP_URL) ?>">Shop</a> / Deals
            <?php else: ?>
                Shop
            <?php endif; ?>
        </div>

        <h1><?= e($pageTitle) ?></h1>
        <p>
            <?= $onlyDeals
                ? 'Products currently on sale.'
                : 'Browse our latest electronics and find what you need.' ?>
        </p>
    </div>

    <?php if (!$isLoggedIn): ?>
        <div class="guest-notice">
            <span>
                <i class="fa-solid fa-lock"></i>
                You can browse freely, but you need an account to buy.
            </span>
            <span>
                <a href="<?= e($loginUrl) ?>">Log in</a> or
                <a href="<?= e($registerUrl) ?>">create an account</a>
            </span>
        </div>
    <?php endif; ?>

    <div class="layout">

        <!-- CATEGORY SIDEBAR -->
        <aside class="filter-box">
            <h3>Categories</h3>

            <ul class="category-list">
                <li>
                    <a href="<?= e(buildUrl(['category' => 0, 'page' => 1])) ?>"
                       class="<?= $categoryId === 0 ? 'active' : '' ?>">
                        All products
                    </a>
                </li>

                <?php foreach ($categories as $cat): ?>
                    <li>
                        <a href="<?= e(buildUrl(['category' => (int)$cat['id'], 'page' => 1])) ?>"
                           class="<?= $categoryId === (int)$cat['id'] ? 'active' : '' ?>">
                            <?= e($cat['name']) ?>
                            <small><?= (int)$cat['total'] ?></small>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </aside>


        <!-- PRODUCTS -->
        <section>

            <div class="toolbar">

                <form method="GET" action="<?= e(SHOP_URL) ?>">
                    <?php if ($categoryId > 0): ?>
                        <input type="hidden" name="category" value="<?= $categoryId ?>">
                    <?php endif; ?>

                    <?php if ($onlyDeals): ?>
                        <input type="hidden" name="deals" value="1">
                    <?php endif; ?>

                    <input type="text" name="q" value="<?= e($search) ?>" placeholder="Search products...">

                    <select name="sort" onchange="this.form.submit()">
                        <?php foreach ($sortOptions as $key => $option): ?>
                            <option value="<?= e($key) ?>" <?= $sort === $key ? 'selected' : '' ?>>
                                <?= e($option['label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <button type="submit" class="btn btn-primary">
                        <i class="fa-solid fa-magnifying-glass"></i> Search
                    </button>

                    <?php if ($hasFilters): ?>
                        <a href="<?= e(SHOP_URL) ?>" class="btn btn-secondary">Clear</a>
                    <?php endif; ?>
                </form>

                <span class="result-count">
                    <?= number_format($totalProducts) ?> product<?= $totalProducts === 1 ? '' : 's' ?> found
                </span>

            </div>


            <?php if (!empty($products)): ?>

                <div class="product-grid">

                    <?php foreach ($products as $product): ?>

                        <?php
                        $stock   = (int)($product['stock'] ?? 0);
                        $price   = (float)$product['price'];
                        $hasSale = isset($product['sale_price'])
                                   && $product['sale_price'] !== null
                                   && (float)$product['sale_price'] > 0
                                   && (float)$product['sale_price'] < $price;
                        $sale    = $hasSale ? (float)$product['sale_price'] : null;
                        $percent = $hasSale ? (int)round((1 - $sale / $price) * 100) : 0;
                        $link    = BASE_URL . '/shop/product.php?id=' . (int)$product['id'];
                        ?>

                        <article class="product-card">

                            <a href="<?= e($link) ?>" class="product-image">

                                <?php if (!empty($product['image'])): ?>
                                    <img src="<?= e(BASE_URL) ?>/<?= e($product['image']) ?>"
                                         alt="<?= e($product['name']) ?>"
                                         loading="lazy">
                                <?php else: ?>
                                    <div class="no-image"><i class="fa-regular fa-image"></i></div>
                                <?php endif; ?>

                                <?php if ($hasSale): ?>
                                    <span class="tag tag-sale">-<?= $percent ?>%</span>
                                <?php endif; ?>

                                <?php if ($stock <= 0): ?>
                                    <span class="tag tag-out">Out of stock</span>
                                <?php elseif ($stock <= 5): ?>
                                    <span class="tag tag-stock">Only <?= $stock ?> left</span>
                                <?php endif; ?>

                            </a>

                            <div class="product-info">

                                <span class="product-category">
                                    <?= e($product['category_name'] ?? 'Uncategorised') ?>
                                </span>

                                <h3 class="product-name">
                                    <a href="<?= e($link) ?>"><?= e($product['name']) ?></a>
                                </h3>

                                <div class="price-row">
                                    <?php if ($hasSale): ?>
                                        <span class="price sale">KSh <?= number_format($sale, 2) ?></span>
                                        <span class="old-price">KSh <?= number_format($price, 2) ?></span>
                                    <?php else: ?>
                                        <span class="price">KSh <?= number_format($price, 2) ?></span>
                                    <?php endif; ?>
                                </div>

                                <div class="card-actions">

                                    <?php if ($stock <= 0): ?>

                                        <button type="button" class="btn btn-primary" disabled>Sold out</button>

                                    <?php elseif ($isLoggedIn): ?>

                                        <form method="POST" action="<?= e(BASE_URL) ?>/cart/cart-action.php">
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                            <input type="hidden" name="action" value="buy_now">
                                            <input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>">
                                            <input type="hidden" name="quantity" value="1">
                                            <input type="hidden" name="return_url" value="<?= e($returnPath) ?>">

                                            <button type="submit" class="btn btn-buy">
                                                <i class="fa-solid fa-bolt"></i> Buy Now
                                            </button>
                                        </form>

                                    <?php else: ?>

                                        <a href="<?= e($loginUrl) ?>" class="btn btn-buy buy-link"
                                           title="Log in to buy this product">
                                            <i class="fa-solid fa-bolt"></i> Buy Now
                                        </a>

                                    <?php endif; ?>

                                    <a href="<?= e($link) ?>" class="btn btn-view" title="View details"
                                       aria-label="View details">
                                        <i class="fa-solid fa-eye"></i>
                                    </a>

                                </div>

                            </div>

                        </article>

                    <?php endforeach; ?>

                </div>


                <?php if ($totalPages > 1): ?>
                    <nav class="pagination">

                        <?php if ($page > 1): ?>
                            <a href="<?= e(buildUrl(['page' => $page - 1])) ?>">
                                <i class="fa-solid fa-chevron-left"></i>
                            </a>
                        <?php else: ?>
                            <span class="disabled"><i class="fa-solid fa-chevron-left"></i></span>
                        <?php endif; ?>

                        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                            <?php if ($i === $page): ?>
                                <span class="current"><?= $i ?></span>
                            <?php else: ?>
                                <a href="<?= e(buildUrl(['page' => $i])) ?>"><?= $i ?></a>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php if ($page < $totalPages): ?>
                            <a href="<?= e(buildUrl(['page' => $page + 1])) ?>">
                                <i class="fa-solid fa-chevron-right"></i>
                            </a>
                        <?php else: ?>
                            <span class="disabled"><i class="fa-solid fa-chevron-right"></i></span>
                        <?php endif; ?>

                    </nav>
                <?php endif; ?>


            <?php else: ?>

                <div class="empty">
                    <i class="fa-solid fa-box-open"></i>
                    <h3>No products found</h3>
                    <p>
                        <?= $hasFilters
                            ? 'Try a different search or category.'
                            : 'Products will appear here once they are added.' ?>
                    </p>

                    <?php if ($hasFilters): ?>
                        <a href="<?= e(SHOP_URL) ?>" class="btn btn-primary">View all products</a>
                    <?php endif; ?>
                </div>

            <?php endif; ?>

        </section>

    </div>

</main>


<!-- FOOTER -->
<footer class="site-footer">
    © <?= date('Y') ?> TechWorld. All rights reserved.
</footer>

</body>
</html>