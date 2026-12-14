
<?php
/**
 * report.php
 * Electrical Shop Management System
 * Daily, Monthly, Yearly Reports
 * AFN / USD Purchase Currency and Sales Discount Reporting
 */

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

date_default_timezone_set('Asia/Kabul');
require_once __DIR__ . '/config.php';

/* Authentication */
if (
    isset($_SESSION['admin_logged_in']) &&
    $_SESSION['admin_logged_in'] !== true
) {
    header('Location: login.php');
    exit;
}

/* Database */
if (!isset($pdo) || !($pdo instanceof PDO)) {
    exit('Database connection error: PDO connection $pdo was not found.');
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

/* Helpers */
function re($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function reportCurrency($currency): string
{
    $currency = strtoupper(trim((string)$currency));

    return in_array($currency, ['AFN', 'USD'], true)
        ? $currency
        : 'AFN';
}

function reportMoney($amount, string $currency): string
{
    return number_format((float)$amount, 2) . ' ' .
        reportCurrency($currency);
}

function reportTableExists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
    ");
    $stmt->execute([$table]);

    return (int)$stmt->fetchColumn() > 0;
}

function reportColumnExists(
    PDO $pdo,
    string $table,
    string $column
): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);

    return (int)$stmt->fetchColumn() > 0;
}

/* Date range */
function reportGetRange(
    string $period,
    int $year,
    int $month,
    int $day
): array {
    if ($period === 'monthly') {
        $start = new DateTimeImmutable(
            sprintf('%04d-%02d-01', $year, $month)
        );
        $end = $start->modify('+1 month');
    } elseif ($period === 'yearly') {
        $start = new DateTimeImmutable(
            sprintf('%04d-01-01', $year)
        );
        $end = $start->modify('+1 year');
    } else {
        $start = new DateTimeImmutable(
            sprintf('%04d-%02d-%02d', $year, $month, $day)
        );
        $end = $start->modify('+1 day');
    }

    return [
        $start->format('Y-m-d'),
        $end->format('Y-m-d'),
        $start,
        $end
    ];
}

/* Filters */
$period = $_GET['period'] ?? 'monthly';

if (!in_array($period, ['daily', 'monthly', 'yearly'], true)) {
    $period = 'monthly';
}

$currentYear = (int)date('Y');
$currentMonth = (int)date('m');
$currentDay = (int)date('d');

$year = filter_var(
    $_GET['year'] ?? $currentYear,
    FILTER_VALIDATE_INT
);

$month = filter_var(
    $_GET['month'] ?? $currentMonth,
    FILTER_VALIDATE_INT
);

$day = filter_var(
    $_GET['day'] ?? $currentDay,
    FILTER_VALIDATE_INT
);

$year = ($year !== false && $year >= 2000 && $year <= 2100)
    ? $year : $currentYear;

$month = ($month !== false && $month >= 1 && $month <= 12)
    ? $month : $currentMonth;

$day = ($day !== false && $day >= 1 && $day <= 31)
    ? $day : $currentDay;

$daysInMonth = cal_days_in_month(CAL_GREGORIAN, $month, $year);

if ($day > $daysInMonth) {
    $day = $daysInMonth;
}

[$startDate, $endDate, $startObject, $endObject] =
    reportGetRange($period, $year, $month, $day);

$displayEndDate = $endObject->modify('-1 day')->format('Y-m-d');

$periodLabels = [
    'daily' => 'Daily Report',
    'monthly' => 'Monthly Report',
    'yearly' => 'Yearly Report',
];

$monthsPashto = [
    1 => 'January',
    2 => 'February',
    3 => 'March',
    4 => 'April',
    5 => 'May',
    6 => 'June',
    7 => 'July',
    8 => 'August',
    9 => 'September',
    10 => 'October',
    11 => 'November',
    12 => 'December',
];

/* Initialize */
$purchases = [];
$sales = [];
$products = [];
$supplierPayments = [];

$totalPurchaseAFN = 0.0;
$totalPurchaseUSD = 0.0;
$totalSalesAFN = 0.0;
$totalSalesUSD = 0.0;

$purchasePaidAFN = 0.0;
$purchasePaidUSD = 0.0;
$salesPaidAFN = 0.0;
$salesPaidUSD = 0.0;

$purchaseCount = 0;
$salesCount = 0;
$errorMessage = '';

