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

function quotationCustomerEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

function customerQuotationStatusStyle(string $status): string
{
    $colors = [
        "sent" => "#1d4ed8",
        "accepted" => "#15803d",
        "declined" => "#b91c1c",
        "expired" => "#b45309",
        "cancelled" => "#475569"
    ];

    $color = $colors[$status] ?? "#475569";

    return "display:inline-block;padding:4px 11px;border-radius:12px;"
        . "font-size:0.85em;font-weight:600;color:#fff;background:"
        . $color . ";";
}

$userId = (int) $_SESSION["user_id"];

$cartCount = (!empty($_SESSION["cart"]) && is_array($_SESSION["cart"]))
    ? count($_SESSION["cart"])
    : 0;

$unreadCount = unreadNotificationCount($pdo, $userId);

$quotations = [];
$error = false;

$perPage = 20;
$page = isset($_GET["page"]) && is_scalar($_GET["page"])
    ? max(1, (int) $_GET["page"])
    : 1;

$totalQuotations = 0;
$totalPages = 1;
try {
    // Count quotations belonging to the logged-in customer.
    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM quotations q
        INNER JOIN product_enquiries e ON e.id = q.enquiry_id
        WHERE e.user_id = :user_id
          AND q.status <> 'draft'
    ");
    $countStmt->execute([":user_id" => $userId]);

    $totalQuotations = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalQuotations / $perPage));

    // Keep the requested page within the available range.
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    // Retrieve only quotations for the current page.
    $stmt = $pdo->prepare("
        SELECT
            q.id,
            q.quotation_number,
            q.issue_date,
            q.valid_until,
            q.total_amount,
            q.currency,
            q.status,
            q.sent_at,
            e.enquiry_number,
            q.facility_name
        FROM quotations q
        INNER JOIN product_enquiries e ON e.id = q.enquiry_id
        WHERE e.user_id = :user_id
          AND q.status <> 'draft'
        ORDER BY q.id DESC
        LIMIT :limit OFFSET :offset
    ");

    $stmt->bindValue(":user_id", $userId, PDO::PARAM_INT);
    $stmt->bindValue(":limit", $perPage, PDO::PARAM_INT);
    $stmt->bindValue(":offset", $offset, PDO::PARAM_INT);
    $stmt->execute();

    $quotations = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log("HumanMatrix customer quotations error: " . $exception->getMessage());
    $error = true;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Quotations | HumanMatrix</title>
    <link rel="stylesheet" href="../assets/css/customer.css?v=20261223-6">
</head>
<body>

<header class="catalogue-header">

    <a class="catalogue-brand" href="dashboard.php"
       aria-label="HumanMatrix Customer Dashboard">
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
        <a href="my_enquiries.php">My Enquiries</a>
        <a class="active" href="my_quotations.php">My Quotations</a>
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
        <h1>My Quotations</h1>
        <p>
            View quotations prepared for your equipment enquiries,
            review their status and respond to quotations sent by HumanMatrix.
        </p>
    </section>

    <section class="catalogue-section">

        <div class="catalogue-section-heading">
            <div>
                <h2>Your Quotations</h2>
                <p>
                    <?= (int) $totalQuotations ?>
quotation<?= $totalQuotations === 1 ? "" : "s" ?>
available.
                </p>
            </div>
        </div>

        <?php if ($error): ?>

            <div class="catalogue-message">
                We couldn't load your quotations. Please try again later.
            </div>

        <?php elseif (empty($quotations)): ?>

            <div class="catalogue-message">
                <h3>No quotations available yet</h3>
                <p>
                    Quotations prepared for your submitted equipment enquiries
                    will appear here once HumanMatrix sends them to you.
                </p>
                <a href="my_enquiries.php">View my enquiries</a>
            </div>

        <?php else: ?>

            <div style="display:grid;gap:20px;">

                <?php foreach ($quotations as $quotation): ?>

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
                                    <?= quotationCustomerEscape($quotation["quotation_number"]) ?>
                                </h3>

                                <p style="margin:0;color:#64748b;">
                                    Enquiry:
                                    <?= quotationCustomerEscape($quotation["enquiry_number"]) ?>
                                </p>
                            </div>

                            <span style="<?= quotationCustomerEscape(
                                customerQuotationStatusStyle($quotation["status"])
                            ) ?>">
                                <?= quotationCustomerEscape(
                                    ucfirst(str_replace("_", " ", $quotation["status"]))
                                ) ?>
                            </span>

                        </div>

                        <div style="
                            display:flex;
                            gap:25px;
                            flex-wrap:wrap;
                            margin-top:16px;
                        ">

                            <div>
                                <small style="color:#64748b;">Quotation total</small>
                                <p style="margin:4px 0;font-weight:600;">
                                    <?= quotationCustomerEscape($quotation["currency"]) ?>
                                    <?= number_format((float) $quotation["total_amount"], 2) ?>
                                </p>
                            </div>

                            <div>
                                <small style="color:#64748b;">Issue date</small>
                                <p style="margin:4px 0;font-weight:600;">
                                    <?= quotationCustomerEscape(date(
                                        "d M Y",
                                        strtotime($quotation["issue_date"])
                                    )) ?>
                                </p>
                            </div>

                            <div>
                                <small style="color:#64748b;">Valid until</small>
                                <p style="margin:4px 0;font-weight:600;">
                                    <?= quotationCustomerEscape(date(
                                        "d M Y",
                                        strtotime($quotation["valid_until"])
                                    )) ?>
                                </p>
                            </div>

                            <div>
                                <small style="color:#64748b;">Facility</small>
                                <p style="margin:4px 0;font-weight:600;">
                                    <?= quotationCustomerEscape(
                                        $quotation["facility_name"] ?: "Individual customer"
                                    ) ?>
                                </p>
                            </div>

                        </div>

                        <div style="
                            margin-top:15px;
                            padding-top:14px;
                            border-top:1px solid #edf0f3;
                        ">
                            <a href="my_quotation_details.php?id=<?= (int) $quotation["id"] ?>"
                               style="font-weight:600;">
                                View quotation details &rarr;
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
                      <?= (int) min($page * $perPage, $totalQuotations) ?>
                      of <?= (int) $totalQuotations ?> quotations
                  </span>

                  <div style="display:flex;gap:12px;align-items:center;">
                      <?php if ($page > 1): ?>
                          <a href="my_quotations.php?page=<?= $page - 1 ?>">
                              &laquo; Previous
                          </a>
                      <?php endif; ?>

                      <span>
                          Page <?= (int) $page ?> of <?= (int) $totalPages ?>
                      </span>

                      <?php if ($page < $totalPages): ?>
                          <a href="my_quotations.php?page=<?= $page + 1 ?>">
                              Next &raquo;
                          </a>
                      <?php endif; ?>
                  </div>
              </div>
          <?php endif; ?>

        <p style="margin-top:24px;">
            <a href="my_enquiries.php">View my enquiries</a>
        </p>

    </section>

</main>

</body>
</html>
