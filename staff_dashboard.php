
<?php
/**
 * staff_dashboard.php
 * ---------------------------------------------------------
 * ستاسو د اصلي سیستم سره مطابق: PDO + electrical_shop_management
 * ډیزاین د admin_dashboard.php سره یوشان (sidebar + Font Awesome)
 * ---------------------------------------------------------
 */

session_start();
if (empty($_SESSION['staff_logged_in']) || $_SESSION['staff_logged_in'] !== true) {
    header('Location: login.php');
    exit;
}

// ============================================================
// د ډیټابیس تنظیمات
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
    } catch (PDOException $e) {
        die("Connection failed: " . $e->getMessage());
    }
}

// =========================================================
// AJAX HANDLER
// =========================================================
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    $pdo = getDBConnection();

    function respond($ok, $data = [], $message = '') {
        echo json_encode(['success' => $ok, 'message' => $message, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $method = $_SERVER['REQUEST_METHOD'];

    // ---------- لیست / سرچ / فلټر ----------
    if ($method === 'GET') {
        $search = $_GET['search'] ?? '';
        $catId  = $_GET['category_id'] ?? '';

        $sql = "SELECT p.product_id, p.product_name, p.model, p.barcode,
                       p.selling_price, p.stock_quantity, p.minimum_stock,
                       p.unit, p.status,
                       c.category_id, c.category_name,
                       b.brand_id, b.brand_name
                FROM products p
                LEFT JOIN categories c ON p.category_id = c.category_id
                LEFT JOIN brands b ON p.brand_id = b.brand_id
                WHERE p.status != 'deleted'";
        $params = [];

        if ($search !== '') {
            $sql .= " AND (p.product_name LIKE ? OR p.barcode LIKE ? OR p.model LIKE ?)";
            $like = "%$search%";
            $params[] = $like; $params[] = $like; $params[] = $like;
        }
        if ($catId !== '') {
            $sql .= " AND p.category_id = ?";
            $params[] = $catId;
        }
        $sql .= " ORDER BY p.product_id DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        respond(true, $stmt->fetchAll());
    }

    // ---------- اضافه / ایډیټ / حذف / پلورنه ----------
    if ($method === 'POST') {
        $input  = json_decode(file_get_contents('php://input'), true) ?? $_POST;
        $action = $input['action'] ?? '';

        if ($action === 'add') {
            $name       = trim($input['product_name'] ?? '');
            $categoryId = intval($input['category_id'] ?? 0) ?: null;
            $brandId    = intval($input['brand_id'] ?? 0) ?: null;
            $model      = trim($input['model'] ?? '');
            $barcode    = trim($input['barcode'] ?? '');
            $purchase   = floatval($input['purchase_price'] ?? 0);
            $selling    = floatval($input['selling_price'] ?? 0);
            $stockQty   = intval($input['stock_quantity'] ?? 0);
            $minStock   = intval($input['minimum_stock'] ?? 5);
            $unit       = trim($input['unit'] ?? 'pcs');

            if ($name === '') respond(false, [], 'د محصول نوم اړین دی.');

            $stmt = $pdo->prepare(
                "INSERT INTO products
                    (category_id, brand_id, product_name, model, barcode,
                     purchase_price, selling_price, stock_quantity, minimum_stock, unit, status)
                 VALUES (?,?,?,?,?,?,?,?,?,?,'active')"
            );
            $stmt->execute([$categoryId, $brandId, $name, $model, $barcode, $purchase, $selling, $stockQty, $minStock, $unit]);

            respond(true, ['product_id' => $pdo->lastInsertId()], 'محصول په بریالیتوب سره اضافه شو.');
        }

        if ($action === 'edit') {
            $id         = intval($input['product_id'] ?? 0);
            $name       = trim($input['product_name'] ?? '');
            $categoryId = intval($input['category_id'] ?? 0) ?: null;
            $brandId    = intval($input['brand_id'] ?? 0) ?: null;
            $model      = trim($input['model'] ?? '');
            $barcode    = trim($input['barcode'] ?? '');
            $purchase   = floatval($input['purchase_price'] ?? 0);
            $selling    = floatval($input['selling_price'] ?? 0);
            $stockQty   = intval($input['stock_quantity'] ?? 0);
            $minStock   = intval($input['minimum_stock'] ?? 5);
            $unit       = trim($input['unit'] ?? 'pcs');

            if (!$id) respond(false, [], 'د محصول id ونه موندل شو.');

            $stmt = $pdo->prepare(
                "UPDATE products SET
                    category_id=?, brand_id=?, product_name=?, model=?, barcode=?,
                    purchase_price=?, selling_price=?, stock_quantity=?, minimum_stock=?, unit=?
                 WHERE product_id=?"
            );
            $stmt->execute([$categoryId, $brandId, $name, $model, $barcode, $purchase, $selling, $stockQty, $minStock, $unit, $id]);

            respond(true, [], 'محصول تازه شو.');
        }

        // یادونه: soft-delete (status='deleted') کارول کیږي، نه بشپړ حذف — د پیرودنو/پلورنو تاریخچه خوندي پاتې کیږي
        if ($action === 'delete') {
            $id = intval($input['product_id'] ?? 0);
            if (!$id) respond(false, [], 'د محصول id ونه موندل شو.');

            $stmt = $pdo->prepare("UPDATE products SET status='deleted' WHERE product_id=?");
            $stmt->execute([$id]);

            respond(true, [], 'محصول حذف شو.');
        }

        if ($action === 'sell') {
            $productId = intval($input['product_id'] ?? 0);
            $qty       = intval($input['quantity_sold'] ?? 0);

            if (!$productId || $qty <= 0) respond(false, [], 'د پلورنې معلومات ناسم دي.');

            $stmt = $pdo->prepare("SELECT selling_price, stock_quantity FROM products WHERE product_id=?");
            $stmt->execute([$productId]);
            $product = $stmt->fetch();

            if (!$product) respond(false, [], 'محصول ونه موندل شو.');
            if ($product['stock_quantity'] < $qty) respond(false, [], 'کافي سټاک شتون نلري.');

            $unitPrice = floatval($product['selling_price']);
            $totalAmount = $unitPrice * $qty;
            $invoiceNumber = 'INV-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -6));

            try {
                $pdo->beginTransaction();

                $stmtSale = $pdo->prepare(
                    "INSERT INTO sales
                        (customer_id, user_id, invoice_number, sale_date, total_amount,
                         discount_amount, tax_amount, paid_amount, due_amount, payment_status, status)
                     VALUES (NULL, ?, ?, NOW(), ?, 0, 0, ?, 0, 'paid', 'completed')"
                );
                $stmtSale->execute([$_SESSION['user_id'], $invoiceNumber, $totalAmount, $totalAmount]);
                $saleId = $pdo->lastInsertId();

                $stmtItem = $pdo->prepare(
                    "INSERT INTO sale_items
                        (sale_id, product_id, quantity, selling_price, discount_amount, subtotal)
                     VALUES (?,?,?,?,0,?)"
                );
                $stmtItem->execute([$saleId, $productId, $qty, $unitPrice, $totalAmount]);

                $stmtStock = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE product_id=?");
                $stmtStock->execute([$qty, $productId]);

                $pdo->commit();
                respond(true, ['invoice_number' => $invoiceNumber], 'پلورنه ثبت شوه. بیل نمبر: ' . $invoiceNumber);
            } catch (Exception $e) {
                $pdo->rollBack();
                respond(false, [], 'پلورنه ناکامه شوه: ' . $e->getMessage());
            }
        }

        respond(false, [], 'ناسم action.');
    }

    respond(false, [], 'ناسم request method.');
}

// =========================================================
// عادي پاڼه
// =========================================================
$pdo = getDBConnection();

$categories = $pdo->query("SELECT category_id, category_name FROM categories WHERE status='active' ORDER BY category_name")->fetchAll();
$brands = $pdo->query("SELECT brand_id, brand_name FROM brands WHERE status='active' ORDER BY brand_name")->fetchAll();

$totalProducts = $pdo->query("SELECT COUNT(*) as c FROM products WHERE status != 'deleted'")->fetch()['c'];
$lowStock = $pdo->query("SELECT COUNT(*) as c FROM products WHERE status != 'deleted' AND stock_quantity <= minimum_stock")->fetch()['c'];
$mySalesToday = $pdo->prepare("SELECT COUNT(*) as c FROM sales WHERE user_id = ? AND DATE(sale_date) = CURDATE()");
$mySalesToday->execute([$_SESSION['user_id']]);
$mySalesTodayCount = $mySalesToday->fetch()['c'];
?>
<!DOCTYPE html>
<html lang="ps" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>سټاف ډشبورډ</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
<style>
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
    body { background: #f4f6f9; display: flex; height: 100vh; overflow: hidden; direction: rtl; }

    /* ===== سایډبار ===== */
    .sidebar {
        width: 250px; background: #2c3e50; color: #ecf0f1; height: 100vh;
        position: fixed; top: 0; right: 0; overflow-y: auto; z-index: 1000;
        box-shadow: -2px 0 10px rgba(0,0,0,.1);
    }
    .sidebar-brand {
        padding: 25px 20px; font-size: 20px; font-weight: 700;
        border-bottom: 1px solid #34495e; display: flex; align-items: center; gap: 10px;
    }
    .sidebar-brand i { color: #3498db; }
    .sidebar-menu { padding: 20px 0; }
    .sidebar-menu .menu-label { padding: 10px 20px; font-size: 12px; text-transform: uppercase; color: #7f8c8d; letter-spacing: 1px; }
    .sidebar-menu a {
        display: flex; align-items: center; padding: 12px 20px; color: #bdc3c7;
        text-decoration: none; transition: .3s; gap: 12px; font-size: 15px; border-right: 3px solid transparent;
    }
    .sidebar-menu a:hover, .sidebar-menu a.active { background: #34495e; color: #fff; border-right-color: #3498db; }
    .sidebar-menu a i { width: 20px; font-size: 16px; }

    /* ===== اصلي مینځپانګه ===== */
    .main-content { margin-right: 250px; flex: 1; padding: 20px 30px; overflow-y: auto; height: 100vh; }

    .top-header { display: flex; justify-content: space-between; align-items: center; padding-bottom: 20px; border-bottom: 1px solid #e0e4e8; margin-bottom: 25px; }
    .top-header h2 { font-size: 22px; color: #2c3e50; }
    .top-header .user-info { display: flex; align-items: center; gap: 12px; color: #555; }
    .top-header .user-info i { font-size: 22px; color: #3498db; }

    .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 18px; margin-bottom: 26px; }
    .stat-card { background: #fff; padding: 18px; border-radius: 12px; box-shadow: 0 2px 10px rgba(0,0,0,.05); border-right: 5px solid #3498db; position: relative; }
    .stat-card .number { font-size: 26px; font-weight: bold; color: #2c3e50; }
    .stat-card .label { color: #7f8c8d; margin-top: 5px; font-size: 13px; }
    .stat-card i { position: absolute; left: 18px; top: 18px; font-size: 28px; color: #dce1e6; }
    .stat-card:nth-child(2) { border-right-color: #e74c3c; }
    .stat-card:nth-child(3) { border-right-color: #2ecc71; }

    .toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
    .search-box input, .search-box select { padding: 9px 12px; border: 1px solid #dce1e6; border-radius: 8px; font-size: .9rem; min-width: 160px; }

    .btn { display: inline-block; padding: 9px 16px; border: none; border-radius: 8px; cursor: pointer; font-size: .9rem; }
    .btn-primary { background: #3498db; color: #fff; }
    .btn-primary:hover { background: #2980b9; }
    .btn-success { background: #2ecc71; color: #fff; }
    .btn-success:hover { background: #27ae60; }
    .btn-danger { background: #e74c3c; color: #fff; }
    .btn-danger:hover { background: #c0392b; }
    .btn-sm { padding: 5px 10px; font-size: .8rem; margin-inline-end: 4px; }

    .table-wrap { background: #fff; border-radius: 12px; overflow-x: auto; box-shadow: 0 2px 10px rgba(0,0,0,.05); }
    table { width: 100%; border-collapse: collapse; }
    thead { background: #f8f9fa; }
    th, td { padding: 12px 14px; text-align: right; border-bottom: 1px solid #ecf0f1; font-size: .87rem; white-space: nowrap; }
    tbody tr:hover { background: #f8f9fa; }
    .low-stock { color: #e74c3c; font-weight: bold; }

    .modal-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.45); align-items: center; justify-content: center; z-index: 2000; padding: 16px; }
    .modal-overlay.open { display: flex; }
    .modal-box { background: #fff; border-radius: 12px; padding: 24px; width: 100%; max-width: 520px; max-height: 90vh; overflow-y: auto; }
    .modal-box h2 { margin-bottom: 16px; font-size: 1.1rem; color: #2c3e50; }
    .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
    .form-group { margin-bottom: 14px; }
    .form-group.full { grid-column: 1 / -1; }
    .form-group label { display: block; margin-bottom: 6px; font-size: .85rem; color: #34495e; }
    .form-group input, .form-group select { width: 100%; padding: 9px 10px; border: 1px solid #dce1e6; border-radius: 8px; font-size: .9rem; }
    .modal-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 18px; }

    #toast {
        position: fixed; bottom: 24px; left: 50%; transform: translateX(-50%); background: #2c3e50; color: #fff;
        padding: 10px 20px; border-radius: 8px; font-size: .9rem; display: none; z-index: 3000; max-width: 90%; text-align: center;
    }
    #toast.show { display: block; }
    .empty-msg { padding: 30px; text-align: center; color: #95a5a6; }

    @media (max-width: 768px) {
        .sidebar { width: 70px; }
        .sidebar-brand span, .sidebar-menu a span { display: none; }
        .sidebar-brand { justify-content: center; }
        .main-content { margin-right: 70px; padding: 15px; }
    }
</style>
</head>
<body>

<div class="sidebar">
    <div class="sidebar-brand"><i class="fas fa-bolt"></i><span>بریښنایی</span></div>
    <div class="sidebar-menu">
        <div class="menu-label">لارښود</div>
        <a href="staff_dashboard.php" class="active"><i class="fas fa-home"></i><span>ډشبورډ</span></a>
        <div class="menu-label">حساب</div>
        <a href="logout.php"><i class="fas fa-sign-out-alt"></i><span>وتل</span></a>
    </div>
</div>

<div class="main-content">
    <div class="top-header">
        <h2><i class="fas fa-boxes"></i> د محصولاتو مدیریت</h2>
        <div class="user-info">
            <span><?php echo htmlspecialchars($_SESSION['full_name'] ?? ''); ?> (سټاف)</span>
            <i class="fas fa-user-circle"></i>
        </div>
    </div>

    <div class="stats-grid">
        <div class="stat-card"><i class="fas fa-boxes"></i><div class="number"><?php echo $totalProducts; ?></div><div class="label">ټول محصولات</div></div>
        <div class="stat-card"><i class="fas fa-exclamation-triangle"></i><div class="number"><?php echo $lowStock; ?></div><div class="label">کم موجودیت</div></div>
        <div class="stat-card"><i class="fas fa-receipt"></i><div class="number"><?php echo $mySalesTodayCount; ?></div><div class="label">زما نننۍ پلورنې</div></div>
    </div>

    <div class="toolbar">
        <div class="search-box" style="display:flex; gap:10px; flex-wrap:wrap;">
            <input type="text" id="searchInput" placeholder="د نوم، بارکوډ یا ماډل لخوا لټون...">
            <select id="categoryFilter">
                <option value="">ټولې کټګورۍ</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?php echo $cat['category_id']; ?>"><?php echo htmlspecialchars($cat['category_name']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn-primary" id="addProductBtn"><i class="fas fa-plus"></i> نوی محصول</button>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>نوم</th><th>کټګورۍ</th><th>برانډ</th><th>ماډل</th><th>بارکوډ</th><th>قیمت</th><th>سټاک</th><th>عملیات</th></tr>
            </thead>
            <tbody id="productsBody"><tr><td colspan="8" class="empty-msg">په بارېدو کې...</td></tr></tbody>
        </table>
    </div>
</div>

<div class="modal-overlay" id="productModal">
    <div class="modal-box">
        <h2 id="modalTitle">نوی محصول اضافه کول</h2>
        <form id="productForm">
            <div class="form-grid">
                <div class="form-group full"><label>د محصول نوم</label><input type="text" id="product_name" required></div>
                <div class="form-group">
                    <label>کټګورۍ</label>
                    <select id="category_id"><option value="">-- انتخاب --</option>
                        <?php foreach ($categories as $cat): ?><option value="<?php echo $cat['category_id']; ?>"><?php echo htmlspecialchars($cat['category_name']); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>برانډ</label>
                    <select id="brand_id"><option value="">-- انتخاب --</option>
                        <?php foreach ($brands as $b): ?><option value="<?php echo $b['brand_id']; ?>"><?php echo htmlspecialchars($b['brand_name']); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group"><label>ماډل</label><input type="text" id="model"></div>
                <div class="form-group"><label>بارکوډ</label><input type="text" id="barcode"></div>
                <div class="form-group"><label>د پیرودلو قیمت</label><input type="number" step="0.01" id="purchase_price"></div>
                <div class="form-group"><label>د پلورلو قیمت</label><input type="number" step="0.01" id="selling_price" required></div>
                <div class="form-group"><label>سټاک مقدار</label><input type="number" id="stock_quantity" required></div>
                <div class="form-group"><label>لږترلږه سټاک</label><input type="number" id="minimum_stock" value="5"></div>
                <div class="form-group"><label>واحد</label><input type="text" id="unit" value="pcs"></div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn" id="cancelModalBtn">لغوه کول</button>
                <button type="submit" class="btn btn-primary">زیرمه کول</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-overlay" id="sellModal">
    <div class="modal-box" style="max-width:380px;">
        <h2>پلورنه ثبتول</h2>
        <form id="sellForm">
            <div class="form-group"><label>پلورل شوی مقدار</label><input type="number" id="sellQty" min="1" required></div>
            <div class="modal-actions">
                <button type="button" class="btn" id="cancelSellBtn">لغوه کول</button>
                <button type="submit" class="btn btn-success">ثبتول</button>
            </div>
        </form>
    </div>
</div>

<div id="toast"></div>

<script>
const API_URL = window.location.pathname + '?ajax=1';
let currentEditId = null, sellProductId = null, sellMaxQty = 0;

document.addEventListener('DOMContentLoaded', () => {
    loadProducts();
    document.getElementById('searchInput').addEventListener('input', debounce(loadProducts, 350));
    document.getElementById('categoryFilter').addEventListener('change', loadProducts);
    document.getElementById('addProductBtn').addEventListener('click', () => openModal());
    document.getElementById('productForm').addEventListener('submit', handleSubmitProduct);
    document.getElementById('cancelModalBtn').addEventListener('click', closeModal);
    document.getElementById('sellForm').addEventListener('submit', handleSell);
    document.getElementById('cancelSellBtn').addEventListener('click', closeSellModal);
});

function debounce(fn, delay) { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), delay); }; }

async function loadProducts() {
    const search = document.getElementById('searchInput').value;
    const category_id = document.getElementById('categoryFilter').value;
    const params = new URLSearchParams({ ajax: 1, search, category_id });
    const res = await fetch(`${window.location.pathname}?${params}`);
    const json = await res.json();
    const tbody = document.getElementById('productsBody');
    if (!json.success || json.data.length === 0) {
        tbody.innerHTML = `<tr><td colspan="8" class="empty-msg">هیڅ محصول ونه موندل شو</td></tr>`;
        updateStats([]); return;
    }
    tbody.innerHTML = json.data.map(p => renderRow(p)).join('');
    updateStats(json.data);
}

function renderRow(p) {
    const lowStock = Number(p.stock_quantity) <= Number(p.minimum_stock);
    return `<tr>
        <td>${escapeHtml(p.product_name)}</td>
        <td>${escapeHtml(p.category_name || '-')}</td>
        <td>${escapeHtml(p.brand_name || '-')}</td>
        <td>${escapeHtml(p.model || '-')}</td>
        <td>${escapeHtml(p.barcode || '-')}</td>
        <td>${Number(p.selling_price).toFixed(2)} افغانۍ</td>
        <td class="${lowStock ? 'low-stock' : ''}">${p.stock_quantity} ${p.unit || ''}${lowStock ? ' ⚠️' : ''}</td>
        <td>
            <button class="btn btn-primary btn-sm" onclick='openModal(${JSON.stringify(p)})'>ایډیټ</button>
            <button class="btn btn-danger btn-sm" onclick="deleteProduct(${p.product_id})">حذف</button>
            <button class="btn btn-success btn-sm" onclick="openSellModal(${p.product_id}, ${p.stock_quantity})">پلورل</button>
        </td>
    </tr>`;
}

function updateStats(products) {
    // یادونه: پورتنی stat cards د پاڼې د لومړني بار کولو پر مهال له سرور څخه راځي؛
    // دلته یوازې د جدول ښکاره کول تازه کیږي
}

function escapeHtml(str) { const d = document.createElement('div'); d.textContent = str ?? ''; return d.innerHTML; }

function openModal(product = null) {
    currentEditId = product ? product.product_id : null;
    document.getElementById('modalTitle').textContent = product ? 'محصول ایډیټ کول' : 'نوی محصول اضافه کول';
    document.getElementById('product_name').value = product?.product_name || '';
    document.getElementById('category_id').value = product?.category_id || '';
    document.getElementById('brand_id').value = product?.brand_id || '';
    document.getElementById('model').value = product?.model || '';
    document.getElementById('barcode').value = product?.barcode || '';
    document.getElementById('purchase_price').value = product?.purchase_price || '';
    document.getElementById('selling_price').value = product?.selling_price || '';
    document.getElementById('stock_quantity').value = product?.stock_quantity ?? '';
    document.getElementById('minimum_stock').value = product?.minimum_stock ?? 5;
    document.getElementById('unit').value = product?.unit || 'pcs';
    document.getElementById('productModal').classList.add('open');
}
function closeModal() { document.getElementById('productModal').classList.remove('open'); document.getElementById('productForm').reset(); currentEditId = null; }

async function handleSubmitProduct(e) {
    e.preventDefault();
    const payload = {
        action: currentEditId ? 'edit' : 'add', product_id: currentEditId,
        product_name: document.getElementById('product_name').value,
        category_id: document.getElementById('category_id').value,
        brand_id: document.getElementById('brand_id').value,
        model: document.getElementById('model').value,
        barcode: document.getElementById('barcode').value,
        purchase_price: document.getElementById('purchase_price').value,
        selling_price: document.getElementById('selling_price').value,
        stock_quantity: document.getElementById('stock_quantity').value,
        minimum_stock: document.getElementById('minimum_stock').value,
        unit: document.getElementById('unit').value,
    };
    const res = await fetch(API_URL, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
    const json = await res.json();
    showToast(json.message);
    if (json.success) { closeModal(); loadProducts(); }
}

async function deleteProduct(id) {
    if (!confirm('آیا ډاډه یاست چې دا محصول حذف کړئ؟')) return;
    const res = await fetch(API_URL, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'delete', product_id: id }) });
    const json = await res.json();
    showToast(json.message);
    if (json.success) loadProducts();
}

function openSellModal(id, maxQty) {
    sellProductId = id; sellMaxQty = maxQty;
    document.getElementById('sellQty').value = 1;
    document.getElementById('sellQty').max = maxQty;
    document.getElementById('sellModal').classList.add('open');
}
function closeSellModal() { document.getElementById('sellModal').classList.remove('open'); sellProductId = null; }

async function handleSell(e) {
    e.preventDefault();
    const qty = parseInt(document.getElementById('sellQty').value, 10);
    if (qty > sellMaxQty) { showToast('غوښتل شوې مقدار د شتون څخه ډېر دی.'); return; }
    const res = await fetch(API_URL, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'sell', product_id: sellProductId, quantity_sold: qty }) });
    const json = await res.json();
    showToast(json.message);
    if (json.success) { closeSellModal(); loadProducts(); }
}

function showToast(msg) {
    const toast = document.getElementById('toast');
    toast.textContent = msg; toast.classList.add('show');
    setTimeout(() => toast.classList.remove('show'), 3000);
}
</script>
</body>
</html>