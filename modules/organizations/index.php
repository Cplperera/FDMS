
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

/* =====================================================
   HELPER FUNCTIONS
===================================================== */

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function prepareQuery($conn, $sql) {

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        die("SQL Prepare Error: " . e($conn->error));
    }

    return $stmt;
}

function paginationUrl($page, $search, $status) {

    return '?' . http_build_query([
        'page' => $page,
        'search' => $search,
        'status' => $status
    ]);
}

/* =====================================================
   SEARCH AND FILTERS
===================================================== */

$search = trim($_GET['search'] ?? '');
$status_filter = trim($_GET['status'] ?? '');

if (!in_array($status_filter, ['', 'Active', 'Inactive'], true)) {
    $status_filter = '';
}

/* =====================================================
   PAGINATION
===================================================== */

$limit = 10;

$page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);

if (!$page || $page < 1) {
    $page = 1;
}

/* =====================================================
   SUMMARY STATISTICS
===================================================== */

$summary_sql = "
    SELECT
        COUNT(*) AS total_organizations,

        SUM(
            CASE WHEN status = 'Active' THEN 1 ELSE 0 END
        ) AS active_organizations,

        SUM(
            CASE WHEN status = 'Inactive' THEN 1 ELSE 0 END
        ) AS inactive_organizations

    FROM organizations
";

$summary_result = $conn->query($summary_sql);

if (!$summary_result) {
    die("Summary SQL Error: " . e($conn->error));
}

$summary = $summary_result->fetch_assoc();

$total_organizations = (int)($summary['total_organizations'] ?? 0);
$active_organizations = (int)($summary['active_organizations'] ?? 0);
$inactive_organizations = (int)($summary['inactive_organizations'] ?? 0);

/* =====================================================
   SEARCH CONDITIONS

   Search organization details and appointment details.
===================================================== */

$where = [];
$params = [];
$types = '';

if ($search !== '') {

    $where[] = "(
        o.organization_name LIKE ?
        OR o.organization_type LIKE ?
        OR o.country LIKE ?

        OR EXISTS (
            SELECT 1
            FROM person_appointments pa_search

            INNER JOIN persons p_search
                ON pa_search.person_id = p_search.id

            INNER JOIN designations d_search
                ON pa_search.designation_id = d_search.id

            WHERE pa_search.organization_id = o.id

            AND (
                p_search.full_name LIKE ?
                OR d_search.designation_name LIKE ?
            )
        )
    )";

    $search_term = '%' . $search . '%';

    for ($i = 0; $i < 5; $i++) {
        $params[] = $search_term;
    }

    $types .= 'sssss';
}

if ($status_filter !== '') {

    $where[] = "o.status = ?";

    $params[] = $status_filter;

    $types .= 's';
}

$where_sql = !empty($where)
    ? "WHERE " . implode(" AND ", $where)
    : "";

/* =====================================================
   COUNT MATCHING RECORDS
===================================================== */

$count_sql = "
    SELECT COUNT(*) AS total

    FROM organizations o

    $where_sql
";

$count_stmt = prepareQuery($conn, $count_sql);

if (!empty($params)) {

    $bind_values = [$types];

    foreach ($params as $key => &$value) {
        $bind_values[] = &$value;
    }

    call_user_func_array(
        [$count_stmt, 'bind_param'],
        $bind_values
    );
}

if (!$count_stmt->execute()) {
    die("Count Execute Error: " . e($count_stmt->error));
}

$count_result = $count_stmt->get_result();

$total_records = (int)$count_result->fetch_assoc()['total'];

$count_stmt->close();

/* =====================================================
   CALCULATE PAGINATION
===================================================== */

$total_pages = max(1, (int)ceil($total_records / $limit));

if ($page > $total_pages) {
    $page = $total_pages;
}

$offset = ($page - 1) * $limit;

/* =====================================================
   FETCH ORGANIZATIONS

   Current representatives and designations are taken
   from person_appointments.

   Former appointments are counted separately.
===================================================== */

