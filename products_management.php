<?php
// ============================================================
// FILE: products_management.php
// د محصولاتو مدیریت + موجودیت مدیریت
// + Exchange Rate Support (د اسعارو نرخ)
// Barcode او Company نه کارول کېږي
// Capacity یوازې د Brand سره تړاو لري
// ✅ FIX: category_id NOT NULL problem solved
// ============================================================

session_start();

date_default_timezone_set('Asia/Kabul');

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

function getDBConnection()
{
    static $pdo = null;

    if ($pdo === null) {
        try {
            $dsn = "mysql:host=" . DB_HOST .
                   ";dbname=" . DB_NAME .
                   ";charset=utf8mb4";

            $pdo = new PDO(
                $dsn,
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]
            );

            $pdo->exec("SET time_zone = '+04:30'");

        } catch (PDOException $e) {

            error_log(
                'Database connection error: ' . $e->getMessage()
            );

            die(
                '<div style="padding:30px;font-family:Arial;text-align:center;">
                    <h2>Database Connection Failed </h2>
                    <p> Please...Database Check the Settings.</p>

                </div>'
            );
        }
    }

    return $pdo;
}

// ============================================================
// HTML ESCAPE
// ============================================================

function e($value)
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

// ============================================================
// ✅ د USD نرخ helper functions
// ============================================================

