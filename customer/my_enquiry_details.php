
<?php
require_once __DIR__ . "/../includes/session.php";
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
require_once __DIR__ . "/../includes/logout_form.php";
require_once __DIR__ . "/../includes/notifications.php";

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

function enquiryStatusLabel(string $status): string
{
    return ucfirst(str_replace("_", " ", $status));
}

function enquiryStatusStyle(string $status): string
{
    $colors = [
        "pending" => "#b45309",
        "under_review" => "#1d4ed8",
        "quotation_prepared" => "#0e7490",
        "completed" => "#15803d",
        "cancelled" => "#b91c1c"
    ];

    $color = $colors[$status] ?? "#475569";

    return "display:inline-block;padding:4px 11px;border-radius:12px;"
        . "font-size:0.85em;font-weight:600;color:#fff;background:"
        . $color . ";";
}

$userId = (int) $_SESSION["user_id"];
$enquiryId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$enquiryId || $enquiryId < 1) {
    http_response_code(404);
    exit("Enquiry not found.");
}

$cartCount = (!empty($_SESSION["cart"]) && is_array($_SESSION["cart"]))
    ? count($_SESSION["cart"])
    : 0;

$unreadCount = unreadNotificationCount($pdo, $userId);

$enquiry = null;
$items = [];

try {
    // Only allow the logged-in customer to access their own enquiry.
    $stmt = $pdo->prepare("
        SELECT
            id,
            enquiry_number,
            account_type,
            facility_name,
            contact_name,
            contact_email,
            contact_phone,
            notes,
            status,
            created_at,
            updated_at
        FROM product_enquiries
        WHERE id = :id
          AND user_id = :user_id
        LIMIT 1
    ");

    $stmt->execute([
        ":id" => $enquiryId,
        ":user_id" => $userId
    ]);

    $enquiry = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$enquiry) {
        http_response_code(404);
        exit("Enquiry not found.");
    }

    $itemStmt = $pdo->prepare("
        SELECT
            product_name,
            quantity,
            specifications
        FROM product_enquiry_items
        WHERE enquiry_id = :enquiry_id
        ORDER BY id ASC
    ");

    $itemStmt->execute([":enquiry_id" => $enquiryId]);
    $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log("HumanMatrix enquiry details error: " . $exception->getMessage());
    http_response_code(500);
    exit("Unable to load enquiry details. Please try again later.");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enquiry Details | HumanMatrix</title>
    <link rel="stylesheet" href="../assets/css/customer.css?v=20261223-6">
</head>
<body>

<header class="catalogue-header">

    <a class="catalogue-brand" href="dashboard.php" aria-label="HumanMatrix Customer Dashboard">
        <img src="../assets/images/humanmatrix-logo.png"
             alt="HumanMatrix Advanced Medical Devices"
             class="catalogue-logo">
    </a>

    <nav class="catalogue-nav">
        <a href="dashboard.php">Dashboard</a>
        <a href="product.php">Equipment</a>
        <a href="../cart/view.php">
            Cart<?= $cartCount > 0 ? " (" . $cartCount . ")" : "" ?>
        </a>
        <a class="active" href="my_enquiries.php">My Enquiries</a>
        <a href="my_quotations.php">My Quotations</a>
        <a href="../enquiry/view.php">Enquiry Basket</a>
        <a href="orders.php">My Orders</a>
        <a href="notifications.php">
            Notifications<?= $unreadCount > 0 ? " (" . $unreadCount . ")" : "" ?>
        </a>
        <a href="profile.php">Profile</a>

        <?php renderLogoutForm("../auth/logout.php", "catalogue-logout"); ?>
    </nav>

</header>

<main class="catalogue-main">

    <section class="catalogue-hero">
        <p class="catalogue-eyebrow">CUSTOMER ACCOUNT</p>
        <h1>Enquiry Details</h1>
        <p>
            Review the equipment and information submitted in your enquiry.
        </p>
    </section>

    <section class="catalogue-section">

        <div style="
            background:#fff;
            border:1px solid #e2e8f0;
            border-radius:10px;
            padding:22px;
            margin-bottom:22px;
        ">

            <div style="
                display:flex;
                justify-content:space-between;
                align-items:flex-start;
                gap:15px;
                flex-wrap:wrap;
            ">
                <div>
                    <small style="color:#64748b;">Enquiry reference</small>
                    <h2 style="margin:5px 0 10px;">
                        <?= e($enquiry["enquiry_number"]) ?>
                    </h2>
                    <p style="margin:0;color:#64748b;">
                        Submitted:
                        <?= e(date(
                            "d M Y, H:i",
                            strtotime($enquiry["created_at"])
                        )) ?>
                    </p>
                </div>

                <span style="<?= e(enquiryStatusStyle($enquiry["status"])) ?>">
                    <?= e(enquiryStatusLabel($enquiry["status"])) ?>
                </span>
            </div>

            <hr style="border:0;border-top:1px solid #edf0f3;margin:20px 0;">

            <h3>Customer information</h3>

            <div style="
                display:grid;
                grid-template-columns:repeat(auto-fit,minmax(200px,1fr));
                gap:18px;
            ">
                <div>
                    <small style="color:#64748b;">Contact name</small>
                    <p style="margin:5px 0;font-weight:600;">
                        <?= e($enquiry["contact_name"]) ?>
                    </p>
                </div>

                <div>
                    <small style="color:#64748b;">Email address</small>
                    <p style="margin:5px 0;font-weight:600;">
                        <?= e($enquiry["contact_email"]) ?>
                    </p>
                </div>

                <div>
                    <small style="color:#64748b;">Phone number</small>
                    <p style="margin:5px 0;font-weight:600;">
                        <?= e($enquiry["contact_phone"]) ?>
                    </p>
                </div>

                <div>
                    <small style="color:#64748b;">Account type</small>
                    <p style="margin:5px 0;font-weight:600;">
                        <?= e(ucfirst($enquiry["account_type"])) ?>
                    </p>
                </div>

                <div>
                    <small style="color:#64748b;">Facility</small>
                    <p style="margin:5px 0;font-weight:600;">
                        <?= e($enquiry["facility_name"] ?: "Individual customer") ?>
                    </p>
                </div>
            </div>

            <?php if (!empty($enquiry["notes"])): ?>
                <div style="
                    margin-top:20px;
                    padding:15px;
                    background:#f8fafc;
                    border-radius:8px;
                ">
                    <h3 style="margin-top:0;">Additional notes</h3>
                    <p style="margin-bottom:0;white-space:pre-wrap;"><?= e($enquiry["notes"]) ?></p>
                </div>
            <?php endif; ?>

        </div>

        <div style="
            background:#fff;
            border:1px solid #e2e8f0;
            border-radius:10px;
            padding:22px;
        ">
            <h2>Requested equipment</h2>

            <?php if (empty($items)): ?>

                <p>No product details were found for this enquiry.</p>

            <?php else: ?>

                <div style="display:grid;gap:18px;">

                    <?php foreach ($items as $index => $item): ?>

                        <article style="
                            padding:16px;
                            border:1px solid #edf0f3;
                            border-radius:8px;
                        ">
                            <h3 style="margin-top:0;">
                                <?= ($index + 1) ?>.
                                <?= e($item["product_name"]) ?>
                            </h3>

                            <p>
                                <strong>Quantity requested:</strong>
                                <?= (int) $item["quantity"] ?>
                            </p>

                            <?php if (!empty($item["specifications"])): ?>
                                <div>
                                    <strong>Specifications:</strong>
                                    <p style="white-space:pre-wrap;margin-bottom:0;">
                                        <?= e($item["specifications"]) ?>
                                    </p>
                                </div>
                            <?php endif; ?>
                        </article>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>
        </div>

        <p style="margin-top:24px;">
            <a href="my_enquiries.php">&larr; Back to My Enquiries</a>
        </p>

    </section>

</main>

<footer class="catalogue-footer">
    <p>&copy; <?= date("Y") ?> HumanMatrix. Medical equipment made accessible.</p>
</footer>

</body>
</html>
