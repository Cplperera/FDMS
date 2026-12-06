
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function validDate($date) {
    if ($date === '') {
        return true;
    }

    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}

function getRecord($conn, $table, $id, $currentId = 0) {

    $allowedTables = [
        'persons',
        'organizations',
        'designations'
    ];

    if (!in_array($table, $allowedTables, true)) {
        return false;
    }

    $sql = "
        SELECT id
        FROM `$table`
        WHERE id = ?
          AND (status = 'Active' OR id = ?)
        LIMIT 1
    ";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        return false;
    }

    $stmt->bind_param("ii", $id, $currentId);
    $stmt->execute();

    $record = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $record;
}

/* Get appointment ID */
$appointment_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$appointment_id || $appointment_id < 1) {
    die("Invalid appointment ID.");
}

/* Fetch existing appointment */
$sql = "
    SELECT
        pa.*,
        p.full_name,
        o.organization_name,
        d.designation_name
    FROM person_appointments pa
    INNER JOIN persons p
        ON pa.person_id = p.id
    INNER JOIN organizations o
        ON pa.organization_id = o.id
    INNER JOIN designations d
        ON pa.designation_id = d.id
    WHERE pa.id = ?
    LIMIT 1
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Database Error: " . e($conn->error));
}

$stmt->bind_param("i", $appointment_id);
$stmt->execute();

$appointment = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$appointment) {
    die("Appointment record not found.");
}

/* Initial form values */
$person_id = (int)$appointment['person_id'];
$organization_id = (int)$appointment['organization_id'];
$designation_id = (int)$appointment['designation_id'];

$start_date = $appointment['start_date'];
$end_date = $appointment['end_date'] ?? '';
$appointment_notes = $appointment['appointment_notes'] ?? '';

$errors = [];

/* Handle form submission */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /* CSRF validation */
    $csrf_token = $_POST['csrf_token'] ?? '';

    if (
        empty($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $csrf_token)
    ) {
        $errors[] = "Invalid security token. Please refresh the page and try again.";
    }

    /* Read submitted values */
    $person_id = filter_input(INPUT_POST, 'person_id', FILTER_VALIDATE_INT);
    $organization_id = filter_input(INPUT_POST, 'organization_id', FILTER_VALIDATE_INT);
    $designation_id = filter_input(INPUT_POST, 'designation_id', FILTER_VALIDATE_INT);

    $person_id = $person_id ?: 0;
    $organization_id = $organization_id ?: 0;
    $designation_id = $designation_id ?: 0;

    $start_date = trim($_POST['start_date'] ?? '');
    $end_date = trim($_POST['end_date'] ?? '');
    $appointment_notes = trim($_POST['appointment_notes'] ?? '');

    /* Validate IDs */
    if ($person_id < 1) {
        $errors[] = "Please select a valid person.";
    }

    if ($organization_id < 1) {
        $errors[] = "Please select a valid organization.";
    }

    if ($designation_id < 1) {
        $errors[] = "Please select a valid designation.";
    }

    /* Validate dates */
    if ($start_date === '' || !validDate($start_date)) {
        $errors[] = "Please enter a valid start date.";
    }

    if ($end_date !== '' && !validDate($end_date)) {
        $errors[] = "Please enter a valid end date.";
    }

    if (
        $start_date !== '' &&
        $end_date !== '' &&
        validDate($start_date) &&
        validDate($end_date) &&
        $end_date < $start_date
    ) {
        $errors[] = "End date cannot be earlier than start date.";
    }

    /* Validate selected records */
    if ($person_id > 0) {
        if (!getRecord(
            $conn,
            'persons',
            $person_id,
            (int)$appointment['person_id']
        )) {
            $errors[] = "Selected person is not available or active.";
        }
    }

    if ($organization_id > 0) {
        if (!getRecord(
            $conn,
            'organizations',
            $organization_id,
            (int)$appointment['organization_id']
        )) {
            $errors[] = "Selected organization is not available or active.";
        }
    }

    if ($designation_id > 0) {
        if (!getRecord(
            $conn,
            'designations',
            $designation_id,
            (int)$appointment['designation_id']
        )) {
            $errors[] = "Selected designation is not available or active.";
        }
    }

    /* Update appointment */
    if (empty($errors)) {

        $transactionStarted = false;

        try {
            $conn->begin_transaction();
            $transactionStarted = true;

            /*
             * Lock selected organization row to prevent
             * simultaneous duplicate current appointments.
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

            $lock->bind_param("i", $organization_id);
            $lock->execute();

            $lockedOrganization = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$lockedOrganization) {
                throw new Exception("Selected organization could not be found.");
            }

            /*
             * If End Date is empty, this is a Current Appointment.
             * Check whether another current appointment already
             * exists for this organization and designation.
             *
             * Exclude the appointment currently being edited.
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
                      AND pa.id <> ?
                    LIMIT 1
                ");

                if (!$duplicateCheck) {
                    throw new Exception("Unable to check existing appointments.");
                }

                $duplicateCheck->bind_param(
                    "iii",
                    $organization_id,
                    $designation_id,
                    $appointment_id
                );

                $duplicateCheck->execute();

                $existingAppointment = $duplicateCheck->get_result()->fetch_assoc();
                $duplicateCheck->close();

                if ($existingAppointment) {

                    $conn->rollback();
                    $transactionStarted = false;

                    $errors[] =
                        "Another current appointment already exists for this organization and designation. " .
                        "Please mark that appointment as Former by entering its End Date before assigning this designation to another person.";
                }
            }

            /* Update only if validation passed */
            if (empty($errors)) {

                $end_date_db = ($end_date !== '') ? $end_date : null;
                $notes_db = ($appointment_notes !== '') ? $appointment_notes : null;

                $updateSQL = "
                    UPDATE person_appointments
                    SET
                        person_id = ?,
                        organization_id = ?,
                        designation_id = ?,
                        start_date = ?,
                        end_date = ?,
                        appointment_notes = ?
                    WHERE id = ?
                ";

                $updateStmt = $conn->prepare($updateSQL);

                if (!$updateStmt) {
                    throw new Exception("Unable to prepare appointment update.");
                }

                $updateStmt->bind_param(
                    "iiisssi",
                    $person_id,
                    $organization_id,
                    $designation_id,
                    $start_date,
                    $end_date_db,
                    $notes_db,
                    $appointment_id
                );

                if (!$updateStmt->execute()) {
                    throw new Exception($updateStmt->error);
                }

                $updateStmt->close();

                $conn->commit();
                $transactionStarted = false;

                header(
                    "Location: view.php?id=" .
                    $appointment_id .
                    "&updated=1"
                );
                exit();
            }

        } catch (Throwable $e) {

            if ($transactionStarted) {
                $conn->rollback();
            }

            error_log("Appointment Update Error: " . $e->getMessage());

            if (empty($errors)) {
                $errors[] = "Appointment update failed. Please try again.";
            }
        }
    }
}

