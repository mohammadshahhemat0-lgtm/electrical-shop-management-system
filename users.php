<?php
// ============================================================
// Users Management
// ============================================================

session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: login.php');
    exit;
}

// ============================================================
// Database settings
// ============================================================
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'electrical_shop_management');

function getDBConnection() {
    try {
        $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        return $pdo;
    } catch(PDOException $e) {
        die("Connection failed: " . $e->getMessage());
    }
}

$pdo = getDBConnection();

// ============================================================
// Roles list (if the roles table doesn't exist, define it here)
// ============================================================
try {
    $stmt = $pdo->query("SELECT role_id, role_name FROM roles ORDER BY role_name");
    $roles = $stmt->fetchAll();
} catch (PDOException $e) {
    // If the table doesn't exist, create a temporary array
    $roles = [
        ['role_id' => 1, 'role_name' => 'admin'],
        ['role_id' => 2, 'role_name' => 'manager'],
        ['role_id' => 3, 'role_name' => 'staff'],
    ];
}

// ============================================================
// Process actions
// ============================================================
$message = '';
$message_type = '';

// ---- Add ----
if (isset($_POST['add_user'])) {
    $full_name = trim($_POST['full_name']);
    $username = trim($_POST['username']);
    $email = trim($_POST['email']);
    $phone = trim($_POST['phone']);
    $address = trim($_POST['address']);
    $role_id = (int)$_POST['role_id'];
    $status = $_POST['status'] ?? 'active';
    $password = $_POST['password'] ?? '';
    $image = '';

    // Image upload
    if (!empty($_FILES['image']['name'])) {
        $target_dir = "uploads/users/";
        if (!is_dir($target_dir)) mkdir($target_dir, 0777, true);
        $image = time() . '_' . basename($_FILES['image']['name']);
        $target_file = $target_dir . $image;
        if (move_uploaded_file($_FILES['image']['tmp_name'], $target_file)) {
            // Success
        } else {
            $image = '';
        }
    }

    // Password hash
    $hashed_password = password_hash($password, PASSWORD_DEFAULT);

    try {
        $stmt = $pdo->prepare("INSERT INTO users (role_id, full_name, username, email, phone, password_hash, address, image, status) 
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$role_id, $full_name, $username, $email, $phone, $hashed_password, $address, $image, $status]);
        $message = "User added successfully!";
        $message_type = 'success';
    } catch(PDOException $e) {
        $message = "Error: " . $e->getMessage();
        $message_type = 'danger';
    }
}

// ---- Edit ----
if (isset($_POST['edit_user'])) {
    $user_id = (int)$_POST['user_id'];
    $full_name = trim($_POST['full_name']);
    $username = trim($_POST['username']);
    $email = trim($_POST['email']);
    $phone = trim($_POST['phone']);
    $address = trim($_POST['address']);
    $role_id = (int)$_POST['role_id'];
    $status = $_POST['status'] ?? 'active';

    // Image upload
    $image = $_POST['current_image'] ?? '';
    if (!empty($_FILES['image']['name'])) {
        $target_dir = "uploads/users/";
        if (!is_dir($target_dir)) mkdir($target_dir, 0777, true);
        $new_image = time() . '_' . basename($_FILES['image']['name']);
        $target_file = $target_dir . $new_image;
        if (move_uploaded_file($_FILES['image']['tmp_name'], $target_file)) {
            // If an old image exists, delete it
            if (!empty($image) && file_exists($target_dir . $image)) {
                unlink($target_dir . $image);
            }
            $image = $new_image;
        }
    }

    // Update password (if a new one was entered)
    $password_update = '';
    $params = [];
    if (!empty($_POST['new_password'])) {
        $hashed_password = password_hash($_POST['new_password'], PASSWORD_DEFAULT);
        $password_update = ", password_hash = ?";
        $params[] = $hashed_password;
    }

    try {
        $sql = "UPDATE users SET full_name=?, username=?, email=?, phone=?, address=?, role_id=?, status=?, image=?";
        $params = array_merge([$full_name, $username, $email, $phone, $address, $role_id, $status, $image], $params);
        if (!empty($password_update)) {
            $sql .= $password_update;
        }
        $sql .= " WHERE user_id = ?";
        $params[] = $user_id;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $message = "User updated successfully!";
        $message_type = 'success';
    } catch(PDOException $e) {
        $message = "Error: " . $e->getMessage();
        $message_type = 'danger';
    }
}

