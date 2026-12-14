
<?php
session_start();

require_once "../config/db.php";

// Accepted account roles.
$allowedRoles = ["admin", "seller", "bidder"];

// Redirect users who already have a valid login session.
if (isset($_SESSION["user_id"])) {

    $userId = filter_var($_SESSION["user_id"], FILTER_VALIDATE_INT);
    $role = $_SESSION["role"] ?? "";

    if ($userId !== false && $userId > 0 && in_array($role, $allowedRoles, true)) {

        if ($role === "admin") {
            header("Location: ../admin/dashboard.php");
        } elseif ($role === "seller") {
            header("Location: ../user/seller_dashboard.php");
        } else {
            header("Location: ../user/bidder_dashboard.php");
        }

        exit;
    }

    // Clear an incomplete or invalid login session.
    $_SESSION = [];
    session_regenerate_id(true);
}

// Generate CSRF token.
if (
    !isset($_SESSION["csrf_token"]) ||
    !is_string($_SESSION["csrf_token"])
) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$error = "";
$loginValue = "";

// Basic session-based login attempt protection.
$maxAttempts = 5;
$cooldownSeconds = 60;

$_SESSION["login_attempts"] = $_SESSION["login_attempts"] ?? 0;
$_SESSION["login_blocked_until"] = $_SESSION["login_blocked_until"] ?? 0;

if (!is_int($_SESSION["login_attempts"])) {
    $_SESSION["login_attempts"] = 0;
}

