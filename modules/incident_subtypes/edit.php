<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$error = "";

$subtype_id = (int)($_GET['id'] ?? $_POST['subtype_id'] ?? 0);

if ($subtype_id <= 0) {
    header("Location: index.php");
    exit();
}

/* =====================================================
   LOAD SUB TYPE
===================================================== */
$stmt = $conn->prepare("
    SELECT
        s.id,
        s.type_id,
        s.subtype_name,
        s.description,
        s.status,
        t.group_id,
        t.type_name,
        g.group_name
    FROM incident_subtypes s
    INNER JOIN incident_types t ON s.type_id = t.id
    INNER JOIN incident_groups g ON t.group_id = g.id
    WHERE s.id = ?
    LIMIT 1
");

$stmt->bind_param("i", $subtype_id);
$stmt->execute();

$subtype = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$subtype) {
    header("Location: index.php?not_found=1");
    exit();
}

/* =====================================================
   CHECK WHETHER SUB TYPE IS USED BY INCIDENTS
===================================================== */
$usage_stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM event_incidents
    WHERE subtype_id = ?
");

$usage_stmt->bind_param("i", $subtype_id);
$usage_stmt->execute();

$usage_count = (int)$usage_stmt->get_result()->fetch_assoc()['total'];

$usage_stmt->close();

$is_used = ($usage_count > 0);

/* =====================================================
   FORM VALUES
===================================================== */
$group_id = (int)$subtype['group_id'];
$type_id = (int)$subtype['type_id'];

$subtype_name = $subtype['subtype_name'];
$description = $subtype['description'];
$status = $subtype['status'];

/* =====================================================
   LOAD GROUPS
   Include current group even if inactive.
===================================================== */
$groups = [];

