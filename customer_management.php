<?php
// ============================================================
// FILE: customer_management.php
// Customers + Products
// ============================================================

require_once 'config.php';

// ============================================================
// VARIABLES
// ============================================================
$success_msg = '';
$error_msg = '';
$view_customer = null;
$search_results = null;
$active_tab = 'customers';

if (isset($_GET['view_customer'])) {
    $view_customer = getCustomerById((int)$_GET['view_customer']);
    if ($view_customer) $active_tab = 'customers';
}

// ============================================================
// POST
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (isset($_POST['search_customer'])) {
        $active_tab = 'customers';
        $term = trim($_POST['search_term'] ?? '');
        if ($term !== '') $search_results = searchCustomerByPhone($term);
    }

    if (isset($_POST['delete_customer'])) {
        $active_tab = 'customers';
        $cid = (int)($_POST['customer_id'] ?? 0);
        if ($cid > 0) {
            if (deleteCustomer($cid)) $success_msg = "The customer and all their sales records have been successfully deleted.";
            else $error_msg = "Failed to Delete Customer.";
        }
    }
}

// ============================================================
// LOAD DATA
// ============================================================
$stats = getStats();
$customers = getAllCustomers();
$products = getAllProducts();
?>
<!DOCTYPE html>
<html lang="ps" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer and Product Management</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <style>
        * { margin:0; padding:0; box-sizing:border-box; font-family:'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        body { background:#f0f2f5; padding:20px; text-align: right; }
        .container { max-width:1400px; margin:0 auto; }
        .header { background:linear-gradient(135deg,#2c3e50,#34495e); color:white; padding:20px 30px; border-radius:12px; margin-bottom:30px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; }
        .header h1 { font-size:28px; }
        .header h1 i { margin-left:10px; }
        .header .subtitle { font-size:14px; opacity:0.8; }
        .header .nav-links { display:flex; gap:10px; flex-wrap:wrap; align-items:center; }
        .header .nav-links a { color:white; background:#34495e; padding:8px 16px; border-radius:6px; text-decoration:none; transition:0.3s; display:inline-flex; align-items:center; gap:5px; }
        .header .nav-links a:hover { background:#4a5f73; }
        .header .nav-links .btn-dashboard { background:#e67e22; }
        .header .nav-links .btn-dashboard:hover { background:#d35400; }
        .header .nav-links .btn-sales { background:#2ecc71; }
        .header .nav-links .btn-sales:hover { background:#27ae60; }

        .stats { display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:15px; margin-bottom:30px; }
        .stat-card { background:white; padding:15px; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,0.05); text-align:center; border-right:5px solid #3498db; }
        .stat-card .number { font-size:26px; font-weight:bold; color:#2c3e50; }
        .stat-card .label { color:#7f8c8d; margin-top:5px; font-size:13px; }
        .stat-card:nth-child(2) { border-right-color:#2ecc71; }
        .stat-card:nth-child(3) { border-right-color:#e67e22; }
        .stat-card:nth-child(4) { border-right-color:#9b59b6; }
        .stat-card:nth-child(5) { border-right-color:#e74c3c; }
        .stat-card:nth-child(6) { border-right-color:#1abc9c; }
        .stat-card:nth-child(7) { border-right-color:#34495e; }
        .stat-card:nth-child(8) { border-right-color:#f39c12; }

        .alert { padding:15px 20px; border-radius:8px; margin-bottom:20px; font-weight:500; }
        .alert-success { background:#d4edda; color:#155724; border:1px solid #c3e6cb; }
        .alert-error { background:#f8d7da; color:#721c24; border:1px solid #f5c6cb; }

        .btn { display:inline-block; padding:8px 18px; border:none; border-radius:6px; font-size:14px; cursor:pointer; transition:0.2s; text-decoration:none; }
        .btn-primary { background:#3498db; color:white; }
        .btn-primary:hover { background:#2980b9; }
        .btn-success { background:#2ecc71; color:white; }
        .btn-success:hover { background:#27ae60; }
        .btn-danger { background:#e74c3c; color:white; }
        .btn-danger:hover { background:#c0392b; }
        .btn-info { background:#1abc9c; color:white; }
        .btn-info:hover { background:#16a085; }
        .btn-secondary { background:#6c757d; color:white; }
        .btn-secondary:hover { background:#5a6268; }
        .btn-purple { background:#9b59b6; color:white; }
        .btn-purple:hover { background:#8e44ad; }
        .btn-sm { padding:6px 12px; font-size:12px; }

        .card { background:white; border-radius:12px; box-shadow:0 2px 15px rgba(0,0,0,0.08); padding:25px; margin-bottom:30px; }
        .card-header { font-size:20px; font-weight:600; margin-bottom:20px; border-bottom:2px solid #ecf0f1; padding-bottom:12px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; }
        .card-header i { margin-left:10px; color:#3498db; }

        .table-responsive { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; font-size:14px; }
        table th { background:#f8f9fa; text-align:right; padding:12px 10px; border-bottom:2px solid #dee2e6; }
        table td { padding:10px; border-bottom:1px solid #ecf0f1; }
        table tr:hover { background:#f8f9fa; }

        .badge { display:inline-block; padding:4px 10px; border-radius:20px; font-size:12px; font-weight:500; }
        .badge-success { background:#d4edda; color:#155724; }
        .badge-danger { background:#f8d7da; color:#721c24; }
        .badge-warning { background:#fff3cd; color:#856404; }
        .badge-info { background:#d1ecf1; color:#0c5460; }
        .badge-primary { background:#cce5ff; color:#004085; }
        .badge-purple { background:#e2d5f1; color:#4a235a; }

        .form-row { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:15px; margin-bottom:15px; }
        .form-group { display:flex; flex-direction:column; }
        .form-group label { font-weight:500; margin-bottom:5px; font-size:13px; color:#555; }
        .form-group input, .form-group select, .form-group textarea { padding:10px; border:1px solid #ddd; border-radius:6px; font-size:14px; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { outline:none; border-color:#3498db; box-shadow:0 0 0 3px rgba(52,152,219,0.2); }

        .tabs { display:flex; gap:10px; margin-bottom:25px; flex-wrap:wrap; }
        .tab-btn { padding:10px 25px; border:none; background:#ecf0f1; border-radius:30px; cursor:pointer; font-weight:500; transition:0.3s; }
        .tab-btn.active { background:#3498db; color:white; }
        .tab-btn:hover { background:#bdc3c7; }

        .tab-content { display:none; }
        .tab-content.active { display:block; }

        .search-box { display:flex; gap:10px; margin-bottom:20px; flex-wrap:wrap; }
        .search-box input { flex:1; padding:10px 15px; border:2px solid #ddd; border-radius:8px; font-size:15px; min-width:200px; }
        .search-box input:focus { outline:none; border-color:#3498db; }

        .customer-view-box { background:#f8f9fa; border-radius:8px; padding:20px; margin-bottom:20px; border-right:4px solid #3498db; }
        .customer-view-box p { margin-bottom:10px; }

        @media (max-width:768px) {
            body { padding:10px; }
            .header { flex-direction:column; text-align:center; gap:10px; }
            .header h1 { font-size:22px; }
            .stats { grid-template-columns:1fr 1fr; }
            .card { padding:15px; }
        }
    </style>
</head>
<body>
<div class="container">

    <!-- HEADER -->
    <div class="header">
        <div>
            <h1><i class="fas fa-users"></i> Customer and Product Management</h1>
            <span class="subtitle">Complete Electrical Shop Management System</span>
        </div>
        <div class="nav-links">
            <a href="admin_dashboard.php" class="btn-dashboard"><i class="fas fa-arrow-right"></i> Dashboard</a>
            <a href="products_management.php"><i class="fas fa-boxes"></i> Products</a>
            <a href="sales_management.php" class="btn-sales"><i class="fas fa-shopping-cart"></i> Sales Management</a>
            <span class="subtitle">نن: <?php echo date('Y-m-d H:i'); ?></span>
        </div>
    </div>

    <!-- STATS -->
    <div class="stats">
        <div class="stat-card"><div class="number"><?php echo $stats['total_customers']; ?></div><div class="label"><i class="fas fa-user"></i> Customers</div></div>
        <div class="stat-card"><div class="number"><?php echo $stats['total_brands']; ?></div><div class="label"><i class="fas fa-tags"></i> Brands</div></div>
        <div class="stat-card"><div class="number"><?php echo $stats['total_capacities']; ?></div><div class="label"><i class="fas fa-tachometer-alt"></i> Capacities</div></div>
        <div class="stat-card"><div class="number"><?php echo $stats['total_products']; ?></div><div class="label"><i class="fas fa-box"></i> Products</div></div>
        <div class="stat-card"><div class="number"><?php echo number_format($stats['total_stock']); ?></div><div class="label"><i class="fas fa-cubes"></i> Availability</div></div>
        <div class="stat-card"><div class="number"><?php echo $stats['low_stock_count']; ?></div><div class="label"><i class="fas fa-exclamation-triangle"></i> Low Stock</div></div>
        <div class="stat-card"><div class="number"><?php echo $stats['total_sales']; ?></div><div class="label"><i class="fas fa-shopping-cart"></i> Sales</div></div>
        <div class="stat-card"><div class="number"><?php echo number_format($stats['total_sales_amount'], 2); ?></div><div class="label"><i class="fas fa-chart-line"></i> Total Sales</div></div>
    </div>

    <!-- ALERTS -->
    <?php if ($success_msg): ?>
        <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo $success_msg; ?></div>
    <?php endif; ?>
    <?php if ($error_msg): ?>
        <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <!-- CUSTOMER VIEW -->
    <?php if ($view_customer): ?>
        <div class="card">
            <div class="card-header">
                <span><i class="fas fa-user"></i> Customer Information</span>
                <a href="?" class="btn btn-secondary btn-sm">Back</a>
            </div>
            <div class="customer-view-box">
                <p><strong>Name:</strong> <?php echo htmlspecialchars($view_customer['customer_name'], ENT_QUOTES, 'UTF-8'); ?></p>
                <p><strong>Phone Number:</strong> <?php echo htmlspecialchars($view_customer['phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?></p>
                <p><strong>Address:</strong> <?php echo htmlspecialchars($view_customer['address'] ?? '', ENT_QUOTES, 'UTF-8'); ?></p>
                <p><strong>Remaining Balance:</strong> <?php echo number_format($view_customer['current_balance'], 2); ?> AFN</p>
            </div>
        </div>
    <?php endif; ?>

    <!-- TABS (یوازې مشتریان او محصولات) -->
    <div class="tabs">
        <button type="button" class="tab-btn <?php echo $active_tab === 'customers' ? 'active' : ''; ?>" data-tab="customers" onclick="switchTab('customers', this)"><i class="fas fa-users"></i> Customers</button>
        <button type="button" class="tab-btn <?php echo $active_tab === 'products' ? 'active' : ''; ?>" data-tab="products" onclick="switchTab('products', this)"><i class="fas fa-box"></i> Products</button>
    </div>

    <!-- CUSTOMERS TAB -->
    <div id="customers" class="tab-content <?php echo $active_tab === 'customers' ? 'active' : ''; ?>">
        <div class="card">
            <div class="card-header">
                <span><i class="fas fa-list"></i> Customer List</span>
                <span class="badge badge-success">Total:<?php echo $stats['total_customers']; ?></span>
            </div>
            <div class="search-box">
                <form method="post" style="display:flex; gap:10px; width:100%; flex-wrap:wrap;">
                    <input type="text" name="search_term" placeholder="د تلیفون یا نوم له مخې لټون..." value="<?php echo htmlspecialchars($_POST['search_term'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    <button type="submit" name="search_customer" class="btn btn-primary"><i class="fas fa-search"></i> لټون</button>
                    <a href="?" class="btn btn-secondary"><i class="fas fa-sync-alt"></i> Reset Again</a>
                </form>
            </div>
            <div class="table-responsive">
                <table>
                    <thead><tr><th>ID</th><th>Name:</th><th>Phone Number:</th><th>Address:</th><th>Balance:AFN</th><th>Actions:</th></tr></thead>
                    <tbody>
                        <?php $list = $search_results !== null ? $search_results : $customers; ?>
                        <?php if (empty($list)): ?>
                            <tr><td colspan="6" style="text-align:center; color:#999;">No active customers found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($list as $c): ?>
                                <tr>
                                    <td><?php echo $c['customer_id']; ?></td>
                                    <td><strong><?php echo htmlspecialchars($c['customer_name'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                    <td><?php echo htmlspecialchars($c['phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($c['address'] ?? '', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo number_format($c['current_balance'], 2); ?></td>
                                    <td>
                                        <a href="?view_customer=<?php echo $c['customer_id']; ?>" class="btn btn-info btn-sm"><i class="fas fa-eye"></i></a>
                                        <form method="post" style="display:inline;" onsubmit="return confirm('آیا ډاډ یاست چې دا مشتری او د هغه ټول پلورونه حذف کړئ؟\');">
                                            <input type="hidden" name="customer_id" value="<?php echo $c['customer_id']; ?>">
                                            <button type="submit" name="delete_customer" class="btn btn-danger btn-sm"><i class="fas fa-trash"></i></button>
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

    <!-- PRODUCTS TAB -->
    <div id="products" class="tab-content <?php echo $active_tab === 'products' ? 'active' : ''; ?>">
        <div class="card">
            <div class="card-header">
                <span><i class="fas fa-box"></i> د محصولاتو لیست</span>
                <span class="badge badge-success">مجموع: <?php echo $stats['total_products']; ?></span>
            </div>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr><th>ID</th><th>Name:</th><th>Category:</th><th>Brand:</th><th>Capacity:</th><th>Price (AFN):</th><th> Availability:</th></tr>

                    </thead>
                    <tbody>
                        <?php if (empty($products)): ?>
                            <tr><td colspan="7" style="text-align:center; color:#999;">هیڅ محصول نشته</td></tr>
                        <?php else: ?>
                            <?php foreach ($products as $p): ?>
                                <tr>
                                    <td><?php echo $p['product_id']; ?></td>
                                    <td><strong><?php echo htmlspecialchars($p['product_name'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                    <td><?php echo htmlspecialchars($p['category_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($p['brand_name'] ?? 'نشته', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td>
                                        <?php if (!empty($p['capacity_name'])): ?>
                                            <span class="badge badge-purple"><?php echo htmlspecialchars($p['capacity_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <?php else: ?>
                                            <span style="color:#999;">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo number_format($p['selling_price'], 2); ?></td>
                                    <td><?php echo $p['stock_quantity']; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
function switchTab(tabId, btnEl)
{
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
    if (btnEl) btnEl.classList.add('active');
    const target = document.getElementById(tabId);
    if (target) target.classList.add('active');
}
</script>
</body>
</html>
