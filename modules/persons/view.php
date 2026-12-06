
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

    return $timestamp ? date('d M Y', $timestamp) : $value;
}

/* =====================================================
   GET PERSON ID
===================================================== */

$person_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$person_id || $person_id < 1) {
    die("Invalid person ID.");
}

/* =====================================================
   FETCH PERSON
===================================================== */

$sql = "
    SELECT
        p.*,
        u.full_name AS created_by_name

    FROM persons p

    LEFT JOIN users u
        ON p.created_by = u.id

    WHERE p.id = ?

    LIMIT 1
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Person SQL Error: " . e($conn->error));
}

$stmt->bind_param("i", $person_id);
$stmt->execute();

$result = $stmt->get_result();
$person = $result->fetch_assoc();

$stmt->close();

if (!$person) {
    die("Person record not found.");
}

/* =====================================================
   FETCH APPOINTMENT HISTORY
===================================================== */

$appointmentSQL = "
    SELECT
        pa.id,
        pa.start_date,
        pa.end_date,
        pa.appointment_notes,
        pa.notes,

        o.id AS organization_id,
        o.organization_name,
        o.organization_type,
        o.country AS organization_country,

        d.id AS designation_id,
        d.designation_name

    FROM person_appointments pa

    INNER JOIN organizations o
        ON pa.organization_id = o.id

    INNER JOIN designations d
        ON pa.designation_id = d.id

    WHERE pa.person_id = ?

    ORDER BY
        CASE WHEN pa.end_date IS NULL THEN 0 ELSE 1 END,
        pa.start_date DESC,
        pa.id DESC
";

$appointmentStmt = $conn->prepare($appointmentSQL);

if (!$appointmentStmt) {
    die("Appointment SQL Error: " . e($conn->error));
}

$appointmentStmt->bind_param("i", $person_id);
$appointmentStmt->execute();

$appointmentResult = $appointmentStmt->get_result();

$appointments = $appointmentResult->fetch_all(MYSQLI_ASSOC);

$appointmentStmt->close();

/* =====================================================
   SEPARATE CURRENT AND FORMER APPOINTMENTS
===================================================== */

$currentAppointments = [];
$formerAppointments = [];

foreach ($appointments as $appointment) {

    if (empty($appointment['end_date'])) {
        $currentAppointments[] = $appointment;
    } else {
        $formerAppointments[] = $appointment;
    }
}

$totalAppointments = count($appointments);
$totalCurrent = count($currentAppointments);
$totalFormer = count($formerAppointments);

