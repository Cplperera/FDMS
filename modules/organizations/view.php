
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

/* =====================================================
   HELPER FUNCTIONS
===================================================== */

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function displayDate($value) {
    if (empty($value)) {
        return '-';
    }

    $timestamp = strtotime($value);
    return $timestamp ? date('d M Y', $timestamp) : '-';
}

function prepareQuery($conn, $sql) {
    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        die("SQL Prepare Error: " . e($conn->error));
    }

    return $stmt;
}

/* =====================================================
   GET ORGANIZATION ID
===================================================== */

$organization_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$organization_id || $organization_id < 1) {
    header("Location: index.php");
    exit();
}

/* =====================================================
   FETCH ORGANIZATION DETAILS
===================================================== */

$stmt = prepareQuery($conn, "
    SELECT
        o.*,
        u.full_name AS created_by_name
    FROM organizations o
    LEFT JOIN users u
        ON u.id = o.created_by
    WHERE o.id = ?
    LIMIT 1
");

$stmt->bind_param("i", $organization_id);
$stmt->execute();

$organization = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$organization) {
    header("Location: index.php?not_found=1");
    exit();
}

/* =====================================================
   PERSON SUMMARY

   Persons are linked through person_appointments.
===================================================== */

$stmt = prepareQuery($conn, "
    SELECT
        COUNT(DISTINCT p.id) AS total_persons,

        COUNT(DISTINCT CASE
            WHEN p.status = 'Active' THEN p.id
        END) AS active_persons,

        COUNT(DISTINCT CASE
            WHEN p.status = 'Inactive' THEN p.id
        END) AS inactive_persons

    FROM person_appointments pa

    INNER JOIN persons p
        ON p.id = pa.person_id

    WHERE pa.organization_id = ?
");

$stmt->bind_param("i", $organization_id);
$stmt->execute();

$person_summary = $stmt->get_result()->fetch_assoc();
$stmt->close();

$person_summary['total_persons'] =
    (int)($person_summary['total_persons'] ?? 0);

$person_summary['active_persons'] =
    (int)($person_summary['active_persons'] ?? 0);

$person_summary['inactive_persons'] =
    (int)($person_summary['inactive_persons'] ?? 0);

/* =====================================================
   EVENT PARTICIPATION SUMMARY

   Events are connected through:
   person_appointments -> persons -> event_members
===================================================== */

$stmt = prepareQuery($conn, "
    SELECT
        COUNT(DISTINCT em.event_id) AS total_events

    FROM person_appointments pa

    INNER JOIN persons p
        ON p.id = pa.person_id

    INNER JOIN event_members em
        ON em.person_id = p.id

    INNER JOIN events ev
        ON ev.id = em.event_id

    WHERE pa.organization_id = ?
      AND ev.is_deleted = 0
");

$stmt->bind_param("i", $organization_id);
$stmt->execute();

$event_summary = $stmt->get_result()->fetch_assoc();
$stmt->close();

$event_summary['total_events'] =
    (int)($event_summary['total_events'] ?? 0);

/* =====================================================
   FETCH ORGANIZATION REPRESENTATIVES

   Current and former appointments are both displayed.
   Each appointment is shown as a separate record.
===================================================== */

$stmt = prepareQuery($conn, "
    SELECT
        pa.id AS appointment_id,
        pa.start_date,
        pa.end_date,
        pa.appointment_notes,
        pa.notes AS additional_notes,

        p.id AS person_id,
        p.full_name,
        p.nationality,
        p.contact_number,
        p.email,
        p.status AS person_status,

        d.designation_name,

        COUNT(DISTINCT em.event_id) AS total_events

    FROM person_appointments pa

    INNER JOIN persons p
        ON p.id = pa.person_id

    INNER JOIN designations d
        ON d.id = pa.designation_id

    LEFT JOIN event_members em
        ON em.person_id = p.id

    LEFT JOIN events ev
        ON ev.id = em.event_id
       AND ev.is_deleted = 0

    WHERE pa.organization_id = ?

    GROUP BY
        pa.id,
        pa.start_date,
        pa.end_date,
        pa.appointment_notes,
        pa.notes,
        p.id,
        p.full_name,
        p.nationality,
        p.contact_number,
        p.email,
        p.status,
        d.designation_name

    ORDER BY
        CASE WHEN pa.end_date IS NULL THEN 0 ELSE 1 END ASC,
        pa.start_date DESC,
        p.full_name ASC
");

$stmt->bind_param("i", $organization_id);
$stmt->execute();

$result = $stmt->get_result();

$persons = [];

while ($row = $result->fetch_assoc()) {
    $persons[] = $row;
}

$stmt->close();

/* =====================================================
   FETCH RELATED EVENTS

   Events linked to persons appointed to this organization.
===================================================== */

$stmt = prepareQuery($conn, "
    SELECT
        ev.id,
        ev.event_no,
        ev.event_title,
        ev.country,
        ev.start_date,
        ev.end_date,
        ev.status,

        COUNT(DISTINCT p.id) AS organization_members

    FROM person_appointments pa

    INNER JOIN persons p
        ON p.id = pa.person_id

    INNER JOIN event_members em
        ON em.person_id = p.id

    INNER JOIN events ev
        ON ev.id = em.event_id

    WHERE pa.organization_id = ?
      AND ev.is_deleted = 0

    GROUP BY
        ev.id,
        ev.event_no,
        ev.event_title,
        ev.country,
        ev.start_date,
        ev.end_date,
        ev.status

    ORDER BY ev.start_date DESC
");

$stmt->bind_param("i", $organization_id);
$stmt->execute();

$result = $stmt->get_result();

$events = [];

while ($row = $result->fetch_assoc()) {
    $events[] = $row;
}

$stmt->close();

/* =====================================================
   STATUS CLASS
===================================================== */

$status_class = ($organization['status'] === 'Active')
    ? 'status-active'
    : 'status-inactive';

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= e($organization['organization_name']) ?> | FDMS</title>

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
            max-width: 1400px;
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

        .btn-light {
            border-radius: 9px;
            padding: 10px 18px;
        }

        .content-card {
            background: #fff;
            border-radius: 15px;
            padding: 25px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.04);
            margin-bottom: 25px;
        }

        .content-title {
            font-size: 17px;
            font-weight: 700;
            margin-bottom: 20px;
            color: #2b3674;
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

        .detail-item {
            margin-bottom: 20px;
        }

        .detail-label {
            font-size: 12px;
            color: #707eae;
            margin-bottom: 6px;
        }

        .detail-value {
            font-size: 14px;
            font-weight: 600;
            color: #2b3674;
            word-break: break-word;
        }

        .description-box {
            background: #f8f9fc;
            padding: 15px;
            border-radius: 10px;
            font-size: 14px;
            white-space: pre-wrap;
        }

        .status-badge {
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            display: inline-block;
        }

        .status-active {
            background: #dcfce7;
            color: #15803d;
        }

        .status-inactive {
            background: #e5e7eb;
            color: #4b5563;
        }

        .appointment-current {
            background: #dcfce7;
            color: #15803d;
        }

        .appointment-former {
            background: #e5e7eb;
            color: #4b5563;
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

        .person-name {
            font-weight: 700;
            color: #2b3674;
        }

        .text-muted-custom {
            color: #707eae;
        }

        .action-btn {
            width: 32px;
            height: 32px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 7px;
            text-decoration: none;
        }

        .view-btn {
            background: #e8f0ff;
            color: #2563eb;
        }

        .empty-state {
            padding: 35px 15px;
            text-align: center;
            color: #707eae;
        }

        .empty-state i {
            font-size: 40px;
            color: #c5cce0;
            margin-bottom: 12px;
        }

        .appointment-notes {
            color: #707eae;
            font-size: 12px;
            margin-top: 5px;
            max-width: 250px;
            white-space: normal;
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
                Organization Details
            </h3>

            <p>
                View organization information, representatives and related events.
            </p>

        </div>

        <div class="d-flex gap-2">

            <a href="index.php" class="btn btn-light border">

                <i class="fa-solid fa-arrow-left me-2"></i>
                Back

            </a>

            <a href="edit.php?id=<?= (int)$organization_id ?>"
               class="btn btn-primary">

                <i class="fa-solid fa-pen me-2"></i>
                Edit Organization

            </a>

        </div>

    </div>

    <!-- SUCCESS ALERT -->

    <?php if (isset($_GET['updated']) && $_GET['updated'] === '1'): ?>

        <div class="alert alert-success alert-dismissible fade show" role="alert">

            <i class="fa-solid fa-circle-check me-2"></i>
            Organization updated successfully.

            <button type="button"
                    class="btn-close"
                    data-bs-dismiss="alert">
            </button>

        </div>

    <?php endif; ?>

    <!-- ORGANIZATION SUMMARY -->

    <div class="row g-3 mb-4">

        <div class="col-md-3">

            <div class="summary-card">

                <div class="icon-box"
                     style="background:#e8f0ff;color:#2563eb;">

                    <i class="fa-solid fa-users"></i>

                </div>

                <h3><?= number_format($person_summary['total_persons']) ?></h3>

                <p>Total Persons</p>

            </div>

        </div>

        <div class="col-md-3">

            <div class="summary-card">

                <div class="icon-box"
                     style="background:#dcfce7;color:#15803d;">

                    <i class="fa-solid fa-user-check"></i>

                </div>

                <h3><?= number_format($person_summary['active_persons']) ?></h3>

                <p>Active Persons</p>

            </div>

        </div>

        <div class="col-md-3">

            <div class="summary-card">

                <div class="icon-box"
                     style="background:#f1f2f6;color:#64748b;">

                    <i class="fa-solid fa-user-minus"></i>

                </div>

                <h3><?= number_format($person_summary['inactive_persons']) ?></h3>

                <p>Inactive Persons</p>

            </div>

        </div>

        <div class="col-md-3">

            <div class="summary-card">

                <div class="icon-box"
                     style="background:#fff4dc;color:#d97706;">

                    <i class="fa-solid fa-calendar-check"></i>

                </div>

                <h3><?= number_format($event_summary['total_events']) ?></h3>

                <p>Related Events</p>

            </div>

        </div>

    </div>

    <!-- ORGANIZATION INFORMATION -->

    <div class="content-card">

        <div class="content-title">

            <i class="fa-solid fa-building me-2"></i>
            Organization Information

        </div>

        <div class="row">

            <div class="col-md-6">

                <div class="detail-item">

                    <div class="detail-label">Organization Name</div>

                    <div class="detail-value">
                        <?= e($organization['organization_name']) ?>
                    </div>

                </div>

            </div>

            <div class="col-md-3">

                <div class="detail-item">

                    <div class="detail-label">Organization Type</div>

                    <div class="detail-value">
                        <?= e($organization['organization_type'] ?: '-') ?>
                    </div>

                </div>

            </div>

            <div class="col-md-3">

                <div class="detail-item">

                    <div class="detail-label">Country</div>

                    <div class="detail-value">
                        <?= e($organization['country']) ?>
                    </div>

                </div>

            </div>

            <div class="col-md-6">

                <div class="detail-item">

                    <div class="detail-label">Contact Number</div>

                    <div class="detail-value">
                        <?= e($organization['contact_number'] ?: '-') ?>
                    </div>

                </div>

            </div>

            <div class="col-md-6">

                <div class="detail-item">

                    <div class="detail-label">Email Address</div>

                    <div class="detail-value">
                        <?= e($organization['email'] ?: '-') ?>
                    </div>

                </div>

            </div>

            <div class="col-md-6">

                <div class="detail-item">

                    <div class="detail-label">Website</div>

                    <div class="detail-value">

                        <?php if (!empty($organization['website'])): ?>

                            <a href="<?= e($organization['website']) ?>"
                               target="_blank"
                               rel="noopener noreferrer">

                                <?= e($organization['website']) ?>

                            </a>

                        <?php else: ?>

                            -

                        <?php endif; ?>

                    </div>

                </div>

            </div>

            <div class="col-md-6">

                <div class="detail-item">

                    <div class="detail-label">Status</div>

                    <div class="detail-value">

                        <span class="status-badge <?= $status_class ?>">

                            <?= e($organization['status']) ?>

                        </span>

                    </div>

                </div>

            </div>

            <div class="col-12">

                <div class="detail-item">

                    <div class="detail-label">Address</div>

                    <div class="detail-value">
                        <?= nl2br(e($organization['address'] ?: '-')) ?>
                    </div>

                </div>

            </div>

            <div class="col-12">

                <div class="detail-item">

                    <div class="detail-label">Description / Remarks</div>

                    <div class="description-box">
                        <?= e($organization['description'] ?: 'No additional information available.') ?>
                    </div>

                </div>

            </div>

        </div>

        <hr>

        <div class="row">

            <div class="col-md-6">

                <div class="detail-label">Registered By</div>

                <div class="detail-value">
                    <?= e($organization['created_by_name'] ?? 'Unknown') ?>
                </div>

            </div>

            <div class="col-md-3">

                <div class="detail-label">Created At</div>

                <div class="detail-value">
                    <?= displayDate($organization['created_at']) ?>
                </div>

            </div>

            <div class="col-md-3">

                <div class="detail-label">Last Updated</div>

                <div class="detail-value">
                    <?= displayDate($organization['updated_at']) ?>
                </div>

            </div>

        </div>

    </div>

    <!-- ORGANIZATION REPRESENTATIVES -->

    <div class="content-card">

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">

            <div class="content-title mb-0">

                <i class="fa-solid fa-users me-2"></i>
                Organization Representatives

            </div>

            <a href="../persons/create.php?organization_id=<?= (int)$organization_id ?>"
               class="btn btn-primary btn-sm">

                <i class="fa-solid fa-user-plus me-1"></i>
                Add Person

            </a>

        </div>

        <div class="table-responsive">

            <table class="table">

                <thead>

                    <tr>

                        <th>#</th>
                        <th>Person Name</th>
                        <th>Designation</th>
                        <th>Appointment Period</th>
                        <th>Appointment Status</th>
                        <th>Nationality</th>
                        <th>Contact</th>
                        <th>Events</th>
                        <th>Person Status</th>
                        <th>Action</th>

                    </tr>

                </thead>

                <tbody>

                    <?php if (!empty($persons)): ?>

                        <?php foreach ($persons as $index => $person): ?>

                            <?php
                            $is_current = empty($person['end_date']);
                            ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td>

                                    <div class="person-name">
                                        <?= e($person['full_name']) ?>
                                    </div>

                                </td>

                                <td>
                                    <?= e($person['designation_name']) ?>
                                </td>

                                <td>

                                    <div>
                                        <?= displayDate($person['start_date']) ?>
                                    </div>

                                    <div class="small text-secondary mt-1">

                                        To:
                                        <?= $is_current
                                            ? 'Present'
                                            : displayDate($person['end_date']) ?>

                                    </div>

                                </td>

                                <td>

                                    <?php if ($is_current): ?>

                                        <span class="status-badge appointment-current">
                                            Current
                                        </span>

                                    <?php else: ?>

                                        <span class="status-badge appointment-former">
                                            Former
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>
                                    <?= e($person['nationality'] ?: '-') ?>
                                </td>

                                <td>
                                    <?= e($person['contact_number'] ?: '-') ?>
                                </td>

                                <td>

                                    <span class="badge text-bg-light">
                                        <?= number_format((int)$person['total_events']) ?>
                                    </span>

                                </td>

                                <td>

                                    <?php if ($person['person_status'] === 'Active'): ?>

                                        <span class="status-badge status-active">
                                            Active
                                        </span>

                                    <?php else: ?>

                                        <span class="status-badge status-inactive">
                                            Inactive
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>

                                    <a href="../persons/view.php?id=<?= (int)$person['person_id'] ?>"
                                       class="action-btn view-btn"
                                       title="View Person">

                                        <i class="fa-solid fa-eye"></i>

                                    </a>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>

                            <td colspan="10">

                                <div class="empty-state">

                                    <i class="fa-solid fa-users d-block"></i>

                                    <h5>No Representatives Registered</h5>

                                    <p class="mb-0">
                                        No appointments have been linked to this organization.
                                    </p>

                                </div>

                            </td>

                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

    <!-- RELATED EVENTS -->

    <div class="content-card">

        <div class="content-title">

            <i class="fa-solid fa-calendar-days me-2"></i>
            Related Events

        </div>

        <div class="table-responsive">

            <table class="table">

                <thead>

                    <tr>

                        <th>#</th>
                        <th>Event Number</th>
                        <th>Event Title</th>
                        <th>Country</th>
                        <th>Start Date</th>
                        <th>End Date</th>
                        <th>Organization Members</th>
                        <th>Status</th>

                    </tr>

                </thead>

                <tbody>

                    <?php if (!empty($events)): ?>

                        <?php foreach ($events as $index => $event): ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td>

                                    <a href="../events/view.php?id=<?= (int)$event['id'] ?>"
                                       class="fw-bold text-decoration-none">

                                        <?= e($event['event_no']) ?>

                                    </a>

                                </td>

                                <td><?= e($event['event_title']) ?></td>

                                <td><?= e($event['country'] ?: '-') ?></td>

                                <td><?= displayDate($event['start_date']) ?></td>

                                <td><?= displayDate($event['end_date']) ?></td>

                                <td>
                                    <?= number_format((int)$event['organization_members']) ?>
                                </td>

                                <td>
                                    <?= e($event['status']) ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>

                            <td colspan="8">

                                <div class="empty-state">

                                    <i class="fa-solid fa-calendar-xmark d-block"></i>

                                    <h5>No Related Events</h5>

                                    <p class="mb-0">
                                        No events have been linked to this organization.
                                    </p>

                                </div>

                            </td>

                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
