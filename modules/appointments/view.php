
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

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

$appointment_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$appointment_id || $appointment_id < 1) {
    die("Invalid appointment ID.");
}

$sql = "
    SELECT
        pa.id,
        pa.person_id,
        pa.organization_id,
        pa.designation_id,
        pa.start_date,
        pa.end_date,
        pa.appointment_notes,
        pa.created_at,
        p.full_name,
        p.nationality,
        p.contact_number,
        p.email,
        p.status AS person_status,
        o.organization_name,
        o.organization_type,
        o.country,
        o.address AS organization_address,
        o.contact_number AS organization_contact,
        o.email AS organization_email,
        d.designation_name
    FROM person_appointments pa
    INNER JOIN persons p ON pa.person_id = p.id
    INNER JOIN organizations o ON pa.organization_id = o.id
    INNER JOIN designations d ON pa.designation_id = d.id
    WHERE pa.id = ?
    LIMIT 1
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Database error: " . e($conn->error));
}

$stmt->bind_param("i", $appointment_id);
$stmt->execute();

$result = $stmt->get_result();
$appointment = $result->fetch_assoc();
$stmt->close();

if (!$appointment) {
    die("Appointment not found.");
}

$is_current = empty($appointment['end_date']);
$status_label = $is_current ? 'Current Appointment' : 'Former Appointment';
$status_class = $is_current ? 'success' : 'secondary';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Appointment Details | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">

    <style>
        body {
            background: #f4f7fe;
            color: #2b3674;
            font-family: Arial, sans-serif;
        }

        .page-container {
            max-width: 1100px;
            margin: 35px auto;
            padding: 0 15px;
        }

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 25px;
        }

        .page-heading h3 {
            font-weight: 700;
            margin-bottom: 5px;
        }

        .detail-card {
            background: #fff;
            border-radius: 15px;
            padding: 25px;
            margin-bottom: 20px;
            box-shadow: 0 3px 15px rgba(0,0,0,.04);
        }

        .card-heading {
            font-size: 17px;
            font-weight: 700;
            border-bottom: 1px solid #eee;
            padding-bottom: 15px;
            margin-bottom: 20px;
            color: #2b3674;
        }

        .detail-label {
            font-size: 12px;
            color: #707eae;
            font-weight: 600;
            text-transform: uppercase;
            margin-bottom: 6px;
        }

        .detail-value {
            font-size: 15px;
            font-weight: 600;
            color: #2b3674;
            overflow-wrap: anywhere;
        }

        .detail-item {
            margin-bottom: 22px;
        }

        .btn-primary {
            background: #4318ff;
            border-color: #4318ff;
        }

        .btn-primary:hover {
            background: #3210cc;
            border-color: #3210cc;
        }

        .appointment-icon {
            width: 45px;
            height: 45px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: #efebff;
            color: #4318ff;
            border-radius: 12px;
            margin-right: 12px;
        }
    </style>
</head>

<body>

