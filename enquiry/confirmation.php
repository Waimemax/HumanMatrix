
<?php
require_once __DIR__ . "/../includes/logout_form.php";
require_once __DIR__ . "/../includes/auth_guard.php";
humanMatrixValidateSession("../auth/login.php");

if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role"] ?? "") !== "customer") {
    header("Location: ../admin/dashboard.php");
    exit;
}

require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../includes/notifications.php";

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

$enquiryNumber = $_SESSION["last_enquiry_number"] ?? "";

if (!is_string($enquiryNumber) || $enquiryNumber === "") {
    header("Location: view.php");
    exit;
}

// Retrieve the submitted enquiry belonging to this customer.
try {
    $stmt = $pdo->prepare("
        SELECT
            enquiry_number,
            account_type,
            facility_name,
            status,
            created_at
        FROM product_enquiries
        WHERE enquiry_number = :enquiry_number
        AND user_id = :user_id
        LIMIT 1
    ");

    $stmt->execute([
        ":enquiry_number" => $enquiryNumber,
        ":user_id" => (int) $_SESSION["user_id"]
    ]);

    $enquiry = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$enquiry) {
        unset($_SESSION["last_enquiry_number"]);
        header("Location: view.php");
        exit;
    }

    $itemStmt = $pdo->prepare("
        SELECT product_name, quantity
        FROM product_enquiry_items
        WHERE enquiry_id = (
            SELECT id
            FROM product_enquiries
            WHERE enquiry_number = :enquiry_number
            AND user_id = :user_id
            LIMIT 1
        )
        ORDER BY id ASC
    ");

    $itemStmt->execute([
        ":enquiry_number" => $enquiryNumber,
        ":user_id" => (int) $_SESSION["user_id"]
    ]);

    $enquiryItems = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log(
        "HumanMatrix enquiry confirmation error: "
        . $exception->getMessage()
    );

    $_SESSION["enquiry_message"] =
        "We could not retrieve your enquiry confirmation. Please try again.";

    $_SESSION["enquiry_message_type"] = "error";

    header("Location: view.php");
    exit;
}

$unreadCount = unreadNotificationCount(
    $pdo,
    (int) $_SESSION["user_id"]
);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Enquiry Confirmation | HumanMatrix</title>

    <link rel="stylesheet" href="../assets/css/customer.css?v=20261223-3">
</head>

<body>

<header class="catalogue-header">

    <a class="catalogue-brand" href="../customer/dashboard.php" aria-label="HumanMatrix Customer Dashboard">
        <img src="../assets/images/humanmatrix-logo.png"
             alt="HumanMatrix Advanced Medical Devices"
             class="catalogue-logo">
    </a>

    <nav class="catalogue-nav">

        <a href="../customer/dashboard.php">Dashboard</a>

        <a href="../customer/product.php">Equipment</a>

        <a href="../cart/view.php">Cart</a>

        <a href="view.php">Enquiry Basket</a>

        <a href="../customer/orders.php">My Orders</a>
        <a href="../customer/my_enquiries.php">My Enquiries</a>

        <a href="../customer/notifications.php">
            Notifications
            <?= $unreadCount > 0 ? " (" . $unreadCount . ")" : "" ?>
        </a>

        <a href="../customer/profile.php">Profile</a>

        <?php
        renderLogoutForm(
            "../auth/logout.php",
            "catalogue-logout",
            "Logout"
        );
        ?>

    </nav>

</header>

<main class="catalogue-main">

    <section class="catalogue-section">

        <div class="catalogue-message" role="status">

            <h2>Thank You! Your Enquiry Has Been Received.</h2>

            <p>
                Your request has been successfully submitted to HumanMatrix.
                Our team will review the requested equipment and respond
                regarding pricing and availability.
            </p>

        </div>

        <div style="margin-top:25px;">

            <h3>Enquiry Details</h3>

            <p>
                <strong>Enquiry Reference:</strong>
                <?= e($enquiry["enquiry_number"]) ?>
            </p>

            <p>
                <strong>Account Type:</strong>
                <?= e(ucfirst($enquiry["account_type"])) ?>
            </p>

            <?php if (!empty($enquiry["facility_name"])): ?>

                <p>
                    <strong>Institution:</strong>
                    <?= e($enquiry["facility_name"]) ?>
                </p>

            <?php endif; ?>

            <p>
                <strong>Date Submitted:</strong>
                <?= e(date(
                    "d M Y, H:i",
                    strtotime($enquiry["created_at"])
                )) ?>
            </p>

            <p>
                <strong>Status:</strong>
                <?= e(ucwords(str_replace("_", " ", $enquiry["status"]))) ?>
            </p>

        </div>

        <div style="margin-top:25px;">

            <h3>Requested Equipment</h3>

            <?php if (!empty($enquiryItems)): ?>

                <div style="overflow-x:auto;">

                    <table style="width:100%;border-collapse:collapse;">

                        <thead>

                            <tr style="text-align:left;border-bottom:1px solid #ccc;">

                                <th style="padding:10px;">Product</th>

                                <th style="padding:10px;">Quantity</th>

                            </tr>

                        </thead>

                        <tbody>

                            <?php foreach ($enquiryItems as $item): ?>

                                <tr style="border-bottom:1px solid #eee;">

                                    <td style="padding:10px;">
                                        <?= e($item["product_name"]) ?>
                                    </td>

                                    <td style="padding:10px;">
                                        <?= (int) $item["quantity"] ?>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php else: ?>

                <p>No enquiry items were found.</p>

            <?php endif; ?>

        </div>

        <div style="margin-top:25px;">

            <p>
                Please retain your enquiry reference number for future
                communication with HumanMatrix.
            </p>

            <p>
                <a href="../customer/product.php">
                    <strong>Continue Browsing Equipment</strong>
                </a>
            </p>

            <p>
                <a href="../customer/dashboard.php">
                    Return to Dashboard
                </a>
            </p>

        </div>

    </section>

</main>

<footer class="catalogue-footer">

    <p>
        &copy; <?= date("Y") ?> HumanMatrix.
        Medical equipment made accessible.
    </p>

</footer>

</body>
</html>
