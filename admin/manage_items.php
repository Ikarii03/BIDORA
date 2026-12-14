<?php
session_start();

require_once "../config/db.php";
require_once "../config/auction.php";

// Admin-only access
if (
    !isset($_SESSION["user_id"]) ||
    ($_SESSION["role"] ?? "") !== "admin"
) {
    header("Location: ../auth/login.php");
    exit;
}

// Finalize expired auctions
finalizeExpiredAuctions($pdo);

// CSRF token
if (
    empty($_SESSION["csrf_token"]) ||
    !is_string($_SESSION["csrf_token"])
) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

function escape($value) {
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

// Handle auction cancellation
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["csrf_token"], $token)
    ) {
        $_SESSION["manage_items_message"] = "Invalid request. Please try again.";
        $_SESSION["manage_items_type"] = "error";

        header("Location: manage_items.php");
        exit;
    }

    $itemId = filter_input(INPUT_POST, "item_id", FILTER_VALIDATE_INT);
    $action = $_POST["action"] ?? "";

    if (!$itemId || $action !== "cancel") {
        $_SESSION["manage_items_message"] = "Invalid action or item selected.";
        $_SESSION["manage_items_type"] = "error";

        header("Location: manage_items.php");
        exit;
    }

    try {

        $pdo->beginTransaction();

        // Lock the selected listing before checking its status.
        $itemStmt = $pdo->prepare(
            "SELECT item_id, status, end_date
             FROM items
             WHERE item_id = :item_id
             FOR UPDATE"
        );

        $itemStmt->execute([
            ":item_id" => $itemId
        ]);

        $item = $itemStmt->fetch(PDO::FETCH_ASSOC);

        if (!$item) {
            throw new Exception("The selected auction listing was not found.");
        }

        if ($item["status"] !== "active") {
            throw new Exception(
                "This listing cannot be cancelled because it is no longer active."
            );
        }

        // Confirm that the auction has not expired.
        $dateStmt = $pdo->prepare(
            "SELECT (end_date > NOW()) AS is_not_expired
             FROM items
             WHERE item_id = :item_id"
        );

        $dateStmt->execute([
            ":item_id" => $itemId
        ]);

        $dateResult = $dateStmt->fetch(PDO::FETCH_ASSOC);

        if (!$dateResult || (int)$dateResult["is_not_expired"] !== 1) {
            throw new Exception(
                "This auction has already ended and cannot be cancelled."
            );
        }

        // Cancel the active listing.
        $cancelStmt = $pdo->prepare(
            "UPDATE items
             SET status = 'cancelled'
             WHERE item_id = :item_id
             AND status = 'active'
             AND end_date > NOW()"
        );

        $cancelStmt->execute([
            ":item_id" => $itemId
        ]);

        if ($cancelStmt->rowCount() !== 1) {
            throw new Exception(
                "The listing could not be cancelled. Please refresh and try again."
            );
        }

        $pdo->commit();

        $_SESSION["manage_items_message"] =
            "Auction listing successfully cancelled.";

        $_SESSION["manage_items_type"] = "success";

    } catch (PDOException $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log("Admin auction cancellation database error: " . $e->getMessage());

        $_SESSION["manage_items_message"] =
            "A database error occurred. Please try again.";

        $_SESSION["manage_items_type"] = "error";

    } catch (Exception $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $_SESSION["manage_items_message"] = $e->getMessage();
        $_SESSION["manage_items_type"] = "error";
    }

    header("Location: manage_items.php");
    exit;
}

// Retrieve messages
$message = $_SESSION["manage_items_message"] ?? "";
$messageType = $_SESSION["manage_items_type"] ?? "";

unset($_SESSION["manage_items_message"]);
unset($_SESSION["manage_items_type"]);

// Listing filter
$filterInput = $_GET["status"] ?? "all";
$filter = is_string($filterInput) ? $filterInput : "all";

$allowedFilters = ["all", "active", "ended", "cancelled"];

if (!in_array($filter, $allowedFilters, true)) {
    $filter = "all";
}

