<?php
/*
|--------------------------------------------------------------------------
| FILE: exchange_rates_management.php
|--------------------------------------------------------------------------
| Currency Exchange Rate Management
|
| Supported:
| - USD -> AFN
| - AFN -> AFN = 1
|
| Database table:
| exchange_rates
|
| Expected columns:
| rate_id
| currency_code
| rate_to_afn
| rate_date
| rate_time
| notes
| created_at
|--------------------------------------------------------------------------
*/

declare(strict_types=1);

require_once 'config.php';

/*
|--------------------------------------------------------------------------
| SESSION
|--------------------------------------------------------------------------
*/

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}


/*
|--------------------------------------------------------------------------
| SECURITY / CSRF
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['exchange_rate_csrf_token'])) {
    $_SESSION['exchange_rate_csrf_token'] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION['exchange_rate_csrf_token'];


/*
|--------------------------------------------------------------------------
| VARIABLES
|--------------------------------------------------------------------------
*/

$success_msg = '';
$error_msg = '';

$edit_rate = null;


/*
|--------------------------------------------------------------------------
| HELPER FUNCTIONS
|--------------------------------------------------------------------------
*/

function h(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}


/*
|--------------------------------------------------------------------------
| DELETE EXCHANGE RATE
|--------------------------------------------------------------------------
*/

