<?php

/*
|--------------------------------------------------------------------------
| FILE: cash_loan_management.php
|--------------------------------------------------------------------------
| Cash Loans Management + Exchange Rate Support
| Compatible with cash_loans table structure:
| loan_id, lender_name, phone, original_amount, remaining_amount,
| currency, loan_date, due_date, payment_method, status, notes,
| exchange_rate_id, exchange_rate, amount_afn, amount_usd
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
| Ensure Required Columns Exist
|--------------------------------------------------------------------------
*/

try {
    if (tableExists($pdo, 'cash_loans')) {
        $cols = [
            'lender_name'      => "VARCHAR(150) DEFAULT NULL",
            'phone'            => "VARCHAR(50) DEFAULT NULL",
            'original_amount'  => "DECIMAL(15,2) DEFAULT 0",
            'remaining_amount' => "DECIMAL(15,2) DEFAULT 0",
            'currency'         => "VARCHAR(10) NOT NULL DEFAULT 'AFN'",
            'loan_date'        => "DATE DEFAULT NULL",
            'due_date'         => "DATE DEFAULT NULL",
            'payment_method'   => "VARCHAR(50) DEFAULT 'cash'",
            'status'           => "VARCHAR(20) DEFAULT 'active'",
            'notes'            => "TEXT DEFAULT NULL",
            'exchange_rate_id' => "INT DEFAULT NULL",
            'exchange_rate'    => "DECIMAL(15,6) DEFAULT 1.000000",
            'amount_afn'       => "DECIMAL(15,2) DEFAULT 0",
            'amount_usd'       => "DECIMAL(15,2) DEFAULT 0",
            'full_name'        => "VARCHAR(150) DEFAULT NULL",
            'father_name'      => "VARCHAR(150) DEFAULT NULL",
            'loan_amount'      => "DECIMAL(15,2) DEFAULT 0",
            'address'          => "TEXT DEFAULT NULL"
        ];
        foreach ($cols as $col => $def) {
            if (!columnExists($pdo, 'cash_loans', $col)) {
                $pdo->exec("ALTER TABLE cash_loans ADD COLUMN $col $def");
            }
        }
    }

    if (tableExists($pdo, 'cash_loan_payments')) {
        $pcols = [
            'loan_id'        => "INT UNSIGNED NOT NULL DEFAULT 0",
            'payment_amount' => "DECIMAL(15,2) DEFAULT 0",
            'payment_date'   => "DATE DEFAULT NULL",
            'notes'          => "TEXT DEFAULT NULL",
            'currency'       => "VARCHAR(10) NOT NULL DEFAULT 'AFN'",
            'exchange_rate'  => "DECIMAL(15,6) DEFAULT 1.000000",
            'amount_afn'     => "DECIMAL(15,2) DEFAULT 0"
        ];
        foreach ($pcols as $col => $def) {
            if (!columnExists($pdo, 'cash_loan_payments', $col)) {
                $pdo->exec("ALTER TABLE cash_loan_payments ADD COLUMN $col $def");
            }
        }
    }
} catch (Throwable $e) {
    // ignore
}

/*
|--------------------------------------------------------------------------
| Helper Functions
|--------------------------------------------------------------------------
*/

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function tableExists($pdo, $table)
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS total
        FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
    ");
    $stmt->execute([$table]);
    return ((int)$stmt->fetch()['total'] > 0);
}

function columnExists($pdo, $table, $column)
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS total
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);
    return ((int)$stmt->fetch()['total'] > 0);
}

/*
|--------------------------------------------------------------------------
| CashLoan Class
|--------------------------------------------------------------------------
*/

class CashLoan
{
    private $pdo;

    public function __construct($pdo)
    {
        $this->pdo = $pdo;
    }

