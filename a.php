<?php
require_once "includes/auth.php";
require_once "config/database.php";

/* =========================================================
   FDMS ADVANCED ANALYTICS DASHBOARD — COMPLETE EDITION
   Layer 0 : Original
   Layer 1 : Personnel, Temporal, Frequency, Cross-dim, Docs
   Layer 2 : Trend, Anomaly, Co-occurrence, Scoring, HHI,
             Lifecycle, Completeness, Cohort, Productivity
   Layer 3 : Offline Executive Summary (health score + narrative)
========================================================= */

mysqli_report(MYSQLI_REPORT_OFF);

/* =========================================================
   HELPERS
========================================================= */
function ae($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}
function analyticsRows($conn, $sql) {
    $result = $conn->query($sql);
    if (!$result) { error_log("FDMS Analytics SQL Error: " . $conn->error); return []; }
    return $result->fetch_all(MYSQLI_ASSOC);
}
function analyticsScalar($conn, $sql, $default = 0) {
    $result = $conn->query($sql);
    if (!$result) { error_log("FDMS Analytics SQL Error: " . $conn->error); return $default; }
    $row = $result->fetch_row();
    return $row[0] ?? $default;
}
function analyticsJson($data) {
    return json_encode($data, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP);
}
function analyticsNumber($value) { return number_format((float)$value); }
function analyticsDate($value) {
    if (empty($value)) return '-';
    $time = strtotime($value);
    return $time ? date('d M Y', $time) : $value;
}
function analyticsWhere($conditions) {
    return count($conditions) ? " WHERE " . implode(" AND ", $conditions) : "";
}
function analyticsHHI($values) {
    $t = array_sum($values); if ($t <= 0) return 0;
    $s = 0; foreach ($values as $v) { $sh = $v / $t; $s += $sh * $sh; }
    return (int)round($s * 10000);
}
function analyticsTopShare($values, $n = 3) {
    $t = array_sum($values); if ($t <= 0) return 0;
    $copy = $values; rsort($copy);
    return round((array_sum(array_slice($copy, 0, $n)) / $t) * 100, 1);
}
function analyticsHHILabel($v) {
    if ($v < 1500) return 'Competitive / distributed';
    if ($v < 2500) return 'Moderately concentrated';
    return 'Highly concentrated';
}