function getCurrentUsdRate()
{
    try {
        $pdo = getDBConnection();

        $stmt = $pdo->query("
            SELECT rate_to_afn
            FROM exchange_rates
            WHERE currency_code = 'USD'
            ORDER BY rate_date DESC, rate_time DESC, rate_id DESC
            LIMIT 1
        ");

        $rate = $stmt->fetchColumn();

        return $rate ? (float)$rate : 0.0;

    } catch (Throwable $e) {
        return 0.0;
    }
}

function getCurrentUsdRateId()
{
    try {
        $pdo = getDBConnection();

        $stmt = $pdo->query("
            SELECT rate_id
            FROM exchange_rates
            WHERE currency_code = 'USD'
            ORDER BY rate_date DESC, rate_time DESC, rate_id DESC
            LIMIT 1
        ");

        $id = $stmt->fetchColumn();

        return $id ? (int)$id : null;

    } catch (Throwable $e) {
        return null;
    }
}

function formatMoneyWithCurrency($amount, $currency = 'AFN', $decimals = 2)
{
    $currency = strtoupper(trim((string)$currency));

    if ($currency === 'USD') {
        return '$' . number_format((float)$amount, $decimals);
    }

    return number_format((float)$amount, $decimals) . ' AFN';
}

// ============================================================
// ✅ د اوسني USD نرخ
// ============================================================

$current_usd_rate = getCurrentUsdRate();

// ============================================================
// ✅ د محصولاتو جدول ته د currency کالم اضافه کول
// ============================================================

function columnExistsInTable($table, $column)
{
    try {
        $pdo = getDBConnection();

        $stmt = $pdo->prepare("
            SELECT COUNT(*) AS total
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = ?
            AND COLUMN_NAME = ?
        ");

        $stmt->execute([$table, $column]);

        return ((int)$stmt->fetch()['total'] > 0);

    } catch (Throwable $e) {
        return false;
    }
}

try {
    if (!columnExistsInTable('products', 'currency')) {
        getDBConnection()->exec("
            ALTER TABLE products
            ADD COLUMN currency VARCHAR(10) NOT NULL DEFAULT 'AFN'
        ");
    }

    if (!columnExistsInTable('products', 'purchase_price_usd')) {
        getDBConnection()->exec("
            ALTER TABLE products
            ADD COLUMN purchase_price_usd DECIMAL(15,2) NOT NULL DEFAULT 0
        ");
    }

    if (!columnExistsInTable('products', 'price_usd')) {
        getDBConnection()->exec("
            ALTER TABLE products
            ADD COLUMN price_usd DECIMAL(15,2) DEFAULT 0
        ");
    }
} catch (Throwable $e) {
    error_log('Products DB Setup Error: ' . $e->getMessage());
}

// ============================================================
// ============================================================
 // STOCK DECIMAL SCHEMA CHECK
 // ============================================================
 // موجودیت باید اعشاري ارزښتونه هم وساتي، لکه 0.5 یا 12.75.
 // که پخوانی stock_quantity د INT ډول وي، یوازې یو ځل یې DECIMAL ته اړوو.
 // ============================================================

try {
    $pdo = getDBConnection();

    $stockTypeStmt = $pdo->query("
        SELECT DATA_TYPE
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'products'
          AND COLUMN_NAME = 'stock_quantity'
        LIMIT 1
    ");

    $stockType = strtolower((string)$stockTypeStmt->fetchColumn());

    if ($stockType !== '' && !in_array($stockType, ['decimal', 'numeric', 'double', 'float'], true)) {
        $pdo->exec("
            ALTER TABLE products
            MODIFY COLUMN stock_quantity DECIMAL(15,3) NOT NULL DEFAULT 0
        ");
    }
} catch (Throwable $e) {
    error_log('Stock decimal schema check error: ' . $e->getMessage());
}

// CSRF
// ============================================================

function getCsrfToken()
{
    if (empty($_SESSION['products_csrf_token'])) {
        $_SESSION['products_csrf_token'] = bin2hex(
            random_bytes(32)
        );
    }

    return $_SESSION['products_csrf_token'];
}

function verifyCsrfToken($token)
{
    return isset($_SESSION['products_csrf_token'])
        && is_string($token)
        && hash_equals(
            $_SESSION['products_csrf_token'],
            $token
        );
}

$csrf_token = getCsrfToken();

// ============================================================
// REDIRECT
// ============================================================

function redirectToSelf($params = [])
{
    $url = $_SERVER['PHP_SELF'];

    if (!empty($params)) {
        $url .= '?' . http_build_query($params);
    }

    header('Location: ' . $url);
    exit;
}

// ============================================================
// BRAND FUNCTIONS
// ============================================================

function getOrCreateBrand($brand_name)
{
    $brand_name = trim((string)$brand_name);

    if ($brand_name === '') {
        return null;
    }

    try {
        $pdo = getDBConnection();

        $stmt = $pdo->prepare(
            "SELECT brand_id
             FROM brands
             WHERE LOWER(TRIM(brand_name))
                   = LOWER(TRIM(?))
             LIMIT 1"
        );

        $stmt->execute([$brand_name]);

        $brand = $stmt->fetch();

        if ($brand) {
            return (int)$brand['brand_id'];
        }

        $stmt = $pdo->prepare(
            "INSERT INTO brands
             (brand_name, status)
             VALUES (?, 'active')"
        );

        $stmt->execute([$brand_name]);

        return (int)$pdo->lastInsertId();

    } catch (PDOException $e) {

        error_log(
            'Brand error: ' . $e->getMessage()
        );

        return null;
    }
}

function brandExists($brand_id)
{
    $brand_id = (int)$brand_id;

    if ($brand_id <= 0) {
        return false;
    }

    try {
        $pdo = getDBConnection();

        $stmt = $pdo->prepare(
            "SELECT brand_id
             FROM brands
             WHERE brand_id = ?
             AND status = 'active'
             LIMIT 1"
        );

        $stmt->execute([$brand_id]);

        return (bool)$stmt->fetch();

    } catch (PDOException $e) {

        error_log(
            'Brand exists error: ' . $e->getMessage()
        );

        return false;
    }
}

// ============================================================
// CATEGORY FUNCTIONS
// ============================================================

function getOrCreateCategory($category_name)
{
    $category_name = trim((string)$category_name);

    if ($category_name === '') {
        return null;
    }

    try {
        $pdo = getDBConnection();

        $stmt = $pdo->prepare(
            "SELECT category_id
             FROM categories
             WHERE LOWER(TRIM(category_name))
                   = LOWER(TRIM(?))
             LIMIT 1"
        );

        $stmt->execute([$category_name]);

        $category = $stmt->fetch();

        if ($category) {
            return (int)$category['category_id'];
        }

        $stmt = $pdo->prepare(
            "INSERT INTO categories
             (category_name, status)
             VALUES (?, 'active')"
        );

        $stmt->execute([$category_name]);

        return (int)$pdo->lastInsertId();

    } catch (PDOException $e) {

        error_log(
            'Category error: ' . $e->getMessage()
        );

        return null;
    }
}

function categoryExists($category_id)
{
    $category_id = (int)$category_id;

    if ($category_id <= 0) {
        return false;
    }

    try {
        $pdo = getDBConnection();

        $stmt = $pdo->prepare(
            "SELECT category_id
             FROM categories
             WHERE category_id = ?
             AND status = 'active'
             LIMIT 1"
        );

        $stmt->execute([$category_id]);

        return (bool)$stmt->fetch();

    } catch (PDOException $e) {

        error_log(
            'Category exists error: ' . $e->getMessage()
        );

        return false;
    }
}

// ============================================================
// ✅ FIX: GET OR CREATE DEFAULT CATEGORY
// ============================================================
// دا فنکشن د هغو محصولاتو لپاره کارول کیږي چې
// کاروونکي category نه وي ټاکلې.
// لومړی یو فعال category راوړي، که نه وي یو نوی "عمومي" جوړوي.

function getOrCreateDefaultCategory()
{
    try {
        $pdo = getDBConnection();

        // لومړی هڅه: یو فعال category پیدا کړه
        $stmt = $pdo->query("
            SELECT category_id
            FROM categories
            WHERE status = 'active'
            ORDER BY category_id ASC
            LIMIT 1
        ");

        $existing = $stmt->fetch();

        if ($existing && !empty($existing['category_id'])) {
            return (int)$existing['category_id'];
        }

        // دوهمه هڅه: "عمومي" category وګوره
        $stmt = $pdo->prepare("
            SELECT category_id
            FROM categories
            WHERE LOWER(TRIM(category_name)) = LOWER(TRIM(?))
            LIMIT 1
        ");

        $stmt->execute(['General']);

        $general = $stmt->fetch();

        if ($general && !empty($general['category_id'])) {
            return (int)$general['category_id'];
        }

        // دریمه هڅه: نوی "عمومي" category جوړ کړه
        $stmt = $pdo->prepare("
            INSERT INTO categories
            (category_name, status)
            VALUES (?, 'active')
        ");

        $stmt->execute(['General']);

        return (int)$pdo->lastInsertId();

    } catch (PDOException $e) {

        error_log(
            'Default category error: ' . $e->getMessage()
        );

        return null;
    }
}

// ============================================================
// CAPACITY FUNCTIONS
// ============================================================

function getOrCreateCapacity($capacity_name, $brand_id = null)
{
    $capacity_name = trim((string)$capacity_name);

    $brand_id = (
        $brand_id !== null &&
        (int)$brand_id > 0
    )
        ? (int)$brand_id
        : null;

    if ($capacity_name === '') {
        return null;
    }

    try {
        $pdo = getDBConnection();

        if ($brand_id !== null) {

            $stmt = $pdo->prepare(
                "SELECT capacity_id
                 FROM capacities
                 WHERE LOWER(TRIM(capacity_name))
                       = LOWER(TRIM(?))
                 AND brand_id = ?
                 AND status = 'active'
                 LIMIT 1"
            );

            $stmt->execute([
                $capacity_name,
                $brand_id
            ]);

        } else {

            $stmt = $pdo->prepare(
                "SELECT capacity_id
                 FROM capacities
                 WHERE LOWER(TRIM(capacity_name))
                       = LOWER(TRIM(?))
                 AND brand_id IS NULL
                 AND status = 'active'
                 LIMIT 1"
            );

            $stmt->execute([
                $capacity_name
            ]);
        }

        $capacity = $stmt->fetch();

        if ($capacity) {
            return (int)$capacity['capacity_id'];
        }

        $stmt = $pdo->prepare(
            "INSERT INTO capacities
             (
                capacity_name,
                brand_id,
                status
             )
             VALUES (?, ?, 'active')"
        );

        $stmt->execute([
            $capacity_name,
            $brand_id
        ]);

        return (int)$pdo->lastInsertId();

    } catch (PDOException $e) {

        error_log(
            'Capacity error: ' . $e->getMessage()
        );

        return null;
    }
}

function capacityBelongsToBrand($capacity_id, $brand_id)
{
    $capacity_id = (int)$capacity_id;
    $brand_id = (int)$brand_id;

    if ($capacity_id <= 0 || $brand_id <= 0) {
        return false;
    }

    try {
        $pdo = getDBConnection();

        $stmt = $pdo->prepare(
            "SELECT capacity_id
             FROM capacities
             WHERE capacity_id = ?
             AND brand_id = ?
             AND status = 'active'
             LIMIT 1"
        );

        $stmt->execute([
            $capacity_id,
            $brand_id
        ]);

        return (bool)$stmt->fetch();

    } catch (PDOException $e) {

        error_log(
            'Capacity brand validation error: '
            . $e->getMessage()
        );

        return false;
    }
}

// ============================================================
// GET ALL BRANDS
// ============================================================

function getAllBrands()
{
    try {
        $pdo = getDBConnection();

        $stmt = $pdo->query(
            "SELECT
                brand_id,
                brand_name
             FROM brands
             WHERE status = 'active'
             ORDER BY brand_name ASC"
        );

        return $stmt->fetchAll();

    } catch (PDOException $e) {

        error_log(
            'Get brands error: ' . $e->getMessage()
        );

        return [];
    }
}

// ============================================================
// GET ALL CAPACITIES
// ============================================================

function getAllCapacities()
{
    try {
        $pdo = getDBConnection();

        $stmt = $pdo->query(
            "SELECT
                c.capacity_id,
                c.capacity_name,
                c.brand_id,
                b.brand_name
             FROM capacities c
             LEFT JOIN brands b
                ON c.brand_id = b.brand_id
             WHERE c.status = 'active'
             ORDER BY
                b.brand_name ASC,
                c.capacity_name ASC"
        );

        return $stmt->fetchAll();

    } catch (PDOException $e) {

        error_log(
            'Get capacities error: ' . $e->getMessage()
        );

        return [];
    }
}

// ============================================================
// GET ALL CATEGORIES
// ============================================================

function getAllCategories()
{
    try {
        $pdo = getDBConnection();

        $stmt = $pdo->query(
            "SELECT
                category_id,
                category_name
             FROM categories
             WHERE status = 'active'
             ORDER BY category_name ASC"
        );

        return $stmt->fetchAll();

    } catch (PDOException $e) {

        error_log(
            'Get categories error: ' . $e->getMessage()
        );

        return [];
    }
}

// ============================================================
// GET ALL PRODUCTS
// ============================================================

function getAllProducts()
{
    try {
        $pdo = getDBConnection();

        $stmt = $pdo->query(
            "SELECT
                p.*,
                b.brand_name,
                c.category_name,
                cap.capacity_name
             FROM products p

             LEFT JOIN brands b
                ON p.brand_id = b.brand_id

             LEFT JOIN categories c
                ON p.category_id = c.category_id

             LEFT JOIN capacities cap
                ON p.capacity_id = cap.capacity_id

             WHERE p.status = 'active'
                OR p.status IS NULL

             ORDER BY p.product_id DESC"
        );

        return $stmt->fetchAll();

    } catch (PDOException $e) {

        error_log(
            'Get products error: ' . $e->getMessage()
        );

        return [];
    }
}

// ============================================================
// GET PRODUCT BY ID
// ============================================================

function getProductById($product_id)
{
    $product_id = (int)$product_id;

    if ($product_id <= 0) {
        return null;
    }

    try {
        $pdo = getDBConnection();

        $stmt = $pdo->prepare(
            "SELECT
                p.*,
                b.brand_name,
                c.category_name,
                cap.capacity_name

             FROM products p

             LEFT JOIN brands b
                ON p.brand_id = b.brand_id

             LEFT JOIN categories c
                ON p.category_id = c.category_id

             LEFT JOIN capacities cap
                ON p.capacity_id = cap.capacity_id

             WHERE p.product_id = ?

             LIMIT 1"
        );

        $stmt->execute([
            $product_id
        ]);

        $product = $stmt->fetch();

        return $product ?: null;

    } catch (PDOException $e) {

        error_log(
            'Get product error: ' . $e->getMessage()
        );

        return null;
    }
}

// ============================================================
// ✅ FIX: ADD PRODUCT (category_id NOT NULL problem solved)
// ============================================================

function addProduct($data)
{
    try {
        $pdo = getDBConnection();

        // ✅ FIX: که category_id خالي وي، default category وکاروئ
        $category_id = $data['category_id'] ?? null;

        if ($category_id === null || (int)$category_id <= 0) {

            $category_id = getOrCreateDefaultCategory();

            if ($category_id === null || $category_id <= 0) {

                throw new Exception(
                    ' Could not find or create a category for the product. Please create a category first.'

                );
            }
        }

        $currency = strtoupper(trim((string)($data['currency'] ?? 'AFN')));
        if (!in_array($currency, ['AFN', 'USD'], true)) {
            $currency = 'AFN';
        }

        $purchasePrice = (float)($data['purchase_price'] ?? 0);
        $sellingPrice = (float)($data['selling_price'] ?? 0);

        $rate = getCurrentUsdRate();
        if ($rate <= 0) $rate = 1;

        if ($currency === 'USD') {
            $purchasePriceAfn = round($purchasePrice * $rate, 2);
            $sellingPriceAfn = round($sellingPrice * $rate, 2);
            $purchasePriceUsd = $purchasePrice;
            $priceUsd = $sellingPrice;
        } else {
            $purchasePriceAfn = $purchasePrice;
            $sellingPriceAfn = $sellingPrice;
            $purchasePriceUsd = $rate > 0 ? round($purchasePrice / $rate, 2) : 0;
            $priceUsd = $rate > 0 ? round($sellingPrice / $rate, 2) : 0;
        }

        $sql = "
            INSERT INTO products
            (
                category_id,
                brand_id,
                capacity_id,
                product_name,
                model,
                description,
                image,
                purchase_price,
                selling_price,
                stock_quantity,
                minimum_stock,
                unit,
                warranty_months,
                is_serialized,
                status,
                currency,
                purchase_price_usd,
                price_usd
            )
            VALUES
            (
                ?, ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?
            )
        ";

        $stmt = $pdo->prepare($sql);

        return $stmt->execute([
            $category_id,        // ✅ FIX: اوس هیڅکله null نه وي
            $data['brand_id'],
            $data['capacity_id'],
            $data['product_name'],
            $data['model'],
            $data['description'],
            $data['image'],
            $purchasePriceAfn,
            $sellingPriceAfn,
            $data['stock_quantity'],
            $data['minimum_stock'],
            $data['unit'],
            $data['warranty_months'],
            $data['is_serialized'],
            $data['status'],
            $currency,
            $purchasePriceUsd,
            $priceUsd
        ]);

    } catch (PDOException $e) {

        error_log(
            'Add product error: ' . $e->getMessage()
        );

        $GLOBALS['last_db_error'] = $e->getMessage();

        return false;

    } catch (Exception $e) {

        error_log(
            'Add product exception: ' . $e->getMessage()
        );

        $GLOBALS['last_db_error'] = $e->getMessage();

        return false;
    }
}

// ============================================================
// ✅ FIX: UPDATE PRODUCT (category_id NOT NULL problem solved)
// ============================================================

function updateProduct($product_id, $data)
{
    $product_id = (int)$product_id;

    if ($product_id <= 0) {
        return false;
    }

    try {
        $pdo = getDBConnection();

        // ✅ FIX: که category_id خالي وي، default category وکاروئ
        $category_id = $data['category_id'] ?? null;

        if ($category_id === null || (int)$category_id <= 0) {

            $category_id = getOrCreateDefaultCategory();

            if ($category_id === null || $category_id <= 0) {

                throw new Exception(
                    'Could not find or create a category for the product.'
                );
            }
        }

        $currency = strtoupper(trim((string)($data['currency'] ?? 'AFN')));
        if (!in_array($currency, ['AFN', 'USD'], true)) {
            $currency = 'AFN';
        }

        $purchasePrice = (float)($data['purchase_price'] ?? 0);
        $sellingPrice = (float)($data['selling_price'] ?? 0);

        $rate = getCurrentUsdRate();
        if ($rate <= 0) $rate = 1;

        if ($currency === 'USD') {
            $purchasePriceAfn = round($purchasePrice * $rate, 2);
            $sellingPriceAfn = round($sellingPrice * $rate, 2);
            $purchasePriceUsd = $purchasePrice;
            $priceUsd = $sellingPrice;
        } else {
            $purchasePriceAfn = $purchasePrice;
            $sellingPriceAfn = $sellingPrice;
            $purchasePriceUsd = $rate > 0 ? round($purchasePrice / $rate, 2) : 0;
            $priceUsd = $rate > 0 ? round($sellingPrice / $rate, 2) : 0;
        }

        $sql = "
            UPDATE products SET

                category_id = ?,
                brand_id = ?,
                capacity_id = ?,
                product_name = ?,
                model = ?,
                description = ?,
                image = ?,
                purchase_price = ?,
                selling_price = ?,
                stock_quantity = ?,
                minimum_stock = ?,
                unit = ?,
                warranty_months = ?,
                is_serialized = ?,
                status = ?,
                currency = ?,
                purchase_price_usd = ?,
                price_usd = ?

            WHERE product_id = ?
        ";

        $stmt = $pdo->prepare($sql);

        return $stmt->execute([
            $category_id,        // ✅ FIX: اوس هیڅکله null نه وي
            $data['brand_id'],
            $data['capacity_id'],
            $data['product_name'],
            $data['model'],
            $data['description'],
            $data['image'],
            $purchasePriceAfn,
            $sellingPriceAfn,
            $data['stock_quantity'],
            $data['minimum_stock'],
            $data['unit'],
            $data['warranty_months'],
            $data['is_serialized'],
            $data['status'],
            $currency,
            $purchasePriceUsd,
            $priceUsd,
            $product_id
        ]);

    } catch (PDOException $e) {

        error_log(
            'Update product error: ' . $e->getMessage()
        );

        return false;

    } catch (Exception $e) {

        error_log(
            'Update product exception: ' . $e->getMessage()
        );

        return false;
    }
}

// ============================================================
// UPDATE SINGLE STOCK
// ============================================================

function updateSingleStock($product_id, $new_stock)
{
    $product_id = (int)$product_id;
    $new_stock = max(0, (float)$new_stock);

    if ($product_id <= 0) {
        return false;
    }

    try {
        $pdo = getDBConnection();

        $stmt = $pdo->prepare(
            "UPDATE products
             SET stock_quantity = ?
             WHERE product_id = ?"
        );

        return $stmt->execute([
            $new_stock,
            $product_id
        ]);

    } catch (PDOException $e) {

        error_log(
            'Update single stock error: ' . $e->getMessage()
        );

        return false;
    }
}

// ============================================================
// UPDATE ALL STOCKS
// ============================================================

function updateAllStocks($stocks)
{
    if (!is_array($stocks) || empty($stocks)) {
        return 0;
    }

    try {
        $pdo = getDBConnection();

        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            "UPDATE products
             SET stock_quantity = ?
             WHERE product_id = ?"
        );

        $updated = 0;

        foreach ($stocks as $pid => $qty) {

            $pid = (int)$pid;
            $qty = max(0, (float)$qty);

            if ($pid > 0) {

                $stmt->execute([
                    $qty,
                    $pid
                ]);

                $updated++;
            }
        }

        $pdo->commit();

        return $updated;

    } catch (PDOException $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            'Update all stocks error: ' . $e->getMessage()
        );

        return 0;
    }
}

// ============================================================
// DELETE PRODUCT
// ============================================================

function deleteProduct($product_id)
{
    $product_id = (int)$product_id;

    if ($product_id <= 0) {
        return [
            'success' => false,
            'message' => 'د محصول ID ناسم دی.'
        ];
    }

    $pdo = getDBConnection();

    $stmt = $pdo->prepare(
        "SELECT
            product_id,
            image
         FROM products
         WHERE product_id = ?
         LIMIT 1"
    );

    $stmt->execute([
        $product_id
    ]);

    $product = $stmt->fetch();

    if (!$product) {
        return [
            'success' => false,
            'message' => 'محصول ونه موندل شو.'
        ];
    }

    try {

        $stmt = $pdo->prepare(
            "DELETE FROM products
             WHERE product_id = ?"
        );

        $stmt->execute([
            $product_id
        ]);

        if ($stmt->rowCount() > 0) {

            if (!empty($product['image'])) {
                deleteImageFile(
                    $product['image']
                );
            }

            return [
                'success' => true,
                'message' => 'محصول په بشپړ ډول حذف شو.'
            ];
        }

        return [
            'success' => false,
            'message' => 'د محصول حذف کول ترسره نشول.'
        ];

    } catch (PDOException $e) {

        error_log(
            'Delete product error: ' . $e->getMessage()
        );

        try {

            $stmt = $pdo->prepare(
                "UPDATE products
                 SET status = 'inactive'
                 WHERE product_id = ?"
            );

            $stmt->execute([
                $product_id
            ]);

            if ($stmt->rowCount() > 0) {

                return [
                    'success' => true,
                    'message' =>
                        'محصول د پخوانیو معاملاتو د ساتلو لپاره غیرفعال شو.'
                ];
            }

            return [
                'success' => false,
                'message' =>
                    'محصول غیرفعال نه شو.'
            ];

        } catch (PDOException $archiveError) {

            error_log(
                'Archive product error: '
                . $archiveError->getMessage()
            );

            return [
                'success' => false,
                'message' =>
                    'د محصول حذف/غیرفعال کولو پر مهال ستونزه رامنځته شوه.'
            ];
        }
    }
}

// ============================================================
// COUNT PRODUCTS
// ============================================================

function countProducts()
{
    try {

        $pdo = getDBConnection();

        $stmt = $pdo->query(
            "SELECT COUNT(*) AS total
             FROM products
             WHERE status = 'active'
                OR status IS NULL"
        );

        $result = $stmt->fetch();

        return (int)(
            $result['total'] ?? 0
        );

    } catch (PDOException $e) {

        error_log(
            'Count products error: ' . $e->getMessage()
        );

        return 0;
    }
}

// ============================================================
// TOTAL STOCK
// ============================================================

function getTotalStock()
{
    try {

        $pdo = getDBConnection();

        $stmt = $pdo->query(
            "SELECT SUM(stock_quantity) AS total
             FROM products
             WHERE status = 'active'
                OR status IS NULL"
        );

        $result = $stmt->fetch();

        return (float)(
            $result['total'] ?? 0
        );

    } catch (PDOException $e) {

        error_log(
            'Total stock error: ' . $e->getMessage()
        );

        return 0;
    }
}

// ============================================================
// LOW STOCK
// ============================================================

function getLowStockProducts()
{
    try {

        $pdo = getDBConnection();

        $stmt = $pdo->query(
            "SELECT *
             FROM products
             WHERE
                (
                    status = 'active'
                    OR status IS NULL
                )
                AND stock_quantity <= minimum_stock
             ORDER BY stock_quantity ASC"
        );

        return $stmt->fetchAll();

    } catch (PDOException $e) {

        error_log(
            'Low stock error: ' . $e->getMessage()
        );

        return [];
    }
}

// ============================================================
// IMAGE UPLOAD
// ============================================================

function uploadImage($file, &$error = null)
{
    $error = null;

    if (!isset($file) || !is_array($file)) {
        $error = 'د تصویر معلومات ناسم دي.';
        return null;
    }

    if (!isset($file['error'])) {
        $error = 'د تصویر upload معلومات موجود نه دي.';
        return null;
    }

    if ($file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {

        switch ($file['error']) {

            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                $error = 'د تصویر اندازه له ټاکلي حد څخه زیاته ده.';
                break;

            case UPLOAD_ERR_PARTIAL:
                $error = 'تصویر په بشپړ ډول upload نه شو.';
                break;

            default:
                $error = 'د تصویر upload ناکام شو.';
                break;
        }

        return null;
    }

    if (
        !isset($file['tmp_name']) ||
        !is_uploaded_file($file['tmp_name'])
    ) {
        $error = 'د تصویر فایل معتبر نه دی.';
        return null;
    }

    $max_size = 5 * 1024 * 1024;

    if (
        !isset($file['size']) ||
        $file['size'] <= 0 ||
        $file['size'] > $max_size
    ) {
        $error =
            'د تصویر اندازه باید له 5MB څخه زیاته نه وي.';
        return null;
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);

    if (!$finfo) {
        $error = 'د تصویر ډول معلوم نه شو.';
        return null;
    }

    $mime = finfo_file(
        $finfo,
        $file['tmp_name']
    );

    finfo_close($finfo);

    $allowed_mimes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif'
    ];

    if (!isset($allowed_mimes[$mime])) {
        $error =
            'یوازې JPG, PNG, WEBP او GIF تصاویر منل کېږي.';
        return null;
    }

    $extension = $allowed_mimes[$mime];

    $target_dir =
        __DIR__ .
        DIRECTORY_SEPARATOR .
        'uploads';

    if (!is_dir($target_dir)) {

        if (!mkdir($target_dir, 0755, true)) {
            $error =
                'د uploads فولډر جوړول ممکن نه شول.';
            return null;
        }
    }

    try {

        $random_name =
            bin2hex(
                random_bytes(16)
            );

    } catch (Exception $e) {

        $random_name =
            uniqid(
                'product_',
                true
            );
    }

    $file_name =
        'product_' .
        $random_name .
        '.' .
        $extension;

    $target_file =
        $target_dir .
        DIRECTORY_SEPARATOR .
        $file_name;

    if (
        move_uploaded_file(
            $file['tmp_name'],
            $target_file
        )
    ) {

        return 'uploads/' . $file_name;
    }

    $error =
        'د تصویر انتقال upload فولډر ته ناکام شو.';

    return null;
}

// ============================================================
// DELETE IMAGE FILE
// ============================================================

function deleteImageFile($image_path)
{
    if (empty($image_path)) {
        return;
    }

    $uploads_dir = realpath(
        __DIR__ .
        DIRECTORY_SEPARATOR .
        'uploads'
    );

    if ($uploads_dir === false) {
        return;
    }

    $relative_path = str_replace(
        ['/', '\\'],
        DIRECTORY_SEPARATOR,
        (string)$image_path
    );

    $full_path =
        __DIR__ .
        DIRECTORY_SEPARATOR .
        $relative_path;

    $real_file = realpath($full_path);

    if (
        $real_file !== false &&
        (
            $real_file === $uploads_dir ||
            strpos(
                $real_file,
                $uploads_dir . DIRECTORY_SEPARATOR
            ) === 0
        ) &&
        is_file($real_file)
    ) {

        @unlink($real_file);
    }
}

// ============================================================
// VALIDATE RELATIONSHIPS
// ============================================================

function validateProductRelations(
    $category_id,
    $brand_id,
    $capacity_id
) {
    if (
        $category_id !== null &&
        $category_id > 0 &&
        !categoryExists($category_id)
    ) {
        return [
            'success' => false,
            'message' => 'ټاکل شوې کټګوري معتبره نه ده.'
        ];
    }

    if (
        $brand_id !== null &&
        $brand_id > 0 &&
        !brandExists($brand_id)
    ) {
        return [
            'success' => false,
            'message' => 'ټاکل شوی برانډ معتبر نه دی.'
        ];
    }

    if (
        $capacity_id !== null &&
        $capacity_id > 0
    ) {

        if (
            $brand_id === null ||
            $brand_id <= 0
        ) {
            return [
                'success' => false,
                'message' =>
                    'Capacity یوازې د Brand سره ثبتېدلی شي.'
            ];
        }

        if (
            !capacityBelongsToBrand(
                $capacity_id,
                $brand_id
            )
        ) {
            return [
                'success' => false,
                'message' =>
                    'ټاکل شوی Capacity د ټاکل شوي Brand سره تړاو نه لري.'
            ];
        }
    }

    return [
        'success' => true,
        'message' => ''
    ];
}

// ============================================================
// POST / GET VARIABLES
// ============================================================

$success_msg = '';
$error_msg = '';

$edit_product = null;
$view_product = null;

// ============================================================
// GET VIEW
// ============================================================

if (isset($_GET['view'])) {

    $view_id = (int)$_GET['view'];

    if ($view_id > 0) {
        $view_product =
            getProductById($view_id);
    }

    if (!$view_product) {
        $error_msg =
            'د غوښتل شوي محصول معلومات پیدا نه شول.';
    }
}

// ============================================================
// GET EDIT
// ============================================================

if (isset($_GET['edit'])) {

    $edit_id = (int)$_GET['edit'];

    if ($edit_id > 0) {
        $edit_product =
            getProductById($edit_id);
    }

    if (!$edit_product) {
        $error_msg =
            'د سمون لپاره محصول پیدا نه شو.';
    }
}

// ============================================================
// FLASH MESSAGE
// ============================================================

if (isset($_GET['msg'])) {

    $msg = (string)$_GET['msg'];

    if ($msg === 'added') {

        $success_msg =
            'محصول په بریالیتوب سره اضافه شو!';

    } elseif ($msg === 'updated') {

        $success_msg =
            'محصول په بریالیتوب سره تازه شو!';

    } elseif ($msg === 'deleted') {

        $success_msg =
            'محصول په بریالیتوب سره حذف شو!';

    } elseif ($msg === 'stock_updated') {

        $success_msg =
            'موجودیت په بریالیتوب سره تازه شو!';

    } elseif ($msg === 'stocks_updated') {

        $success_msg =
            'ټول موجودیتونه په بریالیتوب سره تازه شول!';

    } elseif ($msg === 'error') {

        $error_msg =
            isset($_GET['err_detail'])
                ? (string)$_GET['err_detail']
                : 'عملیات ناکام شول!';
    }
}

// ============================================================
// POST REQUEST
// ============================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        !isset($_POST['csrf_token']) ||
        !verifyCsrfToken($_POST['csrf_token'])
    ) {

        $error_msg =
            'د امنیتي تایید ستونزه ده. مهرباني وکړئ پاڼه بیا خلاصه کړئ.';

    } else {

        // ====================================================
        // DELETE
        // ====================================================

        if (isset($_POST['delete_product'])) {

            $product_id =
                (int)(
                    $_POST['product_id'] ?? 0
                );

            if ($product_id <= 0) {

                $error_msg =
                    'د محصول ID ناسم دی.';

            } else {

                $result =
                    deleteProduct($product_id);

                if ($result['success']) {

                    redirectToSelf([
                        'msg' => 'deleted'
                    ]);

                } else {

                    redirectToSelf([
                        'msg' => 'error',
                        'err_detail' =>
                            $result['message']
                    ]);
                }
            }
        }

        // ====================================================
        // UPDATE SINGLE STOCK
        // ====================================================

        if (isset($_POST['update_single_stock'])) {

            $product_id =
                (int)$_POST['update_single_stock'];

            if ($product_id > 0) {

                $new_stock = max(
                    0,
                    (float)(
                        $_POST['new_stock'][$product_id]
                        ?? 0
                    )
                );

                if (
                    updateSingleStock(
                        $product_id,
                        $new_stock
                    )
                ) {

                    redirectToSelf([
                        'msg' => 'stock_updated'
                    ]);

                } else {

                    redirectToSelf([
                        'msg' => 'error',
                        'err_detail' =>
                            'د موجودیت تازه کول ناکام شول.'
                    ]);
                }
            }
        }

        // ====================================================
        // UPDATE ALL STOCKS
        // ====================================================

        if (isset($_POST['update_all_stock'])) {

            $new_stocks =
                $_POST['new_stock'] ?? [];

            $updated =
                updateAllStocks($new_stocks);

            if ($updated > 0) {

                redirectToSelf([
                    'msg' => 'stocks_updated'
                ]);

            } else {

                redirectToSelf([
                    'msg' => 'error',
                    'err_detail' =>
                        'هیڅ موجودیت تازه نه شو.'
                ]);
            }
        }

        // ====================================================
        // ADD PRODUCT
        // ====================================================

        if (isset($_POST['add_product'])) {

            $product_name =
                trim(
                    $_POST['product_name'] ?? ''
                );

            if ($product_name === '') {

                $error_msg =
                    'د محصول نوم ضروري دی.';

            } else {

                $stock_quantity = max(
                    0,
                    (float)(
                        $_POST['stock_quantity'] ?? 0
                    )
                );

                $minimum_stock = max(
                    0,
                    (int)(
                        $_POST['minimum_stock'] ?? 0
                    )
                );

                $purchase_price = max(
                    0,
                    (float)(
                        $_POST['purchase_price'] ?? 0
                    )
                );

                $selling_price = max(
                    0,
                    (float)(
                        $_POST['selling_price'] ?? 0
                    )
                );

                $warranty_months = max(
                    0,
                    (int)(
                        $_POST['warranty_months'] ?? 0
                    )
                );

                $currency = strtoupper(trim((string)($_POST['currency'] ?? 'AFN')));
                if (!in_array($currency, ['AFN', 'USD'], true)) {
                    $currency = 'AFN';
                }

                $brand_id = null;

                if (
                    isset($_POST['brand_id']) &&
                    (int)$_POST['brand_id'] > 0
                ) {

                    $brand_id =
                        (int)$_POST['brand_id'];

                    if (!brandExists($brand_id)) {
                        $error_msg =
                            'ټاکل شوی برانډ معتبر نه دی.';
                    }

                } else {

                    $brand_name =
                        trim(
                            $_POST['brand_name'] ?? ''
                        );

                    if ($brand_name !== '') {

                        $brand_id =
                            getOrCreateBrand(
                                $brand_name
                            );

                        if ($brand_id === null) {
                            $error_msg =
                                'د برانډ ثبتول ناکام شول.';
                        }
                    }
                }

                // ✅ FIX: category_id باید خالي نه وي
                // دلته یې default category ورکوو
                $category_id = getOrCreateDefaultCategory();

                if ($category_id === null || $category_id <= 0) {

                    $error_msg =
                        'د محصول لپاره کټګوري پیدا یا جوړول ممکن نه شول.';
                }

                $capacity_id = null;

                if ($error_msg === '') {

                    $capacity_name =
                        trim(
                            $_POST['capacity_name'] ?? ''
                        );

                    if ($capacity_name !== '') {

                        $capacity_id =
                            getOrCreateCapacity(
                                $capacity_name,
                                $brand_id
                            );

                        if (
                            $capacity_id === null
                        ) {
                            $error_msg =
                                'Capacity د Brand سره ثبتول ناکام شول.';
                        }
                    }
                }

                if ($error_msg === '') {

                    $relation_check =
                        validateProductRelations(
                            $category_id,
                            $brand_id,
                            $capacity_id
                        );

                    if (
                        !$relation_check['success']
                    ) {
                        $error_msg =
                            $relation_check['message'];
                    }
                }

                $image_path = null;

                if ($error_msg === '') {

                    if (
                        isset($_FILES['image']) &&
                        $_FILES['image']['error']
                            !== UPLOAD_ERR_NO_FILE
                    ) {

                        $upload_error = null;

                        $image_path =
                            uploadImage(
                                $_FILES['image'],
                                $upload_error
                            );

                        if (
                            $image_path === null
                        ) {
                            $error_msg =
                                $upload_error
                                ?: 'د تصویر upload ناکام شو.';
                        }
                    }
                }

                if ($error_msg === '') {

                    $status =
                        (
                            $_POST['status']
                            ?? 'active'
                        ) === 'inactive'
                            ? 'inactive'
                            : 'active';

                    $data = [

                        'category_id' =>
                            $category_id,

                        'brand_id' =>
                            $brand_id,

                        'capacity_id' =>
                            $capacity_id,

                        'product_name' =>
                            $product_name,

                        'model' =>
                            trim(
                                $_POST['model'] ?? ''
                            ),

                        'description' =>
                            trim(
                                $_POST['description'] ?? ''
                            ),

                        'image' =>
                            $image_path,

                        'purchase_price' =>
                            $purchase_price,

                        'selling_price' =>
                            $selling_price,

                        'stock_quantity' =>
                            $stock_quantity,

                        'minimum_stock' =>
                            $minimum_stock,

                        'unit' =>
                            '',

                        'warranty_months' =>
                            $warranty_months,

                        'is_serialized' =>
                            isset(
                                $_POST['is_serialized']
                            )
                                ? 1
                                : 0,

                        'status' =>
                            $status,

                        'currency' =>
                            $currency
                    ];

                    if (addProduct($data)) {

                        redirectToSelf([
                            'msg' => 'added'
                        ]);

                    } else {

                        if (
                            $image_path !== null
                        ) {
                            deleteImageFile(
                                $image_path
                            );
                        }

                        $real_error =
                            $GLOBALS['last_db_error']
                            ?? 'نامعلومه ستونزه';

                        $error_msg =
                            'د محصول اضافه کول ناکام شول: '
                            . $real_error;
                    }
                }
            }
        }

        // ====================================================
        // UPDATE PRODUCT
        // ====================================================

        if (isset($_POST['update_product'])) {

            $product_id =
                (int)(
                    $_POST['product_id'] ?? 0
                );

            if ($product_id <= 0) {

                $error_msg =
                    'د محصول ID ناسم دی.';

            } else {

                $existing =
                    getProductById(
                        $product_id
                    );

                if (!$existing) {

                    $error_msg =
                        'د سمون لپاره محصول پیدا نه شو.';

                } else {

                    $product_name =
                        trim(
                            $_POST['product_name'] ?? ''
                        );

                    if ($product_name === '') {

                        $error_msg =
                            'د محصول نوم ضروري دی.';

                    } else {

                        $stock_quantity = max(
                            0,
                            (float)(
                                $_POST['stock_quantity']
                                ?? 0
                            )
                        );

                        $minimum_stock = max(
                            0,
                            (int)(
                                $_POST['minimum_stock']
                                ?? 0
                            )
                        );

                        $purchase_price = max(
                            0,
                            (float)(
                                $_POST['purchase_price']
                                ?? 0
                            )
                        );

                        $selling_price = max(
                            0,
                            (float)(
                                $_POST['selling_price']
                                ?? 0
                            )
                        );

                        $warranty_months = max(
                            0,
                            (int)(
                                $_POST['warranty_months']
                                ?? 0
                            )
                        );

                        $currency = strtoupper(trim((string)($_POST['currency'] ?? 'AFN')));
                        if (!in_array($currency, ['AFN', 'USD'], true)) {
                            $currency = 'AFN';
                        }

                        $brand_id = null;

                        if (
                            isset($_POST['brand_id']) &&
                            (int)$_POST['brand_id'] > 0
                        ) {

                            $brand_id =
                                (int)$_POST['brand_id'];

                            if (
                                !brandExists(
                                    $brand_id
                                )
                            ) {
                                $error_msg =
                                    'ټاکل شوی برانډ معتبر نه دی.';
                            }

                        } else {

                            $brand_name =
                                trim(
                                    $_POST['brand_name']
                                    ?? ''
                                );

                            if (
                                $brand_name !== ''
                            ) {

                                $brand_id =
                                    getOrCreateBrand(
                                        $brand_name
                                    );

                                if (
                                    $brand_id === null
                                ) {
                                    $error_msg =
                                        'د برانډ ثبتول ناکام شول.';
                                }
                            }
                        }

                        // ✅ FIX: که category_id خالي وي، default وکاروئ
                        $category_id =
                            $existing['category_id']
                            ?? null;

                        if ($category_id === null || (int)$category_id <= 0) {

                            $category_id = getOrCreateDefaultCategory();

                            if ($category_id === null || $category_id <= 0) {

                                $error_msg =
                                    'د محصول لپاره کټګوري پیدا یا جوړول ممکن نه شول.';
                            }
                        }

                        $capacity_id = null;

                        if ($error_msg === '') {

                            $capacity_name =
                                trim(
                                    $_POST['capacity_name']
                                    ?? ''
                                );

                            if (
                                $capacity_name !== ''
                            ) {

                                $capacity_id =
                                    getOrCreateCapacity(
                                        $capacity_name,
                                        $brand_id
                                    );

                                if (
                                    $capacity_id === null
                                ) {
                                    $error_msg =
                                        'Capacity د Brand سره ثبتول ناکام شول.';
                                }
                            }
                        }

                        if ($error_msg === '') {

                            $relation_check =
                                validateProductRelations(
                                    $category_id,
                                    $brand_id,
                                    $capacity_id
                                );

                            if (
                                !$relation_check['success']
                            ) {
                                $error_msg =
                                    $relation_check['message'];
                            }
                        }

                        $image_path =
                            $existing['image']
                            ?? null;

                        $new_image_uploaded = false;

                        if ($error_msg === '') {

                            if (
                                isset($_FILES['image']) &&
                                $_FILES['image']['error']
                                    !== UPLOAD_ERR_NO_FILE
                            ) {

                                $upload_error = null;

                                $new_image =
                                    uploadImage(
                                        $_FILES['image'],
                                        $upload_error
                                    );

                                if (
                                    $new_image !== null
                                ) {

                                    $image_path =
                                        $new_image;

                                    $new_image_uploaded =
                                        true;

                                } else {

                                    $error_msg =
                                        $upload_error
                                        ?: 'د نوي تصویر upload ناکام شو.';
                                }
                            }
                        }

                        if ($error_msg === '') {

                            $status =
                                (
                                    $_POST['status']
                                    ?? 'active'
                                ) === 'inactive'
                                    ? 'inactive'
                                    : 'active';

                            $data = [

                                'category_id' =>
                                    $category_id,

                                'brand_id' =>
                                    $brand_id,

                                'capacity_id' =>
                                    $capacity_id,

                                'product_name' =>
                                    $product_name,

                                'model' =>
                                    trim(
                                        $_POST['model']
                                        ?? ''
                                    ),

                                'description' =>
                                    trim(
                                        $_POST['description']
                                        ?? ''
                                    ),

                                'image' =>
                                    $image_path,

                                'purchase_price' =>
                                    $purchase_price,

                                'selling_price' =>
                                    $selling_price,

                                'stock_quantity' =>
                                    $stock_quantity,

                                'minimum_stock' =>
                                    $minimum_stock,

                                'unit' =>
                                    $existing['unit']
                                    ?? '',

                                'warranty_months' =>
                                    $warranty_months,

                                'is_serialized' =>
                                    isset(
                                        $_POST['is_serialized']
                                    )
                                        ? 1
                                        : 0,

                                'status' =>
                                    $status,

                                'currency' =>
                                    $currency
                            ];

                            if (
                                updateProduct(
                                    $product_id,
                                    $data
                                )
                            ) {

                                if (
                                    $new_image_uploaded &&
                                    !empty(
                                        $existing['image']
                                    ) &&
                                    $existing['image']
                                        !== $image_path
                                ) {

                                    deleteImageFile(
                                        $existing['image']
                                    );
                                }

                                redirectToSelf([
                                    'msg' => 'updated'
                                ]);

                            } else {

                                if (
                                    $new_image_uploaded &&
                                    !empty($image_path)
                                ) {

                                    deleteImageFile(
                                        $image_path
                                    );
                                }

                                $error_msg =
                                    'تازه کول ناکام شول. د Database معلومات وګورئ.';
                            }
                        }
                    }
                }
            }
        }
    }
}

// ============================================================
// LOAD DATA
// ============================================================

$total_products =
    countProducts();

$total_stock =
    getTotalStock();

$low_stock =
    getLowStockProducts();

$products =
    getAllProducts();

$brands =
    getAllBrands();

$capacities =
    getAllCapacities();

$categories =
    getAllCategories();

// ============================================================
// CAPACITY GROUPING BY BRAND
// ============================================================

$capacitiesByBrand = [];

foreach ($capacities as $cap) {

    $brand_id =
        !empty($cap['brand_id'])
            ? (string)$cap['brand_id']
            : '0';

    if (
        !isset(
            $capacitiesByBrand[$brand_id]
        )
    ) {
        $capacitiesByBrand[$brand_id] = [];
    }

    $capacitiesByBrand[$brand_id][] = [

        'id' =>
            (int)$cap['capacity_id'],

        'name' =>
            $cap['capacity_name']
    ];
}

?>
<!DOCTYPE html>
<html lang="ps" dir="rtl">

<head>

<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1.0"
>

<title> Product Management</title>


<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css"
>

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family:
        'Segoe UI',
        Tahoma,
        Geneva,
        Verdana,
        sans-serif;
}

body {
    background: #f0f2f5;
    padding: 20px;
    text-align: right;
}

.container {
    max-width: 1400px;
    margin: 0 auto;
}

.header {
    background:
        linear-gradient(
            135deg,
            #2c3e50,
            #34495e
        );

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

/* ✅ د نرخ banner */
.rate-banner {
    background: linear-gradient(135deg, #0f766e, #14b8a6);
    color: white;
    padding: 15px 20px;
    border-radius: 12px;
    margin-bottom: 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
}

.rate-banner .rate-value {
    font-size: 20px;
    font-weight: bold;
    background: rgba(255,255,255,0.2);
    padding: 6px 15px;
    border-radius: 20px;
}

.rate-banner a {
    color: white;
    text-decoration: underline;
}

.nav-links {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    align-items: center;
}

.nav-links a {
    color: white;
    background: #34495e;
    padding: 8px 16px;
    border-radius: 6px;
    text-decoration: none;
    transition: 0.3s;

    display: inline-flex;
    align-items: center;
    gap: 5px;
}

.nav-links a:hover {
    background: #4a5f73;
}

.nav-links .btn-dashboard {
    background: #e67e22;
}

.nav-links .btn-dashboard:hover {
    background: #d35400;
}

.nav-links .btn-exchange {
    background: #0f766e;
}

.nav-links .btn-exchange:hover {
    background: #115e59;
}

.stats {
    display: grid;
    grid-template-columns:
        repeat(
            auto-fit,
            minmax(150px, 1fr)
        );

    gap: 15px;
    margin-bottom: 30px;
}

.stat-card {
    background: white;
    padding: 15px;
    border-radius: 12px;

    box-shadow:
        0 2px 10px
        rgba(0, 0, 0, 0.05);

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
    word-break: break-word;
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

.btn-info {
    background: #1abc9c;
    color: white;
}

.btn-info:hover {
    background: #16a085;
}

.btn-warning {
    background: #f39c12;
    color: white;
}

.btn-warning:hover {
    background: #d68910;
}

.btn-sm {
    padding: 6px 12px;
    font-size: 12px;
}

.card {
    background: white;
    border-radius: 12px;

    box-shadow:
        0 2px 15px
        rgba(0, 0, 0, 0.08);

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
    font-size: 13px;
    min-width: 950px;
}

table th {
    background: #f8f9fa;
    text-align: right;
    padding: 10px 8px;
    border-bottom: 2px solid #dee2e6;
    white-space: nowrap;
}

table td {
    padding: 8px;
    border-bottom: 1px solid #ecf0f1;
    vertical-align: middle;
}

table tr:hover {
    background: #f8f9fa;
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

.badge-purple {
    background: #e2d5f1;
    color: #4a235a;
}

.badge-info {
    background: #d1ecf1;
    color: #0c5460;
}

.badge-usd {
    background: #eeeaff;
    color: #503db2;
}

.form-row {
    display: grid;

    grid-template-columns:
        repeat(
            auto-fit,
            minmax(200px, 1fr)
        );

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
    background: white;
}

.form-group input:focus,
.form-group select:focus,
.form-group textarea:focus {
    outline: none;
    border-color: #3498db;

    box-shadow:
        0 0 0 3px
        rgba(52, 152, 219, 0.2);
}

.form-group input[type="checkbox"] {
    width: auto;
    align-self: flex-start;
}

.capacity-help {
    color: #888;
    font-size: 12px;
    margin-top: 5px;
}

/* ✅ د AFN معادل box */
.afn-equivalent-box {
    background: #fef3c7;
    border-right: 4px solid #f59e0b;
    padding: 8px 12px;
    border-radius: 8px;
    margin-top: 6px;
    display: none;
    font-size: 12px;
}

.afn-equivalent-box.show {
    display: block;
}

.afn-equivalent-box strong {
    color: #92400e;
}

.tabs {
    display: flex;
    gap: 10px;
    margin-bottom: 25px;
    flex-wrap: wrap;
}

.tab-btn {
    padding: 10px 25px;
    border: none;
    background: #ecf0f1;
    border-radius: 30px;
    cursor: pointer;
    font-weight: 500;
    transition: 0.3s;
}

.tab-btn.active {
    background: #3498db;
    color: white;
}

.tab-btn:hover {
    background: #bdc3c7;
}

.tab-content {
    display: none;
}

.tab-content.active {
    display: block;
}

.product-image {
    width: 55px;
    height: 55px;
    object-fit: cover;
    border-radius: 6px;
    border: 1px solid #eee;
}

.detail-grid {
    display: grid;

    grid-template-columns:
        repeat(
            auto-fit,
            minmax(250px, 1fr)
        );

    gap: 12px;
}

.detail-item {
    background: #f8f9fa;
    padding: 12px;
    border-radius: 7px;
}

.detail-item strong {
    color: #34495e;
}

.current-image {
    margin-top: 8px;
    display: flex;
    align-items: center;
    gap: 8px;
}

.current-image img {
    width: 45px;
    height: 45px;
    object-fit: cover;
    border-radius: 5px;
}

.required {
    color: red;
}

.empty-message {
    text-align: center;
    color: #999;
    padding: 30px;
}

.stock-input {
    width: 90px;
    padding: 6px;
    border: 2px solid #ddd;
    border-radius: 6px;
    text-align: center;
    font-size: 14px;
}

.stock-input:focus {
    outline: none;
    border-color: #3498db;
    box-shadow:
        0 0 0 3px
        rgba(52, 152, 219, 0.2);
}

.stock-actions {
    margin-top: 20px;
    text-align: left;
}

.footer {
    text-align: center;
    padding: 20px;
    color: #999;
    font-size: 13px;
}

/* ✅ د قیمت ښودل */
.price-afn {
    color: #0f766e;
    font-weight: bold;
}

.price-usd {
    color: #503db2;
    font-size: 11px;
    margin-top: 2px;
}

@media (max-width: 768px) {

    body {
        padding: 10px;
    }

    .header {
        flex-direction: column;
        text-align: center;
    }

    .stats {
        grid-template-columns: 1fr 1fr;
    }

    .card {
        padding: 15px;
    }

    .form-row {
        grid-template-columns: 1fr;
    }

    .rate-banner {
        flex-direction: column;
        text-align: center;
    }
}

@media (max-width: 480px) {

    .stats {
        grid-template-columns: 1fr;
    }

    .header h1 {
        font-size: 22px;
    }

    .tabs {
        flex-direction: column;
    }

    .tab-btn {
        width: 100%;
    }
}

</style>

</head>

<body>

<div class="container">

<!-- =====================================================
     HEADER
====================================================== -->

<div class="header">

    <div>

        <h1>
            <i class="fas fa-boxes"></i>
        Product Management  
        </h1>

        <span class="subtitle">
            Electrical Shop Management
        </span>

    </div>

    <div class="nav-links">

        <a
            href="admin_dashboard.php"
            class="btn-dashboard"
        >
            <i class="fas fa-arrow-right"></i>
            Dashboard
        </a>

        <a
            href="exchange_rates_management.php"
            class="btn-exchange"
        >
            <i class="fas fa-dollar-sign"></i>
            Exchange Rate:
        </a>

        <a href="customer_management.php">
            <i class="fas fa-users"></i>
            
                Customers and Sales
        </a>

        <span class="subtitle">
            نن:
            <?php echo e(date('Y-m-d H:i')); ?>
        </span>

    </div>

</div>

<!-- =====================================================
     ✅ USD RATE BANNER
====================================================== -->

<?php if ($current_usd_rate > 0): ?>

    <div class="rate-banner">

        <div>
            <i class="fas fa-dollar-sign"></i>
            <strong>  Current USD Rate </strong>

        </div>

        <div class="rate-value">
            1 USD = <?php echo number_format($current_usd_rate, 2); ?> AFN
        </div>

        <a href="exchange_rates_management.php">
            <i class="fas fa-edit"></i> 
                    Exchange Rate
        </a>

    </div>

<?php else: ?>

    <div class="alert alert-error">

        <i class="fas fa-exclamation-triangle"></i>

        
                    USD exchange rate is not set. Please set it first.

        <a
            href="exchange_rates_management.php"
            style="color:#721c24;font-weight:bold;"
        >
            
                    Exchange Rate
        </a>

        Please add the rate in the section.

    </div>

<?php endif; ?>

<!-- =====================================================
     STATISTICS
====================================================== -->

<div class="stats">

    <div class="stat-card">

        <div class="number">
            <?php echo e($total_products); ?>
        </div>

        <div class="label">
            <i class="fas fa-box"></i>
            All Products
        </div>

    </div>

    <div class="stat-card">

        <div class="number">
            <?php
            echo e(
                number_format(
                    $total_stock
                )
            );
            ?>
        </div>

        <div class="label">
            <i class="fas fa-cubes"></i>
            Total Stock
        </div>

    </div>

    <div class="stat-card">

        <div class="number">
            <?php echo e(count($low_stock)); ?>
        </div>

        <div class="label">
            <i class="fas fa-exclamation-triangle"></i>
            Low Stock
        </div>

    </div>

</div>

<!-- =====================================================
     ALERTS
====================================================== -->

<?php if ($success_msg): ?>

<div class="alert alert-success">

    <i class="fas fa-check-circle"></i>

    <?php echo e($success_msg); ?>

</div>

<?php endif; ?>

<?php if ($error_msg): ?>

<div class="alert alert-error">

    <i class="fas fa-exclamation-circle"></i>

    <?php echo e($error_msg); ?>

</div>

<?php endif; ?>

<!-- =====================================================
     TABS
====================================================== -->

<div class="tabs">

    <button
        type="button"
        class="tab-btn <?php echo (!$edit_product && !$view_product) ? 'active' : ''; ?>"
        data-tab="products"
    >
        <i class="fas fa-list"></i>
        Products
    </button>

    <button
        type="button"
        class="tab-btn"
        data-tab="add-product"
    >
        <i class="fas fa-plus-circle"></i>
                        
                New Product
    </button>

    <button
        type="button"
        class="tab-btn"
        data-tab="stock"
    >
        <i class="fas fa-cubes"></i>
    Inventory Management
    </button>

    <?php if ($edit_product): ?>

    <button
        type="button"
        class="tab-btn active"
        data-tab="edit-product"
    >
        <i class="fas fa-edit"></i>
       Edit Product
    </button>

    <?php endif; ?>

</div>

<!-- =====================================================
     PRODUCTS LIST
====================================================== -->

<div
    id="products"
    class="tab-content <?php echo (!$edit_product && !$view_product) ? 'active' : ''; ?>"
>

<div class="card">

<div class="card-header">

<span>
    <i class="fas fa-list"></i>
    Product List
</span>

<span class="badge badge-success">

Total
<?php echo e($total_products); ?>

</span>

</div>

<div class="table-responsive">

<table>

<thead>

<tr>

<th>ID</th>
<th>Image</th>
<th>Name</th>
<th>Model</th>
<th>Brand</th>
<th>Capacity:</th>
<th>Selling Price</th>
<th>Stock Quantity</th>
<th>Status</th>
<th>Actions</th>

</tr>

</thead>

<tbody>

<?php if (empty($products)): ?>

<tr>

<td
    colspan="10"
    class="empty-message"
>
    
No products found.
</td>

</tr>

<?php else: ?>

<?php foreach ($products as $p): ?>

<?php
$pCurrency = strtoupper($p['currency'] ?? 'AFN');
$pSelling = (float)$p['selling_price'];
$pSellingUsd = (float)($p['price_usd'] ?? 0);
if ($pSellingUsd <= 0 && $current_usd_rate > 0) {
    $pSellingUsd = $pSelling / $current_usd_rate;
}
?>

<tr>

<td>
    <?php echo e($p['product_id']); ?>
</td>

<td>

<?php if (!empty($p['image'])): ?>

<img
    src="<?php echo e($p['image']); ?>"
    class="product-image"
    alt="Product"
>

<?php else: ?>

<span style="color:#ccc;">
    -
</span>

<?php endif; ?>

</td>

<td>

<strong>
    <?php echo e($p['product_name']); ?>
</strong>

</td>

<td>
    <?php echo e($p['model'] ?? '-'); ?>
</td>

<td>

<?php if (!empty($p['brand_name'])): ?>

<span class="badge badge-warning">

<?php echo e($p['brand_name']); ?>

</span>

<?php else: ?>

-

<?php endif; ?>

</td>

<td>

<?php if (!empty($p['capacity_name'])): ?>

<span class="badge badge-purple">

<?php echo e($p['capacity_name']); ?>

</span>

<?php else: ?>

-

<?php endif; ?>

</td>

<!-- د محصول قیمت په اصلي ټاکل شوي اسعارو او AFN معادل -->
<td>
<?php if ($pCurrency === 'USD'): ?>
    <div class="price-usd"><strong>$<?php echo number_format($pSellingUsd, 2); ?> USD</strong></div>
    <div class="price-afn">≈ <?php echo number_format($pSelling, 2); ?> AFN</div>
<?php else: ?>
    <div class="price-afn"><strong><?php echo number_format($pSelling, 2); ?> AFN</strong></div>
    <?php if ($current_usd_rate > 0): ?>
        <div class="price-usd">≈ $<?php echo number_format($pSellingUsd, 2); ?> USD</div>
    <?php endif; ?>
<?php endif; ?>
</td>

<td>

<?php echo e($p['stock_quantity']); ?>

</td>

<td>

<?php if (
    ($p['status'] ?? '') === 'active'
): ?>

<span class="badge badge-success">
    فعال
</span>

<?php else: ?>

<span class="badge badge-danger">
    غیرفعال
</span>

<?php endif; ?>

</td>

<td>

<a
    href="?view=<?php echo e($p['product_id']); ?>"
    class="btn btn-info btn-sm"
    title="تفصیلات"
>
    <i class="fas fa-eye"></i>
</a>

<a
    href="?edit=<?php echo e($p['product_id']); ?>"
    class="btn btn-primary btn-sm"
    title="سمون"
>
    <i class="fas fa-edit"></i>
</a>

<form
    method="POST"
    style="display:inline;"
    onsubmit="return confirm('آیا ډاډ یاست چې دا محصول حذف کړئ؟ که محصول په Sales یا Purchases کې استعمال شوی وي، سیستم به یې غیرفعال کړي.');"
>

<input
    type="hidden"
    name="csrf_token"
    value="<?php echo e($csrf_token); ?>"
>

<input
    type="hidden"
    name="product_id"
    value="<?php echo e($p['product_id']); ?>"
>

<button
    type="submit"
    name="delete_product"
    class="btn btn-danger btn-sm"
    title="حذف"
>
    <i class="fas fa-trash"></i>
</button>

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

<!-- =====================================================
     STOCK MANAGEMENT
====================================================== -->

<div
    id="stock"
    class="tab-content"
>

<div class="card">

<div class="card-header">

<span>
    <i class="fas fa-cubes"></i>
    د موجودیت مدیریت
</span>

<span class="badge badge-success">
    مجموع: <?php echo e($total_products); ?>
</span>

</div>

<form method="POST" action="">

<input
    type="hidden"
    name="csrf_token"
    value="<?php echo e($csrf_token); ?>"
>

<div class="table-responsive">

<table>

<thead>

<tr>

<th>ID</th>
<th>انځور</th>
<th>نوم</th>
<th>برانډ</th>
<th>ظرفیت</th>
<th>اوسنی موجودیت</th>
<th>نوی موجودیت</th>
<th>عملیات</th>

</tr>

</thead>

<tbody>

<?php if (empty($products)): ?>

<tr>

<td colspan="8" class="empty-message">
    هیڅ محصول نشته
</td>

</tr>

<?php else: ?>

<?php foreach ($products as $p): ?>

<tr>

<td>
    <?php echo e($p['product_id']); ?>
</td>

<td>

<?php if (!empty($p['image'])): ?>

<img
    src="<?php echo e($p['image']); ?>"
    class="product-image"
    alt="Product"
>

<?php else: ?>

<span style="color:#ccc;">-</span>

<?php endif; ?>

</td>

<td>
    <strong><?php echo e($p['product_name']); ?></strong>
</td>

<td>

<?php if (!empty($p['brand_name'])): ?>

<span class="badge badge-warning">
    <?php echo e($p['brand_name']); ?>
</span>

<?php else: ?>

-

<?php endif; ?>

</td>

<td>

<?php if (!empty($p['capacity_name'])): ?>

<span class="badge badge-purple">
    <?php echo e($p['capacity_name']); ?>
</span>

<?php else: ?>

-

<?php endif; ?>

</td>

<td>

<?php if (
    (float)$p['stock_quantity']
    <= (float)$p['minimum_stock']
): ?>

<span class="badge badge-danger">
    <?php echo e($p['stock_quantity']); ?>
    (کم)
</span>

<?php else: ?>

<span class="badge badge-success">
    <?php echo e($p['stock_quantity']); ?>
</span>

<?php endif; ?>

</td>

<td>

<input
    type="number"
    name="new_stock[<?php echo e($p['product_id']); ?>]"
    value="<?php echo e($p['stock_quantity']); ?>"
    min="0"
    step="0.01"
    class="stock-input"
>

</td>

<td>

<button
    type="submit"
    name="update_single_stock"
    value="<?php echo e($p['product_id']); ?>"
    class="btn btn-primary btn-sm"
    title="یوازې دا محصول تازه کړئ"
>
    <i class="fas fa-save"></i>
    تازه
</button>

</td>

</tr>

<?php endforeach; ?>

<?php endif; ?>

</tbody>

</table>

</div>

<?php if (!empty($products)): ?>

<div class="stock-actions">

<button
    type="submit"
    name="update_all_stock"
    class="btn btn-success"
    style="font-size:16px; padding:10px 30px;"
    onclick="return confirm('آیا ډاډ یاست چې د ټولو محصولاتو موجودیت تازه کړئ؟');"
>
    <i class="fas fa-save"></i>
    ټول تازه کړئ
</button>

</div>

<?php endif; ?>

</form>

</div>

</div>

<!-- =====================================================
     PRODUCT VIEW
====================================================== -->

<?php if ($view_product): ?>

<?php
$vPurchase = (float)$view_product['purchase_price'];
$vSelling = (float)$view_product['selling_price'];
$vCurrency = strtoupper($view_product['currency'] ?? 'AFN');
$vPurchaseUsd = (float)($view_product['purchase_price_usd'] ?? 0);
$vSellingUsd = (float)($view_product['price_usd'] ?? 0);
if ($current_usd_rate > 0) {
    if ($vPurchaseUsd <= 0) $vPurchaseUsd = $vPurchase / $current_usd_rate;
    if ($vSellingUsd <= 0) $vSellingUsd = $vSelling / $current_usd_rate;
}
?>

<div class="card">

<div class="card-header">

<span>

<i class="fas fa-info-circle"></i>

د محصول تفصیلات:

<?php echo e(
    $view_product['product_name']
); ?>

</span>

<a
    href="?"
    class="btn btn-sm btn-danger"
>
    <i class="fas fa-times"></i>
    وتل
</a>

</div>

<div
    style="
        display:flex;
        flex-wrap:wrap;
        gap:20px;
        margin-bottom:20px;
    "
>

<?php if (!empty($view_product['image'])): ?>

<div>

<img
    src="<?php echo e(
        $view_product['image']
    ); ?>"
    style="
        width:200px;
        height:200px;
        object-fit:cover;
        border-radius:8px;
        border:1px solid #eee;
    "
    alt="Product"
>

</div>

<?php endif; ?>

<div style="flex:1;">

<div class="detail-grid">

<div class="detail-item">
<strong>ID:</strong>
<?php echo e(
    $view_product['product_id']
); ?>
</div>

<div class="detail-item">
<strong>نوم:</strong>
<?php echo e(
    $view_product['product_name']
); ?>
</div>

<div class="detail-item">
<strong>ماډل:</strong>
<?php echo e(
    $view_product['model'] ?? '-'
); ?>
</div>

<div class="detail-item">
<strong>برانډ:</strong>
<?php echo e(
    $view_product['brand_name'] ?? '-'
); ?>
</div>

<div class="detail-item">
<strong>ظرفیت:</strong>
<?php echo e(
    $view_product['capacity_name'] ?? '-'
); ?>
</div>

<!-- ✅ د اخست قیمت د AFN او USD سره -->

<div class="detail-item">

<strong>
    د اخست قیمت:
</strong>

<br>

<?php if ($vCurrency === 'USD'): ?>
    <span class="price-usd"><strong>$<?php echo number_format($vPurchaseUsd, 2); ?> USD</strong></span>
    <div class="price-afn">≈ <?php echo number_format($vPurchase, 2); ?> AFN</div>
<?php else: ?>
    <span class="price-afn"><strong><?php echo number_format($vPurchase, 2); ?> AFN</strong></span>
    <?php if ($current_usd_rate > 0): ?><div class="price-usd">≈ $<?php echo number_format($vPurchaseUsd, 2); ?> USD</div><?php endif; ?>
<?php endif; ?>

</div>

<!-- ✅ د پلور قیمت د AFN او USD سره -->

<div class="detail-item">

<strong>
    د پلور قیمت:
</strong>

<br>

<?php if ($vCurrency === 'USD'): ?>
    <span class="price-usd"><strong>$<?php echo number_format($vSellingUsd, 2); ?> USD</strong></span>
    <div class="price-afn">≈ <?php echo number_format($vSelling, 2); ?> AFN</div>
<?php else: ?>
    <span class="price-afn"><strong><?php echo number_format($vSelling, 2); ?> AFN</strong></span>
    <?php if ($current_usd_rate > 0): ?><div class="price-usd">≈ $<?php echo number_format($vSellingUsd, 2); ?> USD</div><?php endif; ?>
<?php endif; ?>

</div>

<div class="detail-item">

<strong>
    موجودیت:
</strong>

<?php echo e(
    $view_product['stock_quantity']
); ?>

</div>

<div class="detail-item">

<strong>
    لږترلږه موجودیت:
</strong>

<?php echo e(
    $view_product['minimum_stock']
); ?>

</div>

<div class="detail-item">

<strong>
    ضمانت:
</strong>

<?php echo e(
    $view_product['warranty_months']
); ?>

میاشتې

</div>

<div class="detail-item">

<strong>
    سریال شوی:
</strong>

<?php
echo !empty(
    $view_product['is_serialized']
)
    ? 'هو'
    : 'نه';
?>

</div>

<div class="detail-item">

<strong>
    حالت:
</strong>

<?php if (
    ($view_product['status'] ?? '')
    === 'active'
): ?>

<span class="badge badge-success">
    فعال
</span>

<?php else: ?>

<span class="badge badge-danger">
    غیرفعال
</span>

<?php endif; ?>

</div>

</div>

</div>

</div>

<?php if (
    !empty($view_product['description'])
): ?>

<div class="detail-item">

<strong>
    توضیح:
</strong>

<div
    style="
        margin-top:8px;
        line-height:1.8;
    "
>

<?php
echo nl2br(
    e(
        $view_product['description']
    )
);
?>

</div>

</div>

<?php endif; ?>

</div>

<?php endif; ?>

<!-- =====================================================
     ADD PRODUCT
====================================================== -->

<div
    id="add-product"
    class="tab-content"
>

<div class="card">

<div class="card-header">

<span>
    <i class="fas fa-plus-circle"></i>
    نوی محصول ثبت کړئ
</span>

</div>

<form
    method="POST"
    action=""
    enctype="multipart/form-data"
>

<input
    type="hidden"
    name="csrf_token"
    value="<?php echo e($csrf_token); ?>"
>

<div class="form-row">

<div class="form-group">

<label>
    برانډ
</label>

<input
    type="text"
    name="brand_name"
    id="brand_name_add"
    list="brand_list_add"
    placeholder="لکه: سامسنګ"
    autocomplete="off"
>

<datalist id="brand_list_add">

<?php foreach ($brands as $b): ?>

<option
    value="<?php echo e(
        $b['brand_name']
    ); ?>"
    data-brand-id="<?php echo e(
        $b['brand_id']
    ); ?>"
></option>

<?php endforeach; ?>

</datalist>

<input
    type="hidden"
    name="brand_id"
    id="brand_id_add"
    value=""
>

</div>

<div class="form-group">

<label>

د محصول نوم

<span class="required">*</span>

</label>

<input
    type="text"
    name="product_name"
    maxlength="255"
    required
>

</div>

</div>

<div class="form-row">

<div class="form-group">

<label>
    ماډل
</label>

<input
    type="text"
    name="model"
    maxlength="100"
    placeholder="لکه: XYZ-100"
>

</div>

<div class="form-group">

<label>
    ظرفیت
</label>

<input
    type="text"
    name="capacity_name"
    id="capacity_name_add"
    list="capacity_list_add"
    placeholder="لومړی Brand وټاکئ"
    autocomplete="off"
>

<datalist id="capacity_list_add">

<?php foreach ($capacities as $cap): ?>

<option
    value="<?php echo e(
        $cap['capacity_name']
    ); ?>"
    data-brand-id="<?php echo e(
        $cap['brand_id']
    ); ?>"
></option>

<?php endforeach; ?>

</datalist>

<small class="capacity-help">
    Capacity د ټاکل شوي Brand مطابق وټاکئ.
</small>

</div>

</div>

<div class="form-row">

<div class="form-group">

<label>
    موجودیت
</label>

<input
    type="number"
    name="stock_quantity"
    value="0"
    min="0"
    step="0.01"
>

</div>

<div class="form-group">

<label>
    لږترلږه موجودیت
</label>

<input
    type="number"
    name="minimum_stock"
    value="0"
    min="0"
    step="1"
>

</div>

<div class="form-group">

<label>
    د پیسو واحد <span class="required">*</span>
</label>

<select name="currency" id="add_currency" onchange="updateAddAfn()">
    <option value="AFN">AFN - افغانۍ</option>
    <option value="USD">USD - ډالر</option>
</select>

</div>

</div>

<div class="form-row">

<div class="form-group">

<label>
    د اخست قیمت <span class="required">*</span>
</label>

<input
    type="number"
    step="0.01"
    min="0"
    name="purchase_price"
    id="add_purchase_price"
    value="0"
    oninput="updateAddAfn()"
>

<div id="add_purchase_afn_box" class="afn-equivalent-box">
    <i class="fas fa-calculator"></i>
    <strong>AFN معادل:</strong>
    <span id="add_purchase_afn_text">0.00 AFN</span>
</div>

</div>

<div class="form-group">

<label>
    د پلور قیمت <span class="required">*</span>
</label>

<input
    type="number"
    step="0.01"
    min="0"
    name="selling_price"
    id="add_selling_price"
    value="0"
    oninput="updateAddAfn()"
>

<div id="add_selling_afn_box" class="afn-equivalent-box">
    <i class="fas fa-calculator"></i>
    <strong>AFN معادل:</strong>
    <span id="add_selling_afn_text">0.00 AFN</span>
</div>

</div>

<div class="form-group">

<label>
    ضمانت (میاشتې)
</label>

<input
    type="number"
    name="warranty_months"
    value="0"
    min="0"
    step="1"
>

</div>

</div>

<div class="form-row">

<div class="form-group">

<label>
    انځور
</label>

<input
    type="file"
    name="image"
    accept=".jpg,.jpeg,.png,.webp,.gif,image/jpeg,image/png,image/webp,image/gif"
>

<small
    style="
        color:#888;
        margin-top:5px;
    "
>
    اعظمي اندازه: 5MB
</small>

</div>

<div class="form-group">

<label>
    حالت
</label>

<select name="status">

<option value="active">
    فعال
</option>

<option value="inactive">
    غیرفعال
</option>

</select>

</div>

<div class="form-group">

<label>

<input
    type="checkbox"
    name="is_serialized"
    value="1"
>

سریال شوی محصول

</label>

</div>

</div>

<div class="form-row">

<div class="form-group">

<label>
    توضیح
</label>

<textarea
    name="description"
    rows="3"
    maxlength="5000"
></textarea>

</div>

</div>

<button
    type="submit"
    name="add_product"
    class="btn btn-success"
>

<i class="fas fa-save"></i>

ثبت محصول

</button>

</form>

</div>

</div>

<!-- =====================================================
     EDIT PRODUCT
====================================================== -->

<?php if ($edit_product): ?>

<div
    id="edit-product"
    class="tab-content active"
>

<div class="card">

<div class="card-header">

<span>

<i class="fas fa-edit"></i>

سمول:

<?php echo e(
    $edit_product['product_name']
); ?>

</span>

<a
    href="?"
    class="btn btn-sm btn-danger"
>

<i class="fas fa-times"></i>

وتل

</a>

</div>

<form
    method="POST"
    action=""
    enctype="multipart/form-data"
>

<input
    type="hidden"
    name="csrf_token"
    value="<?php echo e($csrf_token); ?>"
>

<input
    type="hidden"
    name="product_id"
    value="<?php echo e(
        $edit_product['product_id']
    ); ?>"
>

<div class="form-row">

<div class="form-group">

<label>
    برانډ
</label>

<input
    type="text"
    name="brand_name"
    id="brand_name_edit"
    list="brand_list_edit"
    value="<?php echo e(
        $edit_product['brand_name']
        ?? ''
    ); ?>"
    autocomplete="off"
>

<datalist id="brand_list_edit">

<?php foreach ($brands as $b): ?>

<option
    value="<?php echo e(
        $b['brand_name']
    ); ?>"
    data-brand-id="<?php echo e(
        $b['brand_id']
    ); ?>"
></option>

<?php endforeach; ?>

</datalist>

<input
    type="hidden"
    name="brand_id"
    id="brand_id_edit"
    value="<?php echo e(
        $edit_product['brand_id']
        ?? ''
    ); ?>"
