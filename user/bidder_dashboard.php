
<?php
session_start();

require_once "../config/db.php";
require_once "../config/auction.php";

if (!isset($_SESSION["user_id"]) || $_SESSION["role"] !== "bidder") {
    header("Location: ../auth/login.php");
    exit;
}

finalizeExpiredAuctions($pdo);

$bidderId = $_SESSION["user_id"];
$fullName = $_SESSION["full_name"];

function escape($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$statsStmt = $pdo->prepare("
    SELECT
        COUNT(DISTINCT item_id) AS total_participated,
        COUNT(*) AS total_bids
    FROM bids
    WHERE bidder_id = :bidder_id
");
$statsStmt->execute([":bidder_id" => $bidderId]);
$stats = $statsStmt->fetch();

$winningStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT item_id)
    FROM items
    WHERE highest_bidder_id = :bidder_id
    AND status = 'active'
    AND end_date > NOW()
");
$winningStmt->execute([":bidder_id" => $bidderId]);
$currentWinning = $winningStmt->fetchColumn();

$outbidStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT i.item_id)
    FROM items i
    INNER JOIN bids b ON i.item_id = b.item_id
    WHERE b.bidder_id = :bidder_id
    AND i.highest_bidder_id != :bidder_id
    AND i.status = 'active'
    AND i.end_date > NOW()
");
$outbidStmt->execute([":bidder_id" => $bidderId]);
$outbid = $outbidStmt->fetchColumn();

$wonStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM auction_results
    WHERE winner_id = :bidder_id
");
$wonStmt->execute([":bidder_id" => $bidderId]);
$totalWon = $wonStmt->fetchColumn();

$lostStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM auction_results
    WHERE winner_id IS NOT NULL
    AND winner_id != :bidder_id
    AND item_id IN (
        SELECT DISTINCT item_id
        FROM bids
        WHERE bidder_id = :bidder_id
    )
");
$lostStmt->execute([":bidder_id" => $bidderId]);
$totalLost = $lostStmt->fetchColumn();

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
$recentStmt->execute([":bidder_id" => $bidderId]);
$recentAuctions = $recentStmt->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bidder Dashboard | BIDORA</title>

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
        .logout a {
            display: flex;
            align-items: center;
            min-height: 48px;
            padding: 13px 15px;
            color: #d4e0d8;
            text-decoration: none;
            border-radius: 9px;
            font-size: 14px;
            font-weight: 500;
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

        .logout a {
            justify-content: center;
            border: 1px solid rgba(255,255,255,0.2);
            color: #e8c4b9;
        }

        .logout a:hover {
            background: #8b3d31;
            color: white;
            border-color: #8b3d31;
        }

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

            .logout a {
                margin-bottom: 0;
            }

            .main {
                width: 100%;
                margin-left: 0;
                padding: 25px;
            }
        }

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
        }
    </style>
</head>

<body>

    <aside class="sidebar">

        <div class="logo">
            BIDORA
            <span>THE ART OF BIDDING</span>
        </div>

        <h3>Bidder Menu</h3>

        <nav>
            <a href="bidder_dashboard.php" class="active">Dashboard</a>
            <a href="marketplace.php">Browse Marketplace</a>
            <a href="my_bids.php">My Bids</a>
        </nav>

        <div class="logout">
            <a href="../auth/logout.php">Logout</a>
        </div>

    </aside>

    <main class="main">

        <div class="topbar">

            <div>
                <h1>Bidder Dashboard</h1>
                <p class="welcome">
                    Welcome back, <?php echo escape($fullName); ?>!
                    Here's your bidding overview.
                </p>
            </div>

            <div class="user-info">
                Account Type: <span>Bidder</span>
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
                <p><?php echo (int)$stats["total_participated"]; ?></p>
            </div>

            <div class="stat-card">
                <h3>Total Bids Placed</h3>
                <p><?php echo (int)$stats["total_bids"]; ?></p>
            </div>

            <div class="stat-card">
                <h3>Currently Winning</h3>
                <p><?php echo (int)$currentWinning; ?></p>
            </div>

            <div class="stat-card">
                <h3>Auctions Won</h3>
                <p><?php echo (int)$totalWon; ?></p>
            </div>

        </section>

        <section class="section">

            <div class="section-heading">
                <h2>Quick Actions</h2>
                <span class="section-subtitle">Explore your bidder tools</span>
            </div>

            <div class="quick-actions">

                <a href="marketplace.php" class="action-card">
                    <div class="action-icon">◇</div>
                    <h3>Browse Marketplace</h3>
                    <p>
                        Explore available items and participate
                        in active auctions.
                    </p>
                    <span class="action-arrow">Explore Marketplace →</span>
                </a>

                <a href="my_bids.php" class="action-card">
                    <div class="action-icon">♧</div>
                    <h3>My Bids</h3>
                    <p>
                        Check your bidding history, current status,
                        and auction results.
                    </p>
                    <span class="action-arrow">View My Bids →</span>
                </a>

            </div>

        </section>

        <section class="section">

            <div class="section-heading">
                <h2>Recent Bidding Activity</h2>
                <span class="section-subtitle">Your latest 5 auctions</span>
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

                                    } elseif ((int)$auction["winner_id"] === (int)$bidderId) {
                                        $statusText = "You Won!";
                                        $statusClass = "won";

                                    } else {
                                        $statusText = "Auction Lost";
                                        $statusClass = "lost";
                                    }

                                } elseif ((int)$auction["highest_bidder_id"] === (int)$bidderId) {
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
                                        <span class="status <?php echo $statusClass; ?>">
                                            <?php echo escape($statusText); ?>
                                        </span>
                                    </td>

                                    <td>
                                        <a class="view-link"
                                           href="item_details.php?item_id=<?php echo (int)$auction["item_id"]; ?>">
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

</body>
</html>