// Retrieve auction listings
if ($filter === "all") {

    $itemsStmt = $pdo->query(
        "SELECT
            items.item_id,
            items.item_name,
            items.description,
            items.image,
            items.starting_price,
            items.current_price,
            items.end_date,
            items.status,
            items.created_at,
            users.full_name AS seller_name,
            users.username AS seller_username,
            COUNT(bids.bid_id) AS total_bids
         FROM items
         INNER JOIN users
            ON items.seller_id = users.user_id
         LEFT JOIN bids
            ON items.item_id = bids.item_id
         GROUP BY items.item_id
         ORDER BY items.item_id DESC"
    );

} else {

    $itemsStmt = $pdo->prepare(
        "SELECT
            items.item_id,
            items.item_name,
            items.description,
            items.image,
            items.starting_price,
            items.current_price,
            items.end_date,
            items.status,
            items.created_at,
            users.full_name AS seller_name,
            users.username AS seller_username,
            COUNT(bids.bid_id) AS total_bids
         FROM items
         INNER JOIN users
            ON items.seller_id = users.user_id
         LEFT JOIN bids
            ON items.item_id = bids.item_id
         WHERE items.status = :status
         GROUP BY items.item_id
         ORDER BY items.item_id DESC"
    );

    $itemsStmt->execute([
        ":status" => $filter
    ]);
}

