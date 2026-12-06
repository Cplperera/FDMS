
<?php

require_once "../config/database.php";

$full_name = "System Administrator";
$username = "admin";
$password = "Admin@123";

$hashed_password = password_hash($password, PASSWORD_DEFAULT);

$stmt = $conn->prepare(
    "INSERT INTO users (full_name, username, password, designation, department)
     VALUES (?, ?, ?, ?, ?)"
);

$designation = "System Administrator";
$department = "Administration";

$stmt->bind_param(
    "sssss",
    $full_name,
    $username,
    $hashed_password,
    $designation,
    $department
);

if ($stmt->execute()) {
    echo "Admin account created successfully.";
} else {
    echo "Error: " . $stmt->error;
}

$stmt->close();

?>
