<?php
require_once 'includes/auth_guard.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

if (empty($_SESSION['coop_id'])) {
    header("Location: coop_setup.php");
    exit;
}

if (($_SESSION['role'] ?? '') === 'Member') {
    header("Location: member_dashboard.php");
    exit;
}

header("Location: admin_dashboard.php");
exit;
?>