
<?php
session_start();

require_once "../config/db.php";
require_once "../config/auction.php";

if (!isset($_SESSION["user_id"]) || $_SESSION["role"] !== "admin") {
    header("Location: ../auth/login.php");
    exit;
}

finalizeExpiredAuctions($pdo);

function escape($value) {
    return htmlspecialchars($value ?? "", ENT_QUOTES, "UTF-8");
}

$resultsStmt = $pdo->query(
    "SELECT
        auction_results.result_id,
        auction_results.item_id,
        auction_results.winner_id,
        auction_results.winning_amount,
        auction_results.completed_at,
        items.item_name,
        items.starting_price,
        items.end_date,
        seller.full_name AS seller_name,
        seller.username AS seller_username,
        winner.full_name AS winner_name,
        winner.username AS winner_username
     FROM auction_results
     INNER JOIN items
        ON auction_results.item_id = items.item_id
     INNER JOIN users AS seller
        ON items.seller_id = seller.user_id
     LEFT JOIN users AS winner
        ON auction_results.winner_id = winner.user_id
     WHERE items.status = 'ended'
     ORDER BY auction_results.completed_at DESC"
);

$results = $resultsStmt->fetchAll();

$totalResults = count($results);

$withWinner = 0;
$withoutWinner = 0;
$totalWinningAmount = 0;

foreach ($results as $result) {
    if ($result["winner_id"] !== null) {
        $withWinner++;
        $totalWinningAmount += (float)$result["winning_amount"];
    } else {
        $withoutWinner++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Auction Results | BIDORA</title>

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
        }

        body {
            min-height: 100vh;
            background: var(--ivory);
            color: var(--text);
            font-family: "DM Sans", sans-serif;
            padding: 35px;
            overflow-x: hidden;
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
            margin-bottom: 30px;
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
            line-height: 1.6;
            font-size: 14px;
        }

        .back-button {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            min-height: 46px;
            background: var(--green);
            color: white;
            padding: 12px 20px;
            border-radius: 6px;
            text-decoration: none;
            font-weight: 700;
            font-size: 13px;
            transition: 0.2s;
        }

        .back-button:hover {
            background: var(--green-dark);
            transform: translateY(-2px);
        }

        /* STATISTICS */

        .stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 32px;
        }

        .stat-card {
            min-width: 0;
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 9px;
            padding: 22px;
            border-top: 3px solid var(--gold);
            transition: 0.2s;
        }

        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 9px 22px rgba(18, 61, 50, 0.07);
        }

        .stat-card p {
            color: var(--muted);
            font-size: 12px;
            font-weight: 600;
            line-height: 1.5;
            margin-bottom: 12px;
        }

        .stat-card h2 {
            color: var(--green);
            font-family: "Playfair Display", serif;
            font-size: clamp(21px, 3vw, 27px);
            overflow-wrap: anywhere;
        }

        .stat-card:last-child h2 {
            color: var(--gold);
        }

        /* RESULTS SECTION */

        .section-header {
            margin-bottom: 17px;
        }

        .section-title {
            font-family: "Playfair Display", serif;
            color: var(--green);
            font-size: 24px;
            margin-bottom: 6px;
        }

        .section-description {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.6;
        }

        /* TABLE */

        .results-container {
            width: 100%;
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 10px;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            box-shadow: 0 5px 18px rgba(18, 61, 50, 0.04);
        }

        table {
            width: 100%;
            min-width: 1000px;
            border-collapse: collapse;
        }

        th, td {
            padding: 17px 15px;
            text-align: left;
            border-bottom: 1px solid var(--border);
            vertical-align: top;
        }

        th {
            background: var(--green);
            color: var(--gold-light);
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.7px;
            white-space: nowrap;
        }

        td {
            color: var(--text);
            font-size: 13px;
            line-height: 1.7;
        }

        td small {
            color: var(--muted);
            font-size: 11px;
            overflow-wrap: anywhere;
        }

        tbody tr {
            transition: background 0.2s;
        }

        tbody tr:hover {
            background: #f7faf7;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .item-name {
            color: var(--green);
            font-weight: 800;
        }

        .amount {
            color: var(--gold);
            font-weight: 800;
            white-space: nowrap;
        }

        .result-id {
            color: var(--muted);
            font-weight: 700;
        }

        /* RESULT LABELS */

        .winner-status,
        .no-winner-status {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 7px 11px;
            border-radius: 30px;
            font-size: 11px;
            font-weight: 800;
            white-space: nowrap;
        }

        .winner-status {
            background: #e5f3e9;
            color: #277044;
        }

        .no-winner-status {
            background: #f2ecdf;
            color: #8a6a32;
        }

        /* EMPTY STATE */

        .empty {
            text-align: center;
            padding: 45px 20px;
            color: var(--muted);
            line-height: 1.7;
        }

        .empty-icon {
            font-size: 35px;
            color: var(--gold);
            margin-bottom: 12px;
        }

        .empty h3 {
            font-family: "Playfair Display", serif;
            color: var(--green);
            font-size: 22px;
            margin-bottom: 7px;
        }

        /* FOOTER */

        .footer {
            text-align: center;
            color: var(--muted);
            font-size: 11px;
            letter-spacing: 1px;
            padding-top: 30px;
            margin-top: 35px;
            border-top: 1px solid var(--border);
        }

        .footer span {
            color: var(--gold);
            font-weight: 800;
        }

        /* TABLET */

        @media (max-width: 1024px) {
            body {
                padding: 25px;
            }

            .stats {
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

            .stat-card {
                padding: 18px;
            }

            th, td {
                padding: 14px;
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
                gap: 15px;
            }

            h1 {
                font-size: 29px;
            }

            .stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 12px;
            }

            .stat-card {
                padding: 15px;
            }

            .stat-card p {
                font-size: 11px;
            }

            .stat-card h2 {
                font-size: 21px;
            }

            .section-title {
                font-size: 21px;
            }

            .results-container {
                border-radius: 8px;
            }

            table {
                min-width: 1000px;
            }
        }

        @media (max-width: 380px) {
            body {
                padding: 10px;
            }

            h1 {
                font-size: 25px;
            }

            .stats {
                grid-template-columns: 1fr;
                gap: 10px;
            }

            .stat-card {
                padding: 15px;
            }

            .back-button {
                width: 100%;
            }
        }
    </style>
