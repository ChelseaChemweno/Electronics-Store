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

function getColumns($conn, $table) {
    $columns = [];
    $result  = $conn->query("SHOW COLUMNS FROM `$table`");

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

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ======================================
// DETECT USER TABLE COLUMNS
// ======================================

$userColumns = getColumns($conn, 'users');

$idCol    = findColumn($userColumns, ['id', 'user_id']);
$nameCol  = findColumn($userColumns, ['full_name', 'name', 'username']);
$emailCol = findColumn($userColumns, ['email']);
$phoneCol = findColumn($userColumns, ['phone', 'phone_number', 'mobile']);
$roleCol  = findColumn($userColumns, ['role', 'user_role']);
$dateCol  = findColumn($userColumns, ['created_at', 'registered_at', 'date_created']);

if (!$idCol) {
    die("The users table must have an id column.");
}

// ======================================
// AVAILABLE ROLES
// ======================================

$roles = ['admin', 'customer'];

if ($roleCol) {
    $type = $userColumns[$roleCol]['Type'] ?? '';

    if (stripos($type, 'enum(') === 0) {
        preg_match_all("/'([^']+)'/", $type, $matches);
        if (!empty($matches[1])) {
            $roles = $matches[1];
        }
    } else {
        $res = $conn->query("SELECT DISTINCT `$roleCol` AS r FROM users WHERE `$roleCol` IS NOT NULL AND `$roleCol` != ''");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $roles[] = $r['r'];
            }
        }
        $roles = array_values(array_unique($roles));
    }
}

$currentUserId = (int)$_SESSION['user_id'];
$errors        = [];

function countAdmins($conn, $roleCol) {
    if (!$roleCol) {
        return 0;
    }
    $res = $conn->query("SELECT COUNT(*) AS total FROM users WHERE `$roleCol` = 'admin'");
    return $res ? (int)$res->fetch_assoc()['total'] : 0;
}

// ======================================
// HANDLE ACTIONS
// ======================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $errors[] = "Invalid form submission. Please try again.";
    } else {

        $action   = $_POST['action'] ?? '';
        $targetId = (int)($_POST['id'] ?? 0);

        // Load target user
        $stmt = $conn->prepare("SELECT * FROM users WHERE `$idCol` = ?");
        $stmt->bind_param("i", $targetId);
        $stmt->execute();
        $target = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$target) {
            $errors[] = "User not found.";
        } else {

            $targetRole = $roleCol ? ($target[$roleCol] ?? '') : '';

            // ---------- CHANGE ROLE ----------
            if ($action === 'role' && $roleCol) {

                $newRole = $_POST['role'] ?? '';

                if (!in_array($newRole, $roles, true)) {
                    $errors[] = "Invalid role selected.";
                } elseif ($targetId === $currentUserId) {
                    $errors[] = "You cannot change your own role.";
                } elseif ($targetRole === 'admin' && $newRole !== 'admin' && countAdmins($conn, $roleCol) <= 1) {
                    $errors[] = "You cannot demote the last remaining admin.";
                } else {
                    $stmt = $conn->prepare("UPDATE users SET `$roleCol` = ? WHERE `$idCol` = ?");
                    $stmt->bind_param("si", $newRole, $targetId);

                    if ($stmt->execute()) {
                        $stmt->close();
                        header("Location: users.php?msg=role");
                        exit();
                    }

                    $errors[] = "Database error: " . $stmt->error;
                    $stmt->close();
                }
            }

            // ---------- DELETE ----------
            if ($action === 'delete') {

                if ($targetId === $currentUserId) {
                    $errors[] = "You cannot delete your own account.";
                } elseif ($targetRole === 'admin' && countAdmins($conn, $roleCol) <= 1) {
                    $errors[] = "You cannot delete the last remaining admin.";
                } else {
                    try {
                        $stmt = $conn->prepare("DELETE FROM users WHERE `$idCol` = ?");
                        $stmt->bind_param("i", $targetId);
                        $stmt->execute();
                        $stmt->close();

                        header("Location: users.php?msg=deleted");
                        exit();
                    } catch (mysqli_sql_exception $ex) {
                        $errors[] = "This user cannot be deleted because they have related records (such as orders).";
                    }
                }
            }
        }
    }
}

// ======================================
// SEARCH + FILTER
// ======================================

$search     = trim($_GET['q'] ?? '');
$roleFilter = $_GET['role'] ?? '';

$where  = [];
$types  = '';
$params = [];