/* =========================================================
   LOAD FILTER DATA
========================================================= */
$countries = analyticsRows($conn,
    "SELECT DISTINCT country FROM events
     WHERE is_deleted = 0 AND country IS NOT NULL AND country <> ''
     ORDER BY country");
$districts = analyticsRows($conn,
    "SELECT DISTINCT location_district FROM event_incidents
     WHERE is_deleted = 0 AND location_district IS NOT NULL AND location_district <> ''
     ORDER BY location_district");
$organizations = analyticsRows($conn,
    "SELECT id, organization_name FROM organizations
     WHERE status = 'Active' ORDER BY organization_name");
$groups = analyticsRows($conn,
    "SELECT id, group_name FROM incident_groups
     WHERE status = 'Active' ORDER BY group_name");
$types = analyticsRows($conn,
    "SELECT id, type_name, group_id FROM incident_types
     WHERE status = 'Active' ORDER BY type_name");
$subtypes = analyticsRows($conn,
    "SELECT id, subtype_name, type_id FROM incident_subtypes
     WHERE status = 'Active' ORDER BY subtype_name");
$availableYears = analyticsRows($conn,
    "SELECT DISTINCT YEAR(incident_date) AS report_year FROM event_incidents
     WHERE is_deleted = 0 AND incident_date IS NOT NULL AND incident_date <> '0000-00-00'
     ORDER BY report_year DESC");
$yearOptions = [];
foreach ($availableYears as $row) {
    $y = (int)$row['report_year'];
    if ($y > 0) $yearOptions[] = $y;
}
$currentYear = (int)date('Y');
if (!$yearOptions) $yearOptions = [$currentYear];

/* =========================================================
   FILTER INPUTS
========================================================= */
$selectedYears = $_GET['years'] ?? [];
if (!is_array($selectedYears)) $selectedYears = [];
$selectedYears = array_values(array_unique(array_filter(
    array_map('intval', $selectedYears),
    function ($y) use ($yearOptions) { return $y > 1900 && in_array($y, $yearOptions, true); }
)));
if (!$selectedYears) $selectedYears = array_slice($yearOptions, 0, 3);
sort($selectedYears);

$selectedMonth = isset($_GET['month']) ? (int)$_GET['month'] : 0;
if ($selectedMonth < 0 || $selectedMonth > 12) $selectedMonth = 0;

$fromDate = trim($_GET['from_date'] ?? '');
$toDate   = trim($_GET['to_date'] ?? '');
if ($fromDate && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) $fromDate = '';
if ($toDate   && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate))   $toDate = '';
if ($fromDate && $toDate && $fromDate > $toDate) { $t = $fromDate; $fromDate = $toDate; $toDate = $t; }

$selectedCountry        = trim($_GET['country'] ?? '');
$selectedDistrict       = trim($_GET['district'] ?? '');
$selectedOrganization   = (int)($_GET['organization'] ?? 0);
$selectedEventStatus    = trim($_GET['event_status'] ?? '');
$selectedIncidentStatus = trim($_GET['incident_status'] ?? '');
$selectedGroup          = (int)($_GET['group_id'] ?? 0);
$selectedType           = (int)($_GET['type_id'] ?? 0);
$selectedSubtype        = (int)($_GET['subtype_id'] ?? 0);

$validCountries = array_column($countries, 'country');
$validDistricts = array_column($districts, 'location_district');
if (!in_array($selectedCountry, $validCountries, true))   $selectedCountry = '';
if (!in_array($selectedDistrict, $validDistricts, true))  $selectedDistrict = '';

$validEventStatuses = ['Planned','Ongoing','Completed','Cancelled'];
$validIncidentStatuses = ['Draft','Recorded','Verified','Archived'];
if (!in_array($selectedEventStatus, $validEventStatuses, true))       $selectedEventStatus = '';
if (!in_array($selectedIncidentStatus, $validIncidentStatuses, true)) $selectedIncidentStatus = '';

$validOrganizationIds = array_map('intval', array_column($organizations, 'id'));
if (!in_array($selectedOrganization, $validOrganizationIds, true)) $selectedOrganization = 0;

$validGroupIds = array_map('intval', array_column($groups, 'id'));
if (!in_array($selectedGroup, $validGroupIds, true)) $selectedGroup = 0;

$validTypeIds = array_map('intval', array_column($types, 'id'));
if (!in_array($selectedType, $validTypeIds, true)) $selectedType = 0;
if ($selectedType && $selectedGroup) {
    foreach ($types as $type) {
        if ((int)$type['id'] === $selectedType) {
            if ((int)$type['group_id'] !== $selectedGroup) $selectedType = 0;
            break;
        }
    }
}
$validSubtypeIds = array_map('intval', array_column($subtypes, 'id'));
if (!in_array($selectedSubtype, $validSubtypeIds, true)) $selectedSubtype = 0;
if ($selectedSubtype && $selectedType) {
    foreach ($subtypes as $subtype) {
        if ((int)$subtype['id'] === $selectedSubtype) {
            if ((int)$subtype['type_id'] !== $selectedType) $selectedSubtype = 0;
            break;
        }
    }
}

/* =========================================================
   BUILD INCIDENT FILTERS
========================================================= */
$incidentConditions = ["i.is_deleted = 0", "e.is_deleted = 0"];
if ($selectedYears) $incidentConditions[] = "YEAR(i.incident_date) IN (" . implode(',', array_map('intval', $selectedYears)) . ")";
if ($selectedMonth > 0) $incidentConditions[] = "MONTH(i.incident_date) = {$selectedMonth}";
if ($fromDate !== '') $incidentConditions[] = "i.incident_date >= '" . $conn->real_escape_string($fromDate) . "'";
if ($toDate !== '')   $incidentConditions[] = "i.incident_date <= '" . $conn->real_escape_string($toDate) . "'";
if ($selectedCountry !== '')        $incidentConditions[] = "e.country = '" . $conn->real_escape_string($selectedCountry) . "'";
if ($selectedDistrict !== '')       $incidentConditions[] = "i.location_district = '" . $conn->real_escape_string($selectedDistrict) . "'";
if ($selectedEventStatus !== '')    $incidentConditions[] = "e.status = '" . $conn->real_escape_string($selectedEventStatus) . "'";
if ($selectedIncidentStatus !== '') $incidentConditions[] = "i.status = '" . $conn->real_escape_string($selectedIncidentStatus) . "'";
if ($selectedGroup > 0)   $incidentConditions[] = "i.group_id = {$selectedGroup}";
if ($selectedType > 0)    $incidentConditions[] = "i.type_id = {$selectedType}";
if ($selectedSubtype > 0) $incidentConditions[] = "i.subtype_id = {$selectedSubtype}";
if ($selectedOrganization > 0) {
    $incidentConditions[] = "EXISTS (SELECT 1 FROM event_organizations eo_filter
        WHERE eo_filter.event_id = e.id AND eo_filter.organization_id = {$selectedOrganization})";
}
$incidentWhere = analyticsWhere($incidentConditions);

/* =========================================================
   BUILD EVENT FILTERS
========================================================= */
$eventConditions = ["e.is_deleted = 0"];
if ($selectedYears) $eventConditions[] = "YEAR(e.start_date) IN (" . implode(',', array_map('intval', $selectedYears)) . ")";
if ($selectedMonth > 0) $eventConditions[] = "MONTH(e.start_date) = {$selectedMonth}";
if ($fromDate !== '') $eventConditions[] = "e.start_date >= '" . $conn->real_escape_string($fromDate) . "'";
if ($toDate !== '')   $eventConditions[] = "e.start_date <= '" . $conn->real_escape_string($toDate) . "'";
if ($selectedCountry !== '')     $eventConditions[] = "e.country = '" . $conn->real_escape_string($selectedCountry) . "'";
if ($selectedEventStatus !== '') $eventConditions[] = "e.status = '" . $conn->real_escape_string($selectedEventStatus) . "'";
if ($selectedOrganization > 0) {
    $eventConditions[] = "EXISTS (SELECT 1 FROM event_organizations eo_filter
        WHERE eo_filter.event_id = e.id AND eo_filter.organization_id = {$selectedOrganization})";
}
if ($selectedDistrict !== '' || $selectedIncidentStatus !== '' || $selectedGroup > 0 || $selectedType > 0 || $selectedSubtype > 0) {
    $subs = ["ix.event_id = e.id", "ix.is_deleted = 0"];
    if ($selectedDistrict !== '')       $subs[] = "ix.location_district = '" . $conn->real_escape_string($selectedDistrict) . "'";
    if ($selectedIncidentStatus !== '') $subs[] = "ix.status = '" . $conn->real_escape_string($selectedIncidentStatus) . "'";
    if ($selectedGroup > 0)   $subs[] = "ix.group_id = {$selectedGroup}";
    if ($selectedType > 0)    $subs[] = "ix.type_id = {$selectedType}";
    if ($selectedSubtype > 0) $subs[] = "ix.subtype_id = {$selectedSubtype}";
    $eventConditions[] = "EXISTS (SELECT 1 FROM event_incidents ix WHERE " . implode(' AND ', $subs) . ")";
}
$eventWhere = analyticsWhere($eventConditions);

/* =========================================================
   COMMON JOIN
========================================================= */
$incidentFrom = "
    FROM event_incidents i
    INNER JOIN events e ON e.id = i.event_id
    LEFT JOIN incident_groups g ON g.id = i.group_id
    LEFT JOIN incident_types t ON t.id = i.type_id
    LEFT JOIN incident_subtypes st ON st.id = i.subtype_id
";

/* =========================================================
   SUMMARY CARDS
========================================================= */
$totalIncidents = (int)analyticsScalar($conn, "SELECT COUNT(*) {$incidentFrom} {$incidentWhere}");
$totalEvents    = (int)analyticsScalar($conn, "SELECT COUNT(*) FROM events e {$eventWhere}");
$totalDistricts = (int)analyticsScalar($conn,
    "SELECT COUNT(DISTINCT i.location_district) {$incidentFrom} {$incidentWhere}
     AND i.location_district IS NOT NULL AND i.location_district <> ''");
$totalOrganizations = (int)analyticsScalar($conn,
    "SELECT COUNT(DISTINCT eo.organization_id)
     FROM event_organizations eo
     INNER JOIN events e ON e.id = eo.event_id
     INNER JOIN event_incidents i ON i.event_id = e.id
     {$incidentWhere}");
$averageIncidents = $totalEvents > 0 ? round($totalIncidents / $totalEvents, 1) : 0;

$totalPersons = (int)analyticsScalar($conn,
    "SELECT COUNT(DISTINCT p.id) FROM persons p WHERE p.status = 'Active'");
$totalEventMembers = (int)analyticsScalar($conn,
    "SELECT COUNT(DISTINCT em.person_id)
     FROM event_members em
     INNER JOIN events e ON e.id = em.event_id
     {$eventWhere}");
$totalImages = (int)analyticsScalar($conn,
    "SELECT COUNT(ia.id)
     FROM incident_attachments ia
     INNER JOIN event_incidents i ON i.id = ia.incident_id
     INNER JOIN events e ON e.id = i.event_id
     {$incidentWhere}");
$incidentsWithImages = (int)analyticsScalar($conn,
    "SELECT COUNT(DISTINCT ia.incident_id)
     FROM incident_attachments ia
     INNER JOIN event_incidents i ON i.id = ia.incident_id
     INNER JOIN events e ON e.id = i.event_id
     {$incidentWhere}");
$imageCoverage = $totalIncidents > 0
    ? round(($incidentsWithImages / $totalIncidents) * 100, 1) : 0;

/* =========================================================
   MONTHLY COMPARISON
========================================================= */
$monthNames = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];

$monthlyIncidentRows = analyticsRows($conn,
    "SELECT YEAR(i.incident_date) AS report_year, MONTH(i.incident_date) AS report_month, COUNT(*) AS total
     {$incidentFrom} {$incidentWhere}
     GROUP BY YEAR(i.incident_date), MONTH(i.incident_date)
     ORDER BY report_year, report_month");

$monthlyIncidentData = [];
foreach ($selectedYears as $y) $monthlyIncidentData[$y] = array_fill(1, 12, 0);
foreach ($monthlyIncidentRows as $row) {
    $y = (int)$row['report_year']; $m = (int)$row['report_month'];
    if (isset($monthlyIncidentData[$y]) && $m >= 1 && $m <= 12) $monthlyIncidentData[$y][$m] = (int)$row['total'];
}
$monthlyIncidentDatasets = [];
foreach ($monthlyIncidentData as $y => $months) {
    $monthlyIncidentDatasets[] = ['label' => (string)$y, 'data' => array_values($months)];
}

$monthlyEventRows = analyticsRows($conn,
    "SELECT YEAR(e.start_date) AS report_year, MONTH(e.start_date) AS report_month, COUNT(*) AS total
     FROM events e {$eventWhere}
     GROUP BY YEAR(e.start_date), MONTH(e.start_date)
     ORDER BY report_year, report_month");
$monthlyEventData = [];
foreach ($selectedYears as $y) $monthlyEventData[$y] = array_fill(1, 12, 0);
foreach ($monthlyEventRows as $row) {
    $y = (int)$row['report_year']; $m = (int)$row['report_month'];
    if (isset($monthlyEventData[$y]) && $m >= 1 && $m <= 12) $monthlyEventData[$y][$m] = (int)$row['total'];
}
$monthlyEventDatasets = [];
foreach ($monthlyEventData as $y => $months) {
    $monthlyEventDatasets[] = ['label' => (string)$y, 'data' => array_values($months)];
}

/* =========================================================
   DISTRICT / ORG / CLASSIFICATION
========================================================= */
$districtAnalysis = analyticsRows($conn,
    "SELECT COALESCE(NULLIF(i.location_district,''),'Not specified') AS district,
            COUNT(*) AS incident_count,
            COUNT(DISTINCT e.id) AS event_count,
            COUNT(DISTINCT i.group_id) AS group_count,
            COUNT(DISTINCT i.type_id) AS type_count,
            COUNT(DISTINCT i.subtype_id) AS subtype_count
     {$incidentFrom} {$incidentWhere}
     GROUP BY district ORDER BY incident_count DESC LIMIT 20");

$districtClassification = analyticsRows($conn,
    "SELECT COALESCE(NULLIF(i.location_district,''),'Not specified') AS district,
            COALESCE(g.group_name,'Unclassified') AS group_name,
            COALESCE(t.type_name,'Unclassified') AS type_name,
            COALESCE(st.subtype_name,'Unclassified') AS subtype_name,
            COUNT(*) AS incident_count, COUNT(DISTINCT e.id) AS event_count
     {$incidentFrom} {$incidentWhere}
     GROUP BY district, g.id, t.id, st.id
     ORDER BY district, incident_count DESC LIMIT 200");

$organizationAnalysis = analyticsRows($conn,
    "SELECT o.id AS organization_id, o.organization_name,
            COUNT(i.id) AS incident_count,
            COUNT(DISTINCT e.id) AS event_count,
            COUNT(DISTINCT i.location_district) AS district_count
     FROM event_organizations eo
     INNER JOIN organizations o ON o.id = eo.organization_id
     INNER JOIN events e ON e.id = eo.event_id
     INNER JOIN event_incidents i ON i.event_id = e.id
     {$incidentWhere}
     GROUP BY o.id, o.organization_name
     ORDER BY incident_count DESC LIMIT 10");

$organizationDistrictAnalysis = analyticsRows($conn,
    "SELECT o.organization_name,
            COALESCE(NULLIF(i.location_district,''),'Not specified') AS district,
            COALESCE(g.group_name,'Unclassified') AS group_name,
            COALESCE(t.type_name,'Unclassified') AS type_name,
            COALESCE(st.subtype_name,'Unclassified') AS subtype_name,
            COUNT(i.id) AS incident_count, COUNT(DISTINCT e.id) AS event_count,
            MIN(i.incident_date) AS first_incident, MAX(i.incident_date) AS last_incident
     FROM event_organizations eo
     INNER JOIN organizations o ON o.id = eo.organization_id
     INNER JOIN events e ON e.id = eo.event_id
     INNER JOIN event_incidents i ON i.event_id = e.id
     LEFT JOIN incident_groups g ON g.id = i.group_id
     LEFT JOIN incident_types t ON t.id = i.type_id
     LEFT JOIN incident_subtypes st ON st.id = i.subtype_id
     {$incidentWhere}
     GROUP BY o.id, o.organization_name, district, g.id, t.id, st.id
     ORDER BY o.organization_name, incident_count DESC LIMIT 200");

$groupAnalysis = analyticsRows($conn,
    "SELECT COALESCE(g.group_name,'Unclassified') AS label, COUNT(*) AS total
     {$incidentFrom} {$incidentWhere}
     GROUP BY g.id, g.group_name ORDER BY total DESC");

$typeAnalysis = analyticsRows($conn,
    "SELECT COALESCE(t.type_name,'Unclassified') AS label, COUNT(*) AS total
     {$incidentFrom} {$incidentWhere}
     GROUP BY t.id, t.type_name ORDER BY total DESC LIMIT 15");

$subtypeAnalysis = analyticsRows($conn,
    "SELECT COALESCE(st.subtype_name,'Unclassified') AS label, COUNT(*) AS total
     {$incidentFrom} {$incidentWhere}
     GROUP BY st.id, st.subtype_name ORDER BY total DESC LIMIT 15");

$incidentStatusAnalysis = analyticsRows($conn,
    "SELECT i.status, COUNT(*) AS total {$incidentFrom} {$incidentWhere}
     GROUP BY i.status ORDER BY total DESC");

$eventStatusAnalysis = analyticsRows($conn,
    "SELECT e.status, COUNT(*) AS total FROM events e {$eventWhere}
     GROUP BY e.status ORDER BY total DESC");

$countryAnalysis = analyticsRows($conn,
    "SELECT COALESCE(NULLIF(e.country,''),'Not specified') AS country,
            COUNT(DISTINCT e.id) AS event_count,
            COUNT(i.id) AS incident_count
     FROM events e
     LEFT JOIN event_incidents i ON i.event_id = e.id AND i.is_deleted = 0
     {$eventWhere}
     GROUP BY country ORDER BY incident_count DESC LIMIT 10");

$groupMonthlyRows = analyticsRows($conn,
    "SELECT MONTH(i.incident_date) AS report_month, g.group_name, COUNT(*) AS total
     {$incidentFrom} {$incidentWhere}
     GROUP BY MONTH(i.incident_date), g.id, g.group_name ORDER BY report_month");

$groupMonthlyData = [];
foreach ($groupAnalysis as $group) $groupMonthlyData[$group['label']] = array_fill(1, 12, 0);
foreach ($groupMonthlyRows as $row) {
    $gn = $row['group_name'] ?? 'Unclassified'; $m = (int)$row['report_month'];
    if (isset($groupMonthlyData[$gn]) && $m >= 1 && $m <= 12) $groupMonthlyData[$gn][$m] = (int)$row['total'];
}
$groupMonthlyDatasets = [];
foreach ($groupMonthlyData as $name => $months) {
    $groupMonthlyDatasets[] = ['label' => $name, 'data' => array_values($months)];
}

$durationAnalysis = analyticsRows($conn,
    "SELECT CASE
            WHEN DATEDIFF(e.end_date, e.start_date) <= 1 THEN '1 Day'
            WHEN DATEDIFF(e.end_date, e.start_date) <= 3 THEN '2 - 3 Days'
            WHEN DATEDIFF(e.end_date, e.start_date) <= 7 THEN '4 - 7 Days'
            ELSE 'More than 7 Days' END AS duration_range,
            COUNT(*) AS total
     FROM events e {$eventWhere}
     GROUP BY duration_range
     ORDER BY MIN(DATEDIFF(e.end_date, e.start_date))");

$averageDuration = analyticsScalar($conn,
    "SELECT ROUND(AVG(DATEDIFF(e.end_date, e.start_date)), 1)
     FROM events e {$eventWhere}
       AND e.start_date IS NOT NULL AND e.end_date IS NOT NULL", 0);

$topEvents = analyticsRows($conn,
    "SELECT e.id, e.event_no, e.event_title, e.country, e.start_date, e.end_date, e.status,
            COUNT(i.id) AS incident_count
     FROM events e
     INNER JOIN event_incidents i ON i.event_id = e.id
     WHERE " . implode(' AND ', array_merge($eventConditions, ["i.is_deleted = 0"])) . "
     GROUP BY e.id, e.event_no, e.event_title, e.country, e.start_date, e.end_date, e.status
     ORDER BY incident_count DESC LIMIT 10");

$recentIncidents = analyticsRows($conn,
    "SELECT i.id, i.incident_no, i.incident_date, i.incident_time, i.incident_title,
            i.location_district, i.location_city, i.status,
            e.event_no, e.event_title, e.country,
            g.group_name, t.type_name, st.subtype_name
     {$incidentFrom} {$incidentWhere}
     ORDER BY i.incident_date DESC, i.id DESC LIMIT 100");

/* =========================================================
   LAYER 1: PERSONNEL & DELEGATION INTELLIGENCE
========================================================= */
$topDelegates = analyticsRows($conn,
    "SELECT p.id, p.full_name, p.designation, p.nationality,
            COUNT(DISTINCT em.event_id) AS event_count,
            SUM(CASE WHEN em.is_head_of_delegation = 1 THEN 1 ELSE 0 END) AS head_count
     FROM event_members em
     INNER JOIN persons p ON p.id = em.person_id
     INNER JOIN events e ON e.id = em.event_id
     {$eventWhere}
     GROUP BY p.id, p.full_name, p.designation, p.nationality
     ORDER BY event_count DESC, head_count DESC LIMIT 10");

$topParticipants = analyticsRows($conn,
    "SELECT p.id, p.full_name, p.designation,
            COUNT(DISTINCT ip.incident_id) AS incident_count,
            COUNT(DISTINCT i.event_id)     AS event_count
     FROM incident_participants ip
     INNER JOIN persons p ON p.id = ip.person_id
     INNER JOIN event_incidents i ON i.id = ip.incident_id
     INNER JOIN events e ON e.id = i.event_id
     {$incidentWhere}
     GROUP BY p.id, p.full_name, p.designation
     ORDER BY incident_count DESC LIMIT 10");

$delegationSizes = analyticsRows($conn,
    "SELECT e.id, e.event_no, e.event_title, e.country, e.start_date,
            COUNT(DISTINCT em.person_id) AS member_count,
            SUM(CASE WHEN em.is_head_of_delegation = 1 THEN 1 ELSE 0 END) AS heads
     FROM events e
     LEFT JOIN event_members em ON em.event_id = e.id
     {$eventWhere}
     GROUP BY e.id, e.event_no, e.event_title, e.country, e.start_date
     ORDER BY member_count DESC, e.start_date DESC LIMIT 10");

$designationAnalysis = analyticsRows($conn,
    "SELECT d.designation_name AS label, COUNT(DISTINCT pa.person_id) AS total
     FROM person_appointments pa
     INNER JOIN designations d ON d.id = pa.designation_id
     GROUP BY d.id, d.designation_name
     ORDER BY total DESC LIMIT 12");

$personsByOrganization = analyticsRows($conn,
    "SELECT o.organization_name AS label, COUNT(DISTINCT pa.person_id) AS total
     FROM person_appointments pa
     INNER JOIN organizations o ON o.id = pa.organization_id
     GROUP BY o.id, o.organization_name
     ORDER BY total DESC LIMIT 10");

$participantDensity = analyticsRows($conn,
    "SELECT i.id, i.incident_no, i.incident_title, i.incident_date,
            e.event_no, COUNT(DISTINCT ip.person_id) AS participant_count
     FROM event_incidents i
     INNER JOIN events e ON e.id = i.event_id
     LEFT JOIN incident_participants ip ON ip.incident_id = i.id
     {$incidentWhere}
     GROUP BY i.id, i.incident_no, i.incident_title, i.incident_date, e.event_no
     ORDER BY participant_count DESC, i.incident_date DESC LIMIT 10");

$headCount = (int)analyticsScalar($conn,
    "SELECT COUNT(DISTINCT em.person_id)
     FROM event_members em
     INNER JOIN events e ON e.id = em.event_id
     {$eventWhere} AND em.is_head_of_delegation = 1");

/* =========================================================
   LAYER 1: TEMPORAL DEEP PATTERNS
========================================================= */
$dayOfWeekAnalysis = analyticsRows($conn,
    "SELECT DAYNAME(i.incident_date) AS day_name, DAYOFWEEK(i.incident_date) AS day_num, COUNT(*) AS total
     {$incidentFrom} {$incidentWhere}
     GROUP BY day_name, day_num ORDER BY day_num");

$hourAnalysis = analyticsRows($conn,
    "SELECT HOUR(i.incident_time) AS hour_num, COUNT(*) AS total
     {$incidentFrom} {$incidentWhere}
       AND i.incident_time IS NOT NULL
     GROUP BY hour_num ORDER BY hour_num");

$quarterlyRows = analyticsRows($conn,
    "SELECT YEAR(i.incident_date) AS report_year, QUARTER(i.incident_date) AS report_quarter, COUNT(*) AS total
     {$incidentFrom} {$incidentWhere}
     GROUP BY report_year, report_quarter ORDER BY report_year, report_quarter");

$quarterLabels = ['Q1','Q2','Q3','Q4'];
$quarterlyData = [];
foreach ($selectedYears as $y) $quarterlyData[$y] = array_fill(1, 4, 0);
foreach ($quarterlyRows as $row) {
    $y = (int)$row['report_year']; $q = (int)$row['report_quarter'];
    if (isset($quarterlyData[$y]) && $q >= 1 && $q <= 4) $quarterlyData[$y][$q] = (int)$row['total'];
}
$quarterlyDatasets = [];
foreach ($quarterlyData as $y => $q) {
    $quarterlyDatasets[] = ['label' => (string)$y, 'data' => array_values($q)];
}

/* =========================================================
   LAYER 1: ENGAGEMENT FREQUENCY
========================================================= */
$engagementFrequency = analyticsRows($conn,
    "SELECT o.id, o.organization_name,
            COUNT(DISTINCT i.id) AS incident_count,
            COUNT(DISTINCT e.id) AS event_count,
            MIN(i.incident_date) AS first_engagement,
            MAX(i.incident_date) AS last_engagement,
            DATEDIFF(MAX(i.incident_date), MIN(i.incident_date)) AS span_days,
            CASE WHEN COUNT(DISTINCT i.id) > 1
                 THEN ROUND(DATEDIFF(MAX(i.incident_date), MIN(i.incident_date)) / (COUNT(DISTINCT i.id) - 1), 1)
                 ELSE NULL END AS avg_gap_days
     FROM event_organizations eo
     INNER JOIN organizations o ON o.id = eo.organization_id
     INNER JOIN events e ON e.id = eo.event_id
     INNER JOIN event_incidents i ON i.event_id = e.id
     {$incidentWhere}
     GROUP BY o.id, o.organization_name
     ORDER BY incident_count DESC LIMIT 10");

/* =========================================================
   LAYER 1: CROSS-DIMENSIONAL MATRIX
========================================================= */
$countryGroupMatrix = analyticsRows($conn,
    "SELECT COALESCE(NULLIF(e.country,''),'Not specified') AS country,
            COALESCE(g.group_name,'Unclassified') AS group_name, COUNT(*) AS total
     {$incidentFrom} {$incidentWhere}
     GROUP BY country, g.id, g.group_name
     ORDER BY country, total DESC LIMIT 100");

$countryTypeMatrix = analyticsRows($conn,
    "SELECT COALESCE(NULLIF(e.country,''),'Not specified') AS country,
            COALESCE(t.type_name,'Unclassified') AS type_name, COUNT(*) AS total
     {$incidentFrom} {$incidentWhere}
     GROUP BY country, t.id, t.type_name
     ORDER BY country, total DESC LIMIT 100");

/* =========================================================
   LAYER 1: DOCUMENTATION COVERAGE
========================================================= */
$imagesPerIncident = analyticsRows($conn,
    "SELECT i.id, i.incident_no, i.incident_title, i.incident_date,
            COUNT(ia.id) AS image_count
     FROM event_incidents i
     INNER JOIN events e ON e.id = i.event_id
     LEFT JOIN incident_attachments ia ON ia.incident_id = i.id
     {$incidentWhere}
     GROUP BY i.id, i.incident_no, i.incident_title, i.incident_date
     ORDER BY image_count DESC, i.incident_date DESC LIMIT 10");

$eventAttachmentStatsRaw = analyticsRows($conn,
    "SELECT COUNT(*) AS total_attachments,
            COUNT(DISTINCT ea.event_id) AS events_with_attachments
     FROM event_attachments ea
     INNER JOIN events e ON e.id = ea.event_id
     {$eventWhere}");
$eventAttachmentStats = $eventAttachmentStatsRaw[0] ?? ['total_attachments' => 0, 'events_with_attachments' => 0];

/* =========================================================
   LAYER 2: ZERO-INCIDENT EVENTS
========================================================= */
$zeroIncidentEvents = analyticsRows($conn,
    "SELECT e.id, e.event_no, e.event_title, e.country,
            e.start_date, e.end_date, e.status
     FROM events e
     LEFT JOIN event_incidents i ON i.event_id = e.id AND i.is_deleted = 0
     WHERE e.is_deleted = 0 AND i.id IS NULL
     ORDER BY e.start_date DESC LIMIT 10");

$zeroIncidentCount = (int)analyticsScalar($conn,
    "SELECT COUNT(*) FROM events e
     LEFT JOIN event_incidents i ON i.event_id = e.id AND i.is_deleted = 0
     WHERE e.is_deleted = 0 AND i.id IS NULL");

/* =========================================================
   LAYER 2: TREND — YoY, MoM, Cumulative, Rolling
========================================================= */
$yearTotals = [];
foreach ($monthlyIncidentData as $y => $months) $yearTotals[$y] = array_sum($months);
ksort($yearTotals);
$yoyGrowth = []; $yoyLabels = []; $prev = null;
foreach ($yearTotals as $y => $val) {
    $yoyLabels[] = (string)$y;
    $yoyGrowth[] = ($prev === null || $prev == 0) ? null
        : round((($val - $prev) / $prev) * 100, 1);
    $prev = $val;
}

$momDatasets = [];
foreach ($monthlyIncidentData as $y => $months) {
    $vals = array_values($months); $mom = [];
    foreach ($vals as $idx => $v) {
        if ($idx === 0) { $mom[] = null; continue; }
        $p = $vals[$idx-1];
        $mom[] = $p > 0 ? round((($v - $p) / $p) * 100, 1) : null;
    }
    $momDatasets[] = ['label' => (string)$y, 'data' => $mom];
}
$cumulativeDatasets = [];
foreach ($monthlyIncidentData as $y => $months) {
    $acc = 0; $cum = [];
    foreach (array_values($months) as $v) { $acc += $v; $cum[] = $acc; }
    $cumulativeDatasets[] = ['label' => (string)$y, 'data' => $cum];
}
$rollingDatasets = [];
foreach ($monthlyIncidentData as $y => $months) {
    $vals = array_values($months); $roll = [];
    for ($m = 0; $m < 12; $m++) {
        $roll[] = $m < 2 ? null : round(($vals[$m] + $vals[$m-1] + $vals[$m-2]) / 3, 1);
    }
    $rollingDatasets[] = ['label' => (string)$y, 'data' => $roll];
}

/* =========================================================
   LAYER 2: ANOMALY DETECTION
========================================================= */
$anomalies = [];
foreach ($monthlyIncidentData as $y => $months) {
    $vals = array_values($months); $n = count($vals);
    if (!$n) continue;
    $mean = array_sum($vals) / $n;
    $var = 0; foreach ($vals as $v) $var += pow($v - $mean, 2);
    $sd = sqrt($var / $n);
    $threshold = $mean + 2 * $sd;
    foreach ($vals as $idx => $v) {
        if ($v > $threshold && $v > 0) {
            $anomalies[] = [
                'year' => $y, 'month' => $monthNames[$idx],
                'value' => $v, 'mean' => round($mean, 1),
                'sd' => round($sd, 1), 'threshold' => round($threshold, 1)
            ];
        }
    }
}

/* =========================================================
   LAYER 2: CO-OCCURRENCE NETWORK
========================================================= */
$districtPairs = analyticsRows($conn,
    "SELECT a.location_district AS d1, b.location_district AS d2,
            COUNT(DISTINCT a.event_id) AS co_events
     FROM event_incidents a
     INNER JOIN event_incidents b
        ON a.event_id = b.event_id
       AND a.location_district < b.location_district
       AND a.location_district IS NOT NULL AND a.location_district <> ''
       AND b.location_district IS NOT NULL AND b.location_district <> ''
     WHERE a.is_deleted = 0 AND b.is_deleted = 0
     GROUP BY d1, d2 ORDER BY co_events DESC LIMIT 10");

$orgPairs = analyticsRows($conn,
    "SELECT o1.organization_name AS org1, o2.organization_name AS org2,
            COUNT(DISTINCT eo1.event_id) AS co_events
     FROM event_organizations eo1
     INNER JOIN event_organizations eo2
        ON eo1.event_id = eo2.event_id AND eo1.organization_id < eo2.organization_id
     INNER JOIN organizations o1 ON o1.id = eo1.organization_id
     INNER JOIN organizations o2 ON o2.id = eo2.organization_id
     INNER JOIN events e ON e.id = eo1.event_id
     WHERE e.is_deleted = 0
     GROUP BY org1, org2 ORDER BY co_events DESC LIMIT 10");

$delegatePairs = analyticsRows($conn,
    "SELECT p1.full_name AS person1, p2.full_name AS person2,
            COUNT(DISTINCT em1.event_id) AS co_events
     FROM event_members em1
     INNER JOIN event_members em2
        ON em1.event_id = em2.event_id AND em1.person_id < em2.person_id
     INNER JOIN persons p1 ON p1.id = em1.person_id
     INNER JOIN persons p2 ON p2.id = em2.person_id
     INNER JOIN events e ON e.id = em1.event_id
     WHERE e.is_deleted = 0
     GROUP BY person1, person2 ORDER BY co_events DESC LIMIT 10");

/* =========================================================
   LAYER 2: COMPOSITE SCORING
========================================================= */
$organizationScoring = analyticsRows($conn,
    "SELECT o.id, o.organization_name,
            COUNT(DISTINCT i.id) AS incidents,
            COUNT(DISTINCT i.location_district) AS districts,
            COUNT(DISTINCT e.id) AS events,
            (COUNT(DISTINCT i.id)
             + COUNT(DISTINCT i.location_district) * 3
             + COUNT(DISTINCT e.id) * 2) AS score
     FROM event_organizations eo
     INNER JOIN organizations o ON o.id = eo.organization_id
     INNER JOIN events e ON e.id = eo.event_id
     INNER JOIN event_incidents i ON i.event_id = e.id
     WHERE i.is_deleted = 0 AND e.is_deleted = 0
     GROUP BY o.id, o.organization_name
     ORDER BY score DESC LIMIT 10");

$districtScoring = analyticsRows($conn,
    "SELECT COALESCE(NULLIF(i.location_district, ''), 'Not specified') AS district,
            COUNT(DISTINCT i.id) AS incidents,
            COUNT(DISTINCT e.id) AS events,
            COUNT(DISTINCT eo.organization_id) AS organizations,
            ROUND(COUNT(DISTINCT i.id) / GREATEST(COUNT(DISTINCT e.id), 1), 1) AS intensity
     FROM event_incidents i
     INNER JOIN events e ON e.id = i.event_id
     LEFT JOIN event_organizations eo ON eo.event_id = e.id
     WHERE i.is_deleted = 0 AND e.is_deleted = 0
     GROUP BY district
     ORDER BY organizations DESC, intensity DESC LIMIT 10");

/* =========================================================
   LAYER 2: CONCENTRATION
========================================================= */
$orgHHI  = analyticsHHI(array_map('intval', array_column($organizationAnalysis, 'incident_count')));
$distHHI = analyticsHHI(array_map('intval', array_column($districtAnalysis, 'incident_count')));
$orgTop3  = analyticsTopShare(array_map('intval', array_column($organizationAnalysis, 'incident_count')));
$distTop3 = analyticsTopShare(array_map('intval', array_column($districtAnalysis, 'incident_count')));

/* =========================================================
   LAYER 2: APPOINTMENT LIFECYCLE
========================================================= */
$expiringAppointments = analyticsRows($conn,
    "SELECT p.full_name, d.designation_name, o.organization_name,
            pa.end_date, DATEDIFF(pa.end_date, CURDATE()) AS days_remaining
     FROM person_appointments pa
     INNER JOIN persons p ON p.id = pa.person_id
     INNER JOIN designations d ON d.id = pa.designation_id
     INNER JOIN organizations o ON o.id = pa.organization_id
     WHERE pa.end_date IS NOT NULL AND pa.end_date >= CURDATE()
       AND pa.end_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
     ORDER BY pa.end_date ASC LIMIT 15");

$tenureAnalysis = analyticsRows($conn,
    "SELECT CASE
        WHEN DATEDIFF(COALESCE(end_date, CURDATE()), start_date) < 365 THEN '< 1 Year'
        WHEN DATEDIFF(COALESCE(end_date, CURDATE()), start_date) < 730 THEN '1 - 2 Years'
        WHEN DATEDIFF(COALESCE(end_date, CURDATE()), start_date) < 1095 THEN '2 - 3 Years'
        ELSE '3+ Years' END AS tenure_range,
        COUNT(*) AS total
     FROM person_appointments
     GROUP BY tenure_range
     ORDER BY MIN(DATEDIFF(COALESCE(end_date, CURDATE()), start_date))");

$openAppointments = (int)analyticsScalar($conn,
    "SELECT COUNT(*) FROM person_appointments WHERE end_date IS NULL");

/* =========================================================
   LAYER 2: DATA COMPLETENESS
========================================================= */
$dataCompletenessRaw = analyticsRows($conn,
    "SELECT COUNT(*) AS total,
        SUM(CASE WHEN description IS NOT NULL AND description <> '' THEN 1 ELSE 0 END) AS has_description,
        SUM(CASE WHEN remarks IS NOT NULL AND remarks <> '' THEN 1 ELSE 0 END) AS has_remarks,
        SUM(CASE WHEN incident_time IS NOT NULL THEN 1 ELSE 0 END) AS has_time,
        SUM(CASE WHEN location_city IS NOT NULL AND location_city <> '' THEN 1 ELSE 0 END) AS has_city,
        SUM(CASE WHEN location_name IS NOT NULL AND location_name <> '' THEN 1 ELSE 0 END) AS has_location_name
     FROM event_incidents WHERE is_deleted = 0");
$dataCompleteness = $dataCompletenessRaw[0] ?? [];

$cTotal = (int)($dataCompleteness['total'] ?? 0);
$cPct = function ($v) use ($cTotal) { return $cTotal > 0 ? round(($v / $cTotal) * 100, 1) : 0; };
$completenessLabels = ['Description','Remarks','Time','City','Location','Images'];
$completenessValues = [
    $cPct((int)($dataCompleteness['has_description'] ?? 0)),
    $cPct((int)($dataCompleteness['has_remarks'] ?? 0)),
    $cPct((int)($dataCompleteness['has_time'] ?? 0)),
    $cPct((int)($dataCompleteness['has_city'] ?? 0)),
    $cPct((int)($dataCompleteness['has_location_name'] ?? 0)),
    $cPct($incidentsWithImages),
];
$completenessScore = $cTotal > 0
    ? round(array_sum($completenessValues) / count($completenessValues), 1) : 0;

/* =========================================================
   LAYER 2: COHORT — New orgs per quarter
========================================================= */
$orgCohort = analyticsRows($conn,
    "SELECT CONCAT(cy, ' Q', cq) AS cohort, cy, cq, COUNT(*) AS new_orgs
     FROM (
        SELECT eo.organization_id, YEAR(MIN(e.start_date)) AS cy,
               QUARTER(MIN(e.start_date)) AS cq
        FROM event_organizations eo
        INNER JOIN events e ON e.id = eo.event_id
        WHERE e.is_deleted = 0
        GROUP BY eo.organization_id
     ) AS fv
     GROUP BY cy, cq ORDER BY cy, cq");
$cohortLabels = array_column($orgCohort, 'cohort');
$cohortValues = array_map('intval', array_column($orgCohort, 'new_orgs'));

/* =========================================================
   LAYER 2: EVENT PRODUCTIVITY
========================================================= */
$eventProductivity = analyticsRows($conn,
    "SELECT e.event_no, e.event_title, e.start_date,
            DATEDIFF(e.end_date, e.start_date) + 1 AS duration_days,
            COUNT(i.id) AS incidents,
            ROUND(COUNT(i.id) / GREATEST(DATEDIFF(e.end_date, e.start_date) + 1, 1), 2) AS incidents_per_day
     FROM events e
     INNER JOIN event_incidents i ON i.event_id = e.id
     WHERE e.is_deleted = 0 AND i.is_deleted = 0
     GROUP BY e.id, e.event_no, e.event_title, e.start_date, e.end_date
     ORDER BY incidents_per_day DESC LIMIT 10");

/* =========================================================
   CHART DATA PREPARATION
========================================================= */
$districtLabels = array_column($districtAnalysis, 'district');
$districtValues = array_map('intval', array_column($districtAnalysis, 'incident_count'));
$groupLabels = array_column($groupAnalysis, 'label');
$groupValues = array_map('intval', array_column($groupAnalysis, 'total'));
$typeLabels = array_column($typeAnalysis, 'label');
$typeValues = array_map('intval', array_column($typeAnalysis, 'total'));
$subtypeLabels = array_column($subtypeAnalysis, 'label');
$subtypeValues = array_map('intval', array_column($subtypeAnalysis, 'total'));
$organizationLabels = array_column($organizationAnalysis, 'organization_name');
$organizationValues = array_map('intval', array_column($organizationAnalysis, 'incident_count'));
$countryLabels = array_column($countryAnalysis, 'country');
$countryIncidentValues = array_map('intval', array_column($countryAnalysis, 'incident_count'));
$incidentStatusLabels = array_column($incidentStatusAnalysis, 'status');
$incidentStatusValues = array_map('intval', array_column($incidentStatusAnalysis, 'total'));
$eventStatusLabels = array_column($eventStatusAnalysis, 'status');
$eventStatusValues = array_map('intval', array_column($eventStatusAnalysis, 'total'));
$durationLabels = array_column($durationAnalysis, 'duration_range');
$durationValues = array_map('intval', array_column($durationAnalysis, 'total'));

$topDelegateLabels = array_column($topDelegates, 'full_name');
$topDelegateValues = array_map('intval', array_column($topDelegates, 'event_count'));
$designationLabels = array_column($designationAnalysis, 'label');
$designationValues = array_map('intval', array_column($designationAnalysis, 'total'));
$personsOrgLabels = array_column($personsByOrganization, 'label');
$personsOrgValues = array_map('intval', array_column($personsByOrganization, 'total'));
$dayLabels = array_column($dayOfWeekAnalysis, 'day_name');
$dayValues = array_map('intval', array_column($dayOfWeekAnalysis, 'total'));
$hourLabels = array_map(function ($r) { return sprintf('%02d:00', (int)$r['hour_num']); }, $hourAnalysis);
$hourValues = array_map('intval', array_column($hourAnalysis, 'total'));

$tenureLabels = array_column($tenureAnalysis, 'tenure_range');
$tenureValues = array_map('intval', array_column($tenureAnalysis, 'total'));

/* =========================================================
   EXECUTIVE SUMMARY — Offline narrative generation
========================================================= */
$summaryInsights = [];
$healthScore = 100;
$fmtPct = function ($v) { return round((float)$v, 1) . '%'; };

/* 1) Reporting period snapshot */
$yearsLabel = count($selectedYears) === 1
    ? (string)$selectedYears[0]
    : implode(', ', $selectedYears);
$periodLabel = $selectedMonth > 0
    ? "{$monthNames[$selectedMonth-1]} {$yearsLabel}"
    : $yearsLabel;

if ($totalEvents === 0 && $totalIncidents === 0) {
    $summaryInsights[] = [
        'type' => 'info', 'icon' => 'fa-info-circle',
        'title' => 'No data for the selected period',
        'text' => 'No events or incidents matched the current filters. Try widening the date range or resetting filters.'
    ];
} else {
    $summaryInsights[] = [
        'type' => 'info', 'icon' => 'fa-globe',
        'title' => 'Reporting period snapshot',
        'text' => "During {$periodLabel}, the system records {$totalEvents} event"
                . ($totalEvents != 1 ? 's' : '')
                . " involving {$totalOrganizations} organization"
                . ($totalOrganizations != 1 ? 's' : '')
                . ", producing {$totalIncidents} incident"
                . ($totalIncidents != 1 ? 's' : '')
                . " across {$totalDistricts} district"
                . ($totalDistricts != 1 ? 's' : '') . '.'
    ];
}

/* 2) Growth signal — latest YoY change */
$latestYoY = null; $prevYearForYoY = null; $currentYoYYear = null;
for ($i = count($yoyGrowth) - 1; $i >= 0; $i--) {
    if ($yoyGrowth[$i] !== null) {
        $latestYoY        = $yoyGrowth[$i];
        $prevYearForYoY   = $yoyLabels[$i - 1] ?? null;
        $currentYoYYear   = $yoyLabels[$i] ?? null;
        break;
    }
}
if ($latestYoY !== null && $prevYearForYoY && $currentYoYYear) {
    if ($latestYoY >= 10) {
        $summaryInsights[] = ['type'=>'success','icon'=>'fa-arrow-trend-up',
            'title'=>'Growing activity',
            'text'=>"Incident volume grew {$latestYoY}% in {$currentYoYYear} versus {$prevYearForYoY}."];
    } elseif ($latestYoY <= -10) {
        $summaryInsights[] = ['type'=>'warning','icon'=>'fa-arrow-trend-down',
            'title'=>'Declining activity',
            'text'=>"Incident volume dropped ".abs($latestYoY)."% in {$currentYoYYear} versus {$prevYearForYoY}."];
    } else {
        $summaryInsights[] = ['type'=>'info','icon'=>'fa-chart-line',
            'title'=>'Stable activity',
            'text'=>"Incident volume is broadly stable ({$latestYoY}% change) in {$currentYoYYear}."];
    }
}

/* 3) Leading organization */
if ($organizationAnalysis) {
    $top = $organizationAnalysis[0];
    $pct = $totalIncidents > 0 ? round(($top['incident_count'] / $totalIncidents) * 100, 1) : 0;
    $summaryInsights[] = ['type'=>'success','icon'=>'fa-building',
        'title'=>'Leading organization',
        'text'=>"\"{$top['organization_name']}\" is the most engaged partner with "
              .number_format($top['incident_count'])." incident(s) — ".$fmtPct($pct)
              ." of the filtered total across ".number_format($top['district_count'])." district(s)."];
}

/* 4) Leading district */
if ($districtAnalysis) {
    $top = $districtAnalysis[0];
    $pct = $totalIncidents > 0 ? round(($top['incident_count'] / $totalIncidents) * 100, 1) : 0;
    $summaryInsights[] = ['type'=>'info','icon'=>'fa-map-location-dot',
        'title'=>'Most active district',
        'text'=>"{$top['district']} tops the geography with "
              .number_format($top['incident_count'])." incident(s) (".$fmtPct($pct).") across "
              .number_format($top['event_count'])." event(s)."];
}

/* 5) Dominant classification */
if ($groupAnalysis) {
    $top = $groupAnalysis[0];
    $pct = $totalIncidents > 0 ? round(($top['total'] / $totalIncidents) * 100, 1) : 0;
    $summaryInsights[] = ['type'=>'info','icon'=>'fa-layer-group',
        'title'=>'Dominant engagement type',
        'text'=>"\"{$top['label']}\" leads the engagement mix at ".$fmtPct($pct)
              ." of incidents (".number_format($top['total'])." records)."];
}

/* 6) Concentration — HHI / Top-3 */
if ($orgHHI >= 2500) {
    $summaryInsights[] = ['type'=>'warning','icon'=>'fa-diagram-project',
        'title'=>'High organization concentration',
        'text'=>"Org HHI is {$orgHHI} — engagement is highly concentrated. Consider diversifying partner outreach."];
    $healthScore -= 10;
} elseif ($orgHHI >= 1500) {
    $summaryInsights[] = ['type'=>'info','icon'=>'fa-diagram-project',
        'title'=>'Moderate concentration',
        'text'=>"Org HHI is {$orgHHI} — partner engagement is moderately concentrated."];
}
if ($orgTop3 >= 70 && count($organizationAnalysis) > 1) {
    $summaryInsights[] = ['type'=>'warning','icon'=>'fa-chart-pie',
        'title'=>'Top-heavy workload',
        'text'=>"Top 3 organizations account for ".$fmtPct($orgTop3)." of incidents — a reliability risk if one becomes inactive."];
    $healthScore -= 5;
}

/* 7) Data completeness */
if ($cTotal > 0) {
    if ($completenessScore < 60) {
        $summaryInsights[] = ['type'=>'warning','icon'=>'fa-clipboard-list',
            'title'=>'Low data completeness',
            'text'=>"Average field completeness is ".$fmtPct($completenessScore)
                  ." across incidents. Enrich descriptions, remarks, and location data to improve reporting quality."];
        $healthScore -= 15;
    } elseif ($completenessScore < 85) {
        $summaryInsights[] = ['type'=>'info','icon'=>'fa-clipboard-list',
            'title'=>'Data completeness acceptable',
            'text'=>"Average field completeness is ".$fmtPct($completenessScore)
                  .". A few fields still need attention for full reporting quality."];
        $healthScore -= 5;
    } else {
        $summaryInsights[] = ['type'=>'success','icon'=>'fa-clipboard-list',
            'title'=>'Excellent data quality',
            'text'=>"Average field completeness is ".$fmtPct($completenessScore)
                  ." — records are well-documented."];
    }
}

/* 8) Idle delegations */
if ($zeroIncidentCount > 0) {
    $summaryInsights[] = ['type'=>'warning','icon'=>'fa-circle-exclamation',
        'title'=>'Idle delegations',
        'text'=>"{$zeroIncidentCount} event(s) have no recorded incidents. Verify whether the delegation was truly inactive or data entry is pending."];
    $healthScore -= min(15, $zeroIncidentCount * 3);
}

/* 9) Image coverage */
if ($totalIncidents > 0) {
    if ($imageCoverage < 30) {
        $summaryInsights[] = ['type'=>'warning','icon'=>'fa-images',
            'title'=>'Low image coverage',
            'text'=>"Only ".$fmtPct($imageCoverage)." of incidents have photographic evidence. Enforce photo capture to strengthen audits."];
        $healthScore -= 10;
    } elseif ($imageCoverage < 70) {
        $summaryInsights[] = ['type'=>'info','icon'=>'fa-images',
            'title'=>'Partial image coverage',
            'text'=>"Image coverage is ".$fmtPct($imageCoverage).". Improving documentation will support future verification."];
    } else {
        $summaryInsights[] = ['type'=>'success','icon'=>'fa-images',
            'title'=>'Strong image coverage',
            'text'=>"Image coverage is ".$fmtPct($imageCoverage)." — incidents are well-documented visually."];
    }
}

/* 10) Statistical anomalies */
if (count($anomalies) > 0) {
    $topAnom = $anomalies[0];
    $summaryInsights[] = ['type'=>'info','icon'=>'fa-triangle-exclamation',
        'title'=>'Statistical spikes detected',
        'text'=>count($anomalies)." month(s) exceeded the mean + 2σ threshold. Most notable: "
              ."{$topAnom['month']} {$topAnom['year']} with ".number_format($topAnom['value'])
              ." incidents (threshold ".$topAnom['threshold'].")."];
}

/* 11) Appointment expiries */
if (!empty($expiringAppointments)) {
    $urgent = array_filter($expiringAppointments, fn($a) => (int)$a['days_remaining'] <= 30);
    if (count($urgent) > 0) {
        $summaryInsights[] = ['type'=>'danger','icon'=>'fa-hourglass-end',
            'title'=>'Urgent appointment renewals',
            'text'=>count($urgent)." appointment(s) expire within 30 days. Renew or transition personnel to maintain continuity."];
        $healthScore -= 10;
    } else {
        $summaryInsights[] = ['type'=>'warning','icon'=>'fa-hourglass-half',
            'title'=>'Upcoming appointment expiries',
            'text'=>count($expiringAppointments)." appointment(s) expire within 90 days. Plan renewals in advance."];
    }
}

/* 12) Peak activity window */
$peakYear = null; $peakMonth = null; $peakVal = 0;
foreach ($monthlyIncidentData as $y => $months) {
    foreach ($months as $m => $v) {
        if ($v > $peakVal) { $peakVal = $v; $peakYear = $y; $peakMonth = $m; }
    }
}
if ($peakVal > 0 && $peakMonth) {
    $summaryInsights[] = ['type'=>'info','icon'=>'fa-fire',
        'title'=>'Peak activity window',
        'text'=>"The busiest month was ".$monthNames[$peakMonth-1]." {$peakYear} with "
              .number_format($peakVal)." incident(s)."];
}

/* 13) Weekly pattern */
if ($dayOfWeekAnalysis) {
    $topDay = $dayOfWeekAnalysis[0];
    foreach ($dayOfWeekAnalysis as $d) if ($d['total'] > $topDay['total']) $topDay = $d;
    $summaryInsights[] = ['type'=>'info','icon'=>'fa-calendar-day',
        'title'=>'Weekly activity pattern',
        'text'=>"Engagements cluster on {$topDay['day_name']} ("
              .number_format($topDay['total'])." incident(s))."];
}

/* 14) One-off engagements */
$oneOff = 0;
foreach ($engagementFrequency as $ef) if ((int)$ef['incident_count'] <= 1) $oneOff++;
if ($oneOff > 0 && count($engagementFrequency) > 1) {
    $summaryInsights[] = ['type'=>'info','icon'=>'fa-handshake',
        'title'=>'One-off engagements',
        'text'=>"{$oneOff} of the top organizations were engaged only once in this period — potential for relationship deepening."];
}

/* 15) Best productivity event */
if ($eventProductivity) {
    $top = $eventProductivity[0];
    if ((float)$top['incidents_per_day'] >= 1) {
        $summaryInsights[] = ['type'=>'success','icon'=>'fa-bolt',
            'title'=>'High-productivity event',
            'text'=>"Event {$top['event_no']} (\"{$top['event_title']}\") generated "
                  .$top['incidents_per_day']." incident(s) per day — the highest engagement density."];
    }
}

/* Health score finalize */
$healthScore = max(0, min(100, $healthScore));
$healthLabel = $healthScore >= 80 ? 'Healthy'
             : ($healthScore >= 60 ? 'Fair'
             : ($healthScore >= 40 ? 'Needs attention' : 'Critical'));
$healthClass = $healthScore >= 80 ? 'success'
             : ($healthScore >= 60 ? 'warn'
             : 'danger');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>FDMS | Advanced Analytics</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        :root{--primary:#4318FF;--primary-light:#7551FF;--background:#f4f6fa;--card:#ffffff;--text:#263b5c;--muted:#718096;--border:#e7eaf0;}
        body{background:var(--background);font-family:Arial,sans-serif;color:var(--text);}
        .page-heading{font-size:25px;font-weight:700;color:var(--text);}
        .page-subtitle{color:var(--muted);font-size:13px;}
        .section-heading{font-size:17px;font-weight:700;color:var(--text);margin-bottom:15px;}
        .analytics-card{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:20px;height:100%;box-shadow:0 3px 12px rgba(0,0,0,.035);}
        .stat-card{display:flex;align-items:center;gap:15px;min-height:112px;}
        .stat-icon{width:48px;height:48px;border-radius:12px;display:flex;align-items:center;justify-content:center;background:#eeeaff;color:var(--primary);font-size:20px;flex-shrink:0;}
        .stat-icon.alt{background:#e8f7f0;color:#05CD99;}
        .stat-icon.warn{background:#fff4e5;color:#FF8A00;}
        .stat-icon.danger{background:#fdecec;color:#E31A1A;}
        .stat-value{font-size:27px;font-weight:700;color:var(--text);line-height:1.2;}
        .stat-label{color:var(--muted);font-size:12px;margin-top:5px;}
        .chart-container{position:relative;height:300px;width:100%;}
        .chart-container.large{height:350px;}
        .filter-card{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:20px;margin-bottom:22px;}
        .form-label{font-size:12px;font-weight:700;color:#596579;}
        .form-select,.form-control{font-size:13px;border-color:#dfe3eb;border-radius:7px;}
        .form-select:focus,.form-control:focus{border-color:var(--primary);box-shadow:0 0 0 .15rem rgba(67,24,255,.1);}
        .btn-primary{background:var(--primary);border-color:var(--primary);}
        .btn-primary:hover{background:#3210cf;border-color:#3210cf;}
        .table{font-size:12px;vertical-align:middle;}
        .table thead th{background:#263b5c;color:#fff;font-weight:600;white-space:nowrap;padding:11px;}
        .table tbody td{padding:10px;}
        .table-responsive{border-radius:8px;}
        .badge-status{font-size:10px;padding:6px 9px;border-radius:20px;}
        .section-label{display:inline-flex;align-items:center;gap:7px;color:var(--primary);font-size:11px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;margin-bottom:8px;}
        .year-select{min-height:105px;}
        .filter-note{font-size:11px;color:var(--muted);}
        .empty-state{padding:25px;text-align:center;color:var(--muted);font-size:13px;}
        .matrix-table{min-width:850px;}
        .matrix-table td{white-space:normal;}
        .table-title{font-weight:700;font-size:14px;color:var(--text);}
        .table-subtitle{color:var(--muted);font-size:11px;margin-top:3px;}
        .kpi-pill{display:inline-block;background:#f0ecff;color:var(--primary);padding:3px 9px;border-radius:20px;font-size:11px;font-weight:600;}
        @media(max-width:768px){.page-heading{font-size:21px;}.analytics-card{padding:15px;}.chart-container{height:260px;}}
    </style>
</head>
<body>

<?php require_once "includes/sidebar.php"; ?>

<div class="container-fluid">

    <!-- PAGE HEADER -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <div class="page-heading"><i class="fa-solid fa-chart-line me-2"></i>Advanced Analytics</div>
            <div class="page-subtitle">Foreign Delegation Management System | Deep Intelligence & Performance Analysis</div>
        </div>
        <div class="d-flex gap-2">
            <button class="btn btn-outline-secondary btn-sm" onclick="window.print()">
                <i class="fa-solid fa-print me-1"></i>Print
            </button>
            <a href="analytics.php" class="btn btn-outline-primary btn-sm">
                <i class="fa-solid fa-rotate me-1"></i>Reset Filters
            </a>
        </div>
    </div>

    <!-- FILTERS -->
    <form method="GET" class="filter-card">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <div class="section-heading mb-0"><i class="fa-solid fa-filter me-2"></i>Analytics Filters</div>
                <div class="filter-note">Select multiple years to compare monthly activity.</div>
            </div>
            <span class="badge text-bg-light"><i class="fa-solid fa-sliders me-1"></i>Report Configuration</span>
        </div>
        <div class="row g-3">
            <div class="col-lg-3 col-md-6">
                <label class="form-label">Comparison Years</label>
                <select name="years[]" class="form-select year-select" multiple>
                    <?php foreach ($yearOptions as $year): ?>
                        <option value="<?= $year ?>" <?= in_array($year, $selectedYears, true) ? 'selected' : '' ?>><?= $year ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="filter-note mt-1">Hold Ctrl to select multiple years.</div>
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label">Month</label>
                <select name="month" class="form-select">
                    <option value="0">All Months</option>
                    <?php foreach ($monthNames as $index => $month): ?>
                        <option value="<?= $index + 1 ?>" <?= $selectedMonth === ($index + 1) ? 'selected' : '' ?>><?= ae($month) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label">From Date</label>
                <input type="date" name="from_date" class="form-control" value="<?= ae($fromDate) ?>">
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label">To Date</label>
                <input type="date" name="to_date" class="form-control" value="<?= ae($toDate) ?>">
            </div>
            <div class="col-lg-3 col-md-6">
                <label class="form-label">Country</label>
                <select name="country" class="form-select">
                    <option value="">All Countries</option>
                    <?php foreach ($countries as $country): ?>
                        <option value="<?= ae($country['country']) ?>" <?= $selectedCountry === $country['country'] ? 'selected' : '' ?>><?= ae($country['country']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-lg-3 col-md-6">
                <label class="form-label">Organization</label>
                <select name="organization" class="form-select">
                    <option value="0">All Organizations</option>
                    <?php foreach ($organizations as $organization): ?>
                        <option value="<?= (int)$organization['id'] ?>" <?= $selectedOrganization === (int)$organization['id'] ? 'selected' : '' ?>><?= ae($organization['organization_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-lg-3 col-md-6">
                <label class="form-label">District</label>
                <select name="district" class="form-select">
                    <option value="">All Districts</option>
                    <?php foreach ($districts as $district): ?>
                        <option value="<?= ae($district['location_district']) ?>" <?= $selectedDistrict === $district['location_district'] ? 'selected' : '' ?>><?= ae($district['location_district']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label">Event Status</label>
                <select name="event_status" class="form-select">
                    <option value="">All Statuses</option>
                    <?php foreach ($validEventStatuses as $status): ?>
                        <option value="<?= ae($status) ?>" <?= $selectedEventStatus === $status ? 'selected' : '' ?>><?= ae($status) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label">Incident Status</label>
                <select name="incident_status" class="form-select">
                    <option value="">All Statuses</option>
                    <?php foreach ($validIncidentStatuses as $status): ?>
                        <option value="<?= ae($status) ?>" <?= $selectedIncidentStatus === $status ? 'selected' : '' ?>><?= ae($status) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label">Group</label>
                <select name="group_id" id="groupFilter" class="form-select">
                    <option value="0">All Groups</option>
                    <?php foreach ($groups as $group): ?>
                        <option value="<?= (int)$group['id'] ?>" <?= $selectedGroup === (int)$group['id'] ? 'selected' : '' ?>><?= ae($group['group_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label">Type</label>
                <select name="type_id" id="typeFilter" class="form-select">
                    <option value="0">All Types</option>
                    <?php foreach ($types as $type): ?>
                        <option value="<?= (int)$type['id'] ?>" data-group="<?= (int)$type['group_id'] ?>" <?= $selectedType === (int)$type['id'] ? 'selected' : '' ?>><?= ae($type['type_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label">Sub Type</label>
                <select name="subtype_id" id="subtypeFilter" class="form-select">
                    <option value="0">All Sub Types</option>
                    <?php foreach ($subtypes as $subtype): ?>
                        <option value="<?= (int)$subtype['id'] ?>" data-type="<?= (int)$subtype['type_id'] ?>" <?= $selectedSubtype === (int)$subtype['id'] ? 'selected' : '' ?>><?= ae($subtype['subtype_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 d-flex justify-content-end">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="fa-solid fa-chart-simple me-2"></i>Generate Analytics
                </button>
            </div>
        </div>
    </form>

    <!-- SUMMARY CARDS -->
    <div class="row g-3 mb-4">
        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon"><i class="fa-solid fa-calendar-check"></i></div>
                <div><div class="stat-value"><?= analyticsNumber($totalEvents) ?></div><div class="stat-label">Total Events</div></div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon"><i class="fa-solid fa-list-check"></i></div>
                <div><div class="stat-value"><?= analyticsNumber($totalIncidents) ?></div><div class="stat-label">Total Incidents / Engagements</div></div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon"><i class="fa-solid fa-map-location-dot"></i></div>
                <div><div class="stat-value"><?= analyticsNumber($totalDistricts) ?></div><div class="stat-label">Districts Covered</div></div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon"><i class="fa-solid fa-building"></i></div>
                <div><div class="stat-value"><?= analyticsNumber($totalOrganizations) ?></div><div class="stat-label">Organizations Involved</div></div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon alt"><i class="fa-solid fa-users"></i></div>
                <div><div class="stat-value"><?= analyticsNumber($totalEventMembers) ?></div><div class="stat-label">Unique Delegation Members</div></div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon warn"><i class="fa-solid fa-user-tie"></i></div>
                <div><div class="stat-value"><?= analyticsNumber($headCount) ?></div><div class="stat-label">Heads of Delegation</div></div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon danger"><i class="fa-solid fa-images"></i></div>
                <div><div class="stat-value"><?= analyticsNumber($totalImages) ?></div><div class="stat-label">Incident Images</div></div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon alt"><i class="fa-solid fa-gauge-high"></i></div>
                <div><div class="stat-value"><?= ae($imageCoverage) ?>%</div><div class="stat-label">Image Coverage</div></div>
            </div>
        </div>
    </div>

    <!-- ★ EXECUTIVE SUMMARY (offline narrative) -->
    <div class="analytics-card mb-4" style="border-left:4px solid var(--primary);">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div>
                <div class="section-heading mb-0">
                    <i class="fa-solid fa-file-lines me-2"></i>Executive Summary
                </div>
                <div class="page-subtitle mt-1">
                    Auto-generated narrative from the analytics data — 100% offline.
                </div>
            </div>
            <div class="d-flex align-items-center gap-3">
                <div class="text-end">
                    <div class="page-subtitle">Data Health Score</div>
                    <div style="font-size:22px;font-weight:700;"
                         class="text-<?= $healthClass === 'success' ? 'success' : ($healthClass === 'warn' ? 'warning' : 'danger') ?>">
                        <?= $healthScore ?>/100
                    </div>
                </div>
                <span class="kpi-pill" style="background:<?= $healthClass === 'success' ? '#e8f7f0' : ($healthClass === 'warn' ? '#fff4e5' : '#fdecec') ?>;color:<?= $healthClass === 'success' ? '#05CD99' : ($healthClass === 'warn' ? '#FF8A00' : '#E31A1A') ?>;">
                    <?= ae($healthLabel) ?>
                </span>
                <button type="button" class="btn btn-outline-secondary btn-sm"
                        onclick="copySummary(this)" title="Copy summary as text">
                    <i class="fa-solid fa-copy me-1"></i>Copy
                </button>
            </div>
        </div>

        <div class="row g-3">
            <?php foreach ($summaryInsights as $ins):
                $accent = $ins['type'] === 'success' ? '#05CD99'
                        : ($ins['type'] === 'warning' ? '#FF8A00'
                        : ($ins['type'] === 'danger'  ? '#E31A1A' : '#4318FF'));
                $bg     = $ins['type'] === 'success' ? '#e8f7f0'
                        : ($ins['type'] === 'warning' ? '#fff4e5'
                        : ($ins['type'] === 'danger'  ? '#fdecec' : '#eef2ff'));
            ?>
                <div class="col-xl-6 summary-item">
                    <div style="display:flex;gap:12px;padding:14px;border-radius:10px;background:<?= $bg ?>;border-left:3px solid <?= $accent ?>;height:100%;">
                        <div style="color:<?= $accent ?>;font-size:18px;flex-shrink:0;padding-top:2px;">
                            <i class="fa-solid <?= ae($ins['icon']) ?>"></i>
                        </div>
                        <div>
                            <div class="summary-title"
                                 style="font-weight:700;color:<?= $accent ?>;font-size:13px;margin-bottom:4px;">
                                <?= ae($ins['title']) ?>
                            </div>
                            <div class="summary-text"
                                 style="font-size:12px;color:#263b5c;line-height:1.5;">
                                <?= ae($ins['text']) ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ★ LAYER 2: TREND & GROWTH -->
    <div class="section-label"><i class="fa-solid fa-chart-line"></i>Trend & Growth</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon <?= $orgHHI >= 2500 ? 'danger' : ($orgHHI >= 1500 ? 'warn' : 'alt') ?>">
                    <i class="fa-solid fa-diagram-project"></i></div>
                <div><div class="stat-value"><?= $orgHHI ?></div><div class="stat-label">Org HHI — <?= ae(analyticsHHILabel($orgHHI)) ?></div></div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon <?= $distHHI >= 2500 ? 'danger' : ($distHHI >= 1500 ? 'warn' : 'alt') ?>">
                    <i class="fa-solid fa-map"></i></div>
                <div><div class="stat-value"><?= $distHHI ?></div><div class="stat-label">District HHI — <?= ae(analyticsHHILabel($distHHI)) ?></div></div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon warn"><i class="fa-solid fa-arrow-trend-up"></i></div>
                <div><div class="stat-value"><?= $orgTop3 ?>%</div><div class="stat-label">Top-3 Orgs Share</div></div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon alt"><i class="fa-solid fa-chart-simple"></i></div>
                <div><div class="stat-value"><?= $completenessScore ?>%</div><div class="stat-label">Data Completeness Score</div></div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Year-over-Year Growth (%)</div>
                <div class="page-subtitle mb-3">Positive = growth, negative = decline vs previous year.</div>
                <div class="chart-container"><canvas id="yoyChart"></canvas></div>
            </div>
        </div>
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Cumulative YTD Comparison</div>
                <div class="page-subtitle mb-3">Running total across the year — shows pace.</div>
                <div class="chart-container"><canvas id="cumulativeChart"></canvas></div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Month-over-Month Change (%)</div>
                <div class="chart-container"><canvas id="momChart"></canvas></div>
            </div>
        </div>
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">3-Month Rolling Average</div>
                <div class="chart-container"><canvas id="rollingChart"></canvas></div>
            </div>
        </div>
    </div>

    <!-- ★ LAYER 2: ANOMALY & DATA HEALTH -->
    <div class="section-label"><i class="fa-solid fa-triangle-exclamation"></i>Anomaly & Data Health</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Statistical Spikes (&gt; mean + 2σ)</div>
                <div class="page-subtitle mb-3">Months with unusually high incident counts.</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>Year</th><th>Month</th><th>Value</th><th>Mean</th><th>Threshold</th></tr></thead>
                        <tbody>
                        <?php if ($anomalies): ?>
                            <?php foreach ($anomalies as $a): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($a['year']) ?></td>
                                    <td><?= ae($a['month']) ?></td>
                                    <td class="fw-bold text-danger"><?= analyticsNumber($a['value']) ?></td>
                                    <td><?= ae($a['mean']) ?></td>
                                    <td><?= ae($a['threshold']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" class="empty-state">No anomalies detected.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Data Completeness by Field</div>
                <div class="page-subtitle mb-3">% of incidents with each field filled.</div>
                <div class="chart-container"><canvas id="completenessChart"></canvas></div>
            </div>
        </div>
    </div>

    <div class="analytics-card mb-4">
        <div class="section-heading"><i class="fa-solid fa-circle-exclamation me-2"></i>Idle Delegations (Events with 0 Incidents)</div>
        <div class="page-subtitle mb-3">
            Total: <span class="kpi-pill"><?= analyticsNumber($zeroIncidentCount) ?></span> events have no recorded engagements.
        </div>
        <div class="table-responsive">
            <table class="table table-hover">
                <thead><tr><th>Event No</th><th>Event</th><th>Country</th><th>Start</th><th>End</th><th>Status</th></tr></thead>
                <tbody>
                <?php if ($zeroIncidentEvents): ?>
                    <?php foreach ($zeroIncidentEvents as $z): ?>
                        <tr>
                            <td class="fw-semibold"><?= ae($z['event_no']) ?></td>
                            <td><?= ae($z['event_title']) ?></td>
                            <td><?= ae($z['country']) ?></td>
                            <td><?= analyticsDate($z['start_date']) ?></td>
                            <td><?= analyticsDate($z['end_date']) ?></td>
                            <td><span class="badge bg-light text-dark badge-status"><?= ae($z['status']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="empty-state">All events have incidents. Well done.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ★ LAYER 1: PERSONNEL & DELEGATION -->
    <div class="section-label"><i class="fa-solid fa-user-tie"></i>Personnel & Delegation Intelligence</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Top Delegates by Events Attended</div>
                <div class="page-subtitle mb-3">Based on recorded event membership.</div>
                <div class="chart-container large"><canvas id="topDelegatesChart"></canvas></div>
            </div>
        </div>
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Designation Distribution</div>
                <div class="page-subtitle mb-3">Distinct persons by active appointment designation.</div>
                <div class="chart-container large"><canvas id="designationChart"></canvas></div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-xl-7">
            <div class="analytics-card">
                <div class="section-heading">Delegation Composition</div>
                <div class="page-subtitle mb-3">Members and heads of delegation per event.</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>Event No</th><th>Event</th><th>Country</th><th>Start</th><th>Members</th><th>Heads</th></tr></thead>
                        <tbody>
                        <?php if ($delegationSizes): ?>
                            <?php foreach ($delegationSizes as $row): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($row['event_no']) ?></td>
                                    <td><?= ae($row['event_title']) ?></td>
                                    <td><?= ae($row['country']) ?></td>
                                    <td><?= analyticsDate($row['start_date']) ?></td>
                                    <td><span class="kpi-pill"><?= analyticsNumber($row['member_count']) ?></span></td>
                                    <td><?= analyticsNumber($row['heads']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="6" class="empty-state">No delegation records.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-xl-5">
            <div class="analytics-card">
                <div class="section-heading">Persons by Organization</div>
                <div class="page-subtitle mb-3">Persons with active appointments.</div>
                <div class="chart-container"><canvas id="personsOrgChart"></canvas></div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Top Incident Participants</div>
                <div class="page-subtitle mb-3">Persons attending the most incidents.</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>Person</th><th>Designation</th><th>Incidents</th><th>Events</th></tr></thead>
                        <tbody>
                        <?php if ($topParticipants): ?>
                            <?php foreach ($topParticipants as $row): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($row['full_name']) ?></td>
                                    <td><?= ae($row['designation']) ?></td>
                                    <td><span class="kpi-pill"><?= analyticsNumber($row['incident_count']) ?></span></td>
                                    <td><?= analyticsNumber($row['event_count']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="4" class="empty-state">No incident participant data.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Participant Density (per Incident)</div>
                <div class="page-subtitle mb-3">Incidents with the most participants.</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>Incident No</th><th>Title</th><th>Date</th><th>Participants</th></tr></thead>
                        <tbody>
                        <?php if ($participantDensity): ?>
                            <?php foreach ($participantDensity as $row): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($row['incident_no']) ?></td>
                                    <td><?= ae($row['incident_title']) ?></td>
                                    <td><?= analyticsDate($row['incident_date']) ?></td>
                                    <td><span class="kpi-pill"><?= analyticsNumber($row['participant_count']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="4" class="empty-state">No participant records.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- ★ LAYER 1: TEMPORAL PATTERNS -->
    <div class="section-label"><i class="fa-solid fa-clock"></i>Temporal Patterns</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-4">
            <div class="analytics-card">
                <div class="section-heading">Day of Week Activity</div>
                <div class="chart-container"><canvas id="dayOfWeekChart"></canvas></div>
            </div>
        </div>
        <div class="col-xl-4">
            <div class="analytics-card">
                <div class="section-heading">Hour of Day Activity</div>
                <div class="chart-container"><canvas id="hourChart"></canvas></div>
            </div>
        </div>
        <div class="col-xl-4">
            <div class="analytics-card">
                <div class="section-heading">Quarterly Comparison</div>
                <div class="chart-container"><canvas id="quarterlyChart"></canvas></div>
            </div>
        </div>
    </div>

    <!-- ★ LAYER 1: ENGAGEMENT FREQUENCY -->
    <div class="section-label"><i class="fa-solid fa-arrows-rotate"></i>Engagement Frequency & Gaps</div>
    <div class="analytics-card mb-4">
        <div class="section-heading">Organization Engagement Cadence</div>
        <div class="page-subtitle mb-3">Repeat-visit analysis with average gap between engagements.</div>
        <div class="table-responsive">
            <table class="table table-hover">
                <thead><tr><th>Organization</th><th>Events</th><th>Incidents</th><th>First</th><th>Last</th><th>Span</th><th>Avg Gap</th></tr></thead>
                <tbody>
                <?php if ($engagementFrequency): ?>
                    <?php foreach ($engagementFrequency as $row): ?>
                        <tr>
                            <td class="fw-semibold"><?= ae($row['organization_name']) ?></td>
                            <td><?= analyticsNumber($row['event_count']) ?></td>
                            <td><span class="kpi-pill"><?= analyticsNumber($row['incident_count']) ?></span></td>
                            <td><?= analyticsDate($row['first_engagement']) ?></td>
                            <td><?= analyticsDate($row['last_engagement']) ?></td>
                            <td><?= analyticsNumber($row['span_days']) ?> days</td>
                            <td><?= $row['avg_gap_days'] !== null ? analyticsNumber($row['avg_gap_days']) . ' days' : '-' ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="7" class="empty-state">No engagement records.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ★ LAYER 2: NETWORK & CO-OCCURRENCE -->
    <div class="section-label"><i class="fa-solid fa-share-nodes"></i>Network & Co-occurrence</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-4">
            <div class="analytics-card">
                <div class="section-heading">District Co-Visits</div>
                <div class="page-subtitle mb-3">Districts visited together on the same event.</div>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead><tr><th>Pair</th><th>Times</th></tr></thead>
                        <tbody>
                        <?php if ($districtPairs): ?>
                            <?php foreach ($districtPairs as $p): ?>
                                <tr>
                                    <td><?= ae($p['d1']) ?> <i class="fa-solid fa-arrows-left-right text-muted mx-1"></i> <?= ae($p['d2']) ?></td>
                                    <td><span class="kpi-pill"><?= analyticsNumber($p['co_events']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="2" class="empty-state">No multi-district events.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-xl-4">
            <div class="analytics-card">
                <div class="section-heading">Organization Co-occurrence</div>
                <div class="page-subtitle mb-3">Organizations appearing on the same events.</div>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead><tr><th>Pair</th><th>Events</th></tr></thead>
                        <tbody>
                        <?php if ($orgPairs): ?>
                            <?php foreach ($orgPairs as $p): ?>
                                <tr>
                                    <td><?= ae($p['org1']) ?> <i class="fa-solid fa-arrows-left-right text-muted mx-1"></i> <?= ae($p['org2']) ?></td>
                                    <td><span class="kpi-pill"><?= analyticsNumber($p['co_events']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="2" class="empty-state">No co-organized events.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-xl-4">
            <div class="analytics-card">
                <div class="section-heading">Delegate Travel Companions</div>
                <div class="page-subtitle mb-3">Delegates who travel together most often.</div>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead><tr><th>Pair</th><th>Trips</th></tr></thead>
                        <tbody>
                        <?php if ($delegatePairs): ?>
                            <?php foreach ($delegatePairs as $p): ?>
                                <tr>
                                    <td><?= ae($p['person1']) ?> <i class="fa-solid fa-arrows-left-right text-muted mx-1"></i> <?= ae($p['person2']) ?></td>
                                    <td><span class="kpi-pill"><?= analyticsNumber($p['co_events']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="2" class="empty-state">Not enough data to form pairs.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- ★ LAYER 2: SCORING & REACH -->
    <div class="section-label"><i class="fa-solid fa-ranking-star"></i>Scoring & Reach Intensity</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Composite Engagement Score (Orgs)</div>
                <div class="page-subtitle mb-3">Score = Incidents + (Districts × 3) + (Events × 2)</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>Organization</th><th>Incidents</th><th>Districts</th><th>Events</th><th>Score</th></tr></thead>
                        <tbody>
                        <?php if ($organizationScoring): ?>
                            <?php foreach ($organizationScoring as $s): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($s['organization_name']) ?></td>
                                    <td><?= analyticsNumber($s['incidents']) ?></td>
                                    <td><?= analyticsNumber($s['districts']) ?></td>
                                    <td><?= analyticsNumber($s['events']) ?></td>
                                    <td><span class="kpi-pill"><?= analyticsNumber($s['score']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" class="empty-state">No scoring data.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">District Reach Intensity</div>
                <div class="page-subtitle mb-3">Orgs per district & incidents per event (intensity).</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>District</th><th>Orgs</th><th>Events</th><th>Incidents</th><th>Intensity</th></tr></thead>
                        <tbody>
                        <?php if ($districtScoring): ?>
                            <?php foreach ($districtScoring as $s): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($s['district']) ?></td>
                                    <td><span class="kpi-pill"><?= analyticsNumber($s['organizations']) ?></span></td>
                                    <td><?= analyticsNumber($s['events']) ?></td>
                                    <td><?= analyticsNumber($s['incidents']) ?></td>
                                    <td><?= ae($s['intensity']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" class="empty-state">No district data.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- ★ LAYER 1: CROSS-DIMENSIONAL -->
    <div class="section-label"><i class="fa-solid fa-table-cells-large"></i>Cross-Dimensional Analysis</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Country × Group Matrix</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>Country</th><th>Group</th><th>Incidents</th></tr></thead>
                        <tbody>
                        <?php if ($countryGroupMatrix): ?>
                            <?php foreach ($countryGroupMatrix as $row): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($row['country']) ?></td>
                                    <td><?= ae($row['group_name']) ?></td>
                                    <td><span class="kpi-pill"><?= analyticsNumber($row['total']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="3" class="empty-state">No data.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Country × Type Matrix</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>Country</th><th>Type</th><th>Incidents</th></tr></thead>
                        <tbody>
                        <?php if ($countryTypeMatrix): ?>
                            <?php foreach ($countryTypeMatrix as $row): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($row['country']) ?></td>
                                    <td><?= ae($row['type_name']) ?></td>
                                    <td><span class="kpi-pill"><?= analyticsNumber($row['total']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="3" class="empty-state">No data.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- ★ LAYER 1: DOCUMENTATION -->
    <div class="section-label"><i class="fa-solid fa-photo-film"></i>Documentation Coverage</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-4">
            <div class="analytics-card">
                <div class="section-heading">Attachment Overview</div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <tbody>
                        <tr><td>Incident images</td><td class="fw-bold text-primary"><?= analyticsNumber($totalImages) ?></td></tr>
                        <tr><td>Incidents with images</td><td class="fw-bold text-primary"><?= analyticsNumber($incidentsWithImages) ?></td></tr>
                        <tr><td>Image coverage</td><td class="fw-bold text-primary"><?= ae($imageCoverage) ?>%</td></tr>
                        <tr><td>Event attachments</td><td class="fw-bold text-primary"><?= analyticsNumber($eventAttachmentStats['total_attachments']) ?></td></tr>
                        <tr><td>Events with attachments</td><td class="fw-bold text-primary"><?= analyticsNumber($eventAttachmentStats['events_with_attachments']) ?></td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-xl-8">
            <div class="analytics-card">
                <div class="section-heading">Top Documented Incidents</div>
                <div class="page-subtitle mb-3">Incidents with highest image count.</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>Incident No</th><th>Title</th><th>Date</th><th>Images</th></tr></thead>
                        <tbody>
                        <?php if ($imagesPerIncident): ?>
                            <?php foreach ($imagesPerIncident as $row): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($row['incident_no']) ?></td>
                                    <td><?= ae($row['incident_title']) ?></td>
                                    <td><?= analyticsDate($row['incident_date']) ?></td>
                                    <td><span class="kpi-pill"><?= analyticsNumber($row['image_count']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="4" class="empty-state">No attachment records.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- ★ LAYER 2: APPOINTMENT LIFECYCLE -->
    <div class="section-label"><i class="fa-solid fa-hourglass-half"></i>Appointment Lifecycle</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-7">
            <div class="analytics-card">
                <div class="section-heading">Appointments Expiring in Next 90 Days</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>Person</th><th>Designation</th><th>Organization</th><th>End Date</th><th>Days Left</th></tr></thead>
                        <tbody>
                        <?php if ($expiringAppointments): ?>
                            <?php foreach ($expiringAppointments as $a): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($a['full_name']) ?></td>
                                    <td><?= ae($a['designation_name']) ?></td>
                                    <td><?= ae($a['organization_name']) ?></td>
                                    <td><?= analyticsDate($a['end_date']) ?></td>
                                    <td>
                                        <span class="kpi-pill" style="background:<?= $a['days_remaining'] <= 30 ? '#fdecec' : '#fff4e5' ?>;color:<?= $a['days_remaining'] <= 30 ? '#E31A1A' : '#FF8A00' ?>">
                                            <?= (int)$a['days_remaining'] ?> days
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" class="empty-state">No appointments expiring soon.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <div class="filter-note mt-2">
                    <i class="fa-solid fa-info-circle me-1"></i>
                    Open-ended appointments: <strong><?= analyticsNumber($openAppointments) ?></strong>
                </div>
            </div>
        </div>
        <div class="col-xl-5">
            <div class="analytics-card">
                <div class="section-heading">Tenure Distribution</div>
                <div class="chart-container"><canvas id="tenureChart"></canvas></div>
            </div>
        </div>
    </div>

    <!-- ★ LAYER 2: COHORT & PRODUCTIVITY -->
    <div class="section-label"><i class="fa-solid fa-seedling"></i>Cohort & Productivity</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-5">
            <div class="analytics-card">
                <div class="section-heading">New Organizations per Quarter (Cohort)</div>
                <div class="page-subtitle mb-3">First-time appearing organizations by quarter.</div>
                <div class="chart-container"><canvas id="cohortChart"></canvas></div>
            </div>
        </div>
        <div class="col-xl-7">
            <div class="analytics-card">
                <div class="section-heading">Event Productivity (Incidents per Day)</div>
                <div class="page-subtitle mb-3">Which delegations yield the most engagements per day?</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>Event No</th><th>Event</th><th>Duration</th><th>Incidents</th><th>Incidents / Day</th></tr></thead>
                        <tbody>
                        <?php if ($eventProductivity): ?>
                            <?php foreach ($eventProductivity as $p): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($p['event_no']) ?></td>
                                    <td><?= ae($p['event_title']) ?></td>
                                    <td><?= analyticsNumber($p['duration_days']) ?> d</td>
                                    <td><?= analyticsNumber($p['incidents']) ?></td>
                                    <td><span class="kpi-pill"><?= ae($p['incidents_per_day']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" class="empty-state">No productivity data.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- ORIGINAL: MONTHLY COMPARISON -->
    <div class="section-label"><i class="fa-solid fa-chart-column"></i>Time-Based Analysis</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Monthly Incident Comparison</div>
                <div class="page-subtitle mb-3">Monthly incident activity across selected years.</div>
                <div class="chart-container large"><canvas id="monthlyIncidentChart"></canvas></div>
            </div>
        </div>
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Monthly Event Comparison</div>
                <div class="page-subtitle mb-3">Event start dates compared by month and year.</div>
                <div class="chart-container large"><canvas id="monthlyEventChart"></canvas></div>
            </div>
        </div>
    </div>

    <!-- ORIGINAL: DISTRICT -->
    <div class="section-label"><i class="fa-solid fa-map-marked-alt"></i>Geographical Intelligence</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-5">
            <div class="analytics-card">
                <div class="section-heading">District-wise Incident Distribution</div>
                <div class="chart-container large"><canvas id="districtChart"></canvas></div>
            </div>
        </div>
        <div class="col-xl-7">
            <div class="analytics-card">
                <div class="section-heading">District Performance Summary</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>District</th><th>Events</th><th>Incidents</th><th>Groups</th><th>Types</th><th>Sub Types</th></tr></thead>
                        <tbody>
                        <?php if ($districtAnalysis): ?>
                            <?php foreach ($districtAnalysis as $row): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($row['district']) ?></td>
                                    <td><?= analyticsNumber($row['event_count']) ?></td>
                                    <td class="fw-bold text-primary"><?= analyticsNumber($row['incident_count']) ?></td>
                                    <td><?= analyticsNumber($row['group_count']) ?></td>
                                    <td><?= analyticsNumber($row['type_count']) ?></td>
                                    <td><?= analyticsNumber($row['subtype_count']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="6" class="empty-state">No district data found.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- ORIGINAL: DISTRICT CLASSIFICATION -->
    <div class="analytics-card mb-4">
        <div class="section-heading"><i class="fa-solid fa-diagram-project me-2"></i>District → Group → Type → Sub Type Analysis</div>
        <div class="page-subtitle mb-3">Shows which classifications were recorded in each district.</div>
        <div class="table-responsive">
            <table class="table table-hover matrix-table">
                <thead><tr><th>District</th><th>Group</th><th>Type</th><th>Sub Type</th><th>Events</th><th>Incidents</th></tr></thead>
                <tbody>
                <?php if ($districtClassification): ?>
                    <?php foreach ($districtClassification as $row): ?>
                        <tr>
                            <td class="fw-semibold"><?= ae($row['district']) ?></td>
                            <td><?= ae($row['group_name']) ?></td>
                            <td><?= ae($row['type_name']) ?></td>
                            <td><?= ae($row['subtype_name']) ?></td>
                            <td><?= analyticsNumber($row['event_count']) ?></td>
                            <td class="fw-bold text-primary"><?= analyticsNumber($row['incident_count']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="empty-state">No classification data found.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ORIGINAL: ORGANIZATION -->
    <div class="section-label"><i class="fa-solid fa-building-circle-check"></i>Organization Engagement Intelligence</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-5">
            <div class="analytics-card">
                <div class="section-heading">Top 10 Organizations by Incidents</div>
                <div class="page-subtitle mb-3">Based on incidents associated with each organization.</div>
                <div class="chart-container large"><canvas id="organizationChart"></canvas></div>
            </div>
        </div>
        <div class="col-xl-7">
            <div class="analytics-card">
                <div class="section-heading">Organization Visit Summary</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>Organization</th><th>Events</th><th>Incidents</th><th>Districts</th></tr></thead>
                        <tbody>
                        <?php if ($organizationAnalysis): ?>
                            <?php foreach ($organizationAnalysis as $row): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($row['organization_name']) ?></td>
                                    <td><?= analyticsNumber($row['event_count']) ?></td>
                                    <td class="fw-bold text-primary"><?= analyticsNumber($row['incident_count']) ?></td>
                                    <td><?= analyticsNumber($row['district_count']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="4" class="empty-state">No organization-linked incidents found.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- ORIGINAL: ORGANIZATION DISTRICT MATRIX -->
    <div class="analytics-card mb-4">
        <div class="section-heading"><i class="fa-solid fa-route me-2"></i>Which Organization Visited Which District?</div>
        <div class="page-subtitle mb-3">Organization, district, classification and incident-date analysis.</div>
        <div class="table-responsive">
            <table class="table table-hover matrix-table">
                <thead><tr>
                    <th>Organization</th><th>District</th><th>Group</th><th>Type</th><th>Sub Type</th>
                    <th>Events</th><th>Incidents</th><th>First</th><th>Last</th>
                </tr></thead>
                <tbody>
                <?php if ($organizationDistrictAnalysis): ?>
                    <?php foreach ($organizationDistrictAnalysis as $row): ?>
                        <tr>
                            <td class="fw-semibold"><?= ae($row['organization_name']) ?></td>
                            <td><?= ae($row['district']) ?></td>
                            <td><?= ae($row['group_name']) ?></td>
                            <td><?= ae($row['type_name']) ?></td>
                            <td><?= ae($row['subtype_name']) ?></td>
                            <td><?= analyticsNumber($row['event_count']) ?></td>
                            <td class="fw-bold text-primary"><?= analyticsNumber($row['incident_count']) ?></td>
                            <td><?= analyticsDate($row['first_incident']) ?></td>
                            <td><?= analyticsDate($row['last_incident']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="9" class="empty-state">No organization and district records found.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ORIGINAL: CLASSIFICATION -->
    <div class="section-label"><i class="fa-solid fa-layer-group"></i>Classification Intelligence</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-4 col-md-6">
            <div class="analytics-card">
                <div class="section-heading">Group Analysis</div>
                <div class="chart-container"><canvas id="groupChart"></canvas></div>
            </div>
        </div>
        <div class="col-xl-4 col-md-6">
            <div class="analytics-card">
                <div class="section-heading">Type Analysis</div>
                <div class="chart-container"><canvas id="typeChart"></canvas></div>
            </div>
        </div>
        <div class="col-xl-4 col-md-6">
            <div class="analytics-card">
                <div class="section-heading">Sub Type Analysis</div>
                <div class="chart-container"><canvas id="subtypeChart"></canvas></div>
            </div>
        </div>
    </div>

    <!-- ORIGINAL: GROUP MONTHLY -->
    <div class="analytics-card mb-4">
        <div class="section-heading">Monthly Group Activity</div>
        <div class="page-subtitle mb-3">Monthly incident distribution by group for the selected years.</div>
        <div class="chart-container large"><canvas id="groupMonthlyChart"></canvas></div>
    </div>

    <!-- ORIGINAL: COUNTRY & STATUS -->
    <div class="section-label"><i class="fa-solid fa-globe"></i>Event Performance and Status</div>
    <div class="row g-3 mb-4">
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Country Analysis</div>
                <div class="chart-container"><canvas id="countryChart"></canvas></div>
                <div class="table-responsive mt-3">
                    <table class="table table-sm">
                        <thead><tr><th>Country</th><th>Events</th><th>Incidents</th></tr></thead>
                        <tbody>
                        <?php foreach ($countryAnalysis as $row): ?>
                            <tr>
                                <td><?= ae($row['country']) ?></td>
                                <td><?= analyticsNumber($row['event_count']) ?></td>
                                <td><?= analyticsNumber($row['incident_count']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$countryAnalysis): ?>
                            <tr><td colspan="3" class="empty-state">No country data found.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-xl-6">
            <div class="analytics-card">
                <div class="section-heading">Incident Status Distribution</div>
                <div class="chart-container"><canvas id="incidentStatusChart"></canvas></div>
                <hr>
                <div class="section-heading mt-3">Event Status Distribution</div>
                <div class="chart-container"><canvas id="eventStatusChart"></canvas></div>
            </div>
        </div>
    </div>

    <!-- ORIGINAL: DURATION & TOP EVENTS -->
    <div class="row g-3 mb-4">
        <div class="col-xl-5">
            <div class="analytics-card">
                <div class="section-heading">Event Duration Analysis</div>
                <div class="chart-container"><canvas id="durationChart"></canvas></div>
                <div class="text-center mt-3">
                    <div class="page-subtitle">Average event duration</div>
                    <div class="stat-value"><?= ae($averageDuration) ?> <small class="fs-6">Days</small></div>
                </div>
            </div>
        </div>
        <div class="col-xl-7">
            <div class="analytics-card">
                <div class="section-heading">Top 10 Events by Incident Count</div>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>Event No</th><th>Event</th><th>Country</th><th>Start Date</th><th>Incidents</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php if ($topEvents): ?>
                            <?php foreach ($topEvents as $row): ?>
                                <tr>
                                    <td class="fw-semibold"><?= ae($row['event_no']) ?></td>
                                    <td><?= ae($row['event_title']) ?></td>
                                    <td><?= ae($row['country']) ?></td>
                                    <td><?= analyticsDate($row['start_date']) ?></td>
                                    <td class="fw-bold text-primary"><?= analyticsNumber($row['incident_count']) ?></td>
                                    <td><span class="badge bg-light text-dark badge-status"><?= ae($row['status']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="6" class="empty-state">No event data found.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- ORIGINAL: INCIDENT TABLE -->
    <div class="analytics-card mb-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div>
                <div class="section-heading mb-0">Incident Records</div>
                <div class="table-subtitle">Filtered incident details (maximum 100 records).</div>
            </div>
            <span class="badge text-bg-light"><?= analyticsNumber(count($recentIncidents)) ?> Records</span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover">
                <thead><tr>
                    <th>Incident No</th><th>Date</th><th>Title</th><th>Event</th>
                    <th>District</th><th>Group</th><th>Type</th><th>Sub Type</th><th>Status</th>
                </tr></thead>
                <tbody>
                <?php if ($recentIncidents): ?>
                    <?php foreach ($recentIncidents as $row): ?>
                        <tr>
                            <td class="fw-semibold"><?= ae($row['incident_no']) ?></td>
                            <td><?= analyticsDate($row['incident_date']) ?></td>
                            <td><?= ae($row['incident_title']) ?></td>
                            <td>
                                <div class="fw-semibold"><?= ae($row['event_no']) ?></div>
                                <div class="table-subtitle"><?= ae($row['event_title']) ?></div>
                            </td>
                            <td><?= ae($row['location_district']) ?></td>
                            <td><?= ae($row['group_name']) ?></td>
                            <td><?= ae($row['type_name']) ?></td>
                            <td><?= ae($row['subtype_name']) ?></td>
                            <td><span class="badge bg-light text-dark badge-status"><?= ae($row['status']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="9" class="empty-state">No incidents found for the selected filters.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<script>
Chart.defaults.font.family = 'Arial';
Chart.defaults.font.size = 11;
Chart.defaults.color = '#718096';

const monthLabels = <?= analyticsJson($monthNames) ?>;
const monthlyIncidentDatasets = <?= analyticsJson($monthlyIncidentDatasets) ?>;
const monthlyEventDatasets = <?= analyticsJson($monthlyEventDatasets) ?>;
const groupMonthlyDatasets = <?= analyticsJson($groupMonthlyDatasets) ?>;
const quarterlyDatasets = <?= analyticsJson($quarterlyDatasets) ?>;
const quarterLabels = <?= analyticsJson($quarterLabels) ?>;

const palette = ['#4318FF','#FF8A00','#05CD99','#E31A1A','#2196F3','#A020F0','#FFC107','#00BCD4'];
const color = i => palette[i % palette.length];

function createBarChart(id, labels, values, horizontal = false) {
    const canvas = document.getElementById(id);
    if (!canvas) return;
    new Chart(canvas, {
        type: 'bar',
        data: { labels, datasets: [{ label: 'Total', data: values,
            backgroundColor: '#7551FF', borderRadius: 5, maxBarThickness: 35 }] },
        options: { responsive: true, maintainAspectRatio: false,
            indexAxis: horizontal ? 'y' : 'x',
            plugins: { legend: { display: false } },
            scales: { x: { beginAtZero: true, grid: { display: false } }, y: { beginAtZero: true } } }
    });
}

function createLineChart(id, labels, datasets) {
    const canvas = document.getElementById(id);
    if (!canvas) return;
    new Chart(canvas, {
        type: 'line',
        data: { labels, datasets: datasets.map((d, i) => ({
            label: d.label, data: d.data, borderWidth: 2, tension: 0.35, fill: false,
            pointRadius: 3, borderColor: color(i), backgroundColor: color(i) })) },
        options: { responsive: true, maintainAspectRatio: false,
            interaction: { intersect: false, mode: 'index' },
            plugins: { legend: { position: 'bottom' } },
            scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
    });
}

function createDoughnutChart(id, labels, values) {
    const canvas = document.getElementById(id);
    if (!canvas) return;
    new Chart(canvas, {
        type: 'doughnut',
        data: { labels, datasets: [{ data: values,
            backgroundColor: labels.map((_, i) => color(i)),
            borderWidth: 2, borderColor: '#ffffff' }] },
        options: { responsive: true, maintainAspectRatio: false,
            plugins: { legend: { position: 'bottom' } } }
    });
}

function createGrowthBarChart(id, labels, values) {
    const canvas = document.getElementById(id);
    if (!canvas) return;
    new Chart(canvas, {
        type: 'bar',
        data: { labels, datasets: [{
            label: 'Growth %', data: values,
            backgroundColor: values.map(v => v === null ? '#cbd5e1' : v >= 0 ? '#05CD99' : '#E31A1A'),
            borderRadius: 5, maxBarThickness: 45
        }]},
        options: { responsive: true, maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: { y: { beginAtZero: true } } }
    });
}

function createPercentBarChart(id, labels, values) {
    const canvas = document.getElementById(id);
    if (!canvas) return;
    new Chart(canvas, {
        type: 'bar',
        data: { labels, datasets: [{
            label: '% Filled', data: values,
            backgroundColor: values.map(v => v >= 80 ? '#05CD99' : v >= 50 ? '#FF8A00' : '#E31A1A'),
            borderRadius: 5
        }]},
        options: { responsive: true, maintainAspectRatio: false, indexAxis: 'y',
            plugins: { legend: { display: false },
                tooltip: { callbacks: { label: ctx => ctx.parsed.x + '%' } } },
            scales: { x: { beginAtZero: true, max: 100, ticks: { callback: v => v + '%' } },
                y: { grid: { display: false } } } }
    });
}

/* ---- LAYER 2 charts ---- */
createGrowthBarChart('yoyChart', <?= analyticsJson($yoyLabels) ?>, <?= analyticsJson($yoyGrowth) ?>);
createLineChart('cumulativeChart', monthLabels, <?= analyticsJson($cumulativeDatasets) ?>);
createLineChart('momChart', monthLabels, <?= analyticsJson($momDatasets) ?>);
createLineChart('rollingChart', monthLabels, <?= analyticsJson($rollingDatasets) ?>);
createPercentBarChart('completenessChart', <?= analyticsJson($completenessLabels) ?>, <?= analyticsJson($completenessValues) ?>);
createDoughnutChart('tenureChart', <?= analyticsJson($tenureLabels) ?>, <?= analyticsJson($tenureValues) ?>);
createBarChart('cohortChart', <?= analyticsJson($cohortLabels) ?>, <?= analyticsJson($cohortValues) ?>);

/* ---- LAYER 1 charts ---- */
createBarChart('topDelegatesChart', <?= analyticsJson($topDelegateLabels) ?>, <?= analyticsJson($topDelegateValues) ?>, true);
createDoughnutChart('designationChart', <?= analyticsJson($designationLabels) ?>, <?= analyticsJson($designationValues) ?>);
createBarChart('personsOrgChart', <?= analyticsJson($personsOrgLabels) ?>, <?= analyticsJson($personsOrgValues) ?>, true);
createBarChart('dayOfWeekChart', <?= analyticsJson($dayLabels) ?>, <?= analyticsJson($dayValues) ?>);
createBarChart('hourChart', <?= analyticsJson($hourLabels) ?>, <?= analyticsJson($hourValues) ?>);
createLineChart('quarterlyChart', quarterLabels, quarterlyDatasets);

/* ---- ORIGINAL charts ---- */
createLineChart('monthlyIncidentChart', monthLabels, monthlyIncidentDatasets);
createLineChart('monthlyEventChart', monthLabels, monthlyEventDatasets);
createBarChart('districtChart', <?= analyticsJson($districtLabels) ?>, <?= analyticsJson($districtValues) ?>, true);
createBarChart('organizationChart', <?= analyticsJson($organizationLabels) ?>, <?= analyticsJson($organizationValues) ?>, true);
createDoughnutChart('groupChart', <?= analyticsJson($groupLabels) ?>, <?= analyticsJson($groupValues) ?>);
createBarChart('typeChart', <?= analyticsJson($typeLabels) ?>, <?= analyticsJson($typeValues) ?>, true);
createBarChart('subtypeChart', <?= analyticsJson($subtypeLabels) ?>, <?= analyticsJson($subtypeValues) ?>, true);
createLineChart('groupMonthlyChart', monthLabels, groupMonthlyDatasets);
createBarChart('countryChart', <?= analyticsJson($countryLabels) ?>, <?= analyticsJson($countryIncidentValues) ?>, true);
createDoughnutChart('incidentStatusChart', <?= analyticsJson($incidentStatusLabels) ?>, <?= analyticsJson($incidentStatusValues) ?>);
createDoughnutChart('eventStatusChart', <?= analyticsJson($eventStatusLabels) ?>, <?= analyticsJson($eventStatusValues) ?>);
createDoughnutChart('durationChart', <?= analyticsJson($durationLabels) ?>, <?= analyticsJson($durationValues) ?>);

/* ---- Filter dependencies ---- */
const groupFilter = document.getElementById('groupFilter');
const typeFilter = document.getElementById('typeFilter');
const subtypeFilter = document.getElementById('subtypeFilter');

function updateTypeOptions() {
    const groupId = groupFilter.value;
    Array.from(typeFilter.options).forEach(option => {
        if (option.value === '0') { option.hidden = false; return; }
        const matches = groupId === '0' || option.dataset.group === groupId;
        option.hidden = !matches;
        if (!matches && option.selected) option.selected = false;
    });
    updateSubtypeOptions();
}
function updateSubtypeOptions() {
    const typeId = typeFilter.value;
    Array.from(subtypeFilter.options).forEach(option => {
        if (option.value === '0') { option.hidden = false; return; }
        const matches = typeId === '0' || option.dataset.type === typeId;
        option.hidden = !matches;
        if (!matches && option.selected) option.selected = false;
    });
}
groupFilter.addEventListener('change', updateTypeOptions);
typeFilter.addEventListener('change', updateSubtypeOptions);
updateTypeOptions();

/* ---- Executive summary copy-to-clipboard (offline) ---- */
function copySummary(btn) {
    const lines = [];
    document.querySelectorAll('.summary