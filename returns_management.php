<?php
/*
|--------------------------------------------------------------------------
| FILE: returns_management.php
|--------------------------------------------------------------------------
| Electrical Shop Management System
| Professional Returns Management
| - Customer Returns (returns table)
| - Supplier Returns (purchase_returns table)
| - Exchange Rate Support
| - Total Refund (AFN) + Total Refund (USD)
|--------------------------------------------------------------------------
*/

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/config.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    die('Database connection not found. Check config.php');
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| ✅ Add exchange rate columns to the returns tables
|--------------------------------------------------------------------------
*/

try {
    if (function_exists('tableExists') && tableExists($pdo, 'returns')) {
        $extraCols = [
            'currency'         => "VARCHAR(10) NOT NULL DEFAULT 'AFN'",
            'exchange_rate_id' => "INT DEFAULT NULL",
            'exchange_rate'    => "DECIMAL(15,6) DEFAULT 1.000000",
            'amount_afn'       => "DECIMAL(15,2) DEFAULT 0",
            'amount_usd'       => "DECIMAL(15,2) DEFAULT 0"
        ];
        foreach ($extraCols as $col => $def) {
            if (function_exists('columnExists') && !columnExists($pdo, 'returns', $col)) {
                $pdo->exec("ALTER TABLE returns ADD COLUMN $col $def");
            }
        }
    }

    if (function_exists('tableExists') && tableExists($pdo, 'purchase_returns')) {
        $pExtraCols = [
            'currency'         => "VARCHAR(10) NOT NULL DEFAULT 'AFN'",
            'exchange_rate_id' => "INT DEFAULT NULL",
            'exchange_rate'    => "DECIMAL(15,6) DEFAULT 1.000000",
            'amount_afn'       => "DECIMAL(15,2) DEFAULT 0",
            'amount_usd'       => "DECIMAL(15,2) DEFAULT 0",
            'unit_price'       => "DECIMAL(15,2) DEFAULT 0",
            'refund_amount'    => "DECIMAL(15,2) DEFAULT 0",
            'condition_status' => "VARCHAR(20) DEFAULT 'good'",
            'status'           => "VARCHAR(20) DEFAULT 'completed'",
            'notes'            => "TEXT DEFAULT NULL"
        ];
        foreach ($pExtraCols as $col => $def) {
            if (function_exists('columnExists') && !columnExists($pdo, 'purchase_returns', $col)) {
                $pdo->exec("ALTER TABLE purchase_returns ADD COLUMN $col $def");
            }
        }
    }
} catch (Throwable $e) {
    error_log('Returns DB Setup Error: ' . $e->getMessage());
}

/*
|--------------------------------------------------------------------------
| Helper Functions
|--------------------------------------------------------------------------
*/

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function jsonResponse(array $data): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function redirectWithMessage(string $message, string $type = 'success', string $tab = 'customer'): void
{
    $_SESSION['return_message'] = $message;
    $_SESSION['return_message_type'] = $type;
    $_SESSION['return_active_tab'] = $tab;
    header('Location: returns_management.php');
    exit;
}

function validDateTime(string $value): bool
{
    if ($value === '') return false;
    $value = str_replace('T', ' ', $value);
    $formats = ['Y-m-d H:i:s', 'Y-m-d H:i'];
    foreach ($formats as $format) {
        $date = DateTime::createFromFormat($format, $value);
        if ($date && $date->format($format) === $value) return true;
    }
    return false;
}

function normalizeDateTime(string $value): string
{
    $value = trim($value);
    if ($value === '') return date('Y-m-d H:i:s');
    $value = str_replace('T', ' ', $value);
    if (strlen($value) === 16) $value .= ':00';
    return $value;
}

function statusBadge(string $status): string
{
    switch ($status) {
        case 'completed': return 'bg-success';
        case 'approved':  return 'bg-primary';
        case 'pending':   return 'bg-warning text-dark';
        case 'rejected':  return 'bg-danger';
        default:          return 'bg-secondary';
    }
}

function conditionLabel(string $condition): string
{
    switch ($condition) {
        case 'good':      return 'Good';
        case 'used':      return 'Used';
        case 'damaged':   return 'Damaged';
        case 'defective': return 'Defective';
        case 'other':     return 'Other';
        default:          return ucfirst($condition);
    }
}

function statusLabel(string $status): string
{
    switch ($status) {
        case 'pending':   return 'Pending';
        case 'approved':  return 'Approved';
        case 'rejected':  return 'Rejected';
        case 'completed': return 'Completed';
        default:          return ucfirst($status);
    }
}

function formatMoneyWithCurrency($amount, $currency)
{
    $currency = strtoupper(trim((string)$currency));
    if ($currency === 'USD') {
        return '$' . number_format((float)$amount, 2);
    }
    return number_format((float)$amount, 2) . ' AFN';
}

/*
|--------------------------------------------------------------------------
| Messages
|--------------------------------------------------------------------------
*/

$message = '';
$messageType = '';
$activeTab = 'customer';

if (isset($_SESSION['return_message'])) {
    $message = $_SESSION['return_message'];
    $messageType = $_SESSION['return_message_type'] ?? 'success';
    unset($_SESSION['return_message']);
    unset($_SESSION['return_message_type']);
}

if (isset($_SESSION['return_active_tab'])) {
    $activeTab = $_SESSION['return_active_tab'];
    unset($_SESSION['return_active_tab']);
}

if (isset($_GET['tab']) && in_array($_GET['tab'], ['customer', 'supplier'])) {
    $activeTab = $_GET['tab'];
}

/*
|--------------------------------------------------------------------------
| CSRF Token
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['returns_csrf_token'])) {
    $_SESSION['returns_csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['returns_csrf_token'];

/*
|--------------------------------------------------------------------------
| ✅ Current USD rate
|--------------------------------------------------------------------------
*/

$current_usd_rate = function_exists('getCurrentUsdRate') ? getCurrentUsdRate() : 0;

/*
|==========================================================================
|                       CUSTOMER RETURNS SECTION
|==========================================================================
*/

