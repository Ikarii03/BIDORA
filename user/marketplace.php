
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

$userId = (int) $_SESSION["user_id"];

// Get active auctions and identify the buyer's preferred categories.
// Preferred-category auctions appear first, but all other auctions remain visible.
$sql = "SELECT
            items.*,
            users.full_name AS seller_name,
            categories.category_name,
            CASE
                WHEN EXISTS (
                    SELECT 1
                    FROM user_category_preferences ucp
                    WHERE ucp.user_id = :user_id
                    AND ucp.category_id = items.category_id
                )
                THEN 1
                ELSE 0
            END AS is_preferred
        FROM items
        INNER JOIN users
            ON items.seller_id = users.user_id
        LEFT JOIN categories
            ON items.category_id = categories.category_id
        WHERE items.status = 'active'
        AND items.end_date > NOW()
        ORDER BY
            is_preferred DESC,
            items.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute([
    ":user_id" => $userId
]);

$items = $stmt->fetchAll();

// Count auctions from the buyer's preferred categories.
$preferredCount = 0;

foreach ($items as $item) {
    if ((int) $item["is_preferred"] === 1) {
        $preferredCount++;
    }
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>BIDORA | Marketplace</title>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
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

        html {
            width: 100%;
            overflow-x: hidden;
            scroll-behavior: smooth;
        }

        body {
            width: 100%;
            min-height: 100vh;
            background: var(--ivory);
            color: var(--text);
            font-family: 'DM Sans', sans-serif;
            overflow-x: hidden;
        }

        /* HEADER */

        header {
            background: var(--dark-green);
            padding: 20px 8%;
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
            font-weight: 800;
            letter-spacing: 3px;
        }

        .logo-subtitle {
            color: #a8bdb1;
            font-size: 9px;
            letter-spacing: 3px;
            margin-top: 3px;
        }

        .header-links {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 25px;
        }

        header a {
            color: #e2e9e3;
            text-decoration: none;
            font-weight: 600;
            font-size: 14px;
            transition: 0.2s;
        }

        header a:hover {
            color: var(--gold-light);
        }

        /* HERO */

        .hero {
            background: linear-gradient(115deg, #064e3b, #0b6650);
            padding: 55px 8%;
            color: white;
            position: relative;
            overflow: hidden;
        }

        .hero::after {
            content: "B";
            position: absolute;
            right: 9%;
            top: -85px;
            font-family: 'Playfair Display', serif;
            font-size: 290px;
            color: rgba(255,255,255,0.045);
            pointer-events: none;
        }

        .hero-label {
            color: var(--gold-light);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 3px;
            text-transform: uppercase;
            margin-bottom: 12px;
        }

        .hero h1 {
            font-family: 'Playfair Display', serif;
            font-size: clamp(32px, 5vw, 48px);
            margin-bottom: 12px;
            position: relative;
            z-index: 1;
        }

        .hero p {
            color: #d4e6dc;
            font-size: 15px;
            line-height: 1.8;
            max-width: 600px;
            position: relative;
            z-index: 1;
        }

        /* MAIN CONTAINER */

        .container {
            width: 84%;
            max-width: 1400px;
            margin: 45px auto;
        }

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 25px;
        }

        .section-heading h2 {
            color: var(--dark-green);
            font-family: 'Playfair Display', serif;
            font-size: 26px;
        }

        .auction-count {
            color: var(--muted);
            font-size: 13px;
            background: white;
            padding: 9px 15px;
            border: 1px solid var(--border);
            border-radius: 20px;
        }

        /* PREFERENCE INFORMATION */

        .preference-notice {
            background: #f0f5ef;
            border: 1px solid #dce8dc;
            border-left: 4px solid var(--emerald);
            border-radius: 9px;
            padding: 16px 19px;
            margin-bottom: 28px;
            display: flex;
            align-items: center;
            gap: 13px;
        }

        .preference-notice-icon {
            color: var(--emerald);
            font-size: 22px;
            flex-shrink: 0;
        }

        .preference-notice strong {
            display: block;
            color: var(--dark-green);
            font-size: 13px;
            margin-bottom: 4px;
        }

        .preference-notice p {
            color: #68796d;
            font-size: 12px;
            line-height: 1.6;
        }

        /* ITEMS GRID */

        .items-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 25px;
        }

        .item-card {
            min-width: 0;
            background: white;
            border: 1px solid var(--border);
            border-radius: 13px;
            overflow: hidden;
            transition: 0.25s;
            display: flex;
            flex-direction: column;
            box-shadow: 0 5px 18px rgba(0,0,0,0.025);
        }

        .item-card:hover {
            transform: translateY(-5px);
            border-color: var(--gold);
            box-shadow: 0 12px 28px rgba(3,59,46,0.09);
        }

        .image-wrapper {
            position: relative;
            width: 100%;
            overflow: hidden;
            background: #edf1eb;
        }

        .item-image,
        .no-image {
            width: 100%;
            height: 225px;
            object-fit: cover;
            display: block;
            transition: transform 0.35s;
        }

        .item-card:hover .item-image {
            transform: scale(1.04);
        }

        .no-image {
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--muted);
            text-align: center;
            padding: 15px;
            font-size: 14px;
        }

        .auction-label {
            position: absolute;
            top: 14px;
            left: 14px;
            background: var(--emerald);
            color: white;
            padding: 7px 12px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        .preferred-label {
            position: absolute;
            top: 14px;
            right: 14px;
            background: var(--gold-light);
            color: var(--dark-green);
            padding: 7px 11px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 0.5px;
        }

        /* ITEM INFORMATION */

        .item-info {
            padding: 21px;
            flex: 1;
        }

        .category-label {
            display: inline-block;
            background: #f0f5ef;
            color: var(--emerald);
            padding: 6px 10px;
            border-radius: 5px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 0.5px;
            margin-bottom: 12px;
        }

        .item-info h2 {
            color: var(--dark-green);
            font-family: 'Playfair Display', serif;
            font-size: 20px;
            line-height: 1.4;
            margin: 0 0 16px;
            overflow-wrap: anywhere;
        }

        .item-info p {
            color: var(--muted);
            margin: 12px 0;
            font-size: 13px;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .item-info strong {
            color: var(--text);
            font-weight: 700;
        }

        .price {
            color: var(--emerald) !important;
            font-size: 18px !important;
            font-weight: 800;
        }

        .price strong {
            color: var(--emerald);
        }

        .starting-price {
            color: #7c887f !important;
        }

        .deadline {
            border-top: 1px solid var(--border);
            padding-top: 12px;
            margin-top: 15px !important;
        }

        /* VIEW ITEM BUTTON */

        .view-button {
            display: block;
            text-align: center;
            margin: 0 21px 21px;
            padding: 14px 15px;
            min-height: 47px;
            background: var(--emerald);
            color: white;
            text-decoration: none;
            border-radius: 7px;
            font-weight: 800;
            font-size: 13px;
            transition: 0.2s;
        }

        .view-button:hover {
            background: var(--gold);
            color: var(--dark-green);
        }

        /* EMPTY MESSAGE */

        .empty-message {
            background: white;
            padding: 55px 25px;
            border: 1px solid var(--border);
            border-radius: 13px;
            text-align: center;
            color: var(--muted);
            line-height: 1.8;
            box-shadow: 0 5px 18px rgba(0,0,0,0.025);
        }

        .empty-icon {
            font-size: 38px;
            color: var(--gold);
            margin-bottom: 15px;
        }

        .empty-message h2 {
            color: var(--dark-green);
            font-family: 'Playfair Display', serif;
            font-size: 25px;
            margin-bottom: 10px;
        }

        .empty-message p {
            font-size: 14px;
        }

        /* FOOTER */

        footer {
            background: var(--dark-green);
            color: #a8bdb1;
            text-align: center;
            padding: 24px 15px;
            margin-top: 65px;
            font-size: 12px;
            line-height: 1.7;
        }

        footer span {
            color: var(--gold-light);
            font-weight: 800;
            letter-spacing: 1px;
        }

        /* TABLET */

        @media (max-width: 1024px) {
            header {
                padding: 20px 5%;
            }

            .hero {
                padding: 45px 5%;
            }

            .container {
                width: 90%;
            }

            .items-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 20px;
            }

            .item-image,
            .no-image {
                height: 205px;
            }
        }

        /* SMALL TABLETS AND PHONES */

        @media (max-width: 768px) {
            header {
                padding: 18px 5%;
            }

            .container {
                width: 92%;
                margin: 32px auto;
            }

            .items-grid {
                gap: 18px;
            }

            .item-info {
                padding: 17px;
            }

            .item-info h2 {
                font-size: 19px;
            }

            .view-button {
                margin: 0 17px 17px;
            }

            .hero {
                padding: 40px 5%;
            }
        }

        /* MOBILE */

        @media (max-width: 600px) {
            header {
                flex-direction: column;
                align-items: flex-start;
                gap: 14px;
                padding: 18px 5%;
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

            .hero {
                padding: 38px 6%;
            }

            .hero::after {
                right: -10px;
                top: -25px;
                font-size: 170px;
            }

            .hero h1 {
                font-size: 33px;
            }

            .hero p {
                font-size: 13px;
            }

            .container {
                width: 90%;
                margin: 28px auto;
            }

            .section-heading {
                align-items: flex-start;
                flex-direction: column;
                gap: 10px;
            }

            .section-heading h2 {
                font-size: 23px;
            }

            .items-grid {
                grid-template-columns: 1fr;
                gap: 21px;
            }

            .item-image,
            .no-image {
                height: 235px;
            }

            .item-info {
                padding: 21px;
            }

            .item-info h2 {
                font-size: 21px;
            }

            .view-button {
                margin: 0 21px 21px;
                padding: 14px;
                min-height: 49px;
            }

            .empty-message {
                padding: 35px 20px;
            }

            .preference-notice {
                align-items: flex-start;
                padding: 14px;
            }
        }

        /* SMALL PHONES */

        @media (max-width: 380px) {
            header {
                padding: 16px 4%;
            }

            .container {
                width: 92%;
            }

            .hero h1 {
                font-size: 29px;
            }

            .item-image,
            .no-image {
                height: 190px;
            }

            .item-info {
                padding: 16px;
            }

            .item-info h2 {
                font-size: 19px;
            }

            .item-info p {
                font-size: 12px;
            }

            .view-button {
                margin: 0 16px 16px;
            }
        }
    </style>
</head>

<body>

<header>

    <div>
        <div class="logo">BIDORA</div>
        <div class="logo-subtitle">THE ART OF BIDDING</div>
    </div>

    <nav class="header-links">
        <a href="bidder_dashboard.php">Dashboard</a>
        <a href="my_bids.php">My Bids</a>
        <a href="settings.php">Settings</a>
        <a href="../auth/logout.php">Logout</a>
    </nav>

</header>

<section class="hero">
    <div class="hero-label">The BIDORA Collection</div>

    <h1>Discover. Bid. Own.</h1>

    <p>
        Explore exceptional listings, discover unique finds,
        and compete in exciting auctions. Your next great find awaits.
    </p>
</section>

<div class="container">

    <div class="preference-notice">
        <div class="preference-notice-icon">✦</div>

        <div>
            <strong>Your Marketplace, Your Interests</strong>

            <p>
                Auctions from your preferred categories are shown first.
                You can still explore every other available category below.
            </p>
        </div>
    </div>

    <div class="section-heading">

        <h2>Available Auctions</h2>

        <span class="auction-count">
            <?php echo count($items); ?>
            <?php echo count($items) === 1 ? "Auction" : "Auctions"; ?>
            Available
        </span>

    </div>

    <?php if (count($items) > 0): ?>

        <?php if ($preferredCount > 0): ?>
            <p style="
                color: #849087;
                font-size: 12px;
                margin-bottom: 17px;
            ">
                Showing <?php echo $preferredCount; ?>
                auction<?php echo $preferredCount === 1 ? "" : "s"; ?>
                from your preferred categories first.
            </p>
        <?php endif; ?>

        <div class="items-grid">

            <?php foreach ($items as $item): ?>

                <div class="item-card">

                    <div class="image-wrapper">

                        <?php if (!empty($item["image"])): ?>

                            <img
                                class="item-image"
                                src="../uploads/<?php echo e($item["image"]); ?>"
                                alt="<?php echo e($item["item_name"]); ?>"
                            >

                        <?php else: ?>

                            <div class="no-image">
                                No Image Available
                            </div>

                        <?php endif; ?>

                        <span class="auction-label">
                            Live Auction
                        </span>

                        <?php if ((int)$item["is_preferred"] === 1): ?>

                            <span class="preferred-label">
                                For You
                            </span>

                        <?php endif; ?>

                    </div>

                    <div class="item-info">

                        <span class="category-label">
                            <?php
                                echo e(
                                    $item["category_name"] ?? "Uncategorized"
                                );
                            ?>
                        </span>

                        <h2>
                            <?php echo e($item["item_name"]); ?>
                        </h2>

                        <p>
                            <strong>Seller:</strong>
                            <?php echo e($item["seller_name"]); ?>
                        </p>

                        <p class="starting-price">
                            Starting Price:
                            ₱<?php echo number_format((float)$item["starting_price"], 2); ?>
                        </p>

                        <p class="price">
                            Current Price:
                            ₱<?php echo number_format((float)$item["current_price"], 2); ?>
                        </p>

                        <p class="deadline">
                            <strong>Auction Ends:</strong><br>

                            <?php
                                echo e(
                                    date(
                                        "M d, Y h:i A",
                                        strtotime($item["end_date"])
                                    )
                                );
                            ?>
                        </p>

                    </div>

                    <a
                        href="item_details.php?item_id=<?php echo (int)$item["item_id"]; ?>"
                        class="view-button"
                    >
                        View Item &amp; Bid →
                    </a>

                </div>

            <?php endforeach; ?>

        </div>

    <?php else: ?>

        <div class="empty-message">

            <div class="empty-icon">◇</div>

            <h2>No Active Auctions</h2>

            <p>
                There are currently no available auction items.
                Please check again later for new listings.
            </p>

        </div>

    <?php endif; ?>

</div>

<footer>
    <span>BIDORA</span> — The Art of Bidding
    <br>
    Discover exceptional finds. Make every bid count.
</footer>

</body>
</html>
