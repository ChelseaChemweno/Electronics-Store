<?php

error_reporting(E_ALL);
ini_set('display_errors', 1);

session_start();

require_once __DIR__ . '/../config/db.php';

// ======================================
// ADMIN ACCESS PROTECTION
// ======================================

if (!isset($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit();
}

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../index.php");
    exit();
}

// ======================================
// HELPER FUNCTIONS
// ======================================

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function tableExists($conn, $table) {
    $table  = $conn->real_escape_string($table);
    $result = $conn->query("SHOW TABLES LIKE '$table'");
    return $result && $result->num_rows > 0;
}

function getColumns($conn, $table) {
    $columns = [];

    if (!tableExists($conn, $table)) {
        return $columns;
    }

    $result = $conn->query("SHOW COLUMNS FROM `$table`");

    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $columns[$row['Field']] = $row;
        }
    }

    return $columns;
}

function findColumn($columns, $options) {
    foreach ($options as $option) {
        if (isset($columns[$option])) {
            return $option;
        }
    }

    return null;
}

function money($value) {
    return $value === null || $value === '' ? '—' : 'KSh ' . number_format((float)$value, 2);
}

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ======================================
// DETECT ORDER TABLE COLUMNS
// ======================================

if (!tableExists($conn, 'orders')) {
    die("The orders table does not exist yet.");
}

$orderColumns = getColumns($conn, 'orders');

$oId      = findColumn($orderColumns, ['id', 'order_id']);
$oUser    = findColumn($orderColumns, ['user_id', 'customer_id']);
$oDate    = findColumn($orderColumns, ['created_at', 'order_date', 'date']);
$oTotal   = findColumn($orderColumns, ['total_amount', 'total', 'grand_total']);
$oStatus  = findColumn($orderColumns, ['status', 'order_status']);
$oName    = findColumn($orderColumns, ['customer_name', 'full_name', 'name']);
$oEmail   = findColumn($orderColumns, ['customer_email', 'email']);
$oPhone   = findColumn($orderColumns, ['phone', 'customer_phone', 'phone_number']);
$oAddress = findColumn($orderColumns, ['shipping_address', 'delivery_address', 'address']);
$oPayment = findColumn($orderColumns, ['payment_method']);

if (!$oId) {
    die("The orders table must have an id column.");
}

// Users table (to show customer names)
$userColumns = getColumns($conn, 'users');
$uId    = findColumn($userColumns, ['id', 'user_id']);
$uName  = findColumn($userColumns, ['full_name', 'name', 'username']);
$uEmail = findColumn($userColumns, ['email']);

$joinUsers = $oUser && $uId && !empty($userColumns);

// ======================================
// ORDER STATUSES
// ======================================

$statuses = ['pending', 'processing', 'completed', 'cancelled'];

if ($oStatus) {
    $type = $orderColumns[$oStatus]['Type'] ?? '';

    if (stripos($type, 'enum(') === 0) {
        preg_match_all("/'([^']+)'/", $type, $matches);
        if (!empty($matches[1])) {
            $statuses = $matches[1];
        }
    } else {
        $res = $conn->query("SELECT DISTINCT `$oStatus` AS s FROM orders WHERE `$oStatus` IS NOT NULL AND `$oStatus` != ''");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $statuses[] = strtolower($r['s']);
            }
        }
        $statuses = array_values(array_unique($statuses));
    }
}

// ======================================
// SHARED SELECT FOR ORDERS
// ======================================

$nameParts = [];
if ($oName)               $nameParts[] = "NULLIF(o.`$oName`, '')";
if ($joinUsers && $uName) $nameParts[] = "u.`$uName`";
$nameExpr = $nameParts ? 'COALESCE(' . implode(', ', $nameParts) . ')' : 'NULL';

$emailParts = [];
if ($oEmail)                $emailParts[] = "NULLIF(o.`$oEmail`, '')";
if ($joinUsers && $uEmail)  $emailParts[] = "u.`$uEmail`";
$emailExpr = $emailParts ? 'COALESCE(' . implode(', ', $emailParts) . ')' : 'NULL';

