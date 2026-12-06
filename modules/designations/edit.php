<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$designation_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$designation_id || $designation_id < 1) {
    header("Location: index.php");
    exit();
}

$errors = [];

/* Fetch designation */
$stmt = $conn->prepare("
    SELECT *
    FROM designations
    WHERE id = ?
    LIMIT 1
");
$stmt->bind_param("i", $designation_id);
$stmt->execute();

$result = $stmt->get_result();
$designation = $result->fetch_assoc();
$stmt->close();

if (!$designation) {
    header("Location: index.php?not_found=1");
    exit();
}

/* Default values */
$designation_name = $designation['designation_name'];
$description = $designation['description'] ?? '';
$status = $designation['status'];

/* Update designation */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $designation_name = trim($_POST['designation_name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $status = $_POST['status'] ?? 'Active';

    /* CSRF validation */
    if (
        empty($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        $errors[] = "Invalid security token. Please refresh the page and try again.";
    }

    /* Validation */
    if ($designation_name === '') {
        $errors[] = "Designation name is required.";
    } elseif (mb_strlen($designation_name) > 150) {
        $errors[] = "Designation name cannot exceed 150 characters.";
    }

    if (!in_array($status, ['Active', 'Inactive'], true)) {
        $errors[] = "Invalid status selected.";
    }

    /* Duplicate validation */
    if (empty($errors)) {

        $check = $conn->prepare("
            SELECT id
            FROM designations
            WHERE designation_name = ?
            AND id != ?
            LIMIT 1
        ");

        $check->bind_param("si", $designation_name, $designation_id);
        $check->execute();

        if ($check->get_result()->num_rows > 0) {
            $errors[] = "This designation already exists.";
        }

        $check->close();
    }

    /* Update database */
    if (empty($errors)) {

        $stmt = $conn->prepare("
            UPDATE designations
            SET
                designation_name = ?,
                description = ?,
                status = ?
            WHERE id = ?
        ");

        $stmt->bind_param(
            "sssi",
            $designation_name,
            $description,
            $status,
            $designation_id
        );

        if ($stmt->execute()) {
            $stmt->close();

            header("Location: index.php?updated=1");
            exit();

        } else {
            $errors[] = "Unable to update designation. Please try again.";
            error_log("Designation Update Error: " . $stmt->error);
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

    <title>Edit Designation | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>
        body {
            background: #f4f7fe;
            color: #2b3674;
            font-family: Arial, sans-serif;
        }

        .page-container {
            max-width: 850px;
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
            background: #ffffff;
            border-radius: 15px;
            padding: 30px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.04);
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
    </style>
</head>

<body>

<div class="page-container">

    <div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-3">

        <div>
            <h3>
                <i class="fa-solid fa-pen-to-square me-2"></i>
                Edit Designation
            </h3>

            <p class="text-muted mb-0">
                Update designation information.
            </p>
        </div>

        <a href="index.php" class="btn btn-secondary">
            <i class="fa-solid fa-arrow-left me-2"></i>
            Back to Designations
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

        <form method="POST" action="">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >

            <div class="mb-4">

                <label class="form-label">
                    Designation Name <span class="required">*</span>
                </label>

                <input
                    type="text"
                    name="designation_name"
                    class="form-control"
                    maxlength="150"
                    value="<?= e($designation_name) ?>"
                    placeholder="Enter designation name"
                    required
                >

            </div>

            <div class="mb-4">

                <label class="form-label">
                    Description
                </label>

                <textarea
                    name="description"
                    class="form-control"
                    rows="4"
                    placeholder="Enter designation description"
                ><?= e($description) ?></textarea>

            </div>

            <div class="mb-4">

                <label class="form-label">
                    Status <span class="required">*</span>
                </label>

                <select name="status" class="form-select" required>

                    <option value="Active"
                        <?= $status === 'Active' ? 'selected' : '' ?>>
                        Active
                    </option>

                    <option value="Inactive"
                        <?= $status === 'Inactive' ? 'selected' : '' ?>>
                        Inactive
                    </option>

                </select>

                <small class="text-muted">
                    Inactive designations will not be available for new appointments.
                </small>

            </div>

            <hr>

            <div class="d-flex justify-content-end gap-2">

                <a href="index.php" class="btn btn-secondary">
                    Cancel
                </a>

                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-floppy-disk me-2"></i>
                    Update Designation
                </button>

            </div>

        </form>

    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>