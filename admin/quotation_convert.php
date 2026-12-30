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

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

function quotationConvertEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

$quotationId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$quotationId || $quotationId < 1) {
    header("Location: quotations.php");
    exit;
}

$quotation = null;
$items = [];
$error = "";
$alreadyConverted = false;
$canConvert = true;

try {
    $stmt = $pdo->prepare("
        SELECT
            q.*,
            e.enquiry_number,
            e.user_id,
            e.facility_id,
            e.facility_name AS enquiry_facility_name,
            u.full_name AS customer_name,
            u.phone AS customer_phone,
            u.status AS customer_status,
            f.name AS registered_facility_name,
            f.address AS registered_facility_address
        FROM quotations q
        INNER JOIN product_enquiries e ON e.id = q.enquiry_id
        INNER JOIN users u ON u.id = e.user_id
        LEFT JOIN facilities f ON f.id = e.facility_id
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

    if ($existingOrder) {
        $alreadyConverted = true;
        $canConvert = false;
    }

    if ($quotation["status"] !== "accepted") {
        $canConvert = false;
        $error = "Only accepted quotations can be converted into orders.";
    }

    if ($quotation["customer_status"] !== "active") {
        $canConvert = false;
        $error = "The customer's account is not active.";
    }

    $itemStmt = $pdo->prepare("
        SELECT
            qi.id,
            qi.product_id,
            qi.product_name,
            qi.description,
            qi.specifications,
            qi.quantity,
            qi.unit_price,
            qi.line_total,
            p.name AS current_product_name,
            p.status AS product_status,
            p.stock_quantity
        FROM quotation_items qi
        LEFT JOIN products p ON p.id = qi.product_id
        WHERE qi.quotation_id = :quotation_id
        ORDER BY qi.id ASC
    ");

    $itemStmt->execute([":quotation_id" => $quotationId]);
    $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($items)) {
        $canConvert = false;
        $error = "This quotation has no items.";
    }

    foreach ($items as $item) {
        if (
            empty($item["product_id"]) ||
            $item["current_product_name"] === null ||
            $item["product_status"] !== "active"
        ) {
            $canConvert = false;
            $error = "One or more quoted products are missing or inactive. Resolve this before conversion.";
            break;
        }

        if ((int) $item["quantity"] > (int) $item["stock_quantity"]) {
            $canConvert = false;
            $error = "Insufficient stock for " . $item["product_name"] . ". Conversion is unavailable.";
            break;
        }

        if ((int) $item["quantity"] < 1 || (float) $item["unit_price"] < 0) {
            $canConvert = false;
            $error = "A quotation item contains invalid quantity or pricing.";
            break;
        }
    }

} catch (PDOException $exception) {
    error_log("Quotation conversion page error: " . $exception->getMessage());
    $error = "Quotation details could not be loaded.";
    $canConvert = false;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Order from Quotation - HumanMatrix</title>
    <link rel="stylesheet" href="../assets/css/admin.css">
</head>
<body>

<div class="admin-layout">

    <?php require_once __DIR__ . "/../includes/admin_nav.php"; ?>

    <main class="admin-main">

        <header class="admin-header">
            <h1>Create Order from Accepted Quotation</h1>
            <p>Confirm delivery and payment details before creating the customer's order.</p>
        </header>

        <p>
            <a href="quotation_view.php?id=<?= (int) $quotationId ?>">
                &larr; Back to Quotation
            </a>
        </p>

        <?php if ($quotation): ?>

            <?php if ($alreadyConverted): ?>
                <section class="product-list-section">
                    <h2>Order Already Created</h2>
                    <p>This quotation has already been converted.</p>
                    <p>
                        Order reference:
                        <strong><?= quotationConvertEscape($existingOrder["order_number"]) ?></strong>
                    </p>
                    <a class="primary-button"
                       href="order_view.php?id=<?= (int) $existingOrder["id"] ?>">
                        View Order
                    </a>
                </section>

            <?php else: ?>

                <?php if ($error !== ""): ?>
                    <p class="notice error">
                        <?= quotationConvertEscape($error) ?>
                    </p>
                <?php endif; ?>

                <section class="product-list-section">
                    <h2>Quotation Summary</h2>

                    <table class="product-table">
                        <tbody>
                            <tr>
                                <th>Quotation</th>
                                <td><?= quotationConvertEscape($quotation["quotation_number"]) ?></td>
                            </tr>
                            <tr>
                                <th>Customer</th>
                                <td><?= quotationConvertEscape($quotation["customer_name"]) ?></td>
                            </tr>
                            <tr>
                                <th>Account Type</th>
                                <td><?= quotationConvertEscape(ucfirst($quotation["account_type"])) ?></td>
                            </tr>
                            <tr>
                                <th>Facility</th>
                                <td><?= quotationConvertEscape(
                                    $quotation["facility_name"] ?: "Individual customer"
                                ) ?></td>
                            </tr>
                            <tr>
                                <th>Accepted Amount</th>
                                <td>
                                    <strong>
                                        <?= quotationConvertEscape($quotation["currency"]) ?>
                                        <?= number_format((float) $quotation["total_amount"], 2) ?>
                                    </strong>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </section>

                <section class="product-list-section">
                    <h2>Quoted Items and Stock Check</h2>

                    <div class="table-wrapper">
                        <table class="product-table">
                            <thead>
                                <tr>
                                    <th>Equipment</th>
                                    <th>Quantity</th>
                                    <th>Agreed Unit Price</th>
                                    <th>Agreed Total</th>
                                    <th>Available Stock</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $item): ?>
                                    <tr>
                                        <td><?= quotationConvertEscape($item["product_name"]) ?></td>
                                        <td><?= (int) $item["quantity"] ?></td>
                                        <td><?= number_format((float) $item["unit_price"], 2) ?></td>
                                        <td><?= number_format((float) $item["line_total"], 2) ?></td>
                                        <td><?= $item["stock_quantity"] === null
                                            ? "Product unavailable"
                                            : (int) $item["stock_quantity"] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <p>
                        The accepted quotation prices will be retained.
                        Current catalogue prices will not replace them.
                    </p>
                </section>

                <section class="product-list-section">
                    <h2>Delivery and Payment Details</h2>

                    <form method="POST" action="quotation_convert_process.php">

                        <input type="hidden" name="quotation_id"
                               value="<?= (int) $quotationId ?>">

                        <input type="hidden" name="csrf_token"
                               value="<?= quotationConvertEscape($_SESSION["csrf_token"]) ?>">

                        <?php if (!empty($quotation["facility_id"])): ?>
                            <input type="hidden" name="facility_id"
                                   value="<?= (int) $quotation["facility_id"] ?>">
                        <?php endif; ?>

                        <div class="form-group">
                            <label for="contact_phone">Contact Phone *</label>
                            <input type="text" id="contact_phone"
                                   name="contact_phone" required maxlength="20"
                                   value="<?= quotationConvertEscape(
                                       $quotation["contact_phone"] ?: $quotation["customer_phone"]
                                   ) ?>">
                        </div>

                        <div class="form-group">
                            <label for="delivery_address">Actual Delivery Address *</label>
                            <textarea id="delivery_address" name="delivery_address"
                                      rows="4" maxlength="500" required
                                      placeholder="Enter and confirm the actual delivery location"></textarea>
                        </div>

                        <div class="form-group">
                            <label for="payment_method">Payment Arrangement *</label>
                            <select id="payment_method" name="payment_method" required>
                                <option value="on_delivery">Pay upon delivery</option>
                                <option value="before_delivery">Pay before delivery</option>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="notes">Additional Order Notes</label>
                            <textarea id="notes" name="notes"
                                      rows="3" maxlength="500"
                                      placeholder="Optional delivery or order instructions"></textarea>
                        </div>

                        <p>
                            <strong>Important:</strong>
                            Creating this order will deduct the quoted quantities
                            from available stock. Payment will initially be recorded
                            as unpaid and the order as pending.
                        </p>

                        <?php if ($canConvert): ?>
                            <button type="submit" class="primary-button"
                                    style="background:#2B723A;border:0;cursor:pointer;">
                                Continue to Create Order
                            </button>
                        <?php else: ?>
                            <button type="button" class="primary-button" disabled>
                                Conversion Unavailable
                            </button>
                        <?php endif; ?>

                    </form>
                </section>

            <?php endif; ?>

        <?php endif; ?>

    </main>
</div>

</body>
</html>
