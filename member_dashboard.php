<?php
require_once 'config/db.php';
require_once 'includes/auth_guard.php';

require_coop();

$coop_id = (int)$_SESSION['coop_id'];
$member_id = (int)($_SESSION['member_id'] ?? 0);

if ($member_id <= 0) {
    header("Location: admin_dashboard.php");
    exit;
}

// 1. Fetch Member Profile
$m_stmt = $conn->prepare("SELECT * FROM Members WHERE member_id = ? AND coop_id = ?");
$m_stmt->bind_param("ii", $member_id, $coop_id);
$m_stmt->execute();
$member = $m_stmt->get_result()->fetch_assoc();
$m_stmt->close();

if (!$member) {
    die("Member record not found in this cooperative.");
}

// 2. Fetch Savings Accounts & Totals
$sa_stmt = $conn->prepare(
    "SELECT savings_id, account_type, balance, held_amount, (balance - held_amount) AS available_balance, date_opened, account_status
     FROM Savings_Accounts
     WHERE member_id = ? AND coop_id = ?
     ORDER BY savings_id ASC"
);
$sa_stmt->bind_param("ii", $member_id, $coop_id);
$sa_stmt->execute();
$savings_rows = $sa_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$sa_stmt->close();

$total_balance = 0.00;
$total_held = 0.00;
$regular_available = 0.00;

foreach ($savings_rows as $sa) {
    $total_balance += (float)$sa['balance'];
    $total_held += (float)$sa['held_amount'];
    if ($sa['account_type'] === 'Regular Savings' && $sa['account_status'] === 'Active') {
        $regular_available += (float)$sa['available_balance'];
    }
}
$total_available = $total_balance - $total_held;

// 3. Fetch Member Loans from vw_loan_balance + Rejected/Pending loans
$loans_stmt = $conn->prepare(
    "SELECT l.loan_id, l.loan_type, l.purpose, l.principal_amount, l.interest_rate, l.term_months,
            l.application_date, l.loan_status,
            v.total_payable, v.total_paid, v.outstanding_balance,
            v.total_installments, v.installments_paid, v.overdue_installments, v.overdue_amount, v.oldest_unsettled_due_date
     FROM Loans l
     LEFT JOIN vw_loan_balance v ON v.loan_id = l.loan_id
     WHERE l.member_id = ? AND l.coop_id = ?
     ORDER BY l.loan_id DESC"
);
$loans_stmt->bind_param("ii", $member_id, $coop_id);
$loans_stmt->execute();
$loan_rows = $loans_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$loans_stmt->close();

$has_delinquent = false;
foreach ($loan_rows as $lr) {
    if ($lr['loan_status'] === 'Delinquent') {
        $has_delinquent = true;
        break;
    }
}

// Compute 3x Borrowing Eligibility (Business Rules 1, 3, 4)
$is_eligible = true;
$ineligible_reason = "";
if ($member['membership_status'] !== 'Active') {
    $is_eligible = false;
    $ineligible_reason = "Membership is " . $member['membership_status'];
} elseif ($has_delinquent) {
    $is_eligible = false;
    $ineligible_reason = "Delinquent loan on record";
} elseif ($regular_available <= 0) {
    $is_eligible = false;
    $ineligible_reason = "No available Regular Savings";
}
$max_borrowable = $is_eligible ? ($regular_available * 3) : 0.00;

// 4. Optional Selected Loan Repayment Schedule
$selected_loan_id = isset($_GET['loan_id']) ? (int)$_GET['loan_id'] : 0;
$schedule_rows = [];
if ($selected_loan_id > 0) {
    $sch_stmt = $conn->prepare(
        "SELECT rs.*
         FROM Repayment_Schedules rs
         INNER JOIN Loans l ON l.loan_id = rs.loan_id
         WHERE rs.loan_id = ? AND l.member_id = ? AND l.coop_id = ?
         ORDER BY rs.installment_no ASC"
    );
    $sch_stmt->bind_param("iii", $selected_loan_id, $member_id, $coop_id);
    $sch_stmt->execute();
    $schedule_rows = $sch_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $sch_stmt->close();
}

// 5. Fetch Member Transaction History
$log_stmt = $conn->prepare(
    "SELECT tl.reference_no, tl.transaction_type, tl.amount, tl.transaction_date, tl.remarks
     FROM Transaction_Logs tl
     LEFT JOIN Savings_Accounts sa ON sa.savings_id = tl.savings_id
     LEFT JOIN Loans l ON l.loan_id = tl.loan_id
     WHERE tl.coop_id = ? AND (sa.member_id = ? OR l.member_id = ?)
     ORDER BY tl.transaction_date DESC, tl.transaction_id DESC
     LIMIT 30"
);
$log_stmt->bind_param("iii", $coop_id, $member_id, $member_id);
$log_stmt->execute();
$logs = $log_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$log_stmt->close();

