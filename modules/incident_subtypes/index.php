<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$success = "";
$error = "";

/* =====================================================
   STATUS TOGGLE
===================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_status'])) {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        $error = "Invalid security token.";
    } else {

        $subtype_id = (int)($_POST['subtype_id'] ?? 0);

        if ($subtype_id > 0) {

            $stmt = $conn->prepare("
                UPDATE incident_subtypes
                SET status = IF(status = 'Active', 'Inactive', 'Active')
                WHERE id = ?
            ");

            $stmt->bind_param("i", $subtype_id);

            if ($stmt->execute() && $stmt->affected_rows > 0) {
                header("Location: index.php?updated=1");
                exit();
            } else {
                $error = "Unable to update Sub Type status.";
            }

            $stmt->close();
        }
    }
}

if (isset($_GET['updated'])) {
    $success = "Sub Type status updated successfully.";
}

/* =====================================================
   SEARCH
===================================================== */
$search = trim($_GET['search'] ?? '');

$where = "";
$params = [];
$types = "";

if ($search !== '') {
    $where = "
        WHERE s.subtype_name LIKE ?
        OR s.description LIKE ?
        OR t.type_name LIKE ?
        OR g.group_name LIKE ?
    ";

    $search_value = "%" . $search . "%";

    $params = [
        $search_value,
        $search_value,
        $search_value,
        $search_value
    ];

    $types = "ssss";
}

/* =====================================================
   PAGINATION
===================================================== */
$limit = 10;
$page = max(1, (int)($_GET['page'] ?? 1));

$count_sql = "
    SELECT COUNT(*) AS total
    FROM incident_subtypes s
    INNER JOIN incident_types t ON s.type_id = t.id
    INNER JOIN incident_groups g ON t.group_id = g.id
    $where
";

$count_stmt = $conn->prepare($count_sql);

if ($types !== "") {
    $count_stmt->bind_param($types, ...$params);
}

$count_stmt->execute();
$total_records = (int)$count_stmt->get_result()->fetch_assoc()['total'];
$count_stmt->close();

$total_pages = max(1, (int)ceil($total_records / $limit));

if ($page > $total_pages) {
    $page = $total_pages;
}

$offset = ($page - 1) * $limit;

/* =====================================================
   LOAD SUB TYPES
===================================================== */
$sql = "
    SELECT
        s.id,
        s.subtype_name,
        s.description,
        s.status,
        s.created_at,
        t.type_name,
        g.group_name
    FROM incident_subtypes s
    INNER JOIN incident_types t ON s.type_id = t.id
    INNER JOIN incident_groups g ON t.group_id = g.id
    $where
    ORDER BY g.group_name ASC, t.type_name ASC, s.subtype_name ASC
    LIMIT ? OFFSET ?
";

$stmt = $conn->prepare($sql);

if ($types !== "") {
    $bind_types = $types . "ii";
    $bind_params = array_merge($params, [$limit, $offset]);
    $stmt->bind_param($bind_types, ...$bind_params);
} else {
    $stmt->bind_param("ii", $limit, $offset);
}

$stmt->execute();
$result = $stmt->get_result();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Incident Sub Types | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">

    <style>
        body {
            background: #f4f6fa;
            font-family: Arial, sans-serif;
        }

        .page-title {
            color: #263b5c;
            font-weight: 700;
        }

        .main-card {
            background: #fff;
            padding: 25px;
            border-radius: 12px;
            box-shadow: 0 2px 12px rgba(0,0,0,0.05);
        }

        .table thead th {
            background: #263b5c;
            color: #fff;
            white-space: nowrap;
        }

        .table td {
            vertical-align: middle;
        }

        .action-buttons {
            display: flex;
            gap: 6px;
            align-items: center;
        }

        .badge-active {
            background: #198754;
        }

        .badge-inactive {
            background: #dc3545;
        }

        .pagination .page-link {
            color: #263b5c;
        }

        .pagination .active .page-link {
            background: #263b5c;
            border-color: #263b5c;
            color: #fff;
        }
    </style>
</head>

<body>

