
<?php
session_start();

require_once "../config/db.php";

if (
    !isset($_SESSION["user_id"]) ||
    !in_array($_SESSION["role"] ?? "", ["bidder", "seller"], true)
) {
    header("Location: ../auth/login.php");
    exit;
}

$userId = (int) $_SESSION["user_id"];

function escape($value) {
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$message = $_SESSION["settings_message"] ?? "";
$messageType = $_SESSION["settings_message_type"] ?? "";
unset($_SESSION["settings_message"], $_SESSION["settings_message_type"]);

function redirectSettings() {
    header("Location: settings.php");
    exit;
}

// --------------------------------------------------
// LOAD CATEGORIES
// --------------------------------------------------

$categoryStmt = $pdo->query("
    SELECT category_id, category_name, icon_name
    FROM categories
    ORDER BY category_name ASC
");

$categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);

$validCategoryIds = array_map(
    "intval",
    array_column($categories, "category_id")
);

// --------------------------------------------------
// HANDLE FORM SUBMISSIONS
// --------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals($_SESSION["csrf_token"], $_POST["csrf_token"])
    ) {
        die("Invalid request. Please refresh the page and try again.");
    }

    $action = $_POST["action"] ?? "";

    // ----------------------------------------------
    // APPLY TO BECOME A SELLER
    // ----------------------------------------------

    if ($action === "apply_seller") {

        try {
            $pdo->beginTransaction();

            $checkUser = $pdo->prepare("
                SELECT seller_status, role
                FROM users
                WHERE user_id = :user_id
                FOR UPDATE
            ");

            $checkUser->execute([":user_id" => $userId]);
            $currentUser = $checkUser->fetch(PDO::FETCH_ASSOC);

            if (!$currentUser) {
                throw new Exception("Your account could not be found.");
            }

            $currentStatus = $currentUser["seller_status"] ?? "not_applied";

            if ($currentStatus === "approved") {
                throw new Exception("Your seller application has already been approved.");
            }

            if ($currentStatus === "pending") {
                throw new Exception("Your seller application is already waiting for review.");
            }

            $pendingCheck = $pdo->prepare("
                SELECT application_id
                FROM seller_applications
                WHERE user_id = :user_id
                AND status = 'pending'
                ORDER BY application_id DESC
                LIMIT 1
            ");

            $pendingCheck->execute([":user_id" => $userId]);

            if ($pendingCheck->fetch()) {
                throw new Exception("You already have a pending seller application.");
            }

            $applicationStmt = $pdo->prepare("
                INSERT INTO seller_applications (
                    user_id,
                    status,
                    submitted_at
                ) VALUES (
                    :user_id,
                    'pending',
                    NOW()
                )
            ");

            $applicationStmt->execute([
                ":user_id" => $userId
            ]);

            $updateStatus = $pdo->prepare("
                UPDATE users
                SET seller_status = 'pending'
                WHERE user_id = :user_id
            ");

            $updateStatus->execute([
                ":user_id" => $userId
            ]);

            $pdo->commit();

            $_SESSION["settings_message"] =
                "Your seller application has been submitted. Please wait for administrator approval.";

            $_SESSION["settings_message_type"] = "success";

            redirectSettings();

        } catch (PDOException $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log("BIDORA Seller Application Database Error: " . $e->getMessage());

            $_SESSION["settings_message"] =
                "Unable to submit your application right now. Please try again.";

            $_SESSION["settings_message_type"] = "error";

            redirectSettings();

        } catch (Exception $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $_SESSION["settings_message"] = $e->getMessage();
            $_SESSION["settings_message_type"] = "error";

            redirectSettings();
        }
    }

    // ----------------------------------------------
    // SAVE ACCOUNT SETTINGS
    // ----------------------------------------------

    if ($action === "save_settings") {

        try {
            $firstName = trim($_POST["first_name"] ?? "");
            $middleName = trim($_POST["middle_name"] ?? "");
            $lastName = trim($_POST["last_name"] ?? "");
            $email = trim($_POST["email"] ?? "");
            $mobile = trim($_POST["mobile_number"] ?? "");

            // These values are now readable location names.
            $region = trim($_POST["region"] ?? "");
            $province = trim($_POST["province"] ?? "");
            $city = trim($_POST["city_municipality"] ?? "");
            $barangay = trim($_POST["barangay"] ?? "");

            $street = trim($_POST["street"] ?? "");
            $houseUnit = trim($_POST["house_unit_number"] ?? "");
            $postalCode = trim($_POST["postal_code"] ?? "");

            $newPassword = $_POST["new_password"] ?? "";
            $confirmPassword = $_POST["confirm_password"] ?? "";

            $selectedCategories = $_POST["categories"] ?? [];

            if (
                $firstName === "" ||
                $lastName === "" ||
                $email === "" ||
                $mobile === ""
            ) {
                throw new Exception(
                    "Please complete your required personal and contact information."
                );
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception("Please enter a valid email address.");
            }

            if (
                $region === "" ||
                $province === "" ||
                $city === "" ||
                $barangay === "" ||
                $street === "" ||
                $postalCode === ""
            ) {
                throw new Exception("Please complete all required address fields.");
            }

            $emailCheck = $pdo->prepare("
                SELECT user_id
                FROM users
                WHERE email = :email
                AND user_id != :current_user
                LIMIT 1
            ");

            $emailCheck->execute([
                ":email" => $email,
                ":current_user" => $userId
            ]);

            if ($emailCheck->fetch()) {
                throw new Exception(
                    "That email address is already being used by another account."
                );
            }

            if ($newPassword !== "") {

                if (strlen($newPassword) < 8) {
                    throw new Exception(
                        "Your new password must contain at least 8 characters."
                    );
                }

                if ($newPassword !== $confirmPassword) {
                    throw new Exception(
                        "Your new password and confirmation do not match."
                    );
                }
            }

            if (!is_array($selectedCategories)) {
                throw new Exception("Invalid category selection.");
            }

            $selectedCategories = array_unique(
                array_map("intval", $selectedCategories)
            );

            foreach ($selectedCategories as $categoryId) {
                if (!in_array($categoryId, $validCategoryIds, true)) {
                    throw new Exception("One or more selected categories are invalid.");
                }
            }

            $fullName = trim(
                $firstName . " " .
                ($middleName !== "" ? $middleName . " " : "") .
                $lastName
            );

            $pdo->beginTransaction();

            $updateUser = $pdo->prepare("
                UPDATE users
                SET
                    first_name = :first_name,
                    middle_name = :middle_name,
                    last_name = :last_name,
                    full_name = :full_name,
                    email = :email,
                    mobile_number = :mobile_number,
                    preferences_completed = 1
                WHERE user_id = :user_id
            ");

            $updateUser->execute([
                ":first_name" => $firstName,
                ":middle_name" => $middleName !== "" ? $middleName : null,
                ":last_name" => $lastName,
                ":full_name" => $fullName,
                ":email" => $email,
                ":mobile_number" => $mobile,
                ":user_id" => $userId
            ]);

            if ($newPassword !== "") {

                $hashedPassword = password_hash(
                    $newPassword,
                    PASSWORD_DEFAULT
                );

                $passwordStmt = $pdo->prepare("
                    UPDATE users
                    SET password = :password
                    WHERE user_id = :user_id
                ");

                $passwordStmt->execute([
                    ":password" => $hashedPassword,
                    ":user_id" => $userId
                ]);
            }

            $addressCheck = $pdo->prepare("
                SELECT address_id
                FROM user_addresses
                WHERE user_id = :user_id
                AND is_default = 1
                LIMIT 1
            ");

            $addressCheck->execute([
                ":user_id" => $userId
            ]);

            $existingAddress = $addressCheck->fetchColumn();

            if ($existingAddress) {

                $addressStmt = $pdo->prepare("
                    UPDATE user_addresses
                    SET
                        recipient_name = :recipient_name,
                        mobile_number = :mobile_number,
                        region = :region,
                        province = :province,
                        city_municipality = :city,
                        barangay = :barangay,
                        street = :street,
                        house_unit_number = :house_unit,
                        postal_code = :postal_code
                    WHERE address_id = :address_id
                    AND user_id = :user_id
                ");

                $addressStmt->execute([
                    ":recipient_name" => $fullName,
                    ":mobile_number" => $mobile,
                    ":region" => $region,
                    ":province" => $province,
                    ":city" => $city,
                    ":barangay" => $barangay,
                    ":street" => $street,
                    ":house_unit" => $houseUnit,
                    ":postal_code" => $postalCode,
                    ":address_id" => $existingAddress,
                    ":user_id" => $userId
                ]);

            } else {

                $addressStmt = $pdo->prepare("
                    INSERT INTO user_addresses (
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
                        :city,
                        :barangay,
                        :street,
                        :house_unit,
                        :postal_code,
                        1
                    )
                ");

                $addressStmt->execute([
                    ":user_id" => $userId,
                    ":recipient_name" => $fullName,
                    ":mobile_number" => $mobile,
                    ":region" => $region,
                    ":province" => $province,
                    ":city" => $city,
                    ":barangay" => $barangay,
                    ":street" => $street,
                    ":house_unit" => $houseUnit,
                    ":postal_code" => $postalCode
                ]);
            }

            $deletePreferences = $pdo->prepare("
                DELETE FROM user_category_preferences
                WHERE user_id = :user_id
            ");

            $deletePreferences->execute([
                ":user_id" => $userId
            ]);

            $insertPreference = $pdo->prepare("
                INSERT INTO user_category_preferences (
                    user_id,
                    category_id
                ) VALUES (
                    :user_id,
                    :category_id
                )
            ");

            foreach ($selectedCategories as $categoryId) {
                $insertPreference->execute([
                    ":user_id" => $userId,
                    ":category_id" => $categoryId
                ]);
            }

            $pdo->commit();

            $_SESSION["full_name"] = $fullName;

            $_SESSION["settings_message"] =
                "Your settings have been successfully updated.";

            $_SESSION["settings_message_type"] = "success";

            redirectSettings();

        } catch (PDOException $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log("BIDORA Settings Database Error: " . $e->getMessage());

            $_SESSION["settings_message"] =
                "Unable to save your settings. Please try again.";

            $_SESSION["settings_message_type"] = "error";

            redirectSettings();

        } catch (Exception $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $_SESSION["settings_message"] = $e->getMessage();
            $_SESSION["settings_message_type"] = "error";

            redirectSettings();
        }
    }
}

// --------------------------------------------------
// LOAD USER INFORMATION
// --------------------------------------------------

$userStmt = $pdo->prepare("
    SELECT
        first_name,
        middle_name,
        last_name,
        full_name,
        username,
        email,
        mobile_number,
        seller_status,
        role
    FROM users
    WHERE user_id = :user_id
    LIMIT 1
");

$userStmt->execute([":user_id" => $userId]);

$user = $userStmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    session_destroy();
    header("Location: ../auth/login.php");
    exit;
}

// --------------------------------------------------
// LOAD DEFAULT ADDRESS
// --------------------------------------------------

$addressStmt = $pdo->prepare("
    SELECT *
    FROM user_addresses
    WHERE user_id = :user_id
    AND is_default = 1
    LIMIT 1
");

$addressStmt->execute([":user_id" => $userId]);

$address = $addressStmt->fetch(PDO::FETCH_ASSOC) ?: [];

// --------------------------------------------------
// LOAD CATEGORY PREFERENCES
// --------------------------------------------------

$preferencesStmt = $pdo->prepare("
    SELECT category_id
    FROM user_category_preferences
    WHERE user_id = :user_id
");

$preferencesStmt->execute([":user_id" => $userId]);

$selectedPreferences = array_map(
    "intval",
    $preferencesStmt->fetchAll(PDO::FETCH_COLUMN)
);

// --------------------------------------------------
// LOAD LATEST SELLER APPLICATION
// --------------------------------------------------

$applicationStmt = $pdo->prepare("
    SELECT application_id, status, admin_note, submitted_at, reviewed_at
    FROM seller_applications
    WHERE user_id = :user_id
    ORDER BY application_id DESC
    LIMIT 1
");

$applicationStmt->execute([":user_id" => $userId]);

$application = $applicationStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$role = $user["role"];
$sellerStatus = $user["seller_status"] ?? "not_applied";

$statusClass = "not_applied";

if ($sellerStatus === "approved") {
    $statusClass = "approved";
} elseif ($sellerStatus === "pending") {
    $statusClass = "pending";
} elseif ($sellerStatus === "rejected") {
    $statusClass = "rejected";
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Settings | BIDORA</title>

<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

:root {
    --emerald: #064e3b;
    --deep-emerald: #033b2e;
    --dark-green: #022c22;
    --gold: #c9a45c;
    --gold-light: #e7d2a1;
    --ivory: #faf9f4;
    --white: #ffffff;
    --text: #26352e;
    --muted: #849087;
    --border: #e8e9df;
}

body {
    min-height: 100vh;
    background: var(--ivory);
    color: var(--text);
    font-family: 'DM Sans', sans-serif;
}

.sidebar {
    width: 250px;
    height: 100vh;
    position: fixed;
    top: 0;
    left: 0;
    background: var(--dark-green);
    color: white;
    padding: 30px 20px;
    display: flex;
    flex-direction: column;
    overflow-y: auto;
}

.logo {
    text-align: center;
    font-family: 'Playfair Display', serif;
    font-size: 32px;
    font-weight: 800;
    letter-spacing: 3px;
    color: var(--gold-light);
    margin-bottom: 45px;
}

.logo span {
    display: block;
    font-family: 'DM Sans', sans-serif;
    font-size: 9px;
    letter-spacing: 4px;
    color: #a8bdb1;
    margin-top: 4px;
}

.sidebar h3 {
    color: #91a99b;
    font-size: 11px;
    letter-spacing: 2px;
    text-transform: uppercase;
    margin: 15px 12px;
}

.sidebar nav {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.sidebar nav a,
.logout a {
    display: flex;
    align-items: center;
    min-height: 48px;
    padding: 13px 15px;
    color: #d4e0d8;
    text-decoration: none;
    border-radius: 9px;
    font-size: 14px;
    transition: 0.2s;
}

.sidebar nav a:hover,
.sidebar nav a.active {
    background: var(--gold);
    color: var(--dark-green);
    font-weight: 700;
}

.logout {
    margin-top: auto;
    padding-top: 25px;
}

.logout a {
    justify-content: center;
    border: 1px solid rgba(255,255,255,0.2);
    color: #e8c4b9;
}

.logout a:hover {
    background: #8b3d31;
    color: white;
}

.main {
    margin-left: 250px;
    padding: 38px;
    max-width: 1500px;
}

.page-header {
    margin-bottom: 28px;
}

.page-header h1 {
    font-family: 'Playfair Display', serif;
    font-size: 34px;
    color: var(--dark-green);
    margin-bottom: 8px;
}

.page-header p {
    font-size: 14px;
    color: var(--muted);
    line-height: 1.6;
}

.settings-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: 28px;
    margin-bottom: 24px;
    box-shadow: 0 4px 15px rgba(0,0,0,0.025);
}

.card-heading {
    margin-bottom: 22px;
    padding-bottom: 15px;
    border-bottom: 1px solid var(--border);
}

.card-heading h2 {
    font-family: 'Playfair Display', serif;
    color: var(--dark-green);
    font-size: 21px;
    margin-bottom: 6px;
}

.card-heading p {
    color: var(--muted);
    font-size: 13px;
    line-height: 1.6;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 19px;
}

.form-group {
    display: flex;
    flex-direction: column;
    gap: 8px;
    min-width: 0;
}

.form-group.full {
    grid-column: 1 / -1;
}

label {
    font-size: 13px;
    font-weight: 700;
    color: var(--text);
}

input,
select {
    width: 100%;
    min-width: 0;
    padding: 13px 14px;
    border: 1px solid #dfe4dc;
    border-radius: 8px;
    outline: none;
    background: white;
    color: var(--text);
    font-family: 'DM Sans', sans-serif;
    font-size: 13px;
    transition: 0.2s;
}

input:focus,
select:focus {
    border-color: var(--emerald);
    box-shadow: 0 0 0 3px rgba(6,78,59,0.08);
}

input[readonly] {
    background: #f2f4ef;
    color: #7b857d;
    cursor: not-allowed;
}

select:disabled {
    background: #f2f4ef;
    color: #929a93;
    cursor: not-allowed;
}

.hint {
    font-size: 11px;
    color: var(--muted);
    line-height: 1.5;
}

.category-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
}

.category-option {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 13px;
    border: 1px solid var(--border);
    border-radius: 9px;
    cursor: pointer;
    transition: 0.2s;
    font-size: 12px;
    font-weight: 600;
    min-width: 0;
}

.category-option:hover {
    border-color: var(--gold);
    background: #fffdf7;
}

.category-option input {
    width: 16px;
    height: 16px;
    min-width: 16px;
    accent-color: var(--emerald);
    cursor: pointer;
}

.seller-status {
    display: inline-block;
    padding: 8px 13px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 700;
    background: #edf1ed;
    color: #536257;
}

.seller-status.approved {
    background: #e1f2e7;
    color: #17633c;
}

.seller-status.pending {
    background: #fff2d9;
    color: #805b17;
}

.seller-status.rejected {
    background: #fbe8e5;
    color: #a33d30;
}

.application-note {
    margin-top: 15px;
    padding: 13px 15px;
    background: #f7f8f4;
    border-left: 3px solid var(--gold);
    border-radius: 5px;
    color: #526057;
    font-size: 12px;
    line-height: 1.6;
}

.apply-button {
    display: inline-block;
    margin-top: 18px;
    padding: 13px 20px;
    background: var(--emerald);
    color: white;
    border: none;
    border-radius: 8px;
    font-family: 'DM Sans', sans-serif;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    transition: 0.2s;
}

.apply-button:hover {
    background: var(--dark-green);
}

.alert {
    padding: 15px 18px;
    border-radius: 9px;
    margin-bottom: 22px;
    font-size: 13px;
    line-height: 1.6;
}

.alert.success {
    background: #e4f3e8;
    color: #17633c;
    border: 1px solid #cce6d4;
}

.alert.error {
    background: #fbe8e5;
    color: #963d32;
    border: 1px solid #f0d0ca;
}

.save-area {
    display: flex;
    justify-content: flex-end;
    padding: 5px 0 30px;
}

.save-button {
    border: none;
    border-radius: 8px;
    padding: 14px 27px;
    background: var(--emerald);
    color: white;
    font-family: 'DM Sans', sans-serif;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    transition: 0.2s;
}

.save-button:hover {
    background: var(--dark-green);
    transform: translateY(-2px);
}

.address-loading {
    font-size: 12px;
    color: var(--muted);
    margin-top: 12px;
}

/* CONFIRMATION MODAL */

.confirm-overlay {
    position: fixed;
    inset: 0;
    z-index: 9999;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 20px;
    background: rgba(2, 25, 18, 0.65);
    backdrop-filter: blur(3px);
}

.confirm-overlay.show {
    display: flex;
}

.confirm-modal {
    width: 100%;
    max-width: 430px;
    padding: 30px;
    background: var(--ivory);
    border: 1px solid rgba(201,164,92,0.55);
    border-radius: 15px;
    box-shadow: 0 18px 55px rgba(0,0,0,0.25);
    animation: modalAppear 0.2s ease-out;
}

@keyframes modalAppear {
    from {
        opacity: 0;
        transform: translateY(12px) scale(0.98);
    }
    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

.confirm-mark {
    width: 48px;
    height: 48px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 18px;
    border-radius: 50%;
    background: #e8efe9;
    color: var(--emerald);
    font-size: 23px;
    font-weight: 800;
}

.confirm-modal h2 {
    font-family: 'Playfair Display', serif;
    color: var(--dark-green);
    font-size: 23px;
    margin-bottom: 10px;
}

.confirm-modal p {
    color: #65736a;
    font-size: 13px;
    line-height: 1.7;
    margin-bottom: 25px;
}

.confirm-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
}

.confirm-actions button {
    padding: 12px 18px;
    border-radius: 8px;
    font-family: 'DM Sans', sans-serif;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
    transition: 0.2s;
}

.confirm-cancel {
    border: 1px solid #d9dfd8;
    background: white;
    color: #526057;
}

.confirm-cancel:hover {
    background: #f0f2ed;
}

.confirm-yes {
    border: 1px solid var(--emerald);
    background: var(--emerald);
    color: white;
}

.confirm-yes:hover {
    background: var(--dark-green);
}

.confirm-yes:disabled {
    opacity: 0.6;
    cursor: wait;
}

@media (max-width: 1100px) {
    .category-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

@media (max-width: 850px) {
    .sidebar {
        width: 100%;
        height: auto;
        position: relative;
        padding: 20px;
    }

    .logo {
        margin-bottom: 15px;
    }

    .sidebar nav {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }

    .sidebar h3 {
        margin: 10px 0;
    }

    .logout {
        margin-top: 12px;
        padding-top: 0;
    }

    .main {
        margin-left: 0;
        padding: 25px;
    }
}

@media (max-width: 600px) {
    .main {
        padding: 18px 15px;
    }

    .page-header h1 {
        font-size: 28px;
    }

    .settings-card {
        padding: 19px;
    }

    .form-grid {
        grid-template-columns: 1fr;
    }

    .form-group.full {
        grid-column: auto;
    }

    .category-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .sidebar nav {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .save-area {
        justify-content: stretch;
    }

    .save-button {
        width: 100%;
    }

    .confirm-modal {
        padding: 24px;
    }

    .confirm-actions {
        flex-direction: column-reverse;
    }

    .confirm-actions button {
        width: 100%;
    }
}
</style>
</head>

<body>

<aside class="sidebar">

    <div class="logo">
        BIDORA
        <span>THE ART OF BIDDING</span>
    </div>

    <h3>Account Menu</h3>

    <nav>
        <?php if ($role === "bidder"): ?>
            <a href="bidder_dashboard.php">Dashboard</a>
        <?php else: ?>
            <a href="seller_dashboard.php">Dashboard</a>
        <?php endif; ?>

        <a href="marketplace.php">Browse Marketplace</a>
        <a href="my_bids.php">My Bids</a>
        <a href="settings.php" class="active">Settings</a>
    </nav>

    <div class="logout">
        <a href="../auth/logout.php">Logout</a>
    </div>

</aside>

<main class="main">

    <div class="page-header">
        <h1>Account Settings</h1>
        <p>
            Manage your personal information, delivery address,
            preferences, seller application, and account security.
        </p>
    </div>

    <?php if ($message !== ""): ?>
        <div class="alert <?php echo escape($messageType); ?>">
            <?php echo escape($message); ?>
        </div>
    <?php endif; ?>

    <!-- ACCOUNT SETTINGS FORM -->

    <form
        method="POST"
        action="settings.php"
        id="settingsForm"
        data-confirm-title="Save Account Changes"
        data-confirm-message="Are you sure you want to save these account changes?"
        data-confirm-button="Yes, Save Changes"
    >

        <input type="hidden" name="csrf_token"
               value="<?php echo escape($_SESSION["csrf_token"]); ?>">

        <input type="hidden" name="action" value="save_settings">

        <section class="settings-card">

            <div class="card-heading">
                <h2>Personal Information</h2>
                <p>Update the name associated with your BIDORA account.</p>
            </div>

            <div class="form-grid">

                <div class="form-group">
                    <label for="first_name">First Name *</label>
                    <input type="text" id="first_name" name="first_name"
                           value="<?php echo escape($user["first_name"]); ?>" required>
                </div>

                <div class="form-group">
                    <label for="middle_name">Middle Name</label>
                    <input type="text" id="middle_name" name="middle_name"
                           value="<?php echo escape($user["middle_name"]); ?>">
                </div>

                <div class="form-group">
                    <label for="last_name">Last Name *</label>
                    <input type="text" id="last_name" name="last_name"
                           value="<?php echo escape($user["last_name"]); ?>" required>
                </div>

                <div class="form-group">
                    <label for="username">Username</label>
                    <input type="text" id="username"
                           value="<?php echo escape($user["username"]); ?>" readonly>
                    <span class="hint">Your username cannot be changed here.</span>
                </div>

            </div>
        </section>

        <section class="settings-card">

            <div class="card-heading">
                <h2>Contact Information</h2>
                <p>Keep your email address and mobile number updated.</p>
            </div>

            <div class="form-grid">

                <div class="form-group">
                    <label for="email">Email Address *</label>
                    <input type="email" id="email" name="email"
                           value="<?php echo escape($user["email"]); ?>" required>
                </div>

                <div class="form-group">
                    <label for="mobile_number">Mobile Number *</label>
                    <input type="tel" id="mobile_number" name="mobile_number"
                           value="<?php echo escape($user["mobile_number"]); ?>" required>
                </div>

            </div>
        </section>

        <!-- DELIVERY ADDRESS -->

        <section class="settings-card">

            <div class="card-heading">
                <h2>Default Delivery Address</h2>
                <p>
                    Choose your location from the Philippine address dropdowns.
                    Your saved address will be selected when it can be matched.
                </p>
            </div>

            <div class="form-grid">

                <div class="form-group">
                    <label for="region">Region *</label>
                    <select id="region" name="region" required>
                        <option value="">Loading regions...</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="province">Province *</label>
                    <select id="province" name="province" required disabled>
                        <option value="">Select a region first</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="city_municipality">City / Municipality *</label>
                    <select id="city_municipality" name="city_municipality" required disabled>
                        <option value="">Select a province first</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="barangay">Barangay *</label>
                    <select id="barangay" name="barangay" required disabled>
                        <option value="">Select a city first</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="street">Street *</label>
                    <input type="text" id="street" name="street"
                           value="<?php echo escape($address["street"] ?? ""); ?>" required>
                </div>

                <div class="form-group">
                    <label for="house_unit_number">House / Unit Number</label>
                    <input type="text" id="house_unit_number" name="house_unit_number"
                           value="<?php echo escape($address["house_unit_number"] ?? ""); ?>">
                </div>

                <div class="form-group">
                    <label for="postal_code">Postal Code *</label>
                    <input type="text" id="postal_code" name="postal_code"
                           value="<?php echo escape($address["postal_code"] ?? ""); ?>" required>
                </div>

            </div>

            <p class="address-loading" id="addressMessage">
                Loading Philippine location data...
            </p>

        </section>

        <!-- CATEGORY PREFERENCES -->

        <section class="settings-card">

            <div class="card-heading">
                <h2>Preferred Categories</h2>
                <p>
                    Select the categories you are interested in.
                    BIDORA will prioritize these items in your marketplace.
                    You can select multiple categories.
                </p>
            </div>

            <div class="category-grid">

                <?php foreach ($categories as $category): ?>

                    <label class="category-option">

                        <input
                            type="checkbox"
                            name="categories[]"
                            value="<?php echo (int)$category["category_id"]; ?>"
                            <?php echo in_array(
                                (int)$category["category_id"],
                                $selectedPreferences,
                                true
                            ) ? "checked" : ""; ?>
                        >

                        <span><?php echo escape($category["category_name"]); ?></span>

                    </label>

                <?php endforeach; ?>

            </div>
        </section>

        <!-- PASSWORD -->

        <section class="settings-card">

            <div class="card-heading">
                <h2>Change Password</h2>
                <p>
                    Leave these fields empty if you do not want
                    to change your current password.
                </p>
            </div>

            <div class="form-grid">

                <div class="form-group">
                    <label for="new_password">New Password</label>
                    <input type="password" id="new_password" name="new_password"
                           minlength="8" autocomplete="new-password">
                    <span class="hint">At least 8 characters.</span>
                </div>

                <div class="form-group">
                    <label for="confirm_password">Confirm New Password</label>
                    <input type="password" id="confirm_password"
                           name="confirm_password" minlength="8"
                           autocomplete="new-password">
                </div>

            </div>
        </section>

        <div class="save-area">
            <button type="submit" class="save-button">Save Changes</button>
        </div>

    </form>

    <!-- SELLER APPLICATION SECTION -->

    <section class="settings-card">

        <div class="card-heading">
            <h2>Become a BIDORA Seller</h2>
            <p>
                Use your existing BIDORA account to become both a Buyer and a Seller.
                You do not need to create another account.
            </p>
        </div>

        <p style="font-size:13px; margin-bottom:12px;">
            Seller Application Status:
        </p>

        <span class="seller-status <?php echo escape($statusClass); ?>">
            <?php echo escape(ucwords(str_replace("_", " ", $sellerStatus))); ?>
        </span>

        <?php if ($sellerStatus === "approved"): ?>

            <div class="application-note">
                Your seller application has been approved.
                You can use your existing account in Buyer Mode and Seller Mode.
                Visit your dashboard to access Seller Mode.
            </div>

        <?php elseif ($sellerStatus === "pending"): ?>

            <div class="application-note">
                Your application has been submitted and is waiting for administrator review.
                You do not need to submit another application.
            </div>

        <?php elseif ($sellerStatus === "rejected"): ?>

            <div class="application-note">
                Your latest application was not approved.
                <?php if (!empty($application["admin_note"])): ?>
                    <br><strong>Administrator's note:</strong>
                    <?php echo escape($application["admin_note"]); ?>
                <?php endif; ?>
            </div>

            <form
                method="POST"
                action="settings.php"
                class="confirmation-form"
                data-confirm-title="Submit Another Application"
                data-confirm-message="Are you sure you want to submit another seller application?"
                data-confirm-button="Yes, Apply Again"
            >

                <input type="hidden" name="csrf_token"
                       value="<?php echo escape($_SESSION["csrf_token"]); ?>">

                <input type="hidden" name="action" value="apply_seller">

                <button type="submit" class="apply-button">
                    Apply Again
                </button>

            </form>

        <?php elseif ($sellerStatus === "not_applied"): ?>

            <div class="application-note">
                You are currently using a Buyer account.
                If you want to sell items on BIDORA, submit a seller application.
                An administrator must approve your application before you can use Seller Mode.
            </div>

            <form
                method="POST"
                action="settings.php"
                class="confirmation-form"
                data-confirm-title="Apply to Become a Seller"
                data-confirm-message="Submit your application to become a BIDORA Seller using your existing account?"
                data-confirm-button="Yes, Submit Application"
            >

                <input type="hidden" name="csrf_token"
                       value="<?php echo escape($_SESSION["csrf_token"]); ?>">

                <input type="hidden" name="action" value="apply_seller">

                <button type="submit" class="apply-button">
                    Apply to Become a Seller
                </button>

            </form>

        <?php else: ?>

            <div class="application-note">
                Your seller application status is currently being checked.
                Please contact the administrator if you need assistance.
            </div>

        <?php endif; ?>

    </section>

</main>

<!-- REUSABLE CONFIRMATION MODAL -->

<div class="confirm-overlay" id="confirmOverlay" aria-hidden="true">

    <div
        class="confirm-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="confirmTitle"
        aria-describedby="confirmMessage"
    >

        <div class="confirm-mark">?</div>

        <h2 id="confirmTitle">Confirm Action</h2>

        <p id="confirmMessage">
            Are you sure you want to continue?
        </p>

        <div class="confirm-actions">

            <button
                type="button"
                class="confirm-cancel"
                id="confirmCancel"
            >
                Go Back
            </button>

            <button
                type="button"
                class="confirm-yes"
                id="confirmYes"
            >
                Confirm
            </button>

        </div>

    </div>

</div>

<script>
// --------------------------------------------------
// CUSTOM CONFIRMATION MODAL
// --------------------------------------------------

const confirmOverlay = document.getElementById("confirmOverlay");
const confirmTitle = document.getElementById("confirmTitle");
const confirmMessage = document.getElementById("confirmMessage");
const confirmCancel = document.getElementById("confirmCancel");
const confirmYes = document.getElementById("confirmYes");

let pendingForm = null;

function openConfirmation(form) {
    pendingForm = form;

    confirmTitle.textContent =
        form.dataset.confirmTitle || "Confirm Action";

    confirmMessage.textContent =
        form.dataset.confirmMessage || "Are you sure you want to continue?";

    confirmYes.textContent =
        form.dataset.confirmButton || "Confirm";

    confirmYes.disabled = false;

    confirmOverlay.classList.add("show");
    confirmOverlay.setAttribute("aria-hidden", "false");

    confirmCancel.focus();
}

function closeConfirmation() {
    confirmOverlay.classList.remove("show");
    confirmOverlay.setAttribute("aria-hidden", "true");

    pendingForm = null;
    confirmYes.disabled = false;
}

document.querySelectorAll("form[data-confirm-title]").forEach(form => {

    form.addEventListener("submit", function(event) {

        // Allow the second submission after the user confirms.
        if (form.dataset.confirmed === "true") {
            delete form.dataset.confirmed;
            return;
        }

        event.preventDefault();
        openConfirmation(form);
    });

});

confirmCancel.addEventListener("click", closeConfirmation);

confirmOverlay.addEventListener("click", function(event) {
    if (event.target === confirmOverlay) {
        closeConfirmation();
    }
});

document.addEventListener("keydown", function(event) {
    if (
        event.key === "Escape" &&
        confirmOverlay.classList.contains("show")
    ) {
        closeConfirmation();
    }
});

confirmYes.addEventListener("click", function() {

    if (!pendingForm) {
        return;
    }

    const formToSubmit = pendingForm;

    confirmYes.disabled = true;
    confirmYes.textContent = "Please wait...";

    formToSubmit.dataset.confirmed = "true";

    // Re-run browser validation before submitting.
    if (formToSubmit.reportValidity()) {
        formToSubmit.requestSubmit();
    } else {
        delete formToSubmit.dataset.confirmed;
        closeConfirmation();
    }
});

// --------------------------------------------------
// PHILIPPINE ADDRESS DROPDOWNS
// --------------------------------------------------

const PSGC_BASE = "https://psgc.billyjamesramos.com/api/v1";

const regionSelect = document.getElementById("region");
const provinceSelect = document.getElementById("province");
const citySelect = document.getElementById("city_municipality");
const barangaySelect = document.getElementById("barangay");
const addressMessage = document.getElementById("addressMessage");

const savedAddress = {
    region: <?php echo json_encode($address["region"] ?? ""); ?>,
    province: <?php echo json_encode($address["province"] ?? ""); ?>,
    city: <?php echo json_encode($address["city_municipality"] ?? ""); ?>,
    barangay: <?php echo json_encode($address["barangay"] ?? ""); ?>
};

let independentCities = [];

async function getPSGC(path) {
    const response = await fetch(PSGC_BASE + path);

    if (!response.ok) {
        throw new Error("Unable to load Philippine location information.");
    }

    const result = await response.json();

    if (!result.data || !Array.isArray(result.data)) {
        throw new Error("The location service returned an invalid response.");
    }

    return result.data;
}

function resetSelect(select, placeholder) {
    select.innerHTML = "";

    const option = document.createElement("option");
    option.value = "";
    option.textContent = placeholder;

    select.appendChild(option);
    select.disabled = true;
}

// IMPORTANT:
// The submitted value is the location NAME.
// The PSGC code is stored separately in data-code.

function fillSelect(select, items, placeholder, selectedName = "") {
    resetSelect(select, placeholder);

    items.forEach(item => {
        const option = document.createElement("option");

        option.value = item.name;
        option.dataset.code = item.code;
        option.textContent = item.name;

        if (
            selectedName &&
            item.name.trim().toLowerCase() === selectedName.trim().toLowerCase()
        ) {
            option.selected = true;
        }

        select.appendChild(option);
    });

    select.disabled = items.length === 0;
}

function findByName(items, name) {
    if (!name) return null;

    const normalized = name.trim().toLowerCase();

    return items.find(item =>
        item.name.trim().toLowerCase() === normalized
    ) || null;
}

function selectedCode(select) {
    const option = select.selectedOptions[0];

    return option ? option.dataset.code || "" : "";
}

function addIndependentOption(select, selected = false) {
    const option = document.createElement("option");

    option.value = "Independent city / HUC / other";
    option.dataset.code = "none";
    option.textContent = "Independent city / HUC / other";
    option.selected = selected;

    select.appendChild(option);
}

async function loadRegions() {
    const regions = await getPSGC("/regions?limit=100");

    fillSelect(regionSelect, regions, "Select Region", savedAddress.region);

    const savedRegion = findByName(regions, savedAddress.region);

    if (savedRegion) {
        regionSelect.value = savedRegion.name;
        await loadProvinces(savedRegion.code, true);
    }

    addressMessage.textContent =
        "Select your Region, Province, City/Municipality, and Barangay.";
}

async function loadProvinces(regionCode, restore = false) {
    resetSelect(provinceSelect, "Loading provinces...");
    resetSelect(citySelect, "Select a province first");
    resetSelect(barangaySelect, "Select a city first");

    const [provinces, independent] = await Promise.all([
        getPSGC(`/regions/${regionCode}/provinces`),
        getPSGC(`/regions/${regionCode}/cities-municipalities?province=none`)
    ]);

    independentCities = independent;

    if (provinces.length > 0) {

        fillSelect(
            provinceSelect,
            provinces,
            "Select Province",
            restore ? savedAddress.province : ""
        );

        addIndependentOption(
            provinceSelect,
            restore && savedAddress.province === "Independent city / HUC / other"
        );

        if (restore) {
            const savedProvince = findByName(provinces, savedAddress.province);

            if (savedProvince) {
                provinceSelect.value = savedProvince.name;
                await loadCities(savedProvince.code, true);
            } else {
                const savedIndependent = findByName(
                    independentCities,
                    savedAddress.city
                );

                if (savedIndependent) {
                    provinceSelect.value = "Independent city / HUC / other";
                    await loadCities("none", true);
                }
            }
        }

    } else {

        // Regions without provinces, such as NCR.
        // Keep this select enabled so its value is submitted.

        provinceSelect.innerHTML = "";

        const option = document.createElement("option");
        option.value = "Not applicable";
        option.dataset.code = "none";
        option.textContent = "Not applicable - no provinces in this region";
        option.selected = true;

        provinceSelect.appendChild(option);
        provinceSelect.disabled = false;

        await loadCities("none", true);
    }
}

async function loadCities(provinceCode, restore = false) {
    resetSelect(citySelect, "Loading cities and municipalities...");
    resetSelect(barangaySelect, "Select a city first");

    let cities = [];

    if (provinceCode === "none") {
        cities = independentCities;
    } else {
        cities = await getPSGC(
            `/provinces/${provinceCode}/cities-municipalities?limit=500`
        );
    }

    fillSelect(
        citySelect,
        cities,
        "Select City / Municipality",
        restore ? savedAddress.city : ""
    );

    if (restore) {
        const savedCity = findByName(cities, savedAddress.city);

        if (savedCity) {
            citySelect.value = savedCity.name;
            await loadBarangays(savedCity.code, true);
        }
    }
}

async function loadBarangays(cityCode, restore = false) {
    resetSelect(barangaySelect, "Loading barangays...");

    const barangays = await getPSGC(
        `/cities-municipalities/${cityCode}/barangays?limit=1000`
    );

    fillSelect(
        barangaySelect,
        barangays,
        "Select Barangay",
        restore ? savedAddress.barangay : ""
    );

    if (restore) {
        const savedBarangay = findByName(barangays, savedAddress.barangay);

        if (savedBarangay) {
            barangaySelect.value = savedBarangay.name;
        }
    }
}

// REGION CHANGE

regionSelect.addEventListener("change", async function() {

    const regionCode = selectedCode(this);

    if (!regionCode) {
        resetSelect(provinceSelect, "Select a region first");
        resetSelect(citySelect, "Select a province first");
        resetSelect(barangaySelect, "Select a city first");
        return;
    }

    try {
        await loadProvinces(regionCode);
        addressMessage.textContent = "";
    } catch (error) {
        addressMessage.textContent = error.message;
    }
});

// PROVINCE CHANGE

provinceSelect.addEventListener("change", async function() {

    const provinceCode = selectedCode(this);

    if (!provinceCode) {
        resetSelect(citySelect, "Select a province first");
        resetSelect(barangaySelect, "Select a city first");
        return;
    }

    try {
        await loadCities(provinceCode);
        addressMessage.textContent = "";
    } catch (error) {
        addressMessage.textContent = error.message;
    }
});

// CITY CHANGE

citySelect.addEventListener("change", async function() {

    const cityCode = selectedCode(this);

    if (!cityCode) {
        resetSelect(barangaySelect, "Select a city first");
        return;
    }

    try {
        await loadBarangays(cityCode);
        addressMessage.textContent = "";
    } catch (error) {
        addressMessage.textContent = error.message;
    }
});

// INITIAL LOAD

loadRegions().catch(error => {
    addressMessage.textContent =
        error.message + " You can refresh the page and try again.";
});
</script>

</body>
</html>
