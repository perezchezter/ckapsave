<?php
require_once 'config/db.php';
require_once 'includes/auth_guard.php';

require_staff_or_admin();

$coop_id = (int)$_SESSION['coop_id'];

// KPI 1: Active Members
$kpi_members = $conn->prepare("SELECT COUNT(*) AS cnt FROM Members WHERE coop_id = ? AND membership_status = 'Active'");
$kpi_members->bind_param("i", $coop_id);
$kpi_members->execute();
$active_members_count = (int)$kpi_members->get_result()->fetch_assoc()['cnt'];
$kpi_members->close();

// KPI 2 & 3: Pooled Savings & Held Collateral
$kpi_sav = $conn->prepare("SELECT COALESCE(SUM(balance), 0) AS total_bal, COALESCE(SUM(held_amount), 0) AS total_held FROM Savings_Accounts WHERE coop_id = ? AND account_status = 'Active'");
$kpi_sav->bind_param("i", $coop_id);
$kpi_sav->execute();
$sav_totals = $kpi_sav->get_result()->fetch_assoc();
$kpi_sav->close();

// KPI 4 & 5: Outstanding Loan Balance & Delinquent Loans
$kpi_loans = $conn->prepare(
    "SELECT COALESCE(SUM(outstanding_balance), 0) AS total_out,
            SUM(CASE WHEN loan_status = 'Delinquent' THEN 1 ELSE 0 END) AS del_cnt
     FROM vw_loan_balance
     WHERE coop_id = ? AND outstanding_balance > 0"
);
$kpi_loans->bind_param("i", $coop_id);
$kpi_loans->execute();
$loan_totals = $kpi_loans->get_result()->fetch_assoc();
$kpi_loans->close();

// REPORT 1: OUTER/INNER JOIN — Loan Prospects & Member Savings Standing
$r1_stmt = $conn->prepare(
    "SELECT m.member_id,
            CONCAT(m.first_name, ' ', m.last_name) AS member_name,
            (sa.balance - sa.held_amount) AS available_savings,
            l.loan_id,
            l.loan_type,
            l.loan_status
     FROM Members m
     INNER JOIN Savings_Accounts sa
        ON sa.member_id = m.member_id AND sa.account_type = 'Regular Savings'
     LEFT OUTER JOIN Loans l
        ON l.member_id = m.member_id
     WHERE m.coop_id = ? AND m.membership_status = 'Active'
     ORDER BY m.member_id ASC, l.loan_id DESC"
);
$r1_stmt->bind_param("i", $coop_id);
$r1_stmt->execute();
$report1_rows = $r1_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$r1_stmt->close();

// REPORT 2: UNION — Priority Follow-Up List (Delinquent Loans + Inactive/Suspended Members)
$r2_stmt = $conn->prepare(
    "SELECT m.member_id,
            CONCAT(m.first_name, ' ', m.last_name) AS member_name,
            'Delinquent loan' AS concern
     FROM Members m
     INNER JOIN Loans l ON l.member_id = m.member_id
     WHERE m.coop_id = ? AND l.loan_status = 'Delinquent'
     UNION
     SELECT member_id,
            CONCAT(first_name, ' ', last_name) AS member_name,
            CONCAT(membership_status, ' membership') AS concern
     FROM Members
     WHERE coop_id = ? AND membership_status <> 'Active'
     ORDER BY member_id ASC"
);
$r2_stmt->bind_param("ii", $coop_id, $coop_id);
$r2_stmt->execute();
$report2_rows = $r2_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$r2_stmt->close();

// REPORT 3: SUBQUERY — Above-Average Disbursed Loan Types
$r3_stmt = $conn->prepare(
    "SELECT loan_type,
            COUNT(*) AS loans_granted,
            ROUND(AVG(principal_amount), 2) AS avg_principal,
            (SELECT ROUND(AVG(principal_amount), 2) FROM Loans WHERE coop_id = ? AND disbursement_date IS NOT NULL) AS coop_avg_principal
     FROM Loans
     WHERE coop_id = ? AND disbursement_date IS NOT NULL
     GROUP BY loan_type
     HAVING AVG(principal_amount) > (SELECT AVG(principal_amount) FROM Loans WHERE coop_id = ? AND disbursement_date IS NOT NULL)"
);
$r3_stmt->bind_param("iii", $coop_id, $coop_id, $coop_id);
$r3_stmt->execute();
$report3_rows = $r3_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$r3_stmt->close();

