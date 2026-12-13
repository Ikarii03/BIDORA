<?php
session_start();

require_once "../config/db.php";
require_once "../config/auction.php";

// Buyer-only access
if (
    !isset($_SESSION["user_id"]) ||
    ($_SESSION["role"] ?? "") !== "bidder"
) {
    header("Location: ../auth/login.php");
    exit;
}

$buyerId = (int) $_SESSION["user_id"];

finalizeExpiredAuctions($pdo);

function e($value)
{
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

function orderStatusLabel($status)
{
    $labels = [
        "pending" => "Pending",
        "confirmed" => "Confirmed",
        "processing" => "Processing",
        "shipped" => "Shipped",
        "delivered" => "Delivered",
        "cancelled" => "Cancelled"
    ];

    return $labels[$status] ?? "Unknown";
}

function paymentStatusLabel($status)
{
    $labels = [
        "pending" => "Pending",
        "paid" => "Paid",
        "failed" => "Failed",
        "refunded" => "Refunded",
        "cancelled" => "Cancelled"
    ];

    return $labels[$status] ?? "Not recorded";
}

function paymentMethodLabel($method)
{
    $labels = [
        "cod" => "Cash on Delivery",
        "gcash" => "GCash",
        "maya" => "Maya",
        "card" => "Credit / Debit Card"
    ];

    return $labels[$method] ?? "Not recorded";
}

// Retrieve the buyer's won auctions and their latest matching order/payment.
$sql = "
    SELECT
        ar.result_id,
        ar.item_id,
        ar.winning_amount,
        ar.completed_at,

        i.item_name,
        i.image,

        seller.username AS seller_username,
        seller.full_name AS seller_name,

        o.order_id,
        o.order_status,

        p.payment_method,
        p.payment_status

    FROM auction_results ar

    INNER JOIN items i
        ON ar.item_id = i.item_id

    LEFT JOIN users seller
        ON i.seller_id = seller.user_id

    LEFT JOIN orders o
        ON o.order_id = (
            SELECT MAX(o2.order_id)
            FROM orders o2
            WHERE o2.result_id = ar.result_id
              AND o2.buyer_id = :order_buyer_id
        )

    LEFT JOIN payments p
        ON p.order_id = o.order_id

    WHERE ar.winner_id = :buyer_id

    ORDER BY ar.completed_at DESC
";

$stmt = $pdo->prepare($sql);

$stmt->execute([
    ":order_buyer_id" => $buyerId,
    ":buyer_id" => $buyerId
]);

$auctions = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Won Auctions | BIDORA</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: "DM Sans", sans-serif;
            background: #f5f7f3;
            color: #24342d;
        }

        .topbar {
            background: #0b4434;
            color: white;
            padding: 20px 7%;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
        }

        .logo {
            font-family: "Playfair Display", serif;
            font-size: 27px;
            font-weight: 700;
            letter-spacing: 1px;
            color: #e5c777;
        }

        .back-link {
            color: white;
            text-decoration: none;
            font-size: 14px;
            font-weight: 600;
        }

        .back-link:hover {
            color: #e5c777;
        }

        .container {
            width: 86%;
            max-width: 1200px;
            margin: 45px auto;
        }

        .page-heading {
            margin-bottom: 30px;
        }

        .page-heading h1 {
            font-family: "Playfair Display", serif;
            color: #0b4434;
            font-size: 34px;
            margin-bottom: 8px;
        }

        .page-heading p {
            color: #718078;
            font-size: 14px;
            line-height: 1.6;
        }

        .auction-list {
            display: flex;
            flex-direction: column;
            gap: 22px;
        }

        .auction-card {
            background: white;
            border: 1px solid #e6ebe5;
            border-radius: 16px;
            padding: 22px;
            display: grid;
            grid-template-columns: 190px 1fr;
            gap: 25px;
            box-shadow: 0 5px 18px rgba(20, 55, 40, 0.045);
        }

        .auction-image {
            width: 100%;
            height: 180px;
            border-radius: 12px;
            object-fit: cover;
            background: #edf1eb;
        }

        .image-placeholder {
            width: 100%;
            height: 180px;
            border-radius: 12px;
            background: #edf1eb;
            color: #829087;
            display: flex;
            justify-content: center;
            align-items: center;
            font-size: 13px;
        }

        .auction-content {
            min-width: 0;
        }

        .auction-content h2 {
            font-family: "Playfair Display", serif;
            color: #123f32;
            font-size: 23px;
            margin-bottom: 13px;
        }

        .auction-details {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px 20px;
            margin-bottom: 17px;
        }

        .detail-label {
            display: block;
            color: #849087;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            margin-bottom: 5px;
        }

        .detail-value {
            color: #34483d;
            font-size: 14px;
            font-weight: 600;
            overflow-wrap: anywhere;
        }

        .winning-amount {
            color: #a47c27;
            font-size: 19px;
            font-weight: 700;
        }

        .order-panel {
            border-top: 1px solid #edf0eb;
            padding-top: 16px;
            margin-top: 5px;
        }

        .order-panel h3 {
            color: #123f32;
            font-size: 14px;
            margin-bottom: 12px;
        }

        .status-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 15px;
        }

        .status-item {
            background: #f7f9f6;
            border: 1px solid #e9eee7;
            border-radius: 9px;
            padding: 11px 12px;
        }

        .status-item span {
            display: block;
            color: #829087;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 6px;
        }

        .status-item strong {
            font-size: 13px;
            color: #34483d;
        }

        .status-ready {
            color: #176b45 !important;
        }

        .status-cancelled {
            color: #b54747 !important;
        }

        .status-paid {
            color: #176b45 !important;
        }

        .status-pending {
            color: #a47c27 !important;
        }

        .status-failed {
            color: #b54747 !important;
        }

        .status-refunded {
            color: #536a9b !important;
        }

        .status-unknown {
            color: #718078 !important;
        }

        .action-link {
            display: inline-block;
            background: #0b4434;
            color: white;
            text-decoration: none;
            padding: 11px 19px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 700;
            transition: 0.2s;
        }

        .action-link:hover {
            background: #17634b;
        }

        .cancelled-note {
            background: #fff5f4;
            border: 1px solid #f1d8d5;
            color: #9e4440;
            border-radius: 9px;
            padding: 12px;
            font-size: 13px;
            line-height: 1.6;
        }

        .empty-state {
            background: white;
            border: 1px solid #e6ebe5;
            border-radius: 15px;
            padding: 55px 25px;
            text-align: center;
        }

        .empty-state h2 {
            font-family: "Playfair Display", serif;
            color: #123f32;
            font-size: 24px;
            margin-bottom: 10px;
        }

        .empty-state p {
            color: #718078;
            font-size: 14px;
            margin-bottom: 20px;
        }

        @media (max-width: 700px) {
            .topbar {
                padding: 17px 5%;
            }

            .container {
                width: 92%;
                margin: 30px auto;
            }

            .page-heading h1 {
                font-size: 28px;
            }

            .auction-card {
                grid-template-columns: 1fr;
                padding: 16px;
                gap: 17px;
            }

            .auction-image,
            .image-placeholder {
                height: 210px;
            }

            .auction-content h2 {
                font-size: 21px;
            }

            .auction-details,
            .status-grid {
                grid-template-columns: 1fr 1fr;
            }
        }

        @media (max-width: 420px) {
            .auction-details,
            .status-grid {
                grid-template-columns: 1fr;
            }

            .logo {
                font-size: 23px;
            }

            .back-link {
                font-size: 12px;
            }
        }
    </style>
