
<?php
session_start();

require_once __DIR__ . "/../config/db.php";

// Allow the success screen after preferences have been saved.
$isSavedScreen = (
    isset($_GET["saved"]) &&
    $_GET["saved"] === "1" &&
    !empty($_SESSION["preferences_saved"])
);

// Only allow the new registration session or its success screen.
if (
    !$isSavedScreen &&
    (
        !isset($_SESSION["pending_preferences_user_id"]) ||
        !is_numeric($_SESSION["pending_preferences_user_id"])
    )
) {
    header("Location: ../auth/login.php");
    exit;
}

$user_id = $isSavedScreen
    ? 0
    : (int) $_SESSION["pending_preferences_user_id"];

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION["csrf_token"];

$error = "";
$success = "";

// Display success after saving.
if ($isSavedScreen) {
    $success = "Your category preferences have been saved successfully!";
    unset($_SESSION["preferences_saved"]);
}

// Load categories.
try {
    $stmt = $pdo->query(
        "SELECT category_id, category_name, icon_name
         FROM categories
         ORDER BY category_id ASC"
    );

    $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log("BIDORA preferences loading error: " . $e->getMessage());
    die("Unable to load categories. Please check your database connection.");
}

// Save selected categories.
if ($_SERVER["REQUEST_METHOD"] === "POST" && !$isSavedScreen) {

    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals($csrf_token, $_POST["csrf_token"])
    ) {
        $error = "Invalid request. Please refresh the page.";

    } else {

        $selected_categories = $_POST["categories"] ?? [];

        if (!is_array($selected_categories)) {
            $selected_categories = [];
        }

        $selected_categories = array_values(
            array_unique(
                array_filter(
                    array_map("intval", $selected_categories),
                    function ($id) {
                        return $id > 0;
                    }
                )
            )
        );

        if (empty($selected_categories)) {
            $error = "Please select at least one category.";

        } else {

            try {
                $pdo->beginTransaction();

                // Confirm that the newly registered account exists.
                $checkUser = $pdo->prepare(
                    "SELECT user_id
                     FROM users
                     WHERE user_id = ?
                     LIMIT 1"
                );

                $checkUser->execute([$user_id]);

                if (!$checkUser->fetch(PDO::FETCH_ASSOC)) {
                    throw new Exception("The registered account could not be found.");
                }

                // Confirm that all selected categories exist.
                $placeholders = implode(
                    ",",
                    array_fill(0, count($selected_categories), "?")
                );

                $checkCategories = $pdo->prepare(
                    "SELECT category_id
                     FROM categories
                     WHERE category_id IN ($placeholders)"
                );

                $checkCategories->execute($selected_categories);

                $valid_categories = $checkCategories->fetchAll(
                    PDO::FETCH_COLUMN
                );

                if (count($valid_categories) !== count($selected_categories)) {
                    throw new Exception("One or more selected categories are invalid.");
                }

                // Remove any previous preferences for this account.
                $deletePreferences = $pdo->prepare(
                    "DELETE FROM user_category_preferences
                     WHERE user_id = ?"
                );

                $deletePreferences->execute([$user_id]);

                // Insert the newly selected preferences.
                $insertPreference = $pdo->prepare(
                    "INSERT INTO user_category_preferences
                     (user_id, category_id)
                     VALUES (?, ?)"
                );

                foreach ($selected_categories as $category_id) {
                    $insertPreference->execute([
                        $user_id,
                        $category_id
                    ]);
                }

                // Mark the account's first-time preferences as completed.
                $updateUser = $pdo->prepare(
                    "UPDATE users
                     SET preferences_completed = 1
                     WHERE user_id = ?"
                );

                $updateUser->execute([$user_id]);

                $pdo->commit();

                // Clear the temporary registration session.
                unset($_SESSION["pending_preferences_user_id"]);

                // Allow the success screen to display once.
                $_SESSION["preferences_saved"] = true;

                header("Location: preferences.php?saved=1");
                exit;

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log("BIDORA preferences saving error: " . $e->getMessage());

                $error = "Unable to save your preferences. Please try again.";
            }
        }
    }
}

