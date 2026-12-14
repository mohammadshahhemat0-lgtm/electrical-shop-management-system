
<?php
// ============================================
// EXPENSES MANAGEMENT SYSTEM
// Complete working code for electrical shop
// ============================================

// --- Database Configuration ---
$host = 'localhost';
$dbname = 'electrical_shop_management';
$username = 'root';
$password = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

// --- Start Session for Messages ---
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// --- Helper Functions ---
function redirect($url) {
    header("Location: $url");
    exit;
}

function setMessage($text, $type = 'success') {
    $_SESSION['message'] = $text;
    $_SESSION['msg_type'] = $type;
}

// --- Handle POST Actions ---

// ADD / UPDATE Expense
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    $category = trim($_POST['category'] ?? '');
    $name = trim($_POST['name'] ?? '');
    $amount = filter_var($_POST['amount'] ?? 0, FILTER_VALIDATE_FLOAT);
    $expense_date = $_POST['expense_date'] ?? '';
    $payment_method = $_POST['payment_method'] ?? '';
    $description = trim($_POST['description'] ?? '');

    // Validation
    $errors = [];
    if (empty($category)) $errors[] = "Category is required.";
    if (empty($name)) $errors[] = "Name is required.";
    if ($amount === false || $amount <= 0) $errors[] = "Valid amount is required.";
    if (empty($expense_date)) $errors[] = "Date is required.";
    if (empty($payment_method)) $errors[] = "Payment method is required.";

    if (empty($errors)) {
        try {
            if ($action === 'add') {
                $sql = "INSERT INTO expenses (category, name, amount, expense_date, payment_method, description, added_by) 
                        VALUES (:category, :name, :amount, :expense_date, :payment_method, :description, :added_by)";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    ':category' => $category,
                    ':name' => $name,
                    ':amount' => $amount,
                    ':expense_date' => $expense_date,
                    ':payment_method' => $payment_method,
                    ':description' => $description,
                    ':added_by' => $_SESSION['username'] ?? 'System'
                ]);
                setMessage("Expense added successfully.", 'success');
            } elseif ($action === 'edit' && isset($_POST['expense_id'])) {
                $id = filter_var($_POST['expense_id'], FILTER_VALIDATE_INT);
                if ($id) {
                    $sql = "UPDATE expenses SET category = :category, name = :name, amount = :amount, 
                            expense_date = :expense_date, payment_method = :payment_method, description = :description 
                            WHERE id = :id";
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute([
                        ':category' => $category,
                        ':name' => $name,
                        ':amount' => $amount,
                        ':expense_date' => $expense_date,
                        ':payment_method' => $payment_method,
                        ':description' => $description,
                        ':id' => $id
                    ]);
                    setMessage("Expense updated successfully.", 'success');
                }
            }
        } catch (PDOException $e) {
            setMessage("Database error: " . $e->getMessage(), 'danger');
        }
    } else {
        setMessage(implode(" ", $errors), 'danger');
    }
    redirect('expenses.php');
}

// DELETE Expense
if (isset($_GET['delete'])) {
    $id = filter_var($_GET['delete'], FILTER_VALIDATE_INT);
    if ($id) {
        try {
            $stmt = $pdo->prepare("DELETE FROM expenses WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $id]);
            setMessage("Expense deleted successfully.", 'success');
        } catch (PDOException $e) {
            setMessage("Delete failed: " . $e->getMessage(), 'danger');
        }
    }
    redirect('expenses.php');
}

// --- Fetch Filters ---
$filter_date = $_GET['filter_date'] ?? '';
$filter_category = $_GET['filter_category'] ?? '';
$filter_payment = $_GET['filter_payment'] ?? '';
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$perPage = 15;
$offset = ($page - 1) * $perPage;

// --- Build WHERE clause ---
$where = [];
$params = [];
if (!empty($filter_date)) {
    $where[] = "DATE(expense_date) = :filter_date";
    $params[':filter_date'] = $filter_date;
}
if (!empty($filter_category)) {
    $where[] = "category = :filter_category";
    $params[':filter_category'] = $filter_category;
}
if (!empty($filter_payment)) {
    $where[] = "payment_method = :filter_payment";
    $params[':filter_payment'] = $filter_payment;
}
$whereClause = count($where) ? "WHERE " . implode(" AND ", $where) : "";

// --- Count total for pagination ---
$countSql = "SELECT COUNT(*) as total FROM expenses $whereClause";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$totalRecords = $countStmt->fetch()['total'];
$totalPages = ceil($totalRecords / $perPage);

// --- Fetch expenses with pagination ---
$sql = "SELECT id, category, name, amount, expense_date, payment_method, description, added_by, created_at 
        FROM expenses $whereClause 
        ORDER BY expense_date DESC, created_at DESC 
        LIMIT :limit OFFSET :offset";
$stmt = $pdo->prepare($sql);
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
foreach ($params as $key => $val) {
    $stmt->bindValue($key, $val);
}
$stmt->execute();
$expenses = $stmt->fetchAll();

// --- Get Totals ---
// Today
$today = date('Y-m-d');
$stmtToday = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) as total FROM expenses WHERE DATE(expense_date) = :today");
$stmtToday->execute([':today' => $today]);
$totalToday = $stmtToday->fetch()['total'];

