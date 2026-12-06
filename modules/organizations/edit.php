
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$organization_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$organization_id || $organization_id < 1) {
    header("Location: index.php");
    exit();
}

$organization_types = [
    'Embassy',
    'High Commission',
    'Consulate',
    'Government Institution',
    'Military Institution',
    'International Organization',
    'Other'
];

$errors = [];
$success = false;

// Fetch existing organization
$stmt = $conn->prepare("
    SELECT *
    FROM organizations
    WHERE id = ?
    LIMIT 1
");

$stmt->bind_param("i", $organization_id);
$stmt->execute();

$result = $stmt->get_result();
$organization = $result->fetch_assoc();
$stmt->close();

if (!$organization) {
    header("Location: index.php?not_found=1");
    exit();
}

// Default form values
$form = [
    'organization_name' => $organization['organization_name'],
    'organization_type' => $organization['organization_type'] ?? '',
    'country' => $organization['country'],
    'address' => $organization['address'] ?? '',
    'contact_number' => $organization['contact_number'] ?? '',
    'email' => $organization['email'] ?? '',
    'website' => $organization['website'] ?? '',
    'description' => $organization['description'] ?? '',
    'status' => $organization['status']
];

// Process form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // CSRF validation
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        $errors[] = "Invalid form submission. Please refresh the page and try again.";
    }

    $form['organization_name'] = trim($_POST['organization_name'] ?? '');
    $form['organization_type'] = trim($_POST['organization_type'] ?? '');
    $form['country'] = trim($_POST['country'] ?? '');
    $form['address'] = trim($_POST['address'] ?? '');
    $form['contact_number'] = trim($_POST['contact_number'] ?? '');
    $form['email'] = trim($_POST['email'] ?? '');
    $form['website'] = trim($_POST['website'] ?? '');
    $form['description'] = trim($_POST['description'] ?? '');
    $form['status'] = trim($_POST['status'] ?? '');

    // Required field validation
    if ($form['organization_name'] === '') {
        $errors[] = "Organization name is required.";
    }

    if ($form['country'] === '') {
        $errors[] = "Country is required.";
    }

    if (
        $form['organization_type'] !== '' &&
        !in_array($form['organization_type'], $organization_types, true)
    ) {
        $errors[] = "Invalid organization type selected.";
    }

    if (!in_array($form['status'], ['Active', 'Inactive'], true)) {
        $errors[] = "Invalid organization status.";
    }

    if (
        $form['email'] !== '' &&
        !filter_var($form['email'], FILTER_VALIDATE_EMAIL)
    ) {
        $errors[] = "Please enter a valid email address.";
    }

    if (
        $form['website'] !== '' &&
        !filter_var($form['website'], FILTER_VALIDATE_URL)
    ) {
        $errors[] = "Please enter a valid website URL, including https://.";
    }

    // Check duplicate organization name + country
    if (empty($errors)) {

        $duplicate_stmt = $conn->prepare("
            SELECT id
            FROM organizations
            WHERE organization_name = ?
              AND country = ?
              AND id != ?
            LIMIT 1
        ");

        $duplicate_stmt->bind_param(
            "ssi",
            $form['organization_name'],
            $form['country'],
            $organization_id
        );

        $duplicate_stmt->execute();
        $duplicate_result = $duplicate_stmt->get_result();

        if ($duplicate_result->num_rows > 0) {
            $errors[] = "An organization with this name already exists in the selected country.";
        }

        $duplicate_stmt->close();
    }

    // Update organization
    if (empty($errors)) {

        $organization_type = $form['organization_type'] !== ''
            ? $form['organization_type']
            : null;

        $address = $form['address'] !== ''
            ? $form['address']
            : null;

        $contact_number = $form['contact_number'] !== ''
            ? $form['contact_number']
            : null;

        $email = $form['email'] !== ''
            ? $form['email']
            : null;

        $website = $form['website'] !== ''
            ? $form['website']
            : null;

        $description = $form['description'] !== ''
            ? $form['description']
            : null;

        $update_stmt = $conn->prepare("
            UPDATE organizations
            SET
                organization_name = ?,
                organization_type = ?,
                country = ?,
                address = ?,
                contact_number = ?,
                email = ?,
                website = ?,
                description = ?,
                status = ?
            WHERE id = ?
        ");

        $update_stmt->bind_param(
            "sssssssssi",
            $form['organization_name'],
            $organization_type,
            $form['country'],
            $address,
            $contact_number,
            $email,
            $website,
            $description,
            $form['status'],
            $organization_id
        );

        if ($update_stmt->execute()) {
            $update_stmt->close();

            header(
                "Location: view.php?id=" .
                $organization_id .
                "&updated=1"
            );
            exit();

        } else {
            error_log("Organization update error: " . $update_stmt->error);
            $errors[] = "Organization update failed. Please try again.";
            $update_stmt->close();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Edit Organization | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">

    <style>
        body {
            background: #f4f7fe;
            font-family: Arial, sans-serif;
            color: #2b3674;
        }

        .page-container {
            max-width: 1100px;
            margin: 35px auto;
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
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05);
        }

        .section-title {
            font-size: 16px;
            font-weight: 700;
            color: #4318ff;
            border-bottom: 1px solid #eeeeee;
            padding-bottom: 12px;
            margin-bottom: 20px;
        }

        .form-label {
            font-weight: 600;
            color: #2b3674;
        }

        .form-control,
        .form-select {
            border-radius: 8px;
            padding: 11px 13px;
            border-color: #dce1ef;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #4318ff;
            box-shadow: 0 0 0 0.2rem rgba(67, 24, 255, 0.10);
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
            padding: 13px 16px;
            border-radius: 9px;
            margin-bottom: 25px;
        }

        @media (max-width: 768px) {
            .form-card {
                padding: 20px;
            }
        }
    </style>
</head>

<body>

<div class="page-container">

    <div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-3">

        <div>
            <h3>
                <i class="fa-solid fa-building me-2"></i>
                Edit Organization
            </h3>

            <p class="text-muted mb-0">
                Update organization information and contact details.
            </p>
        </div>

        <a href="view.php?id=<?= (int)$organization_id ?>"
           class="btn btn-secondary">
            <i class="fa-solid fa-arrow-left me-2"></i>
            Back to Organization
        </a>

    </div>

    <div class="form-card">

        <div class="info-box">
            <i class="fa-solid fa-circle-info me-2 text-primary"></i>
            Organization ID:
            <strong>#<?= (int)$organization_id ?></strong>
            <span class="text-muted ms-2">
                Editing this record will not delete its existing records.
            </span>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger alert-dismissible fade show">
                <strong>
                    <i class="fa-solid fa-triangle-exclamation me-2"></i>
                    Please correct the following:
                </strong>

                <ul class="mb-0 mt-2">
                    <?php foreach ($errors as $error): ?>
                        <li><?= e($error) ?></li>
                    <?php endforeach; ?>
                </ul>

                <button type="button"
                        class="btn-close"
                        data-bs-dismiss="alert">
                </button>
            </div>
        <?php endif; ?>

        <form method="POST" action="">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= e($_SESSION['csrf_token']) ?>">

            <!-- Organization Information -->
            <div class="section-title">
                <i class="fa-solid fa-building me-2"></i>
                Organization Information
            </div>

            <div class="row g-3">

                <div class="col-md-6">
                    <label class="form-label">
                        Organization Name <span class="required">*</span>
                    </label>

                    <input type="text"
                           name="organization_name"
                           class="form-control"
                           maxlength="200"
                           value="<?= e($form['organization_name']) ?>"
                           required>
                </div>

                <div class="col-md-6">
                    <label class="form-label">
                        Organization Type
                    </label>

                    <select name="organization_type" class="form-select">

                        <option value="">Select Organization Type</option>

                        <?php foreach ($organization_types as $type): ?>
                            <option value="<?= e($type) ?>"
                                <?= $form['organization_type'] === $type ? 'selected' : '' ?>>
                                <?= e($type) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="col-md-6">
                    <label class="form-label">
                        Country <span class="required">*</span>
                    </label>

                    <input type="text"
                           name="country"
                           class="form-control"
                           maxlength="100"
                           value="<?= e($form['country']) ?>"
                           required>
                </div>

                <div class="col-md-6">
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

                <div class="col-12">
                    <label class="form-label">Address</label>

                    <textarea name="address"
                              class="form-control"
                              rows="3"><?= e($form['address']) ?></textarea>
                </div>

            </div>

            <!-- Contact Information -->
            <div class="section-title mt-4">
                <i class="fa-solid fa-address-book me-2"></i>
                Contact Information
            </div>

            <div class="row g-3">

                <div class="col-md-6">
                    <label class="form-label">Contact Number</label>

                    <input type="text"
                           name="contact_number"
                           class="form-control"
                           maxlength="50"
                           value="<?= e($form['contact_number']) ?>">
                </div>

                <div class="col-md-6">
                    <label class="form-label">Email Address</label>

                    <input type="email"
                           name="email"
                           class="form-control"
                           maxlength="150"
                           value="<?= e($form['email']) ?>">
                </div>

                <div class="col-12">
                    <label class="form-label">Website</label>

                    <input type="url"
                           name="website"
                           class="form-control"
                           maxlength="255"
                           placeholder="https://example.com"
                           value="<?= e($form['website']) ?>">
                </div>

            </div>

            <!-- Additional Information -->
            <div class="section-title mt-4">
                <i class="fa-solid fa-file-lines me-2"></i>
                Additional Information
            </div>

            <div class="row g-3">

                <div class="col-12">
                    <label class="form-label">Description / Notes</label>

                    <textarea name="description"
                              class="form-control"
                              rows="4"><?= e($form['description']) ?></textarea>
                </div>

            </div>

            <!-- Buttons -->
            <div class="d-flex justify-content-end gap-2 mt-4 flex-wrap">

                <a href="view.php?id=<?= (int)$organization_id ?>"
                   class="btn btn-secondary">
                    <i class="fa-solid fa-xmark me-2"></i>
                    Cancel
                </a>

                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-floppy-disk me-2"></i>
                    Update Organization
                </button>

            </div>

        </form>

    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