>

</div>

<div class="form-group">

<label>

د محصول نوم

<span class="required">*</span>

</label>

<input
    type="text"
    name="product_name"
    maxlength="255"
    value="<?php echo e(
        $edit_product['product_name']
    ); ?>"
    required
>

</div>

</div>

<div class="form-row">

<div class="form-group">

<label>
    ماډل
</label>

<input
    type="text"
    name="model"
    maxlength="100"
    value="<?php echo e(
        $edit_product['model']
        ?? ''
    ); ?>"
>

</div>

<div class="form-group">

<label>
    ظرفیت
</label>

<input
    type="text"
    name="capacity_name"
    id="capacity_name_edit"
    list="capacity_list_edit"
    value="<?php echo e(
        $edit_product['capacity_name']
        ?? ''
    ); ?>"
    autocomplete="off"
>

<datalist id="capacity_list_edit">

<?php foreach ($capacities as $cap): ?>

<option
    value="<?php echo e(
        $cap['capacity_name']
    ); ?>"
    data-brand-id="<?php echo e(
        $cap['brand_id']
    ); ?>"
></option>

<?php endforeach; ?>

</datalist>

<small class="capacity-help">
    Capacity د ټاکل شوي Brand مطابق وټاکئ.
</small>

</div>

</div>

<div class="form-row">