$sql = "
    SELECT

        o.*,

        u.full_name AS created_by_name,

        /* CURRENT REPRESENTATIVES */

        (
            SELECT GROUP_CONCAT(
                DISTINCT CONCAT(
                    p.full_name,
                    ' (',
                    d.designation_name,
                    ')'
                )
                ORDER BY p.full_name
                SEPARATOR ', '
            )

            FROM person_appointments pa

            INNER JOIN persons p
                ON pa.person_id = p.id

            INNER JOIN designations d
                ON pa.designation_id = d.id

            WHERE pa.organization_id = o.id
            AND pa.end_date IS NULL

        ) AS current_representatives,

        /* TOTAL APPOINTMENTS */

        (
            SELECT COUNT(*)

            FROM person_appointments pa

            WHERE pa.organization_id = o.id

        ) AS total_appointments,

        /* CURRENT APPOINTMENTS */

        (
            SELECT COUNT(*)

            FROM person_appointments pa

            WHERE pa.organization_id = o.id
            AND pa.end_date IS NULL

        ) AS current_appointments,

        /* FORMER APPOINTMENTS */

        (
            SELECT COUNT(*)

            FROM person_appointments pa

            WHERE pa.organization_id = o.id
            AND pa.end_date IS NOT NULL

        ) AS former_appointments

    FROM organizations o

    LEFT JOIN users u
        ON u.id = o.created_by

    $where_sql

    ORDER BY
        o.created_at DESC,
        o.id DESC

    LIMIT ? OFFSET ?
";

$stmt = prepareQuery($conn, $sql);

$query_params = $params;

$query_params[] = $limit;
$query_params[] = $offset;

$query_types = $types . 'ii';

$bind_values = [$query_types];

foreach ($query_params as $key => &$value) {
    $bind_values[] = &$value;
}

call_user_func_array(
    [$stmt, 'bind_param'],
    $bind_values
);

if (!$stmt->execute()) {
    die("Organization Query Error: " . e($stmt->error));
}

$result = $stmt->get_result();

$organizations = [];

while ($row = $result->fetch_assoc()) {
    $organizations[] = $row;
}

$stmt->close();