// This Month
$firstDay = date('Y-m-01');
$lastDay = date('Y-m-t');
$stmtMonth = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) as total FROM expenses WHERE expense_date BETWEEN :first AND :last");
$stmtMonth->execute([':first' => $firstDay, ':last' => $lastDay]);
$totalMonth = $stmtMonth->fetch()['total'];

// Overall
$stmtOverall = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) as total FROM expenses");
$stmtOverall->execute();
$totalOverall = $stmtOverall->fetch()['total'];

// --- Fetch Distinct Categories & Payment Methods for Filter ---
$catStmt = $pdo->query("SELECT DISTINCT category FROM expenses ORDER BY category");
$categories = $catStmt->fetchAll();
$payStmt = $pdo->query("SELECT DISTINCT payment_method FROM expenses ORDER BY payment_method");
$paymentMethods = $payStmt->fetchAll();

// --- Display Messages ---
$message = $_SESSION['message'] ?? '';
$msg_type = $_SESSION['msg_type'] ?? 'success';
unset($_SESSION['message'], $_SESSION['msg_type']);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Expenses Management - Electrical Shop</title>
    <!-- Bootstrap 5 + Icons + DataTables (for search) -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.4/css/dataTables.bootstrap5.min.css">
    <style>
        body { background: #f8f9fa; }
        .card-shadow { box-shadow: 0 0.5rem 1rem rgba(0,0,0,0.08); border: none; }
        .stats-card { border-left: 5px solid #0d6efd; background: white; }
        .table-responsive { overflow-x: auto; }
        .action-icons i { font-size: 1.2rem; margin: 0 4px; cursor: pointer; }
        .btn-sm { padding: 0.25rem 0.6rem; }
        .pagination .page-link { color: #0d6efd; }
        .filter-section { background: white; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; }
        @media (max-width: 576px) { .filter-section .row > div { margin-bottom: 0.5rem; } }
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
<div class="container py-4">
         
    <a href="admin_dashboard.php" class="back-btn">
                ← Back to Dashboard
            </a>
    <!-- Page Header -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap">
        <h2 class="fw-bold"><i class="bi bi-wallet2 me-2"></i>Expenses Management</h2>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#expenseModal" onclick="resetForm()">
            <i class="bi bi-plus-circle me-1"></i>Add Expense
        </button>
    </div>

    <!-- Alert Messages -->
    <?php if ($message): ?>
        <div class="alert alert-<?= $msg_type ?> alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Stats Cards -->
    <div class="row g-3 mb-4">
        <div class="col-md-4 col-sm-6">
            <div class="card stats-card p-3">
                <small class="text-muted">Today's Expenses</small>
                <h4 class="fw-bold text-primary">$ <?= number_format($totalToday, 2) ?></h4>
            </div>
        </div>
        <div class="col-md-4 col-sm-6">
            <div class="card stats-card p-3" style="border-left-color:#198754;">
                <small class="text-muted">This Month</small>
                <h4 class="fw-bold text-success">$ <?= number_format($totalMonth, 2) ?></h4>
            </div>
        </div>
        <div class="col-md-4 col-sm-6">
            <div class="card stats-card p-3" style="border-left-color:#dc3545;">
                <small class="text-muted">Total Overall</small>
                <h4 class="fw-bold text-danger">$ <?= number_format($totalOverall, 2) ?></h4>
            </div>
        </div>
    </div>

    <!-- Filter Section -->
    <div class="filter-section">
        <form method="GET" action="" class="row g-2 align-items-end">
            <div class="col-md-3 col-sm-6">
                <label class="form-label fw-semibold">Date</label>
                <input type="date" name="filter_date" class="form-control" value="<?= htmlspecialchars($filter_date) ?>">
            </div>
            <div class="col-md-3 col-sm-6">
                <label class="form-label fw-semibold">Category</label>
                <select name="filter_category" class="form-select">
                    <option value="">All Categories</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= htmlspecialchars($cat['category']) ?>" <?= ($filter_category == $cat['category']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cat['category']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 col-sm-6">
                <label class="form-label fw-semibold">Payment Method</label>
                <select name="filter_payment" class="form-select">
                    <option value="">All Methods</option>
                    <?php foreach ($paymentMethods as $pm): ?>
                        <option value="<?= htmlspecialchars($pm['payment_method']) ?>" <?= ($filter_payment == $pm['payment_method']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($pm['payment_method']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 col-sm-6 d-flex gap-2">
                <button type="submit" class="btn btn-primary w-100"><i class="bi bi-funnel me-1"></i>Filter</button>
                <a href="expenses.php" class="btn btn-outline-secondary w-100"><i class="bi bi-arrow-repeat me-1"></i>Reset</a>
            </div>
        </form>
    </div>

    <!-- Expenses Table -->
    <div class="card card-shadow">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table id="expensesTable" class="table table-hover align-middle mb-0" style="font-size:0.9rem;">
                    <thead class="table-light">
                        <tr>
                            <th>ID</th>
                            <th>Category</th>
                            <th>Name</th>
                            <th>Amount</th>
                            <th>Date</th>
                            <th>Payment</th>
                            <th>Description</th>
                            <th>Added By</th>
                            <th>Created</th>
                            <th class="text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($expenses) > 0): ?>
                            <?php foreach ($expenses as $exp): ?>
                                <tr>
                                    <td><?= $exp['id'] ?></td>
                                    <td><span class="badge bg-secondary"><?= htmlspecialchars($exp['category']) ?></span></td>
                                    <td><?= htmlspecialchars($exp['name']) ?></td>
                                    <td><strong>$ <?= number_format($exp['amount'], 2) ?></strong></td>
                                    <td><?= date('d-m-Y', strtotime($exp['expense_date'])) ?></td>
                                    <td><?= htmlspecialchars($exp['payment_method']) ?></td>
                                    <td><?= htmlspecialchars(substr($exp['description'], 0, 30)) ?><?= strlen($exp['description']) > 30 ? '...' : '' ?></td>
                                    <td><?= htmlspecialchars($exp['added_by']) ?></td>
                                    <td><?= date('d-m-Y H:i', strtotime($exp['created_at'])) ?></td>
                                    <td class="text-center">
                                        <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#expenseModal"
                                            onclick="editExpense(<?= $exp['id'] ?>, '<?= addslashes($exp['category']) ?>', '<?= addslashes($exp['name']) ?>', '<?= $exp['amount'] ?>', '<?= $exp['expense_date'] ?>', '<?= addslashes($exp['payment_method']) ?>', '<?= addslashes($exp['description']) ?>')">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <a href="?delete=<?= $exp['id'] ?>" class="btn btn-sm btn-outline-danger" 
                                           onclick="return confirm('Are you sure you want to delete this expense?');">
                                            <i class="bi bi-trash3"></i>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="10" class="text-center py-3 text-muted">No expenses found.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <!-- Pagination -->
            <?php if ($totalPages > 1): ?>
                <div class="d-flex justify-content-between align-items-center p-3 border-top">
                    <span>Showing <?= $offset+1 ?> – <?= min($offset+$perPage, $totalRecords) ?> of <?= $totalRecords ?></span>
                    <nav>
                        <ul class="pagination pagination-sm mb-0">
                            <li class="page-item <?= ($page <= 1) ? 'disabled' : '' ?>">
                                <a class="page-link" href="?page=<?= $page-1 ?>&<?= http_build_query(array_filter(['filter_date'=>$filter_date,'filter_category'=>$filter_category,'filter_payment'=>$filter_payment])) ?>">Prev</a>
                            </li>
                            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                <li class="page-item <?= ($i == $page) ? 'active' : '' ?>">
                                    <a class="page-link" href="?page=<?= $i ?>&<?= http_build_query(array_filter(['filter_date'=>$filter_date,'filter_category'=>$filter_category,'filter_payment'=>$filter_payment])) ?>"><?= $i ?></a>
                                </li>
                            <?php endfor; ?>
                            <li class="page-item <?= ($page >= $totalPages) ? 'disabled' : '' ?>">
                                <a class="page-link" href="?page=<?= $page+1 ?>&<?= http_build_query(array_filter(['filter_date'=>$filter_date,'filter_category'=>$filter_category,'filter_payment'=>$filter_payment])) ?>">Next</a>
                            </li>
                        </ul>
                    </nav>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ============================================ -->
<!-- ADD / EDIT MODAL -->
<!-- ============================================ -->
<div class="modal fade" id="expenseModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="">
                <div class="modal-header">
                    <h5 class="modal-title" id="modalTitle"><i class="bi bi-plus-circle me-2"></i>Add Expense</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="action" id="formAction" value="add">
                    <input type="hidden" name="expense_id" id="expenseId" value="">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Category *</label>
                            <input type="text" name="category" id="category" class="form-control" placeholder="e.g. Utilities" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Expense Name *</label>
                            <input type="text" name="name" id="name" class="form-control" placeholder="e.g. Electricity Bill" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Amount ($) *</label>
                            <input type="number" step="0.01" name="amount" id="amount" class="form-control" placeholder="0.00" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Expense Date *</label>
                            <input type="date" name="expense_date" id="expenseDate" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Payment Method *</label>
                            <select name="payment_method" id="paymentMethod" class="form-select" required>
                                <option value="">Select...</option>
                                <option value="Cash">Cash</option>
                                <option value="Bank">Bank</option>
                                <option value="Mobile Money">Mobile Money</option>
                                <option value="Credit Card">Credit Card</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label fw-semibold">Description</label>
                            <textarea name="description" id="description" class="form-control" rows="2" placeholder="Optional notes"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="saveBtn">Save Expense</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Bootstrap JS & DataTables (for search) -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.4/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.4/js/dataTables.bootstrap5.min.js"></script>

<script>
    // Reset form for Add
    function resetForm() {
        document.getElementById('formAction').value = 'add';
        document.getElementById('expenseId').value = '';
        document.getElementById('modalTitle').innerHTML = '<i class="bi bi-plus-circle me-2"></i>Add Expense';
        document.getElementById('saveBtn').innerHTML = 'Add Expense';
        document.getElementById('category').value = '';
        document.getElementById('name').value = '';
        document.getElementById('amount').value = '';
        document.getElementById('expenseDate').value = '';
        document.getElementById('paymentMethod').value = '';
        document.getElementById('description').value = '';
        // Remove any previous validation styling
        document.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
    }

    // Edit: populate form with individual parameters
    function editExpense(id, category, name, amount, expenseDate, paymentMethod, description) {
        // Reset form first
        resetForm();
        
        // Set the form action to edit
        document.getElementById('formAction').value = 'edit';
        document.getElementById('expenseId').value = id;
        document.getElementById('modalTitle').innerHTML = '<i class="bi bi-pencil me-2"></i>Edit Expense';
        document.getElementById('saveBtn').innerHTML = 'Update Expense';
        
        // Populate form fields - important: amount must be set as a number
        document.getElementById('category').value = category || '';
        document.getElementById('name').value = name || '';
        document.getElementById('amount').value = amount || '';
        document.getElementById('expenseDate').value = expenseDate || '';
        document.getElementById('paymentMethod').value = paymentMethod || '';
        document.getElementById('description').value = description || '';
    }

    // Initialize DataTable (for search/filter on client side)
    $(document).ready(function() {
        $('#expensesTable').DataTable({
            "paging": false,
            "info": false,
            "searching": true,
            "ordering": true,
            "columnDefs": [
                { "orderable": false, "targets": 9 } // actions column
            ],
            "language": {
                "search": "Search:",
                "searchPlaceholder": "Type to filter..."
            }
        });
    });
</script>

</body>
</html>