$personStatus = $person['status'] ?? 'Inactive';

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Person Profile | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>

        body {
            background: #f4f7fe;
            color: #2b3674;
            font-family: Arial, sans-serif;
        }

        .page-container {
            max-width: 1300px;
            margin: 35px auto;
            padding: 0 20px;
        }

        .page-header h3 {
            font-weight: 700;
            color: #2b3674;
        }

        .content-card {
            background: #fff;
            border-radius: 15px;
            padding: 25px;
            box-shadow: 0 4px 15px rgba(0,0,0,.04);
        }

        .profile-card {
            background: #fff;
            border-radius: 15px;
            padding: 28px;
            box-shadow: 0 4px 15px rgba(0,0,0,.04);
        }

        .profile-avatar {
            width: 75px;
            height: 75px;
            border-radius: 18px;
            background: #f0edff;
            color: #4318ff;
            display: flex;
            justify-content: center;
            align-items: center;
            font-size: 30px;
        }

        .profile-name {
            font-size: 23px;
            font-weight: 700;
            color: #2b3674;
        }

        .section-title {
            font-size: 16px;
            font-weight: 700;
            color: #2b3674;
            padding-bottom: 13px;
            margin-bottom: 20px;
            border-bottom: 1px solid #edf0f7;
        }

        .detail-label {
            color: #8490b3;
            font-size: 12px;
            margin-bottom: 5px;
        }

        .detail-value {
            color: #2b3674;
            font-size: 14px;
            font-weight: 600;
            overflow-wrap: anywhere;
        }

        .summary-card {
            background: #fff;
            border-radius: 13px;
            padding: 20px;
            box-shadow: 0 4px 15px rgba(0,0,0,.04);
            height: 100%;
        }

        .summary-number {
            font-size: 26px;
            font-weight: 700;
            color: #2b3674;
        }

        .summary-label {
            color: #8490b3;
            font-size: 13px;
        }

        .summary-icon {
            color: #4318ff;
            font-size: 20px;
            margin-bottom: 10px;
        }

        .badge-active {
            background: #dcfce7;
            color: #15803d;
            padding: 7px 12px;
            border-radius: 20px;
        }

        .badge-inactive {
            background: #e5e7eb;
            color: #4b5563;
            padding: 7px 12px;
            border-radius: 20px;
        }

        .badge-current {
            background: #dcfce7;
            color: #15803d;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 12px;
        }

        .badge-former {
            background: #e5e7eb;
            color: #4b5563;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 12px;
        }

        .appointment-card {
            border: 1px solid #edf0f7;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 15px;
        }

        .appointment-card:last-child {
            margin-bottom: 0;
        }

        .appointment-title {
            font-weight: 700;
            color: #2b3674;
            font-size: 16px;
        }

        .appointment-meta {
            color: #8490b3;
            font-size: 13px;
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

        .empty-state {
            text-align: center;
            padding: 35px 15px;
            color: #8490b3;
        }

        .empty-state i {
            font-size: 35px;
            margin-bottom: 12px;
            color: #b4bcd5;
        }

    </style>

</head>

<body>

<div class="page-container">

    <!-- PAGE HEADER -->

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">

        <div>

            <h3>
                <i class="fa-solid fa-user me-2"></i>
                Person Profile
            </h3>

            <p class="text-muted mb-0">
                Personal details and complete appointment history.
            </p>

        </div>

        <div class="d-flex gap-2">

            <a href="index.php" class="btn btn-outline-secondary">

                <i class="fa-solid fa-arrow-left me-1"></i>
                Back

            </a>

            <a href="edit.php?id=<?= (int)$person_id ?>" class="btn btn-primary">

                <i class="fa-solid fa-pen-to-square me-1"></i>
                Edit Person

            </a>

        </div>

    </div>

    <!-- UPDATE ALERT -->

    <?php if (isset($_GET['updated']) && $_GET['updated'] === '1'): ?>

        <div class="alert alert-success alert-dismissible fade show">

            <i class="fa-solid fa-circle-check me-2"></i>
            Person details updated successfully.

            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>

        </div>

    <?php endif; ?>

    <!-- PROFILE HEADER -->

    <div class="profile-card mb-4">

        <div class="d-flex align-items-center flex-wrap gap-4">

            <div class="profile-avatar">

                <i class="fa-solid fa-user"></i>

            </div>

            <div class="flex-grow-1">

                <div class="profile-name">
                    <?= e($person['full_name']) ?>
                </div>

                <div class="text-muted mt-1">

                    <?= e($person['nationality'] ?: 'Nationality not specified') ?>

                </div>

                <div class="mt-3">

                    <?php if ($personStatus === 'Active'): ?>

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

                </div>

            </div>

            <div class="text-md-end">

                <div class="detail-label">
                    PERSON ID
                </div>

                <div class="detail-value">
                    #<?= (int)$person_id ?>
                </div>

            </div>

        </div>

    </div>

    <!-- APPOINTMENT SUMMARY -->

    <div class="row g-3 mb-4">

        <div class="col-md-4">

            <div class="summary-card">

                <div class="summary-icon">
                    <i class="fa-solid fa-briefcase"></i>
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
                    <?= number_format($totalCurrent) ?>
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
                    <?= number_format($totalFormer) ?>
                </div>

                <div class="summary-label">
                    Former Appointments
                </div>

            </div>

        </div>

    </div>

    <!-- PERSONAL INFORMATION -->

    <div class="content-card mb-4">

        <h5 class="section-title">

            <i class="fa-solid fa-id-card me-2"></i>
            Personal Information

        </h5>

        <div class="row g-4">

            <div class="col-md-6">

                <div class="detail-label">Full Name</div>

                <div class="detail-value">
                    <?= e($person['full_name']) ?>
                </div>

            </div>

            <div class="col-md-6">

                <div class="detail-label">Nationality</div>

                <div class="detail-value">
                    <?= e($person['nationality'] ?: '-') ?>
                </div>

            </div>

            <div class="col-md-6">

                <div class="detail-label">Contact Number</div>

                <div class="detail-value">
                    <?= e($person['contact_number'] ?: '-') ?>
                </div>

            </div>

            <div class="col-md-6">

                <div class="detail-label">Email Address</div>

                <div class="detail-value">
                    <?= e($person['email'] ?: '-') ?>
                </div>

            </div>

            <div class="col-md-6">

                <div class="detail-label">Registered Date</div>

                <div class="detail-value">
                    <?= displayDate($person['created_at']) ?>
                </div>

            </div>

            <div class="col-md-6">

                <div class="detail-label">Registered By</div>

                <div class="detail-value">
                    <?= e($person['created_by_name'] ?: '-') ?>
                </div>

            </div>

            <div class="col-12">

                <div class="detail-label">Notes</div>

                <div class="detail-value">
                    <?= nl2br(e($person['notes'] ?: '-')) ?>
                </div>

            </div>

        </div>

    </div>

    <!-- CURRENT APPOINTMENTS -->

    <div class="content-card mb-4">

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">

            <h5 class="section-title mb-0 border-0 pb-0">

                <i class="fa-solid fa-briefcase me-2"></i>
                Current Appointments

            </h5>

            <a
                href="../appointments/create.php?person_id=<?= (int)$person_id ?>"
                class="btn btn-primary btn-sm"
            >

                <i class="fa-solid fa-plus me-1"></i>
                Add Appointment

            </a>

        </div>

        <?php if (!empty($currentAppointments)): ?>

            <?php foreach ($currentAppointments as $appointment): ?>

                <div class="appointment-card">

                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">

                        <div>

                            <div class="appointment-title">

                                <?= e($appointment['designation_name']) ?>

                            </div>

                            <div class="appointment-meta mt-2">

                                <i class="fa-solid fa-building me-1"></i>

                                <?= e($appointment['organization_name']) ?>

                            </div>

                            <div class="appointment-meta mt-1">

                                <i class="fa-solid fa-globe me-1"></i>

                                <?= e($appointment['organization_country']) ?>

                            </div>

                        </div>

                        <span class="badge-current">
                            <i class="fa-solid fa-circle-check me-1"></i>
                            Current
                        </span>

                    </div>

                    <hr>

                    <div class="row g-3">

                        <div class="col-md-4">

                            <div class="detail-label">Start Date</div>

                            <div class="detail-value">
                                <?= displayDate($appointment['start_date']) ?>
                            </div>

                        </div>

                        <div class="col-md-4">

                            <div class="detail-label">End Date</div>

                            <div class="detail-value">
                                Present
                            </div>

                        </div>

                        <div class="col-md-4">

                            <div class="detail-label">Appointment ID</div>

                            <div class="detail-value">
                                #<?= (int)$appointment['id'] ?>
                            </div>

                        </div>

                        <?php if (!empty($appointment['appointment_notes']) || !empty($appointment['notes'])): ?>

                            <div class="col-12">

                                <div class="detail-label">Appointment Notes</div>

                                <div class="detail-value">
                                    <?= nl2br(e($appointment['appointment_notes'] ?: $appointment['notes'])) ?>
                                </div>

                            </div>

                        <?php endif; ?>

                    </div>

                    <div class="mt-3">

                        <a
                            href="../appointments/view.php?id=<?= (int)$appointment['id'] ?>"
                            class="btn btn-sm btn-outline-primary"
                        >
                            View Appointment
                        </a>

                        <a
                            href="../appointments/edit.php?id=<?= (int)$appointment['id'] ?>"
                            class="btn btn-sm btn-outline-secondary"
                        >
                            Edit Appointment
                        </a>

                    </div>

                </div>

            <?php endforeach; ?>

        <?php else: ?>

            <div class="empty-state">

                <i class="fa-solid fa-briefcase d-block"></i>

                <h6 class="fw-bold">No Current Appointments</h6>

                <p class="mb-0">
                    This person does not have a current appointment.
                </p>

            </div>

        <?php endif; ?>

    </div>

    <!-- FORMER APPOINTMENTS -->

    <div class="content-card mb-4">

        <h5 class="section-title">

            <i class="fa-solid fa-clock-rotate-left me-2"></i>
            Former Appointment History

        </h5>

        <?php if (!empty($formerAppointments)): ?>

            <?php foreach ($formerAppointments as $appointment): ?>

                <div class="appointment-card">

                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">

                        <div>

                            <div class="appointment-title">

                                <?= e($appointment['designation_name']) ?>

                            </div>

                            <div class="appointment-meta mt-2">

                                <i class="fa-solid fa-building me-1"></i>

                                <?= e($appointment['organization_name']) ?>

                            </div>

                            <div class="appointment-meta mt-1">

                                <i class="fa-solid fa-globe me-1"></i>

                                <?= e($appointment['organization_country']) ?>

                            </div>

                        </div>

                        <span class="badge-former">
                            <i class="fa-solid fa-clock-rotate-left me-1"></i>
                            Former
                        </span>

                    </div>

                    <hr>

                    <div class="row g-3">

                        <div class="col-md-4">

                            <div class="detail-label">Start Date</div>

                            <div class="detail-value">
                                <?= displayDate($appointment['start_date']) ?>
                            </div>

                        </div>

                        <div class="col-md-4">

                            <div class="detail-label">End Date</div>

                            <div class="detail-value">
                                <?= displayDate($appointment['end_date']) ?>
                            </div>

                        </div>

                        <div class="col-md-4">

                            <div class="detail-label">Appointment ID</div>

                            <div class="detail-value">
                                #<?= (int)$appointment['id'] ?>
                            </div>

                        </div>

                        <?php if (!empty($appointment['appointment_notes']) || !empty($appointment['notes'])): ?>

                            <div class="col-12">

                                <div class="detail-label">Appointment Notes</div>

                                <div class="detail-value">
                                    <?= nl2br(e($appointment['appointment_notes'] ?: $appointment['notes'])) ?>
                                </div>

                            </div>

                        <?php endif; ?>

                    </div>

                    <div class="mt-3">

                        <a
                            href="../appointments/view.php?id=<?= (int)$appointment['id'] ?>"
                            class="btn btn-sm btn-outline-primary"
                        >
                            View Appointment
                        </a>

                    </div>

                </div>

            <?php endforeach; ?>

        <?php else: ?>

            <div class="empty-state">

                <i class="fa-solid fa-clock-rotate-left d-block"></i>

                <h6 class="fw-bold">No Former Appointments</h6>

                <p class="mb-0">
                    No completed appointment history is available.
                </p>

            </div>

        <?php endif; ?>

    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
