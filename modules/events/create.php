
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

$error = "";

$selected_organizations = [];
$selected_persons = [];
$member_roles = [];
$head_of_delegation = 0;

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/* =====================================================
   COMMON MEMBER ROLES
===================================================== */

$member_role_options = [
    'Delegation Member',
    'Deputy Head of Delegation',
    'Ambassador',
    'High Commissioner',
    'Minister',
    'Deputy Minister',
    'Member of Parliament',
    'Senior Government Official',
    'Diplomat',
    'Political Officer',
    'Defence Attaché',
    'Military Representative',
    'Economic / Trade Officer',
    'Press / Media Officer',
    'Advisor',
    'Interpreter',
    'Security Officer',
    'Administrative Officer',
    'Other'
];

/* =====================================================
   LOAD ACTIVE ORGANIZATIONS
===================================================== */

$organizations = [];

$org_result = $conn->query("
    SELECT id, organization_name, country
    FROM organizations
    WHERE status = 'Active'
    ORDER BY organization_name ASC
");

if ($org_result) {
    while ($row = $org_result->fetch_assoc()) {
        $organizations[] = $row;
    }
}

/* =====================================================
   HANDLE FORM SUBMISSION
===================================================== */

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    /* CSRF VALIDATION */

    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        die("Invalid request. Please refresh the page.");
    }

    /* EVENT INFORMATION */

    $event_title = trim($_POST['event_title'] ?? '');
    $delegation_name = trim($_POST['delegation_name'] ?? '');
    $country = trim($_POST['country'] ?? '');
    $start_date = $_POST['start_date'] ?? '';
    $end_date = $_POST['end_date'] ?? '';
    $description = trim($_POST['description'] ?? '');

    /* ORGANIZATIONS */

    $selected_organizations = $_POST['organization_ids'] ?? [];

    if (!is_array($selected_organizations)) {
        $selected_organizations = [];
    }

    $selected_organizations = array_values(array_unique(array_filter(
        array_map('intval', $selected_organizations),
        function ($id) {
            return $id > 0;
        }
    )));

    /* PERSONS */

    $selected_persons = $_POST['person_ids'] ?? [];

    if (!is_array($selected_persons)) {
        $selected_persons = [];
    }

    $selected_persons = array_values(array_unique(array_filter(
        array_map('intval', $selected_persons),
        function ($id) {
            return $id > 0;
        }
    )));

    /* MEMBER ROLES */

    $member_roles = $_POST['member_roles'] ?? [];

    if (!is_array($member_roles)) {
        $member_roles = [];
    }

    $head_of_delegation = (int)($_POST['head_of_delegation'] ?? 0);

    /* =================================================
       BASIC VALIDATION
    ================================================= */

    if (
        $event_title === '' ||
        $country === '' ||
        $start_date === '' ||
        $end_date === ''
    ) {
        $error = "Please fill all required fields.";

    } elseif (
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date) ||
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date) ||
        !checkdate(
            (int)substr($start_date, 5, 2),
            (int)substr($start_date, 8, 2),
            (int)substr($start_date, 0, 4)
        ) ||
        !checkdate(
            (int)substr($end_date, 5, 2),
            (int)substr($end_date, 8, 2),
            (int)substr($end_date, 0, 4)
        )
    ) {
        $error = "Please enter valid dates.";

    } elseif ($end_date < $start_date) {
        $error = "End date cannot be earlier than start date.";

    } elseif (
        !empty($selected_persons) &&
        empty($selected_organizations)
    ) {
        $error = "Please select an organization before selecting persons.";

    } elseif (
        $head_of_delegation > 0 &&
        !in_array($head_of_delegation, $selected_persons, true)
    ) {
        $error = "Head of Delegation must be one of the selected persons.";
    }

    /* =================================================
       VALIDATE SELECTED ORGANIZATIONS
    ================================================= */

    if ($error === '') {

        foreach ($selected_organizations as $organization_id) {

            $check = $conn->prepare("
                SELECT id
                FROM organizations
                WHERE id = ?
                  AND status = 'Active'
                LIMIT 1
            ");

            $check->bind_param("i", $organization_id);
            $check->execute();

            $organization = $check->get_result()->fetch_assoc();

            $check->close();

            if (!$organization) {
                $error = "One or more selected organizations are invalid or inactive.";
                break;
            }
        }
    }

    /* =================================================
       VALIDATE SELECTED PERSONS
    ================================================= */

    if ($error === '' && !empty($selected_persons)) {

        foreach ($selected_persons as $person_id) {

            $valid_person = false;

            foreach ($selected_organizations as $organization_id) {

                $check = $conn->prepare("
                    SELECT p.id
                    FROM persons p

                    INNER JOIN person_appointments pa
                        ON pa.person_id = p.id

                    INNER JOIN organizations o
                        ON o.id = pa.organization_id

                    INNER JOIN designations d
                        ON d.id = pa.designation_id

                    WHERE p.id = ?
                      AND pa.organization_id = ?
                      AND p.status = 'Active'
                      AND o.status = 'Active'
                      AND d.status = 'Active'
                      AND pa.end_date IS NULL

                    LIMIT 1
                ");

                $check->bind_param(
                    "ii",
                    $person_id,
                    $organization_id
                );

                $check->execute();

                if ($check->get_result()->fetch_assoc()) {
                    $valid_person = true;
                }

                $check->close();

                if ($valid_person) {
                    break;
                }
            }

            if (!$valid_person) {
                $error = "One or more selected persons do not have a current appointment in the selected organizations.";
                break;
            }
        }
    }

    /* =================================================
       VALIDATE MEMBER ROLES
    ================================================= */

    if ($error === '') {

        foreach ($selected_persons as $person_id) {

            $role = trim($member_roles[$person_id] ?? '');

            if (
                $role !== '' &&
                !in_array($role, $member_role_options, true)
            ) {
                $error = "One or more selected Member Roles are invalid.";
                break;
            }
        }
    }

    /* =================================================
       SAVE EVENT, ORGANIZATIONS AND PERSONS
    ================================================= */

    if ($error === '') {

        $transaction_started = false;

        try {

            $conn->begin_transaction();
            $transaction_started = true;

            /* EVENT NUMBER GENERATION */

            $year = (int)date('Y', strtotime($start_date));

            $seq = $conn->prepare("
                INSERT INTO event_sequences (
                    event_year,
                    last_number
                )
                VALUES (?, 0)
                ON DUPLICATE KEY UPDATE
                    last_number = last_number
            ");

            $seq->bind_param("i", $year);
            $seq->execute();
            $seq->close();

            /* LOCK SEQUENCE */

            $seq = $conn->prepare("
                SELECT last_number
                FROM event_sequences
                WHERE event_year = ?
                FOR UPDATE
            ");

            $seq->bind_param("i", $year);
            $seq->execute();

            $sequence = $seq->get_result()->fetch_assoc();
            $seq->close();

            if (!$sequence) {
                throw new Exception("Event sequence could not be loaded.");
            }

            $next_number = (int)$sequence['last_number'] + 1;

            $event_no = sprintf(
                "EVT/%04d/%04d",
                $year,
                $next_number
            );

            /* UPDATE SEQUENCE */

            $update = $conn->prepare("
                UPDATE event_sequences
                SET last_number = ?
                WHERE event_year = ?
            ");

            $update->bind_param(
                "ii",
                $next_number,
                $year
            );

            $update->execute();
            $update->close();

            /* INSERT EVENT */

            $user_id = (int)$_SESSION['user_id'];

            $delegation_name_db = (
                $delegation_name !== ''
            ) ? $delegation_name : null;

            $stmt = $conn->prepare("
                INSERT INTO events (
                    event_no,
                    event_title,
                    delegation_name,
                    country,
                    start_date,
                    end_date,
                    description,
                    created_by
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->bind_param(
                "sssssssi",
                $event_no,
                $event_title,
                $delegation_name_db,
                $country,
                $start_date,
                $end_date,
                $description,
                $user_id
            );

            $stmt->execute();

            $event_id = (int)$conn->insert_id;

            $stmt->close();

            /* INSERT EVENT ORGANIZATIONS */

            if (!empty($selected_organizations)) {

                $org_insert = $conn->prepare("
                    INSERT INTO event_organizations (
                        event_id,
                        organization_id
                    )
                    VALUES (?, ?)
                ");

                foreach ($selected_organizations as $organization_id) {

                    $org_insert->bind_param(
                        "ii",
                        $event_id,
                        $organization_id
                    );

                    $org_insert->execute();
                }

                $org_insert->close();
            }

            /* INSERT EVENT MEMBERS */

            if (!empty($selected_persons)) {

                $member_insert = $conn->prepare("
                    INSERT INTO event_members (
                        event_id,
                        person_id,
                        member_role,
                        is_head_of_delegation
                    )
                    VALUES (?, ?, ?, ?)
                ");

                foreach ($selected_persons as $person_id) {

                    $role = trim($member_roles[$person_id] ?? '');

                    $role_db = ($role !== '') ? $role : null;

                    $is_head = (
                        $head_of_delegation === $person_id
                    ) ? 1 : 0;

                    $member_insert->bind_param(
                        "iisi",
                        $event_id,
                        $person_id,
                        $role_db,
                        $is_head
                    );

                    $member_insert->execute();
                }

                $member_insert->close();
            }

            /* COMMIT */

            $conn->commit();
            $transaction_started = false;

            header("Location: index.php?created=1");
            exit();

        } catch (Throwable $e) {

            if ($transaction_started) {
                $conn->rollback();
            }

            $error = "Unable to register event. Please try again.";

            error_log(
                "FDMS Event Registration Error: " .
                $e->getMessage()
            );
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>FDMS | Register Event</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <link
        rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
    >

    <style>

        body {
            background: #f4f6fa;
            font-family: Arial, sans-serif;
        }

        .main-card {
            background: #fff;
            border-radius: 12px;
            padding: 30px;
            box-shadow: 0 3px 15px rgba(0,0,0,.06);
        }

        .page-title {
            font-weight: 700;
            color: #263b5c;
        }

        .form-label {
            font-weight: 600;
        }

        .section-title {
            font-size: 17px;
            font-weight: 700;
            color: #263b5c;
            margin-bottom: 18px;
        }

        .section-icon {
            color: #4318ff;
            margin-right: 8px;
        }

        .person-item {
            border: 1px solid #e5e9f2;
            border-radius: 8px;
            padding: 14px;
            margin-bottom: 10px;
            background: #fff;
        }

        .person-item:hover {
            background: #f8f9ff;
        }

        .person-name {
            font-weight: 700;
            color: #263b5c;
        }

        .person-meta {
            font-size: 13px;
            color: #718096;
        }

        .person-role {
            max-width: 260px;
        }

        .persons-container {
            max-height: 500px;
            overflow-y: auto;
        }

        .empty-persons {
            padding: 25px;
            text-align: center;
            background: #f8f9fc;
            border-radius: 8px;
            color: #718096;
        }

    </style>

</head>

<body>

<div class="container py-5">

    <!-- PAGE HEADER -->

    <div class="d-flex justify-content-between align-items-center mb-4">

        <div>

            <h3 class="page-title">
                <i class="fa-solid fa-calendar-plus me-2"></i>
                Register Foreign Delegation Event
            </h3>

            <p class="text-muted mb-0">
                Create a new delegation visit record.
            </p>

        </div>

        <a href="index.php" class="btn btn-outline-secondary">

            <i class="fa-solid fa-arrow-left me-1"></i>
            Back

        </a>

    </div>

    <div class="main-card">

        <?php if ($error !== ''): ?>

            <div class="alert alert-danger alert-dismissible fade show">

                <i class="fa-solid fa-circle-exclamation me-2"></i>

                <?= e($error) ?>

                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="alert"
                ></button>

            </div>

        <?php endif; ?>

        <form method="POST" id="eventForm">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >

            <!-- EVENT INFORMATION -->

            <h5 class="section-title">

                <i class="fa-solid fa-calendar-days section-icon"></i>
                Event Information

            </h5>

            <div class="row">

                <div class="col-md-6 mb-3">

                    <label class="form-label">
                        Event Title *
                    </label>

                    <input
                        type="text"
                        name="event_title"
                        class="form-control"
                        placeholder="Example: US Ambassador Visit to Sri Lanka"
                        value="<?= e($_POST['event_title'] ?? '') ?>"
                        maxlength="255"
                        required
                    >

                </div>

                <div class="col-md-6 mb-3">

                    <label class="form-label">
                        Delegation Name
                    </label>

                    <input
                        type="text"
                        name="delegation_name"
                        class="form-control"
                        placeholder="Example: US Embassy Delegation"
                        value="<?= e($_POST['delegation_name'] ?? '') ?>"
                        maxlength="200"
                    >

                </div>

                <div class="col-md-6 mb-3">

                    <label class="form-label">
                        Country *
                    </label>

                    <input
                        type="text"
                        name="country"
                        class="form-control"
                        placeholder="Example: United States"
                        value="<?= e($_POST['country'] ?? '') ?>"
                        maxlength="100"
                        required
                    >

                </div>

                <div class="col-md-3 mb-3">

                    <label class="form-label">
                        Start Date *
                    </label>

                    <input
                        type="date"
                        name="start_date"
                        class="form-control"
                        value="<?= e($_POST['start_date'] ?? '') ?>"
                        required
                    >

                </div>

                <div class="col-md-3 mb-3">

                    <label class="form-label">
                        End Date *
                    </label>

                    <input
                        type="date"
                        name="end_date"
                        class="form-control"
                        value="<?= e($_POST['end_date'] ?? '') ?>"
                        required
                    >

                </div>

                <div class="col-12 mb-3">

                    <label class="form-label">
                        Event Description
                    </label>

                    <textarea
                        name="description"
                        class="form-control"
                        rows="4"
                        placeholder="Enter details about the delegation visit..."
                    ><?= e($_POST['description'] ?? '') ?></textarea>

                </div>

            </div>

            <hr class="my-4">

            <!-- ORGANIZATIONS -->

            <h5 class="section-title">

                <i class="fa-solid fa-building section-icon"></i>
                Participating Organizations

            </h5>

            <div class="mb-3">

                <label class="form-label">
                    Select Organizations
                </label>

                <select
                    name="organization_ids[]"
                    id="organization_ids"
                    class="form-select"
                    multiple
                    size="6"
                >

                    <?php foreach ($organizations as $organization): ?>

                        <option
                            value="<?= (int)$organization['id'] ?>"
                            <?= in_array(
                                (int)$organization['id'],
                                $selected_organizations,
                                true
                            ) ? 'selected' : '' ?>
                        >

                            <?= e($organization['organization_name']) ?>
                            (<?= e($organization['country']) ?>)

                        </option>

                    <?php endforeach; ?>

                </select>

                <small class="text-muted">
                    Hold Ctrl (Windows) to select multiple organizations.
                </small>

                <?php if (empty($organizations)): ?>

                    <div class="text-danger small mt-2">
                        No active organizations available.
                        Please register an organization first.
                    </div>

                <?php endif; ?>

            </div>

            <hr class="my-4">

            <!-- PERSONS -->

            <h5 class="section-title">

                <i class="fa-solid fa-users section-icon"></i>
                Participating Persons

            </h5>

            <p class="text-muted small">
                Current representatives of the selected organizations
                will appear below.
            </p>

            <div id="personsContainer" class="persons-container">

                <div class="empty-persons">

                    <i class="fa-solid fa-building fa-2x mb-2"></i>

                    <p class="mb-0">
                        Select organizations to load their current representatives.
                    </p>

                </div>

            </div>

            <hr class="my-4">

            <!-- FORM ACTIONS -->

            <div class="d-flex justify-content-end gap-2">

                <a href="index.php" class="btn btn-light border">
                    Cancel
                </a>

                <button type="submit" class="btn btn-primary px-4">

                    <i class="fa-solid fa-save me-2"></i>
                    Register Event

                </button>

            </div>

        </form>

    </div>

</div>

<script>

const organizationSelect = document.getElementById('organization_ids');

const personsContainer = document.getElementById('personsContainer');

const previouslySelectedPersons = <?= json_encode($selected_persons) ?>;

const previouslySelectedRoles = <?= json_encode($member_roles) ?>;

const memberRoleOptions = <?= json_encode($member_role_options) ?>;

let previouslySelectedHead = <?= (int)$head_of_delegation ?>;

/* =====================================================
   GET SELECTED ORGANIZATIONS
===================================================== */

function getSelectedOrganizations() {

    return Array.from(organizationSelect.selectedOptions)
        .map(option => option.value);

}

/* =====================================================
   HTML ESCAPE
===================================================== */

function escapeHtml(value) {

    return String(value ?? '').replace(/[&<>"']/g, function(character) {

        const entities = {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        };

        return entities[character];

    });

}

/* =====================================================
   LOAD ORGANIZATION PERSONS
===================================================== */

async function loadPersons() {

    const organizationIds = getSelectedOrganizations();

    if (organizationIds.length === 0) {

        personsContainer.innerHTML = `
            <div class="empty-persons">

                <i class="fa-solid fa-building fa-2x mb-2"></i>

                <p class="mb-0">
                    Select organizations to load their current representatives.
                </p>

            </div>
        `;

        return;
    }

    personsContainer.innerHTML = `
        <div class="text-center p-4 text-muted">

            <div class="spinner-border spinner-border-sm me-2"></div>

            Loading persons...

        </div>
    `;

    try {

        const params = new URLSearchParams();

        organizationIds.forEach(id => {
            params.append('organization_ids[]', id);
        });

        const response = await fetch(
            'get_organization_persons.php?' + params.toString()
        );

        if (!response.ok) {
            throw new Error('Unable to load persons.');
        }

        const persons = await response.json();

        if (!Array.isArray(persons)) {
            throw new Error('Invalid server response.');
        }

        if (persons.length === 0) {

            personsContainer.innerHTML = `
                <div class="empty-persons">

                    <i class="fa-solid fa-user-slash fa-2x mb-2"></i>

                    <p class="mb-0">
                        No current persons found for the selected organizations.
                    </p>

                </div>
            `;

            return;
        }

        let html = '';

        persons.forEach(person => {

            const personId = Number(person.id);

            const checked = previouslySelectedPersons
                .map(Number)
                .includes(personId);

            const role = previouslySelectedRoles[personId] || '';

            const isHead = Number(previouslySelectedHead) === personId;

            const designation = person.designations || 'No designation';

            const organization = person.organizations || '';

            let roleOptionsHtml = `
                <option value="">Select Member Role</option>
            `;

            memberRoleOptions.forEach(option => {

                roleOptionsHtml += `
                    <option
                        value="${escapeHtml(option)}"
                        ${role === option ? 'selected' : ''}
                    >
                        ${escapeHtml(option)}
                    </option>
                `;

            });

            html += `

                <div class="person-item">

                    <div class="row align-items-center">

                        <div class="col-md-4">

                            <div class="form-check">

                                <input
                                    class="form-check-input person-checkbox"
                                    type="checkbox"
                                    name="person_ids[]"
                                    value="${personId}"
                                    id="person_${personId}"
                                    ${checked ? 'checked' : ''}
                                >

                                <label
                                    class="form-check-label person-name"
                                    for="person_${personId}"
                                >
                                    ${escapeHtml(person.full_name)}
                                </label>

                            </div>

                            <div class="person-meta ms-4">
                                ${escapeHtml(designation)}
                            </div>

                            <div class="person-meta ms-4">
                                ${escapeHtml(organization)}
                            </div>

                        </div>

                        <div class="col-md-4 mt-3 mt-md-0">

                            <label
                                class="form-label small"
                                for="role_${personId}"
                            >
                                Member Role
                            </label>

                            <select
                                name="member_roles[${personId}]"
                                id="role_${personId}"
                                class="form-select form-select-sm person-role"
                            >
                                ${roleOptionsHtml}
                            </select>

                        </div>

                        <div class="col-md-4 mt-3 mt-md-0">

                            <div class="form-check">

                                <input
                                    class="form-check-input head-radio"
                                    type="radio"
                                    name="head_of_delegation"
                                    value="${personId}"
                                    id="head_${personId}"
                                    ${isHead ? 'checked' : ''}
                                >

                                <label
                                    class="form-check-label small"
                                    for="head_${personId}"
                                >
                                    Head of Delegation
                                </label>

                            </div>

                        </div>

                    </div>

                </div>

            `;

        });

        personsContainer.innerHTML = html;

        /* PERSON CHECKBOX EVENTS */

        document.querySelectorAll('.person-checkbox').forEach(checkbox => {

            checkbox.addEventListener('change', function() {

                const personId = this.value;

                const radio = document.getElementById(
                    'head_' + personId
                );

                if (!this.checked && radio) {

                    radio.checked = false;

                    if (Number(previouslySelectedHead) === Number(personId)) {
                        previouslySelectedHead = 0;
                    }

                }

            });

        });

        /* HEAD OF DELEGATION EVENTS */

        document.querySelectorAll('.head-radio').forEach(radio => {

            radio.addEventListener('change', function() {

                const checkbox = document.getElementById(
                    'person_' + this.value
                );

                if (checkbox) {
                    checkbox.checked = true;
                }

                previouslySelectedHead = Number(this.value);

            });

        });

    } catch (error) {

        console.error(error);

        personsContainer.innerHTML = `
            <div class="alert alert-danger mb-0">

                Unable to load persons.
                Please refresh the page and try again.

            </div>
        `;

    }

}

/* =====================================================
   ORGANIZATION CHANGE
===================================================== */

organizationSelect.addEventListener('change', function() {

    previouslySelectedPersons.length = 0;

    Object.keys(previouslySelectedRoles).forEach(key => {
        delete previouslySelectedRoles[key];
    });

    previouslySelectedHead = 0;

    loadPersons();

});

/* =====================================================
   INITIAL LOAD
===================================================== */

if (getSelectedOrganizations().length > 0) {
    loadPersons();
}

</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
