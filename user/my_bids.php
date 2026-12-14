
<?php
session_start();

require_once "../config/db.php";

// Allow Buyers and approved Sellers using Buyer Mode
if (
    !isset($_SESSION["user_id"]) ||
    !in_array($_SESSION["role"] ?? "", ["bidder", "seller"], true)
) {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/auction.php";
finalizeExpiredAuctions($pdo);

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$bidder_id = (int)$_SESSION["user_id"];

$sql = "SELECT
            items.item_id,
            items.item_name,
            items.image,
            items.current_price,
            items.end_date,
            items.status,
            items.highest_bidder_id,
            auction_results.winner_id,
            auction_results.winning_amount,
            MAX(bids.bid_amount) AS my_highest_bid,
            COUNT(bids.bid_id) AS my_total_bids
        FROM bids
        INNER JOIN items ON bids.item_id = items.item_id
        LEFT JOIN auction_results
            ON items.item_id = auction_results.item_id
        WHERE bids.bidder_id = :bidder_id
        GROUP BY
            items.item_id,
            items.item_name,
            items.image,
            items.current_price,
            items.end_date,
            items.status,
            items.highest_bidder_id,
            auction_results.winner_id,
            auction_results.winning_amount
        ORDER BY MAX(bids.bid_time) DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute([
    ":bidder_id" => $bidder_id
]);

$myBids = $stmt->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>BIDORA | My Bids</title>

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
            padding: 0;
            width: 100%;
            min-height: 100vh;
            font-family: 'DM Sans', Arial, sans-serif;
            background: var(--background);
            color: var(--emerald);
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
        }

        .subtitle {
            color: var(--muted);
            margin-bottom: 32px;
            line-height: 1.8;
            font-size: 14px;
        }

        /* BID CARD */

        .bid-card {
            display: flex;
            align-items: flex-start;
            gap: 25px;
            background: var(--ivory);
            border: 1px solid var(--border);
            border-radius: 15px;
            padding: 23px;
            margin-bottom: 20px;
            min-width: 0;
            transition: 0.25s;
            box-shadow: 0 8px 25px rgba(24, 59, 45, 0.045);
        }

        .bid-card:hover {
            border-color: var(--gold);
            box-shadow: 0 12px 28px rgba(24, 59, 45, 0.09);
            transform: translateY(-2px);
        }

        .bid-image,
        .no-image {
            width: 185px;
            height: 165px;
            flex-shrink: 0;
            object-fit: cover;
            border-radius: 10px;
            background: #edf2eb;
            border: 1px solid var(--border);
        }

        .no-image {
            display: flex;
            align-items: center;
            justify-content: center;
            color: #829387;
            text-align: center;
            padding: 10px;
            font-size: 13px;
        }

        /* BID INFORMATION */

        .bid-info {
            flex: 1;
            min-width: 0;
        }

        .bid-info h2 {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            margin: 0 0 15px;
            font-size: 23px;
            line-height: 1.4;
            overflow-wrap: anywhere;
        }

        .bid-info p {
            color: #68796d;
            line-height: 1.7;
            margin: 9px 0;
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        .price {
            color: #a18342 !important;
            font-weight: 800;
            font-size: 16px !important;
        }

        /* STATUS LABELS */

        .status {
            display: inline-block;
            padding: 8px 13px;
            border-radius: 30px;
            font-size: 12px;
            font-weight: 800;
            margin-top: 8px;
            line-height: 1.5;
        }

        .winning,
        .won {
            background: #e4f3e8;
            color: #247447;
            border: 1px solid #c8e6d0;
        }

        .outbid,
        .lost {
            background: #fff0ed;
            color: #a13e35;
            border: 1px solid #f0d0c9;
        }

        .ended,
        .no-winner {
            background: #edf0ed;
            color: #64746a;
            border: 1px solid #dce3dc;
        }

        .pending {
            background: #f8f1df;
            color: #896a23;
            border: 1px solid #eadbb4;
        }

        /* VIEW BUTTON */

        .view-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 45px;
            padding: 12px 20px;
            background: var(--emerald);
            color: white;
            text-decoration: none;
            border-radius: 7px;
            font-weight: 800;
            font-size: 13px;
            margin-top: 15px;
            transition: 0.25s;
        }

        .view-button:hover {
            background: #1d5a43;
            color: white;
            transform: translateY(-2px);
        }

        /* EMPTY MESSAGE */

        .empty-message {
            background: var(--ivory);
            border: 1px solid var(--border);
            padding: 45px 25px;
            border-radius: 14px;
            text-align: center;
            color: var(--muted);
            line-height: 1.8;
            box-shadow: 0 8px 25px rgba(24, 59, 45, 0.045);
        }

        .empty-icon {
            font-size: 43px;
            color: var(--gold);
            margin-bottom: 10px;
        }

        .empty-message h2 {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            margin: 0 0 10px;
            font-size: 25px;
        }

        .empty-message p {
            font-size: 14px;
        }

        /* BACK LINK */

        .back-link {
            display: inline-block;
            margin-top: 25px;
            color: var(--emerald);
            text-decoration: none;
            font-weight: 800;
            font-size: 14px;
            padding: 8px 0;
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
            font-family: 'Playfair Display', serif;
            font-size: 17px;
        }

        /* TABLET */

        @media (max-width: 1024px) {
            header {
                padding: 18px 5%;
            }

            .container {
                width: 90%;
            }

            .bid-card {
                gap: 18px;
                padding: 20px;
            }

            .bid-image,
            .no-image {
                width: 160px;
                height: 150px;
            }
        }

        /* SMALL TABLETS */

        @media (max-width: 768px) {
            .container {
                width: 92%;
                margin: 35px auto;
            }

            .bid-card {
                gap: 15px;
            }

            .bid-image,
            .no-image {
                width: 140px;
                height: 140px;
            }

            .bid-info h2 {
                font-size: 20px;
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
                margin: 28px auto;
            }

            .subtitle {
                font-size: 14px;
                margin-bottom: 23px;
            }

            .bid-card {
                flex-direction: column;
                align-items: stretch;
                padding: 17px;
                gap: 17px;
            }

            .bid-image,
            .no-image {
                width: 100%;
                height: 220px;
            }

            .bid-info {
                width: 100%;
            }

            .bid-info h2 {
                font-size: 21px;
            }

            .bid-info p {
                font-size: 14px;
            }

            .status {
                font-size: 12px;
            }

            .view-button {
                width: 100%;
                min-height: 48px;
                text-align: center;
            }

            .empty-message {
                padding: 30px 18px;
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

            .container {
                width: 94%;
            }

            .bid-card {
                padding: 14px;
            }

            .bid-image,
            .no-image {
                height: 185px;
            }

            .bid-info h2 {
                font-size: 19px;
            }

            .bid-info p {
                font-size: 13px;
            }

            .status {
                font-size: 11px;
                padding: 7px 10px;
            }
        }
    </style>
</head>

<body>

<header>
    <div class="logo">BIDORA</div>

    <nav class="header-links">
        <a href="bidder_dashboard.php">Dashboard</a>
        <a href="marketplace.php">Marketplace</a>
        <a href="../auth/logout.php">Logout</a>
    </nav>
</header>

<div class="container">

    <span class="eyebrow">YOUR AUCTION ACTIVITY</span>

    <h1>My Bids</h1>

    <p class="subtitle">
        Keep track of your bids, monitor auction progress, and discover your final results.
    </p>

    <?php if (count($myBids) > 0): ?>

        <?php foreach ($myBids as $bid): ?>

            <?php
                $isCancelled = $bid["status"] === "cancelled";

                $isEnded = $isCancelled
                    || $bid["status"] !== "active"
                    || strtotime($bid["end_date"]) <= time();

                $isWinning = !$isEnded
                    && (int)$bid["highest_bidder_id"] === $bidder_id;
            ?>

            <div class="bid-card">

                <?php if (!empty($bid["image"])): ?>

                    <img
                        class="bid-image"
                        src="../uploads/<?php echo e($bid["image"]); ?>"
                        alt="<?php echo e($bid["item_name"]); ?>"
                    >

                <?php else: ?>

                    <div class="no-image">
                        No Image Available
                    </div>

                <?php endif; ?>

                <div class="bid-info">

                    <h2><?php echo e($bid["item_name"]); ?></h2>

                    <p class="price">
                        Your Highest Bid:
                        ₱<?php echo number_format((float)$bid["my_highest_bid"], 2); ?>
                    </p>

                    <p>
                        Current Auction Price:
                        ₱<?php echo number_format((float)$bid["current_price"], 2); ?>
                    </p>

                    <p>
                        Total Bids You Placed:
                        <?php echo (int)$bid["my_total_bids"]; ?>
                    </p>

                    <p>
                        Auction Deadline:
                        <?php echo e(date("M d, Y h:i A", strtotime($bid["end_date"]))); ?>
                    </p>

                    <?php if ($isCancelled): ?>

                        <span class="status ended">
                            Auction Cancelled
                        </span>

                    <?php elseif (!$isEnded && $isWinning): ?>

                        <span class="status winning">
                            Currently Winning
                        </span>

                    <?php elseif (!$isEnded): ?>

                        <span class="status outbid">
                            Outbid
                        </span>

                    <?php elseif ($bid["winner_id"] === null): ?>

                        <?php if ($bid["winning_amount"] === null): ?>

                            <span class="status pending">
                                Result Pending
                            </span>

                        <?php else: ?>

                            <span class="status no-winner">
                                No Winner
                            </span>

                        <?php endif; ?>

                    <?php elseif ((int)$bid["winner_id"] === $bidder_id): ?>

                        <span class="status won">
                            Congratulations! You Won!
                        </span>

                        <p class="price">
                            Winning Amount:
                            ₱<?php echo number_format((float)$bid["winning_amount"], 2); ?>
                        </p>

                    <?php else: ?>

                        <span class="status lost">
                            Auction Lost
                        </span>

                        <p>
                            Winning Bid:
                            ₱<?php echo number_format((float)$bid["winning_amount"], 2); ?>
                        </p>

                    <?php endif; ?>

                    <a
                        class="view-button"
                        href="item_details.php?item_id=<?php echo (int)$bid["item_id"]; ?>"
                    >
                        View Auction
                    </a>

                </div>

            </div>

        <?php endforeach; ?>

    <?php else: ?>

        <div class="empty-message">

            <div class="empty-icon">◇</div>

            <h2>No Bids Yet</h2>

            <p>
                You have not participated in any auctions.
                Explore the marketplace and discover something special.
            </p>

            <a class="view-button" href="marketplace.php">
                Browse Marketplace
            </a>

        </div>

    <?php endif; ?>

    <a class="back-link" href="bidder_dashboard.php">
        ← Back to Dashboard
    </a>

</div>

<footer>
    <strong>BIDORA</strong>
    <p>Discover. Bid. Own Something Special.</p>
    <p>© <?php echo date("Y"); ?> BIDORA. All rights reserved.</p>
</footer>

</body>
</html>
