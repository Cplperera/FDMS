<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

/* =====================================================
   HELPER FUNCTIONS
===================================================== */

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function getIntegerArray($values) {
    if (!is_array($values)) {
        return [];
    }

    return array_values(array_unique(array_filter(
        array_map('intval', $values),
        function ($id) {
            return $id > 0;
        }
    )));
}

function bindDynamicParams($stmt, $types, &$values) {
    $params = [];
    $params[] = $types;

    foreach ($values as $key => $value) {
        $params[] = &$values[$key];
    }

    return call_user_func_array([$stmt, 'bind_param'], $params);
}

/* =====================================================
   VALIDATE EVENT ID
===================================================== */

$event_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$event_id || $event_id <= 0) {
    header("Location: index.php");
    exit();
}

$error = "";
$success = "";

/* =====================================================
   LOAD EVENT
===================================================== */

$stmt = $conn->prepare("
    SELECT
        id,
        event_no,
        event_title,
        delegation_name,
        country,
        start_date,
        end_date,
        description,
        status
    FROM events
    WHERE id = ?
      AND is_deleted = 0
    LIMIT 1
");

$stmt->bind_param("i", $event_id);
$stmt->execute();

$event = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$event) {
    header("Location: index.php");
    exit();
}

/* =====================================================
   LOAD EXISTING ORGANIZATIONS
===================================================== */

$existing_organizations = [];

$stmt = $conn->prepare("
    SELECT
        eo.organization_id,
        eo.notes,
        o.organization_name,
        o.country,
        o.status
    FROM event_organizations eo
    INNER JOIN organizations o
        ON o.id = eo.organization_id
    WHERE eo.event_id = ?
");

$stmt->bind_param("i", $event_id);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $existing_organizations[(int)$row['organization_id']] = $row;
}

$stmt->close();

$existing_organization_ids = array_keys($existing_organizations);

/* =====================================================
   LOAD EXISTING EVENT MEMBERS

   Important:
   Existing Former / Inactive members are also loaded.
   They must not disappear from historical events.
===================================================== */

$existing_members = [];

$stmt = $conn->prepare("
    SELECT
        em.person_id,
        em.member_role,
        em.is_head_of_delegation,
        em.notes,

        p.full_name,
        p.email,
        p.contact_number,
        p.nationality,
        p.status AS person_status,

        (
            SELECT GROUP_CONCAT(
                DISTINCT d.designation_name
                ORDER BY d.designation_name
                SEPARATOR ', '
            )
            FROM person_appointments pa
            INNER JOIN designations d
                ON d.id = pa.designation_id
            WHERE pa.person_id = p.id
        ) AS designations,

        (
            SELECT GROUP_CONCAT(
                DISTINCT o.organization_name
                ORDER BY o.organization_name
                SEPARATOR ', '
            )
            FROM person_appointments pa
            INNER JOIN organizations o
                ON o.id = pa.organization_id
            WHERE pa.person_id = p.id
        ) AS organizations

    FROM event_members em
    INNER JOIN persons p
        ON p.id = em.person_id
    WHERE em.event_id = ?
    ORDER BY em.is_head_of_delegation DESC, p.full_name ASC
");

$stmt->bind_param("i", $event_id);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $person_id = (int)$row['person_id'];

    $existing_members[$person_id] = [
        'id' => $person_id,
        'full_name' => $row['full_name'],
        'email' => $row['email'],
        'contact_number' => $row['contact_number'],
        'nationality' => $row['nationality'],
        'designations' => $row['designations'] ?? '',
        'organizations' => $row['organizations'] ?? '',
        'person_status' => $row['person_status'],
        'member_role' => $row['member_role'] ?? 'Delegation Member',
        'is_head_of_delegation' => (int)$row['is_head_of_delegation'],
        'notes' => $row['notes']
    ];
}

$stmt->close();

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
   LOAD ORGANIZATIONS

   Include Active organizations and already selected
   inactive organizations.
===================================================== */

$organizations = [];

$organization_sql = "
    SELECT id, organization_name, country, status
    FROM organizations
    WHERE status = 'Active'
";

if (!empty($existing_organization_ids)) {
    $organization_sql .= " OR id IN (" .
        implode(',', array_map('intval', $existing_organization_ids)) .
        ")";
}

$organization_sql .= " ORDER BY organization_name ASC";

$organization_result = $conn->query($organization_sql);

if ($organization_result) {
    while ($row = $organization_result->fetch_assoc()) {
        $organizations[] = $row;
    }
}

/* =====================================================
   DEFAULT FORM VALUES
===================================================== */

$form = [
    'event_title' => $event['event_title'],
    'delegation_name' => $event['delegation_name'],
    'country' => $event['country'],
    'start_date' => $event['start_date'],
    'end_date' => $event['end_date'],
    'description' => $event['description']
];

