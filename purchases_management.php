
<?php
session_start();
require_once __DIR__ . '/config.php';

date_default_timezone_set('Asia/Kabul');

$message = '';
$error = '';

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

function purchaseGetUserId(): int
{
    if (isset($_SESSION['user_id'])) {
        return (int)$_SESSION['user_id'];
    }

    if (isset($_SESSION['user']['user_id'])) {
        return (int)$_SESSION['user']['user_id'];
    }

    if (isset($_SESSION['user']['id'])) {
        return (int)$_SESSION['user']['id'];
    }

    if (isset($_SESSION['id'])) {
        return (int)$_SESSION['id'];
    }

    return 0;
}

function generatePurchaseInvoiceNumber(PDO $pdo): string
{
    $stmt = $pdo->query(
        "SELECT purchase_id FROM purchases ORDER BY purchase_id DESC LIMIT 1"
    );

    $last = $stmt->fetch(PDO::FETCH_ASSOC);
    $next = $last ? ((int)$last['purchase_id'] + 1) : 1;

    return 'PUR-' . str_pad((string)$next, 6, '0', STR_PAD_LEFT);
}

function getPurchaseExchangeRate(
    PDO $pdo,
    string $currency,
    string $purchaseDate
): array {
    $currency = strtoupper(trim($currency));

    if ($currency === 'AFN') {
        return [
            'rate_id' => null,
            'currency_code' => 'AFN',
            'rate_to_afn' => 1.0,
            'rate_date' => $purchaseDate,
            'rate_time' => '00:00:00'
        ];
    }

    if ($currency !== 'USD') {
        throw new Exception('د پیسو واحد صحیح نه دی.');
    }

    $stmt = $pdo->prepare("
        SELECT rate_id, currency_code, rate_to_afn, rate_date, rate_time
        FROM exchange_rates
        WHERE currency_code = 'USD'
          AND rate_date = ?
        ORDER BY rate_time DESC, rate_id DESC
        LIMIT 1
    ");

    $stmt->execute([$purchaseDate]);
    $rate = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$rate || (float)$rate['rate_to_afn'] <= 0) {
        throw new Exception(
            "د {$purchaseDate} نېټې لپاره د USD تبادلې نرخ پیدا نه شو."
        );
    }

    return $rate;
}

