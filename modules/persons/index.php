
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

/* =====================================================
   HELPER FUNCTIONS
===================================================== */

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function bindParams($stmt, $types, &$params) {

    if (empty($params)) {
        return true;
    }

    $bindParams = [$types];

    foreach ($params as $key => &$value) {
        $bindParams[] = &$value;
    }

    return call_user_func_array(
        [$stmt, 'bind_param'],
        $bindParams
    );
}

function prepareQuery($conn, $sql) {

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        die("SQL Prepare Error: " . e($conn->error));
    }

    return $stmt;
}

function pageUrl($page, $queryString) {
    $queryString['page'] = $page;
    return '?' . http_build_query($queryString);
}

/* =====================================================
   SEARCH AND FILTERS
===================================================== */

$search = trim($_GET['search'] ?? '');
$status = $_GET['status'] ?? '';

if (!in_array($status, ['', 'Active', 'Inactive'], true)) {
    $status = '';
}

/* =====================================================
   PAGINATION
===================================================== */

$limit = 10;
$page = max(1, (int)($_GET['page'] ?? 1));

/* =====================================================
   SUMMARY STATISTICS
===================================================== */

$summarySQL = "
    SELECT
        COUNT(*) AS total_persons,
        SUM(CASE WHEN status = 'Active' THEN 1 ELSE 0 END) AS active_persons,
        SUM(CASE WHEN status = 'Inactive' THEN 1 ELSE 0 END) AS inactive_persons
    FROM persons
";

$summaryResult = $conn->query($summarySQL);

if (!$summaryResult) {
    die("Summary SQL Error: " . e($conn->error));
}

$summary = $summaryResult->fetch_assoc();

$totalPersons = (int)($summary['total_persons'] ?? 0);
$activePersons = (int)($summary['active_persons'] ?? 0);
$inactivePersons = (int)($summary['inactive_persons'] ?? 0);

/* =====================================================
   BUILD SEARCH CONDITIONS
===================================================== */

$where = [];
$params = [];
$types = '';

if ($search !== '') {

    $where[] = "(
        p.full_name LIKE ?
        OR p.designation LIKE ?
        OR p.organization LIKE ?
        OR p.nationality LIKE ?

        OR EXISTS (
            SELECT 1
            FROM person_appointments pa_search

            INNER JOIN organizations o_search
                ON pa_search.organization_id = o_search.id

            INNER JOIN designations d_search
                ON pa_search.designation_id = d_search.id

            WHERE pa_search.person_id = p.id
              AND (
                    o_search.organization_name LIKE ?
                    OR o_search.country LIKE ?
                    OR d_search.designation_name LIKE ?
              )
        )
    )";

    $searchValue = '%' . $search . '%';

    for ($i = 0; $i < 7; $i++) {
        $params[] = $searchValue;
    }

    $types .= 'sssssss';
}

if ($status !== '') {

    $where[] = "p.status = ?";

    $params[] = $status;

    $types .= 's';
}

$whereSQL = !empty($where)
    ? "WHERE " . implode(" AND ", $where)
    : "";

/* =====================================================
   COUNT FILTERED RECORDS
===================================================== */

$countSQL = "
    SELECT COUNT(*) AS total
    FROM persons p
    $whereSQL
";

$countStmt = prepareQuery($conn, $countSQL);

if (!empty($params)) {
    bindParams($countStmt, $types, $params);
}

if (!$countStmt->execute()) {
    die("Count Execute Error: " . e($countStmt->error));
}

$countResult = $countStmt->get_result();
$countRow = $countResult->fetch_assoc();

$totalFiltered = (int)($countRow['total'] ?? 0);

$countStmt->close();

/* =====================================================
   CALCULATE PAGINATION
===================================================== */

$totalPages = max(1, (int)ceil($totalFiltered / $limit));

if ($page > $totalPages) {
    $page = $totalPages;
}

$offset = ($page - 1) * $limit;

/* =====================================================
   FETCH PERSON RECORDS
===================================================== */

