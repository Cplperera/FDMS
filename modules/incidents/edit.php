
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function displayDate($value) {
    if (empty($value)) {
        return '-';
    }

    $timestamp = strtotime($value);
    return $timestamp ? date('d M Y', $timestamp) : $value;
}

// Validate Incident ID
$incident_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$incident_id || $incident_id < 1) {
    die("Invalid Incident ID.");
}

// Fetch Existing Incident and Event Details
$stmt = $conn->prepare("
    SELECT
        i.*,
        e.event_no,
        e.event_title,
        e.delegation_name,
        e.country AS event_country,
        e.start_date,
        e.end_date,
        e.status AS event_status,
        g.group_name,
        t.type_name,
        s.subtype_name

    FROM event_incidents i

    INNER JOIN events e
        ON i.event_id = e.id

    LEFT JOIN incident_groups g
        ON i.group_id = g.id

    LEFT JOIN incident_types t
        ON i.type_id = t.id

    LEFT JOIN incident_subtypes s
        ON i.subtype_id = s.id

    WHERE i.id = ?
      AND i.is_deleted = 0
      AND e.is_deleted = 0

    LIMIT 1
");

if (!$stmt) {
    error_log("Incident Edit Query Error: " . $conn->error);
    die("Unable to load incident details.");
}

$stmt->bind_param("i", $incident_id);
$stmt->execute();

$incident = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$incident) {
    die("Incident not found.");
}

$event_id = (int)$incident['event_id'];

$errors = [];

// Status Options
$status_options = [
    'Draft',
    'Recorded',
    'Verified',
    'Archived'
];

// Default Values
$incident_date = $incident['incident_date'];
$incident_time = $incident['incident_time'] ?? '';
$incident_title = $incident['incident_title'];

$group_id = (int)$incident['group_id'];
$type_id = (int)$incident['type_id'];
$subtype_id = (int)$incident['subtype_id'];

$location_country = $incident['location_country'] ?? '';
$location_district = $incident['location_district'] ?? '';
$location_city = $incident['location_city'] ?? '';
$location_name = $incident['location_name'] ?? '';
$location_address = $incident['location_address'] ?? '';

$description = $incident['description'] ?? '';
$remarks = $incident['remarks'] ?? '';
$status = $incident['status'];

