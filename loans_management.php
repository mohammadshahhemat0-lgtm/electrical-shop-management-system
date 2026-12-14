<?php

/*
|--------------------------------------------------------------------------
| FILE: loans_management.php
|--------------------------------------------------------------------------
| Cash Loans Management + Exchange Rate Support
|--------------------------------------------------------------------------
*/

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/config.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    die('Database connection not found. Please check config.php');
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Create Tables
|--------------------------------------------------------------------------
*/

try {

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS cash_loans (
            loan_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            lender_name VARCHAR(150) NOT NULL,
            phone VARCHAR(50) DEFAULT NULL,
            original_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
            remaining_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
            currency VARCHAR(10) NOT NULL DEFAULT 'AFN',
            exchange_rate_id INT DEFAULT NULL,
            exchange_rate DECIMAL(15,6) DEFAULT 1.000000,
            amount_afn DECIMAL(15,2) DEFAULT 0,
            amount_usd DECIMAL(15,2) DEFAULT 0,
            loan_date DATE NOT NULL,
            due_date DATE DEFAULT NULL,
            payment_method VARCHAR(50) NOT NULL DEFAULT 'cash',
            status ENUM('active', 'paid', 'cancelled') NOT NULL DEFAULT 'active',
            notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_exchange_rate (exchange_rate_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS cash_loan_payments (
            payment_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            loan_id INT UNSIGNED NOT NULL,
            payment_date DATE NOT NULL,
            amount DECIMAL(15,2) NOT NULL DEFAULT 0,
            currency VARCHAR(10) NOT NULL DEFAULT 'AFN',
            exchange_rate DECIMAL(15,6) DEFAULT 1.000000,
            amount_afn DECIMAL(15,2) DEFAULT 0,
            payment_method VARCHAR(50) NOT NULL DEFAULT 'cash',
            reference_number VARCHAR(100) DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

            CONSTRAINT fk_cash_loan_payment
            FOREIGN KEY (loan_id)
            REFERENCES cash_loans(loan_id)
            ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /*
    |--------------------------------------------------------------------------
    | Check Missing Columns (Auto ALTER)
    |--------------------------------------------------------------------------
    */

    // د cash_loans لپاره
    $columns_to_add = [
        'exchange_rate_id' => "INT DEFAULT NULL",
        'exchange_rate'    => "DECIMAL(15,6) DEFAULT 1.000000",
        'amount_afn'       => "DECIMAL(15,2) DEFAULT 0",
        'amount_usd'       => "DECIMAL(15,2) DEFAULT 0"
    ];

    foreach ($columns_to_add as $col => $definition) {
        $check = $pdo->query("
            SELECT COUNT(*) AS total
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'cash_loans'
            AND COLUMN_NAME = '$col'
        ")->fetch();

        if ((int)$check['total'] === 0) {
            $pdo->exec("ALTER TABLE cash_loans ADD COLUMN $col $definition");
        }
    }

    // د cash_loan_payments لپاره
    $payment_columns_to_add = [
        'currency'      => "VARCHAR(10) NOT NULL DEFAULT 'AFN'",
        'exchange_rate' => "DECIMAL(15,6) DEFAULT 1.000000",
        'amount_afn'    => "DECIMAL(15,2) DEFAULT 0"
    ];

    foreach ($payment_columns_to_add as $col => $definition) {
        $check = $pdo->query("
            SELECT COUNT(*) AS total
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'cash_loan_payments'
            AND COLUMN_NAME = '$col'
        ")->fetch();

        if ((int)$check['total'] === 0) {
            $pdo->exec("ALTER TABLE cash_loan_payments ADD COLUMN $col $definition");
        }
    }

    // د currency کالم چک
    $columnCheck = $pdo->query("
        SELECT COUNT(*) AS total
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'cash_loans'
        AND COLUMN_NAME = 'currency'
    ");

    if ((int)$columnCheck->fetch()['total'] === 0) {
        $pdo->exec("
            ALTER TABLE cash_loans
            ADD COLUMN currency VARCHAR(10) NOT NULL DEFAULT 'AFN'
            AFTER remaining_amount
        ");
    }

    // د ناسم currency اصلاح
    $pdo->exec("
        UPDATE cash_loans
        SET currency = 'AFN'
        WHERE currency IS NULL
        OR currency = ''
        OR currency NOT IN ('AFN', 'USD')
    ");

} catch (PDOException $e) {
    die(
        'Database table error: '
        . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')
    );
}

/*
|--------------------------------------------------------------------------
| Helper Functions
|--------------------------------------------------------------------------
*/

function money($amount)
{
    return number_format((float)$amount, 2);
}

function currencySymbol($currency)
{
    $currency = strtoupper(trim((string)$currency));
    if ($currency === 'USD') return '$';
    return 'AFN';
}

function formatMoneyWithCurrency($amount, $currency)
{
    $currency = strtoupper(trim((string)$currency));
    if ($currency === 'USD') {
        return '$' . number_format((float)$amount, 2);
    }
    return number_format((float)$amount, 2) . ' AFN';
}

function currencyName($currency)
{
    $currency = strtoupper(trim((string)$currency));
    if ($currency === 'USD') return 'USD - ډالر';
    return 'AFN - افغانۍ';
}

/*
|--------------------------------------------------------------------------
| Generate Payment Reference
|--------------------------------------------------------------------------
*/

function generatePaymentReference()
{
    global $pdo;
    try {
        $stmt = $pdo->query("
            SELECT payment_id
            FROM cash_loan_payments
            ORDER BY payment_id DESC
            LIMIT 1
        ");
        $lastPayment = $stmt->fetch();
        $nextNumber = $lastPayment ? ((int)$lastPayment['payment_id']) + 1 : 1;
        return 'PAY-' . date('Ymd') . '-' . str_pad($nextNumber, 6, '0', STR_PAD_LEFT);
    } catch (PDOException $e) {
        return 'PAY-' . date('YmdHis');
    }
}

/*
|--------------------------------------------------------------------------
| Get All Loans
|--------------------------------------------------------------------------
*/

function getAllLoans()
{
    global $pdo;
    $sql = "
        SELECT
            l.*,
            (
                SELECT COALESCE(SUM(p.amount), 0)
                FROM cash_loan_payments p
                WHERE p.loan_id = l.loan_id
            ) AS total_paid
        FROM cash_loans l
        ORDER BY l.loan_id DESC
    ";
    return $pdo->query($sql)->fetchAll();
}

/*
|--------------------------------------------------------------------------
| Get Loan
|--------------------------------------------------------------------------
*/

function getLoan($loanId)
{
    global $pdo;
    $stmt = $pdo->prepare("
        SELECT * FROM cash_loans WHERE loan_id = ? LIMIT 1
    ");
    $stmt->execute([(int)$loanId]);
    return $stmt->fetch();
}

/*
|--------------------------------------------------------------------------
| Get All Payments
|--------------------------------------------------------------------------
*/

function getAllLoanPayments()
{
    global $pdo;
    $sql = "
        SELECT
            p.*,
            l.lender_name,
            l.currency
        FROM cash_loan_payments p
        INNER JOIN cash_loans l ON p.loan_id = l.loan_id
        ORDER BY p.payment_id DESC
    ";
    return $pdo->query($sql)->fetchAll();
}

/*
|--------------------------------------------------------------------------
| Add New Loan (د Exchange Rate سره)
|--------------------------------------------------------------------------
*/

function addLoan($data)
{
    global $pdo;

    $lenderName = trim($data['lender_name'] ?? '');
    $phone = trim($data['phone'] ?? '');
    $rawAmount = trim((string)($data['original_amount'] ?? ''));
    $rawAmount = str_replace(',', '', $rawAmount);
    $amount = is_numeric($rawAmount) ? (float)$rawAmount : 0;

    $currency = strtoupper(trim($data['currency'] ?? 'AFN'));
    $loanDate = trim($data['loan_date'] ?? '');
    $dueDate = trim($data['due_date'] ?? '');
    $paymentMethod = trim($data['payment_method'] ?? 'cash');
    $notes = trim($data['notes'] ?? '');

    // Validation
    if ($lenderName === '') {
        return ['success' => false, 'message' => 'د قرض ورکوونکي نوم ولیکئ.'];
    }
    if ($amount <= 0) {
        return ['success' => false, 'message' => 'د قرض اندازه باید له صفر څخه زیاته وي.'];
    }
    if (!in_array($currency, ['AFN', 'USD'], true)) {
        return ['success' => false, 'message' => 'د پیسو واحد ناسم دی.'];
    }
    if ($loanDate === '') {
        $loanDate = date('Y-m-d');
    }
    if (!in_array($paymentMethod, ['cash', 'bank', 'card'], true)) {
        $paymentMethod = 'cash';
    }

    // ✅ د Exchange Rate معلومات
    $exchangeRateId = null;
    $exchangeRate = 1.0;

    if ($currency === 'USD') {
        $exchangeRateId = getCurrentUsdRateId($pdo);
        $exchangeRate = getCurrentUsdRate($pdo);

        if ($exchangeRate <= 0) {
            return [
                'success' => false,
                'message' => 'د USD نرخ نه دی ټاکل شوی. مهرباني وکړئ لومړی د Exchange Rate په برخه کې نرخ اضافه کړئ.'
            ];
        }
    }

    // ✅ د AFN او USD معادل محاسبه
    if ($currency === 'USD') {
        $amountUsd = $amount;
        $amountAfn = $amount * $exchangeRate;
    } else {
        $amountAfn = $amount;
        $amountUsd = $exchangeRate > 0 ? $amount / $exchangeRate : 0;
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO cash_loans (
                lender_name, phone, original_amount, remaining_amount,
                currency, exchange_rate_id, exchange_rate,
                amount_afn, amount_usd,
                loan_date, due_date, payment_method, status, notes
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?)
        ");

        $stmt->execute([
            $lenderName,
            $phone !== '' ? $phone : null,
            $amount,
            $amount,
            $currency,
            $exchangeRateId,
            number_format($exchangeRate, 6, '.', ''),
            $amountAfn,
            $amountUsd,
            $loanDate,
            $dueDate !== '' ? $dueDate : null,
            $paymentMethod,
            $notes !== '' ? $notes : null
        ]);

        return [
            'success' => true,
            'message' => 'قرض په بریالیتوب سره ثبت شو.'
        ];

    } catch (PDOException $e) {
        return [
            'success' => false,
            'message' => 'د قرض ثبتولو کې ستونزه رامنځته شوه: ' . $e->getMessage()
        ];
    }
}

/*
|--------------------------------------------------------------------------
| Add Loan Payment (د Exchange Rate سره)
|--------------------------------------------------------------------------
*/

function addLoanPayment($data)
{
    global $pdo;

    $loanId = (int)($data['loan_id'] ?? 0);
    $rawAmount = trim((string)($data['amount'] ?? ''));
    $rawAmount = str_replace(',', '', $rawAmount);
    $amount = is_numeric($rawAmount) ? (float)$rawAmount : 0;
    $paymentDate = trim($data['payment_date'] ?? date('Y-m-d'));
    $paymentMethod = trim($data['payment_method'] ?? 'cash');
    $notes = trim($data['notes'] ?? '');

    if ($loanId <= 0) {
        return ['success' => false, 'message' => 'مهرباني وکړئ قرض انتخاب کړئ.'];
    }
    if ($amount <= 0) {
        return ['success' => false, 'message' => 'د ورکړل شوې پیسې اندازه باید له صفر څخه زیاته وي.'];
    }
    if ($paymentDate === '') {
        $paymentDate = date('Y-m-d');
    }
    if (!in_array($paymentMethod, ['cash', 'bank', 'card'], true)) {
        $paymentMethod = 'cash';
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT * FROM cash_loans WHERE loan_id = ? FOR UPDATE
        ");
        $stmt->execute([$loanId]);
        $loan = $stmt->fetch();

        if (!$loan) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'قرض پیدا نه شو.'];
        }

        if ($loan['status'] === 'paid') {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'دا قرض مخکې بشپړ ادا شوی دی.'];
        }

        if ($loan['status'] === 'cancelled') {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'دا قرض لغوه شوی دی.'];
        }

        $remainingAmount = (float)$loan['remaining_amount'];

        if ($amount > $remainingAmount) {
            $pdo->rollBack();
            return [
                'success' => false,
                'message' => 'تاسو د پاتې قرض څخه زیاتې پیسې نشئ ثبتولی. پاتې قرض: '
                    . formatMoneyWithCurrency($remainingAmount, $loan['currency'])
            ];
        }

        // ✅ د قرض د currency او exchange_rate
        $loanCurrency = $loan['currency'] ?? 'AFN';
        $loanExchangeRate = (float)($loan['exchange_rate'] ?? 1.0);

        if ($loanExchangeRate <= 0) {
            $loanExchangeRate = getCurrentUsdRate($pdo);
            if ($loanExchangeRate <= 0) $loanExchangeRate = 1.0;
        }

        // ✅ د AFN معادل د تادیې لپاره
        if ($loanCurrency === 'USD') {
            $amountAfn = $amount * $loanExchangeRate;
        } else {
            $amountAfn = $amount;
        }

        $referenceNumber = generatePaymentReference();

        $stmt = $pdo->prepare("
            INSERT INTO cash_loan_payments (
                loan_id, payment_date, amount,
                currency, exchange_rate, amount_afn,
                payment_method, reference_number, notes
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $stmt->execute([
            $loanId,
            $paymentDate,
            $amount,
            $loanCurrency,
            number_format($loanExchangeRate, 6, '.', ''),
            $amountAfn,
            $paymentMethod,
            $referenceNumber,
            $notes !== '' ? $notes : null
        ]);

        $newRemaining = $remainingAmount - $amount;
        if (abs($newRemaining) < 0.01) $newRemaining = 0;

        if ($newRemaining <= 0) {
            $newRemaining = 0;
            $status = 'paid';
        } else {
            $status = 'active';
        }

        $stmt = $pdo->prepare("
            UPDATE cash_loans SET remaining_amount = ?, status = ? WHERE loan_id = ?
        ");
        $stmt->execute([$newRemaining, $status, $loanId]);

        $pdo->commit();

        return [
            'success' => true,
            'message' => 'د قرض پیسې په بریالیتوب سره ثبت شوې. Reference: ' . $referenceNumber
        ];

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return [
            'success' => false,
            'message' => 'د پیسو ثبتولو کې ستونزه رامنځته شوه: ' . $e->getMessage()
        ];
    }
}

/*
|--------------------------------------------------------------------------
| Delete Payment
|--------------------------------------------------------------------------
*/

function deleteLoanPayment($paymentId)
{
    global $pdo;
    $paymentId = (int)$paymentId;

    if ($paymentId <= 0) {
        return ['success' => false, 'message' => 'Payment ID ناسم دی.'];
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT * FROM cash_loan_payments WHERE payment_id = ? FOR UPDATE
        ");
        $stmt->execute([$paymentId]);
        $payment = $stmt->fetch();

        if (!$payment) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Payment پیدا نه شو.'];
        }

        $loanId = (int)$payment['loan_id'];
        $paymentAmount = (float)$payment['amount'];

        $stmt = $pdo->prepare("
            SELECT * FROM cash_loans WHERE loan_id = ? FOR UPDATE
        ");
        $stmt->execute([$loanId]);
        $loan = $stmt->fetch();

        if (!$loan) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'اصلي قرض پیدا نه شو.'];
        }

        $newRemaining = (float)$loan['remaining_amount'] + $paymentAmount;
        $originalAmount = (float)$loan['original_amount'];

        if ($newRemaining > $originalAmount) {
            $newRemaining = $originalAmount;
        }

        $stmt = $pdo->prepare("
            UPDATE cash_loans SET remaining_amount = ?, status = 'active' WHERE loan_id = ?
        ");
        $stmt->execute([$newRemaining, $loanId]);

        $stmt = $pdo->prepare("
            DELETE FROM cash_loan_payments WHERE payment_id = ?
        ");
        $stmt->execute([$paymentId]);

        $pdo->commit();

        return [
            'success' => true,
            'message' => 'Payment حذف شو او پاتې قرض بېرته اصلاح شو.'
        ];

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return [
            'success' => false,
            'message' => 'د Payment حذفولو کې ستونزه رامنځته شوه: ' . $e->getMessage()
        ];
    }
}

/*
|--------------------------------------------------------------------------
| Delete Loan
|--------------------------------------------------------------------------
*/

function deleteLoan($loanId)
{
    global $pdo;
    $loanId = (int)$loanId;

    if ($loanId <= 0) {
        return ['success' => false, 'message' => 'Loan ID ناسم دی.'];
    }

    try {
        $stmt = $pdo->prepare("DELETE FROM cash_loans WHERE loan_id = ?");
        $stmt->execute([$loanId]);

        if ($stmt->rowCount() > 0) {
            return ['success' => true, 'message' => 'قرض او د هغه ټول Payments حذف شول.'];
        }

        return ['success' => false, 'message' => 'قرض پیدا نه شو.'];

    } catch (PDOException $e) {
        return [
            'success' => false,
            'message' => 'د قرض حذفولو کې ستونزه رامنځته شوه: ' . $e->getMessage()
        ];
    }
}

/*
|--------------------------------------------------------------------------
| Statistics (د Exchange Rate سره)
|--------------------------------------------------------------------------
*/

function getLoanStats()
{
    global $pdo;
    $stats = [];

    // ټول قرضونه
    $stats['total_loans'] = (int)$pdo->query("
        SELECT COUNT(*) AS total FROM cash_loans
    ")->fetch()['total'];

    // اخیستل شوي - AFN
    $stats['borrowed_afn'] = (float)$pdo->query("
        SELECT COALESCE(SUM(original_amount), 0) AS total
        FROM cash_loans WHERE currency = 'AFN'
    ")->fetch()['total'];

    // اخیستل شوي - USD
    $stats['borrowed_usd'] = (float)$pdo->query("
        SELECT COALESCE(SUM(original_amount), 0) AS total
        FROM cash_loans WHERE currency = 'USD'
    ")->fetch()['total'];

    // ✅ د USD مجموعې په AFN کې
    $stats['borrowed_usd_in_afn'] = (float)$pdo->query("
        SELECT COALESCE(SUM(amount_afn), 0) AS total
        FROM cash_loans WHERE currency = 'USD'
    ")->fetch()['total'];

    // پاتې - AFN
    $stats['remaining_afn'] = (float)$pdo->query("
        SELECT COALESCE(SUM(remaining_amount), 0) AS total
        FROM cash_loans WHERE currency = 'AFN' AND status = 'active'
    ")->fetch()['total'];

    // پاتې - USD
    $stats['remaining_usd'] = (float)$pdo->query("
        SELECT COALESCE(SUM(remaining_amount), 0) AS total
        FROM cash_loans WHERE currency = 'USD' AND status = 'active'
    ")->fetch()['total'];

    // ورکړل شوي - AFN
    $stats['paid_afn'] = (float)$pdo->query("
        SELECT COALESCE(SUM(p.amount), 0) AS total
        FROM cash_loan_payments p
        INNER JOIN cash_loans l ON p.loan_id = l.loan_id
        WHERE l.currency = 'AFN'
    ")->fetch()['total'];

    // ورکړل شوي - USD
    $stats['paid_usd'] = (float)$pdo->query("
        SELECT COALESCE(SUM(p.amount), 0) AS total
        FROM cash_loan_payments p
        INNER JOIN cash_loans l ON p.loan_id = l.loan_id
        WHERE l.currency = 'USD'
    ")->fetch()['total'];

    // فعال قرضونه
    $stats['active_loans'] = (int)$pdo->query("
        SELECT COUNT(*) AS total FROM cash_loans WHERE status = 'active'
    ")->fetch()['total'];

    return $stats;
}

/*
|--------------------------------------------------------------------------
| POST Handling
|--------------------------------------------------------------------------
*/

$successMsg = '';
$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (isset($_POST['add_loan'])) {
        $result = addLoan([
            'lender_name'     => $_POST['lender_name'] ?? '',
            'phone'           => $_POST['phone'] ?? '',
            'original_amount' => $_POST['original_amount'] ?? '',
            'currency'        => $_POST['currency'] ?? 'AFN',
            'loan_date'       => $_POST['loan_date'] ?? date('Y-m-d'),
            'due_date'        => $_POST['due_date'] ?? '',
            'payment_method'  => $_POST['payment_method'] ?? 'cash',
            'notes'           => $_POST['notes'] ?? ''
        ]);

        if ($result['success']) $successMsg = $result['message'];
        else $errorMsg = $result['message'];
    }

    if (isset($_POST['add_payment'])) {
        $result = addLoanPayment([
            'loan_id'        => $_POST['loan_id'] ?? 0,
            'payment_date'   => $_POST['payment_date'] ?? date('Y-m-d'),
            'amount'         => $_POST['amount'] ?? '',
            'payment_method' => $_POST['payment_method'] ?? 'cash',
            'notes'          => $_POST['notes'] ?? ''
        ]);

        if ($result['success']) $successMsg = $result['message'];
        else $errorMsg = $result['message'];
    }

    if (isset($_POST['delete_payment'])) {
        $result = deleteLoanPayment($_POST['payment_id'] ?? 0);
        if ($result['success']) $successMsg = $result['message'];
        else $errorMsg = $result['message'];
    }

    if (isset($_POST['delete_loan'])) {
        $result = deleteLoan($_POST['loan_id'] ?? 0);
        if ($result['success']) $successMsg = $result['message'];
        else $errorMsg = $result['message'];
    }
}

/*
|--------------------------------------------------------------------------
| Load Data
|--------------------------------------------------------------------------
*/

$stats = getLoanStats();
$loans = getAllLoans();
$payments = getAllLoanPayments();

// ✅ د اوسني USD نرخ
$current_usd_rate = getCurrentUsdRate();

?>

<!DOCTYPE html>
<html lang="ps" dir="rtl">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>د شخصي قرضونو مدیریت</title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 0; font-family: Tahoma, Arial, sans-serif; background: #f3f6f9; color: #17202a; }
        .container { width: 96%; max-width: 1450px; margin: 30px auto; }
        .page-header { background: #07111f; color: white; padding: 25px; border-radius: 15px; margin-bottom: 20px; }
        .page-header h1 { margin: 0 0 10px; font-size: 27px; }
        .page-header p { margin: 0; color: #c9d4df; }
        .back-dashboard-btn { display: inline-block; margin-top: 18px; padding: 10px 18px; background: #35d0ba; color: #07111f; text-decoration: none; border-radius: 8px; font-weight: bold; }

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
        }
        .rate-banner .rate-value {
            font-size: 22px;
            font-weight: bold;
            background: rgba(255,255,255,0.2);
            padding: 6px 15px;
            border-radius: 20px;
        }
        .rate-banner a { color: white; text-decoration: underline; }

        .message { padding: 14px 18px; border-radius: 10px; margin-bottom: 18px; font-weight: bold; }
        .success-message { background: #dff8ee; color: #08734f; border: 1px solid #9be3ca; }
        .error-message { background: #ffe5e5; color: #a40000; border: 1px solid #ffb4b4; }

        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 15px; margin-bottom: 25px; }
        .stat-card { background: white; border-radius: 14px; padding: 20px; box-shadow: 0 3px 15px rgba(0,0,0,.06); border-right: 5px solid #35d0ba; }
        .stat-card.afn { border-right-color: #1687a7; }
        .stat-card.usd { border-right-color: #7b61ff; }
        .stat-card .label { color: #697586; font-size: 14px; margin-bottom: 10px; }
        .stat-card .number { font-size: 23px; font-weight: bold; }

        .tabs { background: white; padding: 12px; border-radius: 12px; display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 20px; }
        .tab-btn { border: none; padding: 12px 18px; border-radius: 8px; background: #eef2f6; cursor: pointer; font-weight: bold; color: #263238; }
        .tab-btn.active { background: #07111f; color: white; }
        .tab-content { display: none; }
        .tab-content.active { display: block; }

        .card { background: white; border-radius: 15px; padding: 22px; box-shadow: 0 3px 15px rgba(0,0,0,.06); margin-bottom: 25px; }
        .card-title { font-size: 20px; font-weight: bold; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; }

        .table-wrapper { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; min-width: 950px; }
        th { background: #07111f; color: white; padding: 13px; text-align: center; white-space: nowrap; }
        td { padding: 12px; border-bottom: 1px solid #e8edf2; text-align: center; vertical-align: middle; }
        tr:hover td { background: #f8fafc; }
        .empty-state { padding: 35px; color: #7a8694; }

        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; }
        .form-group { margin-bottom: 5px; }
        .form-group.full { grid-column: 1 / -1; }
        label { display: block; margin-bottom: 8px; font-weight: bold; color: #263238; }
        input, select, textarea { width: 100%; padding: 13px 14px; border: 1px solid #ccd5df; border-radius: 9px; background: white; font-size: 15px; outline: none; transition: .2s; font-family: inherit; }
        input:focus, select:focus, textarea:focus { border-color: #35d0ba; box-shadow: 0 0 0 3px rgba(53,208,186,.13); }
        input[type="number"] { direction: ltr; text-align: left; font-size: 17px; font-weight: bold; cursor: text; pointer-events: auto; position: relative; z-index: 5; }
        textarea { min-height: 110px; resize: vertical; }
        .currency-info { margin-top: 7px; font-size: 12px; color: #65717d; }

        /* ✅ د AFN معادل box */
        .afn-equivalent-box {
            background: #fef3c7;
            border-right: 4px solid #f59e0b;
            padding: 15px;
            border-radius: 10px;
            margin-top: 15px;
            display: none;
        }
        .afn-equivalent-box.show { display: block; }
        .afn-equivalent-box strong { color: #92400e; }

        .submit-btn { margin-top: 20px; background: #35d0ba; border: none; color: #07111f; padding: 13px 25px; border-radius: 9px; cursor: pointer; font-size: 15px; font-weight: bold; }
        .submit-btn:hover { opacity: .9; }
        .btn-danger { background: #dc3545; color: white; border: none; padding: 9px 13px; border-radius: 7px; cursor: pointer; }
        .btn-danger:hover { background: #bb2d3b; }

        .currency-badge { display: inline-block; padding: 5px 9px; border-radius: 20px; font-size: 12px; font-weight: bold; }
        .currency-afn { background: #dff7f1; color: #08745d; }
        .currency-usd { background: #eeeaff; color: #503db2; }

        .status-active { color: #c47b00; font-weight: bold; }
        .status-paid { color: #08734f; font-weight: bold; }
        .status-cancelled { color: #b42318; font-weight: bold; }

        .payment-select { font-size: 15px; }

        @media (max-width: 800px) {
            .form-grid { grid-template-columns: 1fr; }
            .form-group.full { grid-column: auto; }
            .container { width: 94%; }
            .page-header h1 { font-size: 22px; }
            .rate-banner { flex-direction: column; gap: 10px; text-align: center; }
        }
    </style>

</head>

<body>

<div class="container">

    <div class="page-header">
        <h1>
            <i class="fas fa-hand-holding-dollar"></i>
            د شخصي قرضونو مدیریت
        </h1>
        <p>
            د دوکاندار شخصي قرضونو، افغانۍ، ډالرو او بېرته ورکړل شوو پیسو مدیریت
        </p>
        <a href="admin_dashboard.php" class="back-dashboard-btn">
            ← Back to Dashboard
        </a>
    </div>

    <!-- ✅ د اوسني USD نرخ banner -->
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
        <div class="error-message">
            <i class="fas fa-exclamation-triangle"></i>
            د USD نرخ نه دی ټاکل شوی. مهرباني وکړئ لومړی
            <a href="exchange_rates_management.php" style="color:#a40000; font-weight:bold;">د تبادلې نرخ</a>
            په برخه کې نرخ اضافه کړئ. (د USD قرض لپاره اړین دی)
        </div>
    <?php endif; ?>

    <?php if ($successMsg !== ''): ?>
        <div class="message success-message">
            <i class="fas fa-check-circle"></i>
            <?php echo htmlspecialchars($successMsg, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <?php if ($errorMsg !== ''): ?>
        <div class="message error-message">
            <i class="fas fa-exclamation-circle"></i>
            <?php echo htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <!-- Statistics -->
    <div class="stats-grid">

        <div class="stat-card">
            <div class="label">ټول قرضونه</div>
            <div class="number"><?php echo $stats['total_loans']; ?></div>
        </div>

        <div class="stat-card afn">
            <div class="label">ټول اخیستل شوي قرضونه - AFN</div>
            <div class="number"><?php echo money($stats['borrowed_afn']); ?> AFN</div>
        </div>

        <div class="stat-card usd">
            <div class="label">ټول اخیستل شوي قرضونه - USD</div>
            <div class="number">$<?php echo money($stats['borrowed_usd']); ?></div>
        </div>

        <!-- ✅ د USD مجموعې په AFN کې -->
        <?php if ($stats['borrowed_usd_in_afn'] > 0): ?>
        <div class="stat-card afn">
            <div class="label">د USD قرضونو AFN معادل</div>
            <div class="number" style="color:#0f766e;"><?php echo money($stats['borrowed_usd_in_afn']); ?> AFN</div>
        </div>
        <?php endif; ?>

        <div class="stat-card afn">
            <div class="label">ورکړل شوي - AFN</div>
            <div class="number"><?php echo money($stats['paid_afn']); ?> AFN</div>
        </div>

        <div class="stat-card usd">
            <div class="label">ورکړل شوي - USD</div>
            <div class="number">$<?php echo money($stats['paid_usd']); ?></div>
        </div>

        <div class="stat-card afn">
            <div class="label">پاتې قرض - AFN</div>
            <div class="number"><?php echo money($stats['remaining_afn']); ?> AFN</div>
        </div>

        <div class="stat-card usd">
            <div class="label">پاتې قرض - USD</div>
            <div class="number">$<?php echo money($stats['remaining_usd']); ?></div>
        </div>

        <div class="stat-card">
            <div class="label">فعال قرضونه</div>
            <div class="number"><?php echo $stats['active_loans']; ?></div>
        </div>

    </div>

    <!-- Tabs -->
    <div class="tabs">
        <button type="button" class="tab-btn active" onclick="openTab('loans', this)">
            <i class="fas fa-list"></i> ټول قرضونه
        </button>
        <button type="button" class="tab-btn" onclick="openTab('add-loan', this)">
            <i class="fas fa-plus"></i> نوی قرض ثبت کړه
        </button>
        <button type="button" class="tab-btn" onclick="openTab('add-payment', this)">
            <i class="fas fa-money-bill-wave"></i> قرض ادا کړه
        </button>
        <button type="button" class="tab-btn" onclick="openTab('payments', this)">
            <i class="fas fa-history"></i> د ورکړل شوو پیسو تاریخچه
        </button>
    </div>

    <!-- ALL LOANS -->
    <div id="loans" class="tab-content active">
        <div class="card">
            <div class="card-title">
                <i class="fas fa-file-invoice-dollar"></i> د قرضونو لیست
            </div>

            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>قرض ورکوونکی</th>
                            <th>تلیفون</th>
                            <th>Currency</th>
                            <th>اصلي قرض</th>
                            <th>AFN معادل</th>
                            <th>ورکړل شوې پیسې</th>
                            <th>پاتې قرض</th>
                            <th>نېټه</th>
                            <th>حالت</th>
                            <th>عملیات</th>
                        </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($loans)): ?>
                        <tr><td colspan="11" class="empty-state">تر اوسه هیڅ قرض ثبت شوی نه دی.</td></tr>
                    <?php else: ?>
                        <?php foreach ($loans as $loan): ?>
                            <tr>
                                <td><?php echo (int)$loan['loan_id']; ?></td>
                                <td><strong><?php echo htmlspecialchars($loan['lender_name'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                <td><?php echo htmlspecialchars($loan['phone'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td>
                                    <?php if (strtoupper($loan['currency']) === 'USD'): ?>
                                        <span class="currency-badge currency-usd">USD - $</span>
                                    <?php else: ?>
                                        <span class="currency-badge currency-afn">AFN</span>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?php echo formatMoneyWithCurrency($loan['original_amount'], $loan['currency']); ?></strong></td>

                                <!-- ✅ AFN معادل -->
                                <td>
                                    <?php if (strtoupper($loan['currency']) === 'USD' && !empty($loan['amount_afn'])): ?>
                                        <strong style="color:#0f766e;"><?php echo money($loan['amount_afn']); ?> AFN</strong>
                                    <?php else: ?>
                                        <span style="color:#999;">-</span>
                                    <?php endif; ?>
                                </td>

                                <td><?php echo formatMoneyWithCurrency($loan['total_paid'], $loan['currency']); ?></td>
                                <td><strong><?php echo formatMoneyWithCurrency($loan['remaining_amount'], $loan['currency']); ?></strong></td>
                                <td><?php echo htmlspecialchars($loan['loan_date'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td>
                                    <?php if ($loan['status'] === 'active'): ?>
                                        <span class="status-active"><i class="fas fa-clock"></i> فعال</span>
                                    <?php elseif ($loan['status'] === 'paid'): ?>
                                        <span class="status-paid"><i class="fas fa-check-circle"></i> بشپړ ادا شوی</span>
                                    <?php else: ?>
                                        <span class="status-cancelled">لغوه شوی</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <form method="post" onsubmit="return confirm('ایا ډاډه یې چې دا قرض حذف کول غواړې؟ د دې قرض ټول Payments هم حذف کېږي.');">
                                        <input type="hidden" name="loan_id" value="<?php echo (int)$loan['loan_id']; ?>">
                                        <button type="submit" name="delete_loan" class="btn-danger">
                                            <i class="fas fa-trash"></i> حذف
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

    <!-- ADD LOAN -->
    <div id="add-loan" class="tab-content">
        <div class="card">
            <div class="card-title">
                <i class="fas fa-plus-circle"></i> نوی قرض ثبت کړه
            </div>

            <form method="post" action="" id="addLoanForm" autocomplete="off">

                <div class="form-grid">

                    <div class="form-group">
                        <label for="lender_name">د قرض ورکوونکي نوم</label>
                        <input type="text" id="lender_name" name="lender_name" required maxlength="150" placeholder="مثلاً احمد">
                    </div>

                    <div class="form-group">
                        <label for="phone">تلیفون</label>
                        <input type="text" id="phone" name="phone" maxlength="50" placeholder="اختیاري">
                    </div>

                    <div class="form-group">
                        <label for="original_amount">د قرض اندازه</label>
                        <input type="number" id="original_amount" name="original_amount" min="0.01" step="0.01" inputmode="decimal" required autocomplete="off" placeholder="مثلاً 10000" oninput="updateAfnEquivalent()">
                    </div>

                    <div class="form-group">
                        <label for="currency">د پیسو واحد</label>
                        <select id="currency" name="currency" required onchange="updateAfnEquivalent()">
                            <option value="AFN">AFN - افغانۍ</option>
                            <option value="USD">USD - ډالر</option>
                        </select>
                        <div class="currency-info">
                            <i class="fas fa-info-circle"></i>
                            د قرض لپاره افغانۍ یا ډالر انتخاب کړئ.
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="loan_date">د قرض اخیستلو نېټه</label>
                        <input type="date" id="loan_date" name="loan_date" value="<?php echo date('Y-m-d'); ?>" required>
                    </div>

                    <div class="form-group">
                        <label for="due_date">د بېرته ورکولو وروستۍ نېټه</label>
                        <input type="date" id="due_date" name="due_date">
                    </div>

                    <div class="form-group">
                        <label for="loan_payment_method">د پیسو ډول</label>
                        <select id="loan_payment_method" name="payment_method">
                            <option value="cash">نغدې پیسې</option>
                            <option value="bank">بانک</option>
                            <option value="card">کارت</option>
                        </select>
                    </div>

                    <div class="form-group full">
                        <label for="loan_notes">یادښت</label>
                        <textarea id="loan_notes" name="notes" placeholder="مثلاً له احمد څخه 10000 افغانۍ په قرض واخیستل شوې."></textarea>
                    </div>

                </div>

                <!-- ✅ د AFN معادل box -->
                <div id="afnEquivalentBox" class="afn-equivalent-box">
                    <i class="fas fa-calculator"></i>
                    <strong>د AFN معادل:</strong>
                    <span id="afnEquivalentText" style="font-size:18px; font-weight:bold; color:#0f766e;">0.00 AFN</span>
                </div>

                <button type="submit" name="add_loan" class="submit-btn">
                    <i class="fas fa-save"></i> قرض ثبت کړه
                </button>

            </form>
        </div>
    </div>

    <!-- ADD PAYMENT -->
    <div id="add-payment" class="tab-content">
        <div class="card">
            <div class="card-title">
                <i class="fas fa-money-bill-wave"></i> د قرض پیسې ادا کړه
            </div>

            <form method="post" action="" id="paymentForm" autocomplete="off">

                <div class="form-grid">

                    <div class="form-group full">
                        <label for="loan_id">قرض انتخاب کړه</label>
                        <select id="loan_id" name="loan_id" class="payment-select" required>
                            <option value="">قرض انتخاب کړئ</option>
                            <?php foreach ($loans as $loan): ?>
                                <?php if ($loan['status'] === 'active' && (float)$loan['remaining_amount'] > 0): ?>
                                    <option value="<?php echo (int)$loan['loan_id']; ?>" data-remaining="<?php echo htmlspecialchars($loan['remaining_amount'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo htmlspecialchars($loan['lender_name'], ENT_QUOTES, 'UTF-8'); ?>
                                        -
                                        <?php echo formatMoneyWithCurrency($loan['remaining_amount'], $loan['currency']); ?>
                                    </option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="payment_amount">د بېرته ورکړې اندازه</label>
                        <input type="number" id="payment_amount" name="amount" min="0.01" step="0.01" inputmode="decimal" required autocomplete="off" placeholder="مثلاً 5000">
                    </div>

                    <div class="form-group">
                        <label for="payment_date">نېټه</label>
                        <input type="date" id="payment_date" name="payment_date" value="<?php echo date('Y-m-d'); ?>" required>
                    </div>

                    <div class="form-group">
                        <label for="repayment_method">د پیسو ډول</label>
                        <select id="repayment_method" name="payment_method">
                            <option value="cash">نغدې پیسې</option>
                            <option value="bank">بانک</option>
                            <option value="card">کارت</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>Reference Number</label>
                        <input type="text" value="اتومات جوړېږي" readonly disabled>
                        <div class="currency-info">
                            <i class="fas fa-magic"></i>
                            Reference Number به سیستم په اتومات ډول جوړوي.
                        </div>
                    </div>

                    <div class="form-group full">
                        <label for="payment_notes">یادښت</label>
                        <textarea id="payment_notes" name="notes" placeholder="اختیاري یادښت"></textarea>
                    </div>

                </div>

                <button type="submit" name="add_payment" class="submit-btn">
                    <i class="fas fa-money-bill-wave"></i> پیسې ثبت کړه
                </button>

            </form>
        </div>
    </div>

    <!-- PAYMENT HISTORY -->
    <div id="payments" class="tab-content">
        <div class="card">
            <div class="card-title">
                <i class="fas fa-history"></i> د قرضونو د پیسو تاریخچه
            </div>

            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>قرض ورکوونکی</th>
                            <th>Currency</th>
                            <th>نېټه</th>
                            <th>اندازه</th>
                            <th>AFN معادل</th>
                            <th>د پیسو ډول</th>
                            <th>Reference</th>
                            <th>یادښت</th>
                            <th>عملیات</th>
                        </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($payments)): ?>
                        <tr><td colspan="10" class="empty-state">تر اوسه هیڅ Payment ثبت شوی نه دی.</td></tr>
                    <?php else: ?>
                        <?php foreach ($payments as $payment): ?>
                            <tr>
                                <td><?php echo (int)$payment['payment_id']; ?></td>
                                <td><?php echo htmlspecialchars($payment['lender_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td>
                                    <?php if (strtoupper($payment['currency'] ?? 'AFN') === 'USD'): ?>
                                        <span class="currency-badge currency-usd">USD - $</span>
                                    <?php else: ?>
                                        <span class="currency-badge currency-afn">AFN</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($payment['payment_date'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><strong><?php echo formatMoneyWithCurrency($payment['amount'], $payment['currency'] ?? 'AFN'); ?></strong></td>

                                <!-- ✅ AFN معادل -->
                                <td>
                                    <?php if (strtoupper($payment['currency'] ?? 'AFN') === 'USD' && !empty($payment['amount_afn'])): ?>
                                        <strong style="color:#0f766e;"><?php echo money($payment['amount_afn']); ?> AFN</strong>
                                    <?php else: ?>
                                        <span style="color:#999;">-</span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?php
                                    $method = $payment['payment_method'];
                                    if ($method === 'cash') echo 'نغدې پیسې';
                                    elseif ($method === 'bank') echo 'بانک';
                                    elseif ($method === 'card') echo 'کارت';
                                    else echo htmlspecialchars($method, ENT_QUOTES, 'UTF-8');
                                    ?>
                                </td>
                                <td><strong><?php echo htmlspecialchars($payment['reference_number'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                <td><?php echo htmlspecialchars($payment['notes'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td>
                                    <form method="post" onsubmit="return confirm('ایا ډاډه یې چې دا Payment حذف کول غواړې؟');">
                                        <input type="hidden" name="payment_id" value="<?php echo (int)$payment['payment_id']; ?>">
                                        <button type="submit" name="delete_payment" class="btn-danger">
                                            <i class="fas fa-trash"></i> حذف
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

</div>

<script>

/*
|--------------------------------------------------------------------------
| Tab System
|--------------------------------------------------------------------------
*/

function openTab(tabId, button)
{
    document.querySelectorAll('.tab-content').forEach(function(content) {
        content.classList.remove('active');
    });
    document.querySelectorAll('.tab-btn').forEach(function(btn) {
        btn.classList.remove('active');
    });
    const selectedTab = document.getElementById(tabId);
    if (selectedTab) selectedTab.classList.add('active');
    if (button) button.classList.add('active');
}

/*
|--------------------------------------------------------------------------
| ✅ د AFN معادل محاسبه
|--------------------------------------------------------------------------
*/

const currentUsdRate = <?php echo (float)$current_usd_rate; ?>;

function updateAfnEquivalent()
{
    const amountInput = document.getElementById('original_amount');
    const currencySelect = document.getElementById('currency');
    const box = document.getElementById('afnEquivalentBox');
    const text = document.getElementById('afnEquivalentText');

    if (!amountInput || !currencySelect || !box || !text) return;

    const amount = parseFloat(amountInput.value) || 0;
    const currency = currencySelect.value;

    if (currency === 'USD' && amount > 0 && currentUsdRate > 0) {
        const afn = amount * currentUsdRate;
        box.classList.add('show');
        text.textContent = afn.toFixed(2) + ' AFN';
    } else {
        box.classList.remove('show');
    }
}

/*
|--------------------------------------------------------------------------
| Amount Input Fix
|--------------------------------------------------------------------------
*/

document.addEventListener('DOMContentLoaded', function() {

    const amountInput = document.getElementById('original_amount');
    if (amountInput) {
        amountInput.disabled = false;
        amountInput.readOnly = false;
        amountInput.removeAttribute('disabled');
        amountInput.removeAttribute('readonly');
        amountInput.addEventListener('keydown', function(event) {
            if (event.key === 'e' || event.key === 'E') event.preventDefault();
        });
    }

    const paymentAmount = document.getElementById('payment_amount');
    if (paymentAmount) {
        paymentAmount.disabled = false;
        paymentAmount.readOnly = false;
        paymentAmount.removeAttribute('disabled');
        paymentAmount.removeAttribute('readonly');
        paymentAmount.addEventListener('keydown', function(event) {
            if (event.key === 'e' || event.key === 'E') event.preventDefault();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Prevent submit if amount is invalid
    |--------------------------------------------------------------------------
    */

    const addLoanForm = document.getElementById('addLoanForm');
    if (addLoanForm) {
        addLoanForm.addEventListener('submit', function(event) {
            const amount = document.getElementById('original_amount');
            if (!amount || amount.value.trim() === '' || parseFloat(amount.value) <= 0) {
                event.preventDefault();
                alert('مهرباني وکړئ د قرض اندازه ولیکئ.');
                amount.focus();
                return false;
            }
        });
    }

    const paymentForm = document.getElementById('paymentForm');
    if (paymentForm) {
        paymentForm.addEventListener('submit', function(event) {
            const amount = document.getElementById('payment_amount');
            const loan = document.getElementById('loan_id');
            if (!loan || loan.value === '') {
                event.preventDefault();
                alert('مهرباني وکړئ قرض انتخاب کړئ.');
                loan.focus();
                return false;
            }
            if (!amount || amount.value.trim() === '' || parseFloat(amount.value) <= 0) {
                event.preventDefault();
                alert('مهرباني وکړئ د بېرته ورکړې اندازه ولیکئ.');
                amount.focus();
                return false;
            }
        });
    }

    /*
    |--------------------------------------------------------------------------
    | When Loan Changes
    |--------------------------------------------------------------------------
    */

    const loanSelect = document.getElementById('loan_id');
    if (loanSelect) {
        loanSelect.addEventListener('change', function() {
            const selected = this.options[this.selectedIndex];
            const remaining = selected.getAttribute('data-remaining');
            const paymentAmount = document.getElementById('payment_amount');
            if (paymentAmount && remaining && paymentAmount.value === '') {
                paymentAmount.value = remaining;
            }
        });
    }

    // ✅ لومړنی تنظیم
    updateAfnEquivalent();
});

</script>

</body>

</html>