$sql = "
    SELECT
        p.id,
        p.full_name,
        p.designation,
        p.organization,
        p.nationality,
        p.contact_number,
        p.email,
        p.notes,
        p.status,
        p.created_at,

        /* DESIGNATION - CURRENT FIRST, OTHERWISE LATEST FORMER */

        (
            SELECT d.designation_name
            FROM person_appointments pa
            INNER JOIN designations d
                ON pa.designation_id = d.id
            WHERE pa.person_id = p.id
            ORDER BY
                CASE WHEN pa.end_date IS NULL THEN 0 ELSE 1 END ASC,
                pa.start_date DESC,
                pa.id DESC
            LIMIT 1
        ) AS current_designations,

        /* ORGANIZATION - CURRENT FIRST, OTHERWISE LATEST FORMER */

        (
            SELECT o.organization_name
            FROM person_appointments pa
            INNER JOIN organizations o
                ON pa.organization_id = o.id
            WHERE pa.person_id = p.id
            ORDER BY
                CASE WHEN pa.end_date IS NULL THEN 0 ELSE 1 END ASC,
                pa.start_date DESC,
                pa.id DESC
            LIMIT 1
        ) AS current_organizations,

        /* TOTAL APPOINTMENTS */

        (
            SELECT COUNT(*)
            FROM person_appointments pa
            WHERE pa.person_id = p.id
        ) AS total_appointments,

        /* CURRENT APPOINTMENTS */

        (
            SELECT COUNT(*)
            FROM person_appointments pa
            WHERE pa.person_id = p.id
              AND pa.end_date IS NULL
        ) AS current_appointments,

        /* FORMER APPOINTMENTS */

        (
            SELECT COUNT(*)
            FROM person_appointments pa
            WHERE pa.person_id = p.id
              AND pa.end_date IS NOT NULL
        ) AS former_appointments

    FROM persons p

    $whereSQL

    ORDER BY
        CASE WHEN p.status = 'Active' THEN 0 ELSE 1 END,
        p.full_name ASC

    LIMIT ? OFFSET ?
";

$stmt = prepareQuery($conn, $sql);

$queryParams = $params;
$queryParams[] = $limit;
$queryParams[] = $offset;

$queryTypes = $types . 'ii';

bindParams($stmt, $queryTypes, $queryParams);

if (!$stmt->execute()) {
    die("Person Query Error: " . e($stmt->error));
}

$result = $stmt->get_result();
$persons = $result->fetch_all(MYSQLI_ASSOC);

$stmt->close();

/* =====================================================
   PAGINATION URL
===================================================== */

$queryString = [
    'search' => $search,
    'status' => $status
];

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Person Management | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>

        body {
            background: #f4f7fe;
            color: #2b3674;
            font-family: Arial, sans-serif;
        }

        .page-container {
            max-width: 1500px;
            margin: 35px auto;
            padding: 0 20px;
        }

        .page-header h3 {
            font-weight: 700;
            color: #2b3674;
        }

        .summary-card {
            background: #fff;
            border-radius: 14px;
            padding: 22px;
            height: 100%;
            box-shadow: 0 4px 15px rgba(0,0,0,.04);
        }

        .summary-icon {
            width: 45px;
            height: 45px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 19px;
            background: #f0edff;
            color: #4318ff;
        }

        .summary-number {
            font-size: 27px;
            font-weight: 700;
            margin-top: 12px;
            color: #2b3674;
        }

        .summary-label {
            color: #707eae;
            font-size: 13px;
        }

        .content-card {
            background: #fff;
            border-radius: 15px;
            padding: 25px;
            box-shadow: 0 4px 15px rgba(0,0,0,.04);
        }

        .btn-primary {
            background: #4318ff;
            border-color: #4318ff;
            border-radius: 8px;
        }

        .btn-primary:hover {
            background: #3210d0;
            border-color: #3210d0;
        }

        .form-control,
        .form-select {
            border-radius: 8px;
            padding: 10px 12px;
            border: 1px solid #dce1ed;
        }

        .table th {
            background: #f8f9fd;
            color: #707eae;
            font-size: 12px;
            text-transform: uppercase;
            white-space: nowrap;
            padding: 15px 12px;
        }

        .table td {
            padding: 15px 12px;
            vertical-align: middle;
            color: #2b3674;
        }

        .person-name {
            font-weight: 700;
            color: #2b3674;
        }

        .badge-active {
            background: #dcfce7;
            color: #15803d;
            padding: 7px 11px;
            border-radius: 20px;
        }

        .badge-inactive {
            background: #e5e7eb;
            color: #4b5563;
            padding: 7px 11px;
            border-radius: 20px;
        }

        /* Current APPOINTMENT BADGE */

        .badge-Current {
            display: inline-block;
            background: #dcfce7;
            color: #15803d;
            border: 1px solid #bbf7d0;
            padding: 7px 11px;
            border-radius: 7px;
            font-size: 12px;
            font-weight: 700;
            margin: 2px;
        }

        /* FORMER APPOINTMENT HIGHLIGHT */

        .badge-former {
            display: inline-block;
            background: #fff0db;
            color: #b45309;
            border: 1px solid #fed7aa;
            border-left: 4px solid #f59e0b;
            padding: 7px 11px;
            border-radius: 7px;
            font-size: 12px;
            font-weight: 700;
            margin: 2px;
        }

        .no-appointment {
            color: #9ca3af;
            font-size: 13px;
        }

        .pagination .page-link {
            color: #4318ff;
            border-radius: 7px;
            margin: 0 3px;
        }

        .pagination .active .page-link {
            background: #4318ff;
            border-color: #4318ff;
            color: #fff;
        }

        .empty-state {
            padding: 50px 15px;
            text-align: center;
            color: #707eae;
        }

        .empty-state i {
            font-size: 42px;
            margin-bottom: 15px;
            color: #b4bcd5;
        }

    </style>

