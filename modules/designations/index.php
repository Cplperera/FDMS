
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$search = trim($_GET['search'] ?? '');
$status_filter = trim($_GET['status'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));

$per_page = 10;
$offset = ($page - 1) * $per_page;

$errors = [];

// Handle inactive / activate action
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        $errors[] = "Invalid form submission.";
    } else {

        $designation_id = filter_input(
            INPUT_POST,
            'designation_id',
            FILTER_VALIDATE_INT
        );

        $new_status = $_POST['new_status'] ?? '';

        if (
            !$designation_id ||
            !in_array($new_status, ['Active', 'Inactive'], true)
        ) {
            $errors[] = "Invalid designation action.";
        } else {

            $stmt = $conn->prepare("
                UPDATE designations
                SET status = ?
                WHERE id = ?
            ");

            $stmt->bind_param("si", $new_status, $designation_id);

            if ($stmt->execute()) {
                $stmt->close();

                header("Location: index.php?status_updated=1");
                exit();
            } else {
                error_log("Designation status error: " . $stmt->error);
                $errors[] = "Unable to update designation status.";
                $stmt->close();
            }
        }
    }
}

// Build filters
$where = [];
$params = [];
$types = '';

if ($search !== '') {
    $where[] = "designation_name LIKE ?";
    $params[] = "%$search%";
    $types .= 's';
}

if (in_array($status_filter, ['Active', 'Inactive'], true)) {
    $where[] = "status = ?";
    $params[] = $status_filter;
    $types .= 's';
}

$where_sql = !empty($where)
    ? "WHERE " . implode(" AND ", $where)
    : "";

// Summary counts
$summary = [
    'total' => 0,
    'active' => 0,
    'inactive' => 0
];

