
<?php
session_start();

require_once "../config/db.php";

// Buyer-only access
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

function paymentLabel($method) {
    $methods = [
        "cod" => "Cash on Delivery",
        "gcash" => "GCash",
        "maya" => "Maya",
        "card" => "Credit / Debit Card"
    ];

    return $methods[$method] ?? ucfirst((string)$method);
}

function statusLabel($status) {
    return ucwords(str_replace("_", " ", (string)$status));
}

$buyerId = (int)$_SESSION["user_id"];

// CSRF token
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["csrf_token"];

// Handle order cancellation
if (
    $_SERVER["REQUEST_METHOD"] === "POST" &&
    ($_POST["action"] ?? "") === "cancel_order"
) {
    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($csrfToken, $token)
    ) {
        header("Location: my_orders.php?error=invalid_request");
        exit;
    }

    $orderId = filter_var(
        $_POST["order_id"] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$orderId || $orderId <= 0) {
        header("Location: my_orders.php?error=invalid_order");
        exit;
    }

    try {
        $pdo->beginTransaction();

        // Lock the buyer's own order
        $stmt = $pdo->prepare("
            SELECT order_id, order_status
            FROM orders
            WHERE order_id = ?
              AND buyer_id = ?
            FOR UPDATE
        ");

        $stmt->execute([$orderId, $buyerId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            throw new Exception("order_not_found");
        }

        // Only pending and confirmed orders can be cancelled
        if (!in_array(
            $order["order_status"],
            ["pending", "confirmed"],
            true
        )) {
            throw new Exception("not_cancellable");
        }

        // Lock and check payment
        $paymentStmt = $pdo->prepare("
            SELECT payment_status
            FROM payments
            WHERE order_id = ?
            LIMIT 1
            FOR UPDATE
        ");

        $paymentStmt->execute([$orderId]);
        $payment = $paymentStmt->fetch(PDO::FETCH_ASSOC);

        // Paid orders cannot be cancelled through this feature
        if ($payment && $payment["payment_status"] === "paid") {
            throw new Exception("payment_already_paid");
        }

        // Cancel the order
        $updateOrder = $pdo->prepare("
            UPDATE orders
            SET order_status = 'cancelled'
            WHERE order_id = ?
              AND buyer_id = ?
              AND order_status IN ('pending', 'confirmed')
        ");

        $updateOrder->execute([$orderId, $buyerId]);

        if ($updateOrder->rowCount() !== 1) {
            throw new Exception("not_cancellable");
        }

        // Cancel pending payment
        $updatePayment = $pdo->prepare("
            UPDATE payments
            SET
                payment_status = 'cancelled',
                updated_at = CURRENT_TIMESTAMP
            WHERE order_id = ?
              AND payment_status = 'pending'
        ");

        $updatePayment->execute([$orderId]);

        // Save cancellation history
        $historyStmt = $pdo->prepare("
            INSERT INTO order_status_history
                (order_id, status, note, updated_by)
            VALUES (?, 'cancelled', ?, ?)
        ");

        $historyStmt->execute([
            $orderId,
            "Order cancelled by buyer. Pending payment also cancelled.",
            $buyerId
        ]);

        $pdo->commit();

        header("Location: my_orders.php?cancelled=1");
        exit;

    } catch (PDOException $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            "Buyer cancellation database error: " .
            $exception->getMessage()
        );

        header("Location: my_orders.php?error=cancel_failed");
        exit;

    } catch (Exception $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $errorCode = $exception->getMessage();

        $allowedErrors = [
            "order_not_found",
            "not_cancellable",
            "payment_already_paid"
        ];

        if (!in_array($errorCode, $allowedErrors, true)) {
            error_log("Buyer cancellation error: " . $errorCode);
            $errorCode = "cancel_failed";
        }

        header("Location: my_orders.php?error=" . urlencode($errorCode));
        exit;
    }
}

// Fetch buyer orders
$sql = "
    SELECT
        o.*,
        i.item_name AS item_title,
        i.image AS item_image,
        u.full_name AS seller_name,
        p.payment_method,
        p.payment_status
    FROM orders o
    INNER JOIN auction_results ar
        ON o.result_id = ar.result_id
    INNER JOIN items i
        ON ar.item_id = i.item_id
    INNER JOIN users u
        ON o.seller_id = u.user_id
    LEFT JOIN payments p
        ON o.order_id = p.order_id
    WHERE o.buyer_id = ?
    ORDER BY o.created_at DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute([$buyerId]);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$errorMessages = [
    "invalid_request" => "Your request could not be verified. Please try again.",
    "invalid_order" => "Invalid order selected.",
    "order_not_found" => "The order could not be found.",
    "not_cancellable" => "This order can no longer be cancelled.",
    "payment_already_paid" => "This order has already been paid. Please contact BIDORA support for assistance.",
    "cancel_failed" => "Something went wrong while cancelling your order. Please try again."
];

$errorCode = $_GET["error"] ?? "";
$errorMessage = $errorMessages[$errorCode] ?? "";
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>My Orders | BIDORA</title>

<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, sans-serif;
    background: #f5f7f4;
    color: #26352e;
}

header {
    background: #0b4434;
    color: white;
    padding: 22px 7%;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

.logo {
    color: #d6b45c;
    font-family: Georgia, serif;
    font-size: 27px;
    font-weight: bold;
    letter-spacing: 2px;
}

header a {
    color: white;
    text-decoration: none;
    font-size: 14px;
}

.container {
    width: 90%;
    max-width: 1100px;
    margin: 40px auto;
}

.heading {
    margin-bottom: 25px;
}

.heading h1 {
    font-family: Georgia, serif;
    color: #0b4434;
    margin-bottom: 8px;
}

.heading p {
    color: #718078;
    font-size: 14px;
}

.success-message,
.error-message {
    padding: 15px;
    border-radius: 8px;
    margin-bottom: 22px;
    font-size: 14px;
    line-height: 1.6;
}

.success-message {
    background: #e6f4e9;
    border: 1px solid #b8ddc0;
    color: #23683a;
}

.error-message {
    background: #fff0ed;
    border: 1px solid #edc5bc;
    color: #a33c2e;
}

.order-card {
    background: white;
    border-radius: 12px;
    padding: 22px;
    margin-bottom: 22px;
    box-shadow: 0 3px 14px rgba(0,0,0,0.05);
}

.order-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    border-bottom: 1px solid #e8eee9;
    padding-bottom: 15px;
    margin-bottom: 18px;
}

.order-number {
    color: #0b4434;
    font-weight: bold;
}

.status {
    display: inline-block;
    background: #edf4ef;
    color: #0b4434;
    padding: 7px 13px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
}

.status.cancelled {
    background: #ffe8e7;
    color: #a33c35;
}

.status.delivered {
    background: #e3f3e8;
    color: #247447;
}

.status.shipped {
    background: #e7efff;
    color: #315b9b;
}

.status.processing {
    background: #fff4dc;
    color: #94702b;
}

.payment-status {
    display: inline-block;
    padding: 6px 11px;
    border-radius: 6px;
    font-size: 12px;
    font-weight: bold;
    background: #fff4dc;
    color: #94702b;
}

.payment-status.paid {
    background: #e3f3e8;
    color: #247447;
}

.payment-status.cancelled {
    background: #ffe8e7;
    color: #a33c35;
}

.payment-status.failed,
.payment-status.refunded {
    background: #edf0f2;
    color: #596b60;
}

.item {
    display: flex;
    gap: 18px;
    align-items: center;
    margin-bottom: 20px;
}

.item img {
    width: 105px;
    height: 105px;
    object-fit: cover;
    border-radius: 9px;
    background: #f0f0f0;
}

.item-info h3 {
    color: #0b4434;
    margin-bottom: 7px;
}

.item-info p {
    color: #78847d;
    font-size: 13px;
    margin-top: 5px;
}

.details {
    background: #fafbf9;
    border-radius: 9px;
    padding: 16px;
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 15px;
}

.detail small {
    display: block;
    color: #87928b;
    margin-bottom: 5px;
}

.detail strong {
    color: #34443b;
    font-size: 14px;
    overflow-wrap: anywhere;
}

.total {
    color: #0b4434 !important;
    font-size: 19px !important;
}

.cancel-btn {
    display: inline-block;
    margin-top: 18px;
    background: #fff0ed;
    color: #a33c2e;
    border: 1px solid #e7b9af;
    padding: 11px 18px;
    border-radius: 7px;
    font-size: 13px;
    font-weight: bold;
    cursor: pointer;
}

.cancel-btn:hover {
    background: #a33c2e;
    color: white;
}

.cancel-note {
    color: #87928b;
    font-size: 12px;
    margin-top: 15px;
}

.cancelled-note {
    margin-top: 16px;
    padding: 12px 14px;
    border-radius: 8px;
    background: #fff5f3;
    color: #a33c35;
    border: 1px solid #f0d1cc;
    font-size: 13px;
    line-height: 1.6;
}

.empty {
    background: white;
    text-align: center;
    padding: 55px 20px;
    border-radius: 12px;
}

.empty h2 {
    color: #0b4434;
    margin-bottom: 10px;
}

.empty p {
    color: #78847d;
    margin-bottom: 20px;
}

.shop-btn {
    display: inline-block;
    background: #0b4434;
    color: white;
    padding: 12px 22px;
    border-radius: 7px;
    text-decoration: none;
}

/* Custom confirmation modal */

.modal-overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(12, 28, 21, 0.62);
    z-index: 9999;
    justify-content: center;
    align-items: center;
    padding: 18px;
}

.modal-overlay.show {
    display: flex;
}

.modal-box {
    background: white;
    width: 100%;
    max-width: 390px;
    padding: 28px;
    border-radius: 13px;
    text-align: center;
    box-shadow: 0 12px 40px rgba(0,0,0,0.2);
}

.modal-icon {
    width: 52px;
    height: 52px;
    margin: 0 auto 15px;
    background: #fff0ed;
    color: #a33c2e;
    border-radius: 50%;
    display: flex;
    justify-content: center;
    align-items: center;
    font-size: 25px;
    font-weight: bold;
}

.modal-box h2 {
    font-family: Georgia, serif;
    color: #0b4434;
    margin-bottom: 10px;
}

.modal-box p {
    color: #718078;
    font-size: 14px;
    line-height: 1.6;
    margin-bottom: 22px;
}

.modal-actions {
    display: flex;
    gap: 10px;
}

.modal-actions button {
    flex: 1;
    padding: 12px 10px;
    border-radius: 7px;
    border: none;
    cursor: pointer;
    font-weight: bold;
    font-size: 13px;
}

.keep-btn {
    background: #edf2ee;
    color: #0b4434;
}

.confirm-cancel-btn {
    background: #a33c2e;
    color: white;
}

@media(max-width: 600px) {
    .container {
        width: 94%;
        margin: 25px auto;
    }

    .details {
        grid-template-columns: 1fr;
    }

    .item img {
        width: 80px;
        height: 80px;
    }

    .order-card {
        padding: 16px;
    }

    .modal-box {
        padding: 23px 19px;
    }
}
</style>
</head>

<body>

<header>
    <div class="logo">BIDORA</div>
    <a href="bidder_dashboard.php">← Back to Dashboard</a>
</header>

<div class="container">

    <div class="heading">
        <h1>My Orders</h1>
        <p>View and track your purchased auction items.</p>
    </div>

    <?php if (isset($_GET["cancelled"])): ?>
        <div class="success-message">
            Your order and its pending payment have been successfully cancelled.
        </div>
    <?php endif; ?>

    <?php if ($errorMessage !== ""): ?>
        <div class="error-message">
            <?= e($errorMessage) ?>
        </div>
    <?php endif; ?>

    <?php if (empty($orders)): ?>

        <div class="empty">
            <h2>No Orders Yet</h2>
            <p>Your purchased auction items will appear here.</p>
            <a href="marketplace.php" class="shop-btn">Explore Marketplace</a>
        </div>

    <?php else: ?>

        <?php foreach ($orders as $order): ?>

            <?php
            $orderStatus = $order["order_status"];
            $paymentStatus = $order["payment_status"] ?? "pending";

            $canCancel = (
                in_array($orderStatus, ["pending", "confirmed"], true) &&
                $paymentStatus !== "paid"
            );

            $orderStatusClass = in_array(
                $orderStatus,
                ["cancelled", "delivered", "shipped", "processing"],
                true
            ) ? $orderStatus : "";

            $paymentStatusClass = in_array(
                $paymentStatus,
                ["paid", "cancelled", "failed", "refunded"],
                true
            ) ? $paymentStatus : "";
            ?>

            <div class="order-card">

                <div class="order-top">
                    <div class="order-number">
                        Order #<?= e($order["order_id"]) ?>
                    </div>

                    <span class="status <?= e($orderStatusClass) ?>">
                        <?= e(statusLabel($orderStatus)) ?>
                    </span>
                </div>

                <div class="item">

                    <?php if (!empty($order["item_image"])): ?>
                        <img
                            src="../uploads/<?= e(basename($order["item_image"])) ?>"
                            alt="<?= e($order["item_title"]) ?>"
                        >
                    <?php else: ?>
                        <img
                            src="https://placehold.co/105x105?text=BIDORA"
                            alt="No image"
                        >
                    <?php endif; ?>

                    <div class="item-info">
                        <h3><?= e($order["item_title"]) ?></h3>
                        <p>Seller: <?= e($order["seller_name"]) ?></p>
                        <p>Payment: <?= e(paymentLabel($order["payment_method"])) ?></p>
                    </div>

                </div>

                <div class="details">

                    <div class="detail">
                        <small>Recipient</small>
                        <strong><?= e($order["recipient_name"]) ?></strong>
                    </div>

                    <div class="detail">
                        <small>Contact Number</small>
                        <strong><?= e($order["mobile_number"]) ?></strong>
                    </div>

                    <div class="detail">
                        <small>Delivery Address</small>
                        <strong>
                            <?= e($order["house_unit_number"]) ?>
                            <?= e($order["street"]) ?>,
                            <?= e($order["barangay"]) ?>,
                            <?= e($order["city_municipality"]) ?>,
                            <?= e($order["province"]) ?>,
                            <?= e($order["region"]) ?>,
                            <?= e($order["postal_code"]) ?>
                        </strong>
                    </div>

                    <div class="detail">
                        <small>Payment Status</small>
                        <strong>
                            <span class="payment-status <?= e($paymentStatusClass) ?>">
                                <?= e(statusLabel($paymentStatus)) ?>
                            </span>
                        </strong>
                    </div>

                    <div class="detail">
                        <small>Order Total</small>
                        <strong class="total">
                            ₱<?= number_format((float)$order["total_amount"], 2) ?>
                        </strong>
                    </div>

                    <div class="detail">
                        <small>Order Date</small>
                        <strong><?= e($order["created_at"]) ?></strong>
                    </div>

                </div>

                <?php if ($orderStatus === "cancelled"): ?>

                    <div class="cancelled-note">
                        This order has been cancelled.
                        <?php if ($paymentStatus === "cancelled"): ?>
                            Its pending payment has also been cancelled.
                        <?php elseif ($paymentStatus === "paid"): ?>
                            This order was already marked as paid. Please contact BIDORA support for assistance.
                        <?php endif; ?>
                    </div>

                <?php elseif ($canCancel): ?>

                    <button
                        type="button"
                        class="cancel-btn"
                        onclick="openCancelModal(<?= (int)$order['order_id'] ?>)"
                    >
                        Cancel Order
                    </button>

                    <p class="cancel-note">
                        You can cancel this order while it is Pending or Confirmed.
                    </p>

                <?php endif; ?>

            </div>

        <?php endforeach; ?>

    <?php endif; ?>

</div>

<!-- Cancellation Confirmation Modal -->

<div class="modal-overlay" id="cancelModal">

    <div class="modal-box">

        <div class="modal-icon">!</div>

        <h2>Cancel This Order?</h2>

        <p>
            Are you sure you want to cancel this order?
            Its pending payment will also be cancelled.
            This action cannot be undone.
        </p>

        <form method="POST" action="my_orders.php">

            <input type="hidden" name="action" value="cancel_order">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($csrfToken) ?>"
            >

            <input
                type="hidden"
                name="order_id"
                id="cancelOrderId"
                value=""
            >

            <div class="modal-actions">

                <button
                    type="button"
                    class="keep-btn"
                    onclick="closeCancelModal()"
                >
                    Keep Order
                </button>

                <button
                    type="submit"
                    class="confirm-cancel-btn"
                >
                    Yes, Cancel
                </button>

            </div>

        </form>

    </div>

</div>

<script>
const cancelModal = document.getElementById("cancelModal");
const cancelOrderId = document.getElementById("cancelOrderId");

function openCancelModal(orderId) {
    cancelOrderId.value = orderId;
    cancelModal.classList.add("show");
}

function closeCancelModal() {
    cancelModal.classList.remove("show");
    cancelOrderId.value = "";
}

cancelModal.addEventListener("click", function(event) {
    if (event.target === cancelModal) {
        closeCancelModal();
    }
});

document.addEventListener("keydown", function(event) {
    if (event.key === "Escape") {
        closeCancelModal();
    }
});
</script>

</body>
</html>
