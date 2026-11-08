
<?php

// Example database configuration for BIDORA.
// Copy this file as db.php on your local computer.

$host = "localhost";
$dbname = "bidora_db";
$username = "root";
$password = "";

try {

    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );

} catch (PDOException $e) {

    error_log("BIDORA database connection error: " . $e->getMessage());

    http_response_code(500);
    exit("A database connection error occurred. Please try again later.");

}

?>