$items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
$totalDisplayed = count($items);
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Manage Items | BIDORA</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

    <style>

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        :root {
            --green: #123d32;
            --green-dark: #0b2b24;
            --green-light: #e8f0eb;
            --gold: #b99551;
            --gold-light: #d8bd82;
            --ivory: #faf9f5;
            --white: #ffffff;
            --text: #263c34;
            --muted: #78857d;
            --border: #e5e9e3;
            --red: #a83c3c;
        }

        body {
            min-height: 100vh;
            background: var(--ivory);
            color: var(--text);
            font-family: "DM Sans", sans-serif;
            padding: 35px;
            overflow-x: hidden;
        }

        a {
            text-decoration: none;
        }

        button {
            font: inherit;
        }

        .container {
            width: 100%;
            max-width: 1300px;
            margin: auto;
        }

        /* HEADER */

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
            margin-bottom: 28px;
        }

        .eyebrow {
            color: var(--gold);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 2.5px;
            text-transform: uppercase;
            margin-bottom: 9px;
        }

        h1 {
            font-family: "Playfair Display", serif;
            color: var(--green);
            font-size: clamp(28px, 4vw, 38px);
            margin-bottom: 7px;
            overflow-wrap: anywhere;
        }

        .subtitle {
            color: var(--muted);
            font-size: 14px;
            line-height: 1.6;
        }

        .back-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 46px;
            padding: 12px 20px;
            background: var(--green);
            color: white;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 700;
            transition: 0.2s;
        }

        .back-button:hover {
            background: var(--green-dark);
            transform: translateY(-2px);
        }

        /* SUMMARY */

        .summary {
            background: var(--green);
            color: white;
            padding: 24px 27px;
            border-radius: 10px;
            margin-bottom: 25px;
            border-left: 5px solid var(--gold);
            box-shadow: 0 8px 22px rgba(18, 61, 50, 0.08);
        }

        .summary-label {
            color: #d8e5dc;
            font-size: 12px;
            font-weight: 600;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        .summary h2 {
            font-family: "Playfair Display", serif;
            font-size: 35px;
            color: var(--gold-light);
            margin-top: 6px;
        }

        /* MESSAGES */

        .message {
            padding: 14px 17px;
            border-radius: 7px;
            margin-bottom: 20px;
            font-size: 14px;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .success {
            background: #e8f4eb;
            color: #23633b;
            border: 1px solid #c5dfca;
        }

        .error {
            background: #f9eaea;
            color: #963c3c;
            border: 1px solid #e9c6c6;
        }

        /* FILTERS */

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 15px;
        }

        .section-heading h2 {
            font-family: "Playfair Display", serif;
            color: var(--green);
            font-size: 23px;
        }

        .filters {
            display: flex;
            gap: 9px;
            flex-wrap: wrap;
            margin-bottom: 25px;
        }

        .filters a {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 42px;
            padding: 10px 17px;
            background: var(--white);
            color: var(--text);
            border: 1px solid var(--border);
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            transition: 0.2s;
        }

        .filters a:hover {
            border-color: var(--gold);
            color: var(--green);
        }

        .filters a.active {
            background: var(--green);
            border-color: var(--green);
            color: white;
        }

        /* ITEMS GRID */

        .items-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 22px;
        }

        .item-card {
            min-width: 0;
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 10px;
            overflow: hidden;
            transition: transform 0.2s, box-shadow 0.2s;
        }

        .item-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 28px rgba(18, 61, 50, 0.09);
        }

        .item-image {
            width: 100%;
            height: 205px;
            object-fit: cover;
            display: block;
            background: var(--green-light);
        }

        .no-image {
            height: 205px;
            display: flex;
            justify-content: center;
            align-items: center;
            background: var(--green-light);
            color: var(--muted);
            text-align: center;
            padding: 15px;
            font-size: 13px;
        }

        .item-content {
            padding: 20px;
            min-width: 0;
        }

        .item-content h3 {
            font-family: "Playfair Display", serif;
            color: var(--green);
            font-size: 21px;
            line-height: 1.35;
            margin-bottom: 10px;
            overflow-wrap: anywhere;
        }

        .description {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.7;
            margin-bottom: 17px;
            overflow-wrap: anywhere;
        }

        .details {
            border-top: 1px solid var(--border);
            padding-top: 13px;
            font-size: 13px;
            line-height: 2;
            color: var(--text);
            overflow-wrap: anywhere;
        }

        .details p {
            margin-bottom: 2px;
        }

        .details strong {
            color: var(--green);
            font-weight: 700;
        }

        .price {
            color: var(--gold);
            font-weight: 800;
        }

        /* STATUS */

        .status {
            display: inline-flex;
            align-items: center;
            padding: 7px 12px;
            border-radius: 30px;
            font-size: 11px;
            font-weight: 800;
            text-transform: capitalize;
            letter-spacing: 0.4px;
            margin-top: 14px;
        }

        .active-status {
            background: #e5f3e9;
            color: #277044;
        }

        .ended-status {
            background: #e8eef7;
            color: #42648c;
        }

        .cancelled-status {
            background: #f8e9e9;
            color: #a13f3f;
        }

        /* CANCEL BUTTON */

        .cancel-form {
            margin-top: 17px;
            width: 100%;
        }

        .cancel-button {
            width: 100%;
            min-height: 45px;
            padding: 12px;
            background: #fff4f2;
            color: var(--red);
            border: 1px solid #ebd0cc;
            border-radius: 6px;
            font-family: "DM Sans", sans-serif;
            font-size: 13px;
            font-weight: 800;
            cursor: pointer;
            transition: 0.2s;
        }

        .cancel-button:hover {
            background: var(--red);
            border-color: var(--red);
            color: white;
        }

        .not-available {
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
            margin-top: 16px;
        }

        /* EMPTY STATE */

        .empty {
            background: white;
            border: 1px solid var(--border);
            border-radius: 10px;
            text-align: center;
            padding: 55px 20px;
            color: var(--muted);
            line-height: 1.7;
        }

        .empty-icon {
            font-size: 35px;
            margin-bottom: 12px;
        }

        .empty h3 {
            font-family: "Playfair Display", serif;
            color: var(--green);
            font-size: 23px;
            margin-bottom: 8px;
        }

        /* FOOTER */

        .footer {
            text-align: center;
            color: var(--muted);
            font-size: 11px;
            letter-spacing: 1px;
            padding-top: 35px;
            margin-top: 35px;
            border-top: 1px solid var(--border);
        }

        .footer span {
            color: var(--gold);
            font-weight: 800;
        }

        /* CONFIRMATION MODAL */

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
            max-width: 420px;
            padding: 30px;
            background: white;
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
            background: #f8e9e9;
            color: var(--red);
            font-size: 27px;
            font-weight: 800;
        }

        .confirm-modal h2 {
            color: var(--green);
            font-family: "Playfair Display", serif;
            font-size: 24px;
            margin-bottom: 10px;
        }

        .confirm-modal p {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.7;
            margin-bottom: 24px;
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
            font-size: 12px;
            font-weight: 800;
            cursor: pointer;
            transition: 0.2s;
        }

        .cancel-modal-button {
            background: #edf1ed;
            color: var(--green);
        }

        .cancel-modal-button:hover {
            background: #dfe8e0;
        }

        .confirm-cancel-button {
            background: var(--red);
            color: white;
        }

        .confirm-cancel-button:hover {
            background: #853333;
        }

        .confirm-cancel-button:disabled {
            opacity: 0.65;
            cursor: not-allowed;
        }

        /* TABLETS */

        @media (max-width: 1024px) {
            body {
                padding: 25px;
            }

            .items-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 768px) {
            body {
                padding: 20px;
            }

            .header {
                align-items: flex-start;
            }

            .back-button {
                width: 100%;
            }

            .item-image,
            .no-image {
                height: 185px;
            }

            .item-content {
                padding: 17px;
            }
        }

        /* MOBILE */

        @media (max-width: 600px) {
            body {
                padding: 15px;
            }

            .header {
                flex-direction: column;
                align-items: stretch;
            }

            h1 {
                font-size: 29px;
            }

            .summary {
                padding: 20px;
            }

            .summary h2 {
                font-size: 30px;
            }

            .filters {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 8px;
            }

            .filters a {
                padding: 10px 7px;
                font-size: 12px;
            }

            .items-grid {
                grid-template-columns: minmax(0, 1fr);
                gap: 17px;
            }

            .item-image,
            .no-image {
                height: 220px;
            }

            .item-content {
                padding: 18px;
            }

            .item-content h3 {
                font-size: 20px;
            }

            .section-heading h2 {
                font-size: 21px;
            }

            .confirm-modal {
                padding: 25px 20px;
            }

            .modal-actions {
                flex-direction: column-reverse;
            }
        }

        @media (max-width: 380px) {
            body {
                padding: 11px;
            }

            h1 {
                font-size: 25px;
            }

            .filters {
                grid-template-columns: 1fr;
            }

            .item-image,
            .no-image {
                height: 185px;
            }

            .item-content {
                padding: 14px;
            }
        }

    </style>

