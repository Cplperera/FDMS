
<?php

session_start();

require_once "config/database.php";

if (isset($_SESSION['user_id'])) {
    header("Location: dashboard.php");
    exit();
}

$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username === "" || $password === "") {

        $error = "Please enter username and password.";

    } else {

        $stmt = $conn->prepare(
            "SELECT id, full_name, username, password, status
             FROM users
             WHERE username = ?
             LIMIT 1"
        );

        $stmt->bind_param("s", $username);
        $stmt->execute();

        $result = $stmt->get_result();

        if ($result->num_rows === 1) {

            $user = $result->fetch_assoc();

            if (
                $user['status'] === 'Active' &&
                password_verify($password, $user['password'])
            ) {

                session_regenerate_id(true);

                $_SESSION['user_id'] = $user['id'];
                $_SESSION['full_name'] = $user['full_name'];
                $_SESSION['username'] = $user['username'];

                $update = $conn->prepare(
                    "UPDATE users SET last_login = NOW() WHERE id = ?"
                );

                $update->bind_param("i", $user['id']);
                $update->execute();

                header("Location: dashboard.php");
                exit();

            } else {
                $error = "Invalid username or password.";
            }

        } else {
            $error = "Invalid username or password.";
        }

        $stmt->close();
    }
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>FDMS | Login</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

    <style>
        body {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg, #101828, #263b5c);
            font-family: Arial, sans-serif;
        }

        .login-card {
            width: 100%;
            max-width: 420px;
            background: #fff;
            padding: 40px;
            border-radius: 16px;
            box-shadow: 0 15px 45px rgba(0,0,0,.25);
        }

        .logo {
            width: 65px;
            height: 65px;
            background: #263b5c;
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 15px;
            font-size: 28px;
            margin: 0 auto 18px;
        }

        .form-control {
            padding: 12px;
        }

        .btn-login {
            background: #263b5c;
            color: white;
            padding: 12px;
            font-weight: bold;
        }

        .btn-login:hover {
            background: #172b46;
            color: white;
        }
    </style>
</head>

<body>

<div class="login-card">

    <div class="text-center mb-4">

        <div class="logo">
            <i class="fa-solid fa-earth-americas"></i>
        </div>

        <h3 class="fw-bold">FDMS</h3>

        <p class="text-muted">
            Foreign Delegation Management System
        </p>

    </div>

    <?php if ($error !== ""): ?>

        <div class="alert alert-danger">
            <?= htmlspecialchars($error) ?>
        </div>

    <?php endif; ?>

    <form method="POST">

        <div class="mb-3">

            <label class="form-label">Username</label>

            <input type="text"
                   name="username"
                   class="form-control"
                   placeholder="Enter username"
                   required
                   autofocus>

        </div>

        <div class="mb-4">

            <label class="form-label">Password</label>

            <input type="password"
                   name="password"
                   class="form-control"
                   placeholder="Enter password"
                   required>

        </div>

        <button type="submit"
                class="btn btn-login w-100">

            <i class="fa-solid fa-right-to-bracket me-2"></i>
            Login

        </button>

    </form>

    <div class="text-center mt-4">

        <small class="text-muted">
            FDMS Administration System
        </small>

    </div>

</div>

</body>
</html>