$select  = "o.`$oId` AS oid";
$select .= ", $nameExpr AS cname";
$select .= ", $emailExpr AS cemail";
$select .= $oDate    ? ", o.`$oDate` AS odate"       : ", NULL AS odate";
$select .= $oTotal   ? ", o.`$oTotal` AS ototal"     : ", NULL AS ototal";
$select .= $oStatus  ? ", o.`$oStatus` AS ostatus"   : ", NULL AS ostatus";
$select .= $oPhone   ? ", o.`$oPhone` AS ophone"     : ", NULL AS ophone";
$select .= $oAddress ? ", o.`$oAddress` AS oaddress" : ", NULL AS oaddress";
$select .= $oPayment ? ", o.`$oPayment` AS opayment" : ", NULL AS opayment";

$from = "FROM orders o";
if ($joinUsers) {
    $from .= " LEFT JOIN users u ON o.`$oUser` = u.`$uId`";
}

// ======================================
// HANDLE STATUS UPDATE
// ======================================

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $errors[] = "Invalid form submission. Please try again.";
    } elseif (($_POST['action'] ?? '') === 'status' && $oStatus) {

        $orderId   = (int)($_POST['id'] ?? 0);
        $newStatus = $_POST['status'] ?? '';
        $backView  = (int)($_POST['view'] ?? 0);

        if (!in_array($newStatus, $statuses, true)) {
            $errors[] = "Invalid status selected.";
        } else {
            $stmt = $conn->prepare("UPDATE orders SET `$oStatus` = ? WHERE `$oId` = ?");
            $stmt->bind_param("si", $newStatus, $orderId);

            if ($stmt->execute()) {
                $stmt->close();
                $redirect = "orders.php?msg=status";
                if ($backView > 0) {
                    $redirect .= "&view=" . $backView;
                }
                header("Location: $redirect");
                exit();
            }

            $errors[] = "Database error: " . $stmt->error;
            $stmt->close();
        }
    }
}

// ======================================
// SUMMARY STATS
// ======================================

$totalOrders  = (int)$conn->query("SELECT COUNT(*) AS t FROM orders")->fetch_assoc()['t'];
$pendingCount = 0;
$revenue      = null;

if ($oStatus) {
    $res = $conn->query("SELECT COUNT(*) AS t FROM orders WHERE LOWER(`$oStatus`) = 'pending'");
    if ($res) {
        $pendingCount = (int)$res->fetch_assoc()['t'];
    }
}

if ($oTotal) {
    $sql = "SELECT COALESCE(SUM(`$oTotal`), 0) AS t FROM orders";
    if ($oStatus) {
        $sql .= " WHERE LOWER(`$oStatus`) NOT IN ('cancelled', 'canceled')";
    }
    $res = $conn->query($sql);
    if ($res) {
        $revenue = (float)$res->fetch_assoc()['t'];
    }
}

// ======================================
// SEARCH + FILTER
// ======================================

$search       = trim($_GET['q'] ?? '');
$statusFilter = $_GET['status'] ?? '';

$where  = [];
$types  = '';
$params = [];

if ($search !== '') {
    $like    = '%' . $search . '%';
    $where[] = "(CAST(o.`$oId` AS CHAR) LIKE ? OR $nameExpr LIKE ? OR $emailExpr LIKE ?)";
    $types  .= 'sss';
    array_push($params, $like, $like, $like);
}

if ($oStatus && $statusFilter !== '' && in_array($statusFilter, $statuses, true)) {
    $where[]  = "LOWER(o.`$oStatus`) = LOWER(?)";
    $types   .= 's';
    $params[] = $statusFilter;
}

$sql = "SELECT $select $from";

if ($where) {
    $sql .= " WHERE " . implode(' AND ', $where);
}

