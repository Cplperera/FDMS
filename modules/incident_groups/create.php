<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$group_name = '';
$description = '';
$status = 'Active';
$error = '';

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
            LIMIT 1
        ");

        $check->bind_param("s", $group_name);
        $check->execute();

        $exists = $check->get_result()->num_rows > 0;
        $check->close();

        if ($exists) {
            $error = "This group name already exists.";
        } else {

            $stmt = $conn->prepare("
                INSERT INTO incident_groups
                    (group_name, description, status)
                VALUES (?, ?, ?)
            ");

            $stmt->bind_param(
                "sss",
                $group_name,
                $description,
                $status
            );

            if ($stmt->execute()) {
                $stmt->close();

                header("Location: index.php?created=1");
                exit();
            }

            if ($stmt->errno === 1062) {
                $error = "This group name already exists.";
            } else {
                $error = "Unable to create group. Please try again.";
                error_log("FDMS Group Create Error: " . $stmt->error);
            }

            $stmt->close();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>FDMS | Add Incident Group</title>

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
            <i class="fa-solid fa-layer-group me-2"></i>
            Add Incident Group
        </h3>

        <p class="text-muted mb-0">
            Create a new incident classification group.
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

            <div class="mb-3">

                <label class="form-label">
                    Group Name <span class="text-danger">*</span>
                </label>

                <input type="text"
                       name="group_name"
                       class="form-control"
                       maxlength="150"
                       value="<?= h($group_name) ?>"
                       placeholder="Enter group name"
                       required>

            </div>

            <div class="mb-3">

                <label class="form-label">Description</label>

                <textarea name="description"
                          class="form-control"
                          rows="4"
                          maxlength="255"
                          placeholder="Enter description"><?= h($description) ?></textarea>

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
                    Save Group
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