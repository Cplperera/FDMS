
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$errors = [];

$person_id = '';
$organization_id = '';
$designation_id = '';
$start_date = '';
$end_date = '';
$appointment_notes = '';

/* Fetch dropdown data */
$persons = [];
$organizations = [];
$designations = [];

$result = $conn->query("
    SELECT id, full_name, nationality
    FROM persons
    WHERE status = 'Active'
    ORDER BY full_name ASC
");
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $persons[] = $row;
    }
}

$result = $conn->query("
    SELECT id, organization_name, country
    FROM organizations
    WHERE status = 'Active'
    ORDER BY organization_name ASC
");
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $organizations[] = $row;
    }
}

$result = $conn->query("
    SELECT id, designation_name
    FROM designations
    WHERE status = 'Active'
    ORDER BY designation_name ASC
");
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $designations[] = $row;
    }
}

/* Handle form submission */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $person_id = trim($_POST['person_id'] ?? '');
    $organization_id = trim($_POST['organization_id'] ?? '');
    $designation_id = trim($_POST['designation_id'] ?? '');
    $start_date = trim($_POST['start_date'] ?? '');
    $end_date = trim($_POST['end_date'] ?? '');
    $appointment_notes = trim($_POST['appointment_notes'] ?? '');

    /* CSRF validation */
    $csrf_token = $_POST['csrf_token'] ?? '';

    if (
        empty($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $csrf_token)
    ) {
        $errors[] = "Invalid security token. Please refresh the page and try again.";
    }

    /* Validate IDs */
    $person_id_int = filter_var($person_id, FILTER_VALIDATE_INT);
    $organization_id_int = filter_var($organization_id, FILTER_VALIDATE_INT);
    $designation_id_int = filter_var($designation_id, FILTER_VALIDATE_INT);

    if (!$person_id_int || $person_id_int < 1) {
        $errors[] = "Please select a valid person.";
    }

    if (!$organization_id_int || $organization_id_int < 1) {
        $errors[] = "Please select a valid organization.";
    }

    if (!$designation_id_int || $designation_id_int < 1) {
        $errors[] = "Please select a valid designation.";
    }

    /* Validate start date */
    $valid_start_date = false;
    $valid_end_date = false;

    if ($start_date === '') {
        $errors[] = "Appointment start date is required.";
    } else {
        $date = DateTime::createFromFormat('!Y-m-d', $start_date);

        if ($date && $date->format('Y-m-d') === $start_date) {
            $valid_start_date = true;
        } else {
            $errors[] = "Invalid appointment start date.";
        }
    }

    /* Validate end date */
    if ($end_date !== '') {
        $date = DateTime::createFromFormat('!Y-m-d', $end_date);

        if ($date && $date->format('Y-m-d') === $end_date) {
            $valid_end_date = true;
        } else {
            $errors[] = "Invalid appointment end date.";
        }
    }

    if (
        $valid_start_date &&
        $valid_end_date &&
        $end_date < $start_date
    ) {
        $errors[] = "End date cannot be earlier than start date.";
    }

    /* Validate selected records */
    if (empty($errors)) {

        $check = $conn->prepare("
            SELECT p.id
            FROM persons p
            CROSS JOIN organizations o
            CROSS JOIN designations d
            WHERE p.id = ?
              AND o.id = ?
              AND d.id = ?
              AND p.status = 'Active'
              AND o.status = 'Active'
              AND d.status = 'Active'
            LIMIT 1
        ");

        if (!$check) {
            $errors[] = "Unable to validate selected records.";
            error_log("Appointment validation prepare error: " . $conn->error);
        } else {
            $check->bind_param(
                "iii",
                $person_id_int,
                $organization_id_int,
                $designation_id_int
            );

            $check->execute();
            $record = $check->get_result()->fetch_assoc();
            $check->close();

            if (!$record) {
                $errors[] = "Selected person, organization or designation is not available.";
            }
        }
    }

    /* Insert appointment */
    if (empty($errors)) {

        $transactionStarted = false;

        try {
            $conn->begin_transaction();
            $transactionStarted = true;

            /*
             * Lock the organization row.
             * This prevents two users from registering two current
             * appointments for the same organization simultaneously.
             */
            $lock = $conn->prepare("
                SELECT id
                FROM organizations
                WHERE id = ?
                FOR UPDATE
            ");

            if (!$lock) {
                throw new Exception("Unable to lock organization record.");
            }

            $lock->bind_param("i", $organization_id_int);
            $lock->execute();

            $lockedOrganization = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$lockedOrganization) {
                throw new Exception("Selected organization could not be found.");
            }

            /*
             * Only one current appointment is allowed
             * for the same organization + designation.
             *
             * Empty End Date = Current Appointment.
             */
            if ($end_date === '') {

                $duplicateCheck = $conn->prepare("
                    SELECT
                        pa.id,
                        p.full_name
                    FROM person_appointments pa
                    INNER JOIN persons p
                        ON p.id = pa.person_id
                    WHERE pa.organization_id = ?
                      AND pa.designation_id = ?
                      AND pa.end_date IS NULL
                    LIMIT 1
                ");

                if (!$duplicateCheck) {
                    throw new Exception("Unable to check existing appointments.");
                }

                $duplicateCheck->bind_param(
                    "ii",
                    $organization_id_int,
                    $designation_id_int
                );

                $duplicateCheck->execute();
                $existingAppointment = $duplicateCheck->get_result()->fetch_assoc();
                $duplicateCheck->close();

                if ($existingAppointment) {
                    $conn->rollback();
                    $transactionStarted = false;

                    $errors[] =
                        "A current appointment already exists for this organization and designation. " .
                        "Please mark the existing appointment as Former by entering its End Date before registering a new person.";
                }
            }

            /* Insert only when no duplicate current appointment exists */
            if (empty($errors)) {

                $end_date_db = ($end_date !== '') ? $end_date : null;
                $notes_db = ($appointment_notes !== '') ? $appointment_notes : null;
                $created_by = (int)$_SESSION['user_id'];

                $stmt = $conn->prepare("
                    INSERT INTO person_appointments (
                        person_id,
                        organization_id,
                        designation_id,
                        start_date,
                        end_date,
                        appointment_notes,
                        created_by
                    ) VALUES (?, ?, ?, ?, ?, ?, ?)
                ");

                if (!$stmt) {
                    throw new Exception("Unable to prepare appointment registration.");
                }

                $stmt->bind_param(
                    "iiisssi",
                    $person_id_int,
                    $organization_id_int,
                    $designation_id_int,
                    $start_date,
                    $end_date_db,
                    $notes_db,
                    $created_by
                );

                if (!$stmt->execute()) {
                    throw new Exception($stmt->error);
                }

                $stmt->close();

                $conn->commit();
                $transactionStarted = false;

                header("Location: index.php?created=1");
                exit();
            }

        } catch (Throwable $e) {

            if ($transactionStarted) {
                $conn->rollback();
            }

            error_log("Appointment Registration Error: " . $e->getMessage());

            if (empty($errors)) {
                $errors[] = "Appointment registration failed. Please try again.";
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register Appointment | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>
        body {
            background: #f4f7fe;
            color: #2b3674;
            font-family: Arial, sans-serif;
        }

        .page-container {
            max-width: 950px;
            margin: 40px auto;
            padding: 0 15px;
        }

        .page-header {
            margin-bottom: 25px;
        }

        .page-header h3 {
            font-weight: 700;
            color: #2b3674;
        }

        .form-card {
            background: #fff;
            border-radius: 15px;
            padding: 30px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.04);
        }

        .section-title {
            font-size: 16px;
            font-weight: 700;
            color: #4318ff;
            margin-bottom: 20px;
        }

        .form-label {
            font-weight: 600;
            color: #2b3674;
        }

        .form-control,
        .form-select {
            padding: 11px 13px;
            border-radius: 9px;
            border: 1px solid #dce1ed;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #4318ff;
            box-shadow: 0 0 0 0.2rem rgba(67,24,255,0.1);
        }

        .btn-primary {
            background: #4318ff;
            border-color: #4318ff;
            border-radius: 8px;
            padding: 10px 20px;
        }

        .btn-primary:hover {
            background: #3210d0;
            border-color: #3210d0;
        }

        .btn-secondary {
            border-radius: 8px;
            padding: 10px 20px;
        }

        .required {
            color: #dc3545;
        }

        .info-note {
            background: #f0edff;
            border-left: 4px solid #4318ff;
            padding: 13px 16px;
            border-radius: 7px;
            color: #2b3674;
            font-size: 14px;
        }
    </style>
</head>

<body>
<div class="page-container">

    <div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h3>
                <i class="fa-solid fa-calendar-check me-2"></i>
                Register Appointment
            </h3>
            <p class="text-muted mb-0">
                Register a person's appointment with an organization.
            </p>
        </div>

        <a href="index.php" class="btn btn-secondary">
            <i class="fa-solid fa-arrow-left me-2"></i>
            Back to Appointments
        </a>
    </div>

    <div class="form-card">

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger">
                <strong>Please correct the following:</strong>
                <ul class="mb-0 mt-2">
                    <?php foreach ($errors as $error): ?>
                        <li><?= e($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (empty($persons) || empty($organizations) || empty($designations)): ?>
            <div class="alert alert-warning">
                <i class="fa-solid fa-triangle-exclamation me-2"></i>
                Before registering an appointment, make sure you have at least
                one active Person, Organization and Designation.
            </div>
        <?php endif; ?>

        <form method="POST" action="">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >

            <div class="section-title">
                <i class="fa-solid fa-user-tie me-2"></i>
                Appointment Information
            </div>

            <div class="row g-3">

                <div class="col-md-6">
                    <label class="form-label">
                        Person <span class="required">*</span>
                    </label>

                    <select name="person_id" class="form-select" required>
                        <option value="">Select Person</option>

                        <?php foreach ($persons as $person): ?>
                            <option
                                value="<?= (int)$person['id'] ?>"
                                <?= (string)$person_id === (string)$person['id'] ? 'selected' : '' ?>
                            >
                                <?= e($person['full_name']) ?>
                                <?= !empty($person['nationality']) ? ' - ' . e($person['nationality']) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-6">
                    <label class="form-label">
                        Organization <span class="required">*</span>
                    </label>

                    <select name="organization_id" class="form-select" required>
                        <option value="">Select Organization</option>

                        <?php foreach ($organizations as $organization): ?>
                            <option
                                value="<?= (int)$organization['id'] ?>"
                                <?= (string)$organization_id === (string)$organization['id'] ? 'selected' : '' ?>
                            >
                                <?= e($organization['organization_name']) ?>
                                - <?= e($organization['country']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-6">
                    <label class="form-label">
                        Designation <span class="required">*</span>
                    </label>

                    <select name="designation_id" class="form-select" required>
                        <option value="">Select Designation</option>

                        <?php foreach ($designations as $designation): ?>
                            <option
                                value="<?= (int)$designation['id'] ?>"
                                <?= (string)$designation_id === (string)$designation['id'] ? 'selected' : '' ?>
                            >
                                <?= e($designation['designation_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

            </div>

            <hr class="my-4">

            <div class="section-title">
                <i class="fa-solid fa-calendar-days me-2"></i>
                Appointment Period
            </div>

            <div class="row g-3">

                <div class="col-md-6">
                    <label class="form-label">
                        Start Date <span class="required">*</span>
                    </label>

                    <input
                        type="date"
                        name="start_date"
                        class="form-control"
                        value="<?= e($start_date) ?>"
                        required
                    >
                </div>

                <div class="col-md-6">
                    <label class="form-label">End Date</label>

                    <input
                        type="date"
                        name="end_date"
                        class="form-control"
                        value="<?= e($end_date) ?>"
                    >

                    <small class="text-muted">
                        Leave blank if this is the current appointment.
                    </small>
                </div>

            </div>

            <div class="info-note mt-3">
                <i class="fa-solid fa-circle-info me-2"></i>
                If the End Date is empty, this appointment will be treated
                as a current appointment. Only one current person is allowed
                for the same organization and designation. When the appointment
                ends, enter its End Date before registering a replacement.
            </div>

            <hr class="my-4">

            <div class="section-title">
                <i class="fa-solid fa-note-sticky me-2"></i>
                Additional Information
            </div>

            <div class="mb-4">
                <label class="form-label">Appointment Notes</label>

                <textarea
                    name="appointment_notes"
                    class="form-control"
                    rows="4"
                    placeholder="Enter any additional information..."
                ><?= e($appointment_notes) ?></textarea>
            </div>

            <div class="d-flex justify-content-end gap-2">
                <a href="index.php" class="btn btn-secondary">
                    Cancel
                </a>

                <button
                    type="submit"
                    class="btn btn-primary"
                    <?= (empty($persons) || empty($organizations) || empty($designations)) ? 'disabled' : '' ?>
                >
                    <i class="fa-solid fa-floppy-disk me-2"></i>
                    Register Appointment
                </button>
            </div>

        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
