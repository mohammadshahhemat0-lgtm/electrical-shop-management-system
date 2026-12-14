
<?php

session_start();

define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'electrical_shop_management');

function getDBConnection() {
    try {
        $pdo = new PDO(
            "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8",
            DB_USER,
            DB_PASS
        );

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        return $pdo;

    } catch (PDOException $e) {
        die("Connection failed: " . $e->getMessage());
    }
}


// Already logged in

if (!empty($_SESSION['admin_logged_in'])) {
    header("Location: admin_dashboard.php");
    exit;
}

if (!empty($_SESSION['staff_logged_in'])) {
    header("Location: staff_dashboard.php");
    exit;
}

if (!empty($_SESSION['viewer_logged_in'])) {
    header("Location: viewer_dashboard.php");
    exit;
}


$error = '';


// Login processing

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if ($username === '' || $password === '') {

        $error = 'Please Enter Both Your Username and Password.';

    } else {

        $pdo = getDBConnection();

        $stmt = $pdo->prepare(
            "SELECT u.user_id,
                    u.username,
                    u.password_hash,
                    u.full_name,
                    u.status,
                    r.role_name
             FROM users u
             JOIN roles r ON u.role_id = r.role_id
             WHERE u.username = ?"
        );

        $stmt->execute([$username]);

        $user = $stmt->fetch();


        if ($user && password_verify($password, $user['password_hash'])) {

            if (
                isset($user['status']) &&
                strtolower(trim($user['status'])) === 'inactive'
            ) {

                $error = 'Your Account Has Been Deactivated. Please Contact the Administrator.';

            } else {

                $role = trim(strtolower($user['role_name']));

                $_SESSION['user_id'] = $user['user_id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['full_name'] = $user['full_name'];
                $_SESSION['role'] = $role;


                $upd = $pdo->prepare(
                    "UPDATE users SET last_login = NOW() WHERE user_id = ?"
                );

                $upd->execute([$user['user_id']]);


                if ($role === 'admin') {

                    $_SESSION['admin_logged_in'] = true;

                    header("Location: admin_dashboard.php");

                } elseif ($role === 'staff') {

                    $_SESSION['staff_logged_in'] = true;

                    header("Location: staff_dashboard.php");

                } elseif ($role === 'viewer') {

                    $_SESSION['viewer_logged_in'] = true;

                    header("Location: viewer_dashboard.php");

                } else {

                    $error =
                        'ستاسو د حساب رول ناسم دی. له اډمین سره اړیکه ونیسئ. (role = "' .
                        htmlspecialchars($user['role_name']) .
                        '")';

                    session_destroy();
                }


                if (!$error) {
                    exit;
                }
            }

        } else {

            $error = 'Invalid Username or Password.';
        }
    }
}

?>

<!DOCTYPE html>

<html lang="ps" dir="rtl">

<head>

<meta charset="UTF-8">

<meta
name="viewport"
content="width=device-width, initial-scale=1.0"

>

<title>Login Successful.</title>

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css"
>

<style>

/* ============================================================
   RESET
============================================================ */

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}


html,
body {
    width: 100%;
    height: 100%;
}


body {

    min-height: 100vh;

    overflow: hidden;

    font-family:
        "Segoe UI",
        Tahoma,
        Arial,
        sans-serif;

    background: #050b18;

    color: #ffffff;

    position: relative;
}


/* ============================================================
   MAIN BACKGROUND
============================================================ */

.page {

    position: fixed;

    inset: 0;

    width: 100%;

    height: 100%;

    overflow: hidden;

    display: flex;

    align-items: center;

    justify-content: center;

    padding: 25px;

    background:
        radial-gradient(
            circle at 20% 20%,
            rgba(0,123,255,.18),
            transparent 28%
        ),
        radial-gradient(
            circle at 80% 75%,
            rgba(0,200,255,.12),
            transparent 30%
        ),
        linear-gradient(
            135deg,
            #030712 0%,
            #071426 50%,
            #061b32 100%
        );
}


/* ============================================================
   GLOWING CIRCLES
============================================================ */

.glow {

    position: absolute;

    border-radius: 50%;

    pointer-events: none;

    filter: blur(2px);
}


.glow.one {

    width: 350px;

    height: 350px;

    top: -170px;

    left: -120px;

    background: rgba(0,119,255,.14);

    box-shadow:
        0 0 100px rgba(0,119,255,.16);
}