/*
|--------------------------------------------------------------------------
| AJAX: Get Customer Purchased Products
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD'] === 'GET' &&
    ($_GET['action'] ?? '') === 'get_customer_products'
) {
    $customerId = filter_input(INPUT_GET, 'customer_id', FILTER_VALIDATE_INT);

    if (!$customerId || $customerId <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid Customer ID.']);
    }

    try {
        $customerStmt = $pdo->prepare("
            SELECT customer_id, customer_name FROM customers
            WHERE customer_id = ? LIMIT 1
        ");
        $customerStmt->execute([$customerId]);
        $customer = $customerStmt->fetch();

        if (!$customer) {
            jsonResponse(['success' => false, 'message' => 'Customer not found.']);
        }

        $stmt = $pdo->prepare("
            SELECT
                si.sale_item_id, si.sale_id, si.product_id,
                si.quantity AS sold_quantity, si.selling_price,
                si.currency_code AS sale_currency,
                si.exchange_rate AS sale_exchange_rate,
                s.invoice_number, s.sale_date,
                p.product_name,
                COALESCE(
                    (
                        SELECT SUM(r.quantity)
                        FROM returns r
                        WHERE r.sale_item_id = si.sale_item_id
                          AND r.return_type = 'customer_return'
                          AND r.status IN ('approved', 'completed')
                    ), 0
                ) AS already_returned_quantity
            FROM sales s
            INNER JOIN sale_items si ON s.sale_id = si.sale_id
            INNER JOIN products p ON p.product_id = si.product_id
            WHERE s.customer_id = ?
              AND LOWER(COALESCE(s.status, '')) NOT IN ('cancelled', 'deleted')
            ORDER BY s.sale_date DESC, si.sale_item_id DESC
        ");
        $stmt->execute([$customerId]);
        $rows = $stmt->fetchAll();

        $products = [];
        foreach ($rows as $row) {
            $soldQuantity = (int)$row['sold_quantity'];
            $alreadyReturned = (int)$row['already_returned_quantity'];
            $remainingQuantity = $soldQuantity - $alreadyReturned;
            if ($remainingQuantity <= 0) continue;

            $saleCurrency = $row['sale_currency'] ?? 'AFN';
            $saleExchangeRate = (float)($row['sale_exchange_rate'] ?? 1.0);
            if ($saleExchangeRate <= 0) $saleExchangeRate = 1.0;

            $products[] = [
                'sale_item_id' => (int)$row['sale_item_id'],
                'sale_id' => (int)$row['sale_id'],
                'product_id' => (int)$row['product_id'],
                'product_name' => $row['product_name'],
                'invoice_number' => $row['invoice_number'] ?? '',
                'sale_date' => $row['sale_date'] ?? '',
                'sold_quantity' => $soldQuantity,
                'already_returned' => $alreadyReturned,
                'remaining_quantity' => $remainingQuantity,
                'selling_price' => (float)$row['selling_price'],
                'currency' => $saleCurrency,
                'exchange_rate' => $saleExchangeRate
            ];
        }

        jsonResponse(['success' => true, 'products' => $products]);

    } catch (Throwable $ex) {
        jsonResponse(['success' => false, 'message' => 'Error while fetching data.']);
    }
}

/*
|--------------------------------------------------------------------------
| ADD CUSTOMER RETURN
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_return'])) {

    $postedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['returns_csrf_token'], $postedToken)) {
        redirectWithMessage('Invalid security token.', 'danger', 'customer');
    }

    $customerId = filter_var($_POST['customer_id'] ?? 0, FILTER_VALIDATE_INT);
    $saleItemId = filter_var($_POST['sale_item_id'] ?? 0, FILTER_VALIDATE_INT);
    $productId = filter_var($_POST['product_id'] ?? 0, FILTER_VALIDATE_INT);
    $quantity = filter_var($_POST['quantity'] ?? 0, FILTER_VALIDATE_INT);
    $reason = trim($_POST['reason'] ?? '');
    $conditionStatus = strtolower(trim($_POST['condition_status'] ?? 'good'));
    $status = strtolower(trim($_POST['status'] ?? 'completed'));
    $returnDate = normalizeDateTime($_POST['return_date'] ?? '');
    $notes = trim($_POST['notes'] ?? '');

    if (!$customerId || $customerId <= 0) redirectWithMessage('Please select a Customer.', 'danger', 'customer');
    if (!$saleItemId || $saleItemId <= 0) redirectWithMessage('Please select a Sale Product.', 'danger', 'customer');
    if (!$productId || $productId <= 0) redirectWithMessage('Invalid Product ID.', 'danger', 'customer');
    if (!$quantity || $quantity <= 0) redirectWithMessage('Quantity must be greater than 0.', 'danger', 'customer');

    $allowedConditions = ['good', 'used', 'damaged', 'defective'];
    if (!in_array($conditionStatus, $allowedConditions, true)) {
        redirectWithMessage('Invalid Product Condition.', 'danger', 'customer');
    }

    $allowedStatuses = ['pending', 'approved', 'rejected', 'completed'];
    if (!in_array($status, $allowedStatuses, true)) {
        redirectWithMessage('Invalid Return Status.', 'danger', 'customer');
    }

    if (!validDateTime($returnDate)) redirectWithMessage('Invalid Return Date.', 'danger', 'customer');

    try {
        $pdo->beginTransaction();

        $saleItemStmt = $pdo->prepare("
            SELECT si.sale_item_id, si.sale_id, si.product_id,
                   si.quantity, si.selling_price,
                   si.currency_code, si.exchange_rate,
                   s.customer_id, s.status AS sale_status
            FROM sale_items si
            INNER JOIN sales s ON s.sale_id = si.sale_id
            WHERE si.sale_item_id = ?
            FOR UPDATE
        ");
        $saleItemStmt->execute([$saleItemId]);
        $saleItem = $saleItemStmt->fetch();

        if (!$saleItem) throw new Exception('Sale Item not found.');
        if ((int)$saleItem['customer_id'] !== (int)$customerId) {
            throw new Exception('Sale does not match the Customer.');
        }
        if ((int)$saleItem['product_id'] !== (int)$productId) {
            throw new Exception('Product does not match the Sale.');
        }
        if (in_array(strtolower((string)$saleItem['sale_status']), ['cancelled', 'deleted'], true)) {
            throw new Exception('This Sale is not allowed for return.');
        }

        $returnedQtyStmt = $pdo->prepare("
            SELECT COALESCE(SUM(quantity), 0) FROM returns
            WHERE sale_item_id = ?
              AND return_type = 'customer_return'
              AND status IN ('approved', 'completed')
        ");
        $returnedQtyStmt->execute([$saleItemId]);
        $alreadyReturned = (int)$returnedQtyStmt->fetchColumn();
        $originalQuantity = (int)$saleItem['quantity'];
        $remainingQuantity = $originalQuantity - $alreadyReturned;

        if ($remainingQuantity <= 0) throw new Exception('This Product has already been fully returned.');
        if ($quantity > $remainingQuantity) {
            throw new Exception('You can only return ' . $remainingQuantity . ' unit(s).');
        }

        $saleCurrency = strtoupper(trim((string)($saleItem['currency_code'] ?? 'AFN')));
        if (!in_array($saleCurrency, ['AFN', 'USD'], true)) $saleCurrency = 'AFN';

        $saleExchangeRate = (float)($saleItem['exchange_rate'] ?? 1.0);
        if ($saleExchangeRate <= 0) {
            $saleExchangeRate = function_exists('getCurrentUsdRate') ? getCurrentUsdRate() : 1.0;
            if ($saleExchangeRate <= 0) $saleExchangeRate = 1.0;
        }

        $unitPrice = (float)$saleItem['selling_price'];
        $refundAmount = round($quantity * $unitPrice, 2);

        if ($saleCurrency === 'USD') {
            $amountUsd = $refundAmount;
            $amountAfn = $refundAmount * $saleExchangeRate;
        } else {
            $amountAfn = $refundAmount;
            $amountUsd = $saleExchangeRate > 0 ? $refundAmount / $saleExchangeRate : 0;
        }

        $exchangeRateId = null;
        if ($saleCurrency === 'USD' && function_exists('getCurrentUsdRateId')) {
            $exchangeRateId = getCurrentUsdRateId();
        }

        $userId = null;
        if (isset($_SESSION['user_id']) && is_numeric($_SESSION['user_id'])) {
            $userId = (int)$_SESSION['user_id'];
        }

        $insert = $pdo->prepare("
            INSERT INTO returns
            (return_type, user_id, product_id, sale_item_id, purchase_item_id,
             customer_id, supplier_id, quantity, unit_price, refund_amount,
             currency, exchange_rate_id, exchange_rate, amount_afn, amount_usd,
             reason, condition_status, status, return_date, notes, created_at, updated_at)
            VALUES
            ('customer_return', :user_id, :product_id, :sale_item_id, NULL,
             :customer_id, NULL, :quantity, :unit_price, :refund_amount,
             :currency, :exchange_rate_id, :exchange_rate, :amount_afn, :amount_usd,
             :reason, :condition_status, :status, :return_date, :notes, NOW(), NOW())
        ");
        $insert->execute([
            ':user_id' => $userId,
            ':product_id' => $productId,
            ':sale_item_id' => $saleItemId,
            ':customer_id' => $customerId,
            ':quantity' => $quantity,
            ':unit_price' => $unitPrice,
            ':refund_amount' => $refundAmount,
            ':currency' => $saleCurrency,
            ':exchange_rate_id' => $exchangeRateId,
            ':exchange_rate' => number_format($saleExchangeRate, 6, '.', ''),
            ':amount_afn' => $amountAfn,
            ':amount_usd' => $amountUsd,
            ':reason' => $reason !== '' ? $reason : null,
            ':condition_status' => $conditionStatus,
            ':status' => $status,
            ':return_date' => $returnDate,
            ':notes' => $notes !== '' ? $notes : null
        ]);

        if (in_array($status, ['approved', 'completed'], true)) {
            $balanceReduction = ($saleCurrency === 'USD') ? $amountAfn : $refundAmount;
            $pdo->prepare("UPDATE customers SET current_balance = current_balance - ? WHERE customer_id = ?")
                ->execute([$balanceReduction, $customerId]);
        }

        if (in_array($status, ['approved', 'completed'], true) && $conditionStatus === 'good') {
            $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity + ? WHERE product_id = ?")
                ->execute([$quantity, $productId]);
        }

        $pdo->commit();

        $refundDisplay = formatMoneyWithCurrency($refundAmount, $saleCurrency);
        $afnNote = ($saleCurrency === 'USD') ? ' (AFN: ' . number_format($amountAfn, 2) . ')' : '';
        redirectWithMessage('Customer Return saved. Refund: ' . $refundDisplay . $afnNote, 'success', 'customer');

    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        redirectWithMessage('Return could not be saved: ' . $ex->getMessage(), 'danger', 'customer');
    }
}

/*
|==========================================================================
|                       SUPPLIER RETURNS SECTION
|==========================================================================
*/

