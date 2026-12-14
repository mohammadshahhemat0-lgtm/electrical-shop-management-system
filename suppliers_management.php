<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/config.php';

$message = '';
$error = '';

/*
|--------------------------------------------------------------------------
| SUPPLIER MANAGEMENT WITH CURRENCY SUPPORT
|--------------------------------------------------------------------------
| Supported currencies:
| - AFN
| - USD
|
| USD rate is taken from exchange_rates according to the selected
| transaction date and time. The rate is saved with the supplier's
| opening balance so historical records do not depend on today's rate.
|
| Required extra columns in suppliers:
| supplier_phone
| supplier_address
| opening_amount
| opening_currency
| opening_exchange_rate
| opening_rate_date
| opening_rate_time
| opening_amount_afn
|--------------------------------------------------------------------------
*/

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function getExchangeRate(PDO $pdo, string $currency, string $date, string $time): float
{
    if ($currency === 'AFN') {
        return 1.0;
    }

    $stmt = $pdo->prepare("
        SELECT rate_to_afn
        FROM exchange_rates
        WHERE currency_code = 'USD'
          AND (
                rate_date < ?
                OR (rate_date = ? AND rate_time <= ?)
              )
        ORDER BY rate_date DESC, rate_time DESC, rate_id DESC
        LIMIT 1
    ");

    $stmt->execute([$date, $date, $time]);
    $rate = $stmt->fetchColumn();

    if ($rate === false || (float)$rate <= 0) {
        throw new Exception(
            "د ټاکل شوې نېټې او وخت لپاره د USD معتبر Exchange Rate پیدا نه شو."
        );
    }

    return (float)$rate;
}

function ensureSupplierColumns(PDO $pdo): void
{
    $columns = [
        'supplier_phone' => "ALTER TABLE suppliers ADD COLUMN supplier_phone VARCHAR(50) NULL AFTER supplier_name",
        'supplier_address' => "ALTER TABLE suppliers ADD COLUMN supplier_address VARCHAR(255) NULL AFTER supplier_phone",
        'opening_amount' => "ALTER TABLE suppliers ADD COLUMN opening_amount DECIMAL(18,2) NOT NULL DEFAULT 0.00 AFTER supplier_address",
        'opening_currency' => "ALTER TABLE suppliers ADD COLUMN opening_currency VARCHAR(3) NOT NULL DEFAULT 'AFN' AFTER opening_amount",
        'opening_exchange_rate' => "ALTER TABLE suppliers ADD COLUMN opening_exchange_rate DECIMAL(18,6) NOT NULL DEFAULT 1.000000 AFTER opening_currency",
        'opening_rate_date' => "ALTER TABLE suppliers ADD COLUMN opening_rate_date DATE NULL AFTER opening_exchange_rate",
        'opening_rate_time' => "ALTER TABLE suppliers ADD COLUMN opening_rate_time TIME NULL AFTER opening_rate_date",
        'opening_amount_afn' => "ALTER TABLE suppliers ADD COLUMN opening_amount_afn DECIMAL(18,2) NOT NULL DEFAULT 0.00 AFTER opening_rate_time"
    ];

    $stmt = $pdo->query("SHOW COLUMNS FROM suppliers");
    $existing = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $existing[$column['Field']] = true;
    }

    foreach ($columns as $name => $sql) {
        if (!isset($existing[$name])) {
            $pdo->exec($sql);
        }
    }
}

try {
    ensureSupplierColumns($pdo);
} catch (Throwable $e) {
    $error = "د Suppliers جدول ته د Currency برخې اضافه کول ناکام شول: " . $e->getMessage();
}