// Read Submitted Values
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $incident_date = trim($_POST['incident_date'] ?? '');
    $incident_time = trim($_POST['incident_time'] ?? '');
    $incident_title = trim($_POST['incident_title'] ?? '');

    $group_id = (int)($_POST['group_id'] ?? 0);
    $type_id = (int)($_POST['type_id'] ?? 0);
    $subtype_id = (int)($_POST['subtype_id'] ?? 0);

    $location_country = trim($_POST['location_country'] ?? '');
    $location_district = trim($_POST['location_district'] ?? '');
    $location_city = trim($_POST['location_city'] ?? '');
    $location_name = trim($_POST['location_name'] ?? '');
    $location_address = trim($_POST['location_address'] ?? '');

    $description = trim($_POST['description'] ?? '');
    $remarks = trim($_POST['remarks'] ?? '');
    $status = trim($_POST['status'] ?? '');

    // CSRF Validation
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        $errors[] = "Invalid request. Please refresh the page.";
    }

    // Validate Incident Date
    if ($incident_date === '') {

        $errors[] = "Incident date is required.";

    } else {

        $date = DateTime::createFromFormat('!Y-m-d', $incident_date);

        if (!$date || $date->format('Y-m-d') !== $incident_date) {

            $errors[] = "Invalid incident date.";

        } elseif (
            $incident_date < $incident['start_date'] ||
            $incident_date > $incident['end_date']
        ) {

            $errors[] = "Incident date must be within the event period.";

        }
    }

    // Validate Incident Time
    if ($incident_time !== '') {

        $time = DateTime::createFromFormat('!H:i', $incident_time);

        if (!$time || $time->format('H:i') !== $incident_time) {
            $errors[] = "Invalid incident time.";
        }
    }

    // Validate Incident Title
    if ($incident_title === '') {
        $errors[] = "Incident title is required.";
    } elseif (mb_strlen($incident_title) > 255) {
        $errors[] = "Incident title cannot exceed 255 characters.";
    }

    // Validate Classification
    if (!$group_id || !$type_id || !$subtype_id) {
        $errors[] = "Please select Group, Type and Sub Type.";
    }

    // Validate Location
    if ($location_name === '') {
        $errors[] = "Location name is required.";
    }

    // Validate Status
    if (!in_array($status, $status_options, true)) {
        $errors[] = "Invalid incident status selected.";
    }

    // Validate Classification Hierarchy
    if ($group_id && $type_id && $subtype_id) {

        $classification_unchanged =
            $group_id === (int)$incident['group_id'] &&
            $type_id === (int)$incident['type_id'] &&
            $subtype_id === (int)$incident['subtype_id'];

        $classification_sql = "
            SELECT s.id
            FROM incident_groups g
            INNER JOIN incident_types t
                ON t.group_id = g.id
            INNER JOIN incident_subtypes s
                ON s.type_id = t.id
            WHERE g.id = ?
              AND t.id = ?
              AND s.id = ?
        ";

        // New selections must be Active.
        // Existing unchanged classifications can remain even if inactive.
        if (!$classification_unchanged) {
            $classification_sql .= "
                AND g.status = 'Active'
                AND t.status = 'Active'
                AND s.status = 'Active'
            ";
        }

        $classification_sql .= " LIMIT 1";

        $check = $conn->prepare($classification_sql);

        $check->bind_param(
            "iii",
            $group_id,
            $type_id,
            $subtype_id
        );

        $check->execute();

        $valid_classification =
            $check->get_result()->num_rows > 0;

        $check->close();

        if (!$valid_classification) {
            $errors[] = "Invalid incident classification selected.";
        }
    }

    // UPDATE INCIDENT
    if (empty($errors)) {

        try {

            $conn->begin_transaction();

            // Lock Incident and Related Event
            $lock = $conn->prepare("
                SELECT
                    i.id,
                    i.event_id,
                    e.start_date,
                    e.end_date

                FROM event_incidents i

                INNER JOIN events e
                    ON i.event_id = e.id

                WHERE i.id = ?
                  AND i.event_id = ?
                  AND i.is_deleted = 0
                  AND e.is_deleted = 0

                FOR UPDATE
            ");

            $lock->bind_param("ii", $incident_id, $event_id);
            $lock->execute();

            $locked_record = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$locked_record) {
                throw new Exception("Incident is no longer available.");
            }

            // Recheck Event Period
            if (
                $incident_date < $locked_record['start_date'] ||
                $incident_date > $locked_record['end_date']
            ) {
                throw new Exception(
                    "Incident date must be within the event period."
                );
            }

            // Convert empty time to NULL
            $incident_time_db = ($incident_time !== '')
                ? $incident_time
                : null;

            // Update Incident
            // Incident Number, Event ID and Created By remain unchanged.
            $update = $conn->prepare("
                UPDATE event_incidents
                SET
                    incident_date = ?,
                    incident_time = ?,
                    incident_title = ?,
                    group_id = ?,
                    type_id = ?,
                    subtype_id = ?,
                    location_country = ?,
                    location_district = ?,
                    location_city = ?,
                    location_name = ?,
                    location_address = ?,
                    description = ?,
                    remarks = ?,
                    status = ?

                WHERE id = ?
                  AND event_id = ?
                  AND is_deleted = 0
            ");

            if (!$update) {
                throw new Exception(
                    "Update query preparation failed: " . $conn->error
                );
            }

            $update->bind_param(
                "sssiiissssssssii",
                $incident_date,
                $incident_time_db,
                $incident_title,
                $group_id,
                $type_id,
                $subtype_id,
                $location_country,
                $location_district,
                $location_city,
                $location_name,
                $location_address,
                $description,
                $remarks,
                $status,
                $incident_id,
                $event_id
            );

            $update->execute();
            $update->close();

            $conn->commit();

            // Redirect to Incident View
            header(
                "Location: view.php?id="
                . $incident_id
                . "&updated=1"
            );

            exit();

        } catch (Throwable $ex) {

            $conn->rollback();

            error_log(
                "FDMS Incident Update Error: " . $ex->getMessage()
            );

            $errors[] =
                "Incident update failed. Please check the system error log or contact the administrator.";
        }
    }
}

