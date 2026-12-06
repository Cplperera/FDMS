
<?php
require_once "../../includes/auth.php";
require_once "../../config/database.php";

header('Content-Type: application/json; charset=utf-8');

$type_id = filter_input(INPUT_GET, 'type_id', FILTER_VALIDATE_INT);

if (!$type_id || $type_id <= 0) {
    echo json_encode([]);
    exit;
}

$stmt = $conn->prepare("
    SELECT id, subtype_name
    FROM incident_subtypes
    WHERE type_id = ?
      AND status = 'Active'
    ORDER BY subtype_name
");

$stmt->bind_param("i", $type_id);
$stmt->execute();

$result = $stmt->get_result();

$data = [];

while ($row = $result->fetch_assoc()) {
    $data[] = $row;
}

$stmt->close();

echo json_encode($data);