$categoryIcons = [
    "smartphone" => "📱",
    "laptop" => "💻",
    "shirt" => "👕",
    "footprints" => "👟",
    "watch" => "⌚",
    "gem" => "💎",
    "palette" => "🎨",
    "armchair" => "🪑",
    "house" => "🏠",
    "gamepad-2" => "🎮",
    "book-open" => "📚",
    "dumbbell" => "🏋️",
    "bike" => "🚲",
    "music" => "🎵",
    "trophy" => "🏆",
    "car" => "🚗"
];
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Choose Your Interests | BIDORA</title>

    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            min-height: 100vh;
            font-family: Arial, sans-serif;
            background: #f5f5ef;
            color: #173d31;
            padding: 40px 18px;
        }

        .container {
            max-width: 950px;
            margin: auto;
        }

        .brand {
            text-align: center;
            margin-bottom: 30px;
        }

        .brand h1 {
            color: #0b4434;
            font-family: Georgia, serif;
            font-size: 38px;
            letter-spacing: 4px;
        }

        .brand p {
            color: #9b7a36;
            font-size: 12px;
            letter-spacing: 3px;
            margin-top: 5px;
        }

        .panel {
            background: #ffffff;
            padding: 38px;
            border-radius: 18px;
            box-shadow: 0 10px 35px rgba(0, 0, 0, 0.07);
        }

        .panel h2 {
            font-family: Georgia, serif;
            font-size: 28px;
            text-align: center;
            margin-bottom: 12px;
        }

        .description {
            color: #777;
            text-align: center;
            line-height: 1.6;
            margin-bottom: 28px;
        }

        .selection-count {
            text-align: center;
            color: #9b7a36;
            font-weight: bold;
            margin-bottom: 20px;
        }

        .category-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 14px;
        }

        .category-option {
            position: relative;
        }

        .category-option input {
            position: absolute;
            opacity: 0;
            pointer-events: none;
        }

        .category-card {
            min-height: 115px;
            border: 1px solid #e2e5df;
            border-radius: 12px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            gap: 10px;
            padding: 15px 8px;
            text-align: center;
            cursor: pointer;
            transition: 0.2s ease;
            color: #315447;
        }

        .category-card:hover {
            border-color: #9b7a36;
            background: #faf9f2;
            transform: translateY(-2px);
        }

        .category-option input:checked + .category-card {
            background: #eaf2ed;
            border: 2px solid #0b694d;
            color: #0b4434;
        }

        .category-option input:focus-visible + .category-card {
            outline: 3px solid #c6a04b;
            outline-offset: 3px;
        }

        .category-icon {
            font-size: 27px;
        }

        .category-name {
            font-size: 13px;
            font-weight: bold;
        }

        .error {
            background: #fff0ee;
            color: #a83225;
            border: 1px solid #f1c6c0;
            padding: 13px;
            border-radius: 8px;
            margin-bottom: 20px;
            text-align: center;
        }

        .success {
            background: #eaf5ed;
            color: #17613e;
            border: 1px solid #c5e2ce;
            padding: 18px;
            border-radius: 10px;
            text-align: center;
            line-height: 1.6;
        }

        .continue-button {
            display: block;
            width: 100%;
            margin-top: 28px;
            padding: 15px;
            background: #0b4434;
            color: white;
            border: none;
            border-radius: 9px;
            font-size: 15px;
            font-weight: bold;
            cursor: pointer;
            transition: 0.2s;
        }

        .continue-button:hover {
            background: #12634a;
        }

        .login-link {
            display: inline-block;
            margin-top: 15px;
            color: #0b694d;
            font-weight: bold;
            text-decoration: none;
        }

        .login-link:hover {
            text-decoration: underline;
        }

        .success-container {
            text-align: center;
        }

        @media (max-width: 700px) {
            .category-grid {
                grid-template-columns: repeat(3, 1fr);
            }

            .panel {
                padding: 25px 18px;
            }
        }

        @media (max-width: 450px) {
            .category-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .brand h1 {
                font-size: 32px;
            }

            .panel h2 {
                font-size: 23px;
            }
        }
    </style>
</head>

<body>

<div class="container">

    <div class="brand">
        <h1>BIDORA</h1>
        <p>THE ART OF AUCTION</p>
    </div>

    <div class="panel">

        <?php if ($success !== ""): ?>

            <div class="success-container">
                <h2>You're All Set!</h2>

                <div class="success">
                    <?= htmlspecialchars($success, ENT_QUOTES, "UTF-8") ?>
                    <br>
                    You can now continue to your BIDORA account.
                </div>

                <a href="../auth/login.php" class="login-link">
                    Continue to Login →
                </a>
            </div>

        <?php else: ?>

            <h2>Choose Your Interests</h2>

            <p class="description">
                Select the categories you're interested in.
                BIDORA will use your choices to prioritize items
                you may like. You can select multiple categories.
            </p>

            <?php if ($error !== ""): ?>
                <div class="error">
                    <?= htmlspecialchars($error, ENT_QUOTES, "UTF-8") ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, "UTF-8") ?>"
                >

                <div class="selection-count">
                    <span id="selectedCount">0</span> categories selected
                </div>

                <div class="category-grid">

                    <?php foreach ($categories as $category): ?>

                        <?php
                        $iconName = $category["icon_name"] ?? "";
                        $icon = $categoryIcons[$iconName] ?? "◆";
                        ?>

                        <label class="category-option">

                            <input
                                type="checkbox"
                                name="categories[]"
                                value="<?= (int) $category["category_id"] ?>"
                            >

                            <span class="category-card">

                                <span class="category-icon">
                                    <?= $icon ?>
                                </span>

                                <span class="category-name">
                                    <?= htmlspecialchars(
                                        $category["category_name"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    ) ?>
                                </span>

                            </span>

                        </label>

                    <?php endforeach; ?>

                </div>

                <button type="submit" class="continue-button">
                    Save Preferences & Continue
                </button>

            </form>

        <?php endif; ?>

    </div>

</div>

<script>
    const checkboxes = document.querySelectorAll(
        'input[name="categories[]"]'
    );

    const selectedCount = document.getElementById("selectedCount");

    function updateSelectedCount() {
        if (!selectedCount) return;

        const count = document.querySelectorAll(
            'input[name="categories[]"]:checked'
        ).length;

        selectedCount.textContent = count;
    }

    checkboxes.forEach(function (checkbox) {
        checkbox.addEventListener("change", updateSelectedCount);
    });

    updateSelectedCount();
</script>

</body>
</html>
