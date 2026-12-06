
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$errors = [];

$form = [
    'designation_name' => '',
    'description' => '',
    'status' => 'Active'
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // CSRF validation
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        $errors[] = "Invalid form submission. Please refresh the page.";
    }

    $form['designation_name'] = trim($_POST['designation_name'] ?? '');
    $form['description'] = trim($_POST['description'] ?? '');
    $form['status'] = trim($_POST['status'] ?? '');

    // Validation
    if ($form['designation_name'] === '') {
        $errors[] = "Designation name is required.";
    }

    if (mb_strlen($form['designation_name']) > 150) {
        $errors[] = "Designation name cannot exceed 150 characters.";
    }

    if (!in_array($form['status'], ['Active', 'Inactive'], true)) {
        $errors[] = "Invalid designation status.";
    }

    // Duplicate validation
    if (empty($errors)) {

        $check_stmt = $conn->prepare("
            SELECT id
            FROM designations
            WHERE designation_name = ?
            LIMIT 1
        ");

        $check_stmt->bind_param(
            "s",
            $form['designation_name']
        );

        $check_stmt->execute();

        if ($check_stmt->get_result()->num_rows > 0) {
            $errors[] = "This designation already exists.";
        }

        $check_stmt->close();
    }

    // Insert
    if (empty($errors)) {

        $description = $form['description'] !== ''
            ? $form['description']
            : null;

        $created_by = (int)$_SESSION['user_id'];

        $stmt = $conn->prepare("
            INSERT INTO designations (
                designation_name,
                description,
                status,
                created_by
            ) VALUES (?, ?, ?, ?)
        ");

        $stmt->bind_param(
            "sssi",
            $form['designation_name'],
            $description,
            $form['status'],
            $created_by
        );

        if ($stmt->execute()) {
            $stmt->close();

            header("Location: index.php?created=1");
            exit();

        } else {
            error_log("Designation registration error: " . $stmt->error);

            if ($stmt->errno == 1062) {
                $errors[] = "This designation already exists.";
            } else {
                $errors[] = "Designation registration failed. Please try again.";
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

<title>Add Designation | FDMS</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">

<style>
body {
    background: #f4f7fe;
    font-family: Arial, sans-serif;
    color: #2b3674;
}
.page-container {
    max-width: 850px;
    margin: 35px auto;
    padding: 0 15px;
}
.page-header {
    margin-bottom: 25px;
}
.page-header h3 {
    font-weight: 700;
}
.form-card {
    background: #fff;
    border-radius: 15px;
    padding: 30px;
    box-shadow: 0 4px 15px rgba(0,0,0,.05);
}
.section-title {
    font-size: 16px;
    font-weight: 700;
    color: #4318ff;
    border-bottom: 1px solid #eee;
    padding-bottom: 12px;
    margin-bottom: 20px;
}
.form-label {
    font-weight: 600;
}
.form-control, .form-select {
    border-radius: 8px;
    padding: 11px 13px;
    border-color: #dce1ef;
}
.form-control:focus, .form-select:focus {
    border-color: #4318ff;
    box-shadow: 0 0 0 .2rem rgba(67,24,255,.10);
}
.btn-primary {
    background: #4318ff;
    border-color: #4318ff;
    border-radius: 8px;
    padding: 10px 22px;
}
.btn-primary:hover {
    background: #3210cc;
    border-color: #3210cc;
}
.btn-secondary {
    border-radius: 8px;
    padding: 10px 22px;
}
.required {
    color: #dc3545;
}
.info-box {
    background: #f8f9ff;
    border: 1px solid #e8eaff;
    padding: 14px;
    border-radius: 9px;
    margin-bottom: 25px;
}
</style>
</head>

<body>

<div class="page-container">

    <div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-3">

        <div>
            <h3>
                <i class="fa-solid fa-plus-circle me-2"></i>
                Add Designation
            </h3>

            <p class="text-muted mb-0">
                Register a new designation for foreign representatives.
            </p>
        </div>

        <a href="index.php" class="btn btn-secondary">
            <i class="fa-solid fa-arrow-left me-2"></i>
            Back to Designations
        </a>

    </div>

    <div class="form-card">

        <div class="info-box">
            <i class="fa-solid fa-circle-info text-primary me-2"></i>
            New designations added here will become available in the
            Appointment Registration dropdown when their status is Active.
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger alert-dismissible fade show">

                <strong>Please correct the following:</strong>

                <ul class="mb-0 mt-2">
                    <?php foreach ($errors as $error): ?>
                        <li><?= e($error) ?></li>
                    <?php endforeach; ?>
                </ul>

                <button type="button"
                        class="btn-close"
                        data-bs-dismiss="alert"></button>

            </div>
        <?php endif; ?>

        <form method="POST" action="">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= e($_SESSION['csrf_token']) ?>">

            <div class="section-title">
                <i class="fa-solid fa-id-badge me-2"></i>
                Designation Information
            </div>

            <div class="mb-3">

                <label class="form-label">
                    Designation Name <span class="required">*</span>
                </label>

                <input type="text"
                       name="designation_name"
                       class="form-control"
                       maxlength="150"
                       placeholder="e.g. Ambassador"
                       value="<?= e($form['designation_name']) ?>"
                       required>

            </div>

            <div class="mb-3">

                <label class="form-label">
                    Description
                </label>

                <textarea name="description"
                          class="form-control"
                          rows="4"
                          placeholder="Enter designation description"><?= e($form['description']) ?></textarea>

            </div>

            <div class="mb-3">

                <label class="form-label">
                    Status
                </label>

                <select name="status" class="form-select" required>

                    <option value="Active"
                        <?= $form['status'] === 'Active' ? 'selected' : '' ?>>
                        Active
                    </option>

                    <option value="Inactive"
                        <?= $form['status'] === 'Inactive' ? 'selected' : '' ?>>
                        Inactive
                    </option>

                </select>

            </div>

            <div class="d-flex justify-content-end gap-2 mt-4">

                <a href="index.php" class="btn btn-secondary">
                    Cancel
                </a>

                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-floppy-disk me-2"></i>
                    Save Designation
                </button>

            </div>

        </form>

    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