/*
|--------------------------------------------------------------------------
| AJAX: Get Supplier Purchased Products
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD'] === 'GET' &&
    ($_GET['action'] ?? '') === 'get_supplier_products'
) {
    $supplierId = filter_input(INPUT_GET, 'supplier_id', FILTER_VALIDATE_INT);

    if (!$supplierId || $supplierId <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid Supplier ID.']);
    }

    try {
        $supplierStmt = $pdo->prepare("
            SELECT supplier_id, supplier_name FROM suppliers
            WHERE supplier_id = ? LIMIT 1
        ");
        $supplierStmt->execute([$supplierId]);
        $supplier = $supplierStmt->fetch();

        if (!$supplier) {
            jsonResponse(['success' => false, 'message' => 'Supplier not found.']);
        }

        $stmt = $pdo->prepare("
            SELECT
                pi.purchase_item_id, pi.purchase_id, pi.product_id,
                pi.product_name, pi.quantity AS purchased_quantity,
                pi.purchase_price, pi.currency_code, pi.exchange_rate,
                p.invoice_number, p.purchase_date,
                COALESCE(
                    (
                        SELECT SUM(pr.quantity)
                        FROM purchase_returns pr
                        WHERE pr.purchase_id = pi.purchase_id
                          AND pr.product_id = pi.product_id
                    ), 0
                ) AS already_returned_quantity
            FROM purchases p
            INNER JOIN purchase_items pi ON p.purchase_id = pi.purchase_id
            WHERE p.supplier_id = ?
              AND LOWER(COALESCE(p.status, 'active')) NOT IN ('cancelled', 'deleted')
            ORDER BY p.purchase_date DESC, pi.purchase_item_id DESC
        ");
        $stmt->execute([$supplierId]);
        $rows = $stmt->fetchAll();

        $products = [];
        foreach ($rows as $row) {
            $purchasedQty = (int)$row['purchased_quantity'];
            $alreadyReturned = (int)$row['already_returned_quantity'];
            $remainingQty = $purchasedQty - $alreadyReturned;
            if ($remainingQty <= 0) continue;

            $currency = strtoupper(trim((string)($row['currency_code'] ?? 'AFN')));
            if (!in_array($currency, ['AFN', 'USD'], true)) $currency = 'AFN';
            $exchRate = (float)($row['exchange_rate'] ?? 1.0);
            if ($exchRate <= 0) $exchRate = 1.0;

            $products[] = [
                'purchase_item_id' => (int)$row['purchase_item_id'],
                'purchase_id' => (int)$row['purchase_id'],
                'product_id' => (int)$row['product_id'],
                'product_name' => $row['product_name'],
                'invoice_number' => $row['invoice_number'] ?? '',
                'purchase_date' => $row['purchase_date'] ?? '',
                'purchased_quantity' => $purchasedQty,
                'already_returned' => $alreadyReturned,
                'remaining_quantity' => $remainingQty,
                'purchase_price' => (float)$row['purchase_price'],
                'currency' => $currency,
                'exchange_rate' => $exchRate
            ];
        }

        jsonResponse(['success' => true, 'products' => $products]);

    } catch (Throwable $ex) {
        jsonResponse(['success' => false, 'message' => 'Error while fetching data.']);
    }
}

/*
|--------------------------------------------------------------------------
| ADD SUPPLIER RETURN
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_supplier_return'])) {

    $postedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['returns_csrf_token'], $postedToken)) {
        redirectWithMessage('Invalid security token.', 'danger', 'supplier');
    }

    $supplierId = filter_var($_POST['supplier_id'] ?? 0, FILTER_VALIDATE_INT);
    $purchaseItemId = filter_var($_POST['purchase_item_id'] ?? 0, FILTER_VALIDATE_INT);
    $purchaseId = filter_var($_POST['purchase_id'] ?? 0, FILTER_VALIDATE_INT);
    $productId = filter_var($_POST['product_id'] ?? 0, FILTER_VALIDATE_INT);
    $quantity = filter_var($_POST['quantity'] ?? 0, FILTER_VALIDATE_INT);
    $reason = trim($_POST['reason'] ?? '');
    $conditionStatus = strtolower(trim($_POST['condition_status'] ?? 'good'));
    $status = strtolower(trim($_POST['status'] ?? 'completed'));
    $returnDate = normalizeDateTime($_POST['return_date'] ?? '');
    $notes = trim($_POST['notes'] ?? '');

    if (!$supplierId || $supplierId <= 0) redirectWithMessage('Please select a Supplier.', 'danger', 'supplier');
    if (!$purchaseItemId || $purchaseItemId <= 0) redirectWithMessage('Please select a Purchase Product.', 'danger', 'supplier');
    if (!$productId || $productId <= 0) redirectWithMessage('Invalid Product ID.', 'danger', 'supplier');
    if (!$quantity || $quantity <= 0) redirectWithMessage('Quantity must be greater than 0.', 'danger', 'supplier');

    if (!in_array($conditionStatus, ['good', 'used', 'damaged', 'defective'], true)) {
        $conditionStatus = 'good';
    }
    if (!in_array($status, ['pending', 'approved', 'rejected', 'completed'], true)) {
        $status = 'completed';
    }
    if (!validDateTime($returnDate)) redirectWithMessage('Invalid Return Date.', 'danger', 'supplier');

    try {
        $pdo->beginTransaction();

        $piStmt = $pdo->prepare("
            SELECT pi.purchase_item_id, pi.purchase_id, pi.product_id,
                   pi.product_name, pi.quantity, pi.purchase_price,
                   pi.currency_code, pi.exchange_rate,
                   p.supplier_id, p.status AS purchase_status
            FROM purchase_items pi
            INNER JOIN purchases p ON p.purchase_id = pi.purchase_id
            WHERE pi.purchase_item_id = ?
            FOR UPDATE
        ");
        $piStmt->execute([$purchaseItemId]);
        $pi = $piStmt->fetch();

        if (!$pi) throw new Exception('Purchase Item not found.');
        if ((int)$pi['supplier_id'] !== (int)$supplierId) {
            throw new Exception('Purchase does not match the Supplier.');
        }
        if ((int)$pi['product_id'] !== (int)$productId) {
            throw new Exception('Product does not match the Purchase.');
        }
        if (in_array(strtolower((string)$pi['purchase_status']), ['cancelled', 'deleted'], true)) {
            throw new Exception('This Purchase is not allowed for return.');
        }

        $returnedQtyStmt = $pdo->prepare("
            SELECT COALESCE(SUM(quantity), 0)
            FROM purchase_returns
            WHERE purchase_id = ? AND product_id = ?
        ");
        $returnedQtyStmt->execute([(int)$pi['purchase_id'], $productId]);
        $alreadyReturned = (int)$returnedQtyStmt->fetchColumn();

        $originalQty = (int)$pi['quantity'];
        $remainingQty = $originalQty - $alreadyReturned;

        if ($remainingQty <= 0) throw new Exception('This Product has already been fully returned.');
        if ($quantity > $remainingQty) {
            throw new Exception('You can only return ' . $remainingQty . ' unit(s).');
        }

        $productStmt = $pdo->prepare("
            SELECT product_id, product_name, stock_quantity
            FROM products WHERE product_id = ?
            FOR UPDATE
        ");
        $productStmt->execute([$productId]);
        $product = $productStmt->fetch();
        if (!$product) throw new Exception('Product not found.');

        $currency = strtoupper(trim((string)($pi['currency_code'] ?? 'AFN')));
        if (!in_array($currency, ['AFN', 'USD'], true)) $currency = 'AFN';

        $exchRate = (float)($pi['exchange_rate'] ?? 1.0);
        if ($exchRate <= 0) {
            $exchRate = function_exists('getCurrentUsdRate') ? getCurrentUsdRate() : 1.0;
            if ($exchRate <= 0) $exchRate = 1.0;
        }

        $unitPrice = (float)$pi['purchase_price'];
        $refundAmount = round($quantity * $unitPrice, 2);

        if ($currency === 'USD') {
            $amountUsd = $refundAmount;
            $amountAfn = $refundAmount * $exchRate;
        } else {
            $amountAfn = $refundAmount;
            $amountUsd = $exchRate > 0 ? $refundAmount / $exchRate : 0;
        }

        $exchangeRateId = null;
        if ($currency === 'USD' && function_exists('getCurrentUsdRateId')) {
            $exchangeRateId = getCurrentUsdRateId();
        }

        $userId = null;
        if (isset($_SESSION['user_id']) && is_numeric($_SESSION['user_id'])) {
            $userId = (int)$_SESSION['user_id'];
        }

        $insert = $pdo->prepare("
            INSERT INTO purchase_returns
            (purchase_id, product_id, quantity, unit_price, refund_amount,
             currency, exchange_rate_id, exchange_rate, amount_afn, amount_usd,
             condition_status, status, return_date, reason, notes,
             created_by, created_at)
            VALUES
            (:purchase_id, :product_id, :quantity, :unit_price, :refund_amount,
             :currency, :exchange_rate_id, :exchange_rate, :amount_afn, :amount_usd,
             :condition_status, :status, :return_date, :reason, :notes,
             :created_by, NOW())
        ");
        $insert->execute([
            ':purchase_id' => (int)$pi['purchase_id'],
            ':product_id' => $productId,
            ':quantity' => $quantity,
            ':unit_price' => $unitPrice,
            ':refund_amount' => $refundAmount,
            ':currency' => $currency,
            ':exchange_rate_id' => $exchangeRateId,
            ':exchange_rate' => number_format($exchRate, 6, '.', ''),
            ':amount_afn' => $amountAfn,
            ':amount_usd' => $amountUsd,
            ':condition_status' => $conditionStatus,
            ':status' => $status,
            ':return_date' => $returnDate,
            ':reason' => $reason !== '' ? $reason : null,
            ':notes' => $notes !== '' ? $notes : null,
            ':created_by' => $userId
        ]);

        if (in_array($status, ['approved', 'completed'], true)) {
            $pdo->prepare("UPDATE products SET stock_quantity = GREATEST(0, stock_quantity - ?) WHERE product_id = ?")
                ->execute([$quantity, $productId]);
        }

        if (in_array($status, ['approved', 'completed'], true)) {
            $balanceReduction = $amountAfn;
            try {
                $pdo->prepare("
                    UPDATE suppliers
                    SET current_balance = GREATEST(0, COALESCE(current_balance, 0) - ?)
                    WHERE supplier_id = ?
                ")->execute([$balanceReduction, $supplierId]);
            } catch (Throwable $e) {
                // ignore
            }
        }

        $pdo->commit();

        $refundDisplay = formatMoneyWithCurrency($refundAmount, $currency);
        $afnNote = ($currency === 'USD') ? ' (AFN: ' . number_format($amountAfn, 2) . ')' : '';
        redirectWithMessage('Supplier Return saved. Refund: ' . $refundDisplay . $afnNote, 'success', 'supplier');

    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        redirectWithMessage('Supplier Return could not be saved: ' . $ex->getMessage(), 'danger', 'supplier');
    }
}

/*
|--------------------------------------------------------------------------
| AJAX: Get Return Details
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD'] === 'GET' &&
    ($_GET['action'] ?? '') === 'get_return_details'
) {
    $returnId = filter_input(INPUT_GET, 'return_id', FILTER_VALIDATE_INT);
    $returnSource = trim($_GET['source'] ?? 'customer');

    if (!$returnId || $returnId <= 0) {
        jsonResponse(['success' => false, 'message' => 'Invalid Return ID.']);
    }

    try {
        if ($returnSource === 'supplier') {
            $stmt = $pdo->prepare("
                SELECT
                    pr.*,
                    pr.return_id,
                    'supplier_return' AS return_type,
                    p.product_name,
                    s.supplier_name,
                    pu.invoice_number AS purchase_invoice_number,
                    pu.purchase_date
                FROM purchase_returns pr
                LEFT JOIN products p ON pr.product_id = p.product_id
                LEFT JOIN purchases pu ON pr.purchase_id = pu.purchase_id
                LEFT JOIN suppliers s ON pu.supplier_id = s.supplier_id
                WHERE pr.return_id = ?
                LIMIT 1
            ");
            $stmt->execute([$returnId]);
            $return = $stmt->fetch();
        } else {
            $stmt = $pdo->prepare("
                SELECT
                    r.*,
                    p.product_name,
                    c.customer_name,
                    c.phone AS customer_phone,
                    s.supplier_name,
                    CASE WHEN r.sale_item_id IS NOT NULL THEN s1.invoice_number ELSE NULL END AS sale_invoice_number,
                    CASE WHEN r.purchase_item_id IS NOT NULL THEN p1.invoice_number ELSE NULL END AS purchase_invoice_number,
                    s1.sale_date,
                    p1.purchase_date
                FROM returns r
                LEFT JOIN products p ON r.product_id = p.product_id
                LEFT JOIN customers c ON r.customer_id = c.customer_id
                LEFT JOIN suppliers s ON r.supplier_id = s.supplier_id
                LEFT JOIN sale_items si ON r.sale_item_id = si.sale_item_id
                LEFT JOIN sales s1 ON si.sale_id = s1.sale_id
                LEFT JOIN purchase_items pi ON r.purchase_item_id = pi.purchase_item_id
                LEFT JOIN purchases p1 ON pi.purchase_id = p1.purchase_id
                WHERE r.return_id = ?
                LIMIT 1
            ");
            $stmt->execute([$returnId]);
            $return = $stmt->fetch();
        }

        if (!$return) {
            jsonResponse(['success' => false, 'message' => 'Return not found.']);
        }

        jsonResponse(['success' => true, 'return' => $return]);

    } catch (Throwable $ex) {
        jsonResponse(['success' => false, 'message' => 'Could not load return details.']);
    }
}

/*
|==========================================================================
|                       LOAD DATA
|==========================================================================
*/

