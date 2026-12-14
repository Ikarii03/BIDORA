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
$fullName = $_SESSION["full_name"] ?? "Buyer";

// CSRF token
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// Escape output
function escape($value) {
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

// --------------------------------------------------
// 1. GET SELLER APPLICATION STATUS
// --------------------------------------------------

$statusStmt = $pdo->prepare("
    SELECT seller_status
    FROM users
    WHERE user_id = :user_id
    LIMIT 1
");

$statusStmt->execute([
    ":user_id" => $buyerId
]);

$sellerStatus = $statusStmt->fetchColumn();

// --------------------------------------------------
// 2. SWITCH TO SELLER MODE
// --------------------------------------------------

if (
    $_SERVER["REQUEST_METHOD"] === "POST" &&
    ($_POST["action"] ?? "") === "switch_seller_mode"
) {
    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals($_SESSION["csrf_token"], $_POST["csrf_token"])
    ) {
        die("Invalid request. Please refresh the page and try again.");
    }

    // Verify approval directly from the database
    $switchStmt = $pdo->prepare("
        UPDATE users
        SET role = 'seller'
        WHERE user_id = :user_id
        AND seller_status = 'approved'
    ");

    $switchStmt->execute([
        ":user_id" => $buyerId
    ]);

    if ($switchStmt->rowCount() > 0) {
        $_SESSION["role"] = "seller";

        header("Location: seller_dashboard.php");
        exit;
    }

    // Synchronize the session if already a seller
    $verifyStmt = $pdo->prepare("
        SELECT role, seller_status
        FROM users
        WHERE user_id = :user_id
        LIMIT 1
    ");

    $verifyStmt->execute([
        ":user_id" => $buyerId
    ]);

    $account = $verifyStmt->fetch(PDO::FETCH_ASSOC);

    if (
        $account &&
        $account["seller_status"] === "approved"
    ) {
        $_SESSION["role"] = "seller";

        header("Location: seller_dashboard.php");
        exit;
    }

    $sellerStatus = $account["seller_status"] ?? "not_applied";
}

// Finalize expired auctions
finalizeExpiredAuctions($pdo);

// --------------------------------------------------
// 3. BIDDING STATISTICS
// --------------------------------------------------

$statsStmt = $pdo->prepare("
    SELECT
        COUNT(DISTINCT item_id) AS total_participated,
        COUNT(*) AS total_bids
    FROM bids
    WHERE bidder_id = :bidder_id
");

$statsStmt->execute([
    ":bidder_id" => $buyerId
]);

$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

// --------------------------------------------------
// 4. CURRENTLY WINNING
// --------------------------------------------------

$winningStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT item_id)
    FROM items
    WHERE highest_bidder_id = :bidder_id
    AND status = 'active'
    AND end_date > NOW()
");

$winningStmt->execute([
    ":bidder_id" => $buyerId
]);

$currentWinning = (int) $winningStmt->fetchColumn();

// --------------------------------------------------
// 5. AUCTIONS WON
// --------------------------------------------------

$wonStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM auction_results
    WHERE winner_id = :bidder_id
");

$wonStmt->execute([
    ":bidder_id" => $buyerId
]);

$totalWon = (int) $wonStmt->fetchColumn();

// --------------------------------------------------
// 6. RECENT BIDDING ACTIVITY
// --------------------------------------------------

$recentStmt = $pdo->prepare("
    SELECT
        i.item_id,
        i.item_name,
        i.current_price,
        i.end_date,
        i.status,
        i.highest_bidder_id,
        mine.my_highest_bid,
        mine.my_bid_count,
        ar.winner_id,
        ar.winning_amount
    FROM (
        SELECT
            item_id,
            MAX(bid_amount) AS my_highest_bid,
            COUNT(*) AS my_bid_count,
            MAX(bid_time) AS last_bid_time
        FROM bids
        WHERE bidder_id = :bidder_id
        GROUP BY item_id
    ) mine
    INNER JOIN items i ON i.item_id = mine.item_id
    LEFT JOIN auction_results ar ON ar.item_id = i.item_id
    ORDER BY mine.last_bid_time DESC
    LIMIT 5
");

$recentStmt->execute([
    ":bidder_id" => $buyerId
]);

$recentAuctions = $recentStmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Buyer Dashboard | BIDORA</title>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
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

        /* SIDEBAR */

        .sidebar {
            width: 260px;
            height: 100vh;
            position: fixed;
            top: 0;
            left: 0;
            z-index: 10;
            background: var(--dark-green);
            color: white;
            padding: 30px 20px;
            display: flex;
            flex-direction: column;
            overflow-y: auto;
        }

        .logo {
            text-align: center;
            font-family: 'Playfair Display', serif;
            font-size: 32px;
            font-weight: 800;
            letter-spacing: 3px;
            color: var(--gold-light);
            margin-bottom: 45px;
        }

        .logo span {
            display: block;
            font-family: 'DM Sans', sans-serif;
            font-size: 9px;
            letter-spacing: 4px;
            color: #a8bdb1;
            margin-top: 4px;
            font-weight: 500;
        }

        .sidebar h3 {
            color: #91a99b;
            font-size: 11px;
            letter-spacing: 2px;
            text-transform: uppercase;
            margin: 15px 12px;
        }

        .sidebar nav {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .sidebar nav a,
        .logout button {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            min-height: 48px;
            padding: 13px 15px;
            color: #e8c4b9;
            text-decoration: none;
            border-radius: 9px;
            font-size: 14px;
            font-weight: 500;
            font-family: 'DM Sans', sans-serif;
            background: transparent;
            border: 1px solid rgba(255,255,255,0.2);
            cursor: pointer;
            transition: 0.25s;
        }

        .sidebar nav a:hover,
        .sidebar nav a.active {
            background: var(--gold);
            color: var(--dark-green);
            font-weight: 700;
        }

        .logout {
            margin-top: auto;
            padding-top: 25px;
        }

        .logout button:hover {
            background: #8b3d31;
            color: white;
            border-color: #8b3d31;
        }

        /* MAIN */

        .main {
            width: calc(100% - 260px);
            min-width: 0;
            margin-left: 260px;
            padding: 38px;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
            margin-bottom: 35px;
        }

        .topbar h1 {
            color: var(--dark-green);
            font-family: 'Playfair Display', serif;
            font-size: clamp(27px, 3vw, 35px);
            margin-bottom: 8px;
        }

        .welcome {
            color: var(--muted);
            font-size: 14px;
            line-height: 1.6;
        }

        .user-info {
            background: var(--white);
            padding: 13px 20px;
            border: 1px solid var(--border);
            border-radius: 10px;
            font-size: 13px;
            color: var(--muted);
            box-shadow: 0 4px 15px rgba(0,0,0,0.03);
        }

        .user-info span {
            color: var(--emerald);
            font-weight: 800;
            margin-left: 5px;
        }

        /* WELCOME BANNER */

        .welcome-banner {
            background: linear-gradient(115deg, #064e3b, #0b6650);
            border-radius: 16px;
            padding: 30px 35px;
            color: white;
            margin-bottom: 28px;
            position: relative;
            overflow: hidden;
        }

        .welcome-banner::after {
            content: "B";
            position: absolute;
            right: 35px;
            top: -55px;
            font-family: 'Playfair Display', serif;
            font-size: 220px;
            color: rgba(255,255,255,0.045);
            pointer-events: none;
        }

        .banner-label {
            color: var(--gold-light);
            font-size: 11px;
            letter-spacing: 2px;
            font-weight: 700;
            text-transform: uppercase;
            margin-bottom: 10px;
        }

        .welcome-banner h2 {
            font-family: 'Playfair Display', serif;
            font-size: clamp(23px, 3vw, 30px);
            margin-bottom: 9px;
        }

        .welcome-banner p {
            color: #d4e6dc;
            font-size: 14px;
            line-height: 1.6;
            max-width: 550px;
        }

        /* STATISTICS */

        .stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: white;
            padding: 24px;
            border: 1px solid var(--border);
            border-radius: 13px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.025);
            border-top: 3px solid var(--gold);
            min-width: 0;
            transition: 0.25s;
        }

        .stat-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 9px 22px rgba(0,0,0,0.06);
        }

        .stat-card h3 {
            color: var(--muted);
            font-size: 12px;
            font-weight: 600;
            margin-bottom: 13px;
            line-height: 1.5;
        }

        .stat-card p {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            font-size: 34px;
            font-weight: 700;
        }

        /* SECTIONS */

        .section {
            background: white;
            padding: 27px;
            border: 1px solid var(--border);
            border-radius: 14px;
            margin-bottom: 25px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.025);
            min-width: 0;
        }

        .section-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 22px;
        }

        .section h2 {
            color: var(--dark-green);
            font-family: 'Playfair Display', serif;
            font-size: 21px;
        }

        .section-subtitle {
            color: var(--muted);
            font-size: 12px;
        }

        /* QUICK ACTIONS */

        .quick-actions {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .action-card {
            display: block;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 23px;
            text-decoration: none;
            color: var(--text);
            transition: 0.25s;
            min-width: 0;
        }

        .action-card:hover {
            border-color: var(--gold);
            background: #fffdf7;
            transform: translateY(-3px);
        }

        .action-icon {
            width: 42px;
            height: 42px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #edf5ef;
            border-radius: 10px;
            color: var(--emerald);
            font-size: 20px;
            margin-bottom: 16px;
        }

        .action-card h3 {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            font-size: 18px;
            margin-bottom: 9px;
        }

        .action-card p {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.7;
        }

        .action-arrow {
            display: inline-block;
            color: var(--gold);
            font-size: 13px;
            font-weight: 700;
            margin-top: 16px;
        }

        /* RECENT ACTIVITY TABLE */

        .table-container {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            border: 1px solid var(--border);
            border-radius: 10px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 680px;
        }

        th, td {
            padding: 16px;
            text-align: left;
            border-bottom: 1px solid #edf0e9;
            font-size: 13px;
            white-space: nowrap;
        }

        th {
            background: var(--deep-emerald);
            color: #f5ead0;
            font-size: 11px;
            letter-spacing: 1px;
            text-transform: uppercase;
            font-weight: 700;
        }

        tbody tr:hover {
            background: #fbfcf8;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .status {
            display: inline-block;
            padding: 7px 11px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
        }

        .winning {
            background: #e1f2e7;
            color: #17633c;
        }

        .outbid {
            background: #fbe8e5;
            color: #a33d30;
        }

        .won {
            background: #f8edcf;
            color: #84611d;
        }

        .lost {
            background: #eceeea;
            color: #5e665f;
        }

        .pending {
            background: #e8eff7;
            color: #365c83;
        }

        .cancelled {
            background: #f0e9f6;
            color: #704a8b;
        }

        .view-link {
            display: inline-block;
            color: var(--emerald);
            text-decoration: none;
            font-weight: 800;
            padding: 7px 12px;
            border: 1px solid #d7e5d9;
            border-radius: 7px;
            transition: 0.2s;
        }

        .view-link:hover {
            background: var(--emerald);
            border-color: var(--emerald);
            color: white;
        }

        .empty {
            color: var(--muted);
            text-align: center;
            padding: 35px;
            white-space: normal;
            line-height: 1.7;
        }

        /* SELLER MODE CARD */

        .mode-card {
            background: #f5f8f3;
            border: 1px solid #dce8dc;
            border-radius: 12px;
            padding: 22px;
        }

        .mode-card h3 {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            font-size: 18px;
            margin-bottom: 8px;
        }

        .mode-card p {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.7;
            margin-bottom: 15px;
        }

        .mode-button {
            display: inline-block;
            border: none;
            border-radius: 8px;
            padding: 12px 18px;
            background: var(--emerald);
            color: white;
            font-family: 'DM Sans', sans-serif;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            transition: 0.2s;
        }

        .mode-button:hover {
            background: var(--dark-green);
            transform: translateY(-2px);
        }

        .mode-button:disabled {
            opacity: 0.6;
            cursor: not-allowed;
            transform: none;
        }

        .application-status {
            display: inline-block;
            padding: 7px 12px;
            border-radius: 20px;
            background: #fff2d9;
            color: #805b17;
            font-size: 12px;
            font-weight: 700;
        }

        /* CUSTOM CONFIRMATION MODAL */

        .modal-overlay {
            position: fixed;
            inset: 0;
            z-index: 1000;
            background: rgba(2, 25, 18, 0.68);
            display: none;
            align-items: center;
            justify-content: center;
            padding: 20px;
            backdrop-filter: blur(4px);
        }

        .modal-overlay.show {
            display: flex;
        }

        .confirm-modal {
            width: 100%;
            max-width: 430px;
            background: var(--ivory);
            border: 1px solid var(--gold);
            border-radius: 15px;
            padding: 30px;
            text-align: center;
            box-shadow: 0 20px 60px rgba(0,0,0,0.25);
            animation: modalAppear 0.2s ease-out;
        }

        @keyframes modalAppear {
            from {
                opacity: 0;
                transform: translateY(12px) scale(0.98);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        .modal-icon {
            width: 55px;
            height: 55px;
            margin: 0 auto 17px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: #e8f1e9;
            color: var(--emerald);
            font-size: 25px;
            border: 1px solid #d5e5d7;
        }

        .confirm-modal h2 {
            color: var(--dark-green);
            font-family: 'Playfair Display', serif;
            font-size: 23px;
            margin-bottom: 10px;
        }

        .confirm-modal p {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.7;
            margin-bottom: 23px;
        }

        .modal-actions {
            display: flex;
            gap: 11px;
        }

        .modal-button {
            flex: 1;
            min-height: 45px;
            border-radius: 7px;
            font-family: 'DM Sans', sans-serif;
            font-size: 13px;
            font-weight: 800;
            cursor: pointer;
            transition: 0.2s;
        }

        .modal-cancel {
            background: white;
            border: 1px solid var(--border);
            color: var(--text);
        }

        .modal-cancel:hover {
            background: #f0f1eb;
        }

        .modal-confirm {
            background: var(--emerald);
            border: 1px solid var(--emerald);
            color: white;
        }

        .modal-confirm:hover {
            background: var(--dark-green);
        }

        .modal-confirm:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

        /* TABLET */

        @media (max-width: 1100px) {
            .main {
                padding: 27px;
            }

            .stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 850px) {
            .sidebar {
                width: 100%;
                height: auto;
                position: relative;
                padding: 20px;
                border-bottom: 1px solid rgba(255,255,255,0.1);
            }

            .logo {
                margin-bottom: 15px;
            }

            .sidebar h3 {
                margin: 10px 0;
            }

            .sidebar nav {
                display: grid;
                grid-template-columns: repeat(3, minmax(0, 1fr));
                gap: 8px;
            }

            .sidebar nav a {
                justify-content: center;
                text-align: center;
                padding: 11px 8px;
                font-size: 13px;
            }

            .logout {
                margin-top: 12px;
                padding-top: 0;
            }

            .main {
                width: 100%;
                margin-left: 0;
                padding: 25px;
            }
        }

        /* MOBILE */

        @media (max-width: 600px) {
            .sidebar {
                padding: 18px 15px;
            }

            .sidebar nav {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .main {
                padding: 18px 15px;
            }

            .topbar {
                align-items: flex-start;
                flex-direction: column;
                gap: 14px;
                margin-bottom: 23px;
            }

            .topbar h1 {
                font-size: 27px;
            }

            .user-info {
                width: 100%;
                text-align: center;
            }

            .welcome-banner {
                padding: 25px 22px;
            }

            .welcome-banner::after {
                right: 5px;
                font-size: 150px;
            }

            .stats {
                gap: 12px;
                margin-bottom: 22px;
            }

            .stat-card {
                padding: 17px;
            }

            .stat-card h3 {
                font-size: 11px;
            }

            .stat-card p {
                font-size: 29px;
            }

            .section {
                padding: 19px;
                margin-bottom: 20px;
            }

            .section h2 {
                font-size: 19px;
            }

            .quick-actions {
                grid-template-columns: 1fr;
                gap: 12px;
            }

            .action-card {
                padding: 19px;
            }

            th, td {
                padding: 13px;
                font-size: 12px;
            }

            .confirm-modal {
                padding: 25px 20px;
            }

            .confirm-modal h2 {
                font-size: 21px;
            }
        }

        @media (max-width: 360px) {
            .main {
                padding: 15px 12px;
            }

            .stats {
                grid-template-columns: 1fr;
            }

            .sidebar nav {
                grid-template-columns: 1fr;
            }

            .section {
                padding: 15px;
            }

            .modal-actions {
                flex-direction: column-reverse;
            }
        }
    </style>
</head>

<body>

<aside class="sidebar">

    <div class="logo">
        BIDORA
        <span>THE ART OF BIDDING</span>
    </div>

    <h3>Buyer Menu</h3>

    <nav>
        <a href="bidder_dashboard.php" class="active">Dashboard</a>
        <a href="marketplace.php">Browse Marketplace</a>
        <a href="my_bids.php">My Bids</a>
        <a href="my_won_auctions.php">My Won Auctions</a>
        <a href="settings.php">Settings</a>
    </nav>

    <div class="logout">
        <button type="button" id="openLogoutModal">Logout</button>
    </div>

</aside>

<main class="main">

    <div class="topbar">

        <div>
            <h1>Buyer Dashboard</h1>

            <p class="welcome">
                Welcome back, <?php echo escape($fullName); ?>!
                Here's your bidding overview.
            </p>
        </div>

        <div class="user-info">
            Account Type: <span>Buyer</span>
        </div>

    </div>

    <section class="welcome-banner">

        <div class="banner-label">Your bidding journey</div>

        <h2>Discover Something Exceptional.</h2>

        <p>
            Explore exclusive listings, follow your favorite auctions,
            and make every bid count.
        </p>

    </section>

    <section class="stats">

        <div class="stat-card">
            <h3>Auctions Participated</h3>
            <p><?php echo (int)($stats["total_participated"] ?? 0); ?></p>
        </div>

        <div class="stat-card">
            <h3>Total Bids Placed</h3>
            <p><?php echo (int)($stats["total_bids"] ?? 0); ?></p>
        </div>

        <div class="stat-card">
            <h3>Currently Winning</h3>
            <p><?php echo $currentWinning; ?></p>
        </div>

        <div class="stat-card">
            <h3>Auctions Won</h3>
            <p><?php echo $totalWon; ?></p>
        </div>

    </section>

    <section class="section">

        <div class="section-heading">
            <h2>Quick Actions</h2>
            <span class="section-subtitle">Explore your buyer tools</span>
        </div>

        <div class="quick-actions">

            <a href="marketplace.php" class="action-card">

                <div class="action-icon">◇</div>

                <h3>Browse Marketplace</h3>

                <p>
                    Explore available items and participate
                    in active auctions.
                </p>

                <span class="action-arrow">
                    Explore Marketplace →
                </span>

            </a>

            <a href="my_bids.php" class="action-card">

                <div class="action-icon">♧</div>

                <h3>My Bids</h3>

                <p>
                    Check your bidding history, current status,
                    and auction results.
                </p>

                <span class="action-arrow">
                    View My Bids →
                </span>

            </a>

            <a href="my_won_auctions.php" class="action-card">

                <div class="action-icon">♛</div>

                <h3>My Won Auctions</h3>

                <p>
                    View the auctions you have won and proceed
                    to checkout to arrange your delivery.
                </p>

                <span class="action-arrow">
                    View Won Auctions →
                </span>

            </a>

        </div>

    </section>

    <?php if ($sellerStatus === "approved"): ?>

        <section class="section">

            <div class="section-heading">
                <h2>Seller Mode</h2>
                <span class="section-subtitle">Your seller application is approved</span>
            </div>

            <div class="mode-card">

                <h3>Your seller account is ready.</h3>

                <p>
                    You can now switch to Seller Mode to manage your
                    listings and seller activities. You can return to
                    Buyer Mode whenever you want.
                </p>

                <form method="POST" id="switchSellerForm">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?php echo escape($_SESSION["csrf_token"]); ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="switch_seller_mode"
                    >

                    <button type="submit" class="mode-button" id="switchSellerButton">
                        Switch to Seller Mode →
                    </button>

                </form>

            </div>

        </section>

    <?php elseif ($sellerStatus === "pending"): ?>

        <section class="section">

            <div class="section-heading">
                <h2>Seller Application</h2>
            </div>

            <div class="mode-card">
                <h3>Your application is being reviewed.</h3>

                <p>
                    The administrator has not finished reviewing
                    your seller application yet.
                </p>

                <span class="application-status">Application Pending</span>
            </div>

        </section>

    <?php endif; ?>

    <section class="section">

        <div class="section-heading">
            <h2>Recent Bidding Activity</h2>

            <span class="section-subtitle">
                Your latest 5 auctions
            </span>
        </div>

        <div class="table-container">

            <table>

                <thead>
                    <tr>
                        <th>Item Name</th>
                        <th>My Highest Bid</th>
                        <th>Current Price</th>
                        <th>My Bids</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (count($recentAuctions) > 0): ?>

                        <?php foreach ($recentAuctions as $auction): ?>

                            <?php
                            $statusText = "";
                            $statusClass = "";

                            if ($auction["status"] === "cancelled") {

                                $statusText = "Cancelled";
                                $statusClass = "cancelled";

                            } elseif ($auction["status"] === "ended") {

                                if ($auction["winner_id"] === null) {

                                    $statusText = "No Winner";
                                    $statusClass = "pending";

                                } elseif (
                                    (int)$auction["winner_id"] === $buyerId
                                ) {

                                    $statusText = "You Won!";
                                    $statusClass = "won";

                                } else {

                                    $statusText = "Auction Lost";
                                    $statusClass = "lost";
                                }

                            } elseif (
                                (int)$auction["highest_bidder_id"] === $buyerId
                            ) {

                                $statusText = "Currently Winning";
                                $statusClass = "winning";

                            } else {

                                $statusText = "Outbid";
                                $statusClass = "outbid";
                            }
                            ?>

                            <tr>

                                <td>
                                    <?php echo escape($auction["item_name"]); ?>
                                </td>

                                <td>
                                    ₱<?php echo number_format((float)$auction["my_highest_bid"], 2); ?>
                                </td>

                                <td>
                                    ₱<?php echo number_format((float)$auction["current_price"], 2); ?>
                                </td>

                                <td>
                                    <?php echo (int)$auction["my_bid_count"]; ?>
                                </td>

                                <td>
                                    <span class="status <?php echo escape($statusClass); ?>">
                                        <?php echo escape($statusText); ?>
                                    </span>
                                </td>

                                <td>
                                    <a
                                        class="view-link"
                                        href="item_details.php?item_id=<?php echo (int)$auction["item_id"]; ?>"
                                    >
                                        View
                                    </a>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="6" class="empty">
                                You haven't participated in any auctions yet.
                                <br><br>
                                Visit the marketplace to start bidding!
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

<!-- CUSTOM SELLER MODE CONFIRMATION MODAL -->

<div class="modal-overlay" id="sellerModal">

    <div
        class="confirm-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="sellerModalTitle"
        aria-describedby="sellerModalDescription"
    >

        <div class="modal-icon">✦</div>

        <h2 id="sellerModalTitle">Switch to Seller Mode?</h2>

        <p id="sellerModalDescription">
            You are about to switch from Buyer Mode to Seller Mode.
            You can return to Buyer Mode whenever you want.
            Your account and buyer activities will remain intact.
        </p>

        <div class="modal-actions">

            <button
                type="button"
                class="modal-button modal-cancel"
                id="cancelSellerSwitch"
            >
                Stay in Buyer Mode
            </button>

            <button
                type="button"
                class="modal-button modal-confirm"
                id="confirmSellerSwitch"
            >
                Yes, Switch Mode
            </button>

        </div>

    </div>

</div>

<!-- CUSTOM LOGOUT CONFIRMATION MODAL -->

<div class="modal-overlay" id="logoutModal">

    <div
        class="confirm-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="logoutModalTitle"
        aria-describedby="logoutModalDescription"
    >

        <div class="modal-icon">↪</div>

        <h2 id="logoutModalTitle">Confirm Logout</h2>

        <p id="logoutModalDescription">
            Are you sure you want to log out of your BIDORA account?
            You will need to log in again to access your account.
        </p>

        <div class="modal-actions">

            <button
                type="button"
                class="modal-button modal-cancel"
                id="cancelLogout"
            >
                Stay Logged In
            </button>

            <form action="../auth/logout.php" method="POST" id="logoutForm" style="flex: 1;">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo escape($_SESSION["csrf_token"]); ?>"
                >

                <button
                    type="submit"
                    class="modal-button modal-confirm"
                    id="confirmLogout"
                    style="width: 100%;"
                >
                    Yes, Logout
                </button>

            </form>

        </div>

    </div>

</div>

<script>
    const sellerForm = document.getElementById("switchSellerForm");
    const sellerModal = document.getElementById("sellerModal");
    const cancelSellerSwitch = document.getElementById("cancelSellerSwitch");
    const confirmSellerSwitch = document.getElementById("confirmSellerSwitch");

    let confirmedSellerSwitch = false;

    function openSellerModal() {
        sellerModal.classList.add("show");
        confirmSellerSwitch.focus();
    }

    function closeSellerModal() {
        sellerModal.classList.remove("show");
    }

    if (sellerForm) {

        sellerForm.addEventListener("submit", function(event) {

            if (!confirmedSellerSwitch) {
                event.preventDefault();
                openSellerModal();
            }

        });

    }

    cancelSellerSwitch.addEventListener("click", function() {
        closeSellerModal();
    });

    confirmSellerSwitch.addEventListener("click", function() {

        if (!sellerForm) {
            return;
        }

        confirmedSellerSwitch = true;
        confirmSellerSwitch.disabled = true;
        confirmSellerSwitch.textContent = "Switching...";

        sellerForm.requestSubmit();

    });

    sellerModal.addEventListener("click", function(event) {

        if (event.target === sellerModal) {
            closeSellerModal();
        }

    });

    document.addEventListener("keydown", function(event) {

        if (
            event.key === "Escape" &&
            sellerModal.classList.contains("show")
        ) {
            closeSellerModal();
        }

    });

    // LOGOUT CONFIRMATION
    const logoutModal = document.getElementById("logoutModal");
    const openLogoutModal = document.getElementById("openLogoutModal");
    const cancelLogout = document.getElementById("cancelLogout");
    const logoutForm = document.getElementById("logoutForm");
    const confirmLogout = document.getElementById("confirmLogout");

    openLogoutModal.addEventListener("click", function() {
        logoutModal.classList.add("show");
        confirmLogout.focus();
    });

    cancelLogout.addEventListener("click", function() {
        logoutModal.classList.remove("show");
        openLogoutModal.focus();
    });

    logoutModal.addEventListener("click", function(event) {
        if (event.target === logoutModal) {
            logoutModal.classList.remove("show");
            openLogoutModal.focus();
        }
    });

    document.addEventListener("keydown", function(event) {
        if (
            event.key === "Escape" &&
            logoutModal.classList.contains("show")
        ) {
            logoutModal.classList.remove("show");
            openLogoutModal.focus();
        }
    });

    logoutForm.addEventListener("submit", function() {
        confirmLogout.disabled = true;
        confirmLogout.textContent = "Logging Out...";
    });

</script>

</body>
</html>