$page_title = "Member Digital Passbook";
include 'includes/header.php';
?>

<!-- Member Standing Banner -->
<div class="surface-card mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <div class="small text-muted mono">MEMBER ID #<?php echo str_pad((string)$member['member_id'], 4, '0', STR_PAD_LEFT); ?> &bull; Joined <?php echo e($member['date_joined']); ?></div>
            <h1 class="h4 fw-bold mb-1"><?php echo e($member['first_name'] . ' ' . ($member['middle_name'] ? $member['middle_name'] . ' ' : '') . $member['last_name']); ?></h1>
            <div class="small text-muted"><?php echo e($member['address']); ?> &bull; <?php echo e($member['contact_no']); ?></div>
        </div>
        <div class="text-md-end">
            <?php
            $m_badge = 'badge-mint';
            if ($member['membership_status'] === 'Inactive') $m_badge = 'badge-warning';
            if ($member['membership_status'] === 'Suspended') $m_badge = 'badge-danger';
            ?>
            <span class="status-badge <?php echo $m_badge; ?>"><?php echo e($member['membership_status']); ?> Member</span>
            <div class="small text-muted mt-1">Read-Only Digital Ledger (Visit counter for deposits/withdrawals)</div>
        </div>
    </div>
</div>

<!-- 4 Summary Stat Cards -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-lg-3">
        <div class="stat-card">
            <div class="stat-label">Total Savings Balance</div>
            <div class="stat-value"><?php echo peso($total_balance); ?></div>
            <div class="small text-muted mt-1">Across all active accounts</div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="stat-card danger">
            <div class="stat-label">Held Loan Collateral</div>
            <div class="stat-value"><?php echo peso($total_held); ?></div>
            <div class="small text-muted mt-1">Locked until loan payoff</div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="stat-card mint">
            <div class="stat-label">Available Withdrawable</div>
            <div class="stat-value"><?php echo peso($total_available); ?></div>
            <div class="small text-muted mt-1">Balance minus held collateral</div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="stat-card <?php echo $is_eligible ? 'mint' : 'danger'; ?>">
            <div class="stat-label">Max Loan Limit (3x Rule)</div>
            <?php if ($is_eligible): ?>
                <div class="stat-value text-success"><?php echo peso($max_borrowable); ?></div>
                <div class="small text-muted mt-1">Eligible to apply at counter</div>
            <?php else: ?>
                <div class="stat-value text-danger">Ineligible</div>
                <div class="small text-danger mt-1"><?php echo e($ineligible_reason); ?></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- My Savings Accounts -->
<div class="surface-card mb-4">
    <h2 class="h5 fw-bold mb-3">My Savings Accounts</h2>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Account ID</th>
                    <th>Account Type</th>
                    <th>Total Balance</th>
                    <th>Held Collateral</th>
                    <th>Available Balance</th>
                    <th>Date Opened</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($savings_rows)): ?>
                    <tr><td colspan="7" class="text-center text-muted py-3">No savings accounts found.</td></tr>
                <?php else: ?>
                    <?php foreach ($savings_rows as $sa): ?>
                        <tr>
                            <td class="mono">#<?php echo (int)$sa['savings_id']; ?></td>
                            <td class="fw-semibold"><?php echo e($sa['account_type']); ?></td>
                            <td class="mono"><?php echo peso($sa['balance']); ?></td>
                            <td class="mono text-danger"><?php echo peso($sa['held_amount']); ?></td>
                            <td class="mono fw-bold text-success"><?php echo peso($sa['available_balance']); ?></td>
                            <td><?php echo e($sa['date_opened']); ?></td>
                            <td><span class="status-badge <?php echo $sa['account_status'] === 'Active' ? 'badge-mint' : 'badge-warning'; ?>"><?php echo e($sa['account_status']); ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- My Loans & Repayment Schedules -->
