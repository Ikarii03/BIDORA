
<?php
session_start();

require_once "../config/db.php";

if (!isset($_SESSION["user_id"]) || $_SESSION["role"] !== "seller") {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/auction.php";
finalizeExpiredAuctions($pdo);

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$seller_id = (int)$_SESSION["user_id"];

$sql = "SELECT
            items.item_id,
            items.item_name,
            items.image,
            items.starting_price,
            items.end_date,
            items.status,
            auction_results.winner_id,
            auction_results.winning_amount,
            auction_results.completed_at,
            users.full_name AS winner_name
        FROM items
        LEFT JOIN auction_results
            ON items.item_id = auction_results.item_id
        LEFT JOIN users
            ON auction_results.winner_id = users.user_id
        WHERE items.seller_id = :seller_id
        AND (
            items.status = 'ended'
            OR items.end_date <= NOW()
        )
        ORDER BY auction_results.completed_at DESC, items.end_date DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute([
    ":seller_id" => $seller_id
]);

$results = $stmt->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>BIDORA | Seller Results</title>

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
            margin: 0;
            font-family: 'DM Sans', Arial, sans-serif;
            background: var(--background);
            color: var(--emerald);
            min-height: 100vh;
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
            gap: 22px;
        }

        header a {
            color: #f4f1e8;
            text-decoration: none;
            font-weight: 600;
            font-size: 14px;
            padding: 10px 5px;
            min-height: 44px;
            display: inline-flex;
            align-items: center;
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
            min-width: 0;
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
            font-size: clamp(27px, 4vw, 38px);
            line-height: 1.3;
            margin: 10px 0;
            overflow-wrap: anywhere;
        }

        .subtitle {
            color: var(--muted);
            margin-bottom: 32px;
            line-height: 1.8;
            font-size: 14px;
        }

        /* RESULT CARDS */

        .result-card {
            display: flex;
            align-items: center;
            gap: 25px;
            background: var(--ivory);
            border: 1px solid var(--border);
            border-radius: 15px;
            padding: 22px;
            margin-bottom: 20px;
            min-width: 0;
            box-shadow: 0 8px 25px rgba(24, 59, 45, 0.045);
            transition: 0.25s;
        }

        .result-card:hover {
            border-color: var(--gold);
            box-shadow: 0 12px 28px rgba(24, 59, 45, 0.08);
        }

        .result-image {
            display: block;
            width: 190px;
            height: 165px;
            object-fit: cover;
            border-radius: 10px;
            background: #edf2eb;
            flex-shrink: 0;
        }

        .no-image {
            width: 190px;
            height: 165px;
            display: flex;
            justify-content: center;
            align-items: center;
            flex-direction: column;
            gap: 9px;
            padding: 10px;
            text-align: center;
            background: #edf2eb;
            color: #829387;
            border-radius: 10px;
            flex-shrink: 0;
            font-size: 13px;
        }

        .no-image span {
            font-size: 36px;
            color: var(--gold);
        }

        .result-info {
            flex: 1;
            min-width: 0;
            overflow-wrap: anywhere;
        }

        .result-info h2 {
            margin-top: 0;
            margin-bottom: 13px;
            font-family: 'Playfair Display', serif;
            font-size: 23px;
            color: var(--emerald);
            line-height: 1.4;
        }

        .result-info p {
            color: #74847a;
            line-height: 1.7;
            margin: 9px 0;
            font-size: 13px;
        }

        .result-info strong {
            color: var(--emerald);
        }

        .price {
            color: #a18342 !important;
            font-weight: 800;
            font-size: 18px !important;
        }

        /* STATUS LABELS */

        .status {
            display: inline-block;
            padding: 7px 13px;
            border-radius: 30px;
            font-size: 11px;
            font-weight: 800;
            margin-bottom: 9px;
        }

        .sold {
            background: #e4f3e8;
            color: #247447;
            border: 1px solid #c8e6d0;
        }

        .no-bids {
            background: #edf0f2;
            color: #596b60;
            border: 1px solid #dce2df;
        }

        .pending {
            background: #fff4dc;
            color: #94702b;
            border: 1px solid #eddfb9;
        }

        /* EMPTY MESSAGE */

        .empty-message {
            background: var(--ivory);
            padding: 45px 25px;
            text-align: center;
            border: 1px solid var(--border);
            border-radius: 14px;
            color: var(--muted);
            line-height: 1.8;
            box-shadow: 0 8px 25px rgba(24, 59, 45, 0.045);
        }

        .empty-icon {
            color: var(--gold);
            font-size: 45px;
            margin-bottom: 12px;
        }

        .empty-message h2 {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            margin-bottom: 10px;
            font-size: 24px;
        }

        .empty-message p {
            font-size: 14px;
        }

        /* BACK LINK */

        .back-link {
            display: inline-flex;
            align-items: center;
            min-height: 46px;
            margin-top: 20px;
            padding: 10px 0;
            color: #a18342;
            text-decoration: none;
            font-weight: 700;
            font-size: 14px;
        }

        .back-link:hover {
            color: var(--emerald);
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

        /* TABLETS */

        @media (max-width: 1024px) {
            header {
                padding: 18px 5%;
            }

            .container {
                width: 90%;
                margin: 38px auto;
            }

            .result-card {
                gap: 20px;
            }
        }

        @media (max-width: 850px) {
            header {
                padding: 18px 4%;
            }

            .container {
                width: 92%;
                margin: 32px auto;
            }

            .result-card {
                padding: 18px;
            }

            .result-image,
            .no-image {
                width: 165px;
                height: 150px;
            }

            .result-info h2 {
                font-size: 21px;
            }
        }

        /* MOBILE */

        @media (max-width: 600px) {
            header {
                padding: 17px 5%;
                flex-direction: column;
                align-items: flex-start;
                gap: 10px;
            }

            .logo {
                font-size: 27px;
            }

            .header-links {
                width: 100%;
                gap: 15px;
                flex-wrap: wrap;
            }

            header a {
                font-size: 13px;
                padding: 8px 2px;
            }

            .container {
                width: 92%;
                margin: 28px auto;
            }

            h1 {
                font-size: 28px;
            }

            .subtitle {
                font-size: 14px;
                margin-bottom: 23px;
            }

            .result-card {
                flex-direction: column;
                align-items: stretch;
                gap: 16px;
                padding: 16px;
                margin-bottom: 17px;
            }

            .result-image,
            .no-image {
                width: 100%;
                height: 220px;
            }

            .result-info {
                width: 100%;
            }

            .result-info h2 {
                font-size: 22px;
            }

            .result-info p {
                font-size: 14px;
            }

            .price {
                font-size: 18px !important;
            }

            .empty-message {
                padding: 30px 18px;
            }

            footer {
                margin-top: 40px;
            }
        }

        /* SMALL ANDROID PHONES */

        @media (max-width: 380px) {
            header {
                padding: 15px 4%;
            }

            .logo {
                font-size: 25px;
            }

            .header-links {
                gap: 9px;
            }

            header a {
                font-size: 12px;
            }

            .container {
                width: 94%;
                margin: 23px auto;
            }

            h1 {
                font-size: 25px;
            }

            .result-card {
                padding: 14px;
            }

            .result-image,
            .no-image {
                height: 185px;
            }

            .result-info h2 {
                font-size: 20px;
            }

            .result-info p {
                font-size: 13px;
            }

            .price {
                font-size: 17px !important;
            }

            .empty-message {
                padding: 25px 14px;
            }
        }
    </style>
</head>

<body>

<header>
    <div class="logo">BIDORA</div>

    <nav class="header-links">
        <a href="seller_dashboard.php">Dashboard</a>
        <a href="my_items.php">My Auctions</a>
        <a href="../auth/logout.php">Logout</a>
    </nav>
</header>

<div class="container">

    <span class="eyebrow">SELLER COLLECTION</span>

    <h1>Auction Results</h1>

    <p class="subtitle">
        Review your completed auctions, winning bidders, and final selling prices.
    </p>

    <?php if (count($results) > 0): ?>

        <?php foreach ($results as $result): ?>

            <div class="result-card">

                <?php if (!empty($result["image"])): ?>

                    <img
                        class="result-image"
                        src="../uploads/<?php echo rawurlencode(basename($result["image"])); ?>"
                        alt="<?php echo e($result["item_name"]); ?>"
                    >

                <?php else: ?>

                    <div class="no-image">
                        <span>◇</span>
                        No Image Available
                    </div>

                <?php endif; ?>

                <div class="result-info">

                    <h2><?php echo e($result["item_name"]); ?></h2>

                    <p>
                        <strong>Starting Price:</strong>
                        ₱<?php echo number_format((float)$result["starting_price"], 2); ?>
                    </p>

                    <?php if ($result["winner_id"] !== null): ?>

                        <span class="status sold">
                            Auction Sold
                        </span>

                        <p>
                            <strong>Winning Bidder:</strong>
                            <?php echo e($result["winner_name"] ?? "Unknown"); ?>
                        </p>

                        <p class="price">
                            Final Winning Price:
                            ₱<?php echo number_format((float)$result["winning_amount"], 2); ?>
                        </p>

                    <?php elseif ($result["completed_at"] !== null): ?>

                        <span class="status no-bids">
                            No Winner
                        </span>

                        <p>No bids were placed on this auction.</p>

                    <?php else: ?>

                        <span class="status pending">
                            Result Pending
                        </span>

                        <p>The auction result has not been finalized yet.</p>

                    <?php endif; ?>

                    <p>
                        <strong>Auction Deadline:</strong>
                        <?php echo e(date("M d, Y h:i A", strtotime($result["end_date"]))); ?>
                    </p>

                    <?php if ($result["completed_at"] !== null): ?>

                        <p>
                            <strong>Completed:</strong>
                            <?php echo e(date("M d, Y h:i A", strtotime($result["completed_at"]))); ?>
                        </p>

                    <?php endif; ?>

                </div>

            </div>

        <?php endforeach; ?>

    <?php else: ?>

        <div class="empty-message">

            <div class="empty-icon">◇</div>

            <h2>No Completed Auctions Yet</h2>

            <p>
                Your completed auction results will appear here once your listings have ended.
            </p>

        </div>

    <?php endif; ?>

    <a class="back-link" href="seller_dashboard.php">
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
