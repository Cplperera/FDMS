<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$group_id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

if ($group_id <= 0) {
    header("Location: index.php");
    exit();
}

/* =====================================================
   FETCH GROUP
===================================================== */

$stmt = $conn->prepare("
    SELECT id, group_name, description, status
    FROM incident_groups
    WHERE id = ?
    LIMIT 1
");

$stmt->bind_param("i", $group_id);
$stmt->execute();

$group = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$group) {
    header("Location: index.php?not_found=1");
    exit();
}

$group_name = $group['group_name'];
$description = $group['description'] ?? '';
$status = $group['status'];
$error = '';

/* =====================================================
   UPDATE GROUP
===================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        die("Invalid request.");
    }

    $group_name = trim($_POST['group_name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $status = $_POST['status'] ?? 'Active';

    if ($group_name === '') {
        $error = "Please enter a group name.";
    } elseif (strlen($group_name) > 150) {
        $error = "Group name cannot exceed 150 characters.";
    } elseif (strlen($description) > 255) {
        $error = "Description cannot exceed 255 characters.";
    } elseif (!in_array($status, ['Active', 'Inactive'], true)) {
        $error = "Invalid status selected.";
    } else {

        $check = $conn->prepare("
            SELECT id
            FROM incident_groups
            WHERE group_name = ?
              AND id <> ?
            LIMIT 1
        ");

        $check->bind_param("si", $group_name, $group_id);
        $check->execute();

        $exists = $check->get_result()->num_rows > 0;
        $check->close();

        if ($exists) {
            $error = "Another group already uses this name.";
        } else {

            $update = $conn->prepare("
                UPDATE incident_groups
                SET group_name = ?,
                    description = ?,
                    status = ?
                WHERE id = ?
            ");

            $update->bind_param(
                "sssi",
                $group_name,
                $description,
                $status,
                $group_id
            );

            if ($update->execute()) {
                $update->close();

                header("Location: index.php?updated=1");
                exit();
            }

            if ($update->errno === 1062) {
                $error = "Another group already uses this name.";
            } else {
                $error = "Unable to update group. Please try again.";
                error_log("FDMS Group Update Error: " . $update->error);
            }

            $update->close();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>FDMS | Edit Incident Group</title>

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
            Edit Incident Group
        </h3>

        <p class="text-muted mb-0">
            Update incident group information.
        </p>

    </div>

    <div class="main-card">

        <?php if ($error !== ''): ?>

            <div class="alert alert-danger">
                <i class="fa-solid fa-circle-exclamation me-2"></i>
                <?= h($error) ?>
            </div>

        <?php endif; ?>

        <form method="POST">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h($_SESSION['csrf_token']) ?>">

            <input type="hidden"
                   name="id"
                   value="<?= $group_id ?>">

            <div class="mb-3">

                <label class="form-label">
                    Group Name <span class="text-danger">*</span>
                </label>

                <input type="text"
                       name="group_name"
                       class="form-control"
                       maxlength="150"
                       value="<?= h($group_name) ?>"
                       required>

            </div>

            <div class="mb-3">

                <label class="form-label">Description</label>

                <textarea name="description"
                          class="form-control"
                          rows="4"
                          maxlength="255"><?= h($description) ?></textarea>

            </div>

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

            <div class="d-flex gap-2">

                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-save me-2"></i>
                    Update Group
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