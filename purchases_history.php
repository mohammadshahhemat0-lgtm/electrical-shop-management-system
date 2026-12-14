<?php
session_start();
require_once __DIR__ . '/config.php';

date_default_timezone_set('Asia/Kabul');

$message = '';
$error = '';

/*
|--------------------------------------------------------------------------
| Helper Functions
|--------------------------------------------------------------------------
*/

if (!function_exists('purchaseHistoryEscape')) {
    function purchaseHistoryEscape($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('purchaseHistoryCurrency')) {
    function purchaseHistoryCurrency($currency): string
    {
        return strtoupper(trim((string)$currency)) === 'USD'
            ? 'USD'
            : 'AFN';
    }
}

if (!function_exists('purchaseHistoryMoney')) {
    function purchaseHistoryMoney($amount, $currency = 'AFN'): string
    {
        $currency = purchaseHistoryCurrency($currency);
        $amount = number_format((float)$amount, 2, '.', ',');

        return $currency === 'USD'
            ? '$' . $amount . ' USD'
            : $amount . ' AFN';
    }
}

if (!function_exists('purchaseHistoryTableExists')) {
    function purchaseHistoryTableExists(PDO $pdo, string $table): bool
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
}

/*
|--------------------------------------------------------------------------
| Current USD Exchange Rate
|--------------------------------------------------------------------------
*/

$exchangeRates = [
    'USD' => 0,
    'AFN' => 1
];

try {
    if (purchaseHistoryTableExists($pdo, 'exchange_rates')) {
        $stmt = $pdo->query("
            SELECT currency_code, rate_to_afn
            FROM exchange_rates
            WHERE UPPER(currency_code) = 'USD'
              AND rate_to_afn > 0
            ORDER BY rate_date DESC, rate_time DESC, rate_id DESC
            LIMIT 1
        ");

        $rate = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($rate) {
            $exchangeRates['USD'] = (float)$rate['rate_to_afn'];
        }
    }
} catch (Throwable $e) {
    $exchangeRates['USD'] = 0;
}

/*
|--------------------------------------------------------------------------
| Delete Purchase
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['delete_purchase'])
) {
    $purchaseId = filter_var(
        $_POST['purchase_id'] ?? 0,
        FILTER_VALIDATE_INT
    );

    if (!$purchaseId || $purchaseId <= 0) {
        $error = 'د Purchase شمېره ناسمه ده.';
    } else {
        try {
            $pdo->beginTransaction();

            $purchaseStmt = $pdo->prepare("
                SELECT purchase_id, supplier_id, due_amount
                FROM purchases
                WHERE purchase_id = ?
                FOR UPDATE
            ");
            $purchaseStmt->execute([$purchaseId]);

            $purchase = $purchaseStmt->fetch(PDO::FETCH_ASSOC);

            if (!$purchase) {
                throw new RuntimeException('دا Purchase ونه موندل شو.');
            }

            /*
             * د اوسني purchases_management.php له منطق سره سم
             * due_amount په AFN کې ساتل کېږي.
             * نو دلته یې بیا USD ته یا له USD څخه نه تبدیل کوو.
             */

            $itemsStmt = $pdo->prepare("
                SELECT product_id, quantity
                FROM purchase_items
                WHERE purchase_id = ?
            ");
            $itemsStmt->execute([$purchaseId]);

            $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

            /*
             * Reduce stock.
             */
            $stockStmt = $pdo->prepare("
                UPDATE products
                SET stock_quantity = GREATEST(
                    0,
                    COALESCE(stock_quantity, 0) - ?
                )
                WHERE product_id = ?
            ");

            foreach ($items as $item) {
                $productId = (int)($item['product_id'] ?? 0);
                $quantity = (float)($item['quantity'] ?? 0);

                if ($productId > 0 && $quantity > 0) {
                    $stockStmt->execute([$quantity, $productId]);
                }
            }

            /*
             * Adjust supplier balance in AFN.
             */
            $supplierId = (int)($purchase['supplier_id'] ?? 0);
            $dueAmount = max(0, (float)($purchase['due_amount'] ?? 0));

            if ($supplierId > 0 && $dueAmount > 0) {
                $supplierStmt = $pdo->prepare("
                    UPDATE suppliers
                    SET current_balance = GREATEST(
                        0,
                        COALESCE(current_balance, 0) - ?
                    )
                    WHERE supplier_id = ?
                ");
                $supplierStmt->execute([$dueAmount, $supplierId]);
            }

            /*
             * Remove linked records only when the table exists.
             * supplier_payments is used by purchases_management.php.
             */
            $relatedTables = [
                'supplier_payments',
                'purchase_payments',
                'purchase_audit_log',
                'purchase_returns'
            ];

            foreach ($relatedTables as $table) {
                if (purchaseHistoryTableExists($pdo, $table)) {
                    $deleteRelated = $pdo->prepare(
                        "DELETE FROM `$table` WHERE purchase_id = ?"
                    );
                    $deleteRelated->execute([$purchaseId]);
                }
            }

            $deleteItems = $pdo->prepare("
                DELETE FROM purchase_items
                WHERE purchase_id = ?
            ");
            $deleteItems->execute([$purchaseId]);

            $deletePurchase = $pdo->prepare("
                DELETE FROM purchases
                WHERE purchase_id = ?
            ");
            $deletePurchase->execute([$purchaseId]);

            $pdo->commit();

            $message = 'Purchase په بریالیتوب حذف شو.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = 'د Purchase د حذف پر مهال ستونزه رامنځته شوه: '
                . $e->getMessage();
        }
    }
}

/*
|--------------------------------------------------------------------------
| Filters
|--------------------------------------------------------------------------
*/

$search = trim((string)($_GET['search'] ?? ''));
$dateFrom = trim((string)($_GET['date_from'] ?? ''));
$dateTo = trim((string)($_GET['date_to'] ?? ''));

$currencyFilter = strtoupper(
    trim((string)($_GET['currency_filter'] ?? ''))
);

if (!in_array($currencyFilter, ['', 'AFN', 'USD'], true)) {
    $currencyFilter = '';
}

/*
|--------------------------------------------------------------------------
| Fetch Purchases
|--------------------------------------------------------------------------
*/

$purchases = [];

try {
    $sql = "
        SELECT
            p.purchase_id,
            p.supplier_id,
            p.invoice_number,
            p.currency_code,
            p.exchange_rate,
            p.exchange_rate_id,
            p.purchase_date,
            p.total_amount,
            p.tax_amount,
            p.discount_amount,
            p.shipping_cost,
            p.paid_amount,
            p.due_amount,
            p.payment_status,
            p.status,
            s.supplier_name
        FROM purchases p
        LEFT JOIN suppliers s
            ON s.supplier_id = p.supplier_id
        WHERE 1 = 1
    ";

    $params = [];

    if ($search !== '') {
        $sql .= "
            AND (
                p.invoice_number LIKE ?
                OR s.supplier_name LIKE ?
                OR CAST(p.purchase_id AS CHAR) LIKE ?
            )
        ";

        $term = '%' . $search . '%';
        array_push($params, $term, $term, $term);
    }

    if ($dateFrom !== '') {
        $sql .= " AND DATE(p.purchase_date) >= ? ";
        $params[] = $dateFrom;
    }

    if ($dateTo !== '') {
        $sql .= " AND DATE(p.purchase_date) <= ? ";
        $params[] = $dateTo;
    }

    /*
     * A purchase can contain both USD and AFN items.
     * Filter based on the currency of its items, not the header.
     */
    if ($currencyFilter !== '') {
        $sql .= "
            AND EXISTS (
                SELECT 1
                FROM purchase_items pi_filter
                WHERE pi_filter.purchase_id = p.purchase_id
                  AND UPPER(pi_filter.currency_code) = ?
            )
        ";
        $params[] = $currencyFilter;
    }

    $sql .= "
        ORDER BY p.purchase_date DESC, p.purchase_id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $purchases = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $error = 'د Purchase تاریخچې د ترلاسه کولو پر مهال ستونزه رامنځته شوه: '
        . $e->getMessage();
}

/*
|--------------------------------------------------------------------------
| Fetch Items
|--------------------------------------------------------------------------
*/

$purchaseItemsByPurchase = [];

if (!empty($purchases)) {
    try {
        $purchaseIds = array_values(array_unique(array_filter(
            array_map(
                static fn($purchase) => (int)$purchase['purchase_id'],
                $purchases
            )
        )));

        if ($purchaseIds) {
            $placeholders = implode(
                ',',
                array_fill(0, count($purchaseIds), '?')
            );

            $itemsStmt = $pdo->prepare("
                SELECT
                    purchase_item_id,
                    purchase_id,
                    product_id,
                    product_name,
                    quantity,
                    purchase_price,
                    currency_code,
                    exchange_rate,
                    subtotal
                FROM purchase_items
                WHERE purchase_id IN ($placeholders)
                ORDER BY purchase_id DESC, purchase_item_id ASC
            ");

            $itemsStmt->execute($purchaseIds);

            foreach ($itemsStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $id = (int)$item['purchase_id'];

                if (!isset($purchaseItemsByPurchase[$id])) {
                    $purchaseItemsByPurchase[$id] = [];
                }

                $purchaseItemsByPurchase[$id][] = $item;
            }
        }
    } catch (Throwable $e) {
        $error = 'د Purchase د محصولاتو د ترلاسه کولو پر مهال ستونزه رامنځته شوه: '
            . $e->getMessage();
    }
}

/*
|--------------------------------------------------------------------------
| Summary
|--------------------------------------------------------------------------
|
| Purchases header total, paid and due are AFN according to the
| current purchases_management.php logic.
|
| Item totals are separately summed in their original currencies.
|--------------------------------------------------------------------------
*/

$totalPurchases = count($purchases);

$grandTotalAFN = 0.0;
$grandPaidAFN = 0.0;
$grandDueAFN = 0.0;

$totalItemAFN = 0.0;
$totalItemUSD = 0.0;

foreach ($purchases as $purchase) {
    $grandTotalAFN += (float)($purchase['total_amount'] ?? 0);
    $grandPaidAFN += (float)($purchase['paid_amount'] ?? 0);
    $grandDueAFN += (float)($purchase['due_amount'] ?? 0);

    $purchaseId = (int)$purchase['purchase_id'];
    $items = $purchaseItemsByPurchase[$purchaseId] ?? [];

    foreach ($items as $item) {
        $currency = purchaseHistoryCurrency(
            $item['currency_code'] ?? 'AFN'
        );

        $quantity = (float)($item['quantity'] ?? 0);
        $unitPrice = (float)($item['purchase_price'] ?? 0);

        $subtotal = isset($item['subtotal']) && $item['subtotal'] !== null
            ? (float)$item['subtotal']
            : $quantity * $unitPrice;

        if ($currency === 'USD') {
            $totalItemUSD += $subtotal;
        } else {
            $totalItemAFN += $subtotal;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ps" dir="ltr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Purchase History</title>

    <style>
        :root {
            --primary: #2563eb;
            --primary-dark: #1d4ed8;
            --success: #16a34a;
            --danger: #dc2626;
            --background: #f1f5f9;
            --card: #ffffff;
            --text: #0f172a;
            --muted: #64748b;
            --border: #e2e8f0;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 20px;
            background: var(--background);
            color: var(--text);
            font-family: Arial, Tahoma, sans-serif;
        }

        .container {
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
        }

        .card {
            background: var(--card);
            border-radius: 14px;
            padding: 22px;
            box-shadow: 0 4px 18px rgba(15, 23, 42, .07);
            margin-bottom: 20px;
        }

        h1 {
            margin: 0 0 20px;
            font-size: 27px;
        }

        h2 {
            margin: 0 0 15px;
            font-size: 19px;
        }

        .message, .error {
            padding: 13px 15px;
            margin-bottom: 15px;
            border-radius: 8px;
            line-height: 1.7;
            overflow-wrap: anywhere;
        }

        .message {
            color: #166534;
            background: #dcfce7;
            border: 1px solid #bbf7d0;
        }

        .error {
            color: #991b1b;
            background: #fee2e2;
            border: 1px solid #fecaca;
        }

        .top-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 20px;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 10px 15px;
            border: 0;
            border-radius: 7px;
            color: #fff;
            text-decoration: none;
            cursor: pointer;
            font-size: 14px;
            font-weight: 600;
            gap: 6px;
        }

        .btn-primary { background: var(--primary); }
        .btn-primary:hover { background: var(--primary-dark); }
        .btn-secondary { background: #475569; }
        .btn-view { background: #0891b2; }
        .btn-print { background: #64748b; }
        .btn-danger { background: var(--danger); }
        .btn-small { padding: 7px 10px; font-size: 12px; }

        .filters {
            display: grid;
            grid-template-columns: minmax(180px, 2fr) repeat(3, minmax(140px, 1fr)) auto auto;
            gap: 12px;
            align-items: end;
        }

        .form-group { min-width: 0; }

        .form-group label {
            display: block;
            margin-bottom: 7px;
            font-weight: 600;
            font-size: 13px;
            color: #334155;
        }

        .form-group input, .form-group select {
            width: 100%;
            min-width: 0;
            padding: 11px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            outline: none;
            background: #fff;
            font-size: 14px;
        }

        .form-group input:focus, .form-group select:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, .10);
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 15px;
        }

        .summary-box {
            padding: 20px;
            border-radius: 12px;
            background: #eff6ff;
            border: 1px solid #dbeafe;
            min-width: 0;
        }

        .summary-box:nth-child(2) {
            background: #f0fdf4;
            border-color: #dcfce7;
        }

        .summary-box:nth-child(3) {
            background: #fff7ed;
            border-color: #ffedd5;
        }

        .summary-label {
            color: var(--muted);
            font-size: 13px;
            margin-bottom: 10px;
        }

        .summary-value {
            font-size: 22px;
            font-weight: 700;
            overflow-wrap: anywhere;
        }

        .summary-sub {
            margin-top: 8px;
            color: #475569;
            font-size: 13px;
            line-height: 1.8;
        }

        .table-wrap {
            width: 100%;
            overflow-x: auto;
            border: 1px solid var(--border);
            border-radius: 10px;
        }

        table { width: 100%; border-collapse: collapse; }
        .history-table { min-width: 1400px; }

        th, td {
            padding: 12px;
            text-align: left;
            vertical-align: top;
            border-bottom: 1px solid var(--border);
            font-size: 13px;
        }

        th {
            background: #f8fafc;
            color: #334155;
            font-weight: 700;
            white-space: nowrap;
        }

        tbody tr:hover { background: #f8fafc; }
        tbody tr:last-child td { border-bottom: 0; }
        .amount { white-space: nowrap; font-weight: 600; }

        .currency-badge {
            display: inline-block;
            padding: 4px 7px;
            border-radius: 5px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        .currency-afn { color: #166534; background: #dcfce7; }
        .currency-usd { color: #1d4ed8; background: #dbeafe; }

        .badge {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        .badge-paid { color: #166534; background: #dcfce7; }
        .badge-partial { color: #92400e; background: #fef3c7; }
        .badge-unpaid { color: #991b1b; background: #fee2e2; }
        .badge-neutral { color: #334155; background: #e2e8f0; }

        .product-list {
            display: flex;
            flex-direction: column;
            gap: 9px;
            min-width: 200px;
        }

        .product-item {
            padding: 9px;
            border: 1px solid #e2e8f0;
            border-radius: 7px;
            background: #fff;
            min-width: 200px;
        }

        .product-name {
            font-weight: 700;
            margin-bottom: 5px;
            overflow-wrap: anywhere;
        }

        .product-line {
            font-size: 12px;
            line-height: 1.8;
            color: #475569;
        }

        .product-price { font-weight: 700; color: #0f172a; }

        .empty {
            text-align: center;
            padding: 35px 15px;
            color: var(--muted);
        }

        .actions {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            min-width: 150px;
        }

        .actions form { margin: 0; }

        .rate-box {
            margin-top: 12px;
            padding: 12px 15px;
            background: #eff6ff;
            border: 1px solid #dbeafe;
            border-radius: 8px;
            color: #1e40af;
            line-height: 1.7;
        }

        .filter-note {
            color: var(--muted);
            font-size: 12px;
            line-height: 1.8;
            margin-top: 12px;
        }

        @media (max-width: 1100px) {
            .filters { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .summary-grid { grid-template-columns: 1fr; }
        }

        @media (max-width: 600px) {
            body { padding: 10px; }
            .card { padding: 14px; border-radius: 10px; }
            h1 { font-size: 22px; }
            .filters { grid-template-columns: 1fr; }
            .top-actions .btn { width: 100%; }
            .summary-value { font-size: 19px; }
            th, td { padding: 9px; }
        }

        @media print {
            body { padding: 0; background: #fff; }
            .filters-card, .top-actions, .actions, .rate-box {
                display: none !important;
            }
            .card { box-shadow: none; border: 0; padding: 5px; }
            .table-wrap { overflow: visible; border: 0; }
            .history-table { min-width: 0; }
            th, td { font-size: 10px; padding: 6px; }
        }
    </style>
</head>

<body>
<div class="container">

    <div class="card">
        <h1>Purchase History | د پېرودلو تاریخچه</h1>

        <?php if ($message !== ''): ?>
            <div class="message"><?= purchaseHistoryEscape($message) ?></div>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <div class="error"><?= purchaseHistoryEscape($error) ?></div>
        <?php endif; ?>

        <div class="top-actions">
            <a href="purchases_management.php" class="btn btn-primary">+ نوی Purchase</a>
            <a href="admin_dashboard.php" class="btn btn-secondary">← Dashboard</a>
            <button type="button" onclick="window.print()" class="btn btn-print">Print History</button>
        </div>

        <div class="rate-box">
            <strong>د USD اوسنی ثبت شوی نرخ:</strong>

            <?php if ($exchangeRates['USD'] > 0): ?>
                <?= number_format($exchangeRates['USD'], 2) ?> AFN د هر USD په مقابل کې
            <?php else: ?>
                د اسعارو په جدول کې اوسنی USD نرخ ونه موندل شو.
            <?php endif; ?>

            <div class="filter-note">
                د هر محصول قیمت او مجموعه د هغه د خپل اسعارو له مخې ښودل کېږي.
                د Purchase عمومي Total، Paid او Due په AFN کې دي.
            </div>
        </div>
    </div>

    <div class="card filters-card">
        <h2> Purchase Search and Filter</h2>

        <form method="GET" action="">
            <div class="filters">
                <div class="form-group">
                    <label for="search">Search</label>
                    <input
                        type="text"
                        name="search"
                        id="search"
                        value="<?= purchaseHistoryEscape($search) ?>"
                        placeholder="Invoice، Supplier یا ID"
                    >
                </div>

                <div class="form-group">
                    <label for="date_from">له نېټې</label>
                    <input
                        type="date"
                        name="date_from"
                        id="date_from"
                        value="<?= purchaseHistoryEscape($dateFrom) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="date_to">تر نېټې</label>
                    <input
                        type="date"
                        name="date_to"
                        id="date_to"
                        value="<?= purchaseHistoryEscape($dateTo) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="currency_filter">د جنس اسعار</label>
                    <select name="currency_filter" id="currency_filter">
                        <option value="">ټول اسعار</option>
                        <option value="AFN" <?= $currencyFilter === 'AFN' ? 'selected' : '' ?>>
                            افغانی AFN
                        </option>
                        <option value="USD" <?= $currencyFilter === 'USD' ? 'selected' : '' ?>>
                            ډالر USD
                        </option>
                    </select>
                </div>

                <button type="submit" class="btn btn-primary">لټون</button>
                <a href="purchases_history.php" class="btn btn-secondary">Reset</a>
            </div>

            <div class="filter-note">
                د اسعارو فلټر هغه Purchase پیدا کوي چې لږ تر لږه یو جنس یې په ټاکل شوي اسعارو وي.
            </div>
        </form>
    </div>

    <div class="card">
        <h2>د Purchase لنډیز</h2>

        <div class="summary-grid">
            <div class="summary-box">
                <div class="summary-label">ټول Purchase شمېر</div>
                <div class="summary-value"><?= number_format($totalPurchases) ?></div>
                <div class="summary-sub">د ټاکل شوو فلټرونو مطابق</div>
            </div>

            <div class="summary-box">
                <div class="summary-label">د Purchase عمومي Total</div>
                <div class="summary-value">
                    <?= purchaseHistoryEscape(purchaseHistoryMoney($grandTotalAFN, 'AFN')) ?>
                </div>
                <div class="summary-sub">
                    د محصولاتو اصلي AFN مجموعې:
                    <?= purchaseHistoryEscape(purchaseHistoryMoney($totalItemAFN, 'AFN')) ?>
                    <br>
                    د محصولاتو اصلي USD مجموعې:
                    <?= purchaseHistoryEscape(purchaseHistoryMoney($totalItemUSD, 'USD')) ?>
                </div>
            </div>

            <div class="summary-box">
                <div class="summary-label">پاتې حساب</div>
                <div class="summary-value">
                    <?= purchaseHistoryEscape(purchaseHistoryMoney($grandDueAFN, 'AFN')) ?>
                </div>
                <div class="summary-sub">
                    ټول Paid:
                    <?= purchaseHistoryEscape(purchaseHistoryMoney($grandPaidAFN, 'AFN')) ?>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <h2>د Purchase تفصیلي تاریخچه</h2>

        <div class="table-wrap">
            <table class="history-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Invoice Number</th>
                        <th>Supplier</th>
                        <th>د محصولاتو تفصیل</th>
                        <th>Date</th>
                        <th>د جنس اسعار</th>
                        <th>Exchange Rate</th>
                        <th>Total</th>
                        <th>Paid</th>
                        <th>Due</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>
                <?php if (!empty($purchases)): ?>

                    <?php foreach ($purchases as $index => $purchase): ?>
                        <?php
                        $purchaseId = (int)$purchase['purchase_id'];
                        $itemsForPurchase = $purchaseItemsByPurchase[$purchaseId] ?? [];

                        /*
                         * Current purchase management saves header totals in AFN.
                         */
                        $totalAmount = (float)($purchase['total_amount'] ?? 0);
                        $paidAmount = (float)($purchase['paid_amount'] ?? 0);
                        $dueAmount = (float)($purchase['due_amount'] ?? 0);

                        $hasUSD = false;
                        $hasAFN = false;
                        $itemExchangeRate = 0.0;

                        foreach ($itemsForPurchase as $rateItem) {
                            $itemCurrency = purchaseHistoryCurrency(
                                $rateItem['currency_code'] ?? 'AFN'
                            );

                            if ($itemCurrency === 'USD') {
                                $hasUSD = true;
                                $rateValue = (float)($rateItem['exchange_rate'] ?? 0);

                                if ($rateValue > 0) {
                                    $itemExchangeRate = $rateValue;
                                }
                            } else {
                                $hasAFN = true;
                            }
                        }

                        $paymentStatus = strtolower(trim(
                            (string)($purchase['payment_status'] ?? '')
                        ));

                        $statusClass = 'badge-neutral';

                        if ($paymentStatus === 'paid') {
                            $statusClass = 'badge-paid';
                        } elseif ($paymentStatus === 'partial') {
                            $statusClass = 'badge-partial';
                        } elseif ($paymentStatus === 'unpaid') {
                            $statusClass = 'badge-unpaid';
                        }

                        if ($hasUSD && $hasAFN) {
                            $purchaseCurrencyLabel = 'AFN + USD';
                        } elseif ($hasUSD) {
                            $purchaseCurrencyLabel = 'USD';
                        } elseif ($hasAFN) {
                            $purchaseCurrencyLabel = 'AFN';
                        } else {
                            $purchaseCurrencyLabel = 'AFN';
                        }
                        ?>

                        <tr>
                            <td><?= $index + 1 ?></td>

                            <td>
                                <strong>
                                    <?= purchaseHistoryEscape(
                                        $purchase['invoice_number'] ?? ('PUR-' . $purchaseId)
                                    ) ?>
                                </strong>
                                <div class="product-line">ID: #<?= $purchaseId ?></div>
                            </td>

                            <td>
                                <?= purchaseHistoryEscape(
                                    $purchase['supplier_name'] ?? 'نامعلوم عرضه کوونکی'
                                ) ?>
                            </td>

                            <td>
                                <?php if (!empty($itemsForPurchase)): ?>
                                    <div class="product-list">
                                        <?php foreach ($itemsForPurchase as $item): ?>
                                            <?php
                                            $itemCurrency = purchaseHistoryCurrency(
                                                $item['currency_code'] ?? 'AFN'
                                            );

                                            $productName = trim(
                                                (string)($item['product_name'] ?? '')
                                            );

                                            if ($productName === '') {
                                                $productName = 'محصول #'
                                                    . (int)($item['product_id'] ?? 0);
                                            }

                                            $quantity = (float)($item['quantity'] ?? 0);
                                            $unitPrice = (float)($item['purchase_price'] ?? 0);

                                            $itemSubtotal = (
                                                isset($item['subtotal'])
                                                && $item['subtotal'] !== null
                                            )
                                                ? (float)$item['subtotal']
                                                : $quantity * $unitPrice;
                                            ?>

                                            <div class="product-item">
                                                <div class="product-name">
                                                    <?= purchaseHistoryEscape($productName) ?>
                                                </div>

                                                <div class="product-line">
                                                    Quantity:
                                                    <strong><?= number_format($quantity, 2) ?></strong>
                                                </div>

                                                <div class="product-line">
                                                    د یوه جنس قیمت:
                                                    <span class="product-price">
                                                        <?= purchaseHistoryEscape(
                                                            purchaseHistoryMoney($unitPrice, $itemCurrency)
                                                        ) ?>
                                                    </span>

                                                    <span class="currency-badge <?= $itemCurrency === 'USD' ? 'currency-usd' : 'currency-afn' ?>">
                                                        <?= purchaseHistoryEscape($itemCurrency) ?>
                                                    </span>
                                                </div>

                                                <div class="product-line">
                                                    د محصول مجموعه:
                                                    <span class="product-price">
                                                        <?= purchaseHistoryEscape(
                                                            purchaseHistoryMoney($itemSubtotal, $itemCurrency)
                                                        ) ?>
                                                    </span>
                                                </div>

                                                <?php if (
                                                    $itemCurrency === 'USD'
                                                    && (float)($item['exchange_rate'] ?? 0) > 0
                                                ): ?>
                                                    <div class="product-line">
                                                        د اخیستلو نرخ:
                                                        <?= number_format(
                                                            (float)$item['exchange_rate'],
                                                            2
                                                        ) ?> AFN/USD
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <span class="product-line">
                                        د دې Purchase محصولاتي تفصیل ونه موندل شو.
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td><?= purchaseHistoryEscape($purchase['purchase_date'] ?? '') ?></td>

                            <td>
                                <?php if ($purchaseCurrencyLabel === 'AFN + USD'): ?>
                                    <span class="currency-badge currency-afn">AFN</span>
                                    <span class="currency-badge currency-usd">USD</span>
                                <?php elseif ($purchaseCurrencyLabel === 'USD'): ?>
                                    <span class="currency-badge currency-usd">USD</span>
                                <?php else: ?>
                                    <span class="currency-badge currency-afn">AFN</span>
                                <?php endif; ?>
                            </td>

                            <td class="amount">
                                <?php if ($itemExchangeRate > 0): ?>
                                    <?= number_format($itemExchangeRate, 2) ?> AFN/USD
                                <?php else: ?>
                                    -
                                <?php endif; ?>
                            </td>

                            <td class="amount">
                                <?= purchaseHistoryEscape(purchaseHistoryMoney($totalAmount, 'AFN')) ?>
                            </td>

                            <td class="amount">
                                <?= purchaseHistoryEscape(purchaseHistoryMoney($paidAmount, 'AFN')) ?>
                            </td>

                            <td class="amount">
                                <?= purchaseHistoryEscape(purchaseHistoryMoney($dueAmount, 'AFN')) ?>
                            </td>

                            <td>
                                <span class="badge <?= $statusClass ?>">
                                    <?= purchaseHistoryEscape(
                                        ucfirst($paymentStatus !== '' ? $paymentStatus : 'unknown')
                                    ) ?>
                                </span>
                            </td>

                            <td>
                                <div class="actions">
                                    <a
                                        href="purchase_view.php?id=<?= $purchaseId ?>"
                                        class="btn btn-view btn-small"
                                    >View</a>

                                    <a
                                        href="purchase_view.php?id=<?= $purchaseId ?>&print=1"
                                        class="btn btn-print btn-small"
                                        target="_blank"
                                        rel="noopener"
                                    >Print</a>

                                    <form
                                        method="POST"
                                        action=""
                                        onsubmit="return confirm('ایا ډاډه یاست چې دا Purchase حذف کړئ؟ د دې عمل له امله د سټاک او عرضه کوونکي حساب هم بدلېږي.');"
                                    >
                                        <input
                                            type="hidden"
                                            name="purchase_id"
                                            value="<?= $purchaseId ?>"
                                        >

                                        <button
                                            type="submit"
                                            name="delete_purchase"
                                            value="1"
                                            class="btn btn-danger btn-small"
                                        >Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                <?php else: ?>
                    <tr>
                        <td colspan="12">
                            <div class="empty">
                                د ټاکل شوو معلوماتو مطابق Purchase ونه موندل شو.
                            </div>
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>
</body>
</html>