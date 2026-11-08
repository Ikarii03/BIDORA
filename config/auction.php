
<?php

function finalizeExpiredAuctions(PDO $pdo) {

    $expiredStmt = $pdo->prepare(
        "SELECT item_id
         FROM items
         WHERE status = 'active'
         AND end_date <= NOW()"
    );

    $expiredStmt->execute();

    $expiredItems = $expiredStmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($expiredItems as $itemId) {

        try {

            $pdo->beginTransaction();

            // Lock the auction so another process cannot finalize it simultaneously.
            $itemStmt = $pdo->prepare(
                "SELECT item_id, current_price
                 FROM items
                 WHERE item_id = :item_id
                 AND status = 'active'
                 AND end_date <= NOW()
                 FOR UPDATE"
            );

            $itemStmt->execute([
                ":item_id" => $itemId
            ]);

            $item = $itemStmt->fetch(PDO::FETCH_ASSOC);

            // Another process may have already finalized this auction.
            if (!$item) {
                $pdo->commit();
                continue;
            }

            // Find the highest bidder.
            $bidStmt = $pdo->prepare(
                "SELECT bidder_id, bid_amount
                 FROM bids
                 WHERE item_id = :item_id
                 ORDER BY bid_amount DESC, bid_time DESC, bid_id DESC
                 LIMIT 1"
            );

            $bidStmt->execute([
                ":item_id" => $itemId
            ]);

            $highestBid = $bidStmt->fetch(PDO::FETCH_ASSOC);

            if ($highestBid) {
                $winnerId = $highestBid["bidder_id"];
                $winningAmount = $highestBid["bid_amount"];
            } else {
                $winnerId = null;
                $winningAmount = 0;
            }

            // Save the auction result.
            $resultStmt = $pdo->prepare(
                "INSERT INTO auction_results
                    (item_id, winner_id, winning_amount, completed_at)
                 VALUES
                    (:item_id, :winner_id, :winning_amount, NOW())"
            );

            $resultStmt->execute([
                ":item_id" => $itemId,
                ":winner_id" => $winnerId,
                ":winning_amount" => $winningAmount
            ]);

            // Mark the auction as ended.
            $updateStmt = $pdo->prepare(
                "UPDATE items
                 SET status = 'ended'
                 WHERE item_id = :item_id
                 AND status = 'active'"
            );

            $updateStmt->execute([
                ":item_id" => $itemId
            ]);

            // Make sure exactly one auction was updated.
            if ($updateStmt->rowCount() !== 1) {
                throw new RuntimeException(
                    "Auction could not be marked as ended."
                );
            }

            // Save all changes together.
            $pdo->commit();

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }
}

?>