</head>

<body>

<header class="topbar">
    <div class="logo">BIDORA</div>

    <a href="bidder_dashboard.php" class="back-link">
        Back to Dashboard
    </a>
</header>

<main class="container">

    <section class="page-heading">
        <h1>My Won Auctions</h1>
        <p>
            View the auctions you have won, your order information,
            and your payment status.
        </p>
    </section>

    <?php if (empty($auctions)): ?>

        <div class="empty-state">
            <h2>No Won Auctions Yet</h2>
            <p>
                Auctions you win will appear here.
            </p>

            <a href="marketplace.php" class="action-link">
                Browse Marketplace
            </a>
        </div>

    <?php else: ?>

        <div class="auction-list">

            <?php foreach ($auctions as $auction): ?>

                <?php
                    $hasOrder = !empty($auction["order_id"]);

                    $orderStatus = $auction["order_status"] ?? "";
                    $paymentStatus = $auction["payment_status"] ?? "";
                    $paymentMethod = $auction["payment_method"] ?? "";

                    $orderStatusClass = "status-unknown";
                    $paymentStatusClass = "status-unknown";

                    if ($orderStatus === "cancelled") {
                        $orderStatusClass = "status-cancelled";
                    } elseif ($hasOrder) {
                        $orderStatusClass = "status-ready";
                    }

                    if ($paymentStatus === "paid") {
                        $paymentStatusClass = "status-paid";
                    } elseif ($paymentStatus === "pending") {
                        $paymentStatusClass = "status-pending";
                    } elseif ($paymentStatus === "failed") {
                        $paymentStatusClass = "status-failed";
                    } elseif ($paymentStatus === "refunded") {
                        $paymentStatusClass = "status-refunded";
                    } elseif ($paymentStatus === "cancelled") {
                        $paymentStatusClass = "status-cancelled";
                    }

                    $imageName = !empty($auction["image"])
                        ? basename($auction["image"])
                        : "";

                    $imagePath = $imageName !== ""
                        ? "../uploads/" . rawurlencode($imageName)
                        : "";
                ?>

                <article class="auction-card">

                    <div>
                        <?php if ($imagePath !== ""): ?>

                            <img
                                src="<?php echo e($imagePath); ?>"
                                alt="<?php echo e($auction["item_name"]); ?>"
                                class="auction-image"
                            >

                        <?php else: ?>

                            <div class="image-placeholder">
                                No Image Available
                            </div>

                        <?php endif; ?>
                    </div>

                    <div class="auction-content">

                        <h2><?php echo e($auction["item_name"]); ?></h2>

                        <div class="auction-details">

                            <div>
                                <span class="detail-label">
                                    Winning Amount
                                </span>

                                <span class="detail-value winning-amount">
                                    ₱<?php echo number_format((float)$auction["winning_amount"], 2); ?>
                                </span>
                            </div>

                            <div>
                                <span class="detail-label">
                                    Seller
                                </span>

                                <span class="detail-value">
                                    <?php
                                        echo e(
                                            $auction["seller_name"]
                                            ?: $auction["seller_username"]
                                            ?: "Seller"
                                        );
                                    ?>
                                </span>
                            </div>

                            <div>
                                <span class="detail-label">
                                    Auction Completed
                                </span>

                                <span class="detail-value">
                                    <?php
                                        echo !empty($auction["completed_at"])
                                            ? e(date("M d, Y h:i A", strtotime($auction["completed_at"])))
                                            : "Not available";
                                    ?>
                                </span>
                            </div>

                            <div>
                                <span class="detail-label">
                                    Result ID
                                </span>

                                <span class="detail-value">
                                    #<?php echo (int)$auction["result_id"]; ?>
                                </span>
                            </div>

                        </div>

                        <div class="order-panel">

                            <?php if (!$hasOrder): ?>

                                <h3>Checkout Status</h3>

                                <div class="status-grid">
                                    <div class="status-item">
                                        <span>Order Status</span>
                                        <strong class="status-ready">
                                            Ready for Checkout
                                        </strong>
                                    </div>

                                    <div class="status-item">
                                        <span>Payment Status</span>
                                        <strong class="status-unknown">
                                            Not Started
                                        </strong>
                                    </div>
                                </div>

                                <a
                                    href="checkout.php?result_id=<?php echo (int)$auction["result_id"]; ?>"
                                    class="action-link"
                                >
                                    Proceed to Checkout
                                </a>

                            <?php else: ?>

                                <h3>Order Information</h3>

                                <div class="status-grid">

                                    <div class="status-item">
                                        <span>Order Number</span>

                                        <strong>
                                            #<?php echo (int)$auction["order_id"]; ?>
                                        </strong>
                                    </div>

                                    <div class="status-item">
                                        <span>Order Status</span>

                                        <strong class="<?php echo e($orderStatusClass); ?>">
                                            <?php echo e(orderStatusLabel($orderStatus)); ?>
                                        </strong>
                                    </div>

                                    <div class="status-item">
                                        <span>Payment Method</span>

                                        <strong>
                                            <?php
                                                echo e(
                                                    paymentMethodLabel($paymentMethod)
                                                );
                                            ?>
                                        </strong>
                                    </div>

                                    <div class="status-item">
                                        <span>Payment Status</span>

                                        <strong class="<?php echo e($paymentStatusClass); ?>">
                                            <?php
                                                echo e(
                                                    paymentStatusLabel($paymentStatus)
                                                );
                                            ?>
                                        </strong>
                                    </div>

                                </div>

                                <?php if ($orderStatus === "cancelled"): ?>

                                    <div class="cancelled-note">
                                        This order has been cancelled.
                                        The cancelled order remains in your
                                        records and cannot be checked out again.
                                    </div>

                                <?php else: ?>

                                    <a href="my_orders.php" class="action-link">
                                        View My Orders
                                    </a>

                                <?php endif; ?>

                            <?php endif; ?>

                        </div>

                    </div>

                </article>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>

</main>

</body>
</html>