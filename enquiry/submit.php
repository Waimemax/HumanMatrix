
<?php
require_once __DIR__ . "/../includes/session.php";
require_once __DIR__ . "/../includes/auth_guard.php";
humanMatrixValidateSession("../auth/login.php");

// 1. Confirm customer login.
if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role"] ?? "") !== "customer") {
    header("Location: ../admin/dashboard.php");
    exit;
}

// 2. Accept POST requests only.
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: view.php");
    exit;
}

// 3. Validate CSRF token.
$submittedToken = $_POST["csrf_token"] ?? "";
$sessionToken = $_SESSION["csrf_token"] ?? "";

if (
    !is_string($submittedToken) ||
    !is_string($sessionToken) ||
    $sessionToken === "" ||
    !hash_equals($sessionToken, $submittedToken)
) {
    $_SESSION["enquiry_message"] =
        "Your session token was invalid. Please try again.";
    $_SESSION["enquiry_message_type"] = "error";

    header("Location: view.php");
    exit;
}

// 4. Confirm that the enquiry basket contains products.
$basket = $_SESSION["enquiry_basket"] ?? [];

if (!is_array($basket) || empty($basket)) {
    $_SESSION["enquiry_message"] =
        "Your enquiry basket is empty. Please add products first.";
    $_SESSION["enquiry_message_type"] = "error";

    header("Location: view.php");
    exit;
}

require_once __DIR__ . "/../config/database.php";

try {

    // 5. Retrieve the customer's registered details.
    $userStmt = $pdo->prepare("
        SELECT
            u.id,
            u.full_name,
            u.email,
            u.phone,
            u.account_type,
            u.facility_id,
            u.facility_name_requested,
            u.status,
            f.name AS facility_name
        FROM users u
        LEFT JOIN facilities f ON f.id = u.facility_id
        WHERE u.id = :user_id
        LIMIT 1
    ");

    $userStmt->execute([
        ":user_id" => (int) $_SESSION["user_id"]
    ]);

    $user = $userStmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || $user["status"] !== "active") {
        $_SESSION["enquiry_message"] =
            "Your account could not be verified. Please contact HumanMatrix.";
        $_SESSION["enquiry_message_type"] = "error";

        header("Location: view.php");
        exit;
    }

    // 6. Validate customer account classification.
    if (!in_array(
        $user["account_type"],
        ["individual", "institutional"],
        true
    )) {
        throw new RuntimeException("Invalid customer account classification.");
    }

    // 7. Validate basket product IDs and quantities.
    $quantities = [];

    foreach ($basket as $productId => $basketItem) {

        $productId = filter_var(
            $productId,
            FILTER_VALIDATE_INT
        );

        $quantity = is_array($basketItem)
            ? filter_var(
                $basketItem["quantity"] ?? null,
                FILTER_VALIDATE_INT
            )
            : false;

        if (
            $productId === false ||
            $productId === null ||
            $productId < 1 ||
            $quantity === false ||
            $quantity === null ||
            $quantity < 1 ||
            $quantity > 100000
        ) {
            throw new RuntimeException(
                "One or more enquiry basket items have invalid quantities."
            );
        }

        $quantities[$productId] = $quantity;
    }

    if (empty($quantities)) {
        throw new RuntimeException("No valid enquiry products were found.");
    }

    // 8. Retrieve and verify all requested products.
    $productIds = array_keys($quantities);

    $placeholders = implode(
        ",",
        array_fill(0, count($productIds), "?")
    );

    $productStmt = $pdo->prepare("
        SELECT id, name, specifications
        FROM products
        WHERE id IN ($placeholders)
        AND status = 'active'
    ");

    $productStmt->execute($productIds);

    $products = $productStmt->fetchAll(PDO::FETCH_ASSOC);

    if (count($products) !== count($productIds)) {
        throw new RuntimeException(
            "Some products in your enquiry basket are no longer available. Please review your basket."
        );
    }

    // 9. Determine the facility name for institutional enquiries.
    $facilityName = null;

    if ($user["account_type"] === "institutional") {

        $facilityName = $user["facility_name"]
            ?: $user["facility_name_requested"];

        if (!$facilityName) {
            throw new RuntimeException(
                "Your institutional facility details are incomplete. Please update your profile."
            );
        }
    }

    // 10. Generate a unique enquiry reference.
    $enquiryNumber = null;

    $referenceStmt = $pdo->prepare("
        SELECT id
        FROM product_enquiries
        WHERE enquiry_number = :enquiry_number
        LIMIT 1
    ");

    for ($attempt = 0; $attempt < 5; $attempt++) {

        $candidate = "ENQ-" . date("Ymd") . "-"
            . strtoupper(bin2hex(random_bytes(3)));

        $referenceStmt->execute([
            ":enquiry_number" => $candidate
        ]);

        if (!$referenceStmt->fetch()) {
            $enquiryNumber = $candidate;
            break;
        }
    }

    if ($enquiryNumber === null) {
        throw new RuntimeException(
            "Unable to generate an enquiry reference. Please try again."
        );
    }

    // 11. Save enquiry and its products in one transaction.
    $pdo->beginTransaction();

    $enquiryStmt = $pdo->prepare("
        INSERT INTO product_enquiries (
            enquiry_number,
            user_id,
            account_type,
            facility_id,
            facility_name,
            contact_name,
            contact_email,
            contact_phone,
            notes,
            status
        ) VALUES (
            :enquiry_number,
            :user_id,
            :account_type,
            :facility_id,
            :facility_name,
            :contact_name,
            :contact_email,
            :contact_phone,
            :notes,
            'pending'
        )
    ");

    $enquiryStmt->execute([
        ":enquiry_number" => $enquiryNumber,
        ":user_id" => (int) $user["id"],
        ":account_type" => $user["account_type"],
        ":facility_id" => $user["account_type"] === "institutional"
            ? $user["facility_id"]
            : null,
        ":facility_name" => $facilityName,
        ":contact_name" => $user["full_name"],
        ":contact_email" => $user["email"],
        ":contact_phone" => $user["phone"],
        ":notes" => null
    ]);

    $enquiryId = (int) $pdo->lastInsertId();

    // 12. Save each requested product.
    $itemStmt = $pdo->prepare("
        INSERT INTO product_enquiry_items (
            enquiry_id,
            product_id,
            product_name,
            quantity,
            specifications
        ) VALUES (
            :enquiry_id,
            :product_id,
            :product_name,
            :quantity,
            :specifications
        )
    ");

    foreach ($products as $product) {

        $productId = (int) $product["id"];

        $itemStmt->execute([
            ":enquiry_id" => $enquiryId,
            ":product_id" => $productId,
            ":product_name" => $product["name"],
            ":quantity" => $quantities[$productId],
            ":specifications" => $product["specifications"]
        ]);
    }

    // 13. Commit the database transaction.
    $pdo->commit();

    // Clear basket only after successful database submission.
    $_SESSION["enquiry_basket"] = [];

    $_SESSION["enquiry_message"] =
        "Your enquiry has been submitted successfully. Reference: "
        . $enquiryNumber;

    $_SESSION["enquiry_message_type"] = "success";

    $_SESSION["last_enquiry_number"] = $enquiryNumber;

    header("Location: confirmation.php");
    exit;

} catch (Throwable $exception) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        "HumanMatrix enquiry submission error: "
        . $exception->getMessage()
    );

    $_SESSION["enquiry_message"] =
        $exception instanceof RuntimeException
            ? $exception->getMessage()
            : "We could not submit your enquiry. Please try again.";

    $_SESSION["enquiry_message_type"] = "error";

    header("Location: view.php");
    exit;
}
