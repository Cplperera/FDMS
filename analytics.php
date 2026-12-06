
<?php
require_once "includes/auth.php";
require_once "config/database.php";

/* =========================================================
   FDMS ADVANCED ANALYTICS DASHBOARD
   PHP 8.0 / MariaDB 10.4 / MySQLi

   Organization analysis: Incident-based
   Year comparison: Multiple years, January - December
========================================================= */

mysqli_report(MYSQLI_REPORT_OFF);

/* =========================================================
   HELPERS
========================================================= */

function ae($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function analyticsRows($conn, $sql)
{
    $result = $conn->query($sql);

    if (!$result) {
        error_log("FDMS Analytics SQL Error: " . $conn->error);
        return [];
    }

    return $result->fetch_all(MYSQLI_ASSOC);
}

function analyticsScalar($conn, $sql, $default = 0)
{
    $result = $conn->query($sql);

    if (!$result) {
        error_log("FDMS Analytics SQL Error: " . $conn->error);
        return $default;
    }

    $row = $result->fetch_row();

    return $row[0] ?? $default;
}

function analyticsJson($data)
{
    return json_encode(
        $data,
        JSON_HEX_TAG |
        JSON_HEX_APOS |
        JSON_HEX_QUOT |
        JSON_HEX_AMP
    );
}

function analyticsNumber($value)
{
    return number_format((float)$value);
}

function analyticsDate($value)
{
    if (empty($value)) {
        return '-';
    }

    $time = strtotime($value);

    return $time ? date('d M Y', $time) : $value;
}

function analyticsWhere($conditions)
{
    return count($conditions)
        ? " WHERE " . implode(" AND ", $conditions)
        : "";
}

/* =========================================================
   LOAD FILTER DATA
========================================================= */

$countries = analyticsRows(
    $conn,
    "SELECT DISTINCT country
     FROM events
     WHERE is_deleted = 0
       AND country IS NOT NULL
       AND country <> ''
     ORDER BY country"
);

$districts = analyticsRows(
    $conn,
    "SELECT DISTINCT location_district
     FROM event_incidents
     WHERE is_deleted = 0
       AND location_district IS NOT NULL
       AND location_district <> ''
     ORDER BY location_district"
);

$organizations = analyticsRows(
    $conn,
    "SELECT id, organization_name
     FROM organizations
     WHERE status = 'Active'
     ORDER BY organization_name"
);

$groups = analyticsRows(
    $conn,
    "SELECT id, group_name
     FROM incident_groups
     WHERE status = 'Active'
     ORDER BY group_name"
);

$types = analyticsRows(
    $conn,
    "SELECT id, type_name, group_id
     FROM incident_types
     WHERE status = 'Active'
     ORDER BY type_name"
);

$subtypes = analyticsRows(
    $conn,
    "SELECT id, subtype_name, type_id
     FROM incident_subtypes
     WHERE status = 'Active'
     ORDER BY subtype_name"
);

$availableYears = analyticsRows(
    $conn,
    "SELECT DISTINCT YEAR(incident_date) AS report_year
     FROM event_incidents
     WHERE is_deleted = 0
       AND incident_date IS NOT NULL
       AND incident_date <> '0000-00-00'
     ORDER BY report_year DESC"
);

$yearOptions = [];

foreach ($availableYears as $row) {
    $year = (int)$row['report_year'];

    if ($year > 0) {
        $yearOptions[] = $year;
    }
}

$currentYear = (int)date('Y');

if (!$yearOptions) {
    $yearOptions = [$currentYear];
}

/* =========================================================
   FILTER INPUTS
========================================================= */

$selectedYears = $_GET['years'] ?? [];

if (!is_array($selectedYears)) {
    $selectedYears = [];
}

$selectedYears = array_values(array_unique(array_filter(
    array_map('intval', $selectedYears),
    function ($year) use ($yearOptions) {
        return $year > 1900 && in_array($year, $yearOptions, true);
    }
)));

if (!$selectedYears) {
    $selectedYears = array_slice($yearOptions, 0, 3);
}

sort($selectedYears);

$selectedMonth = isset($_GET['month'])
    ? (int)$_GET['month']
    : 0;

if ($selectedMonth < 0 || $selectedMonth > 12) {
    $selectedMonth = 0;
}

$fromDate = trim($_GET['from_date'] ?? '');
$toDate = trim($_GET['to_date'] ?? '');

if ($fromDate && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
    $fromDate = '';
}

if ($toDate && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
    $toDate = '';
}

if ($fromDate && $toDate && $fromDate > $toDate) {
    $temporary = $fromDate;
    $fromDate = $toDate;
    $toDate = $temporary;
}

$selectedCountry = trim($_GET['country'] ?? '');
$selectedDistrict = trim($_GET['district'] ?? '');

$selectedOrganization = (int)($_GET['organization'] ?? 0);
$selectedEventStatus = trim($_GET['event_status'] ?? '');
$selectedIncidentStatus = trim($_GET['incident_status'] ?? '');

$selectedGroup = (int)($_GET['group_id'] ?? 0);
$selectedType = (int)($_GET['type_id'] ?? 0);
$selectedSubtype = (int)($_GET['subtype_id'] ?? 0);

/* Validate dropdown values */

$validCountries = array_column($countries, 'country');
$validDistricts = array_column($districts, 'location_district');

if (!in_array($selectedCountry, $validCountries, true)) {
    $selectedCountry = '';
}

if (!in_array($selectedDistrict, $validDistricts, true)) {
    $selectedDistrict = '';
}

$validEventStatuses = [
    'Planned',
    'Ongoing',
    'Completed',
    'Cancelled'
];

$validIncidentStatuses = [
    'Draft',
    'Recorded',
    'Verified',
    'Archived'
];

if (!in_array($selectedEventStatus, $validEventStatuses, true)) {
    $selectedEventStatus = '';
}

if (!in_array($selectedIncidentStatus, $validIncidentStatuses, true)) {
    $selectedIncidentStatus = '';
}

/* Validate organization */

$validOrganizationIds = array_map(
    'intval',
    array_column($organizations, 'id')
);

if (!in_array($selectedOrganization, $validOrganizationIds, true)) {
    $selectedOrganization = 0;
}

/* Validate classification hierarchy */

$validGroupIds = array_map(
    'intval',
    array_column($groups, 'id')
);

if (!in_array($selectedGroup, $validGroupIds, true)) {
    $selectedGroup = 0;
}

$validTypeIds = [];

foreach ($types as $type) {
    $validTypeIds[] = (int)$type['id'];
}

if (!in_array($selectedType, $validTypeIds, true)) {
    $selectedType = 0;
}

if ($selectedType && $selectedGroup) {
    $typeGroup = 0;

    foreach ($types as $type) {
        if ((int)$type['id'] === $selectedType) {
            $typeGroup = (int)$type['group_id'];
            break;
        }
    }

    if ($typeGroup !== $selectedGroup) {
        $selectedType = 0;
    }
}

$validSubtypeIds = [];

foreach ($subtypes as $subtype) {
    $validSubtypeIds[] = (int)$subtype['id'];
}

if (!in_array($selectedSubtype, $validSubtypeIds, true)) {
    $selectedSubtype = 0;
}

if ($selectedSubtype && $selectedType) {
    $subtypeType = 0;

    foreach ($subtypes as $subtype) {
        if ((int)$subtype['id'] === $selectedSubtype) {
            $subtypeType = (int)$subtype['type_id'];
            break;
        }
    }

    if ($subtypeType !== $selectedType) {
        $selectedSubtype = 0;
    }
}

/* =========================================================
   BUILD INCIDENT FILTERS
========================================================= */

$incidentConditions = [
    "i.is_deleted = 0",
    "e.is_deleted = 0"
];

if ($selectedYears) {
    $incidentConditions[] =
        "YEAR(i.incident_date) IN (" .
        implode(',', array_map('intval', $selectedYears)) .
        ")";
}

if ($selectedMonth > 0) {
    $incidentConditions[] = "MONTH(i.incident_date) = {$selectedMonth}";
}

if ($fromDate !== '') {
    $incidentConditions[] =
        "i.incident_date >= '" .
        $conn->real_escape_string($fromDate) . "'";
}

if ($toDate !== '') {
    $incidentConditions[] =
        "i.incident_date <= '" .
        $conn->real_escape_string($toDate) . "'";
}

if ($selectedCountry !== '') {
    $incidentConditions[] =
        "e.country = '" .
        $conn->real_escape_string($selectedCountry) . "'";
}

if ($selectedDistrict !== '') {
    $incidentConditions[] =
        "i.location_district = '" .
        $conn->real_escape_string($selectedDistrict) . "'";
}

if ($selectedEventStatus !== '') {
    $incidentConditions[] =
        "e.status = '" .
        $conn->real_escape_string($selectedEventStatus) . "'";
}

if ($selectedIncidentStatus !== '') {
    $incidentConditions[] =
        "i.status = '" .
        $conn->real_escape_string($selectedIncidentStatus) . "'";
}

if ($selectedGroup > 0) {
    $incidentConditions[] = "i.group_id = {$selectedGroup}";
}

if ($selectedType > 0) {
    $incidentConditions[] = "i.type_id = {$selectedType}";
}

if ($selectedSubtype > 0) {
    $incidentConditions[] = "i.subtype_id = {$selectedSubtype}";
}

if ($selectedOrganization > 0) {
    $incidentConditions[] = "
        EXISTS (
            SELECT 1
            FROM event_organizations eo_filter
            WHERE eo_filter.event_id = e.id
              AND eo_filter.organization_id = {$selectedOrganization}
        )
    ";
}

$incidentWhere = analyticsWhere($incidentConditions);

/* =========================================================
   BUILD EVENT FILTERS
========================================================= */

$eventConditions = [
    "e.is_deleted = 0"
];

if ($selectedYears) {
    $eventConditions[] =
        "YEAR(e.start_date) IN (" .
        implode(',', array_map('intval', $selectedYears)) .
        ")";
}

if ($selectedMonth > 0) {
    $eventConditions[] = "MONTH(e.start_date) = {$selectedMonth}";
}

if ($fromDate !== '') {
    $eventConditions[] =
        "e.start_date >= '" .
        $conn->real_escape_string($fromDate) . "'";
}

if ($toDate !== '') {
    $eventConditions[] =
        "e.start_date <= '" .
        $conn->real_escape_string($toDate) . "'";
}

if ($selectedCountry !== '') {
    $eventConditions[] =
        "e.country = '" .
        $conn->real_escape_string($selectedCountry) . "'";
}

if ($selectedEventStatus !== '') {
    $eventConditions[] =
        "e.status = '" .
        $conn->real_escape_string($selectedEventStatus) . "'";
}

if ($selectedOrganization > 0) {
    $eventConditions[] = "
        EXISTS (
            SELECT 1
            FROM event_organizations eo_filter
            WHERE eo_filter.event_id = e.id
              AND eo_filter.organization_id = {$selectedOrganization}
        )
    ";
}

if ($selectedDistrict !== '' ||
    $selectedIncidentStatus !== '' ||
    $selectedGroup > 0 ||
    $selectedType > 0 ||
    $selectedSubtype > 0) {

    $incidentSubConditions = [
        "ix.event_id = e.id",
        "ix.is_deleted = 0"
    ];

    if ($selectedDistrict !== '') {
        $incidentSubConditions[] =
            "ix.location_district = '" .
            $conn->real_escape_string($selectedDistrict) . "'";
    }

    if ($selectedIncidentStatus !== '') {
        $incidentSubConditions[] =
            "ix.status = '" .
            $conn->real_escape_string($selectedIncidentStatus) . "'";
    }

    if ($selectedGroup > 0) {
        $incidentSubConditions[] = "ix.group_id = {$selectedGroup}";
    }

    if ($selectedType > 0) {
        $incidentSubConditions[] = "ix.type_id = {$selectedType}";
    }

    if ($selectedSubtype > 0) {
        $incidentSubConditions[] = "ix.subtype_id = {$selectedSubtype}";
    }

    $eventConditions[] = "
        EXISTS (
            SELECT 1
            FROM event_incidents ix
            WHERE " . implode(' AND ', $incidentSubConditions) . "
        )
    ";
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

$totalIncidents = (int)analyticsScalar(
    $conn,
    "SELECT COUNT(*)
     {$incidentFrom}
     {$incidentWhere}"
);

$totalEvents = (int)analyticsScalar(
    $conn,
    "SELECT COUNT(*)
     FROM events e
     {$eventWhere}"
);

$totalDistricts = (int)analyticsScalar(
    $conn,
    "SELECT COUNT(DISTINCT i.location_district)
     {$incidentFrom}
     {$incidentWhere}
       AND i.location_district IS NOT NULL
       AND i.location_district <> ''"
);

$totalOrganizations = (int)analyticsScalar(
    $conn,
    "SELECT COUNT(DISTINCT eo.organization_id)
     FROM event_organizations eo
     INNER JOIN events e ON e.id = eo.event_id
     INNER JOIN event_incidents i ON i.event_id = e.id
     {$incidentWhere}"
);

$averageIncidents = $totalEvents > 0
    ? round($totalIncidents / $totalEvents, 1)
    : 0;

/* =========================================================
   MONTHLY INCIDENT COMPARISON
   Multiple selected years - January to December
========================================================= */

$monthlyIncidentRows = analyticsRows(
    $conn,
    "SELECT
        YEAR(i.incident_date) AS report_year,
        MONTH(i.incident_date) AS report_month,
        COUNT(*) AS total
     {$incidentFrom}
     {$incidentWhere}
     GROUP BY YEAR(i.incident_date), MONTH(i.incident_date)
     ORDER BY report_year, report_month"
);

$monthNames = [
    'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
    'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'
];

$monthlyIncidentData = [];

foreach ($selectedYears as $year) {
    $monthlyIncidentData[$year] = array_fill(1, 12, 0);
}

foreach ($monthlyIncidentRows as $row) {
    $year = (int)$row['report_year'];
    $month = (int)$row['report_month'];

    if (isset($monthlyIncidentData[$year]) &&
        $month >= 1 && $month <= 12) {
        $monthlyIncidentData[$year][$month] = (int)$row['total'];
    }
}

$monthlyIncidentDatasets = [];

foreach ($monthlyIncidentData as $year => $months) {
    $monthlyIncidentDatasets[] = [
        'label' => (string)$year,
        'data' => array_values($months)
    ];
}

/* =========================================================
   MONTHLY EVENT COMPARISON
========================================================= */

$monthlyEventRows = analyticsRows(
    $conn,
    "SELECT
        YEAR(e.start_date) AS report_year,
        MONTH(e.start_date) AS report_month,
        COUNT(*) AS total
     FROM events e
     {$eventWhere}
     GROUP BY YEAR(e.start_date), MONTH(e.start_date)
     ORDER BY report_year, report_month"
);

$monthlyEventData = [];

foreach ($selectedYears as $year) {
    $monthlyEventData[$year] = array_fill(1, 12, 0);
}

foreach ($monthlyEventRows as $row) {
    $year = (int)$row['report_year'];
    $month = (int)$row['report_month'];

    if (isset($monthlyEventData[$year]) &&
        $month >= 1 && $month <= 12) {
        $monthlyEventData[$year][$month] = (int)$row['total'];
    }
}

$monthlyEventDatasets = [];

foreach ($monthlyEventData as $year => $months) {
    $monthlyEventDatasets[] = [
        'label' => (string)$year,
        'data' => array_values($months)
    ];
}

/* =========================================================
   DISTRICT ANALYSIS
========================================================= */

$districtAnalysis = analyticsRows(
    $conn,
    "SELECT
        COALESCE(NULLIF(i.location_district, ''), 'Not specified')
            AS district,
        COUNT(*) AS incident_count,
        COUNT(DISTINCT e.id) AS event_count,
        COUNT(DISTINCT i.group_id) AS group_count,
        COUNT(DISTINCT i.type_id) AS type_count,
        COUNT(DISTINCT i.subtype_id) AS subtype_count
     {$incidentFrom}
     {$incidentWhere}
     GROUP BY district
     ORDER BY incident_count DESC
     LIMIT 20"
);

/* =========================================================
   DISTRICT + GROUP + TYPE + SUBTYPE MATRIX
========================================================= */

$districtClassification = analyticsRows(
    $conn,
    "SELECT
        COALESCE(NULLIF(i.location_district, ''), 'Not specified')
            AS district,
        COALESCE(g.group_name, 'Unclassified') AS group_name,
        COALESCE(t.type_name, 'Unclassified') AS type_name,
        COALESCE(st.subtype_name, 'Unclassified') AS subtype_name,
        COUNT(*) AS incident_count,
        COUNT(DISTINCT e.id) AS event_count
     {$incidentFrom}
     {$incidentWhere}
     GROUP BY
        district,
        g.id,
        t.id,
        st.id
     ORDER BY
        district,
        incident_count DESC
     LIMIT 200"
);

/* =========================================================
   ORGANIZATION INCIDENT ANALYSIS
   Each linked organization receives all incidents
   belonging to its linked event.
========================================================= */

$organizationAnalysis = analyticsRows(
    $conn,
    "SELECT
        o.id AS organization_id,
        o.organization_name,
        COUNT(i.id) AS incident_count,
        COUNT(DISTINCT e.id) AS event_count,
        COUNT(DISTINCT i.location_district) AS district_count
     FROM event_organizations eo
     INNER JOIN organizations o ON o.id = eo.organization_id
     INNER JOIN events e ON e.id = eo.event_id
     INNER JOIN event_incidents i ON i.event_id = e.id
     {$incidentWhere}
     GROUP BY o.id, o.organization_name
     ORDER BY incident_count DESC
     LIMIT 10"
);

/* =========================================================
   ORGANIZATION - DISTRICT - CLASSIFICATION ANALYSIS
========================================================= */

$organizationDistrictAnalysis = analyticsRows(
    $conn,
    "SELECT
        o.organization_name,
        COALESCE(NULLIF(i.location_district, ''), 'Not specified')
            AS district,
        COALESCE(g.group_name, 'Unclassified') AS group_name,
        COALESCE(t.type_name, 'Unclassified') AS type_name,
        COALESCE(st.subtype_name, 'Unclassified') AS subtype_name,
        COUNT(i.id) AS incident_count,
        COUNT(DISTINCT e.id) AS event_count,
        MIN(i.incident_date) AS first_incident,
        MAX(i.incident_date) AS last_incident
     FROM event_organizations eo
     INNER JOIN organizations o ON o.id = eo.organization_id
     INNER JOIN events e ON e.id = eo.event_id
     INNER JOIN event_incidents i ON i.event_id = e.id
     LEFT JOIN incident_groups g ON g.id = i.group_id
     LEFT JOIN incident_types t ON t.id = i.type_id
     LEFT JOIN incident_subtypes st ON st.id = i.subtype_id
     {$incidentWhere}
     GROUP BY
        o.id,
        o.organization_name,
        district,
        g.id,
        t.id,
        st.id
     ORDER BY
        o.organization_name,
        incident_count DESC
     LIMIT 200"
);

/* =========================================================
   GROUP / TYPE / SUBTYPE ANALYSIS
========================================================= */

$groupAnalysis = analyticsRows(
    $conn,
    "SELECT
        COALESCE(g.group_name, 'Unclassified') AS label,
        COUNT(*) AS total
     {$incidentFrom}
     {$incidentWhere}
     GROUP BY g.id, g.group_name
     ORDER BY total DESC"
);

$typeAnalysis = analyticsRows(
    $conn,
    "SELECT
        COALESCE(t.type_name, 'Unclassified') AS label,
        COUNT(*) AS total
     {$incidentFrom}
     {$incidentWhere}
     GROUP BY t.id, t.type_name
     ORDER BY total DESC
     LIMIT 15"
);

$subtypeAnalysis = analyticsRows(
    $conn,
    "SELECT
        COALESCE(st.subtype_name, 'Unclassified') AS label,
        COUNT(*) AS total
     {$incidentFrom}
     {$incidentWhere}
     GROUP BY st.id, st.subtype_name
     ORDER BY total DESC
     LIMIT 15"
);

/* =========================================================
   INCIDENT STATUS
========================================================= */

$incidentStatusAnalysis = analyticsRows(
    $conn,
    "SELECT
        i.status,
        COUNT(*) AS total
     {$incidentFrom}
     {$incidentWhere}
     GROUP BY i.status
     ORDER BY total DESC"
);

/* =========================================================
   EVENT STATUS
========================================================= */

$eventStatusAnalysis = analyticsRows(
    $conn,
    "SELECT
        e.status,
        COUNT(*) AS total
     FROM events e
     {$eventWhere}
     GROUP BY e.status
     ORDER BY total DESC"
);

/* =========================================================
   COUNTRY ANALYSIS
========================================================= */

$countryAnalysis = analyticsRows(
    $conn,
    "SELECT
        COALESCE(NULLIF(e.country, ''), 'Not specified') AS country,
        COUNT(DISTINCT e.id) AS event_count,
        COUNT(i.id) AS incident_count
     FROM events e
     LEFT JOIN event_incidents i
        ON i.event_id = e.id
       AND i.is_deleted = 0
     {$eventWhere}
     GROUP BY country
     ORDER BY incident_count DESC
     LIMIT 10"
);

/* =========================================================
   GROUP MONTHLY TREND
========================================================= */

$groupMonthlyRows = analyticsRows(
    $conn,
    "SELECT
        MONTH(i.incident_date) AS report_month,
        g.group_name,
        COUNT(*) AS total
     {$incidentFrom}
     {$incidentWhere}
     GROUP BY MONTH(i.incident_date), g.id, g.group_name
     ORDER BY report_month"
);

$groupMonthlyData = [];

foreach ($groupAnalysis as $group) {
    $groupMonthlyData[$group['label']] = array_fill(1, 12, 0);
}

foreach ($groupMonthlyRows as $row) {
    $groupName = $row['group_name'] ?? 'Unclassified';
    $month = (int)$row['report_month'];

    if (isset($groupMonthlyData[$groupName]) &&
        $month >= 1 && $month <= 12) {
        $groupMonthlyData[$groupName][$month] = (int)$row['total'];
    }
}

$groupMonthlyDatasets = [];

foreach ($groupMonthlyData as $name => $months) {
    $groupMonthlyDatasets[] = [
        'label' => $name,
        'data' => array_values($months)
    ];
}

/* =========================================================
   EVENT DURATION ANALYSIS
========================================================= */

$durationAnalysis = analyticsRows(
    $conn,
    "SELECT
        CASE
            WHEN DATEDIFF(e.end_date, e.start_date) <= 1
                THEN '1 Day'
            WHEN DATEDIFF(e.end_date, e.start_date) <= 3
                THEN '2 - 3 Days'
            WHEN DATEDIFF(e.end_date, e.start_date) <= 7
                THEN '4 - 7 Days'
            ELSE 'More than 7 Days'
        END AS duration_range,
        COUNT(*) AS total
     FROM events e
     {$eventWhere}
     GROUP BY duration_range
     ORDER BY MIN(DATEDIFF(e.end_date, e.start_date))"
);

$averageDuration = analyticsScalar(
    $conn,
    "SELECT ROUND(AVG(DATEDIFF(e.end_date, e.start_date)), 1)
     FROM events e
     {$eventWhere}
       AND e.start_date IS NOT NULL
       AND e.end_date IS NOT NULL",
    0
);

/* =========================================================
   TOP EVENTS BY INCIDENT COUNT
========================================================= */

$topEvents = analyticsRows(
    $conn,
    "SELECT
        e.id,
        e.event_no,
        e.event_title,
        e.country,
        e.start_date,
        e.end_date,
        e.status,
        COUNT(i.id) AS incident_count
     FROM events e
     INNER JOIN event_incidents i ON i.event_id = e.id
     WHERE " . implode(' AND ', array_merge(
        $eventConditions,
        [
            "i.is_deleted = 0"
        ]
     )) . "
     GROUP BY
        e.id,
        e.event_no,
        e.event_title,
        e.country,
        e.start_date,
        e.end_date,
        e.status
     ORDER BY incident_count DESC
     LIMIT 10"
);