/* Dropdown data - include current inactive records */
$persons = [];

$personQuery = $conn->query("
    SELECT id, full_name, status
    FROM persons
    WHERE status = 'Active'
       OR id = " . (int)$appointment['person_id'] . "
    ORDER BY full_name
");

if ($personQuery) {
    while ($row = $personQuery->fetch_assoc()) {
        $persons[] = $row;
    }
}

$organizations = [];

$organizationQuery = $conn->query("
    SELECT id, organization_name, country, status
    FROM organizations
    WHERE status = 'Active'
       OR id = " . (int)$appointment['organization_id'] . "
    ORDER BY organization_name
");

if ($organizationQuery) {
    while ($row = $organizationQuery->fetch_assoc()) {
        $organizations[] = $row;
    }
}

$designations = [];

$designationQuery = $conn->query("
    SELECT id, designation_name, status
    FROM designations
    WHERE status = 'Active'
       OR id = " . (int)$appointment['designation_id'] . "
    ORDER BY designation_name
");

if ($designationQuery) {
    while ($row = $designationQuery->fetch_assoc()) {
        $designations[] = $row;
    }
}

$is_current = ($end_date === '');
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Appointment | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>
        body {
            background: #f4f7fe;
            color: #2b3674;
            font-family: Arial, sans-serif;
        }

        .page-container {
            max-width: 1100px;
            margin: 35px auto;
            padding: 0 20px;
        }

        .page-header h3 {
            font-weight: 700;
            color: #2b3674;
        }

        .content-card {
            background: #ffffff;
            border-radius: 15px;
            padding: 28px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.04);
        }

        .section-title {
            font-size: 16px;
            font-weight: 700;
            color: #2b3674;
            border-bottom: 1px solid #e8eaf1;
            padding-bottom: 13px;
            margin-bottom: 22px;
        }

        .form-label {
            font-size: 13px;
            font-weight: 600;
            color: #2b3674;
        }

        .form-control,
        .form-select {
            border-radius: 8px;
            padding: 11px 12px;
            border: 1px solid #dce1ed;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #4318ff;
            box-shadow: 0 0 0 0.2rem rgba(67,24,255,.10);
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

        .required {
            color: #dc3545;
        }

        .info-box {
            background: #f8f9fd;
            padding: 15px;
            border-radius: 10px;
            margin-bottom: 22px;
        }
    </style>
</head>

<body>

<div class="page-container">

    <div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
        <div>
            <h3>
                <i class="fa-solid fa-pen-to-square me-2"></i>
                Edit Appointment
            </h3>

            <p class="text-muted mb-0">
                Update person, organization and appointment details.
            </p>
        </div>

        <a href="view.php?id=<?= (int)$appointment_id ?>" class="btn btn-outline-secondary">
            <i class="fa-solid fa-arrow-left me-1"></i>
            Back to Details
        </a>
    </div>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger">
            <strong>
                <i class="fa-solid fa-circle-exclamation me-2"></i>
                Please correct the following:
            </strong>

            <ul class="mb-0 mt-2">
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <div class="content-card">

        <div class="info-box">
            <div class="row align-items-center">
                <div class="col-md-6">
                    <small class="text-muted d-block">Appointment ID</small>
                    <strong>#<?= (int)$appointment_id ?></strong>
                </div>

                <div class="col-md-6 text-md-end mt-2 mt-md-0">
                    <span class="badge <?= $is_current ? 'bg-success' : 'bg-secondary' ?>">
                        <?= $is_current ? 'Current Appointment' : 'Former Appointment' ?>
                    </span>
                </div>
            </div>
        </div>

        <form method="POST" action="edit.php?id=<?= (int)$appointment_id ?>">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >

            <div class="section-title">
                <i class="fa-solid fa-user me-2"></i>
                Person & Organization
            </div>

            <div class="row g-3 mb-4">

                <div class="col-md-6">
                    <label class="form-label">
                        Person <span class="required">*</span>
                    </label>

                    <select name="person_id" class="form-select" required>
                        <option value="">Select Person</option>

                        <?php foreach ($persons as $person): ?>
                            <option
                                value="<?= (int)$person['id'] ?>"
                                <?= (int)$person_id === (int)$person['id'] ? 'selected' : '' ?>
                            >
                                <?= e($person['full_name']) ?>
                                <?= $person['status'] === 'Inactive' ? ' (Inactive - Existing)' : '' ?>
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
                                <?= (int)$organization_id === (int)$organization['id'] ? 'selected' : '' ?>
                            >
                                <?= e($organization['organization_name']) ?>
                                - <?= e($organization['country']) ?>
                                <?= $organization['status'] === 'Inactive' ? ' (Inactive - Existing)' : '' ?>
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
                                <?= (int)$designation_id === (int)$designation['id'] ? 'selected' : '' ?>
                            >
                                <?= e($designation['designation_name']) ?>
                                <?= $designation['status'] === 'Inactive' ? ' (Inactive - Existing)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

            </div>

            <div class="section-title">
                <i class="fa-solid fa-calendar-days me-2"></i>
                Appointment Period
            </div>

            <div class="row g-3 mb-4">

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
                        Leave empty if this appointment is still current.
                    </small>
                </div>

            </div>

            <div class="alert alert-info">
                <i class="fa-solid fa-circle-info me-2"></i>
                Only one current person is allowed for the same organization
                and designation. Enter an End Date to mark an appointment as Former.
            </div>

            <div class="section-title">
                <i class="fa-solid fa-note-sticky me-2"></i>
                Appointment Notes
            </div>

            <div class="mb-4">
                <label class="form-label">Notes / Remarks</label>

                <textarea
                    name="appointment_notes"
                    class="form-control"
                    rows="4"
                    placeholder="Enter appointment details or remarks..."
                ><?= e($appointment_notes) ?></textarea>
            </div>

            <div class="d-flex justify-content-end gap-2 flex-wrap">
                <a
                    href="view.php?id=<?= (int)$appointment_id ?>"
                    class="btn btn-outline-secondary px-4"
                >
                    Cancel
                </a>

                <button type="submit" class="btn btn-primary px-4">
                    <i class="fa-solid fa-floppy-disk me-2"></i>
                    Update Appointment
                </button>
            </div>

        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