if ($search !== '') {
    $like  = '%' . $search . '%';
    $parts = [];

    if ($nameCol) {
        $parts[] = "`$nameCol` LIKE ?";
        $types  .= 's';
        $params[] = $like;
    }

    if ($emailCol) {
        $parts[] = "`$emailCol` LIKE ?";
        $types  .= 's';
        $params[] = $like;
    }

    if ($parts) {
        $where[] = '(' . implode(' OR ', $parts) . ')';
    }
}

if ($roleCol && $roleFilter !== '' && in_array($roleFilter, $roles, true)) {
    $where[]  = "`$roleCol` = ?";
    $types   .= 's';
    $params[] = $roleFilter;
}

$select = "`$idCol` AS uid";
$select .= $nameCol  ? ", `$nameCol` AS uname"   : ", NULL AS uname";
$select .= $emailCol ? ", `$emailCol` AS uemail" : ", NULL AS uemail";
$select .= $phoneCol ? ", `$phoneCol` AS uphone" : ", NULL AS uphone";
$select .= $roleCol  ? ", `$roleCol` AS urole"   : ", NULL AS urole";
$select .= $dateCol  ? ", `$dateCol` AS udate"   : ", NULL AS udate";

$sql = "SELECT $select FROM users";

if ($where) {
    $sql .= " WHERE " . implode(' AND ', $where);
}

$sql .= " ORDER BY `$idCol` DESC";

$stmt = $conn->prepare($sql);

if ($params) {
    $stmt->bind_param($types, ...$params);
}

$stmt->execute();
$users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$messages = [
    'role'    => 'User role updated successfully.',
    'deleted' => 'User deleted successfully.',
];

$flash     = $messages[$_GET['msg'] ?? ''] ?? '';
$adminName = $_SESSION['full_name'] ?? 'Administrator';

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>TechWorld | Customers</title>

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

/* PANEL */
.panel {
    background: white; border: 1px solid var(--border);
    border-radius: 12px; padding: 23px; min-width: 0;
}
.panel-heading {
    display: flex; align-items: center; justify-content: space-between;
    gap: 16px; margin-bottom: 21px; flex-wrap: wrap;
}
.panel-heading h3 { font-size: 15px; }
.count { color: var(--muted); font-size: 11px; }

/* FILTERS */
.filters { display: flex; gap: 10px; flex-wrap: wrap; }