</head>

<body>

<div class="container">

    <header class="header">

        <div>
            <p class="eyebrow">BIDORA / ADMINISTRATION</p>

            <h1>Manage Items</h1>

            <p class="subtitle">
                Review, monitor, and manage all auction listings.
            </p>
        </div>

        <a href="dashboard.php" class="back-button">
            ← Back to Dashboard
        </a>

    </header>


    <!-- SUMMARY -->

    <section class="summary">

        <p class="summary-label">
            Total Listings Displayed
        </p>

        <h2><?php echo $totalDisplayed; ?></h2>

    </section>


    <!-- FEEDBACK MESSAGE -->

    <?php if ($message !== ""): ?>

        <div class="message <?php echo $messageType === "success" ? "success" : "error"; ?>">
            <?php echo escape($message); ?>
        </div>

    <?php endif; ?>


    <!-- FILTERS -->

    <div class="section-heading">
        <h2>Auction Listings</h2>
    </div>

    <nav class="filters">

        <a href="manage_items.php"
           class="<?php echo $filter === "all" ? "active" : ""; ?>">
            All Listings
        </a>

        <a href="manage_items.php?status=active"
           class="<?php echo $filter === "active" ? "active" : ""; ?>">
            Active
        </a>

        <a href="manage_items.php?status=ended"
           class="<?php echo $filter === "ended" ? "active" : ""; ?>">
            Ended
        </a>

        <a href="manage_items.php?status=cancelled"
           class="<?php echo $filter === "cancelled" ? "active" : ""; ?>">
            Cancelled
        </a>

    </nav>


    <!-- AUCTION ITEMS -->

    <?php if (count($items) > 0): ?>

        <div class="items-grid">

            <?php foreach ($items as $item): ?>

                <article class="item-card">

                    <?php
                    $imageFile = "";

                    if (!empty($item["image"])) {
                        $imageFile = basename($item["image"]);
                    }

                    $imagePath = __DIR__ . "/../uploads/" . $imageFile;
                    ?>

                    <?php if ($imageFile !== "" && is_file($imagePath)): ?>

                        <img
                            src="../uploads/<?php echo rawurlencode($imageFile); ?>"
                            alt="<?php echo escape($item["item_name"]); ?>"
                            class="item-image"
                        >

                    <?php else: ?>

                        <div class="no-image">
                            No Image Available
                        </div>

                    <?php endif; ?>


                    <div class="item-content">

                        <h3>
                            <?php echo escape($item["item_name"]); ?>
                        </h3>

                        <p class="description">
                            <?php echo escape($item["description"]); ?>
                        </p>


                        <!-- ITEM DETAILS -->

                        <div class="details">

                            <p>
                                <strong>Item ID:</strong>
                                <?php echo (int)$item["item_id"]; ?>
                            </p>

                            <p>
                                <strong>Seller:</strong>
                                <?php echo escape($item["seller_name"]); ?>
                            </p>

                            <p>
                                <strong>Username:</strong>
                                @<?php echo escape($item["seller_username"]); ?>
                            </p>

                            <p>
                                <strong>Starting Price:</strong>

                                <span class="price">
                                    ₱<?php echo number_format((float)$item["starting_price"], 2); ?>
                                </span>
                            </p>

                            <p>
                                <strong>Current Price:</strong>

                                <span class="price">
                                    ₱<?php echo number_format((float)$item["current_price"], 2); ?>
                                </span>
                            </p>

                            <p>
                                <strong>Total Bids:</strong>
                                <?php echo (int)$item["total_bids"]; ?>
                            </p>

                            <p>
                                <strong>End Date:</strong>
                                <?php echo escape($item["end_date"]); ?>
                            </p>

                            <p>
                                <strong>Posted:</strong>
                                <?php echo escape($item["created_at"]); ?>
                            </p>

                        </div>


                        <!-- LISTING STATUS -->

                        <?php
                        $statusClass = "active-status";

                        if ($item["status"] === "ended") {
                            $statusClass = "ended-status";
                        } elseif ($item["status"] === "cancelled") {
                            $statusClass = "cancelled-status";
                        }
                        ?>

                        <span class="status <?php echo $statusClass; ?>">
                            <?php echo escape($item["status"]); ?>
                        </span>


                        <!-- CANCEL AUCTION -->

                        <?php if ($item["status"] === "active"): ?>

                            <form
                                method="POST"
                                class="cancel-form auction-cancel-form"
                            >

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?php echo escape($_SESSION["csrf_token"]); ?>"
                                >

                                <input
                                    type="hidden"
                                    name="item_id"
                                    value="<?php echo (int)$item["item_id"]; ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="cancel"
                                >

                                <button
                                    type="button"
                                    class="cancel-button open-cancel-modal"
                                >
                                    Cancel Auction
                                </button>

                            </form>

                        <?php else: ?>

                            <p class="not-available">
                                This listing can no longer be cancelled.
                            </p>

                        <?php endif; ?>

                    </div>

                </article>

            <?php endforeach; ?>

        </div>

    <?php else: ?>

        <div class="empty">

            <div class="empty-icon">◇</div>

            <h3>No Listings Found</h3>

            <p>
                There are no auction listings available under this filter.
            </p>

        </div>

    <?php endif; ?>


    <!-- FOOTER -->

    <footer class="footer">
        © <?php echo date("Y"); ?>
        <span>BIDORA</span>
        · ADMINISTRATION PANEL
    </footer>

