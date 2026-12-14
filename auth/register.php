
<?php
session_start();

require_once "../config/db.php";

// Only allow new registrations to create Buyer accounts.
$defaultRole = "bidder";

// Generate CSRF token.
if (
    !isset($_SESSION["csrf_token"]) ||
    !is_string($_SESSION["csrf_token"])
) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// Store registration information between steps.
if (
    !isset($_SESSION["register_data"]) ||
    !is_array($_SESSION["register_data"])
) {
    $_SESSION["register_data"] = [];
}

$error = "";
$currentStep = 1;
$data = $_SESSION["register_data"];

// Safely escape displayed values.
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// Safely retrieve a string from POST.
function getPostString($key) {
    $value = $_POST[$key] ?? "";

    if (!is_string($value)) {
        return null;
    }

    return trim($value);
}

// Validate required registration information before creating an account.
function registrationDataIsComplete($data) {

    $requiredFields = [
        "first_name",
        "last_name",
        "email",
        "mobile_number",
        "region",
        "province",
        "city_municipality",
        "barangay",
        "street",
        "postal_code"
    ];

    foreach ($requiredFields as $field) {
        if (
            !isset($data[$field]) ||
            !is_string($data[$field]) ||
            trim($data[$field]) === ""
        ) {
            return false;
        }
    }

    return true;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    // Validate CSRF token.
    $submittedToken = $_POST["csrf_token"] ?? "";

    if (
        !is_string($submittedToken) ||
        !isset($_SESSION["csrf_token"]) ||
        !is_string($_SESSION["csrf_token"]) ||
        !hash_equals($_SESSION["csrf_token"], $submittedToken)
    ) {

        $error = "Invalid request. Please refresh the page.";

    } else {

        // Validate step number.
        $postedStepValue = $_POST["step"] ?? "1";

        if (
            !is_string($postedStepValue) ||
            !ctype_digit($postedStepValue)
        ) {

            $error = "Invalid registration step. Please refresh the page.";

        } else {

            $postedStep = (int)$postedStepValue;

            if ($postedStep < 1 || $postedStep > 4) {

                $error = "Invalid registration step. Please refresh the page.";

            } else {

                $currentStep = $postedStep;

                // Validate action.
                $action = getPostString("action");

                if ($action === null || !in_array($action, ["next", "back"], true)) {

                    $error = "Invalid registration action.";

                } elseif ($action === "back") {

                    // SAVE CURRENT STEP DATA BEFORE GOING BACK.
                    $fieldsByStep = [
                        1 => ["first_name", "middle_name", "last_name"],
                        2 => ["email", "mobile_number"],
                        3 => [
                            "region",
                            "province",
                            "city_municipality",
                            "barangay",
                            "street",
                            "house_unit_number",
                            "postal_code"
                        ]
                    ];

                    if (isset($fieldsByStep[$currentStep])) {

                        foreach ($fieldsByStep[$currentStep] as $field) {

                            $value = getPostString($field);

                            if ($value !== null) {
                                $_SESSION["register_data"][$field] = $value;
                            }
                        }
                    }

                    if ($currentStep > 1) {
                        $currentStep--;
                    }

                } else {

                    // STEP 1: PERSONAL INFORMATION
                    if ($currentStep === 1) {

                        $firstName = getPostString("first_name");
                        $middleName = getPostString("middle_name");
                        $lastName = getPostString("last_name");

                        if (
                            $firstName === null ||
                            $middleName === null ||
                            $lastName === null
                        ) {

                            $error = "Invalid personal information. Please try again.";

                        } else {

                            $fullName = trim(
                                $firstName . " " .
                                $middleName . " " .
                                $lastName
                            );

                            if ($firstName === "" || $lastName === "") {

                                $error = "First name and last name are required.";

                            } elseif (
                                strlen($firstName) > 50 ||
                                strlen($middleName) > 50 ||
                                strlen($lastName) > 50 ||
                                strlen($fullName) > 100
                            ) {

                                $error = "Please check the length of your name.";

                            } else {

                                $_SESSION["register_data"]["first_name"] = $firstName;
                                $_SESSION["register_data"]["middle_name"] = $middleName;
                                $_SESSION["register_data"]["last_name"] = $lastName;

                                $currentStep = 2;
                            }
                        }
                    }

                    // STEP 2: CONTACT INFORMATION
                    elseif ($currentStep === 2) {

                        $email = getPostString("email");
                        $mobileNumber = getPostString("mobile_number");

                        if ($email === null || $mobileNumber === null) {

                            $error = "Invalid contact information. Please try again.";

                        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

                            $error = "Please enter a valid email address.";

                        } elseif (strlen($email) > 100) {

                            $error = "Email address is too long.";

                        } elseif (
                            !preg_match('/^[0-9+\-\s()]{7,20}$/', $mobileNumber)
                        ) {

                            $error = "Please enter a valid mobile number.";

                        } else {

                            $_SESSION["register_data"]["email"] = $email;
                            $_SESSION["register_data"]["mobile_number"] = $mobileNumber;

                            $currentStep = 3;
                        }
                    }

                    // STEP 3: DELIVERY ADDRESS
                    elseif ($currentStep === 3) {

                        $addressFields = [
                            "region",
                            "province",
                            "city_municipality",
                            "barangay",
                            "street",
                            "house_unit_number",
                            "postal_code"
                        ];

                        $address = [];
                        $invalidAddressInput = false;

                        foreach ($addressFields as $field) {

                            $value = getPostString($field);

                            if ($value === null) {
                                $invalidAddressInput = true;
                                break;
                            }

                            $address[$field] = $value;
                        }

                        if ($invalidAddressInput) {

                            $error = "Invalid address information. Please try again.";

                        } elseif (
                            $address["region"] === "" ||
                            $address["province"] === "" ||
                            $address["city_municipality"] === "" ||
                            $address["barangay"] === "" ||
                            $address["street"] === "" ||
                            $address["postal_code"] === ""
                        ) {

                            $error = "Please complete all required address fields.";

                        } elseif (
                            strlen($address["region"]) > 100 ||
                            strlen($address["province"]) > 100 ||
                            strlen($address["city_municipality"]) > 100 ||
                            strlen($address["barangay"]) > 100 ||
                            strlen($address["street"]) > 150 ||
                            strlen($address["house_unit_number"]) > 100
                        ) {

                            $error = "One or more address fields are too long.";

                        } elseif (
                            !preg_match('/^[0-9]{4,10}$/', $address["postal_code"])
                        ) {

                            $error = "Please enter a valid postal code.";

                        } else {

                            foreach ($address as $field => $value) {
                                $_SESSION["register_data"][$field] = $value;
                            }

                            $currentStep = 4;
                        }
                    }

                    // STEP 4: ACCOUNT DETAILS AND REGISTRATION
                    elseif ($currentStep === 4) {

                        $username = getPostString("username");
                        $password = $_POST["password"] ?? null;
                        $confirmPassword = $_POST["confirm_password"] ?? null;

                        if (
                            $username === null ||
                            !is_string($password) ||
                            !is_string($confirmPassword)
                        ) {

                            $error = "Invalid account information. Please try again.";

                        } elseif (
                            !preg_match('/^[a-zA-Z0-9_]{3,50}$/', $username)
                        ) {

                            $error = "Username must be 3-50 characters and contain only letters, numbers, or underscores.";

                        } elseif (strlen($password) < 8) {

                            $error = "Password must be at least 8 characters.";

                        } elseif (strlen($password) > 72) {

                            $error = "Password must not exceed 72 bytes.";

                        } elseif ($password !== $confirmPassword) {

                            $error = "Passwords do not match.";

                        } else {

                            $data = $_SESSION["register_data"];

                            // Make sure previous registration steps were completed.
                            if (!registrationDataIsComplete($data)) {

                                $error = "Some registration information is missing. Please complete the previous steps again.";

                            } else {

                                $fullName = trim(
                                    $data["first_name"] . " " .
                                    ($data["middle_name"] ?? "") . " " .
                                    $data["last_name"]
                                );

                                $hashedPassword = password_hash(
                                    $password,
                                    PASSWORD_DEFAULT
                                );

                                if ($hashedPassword === false) {

                                    $error = "Unable to secure your password. Please try again.";

                                } else {

                                    try {

                                        // Check existing username or email.
                                        $check = $pdo->prepare(
                                            "SELECT user_id
                                             FROM users
                                             WHERE username = :username
                                                OR email = :email
                                             LIMIT 1"
                                        );

                                        $check->execute([
                                            ":username" => $username,
                                            ":email" => $data["email"]
                                        ]);

                                        if ($check->fetch()) {

                                            $error = "That username or email is already registered.";

                                        } else {

                                            $pdo->beginTransaction();

                                            // CREATE BUYER ACCOUNT.
                                            $insertUser = $pdo->prepare(
                                                "INSERT INTO users (
                                                    full_name,
                                                    first_name,
                                                    middle_name,
                                                    last_name,
                                                    mobile_number,
                                                    username,
                                                    email,
                                                    password,
                                                    role,
                                                    seller_status,
                                                    preferences_completed
                                                ) VALUES (
                                                    :full_name,
                                                    :first_name,
                                                    :middle_name,
                                                    :last_name,
                                                    :mobile_number,
                                                    :username,
                                                    :email,
                                                    :password,
                                                    :role,
                                                    'not_applied',
                                                    0
                                                )"
                                            );

                                            $insertUser->execute([
                                                ":full_name" => $fullName,
                                                ":first_name" => $data["first_name"],
                                                ":middle_name" => $data["middle_name"],
                                                ":last_name" => $data["last_name"],
                                                ":mobile_number" => $data["mobile_number"],
                                                ":username" => $username,
                                                ":email" => $data["email"],
                                                ":password" => $hashedPassword,
                                                ":role" => $defaultRole
                                            ]);

                                            $userId = (int)$pdo->lastInsertId();

                                            // SAVE DEFAULT DELIVERY ADDRESS.
                                            $insertAddress = $pdo->prepare(
                                                "INSERT INTO user_addresses (
                                                    user_id,
                                                    recipient_name,
                                                    mobile_number,
                                                    region,
                                                    province,
                                                    city_municipality,
                                                    barangay,
                                                    street,
                                                    house_unit_number,
                                                    postal_code,
                                                    is_default
                                                ) VALUES (
                                                    :user_id,
                                                    :recipient_name,
                                                    :mobile_number,
                                                    :region,
                                                    :province,
                                                    :city_municipality,
                                                    :barangay,
                                                    :street,
                                                    :house_unit_number,
                                                    :postal_code,
                                                    1
                                                )"
                                            );

                                            $insertAddress->execute([
                                                ":user_id" => $userId,
                                                ":recipient_name" => $fullName,
                                                ":mobile_number" => $data["mobile_number"],
                                                ":region" => $data["region"],
                                                ":province" => $data["province"],
                                                ":city_municipality" => $data["city_municipality"],
                                                ":barangay" => $data["barangay"],
                                                ":street" => $data["street"],
                                                ":house_unit_number" =>
                                                    $data["house_unit_number"] !== ""
                                                        ? $data["house_unit_number"]
                                                        : null,
                                                ":postal_code" => $data["postal_code"]
                                            ]);

                                            // Commit user and address together.
                                            $pdo->commit();

                                            // Regenerate session ID after successful registration.
                                            session_regenerate_id(true);

                                            // Clear temporary registration information.
                                            unset($_SESSION["register_data"]);

                                            // Identify the newly created account
                                            // for the preferred categories page.
                                            $_SESSION["pending_preferences_user_id"] = $userId;

                                            // Generate a new CSRF token.
                                            $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

                                            // Redirect to preferred categories.
                                            header("Location: ../user/preferences.php");
                                            exit;
                                        }

                                    } catch (PDOException $e) {

                                        if ($pdo->inTransaction()) {
                                            $pdo->rollBack();
                                        }

                                        // Duplicate username/email protection.
                                        if ($e->getCode() === "23000") {

                                            $error = "That username or email is already registered.";

                                        } else {

                                            error_log(
                                                "BIDORA registration error: " .
                                                $e->getMessage()
                                            );

                                            $error = "Something went wrong while creating your account. Please try again.";
                                        }
                                    }
                                }
                            }
                        }
                    }
                }

                $data = $_SESSION["register_data"];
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
            max-width: 550px;
            padding: 38px 42px;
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
            width: 55px;
            height: 55px;
            margin: 0 auto 12px;
            border-radius: 50%;
            display: flex;
            justify-content: center;
            align-items: center;
            background: #0b4434;
            color: #e5c777;
            border: 2px solid #c6a04b;
            font-family: Georgia, serif;
            font-size: 25px;
            font-weight: bold;
        }

        .logo {
            color: #0b4434;
            text-align: center;
            font-family: Georgia, serif;
            font-size: 35px;
            font-weight: bold;
            letter-spacing: 4px;
        }

        .brand-line {
            width: 48px;
            height: 2px;
            margin: 10px auto 14px;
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

        .steps {
            display: flex;
            justify-content: space-between;
            margin-bottom: 27px;
            gap: 7px;
        }

        .step {
            flex: 1;
            text-align: center;
            color: #a3aaa4;
            font-size: 11px;
            font-weight: bold;
            padding-bottom: 10px;
            border-bottom: 3px solid #e3e7e1;
        }

        .step.active {
            color: #0b4434;
            border-color: #c6a04b;
        }

        .section-title {
            color: #244b3b;
            font-family: Georgia, serif;
            font-size: 19px;
            margin-bottom: 17px;
        }

        label {
            display: block;
            margin: 15px 0 8px;
            color: #294438;
            font-size: 12px;
            font-weight: bold;
            letter-spacing: 0.4px;
        }

        input,
        select {
            display: block;
            width: 100%;
            min-height: 47px;
            padding: 12px 14px;
            border: 1px solid #d9dfd8;
            border-radius: 9px;
            background: #fff;
            color: #24372f;
            outline: none;
            font-size: 15px;
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        input:focus,
        select:focus {
            border-color: #b28b35;
            box-shadow: 0 0 0 3px rgba(198, 160, 75, 0.14);
        }

        input::placeholder {
            color: #a1aaa3;
        }

        select:disabled {
            background: #f0f2ef;
            color: #8a958d;
            cursor: not-allowed;
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 13px;
        }

        .form-actions {
            display: flex;
            gap: 12px;
            margin-top: 25px;
        }

        button {
            width: 100%;
            min-height: 49px;
            padding: 13px;
            background: linear-gradient(135deg, #0b4434, #126044);
            color: #f8e8b6;
            border: 1px solid #c6a04b;
            border-radius: 9px;
            font-size: 14px;
            font-weight: bold;
            letter-spacing: 0.7px;
            cursor: pointer;
            transition: 0.2s ease;
        }

        button:hover {
            background: linear-gradient(135deg, #126044, #187451);
            box-shadow: 0 6px 18px rgba(11, 68, 52, 0.2);
            transform: translateY(-1px);
        }

        button.secondary {
            background: #fffdf7;
            color: #0b4434;
            border: 1px solid #cbd5cc;
        }

        button.secondary:hover {
            background: #f0f5ef;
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

        .bottom-text {
            text-align: center;
            margin-top: 23px;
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
            margin-top: 18px;
            color: #a2aaa3;
            font-size: 11px;
            letter-spacing: 1.2px;
            text-transform: uppercase;
        }

        .hint {
            color: #87938a;
            font-size: 12px;
            line-height: 1.5;
            margin-top: 7px;
        }

        .location-status {
            background: #f0f5ef;
            border-left: 3px solid #c6a04b;
            padding: 11px 12px;
            border-radius: 5px;
            color: #52685c;
            font-size: 12px;
            line-height: 1.5;
            margin-bottom: 15px;
        }

        .location-status.error-status {
            background: #fff0ed;
            border-left-color: #b94a3b;
            color: #9c4036;
        }

        .address-divider {
            border: 0;
            border-top: 1px solid #e6e9e3;
            margin: 20px 0 15px;
        }

        @media (max-width: 600px) {
            body {
                padding: 14px;
            }

            .register-box {
                padding: 32px 22px;
                border-radius: 14px;
            }

            .logo {
                font-size: 31px;
            }

            .welcome {
                font-size: 21px;
            }

            .form-row {
                grid-template-columns: 1fr;
                gap: 0;
            }

            .step {
                font-size: 9px;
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
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <div class="steps">
        <div class="step <?= $currentStep >= 1 ? "active" : "" ?>">1. PERSONAL</div>
        <div class="step <?= $currentStep >= 2 ? "active" : "" ?>">2. CONTACT</div>
        <div class="step <?= $currentStep >= 3 ? "active" : "" ?>">3. ADDRESS</div>
        <div class="step <?= $currentStep >= 4 ? "active" : "" ?>">4. ACCOUNT</div>
    </div>

    <form method="POST" action="">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= e($_SESSION["csrf_token"]) ?>"
        >

        <input
            type="hidden"
            name="step"
            value="<?= $currentStep ?>"
        >

        <?php if ($currentStep === 1): ?>

            <h3 class="section-title">Personal Information</h3>

            <label for="first_name">FIRST NAME *</label>
            <input
                type="text"
                id="first_name"
                name="first_name"
                maxlength="50"
                autocomplete="given-name"
                value="<?= e($data["first_name"] ?? "") ?>"
                required
            >

            <label for="middle_name">MIDDLE NAME</label>
            <input
                type="text"
                id="middle_name"
                name="middle_name"
                maxlength="50"
                autocomplete="additional-name"
                value="<?= e($data["middle_name"] ?? "") ?>"
                placeholder="Optional"
            >

            <label for="last_name">LAST NAME *</label>
            <input
                type="text"
                id="last_name"
                name="last_name"
                maxlength="50"
                autocomplete="family-name"
                value="<?= e($data["last_name"] ?? "") ?>"
                required
            >

        <?php elseif ($currentStep === 2): ?>

            <h3 class="section-title">Contact Information</h3>

            <label for="email">EMAIL ADDRESS *</label>
            <input
                type="email"
                id="email"
                name="email"
                maxlength="100"
                autocomplete="email"
                value="<?= e($data["email"] ?? "") ?>"
                placeholder="Enter your email address"
                required
            >

            <label for="mobile_number">MOBILE NUMBER *</label>
            <input
                type="tel"
                id="mobile_number"
                name="mobile_number"
                maxlength="20"
                autocomplete="tel"
                value="<?= e($data["mobile_number"] ?? "") ?>"
                placeholder="e.g. 09XXXXXXXXX"
                required
            >

        <?php elseif ($currentStep === 3): ?>

            <h3 class="section-title">Delivery Address</h3>

            <div class="location-status" id="locationStatus" aria-live="polite">
                Loading Philippine location choices...
            </div>

            <label for="regionChoice">REGION *</label>
            <select id="regionChoice" required>
                <option value="">Loading regions...</option>
            </select>
            <input type="hidden" name="region" id="regionValue">

            <label for="provinceChoice">PROVINCE *</label>
            <select id="provinceChoice" required disabled>
                <option value="">Choose a region first</option>
            </select>
            <input type="hidden" name="province" id="provinceValue">

            <label for="cityChoice">CITY / MUNICIPALITY *</label>
            <select id="cityChoice" required disabled>
                <option value="">Choose a province first</option>
            </select>
            <input type="hidden" name="city_municipality" id="cityValue">

            <label for="barangayChoice">BARANGAY *</label>
            <select id="barangayChoice" required disabled>
                <option value="">Choose a city first</option>
            </select>
            <input type="hidden" name="barangay" id="barangayValue">

            <hr class="address-divider">

            <label for="street">STREET *</label>
            <input
                type="text"
                id="street"
                name="street"
                maxlength="150"
                value="<?= e($data["street"] ?? "") ?>"
                placeholder="Enter your street"
                required
            >

            <label for="house_unit_number">HOUSE / UNIT NUMBER</label>
            <input
                type="text"
                id="house_unit_number"
                name="house_unit_number"
                maxlength="100"
                value="<?= e($data["house_unit_number"] ?? "") ?>"
                placeholder="Optional"
            >

            <label for="postal_code">POSTAL CODE *</label>
            <input
                type="text"
                id="postal_code"
                name="postal_code"
                maxlength="10"
                value="<?= e($data["postal_code"] ?? "") ?>"
                placeholder="Enter postal code"
                required
            >

            <p class="hint">
                Select your location from the dropdowns. Each choice
                determines the available choices in the next field.
            </p>

        <?php elseif ($currentStep === 4): ?>

            <h3 class="section-title">Account Details</h3>

            <label for="username">USERNAME *</label>
            <input
                type="text"
                id="username"
                name="username"
                minlength="3"
                maxlength="50"
                autocomplete="username"
                placeholder="Choose a unique username"
                required
            >

            <p class="hint">
                Use 3-50 characters. Letters, numbers, and underscores only.
            </p>

            <label for="password">PASSWORD *</label>
            <input
                type="password"
                id="password"
                name="password"
                minlength="8"
                autocomplete="new-password"
                placeholder="At least 8 characters"
                required
            >

            <label for="confirm_password">CONFIRM PASSWORD *</label>
            <input
                type="password"
                id="confirm_password"
                name="confirm_password"
                minlength="8"
                autocomplete="new-password"
                placeholder="Re-enter your password"
                required
            >

            <p class="hint">
                Your account will automatically be registered as a Buyer.
                You can apply to become a Seller later.
            </p>

        <?php endif; ?>

        <div class="form-actions">

            <?php if ($currentStep > 1): ?>

                <button
                    type="submit"
                    name="action"
                    value="back"
                    class="secondary"
                    formnovalidate
                >
                    BACK
                </button>

            <?php endif; ?>

            <button
                type="submit"
                name="action"
                value="next"
            >
                <?= $currentStep === 4 ? "CREATE ACCOUNT" : "CONTINUE" ?>
            </button>

        </div>

    </form>

    <p class="bottom-text">
        Already have an account?
        <a href="login.php">Login here</a>
    </p>

    <p class="footer-note">
        The Art of Bidding
    </p>

</div>

<?php if ($currentStep === 3): ?>

<script>
document.addEventListener("DOMContentLoaded", function () {

    const API_BASE = "https://psgc.billyjamesramos.com/api/v1";

    const regionChoice = document.getElementById("regionChoice");
    const provinceChoice = document.getElementById("provinceChoice");
    const cityChoice = document.getElementById("cityChoice");
    const barangayChoice = document.getElementById("barangayChoice");

    const regionValue = document.getElementById("regionValue");
    const provinceValue = document.getElementById("provinceValue");
    const cityValue = document.getElementById("cityValue");
    const barangayValue = document.getElementById("barangayValue");

    const statusBox = document.getElementById("locationStatus");

    let independentCities = [];
    let requestNumber = 0;

    function setStatus(message, isError = false) {
        statusBox.textContent = message;
        statusBox.classList.toggle("error-status", isError);
    }

    function resetSelect(select, message) {
        select.innerHTML = "";

        const option = document.createElement("option");
        option.value = "";
        option.textContent = message;

        select.appendChild(option);
        select.disabled = true;
    }

    function addOptions(select, records, placeholder) {
        select.innerHTML = "";

        const firstOption = document.createElement("option");
        firstOption.value = "";
        firstOption.textContent = placeholder;

        select.appendChild(firstOption);

        records.forEach(function (record) {
            const option = document.createElement("option");

            option.value = record.code;
            option.textContent = record.name;

            if (record.independent) {
                option.dataset.independent = "true";
            }

            select.appendChild(option);
        });

        select.disabled = records.length === 0;
    }

    async function getLocationData(endpoint) {
        const response = await fetch(API_BASE + endpoint);

        if (!response.ok) {
            throw new Error("Location service unavailable.");
        }

        const result = await response.json();

        if (!result || !Array.isArray(result.data)) {
            throw new Error("Invalid location data.");
        }

        return result.data;
    }

    function resetProvinceAndBelow() {
        resetSelect(provinceChoice, "Choose a region first");
        resetSelect(cityChoice, "Choose a province first");
        resetSelect(barangayChoice, "Choose a city first");

        provinceValue.value = "";
        cityValue.value = "";
        barangayValue.value = "";

        independentCities = [];
    }

    function resetCityAndBelow() {
        resetSelect(cityChoice, "Choose a province first");
        resetSelect(barangayChoice, "Choose a city first");

        cityValue.value = "";
        barangayValue.value = "";
    }

    function resetBarangay() {
        resetSelect(barangayChoice, "Choose a city first");
        barangayValue.value = "";
    }

    // LOAD REGIONS.
    async function loadRegions() {
        try {
            setStatus("Loading Philippine regions...");

            const regions = await getLocationData("/regions");

            addOptions(
                regionChoice,
                regions,
                "Select your region"
            );

            setStatus("Select your region to continue.");

        } catch (error) {

            resetSelect(regionChoice, "Unable to load regions");

            setStatus(
                "Unable to load location choices. Check your internet connection and refresh the page.",
                true
            );
        }
    }

    // LOAD PROVINCES AND INDEPENDENT CITIES.
    async function loadRegionLocations(regionCode) {
        const thisRequest = ++requestNumber;

        resetProvinceAndBelow();

        try {
            setStatus("Loading provinces and independent cities...");

            const results = await Promise.all([
                getLocationData(
                    "/regions/" + encodeURIComponent(regionCode) + "/provinces"
                ),

                getLocationData(
                    "/regions/" + encodeURIComponent(regionCode) +
                    "/cities-municipalities?province=none"
                )
            ]);

            if (thisRequest !== requestNumber) return;

            const provinces = results[0];

            independentCities = results[1].map(function (city) {
                return {
                    code: city.code,
                    name: city.name,
                    independent: true
                };
            });

            // Regions without regular provinces.
            if (provinces.length === 0) {

                addOptions(
                    provinceChoice,
                    [{
                        code: "none",
                        name: "Not applicable (no province)"
                    }],
                    "Select province"
                );

                provinceChoice.value = "none";
                provinceChoice.disabled = true;

                provinceValue.value = "Not applicable (no province)";

                addOptions(
                    cityChoice,
                    independentCities,
                    "Select your city"
                );

                setStatus(
                    "This region has no provinces. Choose your city directly."
                );

            } else {

                const provinceOptions = provinces.map(function (province) {
                    return {
                        code: province.code,
                        name: province.name
                    };
                });

                provinceOptions.push({
                    code: "independent",
                    name: "Independent city (not under a province)"
                });

                addOptions(
                    provinceChoice,
                    provinceOptions,
                    "Select your province"
                );

                setStatus(
                    "Choose your province. Independent cities are also available."
                );
            }

        } catch (error) {

            if (thisRequest !== requestNumber) return;

            resetProvinceAndBelow();

            setStatus(
                "Unable to load provinces. Please refresh and try again.",
                true
            );
        }
    }

    // LOAD CITIES OF A PROVINCE.
    async function loadCitiesForProvince(provinceCode) {
        const thisRequest = ++requestNumber;

        resetCityAndBelow();

        try {
            setStatus("Loading cities and municipalities...");

            const provinceCities = await getLocationData(
                "/provinces/" + encodeURIComponent(provinceCode) +
                "/cities-municipalities"
            );

            if (thisRequest !== requestNumber) return;

            const combinedCities = provinceCities.map(function (city) {
                return {
                    code: city.code,
                    name: city.name,
                    independent: false
                };
            });

            independentCities.forEach(function (city) {

                const alreadyIncluded = combinedCities.some(function (item) {
                    return item.code === city.code;
                });

                if (!alreadyIncluded) {
                    combinedCities.push(city);
                }
            });

            combinedCities.sort(function (a, b) {
                return a.name.localeCompare(b.name);
            });

            addOptions(
                cityChoice,
                combinedCities,
                "Select your city or municipality"
            );

            setStatus(
                "Choose your city or municipality. Independent cities are included in this list."
            );

        } catch (error) {

            if (thisRequest !== requestNumber) return;

            resetCityAndBelow();

            setStatus(
                "Unable to load cities. Please try selecting your province again.",
                true
            );
        }
    }

    // LOAD INDEPENDENT CITIES.
    function loadIndependentCities() {
        resetCityAndBelow();

        addOptions(
            cityChoice,
            independentCities,
            "Select your independent city"
        );

        setStatus("Choose your independent city.");
    }

    // LOAD BARANGAYS.
    async function loadBarangays(cityCode) {
        const thisRequest = ++requestNumber;

        resetBarangay();

        try {
            setStatus("Loading barangays...");

            const barangays = await getLocationData(
                "/cities-municipalities/" +
                encodeURIComponent(cityCode) +
                "/barangays?limit=1000"
            );

            if (thisRequest !== requestNumber) return;

            addOptions(
                barangayChoice,
                barangays,
                "Select your barangay"
            );

            setStatus(
                "Choose the barangay belonging to your selected city."
            );

        } catch (error) {

            if (thisRequest !== requestNumber) return;

            resetBarangay();

            setStatus(
                "Unable to load barangays. Please try selecting your city again.",
                true
            );
        }
    }

    // REGION SELECTED.
    regionChoice.addEventListener("change", function () {

        const selectedOption =
            regionChoice.options[regionChoice.selectedIndex];

        regionValue.value = regionChoice.value
            ? selectedOption.textContent
            : "";

        if (!regionChoice.value) {
            resetProvinceAndBelow();
            return;
        }

        loadRegionLocations(regionChoice.value);
    });

    // PROVINCE SELECTED.
    provinceChoice.addEventListener("change", function () {

        const selectedOption =
            provinceChoice.options[provinceChoice.selectedIndex];

        resetCityAndBelow();

        if (!provinceChoice.value) {
            provinceValue.value = "";
            return;
        }

        if (provinceChoice.value === "none") {
            provinceValue.value = "Not applicable (no province)";

            addOptions(
                cityChoice,
                independentCities,
                "Select your city"
            );

            return;
        }

        if (provinceChoice.value === "independent") {
            provinceValue.value =
                "Independent city (not part of a province)";

            loadIndependentCities();
            return;
        }

        provinceValue.value = selectedOption.textContent;

        loadCitiesForProvince(provinceChoice.value);
    });

    // CITY SELECTED.
    cityChoice.addEventListener("change", function () {

        const selectedOption =
            cityChoice.options[cityChoice.selectedIndex];

        if (!cityChoice.value) {
            cityValue.value = "";
            resetBarangay();
            return;
        }

        const isIndependent =
            selectedOption.dataset.independent === "true";

        cityValue.value = selectedOption.textContent;

        if (isIndependent && provinceChoice.value !== "none") {
            provinceChoice.value = "independent";

            provinceValue.value =
                "Independent city (not part of a province)";
        }

        loadBarangays(cityChoice.value);
    });

    // BARANGAY SELECTED.
    barangayChoice.addEventListener("change", function () {

        const selectedOption =
            barangayChoice.options[barangayChoice.selectedIndex];

        barangayValue.value = barangayChoice.value
            ? selectedOption.textContent
            : "";
    });

    loadRegions();

});
</script>

<?php endif; ?>

</body>
</html>
