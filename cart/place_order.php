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

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: checkout.php");
    exit;
}

function redirectWith(string $location, string $key, string $message): void
{
    $_SESSION[$key] = $message;

    if ($key === "cart_message") {
        $_SESSION["cart_message_type"] = "error";
    }

    header("Location: " . $location);
    exit;
}

// Verify the security token.
$submittedToken = $_POST["csrf_token"] ?? "";
$sessionToken = $_SESSION["csrf_token"] ?? "";

if (
    !is_string($submittedToken) ||
    !is_string($sessionToken) ||
    $sessionToken === "" ||
    !hash_equals($sessionToken, $submittedToken)
) {
    redirectWith("checkout.php", "checkout_error", "Your session token was invalid. Please try again.");
}

$cart = $_SESSION["cart"] ?? [];

if (!is_array($cart) || empty($cart)) {
    redirectWith("view.php", "cart_message", "Your cart is empty.");
}

// Read the submitted details.
$facilityId      = filter_input(INPUT_POST, "facility_id", FILTER_VALIDATE_INT);
$contactPhone    = trim((string) ($_POST["contact_phone"] ?? ""));
$deliveryAddress = trim((string) ($_POST["delivery_address"] ?? ""));
$notes           = trim((string) ($_POST["notes"] ?? ""));
$paymentMethod   = $_POST["payment_method"] ?? "";

// Keep the entered values so the form can be re-filled after an error.
$_SESSION["checkout_old"] = [
    "facility_id"      => ($facilityId === false || $facilityId === null) ? 0 : $facilityId,
    "contact_phone"    => $contactPhone,
    "delivery_address" => $deliveryAddress,
    "notes"            => $notes,
    "payment_method"   => is_string($paymentMethod) ? $paymentMethod : "",
];

$facilitySearch = trim((string) ($_POST["facility_search"] ?? ""));

if (($facilityId === false || $facilityId === null || $facilityId < 1) && $facilitySearch === "") {
    redirectWith("checkout.php", "checkout_error", "Please select your facility.");
}

if (!preg_match('/^[0-9+()\-\s]{7,20}$/', $contactPhone)) {
    redirectWith("checkout.php", "checkout_error", "Please enter a valid contact phone number.");
}

if ($deliveryAddress === "" || mb_strlen($deliveryAddress) > 500) {
    redirectWith("checkout.php", "checkout_error", "Please enter a delivery address (up to 500 characters).");
}

if (mb_strlen($notes) > 500) {
    redirectWith("checkout.php", "checkout_error", "Notes must be 500 characters or fewer.");
}

if (!is_string($paymentMethod) || !in_array($paymentMethod, ["before_delivery", "on_delivery"], true)) {
    redirectWith("checkout.php", "checkout_error", "Please choose when you will pay.");
}

require_once "../config/database.php";
require_once "../includes/notifications.php";

