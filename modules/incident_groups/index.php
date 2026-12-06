<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$search = trim($_GET['search'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));

$limit = 10;
$offset = ($page - 1) * $limit;

/* =====================================================
   UPDATE GROUP STATUS
===================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_status_id'])) {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        die("Invalid request.");
    }

    $group_id = (int)$_POST['toggle_status_id'];

    $stmt = $conn->prepare("
        UPDATE incident_groups
        SET status = CASE
            WHEN status = 'Active' THEN 'Inactive'
            ELSE 'Active'
        END
        WHERE id = ?
    ");

    $stmt->bind_param("i", $group_id);
    $stmt->execute();
    $stmt->close();

    header("Location: index.php?status_updated=1");
    exit();
}

/* =====================================================
   COUNT RECORDS
===================================================== */

$count_stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM incident_groups
    WHERE group_name LIKE ?
       OR description LIKE ?
");

$keyword = "%" . $search . "%";

$count_stmt->bind_param("ss", $keyword, $keyword);
$count_stmt->execute();

$total_records = (int)$count_stmt->get_result()->fetch_assoc()['total'];
$total_pages = max(1, (int)ceil($total_records / $limit));

$count_stmt->close();

$page = min($page, $total_pages);
$offset = ($page - 1) * $limit;

/* =====================================================
   FETCH GROUPS
===================================================== */

$stmt = $conn->prepare("
    SELECT id, group_name, description, status, created_at
    FROM incident_groups
    WHERE group_name LIKE ?
       OR description LIKE ?
    ORDER BY group_name ASC
    LIMIT ? OFFSET ?
");

$stmt->bind_param("ssii", $keyword, $keyword, $limit, $offset);
$stmt->execute();

$result = $stmt->get_result();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>FDMS | Incident Groups</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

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
            background: white;
            padding: 25px;
            border-radius: 12px;
            box-shadow: 0 3px 15px rgba(0,0,0,.05);
        }

        .table thead th {
            background: #263b5c;
            color: white;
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
    </style>
</head>

<body>

<div class="container-fluid px-4 py-4">

    <!-- PAGE HEADER -->

    <div class="d-flex justify-content-between align-items-center mb-4">

        <div>
            <h3 class="page-title">
                <i class="fa-solid fa-layer-group me-2"></i>
                Incident Groups
            </h3>

            <p class="text-muted mb-0">
                Manage incident classification groups.
            </p>
        </div>

        <a href="create.php" class="btn btn-primary">
            <i class="fa-solid fa-plus me-2"></i>
            Add New Group
        </a>

    </div>

    <!-- NOTIFICATIONS -->

    <?php if (isset($_GET['created'])): ?>
        <div class="alert alert-success">
            <i class="fa-solid fa-check-circle me-2"></i>
            Incident group created successfully.
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['updated'])): ?>
        <div class="alert alert-success">
            <i class="fa-solid fa-check-circle me-2"></i>
            Incident group updated successfully.
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['status_updated'])): ?>
        <div class="alert alert-success">
            <i class="fa-solid fa-check-circle me-2"></i>
            Group status updated successfully.
        </div>
    <?php endif; ?>

    <!-- MAIN CARD -->

    <div class="main-card">

        <!-- SEARCH -->

        <div class="row mb-3">

            <div class="col-md-5">

                <form method="GET" class="d-flex gap-2">

                    <input type="text"
                           name="search"
                           class="form-control"
                           placeholder="Search Group Name..."
                           value="<?= h($search) ?>">

                    <button class="btn btn-dark" type="submit">
                        <i class="fa-solid fa-search"></i>
                    </button>

                    <a href="index.php" class="btn btn-light border">
                        Reset
                    </a>

                </form>

            </div>

            <div class="col-md-7 text-md-end mt-3 mt-md-0">
                <span class="text-muted">
                    Total Records:
                    <strong><?= $total_records ?></strong>
                </span>
            </div>

        </div>

        <!-- GROUP TABLE -->

        <div class="table-responsive">

            <table class="table table-bordered table-hover">

                <thead>
                    <tr>
                        <th>#</th>
                        <th>Group Name</th>
                        <th>Description</th>
                        <th>Status</th>
                        <th>Created At</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                <?php if ($result->num_rows > 0): ?>

                    <?php $i = $offset + 1; ?>

                    <?php while ($row = $result->fetch_assoc()): ?>

                        <tr>

                            <td><?= $i++ ?></td>

                            <td>
                                <strong><?= h($row['group_name']) ?></strong>
                            </td>

                            <td><?= h($row['description'] ?: '-') ?></td>

                            <td>
                                <?php if ($row['status'] === 'Active'): ?>
                                    <span class="badge bg-success">Active</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary">Inactive</span>
                                <?php endif; ?>
                            </td>

                            <td><?= h($row['created_at']) ?></td>

                            <td>

                                <div class="action-buttons">

                                    <a href="edit.php?id=<?= (int)$row['id'] ?>"
                                       class="btn btn-sm btn-outline-primary"
                                       title="Edit Group">
                                        <i class="fa-solid fa-pen-to-square"></i>
                                    </a>

                                    <form method="POST"
                                          class="d-inline"
                                          onsubmit="return confirm('Change the status of this group?');">

                                        <input type="hidden"
                                               name="csrf_token"
                                               value="<?= h($_SESSION['csrf_token']) ?>">

                                        <input type="hidden"
                                               name="toggle_status_id"
                                               value="<?= (int)$row['id'] ?>">

                                        <?php if ($row['status'] === 'Active'): ?>

                                            <button type="submit"
                                                    class="btn btn-sm btn-outline-danger"
                                                    title="Deactivate Group">
                                                <i class="fa-solid fa-ban"></i>
                                            </button>

                                        <?php else: ?>

                                            <button type="submit"
                                                    class="btn btn-sm btn-outline-success"
                                                    title="Activate Group">
                                                <i class="fa-solid fa-check"></i>
                                            </button>

                                        <?php endif; ?>

                                    </form>

                                </div>

                            </td>

                        </tr>

                    <?php endwhile; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="6" class="text-center py-5 text-muted">
                            <i class="fa-solid fa-folder-open fa-2x mb-3"></i>
                            <br>
                            No incident groups found.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <!-- PAGINATION -->

        <?php if ($total_pages > 1): ?>

            <nav class="mt-4">

                <ul class="pagination justify-content-end">

                    <?php for ($p = 1; $p <= $total_pages; $p++): ?>

                        <li class="page-item <?= $page === $p ? 'active' : '' ?>">

                            <a class="page-link"
                               href="?search=<?= urlencode($search) ?>&page=<?= $p ?>">
                                <?= $p ?>
                            </a>

                        </li>

                    <?php endfor; ?>

                </ul>

            </nav>

        <?php endif; ?>

    </div>

</div>

</body>
</html>

<?php
$stmt->close();
?>