/*
|--------------------------------------------------------------------------
| ADD SUPPLIER
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_supplier'])) {

    $supplierName = trim($_POST['supplier_name'] ?? '');
    $phone = trim($_POST['supplier_phone'] ?? '');
    $address = trim($_POST['supplier_address'] ?? '');
    $amountInput = trim($_POST['opening_amount'] ?? '');
    $currency = strtoupper(trim($_POST['opening_currency'] ?? 'AFN'));
    $rateDate = trim($_POST['opening_rate_date'] ?? '');
    $rateTime = trim($_POST['opening_rate_time'] ?? '');

    if ($amountInput === '') {
        $amount = 0.0;
    } elseif (is_numeric($amountInput)) {
        $amount = (float)$amountInput;
    } else {
        $amount = -1;
    }

    if ($rateDate === '') {
        $rateDate = date('Y-m-d');
    }

    if ($rateTime === '') {
        $rateTime = date('H:i:s');
    } elseif (preg_match('/^\d{2}:\d{2}$/', $rateTime)) {
        $rateTime .= ':00';
    }

    if ($supplierName === '') {
        $error = "مهرباني وکړئ د Supplier نوم ولیکئ.";
    } elseif ($amount < 0) {
        $error = "Opening Amount منفي یا ناسم کېدای شي نه.";
    } elseif (!in_array($currency, ['AFN', 'USD'], true)) {
        $error = "یوازې AFN او USD استعمالېدای شي.";
    } else {
        try {
            $dateObject = DateTime::createFromFormat('Y-m-d', $rateDate);
            $timeObject = DateTime::createFromFormat('H:i:s', $rateTime);

            if (!$dateObject || $dateObject->format('Y-m-d') !== $rateDate) {
                throw new Exception("د Exchange Rate نېټه سمه نه ده.");
            }

            if (!$timeObject || $timeObject->format('H:i:s') !== $rateTime) {
                throw new Exception("د Exchange Rate وخت سم نه دی.");
            }

            $stmt = $pdo->prepare("
                SELECT supplier_id
                FROM suppliers
                WHERE supplier_name = ?
                LIMIT 1
            ");
            $stmt->execute([$supplierName]);

            if ($stmt->fetch(PDO::FETCH_ASSOC)) {
                throw new Exception("دا Supplier لا دمخه موجود دی.");
            }

            $exchangeRate = getExchangeRate(
                $pdo,
                $currency,
                $rateDate,
                $rateTime
            );

            $amountAfn = $amount * $exchangeRate;

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO suppliers
                (
                    supplier_name,
                    supplier_phone,
                    supplier_address,
                    current_balance,
                    opening_amount,
                    opening_currency,
                    opening_exchange_rate,
                    opening_rate_date,
                    opening_rate_time,
                    opening_amount_afn
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $supplierName,
                $phone !== '' ? $phone : null,
                $address !== '' ? $address : null,
                $amountAfn,
                $amount,
                $currency,
                $exchangeRate,
                $rateDate,
                $rateTime,
                $amountAfn
            ]);

            $pdo->commit();

            header("Location: suppliers_management.php?success=1");
            exit;

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = "Supplier ثبت نه شو: " . $e->getMessage();
        }
    }
}

/*
|--------------------------------------------------------------------------
| UPDATE SUPPLIER
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_supplier'])) {

    $supplierId = (int)($_POST['supplier_id'] ?? 0);
    $supplierName = trim($_POST['supplier_name'] ?? '');
    $phone = trim($_POST['supplier_phone'] ?? '');
    $address = trim($_POST['supplier_address'] ?? '');

    if ($supplierId <= 0) {
        $error = "د Supplier ID صحیح نه دی.";
    } elseif ($supplierName === '') {
        $error = "د Supplier نوم ضروري دی.";
    } else {
        try {
            $stmt = $pdo->prepare("
                SELECT supplier_id
                FROM suppliers
                WHERE supplier_name = ?
                  AND supplier_id != ?
                LIMIT 1
            ");
            $stmt->execute([$supplierName, $supplierId]);

            if ($stmt->fetch(PDO::FETCH_ASSOC)) {
                throw new Exception("د Supplier په همدې نوم بل Supplier موجود دی.");
            }

            /*
             * Balance is intentionally NOT edited here.
             * Financial balances must come from purchases/payments.
             */
            $stmt = $pdo->prepare("
                UPDATE suppliers
                SET
                    supplier_name = ?,
                    supplier_phone = ?,
                    supplier_address = ?
                WHERE supplier_id = ?
            ");

            $stmt->execute([
                $supplierName,
                $phone !== '' ? $phone : null,
                $address !== '' ? $address : null,
                $supplierId
            ]);

            header("Location: suppliers_management.php?updated=1");
            exit;

        } catch (Throwable $e) {
            $error = "Supplier Update نه شو: " . $e->getMessage();
        }
    }
}