</head>

<body>

<div class="container">

    <header class="header">
        <div>
            <p class="eyebrow">BIDORA / ADMINISTRATION</p>
            <h1>Auction Results</h1>
            <p class="subtitle">
                Review and monitor all completed BIDORA auctions.
            </p>
        </div>

        <a href="dashboard.php" class="back-button">
            ← Back to Dashboard
        </a>
    </header>

    <section class="stats">

        <div class="stat-card">
            <p>Completed Auctions</p>
            <h2><?php echo $totalResults; ?></h2>
        </div>

        <div class="stat-card">
            <p>Auctions With Winners</p>
            <h2><?php echo $withWinner; ?></h2>
        </div>

        <div class="stat-card">
            <p>Auctions Without Winners</p>
            <h2><?php echo $withoutWinner; ?></h2>
        </div>

        <div class="stat-card">
            <p>Total Winning Amounts</p>
            <h2>₱<?php echo number_format($totalWinningAmount, 2); ?></h2>
        </div>

    </section>

    <section>

        <div class="section-header">
            <h2 class="section-title">Completed Auction Records</h2>
            <p class="section-description">
                A complete record of finalized auction listings and their results.
            </p>
        </div>

        <div class="results-container">

            <table>

                <thead>
                    <tr>
                        <th>Result ID</th>
                        <th>Item</th>
                        <th>Seller</th>
                        <th>Winning Bidder</th>
                        <th>Starting Price</th>
                        <th>Winning Amount</th>
                        <th>Result</th>
                        <th>Completed At</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if ($totalResults > 0): ?>

                        <?php foreach ($results as $result): ?>

                            <tr>

                                <td class="result-id">
                                    #<?php echo (int)$result["result_id"]; ?>
                                </td>

                                <td>
                                    <span class="item-name">
                                        <?php echo escape($result["item_name"]); ?>
                                    </span>
                                    <br>
                                    <small>
                                        Item ID: <?php echo (int)$result["item_id"]; ?>
                                    </small>
                                </td>

                                <td>
                                    <?php echo escape($result["seller_name"]); ?>
                                    <br>
                                    <small>
                                        @<?php echo escape($result["seller_username"]); ?>
                                    </small>
                                </td>

                                <td>
                                    <?php if ($result["winner_id"] !== null): ?>

                                        <?php echo escape($result["winner_name"]); ?>
                                        <br>
                                        <small>
                                            @<?php echo escape($result["winner_username"]); ?>
                                        </small>

                                    <?php else: ?>

                                        <span>No winning bidder</span>

                                    <?php endif; ?>
                                </td>

                                <td>
                                    ₱<?php echo number_format((float)$result["starting_price"], 2); ?>
                                </td>

                                <td class="amount">
                                    ₱<?php echo number_format((float)$result["winning_amount"], 2); ?>
                                </td>

                                <td>

                                    <?php if ($result["winner_id"] !== null): ?>

                                        <span class="winner-status">
                                            Winner Declared
                                        </span>

                                    <?php else: ?>

                                        <span class="no-winner-status">
                                            No Winner
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>
                                    <?php echo escape($result["completed_at"]); ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="8" class="empty">
                                <div class="empty-icon">◇</div>
                                <h3>No Auction Results Yet</h3>
                                <p>
                                    Completed auction records will appear here once auctions are finalized.
                                </p>
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

    <footer class="footer">
        © <?php echo date("Y"); ?> <span>BIDORA</span> · ADMINISTRATION PANEL
    </footer>

</div>

</body>
</html>
