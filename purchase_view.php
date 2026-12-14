<?php

session_start();

require_once __DIR__ . '/config.php';

$message = '';
$error = '';

/*
|--------------------------------------------------------------------------
| HELPER
|--------------------------------------------------------------------------
*/

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/*
|--------------------------------------------------------------------------
| FORMAT NUMBER
|--------------------------------------------------------------------------
*/

function money($value)
{
    return number_format((float)$value, 2);
}

/*
|--------------------------------------------------------------------------
| GET PURCHASE ID
|--------------------------------------------------------------------------
*/

$purchaseId = (int)($_GET['id'] ?? $_GET['purchase_id'] ?? 0);

if ($purchaseId <= 0) {
    die('د Purchase ID صحیح نه دی.');
}

/*
|--------------------------------------------------------------------------
| GET PURCHASE INFORMATION
|--------------------------------------------------------------------------
*/

try {

    $stmt = $pdo->prepare("
        SELECT
            p.purchase_id,
            p.supplier_id,
            p.invoice_number,
            p.currency_code,
            p.exchange_rate,
            p.purchase_date,
            p.total_amount,
            p.paid_amount,
            p.due_amount,
            p.payment_status,
            p.status,
            p.approval_status,

            s.supplier_name,
            s.current_balance

        FROM purchases p

        LEFT JOIN suppliers s
            ON p.supplier_id = s.supplier_id

        WHERE p.purchase_id = ?

        LIMIT 1
    ");

    $stmt->execute([
        $purchaseId
    ]);

    $purchase = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$purchase) {
        die('Purchase پیدا نه شو.');
    }

} catch (PDOException $e) {

    die(
        'د Purchase معلومات ترلاسه نه شول: '
        . e($e->getMessage())
    );
}

/*
|--------------------------------------------------------------------------
| PURCHASE CURRENCY
|--------------------------------------------------------------------------
*/

$currencyCode = strtoupper(
    trim(
        $purchase['currency_code'] ?? 'AFN'
    )
);

if (!in_array($currencyCode, ['AFN', 'USD'], true)) {
    $currencyCode = 'AFN';
}

/*
|--------------------------------------------------------------------------
| PURCHASE EXCHANGE RATE
|--------------------------------------------------------------------------
|
| که Purchase په USD وي:
| 1 USD = exchange_rate AFN
|
*/

$exchangeRate = (float)(
    $purchase['exchange_rate'] ?? 1
);

if ($exchangeRate <= 0) {
    $exchangeRate = 1;
}

/*
|--------------------------------------------------------------------------
| PURCHASE TOTALS
|--------------------------------------------------------------------------
*/

$purchaseTotal = (float)(
    $purchase['total_amount'] ?? 0
);

$purchasePaid = (float)(
    $purchase['paid_amount'] ?? 0
);

$purchaseDue = (float)(
    $purchase['due_amount'] ?? 0
);

/*
|--------------------------------------------------------------------------
| AFN EQUIVALENT
|--------------------------------------------------------------------------
*/

if ($currencyCode === 'USD') {

    $purchaseTotalAfn =
        $purchaseTotal * $exchangeRate;

    $purchasePaidAfn =
        $purchasePaid * $exchangeRate;

    $purchaseDueAfn =
        $purchaseDue * $exchangeRate;

} else {

    $purchaseTotalAfn =
        $purchaseTotal;

    $purchasePaidAfn =
        $purchasePaid;

    $purchaseDueAfn =
        $purchaseDue;
}

/*
|--------------------------------------------------------------------------
| GET PURCHASE ITEMS
|--------------------------------------------------------------------------
*/

