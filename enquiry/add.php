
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
    header("Location: ../customer/product.php");
    exit;
}

// Verify CSRF token.
$submittedToken = $_POST["csrf_token"] ?? "";
$sessionToken = $_SESSION["csrf_token"] ?? "";

if (
    !is_string($submittedToken) ||
    !is_string($sessionToken) ||
    $sessionToken === "" ||
    !hash_equals($sessionToken, $submittedToken)
) {
    $_SESSION["enquiry_message"] = "Your session token was invalid. Please try again.";
    $_SESSION["enquiry_message_type"] = "error";

    header("Location: ../customer/product.php");
    exit;
}

$productId = filter_input(INPUT_POST, "product_id", FILTER_VALIDATE_INT);
$quantity = filter_input(INPUT_POST, "quantity", FILTER_VALIDATE_INT);

if (
    $productId === false ||
    $productId === null ||
    $productId < 1 ||
    $quantity === false ||
    $quantity === null ||
    $quantity < 1 ||
    $quantity > 100000
) {
    $_SESSION["enquiry_message"] = "Please enter a valid product and quantity.";
    $_SESSION["enquiry_message_type"] = "error";

    header("Location: ../customer/product.php");
    exit;
}

require_once __DIR__ . "/../config/database.php";

try {
    $stmt = $pdo->prepare("
        SELECT id, name, pricing_type, stock_quantity
        FROM products
        WHERE id = :id AND status = 'active'
        LIMIT 1
    ");

    $stmt->execute([":id" => $productId]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$product) {
        $_SESSION["enquiry_message"] = "This product is unavailable.";
        $_SESSION["enquiry_message_type"] = "error";
    } else {
        if (
            !isset($_SESSION["enquiry_basket"]) ||
            !is_array($_SESSION["enquiry_basket"])
        ) {
            $_SESSION["enquiry_basket"] = [];
        }

        $currentQuantity = (int) (
            $_SESSION["enquiry_basket"][$productId]["quantity"] ?? 0
        );

        $_SESSION["enquiry_basket"][$productId] = [
            "quantity" => $currentQuantity + $quantity
        ];

        $_SESSION["enquiry_message"] =
            $product["name"] . " added to your enquiry basket.";

        $_SESSION["enquiry_message_type"] = "success";
    }
} catch (PDOException $exception) {
    error_log("HumanMatrix enquiry add error: " . $exception->getMessage());

    $_SESSION["enquiry_message"] =
        "We couldn't add this product right now. Please try again.";

    $_SESSION["enquiry_message_type"] = "error";
}

header("Location: ../customer/product.php");
exit;
