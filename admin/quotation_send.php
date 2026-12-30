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
require_once __DIR__ . "/../includes/mailer.php";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: quotations.php");
    exit;
}

$token = $_POST["csrf_token"] ?? "";

if (
    !is_string($token) ||
    empty($_SESSION["csrf_token"]) ||
    !hash_equals($_SESSION["csrf_token"], $token)
) {
    http_response_code(403);
    exit("Invalid form submission. Please refresh and try again.");
}

$quotationId = filter_input(INPUT_POST, "quotation_id", FILTER_VALIDATE_INT);

if (!$quotationId || $quotationId < 1) {
    header("Location: quotations.php");
    exit;
}

function quotationSendEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

try {
    $pdo->beginTransaction();

    // Lock the quotation to prevent simultaneous sending.
    $stmt = $pdo->prepare("
        SELECT
            q.*,
            e.user_id,
            u.email AS account_email,
            u.full_name AS account_name,
            u.status AS user_status
        FROM quotations q
        INNER JOIN product_enquiries e ON e.id = q.enquiry_id
        INNER JOIN users u ON u.id = e.user_id
        WHERE q.id = :id
        FOR UPDATE
    ");
    $stmt->execute([":id" => $quotationId]);
    $quotation = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$quotation) {
        throw new RuntimeException("Quotation not found.");
    }

    if ($quotation["status"] !== "draft") {
        throw new RuntimeException("Only draft quotations can be sent.");
    }

    if ($quotation["user_status"] !== "active") {
        throw new RuntimeException("The customer's account is not active.");
    }

    $recipient = trim((string) $quotation["account_email"]);

    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException("The customer account does not have a valid email address.");
    }

    $itemsStmt = $pdo->prepare("
        SELECT product_name, description, specifications,
               quantity, unit_price, line_total
        FROM quotation_items
        WHERE quotation_id = :quotation_id
        ORDER BY id ASC
    ");
    $itemsStmt->execute([":quotation_id" => $quotationId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$items) {
        throw new RuntimeException("This quotation has no items.");
    }

    $rows = "";
    $plainItems = "";

    foreach ($items as $item) {
        $name = quotationSendEscape($item["product_name"]);
        $quantity = (int) $item["quantity"];
        $unitPrice = number_format((float) $item["unit_price"], 2);
        $lineTotal = number_format((float) $item["line_total"], 2);

        $rows .= "<tr>"
            . "<td style='padding:9px;border:1px solid #ddd;'>" . $name . "</td>"
            . "<td style='padding:9px;border:1px solid #ddd;text-align:center;'>"
            . $quantity . "</td>"
            . "<td style='padding:9px;border:1px solid #ddd;text-align:right;'>KES "
            . $unitPrice . "</td>"
            . "<td style='padding:9px;border:1px solid #ddd;text-align:right;'>KES "
            . $lineTotal . "</td></tr>";

        $plainItems .= $item["product_name"] . " | Quantity: " . $quantity
            . " | Unit price: KES " . $unitPrice
            . " | Total: KES " . $lineTotal . "\n";
    }

    $quotationNumber = quotationSendEscape($quotation["quotation_number"]);
    $customerName = quotationSendEscape($quotation["contact_name"]);
    $validUntil = date("d M Y", strtotime($quotation["valid_until"]));

    $total = number_format((float) $quotation["total_amount"], 2);
    $subtotal = number_format((float) $quotation["subtotal"], 2);
    $discount = number_format((float) $quotation["discount_amount"], 2);
    $delivery = number_format((float) $quotation["delivery_charge"], 2);
    $tax = number_format((float) $quotation["tax_amount"], 2);

    $terms = nl2br(quotationSendEscape($quotation["terms_and_conditions"] ?? ""));

    $html = "<p>Hello " . $customerName . ",</p>"
        . "<p>Thank you for your enquiry. HumanMatrix is pleased to share "
        . "the following quotation for your consideration.</p>"
        . "<p><strong>Quotation Number:</strong> " . $quotationNumber . "<br>"
        . "<strong>Valid Until:</strong> " . quotationSendEscape($validUntil) . "</p>"
        . "<table style='width:100%;border-collapse:collapse;'>"
        . "<thead><tr>"
        . "<th style='padding:9px;border:1px solid #ddd;text-align:left;'>Product</th>"
        . "<th style='padding:9px;border:1px solid #ddd;'>Quantity</th>"
        . "<th style='padding:9px;border:1px solid #ddd;text-align:right;'>Unit Price</th>"
        . "<th style='padding:9px;border:1px solid #ddd;text-align:right;'>Total</th>"
        . "</tr></thead><tbody>" . $rows . "</tbody></table>"
        . "<p><strong>Subtotal:</strong> KES " . $subtotal . "<br>"
        . "<strong>Discount:</strong> KES " . $discount . "<br>"
        . "<strong>Delivery:</strong> KES " . $delivery . "<br>"
        . "<strong>Tax:</strong> KES " . $tax . "<br>"
        . "<strong>Total:</strong> KES " . $total . "</p>"
        . "<p><strong>Terms and Conditions</strong><br>" . $terms . "</p>"
        . "<p>Please contact HumanMatrix if you require clarification "
        . "or wish to proceed with this quotation.</p>";

    $body = emailLayout(
        "Your HumanMatrix Quotation",
        $html
    );

    $plainText = "Hello " . $quotation["contact_name"] . ",\n\n"
        . "Please find your HumanMatrix quotation details below.\n\n"
        . "Quotation: " . $quotation["quotation_number"] . "\n"
        . "Valid until: " . $validUntil . "\n\n"
        . $plainItems . "\n"
        . "Subtotal: KES " . $subtotal . "\n"
        . "Discount: KES " . $discount . "\n"
        . "Delivery: KES " . $delivery . "\n"
        . "Tax: KES " . $tax . "\n"
        . "Total: KES " . $total . "\n\n"
        . "Terms and Conditions:\n"
        . strip_tags((string) $quotation["terms_and_conditions"]);

    // Do not change the quotation status unless SMTP reports success.
    $sent = sendEmail(
        $recipient,
        "HumanMatrix Quotation " . $quotation["quotation_number"],
        $body,
        $plainText
    );

    if (!$sent) {
        throw new RuntimeException(
            "Email delivery failed. The quotation remains a draft. Check SMTP configuration and PHP error logs."
        );
    }

    $update = $pdo->prepare("
        UPDATE quotations
        SET status = 'sent', sent_at = NOW()
        WHERE id = :id AND status = 'draft'
    ");
    $update->execute([":id" => $quotationId]);

    if ($update->rowCount() !== 1) {
        throw new RuntimeException("The quotation status could not be updated.");
    }

    $pdo->commit();

    // Save an in-app notification without sending a duplicate email.
    try {
        $notice = $pdo->prepare("
            INSERT INTO notifications (user_id, title, message, type)
            VALUES (:user_id, :title, :message, :type)
        ");
        $notice->execute([
            ":user_id" => (int) $quotation["user_id"],
            ":title" => "New quotation received",
            ":message" => "Your quotation " . $quotation["quotation_number"]
                . " is ready for review.",
            ":type" => "quotation"
        ]);
    } catch (PDOException $exception) {
        error_log("HumanMatrix quotation notification error: " . $exception->getMessage());
    }

    header("Location: quotation_view.php?id=" . $quotationId . "&sent=1");
    exit;

} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log("HumanMatrix quotation sending error: " . $exception->getMessage());

    $message = urlencode($exception->getMessage());
    header("Location: quotation_view.php?id=" . $quotationId . "&send_error=" . $message);
    exit;
}