// Fetch Active Groups and retain current group if inactive
$groups_stmt = $conn->prepare("
    SELECT id, group_name
    FROM incident_groups
    WHERE status = 'Active'
       OR id = ?
    ORDER BY group_name
");

$groups_stmt->bind_param("i", $group_id);
$groups_stmt->execute();

$groups = $groups_stmt->get_result();

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Edit Incident | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
          rel="stylesheet">

    <style>

        body {
            background: #f4f7fe;
            color: #2b3674;
            font-family: Arial, sans-serif;
        }

        .main-container {
            max-width: 1150px;
            margin: 30px auto;
        }

        .page-header {
            margin-bottom: 25px;
        }

        .page-title {
            font-weight: 700;
            color: #2b3674;
        }

        .section-card {
            border: none;
            border-radius: 14px;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05);
            margin-bottom: 22px;
            overflow: hidden;
        }

        .section-card .card-header {
            background: #ffffff;
            padding: 18px 22px;
            border-bottom: 1px solid #edf0f5;
        }

        .section-card .card-body {
            padding: 24px;
        }

        .section-title {
            font-weight: 700;
            font-size: 17px;
            color: #344767;
            margin-bottom: 0;
        }

        .detail-label {
            font-size: 12px;
            font-weight: 700;
            color: #8a94a6;
            text-transform: uppercase;
            margin-bottom: 6px;
            display: block;
        }

        .detail-value {
            font-size: 15px;
            font-weight: 600;
            color: #2b3674;
            overflow-wrap: anywhere;
        }

        .event-number,
        .incident-number {
            color: #4318ff;
            font-size: 19px;
            font-weight: 700;
        }

        .form-label {
            font-weight: 600;
            color: #344767;
        }

        .required {
            color: #dc3545;
        }

        .form-control,
        .form-select {
            border-radius: 8px;
            min-height: 43px;
        }

        textarea.form-control {
            min-height: auto;
        }

        .btn-primary {
            background: #4318ff;
            border-color: #4318ff;
        }

        .btn-primary:hover {
            background: #3210d8;
            border-color: #3210d8;
        }

        @media (max-width: 576px) {

            .section-card .card-body {
                padding: 17px;
            }

            .section-card .card-header {
                padding: 16px;
            }

        }

    </style>

</head>

<body>