/* =========================================================
   RECENT INCIDENTS / DETAIL TABLE
========================================================= */

$recentIncidents = analyticsRows(
    $conn,
    "SELECT
        i.id,
        i.incident_no,
        i.incident_date,
        i.incident_time,
        i.incident_title,
        i.location_district,
        i.location_city,
        i.status,
        e.event_no,
        e.event_title,
        e.country,
        g.group_name,
        t.type_name,
        st.subtype_name
     {$incidentFrom}
     {$incidentWhere}
     ORDER BY i.incident_date DESC, i.id DESC
     LIMIT 100"
);

/* =========================================================
   CHART DATA PREPARATION
========================================================= */

$districtLabels = [];
$districtValues = [];

foreach ($districtAnalysis as $row) {
    $districtLabels[] = $row['district'];
    $districtValues[] = (int)$row['incident_count'];
}

$groupLabels = [];
$groupValues = [];

foreach ($groupAnalysis as $row) {
    $groupLabels[] = $row['label'];
    $groupValues[] = (int)$row['total'];
}

$typeLabels = [];
$typeValues = [];

foreach ($typeAnalysis as $row) {
    $typeLabels[] = $row['label'];
    $typeValues[] = (int)$row['total'];
}

$subtypeLabels = [];
$subtypeValues = [];

