
<?php
/**
 * viewer_dashboard.php
 * ---------------------------------------------------------
 * ستاسو د اصلي سیستم سره مطابق: PDO + electrical_shop_management
 * ډیزاین د admin_dashboard.php سره یوشان (sidebar + Font Awesome)
 * یوازې لیدل/سرچ/فلټر — هیڅ اضافه/ایډیټ/حذف اجازه نشته
 * ---------------------------------------------------------
 */

session_start();
if (empty($_SESSION['viewer_logged_in']) || $_SESSION['viewer_logged_in'] !== true) {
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
// AJAX HANDLER — یوازې GET (لوستل) اجازه ده
// =========================================================
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    $pdo = getDBConnection();

    function respond($ok, $data = [], $message = '') {
        echo json_encode(['success' => $ok, 'message' => $message, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        respond(false, [], 'تاسو یوازې د لیدلو اجازه لرئ.');
    }

    $search = $_GET['search'] ?? '';
    $catId  = $_GET['category_id'] ?? '';

    $sql = "SELECT p.product_id, p.product_name, p.model, p.barcode,
                   p.selling_price, p.stock_quantity, p.minimum_stock, p.unit, p.status,
                   c.category_name, b.brand_name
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

// =========================================================
// عادي پاڼه
// =========================================================
$pdo = getDBConnection();

$categories = $pdo->query("SELECT category_id, category_name FROM categories WHERE status='active' ORDER BY category_name")->fetchAll();

$totalProducts = $pdo->query("SELECT COUNT(*) as c FROM products WHERE status != 'deleted'")->fetch()['c'];
$lowStock = $pdo->query("SELECT COUNT(*) as c FROM products WHERE status != 'deleted' AND stock_quantity <= minimum_stock")->fetch()['c'];
$totalStock = $pdo->query("SELECT COALESCE(SUM(stock_quantity),0) as c FROM products WHERE status != 'deleted'")->fetch()['c'];
?>
<!DOCTYPE html>
<html lang="ps" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>لیدونکی ډشبورډ</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
<style>
    * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
    body { background: #f4f6f9; display: flex; height: 100vh; overflow: hidden; direction: rtl; }

    .sidebar {
        width: 250px; background: #2c3e50; color: #ecf0f1; height: 100vh;
        position: fixed; top: 0; right: 0; overflow-y: auto; z-index: 1000;
        box-shadow: -2px 0 10px rgba(0,0,0,.1);
    }
    .sidebar-brand { padding: 25px 20px; font-size: 20px; font-weight: 700; border-bottom: 1px solid #34495e; display: flex; align-items: center; gap: 10px; }
    .sidebar-brand i { color: #3498db; }
    .sidebar-menu { padding: 20px 0; }
    .sidebar-menu .menu-label { padding: 10px 20px; font-size: 12px; text-transform: uppercase; color: #7f8c8d; letter-spacing: 1px; }
    .sidebar-menu a {
        display: flex; align-items: center; padding: 12px 20px; color: #bdc3c7;
        text-decoration: none; transition: .3s; gap: 12px; font-size: 15px; border-right: 3px solid transparent;
    }
    .sidebar-menu a:hover, .sidebar-menu a.active { background: #34495e; color: #fff; border-right-color: #3498db; }
    .sidebar-menu a i { width: 20px; font-size: 16px; }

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
    .stat-card:nth-child(3) { border-right-color: #1abc9c; }

    .toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
    .search-box input, .search-box select { padding: 9px 12px; border: 1px solid #dce1e6; border-radius: 8px; font-size: .9rem; min-width: 160px; }

    .table-wrap { background: #fff; border-radius: 12px; overflow-x: auto; box-shadow: 0 2px 10px rgba(0,0,0,.05); }
    table { width: 100%; border-collapse: collapse; }
    thead { background: #f8f9fa; }
    th, td { padding: 12px 14px; text-align: right; border-bottom: 1px solid #ecf0f1; font-size: .87rem; white-space: nowrap; }
    tbody tr:hover { background: #f8f9fa; }
    .low-stock { color: #e74c3c; font-weight: bold; }

    .badge { padding: 3px 10px; border-radius: 999px; font-size: .75rem; }
    .badge-ok { background: #d4f8e8; color: #27ae60; }
    .badge-low { background: #f8d7da; color: #c0392b; }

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
        <a href="viewer_dashboard.php" class="active"><i class="fas fa-home"></i><span>ډشبورډ</span></a>
        <div class="menu-label">حساب</div>
        <a href="logout.php"><i class="fas fa-sign-out-alt"></i><span>وتل</span></a>
    </div>
</div>

<div class="main-content">
    <div class="top-header">
        <h2><i class="fas fa-boxes"></i> د محصولاتو کتنه</h2>
        <div class="user-info">
            <span><?php echo htmlspecialchars($_SESSION['full_name'] ?? ''); ?> (لیدونکی)</span>
            <i class="fas fa-user-circle"></i>
        </div>
    </div>

    <div class="stats-grid">
        <div class="stat-card"><i class="fas fa-boxes"></i><div class="number"><?php echo $totalProducts; ?></div><div class="label">ټول محصولات</div></div>
        <div class="stat-card"><i class="fas fa-exclamation-triangle"></i><div class="number"><?php echo $lowStock; ?></div><div class="label">کم موجودیت</div></div>
        <div class="stat-card"><i class="fas fa-cubes"></i><div class="number"><?php echo number_format($totalStock); ?></div><div class="label">ټول موجودیت</div></div>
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
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>نوم</th><th>کټګورۍ</th><th>برانډ</th><th>ماډل</th><th>بارکوډ</th><th>قیمت</th><th>سټاک</th><th>وضعیت</th></tr>
            </thead>
            <tbody id="productsBody"><tr><td colspan="8" class="empty-msg">په بارېدو کې...</td></tr></tbody>
        </table>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    loadProducts();
    document.getElementById('searchInput').addEventListener('input', debounce(loadProducts, 350));
    document.getElementById('categoryFilter').addEventListener('change', loadProducts);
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
        return;
    }
    tbody.innerHTML = json.data.map(p => renderRow(p)).join('');
}

function renderRow(p) {
    const lowStock = Number(p.stock_quantity) <= Number(p.minimum_stock);
    const statusBadge = lowStock ? `<span class="badge badge-low">لږ سټاک ⚠️</span>` : `<span class="badge badge-ok">شتون لري</span>`;
    return `<tr>
        <td>${escapeHtml(p.product_name)}</td>
        <td>${escapeHtml(p.category_name || '-')}</td>
        <td>${escapeHtml(p.brand_name || '-')}</td>
        <td>${escapeHtml(p.model || '-')}</td>
        <td>${escapeHtml(p.barcode || '-')}</td>
        <td>${Number(p.selling_price).toFixed(2)} افغانۍ</td>
        <td class="${lowStock ? 'low-stock' : ''}">${p.stock_quantity} ${p.unit || ''}</td>
        <td>${statusBadge}</td>
    </tr>`;
}

function escapeHtml(str) { const d = document.createElement('div'); d.textContent = str ?? ''; return d.innerHTML; }
</script>
</body>
</html>