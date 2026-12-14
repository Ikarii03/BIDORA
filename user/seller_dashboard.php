<?php
session_start();

require_once "../config/db.php";
require_once "../config/auction.php";

// Allow only approved sellers to access Seller Mode.
if (
    !isset($_SESSION["user_id"]) ||
    ($_SESSION["role"] ?? "") !== "seller"
) {
    header("Location: ../auth/login.php");
    exit;
}

$sellerId = (int) $_SESSION["user_id"];

// Confirm that this account is still approved.
$accountStmt = $pdo->prepare(
    "SELECT role, seller_status
     FROM users
     WHERE user_id = :user_id
     LIMIT 1"
);

$accountStmt->execute([":user_id" => $sellerId]);
$account = $accountStmt->fetch(PDO::FETCH_ASSOC);

if (
    !$account ||
    $account["role"] !== "seller" ||
    $account["seller_status"] !== "approved"
) {
    $_SESSION["role"] = "bidder";
    header("Location: bidder_dashboard.php");
    exit;
}

// Generate CSRF token.
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$error = "";

// Switch from Seller Mode to Buyer Mode.
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals($_SESSION["csrf_token"], $_POST["csrf_token"])
    ) {
        $error = "Invalid request. Please refresh the page and try again.";

    } elseif (($_POST["action"] ?? "") === "switch_buyer_mode") {

        $switchStmt = $pdo->prepare(
            "UPDATE users
             SET role = 'bidder'
             WHERE user_id = :user_id
             AND role = 'seller'
             AND seller_status = 'approved'"
        );

        $switchStmt->execute([":user_id" => $sellerId]);

        if ($switchStmt->rowCount() > 0) {
            $_SESSION["role"] = "bidder";
            header("Location: bidder_dashboard.php");
            exit;

        } else {
            $verifyStmt = $pdo->prepare(
                "SELECT role, seller_status
                 FROM users
                 WHERE user_id = :user_id
                 LIMIT 1"
            );

            $verifyStmt->execute([":user_id" => $sellerId]);
            $verifiedAccount = $verifyStmt->fetch(PDO::FETCH_ASSOC);

            if (
                $verifiedAccount &&
                $verifiedAccount["role"] === "bidder"
            ) {
                $_SESSION["role"] = "bidder";
                header("Location: bidder_dashboard.php");
                exit;
            }

            $error = "Unable to switch modes. Please try again.";
        }
    }
}

// Finalize expired auctions.
finalizeExpiredAuctions($pdo);

// Seller auction statistics.
$statsStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total_items,
        COALESCE(SUM(status = 'active' AND end_date > NOW()), 0) AS active_items,
        COALESCE(SUM(status = 'ended'), 0) AS ended_items,
        COALESCE(SUM(status = 'cancelled'), 0) AS cancelled_items
     FROM items
     WHERE seller_id = :seller_id"
);

