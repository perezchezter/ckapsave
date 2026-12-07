<?php
require_once 'config/db.php';
require_once 'includes/auth_guard.php';

if (isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

$error = "";
$username_input = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username_input = trim($_POST['username'] ?? '');
    $password_input = $_POST['password'] ?? '';

    if ($username_input === '' || $password_input === '') {
        $error = "Please enter both username and password.";
    } else {
        $stmt = $conn->prepare(
            "SELECT u.user_id, u.coop_id, u.member_id, u.username, u.password, u.role, u.account_status,
                    c.coop_name, c.join_code
             FROM Users u
             LEFT JOIN Cooperatives c ON c.coop_id = u.coop_id
             WHERE u.username = ?"
        );
        $stmt->bind_param("s", $username_input);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($row = $result->fetch_assoc()) {
            if ($row['account_status'] !== 'Active') {
                $error = "Your account status is " . $row['account_status'] . ". Contact your cooperative admin.";
            } elseif (password_verify($password_input, $row['password'])) {
                session_regenerate_id(true);

                $_SESSION['user_id']   = (int)$row['user_id'];
                $_SESSION['username']  = $row['username'];
                $_SESSION['role']      = $row['role'];
                $_SESSION['coop_id']   = $row['coop_id'] !== null ? (int)$row['coop_id'] : null;
                $_SESSION['member_id'] = $row['member_id'] !== null ? (int)$row['member_id'] : null;
                $_SESSION['coop_name'] = $row['coop_name'] ?? '';
                $_SESSION['join_code'] = $row['join_code'] ?? '';

                // Update last_login timestamp
                $upd = $conn->prepare("UPDATE Users SET last_login = NOW() WHERE user_id = ?");
                $upd->bind_param("i", $_SESSION['user_id']);
                $upd->execute();
                $upd->close();

                $stmt->close();
                header("Location: index.php");
                exit;
            } else {
                $error = "Invalid username or password.";
            }
        } else {
            $error = "Invalid username or password.";
        }
        $stmt->close();
    }
}

$page_title = "Login";
include 'includes/header.php';
?>

<div class="row justify-content-center">
    <div class="col-md-5">
        <div class="surface-card">
            <h1 class="h4 fw-bold mb-1">Sign In to C-kapSave</h1>
            <p class="text-muted small mb-4">Access your cooperative savings ledger, loans, and reports.</p>

            <?php if ($error !== ''): ?>
                <div class="alert alert-danger"><?php echo e($error); ?></div>
            <?php endif; ?>

            <form method="POST" action="login.php">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Username</label>
                    <input type="text" name="username" class="form-control" value="<?php echo e($username_input); ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Password</label>
                    <input type="password" name="password" class="form-control" required>
                </div>
                <button type="submit" class="btn btn-violet w-100">Login</button>
            </form>

        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>