<?php
// ============================================================
// FILE: admin_dashboard.php
// Admin Dashboard — Sidebar on Right, English Text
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
function getDBConnection(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    try {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER, DB_PASS,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false
            ]
        );
        return $pdo;
    } catch (PDOException $e) {
        die(
            '<div style="font-family:Arial;padding:30px;color:#b91c1c;">' .
            '<h2>Database Connection Failed</h2>' .
            '<p>' . htmlspecialchars($e->getMessage()) . '</p>' .
            '</div>'
        );
    }
}

function safeCount(PDO $pdo, string $sql): int
{
    try {
        $stmt = $pdo->query($sql);
        $result = $stmt->fetch();
        return (int)($result['total'] ?? 0);
    } catch (Throwable $e) { return 0; }
}

function safeSum(PDO $pdo, string $sql): float
{
    try {
        $stmt = $pdo->query($sql);
        $result = $stmt->fetch();
        return (float)($result['total'] ?? 0);
    } catch (Throwable $e) { return 0; }
}

// ------------------------------------------------------------
// Dashboard Statistics
// ------------------------------------------------------------
function getStats(): array
{
    $pdo = getDBConnection();
    $stats = [];

    $stats['customers'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM customers WHERE status != 'deleted'");

    $stats['active_customers'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM customers WHERE status = 'active'");

    $stats['today_customers'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM customers WHERE DATE(created_at) = CURDATE()");

    $stats['products'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM products WHERE status != 'deleted'");

    $stats['active_products'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM products WHERE status = 'active'");

    $stats['total_stock'] = safeSum($pdo,
        "SELECT COALESCE(SUM(stock_quantity), 0) AS total FROM products WHERE status != 'deleted'");

    $stats['low_stock'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM products WHERE status != 'deleted' AND stock_quantity <= minimum_stock");

    $stats['total_sales'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM sales WHERE status != 'deleted'");

    $stats['total_suppliers'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM suppliers");

    $stats['active_suppliers'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM suppliers WHERE status = 'active'");

    $stats['customer_payments'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM customer_payments");

    $stats['supplier_payments'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM supplier_payments");

    $stats['total_payments'] = $stats['customer_payments'] + $stats['supplier_payments'];

    $stats['total_returns'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM returns");

    $stats['total_expenses'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM expenses");

    $stats['today_expenses'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM expenses WHERE DATE(expense_date) = CURDATE()");

    $stats['month_expenses'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM expenses
         WHERE MONTH(expense_date) = MONTH(CURDATE())
         AND YEAR(expense_date) = YEAR(CURDATE())");

    $stats['total_expenses_amount'] = safeSum($pdo,
        "SELECT COALESCE(SUM(amount), 0) AS total FROM expenses");

    $stats['cash_loans'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM cash_loans");

    $stats['active_cash_loans'] = safeCount($pdo,
        "SELECT COUNT(*) AS total FROM cash_loans
         WHERE status IN ('active', 'pending', 'unpaid')");

    $stats['cash_loans_amount'] = safeSum($pdo,
        "SELECT COALESCE(SUM(amount), 0) AS total FROM cash_loans");

    $stats['cash_loans_remaining'] = safeSum($pdo,
        "SELECT COALESCE(SUM(
            CASE WHEN remaining_amount IS NOT NULL THEN remaining_amount ELSE amount END
        ), 0) AS total FROM cash_loans");

    return $stats;
}

$stats = getStats();
$current_page = basename($_SERVER['PHP_SELF']);
?>

<!DOCTYPE html>
<html lang="en" dir="ltr">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Admin Dashboard | Electrical Shop</title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: "Segoe UI", Tahoma, Arial, sans-serif;
        }

        :root {
            --sidebar: #172033;
            --sidebar-light: #202b42;
            --primary: #2563eb;
            --primary-dark: #1d4ed8;
            --success: #16a34a;
            --warning: #f59e0b;
            --danger: #dc2626;
            --purple: #7c3aed;
            --teal: #0f766e;
            --orange: #ea580c;
            --bg: #f5f7fb;
            --card: #ffffff;
            --text: #172033;
            --muted: #64748b;
            --border: #e2e8f0;
        }

        html,
        body {
            width: 100%;
            height: 100%;
        }

        body {
            background: var(--bg);
            color: var(--text);
            overflow: hidden;
        }

        a {
            text-decoration: none;
        }

        /* =====================================================
           SIDEBAR — RIGHT SIDE
        ===================================================== */

        .sidebar {
            width: 270px;
            height: 100vh;
            position: fixed;
            top: 0;
            right: 0;                       /* ✅ ښي اړخ */
            background: linear-gradient(180deg, #172033 0%, #101827 100%);
            color: #fff;
            overflow-y: auto;
            z-index: 1000;
            box-shadow: -4px 0 20px rgba(15, 23, 42, 0.12);
        }

        .sidebar::-webkit-scrollbar {
            width: 5px;
        }

        .sidebar::-webkit-scrollbar-thumb {
            background: #475569;
            border-radius: 20px;
        }

        .brand {
            padding: 24px 20px;
            border-bottom: 1px solid rgba(255,255,255,.08);
        }

        .brand-box {
            display: flex;
            align-items: center;
            gap: 13px;
        }

        .brand-icon {
            width: 46px;
            height: 46px;
            border-radius: 13px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg, #2563eb, #7c3aed);
            box-shadow: 0 8px 20px rgba(37,99,235,.25);
            font-size: 21px;
        }

        .brand-title {
            font-size: 18px;
            font-weight: 800;
        }

        .brand-subtitle {
            margin-top: 3px;
            font-size: 11px;
            color: #94a3b8;
        }

        .menu {
            padding: 15px 10px 30px;
        }

        .menu-label {
            padding: 13px 12px 7px;
            color: #64748b;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .7px;
            text-transform: uppercase;
            text-align: right;
        }

        .menu-link {
            position: relative;
            display: flex;
            align-items: center;
            gap: 12px;
            min-height: 46px;
            padding: 10px 13px;
            margin: 3px 0;
            color: #cbd5e1;
            border-radius: 11px;
            transition: .2s ease;
            font-size: 14px;
            text-align: right;
        }

        .menu-link:hover {
            color: #fff;
            background: rgba(255,255,255,.07);
            transform: translateX(-2px);         /* ✅ د ښي اړخ لپاره */
        }

        .menu-link.active {
            color: #fff;
            background: linear-gradient(90deg, rgba(37,99,235,.28), rgba(37,99,235,.08));
            box-shadow: inset -3px 0 var(--primary);   /* ✅ ښي اړخ */
        }

        .menu-link i {
            width: 23px;
            text-align: center;
            font-size: 16px;
            flex-shrink: 0;
        }

        .menu-link.active i {
            color: #60a5fa;
        }

        .menu-link span {
            flex: 1;
            text-align: right;
        }

        .menu-badge {
            margin-right: auto;                  /* ✅ ښي اړخ ته بېلول */
            margin-left: 0;
            min-width: 25px;
            padding: 3px 7px;
            border-radius: 20px;
            text-align: center;
            font-size: 10px;
            font-weight: 700;
            color: #fff;
            background: #334155;
        }

        .badge-blue { background: #2563eb; }
        .badge-red { background: #dc2626; }
        .badge-green { background: #16a34a; }
        .badge-purple { background: #7c3aed; }
        .badge-orange { background: #ea580c; }

        .backup-link { background: rgba(124,58,237,.08); }
        .backup-link i { color: #a78bfa; }

        .loan-link { background: rgba(234,88,12,.08); }
        .loan-link i { color: #fb923c; }

        .loans-management-link { background: rgba(37,99,235,.08); }
        .loans-management-link i { color: #60a5fa; }

        .exchange-link { background: rgba(15,118,110,.08); }
        .exchange-link i { color: #5eead4; }

        /* =====================================================
           MAIN
        ===================================================== */

        .main-content {
            margin-right: 270px;                 /* ✅ ښي اړخ */
            margin-left: 0;
            height: 100vh;
            overflow-y: auto;
            padding: 25px 30px;
        }

        .main-content::-webkit-scrollbar {
            width: 7px;
        }

        .main-content::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 20px;
        }

        /* =====================================================
           HEADER
        ===================================================== */

        .top-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding: 20px 22px;
            margin-bottom: 24px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 17px;
            box-shadow: 0 5px 20px rgba(15,23,42,.04);
        }

        .page-title {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .page-title-icon {
            width: 43px;
            height: 43px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #eff6ff;
            color: var(--primary);
        }

        .page-title h1 {
            font-size: 21px;
            margin-bottom: 3px;
        }

        .page-title p {
            font-size: 12px;
            color: var(--muted);
        }

        .user-box {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 7px 11px;
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 12px;
        }

        .user-box i {
            color: var(--primary);
            font-size: 27px;
        }

        .user-box strong {
            display: block;
            font-size: 13px;
        }

        .user-box span {
            color: var(--muted);
            font-size: 10px;
        }

        /* =====================================================
           STAT CARDS
        ===================================================== */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 24px;
        }

        .stat-card {
            position: relative;
            overflow: hidden;
            min-height: 135px;
            padding: 19px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 16px;
            box-shadow: 0 5px 18px rgba(15,23,42,.04);
            transition: .2s;
        }

        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 25px rgba(15,23,42,.08);
        }

        .stat-card::after {
            content: "";
            position: absolute;
            left: -20px;
            bottom: -30px;
            width: 90px;
            height: 90px;
            border-radius: 50%;
            background: currentColor;
            opacity: .05;
        }

        .stat-icon {
            width: 42px;
            height: 42px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 12px;
            margin-bottom: 13px;
            font-size: 17px;
        }

        .stat-number {
            font-size: 25px;
            font-weight: 800;
            line-height: 1.2;
        }

        .stat-label {
            margin-top: 5px;
            color: var(--muted);
            font-size: 11px;
        }

        .blue { color: #2563eb; }
        .blue .stat-icon { background: #eff6ff; }
        .green { color: #16a34a; }
        .green .stat-icon { background: #f0fdf4; }
        .orange { color: #ea580c; }
        .orange .stat-icon { background: #fff7ed; }
        .purple { color: #7c3aed; }
        .purple .stat-icon { background: #f5f3ff; }
        .red { color: #dc2626; }
        .red .stat-icon { background: #fef2f2; }
        .teal { color: #0f766e; }
        .teal .stat-icon { background: #f0fdfa; }

        /* =====================================================
           CONTENT ROW
        ===================================================== */

        .content-grid {
            display: grid;
            grid-template-columns: 1.7fr 1fr;
            gap: 20px;
            margin-bottom: 25px;
        }

        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 17px;
            padding: 21px;
            box-shadow: 0 5px 18px rgba(15,23,42,.04);
        }

        .card-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 16px;
            padding-bottom: 14px;
            border-bottom: 1px solid var(--border);
        }

        .card-header h3 {
            display: flex;
            align-items: center;
            gap: 9px;
            font-size: 16px;
        }

        .card-header h3 i {
            color: var(--primary);
        }

        .list-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            padding: 13px 3px;
            border-bottom: 1px solid #f1f5f9;
            font-size: 13px;
        }

        .list-item:last-child {
            border-bottom: 0;
        }

        .list-title {
            color: #475569;
        }

        .list-value {
            font-weight: 800;
            color: #172033;
        }

        .warning {
            display: inline-block;
            margin-left: 6px;
            padding: 3px 8px;
            border-radius: 20px;
            color: #92400e;
            background: #fef3c7;
            font-size: 10px;
        }

        /* =====================================================
           QUICK LINKS
        ===================================================== */

        .quick-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 10px;
        }

        .quick-link {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 13px;
            color: #334155;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            transition: .2s;
            font-size: 12px;
        }

        .quick-link:hover {
            color: var(--primary);
            border-color: #bfdbfe;
            background: #eff6ff;
            transform: translateY(-2px);
        }

        .quick-link i {
            width: 30px;
            height: 30px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 9px;
            background: #fff;
            color: var(--primary);
            flex-shrink: 0;
        }

        .quick-link.loan { border-color: #fed7aa; }
        .quick-link.loan i { color: #ea580c; }
        .quick-link.backup { border-color: #ddd6fe; }
        .quick-link.backup i { color: #7c3aed; }
        .quick-link.exchange { border-color: #99f6e4; }
        .quick-link.exchange i { color: #0f766e; }

        /* =====================================================
           FOOTER
        ===================================================== */

        .footer {
            margin-top: 10px;
            padding: 20px;
            text-align: center;
            color: #94a3b8;
            font-size: 11px;
            border-top: 1px solid var(--border);
        }

        /* =====================================================
           RESPONSIVE
        ===================================================== */

        @media (max-width: 1250px) {
            .stats-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); }
        }

        @media (max-width: 1050px) {
            .stats-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .content-grid { grid-template-columns: 1fr; }
        }

        @media (max-width: 800px) {
            .sidebar { width: 75px; }
            .brand { padding: 18px 10px; }
            .brand-box { justify-content: center; }

            .brand-title,
            .brand-subtitle,
            .menu-label,
            .menu-link span {
                display: none;
            }

            .menu { padding: 10px 8px; }

            .menu-link {
                justify-content: center;
                padding: 12px 5px;
            }

            .menu-link i { width: auto; }
            .menu-badge { display: none; }

            .main-content {
                margin-right: 75px;
                padding: 15px;
            }

            .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .top-header { padding: 15px; }
            .page-title h1 { font-size: 17px; }
        }

        @media (max-width: 480px) {
            .stats-grid { grid-template-columns: 1fr; }
            .quick-grid { grid-template-columns: 1fr; }
            .user-box strong,
            .user-box span { display: none; }
        }

    </style>

</head>

<body>

<!-- =========================================================
     SIDEBAR — RIGHT SIDE
========================================================= -->

<aside class="sidebar">

    <div class="brand">
        <div class="brand-box">
            <div class="brand-icon">
                <i class="fas fa-bolt"></i>
            </div>
            <div>
                <div class="brand-title">Electrical Shop</div>
                <div class="brand-subtitle">Management System</div>
            </div>
        </div>
    </div>

    <nav class="menu">

        <div class="menu-label">Main Menu</div>

        <a href="admin_dashboard.php"
           class="menu-link <?php echo $current_page === 'admin_dashboard.php' ? 'active' : ''; ?>">
            <i class="fas fa-chart-pie"></i>
            <span>Dashboard</span>
        </a>

        <a href="customer_management.php"
           class="menu-link <?php echo $current_page === 'customer_management.php' ? 'active' : ''; ?>">
            <i class="fas fa-users"></i>
            <span>Customers &amp; Sales</span>
            <b class="menu-badge badge-blue"><?php echo number_format($stats['customers']); ?></b>
        </a>

        <a href="products_management.php"
           class="menu-link <?php echo $current_page === 'products_management.php' ? 'active' : ''; ?>">
            <i class="fas fa-boxes-stacked"></i>
            <span>Products</span>
            <b class="menu-badge badge-blue"><?php echo number_format($stats['products']); ?></b>
        </a>

        <a href="purchases_management.php"
           class="menu-link <?php echo $current_page === 'purchases_management.php' ? 'active' : ''; ?>">
            <i class="fas fa-cart-shopping"></i>
            <span>Purchases</span>
        </a>

        <a href="suppliers_management.php"
           class="menu-link <?php echo $current_page === 'suppliers_management.php' ? 'active' : ''; ?>">
            <i class="fas fa-truck"></i>
            <span>Suppliers</span>
            <b class="menu-badge"><?php echo number_format($stats['total_suppliers']); ?></b>
        </a>

        <a href="payments_management.php"
           class="menu-link <?php echo $current_page === 'payments_management.php' ? 'active' : ''; ?>">
            <i class="fas fa-coins"></i>
            <span>Payments</span>
            <b class="menu-badge badge-green"><?php echo number_format($stats['total_payments']); ?></b>
        </a>

        <a href="returns_management.php"
           class="menu-link <?php echo $current_page === 'returns_management.php' ? 'active' : ''; ?>">
            <i class="fas fa-arrow-rotate-left"></i>
            <span>Returns</span>
            <b class="menu-badge badge-red"><?php echo number_format($stats['total_returns']); ?></b>
        </a>

        <a href="expenses.php"
           class="menu-link <?php echo $current_page === 'expenses.php' ? 'active' : ''; ?>">
            <i class="fas fa-wallet"></i>
            <span>Expenses</span>
            <b class="menu-badge badge-orange"><?php echo number_format($stats['total_expenses']); ?></b>
        </a>

        <a href="cash_loan_management.php"
           class="menu-link loan-link <?php echo $current_page === 'cash_loan_management.php' ? 'active' : ''; ?>">
            <i class="fas fa-hand-holding-dollar"></i>
            <span>Cash Loans</span>
            <b class="menu-badge badge-orange"><?php echo number_format($stats['active_cash_loans']); ?></b>
        </a>

        <a href="loans_management.php"
           class="menu-link loans-management-link <?php echo $current_page === 'loans_management.php' ? 'active' : ''; ?>">
            <i class="fas fa-money-bill-transfer"></i>
            <span>Loans Management</span>
        </a>

        <a href="exchange_rates_management.php"
           class="menu-link exchange-link <?php echo $current_page === 'exchange_rates_management.php' ? 'active' : ''; ?>">
            <i class="fas fa-arrow-right-arrow-left"></i>
            <span>Exchange Rates</span>
        </a>

        <a href="users.php"
           class="menu-link <?php echo $current_page === 'users.php' ? 'active' : ''; ?>">
            <i class="fas fa-user-gear"></i>
            <span>Users</span>
        </a>

        <a href="settings.php"
           class="menu-link <?php echo $current_page === 'settings.php' ? 'active' : ''; ?>">
            <i class="fas fa-gear"></i>
            <span>Settings</span>
        </a>

        <a href="report.php"
           class="menu-link <?php echo $current_page === 'report.php' ? 'active' : ''; ?>">
            <i class="fas fa-file-lines"></i>
            <span>Reports</span>
        </a>

        <div class="menu-label">System</div>

        <a href="backup.php"
           class="menu-link backup-link <?php echo $current_page === 'backup.php' ? 'active' : ''; ?>">
            <i class="fas fa-database"></i>
            <span>Backup &amp; Restore</span>
            <b class="menu-badge badge-purple"><i class="fas fa-shield-halved"></i></b>
        </a>

        <div class="menu-label">Account</div>

        <a href="logout.php" class="menu-link">
            <i class="fas fa-right-from-bracket"></i>
            <span>Logout</span>
        </a>

    </nav>

</aside>

<!-- =========================================================
     MAIN CONTENT
========================================================= -->

<main class="main-content">

    <header class="top-header">

        <div class="page-title">
            <div class="page-title-icon">
                <i class="fas fa-chart-line"></i>
            </div>
            <div>
                <h1>Admin Dashboard</h1>
                <p>Overview of shop system statistics and information</p>
            </div>
        </div>

        <div class="user-box">
            <i class="fas fa-circle-user"></i>
            <div>
                <strong>Admin</strong>
                <span>Administrator</span>
            </div>
        </div>

    </header>

    <section class="stats-grid">

        <div class="stat-card blue">
            <div class="stat-icon"><i class="fas fa-users"></i></div>
            <div class="stat-number"><?php echo number_format($stats['customers']); ?></div>
            <div class="stat-label">Total Customers</div>
        </div>

        <div class="stat-card green">
            <div class="stat-icon"><i class="fas fa-user-check"></i></div>
            <div class="stat-number"><?php echo number_format($stats['active_customers']); ?></div>
            <div class="stat-label">Active Customers</div>
        </div>

        <div class="stat-card orange">
            <div class="stat-icon"><i class="fas fa-boxes-stacked"></i></div>
            <div class="stat-number"><?php echo number_format($stats['products']); ?></div>
            <div class="stat-label">Total Products</div>
        </div>

        <div class="stat-card purple">
            <div class="stat-icon"><i class="fas fa-box"></i></div>
            <div class="stat-number"><?php echo number_format($stats['active_products']); ?></div>
            <div class="stat-label">Active Products</div>
        </div>

        <div class="stat-card teal">
            <div class="stat-icon"><i class="fas fa-cubes"></i></div>
            <div class="stat-number"><?php echo number_format($stats['total_stock']); ?></div>
            <div class="stat-label">Total Stock</div>
        </div>

        <div class="stat-card red">
            <div class="stat-icon"><i class="fas fa-triangle-exclamation"></i></div>
            <div class="stat-number"><?php echo number_format($stats['low_stock']); ?></div>
            <div class="stat-label">Low Stock</div>
        </div>

        <div class="stat-card blue">
            <div class="stat-icon"><i class="fas fa-truck"></i></div>
            <div class="stat-number"><?php echo number_format($stats['total_suppliers']); ?></div>
            <div class="stat-label">Total Suppliers</div>
        </div>

        <div class="stat-card orange">
            <div class="stat-icon"><i class="fas fa-wallet"></i></div>
            <div class="stat-number"><?php echo number_format($stats['total_expenses']); ?></div>
            <div class="stat-label">Total Expenses</div>
        </div>

        <div class="stat-card purple">
            <div class="stat-icon"><i class="fas fa-hand-holding-dollar"></i></div>
            <div class="stat-number"><?php echo number_format($stats['cash_loans']); ?></div>
            <div class="stat-label">Total Cash Loans</div>
        </div>

    </section>

    <section class="content-grid">

        <div class="card">

            <div class="card-header">
                <h3><i class="fas fa-calendar-day"></i> Today's Status</h3>
            </div>

            <div class="list-item">
                <span class="list-title">New Customers</span>
                <span class="list-value"><?php echo number_format($stats['today_customers']); ?></span>
            </div>

            <div class="list-item">
                <span class="list-title">Total Sales</span>
                <span class="list-value"><?php echo number_format($stats['total_sales']); ?></span>
            </div>

            <div class="list-item">
                <span class="list-title">Today's Expenses</span>
                <span class="list-value"><?php echo number_format($stats['today_expenses']); ?></span>
            </div>

            <div class="list-item">
                <span class="list-title">This Month's Expenses</span>
                <span class="list-value"><?php echo number_format($stats['month_expenses']); ?></span>
            </div>

            <div class="list-item">
                <span class="list-title">Low Stock Products</span>
                <span class="list-value">
                    <?php echo number_format($stats['low_stock']); ?>
                    <?php if ($stats['low_stock'] > 0): ?>
                        <span class="warning">Alert</span>
                    <?php endif; ?>
                </span>
            </div>

            <div class="list-item">
                <span class="list-title">Returns</span>
                <span class="list-value"><?php echo number_format($stats['total_returns']); ?></span>
            </div>

            <div class="list-item">
                <span class="list-title">Active Cash Loans</span>
                <span class="list-value"><?php echo number_format($stats['active_cash_loans']); ?></span>
            </div>

            <div class="list-item">
                <span class="list-title">Total Cash Loans Amount</span>
                <span class="list-value"><?php echo number_format($stats['cash_loans_amount'], 2); ?></span>
            </div>

        </div>

        <div class="card">

            <div class="card-header">
                <h3><i class="fas fa-bolt"></i> Quick Actions</h3>
            </div>

            <div class="quick-grid">

                <a href="customer_management.php" class="quick-link">
                    <i class="fas fa-users"></i>
                    <span>Customers &amp; Sales</span>
                </a>

                <a href="products_management.php" class="quick-link">
                    <i class="fas fa-box"></i>
                    <span>Products</span>
                </a>

                <a href="purchases_management.php" class="quick-link">
                    <i class="fas fa-cart-shopping"></i>
                    <span>Purchases</span>
                </a>

                <a href="suppliers_management.php" class="quick-link">
                    <i class="fas fa-truck"></i>
                    <span>Suppliers</span>
                </a>

                <a href="payments_management.php" class="quick-link">
                    <i class="fas fa-coins"></i>
                    <span>Payments</span>
                </a>

                <a href="expenses.php" class="quick-link">
                    <i class="fas fa-wallet"></i>
                    <span>Expenses</span>
                </a>

                <a href="cash_loan_management.php" class="quick-link loan">
                    <i class="fas fa-hand-holding-dollar"></i>
                    <span>Cash Loans</span>
                </a>

                <a href="loans_management.php" class="quick-link">
                    <i class="fas fa-money-bill-transfer"></i>
                    <span>Loans Management</span>
                </a>

                <a href="exchange_rates_management.php" class="quick-link exchange">
                    <i class="fas fa-arrow-right-arrow-left"></i>
                    <span>Exchange Rates</span>
                </a>

                <a href="report.php" class="quick-link">
                    <i class="fas fa-file-lines"></i>
                    <span>Reports</span>
                </a>

                <a href="backup.php" class="quick-link backup">
                    <i class="fas fa-database"></i>
                    <span>Backup &amp; Restore</span>
                </a>

            </div>

        </div>

    </section>

    <footer class="footer">
        © <?php echo date('Y'); ?> Electrical Shop — All Rights Reserved
    </footer>

</main>

</body>
</html>