<div class="form-group">

<label>
    موجودیت
</label>

<input
    type="number"
    name="stock_quantity"
    value="<?php echo e(
        $edit_product['stock_quantity']
    ); ?>"
    min="0"
    step="0.01"
>

</div>

<div class="form-group">

<label>
    لږترلږه موجودیت
</label>

<input
    type="number"
    name="minimum_stock"
    value="<?php echo e(
        $edit_product['minimum_stock']
    ); ?>"
    min="0"
    step="1"
>

</div>

<div class="form-group">

<label>
    د پیسو واحد <span class="required">*</span>
</label>

<select name="currency" id="edit_currency" onchange="updateEditAfn()">
    <option value="AFN" <?php echo (($edit_product['currency'] ?? 'AFN') === 'AFN') ? 'selected' : ''; ?>>AFN - افغانۍ</option>
    <option value="USD" <?php echo (($edit_product['currency'] ?? '') === 'USD') ? 'selected' : ''; ?>>USD - ډالر</option>
</select>

</div>

</div>

<div class="form-row">

<div class="form-group">

<label>
    د اخست قیمت <span class="required">*</span>
</label>

<input
    type="number"
    step="0.01"
    min="0"
    name="purchase_price"
    id="edit_purchase_price"
    value="<?php echo e(
        (($edit_product['currency'] ?? 'AFN') === 'USD')
            ? (((float)($edit_product['purchase_price_usd'] ?? 0) > 0) ? $edit_product['purchase_price_usd'] : (($current_usd_rate > 0) ? ((float)$edit_product['purchase_price'] / $current_usd_rate) : 0))
            : $edit_product['purchase_price']
    ); ?>"
    oninput="updateEditAfn()"
