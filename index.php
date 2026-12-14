
<?php
session_start();

require_once "config/db.php";

$loggedIn = isset($_SESSION["user_id"]);
$role = $_SESSION["role"] ?? "";
$fullName = $_SESSION["full_name"] ?? "";

$dashboardLink = "auth/login.php";

if ($loggedIn) {
    if ($role === "admin") {
        $dashboardLink = "admin/dashboard.php";
    } elseif ($role === "seller") {
        $dashboardLink = "user/seller_dashboard.php";
    } elseif ($role === "bidder") {
        $dashboardLink = "user/bidder_dashboard.php";
    } else {
        $loggedIn = false;
        $role = "";
    }
}

// CSRF token for homepage logout confirmation.
if ($loggedIn && empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["csrf_token"] ?? "";
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>BIDORA | Discover. Bid. Own.</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: Arial, sans-serif;
        }

        :root {
            --emerald: #064E35;
            --forest: #0B6B46;
            --dark-green: #103D2B;
            --gold: #D4AF37;
            --light-gold: #EBC96C;
            --ivory: #F7F5ED;
            --white: #FFFFFF;
            --muted: #68766D;
            --border: #E5E8DF;
        }

        html {
            scroll-behavior: smooth;
            scroll-padding-top: 90px;
            overflow-x: hidden;
        }

        body {
            background: #F7F8F4;
            color: #24352B;
            width: 100%;
            overflow-x: hidden;
        }

        /* NAVIGATION */

        nav {
            width: 100%;
            background: var(--emerald);
            padding: 16px 6%;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 25px;
            border-bottom: 2px solid var(--gold);
            position: relative;
            z-index: 10;
        }

        .logo {
            display: flex;
            align-items: center;
            gap: 10px;
            color: var(--gold);
            font-size: 29px;
            font-weight: bold;
            letter-spacing: 2px;
            white-space: nowrap;
            text-decoration: none;
        }

        .logo-icon {
            font-size: 32px;
        }

        .nav-links {
            display: flex;
            align-items: center;
            justify-content: center;
            flex-wrap: wrap;
            gap: 23px;
        }

        .nav-links a {
            color: #F2F5EF;
            text-decoration: none;
            font-size: 14px;
            font-weight: 600;
            padding: 10px 3px;
            min-height: 44px;
            display: inline-flex;
            align-items: center;
            transition: 0.2s;
        }

        .nav-links a:hover {
            color: var(--gold);
        }

        .nav-links .nav-button {
            background: var(--gold);
            color: #183321;
            padding: 12px 20px;
            border-radius: 25px;
            font-weight: bold;
        }

        .nav-links .nav-button:hover {
            background: var(--light-gold);
            color: #183321;
        }

        .logout-link {
            border: none;
            background: transparent;
            color: #F2F5EF;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            padding: 10px 3px;
            min-height: 44px;
        }

        .logout-link:hover {
            color: var(--gold);
        }

        /* HERO SECTION */

        .hero {
            position: relative;
            min-height: 430px;
            display: flex;
            align-items: center;
            padding: 65px 7%;
            overflow: hidden;
            background:
                radial-gradient(circle at 80% 40%, rgba(24, 112, 72, 0.55), transparent 35%),
                linear-gradient(115deg, #062E20, #064E35 65%, #0B6B46);
            color: white;
        }

        .hero::before {
            content: "";
            position: absolute;
            width: 480px;
            height: 480px;
            border: 1px solid rgba(212, 175, 55, 0.35);
            border-radius: 50%;
            right: -100px;
            top: -160px;
        }

        .hero::after {
            content: "";
            position: absolute;
            width: 350px;
            height: 350px;
            border: 1px solid rgba(255, 255, 255, 0.12);
            border-radius: 50%;
            right: 100px;
            bottom: -230px;
        }

        .hero-content {
            width: 100%;
            max-width: 650px;
            position: relative;
            z-index: 2;
        }

        .hero-label {
            color: var(--light-gold);
            font-size: 13px;
            font-weight: bold;
            letter-spacing: 3px;
            margin-bottom: 20px;
        }

        .hero h1 {
            font-family: Georgia, serif;
            font-size: clamp(40px, 6vw, 66px);
            line-height: 1.15;
            margin-bottom: 22px;
            overflow-wrap: anywhere;
        }

        .hero h1 span {
            color: var(--gold);
            font-family: Georgia, serif;
        }

        .hero p {
            max-width: 560px;
            color: #E0EAE2;
            font-size: 17px;
            line-height: 1.8;
            margin-bottom: 30px;
        }

        .hero-buttons {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .button {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            min-height: 48px;
            padding: 14px 25px;
            border-radius: 30px;
            text-decoration: none;
            font-weight: bold;
            text-align: center;
            transition: 0.25s;
        }

        .primary {
            background: var(--gold);
            color: #173522;
        }

        .primary:hover {
            background: var(--light-gold);
            transform: translateY(-3px);
        }

        .secondary {
            border: 1px solid var(--gold);
            color: var(--gold);
        }

        .secondary:hover {
            background: rgba(212, 175, 55, 0.12);
        }

        /* PREMIUM AUCTION SHOWCASE */

        .hero-visual {
            position: absolute;
            right: 8%;
            top: 50%;
            transform: translateY(-50%);
            width: 330px;
            height: 300px;
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 1;
        }

        .gavel-circle {
            width: 245px;
            height: 245px;
            border: 1px solid rgba(212, 175, 55, 0.65);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            background:
                radial-gradient(circle, rgba(212, 175, 55, 0.13), rgba(255,255,255,0.02) 70%);
            box-shadow:
                0 0 35px rgba(212, 175, 55, 0.13),
                inset 0 0 30px rgba(212, 175, 55, 0.08);
            position: relative;
        }

        .auction-display {
            width: 175px;
            height: 175px;
            border-radius: 22px;
            background: linear-gradient(145deg, #F9F5E9, #E8D9A9);
            border: 3px solid var(--gold);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            box-shadow: 0 15px 35px rgba(0,0,0,0.25);
            transform: rotate(-5deg);
        }

        .display-icon {
            font-size: 65px;
            margin-bottom: 8px;
        }

        .display-label {
            color: var(--emerald);
            font-size: 11px;
            font-weight: bold;
            letter-spacing: 2px;
            text-align: center;
        }

        .auction-tag {
            position: absolute;
            right: -30px;
            top: 35px;
            padding: 12px 17px;
            background: var(--gold);
            color: #173522;
            border-radius: 10px;
            font-weight: bold;
            font-size: 13px;
            box-shadow: 0 8px 20px rgba(0,0,0,0.2);
            transform: rotate(7deg);
            white-space: nowrap;
        }

        .auction-sparkle {
            position: absolute;
            color: var(--gold);
            font-size: 28px;
        }

        .sparkle-one {
            top: 15px;
            left: 35px;
        }

        .sparkle-two {
            bottom: 25px;
            right: 15px;
            font-size: 20px;
        }

        .hero-decoration {
            position: absolute;
            width: 160px;
            height: 5px;
            background: var(--gold);
            bottom: 25px;
            right: 0;
            transform: rotate(-35deg);
            opacity: 0.7;
        }

        /* FEATURE STRIP */

        .feature-strip {
            width: 90%;
            max-width: 1250px;
            margin: -1px auto 0;
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 15px;
            padding: 25px 20px;
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            box-shadow: 0 8px 25px rgba(23, 57, 38, 0.06);
            position: relative;
            z-index: 3;
        }

        .strip-item {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 13px;
            padding: 8px 12px;
            border-right: 1px solid #D8DFD5;
            min-width: 0;
        }

        .strip-item:last-child {
            border-right: none;
        }

        .strip-icon {
            width: 55px;
            height: 55px;
            min-width: 55px;
            background: #F2F6F0;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 27px;
        }

        .strip-text h3 {
            color: var(--emerald);
            font-family: Georgia, serif;
            font-size: 15px;
            margin-bottom: 5px;
        }

        .strip-text p {
            color: var(--muted);
            font-size: 12px;
            line-height: 1.5;
        }

        /* GENERAL SECTIONS */

        .section {
            padding: 80px 7%;
            text-align: center;
        }

        .section-heading {
            max-width: 700px;
            margin: 0 auto 42px;
        }

        .section-title {
            color: var(--emerald);
            font-family: Georgia, serif;
            font-size: clamp(28px, 4vw, 38px);
            margin-bottom: 12px;
        }

        .section-description {
            color: var(--muted);
            font-size: 15px;
            line-height: 1.8;
        }

        .gold-line {
            width: 65px;
            height: 3px;
            background: var(--gold);
            margin: 17px auto;
            border-radius: 5px;
        }

        /* FEATURE CARDS */

        .features {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 22px;
            max-width: 1200px;
            margin: auto;
        }

        .feature-card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 13px;
            padding: 32px 22px;
            box-shadow: 0 5px 18px rgba(23, 57, 38, 0.04);
            transition: 0.3s;
        }

        .feature-card:hover {
            transform: translateY(-6px);
            border-color: var(--gold);
            box-shadow: 0 10px 25px rgba(23, 57, 38, 0.09);
        }

        .feature-icon {
            width: 70px;
            height: 70px;
            margin: 0 auto 20px;
            border-radius: 50%;
            background: #EDF4EE;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 33px;
        }

        .feature-card h3 {
            color: var(--emerald);
            font-family: Georgia, serif;
            font-size: 19px;
            margin-bottom: 12px;
        }

        .feature-card p {
            color: var(--muted);
            font-size: 14px;
            line-height: 1.8;
        }

        /* HOW IT WORKS */

        .how-section {
            background: #EEF3EC;
        }

        .steps {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 22px;
            max-width: 1150px;
            margin: auto;
        }

        .step-card {
            background: var(--white);
            padding: 30px 22px;
            border-radius: 13px;
            border: 1px solid #DFE7DC;
            transition: 0.3s;
        }

        .step-card:hover {
            transform: translateY(-5px);
            border-color: var(--gold);
        }

        .step-number {
            width: 55px;
            height: 55px;
            margin: 0 auto 18px;
            border-radius: 50%;
            display: flex;
            justify-content: center;
            align-items: center;
            background: var(--emerald);
            color: var(--gold);
            font-size: 21px;
            font-weight: bold;
        }

        .step-card h3 {
            color: var(--emerald);
            font-family: Georgia, serif;
            margin-bottom: 12px;
            font-size: 18px;
        }

        .step-card p {
            color: var(--muted);
            font-size: 14px;
            line-height: 1.7;
        }

        /* CALL TO ACTION */

        .cta {
            margin: 55px auto;
            width: 92%;
            max-width: 1350px;
            padding: 40px 5%;
            border-radius: 18px;
            background: linear-gradient(110deg, #063D29, #0B6542);
            color: white;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 25px;
            position: relative;
            overflow: hidden;
        }

        .cta::before {
            content: "";
            position: absolute;
            width: 220px;
            height: 220px;
            border: 2px solid rgba(212, 175, 55, 0.35);
            border-radius: 50%;
            right: -70px;
            top: -120px;
        }

        .cta-content {
            position: relative;
            z-index: 1;
        }

        .cta h2 {
            color: var(--gold);
            font-family: Georgia, serif;
            font-size: clamp(24px, 3vw, 32px);
            margin-bottom: 12px;
        }

        .cta p {
            color: #E2EAE3;
            font-size: 15px;
            line-height: 1.7;
        }

        .cta .button {
            flex-shrink: 0;
            position: relative;
            z-index: 1;
        }

        /* FOOTER */

        footer {
            background: #062E20;
            color: #E1E9E2;
            padding: 35px 7% 20px;
            border-top: 2px solid var(--gold);
        }

        .footer-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 25px;
            padding-bottom: 25px;
        }

        .footer-logo {
            color: var(--gold);
            font-size: 26px;
            font-weight: bold;
            letter-spacing: 1px;
        }

        .footer-links {
            display: flex;
            flex-wrap: wrap;
            gap: 20px;
        }

        .footer-links a {
            color: #E1E9E2;
            text-decoration: none;
            font-size: 13px;
            padding: 8px 0;
            transition: 0.2s;
        }

        .footer-links a:hover {
            color: var(--gold);
        }

        .footer-bottom {
            border-top: 1px solid rgba(255, 255, 255, 0.15);
            padding-top: 18px;
            text-align: center;
            color: #B9C9BD;
            font-size: 13px;
            line-height: 1.8;
        }

        a:focus-visible,
        button:focus-visible {
            outline: 3px solid var(--gold);
            outline-offset: 4px;
        }

        /* LOGOUT MODAL */

        .modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.58);
            z-index: 9999;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .modal-overlay.show {
            display: flex;
        }

        .modal-box {
            width: 100%;
            max-width: 390px;
            background: #FFFFFF;
            border-radius: 15px;
            padding: 30px 25px;
            text-align: center;
            border: 1px solid var(--gold);
            box-shadow: 0 15px 45px rgba(0, 0, 0, 0.25);
            animation: modalAppear 0.2s ease;
        }

        @keyframes modalAppear {
            from {
                opacity: 0;
                transform: translateY(12px) scale(0.97);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        .modal-icon {
            width: 65px;
            height: 65px;
            margin: 0 auto 17px;
            border-radius: 50%;
            background: #F7F1DF;
            color: var(--emerald);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 29px;
        }

        .modal-box h2 {
            color: var(--emerald);
            font-family: Georgia, serif;
            font-size: 24px;
            margin-bottom: 10px;
        }

        .modal-box p {
            color: var(--muted);
            font-size: 14px;
            line-height: 1.7;
            margin-bottom: 23px;
        }

        .modal-actions {
            display: flex;
            gap: 10px;
        }

        .modal-actions button {
            flex: 1;
            min-height: 44px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: bold;
            cursor: pointer;
            transition: 0.2s;
        }

        .stay-button {
            background: #FFFFFF;
            border: 1px solid var(--border);
            color: var(--green);
        }

        .stay-button:hover {
            background: #F2F6F0;
        }

        .confirm-logout-button {
            background: var(--emerald);
            border: 1px solid var(--emerald);
            color: #FFFFFF;
        }

        .confirm-logout-button:hover {
            background: var(--dark-green);
        }

        /* TABLETS */

        @media (max-width: 1100px) {
            nav {
                padding: 16px 4%;
                gap: 15px;
            }

            .nav-links {
                gap: 13px;
            }

            .hero {
                padding: 60px 5%;
            }

            .hero-visual {
                right: 3%;
                opacity: 0.65;
            }

            .hero-content {
                max-width: 600px;
            }

            .features,
            .steps {
                grid-template-columns: repeat(2, 1fr);
            }

            .strip-item {
                padding: 10px 5px;
            }
        }

        /* IPAD AND SMALL TABLETS */

        @media (max-width: 850px) {
            nav {
                flex-direction: column;
                justify-content: center;
                gap: 12px;
                padding: 18px 4%;
            }

            .nav-links {
                width: 100%;
                justify-content: center;
                gap: 8px 18px;
            }

            .hero {
                min-height: 410px;
            }

            .hero-visual {
                right: -45px;
                opacity: 0.3;
            }

            .hero-content {
                max-width: 650px;
            }

            .feature-strip {
                grid-template-columns: repeat(2, 1fr);
            }

            .strip-item:nth-child(2) {
                border-right: none;
            }

            .strip-item:nth-child(1),
            .strip-item:nth-child(2) {
                border-bottom: 1px solid #D8DFD5;
            }

            .section {
                padding: 65px 5%;
            }
        }

        /* MOBILE PHONES */

        @media (max-width: 600px) {
            nav {
                padding: 16px 15px;
            }

            .logo {
                font-size: 26px;
            }

            .logo-icon {
                font-size: 28px;
            }

            .nav-links {
                gap: 5px 12px;
            }

            .nav-links a {
                font-size: 13px;
                padding: 8px 3px;
            }

            .nav-links .nav-button {
                padding: 10px 15px;
            }

            .logout-link {
                font-size: 13px;
            }

            .hero {
                min-height: 430px;
                padding: 65px 22px;
                text-align: left;
            }

            .hero-visual {
                right: -115px;
                opacity: 0.18;
            }

            .gavel-circle {
                width: 220px;
                height: 220px;
            }

            .auction-display {
                width: 155px;
                height: 155px;
            }

            .display-icon {
                font-size: 55px;
            }

            .auction-tag {
                right: -25px;
                font-size: 11px;
                padding: 10px 12px;
            }

            .hero-label {
                font-size: 11px;
                letter-spacing: 2px;
            }

            .hero h1 {
                font-size: 40px;
            }

            .hero p {
                font-size: 15px;
                line-height: 1.7;
            }

            .hero-buttons {
                flex-direction: column;
                align-items: stretch;
                width: 100%;
            }

            .hero-buttons .button {
                width: 100%;
                max-width: 300px;
            }

            .feature-strip {
                width: 92%;
                padding: 15px 8px;
                gap: 0;
            }

            .strip-item {
                justify-content: flex-start;
                gap: 8px;
                padding: 13px 6px;
            }

            .strip-icon {
                width: 40px;
                height: 40px;
                min-width: 40px;
                font-size: 20px;
            }

            .strip-text h3 {
                font-size: 13px;
            }

            .strip-text p {
                font-size: 10px;
            }

            .section {
                padding: 55px 20px;
            }

            .section-title {
                font-size: 28px;
            }

            .section-description {
                font-size: 14px;
            }

            .features,
            .steps {
                grid-template-columns: 1fr;
                max-width: 420px;
                gap: 16px;
            }

            .feature-card {
                padding: 28px 20px;
            }

            .step-card {
                padding: 25px 18px;
            }

            .cta {
                flex-direction: column;
                align-items: flex-start;
                padding: 32px 23px;
                margin: 35px auto;
            }

            .cta .button {
                width: 100%;
            }

            .footer-top {
                flex-direction: column;
                align-items: center;
                text-align: center;
            }

            .footer-links {
                justify-content: center;
                gap: 10px 17px;
            }

            footer {
                padding: 30px 18px 18px;
            }

            .modal-box {
                padding: 25px 20px;
            }
        }

        /* SMALL ANDROID PHONES */

        @media (max-width: 380px) {
            .logo {
                font-size: 24px;
            }

            .nav-links {
                gap: 5px 9px;
            }

            .nav-links a {
                font-size: 12px;
            }

            .hero {
                padding: 55px 17px;
            }

            .hero h1 {
                font-size: 35px;
            }

            .hero p {
                font-size: 14px;
            }

            .feature-strip {
                width: 95%;
            }

            .strip-icon {
                width: 34px;
                height: 34px;
                min-width: 34px;
                font-size: 17px;
            }

            .strip-text h3 {
                font-size: 11px;
            }

            .strip-text p {
                font-size: 9px;
            }

            .section {
                padding: 45px 15px;
            }

            .footer-links {
                gap: 8px 12px;
            }

            .modal-actions {
                flex-direction: column;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            html {
                scroll-behavior: auto;
            }

            *,
            *::before,
            *::after {
                transition-duration: 0.01ms !important;
                animation-duration: 0.01ms !important;
            }
        }
    </style>
</head>

<body>

<!-- NAVIGATION -->

<nav>

    <a href="index.php" class="logo">
        <span class="logo-icon">⚖</span>
        BIDORA
    </a>

    <div class="nav-links">

        <a href="#home">Home</a>
        <a href="#features">Features</a>
        <a href="#how-it-works">How It Works</a>

        <?php if ($loggedIn): ?>

            <a href="<?= htmlspecialchars($dashboardLink, ENT_QUOTES, "UTF-8") ?>"
               class="nav-button">
                My Dashboard
            </a>

            <button
                type="button"
                class="logout-link"
                id="openLogoutModal"
            >
                Logout
            </button>

        <?php else: ?>

            <a href="auth/login.php">Login</a>

            <a href="auth/register.php" class="nav-button">
                Register
            </a>

        <?php endif; ?>

    </div>

</nav>

<!-- HERO SECTION -->

<section class="hero" id="home">

    <div class="hero-content">

        <div class="hero-label">WELCOME TO BIDORA</div>

        <h1>
            Discover. <span>Bid.</span> Own.
        </h1>

        <p>
            BIDORA is your online auction platform where you can
            explore valuable items, place competitive bids, and
            discover exciting opportunities. Find what you love
            and experience a better way to bid.
        </p>

        <div class="hero-buttons">

            <?php if ($loggedIn && $role === "bidder"): ?>

                <a href="user/marketplace.php" class="button primary">
                    Explore Auctions →
                </a>

            <?php elseif ($loggedIn): ?>

                <a href="<?= htmlspecialchars($dashboardLink, ENT_QUOTES, "UTF-8") ?>"
                   class="button primary">
                    Go to Dashboard →
                </a>

            <?php else: ?>

                <a href="auth/register.php" class="button primary">
                    Explore Auctions →
                </a>

                <a href="auth/login.php" class="button secondary">
                    Login to Account
                </a>

            <?php endif; ?>

        </div>

    </div>

    <div class="hero-visual">

        <div class="gavel-circle">

            <div class="auction-display">
                <div class="display-icon">💎</div>
                <div class="display-label">BIDORA EXCLUSIVE</div>
            </div>

            <div class="auction-tag">
                ✨ PREMIUM AUCTION
            </div>

            <div class="auction-sparkle sparkle-one">✦</div>
            <div class="auction-sparkle sparkle-two">✧</div>

        </div>

    </div>

    <div class="hero-decoration"></div>

</section>

<!-- FEATURE HIGHLIGHTS -->

<div class="feature-strip">

    <div class="strip-item">
        <div class="strip-icon">🛡️</div>
        <div class="strip-text">
            <h3>Secure Platform</h3>
            <p>Organized user accounts</p>
        </div>
    </div>

    <div class="strip-item">
        <div class="strip-icon">⚡</div>
        <div class="strip-text">
            <h3>Active Bidding</h3>
            <p>Competitive auction bids</p>
        </div>
    </div>

    <div class="strip-item">
        <div class="strip-icon">👥</div>
        <div class="strip-text">
            <h3>Three User Roles</h3>
            <p>Admin, Seller and Bidder</p>
        </div>
    </div>

    <div class="strip-item">
        <div class="strip-icon">🏆</div>
        <div class="strip-text">
            <h3>Auction Results</h3>
            <p>Track completed auctions</p>
        </div>
    </div>

</div>

<!-- FEATURES SECTION -->

<section class="section" id="features">

    <div class="section-heading">

        <h2 class="section-title">Why Choose BIDORA?</h2>

        <div class="gold-line"></div>

        <p class="section-description">
            BIDORA provides a convenient and organized way to
            participate in online auctions. Whether you want to
            sell an item or compete for one, BIDORA makes the
            auction experience simple.
        </p>

    </div>

    <div class="features">

        <div class="feature-card">
            <div class="feature-icon">🔨</div>
            <h3>Easy Bidding</h3>
            <p>
                Browse available auction listings and place
                competitive bids on items you want.
            </p>
        </div>

        <div class="feature-card">
            <div class="feature-icon">📦</div>
            <h3>Sell Your Items</h3>
            <p>
                Create your own auction listings, upload item
                images, and set starting prices and deadlines.
            </p>
        </div>

        <div class="feature-card">
            <div class="feature-icon">🏆</div>
            <h3>Track Results</h3>
            <p>
                Monitor your bidding activities and review
                the results after an auction ends.
            </p>
        </div>

        <div class="feature-card">
            <div class="feature-icon">🛡️</div>
            <h3>Account Management</h3>
            <p>
                Separate access for administrators, sellers,
                and bidders helps organize platform activities.
            </p>
        </div>

    </div>

</section>

<!-- HOW IT WORKS SECTION -->

<section class="section how-section" id="how-it-works">

    <div class="section-heading">

        <h2 class="section-title">How BIDORA Works</h2>

        <div class="gold-line"></div>

        <p class="section-description">
            Getting started is simple. Follow these steps
            to participate in the BIDORA online auction system.
        </p>

    </div>

    <div class="steps">

        <div class="step-card">
            <div class="step-number">01</div>
            <h3>Create an Account</h3>
            <p>
                Register as a Bidder. You can apply to become
                a Seller later through your account.
            </p>
        </div>

        <div class="step-card">
            <div class="step-number">02</div>
            <h3>Explore Listings</h3>
            <p>
                Browse available items and review their
                descriptions, prices, and deadlines.
            </p>
        </div>

        <div class="step-card">
            <div class="step-number">03</div>
            <h3>Place Your Bid</h3>
            <p>
                Submit a bid higher than the current price
                and monitor the auction activity.
            </p>
        </div>

        <div class="step-card">
            <div class="step-number">04</div>
            <h3>Check the Results</h3>
            <p>
                Once the auction ends, review the final
                result and find out whether you won.
            </p>
        </div>

    </div>

</section>

<!-- CALL TO ACTION -->

<section class="cta">

    <div class="cta-content">

        <h2>Ready to Start Bidding?</h2>

        <p>
            Join BIDORA and become part of our online
            auction community. Discover, bid, and own!
        </p>

    </div>

    <?php if (!$loggedIn): ?>

        <a href="auth/register.php" class="button primary">
            Register Now →
        </a>

    <?php else: ?>

        <a href="<?= htmlspecialchars($dashboardLink, ENT_QUOTES, "UTF-8") ?>"
           class="button primary">
            Open My Dashboard →
        </a>

    <?php endif; ?>

</section>

<!-- FOOTER -->

<footer>

    <div class="footer-top">

        <div class="footer-logo">
            ⚖ BIDORA
        </div>

        <div class="footer-links">
            <a href="#home">Home</a>
            <a href="#features">Features</a>
            <a href="#how-it-works">How It Works</a>
            <a href="auth/login.php">Login</a>
            <a href="auth/register.php">Register</a>
        </div>

    </div>

    <div class="footer-bottom">

        <p>
            © <?= date("Y") ?> BIDORA. All Rights Reserved.
        </p>

        <p>Online Auction and Bidding System</p>

    </div>

</footer>

<!-- LOGOUT CONFIRMATION MODAL -->

<?php if ($loggedIn): ?>

<div class="modal-overlay" id="logoutModal">

    <div class="modal-box" role="dialog" aria-modal="true"
         aria-labelledby="logoutTitle">

        <div class="modal-icon">↪</div>

        <h2 id="logoutTitle">Confirm Logout</h2>

        <p>
            Are you sure you want to log out of your BIDORA account?
        </p>

        <div class="modal-actions">

            <button
                type="button"
                class="stay-button"
                id="stayLoggedIn"
            >
                Stay Logged In
            </button>

            <form method="POST" action="auth/logout.php"
                  style="flex:1;">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, "UTF-8") ?>"
                >

                <button
                    type="submit"
                    class="confirm-logout-button"
                    style="width:100%;"
                >
                    Yes, Logout
                </button>

            </form>

        </div>

    </div>

</div>

<script>
const logoutModal = document.getElementById("logoutModal");
const openLogoutButton = document.getElementById("openLogoutModal");
const stayLoggedInButton = document.getElementById("stayLoggedIn");

if (openLogoutButton && logoutModal) {
    openLogoutButton.addEventListener("click", function () {
        logoutModal.classList.add("show");
        stayLoggedInButton.focus();
    });
}

if (stayLoggedInButton && logoutModal) {
    stayLoggedInButton.addEventListener("click", function () {
        logoutModal.classList.remove("show");
        openLogoutButton.focus();
    });
}

// Close the modal when clicking outside its box.
if (logoutModal) {
    logoutModal.addEventListener("click", function (event) {
        if (event.target === logoutModal) {
            logoutModal.classList.remove("show");
            openLogoutButton.focus();
        }
    });
}

// Close modal with Escape key.
document.addEventListener("keydown", function (event) {
    if (event.key === "Escape" && logoutModal &&
        logoutModal.classList.contains("show")) {
        logoutModal.classList.remove("show");
        openLogoutButton.focus();
    }
});
</script>

<?php endif; ?>

</body>
</html>
