<?php
session_start();

require_once "../config/db.php";

// Admin-only access
if (!isset($_SESSION["user_id"]) || ($_SESSION["role"] ?? "") !== "admin") {
    header("Location: ../auth/login.php");
    exit;
}

// CSRF token
if (
    !isset($_SESSION["csrf_token"]) ||
    !is_string($_SESSION["csrf_token"]) ||
    $_SESSION["csrf_token"] === ""
) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

function escape($value) {
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

// Handle seller application decisions
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["csrf_token"], $token)
    ) {
        $_SESSION["manage_message"] = "Invalid request. Please try again.";
        $_SESSION["manage_message_type"] = "error";
        header("Location: manage_users.php");
        exit;
    }

    $action = $_POST["action"] ?? "";
    $applicationId = filter_input(INPUT_POST, "application_id", FILTER_VALIDATE_INT);
    $adminNote = $_POST["admin_note"] ?? "";

    if (!is_string($adminNote)) {
        $adminNote = "";
    }

    $adminNote = trim($adminNote);

    if (strlen($adminNote) > 5000) {
        $_SESSION["manage_message"] = "The admin note is too long.";
        $_SESSION["manage_message_type"] = "error";
        header("Location: manage_users.php");
        exit;
    }

    if (!$applicationId || !in_array($action, ["approve", "reject"], true)) {
        $_SESSION["manage_message"] = "Invalid application request.";
        $_SESSION["manage_message_type"] = "error";
        header("Location: manage_users.php");
        exit;
    }

    try {
        $pdo->beginTransaction();

        // Lock the application while it is being reviewed
        $applicationStmt = $pdo->prepare(
            "SELECT
                sa.application_id,
                sa.user_id,
                sa.status,
                u.role
             FROM seller_applications sa
             INNER JOIN users u ON sa.user_id = u.user_id
             WHERE sa.application_id = :application_id
             FOR UPDATE"
        );

        $applicationStmt->execute([
            ":application_id" => $applicationId
        ]);

        $application = $applicationStmt->fetch(PDO::FETCH_ASSOC);

        if (!$application) {
            throw new Exception("Seller application not found.");
        }

        if ($application["status"] !== "pending") {
            throw new Exception("This application has already been reviewed.");
        }

        if ($application["role"] === "admin") {
            throw new Exception("Admin accounts cannot apply for Seller access.");
        }

        $newStatus = ($action === "approve") ? "approved" : "rejected";

        // Update the application record
        $reviewStmt = $pdo->prepare(
            "UPDATE seller_applications
             SET status = :status,
                 admin_note = :admin_note,
                 reviewed_at = NOW(),
                 reviewed_by = :reviewed_by
             WHERE application_id = :application_id
             AND status = 'pending'"
        );

        $reviewStmt->execute([
            ":status" => $newStatus,
            ":admin_note" => ($adminNote !== "") ? $adminNote : null,
            ":reviewed_by" => (int)$_SESSION["user_id"],
            ":application_id" => $applicationId
        ]);

        if ($reviewStmt->rowCount() !== 1) {
            throw new Exception("The application could not be updated. Please refresh the page.");
        }

        // Do not change the user's current role.
        // The user remains in Buyer Mode until they switch to Seller Mode.
        if ($action === "approve") {

            $userStmt = $pdo->prepare(
                "UPDATE users
                 SET seller_status = 'approved'
                 WHERE user_id = :user_id
                 AND role <> 'admin'"
            );

            $userStmt->execute([
                ":user_id" => (int)$application["user_id"]
            ]);

            if ($userStmt->rowCount() !== 1) {
                throw new Exception("The applicant's account could not be updated.");
            }

        } else {

            $userStmt = $pdo->prepare(
                "UPDATE users
                 SET seller_status = 'rejected'
                 WHERE user_id = :user_id
                 AND role <> 'admin'"
            );

            $userStmt->execute([
                ":user_id" => (int)$application["user_id"]
            ]);

            if ($userStmt->rowCount() !== 1) {
                throw new Exception("The applicant's account could not be updated.");
            }
        }

        $pdo->commit();

        if ($action === "approve") {
            $_SESSION["manage_message"] =
                "Seller application approved. The user can now switch to Seller Mode from the Buyer Dashboard.";
        } else {
            $_SESSION["manage_message"] = "Seller application rejected.";
        }

        $_SESSION["manage_message_type"] = "success";

    } catch (PDOException $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log("Seller application database error: " . $e->getMessage());

        $_SESSION["manage_message"] = "A database error occurred. Please try again.";
        $_SESSION["manage_message_type"] = "error";

    } catch (Exception $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log("Seller application review error: " . $e->getMessage());

        $_SESSION["manage_message"] = $e->getMessage();
        $_SESSION["manage_message_type"] = "error";
    }

    header("Location: manage_users.php");
    exit;
}