</div>


<!-- CANCEL AUCTION CONFIRMATION MODAL -->

<div
    class="modal-overlay"
    id="cancelModal"
    aria-hidden="true"
>

    <div
        class="confirm-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="cancelModalTitle"
    >

        <div class="modal-icon">
            !
        </div>

        <h2 id="cancelModalTitle">
            Cancel Auction?
        </h2>

        <p>
            Are you sure you want to cancel this auction listing?
            This action will change the listing status to Cancelled.
        </p>

        <div class="modal-actions">

            <button
                type="button"
                class="cancel-modal-button"
                id="goBackButton"
            >
                Go Back
            </button>

            <button
                type="button"
                class="confirm-cancel-button"
                id="confirmCancelButton"
            >
                Yes, Cancel Auction
            </button>

        </div>

    </div>

</div>


<script>

    const cancelModal = document.getElementById("cancelModal");

    const goBackButton = document.getElementById("goBackButton");

    const confirmCancelButton =
        document.getElementById("confirmCancelButton");

    let selectedCancelForm = null;


    // Open the modal when an administrator clicks Cancel Auction.
    document.querySelectorAll(".open-cancel-modal").forEach(function(button) {

        button.addEventListener("click", function() {

            selectedCancelForm = button.closest("form");

            if (!selectedCancelForm) {
                return;
            }

            cancelModal.classList.add("show");

            cancelModal.setAttribute("aria-hidden", "false");

            goBackButton.focus();

        });

    });


    // Close the modal without cancelling the listing.
    function closeCancelModal() {

        cancelModal.classList.remove("show");

        cancelModal.setAttribute("aria-hidden", "true");

        selectedCancelForm = null;

        confirmCancelButton.disabled = false;

        confirmCancelButton.textContent = "Yes, Cancel Auction";

    }


    // Go Back button.
    goBackButton.addEventListener("click", function() {

        closeCancelModal();

    });


    // Confirm cancellation.
    confirmCancelButton.addEventListener("click", function() {

        if (!selectedCancelForm) {
            return;
        }

        confirmCancelButton.disabled = true;

        confirmCancelButton.textContent = "Cancelling...";

        selectedCancelForm.submit();

    });


    // Clicking outside the modal closes it.
    cancelModal.addEventListener("click", function(event) {

        if (event.target === cancelModal) {

            closeCancelModal();

        }

    });


    // Escape key closes the modal.
    document.addEventListener("keydown", function(event) {

        if (
            event.key === "Escape" &&
            cancelModal.classList.contains("show")
        ) {

            closeCancelModal();

        }

    });

</script>

</body>
</html>