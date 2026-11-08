
<?php
session_start();

require_once "../config/db.php";

// Admin-only access
if (!isset($_SESSION["user_id"]) || ($_SESSION["role"] ?? "") !== "admin") {
    header("Location: ../auth/login.php");
    exit;
}

// Generate a valid CSRF token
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

// Handle role updates
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? null;

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["csrf_token"], $token)
    ) {
        $_SESSION["manage_message"] = "Invalid request. Please try again.";
        $_SESSION["manage_message_type"] = "error";
        header("Location: manage_users.php");
        exit;
    }

    $targetId = filter_input(INPUT_POST, "user_id", FILTER_VALIDATE_INT);
    $newRole = $_POST["new_role"] ?? "";

    if (!$targetId || !in_array($newRole, ["seller", "bidder"], true)) {
        $_SESSION["manage_message"] = "Invalid user or role selected.";
        $_SESSION["manage_message_type"] = "error";
        header("Location: manage_users.php");
        exit;
    }

    // Prevent changing the current admin account
    if ((int)$targetId === (int)$_SESSION["user_id"]) {
        $_SESSION["manage_message"] = "You cannot change your own admin account.";
        $_SESSION["manage_message_type"] = "error";
        header("Location: manage_users.php");
        exit;
    }

    $checkStmt = $pdo->prepare(
        "SELECT user_id, role FROM users WHERE user_id = :user_id"
    );

    $checkStmt->execute([
        ":user_id" => $targetId
    ]);

    $targetUser = $checkStmt->fetch();

    if (!$targetUser) {
        $_SESSION["manage_message"] = "User not found.";
        $_SESSION["manage_message_type"] = "error";

    } elseif ($targetUser["role"] === "admin") {
        $_SESSION["manage_message"] = "Admin accounts cannot be changed here.";
        $_SESSION["manage_message_type"] = "error";

    } else {
        $updateStmt = $pdo->prepare(
            "UPDATE users
             SET role = :role
             WHERE user_id = :user_id"
        );

        $updateStmt->execute([
            ":role" => $newRole,
            ":user_id" => $targetId
        ]);

        $_SESSION["manage_message"] = "User role successfully updated.";
        $_SESSION["manage_message_type"] = "success";
    }

    header("Location: manage_users.php");
    exit;
}

// Retrieve messages
$message = $_SESSION["manage_message"] ?? "";
$messageType = $_SESSION["manage_message_type"] ?? "";

unset($_SESSION["manage_message"]);
unset($_SESSION["manage_message_type"]);

// Safely process search input
$searchInput = $_GET["search"] ?? "";
$search = is_string($searchInput) ? trim($searchInput) : "";

// Retrieve users
if ($search !== "") {

    $usersStmt = $pdo->prepare(
        "SELECT user_id, full_name, username, email, role, created_at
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
        "SELECT user_id, full_name, username, email, role, created_at
         FROM users
         ORDER BY user_id DESC"
    );
}

$users = $usersStmt->fetchAll();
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

        input, button, select {
            font: inherit;
        }

        .container {
            width: 100%;
            max-width: 1250px;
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

        .summary {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            background: linear-gradient(120deg, #123c2e, #205b43);
            color: white;
            padding: 25px 28px;
            border-radius: 12px;
            margin-bottom: 25px;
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
            font-size: 38px;
            color: var(--gold-light);
            opacity: 0.85;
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

        .search-box input:focus,
        .role-form select:focus {
            outline: 2px solid var(--gold);
            outline-offset: 2px;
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

        /* TABLE HEADER */

        .table-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin: 28px 0 15px;
        }

        .table-heading h2 {
            color: var(--green);
            font-family: 'Playfair Display', serif;
            font-size: 21px;
        }

        .table-heading span {
            color: var(--muted);
            font-size: 11px;
        }

        /* TABLE */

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
            min-width: 1000px;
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

        /* ROLE LABELS */

        .role {
            display: inline-block;
            padding: 7px 12px;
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

        /* ROLE FORM */

        .role-form {
            display: flex;
            gap: 7px;
            align-items: center;
            min-width: 190px;
        }

        .role-form select {
            min-height: 39px;
            padding: 8px;
            flex: 1;
            min-width: 85px;
            background: #fafbf8;
            color: var(--text);
            border: 1px solid var(--border);
            border-radius: 6px;
            font-size: 12px;
        }

        .role-form button {
            min-height: 39px;
            padding: 9px 13px;
            background: var(--green);
            color: white;
            border: none;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            transition: 0.25s;
            white-space: nowrap;
        }

        .role-form button:hover {
            background: var(--emerald);
        }

        .protected {
            display: inline-block;
            color: #8b8170;
            background: #f4f1e9;
            padding: 8px 10px;
            border-radius: 6px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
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

        /* TABLET */

        @media (max-width: 900px) {
            body {
                padding: 28px 20px;
            }

            .summary {
                padding: 23px;
            }
        }

        /* MOBILE */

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

            .summary-icon {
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

            .table-heading {
                align-items: flex-start;
                flex-direction: column;
            }

            .table-heading h2 {
                font-size: 19px;
            }

            th, td {
                padding: 13px;
                font-size: 11px;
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

            .summary h2 {
                font-size: 27px;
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
                View registered accounts and manage their platform roles.
            </p>
        </div>

        <a href="dashboard.php" class="back-button">
            ← Back to Dashboard
        </a>
    </header>

    <section class="summary">
        <div>
            <p class="summary-label">Total Users Displayed</p>
            <h2><?php echo $totalUsers; ?></h2>
        </div>

        <div class="summary-icon">♙</div>
    </section>

    <?php if ($message !== ""): ?>
        <div class="message <?php echo escape($messageType); ?>">
            <?php echo escape($message); ?>
        </div>
    <?php endif; ?>

    <section class="search-section">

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

    </section>

    <div class="table-heading">
        <h2>Registered Accounts</h2>
        <span><?php echo $totalUsers; ?> account(s) found</span>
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
                    <th>Date Registered</th>
                    <th>Manage Role</th>
                </tr>
            </thead>

            <tbody>

                <?php if (count($users) > 0): ?>

                    <?php foreach ($users as $user): ?>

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

                            <td><?php echo escape($user["created_at"]); ?></td>

                            <td>

                                <?php if ($user["role"] === "admin" || (int)$user["user_id"] === (int)$_SESSION["user_id"]): ?>

                                    <span class="protected">
                                        Protected Account
                                    </span>

                                <?php else: ?>

                                    <form method="POST" class="role-form">

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?php echo escape($_SESSION["csrf_token"]); ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="user_id"
                                            value="<?php echo (int)$user["user_id"]; ?>"
                                        >

                                        <select name="new_role" required>

                                            <option value="seller" <?php echo $user["role"] === "seller" ? "selected" : ""; ?>>
                                                Seller
                                            </option>

                                            <option value="bidder" <?php echo $user["role"] === "bidder" ? "selected" : ""; ?>>
                                                Bidder
                                            </option>

                                        </select>

                                        <button type="submit">Update</button>

                                    </form>

                                <?php endif; ?>

                            </td>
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

    <footer class="footer">
        © <?php echo date("Y"); ?> <strong>BIDORA.</strong> Premium Online Auction Platform.
    </footer>

</div>

</body>
</html>