foreach ($subtypeAnalysis as $row) {
    $subtypeLabels[] = $row['label'];
    $subtypeValues[] = (int)$row['total'];
}

$organizationLabels = [];
$organizationValues = [];

foreach ($organizationAnalysis as $row) {
    $organizationLabels[] = $row['organization_name'];
    $organizationValues[] = (int)$row['incident_count'];
}

$countryLabels = [];
$countryIncidentValues = [];

foreach ($countryAnalysis as $row) {
    $countryLabels[] = $row['country'];
    $countryIncidentValues[] = (int)$row['incident_count'];
}

$incidentStatusLabels = [];
$incidentStatusValues = [];

foreach ($incidentStatusAnalysis as $row) {
    $incidentStatusLabels[] = $row['status'];
    $incidentStatusValues[] = (int)$row['total'];
}

$eventStatusLabels = [];
$eventStatusValues = [];

foreach ($eventStatusAnalysis as $row) {
    $eventStatusLabels[] = $row['status'];
    $eventStatusValues[] = (int)$row['total'];
}

$durationLabels = [];
$durationValues = [];

foreach ($durationAnalysis as $row) {
    $durationLabels[] = $row['duration_range'];
    $durationValues[] = (int)$row['total'];
}

$groupMonthlyLabels = [];
$groupMonthlyValues = [];

