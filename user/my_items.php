
<?php
session_start();

require_once "../config/db.php";

// Validate seller session.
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

// Verify the seller's current role and approval status in the database.
$accountCheck = $pdo->prepare(
    "SELECT role, seller_status
     FROM users
     WHERE user_id = :user_id
     LIMIT 1"
);

$accountCheck->execute([
    ":user_id" => $sellerId
]);

$account = $accountCheck->fetch(PDO::FETCH_ASSOC);

if (
    !$account ||
    $account["role"] !== "seller" ||
    $account["seller_status"] !== "approved"
) {
    session_unset();
    session_destroy();
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/auction.php";

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// Finalize auctions that have already expired.
finalizeExpiredAuctions($pdo);

// Generate CSRF token.
if (
    !isset($_SESSION["csrf_token"]) ||
    !is_string($_SESSION["csrf_token"]) ||
    $_SESSION["csrf_token"] === ""
) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// Handle cancellation messages.
$notice = $_SESSION["my_items_notice"] ?? "";
$noticeType = $_SESSION["my_items_notice_type"] ?? "";

if (!is_string($notice)) {
    $notice = "";
}

if (!in_array($noticeType, ["success", "error"], true)) {
    $noticeType = "error";
}

unset(
    $_SESSION["my_items_notice"],
    $_SESSION["my_items_notice_type"]
);

// Handle auction cancellation.
if (
    $_SERVER["REQUEST_METHOD"] === "POST" &&
    ($_POST["action"] ?? "") === "cancel_auction"
) {
    try {

        // Verify CSRF token safely.
        $submittedToken = $_POST["csrf_token"] ?? "";
        $sessionToken = $_SESSION["csrf_token"] ?? "";

        if (
            !is_string($submittedToken) ||
            !is_string($sessionToken) ||
            $submittedToken === "" ||
            !hash_equals($sessionToken, $submittedToken)
        ) {
            throw new Exception(
                "Invalid request. Please refresh the page and try again."
            );
        }

        // Validate auction ID.
        $itemId = filter_var(
            $_POST["item_id"] ?? null,
            FILTER_VALIDATE_INT
        );

        if ($itemId === false || $itemId <= 0) {
            throw new Exception("Invalid auction selected.");
        }

        $pdo->beginTransaction();

        // Lock the auction and verify ownership.
        $check = $pdo->prepare(
            "SELECT item_id, item_name, status, end_date
             FROM items
             WHERE item_id = :item_id
               AND seller_id = :seller_id
             FOR UPDATE"
        );

        $check->execute([
            ":item_id" => $itemId,
            ":seller_id" => $sellerId
        ]);

        $auction = $check->fetch(PDO::FETCH_ASSOC);

        if (!$auction) {
            throw new Exception(
                "Auction not found or you do not own this listing."
            );
        }

        // Only active auctions may be cancelled.
        if ($auction["status"] !== "active") {
            throw new Exception(
                "Only active auctions can be cancelled."
            );
        }

        // Prevent cancellation after the auction deadline.
        if (strtotime($auction["end_date"]) <= time()) {
            throw new Exception(
                "This auction has already expired and cannot be cancelled."
            );
        }

        // Update only if the auction is still active and not expired.
        $update = $pdo->prepare(
            "UPDATE items
             SET status = 'cancelled'
             WHERE item_id = :item_id
               AND seller_id = :seller_id
               AND status = 'active'
               AND end_date > NOW()"
        );

        $update->execute([
            ":item_id" => $itemId,
            ":seller_id" => $sellerId
        ]);

        if ($update->rowCount() !== 1) {
            throw new Exception(
                "The auction could not be cancelled. Please refresh and try again."
            );
        }

        $pdo->commit();

        $_SESSION["my_items_notice"] =
            "Auction successfully cancelled.";

        $_SESSION["my_items_notice_type"] = "success";

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log("BIDORA auction cancellation error: " . $e->getMessage());

        $_SESSION["my_items_notice"] = $e instanceof PDOException
            ? "A database error occurred. Please try again."
            : $e->getMessage();

        $_SESSION["my_items_notice_type"] = "error";
    }

    // Prevent accidental form resubmission.
    header("Location: my_items.php");
    exit;
}

// Retrieve the seller's auctions.
$stmt = $pdo->prepare(
    "SELECT
        items.*,
        (
            SELECT COUNT(*)
            FROM bids
            WHERE bids.item_id = items.item_id
        ) AS total_bids
     FROM items
     WHERE seller_id = :seller_id
     ORDER BY created_at DESC"
);

$stmt->execute([
    ":seller_id" => $sellerId
]);

$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>BIDORA | My Auctions</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">

    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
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

        html {
            width: 100%;
            overflow-x: hidden;
        }

        body {
            background: var(--background);
            color: var(--emerald);
            font-family: 'DM Sans', Arial, sans-serif;
            min-height: 100vh;
            width: 100%;
            overflow-x: hidden;
        }

        /* HEADER */

        header {
            background: var(--emerald-dark);
            padding: 18px 8%;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            border-bottom: 3px solid var(--gold);
            box-shadow: 0 4px 18px rgba(12, 43, 33, 0.12);
        }

        .logo {
            color: var(--gold-light);
            font-family: 'Playfair Display', serif;
            font-size: 30px;
            font-weight: 700;
            letter-spacing: 3px;
        }

        .header-links {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 25px;
        }

        header a,
        .logout-trigger {
            color: #f4f1e8;
            text-decoration: none;
            font-weight: 600;
            font-size: 14px;
            font-family: inherit;
            transition: 0.2s;
        }

        header a:hover,
        .logout-trigger:hover {
            color: var(--gold-light);
        }

        .logout-trigger {
            background: transparent;
            border: none;
            cursor: pointer;
        }

        /* MAIN */

        .container {
            width: 88%;
            max-width: 1150px;
            margin: 45px auto;
        }

        .eyebrow {
            color: #a18342;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 3px;
            text-transform: uppercase;
        }

        h1 {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            margin: 10px 0;
            font-size: clamp(29px, 4vw, 39px);
            overflow-wrap: anywhere;
        }

        .subtitle {
            color: var(--muted);
            margin-bottom: 25px;
            line-height: 1.8;
            font-size: 14px;
        }

        /* NOTIFICATIONS */

        .notice {
            padding: 15px 18px;
            border-radius: 9px;
            margin-bottom: 22px;
            font-size: 13px;
            font-weight: 700;
            line-height: 1.6;
        }

        .notice.success {
            background: #e4f3e8;
            border: 1px solid #c8e6d0;
            color: #247447;
        }

        .notice.error {
            background: #fff0ed;
            border: 1px solid #f0d0c9;
            color: #a13e35;
        }

        /* TOP ACTIONS */

        .top-links {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 32px;
        }

        .top-links a {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            min-height: 46px;
            padding: 12px 20px;
            background: var(--emerald);
            color: white;
            border-radius: 7px;
            text-decoration: none;
            font-weight: 700;
            font-size: 13px;
            text-align: center;
            transition: 0.2s;
        }

        .top-links a.primary {
            background: var(--gold);
            color: var(--emerald-dark);
        }

        .top-links a:hover {
            background: #1d5a43;
            color: white;
            transform: translateY(-2px);
        }

        .top-links a.primary:hover {
            background: #d9b96f;
            color: var(--emerald-dark);
        }

        /* AUCTION GRID */

        .auction-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 23px;
            width: 100%;
        }

        .auction-card {
            min-width: 0;
            background: var(--ivory);
            border: 1px solid var(--border);
            border-radius: 15px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            box-shadow: 0 8px 25px rgba(24, 59, 45, 0.045);
            transition: 0.25s;
        }

        .auction-card:hover {
            border-color: var(--gold);
            box-shadow: 0 12px 28px rgba(24, 59, 45, 0.09);
            transform: translateY(-3px);
        }

        .auction-card img {
            display: block;
            width: 100%;
            height: 210px;
            object-fit: cover;
            background: #edf2eb;
        }

        .no-image {
            height: 210px;
            display: flex;
            justify-content: center;
            align-items: center;
            flex-direction: column;
            gap: 10px;
            padding: 15px;
            text-align: center;
            color: #829387;
            background: #edf2eb;
            font-size: 13px;
        }

        .no-image span {
            font-size: 38px;
            color: var(--gold);
        }

        /* CARD CONTENT */

        .card-content {
            padding: 21px;
            flex: 1;
            min-width: 0;
        }

        .card-content h2 {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            font-size: 21px;
            line-height: 1.4;
            margin-bottom: 13px;
            overflow-wrap: anywhere;
        }

        .card-content p {
            margin-bottom: 11px;
            color: #68796d;
            font-size: 13px;
            line-height: 1.7;
            overflow-wrap: anywhere;
        }

        .card-content p strong {
            color: var(--emerald);
        }

        .current-price {
            color: #a18342 !important;
            font-weight: 800;
            font-size: 15px !important;
        }

        /* STATUS */

        .status {
            display: inline-block;
            padding: 7px 12px;
            border-radius: 30px;
            background: #e4f3e8;
            color: #247447;
            border: 1px solid #c8e6d0;
            font-size: 11px;
            font-weight: 800;
            margin-bottom: 15px;
        }

        .ended {
            background: #fff0ed;
            color: #a13e35;
            border-color: #f0d0c9;
        }

        .cancelled {
            background: #f0eeee;
            color: #686868;
            border-color: #dedede;
        }

        /* CANCEL BUTTON */

        .cancel-auction-btn {
            display: block;
            width: 100%;
            min-height: 43px;
            margin-top: 17px;
            padding: 11px 15px;
            border: 1px solid #e4bdb6;
            border-radius: 7px;
            background: #fff5f2;
            color: #a13e35;
            font-family: inherit;
            font-size: 13px;
            font-weight: 800;
            cursor: pointer;
            transition: 0.2s;
        }

        .cancel-auction-btn:hover {
            background: #a13e35;
            color: white;
            border-color: #a13e35;
        }

        .cancelled-note {
            margin-top: 15px;
            padding: 11px;
            border-radius: 7px;
            background: #f0eeee;
            color: #686868;
            font-size: 12px;
            line-height: 1.6;
        }

        /* EMPTY STATE */

        .empty {
            background: var(--ivory);
            padding: 45px 25px;
            border: 1px solid var(--border);
            border-radius: 14px;
            color: var(--muted);
            line-height: 1.8;
            text-align: center;
            box-shadow: 0 8px 25px rgba(24, 59, 45, 0.045);
        }

        .empty-icon {
            font-size: 45px;
            color: var(--gold);
            margin-bottom: 12px;
        }

        .empty h2 {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            font-size: 25px;
            margin-bottom: 10px;
        }

        .empty p {
            font-size: 14px;
            margin-bottom: 18px;
        }

        .empty a {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 46px;
            padding: 12px 20px;
            background: var(--emerald);
            color: white;
            border-radius: 7px;
            text-decoration: none;
            font-weight: 700;
            font-size: 13px;
        }

        .empty a:hover {
            background: #1d5a43;
        }

        /* MODAL OVERLAY */

        .modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 1000;
            background: rgba(5, 25, 19, 0.65);
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .modal-overlay.show {
            display: flex;
        }

        .confirm-modal {
            width: 100%;
            max-width: 430px;
            background: var(--ivory);
            border-radius: 15px;
            border-top: 5px solid var(--gold);
            padding: 28px;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.25);
            animation: modalAppear 0.2s ease;
        }

        @keyframes modalAppear {
            from {
                opacity: 0;
                transform: translateY(12px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .modal-icon {
            width: 49px;
            height: 49px;
            display: flex;
            justify-content: center;
            align-items: center;
            border-radius: 50%;
            background: #fff0ed;
            color: #a13e35;
            font-size: 25px;
            margin-bottom: 17px;
        }

        .confirm-modal h2 {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            font-size: 25px;
            margin-bottom: 10px;
        }

        .confirm-modal p {
            color: #68796d;
            font-size: 13px;
            line-height: 1.8;
            margin-bottom: 13px;
        }

        .modal-item-name {
            display: block;
            padding: 12px;
            margin-bottom: 15px;
            border-radius: 7px;
            background: #f2f4ee;
            color: var(--emerald);
            font-weight: 800;
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        .modal-warning {
            color: #a13e35 !important;
            font-weight: 700;
        }

        .modal-actions {
            display: flex;
            gap: 10px;
            margin-top: 20px;
        }

        .modal-actions button {
            flex: 1;
            min-height: 45px;
            padding: 11px;
            border-radius: 7px;
            font-family: inherit;
            font-size: 13px;
            font-weight: 800;
            cursor: pointer;
            transition: 0.2s;
        }

        .back-btn {
            background: white;
            color: var(--emerald);
            border: 1px solid var(--border);
        }

        .back-btn:hover {
            background: #edf2eb;
        }

        .confirm-cancel-btn {
            background: #a13e35;
            color: white;
            border: 1px solid #a13e35;
        }

        .confirm-cancel-btn:hover {
            background: #842f28;
        }

        .confirm-cancel-btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

        .logout-icon {
            background: #f2f4ee;
            color: var(--emerald);
        }

        .logout-confirm-btn {
            background: var(--emerald);
            color: white;
            border: 1px solid var(--emerald);
        }

        .logout-confirm-btn:hover {
            background: var(--emerald-dark);
        }

        /* FOOTER */

        footer {
            background: var(--emerald-dark);
            color: #d7e1d8;
            text-align: center;
            padding: 25px 15px;
            margin-top: 60px;
            font-size: 12px;
            line-height: 1.7;
        }

        footer strong {
            color: var(--gold-light);
            font-family: 'Playfair Display', serif;
            font-size: 17px;
            letter-spacing: 2px;
        }

        /* TABLET */

        @media (max-width: 1024px) {
            header {
                padding: 18px 5%;
            }

            .container {
                width: 90%;
            }

            .auction-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 18px;
            }

            .auction-card img,
            .no-image {
                height: 190px;
            }
        }

        @media (max-width: 768px) {
            .container {
                width: 92%;
                margin: 35px auto;
            }

            .auction-grid {
                gap: 16px;
            }

            .card-content {
                padding: 17px;
            }

            .card-content h2 {
                font-size: 20px;
            }

            .auction-card img,
            .no-image {
                height: 175px;
            }
        }

        /* MOBILE */

        @media (max-width: 600px) {
            header {
                flex-direction: column;
                align-items: flex-start;
                padding: 17px 5%;
                gap: 13px;
            }

            .logo {
                font-size: 27px;
            }

            .header-links {
                width: 100%;
                gap: 20px;
            }

            header a,
            .logout-trigger {
                font-size: 13px;
            }

            .container {
                width: 92%;
                margin: 28px auto;
            }

            h1 {
                font-size: 29px;
            }

            .subtitle {
                font-size: 14px;
                margin-bottom: 21px;
            }

            .top-links {
                display: grid;
                grid-template-columns: 1fr;
                gap: 10px;
                margin-bottom: 23px;
            }

            .top-links a {
                width: 100%;
                min-height: 48px;
            }

            .auction-grid {
                grid-template-columns: 1fr;
                gap: 19px;
            }

            .auction-card img,
            .no-image {
                height: 230px;
            }

            .card-content {
                padding: 19px;
            }

            .card-content h2 {
                font-size: 22px;
            }

            .card-content p {
                font-size: 14px;
            }

            .empty {
                padding: 30px 18px;
                font-size: 14px;
            }

            .confirm-modal {
                padding: 23px;
            }

            .modal-actions {
                flex-direction: column-reverse;
            }

            footer {
                margin-top: 40px;
            }
        }

        @media (max-width: 380px) {
            header {
                padding: 16px 4%;
            }

            .container {
                width: 94%;
            }

            h1 {
                font-size: 25px;
            }

            .subtitle {
                font-size: 13px;
            }

            .auction-card img,
            .no-image {
                height: 195px;
            }

            .card-content {
                padding: 16px;
            }

            .card-content h2 {
                font-size: 20px;
            }

            .card-content p {
                font-size: 13px;
            }
        }
    </style>
</head>

<body>

<header>

    <div class="logo">BIDORA</div>

    <nav class="header-links">
        <a href="seller_dashboard.php">Dashboard</a>
        <a href="create_item.php">Post an Item</a>

        <button
            type="button"
            class="logout-trigger"
            id="openLogoutModal"
        >
            Logout
        </button>
    </nav>

</header>

<div class="container">

    <span class="eyebrow">SELLER COLLECTION</span>

    <h1>My Auctions</h1>

    <p class="subtitle">
        Welcome, <?php echo e($_SESSION["full_name"] ?? "Seller"); ?>!
        Manage and monitor the auction items you have posted.
    </p>

    <?php if ($notice !== ""): ?>

        <div class="notice <?php echo e($noticeType); ?>">
            <?php echo e($notice); ?>
        </div>

    <?php endif; ?>

    <div class="top-links">
        <a class="primary" href="create_item.php">+ Post New Item</a>
        <a href="seller_dashboard.php">Dashboard</a>
    </div>

    <?php if (count($items) > 0): ?>

        <div class="auction-grid">

            <?php foreach ($items as $item): ?>

                <?php

                $isExpired = strtotime($item["end_date"]) <= time();

                $isActive = (
                    $item["status"] === "active" &&
                    !$isExpired
                );

                if ($item["status"] === "cancelled") {
                    $statusLabel = "Cancelled Auction";
                    $statusClass = "cancelled";
                } elseif ($isActive) {
                    $statusLabel = "Active Auction";
                    $statusClass = "";
                } else {
                    $statusLabel = "Auction Ended";
                    $statusClass = "ended";
                }

                ?>

                <div class="auction-card">

                    <?php if (!empty($item["image"])): ?>

                        <img
                            src="../uploads/<?php echo e($item["image"]); ?>"
                            alt="<?php echo e($item["item_name"]); ?>"
                        >

                    <?php else: ?>

                        <div class="no-image">
                            <span>◇</span>
                            No Image Available
                        </div>

                    <?php endif; ?>

                    <div class="card-content">

                        <h2>
                            <?php echo e($item["item_name"]); ?>
                        </h2>

                        <span class="status <?php echo e($statusClass); ?>">
                            <?php echo e($statusLabel); ?>
                        </span>

                        <p>
                            <strong>Starting Price:</strong><br>
                            ₱<?php echo number_format((float)$item["starting_price"], 2); ?>
                        </p>

                        <p class="current-price">
                            Current Price:<br>
                            ₱<?php echo number_format((float)$item["current_price"], 2); ?>
                        </p>

                        <p>
                            <strong>Total Bids:</strong>
                            <?php echo (int)$item["total_bids"]; ?>
                        </p>

                        <p>
                            <strong>Auction Ends:</strong><br>
                            <?php echo e(date("M d, Y h:i A", strtotime($item["end_date"]))); ?>
                        </p>

                        <?php if ($isActive): ?>

                            <button
                                type="button"
                                class="cancel-auction-btn"
                                data-item-id="<?php echo (int)$item["item_id"]; ?>"
                                data-item-name="<?php echo e($item["item_name"]); ?>"
                            >
                                Cancel Auction
                            </button>

                        <?php elseif ($item["status"] === "cancelled"): ?>

                            <div class="cancelled-note">
                                This auction listing has been cancelled.
                            </div>

                        <?php endif; ?>

                    </div>

                </div>

            <?php endforeach; ?>

        </div>

    <?php else: ?>

        <div class="empty">

            <div class="empty-icon">◇</div>

            <h2>No Auctions Yet</h2>

            <p>
                You haven't posted any auction items yet.
                Start your seller journey by listing your first item.
            </p>

            <a href="create_item.php">
                + Post Your First Item
            </a>

        </div>

    <?php endif; ?>

</div>

<!-- AUCTION CANCELLATION MODAL -->

<div class="modal-overlay" id="cancelModal">

    <div
        class="confirm-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="cancelModalTitle"
    >

        <div class="modal-icon">!</div>

        <h2 id="cancelModalTitle">Cancel Auction?</h2>

        <p>
            Are you sure you want to cancel this auction listing?
        </p>

        <span class="modal-item-name" id="modalItemName"></span>

        <p class="modal-warning">
            This action will stop the auction. Existing bids will remain
            recorded, but this cancelled listing will not produce an auction winner.
        </p>

        <div class="modal-actions">

            <button
                type="button"
                class="back-btn"
                id="closeCancelModal"
            >
                Go Back
            </button>

            <form
                method="POST"
                action="my_items.php"
                id="cancelAuctionForm"
                style="flex: 1;"
            >

                <input
                    type="hidden"
                    name="action"
                    value="cancel_auction"
                >

                <input
                    type="hidden"
                    name="item_id"
                    id="cancelItemId"
                    value=""
                >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo e($_SESSION["csrf_token"]); ?>"
                >

                <button
                    type="submit"
                    class="confirm-cancel-btn"
                    id="confirmCancelButton"
                    style="width: 100%;"
                >
                    Yes, Cancel Auction
                </button>

            </form>

        </div>

    </div>

</div>

<!-- LOGOUT CONFIRMATION MODAL -->

<div class="modal-overlay" id="logoutModal">

    <div
        class="confirm-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="logoutModalTitle"
    >

        <div class="modal-icon logout-icon">↪</div>

        <h2 id="logoutModalTitle">Logout?</h2>

        <p>
            Are you sure you want to log out of your BIDORA seller account?
        </p>

        <p>
            You can log in again anytime using your account credentials.
        </p>

        <div class="modal-actions">

            <button
                type="button"
                class="back-btn"
                id="stayLoggedInButton"
            >
                Stay Logged In
            </button>

            <form
                method="POST"
                action="../auth/logout.php"
                style="flex: 1;"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo e($_SESSION["csrf_token"]); ?>"
                >

                <button
                    type="submit"
                    class="logout-confirm-btn"
                    style="width: 100%; min-height: 45px; padding: 11px; border-radius: 7px; font-family: inherit; font-size: 13px; font-weight: 800; cursor: pointer;"
                >
                    Yes, Logout
                </button>

            </form>

        </div>

    </div>

</div>

<footer>
    <strong>BIDORA</strong>
    <p>Discover. Bid. Own Something Special.</p>
    <p>© <?php echo date("Y"); ?> BIDORA. All rights reserved.</p>
</footer>

<script>
    // AUCTION CANCELLATION MODAL

    const cancelModal = document.getElementById("cancelModal");
    const modalItemName = document.getElementById("modalItemName");
    const cancelItemId = document.getElementById("cancelItemId");
    const closeCancelModal = document.getElementById("closeCancelModal");
    const cancelAuctionForm = document.getElementById("cancelAuctionForm");
    const confirmCancelButton = document.getElementById("confirmCancelButton");

    const cancelButtons = document.querySelectorAll(".cancel-auction-btn");

    function openCancelModal(itemId, itemName) {
        cancelItemId.value = itemId;
        modalItemName.textContent = itemName;

        cancelModal.classList.add("show");
        closeCancelModal.focus();
    }

    function closeAuctionModal() {
        cancelModal.classList.remove("show");
        cancelItemId.value = "";
    }

    cancelButtons.forEach(function(button) {
        button.addEventListener("click", function() {
            const itemId = this.dataset.itemId;
            const itemName = this.dataset.itemName;

            openCancelModal(itemId, itemName);
        });
    });

    closeCancelModal.addEventListener("click", closeAuctionModal);

    cancelModal.addEventListener("click", function(event) {
        if (event.target === cancelModal) {
            closeAuctionModal();
        }
    });

    cancelAuctionForm.addEventListener("submit", function() {
        confirmCancelButton.disabled = true;
        confirmCancelButton.textContent = "Cancelling...";
    });


    // LOGOUT CONFIRMATION MODAL

    const logoutModal = document.getElementById("logoutModal");
    const openLogoutModal = document.getElementById("openLogoutModal");
    const stayLoggedInButton = document.getElementById("stayLoggedInButton");

    function closeLogoutModal() {
        logoutModal.classList.remove("show");
    }

    openLogoutModal.addEventListener("click", function() {
        logoutModal.classList.add("show");
        stayLoggedInButton.focus();
    });

    stayLoggedInButton.addEventListener("click", closeLogoutModal);

    logoutModal.addEventListener("click", function(event) {
        if (event.target === logoutModal) {
            closeLogoutModal();
        }
    });


    // ESCAPE KEY

    document.addEventListener("keydown", function(event) {

        if (event.key === "Escape") {

            if (cancelModal.classList.contains("show")) {
                closeAuctionModal();
            }

            if (logoutModal.classList.contains("show")) {
                closeLogoutModal();
            }

        }

    });
</script>

</body>
</html>
