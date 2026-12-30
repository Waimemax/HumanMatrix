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
require_once __DIR__ . "/../includes/notifications.php";

function conversionError(int $quotationId, string $message): void
{
    $_SESSION["quotation_conversion_error"] = $message;
    header("Location: quotation_convert.php?id=" . $quotationId);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: quotations.php");
    exit;
}

$quotationId = filter_input(INPUT_POST, "quotation_id", FILTER_VALIDATE_INT);

if (!$quotationId || $quotationId < 1) {
    header("Location: quotations.php");
    exit;
}

$token = $_POST["csrf_token"] ?? "";

if (
    !is_string($token) ||
    empty($_SESSION["csrf_token"]) ||
    !hash_equals($_SESSION["csrf_token"], $token)
) {
    conversionError($quotationId, "Invalid form submission. Please refresh and try again.");
}

$contactPhone = trim((string) ($_POST["contact_phone"] ?? ""));
$deliveryAddress = trim((string) ($_POST["delivery_address"] ?? ""));
$paymentMethod = $_POST["payment_method"] ?? "";
$notes = trim((string) ($_POST["notes"] ?? ""));

if (!preg_match('/^[0-9+()\-\s]{7,20}$/', $contactPhone)) {
    conversionError($quotationId, "Please enter a valid contact phone number.");
}

if ($deliveryAddress === "" || mb_strlen($deliveryAddress) > 500) {
    conversionError($quotationId, "Please enter a valid delivery address of up to 500 characters.");
}

if (!in_array($paymentMethod, ["before_delivery", "on_delivery"], true)) {
    conversionError($quotationId, "Please select a valid payment arrangement.");
}

if (mb_strlen($notes) > 500) {
    conversionError($quotationId, "Order notes must not exceed 500 characters.");
}

