
<?php
session_start();

require_once "../config/db.php";

if (!isset($_SESSION["user_id"]) || $_SESSION["role"] !== "seller") {
    header("Location: ../auth/login.php");
    exit;
}

require_once "../config/auction.php";

finalizeExpiredAuctions($pdo);

$stmt = $pdo->prepare(
    "SELECT
        items.*,
        (SELECT COUNT(*) FROM bids WHERE bids.item_id = items.item_id) AS total_bids
     FROM items
     WHERE seller_id = :seller_id
     ORDER BY created_at DESC"
);

$stmt->execute([
    ":seller_id" => $_SESSION["user_id"]
]);

$items = $stmt->fetchAll();

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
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

        /* SMALL TABLETS */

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

            .top-links {
                gap: 10px;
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

            footer {
                margin-top: 40px;
            }
        }

        /* SMALL MOBILE PHONES */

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
        <a href="../auth/logout.php">Logout</a>
    </nav>
</header>

<div class="container">

    <span class="eyebrow">SELLER COLLECTION</span>

    <h1>My Auctions</h1>

    <p class="subtitle">
        Welcome, <?php echo e($_SESSION["full_name"] ?? "Seller"); ?>!
        Manage and monitor the auction items you have posted.
    </p>

    <div class="top-links">
        <a class="primary" href="create_item.php">+ Post New Item</a>
        <a href="seller_dashboard.php">Dashboard</a>
    </div>

    <?php if (count($items) > 0): ?>

        <div class="auction-grid">

            <?php foreach ($items as $item): ?>

                <?php
                $is_ended = (
                    $item["status"] !== "active" ||
                    strtotime($item["end_date"]) <= time()
                );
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

                        <span class="status <?php echo $is_ended ? 'ended' : ''; ?>">
                            <?php echo $is_ended ? 'Auction Ended' : 'Active Auction'; ?>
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

<footer>
    <strong>BIDORA</strong>
    <p>Discover. Bid. Own Something Special.</p>
    <p>© <?php echo date("Y"); ?> BIDORA. All rights reserved.</p>
</footer>

</body>
</html>
