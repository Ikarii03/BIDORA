
<?php
session_start();

require_once "../config/db.php";

if (!isset($_SESSION["user_id"]) || ($_SESSION["role"] ?? "") !== "seller") {
    header("Location: ../auth/login.php");
    exit;
}

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$error = "";
$success = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals($_SESSION["csrf_token"], $_POST["csrf_token"])
    ) {
        $error = "Invalid request. Please refresh the page.";
    } else {

        $item_name = trim($_POST["item_name"] ?? "");
        $description = trim($_POST["description"] ?? "");
        $starting_price = $_POST["starting_price"] ?? "";
        $end_date = $_POST["end_date"] ?? "";

        if (
            $item_name === "" ||
            $description === "" ||
            $starting_price === "" ||
            $end_date === ""
        ) {
            $error = "Please complete all required fields.";
        } elseif (strlen($item_name) > 150) {
            $error = "Item name must not exceed 150 characters.";
        } elseif (
            (function_exists("mb_strlen")
                ? mb_strlen($description, "UTF-8")
                : strlen($description)) > 5000
        ) {
            $error = "Item description must not exceed 5,000 characters.";
        } elseif (
            !is_numeric($starting_price) ||
            !is_finite((float)$starting_price) ||
            (float)$starting_price <= 0
        ) {
            $error = "Please enter a valid starting price greater than zero.";
        } elseif ((float)$starting_price > 9999999999.99) {
            $error = "The starting price is too high.";
        } else {

            $end_timestamp = strtotime($end_date);

            if ($end_timestamp === false || $end_timestamp <= time()) {
                $error = "Auction deadline must be a future date and time.";
            } else {

                $image_name = null;
                $uploaded_file = null;

                if (
                    isset($_FILES["item_image"]) &&
                    $_FILES["item_image"]["error"] !== UPLOAD_ERR_NO_FILE
                ) {

                    if ($_FILES["item_image"]["error"] !== UPLOAD_ERR_OK) {
                        $error = "Image upload failed. Please try again.";
                    } elseif ($_FILES["item_image"]["size"] > 3 * 1024 * 1024) {
                        $error = "Image must not exceed 3 MB.";
                    } elseif (!is_uploaded_file($_FILES["item_image"]["tmp_name"])) {
                        $error = "Invalid uploaded file.";
                    } else {

                        $tmp_name = $_FILES["item_image"]["tmp_name"];

                        $finfo = new finfo(FILEINFO_MIME_TYPE);
                        $mime_type = $finfo->file($tmp_name);

                        $allowed_types = [
                            "image/jpeg" => "jpg",
                            "image/png" => "png",
                            "image/webp" => "webp"
                        ];

                        if (!isset($allowed_types[$mime_type])) {
                            $error = "Only JPG, PNG, and WEBP images are allowed.";
                        } elseif (@getimagesize($tmp_name) === false) {
                            $error = "The uploaded file is not a valid image.";
                        } else {

                            $upload_folder = "../uploads/";

                            if (!is_dir($upload_folder)) {
                                $error = "The uploads folder does not exist.";
                            } elseif (!is_writable($upload_folder)) {
                                $error = "The uploads folder is not writable.";
                            } else {

                                $image_name = bin2hex(random_bytes(16))
                                    . "." . $allowed_types[$mime_type];

                                $uploaded_file = $upload_folder . $image_name;

                                if (!move_uploaded_file($tmp_name, $uploaded_file)) {
                                    $error = "Unable to save the uploaded image.";
                                    $image_name = null;
                                    $uploaded_file = null;
                                }
                            }
                        }
                    }
                }

                if ($error === "") {

                    try {

                        $stmt = $pdo->prepare(
                            "INSERT INTO items
                            (seller_id, item_name, description, image,
                            starting_price, current_price, end_date, status)
                            VALUES
                            (:seller_id, :item_name, :description, :image,
                            :starting_price, :current_price, :end_date, 'active')"
                        );

                        $stmt->execute([
                            ":seller_id" => $_SESSION["user_id"],
                            ":item_name" => $item_name,
                            ":description" => $description,
                            ":image" => $image_name,
                            ":starting_price" => $starting_price,
                            ":current_price" => $starting_price,
                            ":end_date" => date("Y-m-d H:i:s", $end_timestamp)
                        ]);

                        $success = "Your auction item has been posted successfully!";
                        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

                    } catch (PDOException $e) {

                        if ($uploaded_file && file_exists($uploaded_file)) {
                            unlink($uploaded_file);
                        }

                        $error = "Unable to save your auction item. Please try again.";
                    }
                }
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>BIDORA | Post an Item</title>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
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
        }

        body {
            min-height: 100vh;
            padding: 35px 15px;
            background:
                radial-gradient(circle at top left, rgba(201,164,92,0.12), transparent 35%),
                var(--ivory);
            color: var(--text);
            font-family: 'DM Sans', sans-serif;
            overflow-x: hidden;
        }

        .page-header {
            text-align: center;
            margin-bottom: 25px;
        }

        .logo {
            color: var(--emerald);
            font-family: 'Playfair Display', serif;
            font-size: 34px;
            font-weight: 800;
            letter-spacing: 3px;
        }

        .logo-subtitle {
            color: var(--gold);
            font-size: 10px;
            letter-spacing: 4px;
            font-weight: 700;
            margin-top: 4px;
        }

        .container {
            width: 100%;
            max-width: 680px;
            margin: auto;
            padding: 38px;
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 16px;
            box-shadow: 0 12px 40px rgba(3,59,46,0.07);
            position: relative;
            overflow: hidden;
        }

        .container::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 5px;
            background: linear-gradient(90deg, var(--emerald), var(--gold));
        }

        .heading {
            text-align: center;
            margin-bottom: 30px;
        }

        .heading .eyebrow {
            color: var(--gold);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 2px;
            text-transform: uppercase;
            margin-bottom: 10px;
        }

        h1 {
            color: var(--dark-green);
            font-family: 'Playfair Display', serif;
            font-size: clamp(26px, 4vw, 34px);
            margin-bottom: 10px;
            overflow-wrap: anywhere;
        }

        .subtitle {
            color: var(--muted);
            line-height: 1.7;
            font-size: 14px;
        }

        .message {
            padding: 14px 16px;
            border-radius: 9px;
            margin-bottom: 18px;
            line-height: 1.6;
            overflow-wrap: anywhere;
            font-size: 13px;
        }

        .error {
            background: #fcebea;
            color: #9b332b;
            border: 1px solid #f2ceca;
        }

        .success {
            background: #e6f3e9;
            color: #17633c;
            border: 1px solid #c9e5d0;
        }

        .form-section {
            margin-bottom: 20px;
        }

        .form-section label {
            display: block;
            color: var(--deep-emerald);
            margin: 18px 0 8px;
            font-size: 13px;
            font-weight: 700;
        }

        input,
        textarea {
            display: block;
            width: 100%;
            min-width: 0;
            padding: 14px;
            background: #fdfdfb;
            border: 1px solid #dce3da;
            border-radius: 8px;
            color: var(--text);
            font-family: 'DM Sans', sans-serif;
            font-size: 15px;
            transition: 0.2s;
        }

        input {
            min-height: 48px;
        }

        textarea {
            min-height: 125px;
            resize: vertical;
            line-height: 1.6;
        }

        input:focus,
        textarea:focus {
            outline: none;
            border-color: var(--emerald);
            box-shadow: 0 0 0 3px rgba(6,78,59,0.09);
            background: white;
        }

        input::placeholder,
        textarea::placeholder {
            color: #a6afa8;
        }

        input[type="file"] {
            padding: 10px;
            height: auto;
            min-height: 50px;
            font-size: 13px;
            cursor: pointer;
            background: #f8faf6;
        }

        input[type="file"]::file-selector-button {
            padding: 9px 13px;
            margin-right: 10px;
            border: none;
            border-radius: 6px;
            background: var(--emerald);
            color: white;
            font-weight: 700;
            font-family: 'DM Sans', sans-serif;
            cursor: pointer;
        }

        input[type="file"]::file-selector-button:hover {
            background: var(--deep-emerald);
        }

        input[type="datetime-local"] {
            color-scheme: light;
        }

        .note {
            color: var(--muted);
            font-size: 12px;
            margin-top: 9px;
            line-height: 1.6;
        }

        .publish-btn {
            display: block;
            width: 100%;
            min-height: 52px;
            padding: 14px;
            margin-top: 28px;
            background: linear-gradient(110deg, var(--emerald), #0b6650);
            color: white;
            border: none;
            border-radius: 8px;
            font-family: 'DM Sans', sans-serif;
            font-size: 15px;
            font-weight: 800;
            letter-spacing: 0.5px;
            cursor: pointer;
            transition: 0.25s;
        }

        .publish-btn:hover {
            background: linear-gradient(110deg, var(--deep-emerald), var(--emerald));
            box-shadow: 0 7px 18px rgba(6,78,59,0.2);
            transform: translateY(-2px);
        }

        .publish-btn:active {
            transform: scale(0.99);
        }

        .back-link {
            display: block;
            text-align: center;
            margin-top: 22px;
            padding: 10px;
            color: var(--emerald);
            text-decoration: none;
            font-size: 13px;
            font-weight: 700;
            line-height: 1.5;
        }

        .back-link:hover {
            color: var(--gold);
            text-decoration: underline;
        }

        .form-divider {
            height: 1px;
            background: var(--border);
            margin: 25px 0;
        }

        @media (max-width: 768px) {
            body {
                padding: 25px 16px;
            }

            .container {
                max-width: 620px;
                padding: 32px;
            }
        }

        @media (max-width: 600px) {
            body {
                padding: 18px 12px;
            }

            .container {
                padding: 26px 21px;
                border-radius: 13px;
            }

            .logo {
                font-size: 30px;
            }

            .heading {
                margin-bottom: 24px;
            }

            .form-section label {
                margin-top: 16px;
            }

            input,
            textarea {
                padding: 12px;
            }

            textarea {
                min-height: 110px;
            }

            .publish-btn {
                margin-top: 22px;
            }
        }

        @media (max-width: 380px) {
            body {
                padding: 12px 8px;
            }

            .container {
                padding: 22px 15px;
            }

            h1 {
                font-size: 25px;
            }

            .subtitle {
                font-size: 13px;
            }

            .form-section label {
                font-size: 12px;
            }

            input[type="file"] {
                font-size: 11px;
            }

            input[type="file"]::file-selector-button {
                padding: 8px;
                margin-right: 5px;
            }
        }
    </style>
</head>

<body>

    <header class="page-header">
        <div class="logo">BIDORA</div>
        <div class="logo-subtitle">THE ART OF BIDDING</div>
    </header>

    <div class="container">

        <div class="heading">
            <div class="eyebrow">Seller Collection</div>
            <h1>Publish an Auction</h1>
            <p class="subtitle">
                Present your item to the BIDORA marketplace
                and invite buyers to place their bids.
            </p>
        </div>

        <?php if ($error !== ""): ?>
            <div class="message error">
                <?= htmlspecialchars($error, ENT_QUOTES, "UTF-8") ?>
            </div>
        <?php endif; ?>

        <?php if ($success !== ""): ?>
            <div class="message success">
                <?= htmlspecialchars($success, ENT_QUOTES, "UTF-8") ?>
            </div>
        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, "UTF-8") ?>"
            >

            <div class="form-section">

                <label for="item_name">Item Name</label>
                <input
                    type="text"
                    id="item_name"
                    name="item_name"
                    maxlength="150"
                    placeholder="Example: Gaming Laptop"
                    autocomplete="off"
                    required
                >

                <label for="description">Item Description</label>
                <textarea
                    id="description"
                    name="description"
                    maxlength="5000"
                    placeholder="Describe your item, its features, and condition..."
                    required
                ></textarea>

                <p class="note">
                    Maximum description length: 5,000 characters.
                </p>

                <div class="form-divider"></div>

                <label for="starting_price">Starting Price (₱)</label>
                <input
                    type="number"
                    id="starting_price"
                    name="starting_price"
                    min="0.01"
                    max="9999999999.99"
                    step="0.01"
                    placeholder="Example: 8000"
                    required
                >

                <label for="end_date">Auction End Date and Time</label>
                <input
                    type="datetime-local"
                    id="end_date"
                    name="end_date"
                    required
                >

                <div class="form-divider"></div>

                <label for="item_image">Item Image</label>
                <input
                    type="file"
                    id="item_image"
                    name="item_image"
                    accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                >

                <p class="note">
                    Optional. Accepted formats: JPG, PNG, WEBP.
                    Maximum file size: 3 MB.
                </p>

            </div>

            <button type="submit" class="publish-btn">
                Publish Auction
            </button>

        </form>

        <a class="back-link" href="seller_dashboard.php">
            ← Back to Seller Dashboard
        </a>

    </div>

</body>
</html>
