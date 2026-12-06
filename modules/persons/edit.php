
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

/* =====================================================
   HELPER FUNCTIONS
===================================================== */

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/* =====================================================
   GET PERSON ID
===================================================== */

$person_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$person_id || $person_id < 1) {
    die("Invalid person ID.");
}

/* =====================================================
   FETCH PERSON
===================================================== */

$stmt = $conn->prepare("
    SELECT
        id,
        full_name,
        nationality,
        contact_number,
        email,
        notes,
        status
    FROM persons
    WHERE id = ?
    LIMIT 1
");

if (!$stmt) {
    die("SQL Prepare Error: " . e($conn->error));
}

$stmt->bind_param("i", $person_id);
$stmt->execute();

$result = $stmt->get_result();
$person = $result->fetch_assoc();

$stmt->close();

if (!$person) {
    die("Person record not found.");
}

/* =====================================================
   INITIAL FORM VALUES
===================================================== */

$full_name = $person['full_name'];
$nationality = $person['nationality'] ?? '';
$contact_number = $person['contact_number'] ?? '';
$email = $person['email'] ?? '';
$notes = $person['notes'] ?? '';
$status = $person['status'];

$errors = [];

/* =====================================================
   FORM SUBMISSION
===================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /* CSRF VALIDATION */

    $csrf_token = $_POST['csrf_token'] ?? '';

    if (
        empty($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $csrf_token)
    ) {
        $errors[] = "Invalid security token. Please refresh the page and try again.";
    }

    /* GET FORM VALUES */

    $full_name = trim($_POST['full_name'] ?? '');
    $nationality = trim($_POST['nationality'] ?? '');
    $contact_number = trim($_POST['contact_number'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $notes = trim($_POST['notes'] ?? '');
    $status = $_POST['status'] ?? '';

    /* VALIDATION */

    if ($full_name === '') {
        $errors[] = "Full name is required.";
    } elseif (mb_strlen($full_name) > 200) {
        $errors[] = "Full name cannot exceed 200 characters.";
    }

    if (mb_strlen($nationality) > 100) {
        $errors[] = "Nationality cannot exceed 100 characters.";
    }

    if (mb_strlen($contact_number) > 50) {
        $errors[] = "Contact number cannot exceed 50 characters.";
    }

    if (mb_strlen($email) > 150) {
        $errors[] = "Email cannot exceed 150 characters.";
    } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }

    if (!in_array($status, ['Active', 'Inactive'], true)) {
        $errors[] = "Invalid person status.";
    }

    /* UPDATE PERSON */

    if (empty($errors)) {

        $sql = "
            UPDATE persons
            SET
                full_name = ?,
                nationality = ?,
                contact_number = ?,
                email = ?,
                notes = ?,
                status = ?
            WHERE id = ?
            LIMIT 1
        ";

        $updateStmt = $conn->prepare($sql);

        if (!$updateStmt) {

            error_log("Person Update Prepare Error: " . $conn->error);

            $errors[] = "Unable to prepare the update. Please contact the administrator.";

        } else {

            $nationality_db = ($nationality !== '') ? $nationality : null;
            $contact_db = ($contact_number !== '') ? $contact_number : null;
            $email_db = ($email !== '') ? $email : null;
            $notes_db = ($notes !== '') ? $notes : null;

            $updateStmt->bind_param(
                "ssssssi",
                $full_name,
                $nationality_db,
                $contact_db,
                $email_db,
                $notes_db,
                $status,
                $person_id
            );

            if ($updateStmt->execute()) {

                $updateStmt->close();

                header("Location: view.php?id=" . $person_id . "&updated=1");
                exit();

            } else {

                error_log("Person Update Execute Error: " . $updateStmt->error);

                $errors[] = "Person update failed. Please check the system error log.";

                $updateStmt->close();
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

    <title>Edit Person | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>

        body {
            background: #f4f7fe;
            color: #2b3674;
            font-family: Arial, sans-serif;
        }

        .page-container {
            max-width: 1100px;
            margin: 35px auto;
            padding: 0 20px;
        }

        .page-header h3 {
            font-weight: 700;
            color: #2b3674;
        }

        .content-card {
            background: #fff;
            border-radius: 15px;
            padding: 28px;
            box-shadow: 0 4px 15px rgba(0,0,0,.04);
        }

        .section-title {
            font-size: 16px;
            font-weight: 700;
            color: #2b3674;
            padding-bottom: 12px;
            margin-bottom: 22px;
            border-bottom: 1px solid #edf0f7;
        }

        .form-label {
            font-weight: 600;
            font-size: 13px;
            color: #344276;
        }

        .form-control,
        .form-select {
            border-radius: 8px;
            padding: 11px 13px;
            border: 1px solid #dce1ed;
        }

        .form-control:focus,
        .form-select:focus {
            border-color: #4318ff;
            box-shadow: 0 0 0 .2rem rgba(67,24,255,.10);
        }

        .btn-primary {
            background: #4318ff;
            border-color: #4318ff;
            border-radius: 8px;
        }

        .btn-primary:hover {
            background: #3210d0;
            border-color: #3210d0;
        }

        .btn {
            padding: 10px 18px;
        }

        .required {
            color: #dc3545;
        }

        .info-box {
            background: #f0edff;
            border-left: 4px solid #4318ff;
            border-radius: 8px;
            padding: 14px 16px;
            color: #344276;
            font-size: 13px;
        }

        .person-id {
            color: #8490b3;
            font-size: 13px;
        }

    </style>

</head>

<body>

<div class="page-container">

    <!-- PAGE HEADER -->

    <div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">

        <div>

            <h3>
                <i class="fa-solid fa-user-pen me-2"></i>
                Edit Person
            </h3>

            <p class="text-muted mb-0">
                Update personal information and person status.
            </p>

            <div class="person-id mt-2">
                Person ID: #<?= (int)$person_id ?>
            </div>

        </div>

        <a href="view.php?id=<?= (int)$person_id ?>" class="btn btn-outline-secondary">

            <i class="fa-solid fa-arrow-left me-2"></i>
            Back to Profile

        </a>

    </div>

    <!-- ERRORS -->

    <?php if (!empty($errors)): ?>

        <div class="alert alert-danger">

            <strong>
                <i class="fa-solid fa-circle-exclamation me-2"></i>
                Please correct the following:
            </strong>

            <ul class="mb-0 mt-2">

                <?php foreach ($errors as $error): ?>

                    <li><?= e($error) ?></li>

                <?php endforeach; ?>

            </ul>

        </div>

    <?php endif; ?>

    <!-- EDIT FORM -->

    <form method="POST" action="edit.php?id=<?= (int)$person_id ?>">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= e($_SESSION['csrf_token']) ?>"
        >

        <div class="content-card">

            <!-- PERSONAL INFORMATION -->

            <h5 class="section-title">

                <i class="fa-solid fa-id-card me-2"></i>
                Personal Information

            </h5>

            <div class="row g-3">

                <div class="col-md-12">

                    <label class="form-label">
                        Full Name <span class="required">*</span>
                    </label>

                    <input
                        type="text"
                        name="full_name"
                        class="form-control"
                        maxlength="200"
                        value="<?= e($full_name) ?>"
                        placeholder="Enter full name"
                        required
                    >

                </div>

                <div class="col-md-6">

                    <label class="form-label">
                        Nationality
                    </label>

                    <input
                        type="text"
                        name="nationality"
                        class="form-control"
                        maxlength="100"
                        value="<?= e($nationality) ?>"
                        placeholder="e.g. American"
                    >

                </div>

                <div class="col-md-6">

                    <label class="form-label">
                        Contact Number
                    </label>

                    <input
                        type="text"
                        name="contact_number"
                        class="form-control"
                        maxlength="50"
                        value="<?= e($contact_number) ?>"
                        placeholder="Enter contact number"
                    >

                </div>

                <div class="col-md-12">

                    <label class="form-label">
                        Email Address
                    </label>

                    <input
                        type="email"
                        name="email"
                        class="form-control"
                        maxlength="150"
                        value="<?= e($email) ?>"
                        placeholder="example@email.com"
                    >

                </div>

            </div>

            <!-- ADDITIONAL INFORMATION -->

            <h5 class="section-title mt-4">

                <i class="fa-solid fa-clipboard-list me-2"></i>
                Additional Information

            </h5>

            <div class="row g-3">

                <div class="col-md-12">

                    <label class="form-label">
                        Notes
                    </label>

                    <textarea
                        name="notes"
                        class="form-control"
                        rows="4"
                        placeholder="Enter additional information..."
                    ><?= e($notes) ?></textarea>

                </div>

                <div class="col-md-6">

                    <label class="form-label">
                        Person Status
                    </label>

                    <select name="status" class="form-select" required>

                        <option value="Active" <?= $status === 'Active' ? 'selected' : '' ?>>
                            Active
                        </option>

                        <option value="Inactive" <?= $status === 'Inactive' ? 'selected' : '' ?>>
                            Inactive
                        </option>

                    </select>

                </div>

            </div>

            <!-- APPOINTMENT NOTE -->

            <div class="info-box mt-4">

                <i class="fa-solid fa-circle-info me-2"></i>

                <strong>Appointment History:</strong>

                Organization, Designation, Start Date and End Date are
                maintained separately in Appointment Management.
                Updating this person's details will not change or delete
                existing appointment history.

            </div>

            <!-- BUTTONS -->

            <div class="d-flex justify-content-end gap-2 mt-4">

                <a
                    href="view.php?id=<?= (int)$person_id ?>"
                    class="btn btn-outline-secondary"
                >
                    Cancel
                </a>

                <button type="submit" class="btn btn-primary">

                    <i class="fa-solid fa-floppy-disk me-2"></i>
                    Update Person

                </button>

            </div>

        </div>

    </form>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
