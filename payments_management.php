<?php
// ============================================================
// FILE: payments_management.php
// Electrical Shop Management System
// Customer & Supplier Payments Management
// + Exchange Rate Support
// ============================================================

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// ============================================================
// ✅ د config.php سره وصلول
// ============================================================

require_once __DIR__ . '/config.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    die('Database connection not found. Check config.php');
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// ============================================================
// ✅ د customer_payments او supplier_payments ته د exchange rate کالمونه
// ============================================================

try {
    if (function_exists('tableExists') && tableExists($pdo, 'customer_payments')) {
        $cols = [
            'currency'      => "VARCHAR(10) NOT NULL DEFAULT 'AFN'",
            'exchange_rate' => "DECIMAL(15,6) DEFAULT 1.000000",
            'amount_afn'    => "DECIMAL(15,2) DEFAULT 0",
            'amount_usd'    => "DECIMAL(15,2) DEFAULT 0"
        ];
        foreach ($cols as $col => $def) {
            if (function_exists('columnExists') && !columnExists($pdo, 'customer_payments', $col)) {
                $pdo->exec("ALTER TABLE customer_payments ADD COLUMN $col $def");
            }
        }
    }

    if (function_exists('tableExists') && tableExists($pdo, 'supplier_payments')) {
        $cols = [
            'currency'      => "VARCHAR(10) NOT NULL DEFAULT 'AFN'",
            'exchange_rate' => "DECIMAL(15,6) DEFAULT 1.000000",
            'amount_afn'    => "DECIMAL(15,2) DEFAULT 0",
            'amount_usd'    => "DECIMAL(15,2) DEFAULT 0"
        ];
        foreach ($cols as $col => $def) {
            if (function_exists('columnExists') && !columnExists($pdo, 'supplier_payments', $col)) {
                $pdo->exec("ALTER TABLE supplier_payments ADD COLUMN $col $def");
            }
        }
    }
} catch (Throwable $e) {
    error_log('Payments DB Setup Error: ' . $e->getMessage());
}

// ============================================================
// Helper Functions
// ============================================================

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function money($amount)
{
    return number_format((float)$amount, 2);
}

function formatMoneyWithCurrency($amount, $currency)
{
    $currency = strtoupper(trim((string)$currency));
    if ($currency === 'USD') {
        return '$' . number_format((float)$amount, 2);
    }
    return number_format((float)$amount, 2) . ' AFN';
}

function generateReferenceNumber($pdo, $type)
{
    $prefix = ($type === 'customer') ? 'CP' : 'SP';

    do {
        $reference = $prefix . '-' . date('YmdHis') . '-' .
            strtoupper(bin2hex(random_bytes(3)));

        if ($type === 'customer') {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM customer_payments WHERE reference_number = ?"
            );
        } else {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM supplier_payments WHERE reference_number = ?"
            );
        }

        $stmt->execute([$reference]);
        $exists = (int)$stmt->fetchColumn();

    } while ($exists > 0);

    return $reference;
}

function referenceExists($pdo, $reference, $type)
{
    if ($reference === '') return false;

    if ($type === 'customer') {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM customer_payments WHERE reference_number = ?");
    } else {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM supplier_payments WHERE reference_number = ?");
    }

    $stmt->execute([$reference]);
    return ((int)$stmt->fetchColumn() > 0);
}

// ============================================================
// ✅ د اوسني USD نرخ
// ============================================================

$current_usd_rate = function_exists('getCurrentUsdRate') ? getCurrentUsdRate() : 0;

// ============================================================
// Customer Functions
// ============================================================

function getAllCustomerPayments()
{
    global $pdo;

    $sql = "
        SELECT
            p.payment_id, p.customer_id, p.sale_id, p.payment_date,
            p.amount, p.payment_method, p.reference_number, p.notes,
            p.currency, p.exchange_rate, p.amount_afn, p.amount_usd,
            c.customer_name, c.phone
        FROM customer_payments p
        LEFT JOIN customers c ON p.customer_id = c.customer_id
        ORDER BY p.payment_id DESC
    ";

    return $pdo->query($sql)->fetchAll();
}

function getTotalCustomerPayments($customer_id = null)
{
    global $pdo;

    if ($customer_id !== null && $customer_id !== '') {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount_afn), 0) FROM customer_payments WHERE customer_id = ?");
        $stmt->execute([(int)$customer_id]);
    } else {
        $stmt = $pdo->query("
            SELECT COALESCE(SUM(
                CASE WHEN currency = 'USD' AND amount_afn > 0 THEN amount_afn
                     WHEN currency = 'USD' AND exchange_rate > 0 THEN amount * exchange_rate
                     ELSE amount END
            ), 0) FROM customer_payments
        ");
    }

    return (float)$stmt->fetchColumn();
}

// ============================================================
// Add Customer Payment (د Exchange Rate سره)
// ============================================================

