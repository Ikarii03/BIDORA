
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

require_once "../config/auction.php";

finalizeExpiredAuctions($pdo);

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// Validate item ID.
if (
    !isset($_GET["item_id"]) ||
    !is_string($_GET["item_id"]) ||
    !ctype_digit($_GET["item_id"]) ||
    (int)$_GET["item_id"] <= 0
) {
    die("Invalid auction item.");
}

$item_id = (int)$_GET["item_id"];
$bidder_id = (int)$_SESSION["user_id"];

// Generate CSRF token.
if (
    !isset($_SESSION["csrf_token"]) ||
    !is_string($_SESSION["csrf_token"]) ||
    $_SESSION["csrf_token"] === ""
) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$message = "";
$messageType = "error";

if (isset($_GET["bid"]) && $_GET["bid"] === "success") {
    $message = "Your bid was successfully submitted!";
    $messageType = "success";
}

// Handle bid submission.
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $postedToken = $_POST["csrf_token"] ?? null;

    if (
        !is_string($postedToken) ||
        !hash_equals($_SESSION["csrf_token"], $postedToken)
    ) {
        $message = "Invalid request. Please refresh the page and try again.";

    } else {

        $bidAmount = $_POST["bid_amount"] ?? "";

        if (!is_string($bidAmount)) {
            $message = "Please enter a valid bid amount.";

        } else {

            $bidAmount = trim($bidAmount);

            if (
                !preg_match('/^\d+(\.\d{1,2})?$/', $bidAmount) ||
                !is_finite((float)$bidAmount) ||
                (float)$bidAmount <= 0
            ) {
                $message = "Please enter a valid bid amount.";

            } else {

                try {
                    $pdo->beginTransaction();

                    // Lock the auction item while processing the bid.
                    $lockStmt = $pdo->prepare(
                        "SELECT item_id, seller_id, current_price, status,
                                (end_date > NOW()) AS is_open
                         FROM items
                         WHERE item_id = :item_id
                         FOR UPDATE"
                    );

                    $lockStmt->execute([
                        ":item_id" => $item_id
                    ]);

                    $lockedItem = $lockStmt->fetch();

                    if (!$lockedItem) {
                        throw new Exception("Auction item not found.");
                    }

                    if ((int)$lockedItem["seller_id"] === $bidder_id) {
                        throw new Exception("You cannot bid on your own item.");
                    }

                    if (
                        $lockedItem["status"] !== "active" ||
                        (int)$lockedItem["is_open"] !== 1
                    ) {
                        throw new Exception(
                            "This auction has already ended or is unavailable."
                        );
                    }

                    if (
                        (float)$bidAmount <=
                        (float)$lockedItem["current_price"]
                    ) {
                        throw new Exception(
                            "Your bid must be higher than the current price of ₱" .
                            number_format(
                                (float)$lockedItem["current_price"],
                                2
                            ) . "."
                        );
                    }

                    // Save the new bid.
                    $insertStmt = $pdo->prepare(
                        "INSERT INTO bids
                            (item_id, bidder_id, bid_amount, bid_time)
                         VALUES
                            (:item_id, :bidder_id, :bid_amount, NOW())"
                    );

                    $insertStmt->execute([
                        ":item_id" => $item_id,
                        ":bidder_id" => $bidder_id,
                        ":bid_amount" => $bidAmount
                    ]);

                    // Update the current highest bid.
                    $updateStmt = $pdo->prepare(
                        "UPDATE items
                         SET current_price = :current_price,
                             highest_bidder_id = :bidder_id
                         WHERE item_id = :item_id"
                    );

                    $updateStmt->execute([
                        ":current_price" => $bidAmount,
                        ":bidder_id" => $bidder_id,
                        ":item_id" => $item_id
                    ]);

                    $pdo->commit();

                    header(
                        "Location: item_details.php?item_id=" .
                        $item_id . "&bid=success"
                    );
                    exit;

                } catch (PDOException $e) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    error_log("BIDORA bid database error: " . $e->getMessage());

                    $message = "Unable to submit your bid. Please try again.";

                } catch (Exception $e) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    $message = $e->getMessage();
                }
            }
        }
    }
}