?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Organizations | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>

        body {
            background: #f4f7fe;
            font-family: Arial, sans-serif;
            color: #2b3674;
        }

        .page-wrapper {
            max-width: 1500px;
            margin: 35px auto;
            padding: 0 20px;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 25px;
        }

        .page-header h3 {
            font-weight: 700;
            margin-bottom: 5px;
        }

        .page-header p {
            color: #707eae;
            margin: 0;
        }

        .btn-primary {
            background: #4318ff;
            border-color: #4318ff;
            border-radius: 9px;
            padding: 10px 18px;
            font-weight: 600;
        }

        .btn-primary:hover {
            background: #3210cc;
            border-color: #3210cc;
        }

        .summary-card {
            background: #fff;
            border-radius: 14px;
            padding: 22px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.04);
            height: 100%;
        }

        .summary-card .icon-box {
            width: 45px;
            height: 45px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 19px;
            margin-bottom: 15px;
        }

        .summary-card h3 {
            font-weight: 700;
            margin: 0;
            font-size: 27px;
        }

        .summary-card p {
            color: #707eae;
            margin: 5px 0 0;
            font-size: 13px;
        }

        .content-card {
            background: #fff;
            border-radius: 15px;
            padding: 25px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.04);
            margin-top: 25px;
        }

        .content-title {
            font-size: 17px;
            font-weight: 700;
            margin-bottom: 20px;
        }

        .form-control,
        .form-select {
            border: 1px solid #dce2ef;
            border-radius: 9px;
            padding: 10px 12px;
            font-size: 14px;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #4318ff;
            box-shadow: 0 0 0 0.15rem rgba(67,24,255,0.10);
        }

        .table {
            vertical-align: middle;
            font-size: 13px;
        }

        .table thead th {
            background: #f8f9fc;
            color: #707eae;
            font-weight: 700;
            padding: 14px 12px;
            white-space: nowrap;
            border-bottom: 1px solid #e9edf7;
        }

        .table tbody td {
            padding: 15px 12px;
            border-bottom: 1px solid #edf0f7;
        }

        .organization-name {
            font-weight: 700;
            color: #2b3674;
        }

        .organization-country {
            color: #707eae;
            font-size: 12px;
            margin-top: 4px;
        }

        .representative-name {
            font-weight: 600;
            color: #2b3674;
            line-height: 1.6;
            min-width: 180px;
            max-width: 280px;
            white-space: normal;
        }

        .appointment-info {
            white-space: nowrap;
        }

        .appointment-count {
            display: inline-block;
            min-width: 27px;
            padding: 4px 7px;
            background: #f0edff;
            color: #4318ff;
            border-radius: 7px;
            font-weight: 700;
            text-align: center;
        }

        .status-badge {
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
        }

        .status-active {
            background: #dcfce7;
            color: #15803d;
        }

        .status-inactive {
            background: #e5e7eb;
            color: #4b5563;
        }

        .action-btn {
            width: 32px;
            height: 32px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 7px;
            text-decoration: none;
            margin-right: 4px;
        }

        .view-btn {
            background: #e8f0ff;
            color: #2563eb;
        }

        .edit-btn {
            background: #fff4dc;
            color: #d97706;
        }

        .action-btn:hover {
            opacity: 0.75;
        }

        .pagination .page-link {
            color: #4318ff;
            border-radius: 7px;
            margin: 0 3px;
            border: 1px solid #e5e7eb;
        }

        .pagination .active .page-link {
            background: #4318ff;
            border-color: #4318ff;
            color: #fff;
        }

        .empty-state {
            padding: 45px 15px;
            text-align: center;
            color: #707eae;
        }

        .empty-state i {
            font-size: 45px;
            margin-bottom: 15px;
            color: #c5cce0;
        }

        @media (max-width: 576px) {

            .content-card {
                padding: 15px;
            }

            .page-wrapper {
                padding: 0 12px;
            }

        }

    </style>

</head>

<body>

