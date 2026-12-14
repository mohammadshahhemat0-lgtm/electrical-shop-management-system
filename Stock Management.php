<?php
// ============================================================
// FILE: Stock Management.php
// Electrical Shop Management System
// د محصولاتو موجودیت مدیریت
// د products او stock_movements جدولونو سره
// ============================================================

declare(strict_types=1);

session_start();

// ============================================================
// DATABASE CONFIGURATION
// ============================================================

define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'electrical_shop_management');

// ============================================================
// DATABASE CONNECTION
// ============================================================

function getDBConnection(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        try {
            $dsn = 'mysql:host=' . DB_HOST .
                   ';dbname=' . DB_NAME .
                   ';charset=utf8mb4';

            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false
            ]);

            // Afghanistan timezone
            $pdo->exec("SET time_zone = '+04:30'");

        } catch (PDOException $e) {
            die(
                '<div style="font-family:Arial;padding:30px;color:#721c24;background:#f8d7da;">
                    <h3>Database Connection Error</h3>
                    <p>' . htmlspecialchars($e->getMessage()) . '</p>
                </div>'
            );
        }
    }

    return $pdo;
}

// ============================================================
// HTML ESCAPE
// ============================================================

function e($value): string
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

// ============================================================
// STOCK MOVEMENT
// ============================================================