>

<div id="edit_purchase_afn_box" class="afn-equivalent-box">
    <i class="fas fa-calculator"></i>
    <strong>AFN معادل:</strong>
    <span id="edit_purchase_afn_text">0.00 AFN</span>
</div>

</div>

<div class="form-group">

<label>
    د پلور قیمت <span class="required">*</span>
</label>

<input
    type="number"
    step="0.01"
    min="0"
    name="selling_price"
    id="edit_selling_price"
    value="<?php echo e(
        (($edit_product['currency'] ?? 'AFN') === 'USD')
            ? (((float)($edit_product['price_usd'] ?? 0) > 0) ? $edit_product['price_usd'] : (($current_usd_rate > 0) ? ((float)$edit_product['selling_price'] / $current_usd_rate) : 0))
            : $edit_product['selling_price']
    ); ?>"
    oninput="updateEditAfn()"
>

<div id="edit_selling_afn_box" class="afn-equivalent-box">
    <i class="fas fa-calculator"></i>
    <strong>AFN معادل:</strong>
    <span id="edit_selling_afn_text">0.00 AFN</span>
</div>

</div>

<div class="form-group">

<label>
    ضمانت (میاشتې)
</label>

<input
    type="number"
    name="warranty_months"
    value="<?php echo e(
        $edit_product['warranty_months']
    ); ?>"
    min="0"
    step="1"