<div class="page-wrapper">

    <!-- PAGE HEADER -->

    <div class="page-header">

        <div>

            <h3>
                <i class="fa-solid fa-building me-2"></i>
                Organizations
            </h3>

            <p>Manage organizations and their representatives.</p>

        </div>

        <a href="create.php" class="btn btn-primary">

            <i class="fa-solid fa-plus me-2"></i>
            Add Organization

        </a>

    </div>

    <!-- SUCCESS ALERTS -->

    <?php if (isset($_GET['created']) && $_GET['created'] === '1'): ?>

        <div class="alert alert-success alert-dismissible fade show" role="alert">

            <i class="fa-solid fa-circle-check me-2"></i>

            <strong>Success!</strong>
            Organization registered successfully.

            <button type="button"
                    class="btn-close"
                    data-bs-dismiss="alert">
            </button>

        </div>

    <?php endif; ?>

    <?php if (isset($_GET['updated']) && $_GET['updated'] === '1'): ?>

        <div class="alert alert-success alert-dismissible fade show" role="alert">

            <i class="fa-solid fa-circle-check me-2"></i>

            <strong>Success!</strong>
            Organization updated successfully.

            <button type="button"
                    class="btn-close"
                    data-bs-dismiss="alert">
            </button>

        </div>

    <?php endif; ?>

    <!-- SUMMARY CARDS -->

    <div class="row g-3">

        <div class="col-md-4">

            <div class="summary-card">

                <div class="icon-box"
                     style="background:#e8f0ff;color:#2563eb;">

                    <i class="fa-solid fa-building"></i>

                </div>

                <h3><?= number_format($total_organizations) ?></h3>

                <p>Total Organizations</p>

            </div>

        </div>

        <div class="col-md-4">

            <div class="summary-card">

                <div class="icon-box"
                     style="background:#dcfce7;color:#15803d;">

                    <i class="fa-solid fa-circle-check"></i>

                </div>

                <h3><?= number_format($active_organizations) ?></h3>

                <p>Active Organizations</p>

            </div>

        </div>

        <div class="col-md-4">

            <div class="summary-card">

                <div class="icon-box"
                     style="background:#f1f2f6;color:#64748b;">

                    <i class="fa-solid fa-circle-minus"></i>

                </div>

                <h3><?= number_format($inactive_organizations) ?></h3>

                <p>Inactive Organizations</p>

            </div>

        </div>

    </div>

    <!-- ORGANIZATION LIST -->

    <div class="content-card">

        <div class="content-title">

            <i class="fa-solid fa-list me-2"></i>
            Organization Directory

        </div>

        <!-- SEARCH AND FILTER -->

        <form method="GET" action="index.php" class="row g-2 mb-4">

            <div class="col-md-6">

                <input
                    type="text"
                    name="search"
                    class="form-control"
                    placeholder="Search organization, person, designation or country..."
                    value="<?= e($search) ?>"
                >

            </div>

            <div class="col-md-3">

                <select name="status" class="form-select">

                    <option value="">All Statuses</option>

                    <option value="Active"
                        <?= $status_filter === 'Active' ? 'selected' : '' ?>>

                        Active

                    </option>

                    <option value="Inactive"
                        <?= $status_filter === 'Inactive' ? 'selected' : '' ?>>

                        Inactive

                    </option>

                </select>

            </div>

            <div class="col-md-3 d-flex gap-2">

                <button type="submit" class="btn btn-primary flex-grow-1">

                    <i class="fa-solid fa-magnifying-glass me-1"></i>
                    Search

                </button>

                <a href="index.php" class="btn btn-light border">

                    <i class="fa-solid fa-rotate-left"></i>

                </a>

            </div>

        </form>

        <!-- RECORD COUNT -->

        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">

            <span class="text-secondary small">

                Showing <?= count($organizations) ?> of
                <?= number_format($total_records) ?> matching organizations

            </span>

        </div>

        <!-- ORGANIZATION TABLE -->

        <div class="table-responsive">

            <table class="table">

                <thead>

                    <tr>

                        <th>#</th>

                        <th>Organization</th>

                        <th>Type</th>

                        <th>Current Representatives</th>

                        <th>Appointments</th>

                        <th>Contact</th>

                        <th>Status</th>

                        <th>Registered By</th>

                        <th>Actions</th>

                    </tr>

                </thead>

                <tbody>

                    <?php if (!empty($organizations)): ?>

                        <?php foreach ($organizations as $index => $org): ?>

                            <tr>

                                <td>
                                    <?= $offset + $index + 1 ?>
                                </td>

                                <td>

                                    <div class="organization-name">

                                        <?= e($org['organization_name']) ?>

                                    </div>

                                    <div class="organization-country">

                                        <i class="fa-solid fa-globe me-1"></i>

                                        <?= e($org['country']) ?>

                                    </div>

                                </td>

                                <td>
                                    <?= e($org['organization_type'] ?: '-') ?>
                                </td>

                                <!-- CURRENT REPRESENTATIVES -->

                                <td>

                                    <?php if (!empty($org['current_representatives'])): ?>

                                        <div class="representative-name">

                                            <i class="fa-solid fa-user-tie me-1 text-secondary"></i>

                                            <?= e($org['current_representatives']) ?>

                                        </div>

                                    <?php else: ?>

                                        <span class="text-secondary">
                                            No Current Representatives
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <!-- APPOINTMENT COUNTS -->

                                <td>

                                    <div class="appointment-info">

                                        <span class="appointment-count"
                                              title="Total Appointments">

                                            <?= (int)$org['total_appointments'] ?>

                                        </span>

                                        <div class="small text-secondary mt-2">

                                            <?= (int)$org['current_appointments'] ?> Current

                                        </div>

                                        <div class="small text-secondary">

                                            <?= (int)$org['former_appointments'] ?> Former

                                        </div>

                                    </div>

                                </td>

                                <!-- CONTACT -->

                                <td>

                                    <?php if (!empty($org['contact_number'])): ?>

                                        <div>

                                            <i class="fa-solid fa-phone me-1 text-secondary"></i>

                                            <?= e($org['contact_number']) ?>

                                        </div>

                                    <?php endif; ?>

                                    <?php if (!empty($org['email'])): ?>

                                        <div class="text-secondary mt-1">

                                            <i class="fa-solid fa-envelope me-1"></i>

                                            <?= e($org['email']) ?>

                                        </div>

                                    <?php endif; ?>

                                    <?php if (
                                        empty($org['contact_number']) &&
                                        empty($org['email'])
                                    ): ?>

                                        <span class="text-secondary">-</span>

                                    <?php endif; ?>

                                </td>

                                <!-- STATUS -->

                                <td>

                                    <?php if ($org['status'] === 'Active'): ?>

                                        <span class="status-badge status-active">
                                            Active
                                        </span>

                                    <?php else: ?>

                                        <span class="status-badge status-inactive">
                                            Inactive
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <!-- REGISTERED BY -->

                                <td>

                                    <?= e($org['created_by_name'] ?? 'Unknown') ?>

                                    <div class="text-secondary small mt-1">

                                        <?= !empty($org['created_at'])
                                            ? e(date('d M Y', strtotime($org['created_at'])))
                                            : '-' ?>

                                    </div>

                                </td>

                                <!-- ACTIONS -->

                                <td>

                                    <a href="view.php?id=<?= (int)$org['id'] ?>"
                                       class="action-btn view-btn"
                                       title="View Organization">

                                        <i class="fa-solid fa-eye"></i>

                                    </a>

                                    <a href="edit.php?id=<?= (int)$org['id'] ?>"
                                       class="action-btn edit-btn"
                                       title="Edit Organization">

                                        <i class="fa-solid fa-pen"></i>

                                    </a>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>

                            <td colspan="9">

                                <div class="empty-state">

                                    <i class="fa-solid fa-building-circle-exclamation d-block"></i>

                                    <h5>No Organizations Found</h5>

                                    <p class="mb-3">
                                        No organizations match your search criteria.
                                    </p>

                                    <a href="create.php" class="btn btn-primary btn-sm">

                                        <i class="fa-solid fa-plus me-1"></i>
                                        Register Organization

                                    </a>

                                </div>

                            </td>

                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

        <!-- PAGINATION -->

        <?php if ($total_pages > 1): ?>

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mt-3">

                <small class="text-secondary">

                    Page <?= $page ?> of <?= $total_pages ?>

                </small>

                <nav aria-label="Organization pagination">

                    <ul class="pagination mb-0">

                        <!-- PREVIOUS -->

                        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">

                            <a class="page-link"
                               href="<?= e(paginationUrl(max(1, $page - 1), $search, $status_filter)) ?>">

                                <i class="fa-solid fa-chevron-left"></i>

                            </a>

                        </li>

                        <?php

                        $start_page = max(1, $page - 2);
                        $end_page = min($total_pages, $page + 2);

                        ?>

                        <?php for ($i = $start_page; $i <= $end_page; $i++): ?>

                            <li class="page-item <?= $i === $page ? 'active' : '' ?>">

                                <a class="page-link"
                                   href="<?= e(paginationUrl($i, $search, $status_filter)) ?>">

                                    <?= $i ?>

                                </a>

                            </li>

                        <?php endfor; ?>

                        <!-- NEXT -->

                        <li class="page-item <?= $page >= $total_pages ? 'disabled' : '' ?>">

                            <a class="page-link"
                               href="<?= e(paginationUrl(min($total_pages, $page + 1), $search, $status_filter)) ?>">

                                <i class="fa-solid fa-chevron-right"></i>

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