// ---- Delete (soft delete) ----
if (isset($_GET['delete'])) {
    $user_id = (int)$_GET['delete'];
    try {
        $stmt = $pdo->prepare("UPDATE users SET status = 'deleted' WHERE user_id = ?");
        $stmt->execute([$user_id]);
        $message = "User deleted!";
        $message_type = 'success';
    } catch(PDOException $e) {
        $message = "Error: " . $e->getMessage();
        $message_type = 'danger';
    }
}

// ---- Toggle status ----
if (isset($_GET['toggle_status'])) {
    $user_id = (int)$_GET['toggle_status'];
    $new_status = $_GET['status'] === 'active' ? 'inactive' : 'active';
    try {
        $stmt = $pdo->prepare("UPDATE users SET status = ? WHERE user_id = ?");
        $stmt->execute([$new_status, $user_id]);
        $message = "Status changed!";
        $message_type = 'success';
    } catch(PDOException $e) {
        $message = "Error: " . $e->getMessage();
        $message_type = 'danger';
    }
}

// ---- Fetch users list ----
$search = $_GET['search'] ?? '';
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 10;
$offset = ($page - 1) * $limit;

// For counting (users table only)
$count_where = "WHERE status != 'deleted'";
$count_params = [];
if (!empty($search)) {
    $count_where .= " AND (full_name LIKE ? OR username LIKE ? OR email LIKE ?)";
    $like = "%$search%";
    $count_params = [$like, $like, $like];
}
$count_stmt = $pdo->prepare("SELECT COUNT(*) as total FROM users $count_where");
$count_stmt->execute($count_params);
$total_users = $count_stmt->fetch()['total'] ?? 0;
$total_pages = ceil($total_users / $limit);

// For the main list (joined with roles)
$sql = "SELECT u.*, r.role_name 
        FROM users u 
        LEFT JOIN roles r ON u.role_id = r.role_id 
        WHERE u.status != 'deleted'";

$params = [];
if (!empty($search)) {
    $sql .= " AND (u.full_name LIKE ? OR u.username LIKE ? OR u.email LIKE ?)";
    $like = "%$search%";
    $params = [$like, $like, $like];
}
$sql .= " ORDER BY u.user_id DESC LIMIT $limit OFFSET $offset";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll();