// REPORT 4: VIEW (vw_loan_balance) — Live Borrower Balances & Delinquency
$r4_stmt = $conn->prepare(
    "SELECT loan_id, member_name, loan_type, loan_status, principal_amount,
            total_payable, total_paid, outstanding_balance,
            installments_paid, total_installments, overdue_installments, overdue_amount, oldest_unsettled_due_date
     FROM vw_loan_balance
     WHERE coop_id = ? AND outstanding_balance > 0
     ORDER BY overdue_amount DESC, outstanding_balance DESC"
);
$r4_stmt->bind_param("i", $coop_id);
$r4_stmt->execute();
$report4_rows = $r4_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$r4_stmt->close();

// REPORT 5: Auto-Rejected Loans (Caught by trg_loan_eligibility)
$r5_stmt = $conn->prepare(
    "SELECT l.loan_id, CONCAT(m.first_name, ' ', m.last_name) AS member_name, m.membership_status,
            l.loan_type, l.principal_amount, l.application_date,
            (sa.balance - sa.held_amount) AS available_savings
     FROM Loans l
     INNER JOIN Members m ON m.member_id = l.member_id
     INNER JOIN Savings_Accounts sa ON sa.savings_id = l.savings_id
     WHERE l.coop_id = ? AND l.loan_status = 'Rejected'
     ORDER BY l.loan_id DESC"
);
$r5_stmt->bind_param("i", $coop_id);
$r5_stmt->execute();
$rejected_rows = $r5_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$r5_stmt->close();

// Initial Audit Trail Rows (also searchable live via Fetch API)
$log_stmt = $conn->prepare(
    "SELECT tl.reference_no, tl.transaction_type, tl.savings_id, tl.loan_id, tl.amount,
            tl.transaction_date, tl.remarks, u.username AS recorded_by_name,
            COALESCE(
                CONCAT(ms.first_name, ' ', ms.last_name),
                CONCAT(ml.first_name, ' ', ml.last_name),
                'N/A'
            ) AS member_name
     FROM Transaction_Logs tl
     INNER JOIN Users u ON u.user_id = tl.recorded_by
     LEFT JOIN Savings_Accounts sa ON sa.savings_id = tl.savings_id
     LEFT JOIN Members ms ON ms.member_id = sa.member_id
     LEFT JOIN Loans l ON l.loan_id = tl.loan_id
     LEFT JOIN Members ml ON ml.member_id = l.member_id
     WHERE tl.coop_id = ?
     ORDER BY tl.transaction_date DESC, tl.transaction_id DESC
     LIMIT 25"
);
$log_stmt->bind_param("i", $coop_id);
$log_stmt->execute();
$audit_logs = $log_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$log_stmt->close();

$page_title = "Cooperative Reports Dashboard";
include 'includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
    <div>
        <h1 class="h4 fw-bold mb-1">Cooperative Standing &amp; Reports</h1>
        <p class="text-muted small mb-0">Real-time overview of member savings, active loans, and transaction records.</p>
    </div>
    <a href="staff_transactions.php" class="btn btn-violet">Open Counter Transaction Desk</a>
</div>

<!-- Executive KPI Row -->
<div class="row g-3 mb-4">
    <div class="col-6 col-lg">
        <div class="stat-card mint">
            <div class="stat-label">Active Members</div>
            <div class="stat-value"><?php echo $active_members_count; ?></div>
        </div>
    </div>
    <div class="col-6 col-lg">
        <div class="stat-card">
            <div class="stat-label">Total Pooled Savings</div>
            <div class="stat-value"><?php echo peso($sav_totals['total_bal']); ?></div>
        </div>
    </div>
    <div class="col-6 col-lg">
        <div class="stat-card">
            <div class="stat-label">Held Collateral</div>
            <div class="stat-value"><?php echo peso($sav_totals['total_held']); ?></div>
        </div>
    </div>
    <div class="col-6 col-lg">
        <div class="stat-card">
            <div class="stat-label">Outstanding Loans</div>
            <div class="stat-value"><?php echo peso($loan_totals['total_out']); ?></div>
        </div>
    </div>
    <div class="col-12 col-lg">
        <div class="stat-card <?php echo (int)$loan_totals['del_cnt'] > 0 ? 'danger' : 'mint'; ?>">
            <div class="stat-label">Delinquent Loans</div>
            <div class="stat-value <?php echo (int)$loan_totals['del_cnt'] > 0 ? 'text-danger' : 'text-success'; ?>">
                <?php echo (int)$loan_totals['del_cnt']; ?>
            </div>
        </div>
    </div>
</div>

<!-- Navigation Tabs for Reports -->
<ul class="nav nav-tabs mb-3" id="reportTabs" role="tablist">
    <li class="nav-item">
        <button class="nav-link active fw-semibold" data-bs-toggle="tab" data-bs-target="#tabView" type="button">Borrower Balances</button>
    </li>
    <li class="nav-item">
        <button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#tabJoin" type="button">Loan Prospects</button>
    </li>
    <li class="nav-item">
        <button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#tabUnion" type="button">Priority Follow-Up</button>
    </li>
    <li class="nav-item">
        <button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#tabSubquery" type="button">High-Value Loan Types</button>
    </li>
    <li class="nav-item">
        <button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#tabAudit" type="button">Trigger Rejections &amp; Audit Trail</button>
    </li>