<div class="container main-container">

    <!-- PAGE HEADER -->

    <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-3">

        <div>

            <h3 class="page-title mb-1">

                <i class="fa-solid fa-pen-to-square me-2"></i>
                Edit Incident

            </h3>

            <div class="text-muted">
                Foreign Delegation Management System
            </div>

        </div>

        <a href="view.php?id=<?= (int)$incident_id ?>"
           class="btn btn-outline-secondary">

            <i class="fa-solid fa-arrow-left me-1"></i>
            Back to Incident

        </a>

    </div>


    <!-- ERRORS -->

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


    <!-- EVENT INFORMATION -->

    <div class="card section-card">

        <div class="card-header">

            <h5 class="section-title">

                <i class="fa-solid fa-calendar-check me-2 text-primary"></i>
                Event Information

            </h5>

        </div>

        <div class="card-body">

            <div class="row g-4">

                <div class="col-md-6 col-lg-3">

                    <span class="detail-label">
                        Event Number
                    </span>

                    <div class="event-number">
                        <?= e($incident['event_no']) ?>
                    </div>

                </div>


                <div class="col-md-6 col-lg-3">

                    <span class="detail-label">
                        Event Status
                    </span>

                    <div>

                        <span class="badge bg-primary px-3 py-2">
                            <?= e($incident['event_status']) ?>
                        </span>

                    </div>

                </div>


                <div class="col-md-6 col-lg-3">

                    <span class="detail-label">
                        Event Title
                    </span>

                    <div class="detail-value">
                        <?= e($incident['event_title']) ?>
                    </div>

                </div>


                <div class="col-md-6 col-lg-3">

                    <span class="detail-label">
                        Delegation / Visitor
                    </span>

                    <div class="detail-value">
                        <?= e($incident['delegation_name'] ?? '-') ?>
                    </div>

                </div>


                <div class="col-md-6">

                    <span class="detail-label">
                        Country
                    </span>

                    <div class="detail-value">
                        <?= e($incident['event_country'] ?? '-') ?>
                    </div>

                </div>


                <div class="col-md-6">

                    <span class="detail-label">
                        Event Period
                    </span>

                    <div class="detail-value">

                        <?= e(displayDate($incident['start_date'])) ?>

                        to

                        <?= e(displayDate($incident['end_date'])) ?>

                    </div>

                </div>

            </div>

        </div>

    </div>


    <!-- EDIT FORM -->

    <form method="POST"
          action="edit.php?id=<?= (int)$incident_id ?>"
          autocomplete="off">

        <input type="hidden"
               name="csrf_token"
               value="<?= e($_SESSION['csrf_token']) ?>">


        <!-- INCIDENT INFORMATION -->

        <div class="card section-card">

            <div class="card-header">

                <h5 class="section-title">

                    <i class="fa-solid fa-file-lines me-2 text-primary"></i>
                    Incident Information

                </h5>

            </div>

            <div class="card-body">

                <div class="row g-4">

                    <div class="col-md-6">

                        <label class="form-label">
                            Incident Number
                        </label>

                        <input type="text"
                               class="form-control"
                               value="<?= e($incident['incident_no']) ?>"
                               readonly>

                        <small class="text-muted">
                            Incident number cannot be changed.
                        </small>

                    </div>


                    <div class="col-md-6">

                        <label class="form-label">
                            Incident Status
                            <span class="required">*</span>
                        </label>

                        <select name="status" class="form-select" required>

                            <?php foreach ($status_options as $option): ?>

                                <option value="<?= e($option) ?>"
                                    <?= $status === $option ? 'selected' : '' ?>>

                                    <?= e($option) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>


                    <div class="col-12">

                        <label class="form-label">
                            Incident Title
                            <span class="required">*</span>
                        </label>

                        <input type="text"
                               name="incident_title"
                               class="form-control"
                               maxlength="255"
                               required
                               value="<?= e($incident_title) ?>">

                    </div>


                    <div class="col-md-6">

                        <label class="form-label">
                            Incident Date
                            <span class="required">*</span>
                        </label>

                        <input type="date"
                               name="incident_date"
                               class="form-control"
                               required
                               min="<?= e($incident['start_date']) ?>"
                               max="<?= e($incident['end_date']) ?>"
                               value="<?= e($incident_date) ?>">

                        <small class="text-muted">
                            Must be within the event period.
                        </small>

                    </div>


                    <div class="col-md-6">

                        <label class="form-label">
                            Incident Time
                        </label>

                        <input type="time"
                               name="incident_time"
                               class="form-control"
                               value="<?= e($incident_time) ?>">

                    </div>

                </div>

            </div>

        </div>


        <!-- INCIDENT CLASSIFICATION -->

        <div class="card section-card">

            <div class="card-header">

                <h5 class="section-title">

                    <i class="fa-solid fa-sitemap me-2 text-primary"></i>
                    Incident Classification

                </h5>

            </div>

            <div class="card-body">

                <div class="row g-4">

                    <div class="col-md-4">

                        <label class="form-label">
                            Group
                            <span class="required">*</span>
                        </label>

                        <select name="group_id"
                                id="group_id"
                                class="form-select"
                                required>

                            <option value="">Select Group</option>

                            <?php while ($group = $groups->fetch_assoc()): ?>

                                <option value="<?= (int)$group['id'] ?>"
                                    <?= $group_id === (int)$group['id'] ? 'selected' : '' ?>>

                                    <?= e($group['group_name']) ?>

                                </option>

                            <?php endwhile; ?>

                        </select>

                    </div>


                    <div class="col-md-4">

                        <label class="form-label">
                            Type
                            <span class="required">*</span>
                        </label>

                        <select name="type_id"
                                id="type_id"
                                class="form-select"
                                required>

                            <option value="">Select Type</option>

                        </select>

                    </div>


                    <div class="col-md-4">

                        <label class="form-label">
                            Sub Type
                            <span class="required">*</span>
                        </label>

                        <select name="subtype_id"
                                id="subtype_id"
                                class="form-select"
                                required>

                            <option value="">Select Sub Type</option>

                        </select>

                    </div>

                </div>

            </div>

        </div>


        <!-- INCIDENT LOCATION -->

        <div class="card section-card">

            <div class="card-header">

                <h5 class="section-title">

                    <i class="fa-solid fa-map-location-dot me-2 text-primary"></i>
                    Incident Location

                </h5>

            </div>

            <div class="card-body">

                <div class="row g-4">

                    <div class="col-md-6">

                        <label class="form-label">
                            Country
                        </label>

                        <input type="text"
                               name="location_country"
                               class="form-control"
                               maxlength="100"
                               value="<?= e($location_country) ?>">

                    </div>


                    <div class="col-md-6">

                        <label class="form-label">
                            District
                        </label>

                        <input type="text"
                               name="location_district"
                               class="form-control"
                               maxlength="100"
                               value="<?= e($location_district) ?>">

                    </div>


                    <div class="col-md-6">

                        <label class="form-label">
                            City / Town
                        </label>

                        <input type="text"
                               name="location_city"
                               class="form-control"
                               maxlength="100"
                               value="<?= e($location_city) ?>">

                    </div>


                    <div class="col-md-6">

                        <label class="form-label">
                            Location Name
                            <span class="required">*</span>
                        </label>

                        <input type="text"
                               name="location_name"
                               class="form-control"
                               maxlength="255"
                               required
                               value="<?= e($location_name) ?>">

                    </div>


                    <div class="col-12">

                        <label class="form-label">
                            Full Address
                        </label>

                        <textarea name="location_address"
                                  class="form-control"
                                  rows="3"><?= e($location_address) ?></textarea>

                    </div>

                </div>

            </div>

        </div>


        <!-- DESCRIPTION AND REMARKS -->

        <div class="card section-card">

            <div class="card-header">

                <h5 class="section-title">

                    <i class="fa-solid fa-align-left me-2 text-primary"></i>
                    Description & Remarks

                </h5>

            </div>

            <div class="card-body">

                <div class="mb-4">

                    <label class="form-label">
                        Incident Description
                    </label>

                    <textarea name="description"
                              class="form-control"
                              rows="4"><?= e($description) ?></textarea>

                </div>


                <div>

                    <label class="form-label">
                        Remarks
                    </label>

                    <textarea name="remarks"
                              class="form-control"
                              rows="3"><?= e($remarks) ?></textarea>

                </div>

            </div>

        </div>


        <!-- ACTION BUTTONS -->

        <div class="d-flex justify-content-between flex-wrap gap-2 mb-5">

            <a href="view.php?id=<?= (int)$incident_id ?>"
               class="btn btn-outline-secondary">

                <i class="fa-solid fa-arrow-left me-1"></i>
                Cancel

            </a>


            <button type="submit" class="btn btn-primary px-4">

                <i class="fa-solid fa-floppy-disk me-1"></i>
                Update Incident

            </button>

        </div>

    </form>

