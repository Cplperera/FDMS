
<?php

require_once "../../includes/auth.php";
require_once "../../config/database.php";

$search = trim($_GET['search'] ?? '');

$page = max(1, (int)($_GET['page'] ?? 1));

$limit = 10;
$offset = ($page - 1) * $limit;


/* =====================================================
   AUTOMATICALLY UPDATE EVENT STATUSES
===================================================== */

// Cancelled events are not changed.
// All other event statuses are calculated using dates.

$update_status = $conn->query("
    UPDATE events
    SET status = CASE
        WHEN end_date < CURDATE() THEN 'Completed'
        WHEN start_date > CURDATE() THEN 'Planned'
        ELSE 'Ongoing'
    END
    WHERE is_deleted = 0
      AND status <> 'Cancelled'
");

if (!$update_status) {
    error_log("FDMS Event Status Update Error: " . $conn->error);
}


/* =====================================================
   ARCHIVE EVENT USING POST
===================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['archive_id'])) {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        die("Invalid request.");
    }

    $archive_id = (int)$_POST['archive_id'];

    $stmt = $conn->prepare("
        UPDATE events
        SET is_deleted = 1
        WHERE id = ? AND is_deleted = 0
    ");

    $stmt->bind_param("i", $archive_id);
    $stmt->execute();
    $stmt->close();

    header("Location: index.php?archived=1");
    exit();
}


/* =====================================================
   COUNT RECORDS
===================================================== */

$count_stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM events
    WHERE is_deleted = 0
      AND (
          event_no LIKE ?
          OR event_title LIKE ?
          OR country LIKE ?
          OR delegation_name LIKE ?
      )
");

$keyword = "%" . $search . "%";

$count_stmt->bind_param(
    "ssss",
    $keyword,
    $keyword,
    $keyword,
    $keyword
);

$count_stmt->execute();

$total_records = (int)$count_stmt->get_result()->fetch_assoc()['total'];

$total_pages = max(1, (int)ceil($total_records / $limit));

$count_stmt->close();


/* =====================================================
   KEEP PAGE WITHIN AVAILABLE PAGES
===================================================== */

$page = min($page, $total_pages);
$offset = ($page - 1) * $limit;


/* =====================================================
   FETCH EVENTS
===================================================== */

$stmt = $conn->prepare("
    SELECT
        e.id,
        e.event_no,
        e.event_title,
        e.delegation_name,
        e.country,
        e.start_date,
        e.end_date,
        e.status,
        u.full_name AS created_by_name
    FROM events e
    INNER JOIN users u ON e.created_by = u.id
    WHERE e.is_deleted = 0
      AND (
          e.event_no LIKE ?
          OR e.event_title LIKE ?
          OR e.country LIKE ?
          OR e.delegation_name LIKE ?
      )
    ORDER BY e.start_date DESC, e.id DESC
    LIMIT ? OFFSET ?
");

$stmt->bind_param(
    "ssssii",
    $keyword,
    $keyword,
    $keyword,
    $keyword,
    $limit,
    $offset
);

$stmt->execute();

$result = $stmt->get_result();


/* =====================================================
   HELPER
===================================================== */

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>FDMS | Events</title>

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
                <i class="fa-solid fa-calendar-days me-2"></i>
                Foreign Delegation Events
            </h3>

            <p class="text-muted mb-0">
                Manage registered delegation visits.
            </p>

        </div>

        <a href="create.php" class="btn btn-primary">
            <i class="fa-solid fa-plus me-2"></i>
            Register New Event
        </a>

    </div>


    <!-- NOTIFICATIONS -->

    <?php if (isset($_GET['created'])): ?>

        <div class="alert alert-success">
            <i class="fa-solid fa-check-circle me-2"></i>
            Event registered successfully.
        </div>

    <?php endif; ?>


    <?php if (isset($_GET['archived'])): ?>

        <div class="alert alert-success">
            <i class="fa-solid fa-box-archive me-2"></i>
            Event archived successfully.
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
                           placeholder="Search Event No, Title, Country..."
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


        <!-- EVENTS TABLE -->

        <div class="table-responsive">

            <table class="table table-bordered table-hover">

                <thead>

                    <tr>
                        <th>#</th>
                        <th>Event Number</th>
                        <th>Event Title</th>
                        <th>Delegation</th>
                        <th>Country</th>
                        <th>Period</th>
                        <th>Status</th>
                        <th>Registered By</th>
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
                                <strong><?= h($row['event_no']) ?></strong>
                            </td>

                            <td><?= h($row['event_title']) ?></td>

                            <td><?= h($row['delegation_name']) ?></td>

                            <td><?= h($row['country']) ?></td>

                            <td>
                                <?= h($row['start_date']) ?>

                                <br>

                                <small class="text-muted">
                                    to <?= h($row['end_date']) ?>
                                </small>
                            </td>

                            <!-- EVENT STATUS -->

                            <td>

                                <?php

                                $status_class = [
                                    'Planned' => 'bg-info',
                                    'Ongoing' => 'bg-success',
                                    'Completed' => 'bg-secondary',
                                    'Cancelled' => 'bg-danger'
                                ];

                                $badge = $status_class[$row['status']] ?? 'bg-secondary';

                                ?>

                                <span class="badge <?= $badge ?>">
                                    <?= h($row['status']) ?>
                                </span>

                            </td>

                            <td><?= h($row['created_by_name']) ?></td>


                            <!-- ACTION BUTTONS -->

                            <td>

                                <div class="action-buttons">

                                    <!-- VIEW EVENT -->

                                    <a href="view.php?id=<?= (int)$row['id'] ?>"
                                       class="btn btn-sm btn-outline-primary"
                                       title="View Event">

                                        <i class="fa-solid fa-eye"></i>

                                    </a>


                                    <!-- ARCHIVE EVENT -->

                                    <form method="POST"
                                          class="d-inline"
                                          onsubmit="return confirm('Archive this event?');">

                                        <input type="hidden"
                                               name="csrf_token"
                                               value="<?= h($_SESSION['csrf_token']) ?>">

                                        <input type="hidden"
                                               name="archive_id"
                                               value="<?= (int)$row['id'] ?>">

                                        <button type="submit"
                                                class="btn btn-sm btn-outline-danger"
                                                title="Archive Event">

                                            <i class="fa-solid fa-box-archive"></i>

                                        </button>

                                    </form>

                                </div>

                            </td>

                        </tr>

                    <?php endwhile; ?>

                <?php else: ?>

                    <tr>

                        <td colspan="9" class="text-center py-5 text-muted">

                            <i class="fa-solid fa-folder-open fa-2x mb-3"></i>

                            <br>

                            No events found.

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