$selected_organization_ids = $existing_organization_ids;
$selected_person_ids = array_keys($existing_members);
$member_roles = [];
$head_of_delegation = 0;

foreach ($existing_members as $person_id => $member) {
    $member_roles[$person_id] = $member['member_role'];

    if ($member['is_head_of_delegation']) {
        $head_of_delegation = $person_id;
    }
}

/* =====================================================
   PROCESS FORM SUBMISSION
===================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $form['event_title'] = trim($_POST['event_title'] ?? '');
    $form['delegation_name'] = trim($_POST['delegation_name'] ?? '');
    $form['country'] = trim($_POST['country'] ?? '');
    $form['start_date'] = trim($_POST['start_date'] ?? '');
    $form['end_date'] = trim($_POST['end_date'] ?? '');
    $form['description'] = trim($_POST['description'] ?? '');

    $selected_organization_ids = getIntegerArray(
        $_POST['organization_ids'] ?? []
    );

    $selected_person_ids = getIntegerArray(
        $_POST['person_ids'] ?? []
    );

    $member_roles = $_POST['member_roles'] ?? [];

    if (!is_array($member_roles)) {
        $member_roles = [];
    }

    $head_of_delegation = (int)($_POST['head_of_delegation'] ?? 0);

    /* ---------------------------------------------
       CSRF VALIDATION
    --------------------------------------------- */

    $csrf_token = $_POST['csrf_token'] ?? '';

    if (
        empty($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $csrf_token)
    ) {
        $error = "Invalid security token. Please refresh the page and try again.";
    }

    /* ---------------------------------------------
       REQUIRED FIELD VALIDATION
    --------------------------------------------- */

    if (!$error) {

        if (
            $form['event_title'] === '' ||
            $form['country'] === '' ||
            $form['start_date'] === '' ||
            $form['end_date'] === ''
        ) {
            $error = "Please complete all required event fields.";
        }
    }

    /* ---------------------------------------------
       DATE VALIDATION
    --------------------------------------------- */

    if (!$error) {

        $start_date_obj = DateTime::createFromFormat(
            '!Y-m-d',
            $form['start_date']
        );

        $end_date_obj = DateTime::createFromFormat(
            '!Y-m-d',
            $form['end_date']
        );

        if (
            !$start_date_obj ||
            $start_date_obj->format('Y-m-d') !== $form['start_date'] ||
            !$end_date_obj ||
            $end_date_obj->format('Y-m-d') !== $form['end_date']
        ) {
            $error = "Please enter valid event dates.";
        } elseif ($form['end_date'] < $form['start_date']) {
            $error = "Event end date cannot be earlier than start date.";
        }
    }

    /* ---------------------------------------------
       VALIDATE SELECTED ORGANIZATIONS

       Existing inactive organizations can remain
       linked to this event.

       Newly selected organizations must be Active.
    --------------------------------------------- */

    if (!$error && !empty($selected_organization_ids)) {

        $placeholders = implode(
            ',',
            array_fill(0, count($selected_organization_ids), '?')
        );

        $sql = "
            SELECT id, status
            FROM organizations
            WHERE id IN ($placeholders)
        ";

        $stmt = $conn->prepare($sql);

        $types = str_repeat('i', count($selected_organization_ids));
        bindDynamicParams($stmt, $types, $selected_organization_ids);

        $stmt->execute();
        $result = $stmt->get_result();

        $found_organizations = [];

        while ($row = $result->fetch_assoc()) {
            $found_organizations[(int)$row['id']] = $row['status'];
        }

        $stmt->close();

        foreach ($selected_organization_ids as $organization_id) {

            if (!isset($found_organizations[$organization_id])) {
                $error = "One or more selected organizations could not be found.";
                break;
            }

            $was_existing = isset($existing_organizations[$organization_id]);

            if (
                !$was_existing &&
                $found_organizations[$organization_id] !== 'Active'
            ) {
                $error = "You cannot add an inactive organization to this event.";
                break;
            }
        }
    }

    /* ---------------------------------------------
       VALIDATE SELECTED PERSONS

       Existing event members can remain even if they
       are Former / Inactive or no longer have a
       current appointment.

       Newly added persons must have an active current
       appointment in one of the selected organizations.
    --------------------------------------------- */

    if (!$error && !empty($selected_person_ids)) {

        $placeholders = implode(
            ',',
            array_fill(0, count($selected_person_ids), '?')
        );

        $sql = "
            SELECT id, full_name, status
            FROM persons
            WHERE id IN ($placeholders)
        ";

        $stmt = $conn->prepare($sql);

        $types = str_repeat('i', count($selected_person_ids));
        bindDynamicParams($stmt, $types, $selected_person_ids);

        $stmt->execute();
        $result = $stmt->get_result();

        $found_persons = [];

        while ($row = $result->fetch_assoc()) {
            $found_persons[(int)$row['id']] = $row;
        }

        $stmt->close();

        foreach ($selected_person_ids as $person_id) {

            if (!isset($found_persons[$person_id])) {
                $error = "One or more selected persons could not be found.";
                break;
            }

            $is_existing_member = isset($existing_members[$person_id]);

            if (!$is_existing_member) {

                if ($found_persons[$person_id]['status'] !== 'Active') {
                    $error = "Only active persons can be added as new event members.";
                    break;
                }

                if (empty($selected_organization_ids)) {
                    $error = "Please select an organization before adding new persons.";
                    break;
                }

                $org_placeholders = implode(
                    ',',
                    array_fill(0, count($selected_organization_ids), '?')
                );

                $validation_values = array_merge(
                    [$person_id],
                    $selected_organization_ids
                );

                $validation_types = 'i' .
                    str_repeat('i', count($selected_organization_ids));

                $appointment_sql = "
                    SELECT COUNT(*) AS total
                    FROM person_appointments pa
                    INNER JOIN organizations o
                        ON o.id = pa.organization_id
                    INNER JOIN designations d
                        ON d.id = pa.designation_id
                    WHERE pa.person_id = ?
                      AND pa.end_date IS NULL
                      AND pa.organization_id IN ($org_placeholders)
                      AND o.status = 'Active'
                      AND d.status = 'Active'
                ";

                $appointment_stmt = $conn->prepare($appointment_sql);

                bindDynamicParams(
                    $appointment_stmt,
                    $validation_types,
                    $validation_values
                );

                $appointment_stmt->execute();

                $appointment_result = $appointment_stmt->get_result();
                $appointment_row = $appointment_result->fetch_assoc();

                $appointment_stmt->close();

                if ((int)$appointment_row['total'] < 1) {
                    $error = "A newly added person must have a current appointment in at least one selected organization.";
                    break;
                }
            }

            /* Member role validation */

            $role = trim($member_roles[$person_id] ?? 'Delegation Member');

            if (
                $role === '' ||
                mb_strlen($role) > 150 ||
                !in_array($role, $member_role_options, true)
            ) {
                $error = "Please select a valid member role for every selected person.";
                break;
            }
        }
    }

    /* ---------------------------------------------
       HEAD OF DELEGATION VALIDATION
    --------------------------------------------- */

    if (!$error && $head_of_delegation > 0) {

        if (!in_array($head_of_delegation, $selected_person_ids, true)) {
            $error = "Head of Delegation must be one of the selected event members.";
        }
    }

    if (!$error && !empty($selected_person_ids) && $head_of_delegation <= 0) {
        $error = "Please select the Head of Delegation.";
    }

    /* ---------------------------------------------
       SAVE EVENT
    --------------------------------------------- */

    if (!$error) {

        try {

            $conn->begin_transaction();

            /* Lock event record */

            $lock_stmt = $conn->prepare("
                SELECT id
                FROM events
                WHERE id = ?
                  AND is_deleted = 0
                FOR UPDATE
            ");

            $lock_stmt->bind_param("i", $event_id);
            $lock_stmt->execute();

            $locked_event = $lock_stmt->get_result()->fetch_assoc();
            $lock_stmt->close();

            if (!$locked_event) {
                throw new Exception("The event could not be found.");
            }

            /* Update event information */

            $delegation_name_db = (
                $form['delegation_name'] !== ''
            ) ? $form['delegation_name'] : null;

            $update_stmt = $conn->prepare("
                UPDATE events
                SET
                    event_title = ?,
                    delegation_name = ?,
                    country = ?,
                    start_date = ?,
                    end_date = ?,
                    description = ?
                WHERE id = ?
            ");

            $update_stmt->bind_param(
                "ssssssi",
                $form['event_title'],
                $delegation_name_db,
                $form['country'],
                $form['start_date'],
                $form['end_date'],
                $form['description'],
                $event_id
            );

            if (!$update_stmt->execute()) {
                throw new Exception("Unable to update event information.");
            }

            $update_stmt->close();

            /* -------------------------------------
               UPDATE EVENT ORGANIZATIONS

               Preserve notes for existing links.
            ------------------------------------- */

            foreach ($selected_organization_ids as $organization_id) {

                if (isset($existing_organizations[$organization_id])) {
                    continue;
                }

                $insert_org_stmt = $conn->prepare("
                    INSERT INTO event_organizations
                        (event_id, organization_id)
                    VALUES (?, ?)
                ");

                $insert_org_stmt->bind_param(
                    "ii",
                    $event_id,
                    $organization_id
                );

                if (!$insert_org_stmt->execute()) {
                    throw new Exception("Unable to add an event organization.");
                }

                $insert_org_stmt->close();
            }

            /* Remove organizations no longer selected */

            if (!empty($selected_organization_ids)) {

                $placeholders = implode(
                    ',',
                    array_fill(0, count($selected_organization_ids), '?')
                );

                $delete_org_sql = "
                    DELETE FROM event_organizations
                    WHERE event_id = ?
                      AND organization_id NOT IN ($placeholders)
                ";

                $delete_org_stmt = $conn->prepare($delete_org_sql);

                $delete_values = array_merge(
                    [$event_id],
                    $selected_organization_ids
                );

                $delete_types = 'i' .
                    str_repeat('i', count($selected_organization_ids));

                bindDynamicParams(
                    $delete_org_stmt,
                    $delete_types,
                    $delete_values
                );

                if (!$delete_org_stmt->execute()) {
                    throw new Exception("Unable to update event organizations.");
                }

                $delete_org_stmt->close();

            } else {

                $delete_org_stmt = $conn->prepare("
                    DELETE FROM event_organizations
                    WHERE event_id = ?
                ");

                $delete_org_stmt->bind_param("i", $event_id);

                if (!$delete_org_stmt->execute()) {
                    throw new Exception("Unable to remove event organizations.");
                }

                $delete_org_stmt->close();
            }

            /* -------------------------------------
               UPDATE EVENT MEMBERS

               Existing members are updated instead
               of deleting and recreating them.

               Their notes and original created_at
               values are therefore preserved.
            ------------------------------------- */

            foreach ($selected_person_ids as $person_id) {

                $role = trim(
                    $member_roles[$person_id] ?? 'Delegation Member'
                );

                $is_head = (
                    $head_of_delegation === $person_id
                ) ? 1 : 0;

                if (isset($existing_members[$person_id])) {

                    $member_stmt = $conn->prepare("
                        UPDATE event_members
                        SET
                            member_role = ?,
                            is_head_of_delegation = ?
                        WHERE event_id = ?
                          AND person_id = ?
                    ");

                    $member_stmt->bind_param(
                        "siii",
                        $role,
                        $is_head,
                        $event_id,
                        $person_id
                    );

                } else {

                    $member_stmt = $conn->prepare("
                        INSERT INTO event_members
                            (
                                event_id,
                                person_id,
                                member_role,
                                is_head_of_delegation
                            )
                        VALUES (?, ?, ?, ?)
                    ");

                    $member_stmt->bind_param(
                        "iisi",
                        $event_id,
                        $person_id,
                        $role,
                        $is_head
                    );
                }

                if (!$member_stmt->execute()) {
                    throw new Exception("Unable to update event members.");
                }

                $member_stmt->close();
            }

            /* Remove members intentionally unchecked */

            if (!empty($selected_person_ids)) {

                $placeholders = implode(
                    ',',
                    array_fill(0, count($selected_person_ids), '?')
                );

                $delete_member_sql = "
                    DELETE FROM event_members
                    WHERE event_id = ?
                      AND person_id NOT IN ($placeholders)
                ";

                $delete_member_stmt = $conn->prepare($delete_member_sql);

                $delete_values = array_merge(
                    [$event_id],
                    $selected_person_ids
                );

                $delete_types = 'i' .
                    str_repeat('i', count($selected_person_ids));

                bindDynamicParams(
                    $delete_member_stmt,
                    $delete_types,
                    $delete_values
                );

                if (!$delete_member_stmt->execute()) {
                    throw new Exception("Unable to remove unselected event members.");
                }

                $delete_member_stmt->close();

            } else {

                $delete_member_stmt = $conn->prepare("
                    DELETE FROM event_members
                    WHERE event_id = ?
                ");

                $delete_member_stmt->bind_param("i", $event_id);

                if (!$delete_member_stmt->execute()) {
                    throw new Exception("Unable to remove event members.");
                }

                $delete_member_stmt->close();
            }

            $conn->commit();

            header(
                "Location: view.php?id=" . $event_id . "&updated=1"
            );
            exit();

        } catch (Throwable $e) {

            $conn->rollback();

            error_log(
                "FDMS Event Update Error: " . $e->getMessage()
            );

            $error = "Event update failed. Please check the system error log or contact the administrator.";
        }
    }
}

/* =====================================================
   PREPARE EXISTING MEMBERS FOR JAVASCRIPT
===================================================== */

$javascript_members = [];

foreach ($existing_members as $person_id => $member) {

    $javascript_members[] = [
        'id' => (int)$person_id,
        'full_name' => $member['full_name'],
        'email' => $member['email'] ?? '',
        'contact_number' => $member['contact_number'] ?? '',
        'designations' => $member['designations'] ?? '',
        'organizations' => $member['organizations'] ?? '',
        'person_status' => $member['person_status'],
        'member_role' => $member['member_role'],
        'is_head_of_delegation' => (int)$member['is_head_of_delegation']
    ];
}

$javascript_existing_ids = array_map(
    'intval',
    array_keys($existing_members)
);

$javascript_selected_orgs = array_map(
    'intval',
    $selected_organization_ids
);

$javascript_selected_persons = array_map(
    'intval',
    $selected_person_ids
);

$javascript_roles = [];

foreach ($member_roles as $person_id => $role) {
    $javascript_roles[(string)(int)$person_id] = $role;
}

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Edit Event | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>
        body {
            background: #f5f7fb;
            font-family: Arial, sans-serif;
        }

        .page-header {
            background: #ffffff;
            padding: 22px 25px;
            border-radius: 12px;
            margin-bottom: 22px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.04);
        }

        .form-card {
            background: #ffffff;
            border-radius: 12px;
            padding: 25px;
            margin-bottom: 22px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.04);
        }

        .section-title {
            font-size: 17px;
            font-weight: 700;
            margin-bottom: 20px;
            color: #263238;
        }

        .form-label {
            font-weight: 600;
            font-size: 14px;
        }

        .required {
            color: #dc3545;
        }

        .event-number {
            background: #eef2ff;
            color: #4338ca;
            padding: 8px 13px;
            border-radius: 7px;
            font-weight: 700;
            display: inline-block;
        }

        .person-card {
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 15px;
            margin-bottom: 12px;
            background: #fff;
        }

        .person-card:hover {
            border-color: #9ca3af;
        }

        .person-name {
            font-weight: 700;
            color: #263238;
        }

        .person-meta {
            font-size: 12px;
            color: #64748b;
            margin-top: 4px;
        }

        .member-controls {
            margin-top: 13px;
            padding-top: 12px;
            border-top: 1px solid #edf0f4;
        }

        .status-former {
            background: #fff3cd;
            color: #856404;
        }

        .status-active {
            background: #d1e7dd;
            color: #0f5132;
        }

        .help-text {
            font-size: 12px;
            color: #64748b;
        }

        .empty-members {
            background: #f8fafc;
            border: 1px dashed #cbd5e1;
            border-radius: 10px;
            padding: 25px;
            text-align: center;
            color: #64748b;
        }

        .sticky-actions {
            position: sticky;
            bottom: 0;
            background: rgba(245,247,251,0.96);
            padding: 15px 0;
            z-index: 10;
        }
    </style>
</head>

<body>

<div class="container-fluid px-4 py-4">

    <!-- PAGE HEADER -->

    <div class="page-header">

        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">

            <div>
                <h4 class="mb-2">
                    <i class="fa-solid fa-pen-to-square me-2 text-primary"></i>
                    Edit Event
                </h4>

                <div class="text-muted small">
                    Update event information, participating organizations and delegation members.
                </div>
            </div>

            <div class="d-flex align-items-center gap-2">

                <span class="event-number">
                    <?= e($event['event_no']); ?>
                </span>

                <a href="view.php?id=<?= (int)$event_id; ?>"
                   class="btn btn-outline-secondary">
                    <i class="fa-solid fa-arrow-left me-1"></i>
                    Back to Event
                </a>

            </div>

        </div>

    </div>

    <!-- ERROR MESSAGE -->

    <?php if ($error): ?>

        <div class="alert alert-danger">
            <i class="fa-solid fa-circle-exclamation me-2"></i>
            <?= e($error); ?>
        </div>

    <?php endif; ?>

    <form method="POST" id="eventEditForm">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= e($_SESSION['csrf_token']); ?>"
        >

        <!-- EVENT INFORMATION -->

        <div class="form-card">

            <h5 class="section-title">
                <i class="fa-solid fa-calendar-days me-2 text-primary"></i>
                Event Information
            </h5>

            <div class="row g-3">

                <div class="col-md-6">

                    <label class="form-label">Event Number</label>

                    <input
                        type="text"
                        class="form-control"
                        value="<?= e($event['event_no']); ?>"
                        readonly
                    >

                    <div class="help-text mt-1">
                        Event number cannot be changed.
                    </div>

                </div>

                <div class="col-md-6">

                    <label class="form-label">
                        Event Title <span class="required">*</span>
                    </label>

                    <input
                        type="text"
                        name="event_title"
                        class="form-control"
                        maxlength="255"
                        value="<?= e($form['event_title']); ?>"
                        required
                    >

                </div>

                <div class="col-md-6">

                    <label class="form-label">Delegation Name</label>

                    <input
                        type="text"
                        name="delegation_name"
                        class="form-control"
                        maxlength="255"
                        value="<?= e($form['delegation_name']); ?>"
                        placeholder="Enter delegation name"
                    >

                </div>

                <div class="col-md-6">

                    <label class="form-label">
                        Country <span class="required">*</span>
                    </label>

                    <input
                        type="text"
                        name="country"
                        class="form-control"
                        maxlength="100"
                        value="<?= e($form['country']); ?>"
                        required
                    >

                </div>

                <div class="col-md-6">

                    <label class="form-label">
                        Start Date <span class="required">*</span>
                    </label>

                    <input
                        type="date"
                        name="start_date"
                        class="form-control"
                        value="<?= e($form['start_date']); ?>"
                        required
                    >

                </div>

                <div class="col-md-6">

                    <label class="form-label">
                        End Date <span class="required">*</span>
                    </label>

                    <input
                        type="date"
                        name="end_date"
                        class="form-control"
                        value="<?= e($form['end_date']); ?>"
                        required
                    >

                </div>

                <div class="col-12">

                    <label class="form-label">Event Description</label>

                    <textarea
                        name="description"
                        class="form-control"
                        rows="4"
                        placeholder="Enter event description"
                    ><?= e($form['description']); ?></textarea>

                </div>

            </div>

        </div>

        <!-- ORGANIZATIONS -->

        <div class="form-card">

            <h5 class="section-title">
                <i class="fa-solid fa-building me-2 text-primary"></i>
                Participating Organizations
            </h5>

            <p class="help-text">
                Select the organizations participating in this event.
                Existing inactive organizations are retained for historical records.
            </p>

            <select
                name="organization_ids[]"
                id="organization_ids"
                class="form-select"
                multiple
                size="7"
            >

                <?php foreach ($organizations as $organization): ?>

                    <?php
                    $organization_id = (int)$organization['id'];

                    $is_selected = in_array(
                        $organization_id,
                        $selected_organization_ids,
                        true
                    );
                    ?>

                    <option
                        value="<?= $organization_id; ?>"
                        <?= $is_selected ? 'selected' : ''; ?>
                    >
                        <?= e($organization['organization_name']); ?>
                        — <?= e($organization['country']); ?>
                        <?= $organization['status'] === 'Inactive' ? ' (Inactive - Existing)' : ''; ?>
                    </option>

                <?php endforeach; ?>

            </select>

            <div class="help-text mt-2">
                Hold Ctrl (Windows) to select multiple organizations.
            </div>

        </div>

        <!-- DELEGATION MEMBERS -->

        <div class="form-card">

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">

                <h5 class="section-title mb-0">
                    <i class="fa-solid fa-users me-2 text-primary"></i>
                    Delegation Members
                </h5>

                <span class="badge bg-primary" id="memberCount">
                    0 Members
                </span>

            </div>

            <div class="alert alert-info small">

                <i class="fa-solid fa-circle-info me-2"></i>

                Existing event members are preserved, including Former members.
                New members must have a current appointment in one of the selected organizations.

            </div>

            <div id="membersContainer">

                <div class="empty-members">
                    <i class="fa-solid fa-users fa-2x mb-2"></i>
                    <div>Loading delegation members...</div>
                </div>

            </div>

        </div>

        <!-- ACTION BUTTONS -->

        <div class="sticky-actions">

            <div class="d-flex flex-wrap justify-content-end gap-2">

                <a
                    href="view.php?id=<?= (int)$event_id; ?>"
                    class="btn btn-outline-secondary"
                >
                    Cancel
                </a>

                <button
                    type="submit"
                    class="btn btn-primary px-4"
                    id="updateEventBtn"
                >
                    <i class="fa-solid fa-floppy-disk me-2"></i>
                    Update Event
                </button>

            </div>

        </div>

    </form>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>

/* =====================================================
   JAVASCRIPT DATA
===================================================== */

const existingMembers = <?= json_encode(
    $javascript_members,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
); ?>;

const existingMemberIds = <?= json_encode($javascript_existing_ids); ?>;

const initialSelectedPersonIds = <?= json_encode($javascript_selected_persons); ?>;

const initialRoles = <?= json_encode(
    $javascript_roles,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
); ?>;

const initialHeadOfDelegation = <?= (int)$head_of_delegation; ?>;

const memberRoleOptions = <?= json_encode($member_role_options); ?>;

/* =====================================================
   MEMBER STATE
===================================================== */

const membersContainer = document.getElementById('membersContainer');

const organizationSelect = document.getElementById('organization_ids');

const memberCache = {};

const selectedMembers = {};

const memberRoles = {};

let headOfDelegation = initialHeadOfDelegation;

/* Load existing members into cache */

existingMembers.forEach(function(person) {

    const id = parseInt(person.id);

    memberCache[id] = person;

});

/* Restore selected member states */

initialSelectedPersonIds.forEach(function(id) {

    id = parseInt(id);

    selectedMembers[id] = true;

});

/* Restore roles */

Object.keys(initialRoles).forEach(function(id) {

    memberRoles[id] = initialRoles[id];

});

/* =====================================================
   HTML ESCAPE
===================================================== */

function escapeHtml(value) {

    return String(value ?? '').replace(/[&<>"']/g, function(character) {

        return {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        }[character];

    });

}

/* =====================================================
   CAPTURE CURRENT FORM STATE

   Preserve checked persons and their roles when
   organization selection changes.
===================================================== */

function captureCurrentMembers() {

    document.querySelectorAll('.member-checkbox').forEach(function(checkbox) {

        const id = parseInt(checkbox.value);

        selectedMembers[id] = checkbox.checked;

    });

    document.querySelectorAll('.member-role-select').forEach(function(select) {

        const id = parseInt(select.dataset.personId);

        memberRoles[id] = select.value;

    });

    const selectedHead = document.querySelector(
        'input[name="head_of_delegation"]:checked'
    );

    if (selectedHead) {
        headOfDelegation = parseInt(selectedHead.value);
    }

}

/* =====================================================
   RENDER MEMBERS
===================================================== */

function renderMembers(ajaxPersons = []) {

    const availablePersons = {};

    /* Add existing event members first */

    existingMembers.forEach(function(person) {

        const id = parseInt(person.id);

        availablePersons[id] = person;

    });

    /* Add persons returned by AJAX */

    ajaxPersons.forEach(function(person) {

        const id = parseInt(person.id);

        memberCache[id] = {
            ...memberCache[id],
            ...person
        };

        availablePersons[id] = memberCache[id];

    });

    /* Add previously selected persons from cache */

    Object.keys(selectedMembers).forEach(function(id) {

        if (
            selectedMembers[id] &&
            memberCache[id]
        ) {
            availablePersons[id] = memberCache[id];
        }

    });

    const persons = Object.values(availablePersons).sort(function(a, b) {

        return String(a.full_name).localeCompare(String(b.full_name));

    });

    if (persons.length === 0) {

        membersContainer.innerHTML = `
            <div class="empty-members">
                <i class="fa-solid fa-user-plus fa-2x mb-2"></i>
                <div>No persons available.</div>
                <div class="help-text mt-1">
                    Select an organization to load its current representatives.
                </div>
            </div>
        `;

        updateMemberCount();

        return;
    }

    let html = '';

    persons.forEach(function(person) {

        const id = parseInt(person.id);

        const checked = selectedMembers[id] === true;

        const isExisting = existingMemberIds.includes(id);

        const personStatus = person.person_status || 'Active';

        const isFormer = (
            personStatus === 'Inactive' ||
            (isExisting && !ajaxPersons.some(function(item) {
                return parseInt(item.id) === id;
            }))
        );

        const statusBadge = isFormer
            ? '<span class="badge status-former ms-2">Former / Existing</span>'
            : '<span class="badge status-active ms-2">Active</span>';

        const role = memberRoles[id] ||
            person.member_role ||
            'Delegation Member';

        const roleOptions = memberRoleOptions.map(function(option) {

            return `
                <option
                    value="${escapeHtml(option)}"
                    ${role === option ? 'selected' : ''}
                >
                    ${escapeHtml(option)}
                </option>
            `;

        }).join('');

        const headChecked = (
            headOfDelegation === id &&
            checked
        ) ? 'checked' : '';

        html += `
            <div class="person-card">

                <div class="row align-items-start">

                    <div class="col-md-8">

                        <div class="form-check">

                            <input
                                type="checkbox"
                                class="form-check-input member-checkbox"
                                id="person_${id}"
                                name="person_ids[]"
                                value="${id}"
                                ${checked ? 'checked' : ''}
                            >

                            <label
                                class="form-check-label person-name"
                                for="person_${id}"
                            >
                                ${escapeHtml(person.full_name)}
                                ${statusBadge}
                            </label>

                        </div>

                        <div class="person-meta ms-4">

                            ${person.designations
                                ? '<div><i class="fa-solid fa-id-card me-1"></i>' +
                                    escapeHtml(person.designations) +
                                  '</div>'
                                : ''
                            }

                            ${person.organizations
                                ? '<div><i class="fa-solid fa-building me-1"></i>' +
                                    escapeHtml(person.organizations) +
                                  '</div>'
                                : ''
                            }

                            ${person.email
                                ? '<div><i class="fa-solid fa-envelope me-1"></i>' +
                                    escapeHtml(person.email) +
                                  '</div>'
                                : ''
                            }

                            ${person.contact_number
                                ? '<div><i class="fa-solid fa-phone me-1"></i>' +
                                    escapeHtml(person.contact_number) +
                                  '</div>'
                                : ''
                            }

                        </div>

                    </div>

                    <div class="col-md-4 member-controls">

                        <label class="form-label small">
                            Member Role
                        </label>

                        <select
                            class="form-select form-select-sm member-role-select"
                            name="member_roles[${id}]"
                            data-person-id="${id}"
                            ${checked ? '' : 'disabled'}
                        >
                            ${roleOptions}
                        </select>

                        <div class="form-check mt-2">

                            <input
                                type="radio"
                                class="form-check-input head-radio"
                                name="head_of_delegation"
                                id="head_${id}"
                                value="${id}"
                                ${headChecked}
                                ${checked ? '' : 'disabled'}
                            >

                            <label
                                class="form-check-label small"
                                for="head_${id}"
                            >
                                Head of Delegation
                            </label>

                        </div>

                    </div>

                </div>

            </div>
        `;

    });

    membersContainer.innerHTML = html;

    attachMemberEvents();

    updateMemberCount();

}

/* =====================================================
   MEMBER EVENTS
===================================================== */

function attachMemberEvents() {

    document.querySelectorAll('.member-checkbox').forEach(function(checkbox) {

        checkbox.addEventListener('change', function() {

            const id = parseInt(this.value);

            selectedMembers[id] = this.checked;

            const roleSelect = document.querySelector(
                '.member-role-select[data-person-id="' + id + '"]'
            );

            const headRadio = document.getElementById('head_' + id);

            if (roleSelect) {
                roleSelect.disabled = !this.checked;
            }

            if (headRadio) {
                headRadio.disabled = !this.checked;
            }

            if (!this.checked && headOfDelegation === id) {

                headOfDelegation = 0;

                if (headRadio) {
                    headRadio.checked = false;
                }

            }

            updateMemberCount();

        });

    });

    document.querySelectorAll('.member-role-select').forEach(function(select) {

        select.addEventListener('change', function() {

            const id = parseInt(this.dataset.personId);

            memberRoles[id] = this.value;

        });

    });

    document.querySelectorAll('.head-radio').forEach(function(radio) {

        radio.addEventListener('change', function() {

            if (this.checked) {
                headOfDelegation = parseInt(this.value);
            }

        });

    });

}

/* =====================================================
   MEMBER COUNT
===================================================== */

function updateMemberCount() {

    const count = Object.keys(selectedMembers).filter(function(id) {

        return selectedMembers[id] === true;

    }).length;

    document.getElementById('memberCount').textContent =
        count + (count === 1 ? ' Member' : ' Members');

}

/* =====================================================
   LOAD PERSONS USING EXISTING AJAX ENDPOINT
===================================================== */

async function loadOrganizationPersons() {

    captureCurrentMembers();

    const selectedOrganizations = Array.from(
        organizationSelect.selectedOptions
    ).map(function(option) {
        return option.value;
    });

    if (selectedOrganizations.length === 0) {

        renderMembers([]);

        return;
    }

    membersContainer.innerHTML = `
        <div class="empty-members">
            <div class="spinner-border spinner-border-sm text-primary mb-2"></div>
            <div>Loading persons...</div>
        </div>
    `;

    const params = new URLSearchParams();

    selectedOrganizations.forEach(function(id) {

        params.append('organization_ids[]', id);

    });

    try {

        const response = await fetch(
            'get_organization_persons.php?' + params.toString()
        );

        if (!response.ok) {
            throw new Error('Unable to load persons.');
        }

        const persons = await response.json();

        if (!Array.isArray(persons)) {
            throw new Error('Invalid person data received.');
        }

        renderMembers(persons);

    } catch (error) {

        console.error(error);

        renderMembers([]);

        membersContainer.innerHTML += `
            <div class="alert alert-danger mt-3">
                Unable to load current organization members.
                Please refresh the page and try again.
            </div>
        `;

    }

}

/* =====================================================
   ORGANIZATION CHANGE
===================================================== */

organizationSelect.addEventListener('change', function() {

    loadOrganizationPersons();

});

/* =====================================================
   FORM SUBMISSION
===================================================== */

document.getElementById('eventEditForm').addEventListener('submit', function(event) {

    captureCurrentMembers();

    const selectedCount = Object.keys(selectedMembers).filter(function(id) {

        return selectedMembers[id] === true;

    }).length;

    if (selectedCount > 0 && headOfDelegation <= 0) {

        event.preventDefault();

        alert('Please select the Head of Delegation.');

        return;
    }

    if (
        headOfDelegation > 0 &&
        selectedMembers[headOfDelegation] !== true
    ) {

        event.preventDefault();

        alert('Head of Delegation must be one of the selected members.');

        return;
    }

    const button = document.getElementById('updateEventBtn');

    button.disabled = true;

    button.innerHTML = `
        <span class="spinner-border spinner-border-sm me-2"></span>
        Updating...
    `;

});

/* =====================================================
   INITIAL LOAD
===================================================== */

loadOrganizationPersons();

</script>

</body>
</html>