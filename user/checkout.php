
<?php
session_start();

require_once "../config/db.php";

if (
    !isset($_SESSION["user_id"]) ||
    ($_SESSION["role"] ?? "") !== "bidder"
) {
    header("Location: ../auth/login.php");
    exit;
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$buyerId = (int)$_SESSION["user_id"];
$error = "";

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["csrf_token"];

$resultId = filter_input(INPUT_GET, "result_id", FILTER_VALIDATE_INT);

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $resultId = filter_input(INPUT_POST, "result_id", FILTER_VALIDATE_INT);
}

if (!$resultId || $resultId <= 0) {
    die("Invalid auction result. Please return to My Won Auctions.");
}

/* -------------------------------------------------
   GET AUCTION INFORMATION
------------------------------------------------- */

$auctionStmt = $pdo->prepare("
    SELECT
        ar.result_id,
        ar.item_id,
        ar.winner_id,
        ar.winning_amount,
        i.item_name,
        i.image,
        i.seller_id,
        seller.full_name AS seller_name,
        seller.username AS seller_username
    FROM auction_results ar
    INNER JOIN items i ON ar.item_id = i.item_id
    INNER JOIN users seller ON i.seller_id = seller.user_id
    WHERE ar.result_id = :result_id
      AND ar.winner_id = :buyer_id
    LIMIT 1
");

$auctionStmt->execute([
    ":result_id" => $resultId,
    ":buyer_id" => $buyerId
]);

$auction = $auctionStmt->fetch(PDO::FETCH_ASSOC);

if (!$auction) {
    die("You are not authorized to checkout this auction.");
}

/* -------------------------------------------------
   CHECK EXISTING ORDER
------------------------------------------------- */

$orderStmt = $pdo->prepare("
    SELECT order_id, order_status
    FROM orders
    WHERE result_id = :result_id
    LIMIT 1
");

$orderStmt->execute([":result_id" => $resultId]);
$existingOrder = $orderStmt->fetch(PDO::FETCH_ASSOC);

/* -------------------------------------------------
   GET BUYER INFORMATION
------------------------------------------------- */

$buyerStmt = $pdo->prepare("
    SELECT full_name, mobile_number
    FROM users
    WHERE user_id = :user_id
    LIMIT 1
");

$buyerStmt->execute([":user_id" => $buyerId]);
$buyerInfo = $buyerStmt->fetch(PDO::FETCH_ASSOC);

/* -------------------------------------------------
   GET DEFAULT DELIVERY ADDRESS
------------------------------------------------- */

$addressStmt = $pdo->prepare("
    SELECT *
    FROM user_addresses
    WHERE user_id = :user_id
    ORDER BY is_default DESC, created_at DESC
    LIMIT 1
");

$addressStmt->execute([":user_id" => $buyerId]);
$defaultAddress = $addressStmt->fetch(PDO::FETCH_ASSOC);

/* -------------------------------------------------
   PREPARE ADDRESS DISPLAY
------------------------------------------------- */

$displayAddress = $defaultAddress ?: [
    "recipient_name" => $buyerInfo["full_name"] ?? "",
    "mobile_number" => $buyerInfo["mobile_number"] ?? "",
    "region" => "",
    "province" => "",
    "city_municipality" => "",
    "barangay" => "",
    "street" => "",
    "house_unit_number" => "",
    "postal_code" => ""
];

function formatAddress($address) {
    $parts = [];

    if (!empty($address["house_unit_number"])) {
        $parts[] = $address["house_unit_number"];
    }

    if (!empty($address["street"])) {
        $parts[] = $address["street"];
    }

    if (!empty($address["barangay"])) {
        $parts[] = "Brgy. " . $address["barangay"];
    }

    if (!empty($address["city_municipality"])) {
        $parts[] = $address["city_municipality"];
    }

    if (
        !empty($address["province"]) &&
        stripos($address["province"], "independent city") === false &&
        stripos($address["province"], "not applicable") === false
    ) {
        $parts[] = $address["province"];
    }

    if (!empty($address["region"])) {
        $parts[] = $address["region"];
    }

    if (!empty($address["postal_code"])) {
        $parts[] = $address["postal_code"];
    }

    $parts[] = "Philippines";

    return implode(", ", $parts);
}

/* -------------------------------------------------
   FORM VALUES
------------------------------------------------- */

$paymentMethod = $_POST["payment_method"] ?? "cod";
$addressMode = $_POST["address_mode"] ?? "default";

$editRecipient = trim($_POST["edit_recipient_name"] ?? $displayAddress["recipient_name"]);
$editMobile = trim($_POST["edit_mobile_number"] ?? $displayAddress["mobile_number"]);
$editRegion = trim($_POST["edit_region"] ?? $displayAddress["region"]);
$editProvince = trim($_POST["edit_province"] ?? $displayAddress["province"]);
$editCity = trim($_POST["edit_city_municipality"] ?? $displayAddress["city_municipality"]);
$editBarangay = trim($_POST["edit_barangay"] ?? $displayAddress["barangay"]);
$editStreet = trim($_POST["edit_street"] ?? $displayAddress["street"]);
$editHouse = trim($_POST["edit_house_unit_number"] ?? $displayAddress["house_unit_number"]);
$editPostal = trim($_POST["edit_postal_code"] ?? $displayAddress["postal_code"]);

/* -------------------------------------------------
   PROCESS CHECKOUT
------------------------------------------------- */

if ($_SERVER["REQUEST_METHOD"] === "POST" && !$existingOrder) {

    $submittedToken = $_POST["csrf_token"] ?? "";

    if (
        !is_string($submittedToken) ||
        !hash_equals($_SESSION["csrf_token"], $submittedToken)
    ) {
        $error = "Invalid request. Please refresh the page and try again.";

    } elseif (!in_array($paymentMethod, ["cod", "gcash", "maya", "card"], true)) {
        $error = "Please select a valid payment method.";

    } elseif (!in_array($addressMode, ["default", "save_default", "one_time"], true)) {
        $error = "Please select a valid delivery address option.";

    } else {

        try {

            $pdo->beginTransaction();

            /* Lock and verify auction result */
            $lockStmt = $pdo->prepare("
                SELECT result_id, winner_id, winning_amount
                FROM auction_results
                WHERE result_id = :result_id
                FOR UPDATE
            ");

            $lockStmt->execute([":result_id" => $resultId]);
            $lockedAuction = $lockStmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$lockedAuction ||
                (int)$lockedAuction["winner_id"] !== $buyerId
            ) {
                throw new RuntimeException(
                    "You are not authorized to checkout this auction."
                );
            }

            /* Prevent duplicate orders */
            $duplicateStmt = $pdo->prepare("
                SELECT order_id
                FROM orders
                WHERE result_id = :result_id
                LIMIT 1
            ");

            $duplicateStmt->execute([":result_id" => $resultId]);

            if ($duplicateStmt->fetch()) {
                throw new RuntimeException(
                    "An order already exists for this auction."
                );
            }

            $addressId = null;
            $address = null;

            /* -----------------------------------------
               USE CURRENT DEFAULT ADDRESS
            ----------------------------------------- */

            if ($addressMode === "default") {

                $currentAddressStmt = $pdo->prepare("
                    SELECT *
                    FROM user_addresses
                    WHERE user_id = :user_id
                    ORDER BY is_default DESC, created_at DESC
                    LIMIT 1
                    FOR UPDATE
                ");

                $currentAddressStmt->execute([
                    ":user_id" => $buyerId
                ]);

                $address = $currentAddressStmt->fetch(PDO::FETCH_ASSOC);

                if (!$address) {
                    throw new RuntimeException(
                        "You do not have a saved delivery address. Click Edit Address and add one first."
                    );
                }

                $addressId = (int)$address["address_id"];

            } else {

                /* -------------------------------------
                   VALIDATE EDITED ADDRESS
                ------------------------------------- */

                if (
                    $editRecipient === "" ||
                    $editMobile === "" ||
                    $editRegion === "" ||
                    $editProvince === "" ||
                    $editCity === "" ||
                    $editBarangay === "" ||
                    $editStreet === "" ||
                    $editPostal === ""
                ) {
                    throw new RuntimeException(
                        "Please complete all required delivery address fields in the Edit Address window."
                    );
                }

                if (
                    strlen($editRecipient) > 150 ||
                    strlen($editMobile) > 20 ||
                    strlen($editRegion) > 100 ||
                    strlen($editProvince) > 100 ||
                    strlen($editCity) > 100 ||
                    strlen($editBarangay) > 100 ||
                    strlen($editStreet) > 150 ||
                    strlen($editHouse) > 100 ||
                    strlen($editPostal) > 10
                ) {
                    throw new RuntimeException(
                        "One or more address fields exceed the allowed length."
                    );
                }

                $address = [
                    "recipient_name" => $editRecipient,
                    "mobile_number" => $editMobile,
                    "region" => $editRegion,
                    "province" => $editProvince,
                    "city_municipality" => $editCity,
                    "barangay" => $editBarangay,
                    "street" => $editStreet,
                    "house_unit_number" => $editHouse,
                    "postal_code" => $editPostal
                ];

                /* -------------------------------------
                   SAVE AS DEFAULT ADDRESS
                ------------------------------------- */

                if ($addressMode === "save_default") {

                    $clearDefaultStmt = $pdo->prepare("
                        UPDATE user_addresses
                        SET is_default = 0
                        WHERE user_id = :user_id
                    ");

                    $clearDefaultStmt->execute([
                        ":user_id" => $buyerId
                    ]);

                    if ($defaultAddress) {

                        $updateAddressStmt = $pdo->prepare("
                            UPDATE user_addresses
                            SET
                                recipient_name = :recipient_name,
                                mobile_number = :mobile_number,
                                region = :region,
                                province = :province,
                                city_municipality = :city_municipality,
                                barangay = :barangay,
                                street = :street,
                                house_unit_number = :house_unit_number,
                                postal_code = :postal_code,
                                is_default = 1
                            WHERE address_id = :address_id
                              AND user_id = :user_id
                        ");

                        $updateAddressStmt->execute([
                            ":recipient_name" => $editRecipient,
                            ":mobile_number" => $editMobile,
                            ":region" => $editRegion,
                            ":province" => $editProvince,
                            ":city_municipality" => $editCity,
                            ":barangay" => $editBarangay,
                            ":street" => $editStreet,
                            ":house_unit_number" => $editHouse !== "" ? $editHouse : null,
                            ":postal_code" => $editPostal,
                            ":address_id" => (int)$defaultAddress["address_id"],
                            ":user_id" => $buyerId
                        ]);

                        $addressId = (int)$defaultAddress["address_id"];

                    } else {

                        $insertAddressStmt = $pdo->prepare("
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
                                :city_municipality,
                                :barangay,
                                :street,
                                :house_unit_number,
                                :postal_code,
                                1
                            )
                        ");

                        $insertAddressStmt->execute([
                            ":user_id" => $buyerId,
                            ":recipient_name" => $editRecipient,
                            ":mobile_number" => $editMobile,
                            ":region" => $editRegion,
                            ":province" => $editProvince,
                            ":city_municipality" => $editCity,
                            ":barangay" => $editBarangay,
                            ":street" => $editStreet,
                            ":house_unit_number" => $editHouse !== "" ? $editHouse : null,
                            ":postal_code" => $editPostal
                        ]);

                        $addressId = (int)$pdo->lastInsertId();
                    }

                } else {

                    /* One-time address: do not update user_addresses */
                    $addressId = null;
                }
            }

            /* -----------------------------------------
               CREATE ORDER WITH ADDRESS SNAPSHOT
            ----------------------------------------- */

            $insertOrderStmt = $pdo->prepare("
                INSERT INTO orders (
                    result_id,
                    buyer_id,
                    seller_id,
                    address_id,
                    total_amount,
                    order_status,
                    recipient_name,
                    mobile_number,
                    region,
                    province,
                    city_municipality,
                    barangay,
                    street,
                    house_unit_number,
                    postal_code
                ) VALUES (
                    :result_id,
                    :buyer_id,
                    :seller_id,
                    :address_id,
                    :total_amount,
                    'pending',
                    :recipient_name,
                    :mobile_number,
                    :region,
                    :province,
                    :city_municipality,
                    :barangay,
                    :street,
                    :house_unit_number,
                    :postal_code
                )
            ");

            $insertOrderStmt->execute([
                ":result_id" => $resultId,
                ":buyer_id" => $buyerId,
                ":seller_id" => (int)$auction["seller_id"],
                ":address_id" => $addressId,
                ":total_amount" => $lockedAuction["winning_amount"],
                ":recipient_name" => $address["recipient_name"],
                ":mobile_number" => $address["mobile_number"],
                ":region" => $address["region"],
                ":province" => $address["province"],
                ":city_municipality" => $address["city_municipality"],
                ":barangay" => $address["barangay"],
                ":street" => $address["street"],
                ":house_unit_number" => $address["house_unit_number"] !== ""
                    ? $address["house_unit_number"]
                    : null,
                ":postal_code" => $address["postal_code"]
            ]);

            $orderId = (int)$pdo->lastInsertId();

            /* -----------------------------------------
               CREATE PAYMENT RECORD
            ----------------------------------------- */

            $paymentStmt = $pdo->prepare("
                INSERT INTO payments (
                    order_id,
                    payment_method,
                    payment_status
                ) VALUES (
                    :order_id,
                    :payment_method,
                    'pending'
                )
            ");

            $paymentStmt->execute([
                ":order_id" => $orderId,
                ":payment_method" => $paymentMethod
            ]);

            /* -----------------------------------------
               INITIAL ORDER HISTORY
            ----------------------------------------- */

            $historyStmt = $pdo->prepare("
                INSERT INTO order_status_history (
                    order_id,
                    status,
                    note,
                    updated_by
                ) VALUES (
                    :order_id,
                    'pending',
                    :note,
                    :updated_by
                )
            ");

            $historyStmt->execute([
                ":order_id" => $orderId,
                ":note" => "Order created by buyer through checkout.",
                ":updated_by" => $buyerId
            ]);

            $pdo->commit();

            $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

            header("Location: my_orders.php?success=1");
            exit;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($e instanceof PDOException) {
                error_log("BIDORA checkout error: " . $e->getMessage());
                $error = "Checkout could not be completed because of a database error. Please try again.";
            } else {
                $error = $e->getMessage();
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

<title>BIDORA | Checkout</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">

<style>
* {
    box-sizing: border-box;
}

:root {
    --emerald: #123f32;
    --emerald-dark: #0b2e25;
    --gold: #c6a45b;
    --gold-light: #e5d2a1;
    --ivory: #fffefa;
    --background: #f7f8f3;
    --muted: #74847a;
    --border: #e4e9e1;
}

body {
    margin: 0;
    min-height: 100vh;
    font-family: 'DM Sans', Arial, sans-serif;
    background: var(--background);
    color: var(--emerald);
}

header {
    background: var(--emerald-dark);
    padding: 18px 8%;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
    border-bottom: 3px solid var(--gold);
}

.logo {
    color: var(--gold-light);
    font-family: 'Playfair Display', serif;
    font-size: 30px;
    font-weight: 700;
    letter-spacing: 3px;
}

header a {
    color: #f4f1e8;
    text-decoration: none;
    font-size: 14px;
    font-weight: 600;
}

header a:hover {
    color: var(--gold-light);
}

.container {
    width: 90%;
    max-width: 950px;
    margin: 42px auto;
}

.eyebrow {
    color: #a18342;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 3px;
    text-transform: uppercase;
}

h1, h2, h3 {
    font-family: 'Playfair Display', serif;
}

h1 {
    font-size: clamp(29px, 4vw, 38px);
    margin: 10px 0;
}

.subtitle {
    color: var(--muted);
    font-size: 14px;
    line-height: 1.8;
    margin-bottom: 30px;
}

.section {
    background: var(--ivory);
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: 25px;
    margin-bottom: 22px;
    box-shadow: 0 8px 25px rgba(24, 59, 45, 0.045);
}

.section h2 {
    margin: 0 0 20px;
    font-size: 22px;
}

.address-panel {
    border: 1px solid #e8dfc7;
    border-left: 4px solid var(--gold);
    background: #fffdf7;
    border-radius: 10px;
    padding: 18px;
}

.address-panel-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 13px;
}

.address-label {
    color: #a18342;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 1.5px;
    text-transform: uppercase;
}

.address-name {
    font-size: 15px;
    font-weight: 800;
    margin-bottom: 5px;
}

.address-phone {
    color: var(--muted);
    font-size: 13px;
    margin-bottom: 8px;
}

.address-full {
    font-size: 13px;
    line-height: 1.7;
    color: #53675c;
}

.edit-button {
    border: 1px solid var(--gold);
    color: #8d7135;
    background: transparent;
    border-radius: 6px;
    padding: 8px 15px;
    font-family: inherit;
    font-weight: 800;
    cursor: pointer;
}

.edit-button:hover {
    background: #f8f0dc;
}

.auction-details {
    display: flex;
    gap: 20px;
    align-items: center;
}

.auction-details img,
.no-image {
    width: 145px;
    height: 125px;
    object-fit: cover;
    border-radius: 9px;
    background: #edf2eb;
    border: 1px solid var(--border);
    flex-shrink: 0;
}

.no-image {
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--muted);
    font-size: 12px;
}

.auction-details h3 {
    margin: 0 0 10px;
    font-size: 21px;
}

.auction-details p {
    margin: 6px 0;
    color: var(--muted);
    font-size: 13px;
}

.amount {
    color: #a18342 !important;
    font-weight: 800;
    font-size: 19px !important;
}

.payment-options {
    display: grid;
    gap: 12px;
}

.choice {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 15px;
    border: 1px solid var(--border);
    border-radius: 9px;
    cursor: pointer;
}

.choice:has(input:checked) {
    border-color: var(--gold);
    background: #fffdf7;
}

.choice input {
    margin-top: 3px;
    accent-color: var(--emerald);
}

.choice strong {
    display: block;
    font-size: 14px;
    margin-bottom: 4px;
}

.choice small {
    display: block;
    color: var(--muted);
    font-size: 12px;
    line-height: 1.6;
}

.order-total {
    display: flex;
    justify-content: space-between;
    gap: 15px;
    padding: 15px 0;
    border-top: 1px solid var(--border);
    font-weight: 800;
    font-size: 16px;
}

.order-total strong {
    color: #a18342;
}

.notice {
    padding: 13px 15px;
    margin: 18px 0;
    border-radius: 8px;
    background: #f8f1df;
    color: #795e24;
    border: 1px solid #eadbb4;
    font-size: 13px;
    line-height: 1.7;
}

.error {
    padding: 14px 16px;
    margin-bottom: 20px;
    border-radius: 8px;
    background: #fff0ed;
    color: #a13e35;
    border: 1px solid #f0d0c9;
    font-size: 13px;
    line-height: 1.7;
}

.button {
    display: inline-flex;
    justify-content: center;
    align-items: center;
    min-height: 47px;
    padding: 12px 22px;
    border: none;
    border-radius: 7px;
    background: var(--emerald);
    color: white;
    text-decoration: none;
    font-family: inherit;
    font-size: 13px;
    font-weight: 800;
    cursor: pointer;
    transition: 0.2s;
}

.button:hover {
    background: #1d5a43;
    transform: translateY(-2px);
}

.button-secondary {
    background: #e9eee8;
    color: var(--emerald);
}

.button-secondary:hover {
    background: #dce6dc;
}

.form-actions {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 20px;
}

.success-box {
    text-align: center;
    padding: 35px 20px;
}

/* ADDRESS EDIT MODAL */

.modal-overlay {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 1000;
    background: rgba(5, 25, 19, 0.68);
    padding: 25px 15px;
    overflow-y: auto;
    align-items: center;
    justify-content: center;
}

.modal-overlay.show {
    display: flex;
}

.modal {
    width: 100%;
    max-width: 700px;
    max-height: 92vh;
    overflow-y: auto;
    background: var(--ivory);
    border-radius: 14px;
    box-shadow: 0 20px 60px rgba(0,0,0,0.25);
    padding: 25px;
}

.modal-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 15px;
    border-bottom: 1px solid var(--border);
    padding-bottom: 15px;
    margin-bottom: 20px;
}

.modal-header h2 {
    margin: 0 0 5px;
}

.modal-header p {
    margin: 0;
    color: var(--muted);
    font-size: 12px;
}

.close-modal {
    border: none;
    background: transparent;
    font-size: 26px;
    color: var(--muted);
    cursor: pointer;
}

.field {
    margin-bottom: 15px;
}

.field label {
    display: block;
    margin-bottom: 7px;
    font-size: 13px;
    font-weight: 700;
}

.field input,
.field select {
    width: 100%;
    min-height: 44px;
    padding: 11px 12px;
    border: 1px solid #dce4dc;
    border-radius: 7px;
    background: white;
    color: var(--emerald);
    font-family: inherit;
    font-size: 13px;
    outline: none;
}

.field input:focus,
.field select:focus {
    border-color: var(--gold);
    box-shadow: 0 0 0 3px rgba(198, 164, 91, 0.12);
}

.field select:disabled {
    background: #f0f2ef;
    color: #8a958d;
}

.address-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 0 15px;
}

.full {
    grid-column: 1 / -1;
}

.location-status {
    background: #f0f5ef;
    border-left: 3px solid var(--gold);
    padding: 11px 13px;
    border-radius: 5px;
    color: #52685c;
    font-size: 12px;
    line-height: 1.6;
}

.location-status.error-status {
    background: #fff0ed;
    border-left-color: #b94a3b;
    color: #9c4036;
}

.address-divider {
    border: 0;
    border-top: 1px solid var(--border);
    margin: 5px 0 15px;
}

.address-mode-options {
    display: grid;
    gap: 10px;
    margin-top: 18px;
}

.address-mode-options .choice {
    padding: 13px;
}

.modal-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    flex-wrap: wrap;
    border-top: 1px solid var(--border);
    margin-top: 20px;
    padding-top: 18px;
}

/* ORDER CONFIRMATION MODAL */

.confirm-overlay {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 1100;
    background: rgba(5, 25, 19, 0.62);
    padding: 20px;
    align-items: center;
    justify-content: center;
}

.confirm-overlay.show {
    display: flex;
}

.confirm-box {
    width: 100%;
    max-width: 420px;
    background: var(--ivory);
    border: 1px solid #e8dfc7;
    border-top: 4px solid var(--gold);
    border-radius: 13px;
    padding: 27px;
    box-shadow: 0 18px 55px rgba(0, 0, 0, 0.25);
    animation: confirmAppear 0.2s ease-out;
}

@keyframes confirmAppear {
    from {
        opacity: 0;
        transform: translateY(10px) scale(0.98);
    }
    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

.confirm-icon {
    width: 45px;
    height: 45px;
    border-radius: 50%;
    background: #f8f1df;
    color: #9a7b3b;
    display: flex;
    justify-content: center;
    align-items: center;
    font-size: 23px;
    margin-bottom: 16px;
}

.confirm-box h2 {
    font-size: 23px;
    margin: 0 0 10px;
    color: var(--emerald);
}

.confirm-box p {
    color: var(--muted);
    font-size: 13px;
    line-height: 1.8;
    margin: 0;
}

.confirm-order-summary {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 13px 0;
    margin-top: 15px;
    border-top: 1px solid var(--border);
    border-bottom: 1px solid var(--border);
    font-size: 13px;
}

.confirm-order-summary strong {
    color: #a18342;
}

.confirm-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 22px;
}

.confirm-actions button {
    min-width: 115px;
}

footer {
    background: var(--emerald-dark);
    color: #d7e1d8;
    text-align: center;
    padding: 25px 15px;
    margin-top: 60px;
    font-size: 12px;
}

footer strong {
    color: var(--gold-light);
    font-family: 'Playfair Display', serif;
    font-size: 17px;
    letter-spacing: 2px;
}

@media (max-width: 650px) {
    header {
        padding: 17px 5%;
    }

    .container {
        width: 92%;
        margin: 30px auto;
    }

    .section {
        padding: 18px;
    }

    .auction-details {
        align-items: flex-start;
        flex-direction: column;
    }

    .auction-details img,
    .no-image {
        width: 100%;
        height: 210px;
    }

    .address-grid {
        grid-template-columns: 1fr;
    }

    .full {
        grid-column: auto;
    }

    .form-actions,
    .modal-actions {
        flex-direction: column;
    }

    .form-actions .button,
    .modal-actions .button {
        width: 100%;
    }

    .address-panel-top {
        align-items: flex-start;
    }

    .modal {
        padding: 18px;
    }

    .confirm-box {
        padding: 22px;
    }

    .confirm-actions {
        flex-direction: column-reverse;
    }

    .confirm-actions button {
        width: 100%;
    }

    footer {
        margin-top: 40px;
    }
}
</style>
</head>

<body>

<header>
    <div class="logo">BIDORA</div>
    <a href="my_won_auctions.php">← Back to My Won Auctions</a>
</header>

<main class="container">

    <span class="eyebrow">COMPLETE YOUR PURCHASE</span>
    <h1>Checkout</h1>

    <p class="subtitle">
        Review your winning auction, confirm your delivery address,
        and choose your preferred payment method.
    </p>

    <?php if ($existingOrder): ?>

        <section class="section success-box">
            <h2>Order Already Placed</h2>
            <p>An order already exists for this auction.</p>
            <p>
                Order Number:
                <strong>#<?php echo (int)$existingOrder["order_id"]; ?></strong>
            </p>
            <a class="button" href="my_orders.php">View My Orders</a>
        </section>

    <?php else: ?>

        <?php if ($error !== ""): ?>
            <div class="error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <form method="POST"
              action="checkout.php?result_id=<?php echo (int)$resultId; ?>"
              id="checkoutForm">

            <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
            <input type="hidden" name="result_id" value="<?php echo (int)$resultId; ?>">

            <input type="hidden"
                   name="address_mode"
                   id="addressMode"
                   value="<?php echo e($addressMode); ?>">

            <!-- ADDRESS PANEL -->
            <section class="section">

                <div class="address-panel-top">
                    <div>
                        <div class="address-label">Delivery Address</div>
                    </div>

                    <button type="button"
                            class="edit-button"
                            onclick="openAddressModal()">
                        Edit
                    </button>
                </div>

                <div class="address-panel">

                    <div class="address-name" id="displayRecipient">
                        <?php echo e($displayAddress["recipient_name"]); ?>
                    </div>

                    <div class="address-phone" id="displayMobile">
                        <?php echo e($displayAddress["mobile_number"]); ?>
                    </div>

                    <div class="address-full" id="displayAddress">
                        <?php
                        if (!empty($displayAddress["region"])) {
                            echo e(formatAddress($displayAddress));
                        } else {
                            echo "No delivery address has been saved yet. Click Edit to add your delivery address.";
                        }
                        ?>
                    </div>

                </div>

                <p class="hint">
                    Your registered delivery address will be used unless
                    you choose to change it for this order.
                </p>

            </section>

            <!-- AUCTION SUMMARY -->
            <section class="section">

                <h2>Auction Summary</h2>

                <div class="auction-details">

                    <?php if (!empty($auction["image"])): ?>
                        <img
                            src="../uploads/<?php echo e($auction["image"]); ?>"
                            alt="<?php echo e($auction["item_name"]); ?>"
                        >
                    <?php else: ?>
                        <div class="no-image">No Image Available</div>
                    <?php endif; ?>

                    <div>
                        <h3><?php echo e($auction["item_name"]); ?></h3>

                        <p>
                            Seller:
                            <?php echo e($auction["seller_name"]); ?>
                            (@<?php echo e($auction["seller_username"]); ?>)
                        </p>

                        <p>
                            Auction Result:
                            #<?php echo (int)$auction["result_id"]; ?>
                        </p>

                        <p class="amount">
                            Winning Amount:
                            ₱<?php echo number_format((float)$auction["winning_amount"], 2); ?>
                        </p>
                    </div>

                </div>

            </section>

            <!-- PAYMENT -->
            <section class="section">

                <h2>Payment Method</h2>

                <div class="payment-options">

                    <label class="choice">
                        <input type="radio" name="payment_method"
                               value="cod"
                            <?php echo $paymentMethod === "cod" ? "checked" : ""; ?>>
                        <span>
                            <strong>Cash on Delivery</strong>
                            <small>Pay when your order is delivered.</small>
                        </span>
                    </label>

                    <label class="choice">
                        <input type="radio" name="payment_method"
                               value="gcash"
                            <?php echo $paymentMethod === "gcash" ? "checked" : ""; ?>>
                        <span>
                            <strong>GCash</strong>
                            <small>GCash payment processing will require a secure payment provider.</small>
                        </span>
                    </label>

                    <label class="choice">
                        <input type="radio" name="payment_method"
                               value="maya"
                            <?php echo $paymentMethod === "maya" ? "checked" : ""; ?>>
                        <span>
                            <strong>Maya</strong>
                            <small>Maya payment processing will require a secure payment provider.</small>
                        </span>
                    </label>

                    <label class="choice">
                        <input type="radio" name="payment_method"
                               value="card"
                            <?php echo $paymentMethod === "card" ? "checked" : ""; ?>>
                        <span>
                            <strong>Credit / Debit Card</strong>
                            <small>Card payment processing will require a secure payment provider.</small>
                        </span>
                    </label>

                </div>

                <div class="notice">
                    Online payment methods are recorded as pending until
                    a secure payment provider is integrated. BIDORA does
                    not collect or store card numbers, CVV, or passwords here.
                </div>

            </section>

            <!-- ORDER REVIEW -->
            <section class="section">

                <h2>Order Review</h2>

                <p>
                    Item:
                    <strong><?php echo e($auction["item_name"]); ?></strong>
                </p>

                <div class="order-total">
                    <span>Total Auction Amount</span>
                    <strong>
                        ₱<?php echo number_format((float)$auction["winning_amount"], 2); ?>
                    </strong>
                </div>

                <div class="notice">
                    Please check your delivery address and payment method
                    before confirming your order.
                </div>

                <div class="form-actions">

                    <button type="submit" class="button">
                        Confirm Order
                    </button>

                    <a href="my_won_auctions.php"
                       class="button button-secondary">
                        Cancel
                    </a>

                </div>

            </section>

            <!-- EDIT ADDRESS MODAL -->
            <div class="modal-overlay" id="addressModal">

                <div class="modal" role="dialog"
                     aria-modal="true"
                     aria-labelledby="modalTitle">

                    <div class="modal-header">

                        <div>
                            <h2 id="modalTitle">Edit Delivery Address</h2>
                            <p>Update the recipient and delivery details.</p>
                        </div>

                        <button type="button"
                                class="close-modal"
                                onclick="closeAddressModal()"
                                aria-label="Close">
                            &times;
                        </button>

                    </div>

                    <div class="address-grid">

                        <div class="field">
                            <label for="modalRecipient">Recipient Name *</label>
                            <input type="text"
                                   id="modalRecipient"
                                   maxlength="150"
                                   value="<?php echo e($editRecipient); ?>">
                        </div>

                        <div class="field">
                            <label for="modalMobile">Contact Number *</label>
                            <input type="tel"
                                   id="modalMobile"
                                   maxlength="20"
                                   value="<?php echo e($editMobile); ?>">
                        </div>

                        <div class="field full">
                            <div class="location-status" id="locationStatus">
                                Open the address editor to load Philippine locations.
                            </div>
                        </div>

                        <div class="field">
                            <label for="regionChoice">Region *</label>
                            <select id="regionChoice">
                                <option value="">Select region</option>
                            </select>
                        </div>

                        <div class="field">
                            <label for="provinceChoice">Province *</label>
                            <select id="provinceChoice" disabled>
                                <option value="">Choose a region first</option>
                            </select>
                        </div>

                        <div class="field">
                            <label for="cityChoice">City / Municipality *</label>
                            <select id="cityChoice" disabled>
                                <option value="">Choose a province first</option>
                            </select>
                        </div>

                        <div class="field">
                            <label for="barangayChoice">Barangay *</label>
                            <select id="barangayChoice" disabled>
                                <option value="">Choose a city first</option>
                            </select>
                        </div>

                        <div class="field full">
                            <hr class="address-divider">
                            <label for="modalStreet">Street *</label>
                            <input type="text"
                                   id="modalStreet"
                                   maxlength="150"
                                   value="<?php echo e($editStreet); ?>">
                        </div>

                        <div class="field">
                            <label for="modalHouse">House / Unit Number</label>
                            <input type="text"
                                   id="modalHouse"
                                   maxlength="100"
                                   value="<?php echo e($editHouse); ?>">
                        </div>

                        <div class="field">
                            <label for="modalPostal">Postal Code *</label>
                            <input type="text"
                                   id="modalPostal"
                                   maxlength="10"
                                   value="<?php echo e($editPostal); ?>">
                        </div>

                    </div>

                    <div class="address-mode-options">

                        <label class="choice">
                            <input type="radio"
                                   name="modal_address_mode"
                                   value="save_default"
                                   <?php echo $addressMode === "save_default" || (!$defaultAddress && $addressMode !== "one_time") ? "checked" : ""; ?>>

                            <span>
                                <strong>Apply Changes to Default Address</strong>
                                <small>
                                    Update your saved address. This will also
                                    be used for your future checkouts.
                                </small>
                            </span>
                        </label>

                        <label class="choice">
                            <input type="radio"
                                   name="modal_address_mode"
                                   value="one_time"
                                   <?php echo $addressMode === "one_time" ? "checked" : ""; ?>>

                            <span>
                                <strong>Change Address Just for Now</strong>
                                <small>
                                    Use this address for this order only.
                                    Your saved default address will remain unchanged.
                                </small>
                            </span>
                        </label>

                    </div>

                    <!-- Values submitted with checkout -->
                    <input type="hidden" name="edit_recipient_name"
                           id="postRecipient"
                           value="<?php echo e($editRecipient); ?>">

                    <input type="hidden" name="edit_mobile_number"
                           id="postMobile"
                           value="<?php echo e($editMobile); ?>">

                    <input type="hidden" name="edit_region"
                           id="postRegion"
                           value="<?php echo e($editRegion); ?>">

                    <input type="hidden" name="edit_province"
                           id="postProvince"
                           value="<?php echo e($editProvince); ?>">

                    <input type="hidden" name="edit_city_municipality"
                           id="postCity"
                           value="<?php echo e($editCity); ?>">

                    <input type="hidden" name="edit_barangay"
                           id="postBarangay"
                           value="<?php echo e($editBarangay); ?>">

                    <input type="hidden" name="edit_street"
                           id="postStreet"
                           value="<?php echo e($editStreet); ?>">

                    <input type="hidden" name="edit_house_unit_number"
                           id="postHouse"
                           value="<?php echo e($editHouse); ?>">

                    <input type="hidden" name="edit_postal_code"
                           id="postPostal"
                           value="<?php echo e($editPostal); ?>">

                    <div class="modal-actions">

                        <button type="button"
                                class="button button-secondary"
                                onclick="closeAddressModal()">
                            Cancel
                        </button>

                        <button type="button"
                                class="button"
                                onclick="confirmAddressEdit()">
                            Confirm
                        </button>

                    </div>

                </div>
            </div>

            <!-- ORDER CONFIRMATION MODAL -->
            <div class="confirm-overlay"
                 id="orderConfirmModal"
                 role="dialog"
                 aria-modal="true"
                 aria-labelledby="orderConfirmTitle"
                 aria-describedby="orderConfirmMessage">

                <div class="confirm-box">

                    <div class="confirm-icon">?</div>

                    <h2 id="orderConfirmTitle">Confirm Your Order</h2>

                    <p id="orderConfirmMessage">
                        Are you sure you want to confirm this order?
                        Please review your delivery address and payment method
                        before continuing.
                    </p>

                    <div class="confirm-order-summary">
                        <span><?php echo e($auction["item_name"]); ?></span>
                        <strong>
                            ₱<?php echo number_format((float)$auction["winning_amount"], 2); ?>
                        </strong>
                    </div>

                    <div class="confirm-actions">

                        <button type="button"
                                class="button button-secondary"
                                onclick="closeOrderConfirmation()">
                            Cancel
                        </button>

                        <button type="button"
                                class="button"
                                id="confirmOrderButton"
                                onclick="submitConfirmedOrder()">
                            Confirm Order
                        </button>

                    </div>

                </div>
            </div>

        </form>

    <?php endif; ?>

</main>

<footer>
    <strong>BIDORA</strong>
    <p>Discover. Bid. Own Something Special.</p>
    <p>© <?php echo date("Y"); ?> BIDORA. All rights reserved.</p>
</footer>

<script>
const modal = document.getElementById("addressModal");

const initialAddress = {
    recipient: <?php echo json_encode($displayAddress["recipient_name"]); ?>,
    mobile: <?php echo json_encode($displayAddress["mobile_number"]); ?>,
    region: <?php echo json_encode($displayAddress["region"]); ?>,
    province: <?php echo json_encode($displayAddress["province"]); ?>,
    city: <?php echo json_encode($displayAddress["city_municipality"]); ?>,
    barangay: <?php echo json_encode($displayAddress["barangay"]); ?>,
    street: <?php echo json_encode($displayAddress["street"]); ?>,
    house: <?php echo json_encode($displayAddress["house_unit_number"]); ?>,
    postal: <?php echo json_encode($displayAddress["postal_code"]); ?>
};

let locationInitialized = false;
let independentCities = [];
let requestNumber = 0;

function openAddressModal() {
    modal.classList.add("show");

    if (!locationInitialized) {
        loadRegions();
    }
}

function closeAddressModal() {
    modal.classList.remove("show");
}

modal?.addEventListener("click", function(event) {
    if (event.target === modal) {
        closeAddressModal();
    }
});

function setStatus(message, isError = false) {
    const box = document.getElementById("locationStatus");
    box.textContent = message;
    box.classList.toggle("error-status", isError);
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

    const first = document.createElement("option");
    first.value = "";
    first.textContent = placeholder;
    select.appendChild(first);

    records.forEach(function(record) {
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
    const response = await fetch(
        "https://psgc.billyjamesramos.com/api/v1" + endpoint
    );

    if (!response.ok) {
        throw new Error("Location service unavailable.");
    }

    const result = await response.json();

    if (!result || !Array.isArray(result.data)) {
        throw new Error("Invalid location data.");
    }

    return result.data;
}

const regionChoice = document.getElementById("regionChoice");
const provinceChoice = document.getElementById("provinceChoice");
const cityChoice = document.getElementById("cityChoice");
const barangayChoice = document.getElementById("barangayChoice");

async function loadRegions() {
    try {
        setStatus("Loading Philippine regions...");

        const regions = await getLocationData("/regions");

        addOptions(regionChoice, regions, "Select your region");

        locationInitialized = true;

        setStatus(
            "Select your region, province, city, and barangay."
        );

        if (initialAddress.region) {
            const match = [...regionChoice.options].find(
                option => option.textContent === initialAddress.region
            );

            if (match) {
                regionChoice.value = match.value;
                await loadRegionLocations(match.value, true);
            }
        }

    } catch (error) {
        setStatus(
            "Unable to load Philippine locations. Check your internet connection and try again.",
            true
        );
    }
}

async function loadRegionLocations(regionCode, restore = false) {
    const currentRequest = ++requestNumber;

    resetSelect(provinceChoice, "Choose a region first");
    resetSelect(cityChoice, "Choose a province first");
    resetSelect(barangayChoice, "Choose a city first");

    independentCities = [];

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

        if (currentRequest !== requestNumber) return;

        const provinces = results[0];

        independentCities = results[1].map(city => ({
            code: city.code,
            name: city.name,
            independent: true
        }));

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

            addOptions(
                cityChoice,
                independentCities,
                "Select your city"
            );

            setStatus("Choose your city directly.");

            if (restore && initialAddress.city) {
                const cityMatch = [...cityChoice.options].find(
                    option => option.textContent === initialAddress.city
                );

                if (cityMatch) {
                    cityChoice.value = cityMatch.value;
                    await loadBarangays(cityMatch.value, true);
                }
            }

        } else {

            const options = provinces.map(province => ({
                code: province.code,
                name: province.name
            }));

            options.push({
                code: "independent",
                name: "Independent city (not under a province)"
            });

            addOptions(provinceChoice, options, "Select your province");

            setStatus("Choose your province.");

            if (restore) {
                let provinceMatch = [...provinceChoice.options].find(
                    option => option.textContent === initialAddress.province
                );

                if (
                    !provinceMatch &&
                    initialAddress.province.toLowerCase().includes("independent")
                ) {
                    provinceMatch = [...provinceChoice.options].find(
                        option => option.value === "independent"
                    );
                }

                if (provinceMatch) {
                    provinceChoice.value = provinceMatch.value;
                    await loadCitiesForProvince(provinceMatch.value, true);
                }
            }
        }

    } catch (error) {
        if (currentRequest !== requestNumber) return;

        setStatus("Unable to load provinces. Please try again.", true);
    }
}

async function loadCitiesForProvince(provinceCode, restore = false) {
    const currentRequest = ++requestNumber;

    resetSelect(cityChoice, "Choose a province first");
    resetSelect(barangayChoice, "Choose a city first");

    try {
        setStatus("Loading cities and municipalities...");

        let cities = [];

        if (provinceCode === "independent") {

            cities = independentCities;

        } else {

            const provinceCities = await getLocationData(
                "/provinces/" + encodeURIComponent(provinceCode) +
                "/cities-municipalities"
            );

            cities = provinceCities.map(city => ({
                code: city.code,
                name: city.name,
                independent: false
            }));

            independentCities.forEach(city => {
                if (!cities.some(item => item.code === city.code)) {
                    cities.push(city);
                }
            });
        }

        if (currentRequest !== requestNumber) return;

        cities.sort((a, b) => a.name.localeCompare(b.name));

        addOptions(cityChoice, cities, "Select your city or municipality");

        setStatus("Choose your city or municipality.");

        if (restore && initialAddress.city) {
            const cityMatch = [...cityChoice.options].find(
                option => option.textContent === initialAddress.city
            );

            if (cityMatch) {
                cityChoice.value = cityMatch.value;
                await loadBarangays(cityMatch.value, true);
            }
        }

    } catch (error) {
        if (currentRequest !== requestNumber) return;

        setStatus("Unable to load cities. Please try again.", true);
    }
}

async function loadBarangays(cityCode, restore = false) {
    const currentRequest = ++requestNumber;

    resetSelect(barangayChoice, "Choose a city first");

    try {
        setStatus("Loading barangays...");

        const barangays = await getLocationData(
            "/cities-municipalities/" +
            encodeURIComponent(cityCode) +
            "/barangays?limit=1000"
        );

        if (currentRequest !== requestNumber) return;

        addOptions(barangayChoice, barangays, "Select your barangay");

        setStatus("Choose your barangay.");

        if (restore && initialAddress.barangay) {
            const barangayMatch = [...barangayChoice.options].find(
                option => option.textContent === initialAddress.barangay
            );

            if (barangayMatch) {
                barangayChoice.value = barangayMatch.value;
            }
        }

    } catch (error) {
        if (currentRequest !== requestNumber) return;

        setStatus("Unable to load barangays. Please try again.", true);
    }
}

regionChoice?.addEventListener("change", function() {
    if (!this.value) {
        requestNumber++;
        resetSelect(provinceChoice, "Choose a region first");
        resetSelect(cityChoice, "Choose a province first");
        resetSelect(barangayChoice, "Choose a city first");
        return;
    }

    loadRegionLocations(this.value);
});

provinceChoice?.addEventListener("change", function() {
    if (!this.value) {
        requestNumber++;
        resetSelect(cityChoice, "Choose a province first");
        resetSelect(barangayChoice, "Choose a city first");
        return;
    }

    if (this.value === "none") {
        resetSelect(barangayChoice, "Choose a city first");
        return;
    }

    loadCitiesForProvince(this.value);
});

cityChoice?.addEventListener("change", function() {
    if (!this.value) {
        requestNumber++;
        resetSelect(barangayChoice, "Choose a city first");
        return;
    }

    const selected = cityChoice.options[cityChoice.selectedIndex];

    if (
        selected.dataset.independent === "true" &&
        provinceChoice.value !== "none"
    ) {
        provinceChoice.value = "independent";
    }

    loadBarangays(this.value);
});

function confirmAddressEdit() {

    const recipient = document.getElementById("modalRecipient").value.trim();
    const mobile = document.getElementById("modalMobile").value.trim();
    const region = regionChoice.options[regionChoice.selectedIndex]?.textContent || "";
    const province = provinceChoice.options[provinceChoice.selectedIndex]?.textContent || "";
    const city = cityChoice.options[cityChoice.selectedIndex]?.textContent || "";
    const barangay = barangayChoice.options[barangayChoice.selectedIndex]?.textContent || "";
    const street = document.getElementById("modalStreet").value.trim();
    const house = document.getElementById("modalHouse").value.trim();
    const postal = document.getElementById("modalPostal").value.trim();

    if (
        !recipient ||
        !mobile ||
        !regionChoice.value ||
        !provinceChoice.value ||
        !cityChoice.value ||
        !barangayChoice.value ||
        !street ||
        !postal
    ) {
        alert("Please complete all required address fields and select each location from the dropdowns.");
        return;
    }

    const selectedMode = document.querySelector(
        'input[name="modal_address_mode"]:checked'
    );

    if (!selectedMode) {
        alert("Please choose how you want to apply your address changes.");
        return;
    }

    document.getElementById("postRecipient").value = recipient;
    document.getElementById("postMobile").value = mobile;

    document.getElementById("postRegion").value = region;
    document.getElementById("postProvince").value = province;

    if (provinceChoice.value === "independent") {
        document.getElementById("postProvince").value =
            "Independent city (not part of a province)";
    }

    document.getElementById("postCity").value = city;
    document.getElementById("postBarangay").value = barangay;

    document.getElementById("postStreet").value = street;
    document.getElementById("postHouse").value = house;
    document.getElementById("postPostal").value = postal;

    document.getElementById("addressMode").value = selectedMode.value;

    document.getElementById("displayRecipient").textContent = recipient;
    document.getElementById("displayMobile").textContent = mobile;

    const addressParts = [];

    if (house) addressParts.push(house);
    if (street) addressParts.push(street);
    if (barangay) addressParts.push("Brgy. " + barangay);
    if (city) addressParts.push(city);

    if (
        province &&
        province !== "Not applicable (no province)" &&
        province !== "Independent city (not under a province)"
    ) {
        addressParts.push(province);
    }

    if (region) addressParts.push(region);
    if (postal) addressParts.push(postal);

    addressParts.push("Philippines");

    document.getElementById("displayAddress").textContent =
        addressParts.join(", ");

    closeAddressModal();
}

/* -------------------------------------------------
   CUSTOM ORDER CONFIRMATION
------------------------------------------------- */

const checkoutForm = document.getElementById("checkoutForm");
const orderConfirmModal = document.getElementById("orderConfirmModal");

let orderConfirmationApproved = false;

function openOrderConfirmation() {
    orderConfirmModal.classList.add("show");
    document.body.style.overflow = "hidden";
}

function closeOrderConfirmation() {
    orderConfirmModal.classList.remove("show");
    document.body.style.overflow = "";
}

function submitConfirmedOrder() {
    if (!checkoutForm) return;

    orderConfirmationApproved = true;
    closeOrderConfirmation();

    checkoutForm.requestSubmit();
}

orderConfirmModal?.addEventListener("click", function(event) {
    if (event.target === orderConfirmModal) {
        closeOrderConfirmation();
    }
});

document.addEventListener("keydown", function(event) {
    if (event.key === "Escape") {
        closeOrderConfirmation();
    }
});

/* Show our custom confirmation before submitting the order. */
checkoutForm?.addEventListener("submit", function(event) {

    const mode = document.getElementById("addressMode").value;

    if (
        mode === "default" &&
        !<?php echo $defaultAddress ? "true" : "false"; ?>
    ) {
        event.preventDefault();

        alert("Please click Edit and add a delivery address before confirming your order.");

        openAddressModal();
        return;
    }

    if (!orderConfirmationApproved) {
        event.preventDefault();
        openOrderConfirmation();
        return;
    }

    orderConfirmationApproved = false;
});
</script>

</body>
</html>