function purchaseFindOrCreateBrand(PDO $pdo, string $brandName): int
{
    $brandName = trim($brandName);

    if ($brandName === '') {
        throw new Exception('د برانډ نوم تش دی.');
    }

    $stmt = $pdo->prepare("
        SELECT brand_id
        FROM brands
        WHERE brand_name = ?
        LIMIT 1
    ");

    $stmt->execute([$brandName]);
    $brand = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($brand) {
        return (int)$brand['brand_id'];
    }

    $stmt = $pdo->prepare("
        INSERT INTO brands (brand_name, status)
        VALUES (?, 'active')
    ");

    $stmt->execute([$brandName]);

    return (int)$pdo->lastInsertId();
}

function purchaseFindOrCreateCapacity(
    PDO $pdo,
    string $capacityName,
    int $brandId
): int {
    $capacityName = trim($capacityName);

    if ($capacityName === '' || $brandId <= 0) {
        throw new Exception('د ظرفیت یا برانډ معلومات صحیح نه دي.');
    }

    $stmt = $pdo->prepare("
        SELECT capacity_id
        FROM capacities
        WHERE TRIM(capacity_name) = ?
          AND brand_id = ?
          AND status = 'active'
        ORDER BY capacity_id ASC
        LIMIT 1
    ");

    $stmt->execute([$capacityName, $brandId]);
    $capacity = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($capacity) {
        return (int)$capacity['capacity_id'];
    }

    $stmt = $pdo->prepare("
        INSERT INTO capacities (capacity_name, brand_id, status)
        VALUES (?, ?, 'active')
    ");

    $stmt->execute([$capacityName, $brandId]);

    return (int)$pdo->lastInsertId();
}

// Keep product prices in AFN and retain the original USD purchase price separately.
try {
    foreach ([
        'currency' => "ALTER TABLE products ADD COLUMN currency VARCHAR(10) NOT NULL DEFAULT 'AFN'",
        'purchase_price_usd' => "ALTER TABLE products ADD COLUMN purchase_price_usd DECIMAL(15,2) NOT NULL DEFAULT 0",
        'price_usd' => "ALTER TABLE products ADD COLUMN price_usd DECIMAL(15,2) NOT NULL DEFAULT 0"
    ] as $columnName => $alterSql) {
        $check = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = ?");
        $check->execute([$columnName]);
        if ((int)$check->fetchColumn() === 0) {
            $pdo->exec($alterSql);
        }
    }
} catch (Throwable $schemaException) {
    error_log('Products currency schema setup error: ' . $schemaException->getMessage());
}

$userId = purchaseGetUserId();

if ($userId > 0) {
    try {
        $stmt = $pdo->prepare("
            SELECT user_id
            FROM users
            WHERE user_id = ?
            LIMIT 1
        ");

        $stmt->execute([$userId]);

        if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
            $userId = 0;
            $error = 'Login User پیدا نه شو. بیا Login وکړئ.';
        }
    } catch (Throwable $exception) {
        $userId = 0;
        $error = 'د User معلومات ترلاسه نه شول: ' .
            $exception->getMessage();
    }
} else {
    $error = 'Login User پیدا نه شو. مهرباني وکړئ بیا Login وکړئ.';
}

$suppliers = [];

try {
    $stmt = $pdo->query("
        SELECT supplier_id, supplier_name, current_balance
        FROM suppliers
        ORDER BY supplier_name ASC
    ");

    $suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    if ($error === '') {
        $error = 'د Supplier معلومات ترلاسه نه شول: ' .
            $exception->getMessage();
    }
}

/*
|--------------------------------------------------------------------------
| Save Purchase
|--------------------------------------------------------------------------
| Each item has its own currency.
| USD item subtotal remains in USD.
| AFN item subtotal remains in AFN.
| Header totals, paid amount, due amount and supplier balance use AFN.
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['save_purchase'])) {

    if ($userId <= 0) {
        $error = 'ستاسې Login صحیح نه دی. بیا Login وکړئ.';
    } else {
        $supplierId = (int)($_POST['supplier_id'] ?? 0);
        $purchaseDate = trim(
            (string)($_POST['purchase_date'] ?? date('Y-m-d'))
        );

        $paidAmount = (float)str_replace(
            ',',
            '',
            (string)($_POST['paid_amount'] ?? '0')
        );

        $productNames = $_POST['new_product_name'] ?? [];
        $quantities = $_POST['quantity'] ?? [];
        $purchasePrices = $_POST['purchase_price'] ?? [];
        $brandNames = $_POST['brand_name'] ?? [];
        $capacities = $_POST['capacity'] ?? [];
        $itemCurrencies = $_POST['item_currency'] ?? [];

        $dateObject = DateTime::createFromFormat('!Y-m-d', $purchaseDate);

        if (!$dateObject || $dateObject->format('Y-m-d') !== $purchaseDate) {
            $error = 'Purchase Date صحیح نه دی.';
        }

        if ($error === '' && $supplierId <= 0) {
            $error = 'مهرباني وکړئ Supplier انتخاب کړئ.';
        }

        if ($error === '' && $paidAmount < 0) {
            $error = 'Paid Amount منفي کېدای نه شي.';
        }

        $supplierExists = false;

        if ($error === '') {
            $stmt = $pdo->prepare("
                SELECT supplier_id
                FROM suppliers
                WHERE supplier_id = ?
                LIMIT 1
            ");

            $stmt->execute([$supplierId]);
            $supplierExists = (bool)$stmt->fetch(PDO::FETCH_ASSOC);

            if (!$supplierExists) {
                $error = 'ټاکل شوی Supplier پیدا نه شو.';
            }
        }

        $items = [];
        $grandTotalAFN = 0.0;
        $totalAFNItems = 0.0;
        $totalUSDItems = 0.0;
        $usdExchangeRate = null;
        $usdRateId = null;

        if ($error === '') {
            $rowCount = max(
                count($productNames),
                count($quantities),
                count($purchasePrices),
                count($brandNames),
                count($capacities),
                count($itemCurrencies)
            );

            for ($i = 0; $i < $rowCount; $i++) {
                $productName = trim(
                    (string)($productNames[$i] ?? '')
                );

                $quantityText = str_replace(
                    ',',
                    '',
                    (string)($quantities[$i] ?? '0')
                );

                $priceText = str_replace(
                    ',',
                    '',
                    (string)($purchasePrices[$i] ?? '0')
                );

                $quantity = (float)$quantityText;
                $purchasePrice = (float)$priceText;

                $brandName = trim(
                    (string)($brandNames[$i] ?? '')
                );

                $capacityName = trim(
                    (string)($capacities[$i] ?? '')
                );

                $currency = strtoupper(trim(
                    (string)($itemCurrencies[$i] ?? 'AFN')
                ));

                if (
                    $productName === '' &&
                    $quantity <= 0 &&
                    $purchasePrice <= 0
                ) {
                    continue;
                }

                if ($productName === '') {
                    $error = 'د جنس نوم تش دی.';
                    break;
                }

                if (!is_numeric($quantityText) || $quantity <= 0) {
                    $error = "د {$productName} Quantity باید له صفر څخه زیاته وي.";
                    break;
                }

                if (!is_numeric($priceText) || $purchasePrice <= 0) {
                    $error = "د {$productName} قیمت باید له صفر څخه زیات وي.";
                    break;
                }

                if ($brandName === '') {
                    $error = "د {$productName} برانډ تش دی.";
                    break;
                }

                if ($capacityName === '') {
                    $error = "د {$productName} ظرفیت تش دی.";
                    break;
                }

                if (!in_array($currency, ['AFN', 'USD'], true)) {
                    $error = "د {$productName} اسعار صحیح نه دي.";
                    break;
                }

                try {
                    if ($currency === 'USD') {
                        if ($usdExchangeRate === null) {
                            $rate = getPurchaseExchangeRate(
                                $pdo,
                                'USD',
                                $purchaseDate
                            );

                            $usdExchangeRate = (float)$rate['rate_to_afn'];
                            $usdRateId = $rate['rate_id'];
                        }

                        $itemRate = $usdExchangeRate;
                    } else {
                        $itemRate = 1.0;
                    }

                    // Products table keeps numeric prices in AFN.
                    // Original USD purchase price is retained in purchase_price_usd.
                    $purchasePriceAFN = round($purchasePrice * $itemRate, 2);
                    $purchasePriceUSD = ($currency === 'USD')
                        ? round($purchasePrice, 2)
                        : (($itemRate > 0) ? round($purchasePrice / $itemRate, 2) : 0);

                    $brandId = purchaseFindOrCreateBrand(
                        $pdo,
                        $brandName
                    );

                    $capacityId = purchaseFindOrCreateCapacity(
                        $pdo,
                        $capacityName,
                        $brandId
                    );

                    $stmt = $pdo->prepare("
                        SELECT product_id
                        FROM products
                        WHERE product_name = ?
                          AND brand_id = ?
                          AND capacity_id = ?
                        LIMIT 1
                    ");

                    $stmt->execute([
                        $productName,
                        $brandId,
                        $capacityId
                    ]);

                    $existingProduct = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($existingProduct) {
                        $productId = (int)$existingProduct['product_id'];

                        $stmt = $pdo->prepare("
                            UPDATE products
                            SET unit = ?,
                                purchase_price = ?,
                                purchase_price_usd = ?,
                                currency = ?,
                                updated_at = CURRENT_TIMESTAMP
                            WHERE product_id = ?
                        ");

                        $stmt->execute([
                            $capacityName,
                            $purchasePriceAFN,
                            $purchasePriceUSD,
                            $currency,
                            $productId
                        ]);
                    } else {
                        $stmt = $pdo->query("
                            SELECT category_id
                            FROM categories
                            WHERE status = 'active'
                            ORDER BY category_id ASC
                            LIMIT 1
                        ");

                        $category = $stmt->fetch(PDO::FETCH_ASSOC);

                        if (!$category) {
                            throw new Exception(
                                'په categories جدول کې Active Category پیدا نه شو.'
                            );
                        }

                        $stmt = $pdo->prepare("
                            INSERT INTO products
                            (
                                category_id,
                                brand_id,
                                capacity_id,
                                product_name,
                                purchase_price,
                                selling_price,
                                stock_quantity,
                                unit,
                                status,
                                currency,
                                purchase_price_usd,
                                price_usd
                            )
                            VALUES (?, ?, ?, ?, ?, ?, 0, ?, 'active', ?, ?, ?)
                        ");

                        $stmt->execute([
                            (int)$category['category_id'],
                            $brandId,
                            $capacityId,
                            $productName,
                            $purchasePriceAFN,
                            $purchasePriceAFN,
                            $capacityName,
                            $currency,
                            $purchasePriceUSD,
                            $purchasePriceUSD
                        ]);

                        $productId = (int)$pdo->lastInsertId();
                    }

                    $subtotal = round($quantity * $purchasePrice, 2);
                    $subtotalAFN = round($subtotal * $itemRate, 2);

                    if ($currency === 'USD') {
                        $totalUSDItems += $subtotal;
                    } else {
                        $totalAFNItems += $subtotal;
                    }

                    $grandTotalAFN += $subtotalAFN;

                    $items[] = [
                        'product_id' => $productId,
                        'product_name' => $productName,
                        'quantity' => $quantity,
                        'purchase_price' => $purchasePrice,
                        'subtotal' => $subtotal,
                        'currency_code' => $currency,
                        'exchange_rate' => $itemRate
                    ];
                } catch (Throwable $exception) {
                    $error = "د {$productName} د ثبت ستونزه: " .
                        $exception->getMessage();
                    break;
                }
            }
        }

        $grandTotalAFN = round($grandTotalAFN, 2);

        if ($error === '' && count($items) === 0) {
            $error = 'لږ تر لږه یو صحیح جنس اضافه کړئ.';
        }

        if ($error === '' && $grandTotalAFN <= 0) {
            $error = 'د Purchase ټول AFN ارزښت باید له صفر څخه زیات وي.';
        }

        if ($error === '' && $paidAmount > $grandTotalAFN) {
            $error = 'Paid Amount د ټولو جنسونو له AFN ارزښت څخه زیات دی.';
        }

        if ($error === '') {
            $dueAmountAFN = round($grandTotalAFN - $paidAmount, 2);

            if ($dueAmountAFN <= 0) {
                $paymentStatus = 'Paid';
            } elseif ($paidAmount > 0) {
                $paymentStatus = 'Partial';
            } else {
                $paymentStatus = 'Unpaid';
            }

            try {
                $pdo->beginTransaction();

                $invoiceNumber = generatePurchaseInvoiceNumber($pdo);

                /*
                 * Header totals are stored in AFN.
                 * USD item prices and subtotals remain USD in purchase_items.
                 */
                $headerRateId = $usdRateId;

                $stmt = $pdo->prepare("
                    INSERT INTO purchases
                    (
                        user_id,
                        supplier_id,
                        invoice_number,
                        purchase_date,
                        total_amount,
                        paid_amount,
                        due_amount,
                        payment_status,
                        exchange_rate_id,
                        currency_code,
                        exchange_rate
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'AFN', 1.000000)
                ");

                $stmt->execute([
                    $userId,
                    $supplierId,
                    $invoiceNumber,
                    $purchaseDate,
                    $grandTotalAFN,
                    $paidAmount,
                    $dueAmountAFN,
                    $paymentStatus,
                    $headerRateId
                ]);

                $purchaseId = (int)$pdo->lastInsertId();

                foreach ($items as $item) {
                    $stmt = $pdo->prepare("
                        INSERT INTO purchase_items
                        (
                            purchase_id,
                            product_id,
                            product_name,
                            quantity,
                            purchase_price,
                            subtotal,
                            currency_code,
                            exchange_rate
                        )
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ");

                    $stmt->execute([
                        $purchaseId,
                        $item['product_id'],
                        $item['product_name'],
                        $item['quantity'],
                        $item['purchase_price'],
                        $item['subtotal'],
                        $item['currency_code'],
                        $item['exchange_rate']
                    ]);

                    /*
                     * Keep existing stock logic.
                     * The product table has one purchase_price field,
                     * so it stores the latest entered item price.
                     */
                    $stmt = $pdo->prepare("
                        UPDATE products
                        SET stock_quantity =
                                COALESCE(stock_quantity, 0) + ?,
                            purchase_price = ?,
                            purchase_price_usd = ?,
                            currency = ?,
                            updated_at = CURRENT_TIMESTAMP
                        WHERE product_id = ?
                    ");

                    $itemPurchaseAfn = round(
                        (float)$item['purchase_price'] * (float)$item['exchange_rate'],
                        2
                    );
                    $itemPurchaseUsd = ($item['currency_code'] === 'USD')
                        ? (float)$item['purchase_price']
                        : ((float)$item['exchange_rate'] > 0
                            ? round((float)$item['purchase_price'] / (float)$item['exchange_rate'], 2)
                            : 0);

                    $stmt->execute([
                        $item['quantity'],
                        $itemPurchaseAfn,
                        $itemPurchaseUsd,
                        $item['currency_code'],
                        $item['product_id']
                    ]);
                }

                /*
                 * Supplier balance is maintained in AFN.
                 */
                if ($dueAmountAFN > 0) {
                    $stmt = $pdo->prepare("
                        UPDATE suppliers
                        SET current_balance =
                                COALESCE(current_balance, 0) + ?,
                            updated_at = CURRENT_TIMESTAMP
                        WHERE supplier_id = ?
                    ");

                    $stmt->execute([
                        $dueAmountAFN,
                        $supplierId
                    ]);
                }

                /*
                 * Paid amount entered on this form is AFN.
                 */
                if ($paidAmount > 0) {
                    $stmt = $pdo->prepare("
                        INSERT INTO supplier_payments
                        (
                            supplier_id,
                            purchase_id,
                            payment_date,
                            amount,
                            payment_method,
                            reference_number,
                            notes
                        )
                        VALUES (?, ?, ?, ?, ?, ?, ?)
                    ");

                    $stmt->execute([
                        $supplierId,
                        $purchaseId,
                        $purchaseDate,
                        $paidAmount,
                        'Cash',
                        $invoiceNumber,
                        'Purchase payment in AFN'
                    ]);
                }

                $pdo->commit();

                header(
                    'Location: purchases_management.php?success=1&invoice=' .
                    urlencode($invoiceNumber)
                );
                exit;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $error = 'Purchase ثبت نه شو: ' .
                    $exception->getMessage();
            }
        }
    }
}

if (isset($_GET['success'])) {
    $invoice = e($_GET['invoice'] ?? '');
    $message = 'Purchase په بریالیتوب ثبت شو.';

    if ($invoice !== '') {
        $message .= ' Invoice Number: ' . $invoice;
    }
}
?>
<!DOCTYPE html>
<html lang="ps" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Purchase Management</title>

<style>
*{box-sizing:border-box}
body{margin:0;padding:20px;font-family:Arial,Tahoma,sans-serif;background:#f4f6f9;color:#222}
.container{max-width:1400px;margin:auto}
.card{background:#fff;border-radius:10px;padding:25px;box-shadow:0 3px 15px rgba(0,0,0,.08)}
h1{margin-top:0;margin-bottom:25px;font-size:25px}
.history-btn,.dashboard-btn{display:inline-flex;align-items:center;gap:7px;margin-bottom:20px;color:#fff;padding:11px 18px;border-radius:6px;text-decoration:none;font-size:15px;font-weight:bold;margin-left:8px}
.history-btn{background:#475569}
.dashboard-btn{background:#6c757d}
.message{background:#d1fae5;color:#065f46;padding:12px;border-radius:6px;margin-bottom:15px;line-height:1.8}
.error{background:#fee2e2;color:#991b1b;padding:12px;border-radius:6px;margin-bottom:15px;line-height:1.8;overflow-wrap:anywhere}
.notice{background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af;padding:12px;border-radius:6px;margin-bottom:18px;line-height:1.8}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:15px;margin-bottom:20px}
.form-group{display:flex;flex-direction:column}
label{margin-bottom:7px;font-weight:bold}
input,select{width:100%;padding:10px;border:1px solid #ccc;border-radius:6px;font-size:15px;background:#fff;color:#222}
input:focus,select:focus{outline:none;border-color:#2563eb;box-shadow:0 0 0 2px rgba(37,99,235,.1)}
.items-wrapper{overflow-x:auto;margin-top:20px}
table{width:100%;border-collapse:collapse;min-width:1150px}
th,td{border:1px solid #ddd;padding:8px;text-align:center}
th{background:#f1f5f9}
.product-name-input{min-width:180px}
.brand-input{min-width:130px}
.capacity-input{min-width:110px}
.quantity{min-width:95px}
.purchase-price{min-width:120px}
.item-currency{min-width:110px}
.line-total{background:#f8fafc;font-weight:bold}
.remove-btn{border:none;background:#dc2626;color:#fff;padding:9px 13px;border-radius:5px;cursor:pointer}
.add-btn{margin-top:15px;border:none;background:#2563eb;color:#fff;padding:11px 18px;border-radius:6px;cursor:pointer;font-size:15px}
.summary{margin-top:25px;max-width:520px;margin-right:auto}
.summary-row{display:flex;justify-content:space-between;align-items:center;padding:10px 0;border-bottom:1px solid #eee;gap:15px}
.summary-row strong{font-size:16px}
.summary-row input{min-width:160px}
.save-btn{margin-top:20px;width:100%;border:none;background:#16a34a;color:#fff;padding:14px;border-radius:7px;cursor:pointer;font-size:17px;font-weight:bold}
.invoice-box{background:#f8fafc;border:1px solid #ddd;padding:11px;border-radius:6px}
.total-detail{line-height:1.9;text-align:left;direction:ltr}
@media(max-width:700px){
 body{padding:10px}
 .card{padding:15px}
 .form-row{grid-template-columns:1fr}
 h1{font-size:21px}
 .summary{max-width:100%}
 .history-btn,.dashboard-btn{width:100%;justify-content:center;margin-left:0}
 .summary-row{align-items:flex-start;flex-wrap:wrap}
}
</style>
</head>

<body>
<div class="container">
<div class="card">

<h1>Purchase Management</h1>

<?php if ($message !== ''): ?>
<div class="message"><?= e($message) ?></div>
<?php endif; ?>

<?php if ($error !== ''): ?>
<div class="error"><?= e($error) ?></div>
<?php endif; ?>

<a href="purchases_history.php" class="history-btn">📋 Purchase History</a>
<a href="admin_dashboard.php" class="dashboard-btn">← Dashboard</a>

<div class="notice">
Each product has its own currency. The product price and total amount are recorded in the same currency.

The Grand Total, Paid Amount, and Due Amount are calculated in AFN.
</div>

<form method="POST" action="" id="purchaseForm">

<div class="form-row">
    <div class="form-group">
        <label for="supplierId">Supplier</label>
        <select name="supplier_id" id="supplierId" required>
            <option value="">Select Supplier</option>
            <?php foreach ($suppliers as $supplier): ?>
                <option value="<?= (int)$supplier['supplier_id'] ?>">
                    <?= e($supplier['supplier_name']) ?>
                    — Remaining Balance:<?= number_format((float)($supplier['current_balance'] ?? 0), 2) ?> AFN
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="form-group">
        <label>Invoice Number</label>
        <div class="invoice-box">Automatically Generated</div>
    </div>
</div>

<div class="form-row">
    <div class="form-group">
        <label for="purchaseDate">Purchase Date</label>
        <input type="date" name="purchase_date" id="purchaseDate"
               value="<?= e(date('Y-m-d')) ?>" required>
    </div>

    <div class="form-group">
        <label>Currency Method</label>
        <div class="invoice-box">
            Select AFN or USD separately for each product.
        </div>
    </div>
</div>

<div id="rateInfo" class="notice" style="display:none">
The USD exchange rate for the selected date will be retrieved from the database.
    <div id="rateInfoText"></div>
</div>

<div class="items-wrapper">
<table>
<thead>
<tr>
    <th>#</th>
    <th>Product</th>
    <th>Brand</th>
    <th>Capacity</th>
    <th>Quantity</th>
    <th>Purchase Price</th>
    <th>Currency</th>
    <th>Total</th>
    <th>Action</th>
</tr>
</thead>

<tbody id="purchaseItems">
<tr class="purchase-row">
    <td class="row-number">1</td>

    <td>
        <input type="text" name="new_product_name[]"
               class="product-name-input"
               placeholder="Product Name" required autocomplete="off">
    </td>

    <td>
        <input type="text" name="brand_name[]"
               class="brand-input"
               placeholder="Brand" required autocomplete="off">
    </td>

    <td>
        <input type="text" name="capacity[]"
               class="capacity-input"
               placeholder="Capacity" required autocomplete="off">
    </td>

    <td>
        <input type="number" name="quantity[]"
               class="quantity" value="1"
               min="0.001" step="any" required>
    </td>

    <td>
        <input type="number" name="purchase_price[]"
               class="purchase-price"
               min="0.01" step="any" required>
    </td>

    <td>
        <select name="item_currency[]" class="item-currency" required>
            <option value="AFN">AFN</option>
            <option value="USD">USD</option>
        </select>
    </td>

    <td>
        <input type="text" class="line-total" value="0.00 AFN" readonly>
    </td>

    <td>
        <button type="button" class="remove-btn" onclick="removeRow(this)">
        Delete
        </button>
    </td>
</tr>
</tbody>
</table>
</div>

<button type="button" class="add-btn" onclick="addRow()">
     + Add Another Product
</button>

<div class="summary">

    <div class="summary-row">
        <strong>Total AFN Products</strong>
        <strong><span id="totalAFNItems">0.00</span> AFN</strong>
    </div>

    <div class="summary-row">
        <strong>Total USD Products</strong>
        <strong><span id="totalUSDItems">0.00</span> USD</strong>
    </div>

    <div class="summary-row">
        <strong>Grand Total په AFN</strong>
        <strong><span id="grandTotalAFN">0.00</span> AFN</strong>
    </div>

    <div class="summary-row">
        <label for="paidAmount">Paid Amount (AFN)</label>
        <input type="number" name="paid_amount" id="paidAmount"
               value="0" min="0" step="0.01" required>
    </div>

    <div class="summary-row">
        <strong>Due Amount (AFN)</strong>
        <strong><span id="dueAmount">0.00</span> AFN</strong>
    </div>

</div>

<button type="submit" name="save_purchase" class="save-btn">
    Save Purchase
</button>

</form>
</div>
</div>

<script>
function numberValue(value) {
    const number = parseFloat(String(value || '').replace(/,/g, '').trim());
    return Number.isFinite(number) ? number : 0;
}

function calculateRow(row) {
    const quantity = numberValue(row.querySelector('.quantity').value);
    const price = numberValue(row.querySelector('.purchase-price').value);
    const currency = row.querySelector('.item-currency').value;
    const total = row.querySelector('.line-total');

    total.value = (quantity * price).toFixed(2) + ' ' + currency;
}

function calculateGrandTotal() {
    let totalAFN = 0;
    let totalUSD = 0;

    document.querySelectorAll('.purchase-row').forEach(row => {
        calculateRow(row);

        const quantity = numberValue(row.querySelector('.quantity').value);
        const price = numberValue(row.querySelector('.purchase-price').value);
        const currency = row.querySelector('.item-currency').value;
        const subtotal = quantity * price;

        if (currency === 'USD') {
            totalUSD += subtotal;
        } else {
            totalAFN += subtotal;
        }
    });

    document.getElementById('totalAFNItems').textContent = totalAFN.toFixed(2);
    document.getElementById('totalUSDItems').textContent = totalUSD.toFixed(2);

    /*
     * The browser does not guess the USD exchange rate.
     * The exact AFN grand total is calculated on the server using
     * the saved exchange rate. The live preview is therefore only
     * a partial amount until the exchange rate is available.
     */
    document.getElementById('grandTotalAFN').textContent =
        totalAFN.toFixed(2) + (totalUSD > 0 ? ' + USD conversion at saved rate' : '');

    calculateDueAmount();
    updateRateDisplay();
}

function calculateDueAmount() {
    const paid = numberValue(document.getElementById('paidAmount').value);
    const totalAFN = numberValue(document.getElementById('totalAFNItems').textContent);
    const totalUSD = numberValue(document.getElementById('totalUSDItems').textContent);

    if (totalUSD > 0) {
        document.getElementById('dueAmount').textContent =
            'د USD نرخ تر ټاکلو وروسته محاسبه کېږي';
    } else {
        document.getElementById('dueAmount').textContent =
            Math.max(0, totalAFN - paid).toFixed(2);
    }
}

function updateRateDisplay() {
    let hasUSD = false;

    document.querySelectorAll('.item-currency').forEach(select => {
        if (select.value === 'USD') {
            hasUSD = true;
        }
    });

    const info = document.getElementById('rateInfo');
    info.style.display = hasUSD ? 'block' : 'none';

    if (hasUSD) {
        document.getElementById('rateInfoText').textContent =
            'د USD جنسونو وروستی Grand Total او Due Amount به د سرور له خوا د همدې نېټې په نرخ محاسبه شي.';
    }
}

function updateRowNumbers() {
    document.querySelectorAll('.purchase-row').forEach((row, index) => {
        row.querySelector('.row-number').textContent = index + 1;
    });
}

function clearRow(row) {
    row.querySelector('.product-name-input').value = '';
    row.querySelector('.brand-input').value = '';
    row.querySelector('.capacity-input').value = '';
    row.querySelector('.quantity').value = '1';
    row.querySelector('.purchase-price').value = '';
    row.querySelector('.item-currency').value = 'AFN';
    row.querySelector('.line-total').value = '0.00 AFN';
}

function addRow() {
    const tbody = document.getElementById('purchaseItems');
    const first = tbody.querySelector('.purchase-row');

    if (!first) return;

    const row = first.cloneNode(true);
    clearRow(row);
    tbody.appendChild(row);

    updateRowNumbers();
    calculateGrandTotal();

    row.querySelector('.product-name-input').focus();
}

function removeRow(button) {
    const tbody = document.getElementById('purchaseItems');
    const rows = tbody.querySelectorAll('.purchase-row');
    const row = button.closest('.purchase-row');

    if (rows.length <= 1) {
        clearRow(row);
    } else {
        row.remove();
    }

    updateRowNumbers();
    calculateGrandTotal();
}

document.addEventListener('input', event => {
    if (
        event.target.matches('.quantity') ||
        event.target.matches('.purchase-price') ||
        event.target.id === 'paidAmount'
    ) {
        calculateGrandTotal();
    }
});

document.addEventListener('change', event => {
    if (
        event.target.matches('.item-currency') ||
        event.target.matches('.quantity') ||
        event.target.matches('.purchase-price')
    ) {
        calculateGrandTotal();
    }
});

document.addEventListener('DOMContentLoaded', () => {
    calculateGrandTotal();
});
</script>

</body>
</html>
