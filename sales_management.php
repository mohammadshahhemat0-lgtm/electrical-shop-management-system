<?php
// ============================================================
// FILE: sales_management.php
// Sales + Invoices
// ============================================================

require_once 'config.php';

// ============================================================
// VARIABLES
// ============================================================
$success_msg = '';
$error_msg = '';
$view_sale = null;
$view_sale_items = array();
$active_tab = 'sales';

if (isset($_GET['view_sale'])) {
    $view_sale = getSaleById((int)$_GET['view_sale']);
    if ($view_sale) { $view_sale_items = getSaleItems((int)$_GET['view_sale']); $active_tab = 'sales'; }
}

// ============================================================
// POST
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (isset($_POST['add_sale'])) {
        $active_tab = 'add-sale';
        $items = array();
        $total = 0;

        $pids = isset($_POST['product_id']) && is_array($_POST['product_id']) ? $_POST['product_id'] : array();
        $itemBrands = isset($_POST['item_brand_name']) && is_array($_POST['item_brand_name']) ? $_POST['item_brand_name'] : array();
        $itemCapacities = isset($_POST['item_capacity_name']) && is_array($_POST['item_capacity_name']) ? $_POST['item_capacity_name'] : array();
        $qties = isset($_POST['quantity']) && is_array($_POST['quantity']) ? $_POST['quantity'] : array();
        $prices = isset($_POST['selling_price']) && is_array($_POST['selling_price']) ? $_POST['selling_price'] : array();
        $discs = isset($_POST['discount_amount']) && is_array($_POST['discount_amount']) ? $_POST['discount_amount'] : array();

        $count = max(count($pids), count($itemBrands), count($itemCapacities), count($qties), count($prices), count($discs));

        for ($i = 0; $i < $count; $i++) {
            $qty = (int)convertToEnglishNumbers($qties[$i] ?? 0);
            if ($qty <= 0) continue;

            $pid = trim((string)($pids[$i] ?? ''));
            if ($pid === '') continue;

            $ib = trim((string)($itemBrands[$i] ?? ''));
            $ica = trim((string)($itemCapacities[$i] ?? ''));
            $price = (float)convertToEnglishNumbers($prices[$i] ?? 0);
            $disc = (float)convertToEnglishNumbers($discs[$i] ?? 0);

            if ($price < 0) $price = 0;
            if ($disc < 0) $disc = 0;

            $sub = ($qty * $price) - $disc;
            if ($sub < 0) $sub = 0;

            $items[] = array(
                'product_id' => (int)$pid, 'product_name' => '',
                'brand_name' => $ib, 'capacity_name' => $ica,
                'quantity' => $qty, 'selling_price' => $price,
                'discount_amount' => $disc, 'subtotal' => $sub
            );
            $total += $sub;
        }

        if (empty($items)) {
            $error_msg = "Please select at least one product.";
        } else {
            /*
            |--------------------------------------------------------------------------
            | PAID AMOUNT VALIDATION
            |--------------------------------------------------------------------------
            |
            | IMPORTANT:
            | If Total = 2000 and Paid = 2500, the sale MUST NOT be saved.
            | Do not change Paid to Total automatically.
            | The validation must happen on the server before addSale().
            |--------------------------------------------------------------------------
            */
            $paid = (float)convertToEnglishNumbers($_POST['paid_amount'] ?? 0);

            if ($paid < 0) {
                $error_msg = "The paid amount cannot be negative.";
            } elseif (round($paid, 2) > round($total, 2)) {
                $error_msg =
                    "You entered more than the total amount. "
                    . "The total amount is "
                    . number_format($total, 2)
                    . " AFN, but you entered "
                    . number_format($paid, 2)
                    . " AFN. Please enter the correct amount.";
            } else {
                $due = round($total - $paid, 2);
                if ($due <= 0) $status = 'paid';
                elseif ($paid > 0) $status = 'partial';
                else $status = 'due';

                $data = array(
                    'customer_name' => $_POST['customer_name'] ?? '',
                    'customer_phone' => $_POST['customer_phone'] ?? '',
                    'customer_address' => $_POST['customer_address'] ?? '',
                    'user_id' => 1,
                    'invoice_number' => $_POST['invoice_number'] ?? '',
                    'sale_date' => $_POST['sale_date'] ?? date('Y-m-d'),
                    'total_amount' => $total, 'discount_amount' => 0, 'tax_amount' => 0,
                    'paid_amount' => $paid, 'due_amount' => $due,
                    'payment_status' => $status, 'notes' => $_POST['notes'] ?? '',
                    'items' => $items
                );

                try {
                    $result = addSale($data);
                    if ($result && !empty($result['sale_id'])) {
                        if (!empty($result['invoice_changed'])) {
                            $success_msg = "Sale saved successfully. New invoice number: " . htmlspecialchars($result['invoice_number'], ENT_QUOTES, 'UTF-8');
                        } else {
                            $success_msg = "Sale saved successfully. Invoice: " . htmlspecialchars($result['invoice_number'], ENT_QUOTES, 'UTF-8');
                        }
                        $_POST = array();
                        $active_tab = 'sales';
                    } else {
                        $error_msg = "Failed to save the sale.";
                    }
                } catch (Exception $e) {
                    $error_msg = $e->getMessage();
                }
            }
        }
    }

    if (isset($_POST['delete_sale'])) {
        $active_tab = 'sales';
        $sid = (int)($_POST['sale_id'] ?? 0);
        if ($sid > 0) {
            if (deleteSale($sid)) $success_msg = "Sale deleted. Stock and customer balance have been restored.";
            else $error_msg = "Failed to delete the sale.";
        }
    }
}

// ============================================================
// LOAD DATA
// ============================================================
$stats = getStats();
$sales = getRecentSales(20);
$all_products_for_sale = getActiveProductsForSale();
$brands = getAllBrands();
$capacities = getAllCapacities();

