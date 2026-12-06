
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$errors = [];

$organization_name = '';
$organization_type = '';
$country = '';
$address = '';
$contact_number = '';
$email = '';
$website = '';
$description = '';
$status = 'Active';

$organization_types = [
    'Embassy',
    'High Commission',
    'Consulate',
    'Government Institution',
    'Military Institution',
    'International Organization',
    'Other'
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $organization_name = trim($_POST['organization_name'] ?? '');
    $organization_type = trim($_POST['organization_type'] ?? '');
    $country = trim($_POST['country'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $contact_number = trim($_POST['contact_number'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $website = trim($_POST['website'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $status = trim($_POST['status'] ?? 'Active');

    // CSRF validation
    $csrf_token = $_POST['csrf_token'] ?? '';

    if (
        empty($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $csrf_token)
    ) {
        $errors[] = "Invalid form submission. Please refresh the page and try again.";
    }

    // Required field validation
    if ($organization_name === '') {
        $errors[] = "Organization name is required.";
    }

    if ($organization_type === '' ||
        !in_array($organization_type, $organization_types, true)) {
        $errors[] = "Please select a valid organization type.";
    }

    if ($country === '') {
        $errors[] = "Country is required.";
    }

    // Email validation
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }

    // Website validation
    if ($website !== '' && !filter_var($website, FILTER_VALIDATE_URL)) {
        $errors[] = "Please enter a valid website URL including https:// or http://.";
    }

    // Status validation
    if (!in_array($status, ['Active', 'Inactive'], true)) {
        $errors[] = "Invalid organization status.";
    }

    // Duplicate validation and database insertion
    if (empty($errors)) {

        $check = $conn->prepare("
            SELECT id
            FROM organizations
            WHERE organization_name = ?
              AND country = ?
            LIMIT 1
        ");

        $check->bind_param("ss", $organization_name, $country);
        $check->execute();

        $existing = $check->get_result();

        if ($existing->num_rows > 0) {
            $errors[] = "This organization is already registered in the selected country.";
        }

        $check->close();
    }

    if (empty($errors)) {

        $created_by = (int)$_SESSION['user_id'];

        // Convert empty optional values to NULL
        $address_db = ($address !== '') ? $address : null;
        $contact_db = ($contact_number !== '') ? $contact_number : null;
        $email_db = ($email !== '') ? $email : null;
        $website_db = ($website !== '') ? $website : null;
        $description_db = ($description !== '') ? $description : null;

        try {

            $stmt = $conn->prepare("
                INSERT INTO organizations (
                    organization_name,
                    organization_type,
                    country,
                    address,
                    contact_number,
                    email,
                    website,
                    description,
                    status,
                    created_by
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->bind_param(
                "sssssssssi",
                $organization_name,
                $organization_type,
                $country,
                $address_db,
                $contact_db,
                $email_db,
                $website_db,
                $description_db,
                $status,
                $created_by
            );

            $stmt->execute();
            $stmt->close();

            header("Location: index.php?created=1");
            exit();

        } catch (mysqli_sql_exception $e) {

            error_log("Organization Registration Error: " . $e->getMessage());

            if ($e->getCode() == 1062) {
                $errors[] = "This organization is already registered in the selected country.";
            } else {
                $errors[] = "Organization registration failed. Please check the system error log.";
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

    <title>Register Organization | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>
        body {
            background: #f4f7fe;
            font-family: Arial, sans-serif;
            color: #2b3674;
        }

        .page-wrapper {
            max-width: 1100px;
            margin: 35px auto;
            padding: 0 15px;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 25px;
        }

        .page-header h3 {
            font-weight: 700;
            margin-bottom: 5px;
        }

        .page-header p {
            color: #707eae;
            margin: 0;
        }

        .form-card {
            background: #fff;
            border-radius: 16px;
            padding: 30px;
            box-shadow: 0 5px 20px rgba(0,0,0,0.05);
        }

        .section-title {
            font-size: 16px;
            font-weight: 700;
            color: #2b3674;
            border-bottom: 1px solid #e9edf7;
            padding-bottom: 12px;
            margin-bottom: 22px;
        }

        .form-label {
            font-weight: 600;
            font-size: 14px;
            margin-bottom: 8px;
        }

        .form-control,
        .form-select {
            border: 1px solid #dce2ef;
            border-radius: 9px;
            padding: 11px 13px;
            font-size: 14px;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #4318ff;
            box-shadow: 0 0 0 0.15rem rgba(67,24,255,0.10);
        }

        .btn-primary {
            background: #4318ff;
            border-color: #4318ff;
            border-radius: 9px;
            padding: 10px 22px;
            font-weight: 600;
        }

        .btn-primary:hover {
            background: #3210cc;
            border-color: #3210cc;
        }

        .btn-light {
            border: 1px solid #dce2ef;
            border-radius: 9px;
            padding: 10px 18px;
        }

        .required {
            color: #dc3545;
        }

        @media (max-width: 576px) {
            .form-card {
                padding: 20px 15px;
            }
        }
    </style>
</head>

<body>

<div class="page-wrapper">

    <!-- Page Header -->
    <div class="page-header">

        <div>
            <h3>
                <i class="fa-solid fa-building me-2"></i>
                Register Organization
            </h3>

            <p>Add a new organization to the FDMS system.</p>
        </div>

        <a href="index.php" class="btn btn-light">
            <i class="fa-solid fa-arrow-left me-2"></i>
            Back to Organizations
        </a>

    </div>

    <!-- Error Messages -->
    <?php if (!empty($errors)): ?>

        <div class="alert alert-danger alert-dismissible fade show" role="alert">

            <strong>
                <i class="fa-solid fa-circle-exclamation me-2"></i>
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

    <!-- Registration Form -->
    <div class="form-card">

        <form method="POST" action="" autocomplete="off">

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
                           placeholder="Enter organization name"
                           value="<?= e($organization_name) ?>"
                           required>

                </div>

                <div class="col-md-6">

                    <label class="form-label">
                        Organization Type <span class="required">*</span>
                    </label>

                    <select name="organization_type"
                            class="form-select"
                            required>

                        <option value="">Select Organization Type</option>

                        <?php foreach ($organization_types as $type): ?>

                            <option value="<?= e($type) ?>"
                                <?= $organization_type === $type ? 'selected' : '' ?>>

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
                           placeholder="Enter country"
                           value="<?= e($country) ?>"
                           required>

                </div>

                <div class="col-md-6">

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

            </div>

            <!-- Contact Information -->
            <div class="section-title mt-4">

                <i class="fa-solid fa-address-book me-2"></i>
                Contact Information

            </div>

            <div class="row g-3">

                <div class="col-12">

                    <label class="form-label">Address</label>

                    <textarea name="address"
                              class="form-control"
                              rows="3"
                              placeholder="Enter organization address"><?= e($address) ?></textarea>

                </div>

                <div class="col-md-6">

                    <label class="form-label">Contact Number</label>

                    <input type="text"
                           name="contact_number"
                           class="form-control"
                           maxlength="50"
                           placeholder="Enter contact number"
                           value="<?= e($contact_number) ?>">

                </div>

                <div class="col-md-6">

                    <label class="form-label">Email Address</label>

                    <input type="email"
                           name="email"
                           class="form-control"
                           maxlength="150"
                           placeholder="example@organization.com"
                           value="<?= e($email) ?>">

                </div>

                <div class="col-12">

                    <label class="form-label">Official Website</label>

                    <input type="url"
                           name="website"
                           class="form-control"
                           maxlength="255"
                           placeholder="https://www.example.com"
                           value="<?= e($website) ?>">

                </div>

            </div>

            <!-- Additional Information -->
            <div class="section-title mt-4">

                <i class="fa-solid fa-circle-info me-2"></i>
                Additional Information

            </div>

            <div class="row g-3">

                <div class="col-12">

                    <label class="form-label">Description / Remarks</label>

                    <textarea name="description"
                              class="form-control"
                              rows="4"
                              placeholder="Enter additional information"><?= e($description) ?></textarea>

                </div>

            </div>

            <!-- Form Actions -->
            <div class="d-flex justify-content-end gap-2 mt-4 pt-3 border-top">

                <a href="index.php" class="btn btn-light">
                    Cancel
                </a>

                <button type="submit" class="btn btn-primary">

                    <i class="fa-solid fa-floppy-disk me-2"></i>
                    Register Organization

                </button>

            </div>

        </form>

    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
