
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

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

function enquiryStatusLabel(string $status): string
{
    return ucfirst(str_replace("_", " ", $status));
}

function enquiryStatusStyle(string $status): string
{
    $colors = [
        "pending" => "#b45309",
        "under_review" => "#1d4ed8",
        "quotation_prepared" => "#0e7490",
        "completed" => "#15803d",
        "cancelled" => "#b91c1c"
    ];

    $color = $colors[$status] ?? "#475569";

    return "display:inline-block;padding:4px 11px;border-radius:12px;"
        . "font-size:0.85em;font-weight:600;color:#fff;background:"
        . $color . ";";
}

$allowedStatuses = [
    "pending",
    "under_review",
    "quotation_prepared",
    "completed",
    "cancelled"
];

$enquiryId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$enquiryId || $enquiryId < 1) {
    header("Location: enquiries.php");
    exit;
}

$message = "";
$error = "";

// Update enquiry status.
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $submittedToken = $_POST["csrf_token"] ?? "";

    if (
        !is_string($submittedToken) ||
        !hash_equals($_SESSION["csrf_token"], $submittedToken)
    ) {
        $error = "Your session token is invalid. Please refresh and try again.";
    } else {

        $newStatus = $_POST["status"] ?? "";

        if (
            !is_string($newStatus) ||
            !in_array($newStatus, $allowedStatuses, true)
        ) {
            $error = "Please select a valid enquiry status.";
        } else {
            try {
                $updateStmt = $pdo->prepare("
                    UPDATE product_enquiries
                    SET status = :status,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = :id
                ");

                $updateStmt->execute([
                    ":status" => $newStatus,
                    ":id" => $enquiryId
                ]);

                $message = "Enquiry status updated successfully.";

            } catch (PDOException $exception) {
                error_log(
                    "Admin enquiry status update error: "
                    . $exception->getMessage()
                );

                $error = "The enquiry status could not be updated.";
            }
        }
    }
}

// Retrieve enquiry details.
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
            id,
            product_id,
            product_name,
            quantity,
            specifications
        FROM product_enquiry_items
        WHERE enquiry_id = :enquiry_id
        ORDER BY id ASC
    ");

    $itemStmt->execute([":enquiry_id" => $enquiryId]);
    $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log(
        "Admin enquiry details error: " . $exception->getMessage()
    );

    $error = "Enquiry details could not be loaded.";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enquiry Details - HumanMatrix</title>
    <link rel="stylesheet" href="../assets/css/admin.css">
</head>
<body>

<div class="admin-layout">

    <?php require_once __DIR__ . "/../includes/admin_nav.php"; ?>

    <main class="admin-main">

        <header class="admin-header">
            <h1>Enquiry Details</h1>
            <p>Review the customer's requested medical equipment and manage the enquiry.</p>
        </header>

        <p>
            <a href="enquiries.php">&larr; Back to Enquiries</a>
        </p>

        <?php if ($message !== ""): ?>
            <p class="notice success"><?= e($message) ?></p>
        <?php endif; ?>

        <?php if ($error !== ""): ?>
            <p class="notice error"><?= e($error) ?></p>
        <?php endif; ?>

        <?php if ($enquiry): ?>

            <section class="product-list-section">

                <h2>Enquiry Information</h2>

                <table class="product-table">
                    <tbody>
                        <tr>
                            <th>Enquiry Reference</th>
                            <td><strong><?= e($enquiry["enquiry_number"]) ?></strong></td>
                        </tr>

                        <tr>
                            <th>Submission Date</th>
                            <td><?= e(date(
                                "d M Y, H:i",
                                strtotime($enquiry["created_at"])
                            )) ?></td>
                        </tr>

                        <tr>
                            <th>Account Type</th>
                            <td><?= e(ucfirst($enquiry["account_type"])) ?></td>
                        </tr>

                        <tr>
                            <th>Customer Name</th>
                            <td><?= e($enquiry["contact_name"]) ?></td>
                        </tr>

                        <tr>
                            <th>Email Address</th>
                            <td><?= e($enquiry["contact_email"]) ?></td>
                        </tr>

                        <tr>
                            <th>Phone Number</th>
                            <td><?= e($enquiry["contact_phone"]) ?></td>
                        </tr>

                        <tr>
                            <th>Facility</th>
                            <td><?= e($enquiry["facility_name"] ?: "Individual customer") ?></td>
                        </tr>

                        <tr>
                            <th>Current Status</th>
                            <td>
                                <span style="<?= e(enquiryStatusStyle($enquiry["status"])) ?>">
                                    <?= e(enquiryStatusLabel($enquiry["status"])) ?>
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>

            </section>

            <section class="product-list-section">

                <h2>Requested Equipment</h2>

                <?php if (empty($items)): ?>

                    <p>No products were recorded under this enquiry.</p>

                <?php else: ?>

                    <div class="table-wrapper">
                        <table class="product-table">

                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th>Quantity</th>
                                    <th>Specifications</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php foreach ($items as $item): ?>
                                    <tr>
                                        <td>
                                            <strong><?= e($item["product_name"]) ?></strong>
                                            <br>
                                            <small>Product ID: <?= (int) $item["product_id"] ?></small>
                                        </td>

                                        <td><?= (int) $item["quantity"] ?></td>

                                        <td>
                                            <?= nl2br(e(
                                                $item["specifications"] ?: "No specifications provided."
                                            )) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>

                        </table>
                    </div>

                <?php endif; ?>

            </section>

            <section class="product-list-section">

                <h2>Customer's Additional Notes</h2>

                <p>
                    <?= $enquiry["notes"]
                        ? nl2br(e($enquiry["notes"]))
                        : "No additional notes provided." ?>
                </p>

            </section>

            <section class="product-list-section">

                <h2>Quotation Management</h2>

                <?php if (
                    $enquiry["status"] !== "cancelled"
                    && !empty($items)
                ): ?>

                    <p>
                        Prepare a quotation using the equipment requested
                        in this customer enquiry.
                    </p>

                    <a href="quotation_create.php?enquiry_id=<?= (int) $enquiryId ?>"
                       class="primary-button"
                       style="display:inline-block;text-decoration:none;">
                        Prepare Quotation
                    </a>

                <?php else: ?>

                    <p>
                        A quotation cannot be prepared for this enquiry
                        because it is cancelled or has no requested equipment.
                    </p>

                <?php endif; ?>

            </section>

            <section class="product-list-section">

                <h2>Manage Enquiry Status</h2>

                <form method="POST"
                      action="enquiry_view.php?id=<?= (int) $enquiryId ?>">

                    <input type="hidden"
                           name="csrf_token"
                           value="<?= e($_SESSION["csrf_token"]) ?>">

                    <div class="form-group">
                        <label for="status">Update Status</label>

                        <select name="status" id="status" required>
                            <?php foreach ($allowedStatuses as $status): ?>
                                <option value="<?= e($status) ?>"
                                    <?= $enquiry["status"] === $status ? "selected" : "" ?>>
                                    <?= e(enquiryStatusLabel($status)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <button type="submit" class="primary-button">
                        Update Enquiry Status
                    </button>

                </form>

            </section>

        <?php endif; ?>

    </main>

</div>

</body>
</html>