>

</div>

</div>

<div class="form-row">

<div class="form-group">

<label>
    نوی انځور
</label>

<input
    type="file"
    name="image"
    accept=".jpg,.jpeg,.png,.webp,.gif,image/jpeg,image/png,image/webp,image/gif"
>

<?php if (!empty($edit_product['image'])): ?>

<div class="current-image">

<span>
    اوسنی:
</span>

<img
    src="<?php echo e(
        $edit_product['image']
    ); ?>"
    alt="Current product"
>

</div>

<?php endif; ?>

<small
    style="
        color:#888;
        margin-top:5px;
    "
>
    اعظمي اندازه: 5MB
</small>

</div>

<div class="form-group">

<label>
    حالت
</label>

<select name="status">

<option
    value="active"
    <?php echo (
        ($edit_product['status']
        ?? '') === 'active'
    )
        ? 'selected'
        : ''; ?>
>
    فعال
</option>

<option
    value="inactive"
    <?php echo (
        ($edit_product['status']
        ?? '') === 'inactive'
    )
        ? 'selected'
        : ''; ?>
>
    غیرفعال
</option>

</select>

</div>

<div class="form-group">

<label>

<input
    type="checkbox"
    name="is_serialized"
    value="1"
    <?php echo !empty(
        $edit_product['is_serialized']
    )
        ? 'checked'
        : ''; ?>
