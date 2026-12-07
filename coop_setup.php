<?php
require_once 'config/db.php';
require_once 'includes/auth_guard.php';

require_login();

if (!empty($_SESSION['coop_id'])) {
    header("Location: index.php");
    exit;
}

$error = "";
$user_id = (int)$_SESSION['user_id'];
$username = $_SESSION['username'];

function generate_unique_code($conn) {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do {
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $stmt = $conn->prepare("SELECT coop_id FROM Cooperatives WHERE join_code = ?");
        $stmt->bind_param("s", $code);
        $stmt->execute();
        $exists = $stmt->get_result()->num_rows > 0;
        $stmt->close();
    } while ($exists);
    return $code;
}

function create_member_record($conn, $coop_id, $username) {
    $profile = $_SESSION['pending_profile'] ?? [
        'first_name'  => ucfirst($username),
        'middle_name' => null,
        'last_name'   => 'Member',
        'birth_date'  => '1998-01-01',
        'address'     => 'Quezon City, Metro Manila',
        'contact_no'  => '09' . random_int(100000000, 999999999),
        'email'       => $username . '_' . random_int(100, 999) . '@ckapsave.local'
    ];

    $stmt = $conn->prepare(
        "INSERT INTO Members (coop_id, first_name, middle_name, last_name, birth_date, address, contact_no, email, membership_status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active')"
    );
    $stmt->bind_param(
        "isssssss",
        $coop_id,
        $profile['first_name'],
        $profile['middle_name'],
        $profile['last_name'],
        $profile['birth_date'],
        $profile['address'],
        $profile['contact_no'],
        $profile['email']
    );
    $stmt->execute();
    $member_id = $stmt->insert_id;
    $stmt->close();

    // Open default Regular Savings account with 0.00 balance
    $sa = $conn->prepare(
        "INSERT INTO Savings_Accounts (coop_id, member_id, account_type, balance, held_amount, account_status)
         VALUES (?, ?, 'Regular Savings', 0.00, 0.00, 'Active')"
    );
    $sa->bind_param("ii", $coop_id, $member_id);
    $sa->execute();
    $sa->close();

    unset($_SESSION['pending_profile']);
    return $member_id;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create_coop') {
        $coop_name = trim($_POST['coop_name'] ?? '');
        if ($coop_name === '') {
            $error = "Please enter a Cooperative Name.";
        } else {
            $join_code = generate_unique_code($conn);

            $stmt = $conn->prepare("INSERT INTO Cooperatives (coop_name, join_code, created_by) VALUES (?, ?, ?)");
            $stmt->bind_param("ssi", $coop_name, $join_code, $user_id);

            if ($stmt->execute()) {
                $new_coop_id = $stmt->insert_id;
                $stmt->close();

                $new_member_id = create_member_record($conn, $new_coop_id, $username);
                $admin_role = 'Admin';

                $upd = $conn->prepare("UPDATE Users SET coop_id = ?, member_id = ?, role = ? WHERE user_id = ?");
                $upd->bind_param("iisi", $new_coop_id, $new_member_id, $admin_role, $user_id);
                $upd->execute();
                $upd->close();

                $_SESSION['coop_id']   = $new_coop_id;
                $_SESSION['member_id'] = $new_member_id;
                $_SESSION['role']      = $admin_role;
                $_SESSION['coop_name'] = $coop_name;
                $_SESSION['join_code'] = $join_code;

                header("Location: admin_dashboard.php");
                exit;
            } else {
                $error = "Could not create cooperative: " . $conn->error;
                $stmt->close();
            }
        }
    } elseif ($action === 'join_coop') {
        $code_input = strtoupper(trim($_POST['join_code'] ?? ''));
        if ($code_input === '') {
            $error = "Please enter a 6-character Cooperative Join Code.";
        } else {
            $stmt = $conn->prepare("SELECT coop_id, coop_name, join_code FROM Cooperatives WHERE join_code = ?");
            $stmt->bind_param("s", $code_input);
            $stmt->execute();
            $res = $stmt->get_result();

            if ($coop = $res->fetch_assoc()) {
                $stmt->close();
                $target_coop_id = (int)$coop['coop_id'];
                $new_member_id = create_member_record($conn, $target_coop_id, $username);
                $member_role = 'Member';

                $upd = $conn->prepare("UPDATE Users SET coop_id = ?, member_id = ?, role = ? WHERE user_id = ?");
                $upd->bind_param("iisi", $target_coop_id, $new_member_id, $member_role, $user_id);
                $upd->execute();
                $upd->close();

                $_SESSION['coop_id']   = $target_coop_id;
                $_SESSION['member_id'] = $new_member_id;
                $_SESSION['role']      = $member_role;
                $_SESSION['coop_name'] = $coop['coop_name'];
                $_SESSION['join_code'] = $coop['join_code'];

                header("Location: member_dashboard.php");
                exit;
            } else {
                $error = "Invalid Cooperative Join Code. Verify the code with your cooperative administrator.";
                $stmt->close();
            }
        }
    }
}

$page_title = "Cooperative Onboarding";
include 'includes/header.php';
?>

<div class="mb-4">
    <h1 class="h4 fw-bold mb-1">Welcome, <?php echo e($username); ?>!</h1>
    <p class="text-muted">Complete your workspace setup by creating a new cooperative or joining an existing one.</p>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?php echo e($error); ?></div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-md-6">
        <div class="surface-card h-100">
            <span class="status-badge badge-violet mb-2">Administrator Setup</span>
            <h2 class="h5 fw-bold">Create a New Cooperative</h2>
            <p class="text-muted small">Start a new cooperative workspace. You will automatically become the <strong>Admin</strong> and receive a unique 6-character invite code to share with members and staff.</p>
            <form method="POST" action="coop_setup.php" class="mt-3">
                <input type="hidden" name="action" value="create_coop">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Cooperative Name *</label>
                    <input type="text" name="coop_name" class="form-control" placeholder="e.g., Gulod Multi-Purpose Cooperative" required>
                </div>
                <button type="submit" class="btn btn-violet">Create Cooperative &amp; Become Admin</button>
            </form>
        </div>
    </div>

    <div class="col-md-6">
        <div class="surface-card h-100">
            <span class="status-badge badge-mint mb-2">Member Onboarding</span>
            <h2 class="h5 fw-bold">Join an Existing Cooperative</h2>
            <p class="text-muted small">Have an invite code from your cooperative administrator? Enter it below to join as a <strong>Member</strong> and activate your digital passbook.</p>
            <form method="POST" action="coop_setup.php" class="mt-3">
                <input type="hidden" name="action" value="join_coop">
                <div class="mb-3">
                    <label class="form-label fw-semibold">6-Character Invite Code *</label>
                    <input type="text" name="join_code" class="form-control mono text-uppercase" maxlength="10" placeholder="e.g., CKAP26" required>
                </div>
                <button type="submit" class="btn btn-mint">Join Cooperative</button>
            </form>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>