if (!is_numeric($_SESSION["login_blocked_until"])) {
    $_SESSION["login_blocked_until"] = 0;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    // Check whether the login attempt is temporarily blocked.
    $currentTime = time();

    if ($_SESSION["login_blocked_until"] > $currentTime) {

        $remaining = $_SESSION["login_blocked_until"] - $currentTime;

        $error = "Too many unsuccessful login attempts. Please try again in "
               . $remaining . " seconds.";

    } else {

        // Clear an expired cooldown.
        if ($_SESSION["login_blocked_until"] <= $currentTime) {
            $_SESSION["login_blocked_until"] = 0;
        }

        // Validate submitted CSRF token safely.
        $submittedToken = $_POST["csrf_token"] ?? "";

        if (
            !is_string($submittedToken) ||
            !isset($_SESSION["csrf_token"]) ||
            !is_string($_SESSION["csrf_token"]) ||
            !hash_equals($_SESSION["csrf_token"], $submittedToken)
        ) {

            $error = "Invalid request. Please refresh the page.";

        } else {

            // Validate input types.
            $submittedLogin = $_POST["login"] ?? "";
            $submittedPassword = $_POST["password"] ?? "";

            if (
                !is_string($submittedLogin) ||
                !is_string($submittedPassword)
            ) {

                $error = "Invalid login information. Please try again.";

            } else {

                $loginValue = trim($submittedLogin);
                $password = $submittedPassword;

                if ($loginValue === "" || $password === "") {

                    $error = "Please enter your username or email and password.";

                } else {

                    try {

                        $stmt = $pdo->prepare(
                            "SELECT
                                user_id,
                                full_name,
                                username,
                                email,
                                password,
                                role
                             FROM users
                             WHERE username = :username
                                OR email = :email
                             LIMIT 1"
                        );

                        $stmt->execute([
                            ":username" => $loginValue,
                            ":email" => $loginValue
                        ]);

                        $user = $stmt->fetch();

                        if (
                            $user &&
                            password_verify($password, $user["password"])
                        ) {

                            // Accept only recognized account roles.
                            if (!in_array($user["role"], $allowedRoles, true)) {

                                $error = "This account has an invalid role.";

                            } else {

                                // Regenerate session ID after successful login.
                                session_regenerate_id(true);

                                // Save account information.
                                $_SESSION["user_id"] = $user["user_id"];
                                $_SESSION["full_name"] = $user["full_name"];
                                $_SESSION["username"] = $user["username"];
                                $_SESSION["role"] = $user["role"];

                                // Reset unsuccessful login attempts.
                                unset(
                                    $_SESSION["login_attempts"],
                                    $_SESSION["login_blocked_until"]
                                );

                                // Generate a new CSRF token.
                                $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

                                // Redirect according to account role.
                                if ($user["role"] === "admin") {
                                    header("Location: ../admin/dashboard.php");
                                } elseif ($user["role"] === "seller") {
                                    header("Location: ../user/seller_dashboard.php");
                                } else {
                                    header("Location: ../user/bidder_dashboard.php");
                                }

                                exit;
                            }

                        } else {

                            // Count unsuccessful login attempts.
                            $_SESSION["login_attempts"]++;

                            if ($_SESSION["login_attempts"] >= $maxAttempts) {

                                $_SESSION["login_blocked_until"] =
                                    time() + $cooldownSeconds;

                                $_SESSION["login_attempts"] = 0;

                                $error = "Too many unsuccessful login attempts. "
                                       . "Please wait 60 seconds before trying again.";

                            } else {

                                $remainingAttempts =
                                    $maxAttempts - $_SESSION["login_attempts"];

                                $error = "Incorrect username/email or password. "
                                       . $remainingAttempts
                                       . " attempt(s) remaining.";
                            }
                        }

                    } catch (PDOException $e) {

                        // Record technical details in the server error log.
                        error_log("BIDORA login database error: " . $e->getMessage());

                        $error = "Unable to log in right now. Please try again.";
                    }
                }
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

    <title>BIDORA | Login</title>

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

        .login-box {
            background: #fffdf7;
            width: 100%;
            max-width: 450px;
            padding: 45px 42px;
            border-radius: 18px;
            border: 1px solid rgba(212, 175, 55, 0.65);
            box-shadow: 0 22px 65px rgba(0, 0, 0, 0.28);
            position: relative;
            overflow: hidden;
        }

        .login-box::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 6px;
            background: linear-gradient(90deg, #b28b35, #ead28a, #b28b35);
        }

        .brand-mark {
            width: 66px;
            height: 66px;
            margin: 0 auto 17px;
            border-radius: 50%;
            display: flex;
            justify-content: center;
            align-items: center;
            background: #0b4434;
            color: #e5c777;
            border: 2px solid #c6a04b;
            font-family: Georgia, serif;
            font-size: 30px;
            font-weight: bold;
            box-shadow: 0 5px 18px rgba(11, 68, 52, 0.18);
        }

        .logo {
            color: #0b4434;
            text-align: center;
            font-family: Georgia, serif;
            font-size: 37px;
            font-weight: bold;
            letter-spacing: 4px;
        }

        .brand-line {
            width: 48px;
            height: 2px;
            margin: 12px auto 15px;
            background: #c6a04b;
        }

        .subtitle {
            text-align: center;
            color: #718078;
            margin-bottom: 30px;
            line-height: 1.6;
            font-size: 14px;
        }

        .welcome {
            color: #244b3b;
            text-align: center;
            font-family: Georgia, serif;
            font-size: 23px;
            margin-bottom: 7px;
        }

        label {
            display: block;
            margin: 19px 0 8px;
            color: #294438;
            font-size: 13px;
            font-weight: bold;
            letter-spacing: 0.3px;
        }

        input {
            display: block;
            width: 100%;
            min-height: 49px;
            padding: 13px 15px;
            border: 1px solid #d9dfd8;
            border-radius: 9px;
            background: #ffffff;
            color: #24372f;
            outline: none;
            font-size: 15px;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        input:focus {
            border-color: #b28b35;
            box-shadow: 0 0 0 3px rgba(198, 160, 75, 0.14);
        }

        input::placeholder {
            color: #a1aaa3;
        }

        button {
            width: 100%;
            min-height: 50px;
            padding: 14px;
            margin-top: 27px;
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

        .error {
            background: #fff0ed;
            color: #a33c32;
            border: 1px solid #edc4bd;
            padding: 13px;
            border-radius: 8px;
            margin-bottom: 17px;
            font-size: 14px;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        .bottom-text {
            text-align: center;
            margin-top: 26px;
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
            margin-top: 23px;
            color: #a2aaa3;
            font-size: 11px;
            letter-spacing: 1.2px;
            text-transform: uppercase;
        }

        @media (min-width: 768px) and (max-width: 1024px) {
            .login-box {
                max-width: 480px;
                padding: 48px;
            }

            .logo {
                font-size: 40px;
            }
        }

        @media (max-width: 600px) {
            body {
                padding: 16px;
            }

            .login-box {
                max-width: 100%;
                padding: 36px 24px;
                border-radius: 14px;
            }

            .brand-mark {
                width: 58px;
                height: 58px;
                font-size: 26px;
            }

            .logo {
                font-size: 32px;
            }

            .welcome {
                font-size: 21px;
            }

            .subtitle {
                font-size: 13px;
                margin-bottom: 25px;
            }

            .bottom-text {
                font-size: 13px;
            }
        }

        @media (max-width: 360px) {
            body {
                padding: 10px;
            }

            .login-box {
                padding: 30px 18px;
            }

            .logo {
                font-size: 28px;
            }
        }
    </style>
</head>

<body>

    <div class="login-box">

        <div class="brand-mark">B</div>

        <div class="logo">BIDORA</div>
        <div class="brand-line"></div>

        <h2 class="welcome">Welcome Back</h2>

        <p class="subtitle">
            Sign in to discover exclusive auctions and<br>
            exciting bidding opportunities.
        </p>

        <?php if ($error !== ""): ?>
            <div class="error">
                <?= htmlspecialchars($error, ENT_QUOTES, "UTF-8") ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, "UTF-8") ?>"
            >

            <label for="login">USERNAME OR EMAIL</label>

            <input
                type="text"
                id="login"
                name="login"
                placeholder="Enter your username or email"
                autocomplete="username"
                value="<?= htmlspecialchars($loginValue, ENT_QUOTES, "UTF-8") ?>"
                required
            >

            <label for="password">PASSWORD</label>

            <input
                type="password"
                id="password"
                name="password"
                placeholder="Enter your password"
                autocomplete="current-password"
                required
            >

            <button type="submit">SIGN IN</button>

        </form>

        <p class="bottom-text">
            Don't have an account?
            <a href="register.php">Create an account</a>
        </p>

        <p class="footer-note">
            The Art of Bidding
        </p>

    </div>

</body>
</html>