foreach ($groupMonthlyData as $name => $months) {
    $groupMonthlyLabels[] = $name;
    $groupMonthlyValues[] = array_values($months);
}

/* =========================================================
   PAGE
========================================================= */
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>FDMS | Advanced Analytics</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
          rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <style>
        :root {
            --primary: #4318FF;
            --primary-light: #7551FF;
            --background: #f4f6fa;
            --card: #ffffff;
            --text: #263b5c;
            --muted: #718096;
            --border: #e7eaf0;
        }

        body {
            background: var(--background);
            font-family: Arial, sans-serif;
            color: var(--text);
        }

        .page-heading {
            font-size: 25px;
            font-weight: 700;
            color: var(--text);
        }

        .page-subtitle {
            color: var(--muted);
            font-size: 13px;
        }

        .section-heading {
            font-size: 17px;
            font-weight: 700;
            color: var(--text);
            margin-bottom: 15px;
        }

        .analytics-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 20px;
            height: 100%;
            box-shadow: 0 3px 12px rgba(0,0,0,.035);
        }

        .stat-card {
            display: flex;
            align-items: center;
            gap: 15px;
            min-height: 112px;
        }

        .stat-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #eeeaff;
            color: var(--primary);
            font-size: 20px;
            flex-shrink: 0;
        }

        .stat-value {
            font-size: 27px;
            font-weight: 700;
            color: var(--text);
            line-height: 1.2;
        }

        .stat-label {
            color: var(--muted);
            font-size: 12px;
            margin-top: 5px;
        }

        .chart-container {
            position: relative;
            height: 300px;
            width: 100%;
        }

        .chart-container.large {
            height: 350px;
        }

        .filter-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 22px;
        }

        .form-label {
            font-size: 12px;
            font-weight: 700;
            color: #596579;
        }

        .form-select,
        .form-control {
            font-size: 13px;
            border-color: #dfe3eb;
            border-radius: 7px;
        }

        .form-select:focus,
        .form-control:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 .15rem rgba(67,24,255,.1);
        }

        .btn-primary {
            background: var(--primary);
            border-color: var(--primary);
        }

        .btn-primary:hover {
            background: #3210cf;
            border-color: #3210cf;
        }

        .table {
            font-size: 12px;
            vertical-align: middle;
        }

        .table thead th {
            background: #263b5c;
            color: #fff;
            font-weight: 600;
            white-space: nowrap;
            padding: 11px;
        }

        .table tbody td {
            padding: 10px;
        }

        .table-responsive {
            border-radius: 8px;
        }

        .badge-status {
            font-size: 10px;
            padding: 6px 9px;
            border-radius: 20px;
        }

        .section-label {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            color: var(--primary);
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .5px;
            text-transform: uppercase;
            margin-bottom: 8px;
        }

        .year-select {
            min-height: 105px;
        }

        .filter-note {
            font-size: 11px;
            color: var(--muted);
        }

        .empty-state {
            padding: 25px;
            text-align: center;
            color: var(--muted);
            font-size: 13px;
        }

        .matrix-table {
            min-width: 850px;
        }

        .matrix-table td {
            white-space: normal;
        }

        .table-title {
            font-weight: 700;
            font-size: 14px;
            color: var(--text);
        }

        .table-subtitle {
            color: var(--muted);
            font-size: 11px;
            margin-top: 3px;
        }

        @media(max-width: 768px) {
            .page-heading {
                font-size: 21px;
            }

            .analytics-card {
                padding: 15px;
            }

            .chart-container {
                height: 260px;
            }
        }
    </style>
