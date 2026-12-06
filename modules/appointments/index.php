
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

/* =====================================================
   HELPER FUNCTIONS
===================================================== */

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function displayDate($date) {
    if (empty($date)) {
        return 'Present';
    }

    $timestamp = strtotime($date);

    return $timestamp ? date('d M Y', $timestamp) : $date;
}

/* Dynamic parameter binding */
function bindParams($stmt, $types, &$params) {

    if (empty($params)) {
        return true;
    }

    $bindParams = [];
    $bindParams[] = $types;

    foreach ($params as $key => &$value) {
        $bindParams[] = &$value;
    }

    return call_user_func_array(
        [$stmt, 'bind_param'],
        $bindParams
    );
}

/* Prepare query with error handling */
function prepareQuery($conn, $sql) {

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        die(
            "SQL Prepare Error: " .
            e($conn->error)
        );
    }

    return $stmt;
}

/* =====================================================
   SEARCH AND FILTERS
===================================================== */

$search = trim($_GET['search'] ?? '');
$status = $_GET['status'] ?? '';

if (!in_array($status, ['', 'Current', 'Former'], true)) {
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
        COUNT(*) AS total_appointments,

        SUM(
            CASE
                WHEN end_date IS NULL THEN 1
                ELSE 0
            END
        ) AS current_appointments,

        SUM(
            CASE
                WHEN end_date IS NOT NULL THEN 1
                ELSE 0
            END
        ) AS former_appointments

    FROM person_appointments
";

$summaryQuery = $conn->query($summarySQL);

if (!$summaryQuery) {
    die("Summary SQL Error: " . e($conn->error));
}

$summary = $summaryQuery->fetch_assoc();

$totalAppointments = (int)($summary['total_appointments'] ?? 0);
$currentAppointments = (int)($summary['current_appointments'] ?? 0);
$formerAppointments = (int)($summary['former_appointments'] ?? 0);

/* =====================================================
   BUILD SEARCH CONDITIONS
===================================================== */

$where = [];
$params = [];
$types = '';

if ($search !== '') {

    $where[] = "(
        p.full_name LIKE ?
        OR o.organization_name LIKE ?
        OR o.country LIKE ?
        OR d.designation_name LIKE ?
    )";

    $searchValue = '%' . $search . '%';

    $params[] = $searchValue;
    $params[] = $searchValue;
    $params[] = $searchValue;
    $params[] = $searchValue;

    $types .= "ssss";
}

/* Status filter */

if ($status === 'Current') {

    $where[] = "pa.end_date IS NULL";

} elseif ($status === 'Former') {

    $where[] = "pa.end_date IS NOT NULL";

}

/* Final WHERE */

$whereSQL = '';

if (!empty($where)) {
    $whereSQL = "WHERE " . implode(" AND ", $where);
}

/* =====================================================
   COUNT FILTERED RECORDS
===================================================== */

$countSQL = "
    SELECT COUNT(*) AS total

    FROM person_appointments pa

    INNER JOIN persons p
        ON pa.person_id = p.id

    INNER JOIN organizations o
        ON pa.organization_id = o.id

    INNER JOIN designations d
        ON pa.designation_id = d.id

    $whereSQL
";

$countStmt = prepareQuery($conn, $countSQL);