// ============================================================
// Page title
// ============================================================
$current_page = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Users Management</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <style>
        /* ===== General styles ===== */
        * { margin:0; padding:0; box-sizing:border-box; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        body { background: #f4f6f9; display: flex; height: 100vh; overflow: hidden; }
        /* ===== Sidebar ===== */
        .sidebar { width:260px; background:#2c3e50; color:#ecf0f1; height:100vh; position:fixed; top:0; left:0; overflow-y:auto; z-index:1000; box-shadow:2px 0 10px rgba(0,0,0,0.1); }
        .sidebar-brand { padding:25px 20px; font-size:22px; font-weight:700; border-bottom:1px solid #34495e; display:flex; align-items:center; gap:10px; }
        .sidebar-brand i { color:#3498db; }
        .sidebar-menu { padding:20px 0; }
        .sidebar-menu .menu-label { padding:10px 20px; font-size:12px; text-transform:uppercase; color:#7f8c8d; letter-spacing:1px; }
        .sidebar-menu a { display:flex; align-items:center; padding:12px 20px; color:#bdc3c7; text-decoration:none; transition:0.3s; gap:12px; font-size:15px; border-left:3px solid transparent; }
        .sidebar-menu a:hover, .sidebar-menu a.active { background:#34495e; color:#fff; border-left-color:#3498db; }
        .sidebar-menu a i { width:20px; font-size:16px; }
        .sidebar-menu a .badge { background:#e74c3c; color:#fff; padding:2px 8px; border-radius:20px; font-size:11px; margin-left:auto; }

        /* ===== Main content ===== */
        .main-content { margin-left:260px; flex:1; padding:20px 30px; overflow-y:auto; height:100vh; }
        .top-header { display:flex; justify-content:space-between; align-items:center; padding-bottom:20px; border-bottom:1px solid #e0e4e8; margin-bottom:25px; }
        .top-header h2 { font-size:24px; color:#2c3e50; }
        .top-header .user-info { display:flex; align-items:center; gap:15px; }
        .top-header .user-info span { color:#555; }
        .top-header .user-info i { font-size:24px; color:#3498db; }

        /* ===== Cards ===== */
        .card { background:white; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,0.05); padding:20px; margin-bottom:20px; }
        .card-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:15px; flex-wrap:wrap; gap:10px; }
        .card-header h4 { color:#2c3e50; }

        /* ===== Buttons ===== */
        .btn { padding:8px 16px; border-radius:6px; border:none; cursor:pointer; font-size:14px; transition:0.3s; text-decoration:none; display:inline-block; }
        .btn-primary { background:#3498db; color:#fff; }
        .btn-primary:hover { background:#2980b9; }
        .btn-success { background:#2ecc71; color:#fff; }
        .btn-success:hover { background:#27ae60; }
        .btn-warning { background:#f39c12; color:#fff; }
        .btn-warning:hover { background:#e67e22; }
        .btn-danger { background:#e74c3c; color:#fff; }
        .btn-danger:hover { background:#c0392b; }
        .btn-sm { padding:4px 10px; font-size:12px; }

        /* ===== Table ===== */
        .table { width:100%; border-collapse:collapse; }
        .table th, .table td { padding:12px 8px; text-align:right; border-bottom:1px solid #ecf0f1; }
        .table th { background:#f8f9fa; font-weight:600; color:#2c3e50; }
        .table tr:hover { background:#f1f4f8; }
        .badge { padding:4px 10px; border-radius:20px; font-size:12px; color:#fff; }
        .badge-active { background:#2ecc71; }
        .badge-inactive { background:#e67e22; }
        .badge-deleted { background:#e74c3c; }
        .badge-admin { background:#3498db; }
        .badge-manager { background:#9b59b6; }
        .badge-staff { background:#1abc9c; }

        /* ===== Form ===== */
        .form-group { margin-bottom:15px; }
        .form-group label { display:block; font-weight:600; margin-bottom:5px; color:#2c3e50; }
        .form-control { width:100%; padding:10px 12px; border:1px solid #ddd; border-radius:6px; font-size:14px; }
        .form-control:focus { border-color:#3498db; outline:none; }
        .row { display:grid; grid-template-columns:1fr 1fr; gap:15px; }
        @media (max-width:768px) { .row { grid-template-columns:1fr; } }

        /* ===== Images ===== */
        .user-avatar { width:40px; height:40px; border-radius:50%; object-fit:cover; border:2px solid #ecf0f1; }
        .user-avatar-lg { width:60px; height:60px; border-radius:50%; object-fit:cover; border:3px solid #ecf0f1; }

        /* ===== Messages ===== */
        .alert { padding:12px 20px; border-radius:8px; margin-bottom:15px; }
        .alert-success { background:#d4edda; color:#155724; border:1px solid #c3e6cb; }
        .alert-danger { background:#f8d7da; color:#721c24; border:1px solid #f5c6cb; }

        /* ===== Pagination ===== */
        .pagination { display:flex; justify-content:center; gap:8px; margin-top:15px; }
        .pagination a { padding:6px 14px; border:1px solid #ddd; border-radius:6px; text-decoration:none; color:#3498db; }
        .pagination a.active { background:#3498db; color:#fff; border-color:#3498db; }
        .pagination a:hover:not(.active) { background:#f1f4f8; }

        /* ===== Responsive ===== */
        @media (max-width:768px) { .sidebar { width:70px; } .sidebar-brand span { display:none; } .sidebar-brand { justify-content:center; } .sidebar-menu a span { display:none; } .sidebar-menu a i { margin:0; } .main-content { margin-left:70px; padding:15px; } }
    </style>
</head>
<body>

<!-- ===== Sidebar ===== -->
<div class="sidebar">
    <div class="sidebar-brand"><i class="fas fa-bolt"></i><span>Electrical</span></div>
    <div class="sidebar-menu">
        <div class="menu-label">Navigation</div>
        <a href="admin_dashboard.php"><i class="fas fa-home"></i><span>Dashboard</span></a>
        <a href="customer_management.php"><i class="fas fa-users"></i><span>Customers</span></a>
        <a href="products_management.php"><i class="fas fa-boxes"></i><span>Products</span></a>
        <a href="suppliers_management.php"><i class="fas fa-truck"></i><span>Suppliers</span></a>
        <a href="users.php" class="active"><i class="fas fa-user-cog"></i><span>Users</span></a>
        <a href="expenses.php"><i class="fas fa-wallet"></i><span>Expenses</span></a>
        <div class="menu-label">Settings</div>
        <a href="logout.php"><i class="fas fa-sign-out-alt"></i><span>Logout</span></a>
    </div>
</div>

<!-- ===== Main content ===== -->
<div class="main-content">
    <div class="top-header">
        <h2><i class="fas fa-user-cog"></i> Users Management</h2>
        <div class="user-info"><span>Admin</span><i class="fas fa-user-circle"></i></div>
    </div>

    <!-- Message -->
    <?php if ($message): ?>
        <div class="alert alert-<?php echo $message_type; ?>"><?php echo $message; ?></div>
    <?php endif; ?>

    <!-- ===== Add / Edit form ===== -->
    <div class="card">
        <div class="card-header">
            <h4><?php echo isset($_GET['edit']) ? 'Edit User' : 'Add New User'; ?></h4>
            <?php if (isset($_GET['edit'])): ?>
                <a href="users.php" class="btn btn-primary">Add New</a>
            <?php endif; ?>
        </div>
        <?php
        // User information for editing
        $edit_user = null;
        if (isset($_GET['edit'])) {
            $edit_id = (int)$_GET['edit'];
            $stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ?");
            $stmt->execute([$edit_id]);
            $edit_user = $stmt->fetch();
        }
        ?>
        <form method="POST" enctype="multipart/form-data">
            <?php if ($edit_user): ?>
                <input type="hidden" name="user_id" value="<?php echo $edit_user['user_id']; ?>">
                <input type="hidden" name="current_image" value="<?php echo $edit_user['image'] ?? ''; ?>">
            <?php endif; ?>
            <div class="row">
                <div class="form-group">
                    <label>Full Name</label>
                    <input type="text" name="full_name" class="form-control" required value="<?php echo $edit_user['full_name'] ?? ''; ?>">
                </div>
                <div class="form-group">
                    <label>Username</label>
                    <input type="text" name="username" class="form-control" required value="<?php echo $edit_user['username'] ?? ''; ?>">
                </div>
                <div class="form-group">
                    <label>Email</label>
                    <input type="email" name="email" class="form-control" value="<?php echo $edit_user['email'] ?? ''; ?>">
                </div>
                <div class="form-group">
                    <label>Phone</label>
                    <input type="text" name="phone" class="form-control" value="<?php echo $edit_user['phone'] ?? ''; ?>">
                </div>
                <div class="form-group">
                    <label>Address</label>
                    <input type="text" name="address" class="form-control" value="<?php echo $edit_user['address'] ?? ''; ?>">
                </div>
                <div class="form-group">
                    <label>Role</label>
                    <select name="role_id" class="form-control" required>
                        <?php foreach ($roles as $role): ?>
                            <option value="<?php echo $role['role_id']; ?>" <?php echo (isset($edit_user) && $edit_user['role_id'] == $role['role_id']) ? 'selected' : ''; ?>>
                                <?php echo ucfirst($role['role_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Status</label>
                    <select name="status" class="form-control">
                        <option value="active" <?php echo (isset($edit_user) && $edit_user['status'] == 'active') ? 'selected' : ''; ?>>Active</option>
                        <option value="inactive" <?php echo (isset($edit_user) && $edit_user['status'] == 'inactive') ? 'selected' : ''; ?>>Inactive</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Image</label>
                    <input type="file" name="image" class="form-control" accept="image/*">
                    <?php if (isset($edit_user) && !empty($edit_user['image'])): ?>
                        <div style="margin-top:5px;">
                            <img src="uploads/users/<?php echo $edit_user['image']; ?>" class="user-avatar-lg" alt="Image">
                        </div>
                    <?php endif; ?>
                </div>
                <div class="form-group">
                    <label><?php echo isset($edit_user) ? 'New Password (optional)' : 'Password'; ?></label>
                    <input type="password" name="<?php echo isset($edit_user) ? 'new_password' : 'password'; ?>" class="form-control" <?php echo isset($edit_user) ? '' : 'required'; ?>>
                </div>
            </div>
            <button type="submit" name="<?php echo isset($edit_user) ? 'edit_user' : 'add_user'; ?>" class="btn btn-success">
                <i class="fas fa-save"></i> <?php echo isset($edit_user) ? 'Update' : 'Save'; ?>
            </button>
            <?php if (isset($edit_user)): ?>
                <a href="users.php" class="btn btn-warning">Cancel</a>
            <?php endif; ?>
        </form>
    </div>

    <!-- ===== Users list ===== -->
    <div class="card">
        <div class="card-header">
            <h4>Users List</h4>
            <form method="GET" style="display:flex; gap:10px;">
                <input type="text" name="search" class="form-control" placeholder="Search..." value="<?php echo htmlspecialchars($search); ?>" style="width:200px;">
                <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i></button>
            </form>
        </div>
        <table class="table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Image</th>
                    <th>Full Name</th>
                    <th>Username</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (count($users) > 0): ?>
                    <?php $counter = $offset + 1; ?>
                    <?php foreach ($users as $user): ?>
                        <tr>
                            <td><?php echo $counter++; ?></td>
                            <td>
                                <?php if (!empty($user['image'])): ?>
                                    <img src="uploads/users/<?php echo $user['image']; ?>" class="user-avatar" alt="Image">
                                <?php else: ?>
                                    <i class="fas fa-user-circle" style="font-size:40px; color:#bdc3c7;"></i>
                                <?php endif; ?>
                            </td>
                            <td><?php echo htmlspecialchars($user['full_name']); ?></td>
                            <td><?php echo htmlspecialchars($user['username']); ?></td>
                            <td><?php echo htmlspecialchars($user['email']); ?></td>
                            <td>
                                <span class="badge <?php echo 'badge-' . ($user['role_name'] ?? 'staff'); ?>">
                                    <?php echo ucfirst($user['role_name'] ?? 'Staff'); ?>
                                </span>
                            </td>
                            <td>
                                <span class="badge <?php echo 'badge-' . $user['status']; ?>">
                                    <?php echo $user['status'] == 'active' ? 'Active' : ($user['status'] == 'inactive' ? 'Inactive' : 'Deleted'); ?>
                                </span>
                            </td>
                            <td>
                                <a href="users.php?edit=<?php echo $user['user_id']; ?>" class="btn btn-warning btn-sm"><i class="fas fa-edit"></i></a>
                                <a href="users.php?toggle_status=<?php echo $user['user_id']; ?>&status=<?php echo $user['status']; ?>" class="btn btn-sm <?php echo $user['status'] == 'active' ? 'btn-danger' : 'btn-success'; ?>" onclick="return confirm('Do you want to change the status?')">
                                    <i class="fas <?php echo $user['status'] == 'active' ? 'fa-pause' : 'fa-play'; ?>"></i>
                                </a>
                                <a href="users.php?delete=<?php echo $user['user_id']; ?>" class="btn btn-danger btn-sm" onclick="return confirm('Are you sure you want to delete?')"><i class="fas fa-trash"></i></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="8" style="text-align:center; color:#999;">No users found</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

        <!-- Pagination -->
        <?php if ($total_pages > 1): ?>
            <div class="pagination">
                <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                    <a href="?page=<?php echo $i; ?>&search=<?php echo urlencode($search); ?>" class="<?php echo $i == $page ? 'active' : ''; ?>"><?php echo $i; ?></a>
                <?php endfor; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Footer -->
    <div style="text-align:center; padding:20px 0; color:#999; font-size:13px; border-top:1px solid #e0e4e8; margin-top:10px;">
        &copy; <?php echo date('Y'); ?> Electrical Goods Shop - All rights reserved
    </div>
</div>

</body>
</html>