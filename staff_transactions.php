<?php
require_once 'config/db.php';
require_once 'includes/auth_guard.php';

require_staff_or_admin();

$coop_id = (int)$_SESSION['coop_id'];
$user_id = (int)$_SESSION['user_id'];
$role = $_SESSION['role'];
$is_auditor = ($role === 'Auditor');

$alert_type = '';
$alert_msg = '';

function make_ref($prefix) {
    return $prefix . '-' . date('Y') . '-' . random_int(1000, 9999);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$is_auditor) {
    $action = $_POST['action'] ?? '';

    // 1. SAVINGS DEPOSIT
    if ($action === 'deposit') {
        $savings_id = (int)($_POST['savings_id'] ?? 0);
        $amount = (float)($_POST['amount'] ?? 0);
        $ref_no = trim($_POST['reference_no'] ?? make_ref('DEP'));
        $remarks = trim($_POST['remarks'] ?? 'Over-the-counter deposit');

        if ($savings_id <= 0 || $amount <= 0) {
            $alert_type = 'danger';
            $alert_msg = 'Please select a valid savings account and enter an amount greater than zero.';
        } else {
            // Verify savings account belongs to active coop and is Active
            $chk = $conn->prepare("SELECT account_status FROM Savings_Accounts WHERE savings_id = ? AND coop_id = ?");
            $chk->bind_param("ii", $savings_id, $coop_id);
            $chk->execute();
            $sa = $chk->get_result()->fetch_assoc();
            $chk->close();

            if (!$sa || $sa['account_status'] !== 'Active') {
                $alert_type = 'danger';
                $alert_msg = 'Deposits can only be posted to Active savings accounts in your cooperative.';
            } else {
                $conn->begin_transaction();
                try {
                    $upd = $conn->prepare("UPDATE Savings_Accounts SET balance = balance + ? WHERE savings_id = ? AND coop_id = ?");
                    $upd->bind_param("dii", $amount, $savings_id, $coop_id);
                    $upd->execute();
                    $upd->close();

                    $log = $conn->prepare(
                        "INSERT INTO Transaction_Logs (coop_id, reference_no, transaction_type, savings_id, loan_id, schedule_id, amount, recorded_by, remarks)
                         VALUES (?, ?, 'Deposit', ?, NULL, NULL, ?, ?, ?)"
                    );
                    $log->bind_param("isidis", $coop_id, $ref_no, $savings_id, $amount, $user_id, $remarks);
                    $log->execute();
                    $log->close();

                    $conn->commit();
                    $alert_type = 'success';
                    $alert_msg = 'Deposit of ' . peso($amount) . ' recorded under Ref #' . $ref_no . '.';
                } catch (Exception $ex) {
                    $conn->rollback();
                    $alert_type = 'danger';
                    $alert_msg = 'Deposit failed: ' . $ex->getMessage();
                }
            }
        }
    }

    // 2. SAVINGS WITHDRAWAL (Via Stored Procedure sp_withdraw_savings)
    elseif ($action === 'withdrawal') {
        $savings_id = (int)($_POST['savings_id'] ?? 0);
        $amount = (float)($_POST['amount'] ?? 0);
        $ref_no = trim($_POST['reference_no'] ?? make_ref('WDL'));

        // Verify ownership in this coop first
        $chk = $conn->prepare("SELECT savings_id FROM Savings_Accounts WHERE savings_id = ? AND coop_id = ?");
        $chk->bind_param("ii", $savings_id, $coop_id);
        $chk->execute();
        $valid_acct = $chk->get_result()->num_rows > 0;
        $chk->close();

        if (!$valid_acct) {
            $alert_type = 'danger';
            $alert_msg = 'Invalid savings account selected.';
        } else {
            $stmt = $conn->prepare("CALL sp_withdraw_savings(?, ?, ?, ?)");
            $stmt->bind_param("idis", $savings_id, $amount, $user_id, $ref_no);
            $stmt->execute();
            $res = $stmt->get_result();
            $sp_row = $res ? $res->fetch_assoc() : null;
            $stmt->close();

            // Clear any remaining stored procedure result sets
            while ($conn->more_results() && $conn->next_result()) {
                $extra = $conn->use_result();
                if ($extra instanceof mysqli_result) $extra->free();
            }

            if ($sp_row && ($sp_row['status'] ?? '') === 'success') {
                $alert_type = 'success';
                $alert_msg = $sp_row['message'] . ' (' . peso($amount) . ' | Ref #' . $ref_no . ')';
            } else {
                $alert_type = 'danger';
                $alert_msg = $sp_row['message'] ?? 'Withdrawal failed.';
            }
        }
    }

    // 3A. NEW LOAN APPLICATION (Auto-screened by Trigger trg_loan_eligibility)
    elseif ($action === 'loan_apply') {
        $member_id = (int)($_POST['member_id'] ?? 0);
        $loan_type = trim($_POST['loan_type'] ?? 'Regular');
        $purpose = trim($_POST['purpose'] ?? '');
        $principal = (float)($_POST['principal_amount'] ?? 0);
        $interest_rate = (float)($_POST['interest_rate'] ?? 8.0);
        $term_months = (int)($_POST['term_months'] ?? 12);

        // Find member's Regular Savings account
        $sa_q = $conn->prepare(
            "SELECT savings_id FROM Savings_Accounts
             WHERE member_id = ? AND coop_id = ? AND account_type = 'Regular Savings'
             ORDER BY savings_id ASC LIMIT 1"
        );
        $sa_q->bind_param("ii", $member_id, $coop_id);
        $sa_q->execute();
        $sa_row = $sa_q->get_result()->fetch_assoc();
        $sa_q->close();

        if (!$sa_row || $principal <= 0) {
            $alert_type = 'danger';
            $alert_msg = 'Selected member must have a Regular Savings account and a principal greater than zero.';
        } else {
            $savings_id = (int)$sa_row['savings_id'];
            $app_date = date('Y-m-d');

            $ins = $conn->prepare(
                "INSERT INTO Loans (coop_id, member_id, savings_id, loan_type, purpose, principal_amount, interest_rate, term_months, application_date, loan_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending')"
            );
            $ins->bind_param("iiissddis", $coop_id, $member_id, $savings_id, $loan_type, $purpose, $principal, $interest_rate, $term_months, $app_date);
            $ins->execute();
            $new_loan_id = $ins->insert_id;
            $ins->close();

            // Check what status trg_loan_eligibility assigned
            $chk = $conn->prepare("SELECT loan_status FROM Loans WHERE loan_id = ?");
            $chk->bind_param("i", $new_loan_id);
            $chk->execute();
            $final_status = $chk->get_result()->fetch_assoc()['loan_status'];
            $chk->close();

            if ($final_status === 'Rejected') {
                $alert_type = 'danger';
                $alert_msg = 'Loan #' . $new_loan_id . 'was rejected because the member might not be active, has a delinquent loan, or the requested amount exceeds 3x available savings.';
            } else {
                $alert_type = 'success';
                $alert_msg = 'Loan #' . $new_loan_id . ' passed eligibility checks and is now Pending approval/disbursement.';
            }
        }
    }

    // 3B. APPROVE & DISBURSE PENDING LOAN (Full-Only Rule + Collateral Hold + Schedule Generation)
    elseif ($action === 'loan_disburse') {
        $loan_id = (int)($_POST['loan_id'] ?? 0);
        $ref_no = make_ref('LDS');

        $lq = $conn->prepare("SELECT * FROM Loans WHERE loan_id = ? AND coop_id = ? AND loan_status IN ('Pending', 'Approved')");
        $lq->bind_param("ii", $loan_id, $coop_id);
        $lq->execute();
        $loan = $lq->get_result()->fetch_assoc();
        $lq->close();

        if (!$loan) {
            $alert_type = 'danger';
            $alert_msg = 'Loan not found or already disbursed.';
        } else {
            $principal = (float)$loan['principal_amount'];
            $rate = (float)$loan['interest_rate'];
            $months = (int)$loan['term_months'];
            $savings_id = (int)$loan['savings_id'];
            $hold_required = round($principal / 3, 2);

            $conn->begin_transaction();
            try {
                // 1. Update Loans to Disbursed (Full amount only)
                $u_loan = $conn->prepare(
                    "UPDATE Loans
                     SET loan_status = 'Disbursed', approval_date = CURDATE(), disbursement_date = CURDATE(), disbursed_amount = principal_amount
                     WHERE loan_id = ?"
                );
                $u_loan->bind_param("i", $loan_id);
                $u_loan->execute();
                $u_loan->close();

                // 2. Lock collateral hold on linked Savings_Accounts
                $u_sav = $conn->prepare("UPDATE Savings_Accounts SET held_amount = held_amount + ? WHERE savings_id = ?");
                $u_sav->bind_param("di", $hold_required, $savings_id);
                $u_sav->execute();
                $u_sav->close();

                // 3. Generate equal monthly Repayment_Schedules rows (Business Rule 7)
                $monthly_principal = round($principal / $months, 2);
                $monthly_interest = round(($principal * ($rate / 100)) / 12, 2);

                $sch_ins = $conn->prepare(
                    "INSERT INTO Repayment_Schedules (loan_id, installment_no, due_date, principal_due, interest_due, amount_paid, payment_status)
                     VALUES (?, ?, ?, ?, ?, 0.00, 'Unpaid')"
                );

                for ($i = 1; $i <= $months; $i++) {
                    $p_due = ($i === $months)
                        ? round($principal - ($monthly_principal * ($months - 1)), 2)
                        : $monthly_principal;
                    $due_date = date('Y-m-d', strtotime("+$i month"));
                    $sch_ins->bind_param("iisdd", $loan_id, $i, $due_date, $p_due, $monthly_interest);
                    $sch_ins->execute();
                }
                $sch_ins->close();

                // 4. Write immutable Transaction_Logs entry
                $rem = 'Full loan disbursement (Hold: ' . peso($hold_required) . ')';
                $log = $conn->prepare(
                    "INSERT INTO Transaction_Logs (coop_id, reference_no, transaction_type, savings_id, loan_id, schedule_id, amount, recorded_by, remarks)
                     VALUES (?, ?, 'Loan Disbursement', NULL, ?, NULL, ?, ?, ?)"
                );
                $log->bind_param("isidis", $coop_id, $ref_no, $loan_id, $principal, $user_id, $rem);
                $log->execute();
                $log->close();

                $conn->commit();
                $alert_type = 'success';
                $alert_msg = 'Loan #' . $loan_id . ' disbursed in full (' . peso($principal) . '). Collateral hold of ' . peso($hold_required) . ' locked and ' . $months . ' monthly installments generated.';
            } catch (Exception $ex) {
                $conn->rollback();
                $alert_type = 'danger';
                $alert_msg = 'Disbursement failed: ' . $ex->getMessage();
            }
        }
    }

    // 4. RECORD LOAN REPAYMENT (Releases held_amount when loan becomes Fully Paid)
    elseif ($action === 'repayment') {
        $loan_id = (int)($_POST['loan_id'] ?? 0);
        $pay_amount = (float)($_POST['amount'] ?? 0);
        $ref_no = trim($_POST['reference_no'] ?? make_ref('REP'));

        if ($loan_id <= 0 || $pay_amount <= 0) {
            $alert_type = 'danger';
            $alert_msg = 'Select a loan and enter a repayment amount greater than zero.';
        } else {
            // Get next unsettled installment
            $sq = $conn->prepare(
                "SELECT rs.*
                 FROM Repayment_Schedules rs
                 INNER JOIN Loans l ON l.loan_id = rs.loan_id
                 WHERE rs.loan_id = ? AND l.coop_id = ? AND rs.payment_status <> 'Paid'
                 ORDER BY rs.installment_no ASC LIMIT 1"
            );
            $sq->bind_param("ii", $loan_id, $coop_id);
            $sq->execute();
            $inst = $sq->get_result()->fetch_assoc();
            $sq->close();

            if (!$inst) {
                $alert_type = 'danger';
                $alert_msg = 'No unsettled installments remaining for this loan.';
            } else {
                $schedule_id = (int)$inst['schedule_id'];
                $total_due = round((float)$inst['principal_due'] + (float)$inst['interest_due'], 2);
                $already_paid = (float)$inst['amount_paid'];
                $new_paid = round($already_paid + $pay_amount, 2);

                if ($new_paid > $total_due + 0.01) {
                    $alert_type = 'danger';
                    $alert_msg = 'Payment exceeds current installment remaining balance of ' . peso($total_due - $already_paid) . '.';
                } else {
                    $is_settled = ($new_paid >= $total_due - 0.01);
                    $new_status = $is_settled ? 'Paid' : 'Partial';
                    $date_paid = $is_settled ? date('Y-m-d') : null;

                    $conn->begin_transaction();
                    try {
                        $u_sch = $conn->prepare(
                            "UPDATE Repayment_Schedules
                             SET amount_paid = ?, payment_status = ?, date_paid = ?
                             WHERE schedule_id = ?"
                        );
                        $u_sch->bind_param("dssi", $new_paid, $new_status, $date_paid, $schedule_id);
                        $u_sch->execute();
                        $u_sch->close();

                        $rem = 'Installment #' . $inst['installment_no'] . ' (' . $new_status . ')';
                        $log = $conn->prepare(
                            "INSERT INTO Transaction_Logs (coop_id, reference_no, transaction_type, savings_id, loan_id, schedule_id, amount, recorded_by, remarks)
                             VALUES (?, ?, 'Loan Repayment', NULL, ?, ?, ?, ?, ?)"
                        );
                        $log->bind_param("isiiids", $coop_id, $ref_no, $loan_id, $schedule_id, $pay_amount, $user_id, $rem);
                        $log->execute();
                        $log->close();

                        // Check if ALL installments are now Paid -> release collateral hold & close loan
                        $rem_q = $conn->prepare("SELECT COUNT(*) AS cnt FROM Repayment_Schedules WHERE loan_id = ? AND payment_status <> 'Paid'");
                        $rem_q->bind_param("i", $loan_id);
                        $rem_q->execute();
                        $unpaid_left = (int)$rem_q->get_result()->fetch_assoc()['cnt'];
                        $rem_q->close();

                        $extra_note = '';
                        if ($unpaid_left === 0) {
                            $lq = $conn->prepare("SELECT savings_id, principal_amount FROM Loans WHERE loan_id = ?");
                            $lq->bind_param("i", $loan_id);
                            $lq->execute();
                            $ld = $lq->get_result()->fetch_assoc();
                            $lq->close();

                            $release_hold = round((float)$ld['principal_amount'] / 3, 2);

                            $close_l = $conn->prepare("UPDATE Loans SET loan_status = 'Fully Paid' WHERE loan_id = ?");
                            $close_l->bind_param("i", $loan_id);
                            $close_l->execute();
                            $close_l->close();

                            $rel_s = $conn->prepare("UPDATE Savings_Accounts SET held_amount = GREATEST(0, held_amount - ?) WHERE savings_id = ?");
                            $rel_s->bind_param("di", $release_hold, $ld['savings_id']);
                            $rel_s->execute();
                            $rel_s->close();

                            $extra_note = ' Loan is now FULLY PAID and collateral hold (' . peso($release_hold) . ') has been released!';
                        }

                        $conn->commit();
                        $alert_type = 'success';
                        $alert_msg = 'Repayment of ' . peso($pay_amount) . ' recorded (Ref #' . $ref_no . ').' . $extra_note;
                    } catch (Exception $ex) {
                        $conn->rollback();
                        $alert_type = 'danger';
                        $alert_msg = 'Repayment failed: ' . $ex->getMessage();
                    }
                }
            }
        }
    }
}