.glow.two {

    width: 300px;

    height: 300px;

    bottom: -150px;

    right: -100px;

    background: rgba(0,194,255,.10);

    box-shadow:
        0 0 100px rgba(0,194,255,.12);
}


/* ============================================================
   ELECTRICAL LINES
============================================================ */

.grid-lines {

    position: absolute;

    inset: 0;

    opacity: .18;

    background-image:
        linear-gradient(
            rgba(255,255,255,.035) 1px,
            transparent 1px
        ),
        linear-gradient(
            90deg,
            rgba(255,255,255,.035) 1px,
            transparent 1px
        );

    background-size: 45px 45px;

    mask-image:
        linear-gradient(
            to bottom,
            transparent,
            black 25%,
            black 75%,
            transparent
        );
}


/* ============================================================
   FLOATING ICONS
============================================================ */

.floating-icon {

    position: absolute;

    color: rgba(255,255,255,.08);

    font-size: 32px;

    pointer-events: none;

    animation: floating 7s ease-in-out infinite;
}


.icon-one {
    top: 12%;
    left: 9%;
    animation-delay: 0s;
}


.icon-two {
    top: 25%;
    right: 8%;
    font-size: 26px;
    animation-delay: 1.5s;
}


.icon-three {
    bottom: 15%;
    left: 13%;
    font-size: 25px;
    animation-delay: 3s;
}


.icon-four {
    bottom: 24%;
    right: 11%;
    font-size: 35px;
    animation-delay: 4s;
}


@keyframes floating {

    0%,
    100% {
        transform: translateY(0) rotate(0deg);
    }

    50% {
        transform: translateY(-18px) rotate(6deg);
    }
}


/* ============================================================
   LOGIN CARD
============================================================ */

.login-card {

    position: relative;

    z-index: 10;

    width: 100%;

    max-width: 430px;

    background:
        rgba(13,22,39,.92);

    border: 1px solid rgba(255,255,255,.09);

    border-radius: 24px;

    padding: 38px;

    box-shadow:
        0 30px 80px rgba(0,0,0,.55),
        0 0 50px rgba(0,123,255,.07);

    backdrop-filter: blur(20px);

    -webkit-backdrop-filter: blur(20px);
}


/* ============================================================
   TOP ACCENT
============================================================ */

.card-line {

    position: absolute;

    top: 0;

    left: 12%;

    width: 76%;

    height: 3px;

    border-radius: 0 0 10px 10px;

    background:
        linear-gradient(
            90deg,
            transparent,
            #00aaff,
            #ffc107,
            #00aaff,
            transparent
        );

    box-shadow:
        0 0 15px rgba(0,170,255,.5);
}


/* ============================================================
   BRAND
============================================================ */

.brand {

    text-align: center;

    margin-bottom: 27px;
}


.brand-icon {

    width: 76px;

    height: 76px;

    margin: 0 auto 16px;

    display: flex;

    align-items: center;

    justify-content: center;

    border-radius: 21px;

    color: #071426;

    background:
        linear-gradient(
            145deg,
            #ffd54f,
            #ff9800
        );

    font-size: 34px;

    box-shadow:
        0 12px 30px rgba(255,174,0,.20);

    transform: rotate(-3deg);

    transition: .3s ease;
}


.brand-icon:hover {

    transform: rotate(0deg) scale(1.05);
}


.brand h1 {

    font-size: 23px;

    line-height: 1.5;

    font-weight: 700;

    color: #ffffff;

    margin-bottom: 6px;
}


.brand p {

    color: #8290a3;

    font-size: 12px;

    line-height: 1.8;
}


/* ============================================================
   ERROR
============================================================ */

.error {

    display: flex;

    align-items: flex-start;

    gap: 9px;

    width: 100%;

    padding: 11px 12px;

    margin-bottom: 17px;

    border-radius: 10px;

    background: rgba(220,53,69,.10);

    border: 1px solid rgba(220,53,69,.28);

    color: #ff8f9b;

    font-size: 11px;

    line-height: 1.8;
}


.error i {

    color: #ff6878;

    margin-top: 3px;

    flex-shrink: 0;
}


/* ============================================================
   FORM
============================================================ */

.form-group {

    margin-bottom: 17px;
}


.form-group label {

    display: block;

    margin-bottom: 7px;

    color: #d5dce5;

    font-size: 12px;

    font-weight: 600;
}


