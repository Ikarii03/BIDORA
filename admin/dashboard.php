<?php
session_start();

require_once "../config/db.php";
require_once "../config/auction.php";

if (!isset($_SESSION["user_id"]) || ($_SESSION["role"] ?? "") !== "admin") {
    header("Location: ../auth/login.php");
    exit;
}

// CSRF token used by the secure POST logout handler.
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}
$logoutCsrfToken = $_SESSION["csrf_token"];

finalizeExpiredAuctions($pdo);

$usersStmt = $pdo->query(
    "SELECT
        COUNT(*) AS total_users,
        SUM(role = 'seller') AS total_sellers,
        SUM(role = 'bidder') AS total_bidders,
        SUM(role = 'admin') AS total_admins
     FROM users"
);

$userStats = $usersStmt->fetch();

$itemsStmt = $pdo->query(
    "SELECT
        COUNT(*) AS total_items,
        SUM(status = 'active' AND end_date > NOW()) AS active_items,
        SUM(status = 'ended') AS ended_items,
        SUM(status = 'cancelled') AS cancelled_items
     FROM items"
);

$itemStats = $itemsStmt->fetch();

$resultsStmt = $pdo->query(
    "SELECT
        COUNT(*) AS completed_auctions,
        SUM(winner_id IS NOT NULL) AS auctions_with_winners,
        SUM(winner_id IS NULL) AS auctions_without_winners
     FROM auction_results"
);

$resultStats = $resultsStmt->fetch();

$recentStmt = $pdo->query(
    "SELECT
        items.item_id,
        items.item_name,
        items.current_price,
        items.status,
        items.end_date,
        users.full_name AS seller_name
     FROM items
     INNER JOIN users
        ON items.seller_id = users.user_id
     ORDER BY items.created_at DESC
     LIMIT 5"
);

$recentItems = $recentStmt->fetchAll();