// Retrieve messages
$message = $_SESSION["manage_message"] ?? "";
$messageType = $_SESSION["manage_message_type"] ?? "";

unset($_SESSION["manage_message"]);
unset($_SESSION["manage_message_type"]);

// Search input
$searchInput = $_GET["search"] ?? "";
$search = is_string($searchInput) ? trim($searchInput) : "";

// Retrieve all pending seller applications
$applicationsStmt = $pdo->query(
    "SELECT
        sa.application_id,
        sa.user_id,
        sa.submitted_at,
        u.full_name,
        u.username,
        u.email
     FROM seller_applications sa
     INNER JOIN users u ON sa.user_id = u.user_id
     WHERE sa.status = 'pending'
     ORDER BY sa.submitted_at ASC"
);

$applications = $applicationsStmt->fetchAll(PDO::FETCH_ASSOC);
$totalPending = count($applications);

// Retrieve registered users
if ($search !== "") {

    $usersStmt = $pdo->prepare(
        "SELECT
            user_id,
            full_name,
            username,
            email,
            role,
            seller_status,
            created_at
         FROM users
         WHERE full_name LIKE :search1
            OR username LIKE :search2
            OR email LIKE :search3
         ORDER BY user_id DESC"
    );

    $searchValue = "%" . $search . "%";

    $usersStmt->execute([
        ":search1" => $searchValue,
        ":search2" => $searchValue,
        ":search3" => $searchValue
    ]);

} else {

    $usersStmt = $pdo->query(
        "SELECT
            user_id,
            full_name,
            username,
            email,
            role,
            seller_status,
            created_at
         FROM users
         ORDER BY user_id DESC"
    );
}