>

سریال شوی محصول

</label>

</div>

</div>

<div class="form-row">

<div class="form-group">

<label>
    توضیح
</label>

<textarea
    name="description"
    rows="3"
    maxlength="5000"
><?php echo e(
    $edit_product['description']
    ?? ''
); ?></textarea>

</div>

</div>

<button
    type="submit"
    name="update_product"
    class="btn btn-primary"
>

<i class="fas fa-save"></i>

تازه کول

</button>

</form>

</div>

</div>

<?php endif; ?>

<!-- =====================================================
     FOOTER
====================================================== -->

<div class="footer">

&copy;

<?php echo e(date('Y')); ?>

د بریښنایی توکو پلورنځی

-

ټول حقونه خوندي دي

</div>

</div>

<script>

const currentUsdRate = <?php echo (float)$current_usd_rate; ?>;

// ============================================================
// TABS
// ============================================================

document
    .querySelectorAll('.tab-btn')
    .forEach(function(btn) {

        btn.addEventListener(
            'click',
            function() {

                document
                    .querySelectorAll('.tab-btn')
                    .forEach(function(button) {

                        button.classList.remove(
                            'active'
                        );

                    });

                this.classList.add(
                    'active'
                );

                const tabId =
                    this.dataset.tab;

                document
                    .querySelectorAll('.tab-content')
                    .forEach(function(content) {

                        content.classList.remove(
                            'active'
                        );

                    });

                const target =
                    document.getElementById(
                        tabId
                    );

                if (target) {

                    target.classList.add(
                        'active'
                    );
                }
            }
        );

    });