    /*
    |--------------------------------------------------------------------------
    | CREATE
    |--------------------------------------------------------------------------
    */
    public function create($lenderName, $phone, $amount, $currency, $loanDate, $dueDate, $paymentMethod, $notes)
    {
        $currency = strtoupper(trim((string)$currency));
        if (!in_array($currency, ['AFN', 'USD'], true)) $currency = 'AFN';

        // ✅ Exchange Rate
        $exchangeRateId = null;
        $exchangeRate = 1.0;

        if ($currency === 'USD') {
            $exchangeRateId = function_exists('getCurrentUsdRateId') ? getCurrentUsdRateId($this->pdo) : null;
            $exchangeRate = function_exists('getCurrentUsdRate') ? getCurrentUsdRate($this->pdo) : 0;
            if ($exchangeRate <= 0) {
                throw new Exception('USD rate is not set. Please add a rate in the Exchange Rate section first.');
            }
        }

        // ✅ AFN / USD equivalent
        if ($currency === 'USD') {
            $amountUsd = $amount;
            $amountAfn = $amount * $exchangeRate;
        } else {
            $amountAfn = $amount;
            $amountUsd = $exchangeRate > 0 ? $amount / $exchangeRate : 0;
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO cash_loans
            (lender_name, phone, original_amount, remaining_amount,
             currency, exchange_rate_id, exchange_rate, amount_afn, amount_usd,
             loan_date, due_date, payment_method, status, notes,
             full_name, father_name, loan_amount)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?)
        ");

        return $stmt->execute([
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
            $notes !== '' ? $notes : null,
            $lenderName,
            null,
            $amount
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | READ ALL
    |--------------------------------------------------------------------------
    */
    public function readAll()
    {
        return $this->pdo->query("
            SELECT *,
                   loan_id AS record_id
            FROM cash_loans
            ORDER BY loan_date DESC, loan_id DESC
        ")->fetchAll();
    }

    /*
    |--------------------------------------------------------------------------
    | READ ONE
    |--------------------------------------------------------------------------
    */
    public function readOne($id)
    {
        $stmt = $this->pdo->prepare("
            SELECT *,
                   loan_id AS record_id
            FROM cash_loans
            WHERE loan_id = ?
            LIMIT 1
        ");
        $stmt->execute([(int)$id]);
        return $stmt->fetch();
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE
    |--------------------------------------------------------------------------
    */
    public function update($id, $lenderName, $phone, $amount, $currency, $loanDate, $dueDate, $paymentMethod, $notes)
    {
        $currency = strtoupper(trim((string)$currency));
        if (!in_array($currency, ['AFN', 'USD'], true)) $currency = 'AFN';

        $exchangeRateId = null;
        $exchangeRate = 1.0;

        if ($currency === 'USD') {
            $exchangeRateId = function_exists('getCurrentUsdRateId') ? getCurrentUsdRateId($this->pdo) : null;
            $exchangeRate = function_exists('getCurrentUsdRate') ? getCurrentUsdRate($this->pdo) : 1.0;
            if ($exchangeRate <= 0) $exchangeRate = 1.0;
        }

        if ($currency === 'USD') {
            $amountUsd = $amount;
            $amountAfn = $amount * $exchangeRate;
        } else {
            $amountAfn = $amount;
            $amountUsd = $exchangeRate > 0 ? $amount / $exchangeRate : 0;
        }

        $stmt = $this->pdo->prepare("
            UPDATE cash_loans
            SET lender_name = ?,
                phone = ?,
                original_amount = ?,
                remaining_amount = ?,
                currency = ?,
                exchange_rate_id = ?,
                exchange_rate = ?,
                amount_afn = ?,
                amount_usd = ?,
                loan_date = ?,
                due_date = ?,
                payment_method = ?,
                notes = ?,
                full_name = ?,
                loan_amount = ?
            WHERE loan_id = ?
        ");

        return $stmt->execute([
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
            $notes !== '' ? $notes : null,
            $lenderName,
            $amount,
            (int)$id
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | DELETE
    |--------------------------------------------------------------------------
    */
    public function delete($id)
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("DELETE FROM cash_loan_payments WHERE loan_id = ?");
            $stmt->execute([(int)$id]);

            $stmt = $this->pdo->prepare("DELETE FROM cash_loans WHERE loan_id = ?");
            $stmt->execute([(int)$id]);

            if ($stmt->rowCount() !== 1) {
                throw new Exception('Loan not found or could not be deleted.');
            }

            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | SEARCH
    |--------------------------------------------------------------------------
    */
    public function search($keyword)
    {
        $keyword = '%' . $keyword . '%';
        $stmt = $this->pdo->prepare("
            SELECT *,
                   loan_id AS record_id
            FROM cash_loans
            WHERE lender_name LIKE ?
               OR phone LIKE ?
               OR CAST(loan_date AS CHAR) LIKE ?
               OR CAST(original_amount AS CHAR) LIKE ?
               OR notes LIKE ?
            ORDER BY loan_date DESC, loan_id DESC
        ");
        $stmt->execute([$keyword, $keyword, $keyword, $keyword, $keyword]);
        return $stmt->fetchAll();
    }

    /*
    |--------------------------------------------------------------------------
    | STATS
    |--------------------------------------------------------------------------
    */
    public function getTotalLoans()
    {
        return (float)$this->pdo->query("
            SELECT COALESCE(SUM(remaining_amount), 0) AS total
            FROM cash_loans
            WHERE status = 'active'
        ")->fetch()['total'];
    }

    public function getTotalLoansInAfn()
    {
        return (float)$this->pdo->query("
            SELECT COALESCE(SUM(
                CASE
                    WHEN currency = 'USD' AND amount_afn > 0 THEN amount_afn
                    ELSE remaining_amount
                END
            ), 0) AS total
            FROM cash_loans
            WHERE status = 'active'
        ")->fetch()['total'];
    }

    public function getCount()
    {
        return (int)$this->pdo->query("
            SELECT COUNT(*) AS total FROM cash_loans WHERE status = 'active'
        ")->fetch()['total'];
    }

    /*
    |--------------------------------------------------------------------------
    | ADD PAYMENT
    |--------------------------------------------------------------------------
    */
    public function addPayment($loanId, $paymentAmount, $paymentDate, $notes)
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("
                SELECT remaining_amount, currency, exchange_rate
                FROM cash_loans
                WHERE loan_id = ?
                LIMIT 1
                FOR UPDATE
            ");
            $stmt->execute([(int)$loanId]);
            $loanData = $stmt->fetch();

            if (!$loanData) {
                throw new Exception('Loan not found.');
            }

            $currentLoan = round((float)$loanData['remaining_amount'], 2);
            $paymentAmount = round((float)$paymentAmount, 2);

            if ($currentLoan <= 0) {
                throw new Exception('This loan has already been fully settled.');
            }
            if ($paymentAmount <= 0) {
                throw new Exception('Payment amount must be greater than zero.');
            }
            if ($paymentAmount > $currentLoan) {
                throw new Exception('Payment amount is greater than the remaining loan.');
            }

            $currency = $loanData['currency'] ?? 'AFN';
            $exchangeRate = (float)($loanData['exchange_rate'] ?? 1.0);
            if ($exchangeRate <= 0) $exchangeRate = 1.0;

            if ($currency === 'USD') {
                $amountAfn = $paymentAmount * $exchangeRate;
            } else {
                $amountAfn = $paymentAmount;
            }

            $stmt = $this->pdo->prepare("
                INSERT INTO cash_loan_payments
                (loan_id, payment_amount, payment_date, notes,
                 currency, exchange_rate, amount_afn)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $loanId,
                $paymentAmount,
                $paymentDate,
                $notes !== '' ? $notes : null,
                $currency,
                number_format($exchangeRate, 6, '.', ''),
                $amountAfn
            ]);

            $newRemaining = $currentLoan - $paymentAmount;
            if (abs($newRemaining) < 0.01) $newRemaining = 0;
            if ($newRemaining < 0) $newRemaining = 0;

            $newStatus = ($newRemaining <= 0) ? 'paid' : 'active';

            $stmt = $this->pdo->prepare("
                UPDATE cash_loans
                SET remaining_amount = ?,
                    loan_amount = ?,
                    status = ?
                WHERE loan_id = ?
            ");
            $stmt->execute([$newRemaining, $newRemaining, $newStatus, $loanId]);

            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | GET PAYMENTS
    |--------------------------------------------------------------------------
    */
    public function getPayments($loanId)
    {
        $stmt = $this->pdo->prepare("
            SELECT payment_id AS payment_record_id,
                   loan_id,
                   payment_amount,
                   currency,
                   exchange_rate,
                   amount_afn,
                   payment_date,
                   notes,
                   created_at
            FROM cash_loan_payments
            WHERE loan_id = ?
            ORDER BY payment_date DESC, payment_id DESC
        ");
        $stmt->execute([(int)$loanId]);
        return $stmt->fetchAll();
    }

    /*
    |--------------------------------------------------------------------------
    | TOTAL PAID
    |--------------------------------------------------------------------------
    */
    public function getTotalPaid($loanId)
    {
        $stmt = $this->pdo->prepare("
            SELECT COALESCE(SUM(payment_amount), 0) AS total
            FROM cash_loan_payments
            WHERE loan_id = ?
        ");
        $stmt->execute([(int)$loanId]);
        return (float)$stmt->fetch()['total'];
    }

    /*
    |--------------------------------------------------------------------------
    | DELETE PAYMENT
    |--------------------------------------------------------------------------
    */
    public function deletePayment($paymentId)
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("
                SELECT loan_id, payment_amount
                FROM cash_loan_payments
                WHERE payment_id = ?
                LIMIT 1
                FOR UPDATE
            ");
            $stmt->execute([(int)$paymentId]);
            $payment = $stmt->fetch();

            if (!$payment) {
                throw new Exception('Payment not found.');
            }

            $loanId = (int)$payment['loan_id'];
            $amount = round((float)$payment['payment_amount'], 2);

            $stmt = $this->pdo->prepare("
                SELECT remaining_amount, original_amount
                FROM cash_loans
                WHERE loan_id = ?
                LIMIT 1
                FOR UPDATE
            ");
            $stmt->execute([$loanId]);
            $loanData = $stmt->fetch();

            if (!$loanData) {
                throw new Exception('The loan related to this payment was not found.');
            }

            $newRemaining = (float)$loanData['remaining_amount'] + $amount;
            $originalAmount = (float)$loanData['original_amount'];
            if ($newRemaining > $originalAmount) $newRemaining = $originalAmount;

            $stmt = $this->pdo->prepare("
                UPDATE cash_loans
                SET remaining_amount = ?,
                    loan_amount = ?,
                    status = 'active'
                WHERE loan_id = ?
            ");
            $stmt->execute([$newRemaining, $newRemaining, $loanId]);

            $stmt = $this->pdo->prepare("
                DELETE FROM cash_loan_payments WHERE payment_id = ?
            ");
            $stmt->execute([(int)$paymentId]);

            if ($stmt->rowCount() !== 1) {
                throw new Exception('Payment could not be deleted.');
            }

            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
}

$loan = new CashLoan($pdo);

/*
|--------------------------------------------------------------------------
| Current USD Rate
|--------------------------------------------------------------------------
*/

$current_usd_rate = function_exists('getCurrentUsdRate') ? getCurrentUsdRate() : 0;

/*
|--------------------------------------------------------------------------
| POST HANDLERS
|--------------------------------------------------------------------------
*/

$action = $_GET['action'] ?? 'list';
$message = '';
$messageType = '';

// ✅ CREATE
if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $lenderName = trim($_POST['lender_name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $loanAmount = (float)($_POST['loan_amount'] ?? 0);
    $currency = strtoupper(trim($_POST['currency'] ?? 'AFN'));
    $loanDate = $_POST['loan_date'] ?? date('Y-m-d');
    $dueDate = $_POST['due_date'] ?? '';
    $paymentMethod = trim($_POST['payment_method'] ?? 'cash');
    $notes = trim($_POST['notes'] ?? '');

    $errors = [];
    if ($lenderName === '') $errors[] = 'Lender name is required.';
    if ($loanAmount <= 0) $errors[] = 'Loan amount must be greater than zero.';
    if (!in_array($currency, ['AFN', 'USD'], true)) $errors[] = 'Invalid currency.';
    if ($loanDate === '') $errors[] = 'Loan date is required.';
    if (!in_array($paymentMethod, ['cash', 'bank', 'card'], true)) $paymentMethod = 'cash';

    if (!$errors) {
        try {
            $loan->create($lenderName, $phone, $loanAmount, $currency, $loanDate, $dueDate, $paymentMethod, $notes);
            $_SESSION['success'] = 'Loan was recorded successfully.';
            header('Location: cash_loan_management.php');
            exit;
        } catch (Throwable $e) {
            $message = 'Error while saving the loan: ' . $e->getMessage();
            $messageType = 'danger';
        }
    } else {
        $message = implode('<br>', array_map('e', $errors));
        $messageType = 'danger';
    }
}

// ✅ EDIT
if ($action === 'edit' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $id = (int)($_POST['id'] ?? 0);
    $lenderName = trim($_POST['lender_name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $loanAmount = (float)($_POST['loan_amount'] ?? 0);
    $currency = strtoupper(trim($_POST['currency'] ?? 'AFN'));
    $loanDate = $_POST['loan_date'] ?? date('Y-m-d');
    $dueDate = $_POST['due_date'] ?? '';
    $paymentMethod = trim($_POST['payment_method'] ?? 'cash');
    $notes = trim($_POST['notes'] ?? '');

    $errors = [];
    if ($id <= 0) $errors[] = 'Invalid loan selected.';
    if ($lenderName === '') $errors[] = 'Lender name is required.';
    if ($loanAmount < 0) $errors[] = 'Loan amount cannot be negative.';
    if (!in_array($currency, ['AFN', 'USD'], true)) $errors[] = 'Invalid currency.';
    if ($loanDate === '') $errors[] = 'Loan date is required.';
    if (!in_array($paymentMethod, ['cash', 'bank', 'card'], true)) $paymentMethod = 'cash';

    if (!$errors) {
        try {
            $loan->update($id, $lenderName, $phone, $loanAmount, $currency, $loanDate, $dueDate, $paymentMethod, $notes);
            $_SESSION['success'] = 'Loan information was updated successfully.';
            header('Location: cash_loan_management.php');
            exit;
        } catch (Throwable $e) {
            $message = 'Error while updating the loan: ' . $e->getMessage();
            $messageType = 'danger';
        }
    } else {
        $message = implode('<br>', array_map('e', $errors));
        $messageType = 'danger';
    }
}

// ✅ PAYMENT
if ($action === 'payment' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $loanId = (int)($_POST['loan_id'] ?? 0);
    $paymentAmountRaw = trim($_POST['payment_amount'] ?? '');
    $paymentDate = $_POST['payment_date'] ?? date('Y-m-d');
    $notes = trim($_POST['notes'] ?? '');

    try {
        if ($loanId <= 0) throw new Exception('Invalid loan selected.');
        if ($paymentAmountRaw === '') throw new Exception('Please enter the repayment amount.');

        $digitMap = [
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
        ];
        $paymentAmountRaw = strtr($paymentAmountRaw, $digitMap);
        $paymentAmountRaw = str_replace(',', '', $paymentAmountRaw);

        if (!is_numeric($paymentAmountRaw)) throw new Exception('Repayment amount must be a number only.');

        $paymentAmount = (float)$paymentAmountRaw;
        if ($paymentAmount <= 0) throw new Exception('Repayment amount must be greater than zero.');

        $loanData = $loan->readOne($loanId);
        if (!$loanData) throw new Exception('Loan not found.');

        $remaining = (float)$loanData['remaining_amount'];
        if ($remaining <= 0) throw new Exception('This loan has already been settled.');

        if ($paymentAmount > $remaining) {
            throw new Exception('Repayment amount is greater than the remaining loan. Remaining loan: ' . number_format($remaining, 2));
        }

        $loan->addPayment($loanId, $paymentAmount, $paymentDate, $notes);
        $_SESSION['success'] = 'Loan repayment was recorded successfully.';
        header('Location: cash_loan_management.php?action=payment&id=' . $loanId);
        exit;

    } catch (Throwable $e) {
        $message = $e->getMessage();
        $messageType = 'danger';
    }
}

// ✅ DELETE PAYMENT
if ($action === 'delete_payment') {
    $paymentId = (int)($_GET['id'] ?? 0);
    $loanId = (int)($_GET['loan_id'] ?? 0);

    if ($paymentId <= 0) {
        $_SESSION['error'] = 'Invalid payment ID.';
    } else {
        try {
            $loan->deletePayment($paymentId);
            $_SESSION['success'] = 'Payment was deleted and the amount was added back to the loan.';
        } catch (Throwable $e) {
            $_SESSION['error'] = $e->getMessage();
        }
    }

    if ($loanId > 0) {
        header('Location: cash_loan_management.php?action=payment&id=' . $loanId);
    } else {
        header('Location: cash_loan_management.php');
    }
    exit;
}

// ✅ DELETE LOAN
if ($action === 'delete') {
    $id = (int)($_GET['id'] ?? 0);

    if ($id <= 0) {
        $_SESSION['error'] = 'Invalid ID.';
    } else {
        try {
            if ($loan->delete($id)) {
                $_SESSION['success'] = 'Loan was deleted successfully.';
            }
        } catch (Throwable $e) {
            $_SESSION['error'] = 'Error while deleting the loan: ' . $e->getMessage();
        }
    }

    header('Location: cash_loan_management.php');
    exit;
}

// ✅ SESSION MESSAGES
if (isset($_SESSION['success'])) {
    $message = $_SESSION['success'];
    $messageType = 'success';
    unset($_SESSION['success']);
}
if (isset($_SESSION['error'])) {
    $message = $_SESSION['error'];
    $messageType = 'danger';
    unset($_SESSION['error']);
}

/*
|--------------------------------------------------------------------------
| LOAD DATA
|--------------------------------------------------------------------------
*/

$searchTerm = trim($_GET['search'] ?? '');
$result = $searchTerm !== '' ? $loan->search($searchTerm) : $loan->readAll();
$totalLoans = $loan->getTotalLoans();
$totalLoansInAfn = $loan->getTotalLoansInAfn();
$totalCount = $loan->getCount();

$editData = null;
if ($action === 'edit' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $editId = (int)($_GET['id'] ?? 0);
    if ($editId > 0) {
        $editData = $loan->readOne($editId);
        if (!$editData) {
            $_SESSION['error'] = 'Loan not found.';
            header('Location: cash_loan_management.php');
            exit;
        }
    }
}

$paymentLoan = null;
$paymentHistory = [];
$paymentTotal = 0;

if ($action === 'payment' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $paymentLoanId = (int)($_GET['id'] ?? 0);
    if ($paymentLoanId > 0) {
        $paymentLoan = $loan->readOne($paymentLoanId);
        if (!$paymentLoan) {
            $_SESSION['error'] = 'Loan not found.';
            header('Location: cash_loan_management.php');
            exit;
        }
        $paymentHistory = $loan->getPayments($paymentLoanId);
        $paymentTotal = $loan->getTotalPaid($paymentLoanId);
    }
}

?>
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cash Loan Management</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        body { background: #f4f6f9; font-family: Arial, "Noto Sans Arabic", sans-serif; }
        .main-container { max-width: 1500px; margin: auto; padding: 25px; }
        .card { border: none; border-radius: 15px; box-shadow: 0 4px 18px rgba(0,0,0,.08); }
        .card-header { border-radius: 15px 15px 0 0 !important; }
        .stats-card { padding: 22px; border-radius: 15px; color: #fff; background: linear-gradient(135deg, #0d6efd, #6610f2); }
        .stats-card.afn { background: linear-gradient(135deg, #0f766e, #14b8a6); }
        .amount { font-weight: bold; color: #198754; }
        .remaining { font-weight: bold; color: #dc3545; }
        .phone { direction: ltr; text-align: left; white-space: nowrap; }
        .table th { white-space: nowrap; }
        .table td { vertical-align: middle; }
        .empty-state { padding: 55px 20px; text-align: center; }
        .empty-state i { font-size: 60px; color: #adb5bd; }
        .loan-person { font-weight: bold; }
        .payment-card { border-left: 4px solid #198754; }
        .payment-summary { background: #f8f9fa; border-radius: 12px; padding: 18px; }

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
            font-size: 20px;
            font-weight: bold;
            background: rgba(255,255,255,0.2);
            padding: 6px 15px;
            border-radius: 20px;
        }
        .rate-banner a { color: white; text-decoration: underline; }

        .afn-equivalent-box {
            background: #fef3c7;
            border-left: 4px solid #f59e0b;
            padding: 12px;
            border-radius: 8px;
            margin-top: 10px;
            display: none;
        }
        .afn-equivalent-box.show { display: block; }

        .currency-badge { display: inline-block; padding: 5px 9px; border-radius: 20px; font-size: 12px; font-weight: bold; }
        .currency-afn { background: #dff7f1; color: #08745d; }
        .currency-usd { background: #eeeaff; color: #503db2; }

        .payment-input {
            font-size: 20px !important;
            font-weight: bold;
            min-height: 52px;
            direction: ltr;
            text-align: left;
            background: #ffffff !important;
            color: #000000 !important;
            opacity: 1 !important;
            pointer-events: auto !important;
            user-select: text !important;
            cursor: text !important;
        }
        .payment-input:focus { border-color: #198754 !important; box-shadow: 0 0 0 .25rem rgba(25,135,84,.25) !important; outline: none !important; }
        .payment-input::placeholder { color: #999; opacity: 1; }

        @media (max-width: 768px) {
            .main-container { padding: 12px; }
            .table { font-size: 13px; }
            .btn { font-size: 13px; }
            .payment-input { font-size: 22px !important; min-height: 56px; }
            .rate-banner { flex-direction: column; gap: 10px; text-align: center; }
        }
    </style>
</head>
<body>

<div class="main-container">

    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4">
        <div>
            <h2 class="mb-1">
                <i class="bi bi-cash-stack text-primary"></i>
                Cash Loan Management
            </h2>
            <p class="text-muted mb-0">
                Record, search, repay and manage personal cash loans
            </p>
        </div>
        <div class="d-flex gap-2 flex-wrap mt-3 mt-md-0">
            <a href="admin_dashboard.php" class="btn btn-secondary">
                <i class="bi bi-arrow-left-circle"></i> Back to Dashboard
            </a>
            <a href="exchange_rates_management.php" class="btn btn-info">
                <i class="bi bi-currency-exchange"></i> Exchange Rate
            </a>
            <a href="?action=create" class="btn btn-success">
                <i class="bi bi-plus-circle"></i> New Loan
            </a>
        </div>
    </div>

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
            USD rate is not set. Please add a rate in the
            <a href="exchange_rates_management.php" class="alert-link">Exchange Rate</a>
            section first. (Required for USD loans)
        </div>
    <?php endif; ?>

    <div class="row mb-4">
        <div class="col-md-4 mb-3">
            <div class="stats-card h-100">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div>Total Remaining Loans</div>
                        <h3 class="mb-0 mt-2"><?= number_format($totalLoans, 2) ?></h3>
                    </div>
                    <i class="bi bi-wallet2 fs-1"></i>
                </div>
            </div>
        </div>

        <div class="col-md-4 mb-3">
            <div class="stats-card afn h-100">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div>Remaining Loans in AFN Equivalent</div>
                        <h3 class="mb-0 mt-2"><?= number_format($totalLoansInAfn, 2) ?> AFN</h3>
                    </div>
                    <i class="bi bi-cash-coin fs-1"></i>
                </div>
            </div>
        </div>

        <div class="col-md-4 mb-3">
            <div class="card h-100">
                <div class="card-body d-flex justify-content-between align-items-center">
                    <div>
                        <div class="text-muted">Number of Active Loans</div>
                        <h2 class="mb-0 mt-2"><?= $totalCount ?></h2>
                    </div>
                    <i class="bi bi-file-earmark-text fs-1 text-primary"></i>
                </div>
            </div>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-<?= e($messageType) ?> alert-dismissible fade show">
            <?= $message ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($action === 'create'): ?>
        <div class="row justify-content-center">
            <div class="col-lg-9">
                <div class="card">
                    <div class="card-header bg-success text-white">
                        <h5 class="mb-0"><i class="bi bi-plus-circle"></i> Record New Cash Loan</h5>
                    </div>
                    <div class="card-body p-4">
                        <form method="POST" action="?action=create" id="createForm">
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Lender Name <span class="text-danger">*</span></label>
                                    <input type="text" name="lender_name" class="form-control" required value="<?= e($_POST['lender_name'] ?? '') ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Phone</label>
                                    <input type="text" name="phone" class="form-control" placeholder="07XXXXXXXX" value="<?= e($_POST['phone'] ?? '') ?>">
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Loan Amount <span class="text-danger">*</span></label>
                                    <input type="number" step="0.01" min="0.01" name="loan_amount" id="loan_amount" class="form-control" required value="<?= e($_POST['loan_amount'] ?? '') ?>" oninput="updateAfnEquivalent()">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Currency <span class="text-danger">*</span></label>
                                    <select name="currency" id="currency" class="form-select" required onchange="updateAfnEquivalent()">
                                        <option value="AFN" <?= (($_POST['currency'] ?? 'AFN') === 'AFN') ? 'selected' : '' ?>>AFN - Afghani</option>
                                        <option value="USD" <?= (($_POST['currency'] ?? '') === 'USD') ? 'selected' : '' ?>>USD - Dollar</option>
                                    </select>
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Loan Date <span class="text-danger">*</span></label>
                                    <input type="date" name="loan_date" class="form-control" required value="<?= e($_POST['loan_date'] ?? date('Y-m-d')) ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Due Date</label>
                                    <input type="date" name="due_date" class="form-control" value="<?= e($_POST['due_date'] ?? '') ?>">
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Payment Method</label>
                                <select name="payment_method" class="form-select">
                                    <option value="cash" <?= (($_POST['payment_method'] ?? 'cash') === 'cash') ? 'selected' : '' ?>>Cash</option>
                                    <option value="bank" <?= (($_POST['payment_method'] ?? '') === 'bank') ? 'selected' : '' ?>>Bank</option>
                                    <option value="card" <?= (($_POST['payment_method'] ?? '') === 'card') ? 'selected' : '' ?>>Card</option>
                                </select>
                            </div>

                            <div id="afnEquivalentBox" class="afn-equivalent-box">
                                <i class="bi bi-calculator"></i>
                                <strong>AFN Equivalent:</strong>
                                <span id="afnEquivalentText" style="font-size:18px; font-weight:bold; color:#0f766e;">0.00 AFN</span>
                            </div>

                            <div class="mb-3 mt-3">
                                <label class="form-label">Notes</label>
                                <textarea name="notes" class="form-control" rows="3"><?= e($_POST['notes'] ?? '') ?></textarea>
                            </div>

                            <div class="d-flex justify-content-between">
                                <a href="cash_loan_management.php" class="btn btn-secondary">
                                    <i class="bi bi-arrow-left"></i> Back
                                </a>
                                <button type="submit" class="btn btn-success">
                                    <i class="bi bi-save"></i> Save
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($action === 'edit' && $editData): ?>
        <div class="row justify-content-center">
            <div class="col-lg-9">
                <div class="card">
                    <div class="card-header bg-warning">
                        <h5 class="mb-0"><i class="bi bi-pencil"></i> Edit Loan Information</h5>
                    </div>
                    <div class="card-body p-4">
                        <form method="POST" action="?action=edit">
                            <input type="hidden" name="id" value="<?= (int)$editData['record_id'] ?>">

                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Lender Name</label>
                                    <input type="text" name="lender_name" class="form-control" required value="<?= e($editData['lender_name'] ?? '') ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Phone</label>
                                    <input type="text" name="phone" class="form-control" value="<?= e($editData['phone'] ?? '') ?>">
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Remaining Loan</label>
                                    <input type="number" step="0.01" min="0" name="loan_amount" class="form-control" required value="<?= e($editData['remaining_amount'] ?? 0) ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Currency</label>
                                    <select name="currency" class="form-select" required>
                                        <option value="AFN" <?= ($editData['currency'] ?? 'AFN') === 'AFN' ? 'selected' : '' ?>>AFN - Afghani</option>
                                        <option value="USD" <?= ($editData['currency'] ?? '') === 'USD' ? 'selected' : '' ?>>USD - Dollar</option>
                                    </select>
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Loan Date</label>
                                    <input type="date" name="loan_date" class="form-control" required value="<?= e($editData['loan_date'] ?? date('Y-m-d')) ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Due Date</label>
                                    <input type="date" name="due_date" class="form-control" value="<?= e($editData['due_date'] ?? '') ?>">
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Payment Method</label>
                                <select name="payment_method" class="form-select">
                                    <option value="cash" <?= ($editData['payment_method'] ?? 'cash') === 'cash' ? 'selected' : '' ?>>Cash</option>
                                    <option value="bank" <?= ($editData['payment_method'] ?? '') === 'bank' ? 'selected' : '' ?>>Bank</option>
                                    <option value="card" <?= ($editData['payment_method'] ?? '') === 'card' ? 'selected' : '' ?>>Card</option>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Notes</label>
                                <textarea name="notes" class="form-control" rows="3"><?= e($editData['notes'] ?? '') ?></textarea>
                            </div>

                            <div class="d-flex justify-content-between">
                                <a href="cash_loan_management.php" class="btn btn-secondary">Back</a>
                                <button type="submit" class="btn btn-warning">
                                    <i class="bi bi-save"></i> Save Changes
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($action === 'payment' && $paymentLoan): ?>
        <?php $remainingAmount = round((float)$paymentLoan['remaining_amount'], 2); ?>
        <?php $paymentCurrency = $paymentLoan['currency'] ?? 'AFN'; ?>

        <div class="row justify-content-center">
            <div class="col-lg-10">
                <div class="card mb-4 payment-card">
                    <div class="card-header bg-success text-white">
                        <h5 class="mb-0"><i class="bi bi-cash-coin"></i> Loan Repayment</h5>
                    </div>
                    <div class="card-body">
                        <div class="row mb-4">
                            <div class="col-md-3">
                                <div class="text-muted">Name</div>
                                <h5><?= e($paymentLoan['lender_name'] ?? '-') ?></h5>
                            </div>
                            <div class="col-md-3">
                                <div class="text-muted">Phone</div>
                                <h5 class="phone"><?= e($paymentLoan['phone'] ?? '-') ?></h5>
                            </div>
                            <div class="col-md-3">
                                <div class="text-muted">Currency</div>
                                <h5>
                                    <?php if (strtoupper($paymentCurrency) === 'USD'): ?>
                                        <span class="currency-badge currency-usd">USD - $</span>
                                    <?php else: ?>
                                        <span class="currency-badge currency-afn">AFN</span>
                                    <?php endif; ?>
                                </h5>
                            </div>
                            <div class="col-md-3">
                                <div class="text-muted">Loan Date</div>
                                <h5><?= e($paymentLoan['loan_date'] ?? '-') ?></h5>
                            </div>
                        </div>

                        <div class="row mb-4">
                            <div class="col-md-4">
                                <div class="text-muted">Original Loan</div>
                                <h4>
                                    <?= number_format((float)($paymentLoan['original_amount'] ?? 0), 2) ?>
                                    <?= strtoupper($paymentCurrency) === 'USD' ? 'USD' : 'AFN' ?>
                                </h4>
                            </div>
                            <div class="col-md-4">
                                <div class="text-muted">Current Remaining Loan</div>
                                <h4 class="text-danger">
                                    <?= number_format($remainingAmount, 2) ?>
                                    <?= strtoupper($paymentCurrency) === 'USD' ? 'USD' : 'AFN' ?>
                                </h4>
                            </div>
                            <div class="col-md-4">
                                <div class="text-muted">Total Paid So Far</div>
                                <h4 class="text-success">
                                    <?= number_format($paymentTotal, 2) ?>
                                    <?= strtoupper($paymentCurrency) === 'USD' ? 'USD' : 'AFN' ?>
                                </h4>
                            </div>
                        </div>

                        <?php if ($remainingAmount > 0): ?>
                            <form method="POST" action="?action=payment" id="paymentForm">
                                <input type="hidden" name="loan_id" value="<?= (int)$paymentLoan['record_id'] ?>">

                                <div class="row">
                                    <div class="col-md-4 mb-3">
                                        <label class="form-label fw-bold">
                                            Repayment Amount <span class="text-danger">*</span>
                                        </label>
                                        <div class="input-group">
                                            <input type="text" name="payment_amount" id="payment_amount" class="form-control payment-input" inputmode="decimal" autocomplete="off" placeholder="e.g. 1000" required autofocus>
                                            <span class="input-group-text">
                                                <?= strtoupper($paymentCurrency) === 'USD' ? '$' : 'AFN' ?>
                                            </span>
                                        </div>
                                        <div class="form-text text-primary">
                                            Maximum payment: <strong><?= number_format($remainingAmount, 2) ?></strong>
                                        </div>
                                    </div>

                                    <div class="col-md-4 mb-3">
                                        <label class="form-label">Payment Date</label>
                                        <input type="date" name="payment_date" class="form-control" required value="<?= date('Y-m-d') ?>">
                                    </div>

                                    <div class="col-md-4 mb-3">
                                        <label class="form-label">Notes</label>
                                        <input type="text" name="notes" class="form-control" placeholder="Optional">
                                    </div>
                                </div>

                                <div class="d-flex justify-content-between align-items-center">
                                    <a href="cash_loan_management.php" class="btn btn-secondary">
                                        <i class="bi bi-arrow-left"></i> Back
                                    </a>
                                    <button type="submit" class="btn btn-success">
                                        <i class="bi bi-check-circle"></i> Record Payment
                                    </button>
                                </div>
                            </form>
                        <?php else: ?>
                            <div class="alert alert-success">
                                <i class="bi bi-check-circle-fill"></i> This loan has been fully settled.
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header bg-white">
                        <h5 class="mb-0"><i class="bi bi-clock-history text-primary"></i> Payment History</h5>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>#</th>
                                        <th>Payment Amount</th>
                                        <th>AFN Equivalent</th>
                                        <th>Date</th>
                                        <th>Notes</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php if (!empty($paymentHistory)): ?>
                                    <?php $paymentCounter = 1; ?>
                                    <?php foreach ($paymentHistory as $payment): ?>
                                        <tr>
                                            <td><?= $paymentCounter++ ?></td>
                                            <td class="amount">
                                                <?= number_format((float)$payment['payment_amount'], 2) ?>
                                                <?= strtoupper($payment['currency'] ?? 'AFN') === 'USD' ? 'USD' : 'AFN' ?>
                                            </td>
                                            <td>
                                                <?php if (strtoupper($payment['currency'] ?? 'AFN') === 'USD' && !empty($payment['amount_afn'])): ?>
                                                    <strong style="color:#0f766e;"><?= number_format((float)$payment['amount_afn'], 2) ?> AFN</strong>
                                                <?php else: ?>
                                                    <span style="color:#999;">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= e($payment['payment_date'] ?? '-') ?></td>
                                            <td><?= e($payment['notes'] ?? '-') ?></td>
                                            <td>
                                                <button type="button" class="btn btn-sm btn-danger" onclick="confirmPaymentDelete(<?= (int)$payment['payment_record_id'] ?>, <?= (int)$paymentLoan['record_id'] ?>)">
                                                    <i class="bi bi-trash"></i> Delete
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" class="text-center text-muted p-4">
                                            <div class="empty-state py-4">
                                                <i class="bi bi-inbox"></i>
                                                <h5 class="mt-3">No repayments have been recorded yet.</h5>
                                            </div>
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
    <?php endif; ?>

    <?php if ($action === 'list' || $action === 'edit'): ?>
        <div class="card mb-4">
            <div class="card-body">
                <form method="GET">
                    <div class="row g-2">
                        <div class="col-md-10">
                            <input type="text" name="search" class="form-control" placeholder="Search by name, phone, date or amount..." value="<?= e($searchTerm) ?>">
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-primary w-100">
                                <i class="bi bi-search"></i> Search
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header bg-white">
                <h5 class="mb-0">
                    <i class="bi bi-list-ul text-primary"></i> Loans List
                    <span class="badge bg-secondary"><?= count($result) ?></span>
                </h5>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>Lender Name</th>
                                <th>Phone</th>
                                <th>Currency</th>
                                <th>Original Loan</th>
                                <th>Remaining Loan</th>
                                <th>AFN Equivalent</th>
                                <th>Date</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!empty($result)): ?>
                            <?php $counter = 1; ?>
                            <?php foreach ($result as $row): ?>
                                <?php
                                    $remainingLoan = (float)($row['remaining_amount'] ?? 0);
                                    $originalLoan = (float)($row['original_amount'] ?? 0);
                                    $rowCurrency = strtoupper($row['currency'] ?? 'AFN');
                                    $rowStatus = $row['status'] ?? 'active';
                                ?>
                                <tr>
                                    <td><?= $counter++ ?></td>
                                    <td class="loan-person"><?= e($row['lender_name'] ?? '-') ?></td>
                                    <td class="phone"><?= e($row['phone'] ?? '-') ?></td>
                                    <td>
                                        <?php if ($rowCurrency === 'USD'): ?>
                                            <span class="currency-badge currency-usd">USD</span>
                                        <?php else: ?>
                                            <span class="currency-badge currency-afn">AFN</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= number_format($originalLoan, 2) ?>
                                        <?= $rowCurrency === 'USD' ? 'USD' : 'AFN' ?>
                                    </td>
                                    <td>
                                        <?php if ($remainingLoan > 0): ?>
                                            <span class="remaining">
                                                <?= number_format($remainingLoan, 2) ?>
                                                <?= $rowCurrency === 'USD' ? 'USD' : 'AFN' ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="badge bg-success">Fully Settled</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($rowCurrency === 'USD' && !empty($row['amount_afn'])): ?>
                                            <strong style="color:#0f766e;"><?= number_format((float)$row['amount_afn'], 2) ?> AFN</strong>
                                        <?php else: ?>
                                            <span style="color:#999;">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($row['loan_date'] ?? '-') ?></td>
                                    <td>
                                        <?php if ($rowStatus === 'paid' || $remainingLoan <= 0): ?>
                                            <span class="badge bg-success">Settled</span>
                                        <?php elseif ($rowStatus === 'cancelled'): ?>
                                            <span class="badge bg-danger">Cancelled</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark">Active</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="btn-group btn-group-sm">
                                            <?php if ($remainingLoan > 0): ?>
                                                <a href="?action=payment&id=<?= (int)$row['record_id'] ?>" class="btn btn-success" title="Loan repayment">
                                                    <i class="bi bi-cash-coin"></i>
                                                </a>
                                            <?php endif; ?>
                                            <a href="?action=edit&id=<?= (int)$row['record_id'] ?>" class="btn btn-warning" title="Edit">
                                                <i class="bi bi-pencil"></i>
                                            </a>
                                            <button type="button" class="btn btn-danger" title="Delete" onclick='confirmDelete(<?= (int)$row['record_id'] ?>, <?= json_encode($row['lender_name'] ?? '', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="10">
                                    <div class="empty-state">
                                        <i class="bi bi-inbox"></i>
                                        <h5 class="mt-3">No loans found</h5>
                                    </div>
                                </td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- DELETE LOAN MODAL -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-danger"><i class="bi bi-exclamation-triangle"></i> Delete Loan</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p>Are you sure you want to delete this loan?</p>
                <p id="deleteName" class="fw-bold text-danger"></p>
                <p class="small text-muted">The repayment history of this loan will also be deleted.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">No</button>
                <a id="deleteLink" href="#" class="btn btn-danger">Yes, Delete</a>
            </div>
        </div>
    </div>
</div>

<!-- DELETE PAYMENT MODAL -->
<div class="modal fade" id="deletePaymentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-danger"><i class="bi bi-exclamation-triangle"></i> Delete Payment</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p>Do you want to delete this repayment?</p>
                <p class="small text-muted">The payment amount will be added back to the person's loan.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">No</button>
                <a id="deletePaymentLink" href="#" class="btn btn-danger">Yes, Delete</a>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

<script>
const currentUsdRate = <?php echo (float)$current_usd_rate; ?>;

function updateAfnEquivalent()
{
    const amountInput = document.getElementById('loan_amount');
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

function confirmDelete(id, name) {
    document.getElementById('deleteName').textContent = name;
    document.getElementById('deleteLink').href = 'cash_loan_management.php?action=delete&id=' + encodeURIComponent(id);
    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('deleteModal'));
    modal.show();
}

function confirmPaymentDelete(paymentId, loanId) {
    document.getElementById('deletePaymentLink').href = 'cash_loan_management.php?action=delete_payment&id=' + encodeURIComponent(paymentId) + '&loan_id=' + encodeURIComponent(loanId);
    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('deletePaymentModal'));
    modal.show();
}

const paymentInput = document.getElementById('payment_amount');
if (paymentInput) {
    paymentInput.addEventListener('input', function () {
        let value = this.value;
        value = value.replace(/,/g, '').replace(/[^\d۰-۹٠-٩.]/g, '');
        const parts = value.split('.');
        if (parts.length > 2) {
            value = parts[0] + '.' + parts.slice(1).join('');
        }
        this.value = value;
    });

    paymentInput.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            const form = document.getElementById('paymentForm');
            if (form) form.requestSubmit();
        }
    });

    setTimeout(function () {
        paymentInput.focus();
        try {
            paymentInput.setSelectionRange(paymentInput.value.length, paymentInput.value.length);
        } catch (e) {}
    }, 300);
}

const paymentForm = document.getElementById('paymentForm');
if (paymentForm) {
    paymentForm.addEventListener('submit', function (event) {
        const input = document.getElementById('payment_amount');
        if (!input) return;

        let raw = input.value.trim();
        const digits = {
            '۰':'0','۱':'1','۲':'2','۳':'3','۴':'4','۵':'5','۶':'6','۷':'7','۸':'8','۹':'9',
            '٠':'0','١':'1','٢':'2','٣':'3','٤':'4','٥':'5','٦':'6','٧':'7','٨':'8','٩':'9'
        };
        raw = raw.replace(/[۰-۹٠-٩]/g, function (c) { return digits[c]; });
        raw = raw.replace(/,/g, '');
        const amount = parseFloat(raw);
        const remaining = <?= json_encode($remainingAmount ?? 0) ?>;

        if (isNaN(amount) || amount <= 0) {
            event.preventDefault();
            alert('Please enter the repayment amount.');
            input.focus();
            return;
        }

        if (amount > remaining) {
            event.preventDefault();
            alert('Repayment amount is greater than the remaining loan.\nRemaining loan: ' + remaining.toFixed(2));
            input.focus();
            return;
        }
    });
}

updateAfnEquivalent();
</script>

</body>
</html>