</div>


<script>

const groupSelect = document.getElementById('group_id');
const typeSelect = document.getElementById('type_id');
const subtypeSelect = document.getElementById('subtype_id');

// Existing classification values
const savedType = <?= json_encode((int)$type_id) ?>;
const savedSubtype = <?= json_encode((int)$subtype_id) ?>;

const existingTypeName = <?= json_encode(
    ((int)$type_id === (int)$incident['type_id'])
        ? ($incident['type_name'] ?? '')
        : ''
) ?>;

const existingSubtypeName = <?= json_encode(
    ((int)$subtype_id === (int)$incident['subtype_id'])
        ? ($incident['subtype_name'] ?? '')
        : ''
) ?>;


// Load Types
async function loadTypes(
    groupId,
    selectedType = '',
    fallbackTypeName = '',
    selectedSubtype = '',
    fallbackSubtypeName = ''
) {

    typeSelect.innerHTML = '<option value="">Loading...</option>';
    subtypeSelect.innerHTML = '<option value="">Select Sub Type</option>';

    if (!groupId) {
        typeSelect.innerHTML = '<option value="">Select Type</option>';
        return;
    }

    try {

        const response = await fetch(
            'get_types.php?group_id=' + encodeURIComponent(groupId)
        );

        if (!response.ok) {
            throw new Error('Unable to load types.');
        }

        const data = await response.json();

        typeSelect.innerHTML = '<option value="">Select Type</option>';

        let selectedFound = false;

        data.forEach(item => {

            const option = document.createElement('option');

            option.value = item.id;
            option.textContent = item.type_name;

            if (String(item.id) === String(selectedType)) {
                option.selected = true;
                selectedFound = true;
            }

            typeSelect.appendChild(option);

        });

        // Retain existing classification if it has been deactivated
        if (selectedType && !selectedFound && fallbackTypeName) {

            const option = document.createElement('option');

            option.value = selectedType;
            option.textContent = fallbackTypeName;
            option.selected = true;

            typeSelect.appendChild(option);

        }

        if (selectedType) {

            await loadSubtypes(
                selectedType,
                selectedSubtype,
                fallbackSubtypeName
            );

        }

    } catch (error) {

        typeSelect.innerHTML =
            '<option value="">Unable to load types</option>';

        console.error(error);

    }

}