// Retrieve auction item details.
$itemStmt = $pdo->prepare(
    "SELECT items.*, users.full_name AS seller_name,
            (items.end_date > NOW() AND items.status = 'active') AS is_open
     FROM items
     INNER JOIN users ON items.seller_id = users.user_id
     WHERE items.item_id = :item_id"
);

$itemStmt->execute([
    ":item_id" => $item_id
]);

$item = $itemStmt->fetch();

if (!$item) {
    die("Auction item not found.");
}

// Retrieve bidding history.
$historyStmt = $pdo->prepare(
    "SELECT bids.bid_amount, bids.bid_time,
            users.full_name AS bidder_name
     FROM bids
     INNER JOIN users ON bids.bidder_id = users.user_id
     WHERE bids.item_id = :item_id
     ORDER BY bids.bid_amount DESC, bids.bid_time DESC"
);

$historyStmt->execute([
    ":item_id" => $item_id
]);

$bidHistory = $historyStmt->fetchAll();

// Check whether the current bidder can participate.
$canBid = (int)$item["is_open"] === 1
    && (int)$item["seller_id"] !== $bidder_id;
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>BIDORA | Item Details</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">

    <style>
        * {
            box-sizing: border-box;
        }

        html {
            width: 100%;
            overflow-x: hidden;
            scroll-behavior: smooth;
        }

        body {
            margin: 0;
            min-height: 100vh;
            font-family: 'DM Sans', Arial, sans-serif;
            background: #f7f8f3;
            color: #193c30;
            overflow-x: hidden;
        }

        :root {
            --emerald: #123f32;
            --emerald-dark: #0b2e25;
            --emerald-light: #e8f1eb;
            --gold: #c6a45b;
            --gold-light: #e5d2a1;
            --ivory: #fffefa;
            --muted: #74847a;
            --border: #e4e9e1;
        }

        /* HEADER */

        header {
            width: 100%;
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
            gap: 28px;
        }

        header a {
            color: #f4f1e8;
            text-decoration: none;
            font-weight: 600;
            font-size: 14px;
            transition: 0.2s;
        }

        header a:hover {
            color: var(--gold-light);
        }

        /* MAIN CONTAINER */

        .container {
            width: 88%;
            max-width: 1100px;
            margin: 45px auto;
        }

        .page-heading {
            margin-bottom: 25px;
        }

        .eyebrow {
            color: #a18342;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 3px;
            text-transform: uppercase;
        }

        .page-heading h1 {
            margin: 9px 0;
            font-family: 'Playfair Display', serif;
            font-size: clamp(29px, 4vw, 39px);
            color: var(--emerald);
        }

        .page-heading p {
            color: var(--muted);
            line-height: 1.7;
            margin: 0;
        }

        /* ITEM CARD */

        .item-box {
            background: var(--ivory);
            border: 1px solid var(--border);
            border-radius: 18px;
            padding: 32px;
            min-width: 0;
            box-shadow: 0 12px 35px rgba(24, 59, 45, 0.06);
        }

        .item-image {
            display: block;
            width: 100%;
            max-height: 440px;
            object-fit: contain;
            background: #f0f3ed;
            border: 1px solid var(--border);
            border-radius: 13px;
            margin-bottom: 30px;
            padding: 10px;
        }

        .no-image {
            width: 100%;
            min-height: 230px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-direction: column;
            gap: 12px;
            background: #edf2eb;
            border: 1px dashed #cbd8cb;
            border-radius: 13px;
            color: #829387;
            margin-bottom: 30px;
        }

        .no-image span {
            font-size: 45px;
        }

        .no-image p {
            margin: 0;
            font-size: 13px;
        }

        .item-title {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            font-size: clamp(26px, 4vw, 35px);
            line-height: 1.35;
            overflow-wrap: anywhere;
            margin: 0 0 15px;
        }

        .description {
            color: #63766a;
            line-height: 1.9;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            font-size: 15px;
            margin-bottom: 25px;
        }

        /* ITEM DETAILS */

        .details {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
            margin: 25px 0;
        }

        .detail-card {
            background: #f7f8f3;
            border: 1px solid var(--border);
            border-radius: 11px;
            padding: 17px;
            min-width: 0;
        }

        .detail-label {
            display: block;
            color: var(--muted);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 1px;
            text-transform: uppercase;
            margin-bottom: 8px;
        }

        .detail-value {
            display: block;
            color: var(--emerald);
            font-size: 15px;
            font-weight: 700;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .status-pill {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 30px;
            background: #e4f3e8;
            color: #247447;
            font-size: 12px;
            font-weight: 800;
        }

        .status-pill.ended {
            background: #f4e9e6;
            color: #9b4d3e;
        }

        /* CURRENT PRICE */

        .current-price-box {
            margin-top: 25px;
            padding: 25px;
            background: linear-gradient(135deg, #123f32, #1c5844);
            border-radius: 13px;
            color: white;
            position: relative;
            overflow: hidden;
        }

        .current-price-box::after {
            content: "◇";
            position: absolute;
            right: 25px;
            top: -25px;
            color: rgba(229, 210, 161, 0.15);
            font-size: 130px;
        }

        .current-price-label {
            color: #d6e5d9;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 2px;
            text-transform: uppercase;
            position: relative;
            z-index: 1;
        }

        .price {
            display: block;
            color: var(--gold-light);
            font-family: 'Playfair Display', serif;
            font-size: clamp(28px, 4vw, 38px);
            font-weight: 700;
            margin-top: 8px;
            overflow-wrap: anywhere;
            position: relative;
            z-index: 1;
        }

        /* BID FORM */

        .bid-form {
            margin-top: 28px;
            padding: 27px;
            background: #f8f9f5;
            border: 1px solid #e4e9e1;
            border-radius: 13px;
        }

        .bid-form h2 {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            font-size: 25px;
            margin: 0 0 9px;
        }

        .bid-form p {
            color: var(--muted);
            line-height: 1.7;
            font-size: 14px;
        }

        label {
            display: block;
            margin-top: 22px;
            font-weight: 700;
            font-size: 13px;
            color: var(--emerald);
        }

        input {
            display: block;
            width: 100%;
            min-height: 52px;
            padding: 14px;
            margin: 11px 0 17px;
            border: 1px solid #d6dfd4;
            border-radius: 8px;
            background: white;
            color: var(--emerald);
            font-family: inherit;
            font-size: 16px;
            transition: 0.2s;
        }

        input:focus {
            outline: none;
            border-color: var(--gold);
            box-shadow: 0 0 0 3px rgba(198, 164, 91, 0.15);
        }

        button {
            width: 100%;
            min-height: 52px;
            padding: 14px;
            border: 0;
            border-radius: 8px;
            background: var(--emerald);
            color: white;
            font-family: inherit;
            font-size: 14px;
            font-weight: 800;
            letter-spacing: 0.5px;
            cursor: pointer;
            transition: 0.25s;
        }

        button:hover {
            background: #1d5a43;
            transform: translateY(-2px);
            box-shadow: 0 7px 18px rgba(18, 63, 50, 0.16);
        }

        /* MESSAGES */

        .message {
            padding: 16px 19px;
            margin-bottom: 22px;
            border-radius: 9px;
            line-height: 1.6;
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        .success {
            background: #e7f5eb;
            color: #236a3c;
            border: 1px solid #c4e5cd;
        }

        .error {
            background: #fff0ed;
            color: #a13e35;
            border: 1px solid #f0d0c9;
        }

        /* UNAVAILABLE MESSAGE */

        .unavailable {
            margin-top: 25px;
            padding: 18px;
            background: #f7f4eb;
            border: 1px solid #e8ddc4;
            border-radius: 9px;
            color: #826b3d;
            font-size: 14px;
            line-height: 1.7;
        }

        /* BIDDING HISTORY */

        .history {
            margin-top: 42px;
        }

        .history h2 {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            font-size: 25px;
            margin-bottom: 18px;
        }

        .history-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            padding: 18px;
            border-bottom: 1px solid var(--border);
            color: #66776b;
            line-height: 1.7;
            overflow-wrap: anywhere;
        }

        .history-item:last-child {
            border-bottom: none;
        }

        .history-item strong {
            display: block;
            color: #a18342;
            font-family: 'Playfair Display', serif;
            font-size: 20px;
            margin-bottom: 3px;
        }

        .bidder-info {
            font-size: 13px;
            text-align: right;
        }

        .bidder-info b {
            color: var(--emerald);
        }

        .empty-history {
            color: var(--muted);
            background: #f7f8f3;
            padding: 20px;
            border-radius: 9px;
            font-size: 14px;
            text-align: center;
        }

        /* BACK LINK */

        .back-link {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            margin-top: 25px;
            color: var(--emerald);
            text-decoration: none;
            font-weight: 800;
            font-size: 14px;
            padding: 10px 0;
            transition: 0.2s;
        }

        .back-link:hover {
            color: #a18342;
            transform: translateX(-3px);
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

            .item-box {
                padding: 27px;
            }

            .item-image {
                max-height: 390px;
            }
        }

        /* SMALL TABLETS */

        @media (max-width: 768px) {
            .container {
                width: 92%;
                margin: 32px auto;
            }

            .item-box {
                padding: 23px;
            }

            .item-image {
                max-height: 340px;
            }

            .details {
                gap: 10px;
            }

            .detail-card {
                padding: 14px;
            }

            .bid-form {
                padding: 22px;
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

            header a {
                font-size: 13px;
            }

            .container {
                width: 92%;
                margin: 25px auto;
            }

            .page-heading {
                margin-bottom: 19px;
            }

            .item-box {
                padding: 17px;
                border-radius: 13px;
            }

            .item-image {
                max-height: 280px;
                margin-bottom: 22px;
            }

            .no-image {
                min-height: 180px;
            }

            .item-title {
                font-size: 26px;
            }

            .description {
                font-size: 14px;
                line-height: 1.8;
            }

            .details {
                grid-template-columns: 1fr;
                gap: 10px;
            }

            .detail-card {
                padding: 14px;
            }

            .current-price-box {
                padding: 21px;
            }

            .bid-form {
                padding: 19px;
                margin-top: 21px;
            }

            .bid-form h2 {
                font-size: 22px;
            }

            .history {
                margin-top: 32px;
            }

            .history h2 {
                font-size: 22px;
            }

            .history-item {
                padding: 15px 5px;
                align-items: flex-start;
                flex-direction: column;
                gap: 5px;
            }

            .bidder-info {
                text-align: left;
            }

            footer {
                margin-top: 40px;
            }
        }

        /* SMALL PHONES */

        @media (max-width: 380px) {
            header {
                padding: 16px 4%;
            }

            .header-links {
                gap: 13px;
            }

            header a {
                font-size: 12px;
            }

            .container {
                width: 94%;
            }

            .item-box {
                padding: 14px;
            }

            .item-image {
                max-height: 220px;
            }

            .item-title {
                font-size: 23px;
            }

            .bid-form {
                padding: 15px;
            }

            .detail-value {
                font-size: 14px;
            }
        }
    </style>
</head>

<body>

<header>
    <div class="logo">BIDORA</div>

    <nav class="header-links">
        <a href="marketplace.php">Marketplace</a>
        <a href="bidder_dashboard.php">Dashboard</a>
        <a href="../auth/logout.php">Logout</a>
    </nav>
</header>

<div class="container">

    <div class="page-heading">
        <span class="eyebrow">BIDORA COLLECTION</span>
        <h1>Item Details</h1>
        <p>Discover the item, explore its bidding activity, and place your offer.</p>
    </div>

    <?php if ($message !== ""): ?>
        <div class="message <?php echo e($messageType); ?>">
            <?php echo e($message); ?>
        </div>
    <?php endif; ?>

    <div class="item-box">

        <?php if (!empty($item["image"])): ?>
            <img
                class="item-image"
                src="../uploads/<?php echo e($item["image"]); ?>"
                alt="<?php echo e($item["item_name"]); ?>"
            >
        <?php else: ?>
            <div class="no-image">
                <span>◇</span>
                <p>No image available for this item</p>
            </div>
        <?php endif; ?>

        <h2 class="item-title">
            <?php echo e($item["item_name"]); ?>
        </h2>

        <p class="description">
            <?php echo e($item["description"]); ?>
        </p>

        <div class="details">

            <div class="detail-card">
                <span class="detail-label">Seller</span>
                <span class="detail-value">
                    <?php echo e($item["seller_name"]); ?>
                </span>
            </div>

            <div class="detail-card">
                <span class="detail-label">Starting Price</span>
                <span class="detail-value">
                    ₱<?php echo number_format((float)$item["starting_price"], 2); ?>
                </span>
            </div>

            <div class="detail-card">
                <span class="detail-label">Auction Ends</span>
                <span class="detail-value">
                    <?php echo e(date("M d, Y h:i A", strtotime($item["end_date"]))); ?>
                </span>
            </div>

            <div class="detail-card">
                <span class="detail-label">Auction Status</span>
                <span class="detail-value">
                    <?php if ($canBid): ?>
                        <span class="status-pill">Active</span>
                    <?php else: ?>
                        <span class="status-pill ended">Ended / Unavailable</span>
                    <?php endif; ?>
                </span>
            </div>

        </div>

        <div class="current-price-box">
            <span class="current-price-label">Current Highest Price</span>
            <span class="price">
                ₱<?php echo number_format((float)$item["current_price"], 2); ?>
            </span>
        </div>

        <?php if ($canBid): ?>

            <div class="bid-form">

                <h2>Place Your Bid</h2>

                <p>
                    Enter an amount higher than the current price to participate in this auction.
                </p>

                <form method="POST">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?php echo e($_SESSION["csrf_token"]); ?>"
                    >

                    <label for="bid_amount">
                        Your Bid Amount (₱)
                    </label>

                    <input
                        type="number"
                        id="bid_amount"
                        name="bid_amount"
                        min="<?php echo e((float)$item["current_price"] + 0.01); ?>"
                        step="0.01"
                        placeholder="Enter your bid amount"
                        required
                    >

                    <button type="submit">
                        Submit Your Bid
                    </button>

                </form>

            </div>

        <?php elseif ((int)$item["seller_id"] === $bidder_id): ?>

            <div class="unavailable">
                You cannot place a bid on your own auction item.
            </div>

        <?php else: ?>

            <div class="unavailable">
                This auction is no longer accepting bids.
            </div>

        <?php endif; ?>

        <div class="history">

            <h2>Bidding History</h2>

            <?php if (count($bidHistory) > 0): ?>

                <?php foreach ($bidHistory as $bid): ?>

                    <div class="history-item">

                        <div>
                            <strong>
                                ₱<?php echo number_format((float)$bid["bid_amount"], 2); ?>
                            </strong>

                            <div class="bidder-info">
                                Bidder: <b><?php echo e($bid["bidder_name"]); ?></b>
                            </div>
                        </div>

                        <div class="bidder-info">
                            <?php echo e(date("M d, Y h:i A", strtotime($bid["bid_time"]))); ?>
                        </div>

                    </div>

                <?php endforeach; ?>

            <?php else: ?>

                <p class="empty-history">
                    No bids have been placed yet. Be the first to participate!
                </p>

            <?php endif; ?>

        </div>

    </div>

    <a class="back-link" href="marketplace.php">
        ← Back to Marketplace
    </a>

</div>

<footer>
    <strong>BIDORA</strong>
    <p>Discover. Bid. Own Something Special.</p>
    <p>© <?php echo date("Y"); ?> BIDORA. All rights reserved.</p>
</footer>

</body>
</html>
