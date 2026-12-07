<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function peso($amount) {
    return '₱' . number_format((float)$amount, 2);
}

function is_staff_role($role) {
    return in_array($role, ['Admin', 'Staff', 'Loan Officer', 'Teller', 'Auditor'], true);
}

function require_login() {
    if (!isset($_SESSION['user_id'])) {
        header("Location: login.php");
        exit;
    }
}

function require_coop() {
    require_login();
    if (empty($_SESSION['coop_id'])) {
        header("Location: coop_setup.php");
        exit;
    }
}

function require_staff_or_admin() {
    require_coop();
    if (!is_staff_role($_SESSION['role'] ?? '')) {
        header("Location: member_dashboard.php");
        exit;
    }
}

function require_admin() {
    require_coop();
    if (($_SESSION['role'] ?? '') !== 'Admin') {
        header("Location: admin_dashboard.php");
        exit;
    }
}
?>