// Load Dropdown Datasets scoped to active coop_id
$accts_q = $conn->prepare(
    "SELECT sa.savings_id, sa.account_type, sa.balance, sa.held_amount, sa.account_status,
            CONCAT(m.first_name, ' ', m.last_name) AS member_name
     FROM Savings_Accounts sa
     INNER JOIN Members m ON m.member_id = sa.member_id
     WHERE sa.coop_id = ?
     ORDER BY m.member_id ASC, sa.savings_id ASC"
);
$accts_q->bind_param("i", $coop_id);
$accts_q->execute();
$savings_list = $accts_q->get_result()->fetch_all(MYSQLI_ASSOC);
$accts_q->close();

$members_q = $conn->prepare("SELECT member_id, CONCAT(first_name, ' ', last_name) AS full_name, membership_status FROM Members WHERE coop_id = ? ORDER BY member_id ASC");
$members_q->bind_param("i", $coop_id);
$members_q->execute();
$members_list = $members_q->get_result()->fetch_all(MYSQLI_ASSOC);
$members_q->close();

$pending_q = $conn->prepare(
    "SELECT l.loan_id, l.loan_type, l.principal_amount, l.interest_rate, l.term_months, l.application_date, l.loan_status,
            CONCAT(m.first_name, ' ', m.last_name) AS member_name
     FROM Loans l
     INNER JOIN Members m ON m.member_id = l.member_id
     WHERE l.coop_id = ? AND l.loan_status IN ('Pending', 'Approved')
     ORDER BY m.member_id ASC, l.loan_id ASC"
);
$pending_q->bind_param("i", $coop_id);
$pending_q->execute();
$pending_loans = $pending_q->get_result()->fetch_all(MYSQLI_ASSOC);
$pending_q->close();

