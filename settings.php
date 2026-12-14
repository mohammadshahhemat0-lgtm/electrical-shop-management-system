```php
<?php
// ============================================================
// FILE: settings.php
// Admin Settings
// Username and Password Management
// ============================================================

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// ------------------------------------------------------------
// Login Check
// ------------------------------------------------------------
if (
    !isset($_SESSION['admin_logged_in']) ||
    $_SESSION['admin_logged_in'] !== true
) {
    header('Location: login.php');
    exit;
}

// ------------------------------------------------------------
// Database Configuration
// ------------------------------------------------------------
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'electrical_shop_management');

// ------------------------------------------------------------
// Database Connection
// ------------------------------------------------------------
try {

    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );

} catch (PDOException $e) {

    die(
        '<div style="
            font-family:Arial;
            padding:30px;
            color:#b91c1c;
            background:#fef2f2;
            margin:30px;
            border-radius:10px;
        ">
            <h2>Database Connection Failed</h2>
            <p>' .
            htmlspecialchars($e->getMessage()) .
            '</p>
        </div>'
    );
}

// ------------------------------------------------------------
// Admin User ID
// ------------------------------------------------------------
$admin_user_id = 1;

// ------------------------------------------------------------
// CSRF Token
// ------------------------------------------------------------
if (empty($_SESSION['settings_csrf_token'])) {
    $_SESSION['settings_csrf_token'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['settings_csrf_token'];

// ------------------------------------------------------------
// Messages
// ------------------------------------------------------------
$success_message = '';
$error_message = '';

// ------------------------------------------------------------
// Get Current Admin
// ------------------------------------------------------------
try {

    $stmt = $pdo->prepare("
        SELECT
            user_id,
            role_id,
            full_name,
            username,
            email,
            phone,
            password_hash,
            status
        FROM users
        WHERE user_id = :user_id
        LIMIT 1
    ");

    $stmt->execute([
        ':user_id' => $admin_user_id
    ]);

    $admin = $stmt->fetch();

    if (!$admin) {
        die(
            '<div style="
                font-family:Arial;
                padding:30px;
                color:#b91c1c;
            ">
                <h2>Admin User Not Found</h2>
                <p>User ID 1 was not found in the users table.</p>
            </div>'
        );
    }

} catch (PDOException $e) {

    die(
        '<div style="
            font-family:Arial;
            padding:30px;
            color:#b91c1c;
        ">
            <h2>Database Error</h2>
            <p>' .
            htmlspecialchars($e->getMessage()) .
            '</p>
        </div>'
    );
}

// ------------------------------------------------------------
// Handle Account Update
// ------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submitted_token = $_POST['csrf_token'] ?? '';

    if (
        empty($submitted_token) ||
        !hash_equals($csrf_token, $submitted_token)
    ) {

        $error_message =
            'A security error occurred. Please try again.';

    } else {

        $new_username = trim($_POST['username'] ?? '');
        $current_password = $_POST['current_password'] ?? '';
        $new_password = $_POST['new_password'] ?? '';
        $confirm_password = $_POST['confirm_password'] ?? '';

        // ----------------------------------------------------
        // Username Validation
        // ----------------------------------------------------

        if ($new_username === '') {

            $error_message = 'Username cannot be empty.';

        } elseif (strlen($new_username) < 3) {

            $error_message =
                'Username must be at least 3 characters long.';

        } elseif (strlen($new_username) > 50) {

            $error_message =
                'Username cannot be longer than 50 characters.';

        } elseif (!preg_match('/^[A-Za-z0-9.-]+$/', $new_username)) {

            $error_message =
                'Username can contain only English letters, numbers, dots, and dashes.';
        }

        // ----------------------------------------------------
        // Check Duplicate Username
        // ----------------------------------------------------

        if ($error_message === '') {

            try {

                $stmt = $pdo->prepare("
                    SELECT user_id
                    FROM users
                    WHERE username = :username
                    AND user_id != :user_id
                    LIMIT 1
                ");

                $stmt->execute([
                    ':username' => $new_username,
                    ':user_id' => $admin_user_id
                ]);

                if ($stmt->fetch()) {

                    $error_message =
                        'This username is already being used by another user.';
                }

            } catch (PDOException $e) {

                $error_message =
                    'An error occurred while checking the username.';
            }
        }

        // ----------------------------------------------------
        // Password Validation
        // ----------------------------------------------------

        $changing_password =
            (
                $current_password !== '' ||
                $new_password !== '' ||
                $confirm_password !== ''
            );

        if (
            $error_message === '' &&
            $changing_password
        ) {

            if ($current_password === '') {

                $error_message =
                    'Enter your Current Password to change your password.';

            } elseif ($new_password === '') {

                $error_message =
                    'Enter a New Password.';

            } elseif (strlen($new_password) < 8) {

                $error_message =
                    'The new password must be at least 8 characters long.';

            } elseif ($confirm_password === '') {

                $error_message =
                    'Enter your Confirm New Password.';

            } elseif ($new_password !== $confirm_password) {

                $error_message =
                    'New Password and Confirm New Password do not match.';
            }

            // ------------------------------------------------
            // Verify Current Password
            // ------------------------------------------------

            if ($error_message === '') {

                if (
                    !password_verify(
                        $current_password,
                        $admin['password_hash']
                    )
                ) {

                    $error_message =
                        'The Current Password is incorrect.';
                }
            }

            // ------------------------------------------------
            // Prevent Same Password
            // ------------------------------------------------

            if ($error_message === '') {

                if (
                    password_verify(
                        $new_password,
                        $admin['password_hash']
                    )
                ) {

                    $error_message =
                        'The new password must be different from the current password.';
                }
            }
        }

        // ----------------------------------------------------
        // Update Database
        // ----------------------------------------------------

        if ($error_message === '') {

            try {

                $pdo->beginTransaction();

                if (!$changing_password) {

                    $stmt = $pdo->prepare("
                        UPDATE users
                        SET
                            username = :username,
                            updated_at = CURRENT_TIMESTAMP
                        WHERE user_id = :user_id
                    ");

                    $stmt->execute([
                        ':username' => $new_username,
                        ':user_id' => $admin_user_id
                    ]);

                } else {

                    $new_password_hash = password_hash(
                        $new_password,
                        PASSWORD_DEFAULT
                    );

                    $stmt = $pdo->prepare("
                        UPDATE users
                        SET
                            username = :username,
                            password_hash = :password_hash,
                            updated_at = CURRENT_TIMESTAMP
                        WHERE user_id = :user_id
                    ");

                    $stmt->execute([
                        ':username' => $new_username,
                        ':password_hash' => $new_password_hash,
                        ':user_id' => $admin_user_id
                    ]);
                }

                $pdo->commit();

                // ------------------------------------------------
                // Update Session
                // ------------------------------------------------

                $_SESSION['username'] = $new_username;
                $_SESSION['admin_username'] = $new_username;

                $success_message =
                    'Admin account information was updated successfully.';

                // ------------------------------------------------
                // Refresh Admin Data
                // ------------------------------------------------

                $stmt = $pdo->prepare("
                    SELECT
                        user_id,
                        role_id,
                        full_name,
                        username,
                        email,
                        phone,
                        password_hash,
                        status
                    FROM users
                    WHERE user_id = :user_id
                    LIMIT 1
                ");

                $stmt->execute([
                    ':user_id' => $admin_user_id
                ]);

                $admin = $stmt->fetch();

            } catch (PDOException $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if (
                    isset($e->errorInfo[1]) &&
                    (int)$e->errorInfo[1] === 1062
                ) {

                    $error_message =
                        'This username already exists.';

                } else {

                    $error_message =
                        'An error occurred while updating the information.';
                }
            }
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en" dir="ltr">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Settings | Electrical Shop</title>

    <link
        rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
    >

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Tahoma, Arial, sans-serif;
            background: #f5f7fb;
            color: #172033;
        }

        /* =====================================================
           SIDEBAR
        ===================================================== */

        .sidebar {
            position: fixed;
            top: 0;
            right: 0;
            width: 270px;
            height: 100vh;
            overflow-y: auto;
            background: linear-gradient(
                180deg,
                #172033 0%,
                #101827 100%
            );
            color: white;
            z-index: 1000;
            box-shadow: -5px 0 20px rgba(0, 0, 0, .10);
        }

        .brand {
            padding: 22px 18px;
            border-bottom: 1px solid rgba(255,255,255,.08);
        }

        .brand-box {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .brand-icon {
            width: 46px;
            height: 46px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 12px;
            background: linear-gradient(
                135deg,
                #2563eb,
                #7c3aed
            );
            font-size: 20px;
        }

        .brand-title {
            font-size: 17px;
            font-weight: bold;
        }

        .brand-subtitle {
            margin-top: 4px;
            color: #94a3b8;
            font-size: 10px;
        }

        .menu {
            padding: 15px 10px;
        }

        .menu-label {
            padding: 12px 10px 7px;
            color: #64748b;
            font-size: 10px;
        }

        .menu-link {
            display: flex;
            align-items: center;
            gap: 12px;
            min-height: 45px;
            margin: 3px 0;
            padding: 9px 13px;
            color: #cbd5e1;
            border-radius: 10px;
            text-decoration: none;
            transition: .2s;
            font-size: 13px;
        }

        .menu-link:hover {
            color: white;
            background: rgba(255,255,255,.07);
        }

        .menu-link.active {
            color: white;
            background: rgba(37,99,235,.25);
            box-shadow: inset -3px 0 #2563eb;
        }

        .menu-link i {
            width: 22px;
            text-align: center;
        }

        /* =====================================================
           MAIN
        ===================================================== */

        .main-content {
            margin-right: 270px;
            min-height: 100vh;
            padding: 25px 30px;
        }

        /* =====================================================
           HEADER
        ===================================================== */

        .top-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding: 18px 22px;
            margin-bottom: 22px;
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 15px;
        }

        .page-title {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .page-title-icon {
            width: 44px;
            height: 44px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 11px;
            background: #eff6ff;
            color: #2563eb;
        }

        .page-title h1 {
            font-size: 21px;
        }

        .page-title p {
            margin-top: 4px;
            color: #64748b;
            font-size: 11px;
        }

        .user-box {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 7px 12px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
        }

        .user-box i {
            color: #2563eb;
            font-size: 25px;
        }

        .user-box strong {
            display: block;
            font-size: 12px;
        }

        .user-box span {
            color: #64748b;
            font-size: 9px;
        }

        /* =====================================================
           ALERT
        ===================================================== */

        .alert {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 14px 17px;
            margin-bottom: 20px;
            border-radius: 10px;
            font-size: 12px;
        }

        .alert-success {
            color: #166534;
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
        }

        .alert-danger {
            color: #991b1b;
            background: #fef2f2;
            border: 1px solid #fecaca;
        }

        /* =====================================================
           GRID
        ===================================================== */

        .settings-grid {
            display: grid;
            grid-template-columns: 1fr 1.55fr;
            gap: 20px;
            align-items: start;
        }

        .card {
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 25px;
            box-shadow: 0 5px 18px rgba(15,23,42,.04);
        }

        .card-header {
            display: flex;
            align-items: center;
            gap: 11px;
            padding-bottom: 16px;
            margin-bottom: 20px;
            border-bottom: 1px solid #e2e8f0;
        }

        .card-header-icon {
            width: 42px;
            height: 42px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 10px;
            background: #eff6ff;
            color: #2563eb;
        }

        .card-header h2 {
            font-size: 16px;
        }

        .card-header p {
            margin-top: 3px;
            color: #64748b;
            font-size: 10px;
        }

        /* =====================================================
           PROFILE
        ===================================================== */

        .account-profile {
            text-align: center;
            padding: 5px 0 20px;
        }

        .profile-icon {
            width: 82px;
            height: 82px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 14px;
            border-radius: 50%;
            background: #eff6ff;
            color: #2563eb;
            font-size: 34px;
        }

        .account-profile h3 {
            font-size: 17px;
        }

        .account-profile p {
            margin-top: 4px;
            color: #64748b;
            font-size: 11px;
        }

        .account-details {
            border-top: 1px solid #e2e8f0;
        }

        .detail-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 13px 2px;
            border-bottom: 1px solid #f1f5f9;
            font-size: 11px;
        }

        .detail-label {
            color: #64748b;
        }

        .detail-value {
            font-weight: bold;
        }

        .status {
            padding: 4px 9px;
            border-radius: 20px;
            font-size: 9px;
        }

        .status-active {
            color: #166534;
            background: #dcfce7;
        }

        /* =====================================================
           FORM
        ===================================================== */

        .form-group {
            margin-bottom: 19px;
        }

        .form-label {
            display: block;
            margin-bottom: 8px;
            color: #334155;
            font-size: 12px;
            font-weight: bold;
        }

        .form-label i {
            margin-left: 5px;
            color: #2563eb;
        }

        /*
        IMPORTANT:
        All input boxes now have the exact same dimensions.
        */

        .form-control {
            display: block;
            width: 100%;
            height: 48px;
            min-height: 48px;
            padding: 0 14px;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            outline: none;
            background: #ffffff;
            color: #172033;
            font-family: Tahoma, Arial, sans-serif;
            font-size: 13px;
            line-height: 48px;
            transition: .2s;
        }

        .form-control:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37,99,235,.10);
        }

        /*
        PASSWORD INPUT CONTAINER
        */

        .password-wrapper {
            position: relative;
            width: 100%;
            height: 48px;
        }

        /*
        This makes every password input exactly the same.
        */

        .password-wrapper .form-control {
            width: 100%;
            height: 48px;
            min-height: 48px;
            padding-right: 14px;
            padding-left: 48px;
            line-height: normal;
        }

        /*
        EYE BUTTON
        */

        .toggle-password {
            position: absolute;
            left: 0;
            top: 0;
            width: 48px;
            height: 48px;
            min-width: 48px;
            min-height: 48px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0;
            margin: 0;
            border: 0;
            outline: none;
            background: transparent;
            color: #64748b;
            cursor: pointer;
            z-index: 5;
            font-size: 14px;
        }

        .toggle-password:hover {
            color: #2563eb;
        }

        .help-text {
            margin-top: 6px;
            color: #94a3b8;
            font-size: 9px;
            line-height: 1.7;
        }

        /* =====================================================
           SECTION TITLE
        ===================================================== */

        .section-title {
            display: flex;
            align-items: center;
            gap: 8px;
            padding-bottom: 10px;
            margin: 25px 0 17px;
            border-bottom: 1px solid #e2e8f0;
            color: #334155;
            font-size: 13px;
            font-weight: bold;
        }

        .section-title i {
            color: #2563eb;
        }

        /* =====================================================
           BUTTON
        ===================================================== */

        .btn {
            width: 100%;
            height: 48px;
            min-height: 48px;
            border: 0;
            border-radius: 10px;
            background: linear-gradient(
                135deg,
                #2563eb,
                #1d4ed8
            );
            color: white;
            cursor: pointer;
            font-family: Tahoma, Arial, sans-serif;
            font-size: 13px;
            font-weight: bold;
            transition: .2s;
        }

        .btn:hover {
            transform: translateY(-1px);
            box-shadow: 0 8px 20px rgba(37,99,235,.20);
        }

        /* =====================================================
           SECURITY NOTE
        ===================================================== */

        .security-note {
            display: flex;
            align-items: flex-start;
            gap: 9px;
            margin-top: 17px;
            padding: 12px;
            border: 1px solid #e2e8f0;
            border-radius: 9px;
            background: #f8fafc;
            color: #475569;
            font-size: 9px;
            line-height: 1.8;
        }

        .security-note i {
            color: #16a34a;
            margin-top: 3px;
        }

        /* =====================================================
           RESPONSIVE
        ===================================================== */

        @media (max-width: 1050px) {

            .settings-grid {
                grid-template-columns: 1fr;
            }

        }

        @media (max-width: 800px) {

            .sidebar {
                width: 70px;
            }

            .brand {
                padding: 18px 8px;
            }

            .brand-box {
                justify-content: center;
            }

            .brand-title,
            .brand-subtitle,
            .menu-label,
            .menu-link span {
                display: none;
            }

            .menu {
                padding: 10px 7px;
            }

            .menu-link {
                justify-content: center;
                padding: 11px 4px;
            }

            .menu-link i {
                width: auto;
            }

            .main-content {
                margin-right: 70px;
                padding: 15px;
            }

        }

        @media (max-width: 550px) {

            .top-header {
                align-items: flex-start;
                flex-direction: column;
            }

            .user-box {
                width: 100%;
            }

            .card {
                padding: 18px;
            }

        }

    </style>

</head>

<body>

<!-- =========================================================
     SIDEBAR
========================================================= -->

<aside class="sidebar">

    <div class="brand">

        <div class="brand-box">

            <div class="brand-icon">
                <i class="fas fa-bolt"></i>
            </div>

            <div>
                <div class="brand-title">
                    Electrical Shop
                </div>

                <div class="brand-subtitle">
                    Management System
                </div>
            </div>

        </div>

    </div>

    <nav class="menu">

        <div class="menu-label">
            MAIN MENU
        </div>

        <a href="admin_dashboard.php" class="menu-link">
            <i class="fas fa-chart-pie"></i>
            <span>Dashboard</span>
        </a>

        <a href="customer_management.php" class="menu-link">
            <i class="fas fa-users"></i>
            <span>Customers & Sales</span>
        </a>

        <a href="products_management.php" class="menu-link">
            <i class="fas fa-boxes-stacked"></i>
            <span>Products</span>
        </a>

        <a href="purchases_management.php" class="menu-link">
            <i class="fas fa-cart-shopping"></i>
            <span>Purchases</span>
        </a>

        <a href="suppliers_management.php" class="menu-link">
            <i class="fas fa-truck"></i>
            <span>Suppliers</span>
        </a>

        <a href="payments_management.php" class="menu-link">
            <i class="fas fa-coins"></i>
            <span>Payments</span>
        </a>

        <a href="returns_management.php" class="menu-link">
            <i class="fas fa-arrow-rotate-left"></i>
            <span>Returns</span>
        </a>

        <a href="expenses.php" class="menu-link">
            <i class="fas fa-wallet"></i>
            <span>Expenses</span>
        </a>

        <a href="cash_loan_management.php" class="menu-link">
            <i class="fas fa-hand-holding-dollar"></i>
            <span>Cash Loans</span>
        </a>

        <a href="loans_management.php" class="menu-link">
            <i class="fas fa-money-bill-transfer"></i>
            <span>Loans Management</span>
        </a>

        <a href="users.php" class="menu-link">
            <i class="fas fa-user-gear"></i>
            <span>Users</span>
        </a>

        <a href="settings.php" class="menu-link active">
            <i class="fas fa-gear"></i>
            <span>Settings</span>
        </a>

        <a href="report.php" class="menu-link">
            <i class="fas fa-file-lines"></i>
            <span>Reports</span>
        </a>

        <div class="menu-label">
            SYSTEM
        </div>

        <a href="backup.php" class="menu-link">
            <i class="fas fa-database"></i>
            <span>Backup and Restore</span>
        </a>

        <div class="menu-label">
            ACCOUNT
        </div>

        <a href="logout.php" class="menu-link">
            <i class="fas fa-right-from-bracket"></i>
            <span>logout</span>
        </a>

    </nav>

</aside>

<!-- =========================================================
     MAIN CONTENT
========================================================= -->

<main class="main-content">

    <!-- HEADER -->

    <header class="top-header">

        <div class="page-title">

            <div class="page-title-icon">
                <i class="fas fa-gear"></i>
            </div>

            <div>

                <h1>
                    Settings
                </h1>

                <p>
                </p>
                    Account Management and Security Settings

            </div>

        </div>

        <div class="user-box">

            <i class="fas fa-circle-user"></i>

            <div>

                <strong>
                    <?php echo htmlspecialchars($admin['username']); ?>
                </strong>

                <span>
                    Administrator
                </span>

            </div>

        </div>

    </header>

    <!-- ALERTS -->

    <?php if ($success_message !== ''): ?>

        <div class="alert alert-success">

            <i class="fas fa-circle-check"></i>

            <span>
                <?php echo htmlspecialchars($success_message); ?>
            </span>

        </div>

    <?php endif; ?>


    <?php if ($error_message !== ''): ?>

        <div class="alert alert-danger">

            <i class="fas fa-circle-exclamation"></i>

            <span>
                <?php echo htmlspecialchars($error_message); ?>
            </span>

        </div>

    <?php endif; ?>


    <!-- SETTINGS GRID -->

    <section class="settings-grid">

        <!-- =================================================
             ACCOUNT INFORMATION
        ================================================== -->

        <div class="card">

            <div class="card-header">

                <div class="card-header-icon">
                    <i class="fas fa-user-shield"></i>
                </div>

                <div>

                    <h2>
                        Admin Account
                    </h2>

                    <p>
                        
                       
                        Current Admin Information    
                    </p>

                </div>

            </div>


            <div class="account-profile">

                <div class="profile-icon">
                    <i class="fas fa-user-shield"></i>
                </div>

                <h3>
                    <?php echo htmlspecialchars($admin['full_name']); ?>
                </h3>

                <p>
                    System Administrator
                </p>

            </div>


            <div class="account-details">

                <div class="detail-row">

                    <span class="detail-label">
                        User ID
                    </span>

                    <span class="detail-value">
                        <?php echo (int)$admin['user_id']; ?>
                    </span>

                </div>


                <div class="detail-row">

                    <span class="detail-label">
                        Role ID
                    </span>

                    <span class="detail-value">
                        <?php echo (int)$admin['role_id']; ?>
                    </span>

                </div>


                <div class="detail-row">

                    <span class="detail-label">
                        Username
                    </span>

                    <span class="detail-value">
                        <?php echo htmlspecialchars($admin['username']); ?>
                    </span>

                </div>


                <div class="detail-row">

                    <span class="detail-label">
                        Status
                    </span>

                    <span class="detail-value">

                        <?php if ($admin['status'] === 'active'): ?>

                            <span class="status status-active">
                                Active
                            </span>

                        <?php else: ?>

                            <?php echo htmlspecialchars($admin['status']); ?>

                        <?php endif; ?>

                    </span>

                </div>

            </div>

        </div>


        <!-- =================================================
             ACCOUNT UPDATE FORM
        ================================================== -->

        <div class="card">

            <div class="card-header">

                <div class="card-header-icon">
                    <i class="fas fa-user-lock"></i>
                </div>

                <div>

                    <h2>
                        Update Account Information
                    </h2>

                    <p>
                        Change Username and Password
                    </p>

                </div>

            </div>


            <form
                method="POST"
                action="settings.php"
                autocomplete="off"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo htmlspecialchars($csrf_token); ?>"
                >


                <!-- USERNAME -->

                <div class="form-group">

                    <label class="form-label">

                        <i class="fas fa-user"></i>

                        Username

                    </label>

                    <input
                        type="text"
                        name="username"
                        class="form-control"
                        value="<?php echo htmlspecialchars($admin['username']); ?>"
                        maxlength="50"
                        autocomplete="username"
                        required
                    >

                    <div class="help-text">

                        Username must be between 3 and 50 characters long.

                    </div>

                </div>


                <!-- PASSWORD TITLE -->

                <div class="section-title">

                    <i class="fas fa-lock"></i>

                    Change Password

                </div>


                <!-- CURRENT PASSWORD -->

                <div class="form-group">

                    <label
                        class="form-label"
                        for="current_password"
                    >

                        <i class="fas fa-key"></i>

                        Current Password

                    </label>


                    <div class="password-wrapper">

                        <input
                            type="password"
                            name="current_password"
                            id="current_password"
                            class="form-control"
                            autocomplete="current-password"
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword(
                                'current_password',
                                this
                            )"
                            aria-label="Show password"
                        >

                            <i class="fas fa-eye"></i>

                        </button>

                    </div>


                    <div class="help-text">

                        Leave this field blank if you do not want to change your password.

                    </div>

                </div>


                <!-- NEW PASSWORD -->

                <div class="form-group">

                    <label
                        class="form-label"
                        for="new_password"
                    >

                        <i class="fas fa-lock"></i>

                        New Password

                    </label>


                    <div class="password-wrapper">

                        <input
                            type="password"
                            name="new_password"
                            id="new_password"
                            class="form-control"
                            minlength="8"
                            autocomplete="new-password"
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword(
                                'new_password',
                                this
                            )"
                            aria-label="Show password"
                        >

                            <i class="fas fa-eye"></i>

                        </button>

                    </div>


                    <div class="help-text">

                        The new password must be at least 8 characters long.

                    </div>

                </div>


                <!-- CONFIRM NEW PASSWORD -->

                <div class="form-group">

                    <label
                        class="form-label"
                        for="confirm_password"
                    >

                        <i class="fas fa-lock"></i>

                        Confirm New Password

                    </label>


                    <div class="password-wrapper">

                        <input
                            type="password"
                            name="confirm_password"
                            id="confirm_password"
                            class="form-control"
                            minlength="8"
                            autocomplete="new-password"
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword(
                                'confirm_password',
                                this
                            )"
                            aria-label="Show password"
                        >

                            <i class="fas fa-eye"></i>

                        </button>

                    </div>


                    <div class="help-text">

                        Re-enter the new password to avoid typing errors.

                    </div>

                </div>


                <!-- SUBMIT -->

                <button
                    type="submit"
                    class="btn"
                >

                    <i class="fas fa-save"></i>

                    &nbsp;

                    Update Information

                </button>


                <!-- SECURITY -->

                <div class="security-note">

                    <i class="fas fa-shield-halved"></i>

                    <span>
                        Passwords are not stored as plain text in the database.
                        The system secures them using PHP password hashing.
                    </span>

                </div>

            </form>

        </div>

    </section>

</main>


<script>

/*
==============================================================
SHOW / HIDE PASSWORD
==============================================================
*/

function togglePassword(inputId, button) {

    const input = document.getElementById(inputId);
    const icon = button.querySelector('i');

    if (!input) {
        return;
    }

    if (input.type === 'password') {

        input.type = 'text';

        icon.classList.remove('fa-eye');
        icon.classList.add('fa-eye-slash');

    } else {

        input.type = 'password';

        icon.classList.remove('fa-eye-slash');
        icon.classList.add('fa-eye');

    }

}

</script>

</body>

</html>






