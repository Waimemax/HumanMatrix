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

function quotationEditEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

$quotationId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$quotationId || $quotationId < 1) {
    header("Location: quotations.php");
    exit;
}

$error = "";
$quotation = null;
$items = [];

try {
    $stmt = $pdo->prepare("
        SELECT *
        FROM quotations
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->execute([":id" => $quotationId]);
    $quotation = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$quotation) {
        header("Location: quotations.php");
        exit;
    }

    if ($quotation["status"] !== "draft") {
        header("Location: quotation_view.php?id=" . $quotationId);
        exit;
    }

    $itemStmt = $pdo->prepare("
        SELECT *
        FROM quotation_items
        WHERE quotation_id = :quotation_id
        ORDER BY id ASC
    ");
    $itemStmt->execute([":quotation_id" => $quotationId]);
    $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log("Quotation edit loading error: " . $exception->getMessage());
    $error = "Quotation details could not be loaded.";
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && $quotation && !$error) {

    $submittedToken = $_POST["csrf_token"] ?? "";

    if (
        !is_string($submittedToken) ||
        !hash_equals($_SESSION["csrf_token"], $submittedToken)
    ) {
        $error = "Your session token is invalid. Please refresh and try again.";
    } else {

        $issueDate = $_POST["issue_date"] ?? "";
        $validUntil = $_POST["valid_until"] ?? "";
        $discountAmount = $_POST["discount_amount"] ?? "";
        $deliveryCharge = $_POST["delivery_charge"] ?? "";
        $taxAmount = $_POST["tax_amount"] ?? "";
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
            if (
                !is_string($amount) ||
                !is_numeric($amount) ||
                (float) $amount < 0 ||
                (float) $amount > 9999999999.99
            ) {
                $validMoney = false;
                break;
            }
        }

        if (!$validDates) {
            $error = "Please provide valid quotation dates.";
        } elseif (!$validMoney) {
            $error = "Discount, delivery and tax must be valid non-negative amounts.";
        } elseif (strlen($terms) > 10000) {
            $error = "The quotation terms are too long.";
        } else {

            $itemsInput = $_POST["items"] ?? [];
            $updatedItems = [];
            $subtotal = 0.00;

            foreach ($items as $item) {
                $itemId = (int) $item["id"];
                $submittedItem = $itemsInput[$itemId] ?? [];

                $quantityValue = $submittedItem["quantity"] ?? "";
                $priceValue = $submittedItem["unit_price"] ?? "";

                if (
                    (!is_string($quantityValue) && !is_int($quantityValue)) ||
                    !is_string($priceValue) ||
                    !is_numeric($priceValue) ||
                    (float) $priceValue < 0 ||
                    (float) $priceValue > 9999999999.99
                ) {
                    $error = "Please enter valid quantity and price for "
                        . $item["product_name"] . ".";
                    break;
                }

                $quantity = filter_var(
                    $quantityValue,
                    FILTER_VALIDATE_INT,
                    ["options" => ["min_range" => 1, "max_range" => 1000000]]
                );

                if ($quantity === false) {
                    $error = "Each quantity must be a whole number greater than zero.";
                    break;
                }

                $unitPrice = round((float) $priceValue, 2);
                $lineTotal = round($quantity * $unitPrice, 2);
                $subtotal += $lineTotal;

                $updatedItems[] = [
                    "id" => $itemId,
                    "quantity" => $quantity,
                    "unit_price" => $unitPrice,
                    "line_total" => $lineTotal
                ];
            }

            $discount = round((float) $discountAmount, 2);
            $delivery = round((float) $deliveryCharge, 2);
            $tax = round((float) $taxAmount, 2);

            if ($error === "" && $discount > $subtotal) {
                $error = "Discount cannot exceed the quotation subtotal.";
            }

            $total = round($subtotal - $discount + $delivery + $tax, 2);

            if ($error === "" && $total < 0) {
                $error = "Quotation total cannot be negative.";
            }

            if ($error === "") {
                try {
                    $pdo->beginTransaction();

                    // Lock the quotation and confirm it is still a draft.
                    $lockStmt = $pdo->prepare("
                        SELECT status
                        FROM quotations
                        WHERE id = :id
                        FOR UPDATE
                    ");
                    $lockStmt->execute([":id" => $quotationId]);
                    $currentStatus = $lockStmt->fetchColumn();

                    if ($currentStatus !== "draft") {
                        throw new RuntimeException(
                            "This quotation is no longer a draft and cannot be edited."
                        );
                    }

                    $updateQuote = $pdo->prepare("
                        UPDATE quotations
                        SET issue_date = :issue_date,
                            valid_until = :valid_until,
                            subtotal = :subtotal,
                            discount_amount = :discount,
                            delivery_charge = :delivery,
                            tax_amount = :tax,
                            total_amount = :total,
                            terms_and_conditions = :terms
                        WHERE id = :id
                          AND status = 'draft'
                    ");

                    $updateQuote->execute([
                        ":issue_date" => $issueDate,
                        ":valid_until" => $validUntil,
                        ":subtotal" => $subtotal,
                        ":discount" => $discount,
                        ":delivery" => $delivery,
                        ":tax" => $tax,
                        ":total" => $total,
                        ":terms" => $terms !== "" ? $terms : null,
                        ":id" => $quotationId
                    ]);

                    $updateItem = $pdo->prepare("
                        UPDATE quotation_items
                        SET quantity = :quantity,
                            unit_price = :unit_price,
                            line_total = :line_total
                        WHERE id = :id
                          AND quotation_id = :quotation_id
                    ");

                    foreach ($updatedItems as $item) {
                        $updateItem->execute([
                            ":quantity" => $item["quantity"],
                            ":unit_price" => $item["unit_price"],
                            ":line_total" => $item["line_total"],
                            ":id" => $item["id"],
                            ":quotation_id" => $quotationId
                        ]);

                        if ($updateItem->rowCount() > 1) {
                            throw new RuntimeException(
                                "Unexpected quotation item update result."
                            );
                        }
                    }

                    $pdo->commit();

                    header(
                        "Location: quotation_view.php?id="
                        . $quotationId . "&updated=1"
                    );
                    exit;

                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    error_log("Quotation draft update error: " . $exception->getMessage());
                    $error = $exception instanceof RuntimeException
                        ? $exception->getMessage()
                        : "The quotation could not be updated. Please try again.";
                }
            }
        }
    }

    // Preserve submitted values when validation fails.
    $quotation["issue_date"] = $issueDate;
    $quotation["valid_until"] = $validUntil;
    $quotation["discount_amount"] = $discountAmount;
    $quotation["delivery_charge"] = $deliveryCharge;
    $quotation["tax_amount"] = $taxAmount;
    $quotation["terms_and_conditions"] = $terms;

    foreach ($items as &$item) {
        $submittedItem = $_POST["items"][(int) $item["id"]] ?? [];
        $item["quantity"] = $submittedItem["quantity"] ?? $item["quantity"];
        $item["unit_price"] = $submittedItem["unit_price"] ?? $item["unit_price"];
    }
    unset($item);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Draft Quotation - HumanMatrix</title>
    <link rel="stylesheet" href="../assets/css/admin.css">
</head>
<body>

<div class="admin-layout">

    <?php require_once __DIR__ . "/../includes/admin_nav.php"; ?>

    <main class="admin-main">

        <header class="admin-header">
            <h1>Edit Draft Quotation</h1>
            <p>Review and update quotation prices, quantities and terms.</p>
        </header>

        <p>
            <a href="quotation_view.php?id=<?= (int) $quotationId ?>">
                &larr; Back to Quotation
            </a>
        </p>

        <?php if ($error !== ""): ?>
            <p class="notice error"><?= quotationEditEscape($error) ?></p>
        <?php endif; ?>

        <?php if ($quotation && $quotation["status"] === "draft"): ?>

            <section class="product-list-section">
                <h2>Quotation Reference</h2>
                <p>
                    <strong><?= quotationEditEscape($quotation["quotation_number"]) ?></strong>
                </p>
                <p>
                    Customer: <?= quotationEditEscape($quotation["contact_name"]) ?>
                </p>
                <p>
                    Facility: <?= quotationEditEscape(
                        $quotation["facility_name"] ?: "Individual customer"
                    ) ?>
                </p>
            </section>

            <section class="product-list-section">

                <h2>Update Quotation</h2>

                <form method="POST"
                      action="quotation_edit.php?id=<?= (int) $quotationId ?>">

                    <input type="hidden" name="csrf_token"
                           value="<?= quotationEditEscape($_SESSION["csrf_token"]) ?>">

                    <div class="form-group">
                        <label for="issue_date">Issue Date</label>
                        <input type="date" id="issue_date" name="issue_date"
                               value="<?= quotationEditEscape($quotation["issue_date"]) ?>"
                               required>
                    </div>

                    <div class="form-group">
                        <label for="valid_until">Valid Until</label>
                        <input type="date" id="valid_until" name="valid_until"
                               value="<?= quotationEditEscape($quotation["valid_until"]) ?>"
                               required>
                    </div>

                    <h2>Quoted Equipment</h2>

                    <div class="table-wrapper">
                        <table class="product-table">
                            <thead>
                                <tr>
                                    <th>Equipment</th>
                                    <th>Quantity</th>
                                    <th>Unit Price (KES)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $item): ?>
                                    <tr>
                                        <td>
                                            <strong><?= quotationEditEscape($item["product_name"]) ?></strong>
                                        </td>
                                        <td>
                                            <input type="number"
                                                   name="items[<?= (int) $item["id"] ?>][quantity]"
                                                   value="<?= quotationEditEscape($item["quantity"]) ?>"
                                                   min="1" max="1000000" required
                                                   style="width:110px;">
                                        </td>
                                        <td>
                                            <input type="number"
                                                   name="items[<?= (int) $item["id"] ?>][unit_price]"
                                                   value="<?= quotationEditEscape($item["unit_price"]) ?>"
                                                   min="0" max="9999999999.99"
                                                   step="0.01" required
                                                   style="width:150px;">
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="form-group">
                        <label for="discount_amount">Discount (KES)</label>
                        <input type="number" id="discount_amount"
                               name="discount_amount"
                               value="<?= quotationEditEscape($quotation["discount_amount"]) ?>"
                               min="0" step="0.01" required>
                    </div>

                    <div class="form-group">
                        <label for="delivery_charge">Delivery Charge (KES)</label>
                        <input type="number" id="delivery_charge"
                               name="delivery_charge"
                               value="<?= quotationEditEscape($quotation["delivery_charge"]) ?>"
                               min="0" step="0.01" required>
                    </div>

                    <div class="form-group">
                        <label for="tax_amount">Tax Amount (KES)</label>
                        <input type="number" id="tax_amount"
                               name="tax_amount"
                               value="<?= quotationEditEscape($quotation["tax_amount"]) ?>"
                               min="0" step="0.01" required>
                    </div>

                    <div class="form-group">
                        <label for="terms_and_conditions">Terms and Conditions</label>
                        <textarea id="terms_and_conditions"
                                  name="terms_and_conditions"
                                  rows="6"><?= quotationEditEscape(
                                      $quotation["terms_and_conditions"] ?? ""
                                  ) ?></textarea>
                    </div>

                    <button type="submit" class="primary-button">
                        Save Quotation Changes
                    </button>

                    <a href="quotation_view.php?id=<?= (int) $quotationId ?>"
                       style="margin-left:12px;">
                        Cancel
                    </a>

                </form>

            </section>

        <?php endif; ?>

    </main>
</div>

</body>
</html>