try {
    // A customer who was deactivated while logged in cannot place new orders.
    $accountStmt = $pdo->prepare("SELECT status FROM users WHERE id = :id LIMIT 1");
    $accountStmt->execute([":id" => (int) $_SESSION["user_id"]]);
    $accountStatus = $accountStmt->fetchColumn();

    if ($accountStatus !== "active") {
        redirectWith(
            "checkout.php",
            "checkout_error",
            "Your account is inactive. Please contact the administrator."
        );
    }

    // The facility must exist and be active. The name is read from the
    // database, never trusted from the browser.
    $facility = false;

    if ($facilityId !== false && $facilityId !== null && $facilityId >= 1) {
        $facilityStmt = $pdo->prepare("
            SELECT id, name
            FROM facilities
            WHERE id = :id AND status = 'active'
            LIMIT 1
        ");
        $facilityStmt->execute([":id" => $facilityId]);
        $facility = $facilityStmt->fetch(PDO::FETCH_ASSOC);
    }

    // Fall back to an exact name match if the id did not arrive.
    if (!$facility && $facilitySearch !== "") {
        $facilityStmt = $pdo->prepare("
            SELECT id, name
            FROM facilities
            WHERE name = :name AND status = 'active'
            LIMIT 1
        ");
        $facilityStmt->execute([":name" => $facilitySearch]);
        $facility = $facilityStmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$facility) {
        redirectWith("checkout.php", "checkout_error", "The selected facility is not available. Please choose another.");
    }

    $pdo->beginTransaction();

    // Lock products in a consistent order to avoid deadlocks.
    ksort($cart);

    $lockStmt = $pdo->prepare("
        SELECT id, name, price, pricing_type, stock_quantity
FROM products
        WHERE id = :id AND status = 'active'
        FOR UPDATE
    ");

    $lines = [];
    $total = 0.0;

    foreach ($cart as $productId => $quantity) {
        $productId = (int) $productId;
        $quantity = (int) $quantity;

        $lockStmt->execute([":id" => $productId]);
        $product = $lockStmt->fetch(PDO::FETCH_ASSOC);

        if (!$product) {
            throw new RuntimeException(
                "An item in your cart is no longer available. Please review your cart."
            );
        }

        if ($product["pricing_type"] !== "fixed") {
    throw new RuntimeException(
        "This product requires a quotation and cannot be purchased through the shopping cart. Please use the enquiry basket."
    );
}

        if ($quantity < 1 || $quantity > (int) $product["stock_quantity"]) {
            throw new RuntimeException(
                "Only " . (int) $product["stock_quantity"] . " unit(s) of " .
                $product["name"] . " are available. Please update your cart."
            );
        }

        // Always use the price from the database, never from the browser.
        $unitPrice = (float) $product["price"];
        $subtotal = $unitPrice * $quantity;
        $total += $subtotal;

        $lines[] = [
            "id"       => $productId,
            "name"     => $product["name"],
            "price"    => $unitPrice,
            "quantity" => $quantity,
            "subtotal" => $subtotal,
        ];
    }

    // Create the order. Payment always starts as unpaid; an administrator
    // confirms payment because payments are handled outside the system.
    $orderStmt = $pdo->prepare("
        INSERT INTO orders
            (user_id, order_number, facility_id, facility_name, contact_phone, delivery_address,
             notes, payment_method, payment_status, total_amount, status)
        VALUES
            (:user_id, :order_number, :facility_id, :facility_name, :contact_phone, :delivery_address,
             :notes, :payment_method, 'unpaid', :total_amount, 'pending')
    ");

    $orderStmt->execute([
        ":user_id"          => (int) $_SESSION["user_id"],
        ":order_number"     => "TMP-" . bin2hex(random_bytes(10)),
        ":facility_id"      => (int) $facility["id"],
        ":facility_name"    => $facility["name"],
        ":contact_phone"    => $contactPhone,
        ":delivery_address" => $deliveryAddress,
        ":notes"            => $notes !== "" ? $notes : null,
        ":payment_method"   => $paymentMethod,
        ":total_amount"     => $total,
    ]);

    $orderId = (int) $pdo->lastInsertId();

    // The orders table requires a unique order number. Replace the temporary
    // value with the readable reference, e.g. HM-000012.
    $numberStmt = $pdo->prepare("UPDATE orders SET order_number = :number WHERE id = :id");
    $numberStmt->execute([
        ":number" => "HM-" . str_pad((string) $orderId, 6, "0", STR_PAD_LEFT),
        ":id"     => $orderId,
    ]);

    // Save each line and reduce stock.
    $itemStmt = $pdo->prepare("
        INSERT INTO order_items
            (order_id, product_id, product_name, unit_price, quantity, subtotal)
        VALUES
            (:order_id, :product_id, :product_name, :unit_price, :quantity, :subtotal)
    ");

    $stockStmt = $pdo->prepare("
        UPDATE products
        SET stock_quantity = stock_quantity - :deduct
        WHERE id = :id AND stock_quantity >= :required
    ");

    foreach ($lines as $line) {
        $itemStmt->execute([
            ":order_id"     => $orderId,
            ":product_id"   => $line["id"],
            ":product_name" => $line["name"],
            ":unit_price"   => $line["price"],
            ":quantity"     => $line["quantity"],
            ":subtotal"     => $line["subtotal"],
        ]);

        $stockStmt->execute([
            ":deduct"   => $line["quantity"],
            ":id"       => $line["id"],
            ":required" => $line["quantity"],
        ]);

        if ($stockStmt->rowCount() !== 1) {
            throw new RuntimeException(
                "Stock changed while placing your order. Please review your cart."
            );
        }
    }

    $pdo->commit();

    // Build the order summary shown in the confirmation email.
    $summaryRows = "";

    foreach ($lines as $line) {
        $summaryRows .= '<tr>'
            . '<td style="padding:6px 8px;border-bottom:1px solid #e5eaf0;">' . mailEscape($line["name"]) . '</td>'
            . '<td style="padding:6px 8px;border-bottom:1px solid #e5eaf0;text-align:center;">' . (int) $line["quantity"] . '</td>'
            . '<td style="padding:6px 8px;border-bottom:1px solid #e5eaf0;text-align:right;">KES ' . number_format($line["subtotal"], 2) . '</td>'
            . '</tr>';
    }

    $paymentText = $paymentMethod === "before_delivery"
        ? "You chose to pay before delivery. Your order will be dispatched once Human Matrix has confirmed your payment."
        : "You chose to pay on delivery.";

    $summaryHtml = '<table style="width:100%;border-collapse:collapse;font-size:14px;margin:8px 0 12px;">'
        . '<tr style="background:#f4f7fb;"><th style="padding:6px 8px;text-align:left;">Item</th>'
        . '<th style="padding:6px 8px;">Qty</th><th style="padding:6px 8px;text-align:right;">Amount</th></tr>'
        . $summaryRows
        . '<tr><td colspan="2" style="padding:8px;text-align:right;"><strong>Total</strong></td>'
        . '<td style="padding:8px;text-align:right;"><strong>KES ' . number_format($total, 2) . '</strong></td></tr>'
        . '</table>'
        . '<p style="margin:0 0 6px;"><strong>Facility:</strong> ' . mailEscape($facility["name"]) . '</p>'
        . '<p style="margin:0 0 6px;"><strong>Delivery address:</strong> ' . mailEscape($deliveryAddress) . '</p>'
        . '<p style="margin:0;">' . mailEscape($paymentText) . '</p>';

    // Tell the customer their order was received (in the app and by email).
    // This never blocks the order.
    createNotification(
        $pdo,
        (int) $_SESSION["user_id"],
        "Order placed",
        "Your order " . orderReference($orderId) . " has been placed. "
        . "HumanMatrix will confirm it shortly.",
        "order",
        $summaryHtml
    );

    // Tell the administrators there is a new order to confirm.
    notifyAdmins(
        $pdo,
        "New order received",
        "Order " . orderReference($orderId) . " from " . $facility["name"]
        . " (KES " . number_format($total, 2) . ", "
        . ($paymentMethod === "before_delivery" ? "pay before delivery" : "pay on delivery")
        . ") is waiting to be confirmed."
    );

    // Order placed: clear the cart and the saved form values.
    $_SESSION["cart"] = [];
    unset($_SESSION["checkout_old"]);

    // Pay-before-delivery customers go straight to the M-Pesa payment screen.
    $mpesaHelper = __DIR__ . "/../includes/mpesa_helper.php";

    if ($paymentMethod === "before_delivery" && is_file($mpesaHelper)) {
        require_once $mpesaHelper;

        if (function_exists("mpesaEnabled") && mpesaEnabled()) {
            header("Location: ../customer/pay_mpesa.php?order_id=" . $orderId);
            exit;
        }
    }

    header("Location: order_success.php?id=" . $orderId);
    exit;
} catch (RuntimeException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    redirectWith("view.php", "cart_message", $exception->getMessage());
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log("HumanMatrix place order error: " . $exception->getMessage());

    redirectWith(
        "checkout.php",
        "checkout_error",
        "We couldn't place your order right now. Please try again."
    );
}