function recordStockMovement(
    int $product_id,
    int $quantity,
    string $movement_type,
    string $reference_type = 'manual',
    ?int $reference_id = null,
    string $notes = ''
): array {

    $pdo = getDBConnection();

    $allowed_types = [
        'purchase_in',
        'sale_out',
        'return_in',
        'return_out',
        'adjustment_in',
        'adjustment_out',
        'transfer'
    ];

    $allowed_refs = [
        'purchase',
        'sale',
        'return',
        'manual',
        'other'
    ];

    // Validate movement type
    if (!in_array($movement_type, $allowed_types, true)) {
        return [
            'success' => false,
            'message' => 'د موجودیت حرکت ډول ناسم دی.'
        ];
    }

    // Validate reference type
    if (!in_array($reference_type, $allowed_refs, true)) {
        $reference_type = 'manual';
    }

    // Quantity must be positive
    $quantity = abs($quantity);

    if ($quantity <= 0) {
        return [
            'success' => false,
            'message' => 'مقدار باید له صفر څخه زیات وي!'
        ];
    }

    try {

        $pdo->beginTransaction();

        // ====================================================
        // Get product and LOCK the row
        // ====================================================

        $stmt = $pdo->prepare("
            SELECT
                product_id,
                product_name,
                stock_quantity,
                status
            FROM products
            WHERE product_id = ?
            FOR UPDATE
        ");

        $stmt->execute([$product_id]);

        $product = $stmt->fetch();

        if (!$product) {

            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'محصول ونه موندل شو!'
            ];
        }

        $stock_before = (int)$product['stock_quantity'];

        $stock_after = $stock_before;

        // ====================================================
        // IN
        // ====================================================

        if (in_array(
            $movement_type,
            [
                'purchase_in',
                'return_in',
                'adjustment_in'
            ],
            true
        )) {

            $stock_after = $stock_before + $quantity;
        }

        // ====================================================
        // OUT
        // ====================================================

        elseif (in_array(
            $movement_type,
            [
                'sale_out',
                'return_out',
                'adjustment_out'
            ],
            true
        )) {

            if ($stock_before < $quantity) {

                $pdo->rollBack();

                return [
                    'success' => false,
                    'message' =>
                        "د '{$product['product_name']}' کافي موجودیت نشته! " .
                        "اوسنی موجودیت: {$stock_before}، " .
                        "غوښتل شوی: {$quantity}"
                ];
            }

            $stock_after = $stock_before - $quantity;
        }

        // ====================================================
        // TRANSFER
        // ====================================================

        elseif ($movement_type === 'transfer') {

            $stock_after = $stock_before;
        }

        // ====================================================
        // Update products.stock_quantity
        // ====================================================

        $stmt = $pdo->prepare("
            UPDATE products
            SET stock_quantity = ?
            WHERE product_id = ?
        ");

        $stmt->execute([
            $stock_after,
            $product_id
        ]);

        // ====================================================
        // Insert stock movement
        // ====================================================

        $stmt = $pdo->prepare("
            INSERT INTO stock_movements
            (
                product_id,
                movement_type,
                reference_type,
                reference_id,
                quantity,
                stock_before,
                stock_after,
                notes
            )
            VALUES
            (
                ?, ?, ?, ?, ?, ?, ?, ?
            )
        ");

        $stmt->execute([
            $product_id,
            $movement_type,
            $reference_type,
            $reference_id,
            $quantity,
            $stock_before,
            $stock_after,
            $notes
        ]);

        $movement_id = (int)$pdo->lastInsertId();

        $pdo->commit();

        return [
            'success'       => true,
            'message'       => "د '{$product['product_name']}' موجودیت بریالۍ تازه شوه!",
            'movement_id'   => $movement_id,
            'stock_before'  => $stock_before,
            'stock_after'   => $stock_after,
            'quantity'      => $quantity
        ];

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return [
            'success' => false,
            'message' => 'د موجودیت د ثبت پر مهال خطا رامنځته شوه: ' . $e->getMessage()
        ];
    }
}

// ============================================================
// SELL PRODUCT
// ============================================================

function sellProduct(
    int $product_id,
    int $quantity_sold,
    ?int $reference_id = null,
    string $note = ''
): array {

    return recordStockMovement(
        $product_id,
        $quantity_sold,
        'sale_out',
        'sale',
        $reference_id,
        $note !== '' ? $note : 'پلورنه'
    );
}

// ============================================================
// PURCHASE PRODUCT
// ============================================================

function purchaseProduct(
    int $product_id,
    int $quantity,
    ?int $reference_id = null,
    string $note = ''
): array {

    return recordStockMovement(
        $product_id,
        $quantity,
        'purchase_in',
        'purchase',
        $reference_id,
        $note !== '' ? $note : 'پیرودنه'
    );
}

// ============================================================
// ADJUST STOCK
// ============================================================

function adjustStock(
    int $product_id,
    int $new_quantity,
    string $note = ''
): array {

    $pdo = getDBConnection();

    if ($new_quantity < 0) {

        return [
            'success' => false,
            'message' => 'موجودیت منفي کېدای نشي!'
        ];
    }

    try {

        // Get current stock
        $stmt = $pdo->prepare("
            SELECT
                product_id,
                product_name,
                stock_quantity
            FROM products
            WHERE product_id = ?
        ");

        $stmt->execute([$product_id]);

        $current = $stmt->fetch();

        if (!$current) {

            return [
                'success' => false,
                'message' => 'محصول ونه موندل شو!'
            ];
        }

        $current_qty = (int)$current['stock_quantity'];

        $diff = $new_quantity - $current_qty;

        // No change
        if ($diff === 0) {

            return [
                'success'      => true,
                'message'      => 'هیڅ بدلون ندی شوی.',
                'stock_before' => $current_qty,
                'stock_after'  => $current_qty,
                'skipped'      => true
            ];
        }

        if ($diff > 0) {

            return recordStockMovement(
                $product_id,
                $diff,
                'adjustment_in',
                'manual',
                null,
                $note !== '' ? $note : 'لاسي تعدیل'
            );

        } else {

            return recordStockMovement(
                $product_id,
                abs($diff),
                'adjustment_out',
                'manual',
                null,
                $note !== '' ? $note : 'لاسي تعدیل'
            );
        }

    } catch (Throwable $e) {

        return [
            'success' => false,
            'message' => 'خطا: ' . $e->getMessage()
        ];
    }
}

// ============================================================
// GET ALL ACTIVE PRODUCTS
// ============================================================

function getAllProductsWithStock(): array
{
    $pdo = getDBConnection();

    $stmt = $pdo->query("
        SELECT
            p.*,
            b.brand_name,
            c.category_name,

            CASE
                WHEN p.stock_quantity <= p.minimum_stock
                THEN 'low'
                ELSE 'normal'
            END AS stock_status

        FROM products p

        LEFT JOIN brands b
            ON p.brand_id = b.brand_id

        LEFT JOIN categories c
            ON p.category_id = c.category_id

        WHERE p.status = 'active'

        ORDER BY
            CASE
                WHEN p.stock_quantity <= p.minimum_stock
                THEN 0
                ELSE 1
            END,
            p.product_name ASC
    ");

    return $stmt->fetchAll();
}

// ============================================================
// COUNT ACTIVE BRANDS
// ============================================================

function countBrands(): int
{
    $pdo = getDBConnection();

    $stmt = $pdo->query("
        SELECT COUNT(*) AS total
        FROM brands
        WHERE status = 'active'
    ");

    return (int)$stmt->fetch()['total'];
}

// ============================================================
// GET STOCK MOVEMENTS
// ============================================================

function getStockMovements(
    int $limit = 30,
    ?int $product_id = null
): array {

    $pdo = getDBConnection();

    $limit = max(1, min($limit, 500));

    if ($product_id !== null && $product_id > 0) {

        $sql = "
            SELECT
                sm.*,
                p.product_name,
                p.unit
            FROM stock_movements sm

            LEFT JOIN products p
                ON sm.product_id = p.product_id

            WHERE sm.product_id = :product_id

            ORDER BY sm.created_at DESC, sm.movement_id DESC

            LIMIT $limit
        ";

        $stmt = $pdo->prepare($sql);

        $stmt->bindValue(
            ':product_id',
            $product_id,
            PDO::PARAM_INT
        );

    } else {

        $sql = "
            SELECT
                sm.*,
                p.product_name,
                p.unit
            FROM stock_movements sm

            LEFT JOIN products p
                ON sm.product_id = p.product_id

            ORDER BY
                sm.created_at DESC,
                sm.movement_id DESC

            LIMIT $limit
        ";

        $stmt = $pdo->prepare($sql);
    }

    $stmt->execute();

    return $stmt->fetchAll();
}

// ============================================================
// POST PROCESSING
// ============================================================

$success_msg = '';
$error_msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ========================================================
    // SELL
    // ========================================================

    if (isset($_POST['sell_product'])) {

        $product_id = (int)($_POST['sell_product_id'] ?? 0);

        $quantity = (int)($_POST['sell_quantity'] ?? 0);

        $note = trim(
            (string)($_POST['sell_note'] ?? '')
        );

        if ($product_id <= 0 || $quantity <= 0) {

            $error_msg = 'مهرباني وکړئ سم محصول او مقدار وټاکئ!';

        } else {

            $result = sellProduct(
                $product_id,
                $quantity,
                null,
                $note
            );

            if ($result['success']) {

                $success_msg =
                    $result['message'] .
                    " (مخکې: {$result['stock_before']} → وروسته: {$result['stock_after']})";

            } else {

                $error_msg = $result['message'];
            }
        }
    }

    // ========================================================
    // PURCHASE
    // ========================================================

    elseif (isset($_POST['purchase_product'])) {

        $product_id = (int)($_POST['purchase_product_id'] ?? 0);

        $quantity = (int)($_POST['purchase_quantity'] ?? 0);

        $note = trim(
            (string)($_POST['purchase_note'] ?? '')
        );

        if ($product_id <= 0 || $quantity <= 0) {

            $error_msg = 'مهرباني وکړئ سم محصول او مقدار وټاکئ!';

        } else {

            $result = purchaseProduct(
                $product_id,
                $quantity,
                null,
                $note
            );

            if ($result['success']) {

                $success_msg =
                    $result['message'] .
                    " (مخکې: {$result['stock_before']} → وروسته: {$result['stock_after']})";

            } else {

                $error_msg = $result['message'];
            }
        }
    }

    // ========================================================
    // SINGLE STOCK UPDATE
    // ========================================================

    elseif (isset($_POST['update_single_stock'])) {

        $product_id = (int)(
            $_POST['single_product_id'] ?? 0
        );

        $new_quantity = (int)(
            $_POST['single_stock_quantity'] ?? 0
        );

        if ($product_id <= 0 || $new_quantity < 0) {

            $error_msg = 'د موجودیت معلومات ناسم دي!';

        } else {

            $result = adjustStock(
                $product_id,
                $new_quantity,
                'لاسي تعدیل'
            );

            if ($result['success']) {

                $success_msg = $result['message'];

            } else {

                $error_msg = $result['message'];
            }
        }
    }

    // ========================================================
    // UPDATE ALL STOCKS
    // ========================================================

    elseif (isset($_POST['update_all_stocks'])) {

        $product_ids = $_POST['product_id'] ?? [];

        $quantities = $_POST['stock_quantity'] ?? [];

        if (!is_array($product_ids)) {
            $product_ids = [];
        }

        if (!is_array($quantities)) {
            $quantities = [];
        }

        $success_count = 0;
        $fail_count = 0;
        $skipped_count = 0;

        $total_items = count($product_ids);

        for ($i = 0; $i < $total_items; $i++) {

            $product_id = (int)($product_ids[$i] ?? 0);

            if (
                $product_id <= 0 ||
                !isset($quantities[$i]) ||
                $quantities[$i] === ''
            ) {
                continue;
            }

            $new_quantity = (int)$quantities[$i];

            if ($new_quantity < 0) {
                $fail_count++;
                continue;
            }

            $result = adjustStock(
                $product_id,
                $new_quantity,
                'د ټولو محصولاتو لاسي تعدیل'
            );

            if ($result['success']) {

                if (!empty($result['skipped'])) {
                    $skipped_count++;
                } else {
                    $success_count++;
                }

            } else {

                $fail_count++;
            }
        }

        if ($success_count > 0) {

            $success_msg =
                "$success_count محصولات په بریالیتوب سره تازه شول!";

            if ($skipped_count > 0) {
                $success_msg .=
                    " ($skipped_count کې بدلون ته اړتیا نه وه)";
            }

            if ($fail_count > 0) {

                $error_msg =
                    "$fail_count محصولات تازه نه شول.";
            }

        } elseif (
            $skipped_count > 0 &&
            $fail_count === 0
        ) {

            $success_msg =
                'هیڅ بدلون ندی شوی — موجودیتونه لا دمخه سم دي.';

        } elseif ($fail_count > 0) {

            $error_msg =
                "$fail_count محصولات تازه نه شول.";

        } else {

            $error_msg =
                'هیڅ محصول د تازه کولو لپاره ونه موندل شو.';
        }
    }
}

// ============================================================
// LOAD DATA
// ============================================================

$products = getAllProductsWithStock();

$total_products = count($products);

$total_stock = 0;

foreach ($products as $product) {
    $total_stock += (int)$product['stock_quantity'];
}

$low_stock_products = array_filter(
    $products,
    function ($product) {
        return $product['stock_status'] === 'low';
    }
);

$low_stock_count = count($low_stock_products);

$total_brands = countBrands();

// ============================================================
// HISTORY FILTER
// ============================================================

$filter_product_id = null;

if (
    isset($_GET['history_product']) &&
    $_GET['history_product'] !== ''
) {

    $filter_product_id =
        (int)$_GET['history_product'];

    if ($filter_product_id <= 0) {
        $filter_product_id = null;
    }
}

$stock_movements =
    getStockMovements(
        30,
        $filter_product_id
    );

// ============================================================
// MOVEMENT LABELS
// ============================================================

$type_labels = [

    'purchase_in'
        => 'پیرودنه (داخل)',

    'sale_out'
        => 'پلورنه (خارج)',

    'return_in'
        => 'بیرته راستنیدل (داخل)',

    'return_out'
        => 'بیرته ورکول (خارج)',

    'adjustment_in'
        => 'تعدیل (زیات)',

    'adjustment_out'
        => 'تعدیل (کم)',

    'transfer'
        => 'انتقال'
];

?>
<!DOCTYPE html>

<html lang="ps" dir="rtl">

<head>

<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1.0"
>

<title>د موجودیت مدیریت - Stock</title>

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css"
>

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
}

body {
    background: #f0f2f5;
    padding: 20px;
}

.container {
    max-width: 1400px;
    margin: 0 auto;
}

.header {
    background: linear-gradient(135deg, #2c3e50, #34495e);
    color: white;
    padding: 20px 30px;
    border-radius: 12px;
    margin-bottom: 30px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

.header h1 {
    font-size: 28px;
}

.header h1 i {
    margin-left: 10px;
}

.header .subtitle {
    font-size: 14px;
    opacity: 0.8;
}

.stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    gap: 15px;
    margin-bottom: 30px;
}

.stat-card {
    background: white;
    padding: 15px;
    border-radius: 12px;
    box-shadow: 0 2px 10px rgba(0,0,0,0.05);
    text-align: center;
    border-right: 5px solid #3498db;
}

.stat-card .number {
    font-size: 28px;
    font-weight: bold;
    color: #2c3e50;
}

.stat-card .label {
    color: #7f8c8d;
    margin-top: 5px;
    font-size: 13px;
}

.stat-card:nth-child(2) {
    border-right-color: #2ecc71;
}

.stat-card:nth-child(3) {
    border-right-color: #e67e22;
}

.stat-card:nth-child(4) {
    border-right-color: #9b59b6;
}

.alert {
    padding: 15px 20px;
    border-radius: 8px;
    margin-bottom: 20px;
    font-weight: 500;
}

.alert-success {
    background: #d4edda;
    color: #155724;
    border: 1px solid #c3e6cb;
}

.alert-error {
    background: #f8d7da;
    color: #721c24;
    border: 1px solid #f5c6cb;
}

.btn {
    display: inline-block;
    padding: 8px 18px;
    border: none;
    border-radius: 6px;
    font-size: 14px;
    cursor: pointer;
    transition: 0.2s;
    text-decoration: none;
}

.btn-primary {
    background: #3498db;
    color: white;
}

.btn-primary:hover {
    background: #2980b9;
}

.btn-success {
    background: #2ecc71;
    color: white;
}

.btn-success:hover {
    background: #27ae60;
}

.btn-danger {
    background: #e74c3c;
    color: white;
}

.btn-danger:hover {
    background: #c0392b;
}

.btn-warning {
    background: #f39c12;
    color: white;
}

.btn-warning:hover {
    background: #e67e22;
}

.btn-info {
    background: #17a2b8;
    color: white;
}

.btn-info:hover {
    background: #138496;
}

.btn-secondary {
    background: #6c757d;
    color: white;
}

.btn-secondary:hover {
    background: #5a6268;
}

.btn-sm {
    padding: 5px 12px;
    font-size: 12px;
}

.btn:disabled {
    opacity: 0.6;
    cursor: not-allowed;
}

.card {
    background: white;
    border-radius: 12px;
    box-shadow: 0 2px 15px rgba(0,0,0,0.08);
    padding: 25px;
    margin-bottom: 30px;
}

.card-header {
    font-size: 20px;
    font-weight: 600;
    margin-bottom: 20px;
    border-bottom: 2px solid #ecf0f1;
    padding-bottom: 12px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
}

.card-header i {
    margin-left: 10px;
    color: #3498db;
}

.table-responsive {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    font-size: 14px;
}

table th {
    background: #f8f9fa;
    text-align: right;
    padding: 12px 10px;
    border-bottom: 2px solid #dee2e6;
}

table td {
    padding: 10px;
    border-bottom: 1px solid #ecf0f1;
    vertical-align: middle;
}

table tr:hover {
    background: #f8f9fa;
}

table tr.low-stock {
    background: #fff3cd;
}

table tr.low-stock:hover {
    background: #f5e6b0;
}

.badge {
    display: inline-block;
    padding: 4px 10px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 500;
}

.badge-success {
    background: #d4edda;
    color: #155724;
}

.badge-danger {
    background: #f8d7da;
    color: #721c24;
}

.badge-warning {
    background: #fff3cd;
    color: #856404;
}

.badge-info {
    background: #d1ecf1;
    color: #0c5460;
}

.badge-in {
    background: #d4edda;
    color: #155724;
}

.badge-out {
    background: #f8d7da;
    color: #721c24;
}

.badge-adjustment {
    background: #fff3cd;
    color: #856404;
}

.badge-transfer {
    background: #e2e3e5;
    color: #383d41;
}

.product-image {
    max-width: 50px;
    max-height: 50px;
    object-fit: cover;
    border-radius: 6px;
}

.stock-input {
    display: flex;
    gap: 8px;
    align-items: center;
    flex-wrap: wrap;
}

.stock-input input[type="number"] {
    width: 80px;
    padding: 6px;
    border: 2px solid #ddd;
    border-radius: 6px;
    font-size: 14px;
}

.stock-input input[type="number"]:focus {
    border-color: #3498db;
    outline: none;
}

.stock-low {
    color: #e74c3c;
    font-weight: bold;
}

.stock-normal {
    color: #27ae60;
}

.form-row {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 15px;
    margin-bottom: 15px;
}

.form-group {
    display: flex;
    flex-direction: column;
}

.form-group label {
    font-weight: 500;
    margin-bottom: 5px;
    font-size: 13px;
    color: #555;
}

.form-group input,
.form-group select,
.form-group textarea {
    padding: 10px;
    border: 1px solid #ddd;
    border-radius: 6px;
    font-size: 14px;
    width: 100%;
}

.form-group input:focus,
.form-group select:focus,
.form-group textarea:focus {
    outline: none;
    border-color: #3498db;
    box-shadow: 0 0 0 3px rgba(52,152,219,0.2);
}

.action-panel {
    background: #f8f9fa;
    padding: 20px;
    border-radius: 10px;
    margin-bottom: 20px;
}

.action-panel.sell {
    border-right: 4px solid #f39c12;
}

.action-panel.purchase {
    border-right: 4px solid #2ecc71;
}

.product-info-box {
    background: #e8f4f8;
    padding: 12px;
    border-radius: 8px;
    margin-top: 10px;
    display: none;
    border-right: 3px solid #3498db;
}

.product-info-box.show {
    display: block;
}

.product-info-box .info-row {
    display: flex;
    justify-content: space-between;
    padding: 5px 0;
    font-size: 14px;
}

.product-info-box .info-row strong {
    color: #2c3e50;
}

.movement-in {
    color: #27ae60;
    font-weight: bold;
}

.movement-out {
    color: #e74c3c;
    font-weight: bold;
}

.filter-bar {
    display: flex;
    gap: 10px;
    align-items: center;
    flex-wrap: wrap;
    margin-bottom: 15px;
}

.empty-message {
    text-align: center;
    color: #999;
    padding: 30px !important;
}

.empty-message i {
    display: block;
    font-size: 35px;
    margin-bottom: 10px;
    color: #ccc;
}

@media (max-width: 768px) {

    .header {
        flex-direction: column;
        text-align: center;
    }

    .stats {
        grid-template-columns: 1fr 1fr;
    }

    .stock-input {
        flex-direction: column;
        align-items: stretch;
    }

    .stock-input input[type="number"] {
        width: 100%;
    }
}

</style>

</head>

<body>

<div class="container">

<!-- ========================================================
HEADER
========================================================= -->

<div class="header">

    <div>

        <h1>
            <i class="fas fa-cubes"></i>
            د موجودیت مدیریت
        </h1>

        <span class="subtitle">
            بریښنایی پلورنځی - د محصولاتو ذخیره
        </span>

    </div>

    <div
        style="
            display:flex;
            align-items:center;
            gap:15px;
            flex-wrap:wrap;
        "
    >

        <a
            href="admin_dashboard.php"
            class="btn"
            style="
                background:#e67e22;
                color:white;
                padding:8px 18px;
                border-radius:6px;
                text-decoration:none;
                display:inline-flex;
                align-items:center;
                gap:5px;
            "
        >
            <i class="fas fa-arrow-right"></i>
            ډشبورډ
        </a>

        <a
            href="products_management.php"
            class="btn"
            style="
                background:#3498db;
                color:white;
                padding:8px 18px;
                border-radius:6px;
                text-decoration:none;
                display:inline-flex;
                align-items:center;
                gap:5px;
            "
        >
            <i class="fas fa-boxes"></i>
            محصولات
        </a>

        <span class="subtitle">
            نن:
            <?php echo e(date('Y-m-d H:i')); ?>
        </span>

    </div>

</div>

<!-- ========================================================
STATISTICS
========================================================= -->

<div class="stats">

    <div class="stat-card">

        <div class="number">
            <?php echo $total_products; ?>
        </div>

        <div class="label">
            <i class="fas fa-box"></i>
            ټول محصولات
        </div>

    </div>

    <div class="stat-card">

        <div class="number">
            <?php echo number_format($total_stock); ?>
        </div>

        <div class="label">
            <i class="fas fa-cubes"></i>
            ټول موجودیت
        </div>

    </div>

    <div class="stat-card">

        <div class="number">
            <?php echo $low_stock_count; ?>
        </div>

        <div class="label">
            <i class="fas fa-exclamation-triangle"></i>
            کم موجودیت
        </div>

    </div>

    <div class="stat-card">

        <div class="number">
            <?php echo $total_brands; ?>
        </div>

        <div class="label">
            <i class="fas fa-trademark"></i>
            برانډونه
        </div>

    </div>

</div>

<!-- ========================================================
MESSAGES
========================================================= -->

<?php if ($success_msg !== ''): ?>

    <div class="alert alert-success">

        <i class="fas fa-check-circle"></i>

        <?php echo e($success_msg); ?>

    </div>

<?php endif; ?>

<?php if ($error_msg !== ''): ?>

    <div class="alert alert-error">

        <i class="fas fa-exclamation-circle"></i>

        <?php echo e($error_msg); ?>

    </div>

<?php endif; ?>

<!-- ========================================================
SELL
========================================================= -->

<div
    class="card"
    style="border-right:5px solid #f39c12;"
>

    <div class="card-header">

        <span>

            <i
                class="fas fa-shopping-cart"
                style="color:#f39c12;"
            ></i>

            د جنس پلورنه
            (موجودیت به اتوماتیک کم شي)

        </span>

    </div>

    <form
        method="post"
        id="sellForm"
        onsubmit="return validateSellForm()"
    >

        <div class="action-panel sell">

            <div class="form-row">

                <div class="form-group">

                    <label>

                        <i class="fas fa-box"></i>

                        محصول وټاکئ *

                    </label>

                    <select
                        name="sell_product_id"
                        id="sellProductSelect"
                        required
                        onchange="showProductInfo()"
                    >

                        <option value="">
                            -- محصول وټاکئ --
                        </option>

                        <?php foreach ($products as $p): ?>

                            <option
                                value="<?php echo (int)$p['product_id']; ?>"
                                data-stock="<?php echo (int)$p['stock_quantity']; ?>"
                                data-name="<?php echo e($p['product_name']); ?>"
                                data-unit="<?php echo e($p['unit']); ?>"
                            >

                                <?php echo e($p['product_name']); ?>

                                (موجودیت:
                                <?php echo (int)$p['stock_quantity']; ?>)

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div class="form-group">

                    <label>

                        <i class="fas fa-sort-numeric-up"></i>

                        مقدار (ټوکه) *

                    </label>

                    <input
                        type="number"
                        name="sell_quantity"
                        id="sellQuantity"
                        min="1"
                        value="1"
                        required
                        oninput="showProductInfo()"
                    >

                </div>

                <div class="form-group">

                    <label>

                        <i class="fas fa-sticky-note"></i>

                        یادونه

                    </label>

                    <input
                        type="text"
                        name="sell_note"
                        placeholder="د مشتری نوم، د فاکتور شمېره..."
                    >

                </div>

            </div>

            <div
                class="product-info-box"
                id="productInfoBox"
            >

                <div class="info-row">

                    <span>د محصول نوم:</span>

                    <strong id="infoName">-</strong>

                </div>

                <div class="info-row">

                    <span>اوسنی موجودیت:</span>

                    <strong id="infoStock">-</strong>

                </div>

                <div class="info-row">

                    <span>واحد:</span>

                    <strong id="infoUnit">-</strong>

                </div>

                <div
                    class="info-row"
                    style="
                        border-top:1px solid #ccc;
                        margin-top:5px;
                        padding-top:8px;
                    "
                >

                    <span>
                        د پلورنې وروسته موجودیت:
                    </span>

                    <strong
                        id="infoAfterStock"
                        style="color:#e74c3c;"
                    >
                        -
                    </strong>

                </div>

            </div>

            <div style="margin-top:15px;">

                <button
                    type="submit"
                    name="sell_product"
                    value="1"
                    id="sellSubmitBtn"
                    class="btn btn-warning"
                    style="
                        padding:10px 30px;
                        font-size:15px;
                    "
                >

                    <i class="fas fa-check"></i>

                    پلورنه ثبت کړئ
                    (موجودیت کم شي)

                </button>

            </div>

        </div>

    </form>

</div>

<!-- ========================================================
PURCHASE
========================================================= -->

<div
    class="card"
    style="border-right:5px solid #2ecc71;"
>

    <div class="card-header">

        <span>

            <i
                class="fas fa-truck-loading"
                style="color:#2ecc71;"
            ></i>

            نوی موجودیت اضافه کړئ
            (پیرودنه)

        </span>

    </div>

    <form
        method="post"
        id="purchaseForm"
        onsubmit="return validatePurchaseForm()"
    >

        <div class="action-panel purchase">

            <div class="form-row">

                <div class="form-group">

                    <label>

                        <i class="fas fa-box"></i>

                        محصول وټاکئ *

                    </label>

                    <select
                        name="purchase_product_id"
                        required
                    >

                        <option value="">
                            -- محصول وټاکئ --
                        </option>

                        <?php foreach ($products as $p): ?>

                            <option
                                value="<?php echo (int)$p['product_id']; ?>"
                            >

                                <?php echo e($p['product_name']); ?>

                                (موجودیت:
                                <?php echo (int)$p['stock_quantity']; ?>)

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div class="form-group">

                    <label>

                        <i class="fas fa-sort-numeric-up"></i>

                        مقدار (ټوکه) *

                    </label>

                    <input
                        type="number"
                        name="purchase_quantity"
                        min="1"
                        value="1"
                        required
                    >

                </div>

                <div class="form-group">

                    <label>

                        <i class="fas fa-sticky-note"></i>

                        یادونه

                    </label>

                    <input
                        type="text"
                        name="purchase_note"
                        placeholder="د عرضه کوونکي نوم..."
                    >

                </div>

            </div>

            <div style="margin-top:15px;">

                <button
                    type="submit"
                    name="purchase_product"
                    value="1"
                    id="purchaseSubmitBtn"
                    class="btn btn-success"
                    style="
                        padding:10px 30px;
                        font-size:15px;
                    "
                >

                    <i class="fas fa-plus"></i>

                    موجودیت اضافه کړئ

                </button>

            </div>

        </div>

    </form>

</div>

<!-- ========================================================
STOCK TABLE
========================================================= -->

<div class="card">

    <div class="card-header">

        <span>

            <i class="fas fa-list"></i>

            د محصولاتو موجودیت لیست

        </span>

        <span class="badge badge-info">

            ټول:
            <?php echo $total_products; ?>

        </span>

    </div>

    <form
        method="post"
        id="stockForm"
    >

        <div class="table-responsive">

            <table>

                <thead>

                    <tr>

                        <th>ID</th>
                        <th>انځور</th>
                        <th>نوم</th>
                        <th>کټګورۍ</th>
                        <th>برانډ</th>
                        <th>واحد</th>
                        <th>لږترلږه</th>
                        <th>موجودیت</th>
                        <th>حالت</th>
                        <th>عملیات</th>

                    </tr>

                </thead>

                <tbody>

                <?php if (empty($products)): ?>

                    <tr>

                        <td
                            colspan="10"
                            class="empty-message"
                        >

                            <i class="fas fa-box-open"></i>

                            <strong>
                                هیڅ فعال محصول نشته
                            </strong>

                            <br>

                            لومړی په
                            <a href="products_management.php">
                                محصولات
                            </a>
                            برخه کې محصول جوړ کړئ.

                        </td>

                    </tr>

                <?php else: ?>

                    <?php foreach ($products as $p): ?>

                        <tr
                            class="<?php
                                echo $p['stock_status'] === 'low'
                                    ? 'low-stock'
                                    : '';
                            ?>"
                        >

                            <td>
                                <?php echo (int)$p['product_id']; ?>
                            </td>

                            <td>

                                <?php if (!empty($p['image'])): ?>

                                    <img
                                        src="<?php echo e($p['image']); ?>"
                                        alt="تصویر"
                                        class="product-image"
                                    >

                                <?php else: ?>

                                    <span style="color:#ccc;">
                                        نه
                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>

                                <strong>
                                    <?php echo e($p['product_name']); ?>
                                </strong>

                            </td>

                            <td>
                                <?php echo e($p['category_name'] ?? ''); ?>
                            </td>

                            <td>
                                <?php echo e($p['brand_name'] ?? ''); ?>
                            </td>

                            <td>
                                <?php echo e($p['unit']); ?>
                            </td>

                            <td>
                                <?php echo (int)$p['minimum_stock']; ?>
                            </td>

                            <td>

                                <div class="stock-input">

                                    <input
                                        type="number"
                                        name="stock_quantity[]"
                                        value="<?php echo (int)$p['stock_quantity']; ?>"
                                        min="0"
                                    >

                                    <input
                                        type="hidden"
                                        name="product_id[]"
                                        value="<?php echo (int)$p['product_id']; ?>"
                                    >

                                </div>

                            </td>

                            <td>

                                <?php if ($p['stock_status'] === 'low'): ?>

                                    <span class="badge badge-danger">

                                        <i class="fas fa-exclamation-circle"></i>

                                        کم

                                    </span>

                                <?php else: ?>

                                    <span class="badge badge-success">

                                        <i class="fas fa-check-circle"></i>

                                        عادي

                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>

                                <div
                                    style="
                                        display:flex;
                                        gap:5px;
                                        flex-wrap:wrap;
                                    "
                                >

                                    <button
                                        type="button"
                                        class="btn btn-warning btn-sm"
                                        onclick='quickSell(
                                            <?php echo (int)$p['product_id']; ?>,
                                            <?php echo json_encode(
                                                (string)$p['product_name'],
                                                JSON_UNESCAPED_UNICODE
                                            ); ?>,
                                            <?php echo (int)$p['stock_quantity']; ?>
                                        )'
                                    >

                                        <i class="fas fa-shopping-cart"></i>

                                        وپلوره

                                    </button>

                                    <a
                                        href="?history_product=<?php
                                            echo (int)$p['product_id'];
                                        ?>#movements"
                                        class="btn btn-secondary btn-sm"
                                    >

                                        <i class="fas fa-history"></i>

                                        تاریخچه

                                    </a>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <?php if (!empty($products)): ?>

            <div
                style="
                    margin-top:20px;
                    display:flex;
                    gap:10px;
                    flex-wrap:wrap;
                    align-items:center;
                "
            >

                <button
                    type="submit"
                    name="update_all_stocks"
                    value="1"
                    id="updateAllBtn"
                    class="btn btn-success"
                >

                    <i class="fas fa-save"></i>

                    ټول لاسي تازه کړئ

                </button>

                <span
                    style="
                        color:#7f8c8d;
                        font-size:13px;
                    "
                >

                    <i class="fas fa-info-circle"></i>

                    د ټولو محصولاتو موجودیت یو ځل لاسي تعدیل کړئ
                    (په stock_movements کې ثبت شي)

                </span>

            </div>

        <?php endif; ?>

    </form>

</div>

<!-- ========================================================
MOVEMENT HISTORY
========================================================= -->

<div
    class="card"
    id="movements"
    style="border-right:5px solid #9b59b6;"
>

    <div class="card-header">

        <span>

            <i
                class="fas fa-history"
                style="color:#9b59b6;"
            ></i>

            د موجودیت حرکتونو تاریخچه

        </span>

        <span class="badge badge-info">

            <?php echo count($stock_movements); ?>

            ریکارډونه

        </span>

    </div>

    <div class="filter-bar">

        <form
            method="get"
            style="
                display:flex;
                gap:10px;
                align-items:center;
                flex-wrap:wrap;
            "
        >

            <label style="font-weight:500;">

                د محصول له مخې فلټر:

            </label>

            <select
                name="history_product"
                onchange="this.form.submit()"
                style="
                    padding:8px;
                    border-radius:6px;
                    border:1px solid #ddd;
                "
            >

                <option value="">
                    ټول محصولات
                </option>

                <?php foreach ($products as $p): ?>

                    <option
                        value="<?php echo (int)$p['product_id']; ?>"
                        <?php
                        echo (
                            $filter_product_id ===
                            (int)$p['product_id']
                        )
                            ? 'selected'
                            : '';
                        ?>
                    >

                        <?php echo e($p['product_name']); ?>

                    </option>

                <?php endforeach; ?>

            </select>

            <?php if ($filter_product_id !== null): ?>

                <a
                    href="stock.php#movements"
                    class="btn btn-secondary btn-sm"
                >

                    <i class="fas fa-times"></i>

                    فلټر پاک کړئ

                </a>

            <?php endif; ?>

        </form>

    </div>

    <div class="table-responsive">

        <table>

            <thead>

                <tr>

                    <th>#</th>
                    <th>محصول</th>
                    <th>ډول</th>
                    <th>مرجع</th>
                    <th>مقدار</th>
                    <th>مخکې</th>
                    <th>وروسته</th>
                    <th>یادونه</th>
                    <th>نیټه</th>

                </tr>

            </thead>

            <tbody>

            <?php if (empty($stock_movements)): ?>

                <tr>

                    <td
                        colspan="9"
                        class="empty-message"
                    >

                        <i class="fas fa-history"></i>

                        هیڅ stock movement نشته

                    </td>

                </tr>

            <?php else: ?>

                <?php foreach ($stock_movements as $m): ?>

                    <?php

                    $movement_type =
                        (string)$m['movement_type'];

                    $type_label =
                        $type_labels[$movement_type]
                        ?? $movement_type;

                    if (
                        in_array(
                            $movement_type,
                            [
                                'purchase_in',
                                'return_in',
                                'adjustment_in'
                            ],
                            true
                        )
                    ) {

                        $badge_class = 'badge-in';
                        $movement_class = 'movement-in';
                        $quantity_prefix = '+';

                    } elseif (
                        in_array(
                            $movement_type,
                            [
                                'sale_out',
                                'return_out',
                                'adjustment_out'
                            ],
                            true
                        )
                    ) {

                        $badge_class = 'badge-out';
                        $movement_class = 'movement-out';
                        $quantity_prefix = '-';

                    } elseif (
                        $movement_type === 'transfer'
                    ) {

                        $badge_class = 'badge-transfer';
                        $movement_class = '';
                        $quantity_prefix = '';

                    } else {

                        $badge_class = 'badge-info';
                        $movement_class = '';
                        $quantity_prefix = '';
                    }

                    ?>

                    <tr>

                        <td>
                            <?php echo (int)$m['movement_id']; ?>
                        </td>

                        <td>

                            <strong>

                                <?php
                                echo e(
                                    $m['product_name']
                                    ?? 'محصول حذف شوی'
                                );
                                ?>

                            </strong>

                        </td>

                        <td>

                            <span
                                class="badge <?php
                                    echo $badge_class;
                                ?>"
                            >

                                <?php echo e($type_label); ?>

                            </span>

                        </td>

                        <td>

                            <?php if (!empty($m['reference_type'])): ?>

                                <span class="badge badge-info">

                                    <?php
                                    echo e(
                                        $m['reference_type']
                                    );
                                    ?>

                                </span>

                                <?php if (
                                    !empty($m['reference_id'])
                                ): ?>

                                    #
                                    <?php
                                    echo (int)$m['reference_id'];
                                    ?>

                                <?php endif; ?>

                            <?php else: ?>

                                -

                            <?php endif; ?>

                        </td>

                        <td
                            class="<?php
                                echo $movement_class;
                            ?>"
                        >

                            <?php
                            echo $quantity_prefix .
                                 (int)$m['quantity'];
                            ?>

                        </td>

                        <td>
                            <?php echo (int)$m['stock_before']; ?>
                        </td>

                        <td>

                            <strong>
                                <?php echo (int)$m['stock_after']; ?>
                            </strong>

                        </td>

                        <td
                            style="
                                font-size:12px;
                                color:#666;
                            "
                        >

                            <?php
                            echo e(
                                $m['notes'] ?? ''
                            );
                            ?>

                        </td>

                        <td
                            style="
                                font-size:12px;
                            "
                        >

                            <?php
                            echo e(
                                date(
                                    'Y-m-d H:i',
                                    strtotime(
                                        (string)$m['created_at']
                                    )
                                )
                            );
                            ?>

                        </td>

                    </tr>

                <?php endforeach; ?>

            <?php endif; ?>

            </tbody>

        </table>

    </div>

</div>

<!-- ========================================================
LOW STOCK
========================================================= -->

<?php if ($low_stock_count > 0): ?>

<div
    class="card"
    style="border-right:5px solid #e74c3c;"
>

    <div class="card-header">

        <span>

            <i
                class="fas fa-exclamation-triangle"
                style="color:#e74c3c;"
            ></i>

            کم موجودیت محصولات

        </span>

        <span class="badge badge-danger">

            <?php echo $low_stock_count; ?>

            محصولات

        </span>

    </div>

    <div class="table-responsive">

        <table>

            <thead>

                <tr>

                    <th>نوم</th>
                    <th>برانډ</th>
                    <th>موجودیت</th>
                    <th>لږترلږه</th>
                    <th>واحد</th>
                    <th>عملیات</th>

                </tr>

            </thead>

            <tbody>

                <?php foreach ($low_stock_products as $p): ?>

                    <tr>

                        <td>

                            <strong>
                                <?php echo e($p['product_name']); ?>
                            </strong>

                        </td>

                        <td>
                            <?php echo e($p['brand_name'] ?? ''); ?>
                        </td>

                        <td class="stock-low">

                            <?php echo (int)$p['stock_quantity']; ?>

                        </td>

                        <td>

                            <?php echo (int)$p['minimum_stock']; ?>

                        </td>

                        <td>

                            <?php echo e($p['unit']); ?>

                        </td>

                        <td>

                            <button
                                type="button"
                                class="btn btn-success btn-sm"
                                onclick='quickPurchase(
                                    <?php echo (int)$p['product_id']; ?>,
                                    <?php echo json_encode(
                                        (string)$p['product_name'],
                                        JSON_UNESCAPED_UNICODE
                                    ); ?>
                                )'
                            >

                                <i class="fas fa-plus"></i>

                                اضافه کړئ

                            </button>

                        </td>

                    </tr>

                <?php endforeach; ?>

            </tbody>

        </table>

    </div>

    <div
        style="
            margin-top:15px;
            padding:10px;
            background:#fff3cd;
            border-radius:8px;
            color:#856404;
        "
    >

        <i class="fas fa-info-circle"></i>

        پورتني محصولات کم شوي دي.
        مهرباني وکړئ نوی موجودیت اضافه کړئ.

    </div>

</div>

<?php endif; ?>

<!-- ========================================================
FOOTER
========================================================= -->

<div
    style="
        text-align:center;
        padding:20px;
        color:#999;
        font-size:13px;
    "
>

    &copy;

    <?php echo date('Y'); ?>

    د بریښنایی توکو پلورنځی - ټول حقونه خوندي دي

</div>

</div>

<script>

// ============================================================
// DOUBLE SUBMIT PROTECTION
// ============================================================

let isSubmitting = false;

function preventDoubleSubmit(button) {

    if (isSubmitting) {
        return false;
    }

    isSubmitting = true;

    if (button) {

        button.disabled = true;

        button.innerHTML =
            '<i class="fas fa-spinner fa-spin"></i> ' +
            'مهرباني وکړئ انتظار وکړئ...';
    }

    return true;
}

// ============================================================
// SELL VALIDATION
// ============================================================

function validateSellForm() {

    const select =
        document.getElementById('sellProductSelect');

    const qtyInput =
        document.getElementById('sellQuantity');

    if (!select.value) {

        alert('مهرباني وکړئ محصول وټاکئ!');

        return false;
    }

    const qty =
        parseInt(qtyInput.value, 10) || 0;

    if (qty <= 0) {

        alert('مقدار باید له صفر څخه زیات وي!');

        return false;
    }

    const option =
        select.options[select.selectedIndex];

    const stock =
        parseInt(
            option.dataset.stock,
            10
        ) || 0;

    if (qty > stock) {

        alert(
            '⚠️ کافي موجودیت نشته!\n\n' +
            'اوسنی: ' + stock + '\n' +
            'غوښتل شوی: ' + qty
        );

        return false;
    }

    return preventDoubleSubmit(
        document.getElementById('sellSubmitBtn')
    );
}

// ============================================================
// PURCHASE VALIDATION
// ============================================================

function validatePurchaseForm() {

    const form =
        document.getElementById('purchaseForm');

    const select =
        form.querySelector(
            'select[name="purchase_product_id"]'
        );

    const qtyInput =
        form.querySelector(
            'input[name="purchase_quantity"]'
        );

    if (!select.value) {

        alert('مهرباني وکړئ محصول وټاکئ!');

        return false;
    }

    const qty =
        parseInt(qtyInput.value, 10) || 0;

    if (qty <= 0) {

        alert('مقدار باید له صفر څخه زیات وي!');

        return false;
    }

    return preventDoubleSubmit(
        document.getElementById('purchaseSubmitBtn')
    );
}

// ============================================================
// SHOW PRODUCT INFO
// ============================================================

function showProductInfo() {

    const select =
        document.getElementById(
            'sellProductSelect'
        );

    const option =
        select.options[select.selectedIndex];

    const infoBox =
        document.getElementById(
            'productInfoBox'
        );

    const qtyInput =
        document.getElementById(
            'sellQuantity'
        );

    if (select.value) {

        const stock =
            parseInt(
                option.dataset.stock,
                10
            ) || 0;

        const name =
            option.dataset.name || '';

        const unit =
            option.dataset.unit || '';

        const qty =
            parseInt(
                qtyInput.value,
                10
            ) || 0;

        const afterStock =
            stock - qty;

        document.getElementById(
            'infoName'
        ).textContent = name;

        document.getElementById(
            'infoStock'
        ).textContent =
            stock + ' ' + unit;

        document.getElementById(
            'infoUnit'
        ).textContent = unit;

        const afterEl =
            document.getElementById(
                'infoAfterStock'
            );

        afterEl.textContent =
            afterStock + ' ' + unit;

        if (afterStock < 0) {

            afterEl.style.color =
                '#e74c3c';

            afterEl.textContent =
                afterStock +
                ' ' +
                unit +
                ' ⚠️ کافي موجودیت نشته!';

        } else if (afterStock === 0) {

            afterEl.style.color =
                '#e67e22';

        } else {

            afterEl.style.color =
                '#27ae60';
        }

        infoBox.classList.add('show');

    } else {

        infoBox.classList.remove('show');
    }
}

// ============================================================
// QUICK SELL
// ============================================================

function quickSell(
    productId,
    productName,
    currentStock
) {

    const qty =
        prompt(
            "د '" +
            productName +
            "' څو ټوکه پلورل کیږي؟\n" +
            "اوسنی موجودیت: " +
            currentStock,
            "1"
        );

    if (
        qty !== null &&
        parseInt(qty, 10) > 0
    ) {

        const quantity =
            parseInt(qty, 10);

        if (quantity > currentStock) {

            alert(
                '⚠️ کافي موجودیت نشته!\n\n' +
                'اوسنی: ' +
                currentStock +
                '\nغوښتل شوی: ' +
                quantity
            );

            return;
        }

        if (isSubmitting) {
            return;
        }

        isSubmitting = true;

        const form =
            document.createElement('form');

        form.method = 'POST';

        form.action =
            window.location.pathname;

        const action =
            document.createElement('input');

        action.type = 'hidden';
        action.name = 'sell_product';
        action.value = '1';

        const product =
            document.createElement('input');

        product.type = 'hidden';
        product.name = 'sell_product_id';
        product.value = productId;

        const quantityInput =
            document.createElement('input');

        quantityInput.type = 'hidden';
        quantityInput.name = 'sell_quantity';
        quantityInput.value = quantity;

        const note =
            document.createElement('input');

        note.type = 'hidden';
        note.name = 'sell_note';
        note.value = 'ژر پلورنه';

        form.appendChild(action);
        form.appendChild(product);
        form.appendChild(quantityInput);
        form.appendChild(note);

        document.body.appendChild(form);

        form.submit();
    }
}

// ============================================================
// QUICK PURCHASE
// ============================================================

function quickPurchase(
    productId,
    productName
) {

    const qty =
        prompt(
            "د '" +
            productName +
            "' څو ټوکه اضافه کیږي؟",
            "10"
        );

    if (
        qty !== null &&
        parseInt(qty, 10) > 0
    ) {

        const quantity =
            parseInt(qty, 10);

        if (isSubmitting) {
            return;
        }

        isSubmitting = true;

        const form =
            document.createElement('form');

        form.method = 'POST';

        form.action =
            window.location.pathname;

        const action =
            document.createElement('input');

        action.type = 'hidden';
        action.name = 'purchase_product';
        action.value = '1';

        const product =
            document.createElement('input');

        product.type = 'hidden';
        product.name = 'purchase_product_id';
        product.value = productId;

        const quantityInput =
            document.createElement('input');

        quantityInput.type = 'hidden';
        quantityInput.name = 'purchase_quantity';
        quantityInput.value = quantity;

        const note =
            document.createElement('input');

        note.type = 'hidden';
        note.name = 'purchase_note';
        note.value = 'ژر پیرودنه';

        form.appendChild(action);
        form.appendChild(product);
        form.appendChild(quantityInput);
        form.appendChild(note);

        document.body.appendChild(form);

        form.submit();
    }
}

// ============================================================
// STOCK FORM DOUBLE SUBMIT
// ============================================================

document.addEventListener(
    'DOMContentLoaded',
    function() {

        const stockForm =
            document.getElementById(
                'stockForm'
            );

        if (stockForm) {

            stockForm.addEventListener(
                'submit',
                function(event) {

                    const button =
                        document.getElementById(
                            'updateAllBtn'
                        );

                    if (isSubmitting) {

                        event.preventDefault();

                        return false;
                    }

                    isSubmitting = true;

                    if (button) {

                        button.disabled = true;

                        button.innerHTML =
                            '<i class="fas fa-spinner fa-spin"></i> ' +
                            'مهرباني وکړئ انتظار وکړئ...';
                    }
                }
            );
        }

        // Automatically show info if product selected
        showProductInfo();
    }
);

</script>

</body>

</html>