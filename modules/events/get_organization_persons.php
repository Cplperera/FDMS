
<?php

require_once "../../includes/auth.php";
require_once "../../config/database.php";

header('Content-Type: application/json; charset=utf-8');

$organization_ids = $_GET['organization_ids'] ?? [];

if (!is_array($organization_ids)) {
    echo json_encode([]);
    exit;
}

$organization_ids = array_values(array_unique(array_filter(
    array_map('intval', $organization_ids),
    function ($id) {
        return $id > 0;
    }
)));

if (empty($organization_ids)) {
    echo json_encode([]);
    exit;
}

try {

    $placeholders = implode(
        ',',
        array_fill(0, count($organization_ids), '?')
    );

    $sql = "
        SELECT
            p.id,
            p.full_name,
            p.email,
            p.contact_number,

            GROUP_CONCAT(
                DISTINCT d.designation_name
                ORDER BY d.designation_name
                SEPARATOR ', '
            ) AS designations,

            GROUP_CONCAT(
                DISTINCT o.organization_name
                ORDER BY o.organization_name
                SEPARATOR ', '
            ) AS organizations

        FROM persons p

        INNER JOIN person_appointments pa
            ON pa.person_id = p.id

        INNER JOIN organizations o
            ON o.id = pa.organization_id

        INNER JOIN designations d
            ON d.id = pa.designation_id

        WHERE p.status = 'Active'
          AND o.status = 'Active'
          AND d.status = 'Active'
          AND pa.end_date IS NULL
          AND pa.organization_id IN ($placeholders)

        GROUP BY
            p.id,
            p.full_name,
            p.email,
            p.contact_number

        ORDER BY p.full_name ASC
    ";

    $stmt = $conn->prepare($sql);

    $types = str_repeat('i', count($organization_ids));

    $bind_params = [];
    $bind_params[] = $types;

    foreach ($organization_ids as $key => $value) {
        $bind_params[] = &$organization_ids[$key];
    }

    call_user_func_array(
        [$stmt, 'bind_param'],
        $bind_params
    );

    $stmt->execute();

    $result = $stmt->get_result();

    $persons = [];

    while ($row = $result->fetch_assoc()) {
        $persons[] = $row;
    }

    $stmt->close();

    echo json_encode($persons);

} catch (Throwable $e) {

    error_log("FDMS Organization Persons Error: " . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'error' => 'Unable to load persons.'
    ]);
}