$group_stmt = $conn->prepare("
    SELECT id, group_name, status
    FROM incident_groups
    WHERE status = 'Active' OR id = ?
    ORDER BY group_name ASC
");

$group_stmt->bind_param("i", $group_id);
$group_stmt->execute();

$group_result = $group_stmt->get_result();

while ($row = $group_result->fetch_assoc()) {
    $groups[] = $row;
}

$group_stmt->close();

/* =====================================================
   LOAD TYPES
   Include current Type even if inactive.
===================================================== */
$types_list = [];

$type_stmt = $conn->prepare("
    SELECT
        t.id,
        t.group_id,
        t.type_name,
        t.status,
        g.status AS group_status
    FROM incident_types t
    INNER JOIN incident_groups g ON t.group_id = g.id
    WHERE
        (
            t.status = 'Active'
            AND g.status = 'Active'
        )
        OR t.id = ?
    ORDER BY t.type_name ASC
");

$type_stmt->bind_param("i", $type_id);
$type_stmt->execute();

$type_result = $type_stmt->get_result();

while ($row = $type_result->fetch_assoc()) {
    $types_list[] = $row;
}

$type_stmt->close();

/* =====================================================
   FORM SUBMISSION
===================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $posted_group_id = (int)($_POST['group_id'] ?? 0);
    $posted_type_id = (int)($_POST['type_id'] ?? 0);

    $subtype_name = trim($_POST['subtype_name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $status = $_POST['status'] ?? 'Active';

    $csrf_token = $_POST['csrf_token'] ?? '';

    if (
        !isset($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $csrf_token)
    ) {
        $error = "Invalid security token. Please try again.";
    } elseif ($subtype_name === '') {
        $error = "Sub Type Name is required.";
    } elseif (mb_strlen($subtype_name) > 150) {
        $error = "Sub Type Name cannot exceed 150 characters.";
    } elseif (mb_strlen($description) > 255) {
        $error = "Description cannot exceed 255 characters.";
    } elseif (!in_array($status, ['Active', 'Inactive'], true)) {
        $error = "Invalid status selected.";
    } else {

        /*
         * If the Sub Type is already used by an incident,
         * do not allow changing its parent Type.
         */
        if ($is_used) {

            $posted_group_id = (int)$subtype['group_id'];
            $posted_type_id = (int)$subtype['type_id'];

        } else {

            if ($posted_group_id <= 0 || $posted_type_id <= 0) {

                $error = "Please select a Group and Type.";

            } else {

                $check = $conn->prepare("
                    SELECT t.id
                    FROM incident_types t
                    INNER JOIN incident_groups g ON t.group_id = g.id
                    WHERE t.id = ?
                      AND t.group_id = ?
                      AND t.status = 'Active'
                      AND g.status = 'Active'
                    LIMIT 1
                ");

                $check->bind_param(
                    "ii",
                    $posted_type_id,
                    $posted_group_id
                );

                $check->execute();

                $valid_type = $check->get_result()->num_rows > 0;

                $check->close();

                if (!$valid_type) {
                    $error = "Selected Type does not belong to the selected active Group.";
                }
            }
        }

        if ($error === "") {

            /* Duplicate validation */
            $duplicate = $conn->prepare("
                SELECT id
                FROM incident_subtypes
                WHERE type_id = ?
                  AND LOWER(subtype_name) = LOWER(?)
                  AND id <> ?
                LIMIT 1
            ");

            $duplicate->bind_param(
                "isi",
                $posted_type_id,
                $subtype_name,
                $subtype_id
            );

            $duplicate->execute();

            $exists = $duplicate->get_result()->num_rows > 0;

            $duplicate->close();

            if ($exists) {

                $error = "This Sub Type already exists under the selected Type.";

            } else {

                $update = $conn->prepare("
                    UPDATE incident_subtypes
                    SET
                        type_id = ?,
                        subtype_name = ?,
                        description = ?,
                        status = ?
                    WHERE id = ?
                ");

                $update->bind_param(
                    "isssi",
                    $posted_type_id,
                    $subtype_name,
                    $description,
                    $status,
                    $subtype_id
                );

                if ($update->execute()) {

                    $update->close();

                    header("Location: index.php?updated=1");
                    exit();

                } else {

                    $error = "Database error: " . $update->error;
                    $update->close();
                }
            }
        }
    }

    /*
     * Update form selection values after POST.
     */
    $group_id = $posted_group_id;
    $type_id = $posted_type_id;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Edit Incident Sub Type | FDMS</title>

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

        .form-label {
            font-weight: 600;
            color: #263b5c;
        }
    </style>
</head>

<body>

<div class="container-fluid px-4 py-4">

    <div class="d-flex justify-content-between align-items-center mb-4">

        <div>
            <h3 class="page-title mb-1">
                <i class="fa-solid fa-pen-to-square me-2"></i>
                Edit Incident Sub Type
            </h3>

            <p class="text-muted mb-0">
                Update incident sub classification details
            </p>
        </div>

        <a href="index.php" class="btn btn-outline-secondary">
            <i class="fa-solid fa-arrow-left me-1"></i>
            Back
        </a>

    </div>

    <div class="main-card">

        <?php if ($error): ?>
            <div class="alert alert-danger">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <?php if ($is_used): ?>

            <div class="alert alert-info">
                <i class="fa-solid fa-circle-info me-1"></i>

                This Sub Type is currently linked to
                <strong><?= $usage_count ?></strong>
                incident(s). Its Group and Type cannot be changed,
                but the other details can be updated.
            </div>

        <?php endif; ?>

        <form method="POST">

            <input type="hidden" name="csrf_token"
                   value="<?= e($_SESSION['csrf_token']) ?>">

            <input type="hidden" name="subtype_id"
                   value="<?= $subtype_id ?>">

            <div class="row g-3">

                <div class="col-md-6">

                    <label class="form-label">
                        Group <span class="text-danger">*</span>
                    </label>

                    <select
                        name="group_id"
                        id="group_id"
                        class="form-select"
                        <?= $is_used ? 'disabled' : '' ?>
                        required
                    >

                        <?php foreach ($groups as $group): ?>

                            <option
                                value="<?= (int)$group['id'] ?>"
                                <?= $group_id == $group['id'] ? 'selected' : '' ?>
                            >
                                <?= e($group['group_name']) ?>
                                <?= $group['status'] === 'Inactive' ? ' (Inactive - Existing)' : '' ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                    <?php if ($is_used): ?>
                        <input type="hidden" name="group_id" value="<?= (int)$subtype['group_id'] ?>">
                    <?php endif; ?>

                </div>

                <div class="col-md-6">

                    <label class="form-label">
                        Type <span class="text-danger">*</span>
                    </label>

                    <select
                        name="type_id"
                        id="type_id"
                        class="form-select"
                        <?= $is_used ? 'disabled' : '' ?>
                        required
                    >

                        <option value="">Select Type</option>

                    </select>

                    <?php if ($is_used): ?>
                        <input type="hidden" name="type_id" value="<?= (int)$subtype['type_id'] ?>">
                    <?php endif; ?>

                </div>

                <div class="col-md-6">

                    <label class="form-label">
                        Sub Type Name <span class="text-danger">*</span>
                    </label>

                    <input
                        type="text"
                        name="subtype_name"
                        class="form-control"
                        maxlength="150"
                        value="<?= e($subtype_name) ?>"
                        required
                    >

                </div>

                <div class="col-md-6">

                    <label class="form-label">Status</label>

                    <select name="status" class="form-select">

                        <option value="Active" <?= $status === 'Active' ? 'selected' : '' ?>>
                            Active
                        </option>

                        <option value="Inactive" <?= $status === 'Inactive' ? 'selected' : '' ?>>
                            Inactive
                        </option>

                    </select>

                </div>

                <div class="col-12">

                    <label class="form-label">Description</label>

                    <textarea
                        name="description"
                        class="form-control"
                        rows="3"
                        maxlength="255"
                    ><?= e($description) ?></textarea>

                </div>

            </div>

            <hr class="my-4">

            <div class="d-flex gap-2">

                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-save me-1"></i>
                    Update Sub Type
                </button>

                <a href="index.php" class="btn btn-secondary">
                    Cancel
                </a>

            </div>

        </form>

    </div>

</div>

<script>
const types = <?= json_encode($types_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

const groupSelect = document.getElementById('group_id');
const typeSelect = document.getElementById('type_id');

const selectedTypeId = <?= (int)$type_id ?>;

function loadTypes(selectedType = 0) {

    const selectedGroup = parseInt(groupSelect.value || 0);

    typeSelect.innerHTML = '<option value="">Select Type</option>';

    types.forEach(function(type) {

        if (parseInt(type.group_id) === selectedGroup) {

            const option = document.createElement('option');

            option.value = type.id;

            option.textContent =
                type.type_name +
                (type.status === 'Inactive' ? ' (Inactive - Existing)' : '');

            if (parseInt(type.id) === parseInt(selectedType)) {
                option.selected = true;
            }

            typeSelect.appendChild(option);
        }

    });
}

groupSelect.addEventListener('change', function() {
    loadTypes(0);
});

loadTypes(selectedTypeId);
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>

<?php
$conn->close();
?>