$sql .= $oDate
    ? " ORDER BY o.`$oDate` DESC, o.`$oId` DESC"
    : " ORDER BY o.`$oId` DESC";

$sql .= " LIMIT 100";

$stmt = $conn->prepare($sql);

if ($params) {
    $stmt->bind_param($types, ...$params);
}

$stmt->execute();
$orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// ======================================
// ORDER DETAILS (?view=ID)
// ======================================

$viewId    = isset($_GET['view']) ? (int)$_GET['view'] : 0;
$viewOrder = null;
$items     = [];

if ($viewId > 0) {

    $stmt = $conn->prepare("SELECT $select $from WHERE o.`$oId` = ?");
    $stmt->bind_param("i", $viewId);
    $stmt->execute();
    $viewOrder = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($viewOrder) {

        // Find the order items table
        $itemsTable = null;
        foreach (['order_items', 'order_details', 'orderitems'] as $candidate) {
            if (tableExists($conn, $candidate)) {
                $itemsTable = $candidate;
                break;
            }
        }

        if ($itemsTable) {
            $itemColumns = getColumns($conn, $itemsTable);

            $iOrder   = findColumn($itemColumns, ['order_id']);
            $iProduct = findColumn($itemColumns, ['product_id']);
            $iQty     = findColumn($itemColumns, ['quantity', 'qty']);
            $iPrice   = findColumn($itemColumns, ['price', 'unit_price', 'product_price']);
            $iName    = findColumn($itemColumns, ['product_name', 'name']);

            $productColumns = getColumns($conn, 'products');
            $pId   = findColumn($productColumns, ['id', 'product_id']);
            $pName = findColumn($productColumns, ['name', 'product_name']);

            if ($iOrder) {
                $nameParts = [];
                if ($iName)                           $nameParts[] = "NULLIF(i.`$iName`, '')";
                if ($iProduct && $pId && $pName)      $nameParts[] = "p.`$pName`";
                $itemNameExpr = $nameParts ? 'COALESCE(' . implode(', ', $nameParts) . ", 'Unknown product')" : "'Unknown product'";

                $itemSelect  = "$itemNameExpr AS item_name";
                $itemSelect .= $iQty   ? ", i.`$iQty` AS item_qty"     : ", 1 AS item_qty";
                $itemSelect .= $iPrice ? ", i.`$iPrice` AS item_price" : ", NULL AS item_price";

                $itemFrom = "FROM `$itemsTable` i";
                if ($iProduct && $pId && $pName) {
                    $itemFrom .= " LEFT JOIN products p ON i.`$iProduct` = p.`$pId`";
                }

                $stmt = $conn->prepare("SELECT $itemSelect $itemFrom WHERE i.`$iOrder` = ?");
                $stmt->bind_param("i", $viewId);
                $stmt->execute();
                $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmt->close();
            }
        }
    }
}

$messages  = ['status' => 'Order status updated successfully.'];
$flash     = $messages[$_GET['msg'] ?? ''] ?? '';
$adminName = $_SESSION['full_name'] ?? 'Administrator';

// Query string to preserve filters when opening an order
$filterQuery = http_build_query(array_filter(['q' => $search, 'status' => $statusFilter]));

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>TechWorld | Orders</title>

<link rel="stylesheet"
href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>
:root {
    --gold: #b49a6a;
    --gold-dark: #92784e;
    --dark: #282722;
    --sidebar: #292923;
    --background: #f6f4f0;
    --white: #ffffff;
    --muted: #89867f;
    --border: #eeece6;
    --green: #4d9270;
    --red: #b65c4c;
}

* { margin: 0; padding: 0; box-sizing: border-box; }

body {
    font-family: 'Segoe UI', Arial, sans-serif;
    background: var(--background);
    color: var(--dark);
}

a { text-decoration: none; }

