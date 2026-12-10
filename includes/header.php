<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$current_page = basename($_SERVER['PHP_SELF']);
$logged_in = isset($_SESSION['user_id']);
$role = $_SESSION['role'] ?? '';
$coop_name = $_SESSION['coop_name'] ?? '';
$join_code = $_SESSION['join_code'] ?? '';
$username = $_SESSION['username'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo isset($page_title) ? e($page_title) . ' | C-kapSave' : 'C-kapSave'; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=midnight">
</head>
<body>
<header class="app-navbar">
    <div class="container d-flex flex-wrap justify-content-between align-items-center py-3 gap-2">
        <div class="d-flex align-items-center gap-3">
            <a href="index.php" class="brand-logo">C-kapSave</a>
            <?php if ($logged_in && !empty($coop_name)): ?>
                <span class="coop-pill"><?php echo e($coop_name); ?></span>
                <?php if (is_staff_role($role) && !empty($join_code)): ?>
                    <span class="code-pill" title="Cooperative Invite Code">Code: <?php echo e($join_code); ?></span>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <nav class="d-flex flex-wrap align-items-center gap-2">
            <?php if ($logged_in): ?>
                <?php if (!empty($_SESSION['coop_id'])): ?>
                    <?php if ($role === 'Member'): ?>
                        <a href="member_dashboard.php" class="nav-link-item <?php echo $current_page === 'member_dashboard.php' ? 'active' : ''; ?>">My Ledger</a>
                    <?php else: ?>
                        <a href="admin_dashboard.php" class="nav-link-item <?php echo $current_page === 'admin_dashboard.php' ? 'active' : ''; ?>">Reports Dashboard</a>
                        <a href="staff_transactions.php" class="nav-link-item <?php echo $current_page === 'staff_transactions.php' ? 'active' : ''; ?>">Counter Desk</a>
                        <a href="manage_roles.php" class="nav-link-item <?php echo $current_page === 'manage_roles.php' ? 'active' : ''; ?>">Members &amp; Roles</a>
                        <?php if (!empty($_SESSION['member_id'])): ?>
                            <a href="member_dashboard.php" class="nav-link-item <?php echo $current_page === 'member_dashboard.php' ? 'active' : ''; ?>">Personal Passbook</a>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
                <span class="user-pill"><?php echo e($username); ?> (<?php echo e($role); ?>)</span>
                <a href="logout.php" class="btn btn-sm btn-outline-light">Logout</a>
            <?php else: ?>
                <a href="login.php" class="nav-link-item <?php echo $current_page === 'login.php' ? 'active' : ''; ?>">Login</a>
                <a href="register.php" class="btn btn-sm btn-mint">Register</a>
            <?php endif; ?>
        </nav>
    </div>
</header>
<main class="container py-4">