.filters input[type="text"],
.filters select {
    padding: 10px 13px; font: inherit; font-size: 12px;
    border: 1px solid #e3e0d8; border-radius: 8px; background: #fcfbf9;
    color: var(--dark);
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

.user-cell { display: flex; align-items: center; gap: 12px; }
.user-avatar {
    width: 34px; height: 34px; border-radius: 50%; background: #e8dfcf; color: #806e5e;
    display: grid; place-items: center; font-size: 12px; font-weight: 700; flex-shrink: 0;
}
.user-name { font-weight: 600; }
.you { color: var(--gold-dark); font-size: 10px; font-weight: 600; margin-left: 6px; }

.badge {
    padding: 6px 10px; border-radius: 20px; font-size: 10px; font-weight: 600;
    text-transform: capitalize; background: #f3efe7; color: #806e5e;
}
.badge.admin { background: #f9f1df; color: #a17a31; }

.actions { display: flex; gap: 8px; align-items: center; }
.actions form { display: flex; gap: 6px; align-items: center; }

.actions select {
    padding: 7px 9px; font: inherit; font-size: 11px;
    border: 1px solid #e3e0d8; border-radius: 7px; background: #fcfbf9; color: var(--dark);
}

.action-btn {
    display: inline-flex; align-items: center; gap: 6px; font-size: 11px; font-weight: 650;
    padding: 8px 12px; border-radius: 7px; background: #f8f6f2;
    border: 1px solid #f0ede6; cursor: pointer; transition: .2s; font-family: inherit;
}
.save-btn { color: var(--gold-dark); }
.save-btn:hover { border-color: var(--gold); background: #f4f0e7; }
.delete-btn { color: var(--red); }
.delete-btn:hover { border-color: #e6bdb5; background: #faeae7; }

.muted { color: var(--muted); }

.empty { color: var(--muted); padding: 40px 10px; text-align: center; }
.empty i { font-size: 28px; color: #d6c6a5; display: block; margin-bottom: 12px; }

@media (max-width: 700px) {
    .sidebar { width: 65px; padding: 22px 8px; }
    .brand { font-size: 0; padding: 0 8px 35px; }
    .brand span { font-size: 19px; }
    .menu-label, .sidebar a span { display: none; }
    .sidebar a { justify-content: center; padding: 14px 5px; }
    .main-content { margin-left: 65px; padding: 22px 15px; }
    .admin-profile span { display: none; }
    .filters input[type="text"] { min-width: 0; width: 100%; }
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
    <a href="orders.php"><i class="fa-solid fa-cart-shopping"></i><span>Orders</span></a>
    <a href="users.php" class="active"><i class="fa-solid fa-users"></i><span>Customers</span></a>

    <div class="sidebar-bottom">
        <a href="../index.php"><i class="fa-solid fa-store"></i><span>Visit Store</span></a>
        <a href="../auth/logout.php"><i class="fa-solid fa-right-from-bracket"></i><span>Logout</span></a>
    </div>
</aside>

<main class="main-content">

    <header class="topbar">
        <div class="breadcrumb">
            Admin Panel / <strong>Customers</strong>
        </div>

        <div class="admin-profile">
            <div class="profile-avatar"><i class="fa-solid fa-user"></i></div>
            <span><?= e($adminName) ?></span>
        </div>
    </header>

    <section class="page-heading">
        <h1>Customers</h1>
        <p>View and manage registered accounts.</p>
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

    <section class="panel">

        <div class="panel-heading">

            <div>
                <h3>All Users</h3>
                <span class="count"><?= count($users) ?> shown</span>
            </div>

            <form method="GET" class="filters">
                <input type="text" name="q" value="<?= e($search) ?>"
                       placeholder="Search by name or email">

                <?php if ($roleCol): ?>
                    <select name="role">
                        <option value="">All roles</option>
                        <?php foreach ($roles as $r): ?>
                            <option value="<?= e($r) ?>" <?= $roleFilter === $r ? 'selected' : '' ?>>
                                <?= e(ucfirst($r)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-magnifying-glass"></i> Search
                </button>

                <?php if ($search !== '' || $roleFilter !== ''): ?>
                    <a href="users.php" class="btn btn-secondary">Clear</a>
                <?php endif; ?>
            </form>

        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>User</th>
                        <th>Phone</th>
                        <th>Role</th>
                        <th>Joined</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>
                <?php if (!empty($users)): ?>

                    <?php foreach ($users as $user): ?>

                        <?php
                        $isSelf   = (int)$user['uid'] === $currentUserId;
                        $display  = $user['uname'] ?: ($user['uemail'] ?: 'User #' . $user['uid']);
                        $initial  = strtoupper(mb_substr($display, 0, 1));
                        $userRole = (string)($user['urole'] ?? '');
                        ?>

                        <tr>
                            <td>
                                <div class="user-cell">
                                    <div class="user-avatar"><?= e($initial) ?></div>
                                    <div>
                                        <div class="user-name">
                                            <?= e($display) ?>
                                            <?php if ($isSelf): ?><span class="you">(You)</span><?php endif; ?>
                                        </div>
                                        <div class="muted"><?= e($user['uemail'] ?? '') ?></div>
                                    </div>
                                </div>
                            </td>

                            <td><?= !empty($user['uphone']) ? e($user['uphone']) : '<span class="muted">—</span>' ?></td>

                            <td>
                                <?php if ($roleCol): ?>
                                    <span class="badge <?= $userRole === 'admin' ? 'admin' : '' ?>">
                                        <?= e($userRole ?: 'none') ?>
                                    </span>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= !empty($user['udate'])
                                    ? e(date('d M Y', strtotime($user['udate'])))
                                    : '<span class="muted">—</span>' ?>
                            </td>

                            <td>
                                <?php if ($isSelf): ?>
                                    <span class="muted">Current account</span>
                                <?php else: ?>
                                    <div class="actions">

                                        <?php if ($roleCol): ?>
                                            <form method="POST">
                                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                                <input type="hidden" name="action" value="role">
                                                <input type="hidden" name="id" value="<?= (int)$user['uid'] ?>">

                                                <select name="role">
                                                    <?php foreach ($roles as $r): ?>
                                                        <option value="<?= e($r) ?>" <?= $userRole === $r ? 'selected' : '' ?>>
                                                            <?= e(ucfirst($r)) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>

                                                <button type="submit" class="action-btn save-btn">
                                                    <i class="fa-solid fa-check"></i> Save
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                        <form method="POST"
                                              onsubmit="return confirm('Delete this user? This cannot be undone.');">
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= (int)$user['uid'] ?>">

                                            <button type="submit" class="action-btn delete-btn">
                                                <i class="fa-solid fa-trash"></i> Delete
                                            </button>
                                        </form>

                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="5" class="empty">
                            <i class="fa-solid fa-user-slash"></i>
                            No users found.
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