<div class="surface-card mb-4">
    <h2 class="h5 fw-bold mb-3">My Loans &amp; Repayment Standing</h2>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Loan ID</th>
                    <th>Type</th>
                    <th>Principal</th>
                    <th>Total Payable</th>
                    <th>Total Paid</th>
                    <th>Outstanding</th>
                    <th>Overdue</th>
                    <th>Status</th>
                    <th>Schedule</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($loan_rows)): ?>
                    <tr><td colspan="9" class="text-center text-muted py-3">You have no loan records yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($loan_rows as $lr): ?>
                        <?php
                        $l_badge = 'badge-violet';
                        if ($lr['loan_status'] === 'Fully Paid') $l_badge = 'badge-mint';
                        if ($lr['loan_status'] === 'Delinquent' || $lr['loan_status'] === 'Rejected') $l_badge = 'badge-danger';
                        if ($lr['loan_status'] === 'Pending') $l_badge = 'badge-warning';
                        ?>
                        <tr>
                            <td class="mono">#<?php echo (int)$lr['loan_id']; ?></td>
                            <td><?php echo e($lr['loan_type']); ?></td>
                            <td class="mono"><?php echo peso($lr['principal_amount']); ?></td>
                            <td class="mono"><?php echo $lr['total_payable'] !== null ? peso($lr['total_payable']) : '&mdash;'; ?></td>
                            <td class="mono"><?php echo $lr['total_paid'] !== null ? peso($lr['total_paid']) : '&mdash;'; ?></td>
                            <td class="mono fw-bold"><?php echo $lr['outstanding_balance'] !== null ? peso($lr['outstanding_balance']) : '&mdash;'; ?></td>
                            <td>
                                <?php if ((int)$lr['overdue_installments'] > 0): ?>
                                    <span class="text-danger fw-bold mono"><?php echo (int)$lr['overdue_installments']; ?> (<?php echo peso($lr['overdue_amount']); ?>)</span>
                                <?php else: ?>
                                    <span class="text-muted">0</span>
                                <?php endif; ?>
                            </td>
                            <td><span class="status-badge <?php echo $l_badge; ?>"><?php echo e($lr['loan_status']); ?></span></td>
                            <td>
                                <?php if ($lr['total_installments'] > 0): ?>
                                    <a href="member_dashboard.php?loan_id=<?php echo (int)$lr['loan_id']; ?>#scheduleSection" class="btn btn-sm btn-outline-secondary">View (<?php echo (int)$lr['installments_paid'] . '/' . (int)$lr['total_installments']; ?>)</a>
                                <?php else: ?>
                                    <span class="small text-muted">N/A</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if (!empty($schedule_rows)): ?>
        <div id="scheduleSection" class="mt-4 pt-3 border-top">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h3 class="h6 fw-bold mb-0">Installment Schedule for Loan #<?php echo $selected_loan_id; ?></h3>
                <a href="member_dashboard.php" class="small text-decoration-none">Close Schedule</a>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered align-middle mb-0">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Due Date</th>
                            <th>Principal Due</th>
                            <th>Interest Due</th>
                            <th>Total Due</th>
                            <th>Amount Paid</th>
                            <th>Date Paid</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($schedule_rows as $s): ?>
                            <?php
                            $s_badge = 'badge-warning';
                            if ($s['payment_status'] === 'Paid') $s_badge = 'badge-mint';
                            if ($s['payment_status'] === 'Overdue') $s_badge = 'badge-danger';
                            $tot_due = (float)$s['principal_due'] + (float)$s['interest_due'];
                            ?>
                            <tr>
                                <td class="mono"><?php echo (int)$s['installment_no']; ?></td>
                                <td><?php echo e($s['due_date']); ?></td>
                                <td class="mono"><?php echo peso($s['principal_due']); ?></td>
                                <td class="mono"><?php echo peso($s['interest_due']); ?></td>
                                <td class="mono fw-semibold"><?php echo peso($tot_due); ?></td>
                                <td class="mono"><?php echo peso($s['amount_paid']); ?></td>
                                <td><?php echo $s['date_paid'] ? e($s['date_paid']) : '&mdash;'; ?></td>
                                <td><span class="status-badge <?php echo $s_badge; ?>"><?php echo e($s['payment_status']); ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Recent Ledger Activity -->
<div class="surface-card">
    <h2 class="h5 fw-bold mb-3">Recent Ledger Activity (Immutable Audit Trail)</h2>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Reference No.</th>
                    <th>Type</th>
                    <th>Amount</th>
                    <th>Date &amp; Time</th>
                    <th>Remarks</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr><td colspan="5" class="text-center text-muted py-3">No transactions recorded yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($logs as $lg): ?>
                        <tr>
                            <td class="mono"><?php echo e($lg['reference_no']); ?></td>
                            <td><span class="status-badge badge-violet"><?php echo e($lg['transaction_type']); ?></span></td>
                            <td class="mono fw-bold"><?php echo peso($lg['amount']); ?></td>
                            <td><?php echo e($lg['transaction_date']); ?></td>
                            <td><?php echo e($lg['remarks'] ?? ''); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include 'includes/footer.php'; ?>