
<?php
session_start();

require_once "../config/db.php";

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$error = "";
$success = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals($_SESSION["csrf_token"], $_POST["csrf_token"])
    ) {
        $error = "Invalid request. Please refresh the page.";
    } else {

        $full_name = trim($_POST["full_name"] ?? "");
        $username = trim($_POST["username"] ?? "");
        $email = trim($_POST["email"] ?? "");
        $password = $_POST["password"] ?? "";
        $confirm_password = $_POST["confirm_password"] ?? "";
        $role = $_POST["role"] ?? "";

        if (
            $full_name === "" ||
            $username === "" ||
            $email === "" ||
            $password === "" ||
            $confirm_password === "" ||
            $role === ""
        ) {
            $error = "Please complete all fields.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "Please enter a valid email address.";
        } elseif (!preg_match("/^[a-zA-Z0-9_]{3,50}$/", $username)) {
            $error = "Username must be 3-50 characters and contain only letters, numbers, or underscores.";
        } elseif (strlen($password) < 8) {
            $error = "Password must be at least 8 characters.";
        } elseif ($password !== $confirm_password) {
            $error = "Passwords do not match.";
        } elseif (!in_array($role, ["seller", "bidder"], true)) {
            $error = "Please select a valid account type.";
        } else {

            try {
                $check = $pdo->prepare(
                    "SELECT user_id FROM users
                     WHERE username = :username OR email = :email"
                );

                $check->execute([
                    ":username" => $username,
                    ":email" => $email
                ]);

                if ($check->fetch()) {
                    $error = "That username or email is already registered.";
                } else {

                    $hashed_password = password_hash(
                        $password,
                        PASSWORD_DEFAULT
                    );

                    $insert = $pdo->prepare(
                        "INSERT INTO users
                        (full_name, username, email, password, role)
                        VALUES
                        (:full_name, :username, :email, :password, :role)"
                    );

                    $insert->execute([
                        ":full_name" => $full_name,
                        ":username" => $username,
                        ":email" => $email,
                        ":password" => $hashed_password,
                        ":role" => $role
                    ]);

                    $success = "Your BIDORA account has been created successfully!";
                    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
                }

            } catch (PDOException $e) {
                $error = "Something went wrong while creating your account. Please try again.";
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>BIDORA | Create Account</title>

    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            min-height: 100vh;
            min-height: 100dvh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 24px;
            background:
                radial-gradient(circle at top left, rgba(198, 160, 75, 0.13), transparent 35%),
                linear-gradient(135deg, #062d24, #0b4434 55%, #06291f);
            color: #24372f;
            font-family: Arial, sans-serif;
        }

        .register-box {
            background: #fffdf7;
            width: 100%;
            max-width: 500px;
            padding: 40px 42px;
            border-radius: 18px;
            border: 1px solid rgba(212, 175, 55, 0.65);
            box-shadow: 0 22px 65px rgba(0, 0, 0, 0.28);
            position: relative;
            overflow: hidden;
        }

        .register-box::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 6px;
            background: linear-gradient(90deg, #b28b35, #ead28a, #b28b35);
        }

        .brand-mark {
            width: 58px;
            height: 58px;
            margin: 0 auto 13px;
            border-radius: 50%;
            display: flex;
            justify-content: center;
            align-items: center;
            background: #0b4434;
            color: #e5c777;
            border: 2px solid #c6a04b;
            font-family: Georgia, serif;
            font-size: 26px;
            font-weight: bold;
            box-shadow: 0 5px 18px rgba(11, 68, 52, 0.18);
        }

        .logo {
            color: #0b4434;
            text-align: center;
            font-family: Georgia, serif;
            font-size: 36px;
            font-weight: bold;
            letter-spacing: 4px;
        }

        .brand-line {
            width: 48px;
            height: 2px;
            margin: 11px auto 14px;
            background: #c6a04b;
        }

        .welcome {
            color: #244b3b;
            text-align: center;
            font-family: Georgia, serif;
            font-size: 23px;
            margin-bottom: 7px;
        }

        .subtitle {
            text-align: center;
            color: #718078;
            margin-bottom: 23px;
            font-size: 14px;
            line-height: 1.6;
        }

        label {
            display: block;
            margin: 15px 0 8px;
            color: #294438;
            font-size: 13px;
            font-weight: bold;
            letter-spacing: 0.3px;
        }

        input,
        select {
            display: block;
            width: 100%;
            min-height: 47px;
            padding: 12px 14px;
            border: 1px solid #d9dfd8;
            border-radius: 9px;
            background: #ffffff;
            color: #24372f;
            outline: none;
            font-size: 15px;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        input:focus,
        select:focus {
            border-color: #b28b35;
            box-shadow: 0 0 0 3px rgba(198, 160, 75, 0.14);
        }

        input::placeholder {
            color: #a1aaa3;
        }

        select {
            cursor: pointer;
        }

        button {
            width: 100%;
            min-height: 50px;
            padding: 14px;
            margin-top: 25px;
            background: linear-gradient(135deg, #0b4434, #126044);
            color: #f8e8b6;
            border: 1px solid #c6a04b;
            border-radius: 9px;
            font-size: 15px;
            font-weight: bold;
            letter-spacing: 1px;
            cursor: pointer;
            transition: background 0.2s ease, transform 0.2s ease, box-shadow 0.2s ease;
        }

        button:hover {
            background: linear-gradient(135deg, #126044, #187451);
            box-shadow: 0 6px 18px rgba(11, 68, 52, 0.2);
            transform: translateY(-1px);
        }

        button:active {
            transform: translateY(0);
        }

        button:focus-visible,
        a:focus-visible {
            outline: 3px solid #c6a04b;
            outline-offset: 3px;
        }

        .message {
            padding: 13px;
            border-radius: 8px;
            margin-bottom: 16px;
            font-size: 14px;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        .error {
            background: #fff0ed;
            color: #a33c32;
            border: 1px solid #edc4bd;
        }

        .success {
            background: #edf7ef;
            color: #245c3c;
            border: 1px solid #c6dfcb;
        }

        .success p {
            margin-top: 12px;
        }

        .bottom-text {
            text-align: center;
            margin-top: 24px;
            color: #78857d;
            font-size: 14px;
            line-height: 1.7;
        }

        a {
            color: #a27b2d;
            text-decoration: none;
            font-weight: bold;
        }

        a:hover {
            color: #0b4434;
            text-decoration: underline;
        }

        .footer-note {
            text-align: center;
            margin-top: 19px;
            color: #a2aaa3;
            font-size: 11px;
            letter-spacing: 1.2px;
            text-transform: uppercase;
        }

        @media (min-width: 768px) and (max-width: 1024px) {
            .register-box {
                max-width: 530px;
                padding: 44px;
            }

            .logo {
                font-size: 39px;
            }
        }

        @media (max-width: 600px) {
            body {
                padding: 16px;
                align-items: flex-start;
            }

            .register-box {
                max-width: 100%;
                padding: 34px 23px;
                border-radius: 14px;
                margin: auto 0;
            }

            .brand-mark {
                width: 53px;
                height: 53px;
                font-size: 24px;
            }

            .logo {
                font-size: 31px;
            }

            .welcome {
                font-size: 21px;
            }

            .subtitle {
                font-size: 13px;
                margin-bottom: 19px;
            }

            label {
                font-size: 12px;
            }

            .bottom-text {
                font-size: 13px;
            }
        }

        @media (max-width: 360px) {
            body {
                padding: 10px;
            }

            .register-box {
                padding: 28px 17px;
            }

            .logo {
                font-size: 28px;
            }
        }
    </style>
</head>

<body>

    <div class="register-box">

        <div class="brand-mark">B</div>

        <div class="logo">BIDORA</div>
        <div class="brand-line"></div>

        <h2 class="welcome">Create Your Account</h2>

        <p class="subtitle">
            Join BIDORA and discover a world of exciting auctions.
        </p>

        <?php if ($error !== ""): ?>
            <div class="message error">
                <?= htmlspecialchars($error, ENT_QUOTES, "UTF-8") ?>
            </div>
        <?php endif; ?>

        <?php if ($success !== ""): ?>
            <div class="message success">
                <?= htmlspecialchars($success, ENT_QUOTES, "UTF-8") ?>
                <p>
                    <a href="login.php">Continue to Login</a>
                </p>
            </div>
        <?php endif; ?>

        <form method="POST" action="">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, "UTF-8") ?>"
            >

            <label for="full_name">FULL NAME</label>
            <input
                type="text"
                id="full_name"
                name="full_name"
                placeholder="Enter your full name"
                maxlength="100"
                autocomplete="name"
                required
            >

            <label for="username">USERNAME</label>
            <input
                type="text"
                id="username"
                name="username"
                placeholder="Choose a username"
                minlength="3"
                maxlength="50"
                autocomplete="username"
                required
            >

            <label for="email">EMAIL ADDRESS</label>
            <input
                type="email"
                id="email"
                name="email"
                placeholder="Enter your email"
                maxlength="100"
                autocomplete="email"
                required
            >

            <label for="password">PASSWORD</label>
            <input
                type="password"
                id="password"
                name="password"
                placeholder="At least 8 characters"
                minlength="8"
                autocomplete="new-password"
                required
            >

            <label for="confirm_password">CONFIRM PASSWORD</label>
            <input
                type="password"
                id="confirm_password"
                name="confirm_password"
                placeholder="Re-enter your password"
                minlength="8"
                autocomplete="new-password"
                required
            >

            <label for="role">ACCOUNT TYPE</label>
            <select id="role" name="role" required>
                <option value="">Select account type</option>
                <option value="seller">Seller</option>
                <option value="bidder">Bidder</option>
            </select>

            <button type="submit">CREATE ACCOUNT</button>

        </form>

        <p class="bottom-text">
            Already have an account?
            <a href="login.php">Login here</a>
        </p>

        <p class="footer-note">
            The Art of Bidding
        </p>

    </div>

</body>
</html>