.input-box {

    position: relative;

    width: 100%;
}


.input-box > .main-icon {

    position: absolute;

    top: 50%;

    right: 15px;

    transform: translateY(-50%);

    color: #6f8094;

    font-size: 14px;

    pointer-events: none;
}


.input-box input {

    width: 100%;

    height: 51px;

    border: 1px solid #26364b;

    border-radius: 11px;

    outline: none;

    background: #0a1424;

    color: #ffffff;

    padding:
        0 43px
        0 43px;

    font-size: 13px;

    transition: .25s ease;
}


.input-box input::placeholder {

    color: #536477;
}


.input-box input:hover {

    border-color: #34485f;
}


.input-box input:focus {

    border-color: #008cff;

    background: #0b1729;

    box-shadow:
        0 0 0 3px rgba(0,140,255,.10);
}


/* ============================================================
   PASSWORD TOGGLE
============================================================ */

.password-toggle {

    position: absolute;

    top: 50%;

    left: 9px;

    transform: translateY(-50%);

    width: 32px;

    height: 32px;

    display: flex;

    align-items: center;

    justify-content: center;

    border: none;

    outline: none;

    border-radius: 7px;

    background: transparent;

    color: #68798d;

    cursor: pointer;

    font-size: 13px;

    padding: 0;

    margin: 0;

    transition: .2s ease;
}


.password-toggle:hover {

    color: #00aaff;

    background: rgba(0,170,255,.08);
}


/* ============================================================
   LOGIN BUTTON
============================================================ */

.login-button {

    position: relative;

    width: 100%;

    height: 51px;

    margin-top: 3px;

    border: none;

    outline: none;

    border-radius: 11px;

    color: #ffffff;

    background:
        linear-gradient(
            135deg,
            #007bff,
            #0052cc
        );

    font-size: 14px;

    font-weight: 700;

    cursor: pointer;

    overflow: hidden;

    box-shadow:
        0 10px 25px rgba(0,123,255,.20);

    transition:
        transform .2s ease,
        box-shadow .2s ease;
}


.login-button::before {

    content: "";

    position: absolute;

    inset: 0;

    left: -100%;

    width: 100%;

    background:
        linear-gradient(
            90deg,
            transparent,
            rgba(255,255,255,.22),
            transparent
        );

    transition: .55s ease;
}


.login-button:hover::before {

    left: 100%;
}


.login-button:hover {

    transform: translateY(-2px);

    box-shadow:
        0 14px 30px rgba(0,123,255,.30);
}


.login-button:active {

    transform: translateY(0);
}


.login-button i {

    margin-left: 7px;
}


/* ============================================================
   FOOTER
============================================================ */

.footer {

    text-align: center;

    margin-top: 22px;

    padding-top: 16px;

    border-top: 1px solid rgba(41, 110, 19, 0.06);

    color: #536477;

    font-size: 9px;
}


.footer i {

    color: #ffb300;

    margin-left: 4px;
}


/* ============================================================
   MOBILE
============================================================ */

@media (max-width: 500px) {

    .page {

        padding: 15px;
    }


    .login-card {

        max-width: 400px;

        padding: 30px 24px;

        border-radius: 20px;
    }


    .brand {

        margin-bottom: 23px;
    }


    .brand-icon {

        width: 67px;

        height: 67px;

        border-radius: 18px;

        font-size: 29px;

        margin-bottom: 13px;
    }


    .brand h1 {

        font-size: 21px;
    }


    .brand p {

        font-size: 11px;
    }


    .input-box input {

        height: 48px;

        font-size: 12px;
    }


    .login-button {

        height: 48px;

        font-size: 13px;
    }


    .floating-icon {

        display: none;
    }
}


/* ============================================================
   SMALL MOBILE
============================================================ */

@media (max-width: 360px) {

    .page {

        padding: 10px;
    }


    .login-card {

        padding: 25px 18px;

        border-radius: 17px;
    }


    .brand {

        margin-bottom: 19px;
    }


    .brand-icon {

        width: 58px;

        height: 58px;

        font-size: 25px;

        border-radius: 15px;

        margin-bottom: 10px;
    }


    .brand h1 {

        font-size: 18px;
    }


    .brand p {

        font-size: 9px;
    }


    .form-group {

        margin-bottom: 13px;
    }


    .form-group label {

        font-size: 10px;
    }


    .input-box input {

        height: 44px;

        font-size: 11px;
    }


    .login-button {

        height: 44px;

        font-size: 11px;
    }


    .footer {

        margin-top: 16px;

        padding-top: 12px;

        font-size: 7px;
    }
}


