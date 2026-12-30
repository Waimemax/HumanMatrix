<?php
require_once __DIR__ . "/../includes/session.php";
require_once __DIR__ . "/../includes/auth_guard.php";
humanMatrixValidateSession("../auth/login.php");

if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role"] ?? "") !== "admin") {
    header("Location: ../customer/dashboard.php");
    exit;
}

require_once __DIR__ . "/../config/database.php";

function quotationViewEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

function quotationViewStatusStyle(string $status): string
{
    $colors = [
        "draft" => "#64748b",
        "sent" => "#1d4ed8",
        "accepted" => "#15803d",
        "declined" => "#b91c1c",
        "expired" => "#b45309",
        "cancelled" => "#475569"
    ];

    $color = $colors[$status] ?? "#475569";

    return "display:inline-block;padding:4px 11px;border-radius:12px;"
        . "font-size:0.85em;font-weight:600;color:#fff;background:" . $color . ";";
}

$quotationId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$quotationId || $quotationId < 1) {
    header("Location: quotations.php");
    exit;
}

$quotation = null;
$items = [];
$error = "";
$existingOrder = null;

try {
    $stmt = $pdo->prepare("
        SELECT
            q.*,
            e.enquiry_number,
            u.full_name AS prepared_by
        FROM quotations q
        INNER JOIN product_enquiries e ON e.id = q.enquiry_id
        INNER JOIN users u ON u.id = q.created_by
        WHERE q.id = :id
        LIMIT 1
    ");

    $stmt->execute([":id" => $quotationId]);
    $quotation = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$quotation) {
        header("Location: quotations.php");
        exit;
    }

    $orderStmt = $pdo->prepare("
        SELECT id, order_number
        FROM orders
        WHERE quotation_id = :quotation_id
        LIMIT 1
    ");
    $orderStmt->execute([":quotation_id" => $quotationId]);
    $existingOrder = $orderStmt->fetch(PDO::FETCH_ASSOC);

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
    error_log("Admin quotation view error: " . $exception->getMessage());
    $error = "Quotation details could not be loaded.";
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quotation Details - HumanMatrix</title>
    <link rel="stylesheet" href="../assets/css/admin.css">
</head>
<body>

<div class="admin-layout">

    <?php require_once __DIR__ . "/../includes/admin_nav.php"; ?>

    <main class="admin-main">

        <header class="admin-header">
            <h1>Quotation Details</h1>
            <p>Review quotation information and pricing before customer communication.</p>
        </header>

        <p>
            <a href="quotations.php">&larr; Back to Quotations</a>
        </p>

        <?php if ($error !== ""): ?>

            <p class="notice error"><?= quotationViewEscape($error) ?></p>

        <?php elseif ($quotation): ?>

            <section class="product-list-section">

                <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
                    <h2>
                        <?= quotationViewEscape($quotation["quotation_number"]) ?>
                    </h2>

                    <span style="<?= quotationViewEscape(
                        quotationViewStatusStyle($quotation["status"])
                    ) ?>">
                        <?= quotationViewEscape(
                            ucfirst(str_replace("_", " ", $quotation["status"]))
                        ) ?>
                    </span>
                </div>

                <table class="product-table">
                    <tbody>
                        <tr>
                            <th>Quotation Reference</th>
                            <td><?= quotationViewEscape($quotation["quotation_number"]) ?></td>
                        </tr>
                        <tr>
                            <th>Related Enquiry</th>
                            <td><?= quotationViewEscape($quotation["enquiry_number"]) ?></td>
                        </tr>
                        <tr>
                            <th>Prepared By</th>
                            <td><?= quotationViewEscape($quotation["prepared_by"]) ?></td>
                        </tr>
                        <tr>
                            <th>Issue Date</th>
                            <td><?= quotationViewEscape(date("d M Y", strtotime($quotation["issue_date"]))) ?></td>
                        </tr>
                        <tr>
                            <th>Valid Until</th>
                            <td><?= quotationViewEscape(date("d M Y", strtotime($quotation["valid_until"]))) ?></td>
                        </tr>
                        <tr>
                            <th>Customer Account</th>
                            <td><?= quotationViewEscape(ucfirst($quotation["account_type"])) ?></td>
                        </tr>
                    </tbody>
                </table>

            </section>

            <section class="product-list-section">

                <h2>Customer Information</h2>

                <table class="product-table">
                    <tbody>
                        <tr>
                            <th>Customer / Contact Name</th>
                            <td><?= quotationViewEscape($quotation["contact_name"]) ?></td>
                        </tr>
                        <tr>
                            <th>Facility</th>
                            <td><?= quotationViewEscape($quotation["facility_name"] ?: "Individual customer") ?></td>
                        </tr>
                        <tr>
                            <th>Email</th>
                            <td><?= quotationViewEscape($quotation["contact_email"]) ?></td>
                        </tr>
                        <tr>
                            <th>Phone</th>
                            <td><?= quotationViewEscape($quotation["contact_phone"]) ?></td>
                        </tr>
                    </tbody>
                </table>

            </section>

            <section class="product-list-section">

                <h2>Quoted Equipment</h2>

                <?php if (empty($items)): ?>

                    <p>No quotation items were found.</p>

                <?php else: ?>

                    <div class="table-wrapper">
                        <table class="product-table">
                            <thead>
                                <tr>
                                    <th>Equipment</th>
                                    <th>Quantity</th>
                                    <th>Unit Price (KES)</th>
                                    <th>Line Total (KES)</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php foreach ($items as $item): ?>
                                    <tr>
                                        <td>
                                            <strong><?= quotationViewEscape($item["product_name"]) ?></strong>

                                            <?php if (!empty($item["description"])): ?>
                                                <br>
                                                <small><?= nl2br(quotationViewEscape($item["description"])) ?></small>
                                            <?php endif; ?>

                                            <?php if (!empty($item["specifications"])): ?>
                                                <br>
                                                <small>
                                                    <?= nl2br(quotationViewEscape($item["specifications"])) ?>
                                                </small>
                                            <?php endif; ?>
                                        </td>

                                        <td><?= (int) $item["quantity"] ?></td>

                                        <td><?= number_format((float) $item["unit_price"], 2) ?></td>

                                        <td><?= number_format((float) $item["line_total"], 2) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                <?php endif; ?>

            </section>

            <section class="product-list-section">

                <h2>Quotation Summary</h2>

                <table class="product-table">
                    <tbody>
                        <tr>
                            <th>Subtotal</th>
                            <td>
                                <?= quotationViewEscape($quotation["currency"]) ?>
                                <?= number_format((float) $quotation["subtotal"], 2) ?>
                            </td>
                        </tr>
                        <tr>
                            <th>Discount</th>
                            <td>
                                <?= quotationViewEscape($quotation["currency"]) ?>
                                <?= number_format((float) $quotation["discount_amount"], 2) ?>
                            </td>
                        </tr>
                        <tr>
                            <th>Delivery Charge</th>
                            <td>
                                <?= quotationViewEscape($quotation["currency"]) ?>
                                <?= number_format((float) $quotation["delivery_charge"], 2) ?>
                            </td>
                        </tr>
                        <tr>
                            <th>Tax</th>
                            <td>
                                <?= quotationViewEscape($quotation["currency"]) ?>
                                <?= number_format((float) $quotation["tax_amount"], 2) ?>
                            </td>
                        </tr>
                        <tr>
                            <th><strong>Grand Total</strong></th>
                            <td>
                                <strong>
                                    <?= quotationViewEscape($quotation["currency"]) ?>
                                    <?= number_format((float) $quotation["total_amount"], 2) ?>
                                </strong>
                            </td>
                        </tr>
                    </tbody>
                </table>

            </section>

            <section class="product-list-section">

                <h2>Terms and Conditions</h2>

                <p>
                    <?= !empty($quotation["terms_and_conditions"])
                        ? nl2br(quotationViewEscape($quotation["terms_and_conditions"]))
                        : "No terms and conditions were recorded." ?>
                </p>

            </section>

            <?php if (!empty($quotation["customer_response"])): ?>
                <section class="product-list-section">
                    <h2>Customer Response</h2>
                    <p><?= nl2br(quotationViewEscape($quotation["customer_response"])) ?></p>
                    <?php if (!empty($quotation["responded_at"])): ?>
                        <small>
                            Responded on:
                            <?= quotationViewEscape(date(
                                "d M Y, H:i",
                                strtotime($quotation["responded_at"])
                            )) ?>
                        </small>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <section class="product-list-section">
                <h2>Quotation Actions</h2>
<?php if (isset($_GET["updated"]) && $_GET["updated"] === "1"): ?>
    <p class="success-message">
        Draft quotation updated successfully.
    </p>
<?php endif; ?>

<?php if (isset($_GET["sent"]) && $_GET["sent"] === "1"): ?>
    <p class="success-message">
        Quotation successfully sent to the customer.
    </p>
<?php endif; ?>

<?php if (!empty($_GET["send_error"])): ?>
    <p class="error-message">
        <?= quotationViewEscape($_GET["send_error"]) ?>
    </p>
<?php endif; ?>

                <p>
                    <?php if ($quotation["status"] === "draft"): ?>
                        This quotation is saved as a draft. It has not yet been sent to the customer.
                    <?php elseif ($quotation["status"] === "sent"): ?>
                        This quotation has been marked as sent.
                    <?php else: ?>
                        Current quotation status:
                        <?= quotationViewEscape(
                            ucfirst(str_replace("_", " ", $quotation["status"]))
                        ) ?>
                    <?php endif; ?>
                </p>

                <?php if ($quotation["status"] === "accepted" && !$existingOrder): ?>
                    <a href="quotation_convert.php?id=<?= (int)$quotationId ?>"
                       class="primary-button"
                       style="display:inline-block;text-decoration:none;background:#2B723A;margin-right:10px;">
                        Create Order
                    </a>
                <?php elseif ($existingOrder): ?>
                    <a href="order_view.php?id=<?= (int)$existingOrder["id"] ?>"
                       class="primary-button"
                       style="display:inline-block;text-decoration:none;background:#2B723A;margin-right:10px;">
                        View Order (<?= quotationViewEscape($existingOrder["order_number"]) ?>)
                    </a>
                <?php endif; ?>

                <?php if ($quotation["status"] === "draft"): ?>
    <a href="quotation_edit.php?id=<?= (int)$quotationId ?>"
       class="primary-button"
       style="display:inline-block;text-decoration:none;margin-right:10px;">
        Edit Draft
    </a>
<?php endif; ?>

<?php if ($quotation["status"] === "draft"): ?>
    <form method="POST"
          action="quotation_send.php"
          style="display:inline-block;margin:10px 0;"
          onsubmit="return confirm('Are you sure you want to email this quotation to the customer?');">

        <input type="hidden" name="quotation_id"
               value="<?= (int)$quotationId ?>">

        <input type="hidden" name="csrf_token"
               value="<?= quotationViewEscape($_SESSION["csrf_token"]) ?>">

        <button type="submit" class="primary-button"
                style="background:#2B723A;border:0;cursor:pointer;">
            Send Quotation
        </button>
    </form>
<?php endif; ?>

                <a href="quotations.php" class="primary-button"
                   style="display:inline-block;text-decoration:none;">
                    Back to Quotations
                </a>

            </section>

        <?php endif; ?>

    </main>
</div>

</body>
</html>