$active_loans_q = $conn->prepare(
    "SELECT v.loan_id, v.member_name, v.loan_type, v.loan_status, v.outstanding_balance,
            rs.installment_no, rs.due_date, (rs.principal_due + rs.interest_due - rs.amount_paid) AS next_due
     FROM vw_loan_balance v
     INNER JOIN Repayment_Schedules rs ON rs.loan_id = v.loan_id
     WHERE v.coop_id = ? AND v.outstanding_balance > 0 AND rs.payment_status <> 'Paid'
       AND rs.installment_no = (
           SELECT MIN(installment_no) FROM Repayment_Schedules WHERE loan_id = v.loan_id AND payment_status <> 'Paid'
       )
     ORDER BY v.member_id ASC, v.loan_id ASC"
);
$active_loans_q->bind_param("i", $coop_id);
$active_loans_q->execute();
$repayable_loans = $active_loans_q->get_result()->fetch_all(MYSQLI_ASSOC);
$active_loans_q->close();

$page_title = "Over-the-Counter Transaction Desk";
include 'includes/header.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-1">Over-the-Counter Transaction Desk</h1>
    <p class="text-muted small mb-0">Record over-the-counter savings deposits, withdrawals, loan applications, disbursements, and repayments.</p>
</div>

<?php if ($is_auditor): ?>
    <div class="alert alert-warning">You are logged in as <strong>Auditor</strong> (Read-Only View). Counter encoding is restricted to Admin, Teller, Loan Officer, and Staff roles.</div>