// ============================================================
// ✅ د AFN معادل محاسبه — ADD FORM
// ============================================================

function updateAddAfn() {

    const currency =
        document.getElementById(
            'add_currency'
        ).value;

    const purchase =
        parseFloat(
            document.getElementById(
                'add_purchase_price'
            ).value
        ) || 0;

    const selling =
        parseFloat(
            document.getElementById(
                'add_selling_price'
            ).value
        ) || 0;

    if (currency === 'USD' && currentUsdRate > 0) {

        const purchaseAfn =
            purchase * currentUsdRate;

        const sellingAfn =
            selling * currentUsdRate;

        document
            .getElementById(
                'add_purchase_afn_box'
            )
            .classList.add('show');

        document
            .getElementById(
                'add_purchase_afn_text'
            )
            .textContent =
            purchaseAfn.toFixed(2) + ' AFN';

        document
            .getElementById(
                'add_selling_afn_box'
            )
            .classList.add('show');

        document
            .getElementById(
                'add_selling_afn_text'
            )
            .textContent =
            sellingAfn.toFixed(2) + ' AFN';

    } else {

        document
            .getElementById(
                'add_purchase_afn_box'
            )
            .classList.remove('show');

        document
            .getElementById(
                'add_selling_afn_box'
            )
            .classList.remove('show');
    }
}

// ============================================================
// ✅ د AFN معادل محاسبه — EDIT FORM
// ============================================================

function updateEditAfn() {

    const currency =
        document.getElementById(
            'edit_currency'
        ).value;

    const purchase =
        parseFloat(
            document.getElementById(
                'edit_purchase_price'
            ).value
        ) || 0;

    const selling =
        parseFloat(
            document.getElementById(
                'edit_selling_price'
            ).value
        ) || 0;

    if (currency === 'USD' && currentUsdRate > 0) {

        const purchaseAfn =
            purchase * currentUsdRate;

        const sellingAfn =
            selling * currentUsdRate;

        document
            .getElementById(
                'edit_purchase_afn_box'
            )
            .classList.add('show');

        document
            .getElementById(
                'edit_purchase_afn_text'
            )
            .textContent =
            purchaseAfn.toFixed(2) + ' AFN';

        document
            .getElementById(
                'edit_selling_afn_box'
            )
            .classList.add('show');

        document
            .getElementById(
                'edit_selling_afn_text'
            )
            .textContent =
            sellingAfn.toFixed(2) + ' AFN';

    } else {

        document
            .getElementById(
                'edit_purchase_afn_box'
            )
            .classList.remove('show');

        document
            .getElementById(
                'edit_selling_afn_box'
            )
            .classList.remove('show');
    }
}

// ============================================================
// BRAND NAME -> BRAND ID
// ============================================================

function setBrandIdFromName(
    inputId,
    hiddenId
) {

    const input =
        document.getElementById(
            inputId
        );

    const hidden =
        document.getElementById(
            hiddenId
        );

    if (!input || !hidden) {
        return;
    }

    function updateBrandId() {

        const value =
            input.value
                .trim()
                .toLowerCase();

        hidden.value = '';

        if (value === '') {
            return;
        }

        const datalist =
            document.getElementById(
                input.getAttribute(
                    'list'
                )
            );

        if (!datalist) {
            return;
        }

        const options =
            datalist.querySelectorAll(
                'option'
            );

        options.forEach(function(option) {

            const optionValue =
                (
                    option.value || ''
                )
                .trim()
                .toLowerCase();

            if (
                optionValue === value
            ) {

                hidden.value =
                    option.dataset.brandId
                    || '';
            }

        });
    }

    input.addEventListener(
        'input',
        updateBrandId
    );

    input.addEventListener(
        'change',
        updateBrandId
    );

    updateBrandId();
}

// ============================================================
// FILTER CAPACITY DATALIST BY BRAND
// ============================================================

function setupCapacityFilter(
    brandInputId,
    brandHiddenId,
    capacityInputId,
    capacityListId
) {

    const brandInput =
        document.getElementById(
            brandInputId
        );

    const brandHidden =
        document.getElementById(
            brandHiddenId
        );

    const capacityInput =
        document.getElementById(
            capacityInputId
        );

    const capacityList =
        document.getElementById(
            capacityListId
        );

    if (
        !brandInput ||
        !brandHidden ||
        !capacityInput ||
        !capacityList
    ) {
        return;
    }

    const originalOptions =
        Array.from(
            capacityList.querySelectorAll(
                'option'
            )
        ).map(function(option) {

            return {
                value: option.value,
                brandId:
                    option.dataset.brandId || ''
            };

        });

    function getBrandId() {

        let id =
            brandHidden.value.trim();

        if (id !== '') {
            return id;
        }

        const brandValue =
            brandInput.value
                .trim()
                .toLowerCase();

        if (brandValue === '') {
            return '';
        }

        const brandList =
            document.getElementById(
                brandInput.getAttribute(
                    'list'
                )
            );

        if (!brandList) {
            return '';
        }

        const brandOptions =
            brandList.querySelectorAll(
                'option'
            );

        for (
            let i = 0;
            i < brandOptions.length;
            i++
        ) {

            const option =
                brandOptions[i];

            if (
                (
                    option.value || ''
                )
                .trim()
                .toLowerCase()
                === brandValue
            ) {

                return (
                    option.dataset.brandId
                    || ''
                );
            }
        }

        return '';
    }

    function filterCapacities() {

        const brandId =
            getBrandId();

        const currentCapacity =
            capacityInput.value
                .trim()
                .toLowerCase();

        capacityList.innerHTML = '';

        if (brandId === '') {

            capacityInput.value = '';

            capacityInput.placeholder =
                'لومړی Brand وټاکئ';

            return;
        }

        let currentStillValid = false;

        originalOptions.forEach(
            function(item) {

                if (
                    String(item.brandId)
                    === String(brandId)
                ) {

                    const option =
                        document.createElement(
                            'option'
                        );

                    option.value =
                        item.value;

                    capacityList.appendChild(
                        option
                    );

                    if (
                        item.value
                            .trim()
                            .toLowerCase()
                        === currentCapacity
                    ) {

                        currentStillValid = true;
                    }
                }
            }
        );

        capacityInput.placeholder =
            'د دې Brand ظرفیت وټاکئ';

        if (
            currentCapacity !== '' &&
            !currentStillValid
        ) {

            capacityInput.value = '';
        }
    }

    brandInput.addEventListener(
        'input',
        function() {

            setTimeout(
                function() {

                    setBrandIdFromName(
                        brandInputId,
                        brandHiddenId
                    );

                    filterCapacities();

                },
                0
            );
        }
    );

    brandInput.addEventListener(
        'change',
        function() {

            setBrandIdFromName(
                brandInputId,
                brandHiddenId
            );

            filterCapacities();
        }
    );

    filterCapacities();
}

// ============================================================
// ADD FORM
// ============================================================

setBrandIdFromName(
    'brand_name_add',
    'brand_id_add'
);

setupCapacityFilter(
    'brand_name_add',
    'brand_id_add',
    'capacity_name_add',
    'capacity_list_add'
);

// ============================================================
// EDIT FORM
// ============================================================

setBrandIdFromName(
    'brand_name_edit',
    'brand_id_edit'
);

setupCapacityFilter(
    'brand_name_edit',
    'brand_id_edit',
    'capacity_name_edit',
    'capacity_list_edit'
);

// ============================================================
// INIT AFN Boxes
// ============================================================

updateAddAfn();
updateEditAfn();

</script>

</body>

</html>