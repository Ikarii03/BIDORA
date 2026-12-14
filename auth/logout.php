
<?php

session_start();

// Only allow POST requests.
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: login.php");
    exit;
}

// Safely retrieve the submitted CSRF token.
$submittedToken = $_POST["csrf_token"] ?? "";

// Verify the CSRF token.
if (
    !is_string($submittedToken) ||
    !isset($_SESSION["csrf_token"]) ||
    !is_string($_SESSION["csrf_token"]) ||
    !hash_equals($_SESSION["csrf_token"], $submittedToken)
) {
    http_response_code(403);
    exit("Invalid logout request. Please refresh the page and try again.");
}

// Clear all session data.
$_SESSION = [];

// Remove the session cookie.
if (ini_get("session.use_cookies")) {

    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        "",
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

// Destroy the session.
session_destroy();

// Redirect to login.
header("Location: login.php");
exit;

?>