try {
    $customers = $pdo->query("
        SELECT customer_id, customer_name, phone
        FROM customers ORDER BY customer_name ASC
    ")->fetchAll();
} catch (Throwable $ex) { $customers = []; }

try {
    $suppliers = $pdo->query("
        SELECT supplier_id, supplier_name, phone
        FROM suppliers ORDER BY supplier_name ASC
    ")->fetchAll();
} catch (Throwable $ex) { $suppliers = []; }

/*
|--------------------------------------------------------------------------
| STATISTICS
|--------------------------------------------------------------------------
*/

$totalReturns = 0; $customerReturns = 0; $supplierReturns = 0;
$todayReturns = 0; $monthReturns = 0;
$totalCustomerRefund = 0; $totalSupplierRefund = 0;
$totalCustomerRefundUsd = 0; $totalSupplierRefundUsd = 0;   // ✅ new
$pendingReturns = 0; $approvedReturns = 0;

try {
    $statsStmt = $pdo->query("
        SELECT
            COUNT(*) AS total_returns,
            SUM(CASE WHEN return_type = 'customer_return' THEN 1 ELSE 0 END) AS customer_returns,
            SUM(CASE WHEN return_type = 'supplier_return' THEN 1 ELSE 0 END) AS supplier_returns,
            SUM(CASE WHEN DATE(return_date) = CURDATE() THEN 1 ELSE 0 END) AS today_returns,
            SUM(CASE WHEN YEAR(return_date) = YEAR(CURDATE())
                      AND MONTH(return_date) = MONTH(CURDATE())
                     THEN 1 ELSE 0 END) AS month_returns,
            COALESCE(SUM(
                CASE WHEN return_type = 'customer_return'
                     AND status IN ('approved', 'completed')
                    THEN
                        CASE
                            WHEN currency = 'USD' AND amount_afn > 0 THEN amount_afn
                            WHEN currency = 'USD' AND exchange_rate > 0 THEN refund_amount * exchange_rate
                            ELSE refund_amount
                        END
                    ELSE 0
                END
            ), 0) AS total_customer_refund,
            COALESCE(SUM(
                CASE WHEN return_type = 'customer_return'
                     AND status IN ('approved', 'completed')
                     AND currency = 'USD'
                    THEN refund_amount
                    ELSE 0
                END
            ), 0) AS total_customer_refund_usd,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_returns,
            SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) AS approved_returns
        FROM returns
    ");
    $stats = $statsStmt->fetch();
    if ($stats) {
        $totalReturns += (int)($stats['total_returns'] ?? 0);
        $customerReturns = (int)($stats['customer_returns'] ?? 0);
        $supplierReturns = (int)($stats['supplier_returns'] ?? 0);
        $todayReturns += (int)($stats['today_returns'] ?? 0);
        $monthReturns += (int)($stats['month_returns'] ?? 0);
        $totalCustomerRefund = (float)($stats['total_customer_refund'] ?? 0);
        $totalCustomerRefundUsd = (float)($stats['total_customer_refund_usd'] ?? 0);
        $pendingReturns = (int)($stats['pending_returns'] ?? 0);
        $approvedReturns = (int)($stats['approved_returns'] ?? 0);
    }
} catch (Throwable $ex) {}

try {
    $sStats = $pdo->query("
        SELECT
            COUNT(*) AS total_returns,
            COALESCE(SUM(
                CASE WHEN status IN ('approved', 'completed')
                    THEN
                        CASE
                            WHEN currency = 'USD' AND amount_afn > 0 THEN amount_afn
                            WHEN currency = 'USD' AND exchange_rate > 0 THEN refund_amount * exchange_rate
                            ELSE refund_amount
                        END
                    ELSE 0
                END
            ), 0) AS total_supplier_refund,
            COALESCE(SUM(
                CASE WHEN status IN ('approved', 'completed')
                     AND currency = 'USD'
                    THEN refund_amount
                    ELSE 0
                END
            ), 0) AS total_supplier_refund_usd
        FROM purchase_returns
    ")->fetch();
    if ($sStats) {
        $totalReturns += (int)($sStats['total_returns'] ?? 0);
        $totalSupplierRefund = (float)($sStats['total_supplier_refund'] ?? 0);
        $totalSupplierRefundUsd = (float)($sStats['total_supplier_refund_usd'] ?? 0);
    }
} catch (Throwable $ex) {}

$totalRefundAmount = $totalCustomerRefund + $totalSupplierRefund;
$totalRefundAmountUsd = $totalCustomerRefundUsd + $totalSupplierRefundUsd;   // ✅ new

/*
|--------------------------------------------------------------------------
| SEARCH / FILTERS
|--------------------------------------------------------------------------
*/

$search = trim($_GET['search'] ?? '');
$filterStatus = trim($_GET['status'] ?? '');
$filterCondition = trim($_GET['condition_status'] ?? '');
$filterCustomer = filter_var($_GET['customer_id'] ?? 0, FILTER_VALIDATE_INT);
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo = trim($_GET['date_to'] ?? '');

$where = [];
$params = [];

if ($search !== '') {
    $where[] = "(
        CAST(r.return_id AS CHAR) LIKE ?
        OR c.customer_name LIKE ?
        OR p.product_name LIKE ?
        OR s1.invoice_number LIKE ?
    )";
    $sv = '%' . $search . '%';
    $params[] = $sv; $params[] = $sv; $params[] = $sv; $params[] = $sv;
}
if ($filterStatus !== '') { $where[] = 'r.status = ?'; $params[] = $filterStatus; }
if ($filterCondition !== '') { $where[] = 'r.condition_status = ?'; $params[] = $filterCondition; }
if ($filterCustomer && $filterCustomer > 0) { $where[] = 'r.customer_id = ?'; $params[] = $filterCustomer; }
if ($dateFrom !== '') { $where[] = 'DATE(r.return_date) >= ?'; $params[] = $dateFrom; }
if ($dateTo !== '') { $where[] = 'DATE(r.return_date) <= ?'; $params[] = $dateTo; }

$whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

/*
|--------------------------------------------------------------------------
| LOAD CUSTOMER RETURNS
|--------------------------------------------------------------------------
*/

$customerReturnsList = [];
try {
    $sql = "
        SELECT r.return_id, r.return_type, r.quantity, r.unit_price, r.refund_amount,
               r.currency, r.exchange_rate, r.amount_afn, r.amount_usd,
               r.reason, r.condition_status, r.status, r.return_date, r.notes,
               p.product_name, c.customer_name,
               s1.invoice_number AS sale_invoice_number
        FROM returns r
        LEFT JOIN products p ON r.product_id = p.product_id
        LEFT JOIN customers c ON r.customer_id = c.customer_id
        LEFT JOIN sale_items si ON r.sale_item_id = si.sale_item_id
        LEFT JOIN sales s1 ON si.sale_id = s1.sale_id
        $whereSql
        ORDER BY r.return_id DESC
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $customerReturnsList = $stmt->fetchAll();
} catch (Throwable $ex) {
    if ($message === '') {
        $message = 'Customer Returns loading error: ' . $ex->getMessage();
        $messageType = 'danger';
    }
}

/*
|--------------------------------------------------------------------------
| LOAD SUPPLIER RETURNS
|--------------------------------------------------------------------------
*/

$supplierReturnsList = [];
try {
    $sWhere = [];
    $sParams = [];

    if ($search !== '') {
        $sWhere[] = "(
            CAST(pr.return_id AS CHAR) LIKE ?
            OR s.supplier_name LIKE ?
            OR p.product_name LIKE ?
            OR pu.invoice_number LIKE ?
        )";
        $sv = '%' . $search . '%';
        $sParams[] = $sv; $sParams[] = $sv; $sParams[] = $sv; $sParams[] = $sv;
    }
    if ($filterStatus !== '') { $sWhere[] = 'pr.status = ?'; $sParams[] = $filterStatus; }
    if ($filterCondition !== '') { $sWhere[] = 'pr.condition_status = ?'; $sParams[] = $filterCondition; }
    if ($dateFrom !== '') { $sWhere[] = 'DATE(pr.return_date) >= ?'; $sParams[] = $dateFrom; }
    if ($dateTo !== '') { $sWhere[] = 'DATE(pr.return_date) <= ?'; $sParams[] = $dateTo; }

    $sWhereSql = !empty($sWhere) ? 'WHERE ' . implode(' AND ', $sWhere) : '';

    $sql = "
        SELECT pr.return_id, pr.purchase_id, pr.product_id, pr.quantity,
               pr.unit_price, pr.refund_amount,
               pr.currency, pr.exchange_rate, pr.amount_afn, pr.amount_usd,
               pr.condition_status, pr.status, pr.return_date, pr.reason, pr.notes,
               p.product_name, s.supplier_name,
               pu.invoice_number AS purchase_invoice_number
        FROM purchase_returns pr
        LEFT JOIN products p ON pr.product_id = p.product_id
        LEFT JOIN purchases pu ON pr.purchase_id = pu.purchase_id
        LEFT JOIN suppliers s ON pu.supplier_id = s.supplier_id
        $sWhereSql
        ORDER BY pr.return_id DESC
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($sParams);
    $supplierReturnsList = $stmt->fetchAll();
} catch (Throwable $ex) {
    if ($message === '') {
        $message = 'Supplier Returns loading error: ' . $ex->getMessage();
        $messageType = 'danger';
    }
}

?>
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Returns Management</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        body { background: #f4f7fb; font-family: "Segoe UI", Tahoma, Arial, sans-serif; color: #212529; }
        .container-main { max-width: 1600px; margin: auto; }
        .page-header { background: linear-gradient(135deg, #0d6efd, #084298); color: #fff; border-radius: 18px; padding: 25px; margin-bottom: 25px; box-shadow: 0 10px 30px rgba(13, 110, 253, .20); }
        .page-header h2 { font-weight: 700; }
        .dashboard-btn { background: rgba(255,255,255,.15); border: 1px solid rgba(255,255,255,.35); color: #fff; border-radius: 10px; padding: 10px 16px; text-decoration: none; display: inline-flex; align-items: center; gap: 7px; transition: .2s; }
        .dashboard-btn:hover { background: #fff; color: #084298; }
        .rate-banner { background: linear-gradient(135deg, #0f766e, #14b8a6); color: white; padding: 15px 20px; border-radius: 12px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; }
        .rate-banner .rate-value { font-size: 20px; font-weight: bold; background: rgba(255,255,255,0.2); padding: 6px 15px; border-radius: 20px; }
        .rate-banner a { color: white; text-decoration: underline; }
        .stat-card { border: 0; border-radius: 16px; background: #fff; padding: 20px; height: 100%; box-shadow: 0 5px 20px rgba(0,0,0,.06); transition: transform .2s; }
        .stat-card:hover { transform: translateY(-3px); }
        .stat-icon { width: 48px; height: 48px; border-radius: 13px; display: flex; align-items: center; justify-content: center; font-size: 22px; margin-bottom: 12px; }
        .stat-title { color: #6c757d; font-size: 14px; font-weight: 600; }
        .stat-number { font-size: 25px; font-weight: 800; margin-top: 3px; }
        .card { border: 0; border-radius: 16px; box-shadow: 0 5px 20px rgba(0,0,0,.06); }
        .card-header { border-radius: 16px 16px 0 0 !important; padding: 16px 20px; font-weight: 700; }
        .form-label { font-weight: 600; margin-bottom: 7px; }
        .form-control, .form-select { border-radius: 10px; min-height: 44px; border-color: #dce1e7; }
        .form-control:focus, .form-select:focus { border-color: #0d6efd; box-shadow: 0 0 0 .2rem rgba(13,110,253,.12); }
        .purchase-info { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 14px; padding: 18px; }
        .info-box { background: #fff; border-radius: 10px; padding: 12px; border: 1px solid #e9ecef; }
        .info-box small { color: #6c757d; display: block; }
        .info-box strong { font-size: 20px; }
        .refund-box { background: #eef7ff; border: 1px solid #b6dcff; border-radius: 10px; padding: 10px 14px; }
        .afn-equivalent-box { background: #fef3c7; border-left: 4px solid #f59e0b; padding: 12px; border-radius: 8px; margin-top: 10px; display: none; }
        .afn-equivalent-box.show { display: block; }
        .table thead th { white-space: nowrap; font-size: 13px; background: #f8f9fa; }
        .table tbody td { vertical-align: middle; font-size: 13px; }
        .badge { padding: 7px 10px; border-radius: 8px; }
        .currency-badge { display: inline-block; padding: 5px 9px; border-radius: 20px; font-size: 12px; font-weight: bold; }
        .currency-afn { background: #dff7f1; color: #08745d; }
        .currency-usd { background: #eeeaff; color: #503db2; }
        .action-btn { width: 34px; height: 34px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; border: 0; }
        .empty-state { padding: 50px 20px; text-align: center; color: #6c757d; }
        .empty-state i { font-size: 45px; display: block; margin-bottom: 12px; }
        .modal-content { border: 0; border-radius: 16px; overflow: hidden; }
        .modal-header { background: #0d6efd; color: #fff; }
        .detail-label { color: #6c757d; font-size: 13px; font-weight: 600; }
        .detail-value { font-weight: 700; margin-top: 3px; }
        .main-tabs { background: white; padding: 10px; border-radius: 14px; margin-bottom: 20px; display: flex; gap: 10px; flex-wrap: wrap; box-shadow: 0 5px 20px rgba(0,0,0,.06); }
        .main-tab-btn { border: 0; padding: 12px 25px; border-radius: 10px; background: #eef2f6; cursor: pointer; font-weight: 700; color: #263238; transition: .2s; }
        .main-tab-btn.active { background: #0d6efd; color: white; }
        .main-tab-btn:hover { opacity: .9; }
        .main-tab-content { display: none; }
        .main-tab-content.active { display: block; }
        @media (max-width: 768px) {
            .page-header { padding: 18px; }
            .stat-number { font-size: 21px; }
            .table { min-width: 1200px; }
            .rate-banner { flex-direction: column; gap: 10px; text-align: center; }
        }
    </style>
</head>
<body>

<div class="container-fluid py-4">
<div class="container-main">

    <!-- HEADER -->
    <div class="page-header">
        <div class="d-flex justify-content-between align-items-center flex-wrap">
            <div>
                <h2 class="mb-2">
                    <i class="bi bi-arrow-return-left"></i>
                    Returns Management
                </h2>
                <p class="mb-0">
                    Manage Customer and Supplier returns, accounts, stock and refunds
                </p>
            </div>
            <a href="admin_dashboard.php" class="dashboard-btn">
                <i class="bi bi-arrow-left"></i>
                Back to Dashboard
            </a>
        </div>
    </div>

    <!-- USD Rate Banner -->
    <?php if ($current_usd_rate > 0): ?>
        <div class="rate-banner">
            <div>
                <i class="bi bi-currency-dollar"></i>
                <strong>Current USD Rate:</strong>
            </div>
            <div class="rate-value">
                1 USD = <?php echo number_format($current_usd_rate, 2); ?> AFN
            </div>
            <a href="exchange_rates_management.php">
                <i class="bi bi-pencil"></i> Change Rate
            </a>
        </div>
    <?php else: ?>
        <div class="alert alert-danger">
            <i class="bi bi-exclamation-triangle"></i>
            The USD rate has not been set.
            <a href="exchange_rates_management.php" class="alert-link">Exchange Rates</a>
            section: please add a rate.
        </div>
    <?php endif; ?>

    <!-- MESSAGE -->
    <?php if ($message !== ''): ?>
        <div class="alert alert-<?php echo e($messageType); ?> alert-dismissible fade show" role="alert">
            <i class="bi bi-info-circle"></i>
            <?php echo e($message); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- STATISTICS -->
    <div class="row g-3 mb-4">

        <div class="col-6 col-md-3 col-xl">
            <div class="stat-card">
                <div class="stat-icon bg-primary-subtle text-primary"><i class="bi bi-arrow-repeat"></i></div>
                <div class="stat-title">Total Returns</div>
                <div class="stat-number"><?php echo number_format($totalReturns); ?></div>
            </div>
        </div>

        <div class="col-6 col-md-3 col-xl">
            <div class="stat-card">
                <div class="stat-icon bg-info-subtle text-info"><i class="bi bi-person-arrow-down"></i></div>
                <div class="stat-title">Customer Returns</div>
                <div class="stat-number"><?php echo number_format($customerReturns); ?></div>
            </div>
        </div>

        <div class="col-6 col-md-3 col-xl">
            <div class="stat-card">
                <div class="stat-icon bg-warning-subtle text-warning"><i class="bi bi-truck"></i></div>
                <div class="stat-title">Supplier Returns</div>
                <div class="stat-number"><?php echo number_format($supplierReturns); ?></div>
            </div>
        </div>

        <div class="col-6 col-md-3 col-xl">
            <div class="stat-card">
                <div class="stat-icon bg-success-subtle text-success"><i class="bi bi-calendar-day"></i></div>
                <div class="stat-title">Today's Returns</div>
                <div class="stat-number"><?php echo number_format($todayReturns); ?></div>
            </div>
        </div>

        <!-- ✅ Total Refund (AFN) -->
        <div class="col-6 col-md-3 col-xl">
            <div class="stat-card">
                <div class="stat-icon bg-danger-subtle text-danger"><i class="bi bi-cash-stack"></i></div>
                <div class="stat-title">Total Refund (AFN)</div>
                <div class="stat-number">
                    <?php echo number_format($totalRefundAmount, 2); ?>
                    <small class="fs-6">AFN</small>
                </div>
            </div>
        </div>

        <!-- ✅ Total Refund (USD) — new -->
        <?php if ($totalRefundAmountUsd > 0): ?>
        <div class="col-6 col-md-3 col-xl">
            <div class="stat-card">
                <div class="stat-icon bg-info-subtle text-info"><i class="bi bi-currency-dollar"></i></div>
                <div class="stat-title">Total Refund (USD)</div>
                <div class="stat-number">
                    $<?php echo number_format($totalRefundAmountUsd, 2); ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <div class="col-6 col-md-3 col-xl">
            <div class="stat-card">
                <div class="stat-icon bg-secondary-subtle text-secondary"><i class="bi bi-calendar-month"></i></div>
                <div class="stat-title">This Month's Returns</div>
                <div class="stat-number"><?php echo number_format($monthReturns); ?></div>
            </div>
        </div>

        <div class="col-6 col-md-3 col-xl">
            <div class="stat-card">
                <div class="stat-icon bg-warning-subtle text-warning"><i class="bi bi-hourglass-split"></i></div>
                <div class="stat-title">Pending</div>
                <div class="stat-number"><?php echo number_format($pendingReturns); ?></div>
            </div>
        </div>

        <div class="col-6 col-md-3 col-xl">
            <div class="stat-card">
                <div class="stat-icon bg-primary-subtle text-primary"><i class="bi bi-check-circle"></i></div>
                <div class="stat-title">Approved</div>
                <div class="stat-number"><?php echo number_format($approvedReturns); ?></div>
            </div>
        </div>

    </div>

    <!-- MAIN TABS -->
    <div class="main-tabs">
        <button type="button" class="main-tab-btn <?php echo $activeTab === 'customer' ? 'active' : ''; ?>"
                onclick="switchMainTab('customer', this)">
            <i class="bi bi-person-arrow-down"></i> Customer Returns
        </button>
        <button type="button" class="main-tab-btn <?php echo $activeTab === 'supplier' ? 'active' : ''; ?>"
                onclick="switchMainTab('supplier', this)">
            <i class="bi bi-truck"></i> Supplier Returns
        </button>
    </div>

    <!-- TAB 1: CUSTOMER RETURNS -->
    <div id="tab-customer" class="main-tab-content <?php echo $activeTab === 'customer' ? 'active' : ''; ?>">

        <div class="card mb-4">
            <div class="card-header bg-primary text-white">
                <i class="bi bi-plus-circle"></i>
                Register New Customer Return
            </div>
            <div class="card-body p-4">
                <form method="POST" id="customerReturnForm" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                    <input type="hidden" name="return_type" value="customer_return">
                    <input type="hidden" name="product_id" id="c_product_id" value="">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Customer <span class="text-danger">*</span></label>
                            <select name="customer_id" id="c_customer_id" class="form-select" required>
                                <option value="">Select Customer</option>
                                <?php foreach ($customers as $customer): ?>
                                    <option value="<?php echo (int)$customer['customer_id']; ?>">
                                        <?php echo e($customer['customer_name']); ?>
                                        <?php if (!empty($customer['phone'])): ?> - <?php echo e($customer['phone']); ?><?php endif; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">Original Sale / Product <span class="text-danger">*</span></label>
                            <select name="sale_item_id" id="c_sale_item_id" class="form-select" disabled required>
                                <option value="">Select a Customer first</option>
                            </select>
                        </div>

                        <div class="col-12">
                            <div id="c_purchaseInfo" class="purchase-info d-none">
                                <div class="row g-3">
                                    <div class="col-6 col-md-3">
                                        <div class="info-box"><small>Original Quantity</small><strong id="c_soldQuantity">0</strong></div>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <div class="info-box"><small>Previously Returned</small><strong id="c_alreadyReturned">0</strong></div>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <div class="info-box"><small>Max Returnable</small><strong id="c_remainingQuantity" class="text-success">0</strong></div>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <div class="info-box"><small>Invoice</small><strong id="c_invoiceNumber" class="fs-6">-</strong></div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">Return Date</label>
                            <input type="datetime-local" name="return_date" class="form-control"
                                   value="<?php echo date('Y-m-d\TH:i'); ?>" required>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">Return Quantity <span class="text-danger">*</span></label>
                            <input type="number" name="quantity" id="c_quantity" class="form-control"
                                   min="1" step="1" value="1" disabled required>
                            <small class="text-muted" id="c_quantityHelp">Select a Product first.</small>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">Unit Price</label>
                            <input type="text" id="c_unit_price" class="form-control" value="0.00" readonly tabindex="-1">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">Refund Amount</label>
                            <div class="refund-box">
                                <input type="text" id="c_refundPreview" class="form-control border-0 bg-transparent fw-bold"
                                       value="0.00 AFN" readonly>
                            </div>
                        </div>

                        <div class="col-12">
                            <div id="c_afnEquivalentBox" class="afn-equivalent-box">
                                <i class="bi bi-calculator"></i>
                                <strong>AFN Equivalent:</strong>
                                <span id="c_afnEquivalentText" style="font-size:18px; font-weight:bold; color:#0f766e;">0.00 AFN</span>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">Product Condition</label>
                            <select name="condition_status" class="form-select">
                                <option value="good">Good</option>
                                <option value="used">Used</option>
                                <option value="damaged">Damaged</option>
                                <option value="defective">Defective</option>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">Return Status</label>
                            <select name="status" class="form-select">
                                <option value="completed">Completed</option>
                                <option value="approved">Approved</option>
                                <option value="pending">Pending</option>
                                <option value="rejected">Rejected</option>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">Return Reason</label>
                            <input type="text" name="reason" class="form-control" maxlength="255" placeholder="Return reason">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">Notes</label>
                            <input type="text" name="notes" class="form-control" maxlength="255" placeholder="Additional information">
                        </div>

                        <div class="col-12">
                            <button type="submit" name="add_return" id="c_saveReturnBtn"
                                    class="btn btn-primary px-4" disabled>
                                <i class="bi bi-arrow-return-left"></i>
                                Save Customer Return
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
                <span><i class="bi bi-clock-history"></i> Customer Returns History</span>
                <span class="badge bg-light text-dark"><?php echo number_format(count($customerReturnsList)); ?> Records</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-bordered mb-0">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Customer</th>
                                <th>Product</th>
                                <th>Invoice</th>
                                <th>Quantity</th>
                                <th>Unit Price</th>
                                <th>Amount</th>
                                <th>AFN Equivalent</th>
                                <th>Condition</th>
                                <th>Status</th>
                                <th>Date</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!empty($customerReturnsList)): ?>
                            <?php foreach ($customerReturnsList as $return): ?>
                                <?php
                                $rowCurrency = strtoupper($return['currency'] ?? 'AFN');
                                $rowClass = $rowCurrency === 'USD' ? 'currency-usd' : 'currency-afn';
                                ?>
                                <tr>
                                    <td><strong>#<?php echo (int)$return['return_id']; ?></strong></td>
                                    <td><?php echo e($return['customer_name'] ?? '-'); ?></td>
                                    <td><?php echo e($return['product_name'] ?? '-'); ?></td>
                                    <td><?php echo e($return['sale_invoice_number'] ?? '-'); ?></td>
                                    <td><?php echo number_format((int)$return['quantity']); ?></td>
                                    <td><?php echo number_format((float)$return['unit_price'], 2); ?></td>
                                    <td>
                                        <strong><?php echo number_format((float)$return['refund_amount'], 2); ?></strong>
                                        <span class="currency-badge <?php echo $rowClass; ?>"><?php echo $rowCurrency; ?></span>
                                    </td>
                                    <td>
                                        <?php if ($rowCurrency === 'USD' && !empty($return['amount_afn'])): ?>
                                            <strong style="color:#0f766e;"><?php echo number_format((float)$return['amount_afn'], 2); ?> AFN</strong>
                                        <?php else: ?>
                                            <span style="color:#999;">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge bg-secondary"><?php echo e(conditionLabel($return['condition_status'])); ?></span></td>
                                    <td><span class="badge <?php echo statusBadge($return['status']); ?>"><?php echo e(statusLabel($return['status'])); ?></span></td>
                                    <td><?php echo e($return['return_date']); ?></td>
                                    <td>
                                        <button type="button" class="btn btn-info text-white action-btn view-return"
                                                data-id="<?php echo (int)$return['return_id']; ?>"
                                                data-source="customer" title="View">
                                            <i class="bi bi-eye"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="12" class="empty-state">
                                    <i class="bi bi-inbox"></i>
                                    <strong>No Customer Returns found</strong>
                                </td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </div>

    <!-- TAB 2: SUPPLIER RETURNS -->
    <div id="tab-supplier" class="main-tab-content <?php echo $activeTab === 'supplier' ? 'active' : ''; ?>">

        <div class="card mb-4">
            <div class="card-header bg-warning text-dark">
                <i class="bi bi-truck"></i>
                Register New Supplier Return
            </div>
            <div class="card-body p-4">
                <form method="POST" id="supplierReturnForm" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                    <input type="hidden" name="return_type" value="supplier_return">
                    <input type="hidden" name="product_id" id="s_product_id" value="">
                    <input type="hidden" name="purchase_id" id="s_purchase_id" value="">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Supplier <span class="text-danger">*</span></label>
                            <select name="supplier_id" id="s_supplier_id" class="form-select" required>
                                <option value="">Select Supplier</option>
                                <?php foreach ($suppliers as $supplier): ?>
                                    <option value="<?php echo (int)$supplier['supplier_id']; ?>">
                                        <?php echo e($supplier['supplier_name']); ?>
                                        <?php if (!empty($supplier['phone'])): ?> - <?php echo e($supplier['phone']); ?><?php endif; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">Original Purchase / Product <span class="text-danger">*</span></label>
                            <select name="purchase_item_id" id="s_purchase_item_id" class="form-select" disabled required>
                                <option value="">Select a Supplier first</option>
                            </select>
                        </div>

                        <div class="col-12">
                            <div id="s_purchaseInfo" class="purchase-info d-none">
                                <div class="row g-3">
                                    <div class="col-6 col-md-3">
                                        <div class="info-box"><small>Original Quantity</small><strong id="s_purchasedQuantity">0</strong></div>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <div class="info-box"><small>Previously Returned</small><strong id="s_alreadyReturned">0</strong></div>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <div class="info-box"><small>Max Returnable</small><strong id="s_remainingQuantity" class="text-success">0</strong></div>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <div class="info-box"><small>Invoice</small><strong id="s_invoiceNumber" class="fs-6">-</strong></div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">Return Date</label>
                            <input type="datetime-local" name="return_date" class="form-control"
                                   value="<?php echo date('Y-m-d\TH:i'); ?>" required>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">Return Quantity <span class="text-danger">*</span></label>
                            <input type="number" name="quantity" id="s_quantity" class="form-control"
                                   min="1" step="1" value="1" disabled required>
                            <small class="text-muted" id="s_quantityHelp">Select a Product first.</small>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">Unit Price</label>
                            <input type="text" id="s_unit_price" class="form-control" value="0.00" readonly tabindex="-1">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">Refund Amount</label>
                            <div class="refund-box">
                                <input type="text" id="s_refundPreview" class="form-control border-0 bg-transparent fw-bold"
                                       value="0.00 AFN" readonly>
                            </div>
                        </div>

                        <div class="col-12">
                            <div id="s_afnEquivalentBox" class="afn-equivalent-box">
                                <i class="bi bi-calculator"></i>
                                <strong>AFN Equivalent:</strong>
                                <span id="s_afnEquivalentText" style="font-size:18px; font-weight:bold; color:#0f766e;">0.00 AFN</span>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">Product Condition</label>
                            <select name="condition_status" class="form-select">
                                <option value="good">Good</option>
                                <option value="used">Used</option>
                                <option value="damaged">Damaged</option>
                                <option value="defective">Defective</option>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label">Return Status</label>
                            <select name="status" class="form-select">
                                <option value="completed">Completed</option>
                                <option value="approved">Approved</option>
                                <option value="pending">Pending</option>
                                <option value="rejected">Rejected</option>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">Return Reason</label>
                            <input type="text" name="reason" class="form-control" maxlength="255" placeholder="Return reason">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">Notes</label>
                            <input type="text" name="notes" class="form-control" maxlength="255" placeholder="Additional information">
                        </div>

                        <div class="col-12">
                            <button type="submit" name="add_supplier_return" id="s_saveReturnBtn"
                                    class="btn btn-warning px-4" disabled>
                                <i class="bi bi-truck"></i>
                                Save Supplier Return
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
                <span><i class="bi bi-clock-history"></i> Supplier Returns History</span>
                <span class="badge bg-light text-dark"><?php echo number_format(count($supplierReturnsList)); ?> Records</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-bordered mb-0">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Supplier</th>
                                <th>Product</th>
                                <th>Invoice</th>
                                <th>Quantity</th>
                                <th>Unit Price</th>
                                <th>Amount</th>
                                <th>AFN Equivalent</th>
                                <th>Condition</th>
                                <th>Status</th>
                                <th>Date</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!empty($supplierReturnsList)): ?>
                            <?php foreach ($supplierReturnsList as $sr): ?>
                                <?php
                                $srCurrency = strtoupper($sr['currency'] ?? 'AFN');
                                $srClass = $srCurrency === 'USD' ? 'currency-usd' : 'currency-afn';
                                ?>
                                <tr>
                                    <td><strong>#<?php echo (int)$sr['return_id']; ?></strong></td>
                                    <td><?php echo e($sr['supplier_name'] ?? '-'); ?></td>
                                    <td><?php echo e($sr['product_name'] ?? '-'); ?></td>
                                    <td><?php echo e($sr['purchase_invoice_number'] ?? '-'); ?></td>
                                    <td><?php echo number_format((int)$sr['quantity']); ?></td>
                                    <td><?php echo number_format((float)($sr['unit_price'] ?? 0), 2); ?></td>
                                    <td>
                                        <strong><?php echo number_format((float)($sr['refund_amount'] ?? 0), 2); ?></strong>
                                        <span class="currency-badge <?php echo $srClass; ?>"><?php echo $srCurrency; ?></span>
                                    </td>
                                    <td>
                                        <?php if ($srCurrency === 'USD' && !empty($sr['amount_afn'])): ?>
                                            <strong style="color:#0f766e;"><?php echo number_format((float)$sr['amount_afn'], 2); ?> AFN</strong>
                                        <?php else: ?>
                                            <span style="color:#999;">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge bg-secondary"><?php echo e(conditionLabel($sr['condition_status'] ?? 'good')); ?></span></td>
                                    <td><span class="badge <?php echo statusBadge($sr['status'] ?? 'completed'); ?>"><?php echo e(statusLabel($sr['status'] ?? 'completed')); ?></span></td>
                                    <td><?php echo e($sr['return_date']); ?></td>
                                    <td>
                                        <button type="button" class="btn btn-info text-white action-btn view-return"
                                                data-id="<?php echo (int)$sr['return_id']; ?>"
                                                data-source="supplier" title="View">
                                            <i class="bi bi-eye"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="12" class="empty-state">
                                    <i class="bi bi-inbox"></i>
                                    <strong>No Supplier Returns found</strong>
                                </td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </div>

</div>
</div>

<!-- VIEW RETURN MODAL -->
<div class="modal fade" id="viewReturnModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-eye"></i> Return Details</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="returnDetailsLoading" class="text-center py-5">
                    <div class="spinner-border text-primary"></div>
                    <div class="mt-2">Loading data...</div>
                </div>
                <div id="returnDetailsContent" class="d-none">
                    <div class="row g-3">
                        <div class="col-md-4"><div class="detail-label">Return ID</div><div class="detail-value" id="detailReturnId"></div></div>
                        <div class="col-md-4"><div class="detail-label">Return Type</div><div class="detail-value" id="detailReturnType"></div></div>
                        <div class="col-md-4"><div class="detail-label">Status</div><div class="detail-value" id="detailStatus"></div></div>
                        <div class="col-md-6"><div class="detail-label">Customer / Supplier</div><div class="detail-value" id="detailPerson"></div></div>
                        <div class="col-md-6"><div class="detail-label">Product</div><div class="detail-value" id="detailProduct"></div></div>
                        <div class="col-md-6"><div class="detail-label">Original Invoice</div><div class="detail-value" id="detailInvoice"></div></div>
                        <div class="col-md-6"><div class="detail-label">Original Date</div><div class="detail-value" id="detailOriginalDate"></div></div>
                        <div class="col-md-4"><div class="detail-label">Quantity</div><div class="detail-value" id="detailQuantity"></div></div>
                        <div class="col-md-4"><div class="detail-label">Unit Price</div><div class="detail-value" id="detailUnitPrice"></div></div>
                        <div class="col-md-4"><div class="detail-label">Currency</div><div class="detail-value" id="detailCurrency"></div></div>
                        <div class="col-md-6"><div class="detail-label">Refund Amount</div><div class="detail-value text-primary" id="detailAmount"></div></div>
                        <div class="col-md-6"><div class="detail-label">AFN Equivalent</div><div class="detail-value text-success" id="detailAmountAfn"></div></div>
                        <div class="col-md-6"><div class="detail-label">Condition</div><div class="detail-value" id="detailCondition"></div></div>
                        <div class="col-md-6"><div class="detail-label">Return Date</div><div class="detail-value" id="detailReturnDate"></div></div>
                        <div class="col-md-6"><div class="detail-label">Reason</div><div class="detail-value" id="detailReason"></div></div>
                        <div class="col-md-6"><div class="detail-label">Exchange Rate</div><div class="detail-value" id="detailRate"></div></div>
                        <div class="col-12"><div class="detail-label">Notes</div><div class="detail-value" id="detailNotes"></div></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-primary" onclick="window.print()">
                    <i class="bi bi-printer"></i> Print
                </button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
const currentUsdRate = <?php echo (float)$current_usd_rate; ?>;

function switchMainTab(tab, btn) {
    document.querySelectorAll('.main-tab-content').forEach(c => c.classList.remove('active'));
    document.querySelectorAll('.main-tab-btn').forEach(b => b.classList.remove('active'));
    const el = document.getElementById('tab-' + tab);
    if (el) el.classList.add('active');
    if (btn) btn.classList.add('active');
}

/* CUSTOMER RETURNS LOGIC */
const cCustomer = document.getElementById('c_customer_id');
const cProductSel = document.getElementById('c_sale_item_id');
const cProductId = document.getElementById('c_product_id');
const cQty = document.getElementById('c_quantity');
const cUnitPrice = document.getElementById('c_unit_price');
const cRefund = document.getElementById('c_refundPreview');
const cSaveBtn = document.getElementById('c_saveReturnBtn');
const cPurchaseInfo = document.getElementById('c_purchaseInfo');
const cSoldQty = document.getElementById('c_soldQuantity');
const cAlreadyRet = document.getElementById('c_alreadyReturned');
const cRemainingQty = document.getElementById('c_remainingQuantity');
const cInvoiceNum = document.getElementById('c_invoiceNumber');
const cQtyHelp = document.getElementById('c_quantityHelp');
const cForm = document.getElementById('customerReturnForm');
const cAfnBox = document.getElementById('c_afnEquivalentBox');
const cAfnText = document.getElementById('c_afnEquivalentText');

let cProducts = [];
let cCurrent = null;

function cReset() {
    cProductSel.innerHTML = '<option value="">Select a Customer first</option>';
    cProductSel.disabled = true;
    cProductId.value = '';
    cQty.value = 1;
    cQty.disabled = true;
    cQty.removeAttribute('max');
    cUnitPrice.value = '0.00';
    cRefund.value = '0.00 AFN';
    cSoldQty.textContent = '0';
    cAlreadyRet.textContent = '0';
    cRemainingQty.textContent = '0';
    cInvoiceNum.textContent = '-';
    cPurchaseInfo.classList.add('d-none');
    cSaveBtn.disabled = true;
    cQtyHelp.textContent = 'Select a Product first.';
    cAfnBox.classList.remove('show');
    cProducts = [];
    cCurrent = null;
}

cCustomer.addEventListener('change', function() {
    const id = parseInt(this.value || 0, 10);
    cReset();
    if (id <= 0) return;
    cProductSel.disabled = true;
    cProductSel.innerHTML = '<option value="">Loading data...</option>';

    fetch('returns_management.php?action=get_customer_products&customer_id=' + encodeURIComponent(id))
    .then(r => r.json())
    .then(data => {
        if (!data.success) {
            cProductSel.innerHTML = '<option value="">Error</option>';
            alert(data.message || 'Failed to load products.');
            return;
        }
        cProducts = Array.isArray(data.products) ? data.products : [];
        cProductSel.innerHTML = '<option value="">Select Original Sale / Product</option>';
        if (cProducts.length === 0) {
            cProductSel.innerHTML = '<option value="">No returnable products</option>';
            return;
        }
        cProducts.forEach(p => {
            const o = document.createElement('option');
            o.value = p.sale_item_id;
            const curr = (p.currency || 'AFN').toUpperCase();
            o.textContent = p.product_name
                + ' | Invoice: ' + (p.invoice_number || '-')
                + ' | Sold: ' + p.sold_quantity
                + ' | Max: ' + p.remaining_quantity
                + ' | Price: ' + Number(p.selling_price).toFixed(2) + ' ' + curr;
            cProductSel.appendChild(o);
        });
        cProductSel.disabled = false;
    })
    .catch(err => {
        cProductSel.innerHTML = '<option value="">Error</option>';
        alert('Failed to load products.');
    });
});

cProductSel.addEventListener('change', function() {
    const id = parseInt(this.value || 0, 10);
    const p = cProducts.find(x => parseInt(x.sale_item_id, 10) === id);
    if (!p) {
        cProductId.value = '';
        cQty.disabled = true;
        cUnitPrice.value = '0.00';
        cRefund.value = '0.00 AFN';
        cPurchaseInfo.classList.add('d-none');
        cSaveBtn.disabled = true;
        cAfnBox.classList.remove('show');
        cCurrent = null;
        return;
    }
    cCurrent = p;
    cProductId.value = p.product_id;
    cQty.disabled = false;
    cQty.min = 1;
    cQty.max = p.remaining_quantity;
    cQty.value = 1;
    cUnitPrice.value = Number(p.selling_price).toFixed(2);
    cSoldQty.textContent = p.sold_quantity;
    cAlreadyRet.textContent = p.already_returned;
    cRemainingQty.textContent = p.remaining_quantity;
    cInvoiceNum.textContent = p.invoice_number || '-';
    cQtyHelp.textContent = 'Max returnable: ' + p.remaining_quantity;
    cPurchaseInfo.classList.remove('d-none');
    cSaveBtn.disabled = false;
    cCalc();
});

function cCalc() {
    const q = parseInt(cQty.value || 0, 10);
    const price = parseFloat(cUnitPrice.value || 0);
    if (!Number.isFinite(q) || !Number.isFinite(price)) {
        cRefund.value = '0.00 AFN';
        cAfnBox.classList.remove('show');
        return;
    }
    const refund = q * price;
    const curr = (cCurrent && cCurrent.currency) ? cCurrent.currency.toUpperCase() : 'AFN';
    if (curr === 'USD') {
        cRefund.value = '$' + refund.toFixed(2);
        if (currentUsdRate > 0) {
            cAfnBox.classList.add('show');
            cAfnText.textContent = (refund * currentUsdRate).toFixed(2) + ' AFN';
        }
    } else {
        cRefund.value = refund.toFixed(2) + ' AFN';
        cAfnBox.classList.remove('show');
    }
}

cQty.addEventListener('input', function() {
    if (!cCurrent) return;
    let q = parseInt(cQty.value || 0, 10);
    const max = parseInt(cCurrent.remaining_quantity, 10);
    if (!Number.isFinite(q) || q < 1) q = 1;
    if (q > max) { q = max; cQtyHelp.textContent = 'Max: ' + max; }
    else cQtyHelp.textContent = 'Max returnable: ' + max;
    cQty.value = q;
    cCalc();
});

cForm.addEventListener('submit', function(ev) {
    if (!cCurrent) { ev.preventDefault(); alert('Please select a Product.'); return; }
    const q = parseInt(cQty.value || 0, 10);
    if (q <= 0) { ev.preventDefault(); alert('Invalid quantity.'); return; }
    if (!confirm('Save Customer Return?')) { ev.preventDefault(); return; }
    cSaveBtn.disabled = true;
    cSaveBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving...';
});

cReset();

/* SUPPLIER RETURNS LOGIC */
const sSupplier = document.getElementById('s_supplier_id');
const sProductSel = document.getElementById('s_purchase_item_id');
const sProductId = document.getElementById('s_product_id');
const sPurchaseId = document.getElementById('s_purchase_id');
const sQty = document.getElementById('s_quantity');
const sUnitPrice = document.getElementById('s_unit_price');
const sRefund = document.getElementById('s_refundPreview');
const sSaveBtn = document.getElementById('s_saveReturnBtn');
const sPurchaseInfo = document.getElementById('s_purchaseInfo');
const sPurchasedQty = document.getElementById('s_purchasedQuantity');
const sAlreadyRet = document.getElementById('s_alreadyReturned');
const sRemainingQty = document.getElementById('s_remainingQuantity');
const sInvoiceNum = document.getElementById('s_invoiceNumber');
const sQtyHelp = document.getElementById('s_quantityHelp');
const sForm = document.getElementById('supplierReturnForm');
const sAfnBox = document.getElementById('s_afnEquivalentBox');
const sAfnText = document.getElementById('s_afnEquivalentText');

let sProducts = [];
let sCurrent = null;

function sReset() {
    sProductSel.innerHTML = '<option value="">Select a Supplier first</option>';
    sProductSel.disabled = true;
    sProductId.value = '';
    sPurchaseId.value = '';
    sQty.value = 1;
    sQty.disabled = true;
    sQty.removeAttribute('max');
    sUnitPrice.value = '0.00';
    sRefund.value = '0.00 AFN';
    sPurchasedQty.textContent = '0';
    sAlreadyRet.textContent = '0';
    sRemainingQty.textContent = '0';
    sInvoiceNum.textContent = '-';
    sPurchaseInfo.classList.add('d-none');
    sSaveBtn.disabled = true;
    sQtyHelp.textContent = 'Select a Product first.';
    sAfnBox.classList.remove('show');
    sProducts = [];
    sCurrent = null;
}

sSupplier.addEventListener('change', function() {
    const id = parseInt(this.value || 0, 10);
    sReset();
    if (id <= 0) return;
    sProductSel.disabled = true;
    sProductSel.innerHTML = '<option value="">Loading data...</option>';

    fetch('returns_management.php?action=get_supplier_products&supplier_id=' + encodeURIComponent(id))
    .then(r => r.json())
    .then(data => {
        if (!data.success) {
            sProductSel.innerHTML = '<option value="">Error</option>';
            alert(data.message || 'Failed to load products.');
            return;
        }
        sProducts = Array.isArray(data.products) ? data.products : [];
        sProductSel.innerHTML = '<option value="">Select Original Purchase / Product</option>';
        if (sProducts.length === 0) {
            sProductSel.innerHTML = '<option value="">No returnable products</option>';
            return;
        }
        sProducts.forEach(p => {
            const o = document.createElement('option');
            o.value = p.purchase_item_id;
            const curr = (p.currency || 'AFN').toUpperCase();
            o.textContent = p.product_name
                + ' | Invoice: ' + (p.invoice_number || '-')
                + ' | Purchased: ' + p.purchased_quantity
                + ' | Max: ' + p.remaining_quantity
                + ' | Price: ' + Number(p.purchase_price).toFixed(2) + ' ' + curr;
            sProductSel.appendChild(o);
        });
        sProductSel.disabled = false;
    })
    .catch(err => {
        sProductSel.innerHTML = '<option value="">Error</option>';
        alert('Failed to load products.');
    });
});

sProductSel.addEventListener('change', function() {
    const id = parseInt(this.value || 0, 10);
    const p = sProducts.find(x => parseInt(x.purchase_item_id, 10) === id);
    if (!p) {
        sProductId.value = '';
        sPurchaseId.value = '';
        sQty.disabled = true;
        sUnitPrice.value = '0.00';
        sRefund.value = '0.00 AFN';
        sPurchaseInfo.classList.add('d-none');
        sSaveBtn.disabled = true;
        sAfnBox.classList.remove('show');
        sCurrent = null;
        return;
    }
    sCurrent = p;
    sProductId.value = p.product_id;
    sPurchaseId.value = p.purchase_id;
    sQty.disabled = false;
    sQty.min = 1;
    sQty.max = p.remaining_quantity;
    sQty.value = 1;
    sUnitPrice.value = Number(p.purchase_price).toFixed(2);
    sPurchasedQty.textContent = p.purchased_quantity;
    sAlreadyRet.textContent = p.already_returned;
    sRemainingQty.textContent = p.remaining_quantity;
    sInvoiceNum.textContent = p.invoice_number || '-';
    sQtyHelp.textContent = 'Max returnable: ' + p.remaining_quantity;
    sPurchaseInfo.classList.remove('d-none');
    sSaveBtn.disabled = false;
    sCalc();
});

function sCalc() {
    const q = parseInt(sQty.value || 0, 10);
    const price = parseFloat(sUnitPrice.value || 0);
    if (!Number.isFinite(q) || !Number.isFinite(price)) {
        sRefund.value = '0.00 AFN';
        sAfnBox.classList.remove('show');
        return;
    }
    const refund = q * price;
    const curr = (sCurrent && sCurrent.currency) ? sCurrent.currency.toUpperCase() : 'AFN';
    if (curr === 'USD') {
        sRefund.value = '$' + refund.toFixed(2);
        if (currentUsdRate > 0) {
            sAfnBox.classList.add('show');
            sAfnText.textContent = (refund * currentUsdRate).toFixed(2) + ' AFN';
        }
    } else {
        sRefund.value = refund.toFixed(2) + ' AFN';
        sAfnBox.classList.remove('show');
    }
}

sQty.addEventListener('input', function() {
    if (!sCurrent) return;
    let q = parseInt(sQty.value || 0, 10);
    const max = parseInt(sCurrent.remaining_quantity, 10);
    if (!Number.isFinite(q) || q < 1) q = 1;
    if (q > max) { q = max; sQtyHelp.textContent = 'Max: ' + max; }
    else sQtyHelp.textContent = 'Max returnable: ' + max;
    sQty.value = q;
    sCalc();
});

sForm.addEventListener('submit', function(ev) {
    if (!sCurrent) { ev.preventDefault(); alert('Please select a Product.'); return; }
    const q = parseInt(sQty.value || 0, 10);
    if (q <= 0) { ev.preventDefault(); alert('Invalid quantity.'); return; }
    if (!confirm('Save Supplier Return?')) { ev.preventDefault(); return; }
    sSaveBtn.disabled = true;
    sSaveBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving...';
});

sReset();

/* VIEW RETURN MODAL */
const viewModal = new bootstrap.Modal(document.getElementById('viewReturnModal'));

document.querySelectorAll('.view-return').forEach(function(btn) {
    btn.addEventListener('click', function() {
        const id = parseInt(this.dataset.id || 0, 10);
        const source = this.dataset.source || 'customer';
        if (id <= 0) return;

        document.getElementById('returnDetailsLoading').classList.remove('d-none');
        document.getElementById('returnDetailsContent').classList.add('d-none');
        viewModal.show();

        fetch('returns_management.php?action=get_return_details&return_id=' + encodeURIComponent(id) + '&source=' + encodeURIComponent(source))
        .then(r => r.json())
        .then(data => {
            if (!data.success) throw new Error(data.message || 'Details not found.');
            const r = data.return;
            const currency = (r.currency || 'AFN').toUpperCase();
            const exchRate = parseFloat(r.exchange_rate || 0);

            document.getElementById('detailReturnId').textContent = '#' + r.return_id;
            document.getElementById('detailReturnType').textContent =
                r.return_type === 'supplier_return' ? 'Supplier Return' : 'Customer Return';
            document.getElementById('detailStatus').textContent = statusText(r.status);
            document.getElementById('detailPerson').textContent =
                r.return_type === 'supplier_return'
                    ? (r.supplier_name || '-')
                    : (r.customer_name || '-');
            document.getElementById('detailProduct').textContent = r.product_name || '-';
            document.getElementById('detailInvoice').textContent =
                r.sale_invoice_number || r.purchase_invoice_number || '-';
            document.getElementById('detailOriginalDate').textContent =
                r.sale_date || r.purchase_date || '-';
            document.getElementById('detailQuantity').textContent = r.quantity || '0';
            document.getElementById('detailUnitPrice').textContent =
                Number(r.unit_price || 0).toFixed(2) + ' ' + currency;
            document.getElementById('detailCurrency').textContent = currency;
            document.getElementById('detailAmount').textContent =
                Number(r.refund_amount || 0).toFixed(2) + ' ' + currency;

            let afnVal = 0;
            if (currency === 'USD') {
                if (r.amount_afn && parseFloat(r.amount_afn) > 0) afnVal = parseFloat(r.amount_afn);
                else if (exchRate > 0) afnVal = Number(r.refund_amount || 0) * exchRate;
                document.getElementById('detailAmountAfn').textContent =
                    afnVal > 0 ? afnVal.toFixed(2) + ' AFN' : '-';
            } else {
                document.getElementById('detailAmountAfn').textContent = '-';
            }

            document.getElementById('detailCondition').textContent = conditionText(r.condition_status);
            document.getElementById('detailReturnDate').textContent = r.return_date || '-';
            document.getElementById('detailReason').textContent = r.reason || '-';

            if (currency === 'USD' && exchRate > 0) {
                document.getElementById('detailRate').textContent = '1 USD = ' + exchRate.toFixed(2) + ' AFN';
            } else {
                document.getElementById('detailRate').textContent = '-';
            }

            document.getElementById('detailNotes').textContent = r.notes || '-';

            document.getElementById('returnDetailsLoading').classList.add('d-none');
            document.getElementById('returnDetailsContent').classList.remove('d-none');
        })
        .catch(err => {
            document.getElementById('returnDetailsLoading').classList.add('d-none');
            alert(err.message || 'Failed to load details.');
        });
    });
});

function statusText(status) {
    switch (status) {
        case 'pending': return 'Pending';
        case 'approved': return 'Approved';
        case 'completed': return 'Completed';
        case 'rejected': return 'Rejected';
        default: return status || '-';
    }
}

function conditionText(c) {
    switch (c) {
        case 'good': return 'Good';
        case 'used': return 'Used';
        case 'damaged': return 'Damaged';
        case 'defective': return 'Defective';
        case 'other': return 'Other';
        default: return c || '-';
    }
}
</script>

</body>
</html>