$summary_result = $conn->query("
    SELECT
        COUNT(*) AS total,
        SUM(status = 'Active') AS active,
        SUM(status = 'Inactive') AS inactive
    FROM designations
");

if ($summary_result) {
    $summary = $summary_result->fetch_assoc();
}

// Total records
$count_sql = "
    SELECT COUNT(*) AS total
    FROM designations
    $where_sql
";

$count_stmt = $conn->prepare($count_sql);

if ($types !== '') {
    $count_stmt->bind_param($types, ...$params);
}

$count_stmt->execute();
$total_records = (int)$count_stmt->get_result()->fetch_assoc()['total'];
$count_stmt->close();

$total_pages = max(1, (int)ceil($total_records / $per_page));

if ($page > $total_pages) {
    $page = $total_pages;
    $offset = ($page - 1) * $per_page;
}

// Fetch designations
$sql = "
    SELECT
        d.*,
        u.full_name AS created_by_name
    FROM designations d
    LEFT JOIN users u ON d.created_by = u.id
    $where_sql
    ORDER BY d.designation_name ASC
    LIMIT ? OFFSET ?
";

$stmt = $conn->prepare($sql);

$query_params = $params;
$query_types = $types . 'ii';

$query_params[] = $per_page;
$query_params[] = $offset;

$stmt->bind_param($query_types, ...$query_params);
$stmt->execute();

$result = $stmt->get_result();

$designations = [];

while ($row = $result->fetch_assoc()) {
    $designations[] = $row;
}

$stmt->close();

// Pagination URL
function pageUrl($page) {
    return '?' . http_build_query([
        'search' => $_GET['search'] ?? '',
        'status' => $_GET['status'] ?? '',
        'page' => $page
    ]);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Designation Management | FDMS</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">

<style>
body {
    background: #f4f7fe;
    font-family: Arial, sans-serif;
    color: #2b3674;
}
.page-container {
    max-width: 1200px;
    margin: 35px auto;
    padding: 0 15px;
}
.page-title {
    font-weight: 700;
}
.summary-card, .content-card {
    background: #fff;
    border-radius: 14px;
    padding: 22px;
    box-shadow: 0 4px 15px rgba(0,0,0,.04);
}
.summary-card h3 {
    font-weight: 700;
    margin: 8px 0 0;
}
.summary-icon {
    font-size: 23px;
    color: #4318ff;
}
.btn-primary {
    background: #4318ff;
    border-color: #4318ff;
}
.btn-primary:hover {
    background: #3210cc;
    border-color: #3210cc;
}
.table th {
    color: #2b3674;
    font-size: 13px;
    white-space: nowrap;
}
.table td {
    vertical-align: middle;
}
.badge-active {
    background: #dcfce7;
    color: #166534;
}
.badge-inactive {
    background: #fee2e2;
    color: #991b1b;
}
</style>
</head>

<body>

<div class="page-container">

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
        <div>
            <h3 class="page-title">
                <i class="fa-solid fa-list-check me-2"></i>
                Designation Management
            </h3>
            <p class="text-muted mb-0">
                Manage available designations for foreign representatives.
            </p>
        </div>

        <a href="create.php" class="btn btn-primary">
            <i class="fa-solid fa-plus me-2"></i>
            Add Designation
        </a>
    </div>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger">
            <?php foreach ($errors as $error): ?>
                <div><?= e($error) ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['created'])): ?>
        <div class="alert alert-success alert-dismissible fade show">
            Designation added successfully.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['updated'])): ?>
        <div class="alert alert-success alert-dismissible fade show">
            Designation updated successfully.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['status_updated'])): ?>
        <div class="alert alert-success alert-dismissible fade show">
            Designation status updated successfully.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Summary -->
    <div class="row g-3 mb-4">

        <div class="col-md-4">
            <div class="summary-card">
                <i class="fa-solid fa-list summary-icon"></i>
                <p class="text-muted mb-0 mt-2">Total Designations</p>
                <h3><?= (int)$summary['total'] ?></h3>
            </div>
        </div>

        <div class="col-md-4">
            <div class="summary-card">
                <i class="fa-solid fa-circle-check text-success summary-icon"></i>
                <p class="text-muted mb-0 mt-2">Active Designations</p>
                <h3><?= (int)$summary['active'] ?></h3>
            </div>
        </div>

        <div class="col-md-4">
            <div class="summary-card">
                <i class="fa-solid fa-circle-xmark text-danger summary-icon"></i>
                <p class="text-muted mb-0 mt-2">Inactive Designations</p>
                <h3><?= (int)$summary['inactive'] ?></h3>
            </div>
        </div>

    </div>

    <!-- Table -->
    <div class="content-card">

        <form method="GET" class="row g-3 mb-4">

            <div class="col-md-6">
                <input type="text"
                       name="search"
                       class="form-control"
                       placeholder="Search designation..."
                       value="<?= e($search) ?>">
            </div>

            <div class="col-md-3">
                <select name="status" class="form-select">
                    <option value="">All Statuses</option>
                    <option value="Active" <?= $status_filter === 'Active' ? 'selected' : '' ?>>Active</option>
                    <option value="Inactive" <?= $status_filter === 'Inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>
            </div>

            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-search me-1"></i> Search
                </button>

                <a href="index.php" class="btn btn-light border">
                    Reset
                </a>
            </div>

        </form>

        <div class="table-responsive">

            <table class="table table-hover align-middle">

                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>Designation</th>
                        <th>Description</th>
                        <th>Status</th>
                        <th>Registered By</th>
                        <th>Created Date</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($designations)): ?>

                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">
                            No designations found.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($designations as $index => $designation): ?>

                        <tr>
                            <td><?= $offset + $index + 1 ?></td>

                            <td>
                                <strong><?= e($designation['designation_name']) ?></strong>
                            </td>

                            <td>
                                <?= e($designation['description'] ?: '-') ?>
                            </td>

                            <td>
                                <?php if ($designation['status'] === 'Active'): ?>
                                    <span class="badge badge-active">Active</span>
                                <?php else: ?>
                                    <span class="badge badge-inactive">Inactive</span>
                                <?php endif; ?>
                            </td>

                            <td><?= e($designation['created_by_name'] ?: '-') ?></td>

                            <td><?= e(date('d M Y', strtotime($designation['created_at']))) ?></td>

                            <td>
                                <div class="d-flex gap-2">

                                    <a href="edit.php?id=<?= (int)$designation['id'] ?>"
                                       class="btn btn-sm btn-outline-primary"
                                       title="Edit">
                                        <i class="fa-solid fa-pen"></i>
                                    </a>

                                    <form method="POST"
                                          onsubmit="return confirm('Are you sure you want to change this designation status?');">

                                        <input type="hidden" name="csrf_token"
                                               value="<?= e($_SESSION['csrf_token']) ?>">

                                        <input type="hidden" name="designation_id"
                                               value="<?= (int)$designation['id'] ?>">

                                        <input type="hidden" name="new_status"
                                               value="<?= $designation['status'] === 'Active' ? 'Inactive' : 'Active' ?>">

                                        <button type="submit"
                                                class="btn btn-sm <?= $designation['status'] === 'Active' ? 'btn-outline-danger' : 'btn-outline-success' ?>"
                                                title="<?= $designation['status'] === 'Active' ? 'Deactivate' : 'Activate' ?>">

                                            <i class="fa-solid <?= $designation['status'] === 'Active' ? 'fa-ban' : 'fa-check' ?>"></i>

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

        <!-- Pagination -->
        <?php if ($total_pages > 1): ?>

            <nav class="mt-3">
                <ul class="pagination justify-content-end">

                    <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= e(pageUrl(max(1, $page - 1))) ?>">
                            Previous
                        </a>
                    </li>

                    <?php for ($i = 1; $i <= $total_pages; $i++): ?>

                        <li class="page-item <?= $page === $i ? 'active' : '' ?>">
                            <a class="page-link" href="<?= e(pageUrl($i)) ?>">
                                <?= $i ?>
                            </a>
                        </li>

                    <?php endfor; ?>

                    <li class="page-item <?= $page >= $total_pages ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= e(pageUrl(min($total_pages, $page + 1))) ?>">
                            Next
                        </a>
                    </li>

                </ul>
            </nav>

        <?php endif; ?>

        <div class="text-muted small">
            Showing <?= count($designations) ?> of <?= $total_records ?> designations.
        </div>

    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