</head>

<body>

<div class="page-container">

    <!-- PAGE HEADER -->

    <div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">

        <div>

            <h3>
                <i class="fa-solid fa-users me-2"></i>
                Person Management
            </h3>

            <p class="text-muted mb-0">
                Manage foreign representatives and their appointment history.
            </p>

        </div>

        <a href="create.php" class="btn btn-primary px-4 py-2">

            <i class="fa-solid fa-user-plus me-2"></i>
            Register Person

        </a>

    </div>

    <!-- SUCCESS ALERTS -->

    <?php if (isset($_GET['created'])): ?>

        <div class="alert alert-success alert-dismissible fade show">

            <i class="fa-solid fa-circle-check me-2"></i>
            Person registered successfully.

            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>

        </div>

    <?php endif; ?>

    <?php if (isset($_GET['updated'])): ?>

        <div class="alert alert-success alert-dismissible fade show">

            <i class="fa-solid fa-circle-check me-2"></i>
            Person details updated successfully.

            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>

        </div>

    <?php endif; ?>

    <!-- SUMMARY CARDS -->

    <div class="row g-3 mb-4">

        <div class="col-md-4">

            <div class="summary-card">

                <div class="summary-icon">
                    <i class="fa-solid fa-users"></i>
                </div>

                <div class="summary-number">
                    <?= number_format($totalPersons) ?>
                </div>

                <div class="summary-label">
                    Total Persons
                </div>

            </div>

        </div>

        <div class="col-md-4">

            <div class="summary-card">

                <div class="summary-icon">
                    <i class="fa-solid fa-user-check"></i>
                </div>

                <div class="summary-number">
                    <?= number_format($activePersons) ?>
                </div>

                <div class="summary-label">
                    Active Persons
                </div>

            </div>

        </div>

        <div class="col-md-4">

            <div class="summary-card">

                <div class="summary-icon">
                    <i class="fa-solid fa-user-clock"></i>
                </div>

                <div class="summary-number">
                    <?= number_format($inactivePersons) ?>
                </div>

                <div class="summary-label">
                    Inactive Persons
                </div>

            </div>

        </div>

    </div>

    <!-- PERSON LIST -->

    <div class="content-card">

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">

            <div>

                <h5 class="fw-bold mb-1">
                    Person Records
                </h5>

                <small class="text-muted">
                    Search and manage registered persons.
                </small>

            </div>

            <span class="text-muted small">
                <?= number_format($totalFiltered) ?> records found
            </span>

        </div>

        <!-- SEARCH FORM -->

        <form method="GET" action="index.php" class="row g-2 mb-4">

            <div class="col-md-6">

                <input
                    type="text"
                    name="search"
                    class="form-control"
                    placeholder="Search name, nationality, organization or designation..."
                    value="<?= e($search) ?>"
                >

            </div>

            <div class="col-md-3">

                <select name="status" class="form-select">

                    <option value="">All Persons</option>

                    <option value="Active" <?= $status === 'Active' ? 'selected' : '' ?>>
                        Active Persons
                    </option>

                    <option value="Inactive" <?= $status === 'Inactive' ? 'selected' : '' ?>>
                        Inactive Persons
                    </option>

                </select>

            </div>

            <div class="col-md-3 d-flex gap-2">

                <button type="submit" class="btn btn-primary flex-grow-1">

                    <i class="fa-solid fa-search me-1"></i>
                    Search

                </button>

                <a href="index.php" class="btn btn-outline-secondary">

                    <i class="fa-solid fa-rotate-left"></i>

                </a>

            </div>

        </form>

        <!-- PERSON TABLE -->

        <div class="table-responsive">

            <table class="table table-hover align-middle">

                <thead>

                    <tr>

                        <th>#</th>
                        <th>Person</th>
                        <th>Designation</th>
                        <th>Organization</th>
                        <th>Nationality</th>
                        <th>Appointments</th>
                        <th>Status</th>
                        <th>Actions</th>

                    </tr>

                </thead>

                <tbody>

                <?php if (!empty($persons)): ?>

                    <?php $number = $offset + 1; ?>

                    <?php foreach ($persons as $person): ?>

                        <tr>

                            <td>
                                <?= $number++ ?>
                            </td>

                            <!-- PERSON -->

                            <td>

                                <div class="person-name">
                                    <?= e($person['full_name']) ?>
                                </div>

                                <?php if (!empty($person['email']) || !empty($person['contact_number'])): ?>

                                    <small class="text-muted">
                                        <?= e($person['email'] ?: $person['contact_number']) ?>
                                    </small>

                                <?php endif; ?>

                            </td>

                            <!-- DESIGNATION -->

                            <td>
                                <?= e($person['current_designations'] ?: '-') ?>
                            </td>

                            <!-- ORGANIZATION -->

                            <td>
                                <?= e($person['current_organizations'] ?: '-') ?>
                            </td>

                            <!-- NATIONALITY -->

                            <td>
                                <?= e($person['nationality'] ?: '-') ?>
                            </td>

                            <!-- APPOINTMENT STATUS -->

                            <td>

                                <?php
                                $hasCurrent = (int)$person['current_appointments'] > 0;
                                $hasFormer = (int)$person['former_appointments'] > 0;
                                ?>

                                <?php if ($hasCurrent): ?>

                                    <span class="badge-Current">
                                        <i class="fa-solid fa-user-check me-1"></i>
                                        Current
                                    </span>

                                <?php endif; ?>

                                <?php if ($hasFormer): ?>

                                    <span class="badge-former">
                                        <i class="fa-solid fa-clock-rotate-left me-1"></i>
                                        Former
                                    </span>

                                <?php endif; ?>

                                <?php if (!$hasCurrent && !$hasFormer): ?>

                                    <span class="no-appointment">
                                        No Appointment
                                    </span>

                                <?php endif; ?>

                            </td>

                            <!-- PERSON STATUS -->

                            <td>

                                <?php if ($person['status'] === 'Active'): ?>

                                    <span class="badge-active">
                                        <i class="fa-solid fa-circle-check me-1"></i>
                                        Active
                                    </span>

                                <?php else: ?>

                                    <span class="badge-inactive">
                                        <i class="fa-solid fa-circle-minus me-1"></i>
                                        Inactive
                                    </span>

                                <?php endif; ?>

                            </td>

                            <!-- ACTIONS -->

                            <td>

                                <a
                                    href="view.php?id=<?= (int)$person['id'] ?>"
                                    class="btn btn-sm btn-outline-primary"
                                    title="View Person"
                                >
                                    <i class="fa-solid fa-eye"></i>
                                </a>

                                <a
                                    href="edit.php?id=<?= (int)$person['id'] ?>"
                                    class="btn btn-sm btn-outline-secondary"
                                    title="Edit Person"
                                >
                                    <i class="fa-solid fa-pen-to-square"></i>
                                </a>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>

                        <td colspan="8">

                            <div class="empty-state">

                                <i class="fa-solid fa-user-slash d-block"></i>

                                <h6 class="fw-bold">
                                    No Persons Found
                                </h6>

                                <p class="mb-0">
                                    No person records match your search.
                                </p>

                            </div>

                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <!-- PAGINATION -->

        <?php if ($totalPages > 1): ?>

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mt-3">

                <small class="text-muted">

                    Showing
                    <?= $totalFiltered > 0 ? $offset + 1 : 0 ?>

                    to

                    <?= min($offset + $limit, $totalFiltered) ?>

                    of

                    <?= number_format($totalFiltered) ?>

                    records

                </small>

                <nav>

                    <ul class="pagination mb-0">

                        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">

                            <a
                                class="page-link"
                                href="<?= e(pageUrl(max(1, $page - 1), $queryString)) ?>"
                            >
                                Previous
                            </a>

                        </li>

                        <?php
                        $startPage = max(1, $page - 2);
                        $endPage = min($totalPages, $page + 2);

                        for ($i = $startPage; $i <= $endPage; $i++):
                        ?>

                            <li class="page-item <?= $page === $i ? 'active' : '' ?>">

                                <a
                                    class="page-link"
                                    href="<?= e(pageUrl($i, $queryString)) ?>"
                                >
                                    <?= $i ?>
                                </a>

                            </li>

                        <?php endfor; ?>

                        <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">

                            <a
                                class="page-link"
                                href="<?= e(pageUrl(min($totalPages, $page + 1), $queryString)) ?>"
                            >
                                Next
                            </a>

                        </li>

                    </ul>

                </nav>

            </div>

        <?php endif; ?>

    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
