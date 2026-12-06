<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

/* =====================================================
   HELPER FUNCTIONS
===================================================== */

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function displayDate($date) {
    if (empty($date) || $date === '0000-00-00') {
        return '-';
    }

    $timestamp = strtotime($date);
    return $timestamp ? date('d M Y', $timestamp) : $date;
}

function displayTime($time) {
    if (empty($time)) {
        return 'Not specified';
    }

    $timestamp = strtotime($time);
    return $timestamp ? date('h:i A', $timestamp) : $time;
}

/* =====================================================
   VALIDATE EVENT ID
===================================================== */

$event_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$event_id || $event_id < 1) {
    die("Invalid Event ID.");
}

/* =====================================================
   AUTOMATICALLY UPDATE EVENT STATUS
===================================================== */

$status_stmt = $conn->prepare("
    UPDATE events
    SET status = CASE
        WHEN end_date < CURDATE() THEN 'Completed'
        WHEN start_date > CURDATE() THEN 'Planned'
        ELSE 'Ongoing'
    END
    WHERE id = ?
      AND is_deleted = 0
      AND status <> 'Cancelled'
");

if ($status_stmt) {
    $status_stmt->bind_param("i", $event_id);

    if (!$status_stmt->execute()) {
        error_log("FDMS Event Status Update Error: " . $status_stmt->error);
    }

    $status_stmt->close();
}

/* =====================================================
   GET EVENT DETAILS
===================================================== */

$stmt = $conn->prepare("
    SELECT
        e.*,
        u.full_name AS created_by_name
    FROM events e
    LEFT JOIN users u ON e.created_by = u.id
    WHERE e.id = ?
      AND e.is_deleted = 0
    LIMIT 1
");

$stmt->bind_param("i", $event_id);
$stmt->execute();

$event = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$event) {
    die("Event not found.");
}

/* =====================================================
   EVENT STATUS BADGE
===================================================== */

$event_status_class = 'bg-secondary';

switch ($event['status']) {
    case 'Planned':
        $event_status_class = 'bg-info text-dark';
        break;

    case 'Ongoing':
        $event_status_class = 'bg-success';
        break;

    case 'Completed':
        $event_status_class = 'bg-secondary';
        break;

    case 'Cancelled':
        $event_status_class = 'bg-danger';
        break;
}

/* =====================================================
   GET PARTICIPATING ORGANIZATIONS
===================================================== */

$organizations = [];

$stmt = $conn->prepare("
    SELECT
        o.id,
        o.organization_name,
        o.organization_type,
        o.country
    FROM event_organizations eo
    INNER JOIN organizations o
        ON eo.organization_id = o.id
    WHERE eo.event_id = ?
    ORDER BY o.organization_name ASC
");

$stmt->bind_param("i", $event_id);
$stmt->execute();

$organization_result = $stmt->get_result();

while ($row = $organization_result->fetch_assoc()) {
    $organizations[] = $row;
}

$stmt->close();

$organization_count = count($organizations);

/* =====================================================
   GET DELEGATION MEMBERS
===================================================== */

$members = [];

$stmt = $conn->prepare("
    SELECT
        em.id AS event_member_id,
        em.person_id,
        em.member_role,
        em.is_head_of_delegation,

        p.full_name,
        p.nationality,
        p.email,
        p.contact_number,

        (
            SELECT GROUP_CONCAT(
                DISTINCT d.designation_name
                ORDER BY d.designation_name
                SEPARATOR ', '
            )
            FROM person_appointments pa
            INNER JOIN designations d
                ON pa.designation_id = d.id
            WHERE pa.person_id = p.id
              AND pa.start_date <= ?
              AND (
                    pa.end_date IS NULL
                    OR pa.end_date >= ?
              )
        ) AS member_designations,

        (
            SELECT GROUP_CONCAT(
                DISTINCT o.organization_name
                ORDER BY o.organization_name
                SEPARATOR ', '
            )
            FROM person_appointments pa
            INNER JOIN organizations o
                ON pa.organization_id = o.id
            WHERE pa.person_id = p.id
              AND pa.start_date <= ?
              AND (
                    pa.end_date IS NULL
                    OR pa.end_date >= ?
              )
        ) AS member_organizations

    FROM event_members em

    INNER JOIN persons p
        ON em.person_id = p.id

    WHERE em.event_id = ?

    ORDER BY
        em.is_head_of_delegation DESC,
        p.full_name ASC
");

$stmt->bind_param(
    "ssssi",
    $event['end_date'],
    $event['start_date'],
    $event['end_date'],
    $event['start_date'],
    $event_id
);

$stmt->execute();

$member_result = $stmt->get_result();

while ($row = $member_result->fetch_assoc()) {
    $members[] = $row;
}

$stmt->close();

$member_count = count($members);

/* =====================================================
   GET RELATED INCIDENTS
===================================================== */

$incidents = [];

$stmt = $conn->prepare("
    SELECT
        i.id,
        i.incident_no,
        i.incident_date,
        i.incident_time,
        i.incident_title,
        i.location_country,
        i.location_district,
        i.location_city,
        i.location_name,
        i.status,
        g.group_name,
        t.type_name,
        s.subtype_name

    FROM event_incidents i

    LEFT JOIN incident_groups g
        ON i.group_id = g.id

    LEFT JOIN incident_types t
        ON i.type_id = t.id

    LEFT JOIN incident_subtypes s
        ON i.subtype_id = s.id

    WHERE i.event_id = ?
      AND i.is_deleted = 0

    ORDER BY
        i.incident_date ASC,
        i.incident_time ASC,
        i.id ASC
");

$stmt->bind_param("i", $event_id);
$stmt->execute();

$incident_result = $stmt->get_result();

while ($row = $incident_result->fetch_assoc()) {
    $incidents[] = $row;
}

$stmt->close();

$incident_count = count($incidents);

/* =====================================================
   GET INCIDENT PHOTOS
   Photos are loaded from incident_attachments only.
===================================================== */

$incident_photos = [];

if ($incident_count > 0) {
    $incident_ids = array_map('intval', array_column($incidents, 'id'));
    $placeholders = implode(',', array_fill(0, count($incident_ids), '?'));
    $types = str_repeat('i', count($incident_ids));

    $photo_sql = "
        SELECT
            id,
            incident_id,
            image_number,
            original_filename,
            stored_filename,
            file_path,
            mime_type,
            file_size,
            created_at
        FROM incident_attachments
        WHERE incident_id IN ($placeholders)
        ORDER BY incident_id ASC, image_number ASC, id ASC
    ";

    $photo_stmt = $conn->prepare($photo_sql);

    if ($photo_stmt) {
        $photo_stmt->bind_param($types, ...$incident_ids);
        $photo_stmt->execute();

        $photo_result = $photo_stmt->get_result();

        while ($photo = $photo_result->fetch_assoc()) {
            $photo['file_path'] = str_replace('\\', '/', $photo['file_path']);
            $incident_photos[(int)$photo['incident_id']][] = $photo;
        }

        $photo_stmt->close();
    } else {
        error_log("FDMS Incident Photo Query Error: " . $conn->error);
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Event Details | FDMS</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">

    <style>

        body {
            background-color: #f4f7fe;
            color: #2b3674;
        }

        .page-title {
            font-weight: 700;
            color: #2b3674;
        }

        .section-card {
            border: none;
            border-radius: 14px;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05);
            overflow: hidden;
        }

        .section-card > .card-header {
            background: #ffffff;
            border-bottom: 1px solid #edf0f5;
            padding: 18px 22px;
        }

        .section-card > .card-body {
            padding: 24px;
        }

        .detail-label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: #8a94a6;
            margin-bottom: 6px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }

        .detail-value {
            font-size: 15px;
            font-weight: 600;
            color: #2b3674;
            word-break: break-word;
        }

        .event-number {
            font-size: 20px;
            font-weight: 700;
            color: #4318ff;
        }

        /* Organization Cards */

        .organization-card {
            height: 100%;
            background: #ffffff;
            border: 1px solid #e8ecf4;
            border-radius: 12px;
            padding: 18px;
            transition: all 0.2s ease;
        }

        .organization-card:hover {
            border-color: #4318ff;
            box-shadow: 0 6px 18px rgba(67, 24, 255, 0.07);
        }

        .organization-icon {
            width: 42px;
            height: 42px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f0edff;
            color: #4318ff;
            border-radius: 10px;
            font-size: 18px;
            flex-shrink: 0;
        }

        .organization-name {
            font-size: 15px;
            font-weight: 700;
            color: #2b3674;
            word-break: break-word;
        }

        /* Member Cards */

        .member-card {
            height: 100%;
            background: #ffffff;
            border: 1px solid #e8ecf4;
            border-radius: 12px;
            padding: 20px;
            transition: all 0.2s ease;
        }

        .member-card:hover {
            border-color: #4318ff;
            box-shadow: 0 6px 18px rgba(67, 24, 255, 0.07);
        }

        .member-avatar {
            width: 48px;
            height: 48px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f0edff;
            color: #4318ff;
            font-size: 20px;
            flex-shrink: 0;
        }

        .member-name {
            font-size: 16px;
            font-weight: 700;
            color: #2b3674;
            word-break: break-word;
        }

        .member-info {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin-top: 12px;
            font-size: 13px;
            color: #596579;
        }

        .member-info i {
            width: 16px;
            margin-top: 3px;
            color: #4318ff;
        }

        .head-badge {
            background: #fff3cd;
            color: #856404;
            border: 1px solid #ffe69c;
        }

        /* Incident Preview Cards */

        .incident-card {
            height: 100%;
            background: #ffffff;
            border: 1px solid #e8ecf4;
            border-radius: 12px;
            transition: all 0.2s ease;
        }

        .incident-card:hover {
            border-color: #4318ff;
            box-shadow: 0 6px 18px rgba(67, 24, 255, 0.08);
            transform: translateY(-2px);
        }

        .incident-card-body {
            padding: 20px;
        }

        .incident-number {
            font-size: 12px;
            font-weight: 700;
            color: #4318ff;
            background: #f0edff;
            padding: 6px 10px;
            border-radius: 6px;
            display: inline-block;
        }

        .incident-title {
            font-size: 17px;
            font-weight: 700;
            color: #2b3674;
            margin-top: 14px;
            margin-bottom: 16px;
        }

        .incident-info {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin-bottom: 12px;
            font-size: 13px;
            color: #596579;
        }

        .incident-info i {
            width: 16px;
            margin-top: 3px;
            color: #4318ff;
        }

        .incident-info strong {
            color: #344054;
        }

        .incident-photos {
            border-top: 1px solid #edf0f5;
            margin-top: 16px;
            padding-top: 14px;
        }

        .incident-photos-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            margin-bottom: 10px;
            color: #344054;
            font-size: 13px;
            font-weight: 700;
        }

        .incident-photo-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 8px;
        }

        .incident-photo-link {
            display: block;
            position: relative;
            overflow: hidden;
            border-radius: 8px;
            border: 1px solid #e8ecf4;
            background: #f4f7fe;
            aspect-ratio: 1 / 1;
        }

        .incident-photo-link img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
            transition: transform 0.2s ease;
        }

        .incident-photo-link:hover img {
            transform: scale(1.06);
        }

        .incident-photo-reference {
            font-size: 10px;
            color: #596579;
            margin-top: 5px;
            overflow-wrap: anywhere;
            line-height: 1.35;
        }

        .no-incident-photos {
            background: #f8f9fc;
            border: 1px dashed #d8deea;
            border-radius: 8px;
            padding: 10px;
            color: #8a94a6;
            font-size: 12px;
            text-align: center;
        }

        .incident-footer {
            border-top: 1px solid #edf0f5;
            padding-top: 14px;
            margin-top: 15px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
        }

        .empty-state {
            padding: 55px 20px;
            text-align: center;
        }

        .empty-state i {
            color: #c5cad5;
        }

        @media (max-width: 576px) {

            .section-card > .card-body {
                padding: 16px;
            }

            .incident-card-body {
                padding: 16px;
            }

        }

    </style>

</head>

<body>

<div class="container-fluid py-4">

    <!-- PAGE HEADER -->

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">

        <div>

            <h3 class="page-title mb-1">
                <i class="fa-solid fa-calendar-check me-2"></i>
                Event Details
            </h3>

            <div class="text-muted">
                Foreign Delegation Management System
            </div>

        </div>

        <div class="d-flex flex-wrap gap-2">

            <a href="edit.php?id=<?= (int)$event_id ?>"
               class="btn btn-primary">

                <i class="fa-solid fa-pen-to-square me-1"></i>
                Edit Event

            </a>

            <a href="index.php" class="btn btn-outline-secondary">

                <i class="fa-solid fa-arrow-left me-1"></i>
                Back to Events

            </a>

        </div>

    </div>

    <!-- SUCCESS ALERT -->

    <?php if (isset($_GET['incident_created']) && $_GET['incident_created'] == '1'): ?>

        <div class="alert alert-success alert-dismissible fade show" role="alert">

            <i class="fa-solid fa-circle-check me-2"></i>

            <strong>Success!</strong>
            Incident registered successfully.

            <button type="button"
                    class="btn-close"
                    data-bs-dismiss="alert"
                    aria-label="Close">
            </button>

        </div>

    <?php endif; ?>

    <?php if (isset($_GET['updated']) && $_GET['updated'] == '1'): ?>

        <div class="alert alert-success alert-dismissible fade show" role="alert">

            <i class="fa-solid fa-circle-check me-2"></i>

            <strong>Success!</strong>
            Event updated successfully.

            <button type="button"
                    class="btn-close"
                    data-bs-dismiss="alert"
                    aria-label="Close">
            </button>

        </div>

    <?php endif; ?>


    <!-- EVENT INFORMATION -->

    <div class="card section-card mb-4">

        <div class="card-header">

            <h5 class="mb-0 fw-bold">

                <i class="fa-solid fa-circle-info me-2 text-primary"></i>
                Event Information

            </h5>

        </div>

        <div class="card-body">

            <div class="row g-4">

                <div class="col-md-6 col-lg-3">

                    <span class="detail-label">Event Number</span>

                    <div class="event-number">
                        <?= e($event['event_no']) ?>
                    </div>

                </div>

                <div class="col-md-6 col-lg-3">

                    <span class="detail-label">Event Status</span>

                    <div>
                        <span class="badge <?= $event_status_class ?> px-3 py-2">
                            <?= e($event['status']) ?>
                        </span>
                    </div>

                </div>

                <div class="col-md-6 col-lg-3">

                    <span class="detail-label">Event Title</span>

                    <div class="detail-value">
                        <?= e($event['event_title']) ?>
                    </div>

                </div>

                <div class="col-md-6 col-lg-3">

                    <span class="detail-label">Delegation / Visitor</span>

                    <div class="detail-value">
                        <?= e($event['delegation_name'] ?: '-') ?>
                    </div>

                </div>

                <div class="col-md-6 col-lg-3">

                    <span class="detail-label">Country</span>

                    <div class="detail-value">
                        <?= e($event['country'] ?: '-') ?>
                    </div>

                </div>

                <div class="col-md-6 col-lg-3">

                    <span class="detail-label">Created By</span>

                    <div class="detail-value">
                        <?= e($event['created_by_name'] ?? 'Unknown') ?>
                    </div>

                </div>

                <div class="col-md-6 col-lg-3">

                    <span class="detail-label">Start Date</span>

                    <div class="detail-value">
                        <?= e(displayDate($event['start_date'])) ?>
                    </div>

                </div>

                <div class="col-md-6 col-lg-3">

                    <span class="detail-label">End Date</span>

                    <div class="detail-value">
                        <?= e(displayDate($event['end_date'])) ?>
                    </div>

                </div>

                <div class="col-12">

                    <span class="detail-label">Description</span>

                    <div class="detail-value fw-normal">
                        <?= !empty($event['description'])
                            ? nl2br(e($event['description']))
                            : 'No description' ?>
                    </div>

                </div>

            </div>

        </div>

    </div>


    <!-- PARTICIPATING ORGANIZATIONS -->

    <div class="card section-card mb-4">

        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">

            <div>

                <h5 class="mb-1 fw-bold">

                    <i class="fa-solid fa-building me-2 text-primary"></i>
                    Participating Organizations

                </h5>

                <small class="text-muted">
                    Total Organizations:
                    <strong><?= (int)$organization_count ?></strong>
                </small>

            </div>

        </div>

        <div class="card-body">

            <?php if ($organization_count === 0): ?>

                <div class="empty-state">

                    <i class="fa-solid fa-building fa-3x mb-3"></i>

                    <h5 class="fw-bold">
                        No Organizations Added
                    </h5>

                    <p class="text-muted mb-0">
                        No organizations have been linked to this event.
                    </p>

                </div>

            <?php else: ?>

                <div class="row g-3">

                    <?php foreach ($organizations as $organization): ?>

                        <div class="col-12 col-md-6 col-xl-4">

                            <div class="organization-card">

                                <div class="d-flex align-items-start gap-3">

                                    <div class="organization-icon">
                                        <i class="fa-solid fa-building"></i>
                                    </div>

                                    <div class="flex-grow-1">

                                        <div class="organization-name">
                                            <?= e($organization['organization_name']) ?>
                                        </div>

                                        <div class="small text-muted mt-1">
                                            <?= e($organization['organization_type'] ?: 'Organization') ?>
                                        </div>

                                        <div class="small text-muted mt-2">

                                            <i class="fa-solid fa-globe me-1"></i>

                                            <?= e($organization['country']) ?>

                                        </div>

                                    </div>

                                </div>

                            </div>

                        </div>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

        </div>

    </div>


    <!-- DELEGATION MEMBERS -->

    <div class="card section-card mb-4">

        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">

            <div>

                <h5 class="mb-1 fw-bold">

                    <i class="fa-solid fa-users me-2 text-primary"></i>
                    Delegation Members

                </h5>

                <small class="text-muted">

                    Total Members:
                    <strong><?= (int)$member_count ?></strong>

                </small>

            </div>

        </div>

        <div class="card-body">

            <?php if ($member_count === 0): ?>

                <div class="empty-state">

                    <i class="fa-solid fa-users fa-3x mb-3"></i>

                    <h5 class="fw-bold">
                        No Delegation Members Added
                    </h5>

                    <p class="text-muted mb-0">
                        No persons have been assigned to this event.
                    </p>

                </div>

            <?php else: ?>

                <div class="row g-3">

                    <?php foreach ($members as $member): ?>

                        <div class="col-12 col-md-6 col-xl-4">

                            <div class="member-card">

                                <div class="d-flex align-items-center gap-3">

                                    <div class="member-avatar">
                                        <i class="fa-solid fa-user"></i>
                                    </div>

                                    <div class="flex-grow-1">

                                        <div class="member-name">
                                            <?= e($member['full_name']) ?>
                                        </div>

                                        <?php if ((int)$member['is_head_of_delegation'] === 1): ?>

                                            <span class="badge head-badge mt-1">
                                                <i class="fa-solid fa-star me-1"></i>
                                                Head of Delegation
                                            </span>

                                        <?php endif; ?>

                                    </div>

                                </div>

                                <div class="member-info">

                                    <i class="fa-solid fa-user-tag"></i>

                                    <div>

                                        <strong>Member Role:</strong>

                                        <div>
                                            <?= e($member['member_role'] ?: '-') ?>
                                        </div>

                                    </div>

                                </div>

                                <div class="member-info">

                                    <i class="fa-solid fa-id-badge"></i>

                                    <div>

                                        <strong>Designation:</strong>

                                        <div>
                                            <?= e($member['member_designations'] ?: '-') ?>
                                        </div>

                                    </div>

                                </div>

                                <div class="member-info">

                                    <i class="fa-solid fa-building"></i>

                                    <div>

                                        <strong>Organization:</strong>

                                        <div>
                                            <?= e($member['member_organizations'] ?: '-') ?>
                                        </div>

                                    </div>

                                </div>

                                <div class="member-info">

                                    <i class="fa-solid fa-globe"></i>

                                    <div>

                                        <strong>Nationality:</strong>

                                        <div>
                                            <?= e($member['nationality'] ?: '-') ?>
                                        </div>

                                    </div>

                                </div>

                                <?php if (!empty($member['email'])): ?>

                                    <div class="member-info">

                                        <i class="fa-solid fa-envelope"></i>

                                        <div>
                                            <?= e($member['email']) ?>
                                        </div>

                                    </div>

                                <?php endif; ?>

                                <?php if (!empty($member['contact_number'])): ?>

                                    <div class="member-info">

                                        <i class="fa-solid fa-phone"></i>

                                        <div>
                                            <?= e($member['contact_number']) ?>
                                        </div>

                                    </div>

                                <?php endif; ?>

                            </div>

                        </div>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

        </div>

    </div>


    <!-- EVENT INCIDENTS -->

    <div class="card section-card">

        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-3">

            <div>

                <h5 class="mb-1 fw-bold">

                    <i class="fa-solid fa-location-dot me-2 text-primary"></i>
                    Event Incidents

                </h5>

                <small class="text-muted">

                    Total Incidents:
                    <strong><?= (int)$incident_count ?></strong>

                </small>

            </div>

            <a href="../incidents/create.php?event_id=<?= (int)$event_id ?>"
               class="btn btn-primary">

                <i class="fa-solid fa-plus me-1"></i>
                Add Incident

            </a>

        </div>

        <div class="card-body">

            <?php if ($incident_count === 0): ?>

                <div class="empty-state">

                    <i class="fa-solid fa-location-dot fa-3x mb-3"></i>

                    <h5 class="fw-bold">
                        No Incidents Recorded
                    </h5>

                    <p class="text-muted mb-3">
                        There are currently no incidents recorded for this event.
                    </p>

                    <a href="../incidents/create.php?event_id=<?= (int)$event_id ?>"
                       class="btn btn-primary">

                        <i class="fa-solid fa-plus me-1"></i>
                        Register First Incident

                    </a>

                </div>

            <?php else: ?>

                <div class="row g-3">

                    <?php foreach ($incidents as $incident): ?>

                        <?php

                        $status_class = 'bg-secondary';

                        switch ($incident['status']) {

                            case 'Draft':
                                $status_class = 'bg-warning text-dark';
                                break;

                            case 'Recorded':
                                $status_class = 'bg-primary';
                                break;

                            case 'Verified':
                                $status_class = 'bg-success';
                                break;

                            case 'Archived':
                                $status_class = 'bg-secondary';
                                break;

                        }

                        $location_parts = array_filter([
                            $incident['location_name'],
                            $incident['location_city'],
                            $incident['location_district'],
                            $incident['location_country']
                        ]);

                        $location = !empty($location_parts)
                            ? implode(', ', array_unique($location_parts))
                            : '-';

                        $photos = $incident_photos[(int)$incident['id']] ?? [];
                        $photo_count = count($photos);

                        ?>

                        <div class="col-12 col-md-6 col-xl-4">

                            <div class="incident-card">

                                <div class="incident-card-body">

                                    <div class="d-flex justify-content-between align-items-center gap-2">

                                        <span class="incident-number">
                                            <?= e($incident['incident_no']) ?>
                                        </span>

                                        <span class="badge <?= $status_class ?>">
                                            <?= e($incident['status']) ?>
                                        </span>

                                    </div>

                                    <h6 class="incident-title">
                                        <?= e($incident['incident_title']) ?>
                                    </h6>

                                    <div class="incident-info">

                                        <i class="fa-regular fa-calendar"></i>

                                        <div>
                                            <strong>Date:</strong>
                                            <?= e(displayDate($incident['incident_date'])) ?>
                                        </div>

                                    </div>

                                    <div class="incident-info">

                                        <i class="fa-regular fa-clock"></i>

                                        <div>
                                            <strong>Time:</strong>
                                            <?= e(displayTime($incident['incident_time'])) ?>
                                        </div>

                                    </div>

                                    <div class="incident-info">

                                        <i class="fa-solid fa-layer-group"></i>

                                        <div>

                                            <strong>Classification:</strong>

                                            <div>
                                                <?= e($incident['group_name'] ?? '-') ?>
                                            </div>

                                            <small class="text-muted">

                                                <?= e($incident['type_name'] ?? '-') ?>

                                                /

                                                <?= e($incident['subtype_name'] ?? '-') ?>

                                            </small>

                                        </div>

                                    </div>

                                    <div class="incident-info">

                                        <i class="fa-solid fa-map-marker-alt"></i>

                                        <div>

                                            <strong>Location:</strong>

                                            <div>
                                                <?= e($location) ?>
                                            </div>

                                        </div>

                                    </div>

                                    <!-- INCIDENT PHOTOS -->

                                    <div class="incident-photos">

                                        <div class="incident-photos-heading">

                                            <span>
                                                <i class="fa-regular fa-images me-1 text-primary"></i>
                                                Incident Photos
                                            </span>

                                            <span class="badge bg-light text-dark">
                                                <?= (int)$photo_count ?> Photo<?= $photo_count === 1 ? '' : 's' ?>
                                            </span>

                                        </div>

                                        <?php if ($photo_count > 0): ?>

                                            <div class="incident-photo-grid">

                                                <?php foreach (array_slice($photos, 0, 6) as $photo): ?>

                                                    <?php
                                                    $photo_path = '../../' . ltrim($photo['file_path'], '/');
                                                    $photo_reference = $incident['incident_no'] . '-' . (int)$photo['image_number'];
                                                    ?>

                                                    <a href="<?= e($photo_path) ?>"
                                                       target="_blank"
                                                       rel="noopener noreferrer"
                                                       class="incident-photo-link"
                                                       title="<?= e($photo_reference) ?>">

                                                        <img src="<?= e($photo_path) ?>"
                                                             alt="<?= e($photo_reference) ?>"
                                                             loading="lazy"
                                                             onerror="this.style.display='none';">

                                                    </a>

                                                <?php endforeach; ?>

                                            </div>

                                            <?php foreach (array_slice($photos, 0, 6) as $photo): ?>

                                                <div class="incident-photo-reference">
                                                    <?= e($incident['incident_no'] . '-' . (int)$photo['image_number']) ?>
                                                </div>

                                            <?php endforeach; ?>

                                            <?php if ($photo_count > 6): ?>

                                                <div class="small text-muted mt-2">
                                                    + <?= (int)($photo_count - 6) ?> more photo(s).
                                                    <a href="../incidents/view.php?id=<?= (int)$incident['id'] ?>">
                                                        View all photos
                                                    </a>
                                                </div>

                                            <?php endif; ?>

                                        <?php else: ?>

                                            <div class="no-incident-photos">
                                                <i class="fa-regular fa-image me-1"></i>
                                                No Images Uploaded
                                            </div>

                                        <?php endif; ?>

                                    </div>

                                    <div class="incident-footer">

                                        <small class="text-muted">

                                            <i class="fa-solid fa-file-lines me-1"></i>
                                            Incident Record

                                        </small>

                                        <a href="../incidents/view.php?id=<?= (int)$incident['id'] ?>"
                                           class="btn btn-sm btn-outline-primary">

                                            <i class="fa-solid fa-eye me-1"></i>
                                            View Details

                                        </a>

                                    </div>

                                </div>

                            </div>

                        </div>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

        </div>

    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