/* ============================================================
   VERY SHORT SCREENS
============================================================ */

@media (max-height: 600px) {

    .page {

        padding: 10px;
    }


    .login-card {

        padding: 22px 30px;

        max-width: 420px;
    }


    .brand {

        margin-bottom: 15px;
    }


    .brand-icon {

        width: 52px;

        height: 52px;

        font-size: 23px;

        margin-bottom: 7px;
    }


    .brand h1 {

        font-size: 18px;
    }


    .brand p {

        font-size: 9px;
    }


    .form-group {

        margin-bottom: 9px;
    }


    .form-group label {

        font-size: 9px;

        margin-bottom: 4px;
    }


    .input-box input {

        height: 40px;

        font-size: 10px;
    }


    .login-button {

        height: 40px;

        font-size: 10px;
    }


    .footer {

        margin-top: 10px;

        padding-top: 8px;

        font-size: 7px;
    }
}

</style>

</head>

<body>

<div class="page">

```
<!-- Background -->

<div class="grid-lines"></div>

<div class="glow one"></div>

<div class="glow two"></div>


<!-- Floating Electrical Icons -->

<i class="fas fa-bolt floating-icon icon-one"></i>

<i class="fas fa-plug floating-icon icon-two"></i>

<i class="fas fa-lightbulb floating-icon icon-three"></i>

<i class="fas fa-bolt floating-icon icon-four"></i>


<!-- Login Card -->

<div class="login-card">


    <div class="card-line"></div>


    <!-- Brand -->

    <div class="brand">

        <div class="brand-icon">

            <i class="fas fa-bolt"></i>

        </div>


        <h1>
            Electrical Shop Management System
        </h1>


        <p>
                        
            Welcome to the Management System.
        </p>

    </div>


    <!-- Error -->

    <?php if ($error): ?>

        <div class="error">

            <i class="fas fa-circle-exclamation"></i>

            <span>
                <?php echo htmlspecialchars($error); ?>
            </span>

        </div>

    <?php endif; ?>


    <!-- Login Form -->

    <form method="POST" action="login.php">


        <!-- Username -->

        <div class="form-group">

            <label for="username">
                Username
            </label>


            <div class="input-box">

                <i class="fas fa-user main-icon"></i>


                <input
                    type="text"
                    id="username"
                    name="username"
                    placeholder="Enter Your Username"
                    value="<?php echo htmlspecialchars($_POST['username'] ?? ''); ?>"
                    autocomplete="username"
                    required
                    autofocus
                >

            </div>

        </div>


        <!-- Password -->

        <div class="form-group">

            <label for="password">
                Password 
            </label>


            <div class="input-box">

                <i class="fas fa-lock main-icon"></i>


                <input
                    type="password"
                    id="password"
                    name="password"
                    placeholder="Enter Your Password "
                    autocomplete="current-password"
                    required
                >


                <button
                    type="button"
                    class="password-toggle"
                    id="togglePassword"
                    aria-label="Show Password"
                >

                    <i class="fas fa-eye"></i>

                </button>

            </div>

        </div>


        <!-- Login -->

        <button
            type="submit"
            class="login-button"
        >

            <i class="fas fa-right-to-bracket"></i>

            login

        </button>


    </form>


    <!-- Footer -->

    <div class="footer">

        <i class="fas fa-bolt"></i>

        Electrical Shop Management System

    </div>


</div>
```

</div>

<script>

/* ============================================================
   PASSWORD SHOW / HIDE
============================================================ */

const passwordInput =
    document.getElementById("password");

const togglePassword =
    document.getElementById("togglePassword");


togglePassword.addEventListener("click", function () {

    const icon = this.querySelector("i");


    if (passwordInput.type === "password") {

        passwordInput.type = "text";

        icon.classList.remove("fa-eye");

        icon.classList.add("fa-eye-slash");

        this.setAttribute(
            "aria-label",
            "پاسورډ پټول"
        );

    } else {

        passwordInput.type = "password";

        icon.classList.remove("fa-eye-slash");

        icon.classList.add("fa-eye");

        this.setAttribute(
            "aria-label",
          "پاسورډ ښکاره کول"
        );
    }

});

</script>

</body>

</html>
