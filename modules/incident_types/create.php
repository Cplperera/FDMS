<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$group_id = 0;
$type_name = '';
$description = '';
$status = 'Active';
$error = '';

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

if ($group_result) {
    while ($row = $group_result->fetch_assoc()) {
        $groups[] = $row;
    }
}

/* =====================================================
   SAVE TYPE
===================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        die("Invalid request.");
    }

    $group_id = (int)($_POST['group_id'] ?? 0);
    $type_name = trim($_POST['type_name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $status = $_POST['status'] ?? 'Active';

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

        if (!$valid_group) {
            $error = "Selected group is not available. Please select an active group.";
        } else {

            /* Check duplicate type within same group */

            $check = $conn->prepare("
                SELECT id
                FROM incident_types
                WHERE group_id = ?
                  AND type_name = ?
                LIMIT 1
            ");

            $check->bind_param("is", $group_id, $type_name);
            $check->execute();

            $exists = $check->get_result()->num_rows > 0;
            $check->close();

            if ($exists) {
                $error = "This type already exists under the selected group.";
            } else {

                $stmt = $conn->prepare("
                    INSERT INTO incident_types
                        (group_id, type_name, description, status)
                    VALUES (?, ?, ?, ?)
                ");

                $stmt->bind_param(
                    "isss",
                    $group_id,
                    $type_name,
                    $description,
                    $status
                );

                if ($stmt->execute()) {

                    $stmt->close();

                    header("Location: index.php?created=1");
                    exit();

                } else {

                    if ($stmt->errno === 1062) {
                        $error = "This type already exists.";
                    } else {
                        $error = "Unable to create type. Please try again.";
                        error_log("FDMS Type Create Error: " . $stmt->error);
                    }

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

    <title>FDMS | Add Incident Type</title>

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
            <i class="fa-solid fa-list-ul me-2"></i>
            Add Incident Type
        </h3>

        <p class="text-muted mb-0">
            Create a new type under an incident group.
        </p>

    </div>

    <div class="main-card">

        <?php if ($error !== ''): ?>

            <div class="alert alert-danger">
                <i class="fa-solid fa-circle-exclamation me-2"></i>
                <?= h($error) ?>
            </div>

        <?php endif; ?>

        <?php if (count($groups) === 0): ?>

            <div class="alert alert-warning">

                No active incident groups are available.

                Please create or activate an Incident Group first.

                <br>

                <a href="../incident_groups/index.php"
                   class="btn btn-sm btn-outline-primary mt-3">

                    Manage Incident Groups

                </a>

            </div>

        <?php else: ?>

            <form method="POST">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= h($_SESSION['csrf_token']) ?>">

                <!-- GROUP -->

                <div class="mb-3">

                    <label class="form-label">
                        Incident Group <span class="text-danger">*</span>
                    </label>

                    <select name="group_id" class="form-select" required>

                        <option value="">Select Group</option>

                        <?php foreach ($groups as $group): ?>

                            <option value="<?= (int)$group['id'] ?>"
                                <?= $group_id === (int)$group['id'] ? 'selected' : '' ?>>

                                <?= h($group['group_name']) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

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
                              maxlength="255"
                              placeholder="Enter description"><?= h($description) ?></textarea>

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
                        Save Type

                    </button>

                    <a href="index.php" class="btn btn-light border">

                        <i class="fa-solid fa-arrow-left me-2"></i>
                        Back

                    </a>

                </div>

            </form>

        <?php endif; ?>

    </div>

</div>

</body>
</html>