try {
    $pdo->beginTransaction();

    // Lock the quotation and customer account before conversion.
    $quotationStmt = $pdo->prepare("
        SELECT
            q.id,
            q.quotation_number,
            q.enquiry_id,
            q.status,
            q.total_amount,
            q.currency,
            q.facility_name,
            e.user_id,
            e.facility_id,
            e.facility_name AS enquiry_facility_name,
            u.status AS customer_status,
            f.name AS registered_facility_name,
            f.status AS facility_status
        FROM quotations q
        INNER JOIN product_enquiries e ON e.id = q.enquiry_id
        INNER JOIN users u ON u.id = e.user_id
        LEFT JOIN facilities f ON f.id = e.facility_id
        WHERE q.id = :id
        FOR UPDATE
    ");

    $quotationStmt->execute([":id" => $quotationId]);
    $quotation = $quotationStmt->fetch(PDO::FETCH_ASSOC);

    if (!$quotation) {
        throw new RuntimeException("Quotation not found.");
    }

    if ($quotation["status"] !== "accepted") {
        throw new RuntimeException("Only accepted quotations can be converted.");
    }

    if ($quotation["customer_status"] !== "active") {
        throw new RuntimeException("The customer account is not active.");
    }

    if (
        $quotation["facility_id"] !== null &&
        $quotation["facility_status"] !== "active"
    ) {
        throw new RuntimeException("The customer's registered facility is inactive. Please resolve this before conversion.");
    }

    // The unique database index also protects against duplicate conversion.
    $duplicateStmt = $pdo->prepare("
        SELECT id
        FROM orders
        WHERE quotation_id = :quotation_id
        LIMIT 1
        FOR UPDATE
    ");
    $duplicateStmt->execute([":quotation_id" => $quotationId]);

    if ($duplicateStmt->fetchColumn()) {
        throw new RuntimeException("This quotation has already been converted into an order.");
    }

    // Lock all quoted products in a consistent order.
    $itemsStmt = $pdo->prepare("
        SELECT
            qi.id,
            qi.product_id,
            qi.product_name,
            qi.quantity,
            qi.unit_price,
            qi.line_total,
            p.name AS current_product_name,
            p.status AS product_status,
            p.stock_quantity
        FROM quotation_items qi
        LEFT JOIN products p ON p.id = qi.product_id
        WHERE qi.quotation_id = :quotation_id
        ORDER BY qi.product_id ASC, qi.id ASC
        FOR UPDATE
    ");

    $itemsStmt->execute([":quotation_id" => $quotationId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($items)) {
        throw new RuntimeException("This quotation has no items.");
    }

    foreach ($items as $item) {
        if (
            empty($item["product_id"]) ||
            $item["current_product_name"] === null ||
            $item["product_status"] !== "active"
        ) {
            throw new RuntimeException(
                "A quoted product is missing or inactive: " . $item["product_name"]
            );
        }

        if (
            (int) $item["quantity"] < 1 ||
            (int) $item["quantity"] > (int) $item["stock_quantity"]
        ) {
            throw new RuntimeException(
                "Insufficient stock for " . $item["product_name"] .
                ". Available quantity: " . (int) $item["stock_quantity"]
            );
        }

        if (
            (float) $item["unit_price"] < 0 ||
            (float) $item["line_total"] < 0
        ) {
            throw new RuntimeException("Invalid quotation pricing detected.");
        }
    }

    // Use the facility details recorded with the original enquiry.
    $facilityId = $quotation["facility_id"] !== null
        ? (int) $quotation["facility_id"]
        : null;

    $facilityName = $quotation["facility_name"]
        ?: $quotation["enquiry_facility_name"]
        ?: $quotation["registered_facility_name"]
        ?: null;

    // Create the order using the accepted quotation's grand total.
    $orderStmt = $pdo->prepare("
        INSERT INTO orders
            (
                user_id,
                facility_id,
                quotation_id,
                facility_name,
                order_number,
                total_amount,
                delivery_address,
                contact_phone,
                notes,
                payment_method,
                payment_status,
                status
            )
        VALUES
            (
                :user_id,
                :facility_id,
                :quotation_id,
                :facility_name,
                :order_number,
                :total_amount,
                :delivery_address,
                :contact_phone,
                :notes,
                :payment_method,
                'unpaid',
                'pending'
            )
    ");

    $orderStmt->execute([
        ":user_id" => (int) $quotation["user_id"],
        ":facility_id" => $facilityId,
        ":quotation_id" => $quotationId,
        ":facility_name" => $facilityName,
        ":order_number" => "TMP-" . bin2hex(random_bytes(10)),
        ":total_amount" => $quotation["total_amount"],
        ":delivery_address" => $deliveryAddress,
        ":contact_phone" => $contactPhone,
        ":notes" => $notes !== ""
            ? $notes
            : "Created from accepted quotation " . $quotation["quotation_number"],
        ":payment_method" => $paymentMethod,
    ]);

    $orderId = (int) $pdo->lastInsertId();
    $orderNumber = orderReference($orderId);

    $numberStmt = $pdo->prepare("
        UPDATE orders
        SET order_number = :number
        WHERE id = :id
    ");

    $numberStmt->execute([
        ":number" => $orderNumber,
        ":id" => $orderId,
    ]);

    // Save the quotation's agreed item prices and deduct stock.
    $insertItem = $pdo->prepare("
        INSERT INTO order_items
            (order_id, product_id, product_name, unit_price, quantity, subtotal)
        VALUES
            (:order_id, :product_id, :product_name, :unit_price, :quantity, :subtotal)
    ");

    $deductStock = $pdo->prepare("
        UPDATE products
        SET stock_quantity = stock_quantity - :quantity
        WHERE id = :product_id
          AND status = 'active'
          AND stock_quantity >= :required
    ");

    foreach ($items as $item) {
        $insertItem->execute([
            ":order_id" => $orderId,
            ":product_id" => (int) $item["product_id"],
            ":product_name" => $item["product_name"],
            ":unit_price" => $item["unit_price"],
            ":quantity" => (int) $item["quantity"],
            ":subtotal" => $item["line_total"],
        ]);

        $deductStock->execute([
            ":quantity" => (int) $item["quantity"],
            ":product_id" => (int) $item["product_id"],
            ":required" => (int) $item["quantity"],
        ]);

        if ($deductStock->rowCount() !== 1) {
            throw new RuntimeException(
                "Stock changed during conversion for " . $item["product_name"] .
                ". Please review stock and try again."
            );
        }
    }

    $pdo->commit();

    // Notify the customer only after the order and stock changes are committed.
    createNotification(
        $pdo,
        (int) $quotation["user_id"],
        "Order created from accepted quotation",
        "Your accepted quotation " . $quotation["quotation_number"] .
        " has been converted into order " . $orderNumber .
        ". The order is pending confirmation and payment is currently unpaid.",
        "order"
    );

    header("Location: order_view.php?id=" . $orderId . "&created=1");
    exit;

} catch (RuntimeException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    conversionError($quotationId, $exception->getMessage());

} catch (PDOException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log("Quotation-to-order conversion error: " . $exception->getMessage());

    conversionError(
        $quotationId,
        "The order could not be created. Please check the quotation and stock, then try again."
    );
}
