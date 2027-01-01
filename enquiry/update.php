
<?php
require_once __DIR__ . "/../includes/session.php";
require_once __DIR__ . "/../includes/auth_guard.php";
humanMatrixValidateSession("../auth/login.php");

// Require customer login.
if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role"] ?? "") !== "customer") {
    header("Location: ../admin/dashboard.php");
    exit;
}

// Accept POST requests only.
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: view.php");
    exit;
}

// Validate CSRF token.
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

    header("Location: view.php");
    exit;
}

// Ensure the enquiry basket is an array.
if (
    !isset($_SESSION["enquiry_basket"]) ||
    !is_array($_SESSION["enquiry_basket"])
) {
    $_SESSION["enquiry_basket"] = [];
}

$action = $_POST["action"] ?? "";

switch ($action) {

    case "update":

        $productId = filter_var(
            $_POST["product_id"] ?? null,
            FILTER_VALIDATE_INT
        );

        $quantity = filter_var(
            $_POST["quantity"] ?? null,
            FILTER_VALIDATE_INT
        );

        if (
            $productId === false ||
            $productId === null ||
            $productId < 1 ||
            $quantity === false ||
            $quantity === null ||
            $quantity < 1 ||
            $quantity > 100000
        ) {
            $_SESSION["enquiry_message"] =
                "Please enter a valid product and quantity.";
            $_SESSION["enquiry_message_type"] = "error";

            break;
        }

        if (!isset($_SESSION["enquiry_basket"][$productId])) {
            $_SESSION["enquiry_message"] =
                "This product is not in your enquiry basket.";
            $_SESSION["enquiry_message_type"] = "error";

            break;
        }

        $_SESSION["enquiry_basket"][$productId]["quantity"] = $quantity;

        $_SESSION["enquiry_message"] =
            "Product quantity updated successfully.";
        $_SESSION["enquiry_message_type"] = "success";

        break;


    case "remove":

        $productId = filter_var(
            $_POST["product_id"] ?? null,
            FILTER_VALIDATE_INT
        );

        if (
            $productId === false ||
            $productId === null ||
            $productId < 1
        ) {
            $_SESSION["enquiry_message"] =
                "Invalid product selected.";
            $_SESSION["enquiry_message_type"] = "error";

            break;
        }

        if (isset($_SESSION["enquiry_basket"][$productId])) {

            unset($_SESSION["enquiry_basket"][$productId]);

            $_SESSION["enquiry_message"] =
                "Product removed from your enquiry basket.";
            $_SESSION["enquiry_message_type"] = "success";

        } else {

            $_SESSION["enquiry_message"] =
                "This product was not found in your enquiry basket.";
            $_SESSION["enquiry_message_type"] = "error";
        }

        break;


    case "clear":

        $_SESSION["enquiry_basket"] = [];

        $_SESSION["enquiry_message"] =
            "Your enquiry basket has been cleared.";
        $_SESSION["enquiry_message_type"] = "success";

        break;


    default:

        $_SESSION["enquiry_message"] =
            "Invalid enquiry basket action.";
        $_SESSION["enquiry_message_type"] = "error";

        break;
}

header("Location: view.php");
exit;
