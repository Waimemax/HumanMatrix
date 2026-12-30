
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

    return "display:inline-block;padding:3px 10px;border-radius:12px;"
        . "font-size:0.85em;font-weight:600;color:#fff;background:"
        . $color . ";";
}

$statuses = [
    "pending",
    "under_review",
    "quotation_prepared",
    "completed",
    "cancelled"
];

$filter = $_GET["status"] ?? "";

if (!is_string($filter) || !in_array($filter, $statuses, true)) {
    $filter = "";
}

$enquiries = [];
$counts = array_fill_keys($statuses, 0);
$error = "";

try {
    // Count enquiries under each status.
    $countStmt = $pdo->query("
        SELECT status, COUNT(*) AS total
        FROM product_enquiries
        GROUP BY status
    ");

    foreach ($countStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $counts[$row["status"]] = (int) $row["total"];
    }

    // Retrieve enquiries and the number of products requested.
    $sql = "
        SELECT
            e.id,
            e.enquiry_number,
            e.account_type,
            e.facility_name,
            e.contact_name,
            e.contact_email,
            e.contact_phone,
            e.status,
            e.created_at,
            (
                SELECT COUNT(*)
                FROM product_enquiry_items i
                WHERE i.enquiry_id = e.id
            ) AS item_count
        FROM product_enquiries e
    ";

    $params = [];

    if ($filter !== "") {
        $sql .= " WHERE e.status = :status";
        $params[":status"] = $filter;
    }

    $sql .= " ORDER BY e.id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $enquiries = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log("Admin enquiries list error: " . $exception->getMessage());
    $error = "Enquiries could not be loaded. Please try again.";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enquiries Management - HumanMatrix</title>
    <link rel="stylesheet" href="../assets/css/admin.css">
</head>
<body>

<div class="admin-layout">

    <?php require_once __DIR__ . "/../includes/admin_nav.php"; ?>

    <main class="admin-main">

        <header class="admin-header">
            <h1>Enquiries Management</h1>
            <p>Review customer requests for medical equipment, pricing and availability.</p>
        </header>

        <?php if ($error !== ""): ?>
            <p class="notice error"><?= e($error) ?></p>
        <?php endif; ?>

        <section class="product-list-section">

            <h2>Enquiry Status</h2>

            <p style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;">
                <a href="enquiries.php"
                   <?= $filter === "" ? 'style="font-weight:700;"' : "" ?>>
                    All (<?= array_sum($counts) ?>)
                </a>

                <?php foreach ($statuses as $status): ?>
                    <a href="enquiries.php?status=<?= e($status) ?>"
                       <?= $filter === $status ? 'style="font-weight:700;"' : "" ?>>
                        <?= e(enquiryStatusLabel($status)) ?>
                        (<?= $counts[$status] ?>)
                    </a>
                <?php endforeach; ?>
            </p>

            <p>
                Showing: <strong><?= count($enquiries) ?></strong>
                enquiry/enquiries
            </p>

            <?php if (empty($enquiries)): ?>

                <p>No enquiries found for this selection.</p>

            <?php else: ?>

                <div class="table-wrapper">
                    <table class="product-table">

                        <thead>
                            <tr>
                                <th>Enquiry Reference</th>
                                <th>Customer</th>
                                <th>Account Type</th>
                                <th>Facility</th>
                                <th>Contact</th>
                                <th>Products</th>
                                <th>Status</th>
                                <th>Date Received</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php foreach ($enquiries as $enquiry): ?>

                                <tr>
                                    <td>
                                        <strong>
                                            <?= e($enquiry["enquiry_number"]) ?>
                                        </strong>
                                    </td>

                                    <td><?= e($enquiry["contact_name"]) ?></td>

                                    <td>
                                        <?= e(ucfirst($enquiry["account_type"])) ?>
                                    </td>

                                    <td>
                                        <?= e($enquiry["facility_name"] ?: "Individual customer") ?>
                                    </td>

                                    <td>
                                        <?= e($enquiry["contact_phone"]) ?><br>
                                        <small><?= e($enquiry["contact_email"]) ?></small>
                                    </td>

                                    <td><?= (int) $enquiry["item_count"] ?></td>

                                    <td>
                                        <span style="<?= e(enquiryStatusStyle($enquiry["status"])) ?>">
                                            <?= e(enquiryStatusLabel($enquiry["status"])) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= e(date(
                                            "d M Y, H:i",
                                            strtotime($enquiry["created_at"])
                                        )) ?>
                                    </td>

                                    <td>
                                        <a class="secondary-button"
                                           href="enquiry_view.php?id=<?= (int) $enquiry["id"] ?>">
                                            View
                                        </a>
                                    </td>
                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>
                </div>

            <?php endif; ?>

        </section>

    </main>

</div>

</body>
</html>