function addCustomerPayment($data)
{
    global $pdo;

    $customerId = (int)($data['customer_id'] ?? 0);
    $saleId = !empty($data['sale_id']) ? (int)$data['sale_id'] : null;
    $paymentDate = trim($data['payment_date'] ?? '');
    $amount = (float)($data['amount'] ?? 0);
    $paymentMethod = trim($data['payment_method'] ?? '');
    $reference = trim($data['reference_number'] ?? '');
    $notes = trim($data['notes'] ?? '');

    // ✅ د پیسو واحد
    $currency = strtoupper(trim((string)($data['currency'] ?? 'AFN')));
    if (!in_array($currency, ['AFN', 'USD'], true)) $currency = 'AFN';

    if ($customerId <= 0) {
        return ['success' => false, 'message' => 'Please select a valid customer.'];
    }
    if ($amount <= 0) {
        return ['success' => false, 'message' => 'Payment amount must be greater than zero.'];
    }
    if ($paymentDate === '') {
        return ['success' => false, 'message' => 'Payment date is required.'];
    }
    if ($paymentMethod === '') {
        return ['success' => false, 'message' => 'Payment method is required.'];
    }

    $allowedMethods = ['cash', 'bank', 'card', 'check'];
    if (!in_array($paymentMethod, $allowedMethods, true)) {
        return ['success' => false, 'message' => 'Invalid payment method.'];
    }

    // ✅ د Exchange Rate
    $exchangeRate = 1.0;
    if ($currency === 'USD') {
        $exchangeRate = function_exists('getCurrentUsdRate') ? getCurrentUsdRate() : 0;
        if ($exchangeRate <= 0) {
            return ['success' => false, 'message' => 'د USD نرخ نه دی ټاکل شوی. مهرباني وکړئ لومړی د تبادلې نرخ اضافه کړئ.'];
        }
    }

    // ✅ د AFN او USD معادل
    if ($currency === 'USD') {
        $amountUsd = $amount;
        $amountAfn = $amount * $exchangeRate;
    } else {
        $amountAfn = $amount;
        $amountUsd = $exchangeRate > 0 ? $amount / $exchangeRate : 0;
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT customer_id, customer_name, current_balance
            FROM customers WHERE customer_id = ? FOR UPDATE
        ");
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch();

        if (!$customer) throw new Exception('Customer not found.');

        $currentBalance = (float)($customer['current_balance'] ?? 0);

        if ($saleId !== null) {
            $stmt = $pdo->prepare("SELECT sale_id FROM sales WHERE sale_id = ? LIMIT 1");
            $stmt->execute([$saleId]);
            if (!$stmt->fetch()) throw new Exception('The selected Sale ID does not exist.');
        }

        if ($currentBalance <= 0) {
            throw new Exception('This customer has no outstanding balance.');
        }

        // ✅ د بیلانس کمول باید په AFN کې وي
        if ($amountAfn > $currentBalance) {
            throw new Exception(
                'Payment amount cannot be greater than the customer outstanding balance of ' .
                money($currentBalance) . ' AFN.'
            );
        }

        if ($reference === '') {
            $reference = generateReferenceNumber($pdo, 'customer');
        } else {
            if (referenceExists($pdo, $reference, 'customer')) {
                throw new Exception('This customer payment reference number already exists.');
            }
        }

        $stmt = $pdo->prepare("
            INSERT INTO customer_payments
            (customer_id, sale_id, payment_date, amount, payment_method,
             reference_number, notes, currency, exchange_rate, amount_afn, amount_usd)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $customerId, $saleId, $paymentDate, $amount, $paymentMethod,
            $reference, $notes !== '' ? $notes : null,
            $currency, number_format($exchangeRate, 6, '.', ''), $amountAfn, $amountUsd
        ]);

        // ✅ د بیلانس کمول په AFN کې
        $newBalance = $currentBalance - $amountAfn;
        if ($newBalance < 0) $newBalance = 0;

        $stmt = $pdo->prepare("UPDATE customers SET current_balance = ? WHERE customer_id = ?");
        $stmt->execute([$newBalance, $customerId]);

        $pdo->commit();

        $afnNote = ($currency === 'USD') ? ' (AFN: ' . money($amountAfn) . ')' : '';
        return [
            'success' => true,
            'message' => 'Customer payment added successfully. Refund: ' .
                formatMoneyWithCurrency($amount, $currency) . $afnNote .
                ' | Reference: ' . $reference .
                ' | Remaining Balance: ' . money($newBalance) . ' AFN'
        ];

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

// ============================================================
// Delete Customer Payment
// ============================================================

function deleteCustomerPayment($payment_id)
{
    global $pdo;

    $paymentId = (int)$payment_id;
    if ($paymentId <= 0) return ['success' => false, 'message' => 'Invalid payment ID.'];

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT payment_id, customer_id, amount, amount_afn, currency, exchange_rate, reference_number
            FROM customer_payments WHERE payment_id = ? FOR UPDATE
        ");
        $stmt->execute([$paymentId]);
        $payment = $stmt->fetch();

        if (!$payment) throw new Exception('Customer payment not found.');

        $stmt = $pdo->prepare("SELECT customer_id, current_balance FROM customers WHERE customer_id = ? FOR UPDATE");
        $stmt->execute([$payment['customer_id']]);
        $customer = $stmt->fetch();

        if (!$customer) throw new Exception('Related customer was not found.');

        $stmt = $pdo->prepare("DELETE FROM customer_payments WHERE payment_id = ?");
        $stmt->execute([$paymentId]);

        if ($stmt->rowCount() !== 1) throw new Exception('Payment could not be deleted.');

        // ✅ د بیلانس بیرته راستنول په AFN کې
        $currentBalance = (float)($customer['current_balance'] ?? 0);
        $amountAfn = (float)($payment['amount_afn'] ?? 0);
        if ($amountAfn <= 0) {
            $amountAfn = (float)$payment['amount'];
            if (strtoupper($payment['currency'] ?? 'AFN') === 'USD') {
                $rate = (float)($payment['exchange_rate'] ?? 0);
                if ($rate <= 0) $rate = function_exists('getCurrentUsdRate') ? getCurrentUsdRate() : 0;
                if ($rate > 0) $amountAfn = (float)$payment['amount'] * $rate;
            }
        }

        $restoredBalance = $currentBalance + $amountAfn;

        $stmt = $pdo->prepare("UPDATE customers SET current_balance = ? WHERE customer_id = ?");
        $stmt->execute([$restoredBalance, $payment['customer_id']]);

        $pdo->commit();

        return ['success' => true, 'message' => 'Customer payment deleted successfully and customer balance restored.'];

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

// ============================================================
// Supplier Functions
// ============================================================

function getAllSupplierPayments()
{
    global $pdo;

    $sql = "
        SELECT
            p.payment_id, p.supplier_id, p.purchase_id, p.payment_date,
            p.amount, p.payment_method, p.reference_number, p.notes,
            p.currency, p.exchange_rate, p.amount_afn, p.amount_usd,
            s.supplier_name, s.phone
        FROM supplier_payments p
        LEFT JOIN suppliers s ON p.supplier_id = s.supplier_id
        ORDER BY p.payment_id DESC
    ";

    return $pdo->query($sql)->fetchAll();
}

function getTotalSupplierPayments($supplier_id = null)
{
    global $pdo;

    if ($supplier_id !== null && $supplier_id !== '') {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount_afn), 0) FROM supplier_payments WHERE supplier_id = ?");
        $stmt->execute([(int)$supplier_id]);
    } else {
        $stmt = $pdo->query("
            SELECT COALESCE(SUM(
                CASE WHEN currency = 'USD' AND amount_afn > 0 THEN amount_afn
                     WHEN currency = 'USD' AND exchange_rate > 0 THEN amount * exchange_rate
                     ELSE amount END
            ), 0) FROM supplier_payments
        ");
    }

    return (float)$stmt->fetchColumn();
}

// ============================================================
// Add Supplier Payment (د Exchange Rate سره)
// ============================================================

function addSupplierPayment($data)
{
    global $pdo;

    $supplierId = (int)($data['supplier_id'] ?? 0);
    $purchaseId = !empty($data['purchase_id']) ? (int)$data['purchase_id'] : null;
    $paymentDate = trim($data['payment_date'] ?? '');
    $amount = (float)($data['amount'] ?? 0);
    $paymentMethod = trim($data['payment_method'] ?? '');
    $reference = trim($data['reference_number'] ?? '');
    $notes = trim($data['notes'] ?? '');

    $currency = strtoupper(trim((string)($data['currency'] ?? 'AFN')));
    if (!in_array($currency, ['AFN', 'USD'], true)) $currency = 'AFN';

    if ($supplierId <= 0) return ['success' => false, 'message' => 'Please select a valid supplier.'];
    if ($amount <= 0) return ['success' => false, 'message' => 'Payment amount must be greater than zero.'];
    if ($paymentDate === '') return ['success' => false, 'message' => 'Payment date is required.'];
    if ($paymentMethod === '') return ['success' => false, 'message' => 'Payment method is required.'];

    $allowedMethods = ['cash', 'bank', 'card', 'check'];
    if (!in_array($paymentMethod, $allowedMethods, true)) {
        return ['success' => false, 'message' => 'Invalid payment method.'];
    }

    $exchangeRate = 1.0;
    if ($currency === 'USD') {
        $exchangeRate = function_exists('getCurrentUsdRate') ? getCurrentUsdRate() : 0;
        if ($exchangeRate <= 0) {
            return ['success' => false, 'message' => 'د USD نرخ نه دی ټاکل شوی. مهرباني وکړئ لومړی د تبادلې نرخ اضافه کړئ.'];
        }
    }

    if ($currency === 'USD') {
        $amountUsd = $amount;
        $amountAfn = $amount * $exchangeRate;
    } else {
        $amountAfn = $amount;
        $amountUsd = $exchangeRate > 0 ? $amount / $exchangeRate : 0;
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT supplier_id, supplier_name, current_balance
            FROM suppliers WHERE supplier_id = ? FOR UPDATE
        ");
        $stmt->execute([$supplierId]);
        $supplier = $stmt->fetch();

        if (!$supplier) throw new Exception('Supplier not found.');

        $currentBalance = (float)($supplier['current_balance'] ?? 0);

        if ($purchaseId !== null) {
            $stmt = $pdo->prepare("SELECT purchase_id FROM purchases WHERE purchase_id = ? LIMIT 1");
            $stmt->execute([$purchaseId]);
            if (!$stmt->fetch()) throw new Exception('The selected Purchase ID does not exist.');
        }

        if ($currentBalance <= 0) {
            throw new Exception('This supplier has no outstanding balance.');
        }

        if ($amountAfn > $currentBalance) {
            throw new Exception(
                'Payment amount cannot be greater than the supplier outstanding balance of ' .
                money($currentBalance) . ' AFN.'
            );
        }

        if ($reference === '') {
            $reference = generateReferenceNumber($pdo, 'supplier');
        } else {
            if (referenceExists($pdo, $reference, 'supplier')) {
                throw new Exception('This supplier payment reference number already exists.');
            }
        }

        $stmt = $pdo->prepare("
            INSERT INTO supplier_payments
            (supplier_id, purchase_id, payment_date, amount, payment_method,
             reference_number, notes, currency, exchange_rate, amount_afn, amount_usd)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $supplierId, $purchaseId, $paymentDate, $amount, $paymentMethod,
            $reference, $notes !== '' ? $notes : null,
            $currency, number_format($exchangeRate, 6, '.', ''), $amountAfn, $amountUsd
        ]);

        $newBalance = $currentBalance - $amountAfn;
        if ($newBalance < 0) $newBalance = 0;

        $stmt = $pdo->prepare("UPDATE suppliers SET current_balance = ? WHERE supplier_id = ?");
        $stmt->execute([$newBalance, $supplierId]);

        $pdo->commit();

        $afnNote = ($currency === 'USD') ? ' (AFN: ' . money($amountAfn) . ')' : '';
        return [
            'success' => true,
            'message' => 'Supplier payment added successfully. Refund: ' .
                formatMoneyWithCurrency($amount, $currency) . $afnNote .
                ' | Reference: ' . $reference .
                ' | Remaining Balance: ' . money($newBalance) . ' AFN'
        ];

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

// ============================================================
// Delete Supplier Payment
// ============================================================

function deleteSupplierPayment($payment_id)
{
    global $pdo;

    $paymentId = (int)$payment_id;
    if ($paymentId <= 0) return ['success' => false, 'message' => 'Invalid payment ID.'];

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT payment_id, supplier_id, amount, amount_afn, currency, exchange_rate, reference_number
            FROM supplier_payments WHERE payment_id = ? FOR UPDATE
        ");
        $stmt->execute([$paymentId]);
        $payment = $stmt->fetch();

        if (!$payment) throw new Exception('Supplier payment not found.');

        $stmt = $pdo->prepare("SELECT supplier_id, current_balance FROM suppliers WHERE supplier_id = ? FOR UPDATE");
        $stmt->execute([$payment['supplier_id']]);
        $supplier = $stmt->fetch();

        if (!$supplier) throw new Exception('Related supplier was not found.');

        $stmt = $pdo->prepare("DELETE FROM supplier_payments WHERE payment_id = ?");
        $stmt->execute([$paymentId]);

        if ($stmt->rowCount() !== 1) throw new Exception('Payment could not be deleted.');

        $currentBalance = (float)($supplier['current_balance'] ?? 0);
        $amountAfn = (float)($payment['amount_afn'] ?? 0);
        if ($amountAfn <= 0) {
            $amountAfn = (float)$payment['amount'];
            if (strtoupper($payment['currency'] ?? 'AFN') === 'USD') {
                $rate = (float)($payment['exchange_rate'] ?? 0);
                if ($rate <= 0) $rate = function_exists('getCurrentUsdRate') ? getCurrentUsdRate() : 0;
                if ($rate > 0) $amountAfn = (float)$payment['amount'] * $rate;
            }
        }

        $restoredBalance = $currentBalance + $amountAfn;

        $stmt = $pdo->prepare("UPDATE suppliers SET current_balance = ? WHERE supplier_id = ?");
        $stmt->execute([$restoredBalance, $payment['supplier_id']]);

        $pdo->commit();

        return ['success' => true, 'message' => 'Supplier payment deleted successfully and supplier balance restored.'];

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

// ============================================================
// Statistics (د AFN او USD مجموعې سره)
// ============================================================

function getPaymentStats()
{
    global $pdo;

    $stats = [
        'total_customer_payments' => 0,
        'total_customer_amount' => 0,
        'total_customer_amount_usd' => 0,
        'total_supplier_payments' => 0,
        'total_supplier_amount' => 0,
        'total_supplier_amount_usd' => 0,
        'today_customer_payments' => 0,
        'today_supplier_payments' => 0
    ];

    $stats['total_customer_payments'] = (int)$pdo->query("SELECT COUNT(*) FROM customer_payments")->fetchColumn();

    // ✅ Total Customer (AFN)
    $stats['total_customer_amount'] = (float)$pdo->query("
        SELECT COALESCE(SUM(
            CASE WHEN currency = 'USD' AND amount_afn > 0 THEN amount_afn
                 WHEN currency = 'USD' AND exchange_rate > 0 THEN amount * exchange_rate
                 ELSE amount END
        ), 0) FROM customer_payments
    ")->fetchColumn();

    // ✅ Total Customer (USD)
    $stats['total_customer_amount_usd'] = (float)$pdo->query("
        SELECT COALESCE(SUM(
            CASE WHEN currency = 'USD' THEN amount ELSE 0 END
        ), 0) FROM customer_payments
    ")->fetchColumn();

    $stats['total_supplier_payments'] = (int)$pdo->query("SELECT COUNT(*) FROM supplier_payments")->fetchColumn();

    // ✅ Total Supplier (AFN)
    $stats['total_supplier_amount'] = (float)$pdo->query("
        SELECT COALESCE(SUM(
            CASE WHEN currency = 'USD' AND amount_afn > 0 THEN amount_afn
                 WHEN currency = 'USD' AND exchange_rate > 0 THEN amount * exchange_rate
                 ELSE amount END
        ), 0) FROM supplier_payments
    ")->fetchColumn();

    // ✅ Total Supplier (USD)
    $stats['total_supplier_amount_usd'] = (float)$pdo->query("
        SELECT COALESCE(SUM(
            CASE WHEN currency = 'USD' THEN amount ELSE 0 END
        ), 0) FROM supplier_payments
    ")->fetchColumn();

    $stats['today_customer_payments'] = (int)$pdo->query("SELECT COUNT(*) FROM customer_payments WHERE DATE(payment_date) = CURDATE()")->fetchColumn();
    $stats['today_supplier_payments'] = (int)$pdo->query("SELECT COUNT(*) FROM supplier_payments WHERE DATE(payment_date) = CURDATE()")->fetchColumn();

    return $stats;
}

// ============================================================
// Customers
// ============================================================

function getActiveCustomers()
{
    global $pdo;
    try {
        return $pdo->query("
            SELECT customer_id, customer_name, phone, current_balance
            FROM customers WHERE status = 'active'
            ORDER BY customer_name ASC
        ")->fetchAll();
    } catch (PDOException $e) {
        try {
            return $pdo->query("
                SELECT customer_id, customer_name, phone, current_balance
                FROM customers ORDER BY customer_name ASC
            ")->fetchAll();
        } catch (PDOException $e2) { return []; }
    }
}

// ============================================================
// Suppliers
// ============================================================

function getActiveSuppliers()
{
    global $pdo;
    try {
        return $pdo->query("
            SELECT supplier_id, supplier_name, phone, current_balance
            FROM suppliers WHERE status = 'active'
            ORDER BY supplier_name ASC
        ")->fetchAll();
    } catch (PDOException $e) {
        try {
            return $pdo->query("
                SELECT supplier_id, supplier_name, phone, current_balance
                FROM suppliers ORDER BY supplier_name ASC
            ")->fetchAll();
        } catch (PDOException $e2) { return []; }
    }
}

// ============================================================
// Variables
// ============================================================

$success_msg = '';
$error_msg = '';
$stats = [];
$customer_payments = [];
$supplier_payments = [];
$customers = [];
$suppliers = [];

// ============================================================
// Handle POST
// ============================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (isset($_POST['add_customer_payment'])) {
        $data = [
            'customer_id' => $_POST['customer_id'] ?? '',
            'sale_id' => $_POST['sale_id'] ?? null,
            'payment_date' => $_POST['payment_date'] ?? '',
            'amount' => $_POST['amount'] ?? 0,
            'payment_method' => $_POST['payment_method'] ?? '',
            'reference_number' => $_POST['reference_number'] ?? '',
            'notes' => $_POST['notes'] ?? '',
            'currency' => $_POST['currency'] ?? 'AFN'   // ✅ نوی
        ];
        $result = addCustomerPayment($data);
        if ($result['success']) $success_msg = $result['message'];
        else $error_msg = $result['message'];
    }

    if (isset($_POST['add_supplier_payment'])) {
        $data = [
            'supplier_id' => $_POST['supplier_id'] ?? '',
            'purchase_id' => $_POST['purchase_id'] ?? null,
            'payment_date' => $_POST['payment_date'] ?? '',
            'amount' => $_POST['amount'] ?? 0,
            'payment_method' => $_POST['payment_method'] ?? '',
            'reference_number' => $_POST['reference_number'] ?? '',
            'notes' => $_POST['notes'] ?? '',
            'currency' => $_POST['currency'] ?? 'AFN'   // ✅ نوی
        ];
        $result = addSupplierPayment($data);
        if ($result['success']) $success_msg = $result['message'];
        else $error_msg = $result['message'];
    }

    if (isset($_POST['delete_customer_payment'])) {
        $result = deleteCustomerPayment($_POST['payment_id'] ?? 0);
        if ($result['success']) $success_msg = $result['message'];
        else $error_msg = $result['message'];
    }

    if (isset($_POST['delete_supplier_payment'])) {
        $result = deleteSupplierPayment($_POST['payment_id'] ?? 0);
        if ($result['success']) $success_msg = $result['message'];
        else $error_msg = $result['message'];
    }
}

// ============================================================
// Load Fresh Data
// ============================================================

$stats = getPaymentStats();
$customer_payments = getAllCustomerPayments();
$supplier_payments = getAllSupplierPayments();
$customers = getActiveCustomers();
$suppliers = getActiveSuppliers();

$current_page = basename($_SERVER['PHP_SELF']);

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Payments Management</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
<style>
* { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
body { background: #f0f2f5; padding: 20px; }
.container { max-width: 1450px; margin: 0 auto; }
.header { background: linear-gradient(135deg, #2c3e50, #34495e); color: white; padding: 20px 30px; border-radius: 12px; margin-bottom: 30px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; }
.header h1 { font-size: 28px; }
.header h1 i { margin-right: 10px; }
.subtitle { display: block; font-size: 14px; opacity: 0.8; margin-top: 5px; }
.back-link a { color: #ecf0f1; text-decoration: none; background: #34495e; padding: 10px 18px; border-radius: 6px; transition: 0.3s; display: inline-block; }
.back-link a:hover { background: #4a5f73; transform: translateY(-1px); }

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
.rate-banner a { color: white; text-decoration: underline; }

.stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 15px; margin-bottom: 30px; }
.stat-card { background: white; padding: 18px; border-radius: 12px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); text-align: center; border-left: 5px solid #3498db; min-height: 110px; }
.stat-card .number { font-size: 23px; font-weight: bold; color: #2c3e50; }
.stat-card .label { color: #7f8c8d; margin-top: 7px; font-size: 13px; }
.stat-card i { float: right; font-size: 28px; color: #dce1e6; }
.stat-card:nth-child(2) { border-left-color: #2ecc71; }
.stat-card:nth-child(3) { border-left-color: #f39c12; }
.stat-card:nth-child(4) { border-left-color: #e74c3c; }
.stat-card:nth-child(5) { border-left-color: #9b59b6; }
.stat-card.usd { border-left-color: #7b61ff; }
.stat-card.usd .number { color: #503db2; }

.alert { padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; font-weight: 500; }
.alert-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
.alert-error { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }

.btn { display: inline-block; padding: 9px 18px; border: none; border-radius: 6px; font-size: 14px; cursor: pointer; transition: 0.2s; text-decoration: none; }
.btn:hover { transform: translateY(-1px); }
.btn-primary { background: #3498db; color: white; }
.btn-primary:hover { background: #2980b9; }
.btn-success { background: #2ecc71; color: white; }
.btn-success:hover { background: #27ae60; }
.btn-danger { background: #e74c3c; color: white; }
.btn-danger:hover { background: #c0392b; }
.btn-info { background: #1abc9c; color: white; }
.btn-info:hover { background: #16a085; }
.btn-secondary { background: #7f8c8d; color: white; }
.btn-sm { padding: 5px 11px; font-size: 12px; }

.card { background: white; border-radius: 12px; box-shadow: 0 2px 15px rgba(0,0,0,0.08); padding: 25px; margin-bottom: 30px; }
.card-header { font-size: 20px; font-weight: 600; margin-bottom: 20px; border-bottom: 2px solid #ecf0f1; padding-bottom: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
.card-header i { margin-right: 10px; color: #3498db; }

.table-responsive { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-size: 14px; }
table th { background: #f8f9fa; text-align: left; padding: 12px 10px; border-bottom: 2px solid #dee2e6; white-space: nowrap; }
table td { padding: 10px; border-bottom: 1px solid #ecf0f1; vertical-align: middle; }
table tr:hover { background: #f8f9fa; }

.badge { display: inline-block; padding: 4px 10px; border-radius: 20px; font-size: 12px; font-weight: 500; }
.badge-success { background: #d4edda; color: #155724; }
.badge-danger { background: #f8d7da; color: #721c24; }
.badge-warning { background: #fff3cd; color: #856404; }
.badge-info { background: #d1ecf1; color: #0c5460; }
.badge-usd { background: #eeeaff; color: #503db2; }
.badge-afn { background: #dff7f1; color: #08745d; }

.form-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 15px; }
.form-group { display: flex; flex-direction: column; }
.form-group label { font-weight: 500; margin-bottom: 6px; font-size: 13px; color: #555; }
.form-group input, .form-group select, .form-group textarea { padding: 10px; border: 1px solid #ddd; border-radius: 6px; font-size: 14px; width: 100%; }
.form-group input:focus, .form-group select:focus, .form-group textarea:focus { outline: none; border-color: #3498db; box-shadow: 0 0 0 3px rgba(52,152,219,0.2); }

/* ✅ د AFN معادل box */
.afn-equivalent-box {
    background: #fef3c7;
    border-right: 4px solid #f59e0b;
    padding: 10px 12px;
    border-radius: 8px;
    margin-top: 8px;
    display: none;
    font-size: 13px;
}
.afn-equivalent-box.show { display: block; }
.afn-equivalent-box strong { color: #92400e; }

.amount-input { display: block !important; width: 100% !important; height: 42px !important; padding: 10px 12px !important; border: 1px solid #ddd !important; border-radius: 6px !important; background: #ffffff !important; color: #222222 !important; font-size: 16px !important; cursor: text !important; pointer-events: auto !important; user-select: text !important; opacity: 1 !important; }
.amount-input:focus { outline: none !important; border-color: #3498db !important; box-shadow: 0 0 0 3px rgba(52,152,219,0.2) !important; }

.tabs { display: flex; gap: 10px; margin-bottom: 25px; flex-wrap: wrap; }
.tab-btn { padding: 10px 25px; border: none; background: #ecf0f1; border-radius: 30px; cursor: pointer; font-weight: 500; transition: 0.3s; }
.tab-btn.active { background: #3498db; color: white; }
.tab-btn:hover { background: #bdc3c7; }
.tab-btn.active:hover { background: #2980b9; }

.tab-content { display: none; }
.tab-content.active { display: block; }

.payment-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 30px; }
.payment-section { border: 1px solid #ecf0f1; border-radius: 8px; padding: 18px; }
.payment-section h3 { color: #2c3e50; margin-bottom: 18px; padding-bottom: 10px; border-bottom: 2px solid #ecf0f1; }

.search-box { margin-bottom: 18px; position: relative; }
.search-box i { position: absolute; left: 12px; top: 12px; color: #999; }
.search-box input { width: 100%; padding: 11px 12px 11px 38px; border: 1px solid #ddd; border-radius: 7px; font-size: 14px; }
.search-box input:focus { outline: none; border-color: #3498db; box-shadow: 0 0 0 3px rgba(52,152,219,0.12); }

.reference-box { background: #f8f9fa; border: 1px dashed #3498db !important; font-weight: bold; color: #2c3e50; }
.balance-info { margin-top: 6px; padding: 8px 10px; background: #f8f9fa; border-radius: 5px; font-size: 12px; color: #555; }
.balance-info strong { color: #2c3e50; }
.empty-message { text-align: center; color: #999; padding: 25px; }
.no-results { display: none; text-align: center; padding: 20px; color: #999; }
.method-badge { text-transform: capitalize; }
.ref-text { font-family: Consolas, monospace; font-size: 12px; background: #f8f9fa; padding: 4px 7px; border-radius: 4px; white-space: nowrap; }
.amount-cell { font-weight: bold; color: #2c3e50; white-space: nowrap; }
.afn-cell { color: #0f766e; font-weight: bold; white-space: nowrap; }
.required { color: red; }

@media (max-width: 1000px) { .payment-grid { grid-template-columns: 1fr; } }
@media (max-width: 768px) {
    body { padding: 10px; }
    .header { flex-direction: column; text-align: center; }
    .stats { grid-template-columns: 1fr 1fr; }
    .card { padding: 15px; }
    .tab-btn { width: 100%; }
    .rate-banner { flex-direction: column; text-align: center; }
}
@media (max-width: 500px) { .stats { grid-template-columns: 1fr; } .header h1 { font-size: 22px; } }
</style>
</head>
<body>

<div class="container">

    <div class="header">
        <div>
            <h1><i class="fas fa-coins"></i> Payments Management</h1>
            <span class="subtitle">Customers & Suppliers - Full Payment Control</span>
        </div>
        <div class="back-link">
            <a href="admin_dashboard.php"><i class="fas fa-home"></i> Back to Dashboard</a>
        </div>
    </div>

    <!-- ✅ USD Rate Banner -->
    <?php if ($current_usd_rate > 0): ?>
        <div class="rate-banner">
            <div>
                <i class="fas fa-dollar-sign"></i>
                <strong>د اوسني USD نرخ:</strong>
            </div>
            <div class="rate-value">
                1 USD = <?php echo number_format($current_usd_rate, 2); ?> AFN
            </div>
            <a href="exchange_rates_management.php">
                <i class="fas fa-edit"></i> نرخ بدلول
            </a>
        </div>
    <?php else: ?>
        <div class="alert alert-error">
            <i class="fas fa-exclamation-triangle"></i>
            د USD نرخ نه دی ټاکل شوی. مهرباني وکړئ لومړی
            <a href="exchange_rates_management.php" style="color:#721c24;font-weight:bold;">د تبادلې نرخ</a>
            په برخه کې نرخ اضافه کړئ.
        </div>
    <?php endif; ?>

    <!-- Statistics -->
    <div class="stats">
        <div class="stat-card">
            <i class="fas fa-user"></i>
            <div class="number"><?php echo $stats['total_customer_payments']; ?></div>
            <div class="label">Customer Payments</div>
        </div>

        <div class="stat-card">
            <i class="fas fa-money-bill-wave"></i>
            <div class="number"><?php echo money($stats['total_customer_amount']); ?> AFN</div>
            <div class="label">Total Customer (AFN)</div>
        </div>

        <div class="stat-card usd">
            <i class="fas fa-dollar-sign"></i>
            <div class="number">$<?php echo money($stats['total_customer_amount_usd']); ?></div>
            <div class="label">Total Customer (USD)</div>
        </div>

        <div class="stat-card">
            <i class="fas fa-truck"></i>
            <div class="number"><?php echo $stats['total_supplier_payments']; ?></div>
            <div class="label">Supplier Payments</div>
        </div>

        <div class="stat-card">
            <i class="fas fa-money-bill-wave"></i>
            <div class="number"><?php echo money($stats['total_supplier_amount']); ?> AFN</div>
            <div class="label">Total Supplier (AFN)</div>
        </div>

        <div class="stat-card usd">
            <i class="fas fa-dollar-sign"></i>
            <div class="number">$<?php echo money($stats['total_supplier_amount_usd']); ?></div>
            <div class="label">Total Supplier (USD)</div>
        </div>

        <div class="stat-card">
            <i class="fas fa-calendar-day"></i>
            <div class="number"><?php echo $stats['today_customer_payments'] + $stats['today_supplier_payments']; ?></div>
            <div class="label">Today's Payments</div>
        </div>
    </div>

    <?php if ($success_msg !== ''): ?>
        <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?php echo e($success_msg); ?></div>
    <?php endif; ?>
    <?php if ($error_msg !== ''): ?>
        <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?php echo e($error_msg); ?></div>
    <?php endif; ?>

    <!-- Tabs -->
    <div class="tabs">
        <button type="button" class="tab-btn active" data-tab="customer-payments"><i class="fas fa-user"></i> Customer Payments</button>
        <button type="button" class="tab-btn" data-tab="supplier-payments"><i class="fas fa-truck"></i> Supplier Payments</button>
        <button type="button" class="tab-btn" data-tab="add-payment"><i class="fas fa-plus-circle"></i> New Payment</button>
    </div>

    <!-- Customer Payments List -->
    <div id="customer-payments" class="tab-content active">
        <div class="card">
            <div class="card-header">
                <span><i class="fas fa-user"></i> Customer Payments List</span>
                <span class="badge badge-info">Total: <?php echo $stats['total_customer_payments']; ?></span>
            </div>
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="customerPaymentSearch" placeholder="Search customer payment..." autocomplete="off">
            </div>
            <div class="table-responsive">
                <table id="customerPaymentTable">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Customer</th>
                            <th>Phone</th>
                            <th>Sale ID</th>
                            <th>Date</th>
                            <th>Currency</th>
                            <th>Amount</th>
                            <th>AFN معادل</th>
                            <th>Method</th>
                            <th>Reference</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($customer_payments)): ?>
                        <tr><td colspan="11" class="empty-message">No customer payments found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($customer_payments as $p): ?>
                            <?php
                            $pCurrency = strtoupper($p['currency'] ?? 'AFN');
                            $pClass = $pCurrency === 'USD' ? 'badge-usd' : 'badge-afn';
                            $pAfn = (float)($p['amount_afn'] ?? 0);
                            if ($pAfn <= 0 && $pCurrency === 'USD') {
                                $r = (float)($p['exchange_rate'] ?? 0);
                                if ($r > 0) $pAfn = (float)$p['amount'] * $r;
                            }
                            ?>
                            <tr class="customer-payment-row">
                                <td><?php echo e($p['payment_id']); ?></td>
                                <td><strong><?php echo e($p['customer_name'] ?? 'Unknown Customer'); ?></strong></td>
                                <td><?php echo e($p['phone'] ?? '-'); ?></td>
                                <td><?php echo !empty($p['sale_id']) ? e($p['sale_id']) : '-'; ?></td>
                                <td><?php echo e($p['payment_date'] ?? '-'); ?></td>
                                <td><span class="badge <?php echo $pClass; ?>"><?php echo $pCurrency; ?></span></td>
                                <td class="amount-cell"><?php echo formatMoneyWithCurrency($p['amount'], $pCurrency); ?></td>
                                <td class="afn-cell">
                                    <?php if ($pCurrency === 'USD'): ?>
                                        <?php echo number_format($pAfn, 2); ?> AFN
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge badge-success method-badge"><?php echo e($p['payment_method'] ?? '-'); ?></span></td>
                                <td><span class="ref-text"><?php echo e($p['reference_number'] ?? '-'); ?></span></td>
                                <td>
                                    <form method="post" style="display:inline;" onsubmit="return confirm('Delete this payment? Customer balance will be restored.');">
                                        <input type="hidden" name="payment_id" value="<?php echo e($p['payment_id']); ?>">
                                        <button type="submit" name="delete_customer_payment" class="btn btn-danger btn-sm">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
                <div id="customerNoResults" class="no-results">No customer payment matched your search.</div>
            </div>
        </div>
    </div>

    <!-- Supplier Payments List -->
    <div id="supplier-payments" class="tab-content">
        <div class="card">
            <div class="card-header">
                <span><i class="fas fa-truck"></i> Supplier Payments List</span>
                <span class="badge badge-info">Total: <?php echo $stats['total_supplier_payments']; ?></span>
            </div>
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="supplierPaymentSearch" placeholder="Search supplier payment..." autocomplete="off">
            </div>
            <div class="table-responsive">
                <table id="supplierPaymentTable">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Supplier</th>
                            <th>Phone</th>
                            <th>Purchase ID</th>
                            <th>Date</th>
                            <th>Currency</th>
                            <th>Amount</th>
                            <th>AFN معادل</th>
                            <th>Method</th>
                            <th>Reference</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($supplier_payments)): ?>
                        <tr><td colspan="11" class="empty-message">No supplier payments found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($supplier_payments as $p): ?>
                            <?php
                            $pCurrency = strtoupper($p['currency'] ?? 'AFN');
                            $pClass = $pCurrency === 'USD' ? 'badge-usd' : 'badge-afn';
                            $pAfn = (float)($p['amount_afn'] ?? 0);
                            if ($pAfn <= 0 && $pCurrency === 'USD') {
                                $r = (float)($p['exchange_rate'] ?? 0);
                                if ($r > 0) $pAfn = (float)$p['amount'] * $r;
                            }
                            ?>
                            <tr class="supplier-payment-row">
                                <td><?php echo e($p['payment_id']); ?></td>
                                <td><strong><?php echo e($p['supplier_name'] ?? 'Unknown Supplier'); ?></strong></td>
                                <td><?php echo e($p['phone'] ?? '-'); ?></td>
                                <td><?php echo !empty($p['purchase_id']) ? e($p['purchase_id']) : '-'; ?></td>
                                <td><?php echo e($p['payment_date'] ?? '-'); ?></td>
                                <td><span class="badge <?php echo $pClass; ?>"><?php echo $pCurrency; ?></span></td>
                                <td class="amount-cell"><?php echo formatMoneyWithCurrency($p['amount'], $pCurrency); ?></td>
                                <td class="afn-cell">
                                    <?php if ($pCurrency === 'USD'): ?>
                                        <?php echo number_format($pAfn, 2); ?> AFN
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge badge-warning method-badge"><?php echo e($p['payment_method'] ?? '-'); ?></span></td>
                                <td><span class="ref-text"><?php echo e($p['reference_number'] ?? '-'); ?></span></td>
                                <td>
                                    <form method="post" style="display:inline;" onsubmit="return confirm('Delete this payment? Supplier balance will be restored.');">
                                        <input type="hidden" name="payment_id" value="<?php echo e($p['payment_id']); ?>">
                                        <button type="submit" name="delete_supplier_payment" class="btn btn-danger btn-sm">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
                <div id="supplierNoResults" class="no-results">No supplier payment matched your search.</div>
            </div>
        </div>
    </div>

    <!-- Add Payment -->
    <div id="add-payment" class="tab-content">
        <div class="card">
            <div class="card-header">
                <span><i class="fas fa-plus-circle"></i> Register New Payment</span>
            </div>
            <div class="payment-grid">

                <!-- Customer Payment -->
                <div class="payment-section">
                    <h3><i class="fas fa-user"></i> Customer Payment</h3>
                    <form method="post" id="customerPaymentForm">
                        <div class="form-row">
                            <div class="form-group">
                                <label>Customer <span class="required">*</span></label>
                                <select name="customer_id" id="customerSelect" required>
                                    <option value="">-- Select Customer --</option>
                                    <?php foreach ($customers as $c): ?>
                                        <option value="<?php echo e($c['customer_id']); ?>" data-balance="<?php echo e($c['current_balance'] ?? 0); ?>">
                                            <?php echo e($c['customer_name']); ?> - <?php echo e($c['phone'] ?? 'No Phone'); ?>
                                            (Balance: <?php echo money($c['current_balance'] ?? 0); ?> AFN)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div id="customerBalance" class="balance-info">Current Balance: <strong>0.00 AFN</strong></div>
                            </div>
                            <div class="form-group">
                                <label>Sale ID <span style="color:#999;">Optional</span></label>
                                <input type="number" name="sale_id" min="1" placeholder="If linked to a sale">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Date <span class="required">*</span></label>
                                <input type="date" name="payment_date" value="<?php echo date('Y-m-d'); ?>" required>
                            </div>
                            <div class="form-group">
                                <label>Currency <span class="required">*</span></label>
                                <select name="currency" id="customerCurrency" onchange="updateCustomerAfn()" required>
                                    <option value="AFN">AFN - افغانۍ</option>
                                    <option value="USD">USD - ډالر</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Amount <span class="required">*</span></label>
                                <input type="text" inputmode="decimal" name="amount" id="customerAmount" class="amount-input" required autocomplete="off" placeholder="Enter amount" oninput="updateCustomerAfn()">
                                <div id="customerAfnBox" class="afn-equivalent-box">
                                    <i class="fas fa-calculator"></i>
                                    <strong>AFN معادل:</strong>
                                    <span id="customerAfnText">0.00 AFN</span>
                                </div>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Method <span class="required">*</span></label>
                                <select name="payment_method" required>
                                    <option value="cash">Cash</option>
                                    <option value="bank">Bank</option>
                                    <option value="card">Card</option>
                                    <option value="check">Check</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Reference (Automatic)</label>
                                <input type="text" name="reference_number" class="reference-box" value="" placeholder="Automatic if empty">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Notes</label>
                                <textarea name="notes" rows="2" placeholder="Optional notes..."></textarea>
                            </div>
                        </div>

                        <button type="submit" name="add_customer_payment" class="btn btn-success">
                            <i class="fas fa-save"></i> Register Customer Payment
                        </button>
                    </form>
                </div>

                <!-- Supplier Payment -->
                <div class="payment-section">
                    <h3><i class="fas fa-truck"></i> Supplier Payment</h3>
                    <form method="post" id="supplierPaymentForm">
                        <div class="form-row">
                            <div class="form-group">
                                <label>Supplier <span class="required">*</span></label>
                                <select name="supplier_id" id="supplierSelect" required>
                                    <option value="">-- Select Supplier --</option>
                                    <?php foreach ($suppliers as $s): ?>
                                        <option value="<?php echo e($s['supplier_id']); ?>" data-balance="<?php echo e($s['current_balance'] ?? 0); ?>">
                                            <?php echo e($s['supplier_name']); ?> - <?php echo e($s['phone'] ?? 'No Phone'); ?>
                                            (Balance: <?php echo money($s['current_balance'] ?? 0); ?> AFN)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div id="supplierBalance" class="balance-info">Current Balance: <strong>0.00 AFN</strong></div>
                            </div>
                            <div class="form-group">
                                <label>Purchase ID <span style="color:#999;">Optional</span></label>
                                <input type="number" name="purchase_id" min="1" placeholder="If linked to a purchase">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Date <span class="required">*</span></label>
                                <input type="date" name="payment_date" value="<?php echo date('Y-m-d'); ?>" required>
                            </div>
                            <div class="form-group">
                                <label>Currency <span class="required">*</span></label>
                                <select name="currency" id="supplierCurrency" onchange="updateSupplierAfn()" required>
                                    <option value="AFN">AFN - افغانۍ</option>
                                    <option value="USD">USD - ډالر</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Amount <span class="required">*</span></label>
                                <input type="text" inputmode="decimal" name="amount" id="supplierAmount" class="amount-input" required autocomplete="off" placeholder="Enter amount" oninput="updateSupplierAfn()">
                                <div id="supplierAfnBox" class="afn-equivalent-box">
                                    <i class="fas fa-calculator"></i>
                                    <strong>AFN معادل:</strong>
                                    <span id="supplierAfnText">0.00 AFN</span>
                                </div>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Method <span class="required">*</span></label>
                                <select name="payment_method" required>
                                    <option value="cash">Cash</option>
                                    <option value="bank">Bank</option>
                                    <option value="card">Card</option>
                                    <option value="check">Check</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Reference (Automatic)</label>
                                <input type="text" name="reference_number" class="reference-box" value="" placeholder="Automatic if empty">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Notes</label>
                                <textarea name="notes" rows="2" placeholder="Optional notes..."></textarea>
                            </div>
                        </div>

                        <button type="submit" name="add_supplier_payment" class="btn btn-primary">
                            <i class="fas fa-save"></i> Register Supplier Payment
                        </button>
                    </form>
                </div>

            </div>
        </div>
    </div>

    <div style="text-align:center;padding:20px;color:#999;font-size:13px;">
        &copy; <?php echo date('Y'); ?> Electrical Shop - Payments Management
    </div>

</div>

<script>
const currentUsdRate = <?php echo (float)$current_usd_rate; ?>;

// Tabs
document.querySelectorAll('.tab-btn').forEach(function(button) {
    button.addEventListener('click', function() {
        const tabId = this.getAttribute('data-tab');
        document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
        document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
        this.classList.add('active');
        const target = document.getElementById(tabId);
        if (target) target.classList.add('active');
    });
});

// Customer Balance
const customerSelect = document.getElementById('customerSelect');
const customerBalance = document.getElementById('customerBalance');
if (customerSelect && customerBalance) {
    customerSelect.addEventListener('change', function() {
        const selected = this.options[this.selectedIndex];
        const balance = parseFloat(selected.getAttribute('data-balance')) || 0;
        customerBalance.innerHTML = 'Current Balance: <strong>' + balance.toFixed(2) + ' AFN</strong>';
    });
}

// Supplier Balance
const supplierSelect = document.getElementById('supplierSelect');
const supplierBalance = document.getElementById('supplierBalance');
if (supplierSelect && supplierBalance) {
    supplierSelect.addEventListener('change', function() {
        const selected = this.options[this.selectedIndex];
        const balance = parseFloat(selected.getAttribute('data-balance')) || 0;
        supplierBalance.innerHTML = 'Current Balance: <strong>' + balance.toFixed(2) + ' AFN</strong>';
    });
}

// ✅ د Customer AFN معادل
function updateCustomerAfn() {
    const amount = parseFloat(document.getElementById('customerAmount').value) || 0;
    const currency = document.getElementById('customerCurrency').value;
    const box = document.getElementById('customerAfnBox');
    const text = document.getElementById('customerAfnText');

    if (currency === 'USD' && amount > 0 && currentUsdRate > 0) {
        const afn = amount * currentUsdRate;
        box.classList.add('show');
        text.textContent = afn.toFixed(2) + ' AFN';
    } else {
        box.classList.remove('show');
    }
}

// ✅ د Supplier AFN معادل
function updateSupplierAfn() {
    const amount = parseFloat(document.getElementById('supplierAmount').value) || 0;
    const currency = document.getElementById('supplierCurrency').value;
    const box = document.getElementById('supplierAfnBox');
    const text = document.getElementById('supplierAfnText');

    if (currency === 'USD' && amount > 0 && currentUsdRate > 0) {
        const afn = amount * currentUsdRate;
        box.classList.add('show');
        text.textContent = afn.toFixed(2) + ' AFN';
    } else {
        box.classList.remove('show');
    }
}

// Amount Input Validation
document.querySelectorAll('.amount-input').forEach(function(input) {
    input.addEventListener('input', function() {
        let value = this.value;
        value = value.replace(/[^0-9.]/g, '');
        const parts = value.split('.');
        if (parts.length > 2) value = parts[0] + '.' + parts.slice(1).join('');
        this.value = value;
    });
});

// Customer Payment Search
const customerSearch = document.getElementById('customerPaymentSearch');
if (customerSearch) {
    customerSearch.addEventListener('input', function() {
        const search = this.value.toLowerCase().trim();
        const rows = document.querySelectorAll('.customer-payment-row');
        let visible = 0;
        rows.forEach(function(row) {
            const text = row.textContent.toLowerCase();
            if (text.includes(search)) { row.style.display = ''; visible++; }
            else { row.style.display = 'none'; }
        });
        const noResults = document.getElementById('customerNoResults');
        if (noResults) noResults.style.display = (visible === 0 && rows.length > 0) ? 'block' : 'none';
    });
}

// Supplier Payment Search
const supplierSearch = document.getElementById('supplierPaymentSearch');
if (supplierSearch) {
    supplierSearch.addEventListener('input', function() {
        const search = this.value.toLowerCase().trim();
        const rows = document.querySelectorAll('.supplier-payment-row');
        let visible = 0;
        rows.forEach(function(row) {
            const text = row.textContent.toLowerCase();
            if (text.includes(search)) { row.style.display = ''; visible++; }
            else { row.style.display = 'none'; }
        });
        const noResults = document.getElementById('supplierNoResults');
        if (noResults) noResults.style.display = (visible === 0 && rows.length > 0) ? 'block' : 'none';
    });
}
</script>

</body>
</html>