$statsStmt->execute([":seller_id" => $sellerId]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

// Count cancelled customer orders separately.
$cancelledOrdersStmt = $pdo->prepare(
    "SELECT COUNT(*)
     FROM orders
     WHERE seller_id = :seller_id
       AND order_status = 'cancelled'"
);

$cancelledOrdersStmt->execute([":seller_id" => $sellerId]);
$cancelledOrders = (int) $cancelledOrdersStmt->fetchColumn();

// Recent listings.
$recentStmt = $pdo->prepare(
    "SELECT
        item_id,
        item_name,
        starting_price,
        current_price,
        end_date,
        status
     FROM items
     WHERE seller_id = :seller_id
     ORDER BY created_at DESC
     LIMIT 5"
);

$recentStmt->execute([":seller_id" => $sellerId]);
$recentItems = $recentStmt->fetchAll(PDO::FETCH_ASSOC);

function escape($value) {
    return htmlspecialchars(
        (string)($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Seller Dashboard | BIDORA</title>

<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

html {
    width: 100%;
    overflow-x: hidden;
}

body {
    width: 100%;
    min-height: 100vh;
    background: #f6f7f1;
    color: #263b30;
    font-family: Arial, sans-serif;
    overflow-x: hidden;
}

.sidebar {
    position: fixed;
    left: 0;
    top: 0;
    width: 250px;
    height: 100vh;
    background: #0b4434;
    padding: 30px 20px;
    overflow-y: auto;
    z-index: 10;
    border-right: 1px solid rgba(198, 160, 75, 0.35);
}

.logo {
    color: #e5c777;
    font-family: Georgia, serif;
    font-size: 29px;
    font-weight: bold;
    letter-spacing: 3px;
    margin-bottom: 12px;
}

.logo-line {
    width: 45px;
    height: 2px;
    background: #c6a04b;
    margin-bottom: 43px;
}

.sidebar h3 {
    color: #b8c9bd;
    font-size: 11px;
    letter-spacing: 1.5px;
    margin-bottom: 17px;
}

.sidebar a {
    display: block;
    color: #e3eae4;
    text-decoration: none;
    padding: 14px;
    border-radius: 8px;
    margin-bottom: 9px;
    font-size: 14px;
    transition: 0.2s ease;
    border: 1px solid transparent;
}

.sidebar a:hover,
.sidebar a.active {
    background: rgba(255, 255, 255, 0.11);
    color: #f1d78e;
    border-color: rgba(198, 160, 75, 0.45);
}

.main {
    width: calc(100% - 250px);
    margin-left: 250px;
    padding: 35px;
    min-width: 0;
}

.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
    margin-bottom: 30px;
}

.topbar h1 {
    color: #0b4434;
    font-family: Georgia, serif;
    margin-bottom: 8px;
    font-size: clamp(25px, 3vw, 34px);
}

.topbar p {
    color: #78857d;
    line-height: 1.5;
    font-size: 14px;
}

.topbar-actions {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}

.logout,
.mode-button {
    display: inline-flex;
    justify-content: center;
    align-items: center;
    background: #0b4434;
    color: #f5df9f;
    text-decoration: none;
    padding: 12px 18px;
    min-height: 44px;
    border: 1px solid #c6a04b;
    border-radius: 8px;
    font-weight: bold;
    font-size: 13px;
    font-family: Arial, sans-serif;
    transition: 0.2s ease;
    white-space: nowrap;
    cursor: pointer;
}

.logout:hover,
.mode-button:hover {
    background: #126044;
}

.mode-button {
    background: #fffdf7;
    color: #0b4434;
}

.mode-button:hover {
    background: #edf3ec;
    color: #0b4434;
}

.mode-form {
    display: inline;
}

.error-message {
    background: #fff0ed;
    color: #a33b32;
    border: 1px solid #e8b9b2;
    padding: 13px 16px;
    border-radius: 8px;
    margin-bottom: 20px;
    font-size: 13px;
}

.welcome {
    background:
        radial-gradient(circle at right, rgba(198, 160, 75, 0.18), transparent 38%),
        linear-gradient(120deg, #0b4434, #126044);
    border: 1px solid #c6a04b;
    border-radius: 14px;
    padding: 32px;
    margin-bottom: 32px;
    color: white;
    box-shadow: 0 8px 24px rgba(11, 68, 52, 0.10);
}

.welcome .eyebrow {
    color: #e5c777;
    font-size: 11px;
    letter-spacing: 2px;
    font-weight: bold;
    margin-bottom: 12px;
}

.welcome h2 {
    color: #f6e4ad;
    font-family: Georgia, serif;
    margin-bottom: 12px;
    font-size: clamp(22px, 2.5vw, 29px);
}

.welcome p {
    color: #e1eae2;
    line-height: 1.8;
    font-size: 14px;
    max-width: 700px;
}

.section-title {
    color: #0b4434;
    font-family: Georgia, serif;
    font-size: 22px;
    margin-bottom: 19px;
}

.stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
    gap: 18px;
    margin-bottom: 36px;
}

.stat-card {
    background: #fffdf7;
    border: 1px solid #e5e6dc;
    border-radius: 11px;
    padding: 24px;
    min-width: 0;
    box-shadow: 0 4px 14px rgba(25, 54, 38, 0.04);
    transition: 0.2s ease;
    position: relative;
    overflow: hidden;
}

.stat-card::before {
    content: "";
    position: absolute;
    top: 0;
    left: 0;
    width: 4px;
    height: 100%;
    background: #c6a04b;
}

.stat-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 8px 20px rgba(25, 54, 38, 0.08);
}

.stat-card p {
    color: #78857d;
    margin-bottom: 13px;
    font-size: 13px;
}

.stat-card h2 {
    color: #0b4434;
    font-family: Georgia, serif;
    font-size: 31px;
}

.actions {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 18px;
    margin-bottom: 36px;
}

.action-card {
    background: #fffdf7;
    border: 1px solid #e5e6dc;
    border-radius: 11px;
    padding: 24px;
    min-width: 0;
    box-shadow: 0 4px 14px rgba(25, 54, 38, 0.04);
    transition: 0.2s ease;
}

.action-card:hover {
    transform: translateY(-3px);
    border-color: #c6a04b;
    box-shadow: 0 8px 20px rgba(25, 54, 38, 0.08);
}

.action-icon {
    width: 43px;
    height: 43px;
    display: flex;
    justify-content: center;
    align-items: center;
    background: #edf3ec;
    border: 1px solid #dce6d9;
    border-radius: 10px;
    color: #0b4434;
    font-size: 21px;
    margin-bottom: 17px;
}

.action-card h3 {
    color: #0b4434;
    font-family: Georgia, serif;
    font-size: 18px;
    margin-bottom: 10px;
}

.action-card p {
    color: #78857d;
    font-size: 13px;
    line-height: 1.7;
    margin-bottom: 19px;
}

.action-card a {
    display: inline-flex;
    justify-content: center;
    align-items: center;
    background: #0b4434;
    color: #f5df9f;
    text-decoration: none;
    padding: 11px 16px;
    min-height: 42px;
    border: 1px solid #c6a04b;
    border-radius: 7px;
    font-weight: bold;
    font-size: 12px;
    transition: 0.2s ease;
}

.action-card a:hover {
    background: #126044;
}

.table-container {
    width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    background: #fffdf7;
    border: 1px solid #e5e6dc;
    border-radius: 11px;
    box-shadow: 0 4px 14px rgba(25, 54, 38, 0.04);
}

table {
    width: 100%;
    min-width: 650px;
    border-collapse: collapse;
}

th, td {
    padding: 16px;
    text-align: left;
    border-bottom: 1px solid #e9ebe3;
    white-space: nowrap;
    font-size: 13px;
}

th {
    color: #f5df9f;
    background: #0b4434;
    font-size: 12px;
    letter-spacing: 0.4px;
}

td {
    color: #45584c;
}

tbody tr:hover {
    background: #f5f7ef;
}

tbody tr:last-child td {
    border-bottom: none;
}

.status {
    text-transform: capitalize;
    font-weight: bold;
}

.active-status {
    color: #21804d;
}

.ended-status {
    color: #416b9b;
}

.cancelled-status {
    color: #b34d43;
}

.empty {
    text-align: center;
    padding: 28px;
    color: #78857d;
    white-space: normal;
}

/* CUSTOM CONFIRMATION MODAL */

.modal-overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(8, 29, 21, 0.58);
    z-index: 1000;
    justify-content: center;
    align-items: center;
    padding: 18px;
}

.modal-overlay.show {
    display: flex;
}

.confirm-modal {
    width: 100%;
    max-width: 390px;
    background: #fffdf7;
    border: 1px solid #c6a04b;
    border-radius: 13px;
    padding: 27px;
    box-shadow: 0 18px 55px rgba(0, 0, 0, 0.22);
    animation: modalAppear 0.18s ease-out;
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

.modal-accent {
    width: 42px;
    height: 3px;
    background: #c6a04b;
    margin-bottom: 17px;
    border-radius: 5px;
}

.confirm-modal h2 {
    color: #0b4434;
    font-family: Georgia, serif;
    font-size: 22px;
    margin-bottom: 11px;
}

.confirm-modal p {
    color: #6e7b72;
    font-size: 14px;
    line-height: 1.7;
    margin-bottom: 23px;
}

.modal-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
}

.modal-actions form {
    display: inline-flex;
}

.modal-button {
    border-radius: 7px;
    padding: 11px 17px;
    min-height: 42px;
    font-size: 13px;
    font-weight: bold;
    font-family: Arial, sans-serif;
    cursor: pointer;
    transition: 0.2s ease;
}

.cancel-modal-button {
    color: #0b4434;
    background: #f1f2eb;
    border: 1px solid #d8ded3;
}

.cancel-modal-button:hover {
    background: #e5e9df;
}

.confirm-modal-button {
    color: #f5df9f;
    background: #0b4434;
    border: 1px solid #c6a04b;
}

.confirm-modal-button:hover {
    background: #126044;
}

.modal-button:disabled {
    opacity: 0.6;
    cursor: not-allowed;
}

@media (max-width: 1100px) {
    .main {
        padding: 25px;
    }

    .stats {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .actions {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 850px) {
    .sidebar {
        position: relative;
        width: 100%;
        height: auto;
        padding: 20px;
        border-right: none;
        border-bottom: 1px solid rgba(198, 160, 75, 0.35);
        overflow: visible;
    }

    .logo {
        margin-bottom: 10px;
        font-size: 26px;
    }

    .logo-line {
        margin-bottom: 20px;
    }

    .sidebar h3 {
        margin-bottom: 10px;
    }

    .sidebar nav {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }

    .sidebar a {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        margin-bottom: 0;
        padding: 11px 14px;
        min-height: 44px;
    }

    .main {
        width: 100%;
        margin-left: 0;
        padding: 25px;
    }

    .topbar {
        margin-bottom: 25px;
    }
}

@media (max-width: 600px) {
    .sidebar {
        padding: 18px 15px;
    }

    .sidebar nav {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px;
    }

    .sidebar a {
        width: 100%;
        font-size: 12px;
        text-align: center;
        padding: 11px 8px;
    }

    .main {
        padding: 18px 15px;
    }

    .topbar {
        align-items: flex-start;
        flex-direction: column;
        gap: 15px;
    }

    .topbar h1 {
        font-size: 26px;
    }

    .topbar-actions {
        width: 100%;
        flex-direction: column;
        align-items: stretch;
    }

    .mode-form {
        width: 100%;
    }

    .logout,
    .mode-button {
        width: 100%;
    }

    .welcome {
        padding: 22px;
        margin-bottom: 27px;
    }

    .welcome h2 {
        font-size: 21px;
    }

    .welcome p {
        font-size: 13px;
    }

    .section-title {
        font-size: 19px;
    }

    .stats {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
        margin-bottom: 29px;
    }

    .stat-card {
        padding: 18px;
    }

    .stat-card p {
        font-size: 12px;
    }

    .stat-card h2 {
        font-size: 26px;
    }

    .actions {
        grid-template-columns: 1fr;
        gap: 13px;
        margin-bottom: 29px;
    }

    .action-card {
        padding: 21px;
    }

    .action-card a {
        width: 100%;
    }

    th, td {
        padding: 13px;
        font-size: 12px;
    }

    .confirm-modal {
        padding: 23px;
    }

    .modal-actions {
        flex-direction: column-reverse;
    }

    .modal-actions form {
        width: 100%;
    }

    .modal-button {
        width: 100%;
    }
}

@media (max-width: 360px) {
    .main {
        padding: 15px 12px;
    }

    .stats {
        grid-template-columns: 1fr;
    }

    .stat-card {
        padding: 19px;
    }

    .sidebar nav {
        grid-template-columns: 1fr;
    }

    .welcome {
        padding: 18px;
    }
}
</style>
</head>

<body>

<aside class="sidebar">
    <div class="logo">BIDORA.</div>
    <div class="logo-line"></div>

    <h3>SELLER MENU</h3>

    <nav>
        <a href="seller_dashboard.php" class="active">Dashboard</a>
        <a href="create_item.php">Post an Item</a>
        <a href="my_items.php">My Auctions</a>
        <a href="seller_results.php">Auction Results</a>
        <a href="seller_orders.php">Orders</a>
    </nav>
</aside>

<main class="main">

    <div class="topbar">
        <div>
            <h1>Seller Dashboard</h1>
            <p>Welcome back, <?php echo escape($_SESSION["full_name"] ?? "Seller"); ?>!</p>
        </div>

        <div class="topbar-actions">

            <form
                method="POST"
                action="seller_dashboard.php"
                class="mode-form"
                id="switchModeForm"
            >
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo escape($_SESSION["csrf_token"]); ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="switch_buyer_mode"
                >

                <button
                    type="button"
                    class="mode-button"
                    id="switchModeButton"
                >
                    Switch to Buyer Mode
                </button>
            </form>

            <button
                type="button"
                class="logout"
                id="openLogoutModal"
            >
                Logout
            </button>

        </div>
    </div>

    <?php if ($error !== ""): ?>
        <div class="error-message">
            <?php echo escape($error); ?>
        </div>
    <?php endif; ?>

    <section class="welcome">
        <p class="eyebrow">YOUR BIDORA SELLER SPACE</p>
        <h2>Welcome to Your Seller Dashboard</h2>
        <p>
            Manage your auction listings, publish items for bidding,
            monitor your active auctions, and review your completed
            auction results in one place.
        </p>
    </section>

    <h2 class="section-title">My Auction Statistics</h2>

    <section class="stats">
        <div class="stat-card">
            <p>Total Listings</p>
            <h2><?php echo (int)$stats["total_items"]; ?></h2>
        </div>

        <div class="stat-card">
            <p>Active Auctions</p>
            <h2><?php echo (int)$stats["active_items"]; ?></h2>
        </div>

        <div class="stat-card">
            <p>Ended Auctions</p>
            <h2><?php echo (int)$stats["ended_items"]; ?></h2>
        </div>

        <div class="stat-card">
            <p>Cancelled Auctions</p>
            <h2><?php echo (int)$stats["cancelled_items"]; ?></h2>
        </div>

        <div class="stat-card">
            <p>Cancelled Orders</p>
            <h2><?php echo $cancelledOrders; ?></h2>
        </div>
    </section>

    <h2 class="section-title">Seller Management</h2>

    <section class="actions">

        <div class="action-card">
            <div class="action-icon">＋</div>
            <h3>Post an Item</h3>
            <p>Create a new auction listing and set its starting price and deadline.</p>
            <a href="create_item.php">Create Listing</a>
        </div>

        <div class="action-card">
            <div class="action-icon">◇</div>
            <h3>My Auctions</h3>
            <p>View and monitor all the auction listings you have published.</p>
            <a href="my_items.php">View My Auctions</a>
        </div>

        <div class="action-card">
            <div class="action-icon">✧</div>
            <h3>Auction Results</h3>
            <p>Review completed auctions and see their winning bidders and final prices.</p>
            <a href="seller_results.php">View Results</a>
        </div>

        <div class="action-card">
            <div class="action-icon">▣</div>
            <h3>Customer Orders</h3>
            <p>View customer purchases, check delivery information, and manage order statuses.</p>
            <a href="seller_orders.php">Manage Orders</a>
        </div>

    </section>

    <h2 class="section-title">My Recent Listings</h2>

    <div class="table-container">
        <table>
            <thead>
                <tr>
                    <th>Item ID</th>
                    <th>Item Name</th>
                    <th>Starting Price</th>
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
                            <td>₱<?php echo number_format((float)$item["starting_price"], 2); ?></td>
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
                            You haven't posted any auction listings yet.
                        </td>
                    </tr>

                <?php endif; ?>
            </tbody>
        </table>
    </div>

</main>

<!-- CUSTOM SWITCH MODE CONFIRMATION -->

<div
    class="modal-overlay"
    id="switchModeModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="switchModeTitle"
    aria-describedby="switchModeDescription"
>
    <div class="confirm-modal">

        <div class="modal-accent"></div>

        <h2 id="switchModeTitle">Switch to Buyer Mode?</h2>

        <p id="switchModeDescription">
            Are you sure you want to switch to Buyer Mode?
            You can return to Seller Mode anytime.
        </p>

        <div class="modal-actions">

            <button
                type="button"
                class="modal-button cancel-modal-button"
                id="cancelSwitchMode"
            >
                Cancel
            </button>

            <button
                type="button"
                class="modal-button confirm-modal-button"
                id="confirmSwitchMode"
            >
                Yes, Switch Mode
            </button>

        </div>

    </div>
</div>

<!-- CUSTOM LOGOUT CONFIRMATION -->

<div
    class="modal-overlay"
    id="logoutModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="logoutTitle"
    aria-describedby="logoutDescription"
>
    <div class="confirm-modal">

        <div class="modal-accent"></div>

        <h2 id="logoutTitle">Confirm Logout</h2>

        <p id="logoutDescription">
            Are you sure you want to log out of your BIDORA seller account?
            You will need to log in again to access your account.
        </p>

        <div class="modal-actions">

            <button
                type="button"
                class="modal-button cancel-modal-button"
                id="cancelLogout"
            >
                Stay Logged In
            </button>

            <form action="../auth/logout.php" method="POST" id="logoutForm">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo escape($_SESSION["csrf_token"]); ?>"
                >

                <button
                    type="submit"
                    class="modal-button confirm-modal-button"
                    id="confirmLogout"
                >
                    Yes, Logout
                </button>

            </form>

        </div>

    </div>
</div>

<script>
const switchModeButton = document.getElementById("switchModeButton");
const switchModeModal = document.getElementById("switchModeModal");
const cancelSwitchMode = document.getElementById("cancelSwitchMode");
const confirmSwitchMode = document.getElementById("confirmSwitchMode");
const switchModeForm = document.getElementById("switchModeForm");

function openSwitchModeModal() {
    switchModeModal.classList.add("show");
    cancelSwitchMode.focus();
}

function closeSwitchModeModal() {
    switchModeModal.classList.remove("show");
    switchModeButton.focus();
}

switchModeButton.addEventListener("click", openSwitchModeModal);

cancelSwitchMode.addEventListener("click", closeSwitchModeModal);

confirmSwitchMode.addEventListener("click", function () {
    confirmSwitchMode.disabled = true;
    confirmSwitchMode.textContent = "Switching...";
    switchModeForm.submit();
});

switchModeModal.addEventListener("click", function (event) {
    if (event.target === switchModeModal) {
        closeSwitchModeModal();
    }
});

document.addEventListener("keydown", function (event) {
    if (
        event.key === "Escape" &&
        switchModeModal.classList.contains("show")
    ) {
        closeSwitchModeModal();
    }
});

// LOGOUT CONFIRMATION

const logoutModal = document.getElementById("logoutModal");
const openLogoutModal = document.getElementById("openLogoutModal");
const cancelLogout = document.getElementById("cancelLogout");
const logoutForm = document.getElementById("logoutForm");
const confirmLogout = document.getElementById("confirmLogout");

function openLogoutConfirmation() {
    logoutModal.classList.add("show");
    cancelLogout.focus();
}

function closeLogoutConfirmation() {
    logoutModal.classList.remove("show");
    openLogoutModal.focus();
}

openLogoutModal.addEventListener("click", openLogoutConfirmation);

cancelLogout.addEventListener("click", closeLogoutConfirmation);

logoutModal.addEventListener("click", function (event) {
    if (event.target === logoutModal) {
        closeLogoutConfirmation();
    }
});

document.addEventListener("keydown", function (event) {
    if (
        event.key === "Escape" &&
        logoutModal.classList.contains("show")
    ) {
        closeLogoutConfirmation();
    }
});

logoutForm.addEventListener("submit", function () {
    confirmLogout.disabled = true;
    confirmLogout.textContent = "Logging Out...";
});
</script>

</body>
</html>