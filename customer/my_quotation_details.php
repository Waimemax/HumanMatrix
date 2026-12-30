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

function quotationDetailsEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

function quotationDetailsStatusStyle(string $status): string
{
    $colors = [
        "sent" => "#1d4ed8",
        "accepted" => "#15803d",
        "declined" => "#b91c1c",
        "expired" => "#b45309",
        "cancelled" => "#475569"
    ];

    $color = $colors[$status] ?? "#475569";

    return "display:inline-block;padding:5px 12px;border-radius:12px;"
        . "font-size:0.85em;font-weight:600;color:#fff;background:"
        . $color . ";";
}

$userId = (int) $_SESSION["user_id"];
$quotationId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$quotationId || $quotationId < 1) {
    http_response_code(404);
    exit("Quotation not found.");
}

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$cartCount = (!empty($_SESSION["cart"]) && is_array($_SESSION["cart"]))
    ? count($_SESSION["cart"])
    : 0;

$unreadCount = unreadNotificationCount($pdo, $userId);

$error = false;
$quotation = null;
$items = [];

try {
    $stmt = $pdo->prepare("
        SELECT
            q.*,
            e.enquiry_number,
            e.created_at AS enquiry_date
        FROM quotations q
        INNER JOIN product_enquiries e ON e.id = q.enquiry_id
        WHERE q.id = :quotation_id
          AND e.user_id = :user_id
        LIMIT 1
    ");

    $stmt->execute([
        ":quotation_id" => $quotationId,
        ":user_id" => $userId
    ]);

    $quotation = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$quotation) {
        http_response_code(404);
        exit("Quotation not found.");
    }

    $itemStmt = $pdo->prepare("
        SELECT
            product_name,
            description,
            specifications,
            quantity,
            unit_price,
            line_total
        FROM quotation_items
        WHERE quotation_id = :quotation_id
        ORDER BY id ASC
    ");

    $itemStmt->execute([":quotation_id" => $quotationId]);
    $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log("HumanMatrix customer quotation details error: " . $exception->getMessage());
    $error = true;
}

$canRespond = (
    $quotation
    && $quotation["status"] === "sent"
    && $quotation["valid_until"] >= date("Y-m-d")
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quotation Details | HumanMatrix</title>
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
        <h1>Quotation Details</h1>
        <p>Review your quotation, equipment details, pricing and terms.</p>
    </section>

    <section class="catalogue-section">

        <?php if ($error): ?>

            <div class="catalogue-message">
                We couldn't load this quotation. Please try again later.
            </div>

        <?php else: ?>

            <?php if (isset($_GET["response"]) && $_GET["response"] === "success"): ?>
                <div class="catalogue-message">
                    Your response has been recorded successfully.
                </div>
            <?php elseif (isset($_GET["response"]) && $_GET["response"] === "unavailable"): ?>
                <div class="catalogue-message">
                    This quotation can no longer receive a response. Please contact HumanMatrix.
                </div>
            <?php elseif (isset($_GET["response"]) && $_GET["response"] === "error"): ?>
                <div class="catalogue-message">
                    We could not process your response. Please try again.
                </div>
            <?php endif; ?>

            <article style="
                background:#fff;
                border:1px solid #e2e8f0;
                border-radius:10px;
                padding:22px;
                margin-bottom:20px;
            ">
                <div style="
                    display:flex;
                    justify-content:space-between;
                    align-items:flex-start;
                    gap:15px;
                    flex-wrap:wrap;
                ">
                    <div>
                        <small style="color:#64748b;">Quotation reference</small>
                        <h2 style="margin:5px 0 10px;">
                            <?= quotationDetailsEscape($quotation["quotation_number"]) ?>
                        </h2>
                        <p style="margin:0;color:#64748b;">
                            Related enquiry:
                            <?= quotationDetailsEscape($quotation["enquiry_number"]) ?>
                        </p>
                    </div>

                    <span style="<?= quotationDetailsEscape(
                        quotationDetailsStatusStyle($quotation["status"])
                    ) ?>">
                        <?= quotationDetailsEscape(
                            ucfirst(str_replace("_", " ", $quotation["status"]))
                        ) ?>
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
                        <p style="font-weight:600;">
                            <?= quotationDetailsEscape($quotation["contact_name"]) ?>
                        </p>
                    </div>

                    <div>
                        <small style="color:#64748b;">Email address</small>
                        <p style="font-weight:600;">
                            <?= quotationDetailsEscape($quotation["contact_email"]) ?>
                        </p>
                    </div>

                    <div>
                        <small style="color:#64748b;">Phone number</small>
                        <p style="font-weight:600;">
                            <?= quotationDetailsEscape($quotation["contact_phone"]) ?>
                        </p>
                    </div>

                    <div>
                        <small style="color:#64748b;">Facility</small>
                        <p style="font-weight:600;">
                            <?= quotationDetailsEscape(
                                $quotation["facility_name"] ?: "Individual customer"
                            ) ?>
                        </p>
                    </div>

                    <div>
                        <small style="color:#64748b;">Issue date</small>
                        <p style="font-weight:600;">
                            <?= quotationDetailsEscape(date(
                                "d M Y",
                                strtotime($quotation["issue_date"])
                            )) ?>
                        </p>
                    </div>

                    <div>
                        <small style="color:#64748b;">Valid until</small>
                        <p style="font-weight:600;">
                            <?= quotationDetailsEscape(date(
                                "d M Y",
                                strtotime($quotation["valid_until"])
                            )) ?>
                        </p>
                    </div>
                </div>
            </article>

            <article style="
                background:#fff;
                border:1px solid #e2e8f0;
                border-radius:10px;
                padding:22px;
                margin-bottom:20px;
            ">
                <h2>Quoted equipment</h2>

                <?php if (empty($items)): ?>

                    <p>No quotation items were found.</p>

                <?php else: ?>

                    <div style="overflow-x:auto;">
                        <table style="width:100%;border-collapse:collapse;">
                            <thead>
                                <tr style="text-align:left;border-bottom:1px solid #e2e8f0;">
                                    <th style="padding:12px 8px;">Equipment</th>
                                    <th style="padding:12px 8px;">Quantity</th>
                                    <th style="padding:12px 8px;">Unit price</th>
                                    <th style="padding:12px 8px;">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $item): ?>
                                    <tr style="border-bottom:1px solid #edf0f3;">
                                        <td style="padding:12px 8px;">
                                            <strong><?= quotationDetailsEscape($item["product_name"]) ?></strong>

                                            <?php if (!empty($item["description"])): ?>
                                                <p style="margin:5px 0;color:#64748b;">
                                                    <?= quotationDetailsEscape($item["description"]) ?>
                                                </p>
                                            <?php endif; ?>

                                            <?php if (!empty($item["specifications"])): ?>
                                                <p style="margin:5px 0;white-space:pre-wrap;color:#64748b;">
                                                    <?= quotationDetailsEscape($item["specifications"]) ?>
                                                </p>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding:12px 8px;">
                                            <?= (int) $item["quantity"] ?>
                                        </td>
                                        <td style="padding:12px 8px;">
                                            <?= quotationDetailsEscape($quotation["currency"]) ?>
                                            <?= number_format((float) $item["unit_price"], 2) ?>
                                        </td>
                                        <td style="padding:12px 8px;">
                                            <?= quotationDetailsEscape($quotation["currency"]) ?>
                                            <?= number_format((float) $item["line_total"], 2) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                <?php endif; ?>

                <div style="
                    max-width:360px;
                    margin:20px 0 0 auto;
                    border-top:1px solid #e2e8f0;
                    padding-top:12px;
                ">
                    <p>Subtotal:
                        <strong style="float:right;">
                            <?= quotationDetailsEscape($quotation["currency"]) ?>
                            <?= number_format((float) $quotation["subtotal"], 2) ?>
                        </strong>
                    </p>
                    <p>Discount:
                        <strong style="float:right;">
                            <?= quotationDetailsEscape($quotation["currency"]) ?>
                            <?= number_format((float) $quotation["discount_amount"], 2) ?>
                        </strong>
                    </p>
                    <p>Delivery charge:
                        <strong style="float:right;">
                            <?= quotationDetailsEscape($quotation["currency"]) ?>
                            <?= number_format((float) $quotation["delivery_charge"], 2) ?>
                        </strong>
                    </p>
                    <p>Tax:
                        <strong style="float:right;">
                            <?= quotationDetailsEscape($quotation["currency"]) ?>
                            <?= number_format((float) $quotation["tax_amount"], 2) ?>
                        </strong>
                    </p>
                    <hr>
                    <h3>
                        Quotation total
                        <span style="float:right;">
                            <?= quotationDetailsEscape($quotation["currency"]) ?>
                            <?= number_format((float) $quotation["total_amount"], 2) ?>
                        </span>
                    </h3>
                </div>
            </article>

            <?php if (!empty($quotation["terms_and_conditions"])): ?>
                <article style="
                    background:#fff;
                    border:1px solid #e2e8f0;
                    border-radius:10px;
                    padding:22px;
                    margin-bottom:20px;
                ">
                    <h2>Terms and conditions</h2>
                    <p style="white-space:pre-wrap;">
                        <?= quotationDetailsEscape($quotation["terms_and_conditions"]) ?>
                    </p>
                </article>
            <?php endif; ?>

            <?php if (!empty($quotation["customer_response"])): ?>
                <article style="
                    background:#fff;
                    border:1px solid #e2e8f0;
                    border-radius:10px;
                    padding:22px;
                    margin-bottom:20px;
                ">
                    <h3>Your response</h3>
                    <p><?= quotationDetailsEscape($quotation["customer_response"]) ?></p>
                    <?php if (!empty($quotation["responded_at"])): ?>
                        <small style="color:#64748b;">
                            Responded on:
                            <?= quotationDetailsEscape(date(
                                "d M Y, H:i",
                                strtotime($quotation["responded_at"])
                            )) ?>
                        </small>
                    <?php endif; ?>
                </article>
            <?php endif; ?>

            <?php if ($canRespond): ?>
                <article style="
                    background:#fff;
                    border:1px solid #e2e8f0;
                    border-radius:10px;
                    padding:22px;
                    margin-bottom:20px;
                ">
                    <h2>Respond to this quotation</h2>
                    <p>
                        Please review the quotation carefully before choosing
                        whether to accept or decline it.
                    </p>

                    <form method="POST" action="quotation_response.php"
                          onsubmit="return confirm('Are you sure you want to submit this quotation response?');">
                        <input type="hidden" name="csrf_token"
                               value="<?= quotationDetailsEscape($_SESSION["csrf_token"]) ?>">
                        <input type="hidden" name="quotation_id"
                               value="<?= (int) $quotation["id"] ?>">

                        <button type="submit" name="response" value="accepted"
                                style="background:#2B723A;color:#fff;border:0;padding:11px 20px;border-radius:6px;cursor:pointer;margin-right:8px;">
                            Accept Quotation
                        </button>

                        <button type="submit" name="response" value="declined"
                                style="background:#BA1818;color:#fff;border:0;padding:11px 20px;border-radius:6px;cursor:pointer;">
                            Decline Quotation
                        </button>
                    </form>
                </article>
            <?php elseif ($quotation["status"] === "sent" && $quotation["valid_until"] < date("Y-m-d")): ?>
                <div class="catalogue-message">
                    This quotation has passed its validity date. Please contact HumanMatrix for an updated quotation.
                </div>
            <?php endif; ?>

        <?php endif; ?>

        <p style="margin-top:24px;">
            <a href="my_quotations.php">&larr; Back to My Quotations</a>
        </p>

    </section>
</main>

<footer class="catalogue-footer">
    <p>&copy; <?= date("Y") ?> HumanMatrix. Medical equipment made accessible.</p>
</footer>

</body>
</html>
