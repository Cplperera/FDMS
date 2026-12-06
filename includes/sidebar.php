
<?php
$current_page = basename($_SERVER['PHP_SELF']);
$current_path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

function isActivePage($path) {
    global $current_path;

    return strpos($current_path, $path) !== false;
}

$full_name = htmlspecialchars(
    $_SESSION['full_name'] ?? 'User',
    ENT_QUOTES,
    'UTF-8'
);
?>

<style>
    body {
        background: #f4f6fa;
        font-family: Arial, sans-serif;
    }

    .fdms-sidebar {
        position: fixed;
        top: 0;
        left: 0;
        width: 260px;
        height: 100vh;
        background: #263b5c;
        color: #fff;
        z-index: 1000;
        display: flex;
        flex-direction: column;
        transition: transform .3s ease;
    }

    .sidebar-brand {
        padding: 24px 22px;
        font-size: 23px;
        font-weight: 700;
        border-bottom: 1px solid rgba(255,255,255,.12);
        letter-spacing: 1px;
    }

    .sidebar-brand i {
        margin-right: 10px;
    }

    .sidebar-menu {
        flex: 1;
        overflow-y: auto;
        padding: 15px 12px;
    }

    .sidebar-heading {
        font-size: 10px;
        color: #aebbd0;
        font-weight: 700;
        letter-spacing: 1.2px;
        padding: 16px 12px 8px;
    }

    .sidebar-link {
        display: flex;
        align-items: center;
        gap: 13px;
        padding: 12px 14px;
        margin-bottom: 5px;
        border-radius: 8px;
        color: #dce4f0;
        text-decoration: none;
        font-size: 14px;
        transition: .2s;
    }

    .sidebar-link i {
        width: 20px;
        text-align: center;
        font-size: 16px;
    }

    .sidebar-link:hover {
        background: rgba(255,255,255,.10);
        color: #fff;
    }

    .sidebar-link.active {
        background: #ffffff;
        color: #263b5c;
        font-weight: 700;
    }

    .sidebar-user {
        padding: 17px;
        border-top: 1px solid rgba(255,255,255,.12);
    }

    .sidebar-user-name {
        font-size: 13px;
        font-weight: 600;
        margin-bottom: 10px;
        overflow-wrap: anywhere;
    }

    .sidebar-logout {
        display: block;
        text-decoration: none;
        color: #fff;
        background: #dc3545;
        padding: 9px;
        border-radius: 7px;
        text-align: center;
        font-size: 13px;
    }

    .sidebar-logout:hover {
        background: #bb2d3b;
        color: #fff;
    }

    .fdms-main {
        margin-left: 260px;
        min-height: 100vh;
        transition: margin-left .3s ease;
    }

    .fdms-topbar {
        background: #fff;
        padding: 14px 25px;
        display: flex;
        align-items: center;
        gap: 15px;
        box-shadow: 0 2px 8px rgba(0,0,0,.04);
    }

    .sidebar-toggle {
        border: none;
        background: #263b5c;
        color: #fff;
        padding: 8px 12px;
        border-radius: 6px;
    }

    .fdms-page-content {
        padding: 25px;
    }

    @media (max-width: 768px) {
        .fdms-sidebar {
            transform: translateX(-100%);
        }

        .fdms-sidebar.show {
            transform: translateX(0);
        }

        .fdms-main {
            margin-left: 0;
        }

        .fdms-page-content {
            padding: 16px;
        }

        .sidebar-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,.45);
            z-index: 999;
        }

        .sidebar-overlay.show {
            display: block;
        }
    }

    @media (min-width: 769px) {
        body.sidebar-collapsed .fdms-sidebar {
            transform: translateX(-260px);
        }

        body.sidebar-collapsed .fdms-main {
            margin-left: 0;
        }
    }
</style>

<!-- SIDEBAR -->

