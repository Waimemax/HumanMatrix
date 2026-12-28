<?php

require_once __DIR__ . "/../includes/session.php";
require_once __DIR__ . "/../config/database.php";

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$message = "";

$facilityStmt = $pdo->query(
    "SELECT id, name FROM facilities
     WHERE status = 'active'
     ORDER BY name"
);
$facilities = $facilityStmt->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $submittedToken = $_POST["csrf_token"] ?? "";

    if (
        !is_string($submittedToken) ||
        !hash_equals($_SESSION["csrf_token"], $submittedToken)
    ) {
        http_response_code(403);
        exit("Invalid security token. Please refresh the page and try again.");
    }

    $full_name = trim($_POST["full_name"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $phone = trim($_POST["phone"] ?? "");
    $password = $_POST["password"] ?? "";
    $confirm_password = $_POST["confirm_password"] ?? "";

    $account_type = $_POST["account_type"] ?? "individual";
    $facility_choice = $_POST["facility_choice"] ?? "";
    $facility_name_requested = trim($_POST["facility_name_requested"] ?? "");

    $facility_id = null;
    $requested_name = null;

    if (empty($full_name) || empty($email) || empty($phone) || empty($password)) {
        $message = "Please fill in all fields.";

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = "Please enter a valid email address.";

    } elseif (!in_array($account_type, ["individual", "institutional"], true)) {
        $message = "Please select a valid account type.";

    } elseif ($password !== $confirm_password) {
        $message = "Passwords do not match.";

    } elseif (strlen($password) < 8) {
        $message = "Password must be at least 8 characters.";

    } else {

        if ($account_type === "institutional") {

            if ($facility_choice === "other") {

                if ($facility_name_requested === "") {
                    $message = "Please enter your institution name.";

                } elseif (strlen($facility_name_requested) > 150) {
                    $message = "Institution name must not exceed 150 characters.";

                } else {
                    $requested_name = $facility_name_requested;
                }

            } elseif (ctype_digit($facility_choice) && (int)$facility_choice > 0) {

                $facilityCheck = $pdo->prepare(
                    "SELECT id FROM facilities
                     WHERE id = ? AND status = 'active'
                     LIMIT 1"
                );
                $facilityCheck->execute([(int)$facility_choice]);

                $validFacility = $facilityCheck->fetch(PDO::FETCH_ASSOC);

                if ($validFacility) {
                    $facility_id = (int)$validFacility["id"];
                } else {
                    $message = "Please select a valid active institution.";
                }

            } else {
                $message = "Please select your institution.";
            }
        }

        if ($message === "") {

            $check = $pdo->prepare(
                "SELECT id FROM users WHERE email = ?"
            );
            $check->execute([$email]);

            if ($check->fetch()) {
                $message = "An account with this email already exists.";

            } else {

                $hashed_password = password_hash($password, PASSWORD_DEFAULT);

                $sql = "INSERT INTO users
                        (full_name, email, phone, password, role, account_type,
                         facility_id, facility_name_requested, status)
                        VALUES (?, ?, ?, ?, 'customer', ?, ?, ?, 'active')";

                $stmt = $pdo->prepare($sql);

                if ($stmt->execute([
                    $full_name,
                    $email,
                    $phone,
                    $hashed_password,
                    $account_type,
                    $facility_id,
                    $requested_name
                ])) {
                    $message = "Registration successful! You can now log in.";
                } else {
                    $message = "Registration failed. Please try again.";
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
    <title>Create Account | Human Matrix</title>
    <link rel="stylesheet" href="../assets/css/customer.css?v=20261223-9">
</head>

<body class="auth-page">

    <main class="auth-layout">

        <section class="auth-brand-panel">
            <a href="../index.php" class="auth-brand">
    <img src="../assets/images/humanmatrix-logo.png"
         alt="HumanMatrix Advanced Medical Devices"
         class="auth-logo">
</a>

            <div class="brand-content">
                <span class="brand-tag">YOUR HEALTHCARE EQUIPMENT PARTNER</span>

                <h1>Healthcare solutions, made simpler.</h1>

                <p>
                    Create your account to discover medical equipment,
                    manage orders and stay updated on deliveries.
                </p>

                <div class="brand-benefit">
                    <span class="benefit-icon">✓</span>
                    <span>Explore medical equipment in one place</span>
                </div>

                <div class="brand-benefit">
                    <span class="benefit-icon">✓</span>
                    <span>Keep your orders organised</span>
                </div>

                <div class="brand-benefit">
                    <span class="benefit-icon">✓</span>
                    <span>Access your account whenever you need it</span>
                </div>
            </div>

            <p class="brand-footer">
                Supporting better access to healthcare equipment.
            </p>
        </section>

        <section class="auth-form-panel">
            <div class="auth-form-container">

                <div class="mobile-brand">
    <img src="../assets/images/humanmatrix-logo.png"
         alt="HumanMatrix Advanced Medical Devices"
         class="auth-logo">
</div>

                <span class="form-eyebrow">GET STARTED</span>
                <h2>Create your account</h2>

                <p class="form-description">
                    Join Human Matrix in a few simple steps.
                </p>

                <?php if (!empty($message)): ?>
                    <div
                        class="auth-message <?php echo strpos($message, 'successful') !== false ? 'auth-success' : ''; ?>"
                        role="alert"
                    >
                        <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>

                        <?php if (strpos($message, 'successful') !== false): ?>
                            <p class="success-login-link">
                                <a href="login.php">Sign in to your account →</a>
                            </p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="" class="auth-form">

                <input
    type="hidden"
    name="csrf_token"
    value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>"
>

                    <div class="form-group">
                        <label for="full_name">Full name</label>
                        <input
                            type="text"
                            id="full_name"
                            name="full_name"
                            placeholder="Enter your full name"
                            autocomplete="name"
                            value="<?php echo htmlspecialchars($_POST['full_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="email">Email address</label>
                        <input
                            type="email"
                            id="email"
                            name="email"
                            placeholder="you@example.com"
                            autocomplete="email"
                            value="<?php echo htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="phone">Phone number</label>
                        <input
                            type="tel"
                            id="phone"
                            name="phone"
                            placeholder="Enter your phone number"
                            autocomplete="tel"
                            value="<?php echo htmlspecialchars($_POST['phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="account_type">Account type</label>
                        <select id="account_type" name="account_type" required>
                            <option value="individual"
                                <?php echo ($_POST['account_type'] ?? 'individual') === 'individual' ? 'selected' : ''; ?>>
                                Individual
                            </option>
                            <option value="institutional"
                                <?php echo ($_POST['account_type'] ?? '') === 'institutional' ? 'selected' : ''; ?>>
                                Hospital / Clinic / Laboratory
                            </option>
                        </select>
                    </div>

                    <div id="facility-fields" style="display: none;">

                        <div class="form-group">
                            <label for="facility_choice">Select your institution</label>
                            <select id="facility_choice" name="facility_choice">
                                <option value="">Choose your institution</option>

                                <?php foreach ($facilities as $facility): ?>
                                    <option
                                        value="<?php echo (int)$facility['id']; ?>"
                                        <?php echo (($_POST['facility_choice'] ?? '') == $facility['id']) ? 'selected' : ''; ?>
                                    >
                                        <?php echo htmlspecialchars($facility['name'], ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>

                                <option value="other"
                                    <?php echo ($_POST['facility_choice'] ?? '') === 'other' ? 'selected' : ''; ?>>
                                    My institution is not listed
                                </option>
                            </select>
                        </div>

                        <div class="form-group" id="new-facility-group" style="display: none;">
                            <label for="facility_name_requested">Institution name</label>
                            <input
                                type="text"
                                id="facility_name_requested"
                                name="facility_name_requested"
                                maxlength="150"
                                placeholder="Enter hospital, clinic or laboratory name"
                                value="<?php echo htmlspecialchars($_POST['facility_name_requested'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            >
                            <small>Your institution will be reviewed before it is added to the approved facilities list.</small>
                        </div>

                    </div>

                    <div class="form-group">
                        <label for="password">Password</label>

                        <div class="password-wrapper">
                            <input
                                type="password"
                                id="password"
                                name="password"
                                placeholder="At least 8 characters"
                                autocomplete="new-password"
                                minlength="8"
                                required
                            >

                            <button
                                type="button"
                                class="password-toggle"
                                onclick="toggleField('password', this)"
                                aria-label="Show password"
                            >Show</button>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="confirm_password">Confirm password</label>

                        <div class="password-wrapper">
                            <input
                                type="password"
                                id="confirm_password"
                                name="confirm_password"
                                placeholder="Enter your password again"
                                autocomplete="new-password"
                                minlength="8"
                                required
                            >

                            <button
                                type="button"
                                class="password-toggle"
                                onclick="toggleField('confirm_password', this)"
                                aria-label="Show confirmation password"
                            >Show</button>
                        </div>
                    </div>

                    <button type="submit" class="auth-submit">
                        Create Account <span aria-hidden="true">→</span>
                    </button>

                </form>

                <p class="auth-switch">
                    Already have an account?
                    <a href="login.php">Sign in</a>
                </p>

                <p class="auth-security">
                    Your password is securely hashed before it is stored.
                </p>

            </div>
        </section>

    </main>

    <script>
        const accountType = document.getElementById("account_type");
        const facilityFields = document.getElementById("facility-fields");
        const facilityChoice = document.getElementById("facility_choice");
        const newFacilityGroup = document.getElementById("new-facility-group");
        const facilityName = document.getElementById("facility_name_requested");

        function updateAccountFields() {
            const institutional = accountType.value === "institutional";

            facilityFields.style.display = institutional ? "block" : "none";
            facilityChoice.required = institutional;

            const requestingNewFacility = institutional && facilityChoice.value === "other";

            newFacilityGroup.style.display = requestingNewFacility ? "block" : "none";
            facilityName.required = requestingNewFacility;
        }

        accountType.addEventListener("change", updateAccountFields);
        facilityChoice.addEventListener("change", updateAccountFields);

        updateAccountFields();

        function toggleField(fieldId, button) {
            const field = document.getElementById(fieldId);
            const isHidden = field.type === "password";

            field.type = isHidden ? "text" : "password";
            button.textContent = isHidden ? "Hide" : "Show";
            button.setAttribute(
                "aria-label",
                isHidden ? "Hide password" : "Show password"
            );
        }
    </script>

</body>
</html>
