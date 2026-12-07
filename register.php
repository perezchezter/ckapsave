<?php
require_once 'config/db.php';
require_once 'includes/auth_guard.php';

if (isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

$errors = [];
$old = [
    'first_name'  => '',
    'middle_name' => '',
    'last_name'   => '',
    'birth_date'  => '',
    'address'     => '',
    'contact_no'  => '',
    'email'       => '',
    'username'    => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($old as $key => $val) {
        $old[$key] = trim($_POST[$key] ?? '');
    }
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    // Sanitize & Validate Email (Lesson 10: filter_var)
    $clean_email = filter_var($old['email'], FILTER_SANITIZE_EMAIL);

    if ($old['first_name'] === '' || $old['last_name'] === '') {
        $errors[] = "First name and last name are required.";
    }
    if ($old['birth_date'] === '') {
        $errors[] = "Birth date is required.";
    } else {
        $dob = new DateTime($old['birth_date']);
        $today = new DateTime();
        $age = $today->diff($dob)->y;
        if ($age < 18) {
            $errors[] = "You must be at least 18 years old to register.";
        }
    }
    if ($old['address'] === '' || $old['contact_no'] === '') {
        $errors[] = "Address and contact number are required.";
    }
    if (!filter_var($clean_email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }
    if (strlen($old['username']) < 4) {
        $errors[] = "Username must be at least 4 characters long.";
    }
    if (strlen($password) < 6) {
        $errors[] = "Password must be at least 6 characters long.";
    }
    if ($password !== $confirm_password) {
        $errors[] = "Passwords do not match.";
    }

    // Check duplicate username, email, or contact_no using Prepared Statements
    if (empty($errors)) {
        $check_user = $conn->prepare("SELECT user_id FROM Users WHERE username = ?");
        $check_user->bind_param("s", $old['username']);
        $check_user->execute();
        if ($check_user->get_result()->num_rows > 0) {
            $errors[] = "Username is already taken.";
        }
        $check_user->close();

        $check_member = $conn->prepare("SELECT member_id FROM Members WHERE email = ? OR contact_no = ?");
        $check_member->bind_param("ss", $clean_email, $old['contact_no']);
        $check_member->execute();
        if ($check_member->get_result()->num_rows > 0) {
            $errors[] = "Email or contact number is already registered.";
        }
        $check_member->close();
    }

    if (empty($errors)) {
        $hashed_password = password_hash($password, PASSWORD_DEFAULT);
        $default_role = 'Member';

        $stmt = $conn->prepare(
            "INSERT INTO Users (coop_id, member_id, username, password, role, account_status)
             VALUES (NULL, NULL, ?, ?, ?, 'Active')"
        );
        $stmt->bind_param("sss", $old['username'], $hashed_password, $default_role);

        if ($stmt->execute()) {
            $new_user_id = $stmt->insert_id;
            $stmt->close();

            // Store profile draft in session until user creates or joins a cooperative
            $_SESSION['user_id'] = $new_user_id;
            $_SESSION['username'] = $old['username'];
            $_SESSION['role'] = $default_role;
            $_SESSION['coop_id'] = null;
            $_SESSION['member_id'] = null;
            $_SESSION['pending_profile'] = [
                'first_name'  => $old['first_name'],
                'middle_name' => $old['middle_name'] !== '' ? $old['middle_name'] : null,
                'last_name'   => $old['last_name'],
                'birth_date'  => $old['birth_date'],
                'address'     => $old['address'],
                'contact_no'  => $old['contact_no'],
                'email'       => $clean_email
            ];

            header("Location: coop_setup.php");
            exit;
        } else {
            $errors[] = "Registration error: " . $conn->error;
            $stmt->close();
        }
    }
}

$page_title = "Register";
include 'includes/header.php';
?>

<div class="row justify-content-center">
    <div class="col-lg-8">
        <div class="surface-card">
            <h1 class="h4 fw-bold mb-1">Create a C-kapSave Account</h1>
            <p class="text-muted small mb-4">Register your account first, then create a new cooperative or join an existing one with an invite code.</p>

            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger">
                    <ul class="mb-0 ps-3">
                        <?php foreach ($errors as $err): ?>
                            <li><?php echo e($err); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="POST" action="register.php">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">First Name *</label>
                        <input type="text" name="first_name" class="form-control" value="<?php echo e($old['first_name']); ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Middle Name</label>
                        <input type="text" name="middle_name" class="form-control" value="<?php echo e($old['middle_name']); ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Last Name *</label>
                        <input type="text" name="last_name" class="form-control" value="<?php echo e($old['last_name']); ?>" required>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Birth Date (18+) *</label>
                        <input type="date" name="birth_date" class="form-control" value="<?php echo e($old['birth_date']); ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Contact Number *</label>
                        <input type="text" name="contact_no" class="form-control" placeholder="09171234567" value="<?php echo e($old['contact_no']); ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Email Address *</label>
                        <input type="email" name="email" class="form-control" value="<?php echo e($old['email']); ?>" required>
                    </div>

                    <div class="col-12">
                        <label class="form-label fw-semibold">Residential Address *</label>
                        <input type="text" name="address" class="form-control" value="<?php echo e($old['address']); ?>" required>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Username *</label>
                        <input type="text" name="username" class="form-control" value="<?php echo e($old['username']); ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Password *</label>
                        <input type="password" name="password" class="form-control" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Confirm Password *</label>
                        <input type="password" name="confirm_password" class="form-control" required>
                    </div>
                </div>

                <div class="d-flex justify-content-between align-items-center mt-4">
                    <a href="login.php" class="text-decoration-none">Already have an account? Login</a>
                    <button type="submit" class="btn btn-violet px-4">Register &amp; Continue</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>