if (!empty($params)) {

    if (!bindParams($countStmt, $types, $params)) {
        die("Count query parameter binding failed.");
    }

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
   FETCH APPOINTMENT RECORDS
===================================================== */

$sql = "
    SELECT
        pa.id,
        pa.person_id,
        pa.organization_id,
        pa.designation_id,
        pa.start_date,
        pa.end_date,
        pa.appointment_notes,
        pa.notes,
        pa.created_at,

        p.full_name,
        p.nationality,

        o.organization_name,
        o.country,

        d.designation_name

    FROM person_appointments pa

    INNER JOIN persons p
        ON pa.person_id = p.id

    INNER JOIN organizations o
        ON pa.organization_id = o.id

    INNER JOIN designations d
        ON pa.designation_id = d.id

    $whereSQL

    ORDER BY
        CASE
            WHEN pa.end_date IS NULL THEN 0
            ELSE 1
        END ASC,

        pa.start_date DESC,
        pa.id DESC

    LIMIT ? OFFSET ?
";

$stmt = prepareQuery($conn, $sql);

/* Add pagination parameters */

$queryParams = $params;
$queryParams[] = $limit;
$queryParams[] = $offset;

$queryTypes = $types . "ii";

/* Bind all parameters */

if (!bindParams($stmt, $queryTypes, $queryParams)) {
    die("Appointment query parameter binding failed.");
}

/* Execute */

if (!$stmt->execute()) {
    die(
        "Appointment Execute Error: " .
        e($stmt->error)
    );
}

/* IMPORTANT: FETCH RESULTS */

$result = $stmt->get_result();

$appointments = $result->fetch_all(MYSQLI_ASSOC);

$stmt->close();

/* =====================================================
   PAGINATION URL
===================================================== */

$queryString = [
    'search' => $search,
    'status' => $status
];

function pageUrl($page, $queryString) {

    $queryString['page'] = $page;

    return '?' . http_build_query($queryString);
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Appointment Management | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>

        body {
            background: #f4f7fe;
            color: #2b3674;
            font-family: Arial, sans-serif;
        }

        .page-container {
            max-width: 1400px;
            margin: 35px auto;
            padding: 0 20px;
        }

        .page-header h3 {
            font-weight: 700;
            color: #2b3674;
        }

        .summary-card {
            background: #ffffff;
            border-radius: 14px;
            padding: 22px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.04);
            height: 100%;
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
            color: #2b3674;
            margin-top: 12px;
        }

        .summary-label {
            color: #707eae;
            font-size: 13px;
        }

        .content-card {
            background: #ffffff;
            border-radius: 15px;
            padding: 25px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.04);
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

        .organization-name {
            font-weight: 600;
        }

        .badge-current {
            background: #dcfce7;
            color: #15803d;
            padding: 7px 11px;
            border-radius: 20px;
        }

        .badge-former {
            background: #e5e7eb;
            color: #4b5563;
            padding: 7px 11px;
            border-radius: 20px;
        }

        .pagination .page-link {
            color: #4318ff;
            border-radius: 7px;
            margin: 0 3px;
        }

        .pagination .active .page-link {
            background: #4318ff;
            border-color: #4318ff;
            color: #ffffff;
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
                <i class="fa-solid fa-calendar-check me-2"></i>
                Appointment Management
            </h3>

            <p class="text-muted mb-0">
                Manage organization representatives and appointment history.
            </p>

        </div>

        <a href="create.php" class="btn btn-primary px-4 py-2">

            <i class="fa-solid fa-plus me-2"></i>
            Register Appointment

        </a>

    </div>

    <!-- SUCCESS ALERT -->

    <?php if (isset($_GET['created'])): ?>

        <div class="alert alert-success alert-dismissible fade show" role="alert">

            <i class="fa-solid fa-circle-check me-2"></i>
            Appointment registered successfully.

            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>

        </div>

    <?php endif; ?>

    <!-- SUMMARY CARDS -->

    <div class="row g-3 mb-4">

        <div class="col-md-4">

            <div class="summary-card">

                <div class="summary-icon">
                    <i class="fa-solid fa-calendar-days"></i>
                </div>

                <div class="summary-number">
                    <?= number_format($totalAppointments) ?>
                </div>

                <div class="summary-label">
                    Total Appointments
                </div>

            </div>

        </div>

        <div class="col-md-4">

            <div class="summary-card">

                <div class="summary-icon">
                    <i class="fa-solid fa-user-check"></i>
                </div>

                <div class="summary-number">
                    <?= number_format($currentAppointments) ?>
                </div>

                <div class="summary-label">
                    Current Appointments
                </div>

            </div>

        </div>

        <div class="col-md-4">

            <div class="summary-card">

                <div class="summary-icon">
                    <i class="fa-solid fa-clock-rotate-left"></i>
                </div>

                <div class="summary-number">
                    <?= number_format($formerAppointments) ?>
                </div>

                <div class="summary-label">
                    Former Appointments
                </div>

            </div>

        </div>

    </div>

    <!-- APPOINTMENT LIST -->

    <div class="content-card">

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">

            <div>

                <h5 class="fw-bold mb-1">
                    Appointment Records
                </h5>

                <small class="text-muted">
                    View and search appointment history.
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
                    placeholder="Search person, organization, country or designation..."
                    value="<?= e($search) ?>"
                >

            </div>

            <div class="col-md-3">

                <select name="status" class="form-select">

                    <option value="">All Appointments</option>

                    <option value="Current" <?= $status === 'Current' ? 'selected' : '' ?>>
                        Current Appointments
                    </option>

                    <option value="Former" <?= $status === 'Former' ? 'selected' : '' ?>>
                        Former Appointments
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

        <!-- APPOINTMENT TABLE -->

        <div class="table-responsive">

            <table class="table table-hover align-middle">

                <thead>

                    <tr>

                        <th>#</th>
                        <th>Person</th>
                        <th>Organization</th>
                        <th>Designation</th>
                        <th>Start Date</th>
                        <th>End Date</th>
                        <th>Status</th>
                        <th>Actions</th>

                    </tr>

                </thead>

                <tbody>

                <?php if (!empty($appointments)): ?>

                    <?php $number = $offset + 1; ?>

                    <?php foreach ($appointments as $appointment): ?>

                        <tr>

                            <td>
                                <?= $number++ ?>
                            </td>

                            <td>

                                <div class="person-name">
                                    <?= e($appointment['full_name']) ?>
                                </div>

                                <small class="text-muted">
                                    <?= e($appointment['nationality'] ?? '-') ?>
                                </small>

                            </td>

                            <td>

                                <div class="organization-name">
                                    <?= e($appointment['organization_name']) ?>
                                </div>

                                <small class="text-muted">
                                    <?= e($appointment['country']) ?>
                                </small>

                            </td>

                            <td>
                                <?= e($appointment['designation_name']) ?>
                            </td>

                            <td>
                                <?= e(displayDate($appointment['start_date'])) ?>
                            </td>

                            <td>
                                <?= e(displayDate($appointment['end_date'])) ?>
                            </td>

                            <td>

                                <?php if ($appointment['end_date'] === null): ?>

                                    <span class="badge-current">
                                        <i class="fa-solid fa-circle-check me-1"></i>
                                        Current
                                    </span>

                                <?php else: ?>

                                    <span class="badge-former">
                                        <i class="fa-solid fa-clock-rotate-left me-1"></i>
                                        Former
                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>

                                <a
                                    href="view.php?id=<?= (int)$appointment['id'] ?>"
                                    class="btn btn-sm btn-outline-primary"
                                    title="View Appointment"
                                >
                                    <i class="fa-solid fa-eye"></i>
                                </a>

                                <a
                                    href="edit.php?id=<?= (int)$appointment['id'] ?>"
                                    class="btn btn-sm btn-outline-secondary"
                                    title="Edit Appointment"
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

                                <i class="fa-solid fa-calendar-xmark d-block"></i>

                                <h6 class="fw-bold">
                                    No Appointments Found
                                </h6>

                                <p class="mb-0">
                                    No appointment records match your search.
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
