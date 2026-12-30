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

function quotationCreateEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

$enquiryId = filter_input(INPUT_GET, "enquiry_id", FILTER_VALIDATE_INT);

if (!$enquiryId || $enquiryId < 1) {
    header("Location: enquiries.php");
    exit;
}

$error = "";
$enquiry = null;
$items = [];

try {
    $stmt = $pdo->prepare("
        SELECT *
        FROM product_enquiries
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->execute([":id" => $enquiryId]);
    $enquiry = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$enquiry) {
        header("Location: enquiries.php");
        exit;
    }

    $itemStmt = $pdo->prepare("
        SELECT
            ei.id,
            ei.product_id,
            ei.product_name,
            ei.quantity,
            ei.specifications,
            p.description
        FROM product_enquiry_items ei
        LEFT JOIN products p ON p.id = ei.product_id
        WHERE ei.enquiry_id = :enquiry_id
        ORDER BY ei.id ASC
    ");
    $itemStmt->execute([":enquiry_id" => $enquiryId]);
    $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log("Quotation preparation enquiry load error: " . $exception->getMessage());
    $error = "The enquiry details could not be loaded.";
}

$issueDate = date("Y-m-d");
$validUntil = date("Y-m-d", strtotime("+30 days"));
$discountAmount = "0.00";
$deliveryCharge = "0.00";
$taxAmount = "0.00";
$terms = "1. Prices are quoted in Kenya Shillings (KES).\n"
    . "2. This quotation is subject to the stated validity period.\n"
    . "3. Delivery arrangements shall be agreed with the customer.";

if ($_SERVER["REQUEST_METHOD"] === "POST" && $enquiry && !$error) {

    $submittedToken = $_POST["csrf_token"] ?? "";

    if (
        !is_string($submittedToken) ||
        !hash_equals($_SESSION["csrf_token"], $submittedToken)
    ) {
        $error = "Your session token is invalid. Please refresh and try again.";
    } elseif ($enquiry["status"] === "cancelled") {
        $error = "A quotation cannot be prepared for a cancelled enquiry.";
    } elseif (empty($items)) {
        $error = "This enquiry has no requested products to quote.";
    } else {

        $issueDate = $_POST["issue_date"] ?? "";
        $validUntil = $_POST["valid_until"] ?? "";
        $discountAmount = $_POST["discount_amount"] ?? "0";
        $deliveryCharge = $_POST["delivery_charge"] ?? "0";
        $taxAmount = $_POST["tax_amount"] ?? "0";
        $terms = trim((string) ($_POST["terms_and_conditions"] ?? ""));

        $dateIssue = is_string($issueDate)
            ? DateTime::createFromFormat("!Y-m-d", $issueDate)
            : false;

        $dateExpiry = is_string($validUntil)
            ? DateTime::createFromFormat("!Y-m-d", $validUntil)
            : false;

        $validDates = $dateIssue
            && $dateExpiry
            && $dateIssue->format("Y-m-d") === $issueDate
            && $dateExpiry->format("Y-m-d") === $validUntil
            && $validUntil >= $issueDate;

        $moneyFields = [$discountAmount, $deliveryCharge, $taxAmount];
        $validMoney = true;

        foreach ($moneyFields as $amount) {
            if (!is_string($amount) || !is_numeric($amount) || (float) $amount < 0) {
                $validMoney = false;
                break;
            }
        }

        if (!$validDates) {
            $error = "Please provide valid issue and expiry dates. The expiry date cannot be earlier than the issue date.";
        } elseif (!$validMoney) {
            $error = "Discount, delivery and tax amounts must be valid non-negative numbers.";
        } elseif (strlen($terms) > 10000) {
            $error = "The quotation terms are too long.";
        } else {

            $quotedItems = [];
            $subtotal = 0.00;
            $itemsInput = $_POST["items"] ?? [];

            foreach ($items as $item) {
                $itemId = (int) $item["id"];
                $submittedItem = $itemsInput[$itemId] ?? [];

                $quantityValue = $submittedItem["quantity"] ?? "";
                $priceValue = $submittedItem["unit_price"] ?? "";

                if (
                    !is_string($quantityValue) &&
                    !is_int($quantityValue)
                ) {
                    $error = "Invalid quantity submitted for " . $item["product_name"] . ".";
                    break;
                }

                if (
                    !is_string($priceValue) ||
                    !is_numeric($priceValue) ||
                    (float) $priceValue < 0 ||
                    (float) $priceValue > 9999999999.99
                ) {
                    $error = "Please enter a valid unit price for " . $item["product_name"] . ".";
                    break;
                }

                $quantity = filter_var(
                    $quantityValue,
                    FILTER_VALIDATE_INT,
                    ["options" => ["min_range" => 1, "max_range" => 1000000]]
                );

                if ($quantity === false) {
                    $error = "Quantity must be a whole number greater than zero.";
                    break;
                }

                $unitPrice = round((float) $priceValue, 2);
                $lineTotal = round($quantity * $unitPrice, 2);
                $subtotal += $lineTotal;

                $quotedItems[] = [
                    "enquiry_item_id" => $itemId,
                    "product_id" => (int) $item["product_id"],
                    "product_name" => $item["product_name"],
                    "description" => $item["description"],
                    "specifications" => $item["specifications"],
                    "quantity" => $quantity,
                    "unit_price" => $unitPrice,
                    "line_total" => $lineTotal
                ];
            }

            $discount = round((float) $discountAmount, 2);
            $delivery = round((float) $deliveryCharge, 2);
            $tax = round((float) $taxAmount, 2);

            if ($error === "" && $discount > $subtotal) {
                $error = "The discount cannot exceed the quotation subtotal.";
            }

            $total = round($subtotal - $discount + $delivery + $tax, 2);

            if ($error === "" && $total < 0) {
                $error = "The quotation total cannot be negative.";
            }

            if ($error === "") {
                try {
                    $pdo->beginTransaction();

                    $quotationNumber = "QT-" . date("Ymd") . "-"
                        . strtoupper(bin2hex(random_bytes(3)));

                    $insertQuote = $pdo->prepare("
                        INSERT INTO quotations (
                            quotation_number,
                            enquiry_id,
                            created_by,
                            account_type,
                            facility_name,
                            contact_name,
                            contact_email,
                            contact_phone,
                            issue_date,
                            valid_until,
                            subtotal,
                            discount_amount,
                            delivery_charge,
                            tax_amount,
                            total_amount,
                            currency,
                            terms_and_conditions,
                            status
                        ) VALUES (
                            :quotation_number,
                            :enquiry_id,
                            :created_by,
                            :account_type,
                            :facility_name,
                            :contact_name,
                            :contact_email,
                            :contact_phone,
                            :issue_date,
                            :valid_until,
                            :subtotal,
                            :discount_amount,
                            :delivery_charge,
                            :tax_amount,
                            :total_amount,
                            'KES',
                            :terms,
                            'draft'
                        )
                    ");

                    $insertQuote->execute([
                        ":quotation_number" => $quotationNumber,
                        ":enquiry_id" => $enquiryId,
                        ":created_by" => (int) $_SESSION["user_id"],
                        ":account_type" => $enquiry["account_type"],
                        ":facility_name" => $enquiry["facility_name"],
                        ":contact_name" => $enquiry["contact_name"],
                        ":contact_email" => $enquiry["contact_email"],
                        ":contact_phone" => $enquiry["contact_phone"],
                        ":issue_date" => $issueDate,
                        ":valid_until" => $validUntil,
                        ":subtotal" => $subtotal,
                        ":discount_amount" => $discount,
                        ":delivery_charge" => $delivery,
                        ":tax_amount" => $tax,
                        ":total_amount" => $total,
                        ":terms" => $terms !== "" ? $terms : null
                    ]);

                    $quotationId = (int) $pdo->lastInsertId();

                    $insertItem = $pdo->prepare("
                        INSERT INTO quotation_items (
                            quotation_id,
                            enquiry_item_id,
                            product_id,
                            product_name,
                            description,
                            specifications,
                            quantity,
                            unit_price,
                            line_total
                        ) VALUES (
                            :quotation_id,
                            :enquiry_item_id,
                            :product_id,
                            :product_name,
                            :description,
                            :specifications,
                            :quantity,
                            :unit_price,
                            :line_total
                        )
                    ");

                    foreach ($quotedItems as $quotedItem) {
                        $insertItem->execute([
                            ":quotation_id" => $quotationId,
                            ":enquiry_item_id" => $quotedItem["enquiry_item_id"],
                            ":product_id" => $quotedItem["product_id"],
                            ":product_name" => $quotedItem["product_name"],
                            ":description" => $quotedItem["description"],
                            ":specifications" => $quotedItem["specifications"],
                            ":quantity" => $quotedItem["quantity"],
                            ":unit_price" => $quotedItem["unit_price"],
                            ":line_total" => $quotedItem["line_total"]
                        ]);
                    }

                    $pdo->commit();

                    header("Location: quotation_view.php?id=" . $quotationId . "&created=1");
                    exit;

                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    error_log("Quotation creation error: " . $exception->getMessage());
                    $error = "The quotation could not be saved. Please try again.";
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
    <title>Prepare Quotation - HumanMatrix</title>
    <link rel="stylesheet" href="../assets/css/admin.css">
</head>
<body>

<div class="admin-layout">

    <?php require_once __DIR__ . "/../includes/admin_nav.php"; ?>

    <main class="admin-main">

        <header class="admin-header">
            <h1>Prepare Quotation</h1>
            <p>Prepare a draft quotation based on the customer's equipment enquiry.</p>
        </header>

        <p>
            <a href="enquiry_view.php?id=<?= (int) $enquiryId ?>">
                &larr; Back to Enquiry
            </a>
        </p>

        <?php if ($error !== ""): ?>
            <p class="notice error"><?= quotationCreateEscape($error) ?></p>
        <?php endif; ?>

        <?php if ($enquiry && !$error && !empty($items)): ?>

            <section class="product-list-section">
                <h2>Customer Information</h2>

                <table class="product-table">
                    <tbody>
                        <tr>
                            <th>Enquiry Reference</th>
                            <td><?= quotationCreateEscape($enquiry["enquiry_number"]) ?></td>
                        </tr>
                        <tr>
                            <th>Customer</th>
                            <td><?= quotationCreateEscape($enquiry["contact_name"]) ?></td>
                        </tr>
                        <tr>
                            <th>Facility</th>
                            <td><?= quotationCreateEscape($enquiry["facility_name"] ?: "Individual customer") ?></td>
                        </tr>
                        <tr>
                            <th>Email</th>
                            <td><?= quotationCreateEscape($enquiry["contact_email"]) ?></td>
                        </tr>
                        <tr>
                            <th>Phone</th>
                            <td><?= quotationCreateEscape($enquiry["contact_phone"]) ?></td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <section class="product-list-section">
                <h2>Quotation Details</h2>

                <form method="POST" action="quotation_create.php?enquiry_id=<?= (int) $enquiryId ?>">

                    <input type="hidden" name="csrf_token"
                           value="<?= quotationCreateEscape($_SESSION["csrf_token"]) ?>">

                    <div class="form-group">
                        <label for="issue_date">Quotation Issue Date</label>
                        <input type="date" id="issue_date" name="issue_date"
                               value="<?= quotationCreateEscape($issueDate) ?>" required>
                    </div>

                    <div class="form-group">
                        <label for="valid_until">Valid Until</label>
                        <input type="date" id="valid_until" name="valid_until"
                               value="<?= quotationCreateEscape($validUntil) ?>" required>
                    </div>

                    <h2>Equipment and Pricing</h2>

                    <div class="table-wrapper">
                        <table class="product-table">
                            <thead>
                                <tr>
                                    <th>Equipment</th>
                                    <th>Requested Qty</th>
                                    <th>Quoted Qty</th>
                                    <th>Unit Price (KES)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $item): ?>
                                    <tr>
                                        <td>
                                            <strong><?= quotationCreateEscape($item["product_name"]) ?></strong>
                                            <?php if (!empty($item["specifications"])): ?>
                                                <br>
                                                <small>
                                                    <?= nl2br(quotationCreateEscape($item["specifications"])) ?>
                                                </small>
                                            <?php endif; ?>
                                        </td>

                                        <td><?= (int) $item["quantity"] ?></td>

                                        <td>
                                            <input type="number"
                                                   name="items[<?= (int) $item["id"] ?>][quantity]"
                                                   value="<?= (int) $item["quantity"] ?>"
                                                   min="1" max="1000000" required
                                                   style="width:100px;">
                                        </td>

                                        <td>
                                            <input type="number"
                                                   name="items[<?= (int) $item["id"] ?>][unit_price]"
                                                   value="0.00"
                                                   min="0" max="9999999999.99"
                                                   step="0.01" required
                                                   style="width:140px;">
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <h2>Additional Charges</h2>

                    <div class="form-group">
                        <label for="discount_amount">Discount (KES)</label>
                        <input type="number" id="discount_amount" name="discount_amount"
                               value="<?= quotationCreateEscape($discountAmount) ?>"
                               min="0" step="0.01" required>
                    </div>

                    <div class="form-group">
                        <label for="delivery_charge">Delivery Charge (KES)</label>
                        <input type="number" id="delivery_charge" name="delivery_charge"
                               value="<?= quotationCreateEscape($deliveryCharge) ?>"
                               min="0" step="0.01" required>
                    </div>

                    <div class="form-group">
                        <label for="tax_amount">Tax Amount (KES)</label>
                        <input type="number" id="tax_amount" name="tax_amount"
                               value="<?= quotationCreateEscape($taxAmount) ?>"
                               min="0" step="0.01" required>
                    </div>

                    <div class="form-group">
                        <label for="terms_and_conditions">Terms and Conditions</label>
                        <textarea id="terms_and_conditions"
                                  name="terms_and_conditions"
                                  rows="6"><?= quotationCreateEscape($terms) ?></textarea>
                    </div>

                    <button type="submit" class="primary-button">
                        Save Draft Quotation
                    </button>

                    <a href="enquiry_view.php?id=<?= (int) $enquiryId ?>"
                       style="margin-left:12px;">
                        Cancel
                    </a>

                </form>
            </section>

        <?php elseif ($enquiry && !$error): ?>

            <section class="product-list-section">
                <p>This enquiry has no requested products to quote.</p>
            </section>

        <?php endif; ?>

    </main>
</div>

</body>
</html>
