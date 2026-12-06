
<?php
require_once "includes/auth.php";
require_once "config/database.php";

/* =====================================================
   HELPER: GET COUNT
===================================================== */
function getCount($conn, $sql) {
    $result = $conn->query($sql);

    if (!$result) {
        return 0;
    }

    $row = $result->fetch_assoc();

    return (int)($row['total'] ?? 0);
}

/* =====================================================
   DASHBOARD STATISTICS
===================================================== */

// Total Events
$total_events = getCount($conn, "
    SELECT COUNT(*) AS total
    FROM events
    WHERE is_deleted = 0
");

// Ongoing Events
$ongoing_events = getCount($conn, "
    SELECT COUNT(*) AS total
    FROM events
    WHERE is_deleted = 0
    AND status = 'Ongoing'
");

// Planned Events
$planned_events = getCount($conn, "
    SELECT COUNT(*) AS total
    FROM events
    WHERE is_deleted = 0
    AND status = 'Planned'
");

// Completed Events
$completed_events = getCount($conn, "
    SELECT COUNT(*) AS total
    FROM events
    WHERE is_deleted = 0
    AND status = 'Completed'
");

// Total Incidents
$total_incidents = getCount($conn, "
    SELECT COUNT(*) AS total
    FROM event_incidents
");

// Total Persons
$total_persons = getCount($conn, "
    SELECT COUNT(*) AS total
    FROM persons
");

// Active Persons
$active_persons = getCount($conn, "
    SELECT COUNT(*) AS total
    FROM persons
    WHERE status = 'Active'
");

// Upcoming Events
$upcoming_events = getCount($conn, "
    SELECT COUNT(*) AS total
    FROM events
    WHERE is_deleted = 0
    AND start_date >= CURDATE()
    AND status = 'Planned'
");

/* =====================================================
   USER INFORMATION
===================================================== */
$full_name = htmlspecialchars(
    $_SESSION['full_name'] ?? 'User',
    ENT_QUOTES,
    'UTF-8'
);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>FDMS | Dashboard</title>

    <!-- Bootstrap -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <!-- Font Awesome -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
          rel="stylesheet">

    <style>

        body {
            background: #f4f6fa;
            font-family: Arial, sans-serif;
        }

        /* =================================================
           PAGE CONTENT
        ================================================= */

        .page-title {
            color: #263b5c;
            font-weight: 700;
        }

        .welcome-text {
            color: #7b8494;
            font-size: 14px;
        }

        /* =================================================
           STAT CARDS
        ================================================= */

        .stat-card {
            background: #ffffff;
            border-radius: 12px;
            padding: 22px;
            box-shadow: 0 2px 12px rgba(0,0,0,0.05);
            height: 100%;
            transition: 0.2s ease;
        }

        .stat-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 5px 18px rgba(0,0,0,0.09);
        }

        .stat-icon {
            width: 50px;
            height: 50px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 21px;
            margin-bottom: 15px;
        }

        .stat-label {
            color: #7b8494;
            font-size: 14px;
            margin-bottom: 7px;
        }

        .stat-number {
            color: #263b5c;
            font-size: 30px;
            font-weight: 700;
        }

        .icon-blue {
            background: #e8efff;
            color: #3267d5;
        }

        .icon-green {
            background: #e3f8ed;
            color: #198754;
        }

        .icon-orange {
            background: #fff0df;
            color: #ed922e;
        }

        .icon-purple {
            background: #f0eaff;
            color: #7551d8;
        }

        .icon-red {
            background: #ffe8e8;
            color: #dc3545;
        }

        .icon-cyan {
            background: #e1f7fb;
            color: #1595aa;
        }

        /* =================================================
           SECTION CARDS
        ================================================= */

        .section-card {
            background: #ffffff;
            border-radius: 12px;
            padding: 24px;
            box-shadow: 0 2px 12px rgba(0,0,0,0.05);
            height: 100%;
        }

        .section-title {
            color: #263b5c;
            font-size: 17px;
            font-weight: 700;
            margin-bottom: 20px;
        }

        /* =================================================
           QUICK LINKS
        ================================================= */

        .quick-link {
            display: flex;
            align-items: center;
            padding: 14px;
            border: 1px solid #edf0f5;
            border-radius: 9px;
            margin-bottom: 10px;
            text-decoration: none;
            color: #263b5c;
            transition: 0.2s;
        }

        .quick-link:hover {
            background: #f4f6fa;
            border-color: #263b5c;
            color: #263b5c;
            transform: translateX(3px);
        }

        .quick-link i:first-child {
            width: 35px;
            font-size: 17px;
        }

        .quick-link span {
            flex: 1;
            font-weight: 600;
            font-size: 14px;
        }

        /* =================================================
           EVENT STATUS
        ================================================= */

        .status-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 13px 0;
            border-bottom: 1px solid #edf0f5;
        }

        .status-row:last-child {
            border-bottom: none;
        }

        .status-name {
            color: #566176;
            font-size: 14px;
        }

        .status-count {
            font-size: 18px;
            font-weight: 700;
            color: #263b5c;
        }

        /* =================================================
           FOOTER
        ================================================= */

        .footer {
            color: #9aa2af;
            text-align: center;
            font-size: 12px;
            padding: 20px 10px;
        }

        /* =================================================
           RESPONSIVE
        ================================================= */

        @media (max-width: 768px) {

            .stat-number {
                font-size: 26px;
            }

            .section-card {
                padding: 18px;
            }

        }

    </style>

</head>

<body>

<?php
/* =====================================================
   COMMON SIDEBAR
===================================================== */
require_once "includes/sidebar.php";
?>

<!-- =====================================================
     DASHBOARD PAGE HEADER
===================================================== -->

<div class="mb-4">

    <h3 class="page-title mb-1">
        <i class="fa-solid fa-chart-line me-2"></i>
        Dashboard
    </h3>

    <p class="welcome-text mb-0">
        Welcome, <?= $full_name ?>.
        Foreign Delegation Management System
    </p>

</div>


<!-- =====================================================
     EVENT STATISTICS
===================================================== -->

<h6 class="fw-bold text-secondary mb-3">
    EVENT OVERVIEW
</h6>

<div class="row g-3 mb-4">

    <!-- TOTAL EVENTS -->

    <div class="col-xl-3 col-md-6">

        <div class="stat-card">

            <div class="stat-icon icon-blue">
                <i class="fa-solid fa-calendar-days"></i>
            </div>

            <div class="stat-label">
                Total Events
            </div>

            <div class="stat-number">
                <?= number_format($total_events) ?>
            </div>

        </div>

    </div>


    <!-- ONGOING EVENTS -->

    <div class="col-xl-3 col-md-6">

        <div class="stat-card">

            <div class="stat-icon icon-green">
                <i class="fa-solid fa-calendar-check"></i>
            </div>

            <div class="stat-label">
                Ongoing Events
            </div>

            <div class="stat-number">
                <?= number_format($ongoing_events) ?>
            </div>

        </div>

    </div>


    <!-- PLANNED EVENTS -->

    <div class="col-xl-3 col-md-6">

        <div class="stat-card">

            <div class="stat-icon icon-orange">
                <i class="fa-solid fa-calendar-plus"></i>
            </div>

            <div class="stat-label">
                Planned Events
            </div>

            <div class="stat-number">
                <?= number_format($planned_events) ?>
            </div>

        </div>

    </div>


    <!-- COMPLETED EVENTS -->

    <div class="col-xl-3 col-md-6">

        <div class="stat-card">

            <div class="stat-icon icon-purple">
                <i class="fa-solid fa-circle-check"></i>
            </div>

            <div class="stat-label">
                Completed Events
            </div>

            <div class="stat-number">
                <?= number_format($completed_events) ?>
            </div>

        </div>

    </div>

</div>


<!-- =====================================================
     OTHER STATISTICS
===================================================== -->

<h6 class="fw-bold text-secondary mb-3">
    SYSTEM OVERVIEW
</h6>

<div class="row g-3 mb-4">

    <!-- INCIDENTS -->

    <div class="col-xl-4 col-md-6">

        <div class="stat-card">

            <div class="stat-icon icon-red">
                <i class="fa-solid fa-triangle-exclamation"></i>
            </div>

            <div class="stat-label">
                Total Incidents
            </div>

            <div class="stat-number">
                <?= number_format($total_incidents) ?>
            </div>

        </div>

    </div>


    <!-- PERSONS -->

    <div class="col-xl-4 col-md-6">

        <div class="stat-card">

            <div class="stat-icon icon-blue">
                <i class="fa-solid fa-users"></i>
            </div>

            <div class="stat-label">
                Total Persons
            </div>

            <div class="stat-number">
                <?= number_format($total_persons) ?>
            </div>

        </div>

    </div>


    <!-- ACTIVE PERSONS -->

    <div class="col-xl-4 col-md-6">

        <div class="stat-card">

            <div class="stat-icon icon-cyan">
                <i class="fa-solid fa-user-check"></i>
            </div>

            <div class="stat-label">
                Active Persons
            </div>

            <div class="stat-number">
                <?= number_format($active_persons) ?>
            </div>

        </div>

    </div>

</div>


<!-- =====================================================
     LOWER SECTION
===================================================== -->

<div class="row g-3">

    <!-- EVENT SUMMARY -->

    <div class="col-lg-6">

        <div class="section-card">

            <h5 class="section-title">
                <i class="fa-solid fa-chart-pie me-2"></i>
                Event Summary
            </h5>

            <div class="status-row">

                <span class="status-name">
                    <i class="fa-solid fa-circle text-primary me-2"></i>
                    Total Events
                </span>

                <span class="status-count">
                    <?= number_format($total_events) ?>
                </span>

            </div>

            <div class="status-row">

                <span class="status-name">
                    <i class="fa-solid fa-circle text-success me-2"></i>
                    Ongoing
                </span>

                <span class="status-count">
                    <?= number_format($ongoing_events) ?>
                </span>

            </div>

            <div class="status-row">

                <span class="status-name">
                    <i class="fa-solid fa-circle text-warning me-2"></i>
                    Planned
                </span>

                <span class="status-count">
                    <?= number_format($planned_events) ?>
                </span>

            </div>

            <div class="status-row">

                <span class="status-name">
                    <i class="fa-solid fa-circle text-secondary me-2"></i>
                    Completed
                </span>

                <span class="status-count">
                    <?= number_format($completed_events) ?>
                </span>

            </div>

            <div class="status-row">

                <span class="status-name">
                    <i class="fa-solid fa-calendar-day text-info me-2"></i>
                    Upcoming Events
                </span>

                <span class="status-count">
                    <?= number_format($upcoming_events) ?>
                </span>

            </div>

        </div>

    </div>


    <!-- QUICK ACCESS -->

    <div class="col-lg-6">

        <div class="section-card">

            <h5 class="section-title">
                <i class="fa-solid fa-bolt me-2"></i>
                Quick Access
            </h5>

            <a href="modules/events/index.php" class="quick-link">

                <i class="fa-solid fa-calendar-days"></i>

                <span>Manage Events</span>

                <i class="fa-solid fa-chevron-right"></i>

            </a>

            <a href="modules/persons/index.php" class="quick-link">

                <i class="fa-solid fa-users"></i>

                <span>Manage Persons</span>

                <i class="fa-solid fa-chevron-right"></i>

            </a>

            <a href="modules/organizations/index.php" class="quick-link">

                <i class="fa-solid fa-building"></i>

                <span>Manage Organizations</span>

                <i class="fa-solid fa-chevron-right"></i>

            </a>

            <a href="modules/incidents/index.php" class="quick-link">

                <i class="fa-solid fa-triangle-exclamation"></i>

                <span>Manage Incidents</span>

                <i class="fa-solid fa-chevron-right"></i>

            </a>

            <a href="modules/incident_groups/index.php" class="quick-link">

                <i class="fa-solid fa-layer-group"></i>

                <span>Incident Classifications</span>

                <i class="fa-solid fa-chevron-right"></i>

            </a>

        </div>

    </div>

</div>


<!-- =====================================================
     FOOTER
===================================================== -->

<div class="footer">

    Foreign Delegation Management System (FDMS)

    <br>

    © <?= date('Y') ?> All Rights Reserved.

</div>


<!-- CLOSE SIDEBAR MAIN CONTENT WRAPPER -->

    </div>
</div>


<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>

<?php
$conn->close();
?>