try {

    $stmt = $pdo->prepare("
        SELECT
            purchase_item_id,
            purchase_id,
            product_id,
            product_name,
            quantity,
            purchase_price,
            subtotal,
            currency_code,
            exchange_rate

        FROM purchase_items

        WHERE purchase_id = ?

        ORDER BY purchase_item_id ASC
    ");

    $stmt->execute([
        $purchaseId
    ]);

    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    die(
        'د Purchase Items معلومات ترلاسه نه شول: '
        . e($e->getMessage())
    );
}

/*
|--------------------------------------------------------------------------
| PURCHASE STATUS
|--------------------------------------------------------------------------
*/

$status = strtolower(
    trim(
        (string)($purchase['payment_status'] ?? '')
    )
);

?>

<!DOCTYPE html>

<html lang="ps" dir="rtl">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>
        Purchase View -
        <?= e($purchase['invoice_number']) ?>
    </title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {

            margin: 0;

            padding: 25px;

            background: #f4f6f9;

            font-family:
                Arial,
                Tahoma,
                sans-serif;

            color: #222;
        }

        .container {

            max-width: 1150px;

            margin: auto;
        }

        .card {

            background: #fff;

            padding: 30px;

            border-radius: 10px;

            box-shadow:
                0 3px 15px
                rgba(0,0,0,0.08);
        }

        /*
        |--------------------------------------------------------------------------
        | HEADER
        |--------------------------------------------------------------------------
        */

        .header {

            display: flex;

            justify-content: space-between;

            align-items: center;

            border-bottom: 2px solid #eee;

            padding-bottom: 20px;

            margin-bottom: 25px;

            gap: 15px;

            flex-wrap: wrap;
        }

        .header h1 {

            margin: 0;

            font-size: 26px;
        }

        .invoice {

            font-size: 18px;

            font-weight: bold;
        }

        /*
        |--------------------------------------------------------------------------
        | CURRENCY BOX
        |--------------------------------------------------------------------------
        */

        .currency-box {

            background: #eff6ff;

            border: 1px solid #bfdbfe;

            color: #1e3a8a;

            padding: 15px;

            border-radius: 8px;

            margin-bottom: 25px;

            display: flex;

            justify-content: space-between;

            align-items: center;

            gap: 15px;

            flex-wrap: wrap;
        }

        .currency-title {

            font-size: 14px;

            color: #475569;

            margin-bottom: 5px;
        }

        .currency-value {

            font-size: 19px;

            font-weight: bold;
        }

        .rate {

            font-size: 14px;

            color: #1e40af;

            font-weight: bold;
        }

        .currency-badge {

            display: inline-block;

            padding: 6px 12px;

            border-radius: 20px;

            font-size: 13px;

            font-weight: bold;
        }

        .currency-afn {

            background: #dcfce7;

            color: #166534;
        }

        .currency-usd {

            background: #dbeafe;

            color: #1e40af;
        }

        /*
        |--------------------------------------------------------------------------
        | INFORMATION
        |--------------------------------------------------------------------------
        */

        .info-grid {

            display: grid;

            grid-template-columns:
                repeat(2, 1fr);

            gap: 15px;

            margin-bottom: 25px;
        }

        .info-box {

            border: 1px solid #ddd;

            padding: 15px;

            border-radius: 7px;

            background: #fafafa;
        }

        .info-label {

            font-size: 13px;

            color: #666;

            margin-bottom: 6px;
        }

        .info-value {

            font-size: 16px;

            font-weight: bold;
        }

        /*
        |--------------------------------------------------------------------------
        | TABLE
        |--------------------------------------------------------------------------
        */

        .table-wrapper {

            overflow-x: auto;

            margin-top: 20px;
        }

        table {

            width: 100%;

            border-collapse: collapse;

            min-width: 950px;
        }

        th,
        td {

            border: 1px solid #ddd;

            padding: 11px;

            text-align: center;
        }

        th {

            background: #f1f5f9;

            font-weight: bold;
        }

        tr:hover td {

            background: #f8fafc;
        }

        /*
        |--------------------------------------------------------------------------
        | AFN EQUIVALENT
        |--------------------------------------------------------------------------
        */

        .afn-equiv {

            display: block;

            font-size: 12px;

            color: #64748b;

            margin-top: 4px;
        }

        /*
        |--------------------------------------------------------------------------
        | SUMMARY
        |--------------------------------------------------------------------------
        */

        .summary {

            max-width: 520px;

            margin-top: 25px;

            margin-right: auto;
        }

        .summary-row {

            display: flex;

            justify-content:
                space-between;

            align-items: center;

            gap: 20px;

            padding: 12px;

            border-bottom:
                1px solid #eee;

            font-size: 16px;
        }

        .grand-total {

            font-size: 20px;

            font-weight: bold;
        }

        .paid {

            color: #15803d;

            font-weight: bold;
        }

        .due {

            color: #dc2626;

            font-weight: bold;
        }

        .summary-afn {

            display: block;

            font-size: 12px;

            color: #64748b;

            margin-top: 4px;

            font-weight: normal;
        }

        /*
        |--------------------------------------------------------------------------
        | STATUS
        |--------------------------------------------------------------------------
        */

        .status {

            display: inline-block;

            padding: 6px 12px;

            border-radius: 20px;

            font-size: 13px;

            font-weight: bold;
        }

        .status-paid {

            background: #dcfce7;

            color: #166534;
        }

        .status-partial {

            background: #fef3c7;

            color: #92400e;
        }

        .status-unpaid {

            background: #fee2e2;

            color: #991b1b;
        }

        /*
        |--------------------------------------------------------------------------
        | BUTTONS
        |--------------------------------------------------------------------------
        */

        .buttons {

            display: flex;

            gap: 10px;

            margin-top: 30px;

            flex-wrap: wrap;
        }

        .btn {

            border: none;

            padding: 12px 20px;

            border-radius: 6px;

            cursor: pointer;

            text-decoration: none;

            font-size: 15px;

            display: inline-block;
        }

        .print-btn {

            background: #2563eb;

            color: #fff;
        }

        .back-btn {

            background: #64748b;

            color: #fff;
        }

        .print-btn:hover {

            background: #1d4ed8;
        }

        .back-btn:hover {

            background: #475569;
        }

        /*
        |--------------------------------------------------------------------------
        | EMPTY
        |--------------------------------------------------------------------------
        */

        .empty {

            padding: 20px;

            text-align: center;

            color: #777;
        }

        /*
        |--------------------------------------------------------------------------
        | MOBILE
        |--------------------------------------------------------------------------
        */

        @media (max-width: 700px) {

            body {

                padding: 10px;
            }

            .card {

                padding: 15px;
            }

            .info-grid {

                grid-template-columns: 1fr;
            }

            .header {

                flex-direction: column;

                align-items: flex-start;

                gap: 10px;
            }

            .currency-box {

                flex-direction: column;

                align-items: flex-start;
            }

            .buttons {

                flex-direction: column;
            }

            .btn {

                text-align: center;

                width: 100%;
            }

            .summary {

                max-width: 100%;
            }

        }

        /*
        |--------------------------------------------------------------------------
        | PRINT
        |--------------------------------------------------------------------------
        */

        @media print {

            body {

                background: #fff;

                padding: 0;
            }

            .card {

                box-shadow: none;

                padding: 0;
            }

            .buttons {

                display: none;
            }

            .header {

                border-bottom: 2px solid #000;
            }

            .currency-box {

                border: 1px solid #000;

                background: #fff;
            }

        }

    </style>

</head>

<body>

<div class="container">

    <div class="card">

        <!-- HEADER -->

        <div class="header">

            <h1>
                Purchase Details
            </h1>

            <div class="invoice">

                Invoice:

                <?= e($purchase['invoice_number']) ?>

            </div>

        </div>


        <!-- CURRENCY INFORMATION -->

        <div class="currency-box">

            <div>

                <div class="currency-title">
                    د Purchase اسعار
                </div>

                <div class="currency-value">

                    <?php if ($currencyCode === 'USD'): ?>

                        <span class="currency-badge currency-usd">
                            USD
                        </span>

                        <span>
                            USD Purchase
                        </span>

                    <?php else: ?>

                        <span class="currency-badge currency-afn">
                            AFN
                        </span>

                        <span>
                            افغانی Purchase
                        </span>

                    <?php endif; ?>

                </div>

            </div>


            <div>

                <?php if ($currencyCode === 'USD'): ?>

                    <div class="rate">

                        1 USD =

                        <?= money($exchangeRate) ?>

                        AFN

                    </div>

                    <div style="font-size:12px;margin-top:5px;color:#64748b;">

                        د همدې Purchase پر وخت استعمال شوی Exchange Rate

                    </div>

                <?php else: ?>

                    <div class="rate">

                        Currency:
                        AFN

                    </div>

                <?php endif; ?>

            </div>

        </div>


        <!-- PURCHASE INFORMATION -->

        <div class="info-grid">

            <div class="info-box">

                <div class="info-label">
                    Supplier
                </div>

                <div class="info-value">

                    <?= e(
                        $purchase['supplier_name']
                        ?? 'نامعلوم'
                    ) ?>

                </div>

            </div>


            <div class="info-box">

                <div class="info-label">
                    Purchase Date
                </div>

                <div class="info-value">

                    <?= e(
                        $purchase['purchase_date']
                    ) ?>

                </div>

            </div>


            <div class="info-box">

                <div class="info-label">
                    Invoice Number
                </div>

                <div class="info-value">

                    <?= e(
                        $purchase['invoice_number']
                    ) ?>

                </div>

            </div>


            <div class="info-box">

                <div class="info-label">
                    Currency
                </div>

                <div class="info-value">

                    <?php if ($currencyCode === 'USD'): ?>

                        <span class="currency-badge currency-usd">
                            USD
                        </span>

                    <?php else: ?>

                        <span class="currency-badge currency-afn">
                            AFN
                        </span>

                    <?php endif; ?>

                </div>

            </div>


            <div class="info-box">

                <div class="info-label">
                    Exchange Rate
                </div>

                <div class="info-value">

                    <?php if ($currencyCode === 'USD'): ?>

                        1 USD =
                        <?= money($exchangeRate) ?>
                        AFN

                    <?php else: ?>

                        —

                    <?php endif; ?>

                </div>

            </div>


            <div class="info-box">

                <div class="info-label">
                    Payment Status
                </div>

                <div class="info-value">

                    <?php if ($status === 'paid'): ?>

                        <span
                            class="status status-paid"
                        >
                            Paid
                        </span>

                    <?php elseif ($status === 'partial'): ?>

                        <span
                            class="status status-partial"
                        >
                            Partial
                        </span>

                    <?php else: ?>

                        <span
                            class="status status-unpaid"
                        >
                            Unpaid
                        </span>

                    <?php endif; ?>

                </div>

            </div>

        </div>


        <!-- ITEMS -->

        <h2>
            Purchase Items
        </h2>

        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>

                        <th>
                            #
                        </th>

                        <th>
                            جنس
                        </th>

                        <th>
                            Quantity
                        </th>

                        <th>
                            Currency
                        </th>

                        <th>
                            Exchange Rate
                        </th>

                        <th>
                            Purchase Price
                        </th>

                        <th>
                            Total
                        </th>

                    </tr>

                </thead>

                <tbody>

                <?php if (!empty($items)): ?>

                    <?php foreach (
                        $items as $index => $item
                    ): ?>

                        <?php

                        /*
                        |--------------------------------------------------------------------------
                        | ITEM CURRENCY
                        |--------------------------------------------------------------------------
                        */

                        $itemCurrency = strtoupper(
                            trim(
                                $item['currency_code']
                                ?? $currencyCode
                            )
                        );

                        if (!in_array(
                            $itemCurrency,
                            ['AFN', 'USD'],
                            true
                        )) {
                            $itemCurrency = $currencyCode;
                        }


                        /*
                        |--------------------------------------------------------------------------
                        | ITEM EXCHANGE RATE
                        |--------------------------------------------------------------------------
                        */

                        $itemExchangeRate = (float)(
                            $item['exchange_rate']
                            ?? $exchangeRate
                        );

                        if ($itemExchangeRate <= 0) {
                            $itemExchangeRate = $exchangeRate;
                        }

                        if ($itemExchangeRate <= 0) {
                            $itemExchangeRate = 1;
                        }


                        /*
                        |--------------------------------------------------------------------------
                        | ITEM VALUES
                        |--------------------------------------------------------------------------
                        */

                        $quantity = (float)(
                            $item['quantity'] ?? 0
                        );

                        $purchasePrice = (float)(
                            $item['purchase_price'] ?? 0
                        );

                        $subtotal = (float)(
                            $item['subtotal'] ?? 0
                        );


                        /*
                        |--------------------------------------------------------------------------
                        | ITEM AFN EQUIVALENT
                        |--------------------------------------------------------------------------
                        */

                        if ($itemCurrency === 'USD') {

                            $itemPurchasePriceAfn =
                                $purchasePrice
                                * $itemExchangeRate;

                            $itemSubtotalAfn =
                                $subtotal
                                * $itemExchangeRate;

                        } else {

                            $itemPurchasePriceAfn =
                                $purchasePrice;

                            $itemSubtotalAfn =
                                $subtotal;
                        }

                        ?>

                        <tr>

                            <td>
                                <?= $index + 1 ?>
                            </td>


                            <td>

                                <?= e(
                                    $item['product_name']
                                    ?? 'نامعلوم'
                                ) ?>

                            </td>


                            <td>

                                <?= number_format(
                                    $quantity,
                                    2
                                ) ?>

                            </td>


                            <td>

                                <?php if (
                                    $itemCurrency === 'USD'
                                ): ?>

                                    <span
                                        class="currency-badge currency-usd"
                                    >
                                        USD
                                    </span>

                                <?php else: ?>

                                    <span
                                        class="currency-badge currency-afn"
                                    >
                                        AFN
                                    </span>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?php if (
                                    $itemCurrency === 'USD'
                                ): ?>

                                    1 USD =

                                    <?= money(
                                        $itemExchangeRate
                                    ) ?>

                                    AFN

                                <?php else: ?>

                                    —

                                <?php endif; ?>

                            </td>


                            <td>

                                <?= money(
                                    $purchasePrice
                                ) ?>

                                <?= e(
                                    $itemCurrency
                                ) ?>


                                <?php if (
                                    $itemCurrency === 'USD'
                                ): ?>

                                    <span
                                        class="afn-equiv"
                                    >

                                        ≈

                                        <?= money(
                                            $itemPurchasePriceAfn
                                        ) ?>

                                        AFN

                                    </span>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?= money(
                                    $subtotal
                                ) ?>

                                <?= e(
                                    $itemCurrency
                                ) ?>


                                <?php if (
                                    $itemCurrency === 'USD'
                                ): ?>

                                    <span
                                        class="afn-equiv"
                                    >

                                        ≈

                                        <?= money(
                                            $itemSubtotalAfn
                                        ) ?>

                                        AFN

                                    </span>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>

                        <td
                            colspan="7"
                            class="empty"
                        >

                            د دې Purchase لپاره
                            کوم جنس ثبت شوی نه دی.

                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>


        <!-- SUMMARY -->

        <div class="summary">

            <!-- TOTAL -->

            <div class="summary-row">

                <strong>
                    Grand Total
                </strong>

                <strong class="grand-total">

                    <?= money(
                        $purchaseTotal
                    ) ?>

                    <?= e(
                        $currencyCode
                    ) ?>


                    <?php if (
                        $currencyCode === 'USD'
                    ): ?>

                        <span class="summary-afn">

                            ≈

                            <?= money(
                                $purchaseTotalAfn
                            ) ?>

                            AFN

                        </span>

                    <?php endif; ?>

                </strong>

            </div>


            <!-- PAID -->

            <div class="summary-row">

                <strong>
                    Paid Amount
                </strong>

                <strong class="paid">

                    <?= money(
                        $purchasePaid
                    ) ?>

                    <?= e(
                        $currencyCode
                    ) ?>


                    <?php if (
                        $currencyCode === 'USD'
                    ): ?>

                        <span class="summary-afn">

                            ≈

                            <?= money(
                                $purchasePaidAfn
                            ) ?>

                            AFN

                        </span>

                    <?php endif; ?>

                </strong>

            </div>


            <!-- DUE -->

            <div class="summary-row">

                <strong>
                    Due Amount
                </strong>

                <strong class="due">

                    <?= money(
                        $purchaseDue
                    ) ?>

                    <?= e(
                        $currencyCode
                    ) ?>


                    <?php if (
                        $currencyCode === 'USD'
                    ): ?>

                        <span class="summary-afn">

                            ≈

                            <?= money(
                                $purchaseDueAfn
                            ) ?>

                            AFN

                        </span>

                    <?php endif; ?>

                </strong>

            </div>

        </div>


        <!-- BUTTONS -->

        <div class="buttons">

            <button
                type="button"
                class="btn print-btn"
                onclick="window.print()"
            >

                Print Purchase

            </button>


            <a
                href="purchases_history.php"
                class="btn back-btn"
            >

                Back to Purchase History

            </a>

        </div>

    </div>

</div>

</body>

</html>