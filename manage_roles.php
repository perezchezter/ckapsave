<?php
require_once 'config/db.php';
require_once 'includes/auth_guard.php';

require_staff_or_admin();

$coop_id = (int)$_SESSION['coop_id'];
$current_user_id = (int)$_SESSION['user_id'];
$is_admin = (($_SESSION['role'] ?? '') === 'Admin');

$alert_type = '';
$alert_msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $is_admin) {
    $action = $_POST['action'] ?? '';

    if ($action === 'update_role') {
        $target_user_id = (int)($_POST['user_id'] ?? 0);
        $new_role = $_POST['role'] ?? 'Member';
        $allowed_roles = ['Member', 'Staff', 'Loan Officer', 'Teller', 'Auditor', 'Admin'];

        if (!in_array($new_role, $allowed_roles, true)) {
            $alert_type = 'danger';
            $alert_msg = 'Invalid role selected.';
        } else {
            // Prevent sole Admin from demoting themselves
            $adm_q = $conn->prepare("SELECT COUNT(*) AS cnt FROM Users WHERE coop_id = ? AND role = 'Admin'");
            $adm_q->bind_param("i", $coop_id);
            $adm_q->execute();
            $admin_count = (int)$adm_q->get_result()->fetch_assoc()['cnt'];
            $adm_q->close();

            if ($target_user_id === $current_user_id && $new_role !== 'Admin' && $admin_count <= 1) {
                $alert_type = 'danger';
                $alert_msg = 'Cannot demote yourself because you are the sole Admin of this cooperative.';
            } else {
                $upd = $conn->prepare("UPDATE Users SET role = ? WHERE user_id = ? AND coop_id = ?");
                $upd->bind_param("sii", $new_role, $target_user_id, $coop_id);
                $upd->execute();
                $upd->close();

                if ($target_user_id === $current_user_id) {
                    $_SESSION['role'] = $new_role;
                }

                $alert_type = 'success';
                $alert_msg = 'User role updated to ' . $new_role . '.';
            }
        }
    } elseif ($action === 'update_member_status') {
        $target_member_id = (int)($_POST['member_id'] ?? 0);
        $new_status = $_POST['membership_status'] ?? 'Active';
        $allowed_statuses = ['Active', 'Inactive', 'Suspended'];

        if (in_array($new_status, $allowed_statuses, true) && $target_member_id > 0) {
            $upd = $conn->prepare("UPDATE Members SET membership_status = ? WHERE member_id = ? AND coop_id = ?");
            $upd->bind_param("sii", $new_status, $target_member_id, $coop_id);
            $upd->execute();
            $upd->close();

            $alert_type = 'success';
            $alert_msg = 'Member #' . $target_member_id . ' status updated to ' . $new_status . '.';
        }
    }
}

$roster_q = $conn->prepare(
    "SELECT u.user_id, u.username, u.role, u.account_status,
            m.member_id, m.first_name, m.last_name, m.email, m.membership_status
     FROM Users u
     LEFT JOIN Members m ON m.member_id = u.member_id
     WHERE u.coop_id = ?
     ORDER BY FIELD(u.role, 'Admin', 'Loan Officer', 'Teller', 'Auditor', 'Staff', 'Member'), u.user_id ASC"
);
$roster_q->bind_param("i", $coop_id);
$roster_q->execute();
$roster = $roster_q->get_result()->fetch_all(MYSQLI_ASSOC);
$roster_q->close();

$page_title = "Members & Role Management";
include 'includes/header.php';
?>

<!-- Cooperative Invite Code Card -->
<div class="surface-card mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <div class="small text-muted fw-semibold text-uppercase">Cooperative Invite Code</div>
            <div class="h3 mono fw-bold mb-1" id="coopJoinCodeText"><?php echo e($_SESSION['join_code'] ?? ''); ?></div>
            <div class="small text-muted">Share this code with new members or staff so they can join <strong><?php echo e($_SESSION['coop_name'] ?? ''); ?></strong> during registration.</div>
        </div>
        <button type="button" id="copyJoinCodeBtn" class="btn btn-violet">Copy Code</button>
    </div>
</div>

<?php if ($alert_msg !== ''): ?>
    <div class="alert alert-<?php echo $alert_type; ?>"><?php echo e($alert_msg); ?></div>
<?php endif; ?>

<div class="surface-card">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <h1 class="h5 fw-bold mb-0">Cooperative Directory &amp; Role Assignment</h1>
        <input type="text" class="form-control form-control-sm w-auto" placeholder="Search name, username, role..." data-table-filter="rosterTable">
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" id="rosterTable">
            <thead>
                <tr>
                    <th>User #</th>
                    <th>Name</th>
                    <th>Username</th>
                    <th>Membership Status</th>
                    <th>System Role</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($roster as $r): ?>
                    <tr>
                        <td class="mono">#<?php echo (int)$r['user_id']; ?></td>
                        <td class="fw-semibold">
                            <?php echo $r['member_id'] ? e($r['first_name'] . ' ' . $r['last_name']) : '<span class="text-muted">Staff Account (No Member Profile)</span>'; ?>
                        </td>
                        <td class="mono"><?php echo e($r['username']); ?></td>
                        <td>
                            <?php if ($r['member_id']): ?>
                                <?php if ($is_admin): ?>
                                    <form method="POST" action="manage_roles.php" class="d-flex gap-1">
                                        <input type="hidden" name="action" value="update_member_status">
                                        <input type="hidden" name="member_id" value="<?php echo (int)$r['member_id']; ?>">
                                        <select name="membership_status" class="form-select form-select-sm w-auto">
                                            <?php foreach (['Active', 'Inactive', 'Suspended'] as $st): ?>
                                                <option value="<?php echo $st; ?>" <?php echo $r['membership_status'] === $st ? 'selected' : ''; ?>><?php echo $st; ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Save</button>
                                    </form>
                                <?php else: ?>
                                    <span class="status-badge <?php echo $r['membership_status'] === 'Active' ? 'badge-mint' : 'badge-warning'; ?>"><?php echo e($r['membership_status']); ?></span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="text-muted small">N/A</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($is_admin): ?>
                                <form method="POST" action="manage_roles.php" class="d-flex gap-1">
                                    <input type="hidden" name="action" value="update_role">
                                    <input type="hidden" name="user_id" value="<?php echo (int)$r['user_id']; ?>">
                                    <select name="role" class="form-select form-select-sm w-auto">
                                        <?php foreach (['Member', 'Staff', 'Loan Officer', 'Teller', 'Auditor', 'Admin'] as $rl): ?>
                                            <option value="<?php echo $rl; ?>" <?php echo $r['role'] === $rl ? 'selected' : ''; ?>><?php echo $rl; ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-sm btn-violet">Update</button>
                                </form>
                            <?php else: ?>
                                <span class="status-badge badge-violet"><?php echo e($r['role']); ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include 'includes/footer.php'; ?>