/*
|--------------------------------------------------------------------------
| DELETE SUPPLIER
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_supplier'])) {

    $supplierId = (int)($_POST['supplier_id'] ?? 0);

    if ($supplierId <= 0) {
        $error = "د Supplier ID صحیح نه دی.";
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT supplier_id, supplier_name, current_balance
                FROM suppliers
                WHERE supplier_id = ?
                LIMIT 1
            ");
            $stmt->execute([$supplierId]);

            $supplier = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$supplier) {
                throw new Exception("Supplier پیدا نه شو.");
            }

            $balance = (float)$supplier['current_balance'];

            if (abs($balance) > 0.001) {
                throw new Exception(
                    "دا Supplier نه شي حذف کېدای، ځکه Current Balance یې "
                    . number_format($balance, 2)
                    . " AFN دی. لومړی حساب تصفیه کړئ."
                );
            }

            $stmt = $pdo->prepare("
                SELECT purchase_id
                FROM purchases
                WHERE supplier_id = ?
            ");
            $stmt->execute([$supplierId]);

            $purchaseIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

            if (!empty($purchaseIds)) {
                $placeholders = implode(',', array_fill(0, count($purchaseIds), '?'));

                $stmt = $pdo->prepare("
                    DELETE FROM purchase_items
                    WHERE purchase_id IN ($placeholders)
                ");
                $stmt->execute($purchaseIds);

                $stmt = $pdo->prepare("
                    DELETE FROM purchases
                    WHERE purchase_id IN ($placeholders)
                ");
                $stmt->execute($purchaseIds);
            }

            $stmt = $pdo->prepare("
                DELETE FROM supplier_payments
                WHERE supplier_id = ?
            ");
            $stmt->execute([$supplierId]);

            $stmt = $pdo->prepare("
                DELETE FROM suppliers
                WHERE supplier_id = ?
            ");
            $stmt->execute([$supplierId]);

            if ($stmt->rowCount() !== 1) {
                throw new Exception("Supplier حذف نه شو.");
            }

            $pdo->commit();

            header("Location: suppliers_management.php?deleted=1");
            exit;

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = "Supplier Delete نه شو: " . $e->getMessage();
        }
    }
}

/*
|--------------------------------------------------------------------------
| EDIT SUPPLIER
|--------------------------------------------------------------------------
*/

$editSupplier = null;

if (isset($_GET['edit'])) {

    $editId = (int)$_GET['edit'];

    if ($editId > 0) {
        try {
            $stmt = $pdo->prepare("
                SELECT
                    supplier_id,
                    supplier_name,
                    supplier_phone,
                    supplier_address,
                    current_balance,
                    opening_amount,
                    opening_currency,
                    opening_exchange_rate,
                    opening_rate_date,
                    opening_rate_time,
                    opening_amount_afn
                FROM suppliers
                WHERE supplier_id = ?
                LIMIT 1
            ");

            $stmt->execute([$editId]);
            $editSupplier = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$editSupplier) {
                $error = "Supplier پیدا نه شو.";
            }

        } catch (Throwable $e) {
            $error = "د Supplier معلومات ترلاسه نه شول: " . $e->getMessage();
        }
    }
}

/*
|--------------------------------------------------------------------------
| SEARCH
|--------------------------------------------------------------------------
*/

$search = trim($_GET['search'] ?? '');
$suppliers = [];