<?php endif; ?>

<?php if ($alert_msg !== ''): ?>
    <div class="alert alert-<?php echo $alert_type; ?>"><?php echo e($alert_msg); ?></div>
<?php endif; ?>

<ul class="nav nav-tabs mb-3" role="tablist">
    <li class="nav-item"><button class="nav-link active fw-semibold" data-bs-toggle="tab" data-bs-target="#deskDeposit" type="button">Savings Deposit</button></li>
    <li class="nav-item"><button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#deskWithdraw" type="button">Savings Withdrawal </button></li>
    <li class="nav-item"><button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#deskLoan" type="button">Loan Application &amp; Disbursement</button></li>
    <li class="nav-item"><button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#deskRepay" type="button">Loan Repayment</button></li>
</ul>

<div class="tab-content">
    <!-- TAB 1: DEPOSIT -->
    <div class="tab-pane fade show active" id="deskDeposit">
        <div class="surface-card">
            <h2 class="h5 fw-bold mb-3">Record Over-the-Counter Savings Deposit</h2>
            <form method="POST" action="staff_transactions.php" class="row g-3">
                <input type="hidden" name="action" value="deposit">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Member Savings Account *</label>
                    <select name="savings_id" class="form-select" required>
                        <option value="">-- Select Account --</option>
                        <?php foreach ($savings_list as $s): ?>
                            <option value="<?php echo (int)$s['savings_id']; ?>">
                                #<?php echo (int)$s['savings_id']; ?> &mdash; <?php echo e($s['member_name']); ?> (<?php echo e($s['account_type']); ?> | Bal: <?php echo peso($s['balance']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Deposit Amount (PHP) *</label>
                    <input type="number" step="0.01" min="1" name="amount" class="form-control mono" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Reference No. *</label>
                    <input type="text" name="reference_no" class="form-control mono" value="<?php echo make_ref('DEP'); ?>" required>
                </div>
                <div class="col-md-9">
                    <label class="form-label fw-semibold">Remarks</label>
                    <input type="text" name="remarks" class="form-control" value="Over-the-counter savings deposit">
                </div>
                <div class="col-md-3 d-flex align-items-end">
                    <button type="submit" class="btn btn-mint w-100" <?php echo $is_auditor ? 'disabled' : ''; ?>>Post Deposit</button>
                </div>
            </form>
        </div>
    </div>

    <!-- TAB 2: WITHDRAWAL -->
    <div class="tab-pane fade" id="deskWithdraw">
        <div class="surface-card">
            <h2 class="h5 fw-bold mb-3">Record Savings Withdrawal (Protected Collateral Check)</h2>
            <form method="POST" action="staff_transactions.php" class="row g-3">
                <input type="hidden" name="action" value="withdrawal">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Member Savings Account *</label>
                    <select name="savings_id" class="form-select" required>
                        <option value="">-- Select Account --</option>
                        <?php foreach ($savings_list as $s): ?>
                            <?php $avail = (float)$s['balance'] - (float)$s['held_amount']; ?>
                            <option value="<?php echo (int)$s['savings_id']; ?>">
                                #<?php echo (int)$s['savings_id']; ?> &mdash; <?php echo e($s['member_name']); ?> (Avail: <?php echo peso($avail); ?> | Held: <?php echo peso($s['held_amount']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Withdrawal Amount (PHP) *</label>
                    <input type="number" step="0.01" name="amount" class="form-control mono" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Reference No. *</label>
                    <input type="text" name="reference_no" class="form-control mono" value="<?php echo make_ref('WDL'); ?>" required>
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-violet" <?php echo $is_auditor ? 'disabled' : ''; ?>>Process Withdrawal</button>
                </div>
            </form>
        </div>
    </div>

    <!-- TAB 3: LOAN APPLICATION & DISBURSEMENT -->
    <div class="tab-pane fade" id="deskLoan">
        <div class="surface-card mb-4">
            <h2 class="h5 fw-bold mb-3">Encode New Loan Application</h2>

            <!-- Fetch API Live Eligibility Preview Box -->
            <div id="memberEligibilityPreview" class="p-3 mb-3 rounded border bg-light small">
                <span class="text-muted">Select a member to check savings balance and loan eligibility.</span>
            </div>

            <form method="POST" action="staff_transactions.php" class="row g-3">
                <input type="hidden" name="action" value="loan_apply">
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Applicant Member *</label>
                    <select name="member_id" id="loanMemberSelect" class="form-select" required>
                        <option value="">-- Select Member --</option>
                        <?php foreach ($members_list as $m): ?>
                            <option value="<?php echo (int)$m['member_id']; ?>">
                                #<?php echo (int)$m['member_id']; ?> &mdash; <?php echo e($m['full_name']); ?> (<?php echo e($m['membership_status']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Loan Type *</label>
                    <select name="loan_type" class="form-select" required>
                        <option value="Regular">Regular Loan</option>
                        <option value="Emergency">Emergency Loan</option>
                        <option value="Educational">Educational Loan</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Principal Amount (PHP) *</label>
                    <input type="number" step="0.01" min="100" name="principal_amount" class="form-control mono" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Annual Interest (%) *</label>
                    <input type="number" step="0.01" min="0" max="100" name="interest_rate" class="form-control mono" value="8.00" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Term (Months) *</label>
                    <input type="number" min="1" max="60" name="term_months" class="form-control mono" value="12" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Purpose</label>
                    <input type="text" name="purpose" class="form-control" placeholder="e.g., Small store working capital">
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-violet" <?php echo $is_auditor ? 'disabled' : ''; ?>>Submit Application for Eligibility Screening</button>
                </div>
            </form>
        </div>

        <div class="surface-card">
            <h2 class="h5 fw-bold mb-3">Pending / Approved Loans Ready for Full Disbursement</h2>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Loan #</th>
                            <th>Borrower</th>
                            <th>Type</th>
                            <th>Principal (Full)</th>
                            <th>Rate / Term</th>
                            <th>Required Hold (1/3)</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($pending_loans)): ?>
                            <tr><td colspan="8" class="text-center text-muted py-3">No pending loans awaiting disbursement.</td></tr>
                        <?php else: ?>
                            <?php foreach ($pending_loans as $pl): ?>
                                <tr>
                                    <td class="mono">#<?php echo (int)$pl['loan_id']; ?></td>
                                    <td class="fw-semibold"><?php echo e($pl['member_name']); ?></td>
                                    <td><?php echo e($pl['loan_type']); ?></td>
                                    <td class="mono fw-bold"><?php echo peso($pl['principal_amount']); ?></td>
                                    <td class="mono"><?php echo e($pl['interest_rate']); ?>% / <?php echo (int)$pl['term_months']; ?> mos</td>
                                    <td class="mono text-danger"><?php echo peso((float)$pl['principal_amount'] / 3); ?></td>
                                    <td><span class="status-badge badge-warning"><?php echo e($pl['loan_status']); ?></span></td>
                                    <td>
                                        <form method="POST" action="staff_transactions.php" class="d-inline">
                                            <input type="hidden" name="action" value="loan_disburse">
                                            <input type="hidden" name="loan_id" value="<?php echo (int)$pl['loan_id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-mint" <?php echo $is_auditor ? 'disabled' : ''; ?>>Approve &amp; Disburse Full</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- TAB 4: LOAN REPAYMENT -->
    <div class="tab-pane fade" id="deskRepay">
        <div class="surface-card">
            <h2 class="h5 fw-bold mb-3">Record Loan Installment Repayment</h2>
            <form method="POST" action="staff_transactions.php" class="row g-3">
                <input type="hidden" name="action" value="repayment">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Active / Delinquent Loan (Next Due Installment) *</label>
                    <select name="loan_id" class="form-select" required>
                        <option value="">-- Select Loan --</option>
                        <?php foreach ($repayable_loans as $rl): ?>
                            <option value="<?php echo (int)$rl['loan_id']; ?>">
                                Loan #<?php echo (int)$rl['loan_id']; ?> &mdash; <?php echo e($rl['member_name']); ?> | Inst #<?php echo (int)$rl['installment_no']; ?> Due: <?php echo peso($rl['next_due']); ?> (Bal: <?php echo peso($rl['outstanding_balance']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Payment Amount (PHP) *</label>
                    <input type="number" step="0.01" min="1" name="amount" class="form-control mono" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Reference No. *</label>
                    <input type="text" name="reference_no" class="form-control mono" value="<?php echo make_ref('REP'); ?>" required>
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-mint" <?php echo $is_auditor ? 'disabled' : ''; ?>>Post Loan Repayment</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>