<div class="container-fluid px-4 py-4">

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">

        <div>
            <h3 class="page-title mb-1">
                <i class="fa-solid fa-list-check me-2"></i>
                Incident Sub Types
            </h3>

            <p class="text-muted mb-0">
                Manage incident sub classifications
            </p>
        </div>

        <a href="create.php" class="btn btn-primary">
            <i class="fa-solid fa-plus me-1"></i>
            Add New Sub Type
        </a>

    </div>

    <?php if ($success): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <?= e($success) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <div class="main-card">

        <form method="GET" class="row g-2 mb-4">

            <div class="col-md-5">
                <input
                    type="text"
                    name="search"
                    class="form-control"
                    placeholder="Search Sub Type, Type or Group..."
                    value="<?= e($search) ?>"
                >
            </div>

            <div class="col-md-2">
                <button type="submit" class="btn btn-primary w-100">
                    <i class="fa-solid fa-search me-1"></i>
                    Search
                </button>
            </div>

            <div class="col-md-2">
                <a href="index.php" class="btn btn-outline-secondary w-100">
                    <i class="fa-solid fa-rotate-left me-1"></i>
                    Reset
                </a>
            </div>

        </form>

        <div class="table-responsive">

            <table class="table table-bordered table-hover align-middle">

                <thead>
                    <tr>
                        <th width="60">#</th>
                        <th>Group</th>
                        <th>Type</th>
                        <th>Sub Type</th>
                        <th>Description</th>
                        <th width="110">Status</th>
                        <th width="150">Created At</th>
                        <th width="150">Actions</th>
                    </tr>
                </thead>

                <tbody>

                <?php if ($result->num_rows > 0): ?>

                    <?php $row_number = $offset + 1; ?>

                    <?php while ($row = $result->fetch_assoc()): ?>

                        <tr>
                            <td><?= $row_number++ ?></td>

                            <td>
                                <span class="fw-semibold">
                                    <?= e($row['group_name']) ?>
                                </span>
                            </td>

                            <td><?= e($row['type_name']) ?></td>

                            <td>
                                <strong><?= e($row['subtype_name']) ?></strong>
                            </td>

                            <td>
                                <?= $row['description']
                                    ? e($row['description'])
                                    : '<span class="text-muted">-</span>' ?>
                            </td>

                            <td>
                                <?php if ($row['status'] === 'Active'): ?>
                                    <span class="badge badge-active">Active</span>
                                <?php else: ?>
                                    <span class="badge badge-inactive">Inactive</span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= $row['created_at']
                                    ? date('d M Y', strtotime($row['created_at']))
                                    : '-' ?>
                            </td>

                            <td>
                                <div class="action-buttons">

                                    <a
                                        href="edit.php?id=<?= (int)$row['id'] ?>"
                                        class="btn btn-sm btn-warning"
                                        title="Edit"
                                    >
                                        <i class="fa-solid fa-pen"></i>
                                    </a>

                                    <form method="POST"
                                          onsubmit="return confirm('Are you sure you want to change this status?');">

                                        <input type="hidden" name="csrf_token"
                                               value="<?= e($_SESSION['csrf_token']) ?>">

                                        <input type="hidden" name="subtype_id"
                                               value="<?= (int)$row['id'] ?>">

                                        <button
                                            type="submit"
                                            name="toggle_status"
                                            class="btn btn-sm <?= $row['status'] === 'Active' ? 'btn-danger' : 'btn-success' ?>"
                                            title="Change Status"
                                        >
                                            <i class="fa-solid <?= $row['status'] === 'Active' ? 'fa-ban' : 'fa-check' ?>"></i>
                                        </button>

                                    </form>

                                </div>
                            </td>
                        </tr>

                    <?php endwhile; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="8" class="text-center text-muted py-4">
                            No Sub Types Found
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>
            </table>

        </div>

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">

            <small class="text-muted">
                Total Records: <?= $total_records ?>
            </small>

            <?php if ($total_pages > 1): ?>

                <nav>
                    <ul class="pagination mb-0">

                        <?php for ($i = 1; $i <= $total_pages; $i++): ?>

                            <li class="page-item <?= $i === $page ? 'active' : '' ?>">

                                <a class="page-link"
                                   href="?page=<?= $i ?>&search=<?= urlencode($search) ?>">
                                    <?= $i ?>
                                </a>

                            </li>

                        <?php endfor; ?>

                    </ul>
                </nav>

            <?php endif; ?>

        </div>

    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>

<?php
$stmt->close();
$conn->close();
?>