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

require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../includes/notifications.php";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit("Method not allowed.");
}

$userId = (int) $_SESSION["user_id"];

$quotationId = filter_input(
    INPUT_POST,
    "quotation_id",
    FILTER_VALIDATE_INT
);

$response = $_POST["response"] ?? "";
$csrfToken = $_POST["csrf_token"] ?? "";

if (!$quotationId || $quotationId < 1) {
    http_response_code(400);
    exit("Invalid quotation reference.");
}

if (
    !is_string($csrfToken)
    || empty($_SESSION["csrf_token"])
    || !hash_equals($_SESSION["csrf_token"], $csrfToken)
) {
    http_response_code(403);
    exit("Invalid security token. Please refresh the page and try again.");
}

if (!in_array($response, ["accepted", "declined"], true)) {
    http_response_code(400);
    exit("Invalid quotation response.");
}

try {
    $pdo->beginTransaction();

    // Lock the quotation and verify that it belongs to this customer.
    $stmt = $pdo->prepare("
        SELECT
            q.id,
            q.quotation_number,
            q.status,
            q.valid_until,
            e.user_id,
            e.enquiry_number
        FROM quotations q
        INNER JOIN product_enquiries e ON e.id = q.enquiry_id
        WHERE q.id = :quotation_id
          AND e.user_id = :user_id
        LIMIT 1
        FOR UPDATE
    ");

    $stmt->execute([
        ":quotation_id" => $quotationId,
        ":user_id" => $userId
    ]);

    $quotation = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$quotation) {
        $pdo->rollBack();
        http_response_code(404);
        exit("Quotation not found.");
    }

    // Only sent quotations that are still valid may receive a response.
    if (
        $quotation["status"] !== "sent"
        || $quotation["valid_until"] < date("Y-m-d")
    ) {
        $pdo->rollBack();

        header(
            "Location: my_quotation_details.php?id="
            . $quotationId . "&response=unavailable"
        );
        exit;
    }

    $responseText = $response === "accepted"
        ? "Accepted by customer."
        : "Declined by customer.";

    $update = $pdo->prepare("
        UPDATE quotations
        SET
            status = :status,
            customer_response = :customer_response,
            responded_at = NOW()
        WHERE id = :quotation_id
          AND status = 'sent'
    ");

    $update->execute([
        ":status" => $response,
        ":customer_response" => $responseText,
        ":quotation_id" => $quotationId
    ]);

    if ($update->rowCount() !== 1) {
        throw new RuntimeException("Quotation response could not be saved.");
    }

    $pdo->commit();

    // Notify administrators only after the response has been committed.
    $action = $response === "accepted" ? "accepted" : "declined";

    notifyAdmins(
        $pdo,
        "Customer quotation response",
        "A customer has " . $action
            . " quotation " . $quotation["quotation_number"]
            . " for enquiry " . $quotation["enquiry_number"] . ".",
        "quotation"
    );

    header(
        "Location: my_quotation_details.php?id="
        . $quotationId . "&response=success"
    );
    exit;

} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        "HumanMatrix customer quotation response error: "
        . $exception->getMessage()
    );

    header(
        "Location: my_quotation_details.php?id="
        . $quotationId . "&response=error"
    );
    exit;
}