if (
    isset($_POST['action']) &&
    $_POST['action'] === 'delete'
) {
    try {

        if (
            !isset($_POST['csrf_token']) ||
            !hash_equals(
                $_SESSION['exchange_rate_csrf_token'],
                (string) $_POST['csrf_token']
            )
        ) {
            throw new Exception('Invalid security token.');
        }

        $rate_id = filter_input(
            INPUT_POST,
            'rate_id',
            FILTER_VALIDATE_INT
        );

        if (!$rate_id || $rate_id <= 0) {
            throw new Exception('Invalid exchange rate ID.');
        }

        /*
         * Prevent deleting the base AFN rate.
         */
        $stmt = $pdo->prepare("
            SELECT currency_code
            FROM exchange_rates
            WHERE rate_id = ?
            LIMIT 1
        ");

        $stmt->execute([$rate_id]);

        $rate = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$rate) {
            throw new Exception('Exchange rate not found.');
        }

        if ($rate['currency_code'] === 'AFN') {
            throw new Exception('The base AFN rate cannot be deleted.');
        }

        /*
         * Check whether this rate is currently connected
         * to a purchase or sale.
         */
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM purchases
            WHERE exchange_rate_id = ?
        ");

        $stmt->execute([$rate_id]);

        $purchase_count = (int) $stmt->fetchColumn();


        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM sales
            WHERE exchange_rate_id = ?
        ");

        $stmt->execute([$rate_id]);

        $sale_count = (int) $stmt->fetchColumn();


        if ($purchase_count > 0 || $sale_count > 0) {
            throw new Exception(
                'This exchange rate is already used by a purchase or sale and cannot be deleted.'
            );
        }

        /*
         * Delete rate.
         */
        $stmt = $pdo->prepare("
            DELETE FROM exchange_rates
            WHERE rate_id = ?
            LIMIT 1
        ");

        $stmt->execute([$rate_id]);

        $success_msg = 'Exchange rate deleted successfully.';

    } catch (Throwable $e) {

        $error_msg = $e->getMessage();
    }
}


/*
|--------------------------------------------------------------------------
| SAVE / UPDATE EXCHANGE RATE
|--------------------------------------------------------------------------
*/

if (
    isset($_POST['action']) &&
    (
        $_POST['action'] === 'save' ||
        $_POST['action'] === 'update'
    )
) {
    try {

        if (
            !isset($_POST['csrf_token']) ||
            !hash_equals(
                $_SESSION['exchange_rate_csrf_token'],
                (string) $_POST['csrf_token']
            )
        ) {
            throw new Exception('Invalid security token.');
        }


        /*
         * Currency
         */
        $currency_code = strtoupper(
            trim((string) ($_POST['currency_code'] ?? ''))
        );


        /*
         * Only AFN and USD are allowed.
         */
        if (!in_array($currency_code, ['AFN', 'USD'], true)) {
            throw new Exception('Invalid currency selected.');
        }


        /*
         * Rate
         */
        $rate_to_afn = trim(
            (string) ($_POST['rate_to_afn'] ?? '')
        );

        if ($rate_to_afn === '') {
            throw new Exception('Please enter the exchange rate.');
        }

        if (!is_numeric($rate_to_afn)) {
            throw new Exception('Exchange rate must be a valid number.');
        }

        $rate_to_afn = (float) $rate_to_afn;


        /*
         * AFN always equals 1 AFN.
         */
        if ($currency_code === 'AFN') {
            $rate_to_afn = 1.000000;
        }


        /*
         * USD rate must be greater than zero.
         */
        if ($currency_code === 'USD' && $rate_to_afn <= 0) {
            throw new Exception(
                'USD exchange rate must be greater than zero.'
            );
        }


        /*
         * Date
         */
        $rate_date = trim(
            (string) ($_POST['rate_date'] ?? '')
        );

        if ($rate_date === '') {
            throw new Exception('Please select the rate date.');
        }

        $date_object = DateTime::createFromFormat(
            'Y-m-d',
            $rate_date
        );

        if (
            !$date_object ||
            $date_object->format('Y-m-d') !== $rate_date
        ) {
            throw new Exception('Invalid exchange rate date.');
        }


        /*
         * Time
         */
        $rate_time = trim(
            (string) ($_POST['rate_time'] ?? '')
        );

        if ($rate_time === '') {
            $rate_time = date('H:i:s');
        }

        /*
         * Convert HH:MM to HH:MM:SS
         */
        if (preg_match('/^\d{2}:\d{2}$/', $rate_time)) {
            $rate_time .= ':00';
        }

        $time_object = DateTime::createFromFormat(
            'H:i:s',
            $rate_time
        );

        if (
            !$time_object ||
            $time_object->format('H:i:s') !== $rate_time
        ) {
            throw new Exception('Invalid exchange rate time.');
        }


        /*
         * Notes
         */
        $notes = trim(
            (string) ($_POST['notes'] ?? '')
        );

        if (mb_strlen($notes) > 500) {
            throw new Exception(
                'Notes cannot be longer than 500 characters.'
            );
        }


        /*
         * UPDATE
         */
        if ($_POST['action'] === 'update') {

            $rate_id = filter_input(
                INPUT_POST,
                'rate_id',
                FILTER_VALIDATE_INT
            );

            if (!$rate_id || $rate_id <= 0) {
                throw new Exception('Invalid exchange rate ID.');
            }


            /*
             * Check existing rate.
             */
            $stmt = $pdo->prepare("
                SELECT *
                FROM exchange_rates
                WHERE rate_id = ?
                LIMIT 1
            ");

            $stmt->execute([$rate_id]);

            $existing_rate = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing_rate) {
                throw new Exception(
                    'Exchange rate record was not found.'
                );
            }


            /*
             * Prevent changing AFN base rate to USD.
             */
            if (
                $existing_rate['currency_code'] === 'AFN' &&
                $currency_code !== 'AFN'
            ) {
                throw new Exception(
                    'The base AFN rate cannot be changed to another currency.'
                );
            }


            /*
             * If the rate is already used in a purchase or sale,
             * do not allow changing its financial value.
             */
            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM purchases
                WHERE exchange_rate_id = ?
            ");

            $stmt->execute([$rate_id]);

            $purchase_count = (int) $stmt->fetchColumn();


            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM sales
                WHERE exchange_rate_id = ?
            ");

            $stmt->execute([$rate_id]);

            $sale_count = (int) $stmt->fetchColumn();


            if ($purchase_count > 0 || $sale_count > 0) {

                throw new Exception(
                    'This exchange rate is already used in a purchase or sale. Create a new rate instead of editing this one.'
                );
            }


            /*
             * Update.
             */
            $stmt = $pdo->prepare("
                UPDATE exchange_rates
                SET
                    currency_code = ?,
                    rate_to_afn = ?,
                    rate_date = ?,
                    rate_time = ?,
                    notes = ?
                WHERE rate_id = ?
            ");

            $stmt->execute([
                $currency_code,
                number_format($rate_to_afn, 6, '.', ''),
                $rate_date,
                $rate_time,
                $notes !== '' ? $notes : null,
                $rate_id
            ]);

            $success_msg = 'Exchange rate updated successfully.';

        }


        /*
         * INSERT
         */
        else {

            $stmt = $pdo->prepare("
                INSERT INTO exchange_rates
                (
                    currency_code,
                    rate_to_afn,
                    rate_date,
                    rate_time,
                    notes
                )
                VALUES
                (
                    ?,
                    ?,
                    ?,
                    ?,
                    ?
                )
            ");

            $stmt->execute([
                $currency_code,
                number_format($rate_to_afn, 6, '.', ''),
                $rate_date,
                $rate_time,
                $notes !== '' ? $notes : null
            ]);

            $success_msg = 'Exchange rate saved successfully.';
        }


    } catch (Throwable $e) {

        $error_msg = $e->getMessage();
    }
}


/*
|--------------------------------------------------------------------------
| EDIT RECORD
|--------------------------------------------------------------------------
*/

if (
    isset($_GET['edit']) &&
    ctype_digit((string) $_GET['edit'])
) {

    try {

        $edit_id = (int) $_GET['edit'];

        $stmt = $pdo->prepare("
            SELECT *
            FROM exchange_rates
            WHERE rate_id = ?
            LIMIT 1
        ");

        $stmt->execute([$edit_id]);

        $edit_rate = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$edit_rate) {
            $error_msg = 'Exchange rate not found.';
        }

    } catch (Throwable $e) {

        $error_msg = $e->getMessage();
    }
}


/*
|--------------------------------------------------------------------------
| CURRENT USD RATE
|--------------------------------------------------------------------------
*/

$current_usd_rate = null;

try {

    $stmt = $pdo->query("
        SELECT *
        FROM exchange_rates
        WHERE currency_code = 'USD'
        ORDER BY rate_date DESC, rate_time DESC, rate_id DESC
        LIMIT 1
    ");

    $current_usd_rate = $stmt->fetch(PDO::FETCH_ASSOC);

} catch (Throwable $e) {

    $error_msg = $e->getMessage();
}


/*
|--------------------------------------------------------------------------
| EXCHANGE RATE HISTORY
|--------------------------------------------------------------------------
*/

$rates = [];

try {

    $stmt = $pdo->query("
        SELECT *
        FROM exchange_rates
        ORDER BY
            rate_date DESC,
            rate_time DESC,
            rate_id DESC
    ");

    $rates = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {

    $error_msg = $e->getMessage();
}


/*
|--------------------------------------------------------------------------
| DEFAULT FORM VALUES
|--------------------------------------------------------------------------
*/

$form_currency = 'USD';
$form_rate = '';
$form_date = date('Y-m-d');
$form_time = date('H:i');
$form_notes = '';
$form_rate_id = '';

if ($edit_rate) {

    $form_currency = $edit_rate['currency_code'];
    $form_rate = $edit_rate['rate_to_afn'];
    $form_date = $edit_rate['rate_date'];
    $form_time = substr(
        $edit_rate['rate_time'],
        0,
        5
    );
    $form_notes = $edit_rate['notes'] ?? '';
    $form_rate_id = $edit_rate['rate_id'];
}

?>
<!DOCTYPE html>
<html lang="en">
<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Exchange Rate Management</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 0;
            background: #f4f7fb;
            color: #1f2937;
            font-family:
                Arial,
                Helvetica,
                sans-serif;
        }

        .container {
            width: 95%;
            max-width: 1200px;
            margin: 30px auto;
        }

        .page-header {
            background: #07111f;
            color: #ffffff;
            padding: 22px;
            border-radius: 12px;
            margin-bottom: 20px;
        }

        .page-header h1 {
            margin: 0 0 7px 0;
            font-size: 25px;
        }

        .page-header p {
            margin: 0;
            opacity: .85;
        }

        .message {
            padding: 14px 16px;
            border-radius: 8px;
            margin-bottom: 18px;
            font-size: 15px;
        }

        .success {
            background: #e8f8ef;
            color: #176b3a;
            border: 1px solid #a8dfbe;
        }

        .error {
            background: #fdecec;
            color: #a32323;
            border: 1px solid #efb2b2;
        }

        .top-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 20px;
        }

        .card {
            background: #ffffff;
            border-radius: 12px;
            padding: 22px;
            box-shadow:
                0 3px 15px rgba(0, 0, 0, .07);
        }

        .card h2 {
            margin-top: 0;
            margin-bottom: 20px;
            font-size: 20px;
        }

        .current-rate {
            text-align: center;
            padding: 20px;
        }

        .current-rate .currency {
            font-size: 16px;
            color: #6b7280;
            margin-bottom: 8px;
        }

        .current-rate .rate {
            font-size: 35px;
            font-weight: bold;
            color: #0f766e;
        }

        .current-rate .date {
            margin-top: 10px;
            color: #6b7280;
            font-size: 14px;
        }

        .form-group {
            margin-bottom: 16px;
        }

        .form-group label {
            display: block;
            margin-bottom: 7px;
            font-weight: 600;
        }

        .form-group input,
        .form-group select,
        .form-group textarea {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid #d1d5db;
            border-radius: 7px;
            font-size: 15px;
            background: #ffffff;
        }

        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: #0f766e;
        }

        .form-group textarea {
            min-height: 90px;
            resize: vertical;
        }

        .buttons {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        button,
        .btn {
            border: 0;
            border-radius: 7px;
            padding: 11px 17px;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            font-size: 14px;
        }

        .btn-primary {
            background: #0f766e;
            color: #ffffff;
        }

        .btn-secondary {
            background: #64748b;
            color: #ffffff;
        }

        .btn-edit {
            background: #2563eb;
            color: #ffffff;
        }

        .btn-delete {
            background: #dc2626;
            color: #ffffff;
        }

        .btn-primary:hover,
        .btn-secondary:hover,
        .btn-edit:hover,
        .btn-delete:hover {
            opacity: .9;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 800px;
        }

        th,
        td {
            padding: 12px 10px;
            border-bottom: 1px solid #e5e7eb;
            text-align: left;
            vertical-align: middle;
        }

        th {
            background: #f8fafc;
            font-weight: 700;
        }

        tr:hover td {
            background: #fafafa;
        }

        .badge {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 700;
        }

        .badge-usd {
            background: #e0f2fe;
            color: #075985;
        }

        .badge-afn {
            background: #ecfdf5;
            color: #047857;
        }

        .action-buttons {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
        }

        .info-box {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e40af;
            padding: 12px;
            border-radius: 8px;
            margin-bottom: 16px;
            line-height: 1.6;
        }

        .small-text {
            font-size: 13px;
            color: #6b7280;
        }

        @media (max-width: 800px) {

            .top-grid {
                grid-template-columns: 1fr;
            }

            .container {
                width: 94%;
            }

            .page-header h1 {
                font-size: 21px;
            }

            .current-rate .rate {
                font-size: 29px;
            }
        }

            .back-btn {
            display: inline-block;
            background: #1e293b;
            color: white;
            padding: 10px 18px;
            text-decoration: none;
            border-radius: 6px;
            font-weight: bold;
            margin-bottom: 20px;
        }

        .back-btn:hover {
            background: #334155;
        }

    </style>

</head>

<body>

<div class="container">

    <div class="page-header">

        <h1>Exchange Rate Management</h1>

        <p>
            Manage USD to AFN exchange rates and keep historical rates.
        </p>
        <a href="admin_dashboard.php" class="back-btn">
                ← Back to Dashboard
            </a>

    </div>


    <?php if ($success_msg !== ''): ?>

        <div class="message success">
            <?= h($success_msg) ?>
        </div>

    <?php endif; ?>


    <?php if ($error_msg !== ''): ?>

        <div class="message error">
            <?= h($error_msg) ?>
        </div>

    <?php endif; ?>


    <div class="top-grid">

        <!-- Current Rate -->

        <div class="card">

            <h2>Current USD Rate</h2>

            <div class="current-rate">

                <?php if ($current_usd_rate): ?>

                    <div class="currency">
                        1 USD =
                    </div>

                    <div class="rate">
                        <?= number_format(
                            (float) $current_usd_rate['rate_to_afn'],
                            2
                        ) ?>
                        AFN
                    </div>

                    <div class="date">

                        <?= h(
                            $current_usd_rate['rate_date']
                        ) ?>

                        at

                        <?= h(
                            substr(
                                $current_usd_rate['rate_time'],
                                0,
                                5
                            )
                        ) ?>

                    </div>

                <?php else: ?>

                    <div class="small-text">
                        No USD exchange rate has been registered yet.
                    </div>

                <?php endif; ?>

            </div>

        </div>


        <!-- Add / Edit -->

        <div class="card">

            <h2>
                <?= $edit_rate
                    ? 'Edit Exchange Rate'
                    : 'Add Exchange Rate'
                ?>
            </h2>

            <div class="info-box">
                Exchange rate means:
                <strong>1 USD = X AFN</strong>
            </div>

            <form
                method="POST"
                action=""
                autocomplete="off"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= h($csrf_token) ?>"
                >

                <?php if ($edit_rate): ?>

                    <input
                        type="hidden"
                        name="action"
                        value="update"
                    >

                    <input
                        type="hidden"
                        name="rate_id"
                        value="<?= h($form_rate_id) ?>"
                    >

                <?php else: ?>

                    <input
                        type="hidden"
                        name="action"
                        value="save"
                    >

                <?php endif; ?>


                <div class="form-group">

                    <label for="currency_code">
                        Currency
                    </label>

                    <select
                        id="currency_code"
                        name="currency_code"
                        onchange="handleCurrencyChange()"
                        required
                    >

                        <option
                            value="USD"
                            <?= $form_currency === 'USD'
                                ? 'selected'
                                : ''
                            ?>
                        >
                            USD - US Dollar
                        </option>

                        <option
                            value="AFN"
                            <?= $form_currency === 'AFN'
                                ? 'selected'
                                : ''
                            ?>
                        >
                            AFN - Afghan Afghani
                        </option>

                    </select>

                </div>


                <div class="form-group">

                    <label for="rate_to_afn">
                        Exchange Rate
                    </label>

                    <input
                        type="number"
                        id="rate_to_afn"
                        name="rate_to_afn"
                        value="<?= h(
                            (string) $form_rate
                        ) ?>"
                        min="0.000001"
                        step="0.000001"
                        placeholder="Example: 70.50"
                        required
                    >

                    <div class="small-text">
                        For USD enter how many AFN equals 1 USD.
                    </div>

                </div>


                <div class="form-group">

                    <label for="rate_date">
                        Date
                    </label>

                    <input
                        type="date"
                        id="rate_date"
                        name="rate_date"
                        value="<?= h($form_date) ?>"
                        required
                    >

                </div>


                <div class="form-group">

                    <label for="rate_time">
                        Time
                    </label>

                    <input
                        type="time"
                        id="rate_time"
                        name="rate_time"
                        value="<?= h($form_time) ?>"
                        required
                    >

                </div>


                <div class="form-group">

                    <label for="notes">
                        Notes
                    </label>

                    <textarea
                        id="notes"
                        name="notes"
                        maxlength="500"
                        placeholder="Optional notes..."
                    ><?= h($form_notes) ?></textarea>

                </div>


                <div class="buttons">

                    <button
                        type="submit"
                        class="btn btn-primary"
                    >
                        <?= $edit_rate
                            ? 'Update Rate'
                            : 'Save Rate'
                        ?>
                    </button>


                    <?php if ($edit_rate): ?>

                        <a
                            href="exchange_rates_management.php"
                            class="btn btn-secondary"
                        >
                            Cancel
                        </a>

                    <?php endif; ?>

                </div>

            </form>

        </div>

    </div>


    <!-- History -->

    <div class="card">

        <h2>Exchange Rate History</h2>

        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>

                        <th>#</th>

                        <th>Currency</th>

                        <th>Rate</th>

                        <th>Date</th>

                        <th>Time</th>

                        <th>Notes</th>

                        <th>Created</th>

                        <th>Actions</th>

                    </tr>

                </thead>

                <tbody>

                <?php if (!empty($rates)): ?>

                    <?php foreach ($rates as $rate): ?>

                        <tr>

                            <td>
                                <?= h(
                                    (string) $rate['rate_id']
                                ) ?>
                            </td>


                            <td>

                                <?php if (
                                    $rate['currency_code'] === 'USD'
                                ): ?>

                                    <span class="badge badge-usd">
                                        USD
                                    </span>

                                <?php else: ?>

                                    <span class="badge badge-afn">
                                        AFN
                                    </span>

                                <?php endif; ?>

                            </td>


                            <td>

                                <strong>
                                    <?= number_format(
                                        (float) $rate['rate_to_afn'],
                                        6
                                    ) ?>
                                </strong>

                                AFN

                            </td>


                            <td>
                                <?= h(
                                    $rate['rate_date']
                                ) ?>
                            </td>


                            <td>
                                <?= h(
                                    substr(
                                        $rate['rate_time'],
                                        0,
                                        5
                                    )
                                ) ?>
                            </td>


                            <td>
                                <?= h(
                                    $rate['notes'] ?? ''
                                ) ?>
                            </td>


                            <td>
                                <?= h(
                                    $rate['created_at']
                                ) ?>
                            </td>


                            <td>

                                <div class="action-buttons">

                                    <a
                                        href="?edit=<?= h(
                                            (string) $rate['rate_id']
                                        ) ?>"
                                        class="btn btn-edit"
                                    >
                                        Edit
                                    </a>


                                    <?php if (
                                        $rate['currency_code'] !== 'AFN'
                                    ): ?>

                                        <form
                                            method="POST"
                                            action=""
                                            onsubmit="return confirmDelete();"
                                            style="display:inline;"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= h(
                                                    $csrf_token
                                                ) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="delete"
                                            >

                                            <input
                                                type="hidden"
                                                name="rate_id"
                                                value="<?= h(
                                                    (string) $rate['rate_id']
                                                ) ?>"
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-delete"
                                            >
                                                Delete
                                            </button>

                                        </form>

                                    <?php endif; ?>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>

                        <td
                            colspan="8"
                            style="text-align:center;"
                        >
                            No exchange rates found.
                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>


<script>

/*
|--------------------------------------------------------------------------
| Currency Change
|--------------------------------------------------------------------------
*/

function handleCurrencyChange() {

    const currency =
        document.getElementById('currency_code').value;

    const rateInput =
        document.getElementById('rate_to_afn');

    if (currency === 'AFN') {

        rateInput.value = '1.000000';

        rateInput.readOnly = true;

        rateInput.style.backgroundColor = '#f1f5f9';

    } else {

        rateInput.readOnly = false;

        rateInput.style.backgroundColor = '#ffffff';

        if (rateInput.value === '1.000000') {
            rateInput.value = '';
        }
    }
}


/*
|--------------------------------------------------------------------------
| Delete Confirmation
|--------------------------------------------------------------------------
*/

function confirmDelete() {

    return confirm(
        'Are you sure you want to delete this exchange rate?'
    );
}


/*
|--------------------------------------------------------------------------
| Initialize Currency Field
|--------------------------------------------------------------------------
*/

document.addEventListener(
    'DOMContentLoaded',
    function () {
        handleCurrencyChange();
    }
);

</script>

</body>
</html>