<div class="page-container">

    <div class="page-heading">
        <div>
            <h3>
                <span class="appointment-icon">
                    <i class="fa-solid fa-calendar-check"></i>
                </span>
                Appointment Details
            </h3>
            <p class="text-muted mb-0">
                View organization appointment and tenure information.
            </p>
        </div>

        <div class="d-flex gap-2 flex-wrap">
            <a href="index.php" class="btn btn-outline-secondary">
                <i class="fa-solid fa-arrow-left me-1"></i> Back
            </a>

            <a href="edit.php?id=<?php echo (int)$appointment['id']; ?>"
               class="btn btn-primary">
                <i class="fa-solid fa-pen-to-square me-1"></i> Edit Appointment
            </a>
        </div>
    </div>

    <!-- Appointment Information -->
    <div class="detail-card">

        <div class="card-heading">
            <i class="fa-solid fa-calendar-check me-2"></i>
            Appointment Information
        </div>

        <div class="row">

            <div class="col-md-6 detail-item">
                <div class="detail-label">Designation</div>
                <div class="detail-value">
                    <?php echo e($appointment['designation_name']); ?>
                </div>
            </div>

            <div class="col-md-6 detail-item">
                <div class="detail-label">Appointment Status</div>
                <div class="detail-value">
                    <span class="badge bg-<?php echo $status_class; ?>">
                        <?php echo e($status_label); ?>
                    </span>
                </div>
            </div>

            <div class="col-md-6 detail-item">
                <div class="detail-label">Start Date</div>
                <div class="detail-value">
                    <?php echo e(displayDate($appointment['start_date'])); ?>
                </div>
            </div>

            <div class="col-md-6 detail-item">
                <div class="detail-label">End Date</div>
                <div class="detail-value">
                    <?php echo e(displayDate($appointment['end_date'])); ?>
                </div>
            </div>

            <div class="col-12 detail-item mb-0">
                <div class="detail-label">Appointment Notes</div>
                <div class="detail-value">
                    <?php
                    echo !empty($appointment['appointment_notes'])
                        ? nl2br(e($appointment['appointment_notes']))
                        : '<span class="text-muted">No notes available</span>';
                    ?>
                </div>
            </div>

        </div>
    </div>

    <!-- Person Information -->
    <div class="detail-card">

        <div class="card-heading">
            <i class="fa-solid fa-user me-2"></i>
            Person Information
        </div>

        <div class="row">

            <div class="col-md-6 detail-item">
                <div class="detail-label">Full Name</div>
                <div class="detail-value">
                    <?php echo e($appointment['full_name']); ?>
                </div>
            </div>

            <div class="col-md-6 detail-item">
                <div class="detail-label">Nationality</div>
                <div class="detail-value">
                    <?php echo e($appointment['nationality'] ?: '-'); ?>
                </div>
            </div>

            <div class="col-md-6 detail-item">
                <div class="detail-label">Contact Number</div>
                <div class="detail-value">
                    <?php echo e($appointment['contact_number'] ?: '-'); ?>
                </div>
            </div>

            <div class="col-md-6 detail-item">
                <div class="detail-label">Email</div>
                <div class="detail-value">
                    <?php echo e($appointment['email'] ?: '-'); ?>
                </div>
            </div>

            <div class="col-md-6 detail-item mb-0">
                <div class="detail-label">Person Status</div>
                <div class="detail-value">
                    <?php echo e($appointment['person_status']); ?>
                </div>
            </div>

        </div>

        <a href="../persons/view.php?id=<?php echo (int)$appointment['person_id']; ?>"
           class="btn btn-sm btn-outline-primary mt-3">
            <i class="fa-solid fa-user me-1"></i> View Person Profile
        </a>

    </div>

    <!-- Organization Information -->
    <div class="detail-card">

        <div class="card-heading">
            <i class="fa-solid fa-building me-2"></i>
            Organization Information
        </div>

        <div class="row">

            <div class="col-md-6 detail-item">
                <div class="detail-label">Organization Name</div>
                <div class="detail-value">
                    <?php echo e($appointment['organization_name']); ?>
                </div>
            </div>

            <div class="col-md-6 detail-item">
                <div class="detail-label">Organization Type</div>
                <div class="detail-value">
                    <?php echo e($appointment['organization_type'] ?: '-'); ?>
                </div>
            </div>

            <div class="col-md-6 detail-item">
                <div class="detail-label">Country</div>
                <div class="detail-value">
                    <?php echo e($appointment['country']); ?>
                </div>
            </div>

            <div class="col-md-6 detail-item">
                <div class="detail-label">Contact Number</div>
                <div class="detail-value">
                    <?php echo e($appointment['organization_contact'] ?: '-'); ?>
                </div>
            </div>

            <div class="col-md-6 detail-item">
                <div class="detail-label">Email</div>
                <div class="detail-value">
                    <?php echo e($appointment['organization_email'] ?: '-'); ?>
                </div>
            </div>

            <div class="col-md-6 detail-item">
                <div class="detail-label">Address</div>
                <div class="detail-value">
                    <?php echo e($appointment['organization_address'] ?: '-'); ?>
                </div>
            </div>

        </div>

        <a href="../organizations/view.php?id=<?php echo (int)$appointment['organization_id']; ?>"
           class="btn btn-sm btn-outline-primary mt-2">
            <i class="fa-solid fa-building me-1"></i> View Organization
        </a>

    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