function escape($value) {
    return htmlspecialchars($value ?? "", ENT_QUOTES, "UTF-8");
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard | BIDORA</title>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --green: #123c2e;
            --deep-green: #0b2b21;
            --emerald: #1e6248;
            --light-green: #e6f0e9;
            --gold: #c6a45c;
            --gold-light: #e2ca91;
            --ivory: #f7f6f0;
            --white: #ffffff;
            --text: #26382f;
            --muted: #7b8980;
            --border: #e6e9e2;
        }

        body {
            min-height: 100vh;
            background: var(--ivory);
            color: var(--text);
            font-family: 'DM Sans', sans-serif;
            overflow-x: hidden;
        }

        /* SIDEBAR */

        .sidebar {
            position: fixed;
            top: 0;
            left: 0;
            width: 255px;
            height: 100vh;
            padding: 30px 20px;
            background: var(--deep-green);
            color: white;
            z-index: 100;
            overflow-y: auto;
            display: flex;
            flex-direction: column;
        }

        .logo {
            color: var(--gold-light);
            font-family: 'Playfair Display', serif;
            font-size: 31px;
            font-weight: 800;
            letter-spacing: 2px;
            margin-bottom: 55px;
            padding-left: 10px;
        }

        .logo span {
            color: white;
        }

        .sidebar h3 {
            color: #9aafa3;
            font-size: 10px;
            letter-spacing: 2px;
            margin: 0 0 15px 10px;
        }

        .sidebar a {
            display: flex;
            align-items: center;
            gap: 12px;
            color: #d6e2da;
            text-decoration: none;
            padding: 14px 13px;
            border-radius: 8px;
            margin-bottom: 7px;
            font-size: 13px;
            font-weight: 600;
            transition: 0.25s;
        }

        .sidebar a:hover,
        .sidebar a.active {
            background: rgba(198, 164, 92, 0.15);
            color: var(--gold-light);
        }

        .sidebar a.active {
            border-left: 3px solid var(--gold);
        }

        .sidebar-icon {
            width: 23px;
            text-align: center;
            font-size: 17px;
        }

        .sidebar-bottom {
            margin-top: auto;
            padding: 22px 10px 0;
            border-top: 1px solid rgba(255,255,255,0.12);
            color: #9aafa3;
            font-size: 11px;
            line-height: 1.7;
        }

        /* MAIN */

        .main {
            margin-left: 255px;
            padding: 38px 42px;
            width: calc(100% - 255px);
            min-width: 0;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
            margin-bottom: 32px;
        }

        .eyebrow {
            color: var(--emerald);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 2px;
            text-transform: uppercase;
            margin-bottom: 8px;
        }

        .topbar h1 {
            color: var(--green);
            font-family: 'Playfair Display', serif;
            font-size: clamp(27px, 3vw, 36px);
            margin-bottom: 7px;
            overflow-wrap: anywhere;
        }

        .topbar p {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.6;
        }

        .logout {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            min-height: 44px;
            padding: 12px 21px;
            border: none;
            border-radius: 7px;
            background: var(--green);
            color: white;
            text-decoration: none;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            transition: 0.25s;
        }

        .logout:hover {
            background: var(--emerald);
            transform: translateY(-2px);
        }

        /* LOGOUT CONFIRMATION MODAL */

        .modal-overlay {
            position: fixed;
            inset: 0;
            z-index: 1000;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 20px;
            background: rgba(5, 24, 17, 0.68);
            backdrop-filter: blur(4px);
        }

        .modal-overlay.show {
            display: flex;
        }

        .confirm-modal {
            width: 100%;
            max-width: 410px;
            padding: 30px;
            background: var(--white);
            border: 1px solid rgba(198, 164, 92, 0.45);
            border-radius: 14px;
            text-align: center;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.24);
            animation: modalAppear 0.2s ease-out;
        }

        @keyframes modalAppear {
            from {
                opacity: 0;
                transform: translateY(10px) scale(0.98);
            }

            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        .modal-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 58px;
            height: 58px;
            margin: 0 auto 18px;
            border-radius: 50%;
            background: var(--light-green);
            color: var(--green);
            font-size: 25px;
        }

        .confirm-modal h2 {
            margin-bottom: 10px;
            color: var(--green);
            font-family: 'Playfair Display', serif;
            font-size: 24px;
        }

        .confirm-modal p {
            margin-bottom: 24px;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.7;
        }

        .modal-actions {
            display: flex;
            gap: 11px;
        }

        .modal-actions button {
            flex: 1;
            min-height: 44px;
            padding: 11px 15px;
            border: none;
            border-radius: 7px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 800;
            cursor: pointer;
            transition: 0.2s;
        }

        .stay-button {
            background: #edf1ed;
            color: var(--green);
        }

        .stay-button:hover {
            background: #dfe8e0;
        }

        .confirm-logout-button {
            background: var(--green);
            color: white;
        }

        .confirm-logout-button:hover {
            background: var(--emerald);
        }

        @media (max-width: 420px) {
            .confirm-modal {
                padding: 25px 20px;
            }

            .modal-actions {
                flex-direction: column-reverse;
            }
        }

        /* WELCOME BANNER */

        .welcome {
            position: relative;
            overflow: hidden;
            background: linear-gradient(120deg, #123c2e, #205b43);
            border-radius: 13px;
            padding: 35px;
            margin-bottom: 36px;
            color: white;
            box-shadow: 0 10px 25px rgba(18, 60, 46, 0.12);
        }

        .welcome::after {
            content: "✦";
            position: absolute;
            right: 45px;
            top: -30px;
            font-size: 150px;
            color: rgba(226, 202, 145, 0.12);
        }

        .welcome-label {
            color: var(--gold-light);
            font-size: 10px;
            letter-spacing: 2px;
            font-weight: 800;
            margin-bottom: 13px;
        }

        .welcome h2 {
            position: relative;
            z-index: 1;
            font-family: 'Playfair Display', serif;
            font-size: clamp(23px, 3vw, 30px);
            margin-bottom: 12px;
        }

        .welcome p {
            position: relative;
            z-index: 1;
            color: #d5e3da;
            font-size: 13px;
            line-height: 1.8;
            max-width: 650px;
        }

        /* SECTION TITLES */

        .section-heading {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 17px;
            margin-top: 33px;
        }

        .section-heading h2 {
            color: var(--green);
            font-family: 'Playfair Display', serif;
            font-size: 21px;
        }

        .section-heading span {
            height: 1px;
            flex: 1;
            background: var(--border);
        }

        /* STATISTICS */

        .stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 17px;
            margin-bottom: 30px;
        }

        .stat-card {
            position: relative;
            min-width: 0;
            padding: 23px 21px;
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 10px;
            box-shadow: 0 4px 14px rgba(24, 51, 37, 0.035);
            transition: 0.25s;
        }

        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 9px 20px rgba(24, 51, 37, 0.08);
        }

        .stat-card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 20px;
            right: 20px;
            height: 3px;
            background: var(--gold);
            border-radius: 0 0 4px 4px;
        }

        .stat-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 38px;
            height: 38px;
            background: var(--light-green);
            border-radius: 9px;
            font-size: 18px;
            margin-bottom: 17px;
        }

        .stat-card p {
            color: var(--muted);
            font-size: 12px;
            font-weight: 600;
            margin-bottom: 9px;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        .stat-card h2 {
            color: var(--green);
            font-family: 'Playfair Display', serif;
            font-size: clamp(25px, 2.5vw, 31px);
            overflow-wrap: anywhere;
        }

        /* MANAGEMENT */

        .management {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 17px;
            margin-bottom: 35px;
        }

        .management-card {
            min-width: 0;
            padding: 24px;
            background: white;
            border: 1px solid var(--border);
            border-radius: 10px;
            transition: 0.25s;
        }

        .management-card:hover {
            border-color: var(--gold);
            transform: translateY(-3px);
            box-shadow: 0 9px 20px rgba(24, 51, 37, 0.07);
        }

        .management-icon {
            display: flex;
            justify-content: center;
            align-items: center;
            width: 43px;
            height: 43px;
            background: var(--light-green);
            border-radius: 10px;
            font-size: 20px;
            margin-bottom: 17px;
        }

        .management-card h3 {
            color: var(--green);
            font-family: 'Playfair Display', serif;
            font-size: 18px;
            margin-bottom: 10px;
        }

        .management-card p {
            color: var(--muted);
            font-size: 12px;
            line-height: 1.7;
            margin-bottom: 20px;
        }

        .management-card a {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            min-height: 40px;
            padding: 10px 16px;
            background: var(--green);
            color: white;
            border-radius: 6px;
            text-decoration: none;
            font-size: 11px;
            font-weight: 700;
            transition: 0.25s;
        }

        .management-card a:hover {
            background: var(--emerald);
        }

        /* RECENT AUCTIONS */

        .table-container {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            background: white;
            border: 1px solid var(--border);
            border-radius: 10px;
            box-shadow: 0 4px 14px rgba(24, 51, 37, 0.035);
        }

        table {
            width: 100%;
            min-width: 680px;
            border-collapse: collapse;
        }

        th, td {
            padding: 16px;
            text-align: left;
            border-bottom: 1px solid #edf0eb;
            white-space: nowrap;
        }

        th {
            color: var(--green);
            background: #edf3ed;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 0.7px;
            text-transform: uppercase;
        }

        td {
            color: #526158;
            font-size: 12px;
        }

        tbody tr:hover {
            background: #fafbf8;
        }

        tr:last-child td {
            border-bottom: none;
        }

        .status {
            text-transform: capitalize;
            font-weight: 800;
            font-size: 11px;
        }

        .active-status {
            color: #23774c;
        }

        .ended-status {
            color: #8a6a28;
        }

        .cancelled-status {
            color: #b34d4d;
        }

        .empty {
            text-align: center;
            padding: 30px;
            color: var(--muted);
        }

        /* FOOTER */

        .footer {
            text-align: center;
            padding: 30px 10px 10px;
            color: #9aa49c;
            font-size: 11px;
        }

        .footer strong {
            color: var(--emerald);
            letter-spacing: 1px;
        }

        /* TABLET */

        @media (max-width: 1100px) {
            .main {
                padding: 30px 25px;
            }

            .stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .management {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 850px) {
            .sidebar {
                position: relative;
                width: 100%;
                height: auto;
                padding: 20px;
                overflow: visible;
            }

            .logo {
                margin-bottom: 22px;
            }

            .sidebar h3 {
                margin-bottom: 12px;
            }

            .sidebar a {
                display: inline-flex;
                min-height: 43px;
                margin: 0 5px 5px 0;
                padding: 12px;
            }

            .sidebar-bottom {
                display: none;
            }

            .main {
                width: 100%;
                margin-left: 0;
                padding: 27px 23px;
            }
        }

        /* MOBILE */

        @media (max-width: 600px) {
            .sidebar {
                padding: 18px 15px;
            }

            .logo {
                font-size: 27px;
                margin-bottom: 17px;
            }

            .sidebar a {
                font-size: 12px;
                padding: 11px;
            }

            .main {
                padding: 22px 15px;
            }

            .topbar {
                align-items: flex-start;
                flex-direction: column;
                gap: 14px;
            }

            .logout {
                width: 100%;
            }

            .welcome {
                padding: 26px 21px;
                margin-bottom: 28px;
            }

            .welcome::after {
                right: 10px;
                font-size: 100px;
            }

            .section-heading {
                margin-top: 27px;
            }

            .section-heading h2 {
                font-size: 19px;
            }

            .stats {
                gap: 12px;
                margin-bottom: 24px;
            }

            .stat-card {
                padding: 18px 15px;
            }

            .stat-card h2 {
                font-size: 25px;
            }

            .management {
                grid-template-columns: 1fr;
                gap: 13px;
            }

            .management-card {
                padding: 21px;
            }

            .management-card a {
                width: 100%;
            }

            th, td {
                padding: 13px;
            }
        }

        @media (max-width: 380px) {
            .main {
                padding: 18px 12px;
            }

            .stats {
                grid-template-columns: 1fr;
            }

            .stat-card {
                padding: 20px;
            }

            .welcome {
                padding: 22px 17px;
            }

            .sidebar a {
                font-size: 11px;
                padding: 10px;
            }
        }
    </style>
</head>

<body>

<aside class="sidebar">

    <div class="logo">BIDORA<span>.</span></div>

    <h3>ADMIN MENU</h3>

    <a href="dashboard.php" class="active">
        <span class="sidebar-icon">⌂</span>
        Dashboard
    </a>

    <a href="manage_users.php">
        <span class="sidebar-icon">♙</span>
        Manage Users
    </a>

    <a href="manage_items.php">
        <span class="sidebar-icon">◇</span>
        Manage Items
    </a>

    <a href="auction_results.php">
        <span class="sidebar-icon">♛</span>
        Auction Results
    </a>

    <div class="sidebar-bottom">
        <strong>BIDORA.</strong><br>
        Premium Online Auction Platform
    </div>

</aside>

<main class="main">

    <div class="topbar">
        <div>
            <div class="eyebrow">Administration Center</div>
            <h1>Admin Dashboard</h1>
            <p>Welcome back, <?php echo escape($_SESSION["full_name"]); ?>!</p>
        </div>

        <button type="button" class="logout" id="openLogoutModal">
            Logout ↗
        </button>
    </div>

    <section class="welcome">
        <div class="welcome-label">✦ BIDORA ADMINISTRATION</div>
        <h2>Welcome to BIDORA Administration</h2>
        <p>
            Manage registered users, monitor auction listings,
            review completed auctions, and oversee platform activity
            from one central dashboard.
        </p>
    </section>

    <div class="section-heading">
        <h2>User Statistics</h2>
        <span></span>
    </div>

    <section class="stats">

        <div class="stat-card">
            <div class="stat-icon">♙</div>
            <p>Total Users</p>
            <h2><?php echo (int)($userStats["total_users"] ?? 0); ?></h2>
        </div>

        <div class="stat-card">
            <div class="stat-icon">◇</div>
            <p>Total Sellers</p>
            <h2><?php echo (int)($userStats["total_sellers"] ?? 0); ?></h2>
        </div>

        <div class="stat-card">
            <div class="stat-icon">♧</div>
            <p>Total Bidders</p>
            <h2><?php echo (int)($userStats["total_bidders"] ?? 0); ?></h2>
        </div>

        <div class="stat-card">
            <div class="stat-icon">♛</div>
            <p>Administrators</p>
            <h2><?php echo (int)($userStats["total_admins"] ?? 0); ?></h2>
        </div>

    </section>

    <div class="section-heading">
        <h2>Auction Statistics</h2>
        <span></span>
    </div>

    <section class="stats">

        <div class="stat-card">
            <div class="stat-icon">▣</div>
            <p>Total Listings</p>
            <h2><?php echo (int)($itemStats["total_items"] ?? 0); ?></h2>
        </div>

        <div class="stat-card">
            <div class="stat-icon">◉</div>
            <p>Active Auctions</p>
            <h2><?php echo (int)($itemStats["active_items"] ?? 0); ?></h2>
        </div>

        <div class="stat-card">
            <div class="stat-icon">✓</div>
            <p>Ended Auctions</p>
            <h2><?php echo (int)($itemStats["ended_items"] ?? 0); ?></h2>
        </div>

        <div class="stat-card">
            <div class="stat-icon">⊘</div>
            <p>Cancelled Auctions</p>
            <h2><?php echo (int)($itemStats["cancelled_items"] ?? 0); ?></h2>
        </div>

    </section>

    <div class="section-heading">
        <h2>Auction Results Overview</h2>
        <span></span>
    </div>

    <section class="stats">

        <div class="stat-card">
            <div class="stat-icon">▤</div>
            <p>Completed Auctions</p>
            <h2><?php echo (int)($resultStats["completed_auctions"] ?? 0); ?></h2>
        </div>

        <div class="stat-card">
            <div class="stat-icon">♕</div>
            <p>Auctions With Winners</p>
            <h2><?php echo (int)($resultStats["auctions_with_winners"] ?? 0); ?></h2>
        </div>

        <div class="stat-card">
            <div class="stat-icon">○</div>
            <p>Auctions Without Winners</p>
            <h2><?php echo (int)($resultStats["auctions_without_winners"] ?? 0); ?></h2>
        </div>

    </section>

    <div class="section-heading">
        <h2>Management Center</h2>
        <span></span>
    </div>

    <section class="management">

        <div class="management-card">
            <div class="management-icon">♙</div>
            <h3>Manage Users</h3>
            <p>View registered accounts and manage Seller and Bidder roles.</p>
            <a href="manage_users.php">Open Users →</a>
        </div>

        <div class="management-card">
            <div class="management-icon">◇</div>
            <h3>Manage Items</h3>
            <p>Review auction listings and cancel active auctions when necessary.</p>
            <a href="manage_items.php">Open Items →</a>
        </div>

        <div class="management-card">
            <div class="management-icon">♛</div>
            <h3>Auction Results</h3>
            <p>Review winning bidders, final amounts, and completed auctions.</p>
            <a href="auction_results.php">View Results →</a>
        </div>

    </section>

    <div class="section-heading">
        <h2>Recent Auction Listings</h2>
        <span></span>
    </div>

    <div class="table-container">

        <table>

            <thead>
                <tr>
                    <th>Item ID</th>
                    <th>Item Name</th>
                    <th>Seller</th>
                    <th>Current Price</th>
                    <th>Status</th>
                    <th>End Date</th>
                </tr>
            </thead>

            <tbody>

                <?php if (count($recentItems) > 0): ?>

                    <?php foreach ($recentItems as $item): ?>

                        <?php
                        $statusClass = "active-status";

                        if ($item["status"] === "ended") {
                            $statusClass = "ended-status";
                        } elseif ($item["status"] === "cancelled") {
                            $statusClass = "cancelled-status";
                        }
                        ?>

                        <tr>
                            <td><?php echo (int)$item["item_id"]; ?></td>
                            <td><?php echo escape($item["item_name"]); ?></td>
                            <td><?php echo escape($item["seller_name"]); ?></td>
                            <td>₱<?php echo number_format((float)$item["current_price"], 2); ?></td>
                            <td class="status <?php echo $statusClass; ?>">
                                <?php echo escape($item["status"]); ?>
                            </td>
                            <td><?php echo escape($item["end_date"]); ?></td>
                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="6" class="empty">
                            No auction listings available yet.
                        </td>
                    </tr>

                <?php endif; ?>

            </tbody>

        </table>

    </div>

    <footer class="footer">
        © <?php echo date("Y"); ?> <strong>BIDORA.</strong> Premium Online Auction Platform.
    </footer>

</main>

<!-- LOGOUT CONFIRMATION MODAL -->

<div class="modal-overlay" id="logoutModal" aria-hidden="true">

    <div class="confirm-modal"
         role="dialog"
         aria-modal="true"
         aria-labelledby="logoutModalTitle">

        <div class="modal-icon">↗</div>

        <h2 id="logoutModalTitle">Log Out?</h2>

        <p>
            Are you sure you want to log out of your BIDORA Admin account?
        </p>

        <div class="modal-actions">

            <button type="button"
                    class="stay-button"
                    id="stayLoggedIn">
                Stay Logged In
            </button>

            <form action="../auth/logout.php"
                  method="POST"
                  style="flex: 1; margin: 0;">

                <input type="hidden"
                       name="csrf_token"
                       value="<?php echo escape($logoutCsrfToken); ?>">

                <button type="submit"
                        class="confirm-logout-button"
                        style="width: 100%;">
                    Yes, Logout
                </button>

            </form>

        </div>

    </div>

</div>

<script>
    const logoutModal = document.getElementById("logoutModal");
    const openLogoutModal = document.getElementById("openLogoutModal");
    const stayLoggedIn = document.getElementById("stayLoggedIn");

    function showLogoutModal() {
        logoutModal.classList.add("show");
        logoutModal.setAttribute("aria-hidden", "false");
        stayLoggedIn.focus();
    }

    function hideLogoutModal() {
        logoutModal.classList.remove("show");
        logoutModal.setAttribute("aria-hidden", "true");
        openLogoutModal.focus();
    }

    openLogoutModal.addEventListener("click", showLogoutModal);

    stayLoggedIn.addEventListener("click", hideLogoutModal);

    logoutModal.addEventListener("click", function(event) {
        if (event.target === logoutModal) {
            hideLogoutModal();
        }
    });

    document.addEventListener("keydown", function(event) {
        if (
            event.key === "Escape" &&
            logoutModal.classList.contains("show")
        ) {
            hideLogoutModal();
        }
    });
</script>

</body>
</html>