<aside class="fdms-sidebar" id="fdmsSidebar">

    <div class="sidebar-brand">
        <i class="fa-solid fa-building-columns"></i>
        FDMS
    </div>

    <div class="sidebar-menu">

        <div class="sidebar-heading">MAIN MENU</div>

        <a href="/fdms/dashboard.php"
           class="sidebar-link <?= ($current_path === '/fdms/' || $current_path === '/fdms/index.php' || $current_path === '/fdms/dashboard.php') ? 'active' : '' ?>">
            <i class="fa-solid fa-chart-line"></i>
            Dashboard
        </a>

        <a href="/fdms/modules/events/index.php"
           class="sidebar-link <?= isActivePage('/modules/events/') ? 'active' : '' ?>">
            <i class="fa-solid fa-calendar-days"></i>
            Events
        </a>

        <a href="/fdms/modules/incidents/index.php"
           class="sidebar-link <?= isActivePage('/modules/incidents/') ? 'active' : '' ?>">
            <i class="fa-solid fa-triangle-exclamation"></i>
            Incidents
        </a>

        <div class="sidebar-heading">DIRECTORY MANAGEMENT</div>

        <a href="/fdms/modules/persons/index.php"
           class="sidebar-link <?= isActivePage('/modules/persons/') ? 'active' : '' ?>">
            <i class="fa-solid fa-users"></i>
            Persons
        </a>

        <a href="/fdms/modules/organizations/index.php"
           class="sidebar-link <?= isActivePage('/modules/organizations/') ? 'active' : '' ?>">
            <i class="fa-solid fa-building"></i>
            Organizations
        </a>

        <a href="/fdms/modules/designations/index.php"
           class="sidebar-link <?= isActivePage('/modules/designations/') ? 'active' : '' ?>">
            <i class="fa-solid fa-id-badge"></i>
            Designations
        </a>

        <a href="/fdms/modules/appointments/index.php"
           class="sidebar-link <?= isActivePage('/modules/appointments/') ? 'active' : '' ?>">
            <i class="fa-solid fa-briefcase"></i>
            Appointments
        </a>

        <div class="sidebar-heading">CLASSIFICATION MANAGEMENT</div>

        <a href="/fdms/modules/incident_groups/index.php"
           class="sidebar-link <?= isActivePage('/modules/incident_groups/') ? 'active' : '' ?>">
            <i class="fa-solid fa-layer-group"></i>
            Incident Groups
        </a>

        <a href="/fdms/modules/incident_types/index.php"
           class="sidebar-link <?= isActivePage('/modules/incident_types/') ? 'active' : '' ?>">
            <i class="fa-solid fa-list"></i>
            Incident Types
        </a>

        <a href="/fdms/modules/incident_subtypes/index.php"
           class="sidebar-link <?= isActivePage('/modules/incident_subtypes/') ? 'active' : '' ?>">
            <i class="fa-solid fa-list-check"></i>
            Incident Sub Types
        </a>

    </div>

    <!-- USER SECTION -->

    <div class="sidebar-user">

        <div class="sidebar-user-name">
            <i class="fa-solid fa-user-circle me-2"></i>
            <?= $full_name ?>
        </div>

        <!-- ANALYTICS LINK -->

        <a href="/fdms/analytics.php"
           class="sidebar-link <?= isActivePage('/fdms/analytics.php') ? 'active' : '' ?>">
            <i class="fas fa-chart-line"></i>
            <span>Analytics</span>
        </a>

        <!-- LOGOUT -->

        <a href="/fdms/logout.php" class="sidebar-logout">
            <i class="fa-solid fa-right-from-bracket me-2"></i>
            Logout
        </a>

    </div>

</aside>

<div class="sidebar-overlay" id="sidebarOverlay"></div>

<!-- MAIN CONTENT WRAPPER -->

<div class="fdms-main">

    <div class="fdms-topbar">

        <button type="button" class="sidebar-toggle" id="sidebarToggle">
            <i class="fa-solid fa-bars"></i>
        </button>

        <span class="fw-semibold" style="color:#263b5c;">
            Foreign Delegation Management System
        </span>

    </div>

    <div class="fdms-page-content">

<script>
document.addEventListener('DOMContentLoaded', function () {

    const sidebar = document.getElementById('fdmsSidebar');
    const toggle = document.getElementById('sidebarToggle');
    const overlay = document.getElementById('sidebarOverlay');

    if (sidebar && toggle && overlay) {

        toggle.addEventListener('click', function () {

            if (window.innerWidth <= 768) {
                sidebar.classList.toggle('show');
                overlay.classList.toggle('show');
            } else {
                document.body.classList.toggle('sidebar-collapsed');
            }

        });

        overlay.addEventListener('click', function () {
            sidebar.classList.remove('show');
            overlay.classList.remove('show');
        });

    }

});
</script>