$users = $usersStmt->fetchAll(PDO::FETCH_ASSOC);
$totalUsers = count($users);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Manage Users | BIDORA</title>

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
            padding: 38px 25px;
        }

        input, button, textarea {
            font: inherit;
        }

        .container {
            width: 100%;
            max-width: 1350px;
            margin: auto;
        }

        /* HEADER */

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
            margin-bottom: 30px;
        }

        .eyebrow {
            color: var(--emerald);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 2px;
            text-transform: uppercase;
            margin-bottom: 8px;
        }

        h1 {
            color: var(--green);
            font-family: 'Playfair Display', serif;
            font-size: clamp(27px, 3vw, 36px);
            margin-bottom: 8px;
        }

        .subtitle {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.6;
        }

        .back-button {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            min-height: 44px;
            background: var(--green);
            color: white;
            padding: 12px 20px;
            border-radius: 7px;
            text-decoration: none;
            font-size: 12px;
            font-weight: 700;
            transition: 0.25s;
        }

        .back-button:hover {
            background: var(--emerald);
            transform: translateY(-2px);
        }

        /* SUMMARY */

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 25px;
        }

        .summary {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            background: linear-gradient(120deg, #123c2e, #205b43);
            color: white;
            padding: 25px 28px;
            border-radius: 12px;
            box-shadow: 0 8px 20px rgba(18, 60, 46, 0.1);
        }

        .summary-label {
            color: #d5e3da;
            font-size: 12px;
            font-weight: 600;
            margin-bottom: 8px;
        }

        .summary h2 {
            color: var(--gold-light);
            font-family: 'Playfair Display', serif;
            font-size: 34px;
        }

        .summary-icon {
            font-size: 34px;
            color: var(--gold-light);
            opacity: 0.85;
        }

        /* MESSAGES */

        .message {
            padding: 14px 17px;
            border-radius: 8px;
            margin-bottom: 18px;
            font-size: 13px;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .success {
            background: #e5f3e9;
            color: #22633e;
            border: 1px solid #b8d9c2;
        }

        .error {
            background: #fbeaea;
            color: #a43f3f;
            border: 1px solid #edc5c5;
        }

        /* SECTIONS */

        .section {
            margin-bottom: 30px;
        }

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin: 28px 0 15px;
        }

        .section-heading h2 {
            color: var(--green);
            font-family: 'Playfair Display', serif;
            font-size: 21px;
        }

        .section-heading span {
            color: var(--muted);
            font-size: 11px;
        }

        /* SELLER APPLICATIONS */

        .application-list {
            display: grid;
            gap: 15px;
        }

        .application-card {
            background: white;
            border: 1px solid var(--border);
            border-left: 4px solid var(--gold);
            border-radius: 10px;
            padding: 22px;
            box-shadow: 0 4px 14px rgba(24, 51, 37, 0.035);
        }

        .application-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 17px;
        }

        .applicant-name {
            color: var(--green);
            font-size: 16px;
            font-weight: 800;
            margin-bottom: 7px;
        }

        .applicant-details {
            color: var(--muted);
            font-size: 12px;
            line-height: 1.8;
            overflow-wrap: anywhere;
        }

        .pending-label {
            display: inline-block;
            background: #fff3d9;
            color: #916b22;
            padding: 7px 12px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
        }

        .application-date {
            color: var(--muted);
            font-size: 11px;
            margin-top: 8px;
        }

        .note-label {
            display: block;
            color: var(--green);
            font-size: 11px;
            font-weight: 800;
            margin-bottom: 7px;
        }

        .admin-note {
            width: 100%;
            min-height: 65px;
            padding: 11px 13px;
            border: 1px solid var(--border);
            border-radius: 7px;
            background: #fafbf8;
            color: var(--text);
            font-size: 12px;
            resize: vertical;
            margin-bottom: 13px;
        }

        .admin-note:focus,
        .search-box input:focus {
            outline: 2px solid var(--gold);
            outline-offset: 2px;
        }

        .application-actions {
            display: flex;
            gap: 9px;
            flex-wrap: wrap;
        }

        .action-button {
            min-height: 40px;
            padding: 10px 18px;
            border: none;
            border-radius: 6px;
            color: white;
            font-size: 11px;
            font-weight: 800;
            cursor: pointer;
            transition: 0.2s;
        }

        .approve-button {
            background: var(--green);
        }

        .approve-button:hover {
            background: var(--emerald);
        }

        .reject-button {
            background: #a74646;
        }

        .reject-button:hover {
            background: #853434;
        }

        .empty-applications {
            background: white;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 30px 20px;
            text-align: center;
            color: var(--muted);
            font-size: 13px;
        }

        /* SEARCH */

        .search-section {
            background: white;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 22px;
            margin-bottom: 20px;
        }

        .search-heading {
            color: var(--green);
            font-family: 'Playfair Display', serif;
            font-size: 18px;
            margin-bottom: 14px;
        }

        .search-box {
            display: flex;
            gap: 10px;
            width: 100%;
        }

        .search-box input {
            flex: 1;
            min-width: 0;
            min-height: 45px;
            padding: 12px 14px;
            border: 1px solid var(--border);
            border-radius: 7px;
            background: #fafbf8;
            color: var(--text);
            font-size: 14px;
        }

        .search-box button {
            min-height: 45px;
            padding: 12px 23px;
            background: var(--green);
            color: white;
            border: none;
            border-radius: 7px;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            transition: 0.25s;
        }

        .search-box button:hover {
            background: var(--emerald);
        }

        .clear-search {
            display: inline-block;
            margin-top: 12px;
            color: var(--emerald);
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
        }

        .clear-search:hover {
            text-decoration: underline;
        }

        /* USER TABLE */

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
            min-width: 1050px;
            border-collapse: collapse;
        }

        th, td {
            padding: 16px 15px;
            text-align: left;
            border-bottom: 1px solid #edf0eb;
        }

        th {
            background: #edf3ed;
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 0.7px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        td {
            color: #526158;
            font-size: 12px;
            vertical-align: middle;
        }

        tbody tr:hover {
            background: #fafbf8;
        }

        tr:last-child td {
            border-bottom: none;
        }

        .role,
        .status {
            display: inline-block;
            padding: 7px 11px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            text-transform: capitalize;
            white-space: nowrap;
        }

        .admin {
            background: #eee8f7;
            color: #674a91;
        }

        .seller {
            background: #e2f1e7;
            color: #27704a;
        }

        .bidder {
            background: #e4edf8;
            color: #3d6492;
        }

        .approved {
            background: #e2f1e7;
            color: #27704a;
        }

        .pending {
            background: #fff3d9;
            color: #916b22;
        }

        .rejected {
            background: #fbeaea;
            color: #a43f3f;
        }

        .not-applied,
        .not-applicable {
            background: #f0f1ed;
            color: #737c75;
        }

        .empty {
            text-align: center;
            padding: 35px;
            color: var(--muted);
            font-size: 13px;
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
            background: var(--light-green);
            color: var(--green);
            font-size: 25px;
        }

        .modal-icon.reject-icon {
            background: #fbeaea;
            color: #a43f3f;
        }

        .confirm-modal h2 {
            color: var(--green);
            font-family: 'Playfair Display', serif;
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

        .cancel-button {
            background: #edf1ed;
            color: var(--green);
        }

        .cancel-button:hover {
            background: #dfe8e0;
        }

        .confirm-approve-button {
            background: var(--green);
            color: white;
        }

        .confirm-approve-button:hover {
            background: var(--emerald);
        }

        .confirm-reject-button {
            background: #a74646;
            color: white;
        }

        .confirm-reject-button:hover {
            background: #853434;
        }

        @media (max-width: 800px) {
            body {
                padding: 28px 20px;
            }

            .summary-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 600px) {
            body {
                padding: 20px 14px;
            }

            .header {
                flex-direction: column;
                align-items: stretch;
                gap: 15px;
            }

            .back-button {
                width: 100%;
            }

            .summary {
                padding: 21px;
            }

            .summary h2 {
                font-size: 30px;
            }

            .search-section {
                padding: 17px;
            }

            .search-box {
                flex-direction: column;
            }

            .search-box button {
                width: 100%;
            }

            .application-card {
                padding: 17px;
            }

            .application-actions {
                flex-direction: column;
            }

            .action-button {
                width: 100%;
            }

            .section-heading {
                align-items: flex-start;
                flex-direction: column;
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
                padding: 17px 11px;
            }

            h1 {
                font-size: 25px;
            }

            .summary {
                padding: 18px;
            }

            .search-section {
                padding: 14px;
            }
        }
    </style>
</head>

<body>

<div class="container">

    <header class="header">
        <div>
            <div class="eyebrow">BIDORA Administration</div>
            <h1>Manage Users</h1>
            <p class="subtitle">
                Review seller applications and manage registered accounts.
            </p>
        </div>

        <a href="dashboard.php" class="back-button">
            ← Back to Dashboard
        </a>
    </header>

    <section class="summary-grid">

        <div class="summary">
            <div>
                <p class="summary-label">Registered Users Displayed</p>
                <h2><?php echo $totalUsers; ?></h2>
            </div>
            <div class="summary-icon">♙</div>
        </div>

        <div class="summary">
            <div>
                <p class="summary-label">Pending Seller Applications</p>
                <h2><?php echo $totalPending; ?></h2>
            </div>
            <div class="summary-icon">◇</div>
        </div>

    </section>

    <?php if ($message !== ""): ?>
        <div class="message <?php echo $messageType === "success" ? "success" : "error"; ?>">
            <?php echo escape($message); ?>
        </div>
    <?php endif; ?>


    <!-- SELLER APPLICATIONS -->

    <section class="section">

        <div class="section-heading">
            <h2>Seller Applications</h2>
            <span><?php echo $totalPending; ?> pending application(s)</span>
        </div>

        <?php if ($totalPending > 0): ?>

            <div class="application-list">

                <?php foreach ($applications as $application): ?>

                    <article class="application-card">

                        <div class="application-top">

                            <div>
                                <div class="applicant-name">
                                    <?php echo escape($application["full_name"]); ?>
                                </div>

                                <div class="applicant-details">
                                    Username: @<?php echo escape($application["username"]); ?><br>
                                    Email: <?php echo escape($application["email"]); ?><br>
                                    User ID: #<?php echo (int)$application["user_id"]; ?>
                                </div>

                                <div class="application-date">
                                    Submitted:
                                    <?php echo escape($application["submitted_at"]); ?>
                                </div>
                            </div>

                            <span class="pending-label">Pending Review</span>

                        </div>

                        <form method="POST" class="review-form">

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?php echo escape($_SESSION["csrf_token"]); ?>"
                            >

                            <input
                                type="hidden"
                                name="application_id"
                                value="<?php echo (int)$application["application_id"]; ?>"
                            >

                            <input
                                type="hidden"
                                name="action"
                                value=""
                                class="review-action"
                            >

                            <label class="note-label">
                                Admin Note (Optional)
                            </label>

                            <textarea
                                name="admin_note"
                                class="admin-note"
                                maxlength="5000"
                                placeholder="Write a note for this application..."
                            ></textarea>

                            <div class="application-actions">

                                <button
                                    type="button"
                                    class="action-button approve-button review-trigger"
                                    data-action="approve"
                                >
                                    Approve Application
                                </button>

                                <button
                                    type="button"
                                    class="action-button reject-button review-trigger"
                                    data-action="reject"
                                >
                                    Reject Application
                                </button>

                            </div>

                        </form>

                    </article>

                <?php endforeach; ?>

            </div>

        <?php else: ?>

            <div class="empty-applications">
                There are currently no pending seller applications.
            </div>

        <?php endif; ?>

    </section>


    <!-- REGISTERED USERS -->

    <section class="section">

        <div class="section-heading">
            <h2>Registered Accounts</h2>
            <span><?php echo $totalUsers; ?> account(s) found</span>
        </div>

        <div class="search-section">

            <h2 class="search-heading">Find a User</h2>

            <form method="GET" class="search-box">

                <input
                    type="text"
                    name="search"
                    placeholder="Search by name, username, or email..."
                    value="<?php echo escape($search); ?>"
                >

                <button type="submit">Search Users</button>

            </form>

            <?php if ($search !== ""): ?>
                <a href="manage_users.php" class="clear-search">
                    Clear Search ×
                </a>
            <?php endif; ?>

        </div>

        <div class="table-container">

            <table>

                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Full Name</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Current Role</th>
                        <th>Seller Status</th>
                        <th>Date Registered</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if ($totalUsers > 0): ?>

                        <?php foreach ($users as $user): ?>

                            <?php
                                $sellerStatus = str_replace(
                                    "_",
                                    "-",
                                    $user["seller_status"]
                                );
                            ?>

                            <tr>

                                <td><?php echo (int)$user["user_id"]; ?></td>

                                <td><?php echo escape($user["full_name"]); ?></td>

                                <td><?php echo escape($user["username"]); ?></td>

                                <td><?php echo escape($user["email"]); ?></td>

                                <td>
                                    <span class="role <?php echo escape($user["role"]); ?>">
                                        <?php echo escape($user["role"]); ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="status <?php echo escape($sellerStatus); ?>">
                                        <?php echo escape(str_replace("_", " ", $user["seller_status"])); ?>
                                    </span>
                                </td>

                                <td><?php echo escape($user["created_at"]); ?></td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="7" class="empty">
                                No users found. Try another search.
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

    <footer class="footer">
        © <?php echo date("Y"); ?>
        <strong>BIDORA.</strong>
        Premium Online Auction Platform.
    </footer>

</div>


<!-- SELLER APPLICATION CONFIRMATION MODAL -->

<div class="modal-overlay" id="reviewModal" aria-hidden="true">

    <div class="confirm-modal"
         role="dialog"
         aria-modal="true"
         aria-labelledby="reviewModalTitle">

        <div class="modal-icon" id="reviewModalIcon">?</div>

        <h2 id="reviewModalTitle">Confirm Action</h2>

        <p id="reviewModalMessage">
            Are you sure you want to continue?
        </p>

        <div class="modal-actions">

            <button
                type="button"
                class="cancel-button"
                id="cancelReview"
            >
                Go Back
            </button>

            <button
                type="button"
                class="confirm-approve-button"
                id="confirmReview"
            >
                Confirm
            </button>

        </div>

    </div>

</div>


<script>
    const reviewModal = document.getElementById("reviewModal");
    const reviewModalTitle = document.getElementById("reviewModalTitle");
    const reviewModalMessage = document.getElementById("reviewModalMessage");
    const reviewModalIcon = document.getElementById("reviewModalIcon");
    const confirmReviewButton = document.getElementById("confirmReview");
    const cancelReviewButton = document.getElementById("cancelReview");

    let selectedReviewForm = null;
    let selectedReviewAction = "";

    // Open the confirmation modal when Approve or Reject is clicked.
    document.querySelectorAll(".review-trigger").forEach(function(button) {

        button.addEventListener("click", function() {

            selectedReviewForm = button.closest("form");
            selectedReviewAction = button.dataset.action;

            if (selectedReviewAction === "approve") {

                reviewModalTitle.textContent = "Approve Application?";
                reviewModalMessage.textContent =
                    "Are you sure you want to approve this seller application? The applicant will be allowed to switch to Seller Mode.";

                reviewModalIcon.textContent = "✓";
                reviewModalIcon.classList.remove("reject-icon");

                confirmReviewButton.textContent = "Yes, Approve";
                confirmReviewButton.className =
                    "confirm-approve-button";

            } else {

                reviewModalTitle.textContent = "Reject Application?";
                reviewModalMessage.textContent =
                    "Are you sure you want to reject this seller application? This decision will update the applicant's seller status.";

                reviewModalIcon.textContent = "!";
                reviewModalIcon.classList.add("reject-icon");

                confirmReviewButton.textContent = "Yes, Reject";
                confirmReviewButton.className =
                    "confirm-reject-button";
            }

            reviewModal.classList.add("show");
            reviewModal.setAttribute("aria-hidden", "false");

            cancelReviewButton.focus();
        });

    });

    // Close the modal without submitting the application.
    function closeReviewModal() {

        reviewModal.classList.remove("show");
        reviewModal.setAttribute("aria-hidden", "true");

        selectedReviewForm = null;
        selectedReviewAction = "";
    }

    cancelReviewButton.addEventListener("click", function() {
        closeReviewModal();
    });

    // Submit only after the administrator confirms.
    confirmReviewButton.addEventListener("click", function() {

        if (!selectedReviewForm || !selectedReviewAction) {
            return;
        }

        const actionInput =
            selectedReviewForm.querySelector(".review-action");

        actionInput.value = selectedReviewAction;

        confirmReviewButton.disabled = true;
        confirmReviewButton.textContent = "Processing...";

        selectedReviewForm.submit();
    });

    // Clicking outside the modal closes it.
    reviewModal.addEventListener("click", function(event) {

        if (event.target === reviewModal) {
            closeReviewModal();
        }

    });

    // Escape key closes the modal.
    document.addEventListener("keydown", function(event) {

        if (
            event.key === "Escape" &&
            reviewModal.classList.contains("show")
        ) {
            closeReviewModal();
        }

    });
</script>

</body>
</html>