try {
    if ($search !== '') {
        $stmt = $pdo->prepare("
            SELECT
                supplier_id,
                supplier_name,
                supplier_phone,
                supplier_address,
                current_balance,
                opening_amount,
                opening_currency,
                opening_exchange_rate,
                opening_rate_date,
                opening_rate_time,
                opening_amount_afn
            FROM suppliers
            WHERE supplier_name LIKE ?
               OR supplier_phone LIKE ?
               OR supplier_address LIKE ?
            ORDER BY supplier_name ASC
        ");

        $like = '%' . $search . '%';
        $stmt->execute([$like, $like, $like]);

    } else {
        $stmt = $pdo->query("
            SELECT
                supplier_id,
                supplier_name,
                supplier_phone,
                supplier_address,
                current_balance,
                opening_amount,
                opening_currency,
                opening_exchange_rate,
                opening_rate_date,
                opening_rate_time,
                opening_amount_afn
            FROM suppliers
            ORDER BY supplier_name ASC
        ");
    }

    $suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    $error = "د Suppliers معلومات ترلاسه نه شول: " . $e->getMessage();
}

/*
|--------------------------------------------------------------------------
| CURRENT USD RATE
|--------------------------------------------------------------------------
*/

$currentUsdRate = null;

try {
    $stmt = $pdo->query("
        SELECT *
        FROM exchange_rates
        WHERE currency_code = 'USD'
        ORDER BY rate_date DESC, rate_time DESC, rate_id DESC
        LIMIT 1
    ");

    $currentUsdRate = $stmt->fetch(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    // Do not stop the page if rate lookup fails.
}

/*
|--------------------------------------------------------------------------
| MESSAGES
|--------------------------------------------------------------------------
*/

if (isset($_GET['success'])) {
    $message = "Supplier په بریالیتوب سره ثبت شو.";
}

if (isset($_GET['updated'])) {
    $message = "Supplier معلومات په بریالیتوب سره Update شول.";
}

if (isset($_GET['deleted'])) {
    $message = "Supplier او اړوند records په بریالیتوب سره حذف شول.";
}

?>
<!DOCTYPE html>
<html lang="ps" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Suppliers Management</title>

<style>
* {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 25px;
    background: #f4f7fb;
    color: #1f2937;
    font-family: Arial, Tahoma, sans-serif;
}

.container {
    width: 96%;
    max-width: 1350px;
    margin: auto;
}

.card {
    background: #fff;
    padding: 22px;
    border-radius: 12px;
    margin-bottom: 20px;
    box-shadow: 0 3px 15px rgba(0,0,0,.07);
}

.header {
    background: #07111f;
    color: #fff;
    padding: 22px;
    border-radius: 12px;
    margin-bottom: 20px;
}

.header h1 {
    margin: 0 0 8px;
}

.header p {
    margin: 0;
    opacity: .85;
}

.back-btn {
    display: inline-block;
    margin-top: 15px;
    padding: 10px 16px;
    background: #1e293b;
    color: #fff;
    text-decoration: none;
    border-radius: 6px;
}

.message,
.error {
    padding: 13px 15px;
    border-radius: 8px;
    margin-bottom: 18px;
}

.message {
    background: #e8f8ef;
    color: #176b3a;
    border: 1px solid #a8dfbe;
}

.error {
    background: #fdecec;
    color: #a32323;
    border: 1px solid #efb2b2;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 15px;
}

.form-group {
    margin-bottom: 14px;
}

.form-group label {
    display: block;
    margin-bottom: 7px;
    font-weight: bold;
}

input,
select,
textarea {
    width: 100%;
    padding: 11px 12px;
    border: 1px solid #d1d5db;
    border-radius: 7px;
    font-size: 14px;
    background: #fff;
}

textarea {
    min-height: 80px;
    resize: vertical;
}

input:focus,
select:focus,
textarea:focus {
    outline: none;
    border-color: #0f766e;
}

.balance-preview {
    padding: 11px 12px;
    border: 1px solid #bfdbfe;
    border-radius: 7px;
    background: #eff6ff;
    font-weight: bold;
    direction: ltr;
    text-align: left;
}

.info-box {
    background: #eff6ff;
    color: #1e40af;
    border: 1px solid #bfdbfe;
    padding: 12px;
    border-radius: 8px;
    margin-bottom: 16px;
    line-height: 1.7;
}

.buttons {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin-top: 10px;
}

button,
.btn {
    border: 0;
    border-radius: 7px;
    padding: 10px 17px;
    cursor: pointer;
    text-decoration: none;
    display: inline-block;
    font-size: 14px;
}

.btn-primary {
    background: #0f766e;
    color: #fff;
}

.btn-edit {
    background: #2563eb;
    color: #fff;
}

.btn-delete {
    background: #dc2626;
    color: #fff;
}

.btn-secondary {
    background: #64748b;
    color: #fff;
}

.search-form {
    display: flex;
    gap: 8px;
}

.search-form input {
    flex: 1;
}

.table-wrapper {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 1100px;
}

th,
td {
    padding: 11px 9px;
    border-bottom: 1px solid #e5e7eb;
    text-align: center;
    vertical-align: middle;
}

th {
    background: #f8fafc;
    font-weight: bold;
}

tr:hover td {
    background: #fafafa;
}

.currency-afn {
    background: #ecfdf5;
    color: #047857;
    padding: 4px 8px;
    border-radius: 15px;
    font-weight: bold;
}

.currency-usd {
    background: #e0f2fe;
    color: #075985;
    padding: 4px 8px;
    border-radius: 15px;
    font-weight: bold;
}

.amount {
    direction: ltr;
    text-align: center;
    font-weight: bold;
}

.actions {
    display: flex;
    justify-content: center;
    gap: 6px;
    flex-wrap: wrap;
}

.small {
    color: #6b7280;
    font-size: 12px;
}

@media (max-width: 800px) {
    body {
        padding: 10px;
    }

    .container {
        width: 100%;
    }

    .form-grid {
        grid-template-columns: 1fr;
    }

    .search-form {
        flex-direction: column;
    }
}
</style>
</head>

<body>

<div class="container">

    <div class="header">
        <h1>Suppliers Management</h1>       
          <p>
                Manage Supplier Information, AFN/USD Opening Balance, and Exchange Rates.
            </p>

        <a href="admin_dashboard.php" class="back-btn">
            ← Back to Dashboard
        </a>
    </div>

    <?php if ($message !== ''): ?>
        <div class="message"><?= e($message) ?></div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="error"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($editSupplier): ?>

        <div class="card">

            <h2>Supplier اصلاح کړئ</h2>

            <form method="POST" autocomplete="off">

                <input
                    type="hidden"
                    name="supplier_id"
                    value="<?= (int)$editSupplier['supplier_id'] ?>"
                >

                <div class="form-grid">

                    <div class="form-group">
                        <label>Supplier Name</label>
                        <input
                            type="text"
                            name="supplier_name"
                            value="<?= e($editSupplier['supplier_name']) ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label>د تلیفون شمېره</label>
                        <input
                            type="text"
                            name="supplier_phone"
                            value="<?= e($editSupplier['supplier_phone'] ?? '') ?>"
                            placeholder="07XXXXXXXX"
                        >
                    </div>

                    <div class="form-group">
                        <label>پته</label>
                        <textarea
                            name="supplier_address"
                            placeholder="د Supplier پته"
                        ><?= e($editSupplier['supplier_address'] ?? '') ?></textarea>
                    </div>

                    <div class="form-group">
                        <label>Current Balance</label>
                        <div class="balance-preview">
                            <?= number_format((float)$editSupplier['current_balance'], 2) ?> AFN
                        </div>
                        <div class="small">

                            The Current Balance cannot be changed here; it is updated through Purchases and Payments.

                        </div>
                    </div>

                </div>

                <div class="info-box">
                    <strong>Opening Balance:</strong>
                    <?= number_format((float)$editSupplier['opening_amount'], 2) ?>
                    <?= e($editSupplier['opening_currency']) ?>

                    <br>

                    <strong>ثبت شوی Exchange Rate:</strong>
                    <?= number_format((float)$editSupplier['opening_exchange_rate'], 6) ?>

                    AFN

                    <br>

                    <strong>AFN Equivalent:</strong>
                    <?= number_format((float)$editSupplier['opening_amount_afn'], 2) ?>
                    AFN

                    <?php if (!empty($editSupplier['opening_rate_date'])): ?>
                        <br>
                        <strong>Rate Date:</strong>
                        <?= e($editSupplier['opening_rate_date']) ?>

                        &nbsp;

                        <strong>Time:</strong>
                        <?= e(substr((string)$editSupplier['opening_rate_time'], 0, 5)) ?>
                    <?php endif; ?>
                </div>

                <div class="buttons">

                    <button
                        type="submit"
                        name="update_supplier"
                        class="btn btn-primary"
                    >
                        Update Supplier
                    </button>

                    <a
                        href="suppliers_management.php"
                        class="btn btn-secondary"
                    >
                        Cancel
                    </a>

                </div>

            </form>

        </div>

    <?php else: ?>

        <div class="card">

            <h2>Add new   Supplier  </h2>

                    <div class="info-box">
            <strong>Currency Rule:</strong>
            If the Opening Balance is in USD, the system will retrieve the USD Rate
            from the <strong>exchange_rates</strong> table according to the selected date and time
            and calculate the AFN Equivalent.
            <br>
            <?php if ($currentUsdRate): ?>
                Current Recorded USD Rate:
                <strong>
                    1 USD =
                    <?= number_format((float)$currentUsdRate['rate_to_afn'], 2) ?>
                    AFN
                </strong>
            <?php else: ?>
                No USD Exchange Rate has been recorded yet.
            <?php endif; ?>
        </div>

            <form method="POST" autocomplete="off">

                <div class="form-grid">

                    <div class="form-group">
                        <label>Supplier Name</label>
                        <input
                            type="text"
                            name="supplier_name"
                            placeholder="د Supplier نوم"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label> phone Number</label>
                        <input
                            type="text"
                            name="supplier_phone"
                            placeholder="07XXXXXXXX"
                        >
                    </div>

                    <div class="form-group">
                        <label>پته</label>
                        <textarea
                            name="supplier_address"
                            placeholder="د Supplier پته"
                        ></textarea>
                    </div>

                    <div class="form-group">
                        <label>Opening Amount</label>
                        <input
                            type="number"
                            name="opening_amount"
                            id="openingAmount"
                            value="0"
                            min="0"
                            step="0.01"
                        >
                    </div>

                    <div class="form-group">
                        <label>Currency</label>
                        <select
                            name="opening_currency"
                            id="openingCurrency"
                            onchange="updateCurrencyPreview()"
                        >
                            <option value="AFN">AFN - افغانۍ</option>
                            <option value="USD">USD - US Dollar</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>Exchange Rate Date</label>
                        <input
                            type="date"
                            name="opening_rate_date"
                            value="<?= e(date('Y-m-d')) ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label>Exchange Rate Time</label>
                        <input
                            type="time"
                            name="opening_rate_time"
                            value="<?= e(date('H:i')) ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label>AFN Equivalent Preview</label>
                        <div
                            class="balance-preview"
                            id="afnPreview"
                        >
                            0.00 AFN
                        </div>
                    </div>

                </div>

                <div class="info-box">
                            For USD, the system will use the latest available USD exchange rate
                            recorded before or at the selected date and time.
                            <br>
                            For AFN, the Exchange Rate is always <strong>1.000000</strong>.
                        </div>
                                        <div class="buttons">

                    <button
                        type="submit"
                        name="add_supplier"
                        class="btn btn-primary"
                    >
                        Supplier ثبت کړئ
                    </button>

                </div>

            </form>

        </div>

    <?php endif; ?>


    <div class="card">

        <h2>Supplier Search</h2>

        <form method="GET" class="search-form">

            <input
                type="text"
                name="search"
                value="<?= e($search) ?>"
                placeholder="د Supplier نوم، تلیفون یا پته ولټوئ..."
            >

            <button
                type="submit"
                class="btn btn-primary"
            >
                Search
            </button>

            <a
                href="suppliers_management.php"
                class="btn btn-secondary"
            >
                Clear
            </a>

        </form>

    </div>


    <div class="card">

        <h2>Suppliers</h2>

        <div class="table-wrapper">

            <table>

                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Supplier Name</th>
                        <th>Phone</th>
                        <th>Address</th>
                        <th>Opening</th>
                        <th>Rate</th>
                        <th>Opening AFN</th>
                        <th>Current Balance</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($suppliers)): ?>

                    <tr>
                        <td colspan="9">
                            No suppliers found.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($suppliers as $supplier): ?>

                        <tr>

                            <td>
                                <?= (int)$supplier['supplier_id'] ?>
                            </td>

                            <td>
                                <?= e($supplier['supplier_name']) ?>
                            </td>

                            <td dir="ltr">
                                <?= e($supplier['supplier_phone'] ?? '') ?>
                            </td>

                            <td>
                                <?= e($supplier['supplier_address'] ?? '') ?>
                            </td>

                            <td class="amount">

                                <span class="<?= $supplier['opening_currency'] === 'USD'
                                    ? 'currency-usd'
                                    : 'currency-afn' ?>">

                                    <?= number_format(
                                        (float)$supplier['opening_amount'],
                                        2
                                    ) ?>

                                    <?= e($supplier['opening_currency']) ?>

                                </span>

                            </td>

                            <td class="amount">
                                <?= number_format(
                                    (float)$supplier['opening_exchange_rate'],
                                    6
                                ) ?>
                            </td>

                            <td class="amount">
                                <?= number_format(
                                    (float)$supplier['opening_amount_afn'],
                                    2
                                ) ?>
                                AFN
                            </td>

                            <td class="amount">
                                <?= number_format(
                                    (float)$supplier['current_balance'],
                                    2
                                ) ?>
                                AFN
                            </td>

                            <td>

                                <div class="actions">

                                    <a
                                        href="suppliers_management.php?edit=<?= (int)$supplier['supplier_id'] ?>"
                                        class="btn btn-edit"
                                    >
                                        Edit
                                    </a>

                                    <form
                                        method="POST"
                                        style="display:inline;"
                                        onsubmit="return confirmSupplierDelete();"
                                    >

                                        <input
                                            type="hidden"
                                            name="supplier_id"
                                            value="<?= (int)$supplier['supplier_id'] ?>"
                                        >

                                        <button
                                            type="submit"
                                            name="delete_supplier"
                                            class="btn btn-delete"
                                        >
                                            Delete
                                        </button>

                                    </form>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>


<script>
function updateCurrencyPreview() {

    const amountInput = document.getElementById('openingAmount');
    const currencyInput = document.getElementById('openingCurrency');
    const preview = document.getElementById('afnPreview');

    if (!amountInput || !currencyInput || !preview) {
        return;
    }

    const amount = parseFloat(amountInput.value) || 0;
    const currency = currencyInput.value;

    /*
     * Browser preview:
     * For AFN, exact.
     * For USD, server uses the historical exchange rate.
     * Therefore the browser intentionally does not guess a USD rate.
     */
    if (currency === 'AFN') {
        preview.textContent = amount.toFixed(2) + ' AFN';
    } else {
        preview.textContent =
            'USD selected — AFN Equivalent will be calculated from the historical rate.';
    }
}

document.addEventListener('DOMContentLoaded', function () {
    updateCurrencyPreview();

    const amountInput = document.getElementById('openingAmount');
    const currencyInput = document.getElementById('openingCurrency');

    if (amountInput) {
        amountInput.addEventListener('input', updateCurrencyPreview);
    }

    if (currencyInput) {
        currencyInput.addEventListener('change', updateCurrencyPreview);
    }
});

function confirmSupplierDelete() {

    return confirm(
                "⚠️ Final Confirmation Before Deleting Supplier\n\n" +
        "Supplier can only be deleted if its Current Balance is 0 AFN.\n\n" +
        "Related Purchase and Payment records will also be deleted after deletion.\n\n" +
        "Are you sure you want to continue?"
            );
}
</script>

</body>
</html>
