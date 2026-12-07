<?php
// api/fetch_ledger.php
// JSON endpoint consumed by Fetch API (assets/js/app.js) for live loan eligibility & log search
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth_guard.php';

if (empty($_SESSION['user_id']) || empty($_SESSION['coop_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized session.']);
    exit;
}

$coopId = (int)$_SESSION['coop_id'];
$action = $_GET['action'] ?? '';

if ($action === 'member_standing') {
    if (!is_staff_role($_SESSION['role'] ?? '')) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Staff or Admin role required.']);
        exit;
    }

    $memberId = (int)($_GET['member_id'] ?? 0);
    if ($memberId <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid member ID.']);
        exit;
    }

    $stmt = $conn->prepare("
        SELECT m.member_id,
               CONCAT(m.first_name, ' ', m.last_name) AS full_name,
               m.membership_status,
               COALESCE(SUM(sa.balance), 0) AS total_balance,
               COALESCE(SUM(sa.held_amount), 0) AS total_held,
               COALESCE(SUM(sa.balance - sa.held_amount), 0) AS available_savings,
               (
                   SELECT COUNT(*)
                   FROM Loans l
                   WHERE l.member_id = m.member_id
                     AND l.loan_status IN ('Delinquent', 'Defaulted')
               ) AS delinquent_loans,
               (
                   SELECT COUNT(*)
                   FROM Repayment_Schedules rs
                   INNER JOIN Loans l2 ON rs.loan_id = l2.loan_id
                   WHERE l2.member_id = m.member_id
                     AND rs.payment_status = 'Overdue'
               ) AS overdue_schedules
        FROM Members m
        LEFT JOIN Savings_Accounts sa ON m.member_id = sa.member_id
        WHERE m.member_id = ? AND m.coop_id = ?
        GROUP BY m.member_id, m.first_name, m.last_name, m.membership_status
    ");
    $stmt->bind_param('ii', $memberId, $coopId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        echo json_encode(['status' => 'error', 'message' => 'Member not found in cooperative.']);
        exit;
    }

    $avail = (float)$row['available_savings'];
    $maxLoan = $avail * 3;
    $hasDelinquency = ((int)$row['delinquent_loans'] > 0 || (int)$row['overdue_schedules'] > 0);
    $isActive = ($row['membership_status'] === 'Active');
    $eligible = ($isActive && !$hasDelinquency && $avail > 0);

    $reason = $row['membership_status'];
    if (!$isActive) {
        $reason = $row['membership_status'];
    } elseif ($hasDelinquency) {
        $reason = 'Delinquent / Overdue Loan';
    } elseif ($avail <= 0) {
        $reason = 'No Available Savings';
    }

    echo json_encode([
        'status' => 'success',
        'member' => [
            'member_id' => (int)$row['member_id'],
            'full_name' => $row['full_name'],
            'membership_status' => $reason,
            'total_balance' => number_format((float)$row['total_balance'], 2),
            'total_held' => number_format((float)$row['total_held'], 2),
            'available_savings' => number_format($avail, 2),
            'max_loanable' => number_format($maxLoan, 2),
            'eligible' => $eligible
        ]
    ]);
    exit;
}

if ($action === 'search_logs') {
    if (!is_staff_role($_SESSION['role'] ?? '')) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Staff or Admin role required.']);
        exit;
    }

    $q = trim($_GET['q'] ?? '');
    $like = '%' . $q . '%';

    $stmt = $conn->prepare("
        SELECT tl.transaction_id, tl.transaction_type, tl.amount, tl.status,
               tl.remarks, tl.transaction_date,
               COALESCE(CONCAT(m.first_name, ' ', m.last_name), 'N/A') AS member_name
        FROM Transaction_Logs tl
        LEFT JOIN Members m ON tl.member_id = m.member_id
        WHERE tl.coop_id = ?
          AND (
              tl.transaction_type LIKE ?
              OR tl.status LIKE ?
              OR tl.remarks LIKE ?
              OR CONCAT(m.first_name, ' ', m.last_name) LIKE ?
          )
        ORDER BY tl.transaction_date DESC, tl.transaction_id DESC
        LIMIT 30
    ");
    $stmt->bind_param('issss', $coopId, $like, $like, $like, $like);
    $stmt->execute();
    $logs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    echo json_encode(['status' => 'success', 'logs' => $logs]);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Unknown API action.']);