try {
    /* ------------------------------------------------
       PURCHASE REPORT
       Use existing AFN/USD columns when available.
       Do not assume missing database columns exist.
    ------------------------------------------------ */

    if (reportTableExists($pdo, 'purchases')) {
        $purchaseColumns = [
            'purchase_id',
            'invoice_number',
            'purchase_date',
            'currency_code',
            'exchange_rate',
            'total_amount',
            'paid_amount',
            'due_amount',
            'payment_status',
            'status',
            'total_amount_afn',
            'total_amount_usd',
            'paid_amount_afn',
            'paid_amount_usd',
            'due_amount_afn',
            'due_amount_usd'
        ];

        $selectParts = [];

        foreach ($purchaseColumns as $column) {
            if (reportColumnExists($pdo, 'purchases', $column)) {
                $selectParts[] = "`$column`";
            } else {
                $selectParts[] = "NULL AS `$column`";
            }
        }

        $sql = "
            SELECT " . implode(",\n", $selectParts) . "
            FROM purchases
            WHERE purchase_date >= ?
              AND purchase_date < ?
            ORDER BY purchase_date DESC, purchase_id DESC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$startDate, $endDate]);
        $purchases = $stmt->fetchAll();

        foreach ($purchases as &$purchase) {
            $currency = reportCurrency(
                $purchase['currency_code'] ?? 'AFN'
            );

            $rate = (float)($purchase['exchange_rate'] ?? 0);

            $genericTotal = (float)($purchase['total_amount'] ?? 0);
            $genericPaid = (float)($purchase['paid_amount'] ?? 0);
            $genericDue = (float)($purchase['due_amount'] ?? 0);

            /*
             * Prefer the actual currency-specific amounts
             * stored in the purchases table.
             */
            $hasTotalAFN = $purchase['total_amount_afn'] !== null;
            $hasTotalUSD = $purchase['total_amount_usd'] !== null;
            $hasPaidAFN = $purchase['paid_amount_afn'] !== null;
            $hasPaidUSD = $purchase['paid_amount_usd'] !== null;
            $hasDueAFN = $purchase['due_amount_afn'] !== null;
            $hasDueUSD = $purchase['due_amount_usd'] !== null;

            $totalAFN = $hasTotalAFN
                ? (float)$purchase['total_amount_afn']
                : ($currency === 'AFN' ? $genericTotal : 0.0);

            $totalUSD = $hasTotalUSD
                ? (float)$purchase['total_amount_usd']
                : ($currency === 'USD' ? $genericTotal : 0.0);

            $paidAFN = $hasPaidAFN
                ? (float)$purchase['paid_amount_afn']
                : ($currency === 'AFN' ? $genericPaid : 0.0);

            $paidUSD = $hasPaidUSD
                ? (float)$purchase['paid_amount_usd']
                : ($currency === 'USD' ? $genericPaid : 0.0);

            $dueAFN = $hasDueAFN
                ? (float)$purchase['due_amount_afn']
                : ($currency === 'AFN' ? $genericDue : 0.0);

            $dueUSD = $hasDueUSD
                ? (float)$purchase['due_amount_usd']
                : ($currency === 'USD' ? $genericDue : 0.0);

            /*
             * If the database stores only one currency amount,
             * calculate its equivalent only when the exchange
             * rate is available and positive.
             *
             * Never overwrite an amount explicitly stored in
             * the corresponding currency column.
             */
            if ($rate > 0) {
                if (!$hasTotalAFN && $currency === 'USD') {
                    $totalAFN = $genericTotal * $rate;
                }

                if (!$hasTotalUSD && $currency === 'AFN') {
                    $totalUSD = $genericTotal / $rate;
                }

                if (!$hasPaidAFN && $currency === 'USD') {
                    $paidAFN = $genericPaid * $rate;
                }

                if (!$hasPaidUSD && $currency === 'AFN') {
                    $paidUSD = $genericPaid / $rate;
                }

                if (!$hasDueAFN && $currency === 'USD') {
                    $dueAFN = $genericDue * $rate;
                }

                if (!$hasDueUSD && $currency === 'AFN') {
                    $dueUSD = $genericDue / $rate;
                }
            }

            $purchase['_report_currency'] = $currency;
            $purchase['_report_rate'] = $rate;

            $purchase['_total_afn'] = $totalAFN;
            $purchase['_total_usd'] = $totalUSD;
            $purchase['_paid_afn'] = $paidAFN;
            $purchase['_paid_usd'] = $paidUSD;
            $purchase['_due_afn'] = $dueAFN;
            $purchase['_due_usd'] = $dueUSD;

            $totalPurchaseAFN += $totalAFN;
            $totalPurchaseUSD += $totalUSD;
            $purchasePaidAFN += $paidAFN;
            $purchasePaidUSD += $paidUSD;
        }

        unset($purchase);
        $purchaseCount = count($purchases);
    }

    /* Sales report: read discount from the sales header and/or sale_items. */
    if (reportTableExists($pdo, 'sales')) {
        $salesColumns = [
            'sale_id',
            'invoice_number',
            'sale_date',
            'currency_code',
            'exchange_rate',
            'total_amount',
            'paid_amount',
            'due_amount',
            'payment_status',
            'status'
        ];

        $salesSelectParts = [];
        foreach ($salesColumns as $column) {
            if (reportColumnExists($pdo, 'sales', $column)) {
                $salesSelectParts[] = "sales.`$column` AS `$column`";
            } else {
                $salesSelectParts[] = "NULL AS `$column`";
            }
        }

        /* Find a discount column on the sales header, if present. */
        $discountColumn = null;
        foreach ([
            'discount',
            'discount_amount',
            'discount_total',
            'total_discount',
            'discount_value'
        ] as $candidate) {
            if (reportColumnExists($pdo, 'sales', $candidate)) {
                $discountColumn = $candidate;
                break;
            }
        }

        /*
         * Important: some versions have a sales.discount column that remains
         * zero, while the actual discounts are saved in sale_items.discount_amount.
         * Therefore, always try to aggregate the item discounts too.
         */
        $detailTable = null;
        $detailSaleIdColumn = null;
        $detailDiscountColumn = null;

        foreach (['sale_items', 'sales_items', 'sales_details', 'sale_details', 'sales_products'] as $candidateTable) {
            if (!reportTableExists($pdo, $candidateTable)) {
                continue;
            }

            $possibleSaleIds = ['sale_id', 'sales_id'];
            $possibleDiscounts = [
                'discount_amount',
                'discount',
                'discount_total',
                'total_discount',
                'discount_value'
            ];

            foreach ($possibleSaleIds as $possibleSaleId) {
                if (!reportColumnExists($pdo, $candidateTable, $possibleSaleId)) {
                    continue;
                }
                foreach ($possibleDiscounts as $possibleDiscount) {
                    if (reportColumnExists($pdo, $candidateTable, $possibleDiscount)) {
                        $detailTable = $candidateTable;
                        $detailSaleIdColumn = $possibleSaleId;
                        $detailDiscountColumn = $possibleDiscount;
                        break 2;
                    }
                }
            }
        }

        $discountJoin = '';
        $itemDiscountExpression = '0';

        if (
            $detailTable !== null &&
            $detailSaleIdColumn !== null &&
            $detailDiscountColumn !== null
        ) {
            $itemDiscountExpression = 'COALESCE(discount_summary.item_discount, 0)';
            $discountJoin = "
                LEFT JOIN (
                    SELECT `$detailSaleIdColumn` AS sale_id,
                           SUM(COALESCE(`$detailDiscountColumn`, 0)) AS item_discount
                    FROM `$detailTable`
                    GROUP BY `$detailSaleIdColumn`
                ) AS discount_summary
                  ON discount_summary.sale_id = sales.sale_id
            ";
        }

        if ($discountColumn !== null) {
            /* Use the header value when non-zero; otherwise use item discounts. */
            $discountExpression = "COALESCE(NULLIF(sales.`$discountColumn`, 0), $itemDiscountExpression, 0) AS discount";
        } else {
            $discountExpression = "$itemDiscountExpression AS discount";
        }

        $stmt = $pdo->prepare("
            SELECT
                " . implode(",\n                ", $salesSelectParts) . ",
                $discountExpression
            FROM sales
            $discountJoin
            WHERE sales.sale_date >= ?
              AND sales.sale_date < ?
            ORDER BY sales.sale_date DESC, sales.sale_id DESC
        ");

        $stmt->execute([$startDate, $endDate]);
        $sales = $stmt->fetchAll();

        foreach ($sales as $sale) {
            $currency = reportCurrency($sale['currency_code'] ?? 'AFN');

            if ($currency === 'USD') {
                $totalSalesUSD += (float)($sale['total_amount'] ?? 0);
                $salesPaidUSD += (float)($sale['paid_amount'] ?? 0);
            } else {
                $totalSalesAFN += (float)($sale['total_amount'] ?? 0);
                $salesPaidAFN += (float)($sale['paid_amount'] ?? 0);
            }
        }

        $salesCount = count($sales);
    }

    /* Products inventory */
    if (reportTableExists($pdo, 'products')) {
        $products = $pdo->query("
            SELECT
                product_id,
                product_name,
                model,
                currency,
                purchase_price,
                selling_price,
                purchase_price_usd,
                price_usd,
                stock_quantity,
                minimum_stock,
                status
            FROM products
            ORDER BY product_name
        ")->fetchAll();
    }

    /* Supplier payments */
    if (reportTableExists($pdo, 'supplier_payments')) {
        $currencyColumn = null;

        if (reportColumnExists($pdo, 'supplier_payments', 'currency')) {
            $currencyColumn = 'currency';
        } elseif (
            reportColumnExists($pdo, 'supplier_payments', 'currency_code')
        ) {
            $currencyColumn = 'currency_code';
        }

        if ($currencyColumn !== null) {
            $stmt = $pdo->prepare("
                SELECT
                    payment_id,
                    purchase_id,
                    payment_date,
                    amount,
                    `$currencyColumn` AS currency_code,
                    payment_method,
                    reference_number
                FROM supplier_payments
                WHERE payment_date >= ?
                  AND payment_date < ?
                ORDER BY payment_date DESC, payment_id DESC
            ");

            $stmt->execute([$startDate, $endDate]);
            $supplierPayments = $stmt->fetchAll();
        }
    }
} catch (Throwable $e) {
    error_log('report.php: ' . $e->getMessage());

    $errorMessage =
        'An error occurred while loading report data. '
        . 'Please check the database table structure and config.php.';
}
?>
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports Management</title>

    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 20px;
            background: #f3f6fb;
            color: #1f2937;
            font-family: Tahoma, Arial, sans-serif;
            font-size: 14px;
        }

        .container { max-width: 1500px; margin: auto; }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 20px;
        }

        h1 { margin: 0 0 8px; font-size: 25px; }
        h2 { margin: 0 0 15px; font-size: 19px; }

        .muted {
            color: #6b7280;
            font-size: 12px;
            line-height: 1.8;
        }

        .panel, .summary-card {
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 12px;
            padding: 18px;
            margin-bottom: 20px;
            box-shadow: 0 3px 12px rgba(15, 23, 42, .04);
        }

        .filters {
            display: flex;
            flex-wrap: wrap;
            align-items: end;
            gap: 12px;
        }

        .field { flex: 1; min-width: 150px; }

        label {
            display: block;
            margin-bottom: 7px;
            font-weight: bold;
        }

        input, select, button {
            width: 100%;
            min-height: 42px;
            padding: 9px 12px;
            border: 1px solid #d1d5db;
            border-radius: 7px;
            font: inherit;
        }

        button {
            background: #1769aa;
            color: #fff;
            border: none;
            cursor: pointer;
            font-weight: bold;
        }

        button:hover { background: #104b7a; }

        .btn-secondary {
            background: #475569;
            color: #fff;
            text-decoration: none;
            display: inline-block;
            padding: 11px 16px;
            border-radius: 7px;
            font-size: 14px;
        }

        .cards {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 20px;
        }

        .summary-card { margin: 0; }
        .card-label { color: #6b7280; margin-bottom: 10px; }

        .card-value {
            font-size: 22px;
            font-weight: bold;
            overflow-wrap: anywhere;
        }

        .card-detail { margin-top: 10px; line-height: 1.9; }
        .table-wrap { width: 100%; overflow-x: auto; }

        table {
            width: 100%;
            min-width: 850px;
            border-collapse: collapse;
            white-space: nowrap;
        }

        th, td {
            padding: 11px 12px;
            text-align: right;
            border-bottom: 1px solid #e5e7eb;
        }

        th { background: #f8fafc; }
        tbody tr:hover { background: #f8fafc; }
        .usd { color: #15803d; font-weight: bold; }
        .afn { color: #1769aa; font-weight: bold; }

        .status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            background: #f3f4f6;
            font-size: 12px;
        }

        .empty {
            text-align: center;
            padding: 25px;
            color: #6b7280;
        }

        .error {
            padding: 13px;
            background: #fef2f2;
            color: #b91c1c;
            border: 1px solid #fecaca;
            border-radius: 8px;
            margin-bottom: 18px;
        }

        @media (max-width: 1000px) {
            .cards { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }

        @media (max-width: 600px) {
            body { padding: 10px; }
            .cards { grid-template-columns: 1fr; }
            h1 { font-size: 21px; }
        }

        @media print {
            body { padding: 0; background: #fff; }
            .no-print { display: none !important; }

            .panel, .summary-card {
                box-shadow: none;
                break-inside: avoid;
            }

            table {
                min-width: 0;
                white-space: normal;
                font-size: 10px;
            }

            th, td { padding: 6px; }
        }
    </style>
</head>

<body>
<div class="container">

    <div class="header">
        <div>
            <h1>Reports Management</h1>
            <div class="muted">
                <?= re($periodLabels[$period]) ?>
                — From <?= re($startDate) ?> to <?= re($displayEndDate) ?>
            </div>
        </div>

        <div>
            <a href="admin_dashboard.php" class="btn-secondary no-print">
                ← Back to Dashboard
            </a>

            <button type="button" class="no-print"
                    onclick="window.print()" style="width:auto">
                Print Report
            </button>
        </div>
    </div>

    <?php if ($errorMessage !== ''): ?>
        <div class="error"><?= re($errorMessage) ?></div>
    <?php endif; ?>

    <!-- Filters -->
    <section class="panel no-print">
        <form method="get" class="filters">
            <div class="field">
                <label for="period">Report Type</label>
                <select name="period" id="period">
                    <option value="daily" <?= $period === 'daily' ? 'selected' : '' ?>>Daily Report</option>
                    <option value="monthly" <?= $period === 'monthly' ? 'selected' : '' ?>>Monthly Report</option>
                    <option value="yearly" <?= $period === 'yearly' ? 'selected' : '' ?>>Yearly Report</option>
                </select>
            </div>

            <div class="field">
                <label for="month">Month</label>
                <select name="month" id="month">
                    <?php foreach ($monthsPashto as $number => $monthName): ?>
                        <option value="<?= $number ?>"
                            <?= $month === $number ? 'selected' : '' ?>>
                            <?= re($monthName) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field">
                <label for="year">Year</label>
                <select name="year" id="year">
                    <?php for ($y = $currentYear; $y >= 2000; $y--): ?>
                        <option value="<?= $y ?>"
                            <?= $year === $y ? 'selected' : '' ?>>
                            <?= $y ?>
                        </option>
                    <?php endfor; ?>

                    <?php if ($year > $currentYear): ?>
                        <option value="<?= $year ?>" selected><?= $year ?></option>
                    <?php endif; ?>
                </select>
            </div>

            <div class="field" id="dayField">
                <label for="day">Day</label>
                <select name="day" id="day">
                    <?php for ($d = 1; $d <= $daysInMonth; $d++): ?>
                        <option value="<?= $d ?>"
                            <?= $day === $d ? 'selected' : '' ?>>
                            <?= $d ?>
                        </option>
                    <?php endfor; ?>
                </select>
            </div>

            <div class="field" style="flex:0 0 150px">
                <button type="submit">Show Report</button>
            </div>
        </form>
    </section>

    <!-- Summary -->
    <section class="cards">
        <div class="summary-card">
            <div class="card-label">Total Purchases</div>
            <div class="card-value"><?= number_format($purchaseCount) ?></div>
            <div class="card-detail">
                <div class="afn"><?= re(reportMoney($totalPurchaseAFN, 'AFN')) ?></div>
                <div class="usd"><?= re(reportMoney($totalPurchaseUSD, 'USD')) ?></div>
            </div>
        </div>

        <div class="summary-card">
            <div class="card-label">Total Sales</div>
            <div class="card-value"><?= number_format($salesCount) ?></div>
            <div class="card-detail">
                <div class="afn"><?= re(reportMoney($totalSalesAFN, 'AFN')) ?></div>
                <div class="usd"><?= re(reportMoney($totalSalesUSD, 'USD')) ?></div>
            </div>
        </div>

        <div class="summary-card">
            <div class="card-label">Purchase Payments</div>
            <div class="card-detail">
                <div class="afn"><?= re(reportMoney($purchasePaidAFN, 'AFN')) ?></div>
                <div class="usd"><?= re(reportMoney($purchasePaidUSD, 'USD')) ?></div>
            </div>
        </div>

        <div class="summary-card">
            <div class="card-label">Sales Payments</div>
            <div class="card-detail">
                <div class="afn"><?= re(reportMoney($salesPaidAFN, 'AFN')) ?></div>
                <div class="usd"><?= re(reportMoney($salesPaidUSD, 'USD')) ?></div>
            </div>
        </div>
    </section>

    <!-- Purchase report -->
    <section class="panel">
        <h2>Purchase Report</h2>

        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Number</th>
                    <th>Invoice</th>
                    <th>Date</th>
                    <th>Original Currency</th>
                    <th>Exchange Rate</th>
                    <th>Total Amount (AFN)</th>
                    <th>Total Amount (USD)</th>
                    <th>Paid (AFN)</th>
                    <th>Paid (USD)</th>
                    <th>Due (AFN)</th>
                    <th>Due (USD)</th>
                    <th>Payment Status</th>
                </tr>
                </thead>

                <tbody>
                <?php if (!$purchases): ?>
                    <tr>
                        <td colspan="12" class="empty">
                            No purchases found for the selected period.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($purchases as $purchase): ?>
                        <tr>
                            <td><?= (int)$purchase['purchase_id'] ?></td>
                            <td><?= re($purchase['invoice_number'] ?? '-') ?></td>
                            <td><?= re($purchase['purchase_date'] ?? '-') ?></td>

                            <td>
                                <?= re($purchase['_report_currency']) ?>
                            </td>

                            <td>
                                <?php if ($purchase['_report_rate'] > 0): ?>
                                    <?= re(number_format($purchase['_report_rate'], 4)) ?>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>

                            <td class="afn">
                                <?= re(reportMoney($purchase['_total_afn'], 'AFN')) ?>
                            </td>

                            <td class="usd">
                                <?= re(reportMoney($purchase['_total_usd'], 'USD')) ?>
                            </td>

                            <td class="afn">
                                <?= re(reportMoney($purchase['_paid_afn'], 'AFN')) ?>
                            </td>

                            <td class="usd">
                                <?= re(reportMoney($purchase['_paid_usd'], 'USD')) ?>
                            </td>

                            <td class="afn">
                                <?= re(reportMoney($purchase['_due_afn'], 'AFN')) ?>
                            </td>

                            <td class="usd">
                                <?= re(reportMoney($purchase['_due_usd'], 'USD')) ?>
                            </td>

                            <td>
                                <span class="status">
                                    <?= re($purchase['payment_status'] ?? '-') ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Sales report -->
    <section class="panel">
        <h2>Sales Report</h2>

        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Number</th>
                    <th>Invoice</th>
                    <th>Date</th>
                    <th>Currency</th>
                    <th>Total Amount</th>
                    <th>Discount</th>
                    <th>Paid Amount</th>
                    <th>Due Amount</th>
                    <th>Payment Status</th>
                </tr>
                </thead>

                <tbody>
                <?php if (!$sales): ?>
                    <tr>
                        <td colspan="9" class="empty">
                            No sales found for the selected period.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($sales as $sale): ?>
                        <?php
                        $currency = reportCurrency($sale['currency_code'] ?? 'AFN');
                        $class = $currency === 'USD' ? 'usd' : 'afn';
                        ?>
                        <tr>
                            <td><?= (int)$sale['sale_id'] ?></td>
                            <td><?= re($sale['invoice_number'] ?? '-') ?></td>
                            <td><?= re($sale['sale_date'] ?? '-') ?></td>
                            <td class="<?= $class ?>"><?= re($currency) ?></td>
                            <td class="<?= $class ?>">
                                <?= re(reportMoney($sale['total_amount'] ?? 0, $currency)) ?>
                            </td>
                            <td class="<?= $class ?>">
                                <?= re(reportMoney($sale['discount'] ?? 0, $currency)) ?>
                            </td>
                            <td>
                                <?= re(reportMoney($sale['paid_amount'] ?? 0, $currency)) ?>
                            </td>
                            <td>
                                <?= re(reportMoney($sale['due_amount'] ?? 0, $currency)) ?>
                            </td>
                            <td>
                                <span class="status">
                                    <?= re($sale['payment_status'] ?? '-') ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Product inventory -->
    <section class="panel">
        <h2>Products and Inventory Report</h2>

        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>ID</th>
                    <th>Product Name</th>
                    <th>Model</th>
                    <th>Currency</th>
                    <th>Purchase Price</th>
                    <th>Selling Price</th>
                    <th>Available Stock</th>
                    <th>Minimum Stock</th>
                    <th>Status</th>
                </tr>
                </thead>

                <tbody>
                <?php if (!$products): ?>
                    <tr>
                        <td colspan="9" class="empty">No products found.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($products as $product): ?>
                        <?php
                        $currency = reportCurrency($product['currency'] ?? 'AFN');

                        if ($currency === 'USD') {
                            $purchasePrice = (float)($product['purchase_price_usd'] ?? 0);
                            $sellingPrice = (float)($product['price_usd'] ?? 0);

                            if ($purchasePrice == 0.0) {
                                $purchasePrice = (float)($product['purchase_price'] ?? 0);
                            }

                            if ($sellingPrice == 0.0) {
                                $sellingPrice = (float)($product['selling_price'] ?? 0);
                            }
                        } else {
                            $purchasePrice = (float)($product['purchase_price'] ?? 0);
                            $sellingPrice = (float)($product['selling_price'] ?? 0);
                        }

                        $stock = (float)($product['stock_quantity'] ?? 0);
                        $minimum = (float)($product['minimum_stock'] ?? 0);
                        $class = $currency === 'USD' ? 'usd' : 'afn';
                        ?>
                        <tr>
                            <td><?= (int)$product['product_id'] ?></td>
                            <td><?= re($product['product_name'] ?? '-') ?></td>
                            <td><?= re($product['model'] ?? '-') ?></td>
                            <td class="<?= $class ?>"><?= re($currency) ?></td>
                            <td><?= re(reportMoney($purchasePrice, $currency)) ?></td>
                            <td><?= re(reportMoney($sellingPrice, $currency)) ?></td>
                            <td><?= re(number_format($stock, 3)) ?></td>
                            <td><?= re(number_format($minimum, 3)) ?></td>
                            <td>
                                <?php if ($stock <= 0): ?>
                                    <span class="status" style="color:#b91c1c">Out of Stock</span>
                                <?php elseif ($stock <= $minimum): ?>
                                    <span class="status" style="color:#b45309">Low Stock</span>
                                <?php else: ?>
                                    <span class="status" style="color:#15803d">In Stock</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Supplier payments -->
    <section class="panel">
        <h2>Supplier Payments Report</h2>

        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Payment Number</th>
                    <th>Purchase Number</th>
                    <th>Date</th>
                    <th>Amount</th>
                    <th>Payment Method</th>
                    <th>Reference Number</th>
                </tr>
                </thead>

                <tbody>
                <?php if (!$supplierPayments): ?>
                    <tr>
                        <td colspan="6" class="empty">
                            No supplier payments found.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($supplierPayments as $payment): ?>
                        <?php
                        $currency = reportCurrency($payment['currency_code'] ?? 'AFN');
                        $class = $currency === 'USD' ? 'usd' : 'afn';
                        ?>
                        <tr>
                            <td><?= (int)$payment['payment_id'] ?></td>
                            <td><?= re($payment['purchase_id'] ?? '-') ?></td>
                            <td><?= re($payment['payment_date'] ?? '-') ?></td>
                            <td class="<?= $class ?>">
                                <?= re(reportMoney($payment['amount'] ?? 0, $currency)) ?>
                            </td>
                            <td><?= re($payment['payment_method'] ?? '-') ?></td>
                            <td><?= re($payment['reference_number'] ?? '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <footer class="muted" style="text-align:center;margin:20px 0">
        Report Date: <?= re(date('Y-m-d H:i:s')) ?>
    </footer>

</div>

<script>
(function () {
    const period = document.getElementById('period');
    const dayField = document.getElementById('dayField');
    const daySelect = document.getElementById('day');

    function updateDayVisibility() {
        const isDaily = period.value === 'daily';
        dayField.style.display = isDaily ? '' : 'none';
        daySelect.disabled = !isDaily;
    }

    period.addEventListener('change', updateDayVisibility);
    updateDayVisibility();
})();
</script>

</body>
</html>
