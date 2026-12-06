<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$error = "";

$group_id = 0;
$type_id = 0;
$subtype_name = "";
$description = "";
$status = "Active";

/* =====================================================
   LOAD ACTIVE GROUPS
===================================================== */
$groups = [];

$group_result = $conn->query("
    SELECT id, group_name
    FROM incident_groups
    WHERE status = 'Active'
    ORDER BY group_name ASC
");

while ($row = $group_result->fetch_assoc()) {
    $groups[] = $row;
}

/* =====================================================
   LOAD ACTIVE TYPES
===================================================== */
$types_list = [];

$type_result = $conn->query("
    SELECT
        t.id,
        t.group_id,
        t.type_name
    FROM incident_types t
    INNER JOIN incident_groups g ON t.group_id = g.id
    WHERE t.status = 'Active'
      AND g.status = 'Active'
    ORDER BY t.type_name ASC
");

while ($row = $type_result->fetch_assoc()) {
    $types_list[] = $row;
}

/* =====================================================
   FORM SUBMISSION
===================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $group_id = (int)($_POST['group_id'] ?? 0);
    $type_id = (int)($_POST['type_id'] ?? 0);

    $subtype_name = trim($_POST['subtype_name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $status = $_POST['status'] ?? 'Active';

    $csrf_token = $_POST['csrf_token'] ?? '';

    if (
        !isset($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $csrf_token)
    ) {
        $error = "Invalid security token. Please try again.";
    } elseif ($group_id <= 0) {
        $error = "Please select a Group.";
    } elseif ($type_id <= 0) {
        $error = "Please select a Type.";
    } elseif ($subtype_name === '') {
        $error = "Sub Type Name is required.";
    } elseif (mb_strlen($subtype_name) > 150) {
        $error = "Sub Type Name cannot exceed 150 characters.";
    } elseif (mb_strlen($description) > 255) {
        $error = "Description cannot exceed 255 characters.";
    } elseif (!in_array($status, ['Active', 'Inactive'], true)) {
        $error = "Invalid status selected.";
    } else {

        /* Verify selected Group and Type */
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

        $check->bind_param("ii", $type_id, $group_id);
        $check->execute();

        $valid_type = $check->get_result()->num_rows > 0;
        $check->close();

        if (!$valid_type) {
            $error = "Selected Type does not belong to the selected active Group.";
        } else {

            /* Duplicate validation */
            $duplicate = $conn->prepare("
                SELECT id
                FROM incident_subtypes
                WHERE type_id = ?
                  AND LOWER(subtype_name) = LOWER(?)
                LIMIT 1
            ");

            $duplicate->bind_param("is", $type_id, $subtype_name);
            $duplicate->execute();

            $exists = $duplicate->get_result()->num_rows > 0;
            $duplicate->close();

            if ($exists) {
                $error = "This Sub Type already exists under the selected Type.";
            } else {

                $stmt = $conn->prepare("
                    INSERT INTO incident_subtypes
                    (type_id, subtype_name, description, status)
                    VALUES (?, ?, ?, ?)
                ");

                $stmt->bind_param(
                    "isss",
                    $type_id,
                    $subtype_name,
                    $description,
                    $status
                );

                if ($stmt->execute()) {
                    $stmt->close();

                    header("Location: index.php?created=1");
                    exit();
                } else {
                    $error = "Database error: " . $stmt->error;
                    $stmt->close();
                }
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

    <title>Add Incident Sub Type | FDMS</title>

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
                <i class="fa-solid fa-plus-circle me-2"></i>
                Add Incident Sub Type
            </h3>

            <p class="text-muted mb-0">
                Create a new incident sub classification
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

        <?php if (empty($groups)): ?>

            <div class="alert alert-warning">
                No active Groups available. Please create or activate a Group first.
            </div>

        <?php elseif (empty($types_list)): ?>

            <div class="alert alert-warning">
                No active Types available. Please create or activate a Type first.
            </div>

        <?php else: ?>

            <form method="POST">

                <input type="hidden" name="csrf_token"
                       value="<?= e($_SESSION['csrf_token']) ?>">

                <div class="row g-3">

                    <div class="col-md-6">

                        <label class="form-label">
                            Group <span class="text-danger">*</span>
                        </label>

                        <select name="group_id" id="group_id" class="form-select" required>

                            <option value="">Select Group</option>

                            <?php foreach ($groups as $group): ?>

                                <option
                                    value="<?= (int)$group['id'] ?>"
                                    <?= $group_id == $group['id'] ? 'selected' : '' ?>
                                >
                                    <?= e($group['group_name']) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="col-md-6">

                        <label class="form-label">
                            Type <span class="text-danger">*</span>
                        </label>

                        <select name="type_id" id="type_id" class="form-select" required>

                            <option value="">Select Type</option>

                        </select>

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
                            placeholder="Enter Sub Type Name"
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
                            placeholder="Enter Description"
                        ><?= e($description) ?></textarea>

                    </div>

                </div>

                <hr class="my-4">

                <div class="d-flex gap-2">

                    <button type="submit" class="btn btn-primary">
                        <i class="fa-solid fa-save me-1"></i>
                        Save Sub Type
                    </button>

                    <a href="index.php" class="btn btn-secondary">
                        Cancel
                    </a>

                </div>

            </form>

        <?php endif; ?>

    </div>

</div>

<script>
const types = <?= json_encode($types_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

const groupSelect = document.getElementById('group_id');
const typeSelect = document.getElementById('type_id');

const previouslySelectedType = <?= (int)$type_id ?>;

function loadTypes(selectedType = 0) {

    const selectedGroup = parseInt(groupSelect.value || 0);

    typeSelect.innerHTML = '<option value="">Select Type</option>';

    types.forEach(function(type) {

        if (parseInt(type.group_id) === selectedGroup) {

            const option = document.createElement('option');

            option.value = type.id;
            option.textContent = type.type_name;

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

loadTypes(previouslySelectedType);
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>

<?php
$conn->close();
?>