</head>

<body>

<?php require_once "includes/sidebar.php"; ?>

<div class="container-fluid">

    <!-- PAGE HEADER -->

    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">

        <div>
            <div class="page-heading">
                <i class="fa-solid fa-chart-line me-2"></i>
                Advanced Analytics
            </div>

            <div class="page-subtitle">
                Foreign Delegation Management System | Intelligence & Performance Analysis
            </div>
        </div>

        <div class="d-flex gap-2">
            <button class="btn btn-outline-secondary btn-sm"
                    onclick="window.print()">
                <i class="fa-solid fa-print me-1"></i>
                Print
            </button>

            <a href="analytics.php" class="btn btn-outline-primary btn-sm">
                <i class="fa-solid fa-rotate me-1"></i>
                Reset Filters
            </a>
        </div>

    </div>


    <!-- FILTERS -->

    <form method="GET" class="filter-card">

        <div class="d-flex justify-content-between align-items-center mb-3">

            <div>
                <div class="section-heading mb-0">
                    <i class="fa-solid fa-filter me-2"></i>
                    Analytics Filters
                </div>

                <div class="filter-note">
                    Select multiple years to compare monthly activity.
                </div>
            </div>

            <span class="badge text-bg-light">
                <i class="fa-solid fa-sliders me-1"></i>
                Report Configuration
            </span>

        </div>

        <div class="row g-3">

            <div class="col-lg-3 col-md-6">
                <label class="form-label">Comparison Years</label>

                <select name="years[]" class="form-select year-select" multiple>
                    <?php foreach ($yearOptions as $year): ?>
                        <option value="<?= $year ?>"
                            <?= in_array($year, $selectedYears, true) ? 'selected' : '' ?>>
                            <?= $year ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <div class="filter-note mt-1">
                    Hold Ctrl to select multiple years.
                </div>
            </div>

            <div class="col-lg-2 col-md-6">
                <label class="form-label">Month</label>

                <select name="month" class="form-select">
                    <option value="0">All Months</option>

                    <?php foreach ($monthNames as $index => $month): ?>
                        <option value="<?= $index + 1 ?>"
                            <?= $selectedMonth === ($index + 1) ? 'selected' : '' ?>>
                            <?= ae($month) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-lg-2 col-md-6">
                <label class="form-label">From Date</label>

                <input type="date"
                       name="from_date"
                       class="form-control"
                       value="<?= ae($fromDate) ?>">
            </div>

            <div class="col-lg-2 col-md-6">
                <label class="form-label">To Date</label>

                <input type="date"
                       name="to_date"
                       class="form-control"
                       value="<?= ae($toDate) ?>">
            </div>

            <div class="col-lg-3 col-md-6">
                <label class="form-label">Country</label>

                <select name="country" class="form-select">
                    <option value="">All Countries</option>

                    <?php foreach ($countries as $country): ?>
                        <option value="<?= ae($country['country']) ?>"
                            <?= $selectedCountry === $country['country'] ? 'selected' : '' ?>>
                            <?= ae($country['country']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-lg-3 col-md-6">
                <label class="form-label">Organization</label>

                <select name="organization" class="form-select">
                    <option value="0">All Organizations</option>

                    <?php foreach ($organizations as $organization): ?>
                        <option value="<?= (int)$organization['id'] ?>"
                            <?= $selectedOrganization === (int)$organization['id'] ? 'selected' : '' ?>>
                            <?= ae($organization['organization_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-lg-3 col-md-6">
                <label class="form-label">District</label>

                <select name="district" class="form-select">
                    <option value="">All Districts</option>

                    <?php foreach ($districts as $district): ?>
                        <option value="<?= ae($district['location_district']) ?>"
                            <?= $selectedDistrict === $district['location_district'] ? 'selected' : '' ?>>
                            <?= ae($district['location_district']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-lg-2 col-md-6">
                <label class="form-label">Event Status</label>

                <select name="event_status" class="form-select">
                    <option value="">All Statuses</option>

                    <?php foreach ($validEventStatuses as $status): ?>
                        <option value="<?= ae($status) ?>"
                            <?= $selectedEventStatus === $status ? 'selected' : '' ?>>
                            <?= ae($status) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-lg-2 col-md-6">
                <label class="form-label">Incident Status</label>

                <select name="incident_status" class="form-select">
                    <option value="">All Statuses</option>

                    <?php foreach ($validIncidentStatuses as $status): ?>
                        <option value="<?= ae($status) ?>"
                            <?= $selectedIncidentStatus === $status ? 'selected' : '' ?>>
                            <?= ae($status) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-lg-2 col-md-6">
                <label class="form-label">Group</label>

                <select name="group_id" id="groupFilter" class="form-select">
                    <option value="0">All Groups</option>

                    <?php foreach ($groups as $group): ?>
                        <option value="<?= (int)$group['id'] ?>"
                            <?= $selectedGroup === (int)$group['id'] ? 'selected' : '' ?>>
                            <?= ae($group['group_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-lg-2 col-md-6">
                <label class="form-label">Type</label>

                <select name="type_id" id="typeFilter" class="form-select">
                    <option value="0">All Types</option>

                    <?php foreach ($types as $type): ?>
                        <option value="<?= (int)$type['id'] ?>"
                                data-group="<?= (int)$type['group_id'] ?>"
                            <?= $selectedType === (int)$type['id'] ? 'selected' : '' ?>>
                            <?= ae($type['type_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-lg-2 col-md-6">
                <label class="form-label">Sub Type</label>

                <select name="subtype_id" id="subtypeFilter" class="form-select">
                    <option value="0">All Sub Types</option>

                    <?php foreach ($subtypes as $subtype): ?>
                        <option value="<?= (int)$subtype['id'] ?>"
                                data-type="<?= (int)$subtype['type_id'] ?>"
                            <?= $selectedSubtype === (int)$subtype['id'] ? 'selected' : '' ?>>
                            <?= ae($subtype['subtype_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-12 d-flex justify-content-end">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="fa-solid fa-chart-simple me-2"></i>
                    Generate Analytics
                </button>
            </div>

        </div>
    </form>


    <!-- SUMMARY CARDS -->

    <div class="row g-3 mb-4">

        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon">
                    <i class="fa-solid fa-calendar-check"></i>
                </div>

                <div>
                    <div class="stat-value">
                        <?= analyticsNumber($totalEvents) ?>
                    </div>
                    <div class="stat-label">Total Events</div>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon">
                    <i class="fa-solid fa-list-check"></i>
                </div>

                <div>
                    <div class="stat-value">
                        <?= analyticsNumber($totalIncidents) ?>
                    </div>
                    <div class="stat-label">Total Incidents / Engagements</div>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon">
                    <i class="fa-solid fa-map-location-dot"></i>
                </div>

                <div>
                    <div class="stat-value">
                        <?= analyticsNumber($totalDistricts) ?>
                    </div>
                    <div class="stat-label">Districts Covered</div>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-md-6">
            <div class="analytics-card stat-card">
                <div class="stat-icon">
                    <i class="fa-solid fa-building"></i>
                </div>

                <div>
                    <div class="stat-value">
                        <?= analyticsNumber($totalOrganizations) ?>
                    </div>
                    <div class="stat-label">Organizations Involved</div>
                </div>
            </div>
        </div>

    </div>


    <!-- MONTHLY COMPARISON -->

    <div class="section-label">
        <i class="fa-solid fa-chart-column"></i>
        Time-Based Analysis
    </div>

    <div class="row g-3 mb-4">

        <div class="col-xl-6">
            <div class="analytics-card">

                <div class="section-heading">
                    Monthly Incident Comparison
                </div>

                <div class="page-subtitle mb-3">
                    Monthly incident activity across selected years.
                </div>

                <div class="chart-container large">
                    <canvas id="monthlyIncidentChart"></canvas>
                </div>

            </div>
        </div>

        <div class="col-xl-6">
            <div class="analytics-card">

                <div class="section-heading">
                    Monthly Event Comparison
                </div>

                <div class="page-subtitle mb-3">
                    Event start dates compared by month and year.
                </div>

                <div class="chart-container large">
                    <canvas id="monthlyEventChart"></canvas>
                </div>

            </div>
        </div>

    </div>


    <!-- DISTRICT ANALYSIS -->

    <div class="section-label">
        <i class="fa-solid fa-map-marked-alt"></i>
        Geographical Intelligence
    </div>

    <div class="row g-3 mb-4">

        <div class="col-xl-5">
            <div class="analytics-card">

                <div class="section-heading">
                    District-wise Incident Distribution
                </div>

                <div class="chart-container large">
                    <canvas id="districtChart"></canvas>
                </div>

            </div>
        </div>

        <div class="col-xl-7">
            <div class="analytics-card">

                <div class="section-heading">
                    District Performance Summary
                </div>

                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                        <tr>
                            <th>District</th>
                            <th>Events</th>
                            <th>Incidents</th>
                            <th>Groups</th>
                            <th>Types</th>
                            <th>Sub Types</th>
                        </tr>
                        </thead>

                        <tbody>
                        <?php if ($districtAnalysis): ?>
                            <?php foreach ($districtAnalysis as $row): ?>
                                <tr>
                                    <td class="fw-semibold">
                                        <?= ae($row['district']) ?>
                                    </td>

                                    <td><?= analyticsNumber($row['event_count']) ?></td>
                                    <td class="fw-bold text-primary">
                                        <?= analyticsNumber($row['incident_count']) ?>
                                    </td>
                                    <td><?= analyticsNumber($row['group_count']) ?></td>
                                    <td><?= analyticsNumber($row['type_count']) ?></td>
                                    <td><?= analyticsNumber($row['subtype_count']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" class="empty-state">
                                    No district data found.
                                </td>
                            </tr>
                        <?php endif; ?>
                        </tbody>

                    </table>
                </div>

            </div>
        </div>

    </div>


    <!-- DISTRICT CLASSIFICATION MATRIX -->

    <div class="analytics-card mb-4">

        <div class="section-heading">
            <i class="fa-solid fa-diagram-project me-2"></i>
            District → Group → Type → Sub Type Analysis
        </div>

        <div class="page-subtitle mb-3">
            Shows which classifications were recorded in each district.
        </div>

        <div class="table-responsive">
            <table class="table table-hover matrix-table">

                <thead>
                <tr>
                    <th>District</th>
                    <th>Group</th>
                    <th>Type</th>
                    <th>Sub Type</th>
                    <th>Events</th>
                    <th>Incidents</th>
                </tr>
                </thead>

                <tbody>
                <?php if ($districtClassification): ?>
                    <?php foreach ($districtClassification as $row): ?>
                        <tr>
                            <td class="fw-semibold">
                                <?= ae($row['district']) ?>
                            </td>

                            <td><?= ae($row['group_name']) ?></td>
                            <td><?= ae($row['type_name']) ?></td>
                            <td><?= ae($row['subtype_name']) ?></td>

                            <td><?= analyticsNumber($row['event_count']) ?></td>

                            <td class="fw-bold text-primary">
                                <?= analyticsNumber($row['incident_count']) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="empty-state">
                            No classification data found.
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>

            </table>
        </div>

    </div>


    <!-- ORGANIZATION ANALYSIS -->

    <div class="section-label">
        <i class="fa-solid fa-building-circle-check"></i>
        Organization Engagement Intelligence
    </div>

    <div class="row g-3 mb-4">

        <div class="col-xl-5">
            <div class="analytics-card">

                <div class="section-heading">
                    Top 10 Organizations by Incidents
                </div>

                <div class="page-subtitle mb-3">
                    Based on incidents associated with each organization.
                </div>

                <div class="chart-container large">
                    <canvas id="organizationChart"></canvas>
                </div>

            </div>
        </div>

        <div class="col-xl-7">
            <div class="analytics-card">

                <div class="section-heading">
                    Organization Visit Summary
                </div>

                <div class="table-responsive">
                    <table class="table table-hover">

                        <thead>
                        <tr>
                            <th>Organization</th>
                            <th>Events</th>
                            <th>Incidents</th>
                            <th>Districts</th>
                        </tr>
                        </thead>

                        <tbody>
                        <?php if ($organizationAnalysis): ?>
                            <?php foreach ($organizationAnalysis as $row): ?>
                                <tr>
                                    <td class="fw-semibold">
                                        <?= ae($row['organization_name']) ?>
                                    </td>

                                    <td><?= analyticsNumber($row['event_count']) ?></td>

                                    <td class="fw-bold text-primary">
                                        <?= analyticsNumber($row['incident_count']) ?>
                                    </td>

                                    <td><?= analyticsNumber($row['district_count']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="4" class="empty-state">
                                    No organization-linked incidents found.
                                </td>
                            </tr>
                        <?php endif; ?>
                        </tbody>

                    </table>
                </div>

            </div>
        </div>

    </div>


    <!-- ORGANIZATION DISTRICT MATRIX -->

    <div class="analytics-card mb-4">

        <div class="section-heading">
            <i class="fa-solid fa-route me-2"></i>
            Which Organization Visited Which District?
        </div>

        <div class="page-subtitle mb-3">
            Organization, district, classification and incident-date analysis.
        </div>

        <div class="table-responsive">
            <table class="table table-hover matrix-table">

                <thead>
                <tr>
                    <th>Organization</th>
                    <th>District</th>
                    <th>Group</th>
                    <th>Type</th>
                    <th>Sub Type</th>
                    <th>Events</th>
                    <th>Incidents</th>
                    <th>First Engagement</th>
                    <th>Last Engagement</th>
                </tr>
                </thead>

                <tbody>
                <?php if ($organizationDistrictAnalysis): ?>
                    <?php foreach ($organizationDistrictAnalysis as $row): ?>
                        <tr>
                            <td class="fw-semibold">
                                <?= ae($row['organization_name']) ?>
                            </td>

                            <td><?= ae($row['district']) ?></td>
                            <td><?= ae($row['group_name']) ?></td>
                            <td><?= ae($row['type_name']) ?></td>
                            <td><?= ae($row['subtype_name']) ?></td>

                            <td><?= analyticsNumber($row['event_count']) ?></td>

                            <td class="fw-bold text-primary">
                                <?= analyticsNumber($row['incident_count']) ?>
                            </td>

                            <td><?= analyticsDate($row['first_incident']) ?></td>
                            <td><?= analyticsDate($row['last_incident']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="9" class="empty-state">
                            No organization and district records found.
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>

            </table>
        </div>

    </div>


    <!-- CLASSIFICATION ANALYSIS -->

    <div class="section-label">
        <i class="fa-solid fa-layer-group"></i>
        Classification Intelligence
    </div>

    <div class="row g-3 mb-4">

        <div class="col-xl-4 col-md-6">
            <div class="analytics-card">

                <div class="section-heading">
                    Group Analysis
                </div>

                <div class="chart-container">
                    <canvas id="groupChart"></canvas>
                </div>

            </div>
        </div>

        <div class="col-xl-4 col-md-6">
            <div class="analytics-card">

                <div class="section-heading">
                    Type Analysis
                </div>

                <div class="chart-container">
                    <canvas id="typeChart"></canvas>
                </div>

            </div>
        </div>

        <div class="col-xl-4 col-md-6">
            <div class="analytics-card">

                <div class="section-heading">
                    Sub Type Analysis
                </div>

                <div class="chart-container">
                    <canvas id="subtypeChart"></canvas>
                </div>

            </div>
        </div>

    </div>


    <!-- GROUP MONTHLY TREND -->

    <div class="analytics-card mb-4">

        <div class="section-heading">
            Monthly Group Activity
        </div>

        <div class="page-subtitle mb-3">
            Monthly incident distribution by group for the selected years.
        </div>

        <div class="chart-container large">
            <canvas id="groupMonthlyChart"></canvas>
        </div>

    </div>


    <!-- COUNTRY AND STATUS -->

    <div class="section-label">
        <i class="fa-solid fa-globe"></i>
        Event Performance and Status
    </div>

    <div class="row g-3 mb-4">

        <div class="col-xl-6">
            <div class="analytics-card">

                <div class="section-heading">
                    Country Analysis
                </div>

                <div class="chart-container">
                    <canvas id="countryChart"></canvas>
                </div>

                <div class="table-responsive mt-3">
                    <table class="table table-sm">

                        <thead>
                        <tr>
                            <th>Country</th>
                            <th>Events</th>
                            <th>Incidents</th>
                        </tr>
                        </thead>

                        <tbody>
                        <?php foreach ($countryAnalysis as $row): ?>
                            <tr>
                                <td><?= ae($row['country']) ?></td>
                                <td><?= analyticsNumber($row['event_count']) ?></td>
                                <td><?= analyticsNumber($row['incident_count']) ?></td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if (!$countryAnalysis): ?>
                            <tr>
                                <td colspan="3" class="empty-state">
                                    No country data found.
                                </td>
                            </tr>
                        <?php endif; ?>
                        </tbody>

                    </table>
                </div>

            </div>
        </div>

        <div class="col-xl-6">
            <div class="analytics-card">

                <div class="section-heading">
                    Incident Status Distribution
                </div>

                <div class="chart-container">
                    <canvas id="incidentStatusChart"></canvas>
                </div>

                <hr>

                <div class="section-heading mt-3">
                    Event Status Distribution
                </div>

                <div class="chart-container">
                    <canvas id="eventStatusChart"></canvas>
                </div>

            </div>
        </div>

    </div>


    <!-- DURATION -->

    <div class="row g-3 mb-4">

        <div class="col-xl-5">
            <div class="analytics-card">

                <div class="section-heading">
                    Event Duration Analysis
                </div>

                <div class="chart-container">
                    <canvas id="durationChart"></canvas>
                </div>

                <div class="text-center mt-3">
                    <div class="page-subtitle">
                        Average event duration
                    </div>

                    <div class="stat-value">
                        <?= ae($averageDuration) ?>
                        <small class="fs-6">Days</small>
                    </div>
                </div>

            </div>
        </div>

        <div class="col-xl-7">
            <div class="analytics-card">

                <div class="section-heading">
                    Top 10 Events by Incident Count
                </div>

                <div class="table-responsive">
                    <table class="table table-hover">

                        <thead>
                        <tr>
                            <th>Event No</th>
                            <th>Event</th>
                            <th>Country</th>
                            <th>Start Date</th>
                            <th>Incidents</th>
                            <th>Status</th>
                        </tr>
                        </thead>

                        <tbody>
                        <?php if ($topEvents): ?>
                            <?php foreach ($topEvents as $row): ?>
                                <tr>
                                    <td class="fw-semibold">
                                        <?= ae($row['event_no']) ?>
                                    </td>

                                    <td><?= ae($row['event_title']) ?></td>
                                    <td><?= ae($row['country']) ?></td>
                                    <td><?= analyticsDate($row['start_date']) ?></td>

                                    <td class="fw-bold text-primary">
                                        <?= analyticsNumber($row['incident_count']) ?>
                                    </td>

                                    <td>
                                        <span class="badge bg-light text-dark badge-status">
                                            <?= ae($row['status']) ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" class="empty-state">
                                    No event data found.
                                </td>
                            </tr>
                        <?php endif; ?>
                        </tbody>

                    </table>
                </div>

            </div>
        </div>

    </div>


    <!-- INCIDENT DETAIL TABLE -->

    <div class="analytics-card mb-4">

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">

            <div>
                <div class="section-heading mb-0">
                    Incident Records
                </div>

                <div class="table-subtitle">
                    Filtered incident details (maximum 100 records).
                </div>
            </div>

            <span class="badge text-bg-light">
                <?= analyticsNumber(count($recentIncidents)) ?> Records
            </span>

        </div>

        <div class="table-responsive">
            <table class="table table-hover">

                <thead>
                <tr>
                    <th>Incident No</th>
                    <th>Date</th>
                    <th>Title</th>
                    <th>Event</th>
                    <th>District</th>
                    <th>Group</th>
                    <th>Type</th>
                    <th>Sub Type</th>
                    <th>Status</th>
                </tr>
                </thead>

                <tbody>
                <?php if ($recentIncidents): ?>
                    <?php foreach ($recentIncidents as $row): ?>
                        <tr>
                            <td class="fw-semibold">
                                <?= ae($row['incident_no']) ?>
                            </td>

                            <td><?= analyticsDate($row['incident_date']) ?></td>

                            <td><?= ae($row['incident_title']) ?></td>

                            <td>
                                <div class="fw-semibold">
                                    <?= ae($row['event_no']) ?>
                                </div>
                                <div class="table-subtitle">
                                    <?= ae($row['event_title']) ?>
                                </div>
                            </td>

                            <td><?= ae($row['location_district']) ?></td>
                            <td><?= ae($row['group_name']) ?></td>
                            <td><?= ae($row['type_name']) ?></td>
                            <td><?= ae($row['subtype_name']) ?></td>

                            <td>
                                <span class="badge bg-light text-dark badge-status">
                                    <?= ae($row['status']) ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="9" class="empty-state">
                            No incidents found for the selected filters.
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>

            </table>
        </div>

    </div>

</div>

</div>
</div>

<script>
/* =========================================================
   CHART CONFIGURATION
========================================================= */

Chart.defaults.font.family = 'Arial';
Chart.defaults.font.size = 11;
Chart.defaults.color = '#718096';

const monthLabels = <?= analyticsJson($monthNames) ?>;

const monthlyIncidentDatasets =
    <?= analyticsJson($monthlyIncidentDatasets) ?>;

const monthlyEventDatasets =
    <?= analyticsJson($monthlyEventDatasets) ?>;

const groupMonthlyDatasets =
    <?= analyticsJson($groupMonthlyDatasets) ?>;

/* =========================================================
   COMMON CHART FUNCTIONS
========================================================= */

function createBarChart(id, labels, values, horizontal = false) {

    const canvas = document.getElementById(id);

    if (!canvas) return;

    new Chart(canvas, {
        type: 'bar',

        data: {
            labels: labels,

            datasets: [{
                label: 'Total',
                data: values,
                backgroundColor: '#7551FF',
                borderRadius: 5,
                maxBarThickness: 35
            }]
        },

        options: {
            responsive: true,
            maintainAspectRatio: false,

            indexAxis: horizontal ? 'y' : 'x',

            plugins: {
                legend: {
                    display: false
                }
            },

            scales: {
                x: {
                    beginAtZero: true,
                    grid: {
                        display: false
                    }
                },

                y: {
                    beginAtZero: true
                }
            }
        }
    });
}

function createLineChart(id, labels, datasets) {

    const canvas = document.getElementById(id);

    if (!canvas) return;

    new Chart(canvas, {
        type: 'line',

        data: {
            labels: labels,

            datasets: datasets.map((dataset, index) => ({
                label: dataset.label,
                data: dataset.data,
                borderWidth: 2,
                tension: 0.35,
                fill: false,
                pointRadius: 3,
                borderColor: [
                    '#4318FF',
                    '#FF8A00',
                    '#05CD99',
                    '#E31A1A',
                    '#2196F3',
                    '#A020F0'
                ][index % 6],
                backgroundColor: [
                    '#4318FF',
                    '#FF8A00',
                    '#05CD99',
                    '#E31A1A',
                    '#2196F3',
                    '#A020F0'
                ][index % 6]
            }))
        },

        options: {
            responsive: true,
            maintainAspectRatio: false,

            interaction: {
                intersect: false,
                mode: 'index'
            },

            plugins: {
                legend: {
                    position: 'bottom'
                }
            },

            scales: {
                y: {
                    beginAtZero: true,
                    ticks: {
                        precision: 0
                    }
                }
            }
        }
    });
}

function createDoughnutChart(id, labels, values) {

    const canvas = document.getElementById(id);

    if (!canvas) return;

    new Chart(canvas, {
        type: 'doughnut',

        data: {
            labels: labels,

            datasets: [{
                data: values,

                backgroundColor: [
                    '#4318FF',
                    '#7551FF',
                    '#05CD99',
                    '#FF8A00',
                    '#E31A1A',
                    '#2196F3',
                    '#A020F0',
                    '#FFC107'
                ],

                borderWidth: 2,
                borderColor: '#ffffff'
            }]
        },

        options: {
            responsive: true,
            maintainAspectRatio: false,

            plugins: {
                legend: {
                    position: 'bottom'
                }
            }
        }
    });
}

/* =========================================================
   MONTHLY COMPARISON
========================================================= */

createLineChart(
    'monthlyIncidentChart',
    monthLabels,
    monthlyIncidentDatasets
);

createLineChart(
    'monthlyEventChart',
    monthLabels,
    monthlyEventDatasets
);

/* =========================================================
   DISTRICT
========================================================= */

createBarChart(
    'districtChart',
    <?= analyticsJson($districtLabels) ?>,
    <?= analyticsJson($districtValues) ?>,
    true
);

/* =========================================================
   ORGANIZATION
========================================================= */

createBarChart(
    'organizationChart',
    <?= analyticsJson($organizationLabels) ?>,
    <?= analyticsJson($organizationValues) ?>,
    true
);

/* =========================================================
   CLASSIFICATION
========================================================= */

createDoughnutChart(
    'groupChart',
    <?= analyticsJson($groupLabels) ?>,
    <?= analyticsJson($groupValues) ?>
);

createBarChart(
    'typeChart',
    <?= analyticsJson($typeLabels) ?>,
    <?= analyticsJson($typeValues) ?>,
    true
);

createBarChart(
    'subtypeChart',
    <?= analyticsJson($subtypeLabels) ?>,
    <?= analyticsJson($subtypeValues) ?>,
    true
);

/* =========================================================
   GROUP MONTHLY TREND
========================================================= */

createLineChart(
    'groupMonthlyChart',
    monthLabels,
    groupMonthlyDatasets
);

/* =========================================================
   COUNTRY
========================================================= */

createBarChart(
    'countryChart',
    <?= analyticsJson($countryLabels) ?>,
    <?= analyticsJson($countryIncidentValues) ?>,
    true
);

/* =========================================================
   STATUS
========================================================= */

createDoughnutChart(
    'incidentStatusChart',
    <?= analyticsJson($incidentStatusLabels) ?>,
    <?= analyticsJson($incidentStatusValues) ?>
);

createDoughnutChart(
    'eventStatusChart',
    <?= analyticsJson($eventStatusLabels) ?>,
    <?= analyticsJson($eventStatusValues) ?>
);

/* =========================================================
   DURATION
========================================================= */

createDoughnutChart(
    'durationChart',
    <?= analyticsJson($durationLabels) ?>,
    <?= analyticsJson($durationValues) ?>
);

/* =========================================================
   CLASSIFICATION FILTER DEPENDENCIES
========================================================= */

const groupFilter = document.getElementById('groupFilter');
const typeFilter = document.getElementById('typeFilter');
const subtypeFilter = document.getElementById('subtypeFilter');

function updateTypeOptions() {

    const groupId = groupFilter.value;

    Array.from(typeFilter.options).forEach(option => {

        if (option.value === '0') {
            option.hidden = false;
            return;
        }

        const matches =
            groupId === '0' ||
            option.dataset.group === groupId;

        option.hidden = !matches;

        if (!matches && option.selected) {
            option.selected = false;
        }
    });

    updateSubtypeOptions();
}

function updateSubtypeOptions() {

    const typeId = typeFilter.value;

    Array.from(subtypeFilter.options).forEach(option => {

        if (option.value === '0') {
            option.hidden = false;
            return;
        }

        const matches =
            typeId === '0' ||
            option.dataset.type === typeId;

        option.hidden = !matches;

        if (!matches && option.selected) {
            option.selected = false;
        }
    });
}

groupFilter.addEventListener('change', updateTypeOptions);
typeFilter.addEventListener('change', updateSubtypeOptions);

updateTypeOptions();

/* =========================================================
   PRINT
========================================================= */

window.addEventListener('beforeprint', function () {
    document.body.classList.add('printing');
});

window.addEventListener('afterprint', function () {
    document.body.classList.remove('printing');
});

</script>

</body>
</html>