</ul>

<div class="tab-content">
    <!-- TAB 1: VIEW (vw_loan_balance) -->
    <div class="tab-pane fade show active" id="tabView">
        <div class="surface-card">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <div>
                    <h2 class="h5 fw-bold mb-0">Borrower Balances &amp; Delinquency Ranking</h2>
                </div>
                <input type="text" class="form-control form-control-sm w-auto" placeholder="Filter borrower..." data-table-filter="tableReport4">
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="tableReport4">
                    <thead>
                        <tr>
                            <th>Loan #</th>
                            <th>Borrower</th>
                            <th>Type</th>
                            <th>Total Payable</th>
                            <th>Total Paid</th>
                            <th>Outstanding</th>
                            <th>Progress</th>
                            <th>Overdue</th>
                            <th>Oldest Due</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($report4_rows)): ?>
                            <tr><td colspan="10" class="text-center text-muted py-3">No active loan balances.</td></tr>
                        <?php else: ?>
                            <?php foreach ($report4_rows as $r): ?>
                                <tr>
                                    <td class="mono">#<?php echo (int)$r['loan_id']; ?></td>
                                    <td class="fw-semibold"><?php echo e($r['member_name']); ?></td>
                                    <td><?php echo e($r['loan_type']); ?></td>
                                    <td class="mono"><?php echo peso($r['total_payable']); ?></td>
                                    <td class="mono"><?php echo peso($r['total_paid']); ?></td>
                                    <td class="mono fw-bold"><?php echo peso($r['outstanding_balance']); ?></td>
                                    <td class="mono"><?php echo (int)$r['installments_paid'] . '/' . (int)$r['total_installments']; ?></td>
                                    <td>
                                        <?php if ((int)$r['overdue_installments'] > 0): ?>
                                            <span class="text-danger fw-bold mono"><?php echo (int)$r['overdue_installments']; ?> (<?php echo peso($r['overdue_amount']); ?>)</span>
                                        <?php else: ?>
                                            <span class="text-muted">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo $r['oldest_unsettled_due_date'] ? e($r['oldest_unsettled_due_date']) : '&mdash;'; ?></td>
                                    <td><span class="status-badge <?php echo $r['loan_status'] === 'Delinquent' ? 'badge-danger' : 'badge-violet'; ?>"><?php echo e($r['loan_status']); ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- TAB 2: INNER + LEFT OUTER JOIN -->
    <div class="tab-pane fade" id="tabJoin">
        <div class="surface-card">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <div>
                    <h2 class="h5 fw-bold mb-0">Active Members Savings Standing &amp; Loan Prospects</h2>
                </div>
                <input type="text" class="form-control form-control-sm w-auto" placeholder="Filter member or status..." data-table-filter="tableReport1">
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="tableReport1">
                    <thead>
                        <tr>
                            <th>Member ID</th>
                            <th>Member Name</th>
                            <th>Available Regular Savings</th>
                            <th>Max 3x Loan Limit</th>
                            <th>Loan ID</th>
                            <th>Loan Type</th>
                            <th>Standing / Prospect Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($report1_rows as $r): ?>
                            <?php $avail = (float)$r['available_savings']; ?>
                            <tr>
                                <td class="mono">#<?php echo (int)$r['member_id']; ?></td>
                                <td class="fw-semibold"><?php echo e($r['member_name']); ?></td>
                                <td class="mono"><?php echo peso($avail); ?></td>
                                <td class="mono text-success fw-semibold"><?php echo peso($avail * 3); ?></td>
                                <td class="mono"><?php echo $r['loan_id'] !== null ? '#' . (int)$r['loan_id'] : '&mdash;'; ?></td>
                                <td><?php echo $r['loan_type'] !== null ? e($r['loan_type']) : '&mdash;'; ?></td>
                                <td>
                                    <?php if ($r['loan_id'] === null): ?>
                                        <span class="status-badge badge-mint">Loan Prospect (Never Borrowed)</span>
                                    <?php else: ?>
                                        <?php
                                        $b = 'badge-violet';
                                        if ($r['loan_status'] === 'Fully Paid') $b = 'badge-mint';
                                        if ($r['loan_status'] === 'Delinquent' || $r['loan_status'] === 'Rejected') $b = 'badge-danger';
                                        ?>
                                        <span class="status-badge <?php echo $b; ?>"><?php echo e($r['loan_status']); ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- TAB 3: UNION -->
    <div class="tab-pane fade" id="tabUnion">
        <div class="surface-card">
            <h2 class="h5 fw-bold mb-3">Priority Follow-Up List (Delinquent Borrowers &amp; Inactive/Suspended Members)</h2>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Member ID</th>
                            <th>Member Name</th>
                            <th>Priority Concern</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($report2_rows)): ?>
                            <tr><td colspan="3" class="text-center text-muted py-3">Zero members require priority follow-up.</td></tr>
                        <?php else: ?>
                            <?php foreach ($report2_rows as $r): ?>
                                <tr>
                                    <td class="mono">#<?php echo (int)$r['member_id']; ?></td>
                                    <td class="fw-semibold"><?php echo e($r['member_name']); ?></td>
                                    <td>
                                        <span class="status-badge <?php echo $r['concern'] === 'Delinquent loan' ? 'badge-danger' : 'badge-warning'; ?>">
                                            <?php echo e($r['concern']); ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- TAB 4: SUBQUERY -->
    <div class="tab-pane fade" id="tabSubquery">
        <div class="surface-card">
            <span class="status-badge badge-violet mb-1">GROUP BY + HAVING SUBQUERY</span>
            <h2 class="h5 fw-bold mb-3">Loan Types Exceeding Cooperative-Wide Disbursed Average</h2>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Loan Type</th>
                            <th>Loans Granted</th>
                            <th>Type Average Principal</th>
                            <th>Coop-Wide Average Principal</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($report3_rows)): ?>
                            <tr><td colspan="4" class="text-center text-muted py-3">Not enough disbursed loans to compare averages yet.</td></tr>
                        <?php else: ?>
                            <?php foreach ($report3_rows as $r): ?>
                                <tr>
                                    <td class="fw-bold"><?php echo e($r['loan_type']); ?></td>
                                    <td class="mono"><?php echo (int)$r['loans_granted']; ?></td>
                                    <td class="mono text-success fw-bold"><?php echo peso($r['avg_principal']); ?></td>
                                    <td class="mono"><?php echo peso($r['coop_avg_principal']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- TAB 5: TRIGGER REJECTIONS & FETCH API AUDIT LOG -->
    <div class="tab-pane fade" id="tabAudit">
        <div class="surface-card mb-4">
            <h2 class="h5 fw-bold mb-3">Rejected Loan Applications</h2>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Loan #</th>
                            <th>Applicant</th>
                            <th>Member Status</th>
                            <th>Loan Type</th>
                            <th>Requested Principal</th>
                            <th>Available Savings</th>
                            <th>Applied Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rejected_rows)): ?>
                            <tr><td colspan="7" class="text-center text-muted py-3">No rejected applications recorded.</td></tr>                        
                            <?php else: ?>
                            <?php foreach ($rejected_rows as $rj): ?>
                                <tr>
                                    <td class="mono">#<?php echo (int)$rj['loan_id']; ?></td>
                                    <td class="fw-semibold"><?php echo e($rj['member_name']); ?></td>
                                    <td><?php echo e($rj['membership_status']); ?></td>
                                    <td><?php echo e($rj['loan_type']); ?></td>
                                    <td class="mono text-danger fw-bold"><?php echo peso($rj['principal_amount']); ?></td>
                                    <td class="mono"><?php echo peso($rj['available_savings']); ?></td>
                                    <td><?php echo e($rj['application_date']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="surface-card">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <div>
                    <h2 class="h5 fw-bold mb-0">Transaction Logs</h2>
                </div>
                <input type="text" id="asyncLogSearchInput" class="form-control form-control-sm w-auto" placeholder="Async search ref, member, or type...">
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Reference No.</th>
                            <th>Type</th>
                            <th>Member / Target</th>
                            <th>Amount</th>
                            <th>Date &amp; Time</th>
                            <th>Recorded By</th>
                            <th>Remarks</th>
                        </tr>
                    </thead>
                    <tbody id="asyncLogsTableBody">
                        <?php foreach ($audit_logs as $lg): ?>
                            <?php
                            $target = $lg['member_name'];
                            if ($lg['savings_id']) $target .= ' (Acct #' . $lg['savings_id'] . ')';
                            if ($lg['loan_id']) $target .= ' (Loan #' . $lg['loan_id'] . ')';
                            ?>
                            <tr>
                                <td class="mono"><?php echo e($lg['reference_no']); ?></td>
                                <td><?php echo e($lg['transaction_type']); ?></td>
                                <td><?php echo e($target); ?></td>
                                <td class="mono fw-bold"><?php echo peso($lg['amount']); ?></td>
                                <td><?php echo e($lg['transaction_date']); ?></td>
                                <td><?php echo e($lg['recorded_by_name']); ?></td>
                                <td><?php echo e($lg['remarks'] ?? ''); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>