/* SIDEBAR */
.sidebar {
    width: 250px; height: 100vh; position: fixed; left: 0; top: 0;
    background: var(--sidebar); padding: 28px 18px;
    display: flex; flex-direction: column; z-index: 10;
}
.brand { color: white; font-size: 22px; font-weight: 750; padding: 0 12px 38px; letter-spacing: -.7px; }
.brand span { color: var(--gold); }
.menu-label { color: #85847c; font-size: 10px; letter-spacing: 1.6px; padding: 0 12px 14px; text-transform: uppercase; }
.sidebar a {
    display: flex; align-items: center; gap: 13px; color: #c4c2b9;
    padding: 13px 14px; border-radius: 9px; margin-bottom: 6px;
    font-size: 13px; transition: .2s;
}
.sidebar a i { width: 18px; text-align: center; }
.sidebar a:hover, .sidebar a.active { background: rgba(180,154,106,.17); color: #d9bd8b; }
.sidebar-bottom { margin-top: auto; border-top: 1px solid #44443c; padding-top: 18px; }

/* MAIN */
.main-content { margin-left: 250px; padding: 28px 35px 45px; min-height: 100vh; }
.topbar { display: flex; align-items: center; justify-content: space-between; margin-bottom: 34px; }
.breadcrumb { font-size: 12px; color: var(--muted); }
.breadcrumb strong { color: var(--dark); }
.admin-profile { display: flex; align-items: center; gap: 12px; font-size: 13px; font-weight: 600; }
.profile-avatar {
    width: 38px; height: 38px; background: #e8dfcf; color: #806e5e;
    display: grid; place-items: center; border-radius: 50%;
}

.page-heading { margin-bottom: 26px; }
.page-heading h1 { font-size: 27px; letter-spacing: -.8px; margin-bottom: 8px; }
.page-heading p { color: var(--muted); font-size: 13px; }

.alert { padding: 14px 18px; border-radius: 9px; font-size: 12px; margin-bottom: 22px; }
.alert-success { background: #eaf4ee; color: var(--green); border: 1px solid #cfe5d8; }
.alert-error { background: #faeae7; color: var(--red); border: 1px solid #f0cfc9; }
.alert-error ul { padding-left: 18px; }

/* STATS */
.stats-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 17px; margin-bottom: 24px; }
.stat-card { background: var(--white); padding: 21px; border-radius: 12px; border: 1px solid var(--border); }
.stat-card p { color: var(--muted); font-size: 12px; margin-bottom: 14px; }
.stat-card h2 { font-size: 26px; letter-spacing: -1px; }

/* PANEL */
.panel {
    background: white; border: 1px solid var(--border);
    border-radius: 12px; padding: 23px; min-width: 0; margin-bottom: 20px;
}
.panel-heading {
    display: flex; align-items: center; justify-content: space-between;
    gap: 16px; margin-bottom: 21px; flex-wrap: wrap;
}
.panel-heading h3 { font-size: 15px; }
.count { color: var(--muted); font-size: 11px; }
.close-link { color: var(--gold-dark); font-size: 11px; font-weight: 650; }

/* FILTERS */
.filters { display: flex; gap: 10px; flex-wrap: wrap; }
.filters input[type="text"], .filters select {
    padding: 10px 13px; font: inherit; font-size: 12px;
    border: 1px solid #e3e0d8; border-radius: 8px; background: #fcfbf9; color: var(--dark);
}
.filters input[type="text"] { min-width: 220px; }
.filters input:focus, .filters select:focus {
    outline: none; border-color: var(--gold); background: white;
    box-shadow: 0 0 0 3px rgba(180,154,106,.15);
}

.btn {
    padding: 10px 16px; border-radius: 8px; font-size: 12px; font-weight: 600;
    border: none; cursor: pointer; transition: .2s; font-family: inherit; display: inline-block;
}
.btn-primary { background: var(--dark); color: white; }
.btn-primary:hover { background: var(--gold-dark); }
.btn-secondary { background: #f3efe7; color: #806e5e; }
.btn-secondary:hover { background: #ebe5d8; }

/* TABLE */
.table-wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; white-space: nowrap; }
th {
    text-align: left; color: var(--muted); font-size: 10px;
    text-transform: uppercase; letter-spacing: .5px; font-weight: 600;
    padding: 12px 10px; border-bottom: 1px solid var(--border);
}
td { padding: 14px 10px; font-size: 12px; border-bottom: 1px solid #f2f0eb; vertical-align: middle; }
tr.active-row td { background: #faf8f3; }

.muted { color: var(--muted); }
.cust-name { font-weight: 600; }

.status {
    padding: 6px 10px; border-radius: 20px; font-size: 10px; font-weight: 600;
    text-transform: capitalize; background: #f2efe8; color: #806e5e;
}
.status.completed, .status.delivered { background: #eaf4ee; color: var(--green); }
.status.pending, .status.processing { background: #f9f1df; color: #a17a31; }
.status.cancelled, .status.canceled { background: #faeae7; color: var(--red); }

.actions { display: flex; gap: 8px; align-items: center; }
.actions form { display: flex; gap: 6px; align-items: center; }
.actions select {
    padding: 7px 9px; font: inherit; font-size: 11px;
    border: 1px solid #e3e0d8; border-radius: 7px; background: #fcfbf9; color: var(--dark);
}

.action-btn {
    display: inline-flex; align-items: center; gap: 6px; font-size: 11px; font-weight: 650;
    padding: 8px 12px; border-radius: 7px; background: #f8f6f2; color: var(--gold-dark);
    border: 1px solid #f0ede6; cursor: pointer; transition: .2s; font-family: inherit;
}
.action-btn:hover { border-color: var(--gold); background: #f4f0e7; }

.empty { color: var(--muted); padding: 40px 10px; text-align: center; }
.empty i { font-size: 28px; color: #d6c6a5; display: block; margin-bottom: 12px; }

/* DETAIL */
.detail-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 18px; margin-bottom: 24px; }
.detail-item small {
    display: block; color: var(--muted); font-size: 10px;
    text-transform: uppercase; letter-spacing: .5px; margin-bottom: 6px;
}
.detail-item span { font-size: 13px; font-weight: 600; }
.detail-item.full { grid-column: 1 / -1; }

.items-total td { font-weight: 700; border-bottom: none; }

@media (max-width: 1100px) {
    .stats-grid { grid-template-columns: 1fr; }
    .detail-grid { grid-template-columns: 1fr 1fr; }
}

@media (max-width: 700px) {
    .sidebar { width: 65px; padding: 22px 8px; }
    .brand { font-size: 0; padding: 0 8px 35px; }
    .brand span { font-size: 19px; }
    .menu-label, .sidebar a span { display: none; }
    .sidebar a { justify-content: center; padding: 14px 5px; }
    .main-content { margin-left: 65px; padding: 22px 15px; }
    .admin-profile span { display: none; }
    .filters input[type="text"] { min-width: 0; width: 100%; }
    .detail-grid { grid-template-columns: 1fr; }
}
</style>
</head>

<body>

<aside class="sidebar">
    <div class="brand">Tech<span>World.</span></div>

    <p class="menu-label">Main Menu</p>

    <a href="index.php"><i class="fa-solid fa-house"></i><span>Dashboard</span></a>
    <a href="products.php"><i class="fa-solid fa-box"></i><span>Products</span></a>
    <a href="categories.php"><i class="fa-solid fa-layer-group"></i><span>Categories</span></a>
    <a href="orders.php" class="active"><i class="fa-solid fa-cart-shopping"></i><span>Orders</span></a>
    <a href="users.php"><i class="fa-solid fa-users"></i><span>Customers</span></a>

    <div class="sidebar-bottom">
        <a href="../index.php"><i class="fa-solid fa-store"></i><span>Visit Store</span></a>
        <a href="../auth/logout.php"><i class="fa-solid fa-right-from-bracket"></i><span>Logout</span></a>
    </div>
</aside>

<main class="main-content">

    <header class="topbar">
        <div class="breadcrumb">
            Admin Panel / <strong>Orders</strong>
        </div>

        <div class="admin-profile">
            <div class="profile-avatar"><i class="fa-solid fa-user"></i></div>
            <span><?= e($adminName) ?></span>
        </div>
    </header>

    <section class="page-heading">
        <h1>Orders</h1>
        <p>Track purchases and update their status.</p>
    </section>

    <?php if ($flash): ?>
        <div class="alert alert-success">
            <i class="fa-solid fa-circle-check"></i> <?= e($flash) ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-error">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <!-- STATS -->
    <section class="stats-grid">
        <div class="stat-card">
            <p>Total Orders</p>
            <h2><?= number_format($totalOrders) ?></h2>
        </div>

        <div class="stat-card">
            <p>Pending Orders</p>
            <h2><?= number_format($pendingCount) ?></h2>
        </div>

        <div class="stat-card">
            <p>Revenue (excl. cancelled)</p>
            <h2><?= $revenue !== null ? 'KSh ' . number_format($revenue, 2) : '—' ?></h2>
        </div>
    </section>

    <!-- ORDER DETAILS -->
    <?php if ($viewId > 0): ?>
        <section class="panel">

            <?php if ($viewOrder): ?>

                <div class="panel-heading">
                    <h3>Order #<?= e($viewOrder['oid']) ?></h3>
                    <a href="orders.php<?= $filterQuery ? '?' . e($filterQuery) : '' ?>" class="close-link">
                        Close ✕
                    </a>
                </div>

                <div class="detail-grid">
                    <div class="detail-item">
                        <small>Customer</small>
                        <span><?= e($viewOrder['cname'] ?: 'Guest') ?></span>
                    </div>

                    <div class="detail-item">
                        <small>Email</small>
                        <span><?= e($viewOrder['cemail'] ?: '—') ?></span>
                    </div>

                    <div class="detail-item">
                        <small>Phone</small>
                        <span><?= e($viewOrder['ophone'] ?: '—') ?></span>
                    </div>

                    <div class="detail-item">
                        <small>Date</small>
                        <span><?= !empty($viewOrder['odate']) ? e(date('d M Y, H:i', strtotime($viewOrder['odate']))) : '—' ?></span>
                    </div>

                    <div class="detail-item">
                        <small>Payment</small>
                        <span><?= e($viewOrder['opayment'] ?: '—') ?></span>
                    </div>

                    <div class="detail-item">
                        <small>Status</small>
                        <?php $vs = strtolower((string)($viewOrder['ostatus'] ?? 'unknown')); ?>
                        <span class="status <?= e($vs) ?>"><?= e($vs) ?></span>
                    </div>

                    <?php if (!empty($viewOrder['oaddress'])): ?>
                        <div class="detail-item full">
                            <small>Delivery Address</small>
                            <span><?= nl2br(e($viewOrder['oaddress'])) ?></span>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($oStatus): ?>
                    <div class="actions" style="margin-bottom:24px">
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="action" value="status">
                            <input type="hidden" name="id" value="<?= (int)$viewOrder['oid'] ?>">
                            <input type="hidden" name="view" value="<?= (int)$viewOrder['oid'] ?>">

                            <select name="status">
                                <?php foreach ($statuses as $s): ?>
                                    <option value="<?= e($s) ?>" <?= $vs === strtolower($s) ? 'selected' : '' ?>>
                                        <?= e(ucfirst($s)) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>

                            <button type="submit" class="action-btn">
                                <i class="fa-solid fa-check"></i> Update Status
                            </button>
                        </form>
                    </div>
                <?php endif; ?>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Product</th>
                                <th>Qty</th>
                                <th>Unit Price</th>
                                <th>Subtotal</th>
                            </tr>
                        </thead>

                        <tbody>
                        <?php if (!empty($items)): ?>

                            <?php foreach ($items as $item): ?>
                                <tr>
                                    <td><?= e($item['item_name']) ?></td>
                                    <td><?= (int)$item['item_qty'] ?></td>
                                    <td><?= money($item['item_price']) ?></td>
                                    <td>
                                        <?= $item['item_price'] !== null
                                            ? money((float)$item['item_price'] * (int)$item['item_qty'])
                                            : '—' ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <tr class="items-total">
                                <td colspan="3" style="text-align:right">Order Total</td>
                                <td><?= money($viewOrder['ototal']) ?></td>
                            </tr>

                        <?php else: ?>

                            <tr>
                                <td colspan="4" class="empty">
                                    No item details found for this order.
                                </td>
                            </tr>

                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

            <?php else: ?>

                <div class="panel-heading">
                    <h3>Order not found</h3>
                    <a href="orders.php" class="close-link">Close ✕</a>
                </div>

            <?php endif; ?>

        </section>
    <?php endif; ?>

    <!-- ORDERS LIST -->
    <section class="panel">

        <div class="panel-heading">

            <div>
                <h3>All Orders</h3>
                <span class="count">Showing <?= count($orders) ?> (latest 100)</span>
            </div>

            <form method="GET" class="filters">
                <input type="text" name="q" value="<?= e($search) ?>"
                       placeholder="Search by order #, name or email">

                <?php if ($oStatus): ?>
                    <select name="status">
                        <option value="">All statuses</option>
                        <?php foreach ($statuses as $s): ?>
                            <option value="<?= e($s) ?>" <?= strtolower($statusFilter) === strtolower($s) ? 'selected' : '' ?>>
                                <?= e(ucfirst($s)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-magnifying-glass"></i> Search
                </button>

                <?php if ($search !== '' || $statusFilter !== ''): ?>
                    <a href="orders.php" class="btn btn-secondary">Clear</a>
                <?php endif; ?>
            </form>

        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Customer</th>
                        <th>Date</th>
                        <th>Amount</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>
                <?php if (!empty($orders)): ?>

                    <?php foreach ($orders as $order): ?>

                        <?php
                        $status    = strtolower((string)($order['ostatus'] ?? 'unknown'));
                        $viewLink  = 'orders.php?view=' . (int)$order['oid'] . ($filterQuery ? '&' . $filterQuery : '');
                        ?>

                        <tr class="<?= $viewId === (int)$order['oid'] ? 'active-row' : '' ?>">
                            <td><strong>#<?= e($order['oid']) ?></strong></td>

                            <td>
                                <div class="cust-name"><?= e($order['cname'] ?: 'Guest') ?></div>
                                <div class="muted"><?= e($order['cemail'] ?? '') ?></div>
                            </td>

                            <td>
                                <?= !empty($order['odate'])
                                    ? e(date('d M Y', strtotime($order['odate'])))
                                    : '<span class="muted">—</span>' ?>
                            </td>

                            <td><?= money($order['ototal']) ?></td>

                            <td><span class="status <?= e($status) ?>"><?= e($status) ?></span></td>

                            <td>
                                <div class="actions">

                                    <a href="<?= e($viewLink) ?>" class="action-btn">
                                        <i class="fa-solid fa-eye"></i> View
                                    </a>

                                    <?php if ($oStatus): ?>
                                        <form method="POST">
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                            <input type="hidden" name="action" value="status">
                                            <input type="hidden" name="id" value="<?= (int)$order['oid'] ?>">

                                            <select name="status">
                                                <?php foreach ($statuses as $s): ?>
                                                    <option value="<?= e($s) ?>" <?= $status === strtolower($s) ? 'selected' : '' ?>>
                                                        <?= e(ucfirst($s)) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>

                                            <button type="submit" class="action-btn">
                                                <i class="fa-solid fa-check"></i> Save
                                            </button>
                                        </form>
                                    <?php endif; ?>

                                </div>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="6" class="empty">
                            <i class="fa-solid fa-receipt"></i>
                            No orders found.
                        </td>
                    </tr>

                <?php endif; ?>
                </tbody>
            </table>
        </div>

    </section>

</main>

</body>
</html>