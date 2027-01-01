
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

    return "display:inline-block;padding:3px 10px;border-radius:12px;"
        . "font-size:0.85em;font-weight:600;color:#fff;background:"
        . $color . ";";
}

$userId = (int) $_SESSION["user_id"];

$cartCount = (!empty($_SESSION["cart"]) && is_array($_SESSION["cart"]))
    ? count($_SESSION["cart"])
    : 0;

$unreadCount = unreadNotificationCount($pdo, $userId);

$enquiries = [];
$error = false;

$perPage = 20;
$page = isset($_GET["page"]) && is_scalar($_GET["page"])
    ? max(1, (int) $_GET["page"])
    : 1;

$totalEnquiries = 0;
$totalPages = 1;

try {
    // Count all enquiries belonging to the logged-in customer.
    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM product_enquiries
        WHERE user_id = :user_id
    ");
    $countStmt->execute([":user_id" => $userId]);

    $totalEnquiries = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalEnquiries / $perPage));

    // Keep the requested page within the available range.
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    // Load only enquiries for the current page.
    $stmt = $pdo->prepare("
        SELECT
            e.id,
            e.enquiry_number,
            e.account_type,
            e.facility_name,
            e.status,
            e.created_at,
            (
                SELECT COUNT(*)
                FROM product_enquiry_items i
                WHERE i.enquiry_id = e.id
            ) AS item_count
        FROM product_enquiries e
        WHERE e.user_id = :user_id
        ORDER BY e.id DESC
        LIMIT :limit OFFSET :offset
    ");

    $stmt->bindValue(":user_id", $userId, PDO::PARAM_INT);
    $stmt->bindValue(":limit", $perPage, PDO::PARAM_INT);
    $stmt->bindValue(":offset", $offset, PDO::PARAM_INT);
    $stmt->execute();

    $enquiries = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log("HumanMatrix customer enquiries error: " . $exception->getMessage());
    $error = true;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Enquiries | HumanMatrix</title>
    <link rel="stylesheet" href="../assets/css/customer.css?v=20261223-5">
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
        <h1>My Enquiries</h1>
        <p>
            View your submitted equipment enquiries and follow their progress.
            You can review the products and quantities you requested.
        </p>
    </section>

    <section class="catalogue-section">

        <div class="catalogue-section-heading">
            <div>
                <h2>Your Submitted Enquiries</h2>
                <p>
                  <?= (int) $totalEnquiries ?>
enquir<?= $totalEnquiries === 1 ? "y" : "ies" ?>
submitted.
                </p>
            </div>
        </div>

        <?php if ($error): ?>

            <div class="catalogue-message">
                We couldn't load your enquiries. Please try again later.
            </div>

        <?php elseif (empty($enquiries)): ?>

            <div class="catalogue-message">
                <h3>No submitted enquiries yet</h3>
                <p>
                    You haven't submitted an equipment enquiry.
                    Browse our catalogue to select equipment and request
                    pricing or availability.
                </p>
                <a href="product.php">Browse equipment</a>
            </div>

        <?php else: ?>

            <div style="display:grid;gap:20px;">

                <?php foreach ($enquiries as $enquiry): ?>

                    <article style="
                        background:#fff;
                        border:1px solid #e2e8f0;
                        border-radius:10px;
                        padding:20px;
                        box-shadow:0 2px 8px rgba(0,0,0,0.04);
                    ">

                        <div style="
                            display:flex;
                            justify-content:space-between;
                            align-items:flex-start;
                            gap:12px;
                            flex-wrap:wrap;
                        ">

                            <div>
                                <h3 style="margin:0 0 8px;">
                                    <?= e($enquiry["enquiry_number"]) ?>
                                </h3>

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

                        <div style="
                            display:flex;
                            gap:25px;
                            flex-wrap:wrap;
                            margin-top:16px;
                        ">

                            <div>
                                <small style="color:#64748b;">Account type</small>
                                <p style="margin:4px 0;font-weight:600;">
                                    <?= e(ucfirst($enquiry["account_type"])) ?>
                                </p>
                            </div>

                            <div>
                                <small style="color:#64748b;">Facility</small>
                                <p style="margin:4px 0;font-weight:600;">
                                    <?= e($enquiry["facility_name"] ?: "Individual customer") ?>
                                </p>
                            </div>

                            <div>
                                <small style="color:#64748b;">Products requested</small>
                                <p style="margin:4px 0;font-weight:600;">
                                    <?= (int) $enquiry["item_count"] ?>
                                </p>
                            </div>

                        </div>

                        <div style="
                            margin-top:15px;
                            padding-top:14px;
                            border-top:1px solid #edf0f3;
                        ">
                            <a href="my_enquiry_details.php?id=<?= (int) $enquiry["id"] ?>"
                               style="font-weight:600;">
                                View enquiry details &rarr;
                            </a>
                        </div>

                    </article>

                <?php endforeach; ?>

            </div>

        <?php endif; ?>
                  <?php if (!$error && $totalPages > 1): ?>
              <div style="
                  display:flex;
                  justify-content:space-between;
                  align-items:center;
                  gap:12px;
                  flex-wrap:wrap;
                  margin-top:24px;
              ">
                  <span>
                      Showing <?= (int) (($page - 1) * $perPage + 1) ?>
                      –
                      <?= (int) min($page * $perPage, $totalEnquiries) ?>
                      of <?= (int) $totalEnquiries ?> enquiries
                  </span>

                  <div style="display:flex;gap:12px;align-items:center;">
                      <?php if ($page > 1): ?>
                          <a href="my_enquiries.php?page=<?= $page - 1 ?>">
                              &laquo; Previous
                          </a>
                      <?php endif; ?>

                      <span>
                          Page <?= (int) $page ?> of <?= (int) $totalPages ?>
                      </span>

                      <?php if ($page < $totalPages): ?>
                          <a href="my_enquiries.php?page=<?= $page + 1 ?>">
                              Next &raquo;
                          </a>
                      <?php endif; ?>
                  </div>
              </div>
          <?php endif; ?>

        <p style="margin-top:24px;">
            <a href="product.php">Continue browsing equipment</a>
        </p>

    </section>

</main>

<footer class="catalogue-footer">
    <p>&copy; <?= date("Y") ?> HumanMatrix. Medical equipment made accessible.</p>
</footer>

</body>
</html>
