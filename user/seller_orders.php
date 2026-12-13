
<?php
session_start();

require_once "../config/db.php";

// Seller-only access.
if (
    !isset($_SESSION["user_id"]) ||
    ($_SESSION["role"] ?? "") !== "seller"
) {
    header("Location: ../auth/login.php");
    exit;
}

$sellerId = filter_var($_SESSION["user_id"], FILTER_VALIDATE_INT);

if ($sellerId === false || $sellerId <= 0) {
    session_unset();
    session_destroy();
    header("Location: ../auth/login.php");
    exit;
}

// Verify seller approval.
$stmt = $pdo->prepare("
    SELECT role, seller_status
    FROM users
    WHERE user_id = ?
    LIMIT 1
");

$stmt->execute([$sellerId]);
$seller = $stmt->fetch(PDO::FETCH_ASSOC);

if (
    !$seller ||
    $seller["role"] !== "seller" ||
    $seller["seller_status"] !== "approved"
) {
    header("Location: seller_dashboard.php");
    exit;
}

// CSRF token.
if (
    !isset($_SESSION["csrf_token"]) ||
    !is_string($_SESSION["csrf_token"])
) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

function statusClass($status) {
    return match ($status) {
        "pending" => "pending",
        "confirmed" => "confirmed",
        "processing" => "processing",
        "shipped" => "shipped",
        "delivered" => "delivered",
        "cancelled" => "cancelled",
        default => "pending"
    };
}

function formatStatus($status) {
    return ucfirst(str_replace("_", " ", (string)$status));
}

function paymentMethodName($method) {
    return match ($method) {
        "cod" => "Cash on Delivery",
        "gcash" => "GCash",
        "maya" => "Maya",
        "card" => "Credit/Debit Card",
        default => "Not specified"
    };
}

$success = "";
$error = "";

$allowedTransitions = [
    "pending" => ["confirmed", "cancelled"],
    "confirmed" => ["processing", "cancelled"],
    "processing" => ["shipped"],
    "shipped" => ["delivered"],
    "delivered" => [],
    "cancelled" => []
];

// Handle submitted forms.
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";
    $orderId = filter_input(
        INPUT_POST,
        "order_id",
        FILTER_VALIDATE_INT
    );

    $action = $_POST["action"] ?? "update_order";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["csrf_token"], $token)
    ) {
        $error = "Invalid request. Please refresh the page.";

    } elseif (
        !$orderId ||
        $orderId <= 0 ||
        !is_string($action)
    ) {
        $error = "Invalid order information.";

    } else {

        try {

            // ======================================
            // UPDATE COD PAYMENT
            // ======================================

            if ($action === "update_payment") {

                $pdo->beginTransaction();

                $stmt = $pdo->prepare("
                    SELECT
                        p.payment_id,
                        p.payment_method,
                        p.payment_status,
                        o.order_status
                    FROM payments p
                    INNER JOIN orders o
                        ON p.order_id = o.order_id
                    WHERE o.order_id = ?
                      AND o.seller_id = ?
                    FOR UPDATE
                ");

                $stmt->execute([$orderId, $sellerId]);
                $payment = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$payment) {
                    throw new Exception(
                        "Payment record not found for this order."
                    );
                }

                if ($payment["payment_method"] !== "cod") {
                    throw new Exception(
                        "Only Cash on Delivery payments can be manually confirmed."
                    );
                }

                if ($payment["order_status"] !== "delivered") {
                    throw new Exception(
                        "COD payment can only be marked as Paid after delivery."
                    );
                }

                if ($payment["payment_status"] !== "pending") {
                    throw new Exception(
                        "This payment is no longer pending."
                    );
                }

                $stmt = $pdo->prepare("
                    UPDATE payments
                    SET
                        payment_status = 'paid',
                        updated_at = CURRENT_TIMESTAMP
                    WHERE payment_id = ?
                      AND payment_status = 'pending'
                ");

                $stmt->execute([$payment["payment_id"]]);

                if ($stmt->rowCount() !== 1) {
                    throw new Exception(
                        "Payment could not be updated. Please refresh."
                    );
                }

                $pdo->commit();

                $success = "Payment for Order #" .
                    $orderId .
                    " successfully marked as Paid.";

            // ======================================
            // UPDATE ORDER STATUS
            // ======================================

            } elseif ($action === "update_order") {

                $newStatus = $_POST["order_status"] ?? "";

                if (
                    !is_string($newStatus) ||
                    !in_array(
                        $newStatus,
                        [
                            "confirmed",
                            "processing",
                            "shipped",
                            "delivered",
                            "cancelled"
                        ],
                        true
                    )
                ) {
                    throw new Exception(
                        "Invalid order information."
                    );
                }

                $pdo->beginTransaction();

                $stmt = $pdo->prepare("
                    SELECT order_id, order_status
                    FROM orders
                    WHERE order_id = ?
                      AND seller_id = ?
                    FOR UPDATE
                ");

                $stmt->execute([$orderId, $sellerId]);
                $order = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$order) {
                    throw new Exception("Order not found.");
                }

                $currentStatus = $order["order_status"];

                if (!in_array(
                    $newStatus,
                    $allowedTransitions[$currentStatus] ?? [],
                    true
                )) {
                    throw new Exception(
                        "Invalid status transition from " .
                        ucfirst($currentStatus) .
                        " to " .
                        ucfirst($newStatus) . "."
                    );
                }

                // Update order status.
                $stmt = $pdo->prepare("
                    UPDATE orders
                    SET order_status = ?
                    WHERE order_id = ?
                      AND seller_id = ?
                ");

                $stmt->execute([
                    $newStatus,
                    $orderId,
                    $sellerId
                ]);

                // If an unpaid order is cancelled,
                // cancel its pending payment too.
                if ($newStatus === "cancelled") {

                    $stmt = $pdo->prepare("
                        UPDATE payments
                        SET
                            payment_status = 'cancelled',
                            updated_at = CURRENT_TIMESTAMP
                        WHERE order_id = ?
                          AND payment_status = 'pending'
                    ");

                    $stmt->execute([$orderId]);
                }

                // Record order status history.
                $note = "Order status updated by seller from " .
                    $currentStatus .
                    " to " .
                    $newStatus . ".";

                $stmt = $pdo->prepare("
                    INSERT INTO order_status_history
                    (order_id, status, note, updated_by)
                    VALUES (?, ?, ?, ?)
                ");

                $stmt->execute([
                    $orderId,
                    $newStatus,
                    $note,
                    $sellerId
                ]);

                $pdo->commit();

                $success = "Order #" .
                    $orderId .
                    " successfully updated to " .
                    ucfirst($newStatus) . ".";

            } else {
                throw new Exception("Invalid request action.");
            }

        } catch (PDOException $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                "BIDORA seller order database error: " .
                $exception->getMessage()
            );

            $error = "A database error occurred while updating the order.";

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = $exception->getMessage();
        }
    }
}

// ==========================================
// FETCH SELLER ORDERS
// ==========================================

// Addresses are stored in user_addresses,
// connected through orders.address_id.
$stmt = $pdo->prepare("
    SELECT
        o.*,

        i.item_name,
        i.image AS item_image,

        u.full_name AS buyer_name,

        a.recipient_name,
        a.mobile_number,
        a.region,
        a.province,
        a.city_municipality,
        a.barangay,
        a.street,
        a.house_unit_number,
        a.postal_code,

        p.payment_id,
        p.payment_method,
        p.payment_status

    FROM orders o

    INNER JOIN auction_results ar
        ON o.result_id = ar.result_id

    INNER JOIN items i
        ON ar.item_id = i.item_id

    INNER JOIN users u
        ON o.buyer_id = u.user_id

    LEFT JOIN user_addresses a
        ON o.address_id = a.address_id

    LEFT JOIN payments p
        ON o.order_id = p.order_id

    WHERE o.seller_id = ?

    ORDER BY o.created_at DESC
");

$stmt->execute([$sellerId]);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Order history query.
$historyStmt = $pdo->prepare("
    SELECT status, note, created_at
    FROM order_status_history
    WHERE order_id = ?
    ORDER BY created_at DESC
");

// Calculate statistics.
$totalOrders = count($orders);
$pendingOrders = 0;
$processingOrders = 0;
$completedOrders = 0;

foreach ($orders as $order) {

    if ($order["order_status"] === "pending") {
        $pendingOrders++;
    }

    if (in_array(
        $order["order_status"],
        ["confirmed", "processing", "shipped"],
        true
    )) {
        $processingOrders++;
    }

    if ($order["order_status"] === "delivered") {
        $completedOrders++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Customer Orders | BIDORA</title>

<style>

:root {
    --green: #0b4434;
    --green-dark: #073327;
    --gold: #c6a04b;
    --ivory: #f8f7f2;
    --white: #fff;
    --text: #26352f;
    --muted: #78847e;
    --border: #e8e9e3;
}

* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

body {
    font-family: Arial, sans-serif;
    background: var(--ivory);
    color: var(--text);
}

/* SIDEBAR */

.sidebar {
    width: 245px;
    height: 100vh;
    position: fixed;
    top: 0;
    left: 0;
    background: var(--green-dark);
    padding: 30px 20px;
    color: white;
    overflow-y: auto;
}

.brand {
    font-family: Georgia, serif;
    font-size: 30px;
    font-weight: bold;
    color: var(--gold);
    margin-bottom: 8px;
}

.brand-subtitle {
    font-size: 11px;
    letter-spacing: 2px;
    color: #d5ded8;
    margin-bottom: 40px;
}

.nav-label {
    color: #9fb3a8;
    font-size: 11px;
    letter-spacing: 1.5px;
    margin: 25px 10px 12px;
}

.sidebar a,
.sidebar button {
    display: block;
    width: 100%;
    color: #e7eee9;
    text-decoration: none;
    padding: 13px 14px;
    margin-bottom: 7px;
    border-radius: 8px;
    font-size: 14px;
    text-align: left;
    font-family: inherit;
    background: transparent;
    border: none;
    cursor: pointer;
}

.sidebar a:hover,
.sidebar a.active,
.sidebar button:hover {
    background: rgba(198,160,75,.17);
    color: var(--gold);
}

/* MAIN */

.main {
    margin-left: 245px;
    padding: 35px;
}

.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 30px;
}

.page-title {
    font-family: Georgia, serif;
    font-size: 30px;
    color: var(--green);
}

.page-subtitle {
    color: var(--muted);
    font-size: 13px;
    margin-top: 7px;
}

.back-link {
    text-decoration: none;
    background: var(--green);
    color: white;
    padding: 11px 18px;
    border-radius: 7px;
    font-size: 13px;
}

/* STATISTICS */

.stats {
    display: grid;
    grid-template-columns: repeat(4,1fr);
    gap: 18px;
    margin-bottom: 28px;
}

.stat-card {
    background: white;
    padding: 23px;
    border-radius: 12px;
    border: 1px solid var(--border);
    box-shadow: 0 3px 12px rgba(0,0,0,.025);
}

.stat-card p {
    color: var(--muted);
    font-size: 13px;
    margin-bottom: 12px;
}

.stat-card h2 {
    font-family: Georgia, serif;
    color: var(--green);
    font-size: 29px;
}

/* MESSAGES */

.message {
    padding: 14px 17px;
    border-radius: 8px;
    margin-bottom: 20px;
    font-size: 14px;
}

.success {
    background: #e7f5eb;
    color: #176638;
    border: 1px solid #c5e6ce;
}

.error {
    background: #fff0ef;
    color: #a52d2d;
    border: 1px solid #f0c9c5;
}

.section-heading {
    font-family: Georgia, serif;
    color: var(--green);
    font-size: 23px;
    margin-bottom: 18px;
}

/* ORDER CARDS */

.order-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 13px;
    padding: 23px;
    margin-bottom: 20px;
    box-shadow: 0 3px 12px rgba(0,0,0,.025);
}

.order-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    padding-bottom: 17px;
    border-bottom: 1px solid var(--border);
    margin-bottom: 20px;
}

.order-number {
    color: var(--green);
    font-weight: bold;
    font-size: 16px;
}

.order-date {
    color: var(--muted);
    font-size: 12px;
    margin-top: 5px;
}

.status {
    display: inline-block;
    padding: 7px 12px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}

.pending {background:#fff4d8;color:#966b0b;}
.confirmed {background:#e4f0ff;color:#285d9c;}
.processing {background:#eee8ff;color:#6545a1;}
.shipped {background:#e2f3f3;color:#237575;}
.delivered {background:#e2f5e7;color:#28713d;}
.cancelled {background:#ffe8e7;color:#a33c35;}

.order-content {
    display: grid;
    grid-template-columns: 1.1fr 1fr;
    gap: 25px;
}

.item-details {
    display: flex;
    gap: 15px;
    align-items: center;
}

.item-image,
.item-placeholder {
    width: 95px;
    height: 95px;
    object-fit: cover;
    border-radius: 9px;
    background: #f1f1ed;
    border: 1px solid var(--border);
}

.item-placeholder {
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--muted);
    font-size: 12px;
}

.item-name {
    color: var(--green);
    font-weight: bold;
    margin-bottom: 8px;
}

.price {
    color: #99752d;
    font-weight: bold;
    font-size: 17px;
}

.details h4 {
    color: var(--green);
    font-size: 13px;
    margin-bottom: 10px;
}

.details p {
    color: #66736c;
    font-size: 12px;
    line-height: 1.8;
    overflow-wrap: anywhere;
}

.details strong {
    color: var(--text);
}

/* ADDRESS */

.address {
    margin-top: 20px;
    padding: 16px;
    background: #fafaf7;
    border-radius: 9px;
    border: 1px solid var(--border);
}

.address h4 {
    color: var(--green);
    font-size: 13px;
    margin-bottom: 8px;
}

.address p {
    color: #66736c;
    font-size: 12px;
    line-height: 1.7;
}

/* STATUS UPDATE */

.update-section {
    margin-top: 20px;
    padding-top: 17px;
    border-top: 1px solid var(--border);
}

.update-section h4 {
    color: var(--green);
    font-size: 13px;
    margin-bottom: 12px;
}

.update-form {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.update-form select {
    padding: 11px 12px;
    border: 1px solid var(--border);
    border-radius: 7px;
    min-width: 190px;
    background: white;
}

.update-form button {
    border: none;
    background: var(--green);
    color: white;
    padding: 11px 18px;
    border-radius: 7px;
    cursor: pointer;
}

.update-form button:hover {
    background: var(--green-dark);
}

/* PAYMENT */

.payment-status {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}

.payment-pending {background:#fff4d8;color:#966b0b;}
.payment-paid {background:#e2f5e7;color:#28713d;}
.payment-failed {background:#ffe8e7;color:#a33c35;}
.payment-refunded {background:#eee8ff;color:#6545a1;}
.payment-cancelled {background:#ffe8e7;color:#a33c35;}

.payment-update {
    margin-top: 18px;
    padding: 15px;
    background: #fafaf7;
    border: 1px solid var(--border);
    border-radius: 9px;
}

.payment-update h4 {
    color: var(--green);
    font-size: 13px;
    margin-bottom: 9px;
}

.payment-update p {
    color: var(--muted);
    font-size: 12px;
    line-height: 1.6;
    margin-bottom: 12px;
}

.payment-form button {
    border: none;
    background: #28713d;
    color: white;
    padding: 10px 16px;
    border-radius: 7px;
    cursor: pointer;
    font-weight: bold;
}

.payment-form button:hover {
    background: #1d592f;
}

/* HISTORY */

.history {
    margin-top: 18px;
    padding-top: 15px;
    border-top: 1px solid var(--border);
}

.history summary {
    color: var(--green);
    font-size: 13px;
    font-weight: bold;
    cursor: pointer;
}

.history-entry {
    padding: 10px 0;
    border-bottom: 1px solid #f0f0ec;
    font-size: 12px;
    color: var(--muted);
    line-height: 1.6;
}

.history-entry strong {
    color: var(--green);
}

/* EMPTY */

.empty {
    text-align: center;
    background: white;
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 55px 20px;
    color: var(--muted);
}

.empty h3 {
    font-family: Georgia, serif;
    color: var(--green);
    margin-bottom: 10px;
}

/* CONFIRMATION MODAL */

.modal-overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(5, 24, 18, .68);
    z-index: 9999;
    justify-content: center;
    align-items: center;
    padding: 20px;
}

.modal-overlay.active {
    display: flex;
}

.modal-box {
    width: 100%;
    max-width: 420px;
    background: #fffefa;
    border: 1px solid var(--gold);
    border-radius: 16px;
    padding: 28px;
    text-align: center;
    box-shadow: 0 20px 60px rgba(0,0,0,.25);
    animation: modalAppear .2s ease;
}

@keyframes modalAppear {
    from {
        opacity: 0;
        transform: translateY(12px) scale(.98);
    }
    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

.modal-icon {
    width: 58px;
    height: 58px;
    margin: 0 auto 16px;
    border-radius: 50%;
    background: #f5edda;
    color: #a18342;
    display: flex;
    justify-content: center;
    align-items: center;
    font-size: 27px;
}

.modal-box h2 {
    color: var(--green);
    font-family: Georgia, serif;
    font-size: 25px;
    margin-bottom: 10px;
}

.modal-box p {
    color: var(--muted);
    font-size: 14px;
    line-height: 1.7;
    margin-bottom: 23px;
}

.modal-actions {
    display: flex;
    gap: 12px;
}

.modal-actions button {
    flex: 1;
    min-height: 45px;
    border-radius: 8px;
    font-family: inherit;
    font-weight: bold;
    font-size: 13px;
    cursor: pointer;
}

.modal-cancel {
    background: white;
    border: 1px solid var(--border);
    color: var(--green);
}

.modal-confirm {
    background: var(--green);
    border: 1px solid var(--green);
    color: white;
}

.modal-confirm:hover {
    background: var(--green-dark);
}

/* RESPONSIVE */

@media(max-width:1000px) {
    .stats {
        grid-template-columns: repeat(2,1fr);
    }

    .order-content {
        grid-template-columns: 1fr;
    }
}

@media(max-width:700px) {

    .sidebar {
        width: 100%;
        height: auto;
        position: relative;
        padding: 18px;
    }

    .brand-subtitle {
        margin-bottom: 15px;
    }

    .nav-label {
        display: none;
    }

    .sidebar nav {
        display: flex;
        flex-wrap: wrap;
        gap: 5px;
    }

    .sidebar a,
    .sidebar button {
        width: auto;
        margin: 0;
        padding: 10px;
        font-size: 12px;
    }

    .main {
        margin-left: 0;
        padding: 20px 14px;
    }

    .topbar {
        align-items: flex-start;
        flex-direction: column;
    }

    .page-title {
        font-size: 25px;
    }

    .stats {
        gap: 10px;
    }

    .stat-card {
        padding: 16px;
    }

    .stat-card h2 {
        font-size: 24px;
    }

    .order-card {
        padding: 16px;
    }

    .item-image,
    .item-placeholder {
        width: 75px;
        height: 75px;
    }

    .update-form {
        flex-direction: column;
    }

    .update-form select,
    .update-form button {
        width: 100%;
    }

    .payment-form button {
        width: 100%;
    }

    .modal-box {
        padding: 24px 19px;
    }

    .modal-actions {
        flex-direction: column;
    }
}

</style>

</head>

<body>

<aside class="sidebar">

    <div class="brand">BIDORA</div>

    <div class="brand-subtitle">SELLER STUDIO</div>

    <div class="nav-label">SELLER MENU</div>

    <nav>

        <a href="seller_dashboard.php">Dashboard</a>

        <a href="create_item.php">Post an Item</a>

        <a href="my_items.php">My Auctions</a>

        <a href="seller_results.php">Auction Results</a>

        <a href="seller_orders.php" class="active">Orders</a>

        <button
            type="button"
            onclick="openLogoutModal()"
        >
            Logout
        </button>

    </nav>

</aside>

<main class="main">

    <div class="topbar">

        <div>

            <h1 class="page-title">Customer Orders</h1>

            <p class="page-subtitle">
                Manage orders from buyers who won your auctions.
            </p>

        </div>

        <a href="seller_dashboard.php" class="back-link">
            Back to Dashboard
        </a>

    </div>

    <?php if ($success): ?>

        <div class="message success">
            <?= e($success) ?>
        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="message error">
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <section class="stats">

        <div class="stat-card">
            <p>Total Orders</p>
            <h2><?= $totalOrders ?></h2>
        </div>

        <div class="stat-card">
            <p>Pending Orders</p>
            <h2><?= $pendingOrders ?></h2>
        </div>

        <div class="stat-card">
            <p>In Progress</p>
            <h2><?= $processingOrders ?></h2>
        </div>

        <div class="stat-card">
            <p>Delivered Orders</p>
            <h2><?= $completedOrders ?></h2>
        </div>

    </section>

    <h2 class="section-heading">Your Orders</h2>

    <?php if (empty($orders)): ?>

        <div class="empty">

            <h3>No Customer Orders Yet</h3>

            <p>
                Orders from buyers who win your auctions
                will appear here.
            </p>

        </div>

    <?php else: ?>

        <?php foreach ($orders as $order): ?>

            <?php

            $historyStmt->execute([
                $order["order_id"]
            ]);

            $history = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

            $currentStatus = $order["order_status"];

            $nextStatuses =
                $allowedTransitions[$currentStatus] ?? [];

            $imagePath = !empty($order["item_image"])
                ? "../uploads/" . basename($order["item_image"])
                : "";

            $paymentMethod = $order["payment_method"] ?? "";

            $paymentStatus = $order["payment_status"] ?? "pending";

            $paymentStatusClass = match ($paymentStatus) {
                "pending" => "payment-pending",
                "paid" => "payment-paid",
                "failed" => "payment-failed",
                "refunded" => "payment-refunded",
                "cancelled" => "payment-cancelled",
                default => "payment-pending"
            };

            $canMarkCodPaid = (
                $paymentMethod === "cod" &&
                $paymentStatus === "pending" &&
                $currentStatus === "delivered"
            );

            ?>

            <article class="order-card">

                <div class="order-top">

                    <div>

                        <div class="order-number">
                            Order #<?= (int)$order["order_id"] ?>
                        </div>

                        <div class="order-date">
                            Placed:
                            <?= e(date(
                                "M d, Y h:i A",
                                strtotime($order["created_at"])
                            )) ?>
                        </div>

                    </div>

                    <span class="status <?= e(statusClass($currentStatus)) ?>">
                        <?= e(formatStatus($currentStatus)) ?>
                    </span>

                </div>

                <div class="order-content">

                    <div class="item-details">

                        <?php if ($imagePath): ?>

                            <img
                                src="<?= e($imagePath) ?>"
                                class="item-image"
                                alt="<?= e($order["item_name"]) ?>"
                            >

                        <?php else: ?>

                            <div class="item-placeholder">
                                No Image
                            </div>

                        <?php endif; ?>

                        <div>

                            <div class="item-name">
                                <?= e($order["item_name"]) ?>
                            </div>

                            <div class="price">
                                ₱<?= number_format(
                                    (float)$order["total_amount"],
                                    2
                                ) ?>
                            </div>

                        </div>

                    </div>

                    <div class="details">

                        <h4>Buyer Information</h4>

                        <p>
                            <strong>Name:</strong>
                            <?= e($order["buyer_name"]) ?>
                        </p>

                        <p>
                            <strong>Recipient:</strong>
                            <?= e($order["recipient_name"] ?? "Not available") ?>
                        </p>

                        <p>
                            <strong>Contact:</strong>
                            <?= e($order["mobile_number"] ?? "Not available") ?>
                        </p>

                        <br>

                        <h4>Payment Information</h4>

                        <p>
                            <strong>Method:</strong>
                            <?= e(paymentMethodName($paymentMethod)) ?>
                        </p>

                        <p>
                            <strong>Payment Status:</strong>

                            <span class="payment-status <?= e($paymentStatusClass) ?>">
                                <?= e(formatStatus($paymentStatus)) ?>
                            </span>

                        </p>

                    </div>

                </div>

                <?php if ($canMarkCodPaid): ?>

                    <div class="payment-update">

                        <h4>Update Payment Status</h4>

                        <p>
                            Only mark this payment as Paid after
                            you have actually received the Cash
                            on Delivery payment.
                        </p>

                        <form
                            method="POST"
                            class="payment-form confirm-action-form"
                            data-confirm-message="Have you actually received the Cash on Delivery payment for this delivered order?"
                        >

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= e($_SESSION["csrf_token"]) ?>"
                            >

                            <input
                                type="hidden"
                                name="order_id"
                                value="<?= (int)$order["order_id"] ?>"
                            >

                            <input
                                type="hidden"
                                name="action"
                                value="update_payment"
                            >

                            <button type="submit">
                                Mark Payment as Paid
                            </button>

                        </form>

                    </div>

                <?php elseif (
                    $paymentMethod === "cod" &&
                    $paymentStatus === "pending" &&
                    $currentStatus !== "delivered" &&
                    $currentStatus !== "cancelled"
                ): ?>

                    <div class="payment-update">

                        <h4>COD Payment Not Yet Available</h4>

                        <p>
                            Payment can only be marked as Paid after
                            the order has been delivered.
                        </p>

                    </div>

                <?php elseif (
                    in_array(
                        $paymentMethod,
                        ["gcash", "maya", "card"],
                        true
                    ) &&
                    $paymentStatus === "pending"
                ): ?>

                    <div class="payment-update">

                        <h4>Payment Verification</h4>

                        <p>
                            This payment requires verification through
                            its payment provider. It cannot be manually
                            confirmed here.
                        </p>

                    </div>

                <?php endif; ?>

                <div class="address">

                    <h4>Delivery Address</h4>

                    <?php if (!empty($order["address_id"])): ?>

                        <p>

                            <?= e($order["house_unit_number"] ?? "") ?>

                            <?= e($order["street"] ?? "") ?>,

                            <?= e($order["barangay"] ?? "") ?>,

                            <?= e($order["city_municipality"] ?? "") ?>,

                            <?= e($order["province"] ?? "") ?>,

                            <?= e($order["region"] ?? "") ?>

                            <?= e($order["postal_code"] ?? "") ?>

                        </p>

                    <?php else: ?>

                        <p>Delivery address is not available.</p>

                    <?php endif; ?>

                </div>

                <?php if (!empty($nextStatuses)): ?>

                    <div class="update-section">

                        <h4>Update Order Status</h4>

                        <form
                            method="POST"
                            class="update-form confirm-action-form"
                            data-confirm-message="Are you sure you want to update this order's status?"
                        >

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= e($_SESSION["csrf_token"]) ?>"
                            >

                            <input
                                type="hidden"
                                name="order_id"
                                value="<?= (int)$order["order_id"] ?>"
                            >

                            <input
                                type="hidden"
                                name="action"
                                value="update_order"
                            >

                            <select
                                name="order_status"
                                required
                                onchange="updateConfirmationMessage(this)"
                            >

                                <option value="">
                                    Select new status
                                </option>

                                <?php foreach ($nextStatuses as $nextStatus): ?>

                                    <option value="<?= e($nextStatus) ?>">
                                        <?= e(formatStatus($nextStatus)) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                            <button type="submit">
                                Update Status
                            </button>

                        </form>

                    </div>

                <?php endif; ?>

                <details class="history">

                    <summary>View Order Status History</summary>

                    <?php if (empty($history)): ?>

                        <div class="history-entry">
                            No status history available.
                        </div>

                    <?php else: ?>

                        <?php foreach ($history as $entry): ?>

                            <div class="history-entry">

                                <strong>
                                    <?= e(formatStatus($entry["status"])) ?>
                                </strong>

                                <br>

                                <?= e($entry["note"] ?? "") ?>

                                <br>

                                <?= e(date(
                                    "M d, Y h:i A",
                                    strtotime($entry["created_at"])
                                )) ?>

                            </div>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </details>

            </article>

        <?php endforeach; ?>

    <?php endif; ?>

</main>

<!-- CONFIRMATION MODAL -->

<div
    class="modal-overlay"
    id="confirmationModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="confirmationTitle"
>

    <div class="modal-box">

        <div class="modal-icon">◇</div>

        <h2 id="confirmationTitle">Confirm Action</h2>

        <p id="confirmationMessage">
            Are you sure you want to continue?
        </p>

        <div class="modal-actions">

            <button
                type="button"
                class="modal-cancel"
                onclick="closeConfirmationModal()"
            >
                Go Back
            </button>

            <button
                type="button"
                class="modal-confirm"
                id="confirmActionButton"
                onclick="confirmAction()"
            >
                Yes, Continue
            </button>

        </div>

    </div>

</div>

<!-- LOGOUT MODAL -->

<div
    class="modal-overlay"
    id="logoutModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="logoutTitle"
>

    <div class="modal-box">

        <div class="modal-icon">↗</div>

        <h2 id="logoutTitle">Confirm Logout</h2>

        <p>
            Are you sure you want to log out of your BIDORA seller account?
        </p>

        <div class="modal-actions">

            <button
                type="button"
                class="modal-cancel"
                onclick="closeLogoutModal()"
            >
                Stay Logged In
            </button>

            <form method="POST" action="../auth/logout.php" style="flex:1;">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION["csrf_token"]) ?>"
                >

                <button
                    type="submit"
                    class="modal-confirm"
                    style="width:100%;"
                >
                    Yes, Logout
                </button>

            </form>

        </div>

    </div>

</div>

<script>

const confirmationModal =
    document.getElementById("confirmationModal");

const logoutModal =
    document.getElementById("logoutModal");

const confirmationMessage =
    document.getElementById("confirmationMessage");

const confirmActionButton =
    document.getElementById("confirmActionButton");

let pendingForm = null;

function openConfirmationModal(form, message) {

    pendingForm = form;

    confirmationMessage.textContent = message;

    confirmationModal.classList.add("active");
}

function closeConfirmationModal() {

    confirmationModal.classList.remove("active");

    pendingForm = null;
}

function confirmAction() {

    if (!pendingForm) {
        return;
    }

    const formToSubmit = pendingForm;

    pendingForm = null;

    confirmationModal.classList.remove("active");

    formToSubmit.submit();
}

function updateConfirmationMessage(select) {

    const form = select.closest("form");

    if (!form) {
        return;
    }

    const status = select.value;

    const messages = {
        confirmed: "Are you sure you want to confirm this order?",
        processing: "Are you sure you want to move this order to Processing?",
        shipped: "Are you sure you want to mark this order as Shipped?",
        delivered: "Are you sure you want to mark this order as Delivered?",
        cancelled: "Are you sure you want to cancel this order? Any pending payment will also be cancelled."
    };

    if (messages[status]) {
        form.dataset.confirmMessage = messages[status];
    }
}

// Intercept order and payment forms.
document.querySelectorAll(".confirm-action-form").forEach(function(form) {

    form.addEventListener("submit", function(event) {

        event.preventDefault();

        if (!form.reportValidity()) {
            return;
        }

        const message =
            form.dataset.confirmMessage ||
            "Are you sure you want to continue?";

        openConfirmationModal(form, message);

    });

});

function openLogoutModal() {
    logoutModal.classList.add("active");
}

function closeLogoutModal() {
    logoutModal.classList.remove("active");
}

// Close modals when clicking outside.
confirmationModal.addEventListener("click", function(event) {

    if (event.target === confirmationModal) {
        closeConfirmationModal();
    }

});

logoutModal.addEventListener("click", function(event) {

    if (event.target === logoutModal) {
        closeLogoutModal();
    }

});

// Escape key closes modals.
document.addEventListener("keydown", function(event) {

    if (event.key === "Escape") {
        closeConfirmationModal();
        closeLogoutModal();
    }

});

</script>

</body>
</html>
