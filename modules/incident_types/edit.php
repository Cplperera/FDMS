<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$type_id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

if ($type_id <= 0) {
    header("Location: index.php");
    exit();
}

/* =====================================================
   FETCH TYPE
===================================================== */

$stmt = $conn->prepare("
    SELECT
        t.id,
        t.group_id,
        t.type_name,
        t.description,
        t.status,
        g.group_name,
        g.status AS group_status
    FROM incident_types t
    INNER JOIN incident_groups g ON t.group_id = g.id
    WHERE t.id = ?
    LIMIT 1
");

$stmt->bind_param("i", $type_id);
$stmt->execute();

$type = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$type) {
    header("Location: index.php?not_found=1");
    exit();
}

/* =====================================================
   CHECK EXISTING RELATIONSHIPS

   Do not allow changing the parent group if this
   type is already used by subtypes or incidents.
===================================================== */

$relation_check = $conn->prepare("
    SELECT
        (
            SELECT COUNT(*)
            FROM incident_subtypes
            WHERE type_id = ?
        ) AS subtype_count,
        (
            SELECT COUNT(*)
            FROM event_incidents
            WHERE type_id = ?
        ) AS incident_count
");

$relation_check->bind_param("ii", $type_id, $type_id);
$relation_check->execute();

$relations = $relation_check->get_result()->fetch_assoc();
$relation_check->close();

$has_relationships =
    ((int)$relations['subtype_count'] > 0 ||
     (int)$relations['incident_count'] > 0);

/* =====================================================
   FORM VALUES
===================================================== */

$group_id = (int)$type['group_id'];
$type_name = $type['type_name'];
$description = $type['description'] ?? '';
$status = $type['status'];

$error = '';

/* =====================================================
   LOAD AVAILABLE GROUPS

   Current group is included even if inactive.
   Other groups must be active.
===================================================== */

$groups = [];

$group_stmt = $conn->prepare("
    SELECT id, group_name, status
    FROM incident_groups
    WHERE status = 'Active'
       OR id = ?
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
   UPDATE TYPE
===================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        die("Invalid request.");
    }

    $type_name = trim($_POST['type_name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $status = $_POST['status'] ?? 'Active';

    $requested_group_id = (int)($_POST['group_id'] ?? 0);

    if ($has_relationships) {

        // Keep the original group when linked records exist.
        $group_id = (int)$type['group_id'];

    } else {

        $group_id = $requested_group_id;

    }

    if ($group_id <= 0) {
        $error = "Please select a group.";
    } elseif ($type_name === '') {
        $error = "Please enter a type name.";
    } elseif (strlen($type_name) > 150) {
        $error = "Type name cannot exceed 150 characters.";
    } elseif (strlen($description) > 255) {
        $error = "Description cannot exceed 255 characters.";
    } elseif (!in_array($status, ['Active', 'Inactive'], true)) {
        $error = "Invalid status selected.";
    } else {

        /* Validate selected group */

        if ($has_relationships) {

            $valid_group = true;

        } else {

            $group_check = $conn->prepare("
                SELECT id
                FROM incident_groups
                WHERE id = ?
                  AND status = 'Active'
                LIMIT 1
            ");

            $group_check->bind_param("i", $group_id);
            $group_check->execute();

            $valid_group = $group_check->get_result()->num_rows > 0;

            $group_check->close();

        }

        if (!$valid_group) {

            $error = "Selected group is not available. Please select an active group.";

        } else {

            /* Check duplicate type within same group */

            $check = $conn->prepare("
                SELECT id
                FROM incident_types
                WHERE group_id = ?
                  AND type_name = ?
                  AND id <> ?
                LIMIT 1
            ");

            $check->bind_param(
                "isi",
                $group_id,
                $type_name,
                $type_id
            );

            $check->execute();

            $exists = $check->get_result()->num_rows > 0;

            $check->close();

            if ($exists) {

                $error = "Another type already uses this name under the selected group.";

            } else {

                $update = $conn->prepare("
                    UPDATE incident_types
                    SET group_id = ?,
                        type_name = ?,
                        description = ?,
                        status = ?
                    WHERE id = ?
                ");

                $update->bind_param(
                    "isssi",
                    $group_id,
                    $type_name,
                    $description,
                    $status,
                    $type_id
                );

                if ($update->execute()) {

                    $update->close();

                    header("Location: index.php?updated=1");
                    exit();

                } else {

                    if ($update->errno === 1062) {

                        $error = "Another type already uses this name.";

                    } else {

                        $error = "Unable to update type. Please try again.";

                        error_log(
                            "FDMS Type Update Error: " . $update->error
                        );

                    }

                    $update->close();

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

    <title>FDMS | Edit Incident Type</title>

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
            max-width: 850px;
        }

        .form-label {
            font-weight: 600;
            color: #263b5c;
        }

    </style>

</head>

<body>

<div class="container-fluid px-4 py-4">

    <!-- PAGE HEADER -->

    <div class="mb-4">

        <h3 class="page-title">
            <i class="fa-solid fa-pen-to-square me-2"></i>
            Edit Incident Type
        </h3>

        <p class="text-muted mb-0">
            Update incident type information.
        </p>

    </div>

    <div class="main-card">

        <?php if ($error !== ''): ?>

            <div class="alert alert-danger">

                <i class="fa-solid fa-circle-exclamation me-2"></i>

                <?= h($error) ?>

            </div>

        <?php endif; ?>

        <?php if ($has_relationships): ?>

            <div class="alert alert-info">

                <i class="fa-solid fa-info-circle me-2"></i>

                This type is already linked to existing records.
                Its Group cannot be changed, but you can update its name,
                description and status.

            </div>

        <?php endif; ?>

        <form method="POST">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h($_SESSION['csrf_token']) ?>">

            <input type="hidden"
                   name="id"
                   value="<?= $type_id ?>">

            <!-- GROUP -->

            <div class="mb-3">

                <label class="form-label">
                    Incident Group <span class="text-danger">*</span>
                </label>

                <?php if ($has_relationships): ?>

                    <input type="hidden"
                           name="group_id"
                           value="<?= $group_id ?>">

                    <input type="text"
                           class="form-control"
                           value="<?= h($type['group_name']) ?>"
                           disabled>

                <?php else: ?>

                    <select name="group_id" class="form-select" required>

                        <option value="">Select Group</option>

                        <?php foreach ($groups as $group): ?>

                            <option value="<?= (int)$group['id'] ?>"
                                <?= $group_id === (int)$group['id'] ? 'selected' : '' ?>>

                                <?= h($group['group_name']) ?>

                                <?= $group['status'] === 'Inactive' ? ' (Inactive - Current Group)' : '' ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                <?php endif; ?>

            </div>

            <!-- TYPE NAME -->

            <div class="mb-3">

                <label class="form-label">
                    Type Name <span class="text-danger">*</span>
                </label>

                <input type="text"
                       name="type_name"
                       class="form-control"
                       maxlength="150"
                       value="<?= h($type_name) ?>"
                       placeholder="Enter type name"
                       required>

            </div>

            <!-- DESCRIPTION -->

            <div class="mb-3">

                <label class="form-label">Description</label>

                <textarea name="description"
                          class="form-control"
                          rows="4"
                          maxlength="255"><?= h($description) ?></textarea>

            </div>

            <!-- STATUS -->

            <div class="mb-4">

                <label class="form-label">Status</label>

                <select name="status" class="form-select">

                    <option value="Active"
                        <?= $status === 'Active' ? 'selected' : '' ?>>
                        Active
                    </option>

                    <option value="Inactive"
                        <?= $status === 'Inactive' ? 'selected' : '' ?>>
                        Inactive
                    </option>

                </select>

            </div>

            <!-- BUTTONS -->

            <div class="d-flex gap-2">

                <button type="submit" class="btn btn-primary">

                    <i class="fa-solid fa-save me-2"></i>
                    Update Type

                </button>

                <a href="index.php" class="btn btn-light border">

                    <i class="fa-solid fa-arrow-left me-2"></i>
                    Back

                </a>

            </div>

        </form>

    </div>

</div>

</body>
</html>