// Load Sub Types
async function loadSubtypes(
    typeId,
    selectedSubtype = '',
    fallbackSubtypeName = ''
) {

    subtypeSelect.innerHTML = '<option value="">Loading...</option>';

    if (!typeId) {
        subtypeSelect.innerHTML = '<option value="">Select Sub Type</option>';
        return;
    }

    try {

        const response = await fetch(
            'get_subtypes.php?type_id=' + encodeURIComponent(typeId)
        );

        if (!response.ok) {
            throw new Error('Unable to load subtypes.');
        }

        const data = await response.json();

        subtypeSelect.innerHTML =
            '<option value="">Select Sub Type</option>';

        let selectedFound = false;

        data.forEach(item => {

            const option = document.createElement('option');

            option.value = item.id;
            option.textContent = item.subtype_name;

            if (String(item.id) === String(selectedSubtype)) {
                option.selected = true;
                selectedFound = true;
            }

            subtypeSelect.appendChild(option);

        });

        // Retain existing subtype if it is inactive
        if (
            selectedSubtype &&
            !selectedFound &&
            fallbackSubtypeName
        ) {

            const option = document.createElement('option');

            option.value = selectedSubtype;
            option.textContent = fallbackSubtypeName;
            option.selected = true;

            subtypeSelect.appendChild(option);

        }

    } catch (error) {

        subtypeSelect.innerHTML =
            '<option value="">Unable to load subtypes</option>';

        console.error(error);

    }

}


// Group Change
groupSelect.addEventListener('change', function () {

    loadTypes(this.value);

});


// Type Change
typeSelect.addEventListener('change', function () {

    loadSubtypes(this.value);

});


// Restore Existing Classification
if (groupSelect.value) {

    loadTypes(
        groupSelect.value,
        savedType,
        existingTypeName,
        savedSubtype,
        existingSubtypeName
    );

}

</script>

</body>
</html>

<?php
$groups_stmt->close();
?>