// Group capacities by brand
$capacitiesByBrand = array();
foreach ($capacities as $cap) {
    $bId = !empty($cap['brand_id']) ? (string)$cap['brand_id'] : '0';
    if (!isset($capacitiesByBrand[$bId])) $capacitiesByBrand[$bId] = array();
    $capacitiesByBrand[$bId][] = array(
        'id' => (int)$cap['capacity_id'],
        'name' => $cap['capacity_name']
    );
}

// All capacities
$allCapacitiesList = array();
foreach ($capacities as $cap) {
    $allCapacitiesList[] = array(
        'id' => (int)$cap['capacity_id'],
        'name' => $cap['capacity_name'],
        'brand_id' => !empty($cap['brand_id']) ? (int)$cap['brand_id'] : 0
    );
}
?>
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sales Management</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <style>
        * { margin:0; padding:0; box-sizing:border-box; font-family:'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        body { background:#f0f2f5; padding:20px; text-align: left; }
        .container { max-width:1400px; margin:0 auto; }
        .header { background:linear-gradient(135deg,#2c3e50,#34495e); color:white; padding:20px 30px; border-radius:12px; margin-bottom:30px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; }
        .header h1 { font-size:28px; }
        .header h1 i { margin-right:10px; }
        .header .subtitle { font-size:14px; opacity:0.8; }
        .header .nav-links { display:flex; gap:10px; flex-wrap:wrap; align-items:center; }
        .header .nav-links a { color:white; background:#34495e; padding:8px 16px; border-radius:6px; text-decoration:none; transition:0.3s; display:inline-flex; align-items:center; gap:5px; }
        .header .nav-links a:hover { background:#4a5f73; }
        .header .nav-links .btn-dashboard { background:#e67e22; }
        .header .nav-links .btn-dashboard:hover { background:#d35400; }
        .header .nav-links .btn-customers { background:#3498db; }
        .header .nav-links .btn-customers:hover { background:#2980b9; }
        .stats { display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:15px; margin-bottom:30px; }
        .stat-card { background:white; padding:15px; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,0.05); text-align:center; border-left:5px solid #3498db; }
        .stat-card .number { font-size:26px; font-weight:bold; color:#2c3e50; }
        .stat-card .label { color:#7f8c8d; margin-top:5px; font-size:13px; }
        .stat-card:nth-child(2) { border-left-color:#2ecc71; }
        .stat-card:nth-child(3) { border-left-color:#e67e22; }
        .stat-card:nth-child(4) { border-left-color:#9b59b6; }
        .stat-card:nth-child(5) { border-left-color:#e74c3c; }
        .stat-card:nth-child(6) { border-left-color:#1abc9c; }
        .stat-card:nth-child(7) { border-left-color:#34495e; }
        .stat-card:nth-child(8) { border-left-color:#f39c12; }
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
        .card-header i { margin-right:10px; color:#3498db; }
        .table-responsive { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; font-size:14px; }
        table th { background:#f8f9fa; text-align:left; padding:12px 10px; border-bottom:2px solid #dee2e6; }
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

        .item-row { background:#f8f9fa; padding:15px; border-radius:8px; margin-bottom:10px; display:grid; grid-template-columns:1.5fr 1fr 0.9fr .55fr .75fr .7fr .35fr; gap:10px; align-items:end; border-left:3px solid #3498db; }
        .item-row .form-group { margin-bottom:0; }
        .total-row { background:#e8f4fd; padding:15px; border-radius:8px; display:grid; grid-template-columns:1fr 1fr 1fr; gap:15px; margin-top:10px; }
        .total-row .form-group label { font-weight:700; color:#2c3e50; }
        .total-row .form-group input { background:#fff; font-weight:700; font-size:16px; }

        .customer-info-box { background:#d4edda; padding:12px; border-radius:8px; margin-bottom:15px; border-left:4px solid #28a745; }
        .brand-info-box { background:#fff3cd; padding:12px; border-radius:8px; margin-bottom:15px; border-left:4px solid #f39c12; }
        .capacity-info-box { background:#e2d5f1; padding:12px; border-radius:8px; margin-bottom:15px; border-left:4px solid #9b59b6; }

        .item-brand-select { border:2px solid #f39c12 !important; background:#fffbf0 !important; }
        .item-capacity-select { border:2px solid #9b59b6 !important; background:#faf5ff !important; }
        .product-detail-panel strong { color:#1f4e79; }
        .sale-product-select option { padding:6px; }
        .item-row-count { font-size:12px; color:#3498db; font-weight:600; margin-left:6px; }

        @media print {
            @page { margin: 10mm; }
            html, body { background:white !important; margin:0 !important; padding:0 !important; width:100% !important; }
            body * { visibility:hidden !important; }
            .printable-area, .printable-area * { visibility:visible !important; }
            .printable-area { display:block !important; position:absolute !important; top:0 !important; right:0 !important; left:0 !important; width:100% !important; margin:0 !important; padding:0 !important; background:white !important; border:none !important; box-shadow:none !important; }
            .printable-area .btn, .printable-area button, .printable-area a.btn { display:none !important; visibility:hidden !important; }
            .printable-area table th, .printable-area table td { border:1px solid #000 !important; padding:8px !important; }
            .printable-area table th { background:#f5f5f5 !important; }
        }
        @media (max-width:1200px) { .item-row { grid-template-columns:1.5fr 1fr 1fr .6fr .8fr .8fr .4fr; } }
        @media (max-width:1000px) { .item-row { grid-template-columns:1fr 1fr 1fr; } }
        @media (max-width:768px) {
            body { padding:10px; }
            .header { flex-direction:column; text-align:center; gap:10px; }
            .header h1 { font-size:22px; }
            .stats { grid-template-columns:1fr 1fr; }
            .item-row { grid-template-columns:1fr; }
            .total-row { grid-template-columns:1fr; }
            .card { padding:15px; }
        }

        /* Responsive layout improvements */
        html { -webkit-text-size-adjust: 100%; scroll-behavior: smooth; }
        body { min-width: 320px; padding: clamp(8px, 2vw, 22px); overflow-x: hidden; }
        .container { width: 100%; max-width: 1500px; }
        .header { gap: 18px; padding: clamp(16px, 2.2vw, 28px); }
        .header > div, .header .nav-links, .card, .form-group, .item-row > *, .total-row > * { min-width: 0; }
        .header .nav-links { max-width: 100%; }
        .header .nav-links a { justify-content: center; white-space: normal; }
        .stats { grid-template-columns: repeat(auto-fit, minmax(min(100%, 155px), 1fr)); }
        .card { width: 100%; padding: clamp(14px, 2vw, 26px); }
        .card-header { gap: 12px; }
        .table-responsive { width: 100%; max-width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .table-responsive table { min-width: 760px; }
        .form-row { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        .form-group input, .form-group select, .form-group textarea { display: block; width: 100%; max-width: 100%; min-width: 0; }
        .item-row {
            grid-template-columns:
                minmax(220px, 2fr)
                minmax(130px, 1fr)
                minmax(130px, 1fr)
                minmax(85px, .55fr)
                minmax(115px, .85fr)
                minmax(115px, .85fr)
                minmax(44px, .3fr);
            gap: 12px;
            align-items: end;
        }
        .item-row .form-group { min-width: 0; }
        .item-row .form-group label { line-height: 1.6; overflow-wrap: anywhere; }
        .item-row .form-group input, .item-row .form-group select { min-width: 0; width: 100%; }
        .item-row .form-group .product-search-input {
            display: block; min-height: 42px; border: 1px solid #cbd5e1; border-radius: 8px;
            padding: 9px 12px; background: #fff; color: #111827; box-sizing: border-box;
        }
        .item-row .form-group .product-search-input:focus {
            outline: none; border-color: #35d0ba; box-shadow: 0 0 0 3px rgba(53, 208, 186, .16);
        }
        .product-search-results {
            position:absolute;top:calc(100% + 3px);right:0;left:0;z-index:9999;
            max-height:280px;overflow-y:auto;background:#fff;border:1px solid #cbd5e1;
            border-radius:8px;box-shadow:0 8px 22px rgba(15,23,42,.16);
        }
        .product-search-result {
            display:block;width:100%;padding:10px 12px;border:0;border-bottom:1px solid #edf2f7;
            background:#fff;color:#1f2937;text-align:left;cursor:pointer;font:inherit;line-height:1.6;
        }
        .product-search-result:last-child { border-bottom:0; }
        .product-search-result:hover,.product-search-result.active { background:#e6fffa;color:#0f766e; }
        .product-search-result small { display:block;color:#64748b;font-size:12px; }
        .product-search-empty { padding:12px;color:#64748b;text-align:center;font-size:13px; }
        .item-row .remove-item-btn { width: 100%; min-height: 40px; }
        .total-row { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        .total-row input { width: 100%; min-width: 0; }
        .tabs { gap: 8px; }
        .tab-btn { max-width: 100%; white-space: normal; }
        .btn { max-width: 100%; }

        @media (max-width: 1250px) {
            .item-row { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .item-row .form-group:first-child { grid-column: span 3; }
            .item-row .form-group:last-child { align-self: end; }
        }
        @media (max-width: 900px) {
            .header { flex-direction: column; align-items: stretch; text-align: center; }
            .header .nav-links { justify-content: center; }
            .form-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .item-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .item-row .form-group:first-child { grid-column: span 2; }
            .total-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 560px) {
            body { padding: 8px; }
            .header { padding: 16px 12px; border-radius: 10px; }
            .header h1 { font-size: 21px; line-height: 1.5; }
            .header .nav-links { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
            .header .nav-links a { padding: 10px 8px; font-size: 12px; }
            .stats { gap: 8px; margin-bottom: 16px; }
            .stat-card { padding: 12px 8px; border-radius: 9px; }
            .stat-card .number { font-size: clamp(17px, 5vw, 23px); overflow-wrap: anywhere; }
            .stat-card .label { font-size: 12px; line-height: 1.6; }
            .card { padding: 12px; margin-bottom: 16px; border-radius: 10px; }
            .card-header { font-size: 17px; align-items: flex-start; line-height: 1.7; }
            .form-row, .item-row, .total-row { grid-template-columns: minmax(0, 1fr); gap: 12px; }
            .item-row .form-group:first-child { grid-column: auto; }
            .item-row { padding: 12px; }
            .item-row .form-group:last-child { display: flex; justify-content: flex-start; }
            .item-row .remove-item-btn { width: auto; min-width: 48px; }
            .tabs { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .tab-btn { padding: 10px 8px; font-size: 13px; line-height: 1.6; }
            .btn { padding: 9px 12px; white-space: normal; }
            #add-sale-item { width: 100%; }
            .table-responsive table { min-width: 700px; font-size: 12px; }
            .table-responsive th, .table-responsive td { padding: 8px 7px; }
            .alert { padding: 12px; line-height: 1.8; overflow-wrap: anywhere; }
        }
        @media print {
            body { padding: 0 !important; min-width: 0 !important; }
            .table-responsive { overflow: visible !important; }
            .table-responsive table { min-width: 0 !important; width: 100% !important; }
        }
    </style>
</head>

<body>
<div class="container">

    <!-- HEADER -->
    <div class="header">
        <div>
            <h1><i class="fas fa-shopping-cart"></i> Sales Management</h1>
            <span class="subtitle">Complete electronic store system</span>
        </div>
        <div class="nav-links">
            <a href="admin_dashboard.php" class="btn-dashboard"><i class="fas fa-arrow-left"></i> Dashboard</a>
            <a href="products_management.php"><i class="fas fa-boxes"></i> Products</a>
            <a href="customer_management.php" class="btn-customers"><i class="fas fa-users"></i> Customer Management</a>
            <span class="subtitle">Today: <?php echo date('Y-m-d H:i'); ?></span>
        </div>
    </div>

    <!-- STATS -->
    <div class="stats">
        <div class="stat-card"><div class="number"><?php echo $stats['total_customers']; ?></div><div class="label"><i class="fas fa-user"></i> Customers</div></div>
        <div class="stat-card"><div class="number"><?php echo $stats['total_brands']; ?></div><div class="label"><i class="fas fa-tags"></i> Brands</div></div>
        <div class="stat-card"><div class="number"><?php echo $stats['total_capacities']; ?></div><div class="label"><i class="fas fa-tachometer-alt"></i> Capacities</div></div>
        <div class="stat-card"><div class="number"><?php echo $stats['total_products']; ?></div><div class="label"><i class="fas fa-box"></i> Products</div></div>
        <div class="stat-card"><div class="number"><?php echo number_format($stats['total_stock']); ?></div><div class="label"><i class="fas fa-cubes"></i> Stock</div></div>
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

    <!-- SALE VIEW (Printable) -->
    <?php if ($view_sale): ?>
        <div class="card printable-area" style="border:2px dashed #3498db;">
            <div class="card-header">
                <span><i class="fas fa-file-invoice"></i> Invoice Details #<?php echo htmlspecialchars($view_sale['invoice_number'], ENT_QUOTES, 'UTF-8'); ?></span>
                <button type="button" onclick="window.print()" class="btn btn-secondary btn-sm"><i class="fas fa-print"></i> Print</button>
            </div>
            <div style="margin-bottom:20px;">
                <p><strong>Customer:</strong> <?php echo htmlspecialchars($view_sale['customer_name'] ?? 'New Customer', ENT_QUOTES, 'UTF-8'); ?></p>
                <p><strong>Phone:</strong> <?php echo htmlspecialchars($view_sale['phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?></p>
                <p><strong>Address:</strong> <?php echo htmlspecialchars($view_sale['address'] ?? '', ENT_QUOTES, 'UTF-8'); ?></p>
                <p><strong>Date:</strong> <?php echo htmlspecialchars($view_sale['sale_date'], ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
            <div class="table-responsive">
                <table style="margin-bottom:20px;">
                    <thead>
                        <tr>
                            <th>#</th><th>Product</th><th>Brand</th><th>Capacity</th>
                            <th>Quantity</th><th>Price</th><th>Discount</th><th>Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($view_sale_items)): ?>
                            <tr><td colspan="8" style="text-align:center;">No products found for this invoice.</td></tr>
                        <?php else: ?>
                            <?php $idx = 1; foreach ($view_sale_items as $vi): ?>
                                <tr>
                                    <td><?php echo $idx++; ?></td>
                                    <td><?php echo htmlspecialchars($vi['product_name'] ?? 'Product', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td>
                                        <?php $db = $vi['brand_name'] ?? ($vi['product_brand_name'] ?? 'N/A'); ?>
                                        <span class="badge badge-warning"><?php echo htmlspecialchars($db, ENT_QUOTES, 'UTF-8'); ?></span>
                                    </td>
                                    <td>
                                        <?php if (!empty($vi['capacity_name'])): ?>
                                            <span class="badge badge-purple"><?php echo htmlspecialchars($vi['capacity_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <?php else: ?>
                                            <span style="color:#999;">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo (int)$vi['quantity']; ?></td>
                                    <td><?php echo number_format($vi['selling_price'], 2); ?></td>
                                    <td><?php echo number_format($vi['discount_amount'], 2); ?></td>
                                    <td><?php echo number_format($vi['subtotal'], 2); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div>
                <p><strong>Total Amount:</strong> <?php echo number_format($view_sale['total_amount'], 2); ?> AFN</p>
                <p><strong>Paid:</strong> <?php echo number_format($view_sale['paid_amount'], 2); ?> AFN</p>
                <p><strong>Remaining:</strong> <?php echo number_format($view_sale['due_amount'], 2); ?> AFN</p>
            </div>
            <div style="margin-top:15px;"><a href="?" class="btn btn-primary btn-sm">Back</a></div>
        </div>
    <?php endif; ?>

    <!-- TABS -->
    <div class="tabs">
        <button type="button" class="tab-btn <?php echo $active_tab === 'sales' ? 'active' : ''; ?>" data-tab="sales" onclick="switchTab('sales', this)"><i class="fas fa-shopping-cart"></i> Sales History</button>
        <button type="button" class="tab-btn <?php echo $active_tab === 'add-sale' ? 'active' : ''; ?>" data-tab="add-sale" onclick="switchTab('add-sale', this)"><i class="fas fa-plus-circle"></i> New Sale</button>
    </div>

    <!-- SALES TAB -->
    <div id="sales" class="tab-content <?php echo $active_tab === 'sales' ? 'active' : ''; ?>">
        <div class="card">
            <div class="card-header"><span><i class="fas fa-shopping-cart"></i> Sales History</span></div>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr><th>ID</th><th>Customer</th><th>Invoice</th><th>Date</th><th>Total AFN</th><th>Paid</th><th>Remaining</th><th>Status</th><th>Actions</th></tr>
                    </thead>
                    <tbody>
                        <?php if (empty($sales)): ?>
                            <tr><td colspan="9" style="text-align:center; color:#999;">No sales yet</td></tr>
                        <?php else: ?>
                            <?php foreach ($sales as $s): ?>
                                <tr>
                                    <td><?php echo $s['sale_id']; ?></td>
                                    <td><?php echo htmlspecialchars($s['customer_name'] ?? 'New Customer', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($s['invoice_number'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo $s['sale_date']; ?></td>
                                    <td><?php echo number_format($s['total_amount'], 2); ?></td>
                                    <td><?php echo number_format($s['paid_amount'], 2); ?></td>
                                    <td><?php echo number_format($s['due_amount'], 2); ?></td>
                                    <td>
                                        <?php
                                        if ($s['payment_status'] === 'paid') { $bc = 'badge-success'; $st = 'Paid'; }
                                        elseif ($s['payment_status'] === 'partial') { $bc = 'badge-warning'; $st = 'Partial'; }
                                        else { $bc = 'badge-danger'; $st = 'Due'; }
                                        ?>
                                        <span class="badge <?php echo $bc; ?>"><?php echo $st; ?></span>
                                    </td>
                                    <td>
                                        <a href="?view_sale=<?php echo $s['sale_id']; ?>" class="btn btn-info btn-sm"><i class="fas fa-eye"></i></a>
                                        <form method="post" style="display:inline;" onsubmit="return confirm('Are you sure you want to delete this sale?');">
                                            <input type="hidden" name="sale_id" value="<?php echo $s['sale_id']; ?>">
                                            <button type="submit" name="delete_sale" class="btn btn-danger btn-sm"><i class="fas fa-trash"></i></button>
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

    <!-- ADD SALE TAB -->
    <div id="add-sale" class="tab-content <?php echo $active_tab === 'add-sale' ? 'active' : ''; ?>">
        <div class="card">
            <div class="card-header"><span><i class="fas fa-plus-circle"></i> Register New Sale</span></div>
            <form method="post" onsubmit="calculateTotal(); return confirm('Are you sure you want to save this sale?');">
                <div class="customer-info-box">
                    <h4 style="margin-bottom:10px;"><i class="fas fa-user"></i> Customer Information</h4>
                    <div class="form-row">
                        <div class="form-group"><label>Customer Name</label><input type="text" name="customer_name" placeholder="e.g. Ahmad Khan" value="<?php echo htmlspecialchars($_POST['customer_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" required></div>
                        <div class="form-group"><label>Phone Number</label><input type="text" name="customer_phone" placeholder="0770123456" value="<?php echo htmlspecialchars($_POST['customer_phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" required></div>
                        <div class="form-group"><label>Address</label><input type="text" name="customer_address" placeholder="Kabul, Afghanistan" value="<?php echo htmlspecialchars($_POST['customer_address'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"></div>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group"><label>Invoice Number</label><input type="text" name="invoice_number" value="<?php echo htmlspecialchars($_POST['invoice_number'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" placeholder="Leave empty to generate automatically"></div>
                    <div class="form-group"><label>Date</label><input type="date" name="sale_date" value="<?php echo htmlspecialchars($_POST['sale_date'] ?? date('Y-m-d'), ENT_QUOTES, 'UTF-8'); ?>" required></div>
                    <div class="form-group"><label>Notes</label><input type="text" name="notes" value="<?php echo htmlspecialchars($_POST['notes'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"></div>
                </div>

                <h4 style="margin:20px 0 10px;">
                    <i class="fas fa-cubes"></i> Items
                    <span id="itemCounter" class="item-row-count">1 item</span>
                    <small style="color:#e67e22; font-size:12px; margin-left:10px;">
                        <i class="fas fa-info-circle"></i> Select a product — brand and capacity will be filled automatically
                    </small>
                </h4>

                <div id="sale-items-container">
                    <div class="item-row">
                        <div class="form-group">
                            <label>Product <span style="color:red;">*</span></label>
                            <div class="product-search-wrap" style="position:relative;margin-bottom:8px;">
                                <input type="search"
                                       class="product-search-input"
                                       placeholder="Type the first letter or name of the item..."
                                       autocomplete="off"
                                       aria-label="Product search"
                                       aria-expanded="false"
                                       style="margin-bottom:0;">
                                <div class="product-search-results" role="listbox" style="display:none;"></div>
                            </div>

                            <select name="product_id[]" class="sale-product-select" required>
                                <option value="">Select a product from the list</option>
                                <?php foreach ($all_products_for_sale as $pr): ?>
                                    <option value="<?php echo (int)$pr['product_id']; ?>"
                                            data-price="<?php echo htmlspecialchars((string)$pr['selling_price'], ENT_QUOTES, 'UTF-8'); ?>"
                                            data-stock="<?php echo (int)$pr['stock_quantity']; ?>"
                                            data-brand-id="<?php echo (int)($pr['brand_id'] ?? 0); ?>"
                                            data-brand-name="<?php echo htmlspecialchars($pr['brand_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-capacity-id="<?php echo (int)($pr['capacity_id'] ?? 0); ?>"
                                            data-capacity-name="<?php echo htmlspecialchars($pr['capacity_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            title="<?php echo htmlspecialchars('Product: '.($pr['product_name'] ?? '').' | Brand: '.($pr['brand_name'] ?? 'N/A').' | Capacity: '.($pr['capacity_name'] ?? 'N/A').' | Stock: '.($pr['stock_quantity'] ?? 0).' | Price: '.($pr['selling_price'] ?? 0).' AFN', ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php
                                        echo htmlspecialchars($pr['product_name'] ?? 'Product', ENT_QUOTES, 'UTF-8')
                                            . ' | ' . htmlspecialchars($pr['brand_name'] ?? 'No brand', ENT_QUOTES, 'UTF-8')
                                            . ' | ' . htmlspecialchars($pr['capacity_name'] ?? 'No capacity', ENT_QUOTES, 'UTF-8')
                                            . ' | Stock: ' . (int)($pr['stock_quantity'] ?? 0)
                                            . ' | ' . number_format((float)($pr['selling_price'] ?? 0), 2) . ' AFN';
                                        ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="product-detail-panel" aria-live="polite" style="display:none;margin-top:8px;padding:10px;background:#eaf4ff;border:1px solid #b8d8f5;border-radius:6px;font-size:13px;line-height:1.8;"></div>
                        </div>

                        <div class="form-group">
                            <label><i class="fas fa-tags" style="color:#f39c12;"></i> Brand</label>
                            <select name="item_brand_name[]" class="item-brand-select">
                                <option value="">Select brand</option>
                                <?php foreach ($brands as $b): ?>
                                    <option value="<?php echo htmlspecialchars($b['brand_name'], ENT_QUOTES, 'UTF-8'); ?>"
                                            data-brand-id="<?php echo (int)$b['brand_id']; ?>">
                                        <?php echo htmlspecialchars($b['brand_name'], ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label><i class="fas fa-tachometer-alt" style="color:#9b59b6;"></i> Capacity</label>
                            <select name="item_capacity_name[]" class="item-capacity-select">
                                <option value="">Select capacity</option>
                                <?php foreach ($capacities as $cap): ?>
                                    <option value="<?php echo htmlspecialchars($cap['capacity_name'], ENT_QUOTES, 'UTF-8'); ?>"
                                            data-capacity-id="<?php echo (int)$cap['capacity_id']; ?>"
                                            data-brand-id="<?php echo (int)($cap['brand_id'] ?? 0); ?>">
                                        <?php echo htmlspecialchars($cap['capacity_name'], ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group"><label>Quantity</label><input type="number" name="quantity[]" class="sale-quantity" value="1" min="1" step="1" required></div>
                        <div class="form-group"><label>Price AFN</label><input type="text" inputmode="decimal" name="selling_price[]" class="sale-price" placeholder="e.g. 500" required oninput="validateNumeric(this); calculateTotal();"></div>
                        <div class="form-group"><label>Discount AFN</label><input type="text" inputmode="decimal" name="discount_amount[]" class="sale-discount" placeholder="0" value="0" oninput="validateNumeric(this); calculateTotal();"></div>
                        <div class="form-group"><button type="button" class="btn btn-danger btn-sm remove-item-btn"><i class="fas fa-times"></i></button></div>
                    </div>
                </div>

                <div style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:15px;">
                    <button type="button" id="add-sale-item" class="btn btn-primary"><i class="fas fa-plus"></i> Add More Products</button>
                </div>

                <div class="total-row">
                    <div class="form-group"><label>Total AFN</label><input type="number" step="0.01" id="total_amount_display" readonly></div>
                    <div class="form-group"><label>Paid Amount AFN</label><input type="text" inputmode="decimal" name="paid_amount" id="paid_amount" value="0" oninput="validateNumeric(this); calculateTotal();"></div>
                    <div class="form-group"><label>Remaining / Debt AFN</label><input type="number" step="0.01" id="due_amount_display" readonly></div>
                </div>

                <input type="hidden" name="total_amount" id="total_amount_hidden" value="0">
                <input type="hidden" name="due_amount" id="due_amount_hidden" value="0">

                <hr style="margin:20px 0;">

                <button type="submit" name="add_sale" class="btn btn-success" style="font-size:18px; padding:12px 40px;"><i class="fas fa-save"></i> Save Sale</button>
            </form>
        </div>
    </div>
</div>

<script>
// ============================================================
// List of all capacities (with brand ID)
// ============================================================
const allCapacities = <?php echo json_encode($allCapacitiesList); ?>;

// ============================================================
// Capacities grouped by brand (key = brand_id)
// ============================================================
const capacitiesByBrand = <?php echo json_encode($capacitiesByBrand); ?>;

// ============================================================
// TAB SWITCHING
// ============================================================
function switchTab(tabId, btnEl)
{
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
    if (btnEl) btnEl.classList.add('active');
    const target = document.getElementById(tabId);
    if (target) target.classList.add('active');
}

// ============================================================
// VALIDATE NUMERIC
// ============================================================
function validateNumeric(input)
{
    let value = input.value;
    const persian = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
    const arabic = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
    const english = ['0','1','2','3','4','5','6','7','8','9'];
    for (let i = 0; i < 10; i++) {
        value = value.replace(new RegExp(persian[i], 'g'), english[i]);
        value = value.replace(new RegExp(arabic[i], 'g'), english[i]);
    }
    value = value.replace(/[^0-9.]/g, '');
    const parts = value.split('.');
    if (parts.length > 2) value = parts[0] + '.' + parts.slice(1).join('');
    if (value.indexOf('.') === 0) value = '0' + value;
    input.value = value;
}

// ============================================================
// CALCULATE TOTAL
// ============================================================
function calculateTotal()
{
    let total = 0;
    document.querySelectorAll('#sale-items-container .item-row').forEach(row => {
        const qtyE = row.querySelector('.sale-quantity');
        const priceE = row.querySelector('.sale-price');
        const discE = row.querySelector('.sale-discount');
        if (!qtyE || !priceE || !discE) return;

        const qty = parseInt(qtyE.value, 10) || 0;
        const price = parseFloat(priceE.value.replace(/[^0-9.]/g, '')) || 0;
        const disc = parseFloat(discE.value.replace(/[^0-9.]/g, '')) || 0;

        let sub = (qty * price) - disc;
        if (sub < 0) sub = 0;
        total += sub;
    });

    const paid = parseFloat(document.getElementById('paid_amount').value.replace(/[^0-9.]/g, '')) || 0;
    const due = Math.max(0, total - paid);

    document.getElementById('total_amount_display').value = total.toFixed(2);
    document.getElementById('total_amount_hidden').value = total.toFixed(2);
    document.getElementById('due_amount_display').value = due.toFixed(2);
    document.getElementById('due_amount_hidden').value = due.toFixed(2);

    const dueField = document.getElementById('due_amount_display');
    if (due > 0) { dueField.style.background = '#f8d7da'; dueField.style.color = '#721c24'; }
    else { dueField.style.background = '#d4edda'; dueField.style.color = '#155724'; }

    const counter = document.getElementById('itemCounter');
    const rows = document.querySelectorAll('#sale-items-container .item-row');
    if (counter) counter.textContent = rows.length + (rows.length === 1 ? ' item' : ' items');
}

// ============================================================
// Set the brand dropdown by brand ID
// ============================================================
function selectBrandById(row, brandId)
{
    const brandSel = row.querySelector('.item-brand-select');
    if (!brandSel) return;

    brandId = String(brandId || '').trim();
    if (brandId === '' || brandId === '0') {
        brandSel.selectedIndex = 0;
        return;
    }

    let found = false;
    for (let i = 0; i < brandSel.options.length; i++) {
        const optBrandId = String(brandSel.options[i].getAttribute('data-brand-id') || '').trim();
        if (optBrandId === brandId) {
            brandSel.selectedIndex = i;
            found = true;
            break;
        }
    }
    if (!found) brandSel.selectedIndex = 0;
}

// ============================================================
// Update the capacity dropdown (filtered by brand)
// ============================================================
function updateCapacityDropdown(row, brandId, selectedCapacityId)
{
    const sel = row.querySelector('.item-capacity-select');
    if (!sel) return;

    brandId = String(brandId || '').trim();
    selectedCapacityId = String(selectedCapacityId || '').trim();

    // Build the filtered list
    let caps = [];
    if (brandId !== '' && brandId !== '0') {
        // Only capacities of this brand
        caps = allCapacities.filter(c => String(c.brand_id) === brandId);
    } else {
        // All capacities
        caps = allCapacities.slice();
    }

    // Rebuild the dropdown
    sel.innerHTML = '<option value="">Select capacity</option>';
    caps.forEach(c => {
        const o = document.createElement('option');
        o.value = c.name;
        o.textContent = c.name;
        o.setAttribute('data-capacity-id', c.id);
        o.setAttribute('data-brand-id', c.brand_id);
        sel.appendChild(o);
    });

    // Set the selected capacity
    if (selectedCapacityId !== '' && selectedCapacityId !== '0') {
        let found = false;
        for (let i = 0; i < sel.options.length; i++) {
            const optCapId = String(sel.options[i].getAttribute('data-capacity-id') || '').trim();
            if (optCapId === selectedCapacityId) {
                sel.selectedIndex = i;
                found = true;
                break;
            }
        }
        if (!found) sel.selectedIndex = 0;
    }
}

// ============================================================
// Set brand and capacity when a product is selected
// ============================================================

// Live search: first match from the start of name/brand/capacity, then match anywhere in the text.
function normalizeProductSearch(value) {
    return String(value || '').toLocaleLowerCase().trim().replace(/\s+/g, ' ');
}

function getSaleProductSearchText(option) {
    return normalizeProductSearch([
        option.textContent || '',
        option.getAttribute('data-brand-name') || '',
        option.getAttribute('data-capacity-name') || ''
    ].join(' '));
}

function closeProductSearch(input) {
    if (!input) return;
    const wrap = input.closest('.product-search-wrap');
    const results = wrap && wrap.querySelector('.product-search-results');
    if (results) { results.style.display = 'none'; results.innerHTML = ''; }
    input.setAttribute('aria-expanded', 'false');
    input.removeAttribute('aria-activedescendant');
}

function chooseSaleProduct(input, option) {
    if (!input || !option || !option.value) return;
    const row = input.closest('.item-row');
    const select = row && row.querySelector('.sale-product-select');
    if (!select) return;
    select.value = option.value;
    input.value = (option.textContent || '').trim().split(' | ')[0];
    closeProductSearch(input);
    handleProductSelection(row, select);
    updateProductDetails(row, select);
}

function filterSaleProducts(searchInput) {
    if (!searchInput) return;
    const row = searchInput.closest('.item-row');
    const select = row && row.querySelector('.sale-product-select');
    const wrap = searchInput.closest('.product-search-wrap');
    const results = wrap && wrap.querySelector('.product-search-results');
    if (!select || !results) return;

    const query = normalizeProductSearch(searchInput.value);
    results.innerHTML = '';
    if (!query) { closeProductSearch(searchInput); return; }

    const options = Array.from(select.options).filter(option => option.value);
    const starts = [];
    const contains = [];
    options.forEach(option => {
        const name = normalizeProductSearch(option.textContent || '');
        const brand = normalizeProductSearch(option.getAttribute('data-brand-name') || '');
        const capacity = normalizeProductSearch(option.getAttribute('data-capacity-name') || '');
        const all = [name, brand, capacity].join(' ');
        if (name.startsWith(query) || brand.startsWith(query) || capacity.startsWith(query)) starts.push(option);
        else if (all.includes(query)) contains.push(option);
    });
    const matches = starts.concat(contains).slice(0, 30);

    if (!matches.length) {
        const empty = document.createElement('div');
        empty.className = 'product-search-empty';
        empty.textContent = 'No matching item found for this letter/name.';
        results.appendChild(empty);
    } else {
        matches.forEach((option, index) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'product-search-result' + (index === 0 ? ' active' : '');
            button.setAttribute('role', 'option');
            button.dataset.productValue = option.value;
            button.id = 'sale-product-result-' + Math.random().toString(36).slice(2, 10);
            button.textContent = (option.textContent || '').trim();
            const details = document.createElement('small');
            details.textContent = 'Brand: ' + (option.getAttribute('data-brand-name') || 'N/A') +
                ' | Capacity: ' + (option.getAttribute('data-capacity-name') || 'N/A') +
                ' | Stock: ' + (option.getAttribute('data-stock') || '0') +
                ' | Price: ' + (option.getAttribute('data-price') || '0');
            button.appendChild(details);
            results.appendChild(button);
        });
    }
    results.style.display = 'block';
    searchInput.setAttribute('aria-expanded', 'true');
}

function updateProductDetails(row, productSelect)
{
    if (!row || !productSelect) return;
    const panel = row.querySelector('.product-detail-panel');
    const opt = productSelect.options[productSelect.selectedIndex];
    if (!panel || !opt || !opt.value) {
        if (panel) { panel.style.display = 'none'; panel.textContent = ''; }
        return;
    }
    const productName = (opt.textContent || '').trim();
    const price = opt.getAttribute('data-price') || '0';
    const stock = opt.getAttribute('data-stock') || '0';
    const brand = opt.getAttribute('data-brand-name') || 'No brand';
    const capacity = opt.getAttribute('data-capacity-name') || 'No capacity';
    panel.textContent = 'Product: ' + productName + ' | Brand: ' + brand + ' | Capacity: ' + capacity + ' | Stock: ' + stock + ' | Price: ' + price + ' AFN';
    panel.style.display = 'block';
}

function handleProductSelection(row, productSelect)
{
    const priceInput = row.querySelector('.sale-price');
    const opt = productSelect.options[productSelect.selectedIndex];

    if (!opt || !opt.value) {
        if (priceInput) priceInput.value = '';
        selectBrandById(row, '0');
        updateCapacityDropdown(row, '0', '0');
        const panel = row.querySelector('.product-detail-panel');
        if (panel) { panel.style.display = 'none'; panel.textContent = ''; }
        calculateTotal();
        return;
    }

    // Product information
    const price = opt.getAttribute('data-price') || '';
    const brandId = opt.getAttribute('data-brand-id') || '0';
    const capacityId = opt.getAttribute('data-capacity-id') || '0';

    // Fill the price
    if (price) priceInput.value = price;

    // Set the brand (by brand_id)
    selectBrandById(row, brandId);

    // Set the capacity (by capacity_id)
    updateCapacityDropdown(row, brandId, capacityId);

    calculateTotal();
}

// ============================================================
// DOM READY
// ============================================================
document.addEventListener('DOMContentLoaded', function() {

    const container = document.getElementById('sale-items-container');
    const addButton = document.getElementById('add-sale-item');

    if (container) {

        // ====================================================
        // On product selection
        // ====================================================
        container.addEventListener('mouseover', function(e) {
            if (e.target.classList.contains('sale-product-select')) {
                updateProductDetails(e.target.closest('.item-row'), e.target);
            }
        });

        container.addEventListener('focusin', function(e) {
            if (e.target.classList.contains('sale-product-select')) {
                updateProductDetails(e.target.closest('.item-row'), e.target);
            }
        });

        container.addEventListener('input', function(e) {
            if (e.target.classList.contains('product-search-input')) {
                filterSaleProducts(e.target);
            }
        });

        container.addEventListener('click', function(e) {
            const result = e.target.closest('.product-search-result');
            if (!result) return;
            const wrap = result.closest('.product-search-wrap');
            const input = wrap && wrap.querySelector('.product-search-input');
            const row = input && input.closest('.item-row');
            const select = row && row.querySelector('.sale-product-select');
            if (!input || !select) return;
            const option = Array.from(select.options).find(opt => opt.value === result.dataset.productValue);
            chooseSaleProduct(input, option);
        });

        container.addEventListener('keydown', function(e) {
            if (!e.target.classList.contains('product-search-input')) return;
            const input = e.target;
            const wrap = input.closest('.product-search-wrap');
            const results = wrap && wrap.querySelector('.product-search-results');
            if (!results || results.style.display === 'none') {
                if (e.key === 'ArrowDown' && input.value.trim()) filterSaleProducts(input);
                else if (e.key === 'Escape') closeProductSearch(input);
                return;
            }
            const items = Array.from(results.querySelectorAll('.product-search-result'));
            if (e.key === 'ArrowDown' && items.length) {
                e.preventDefault();
                let i = items.findIndex(item => item.classList.contains('active'));
                items.forEach(item => item.classList.remove('active'));
                i = (i + 1) % items.length;
                items[i].classList.add('active');
                items[i].scrollIntoView({block:'nearest'});
            } else if (e.key === 'ArrowUp' && items.length) {
                e.preventDefault();
                let i = items.findIndex(item => item.classList.contains('active'));
                items.forEach(item => item.classList.remove('active'));
                i = i <= 0 ? items.length - 1 : i - 1;
                items[i].classList.add('active');
                items[i].scrollIntoView({block:'nearest'});
            } else if (e.key === 'Enter' && items.length) {
                e.preventDefault();
                const active = results.querySelector('.product-search-result.active') || items[0];
                active.click();
            } else if (e.key === 'Escape') {
                closeProductSearch(input);
            }
        });

        document.addEventListener('click', function(e) {
            if (e.target.closest('.product-search-wrap')) return;
            container.querySelectorAll('.product-search-input').forEach(closeProductSearch);
        });

        container.addEventListener('change', function(e) {

            // If a product was selected
            if (e.target.classList.contains('sale-product-select')) {
                const row = e.target.closest('.item-row');
                handleProductSelection(row, e.target);
                return;
            }

            // If a brand was selected manually
            if (e.target.classList.contains('item-brand-select')) {
                const row = e.target.closest('.item-row');
                const opt = e.target.options[e.target.selectedIndex];
                const brandId = opt.getAttribute('data-brand-id') || '0';

                // Brand changed -> filter capacities by the new brand
                updateCapacityDropdown(row, brandId, '0');
                return;
            }

            // If a capacity was selected manually — nothing to do
        });

        // ====================================================
        // Calculate on input
        // ====================================================
        container.addEventListener('input', function(e) {
            if (e.target.classList.contains('sale-quantity') ||
                e.target.classList.contains('sale-price') ||
                e.target.classList.contains('sale-discount')) {
                calculateTotal();
            }
        });

        // ====================================================
        // Remove button
        // ====================================================
        container.addEventListener('click', function(e) {
            const btn = e.target.closest('.remove-item-btn');
            if (!btn) return;

            const row = btn.closest('.item-row');
            if (container.children.length > 1) {
                row.remove();
                calculateTotal();
            } else {
                alert('At least one item is required.');
            }
        });
    }

    // ====================================================
    // Add a new item
    // ====================================================
    if (addButton && container) {
        addButton.addEventListener('click', function() {
            const firstRow = container.querySelector('.item-row');
            if (!firstRow) return;

            const newRow = firstRow.cloneNode(true);
            const detailPanel = newRow.querySelector('.product-detail-panel');
            if (detailPanel) { detailPanel.style.display = 'none'; detailPanel.textContent = ''; }

            // Reset all selects
            newRow.querySelectorAll('select').forEach(s => {
                s.selectedIndex = 0;
            });

            newRow.querySelectorAll('.product-search-input').forEach(input => {
                input.value = '';
                closeProductSearch(input);
            });
            newRow.querySelectorAll('.product-search-results').forEach(results => {
                results.innerHTML = '';
                results.style.display = 'none';
            });

            // Reset all inputs
            newRow.querySelectorAll('input').forEach(i => {
                if (i.classList.contains('sale-price')) i.value = '';
                else if (i.classList.contains('sale-discount')) i.value = '0';
                else if (i.classList.contains('sale-quantity')) i.value = '1';
            });

            // Rebuild the capacity dropdown (all capacities)
            const cs = newRow.querySelector('.item-capacity-select');
            if (cs) {
                cs.innerHTML = '<option value="">Select capacity</option>';
                allCapacities.forEach(c => {
                    const o = document.createElement('option');
                    o.value = c.name;
                    o.textContent = c.name;
                    o.setAttribute('data-capacity-id', c.id);
                    o.setAttribute('data-brand-id', c.brand_id);
                    cs.appendChild(o);
                });
            }

            container.appendChild(newRow);
            calculateTotal();
        });
    }

    calculateTotal();
});
</script>

</body>
</html>