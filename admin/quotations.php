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

function quotationEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

function quotationStatusLabel(string $status): string
{
    return ucfirst(str_replace("_", " ", $status));
}

function quotationStatusStyle(string $status): string
{
    $colors = [
        "draft"     => "#64748b",
        "sent"      => "#1d4ed8",
        "accepted"  => "#15803d",
        "declined"  => "#b91c1c",
        "expired"   => "#b45309",
        "cancelled" => "#475569"
    ];

    $color = $colors[$status] ?? "#475569";

    return "display:inline-block;padding:4px 11px;border-radius:12px;"
        . "font-size:0.85em;font-weight:600;color:#fff;background:"
        . $color . ";";
}

$statuses = [
    "draft",
    "sent",
    "accepted",
    "declined",
    "expired",
    "cancelled"
];

$filter = $_GET["status"] ?? "";

if (!is_string($filter) || !in_array($filter, $statuses, true)) {
    $filter = "";
}

$counts = array_fill_keys($statuses, 0);
$quotations = [];
$error = "";

$perPage = 20;
$page = filter_input(INPUT_GET, "page", FILTER_VALIDATE_INT);

if ($page === false || $page === null || $page < 1) {
    $page = 1;
}

$offset = ($page - 1) * $perPage;
$totalQuotations = 0;
$totalPages = 1;

try {
    $countStmt = $pdo->query("
        SELECT status, COUNT(*) AS total
        FROM quotations
        GROUP BY status
    ");

    foreach ($countStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $counts[$row["status"]] = (int) $row["total"];
    }

       $fromSql = "
        FROM quotations q
        INNER JOIN product_enquiries e ON e.id = q.enquiry_id
    ";

    $conditions = [];
    $params = [];

    if ($filter !== "") {
        $conditions[] = "q.status = :status";
        $params[":status"] = $filter;
    }

    $whereSql = "";

    if (!empty($conditions)) {
        $whereSql = " WHERE " . implode(" AND ", $conditions);
    }

    $countFilteredStmt = $pdo->prepare(
        "SELECT COUNT(*) " . $fromSql . $whereSql
    );
    $countFilteredStmt->execute($params);
    $filteredQuotations = (int) $countFilteredStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($filteredQuotations / $perPage));

    if ($page > $totalPages) {
        $page = $totalPages;
    }

    $offset = ($page - 1) * $perPage;

    // Retrieve only the quotations required for this page.
    $fromSql = "
        FROM quotations q
        INNER JOIN product_enquiries e ON e.id = q.enquiry_id
    ";

    $conditions = [];
    $params = [];

    if ($filter !== "") {
        $conditions[] = "q.status = :status";
        $params[":status"] = $filter;
    }

    $whereSql = "";

    if (!empty($conditions)) {
        $whereSql = " WHERE " . implode(" AND ", $conditions);
    }

    // Count quotations matching the selected status.
    $filteredQuotations = (int) $pdo->prepare(
        "SELECT COUNT(*) " . $fromSql . $whereSql
    )->execute($params);

    $countFilteredStmt = $pdo->prepare(
        "SELECT COUNT(*) " . $fromSql . $whereSql
    );
    $countFilteredStmt->execute($params);
    $filteredQuotations = (int) $countFilteredStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($filteredQuotations / $perPage));

    if ($page > $totalPages) {
        $page = $totalPages;
    }

    $offset = ($page - 1) * $perPage;

    // Retrieve only the quotations required for this page.
      $fromSql = "
        FROM quotations q
        INNER JOIN product_enquiries e ON e.id = q.enquiry_id
    ";

    $conditions = [];
    $params = [];

    if ($filter !== "") {
        $conditions[] = "q.status = :status";
        $params[":status"] = $filter;
    }

    $whereSql = "";

    if (!empty($conditions)) {
        $whereSql = " WHERE " . implode(" AND ", $conditions);
    }

    // Count quotations matching the selected status.
    $filteredQuotations = (int) $pdo->prepare(
        "SELECT COUNT(*) " . $fromSql . $whereSql
    )->execute($params);

    $countFilteredStmt = $pdo->prepare(
        "SELECT COUNT(*) " . $fromSql . $whereSql
    );
    $countFilteredStmt->execute($params);
    $filteredQuotations = (int) $countFilteredStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($filteredQuotations / $perPage));

    if ($page > $totalPages) {
        $page = $totalPages;
    }

    $offset = ($page - 1) * $perPage;

    // Retrieve only the quotations required for this page.
    $sql = "
        SELECT
            q.id,
            q.quotation_number,
            q.enquiry_id,
            q.contact_name,
            q.facility_name,
            q.issue_date,
            q.valid_until,
            q.total_amount,
            q.currency,
            q.status,
            q.created_at,
            e.enquiry_number
        " . $fromSql . $whereSql . "
        ORDER BY q.id DESC
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $pdo->prepare($sql);

    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, PDO::PARAM_STR);
    }

    $stmt->bindValue(":limit", $perPage, PDO::PARAM_INT);
    $stmt->bindValue(":offset", $offset, PDO::PARAM_INT);

    $stmt->execute();
    $quotations = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log("Admin quotations dashboard error: " . $exception->getMessage());
    $error = "Quotation records could not be loaded. Please try again.";
}

$totalQuotations = array_sum($counts);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quotation Management - HumanMatrix</title>
    <link rel="stylesheet" href="../assets/css/admin.css">
</head>
<body>

<div class="admin-layout">

    <?php require_once __DIR__ . "/../includes/admin_nav.php"; ?>

    <main class="admin-main">

        <header class="admin-header">
            <h1>Quotation Management</h1>
            <p>Prepare, review and manage customer quotations.</p>
        </header>

        <?php if ($error !== ""): ?>
            <p class="notice error"><?= quotationEscape($error) ?></p>
        <?php endif; ?>

        <section class="product-list-section">
            <h2>Quotation Overview</h2>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px;">

                <a href="quotations.php"
                   style="display:block;padding:16px;background:#fff;border-radius:10px;text-decoration:none;color:inherit;box-shadow:0 2px 8px rgba(0,0,0,.06);">
                    <strong style="display:block;color:#183F27;">All Quotations</strong>
                    <span style="font-size:1.8em;font-weight:700;"><?= $totalQuotations ?></span>
                </a>

                <?php foreach ($statuses as $status): ?>
                    <a href="quotations.php?status=<?= quotationEscape($status) ?>"
                       style="display:block;padding:16px;background:#fff;border-radius:10px;text-decoration:none;color:inherit;box-shadow:0 2px 8px rgba(0,0,0,.06);">
                        <strong style="display:block;color:#183F27;">
                            <?= quotationEscape(quotationStatusLabel($status)) ?>
                        </strong>
                        <span style="font-size:1.8em;font-weight:700;">
                            <?= (int) $counts[$status] ?>
                        </span>
                    </a>
                <?php endforeach; ?>

            </div>
        </section>

        <section class="product-list-section">

            <div style="display:flex;justify-content:space-between;align-items:center;gap:15px;flex-wrap:wrap;">
                <div>
                    <h2>Quotations</h2>
                    <p>
    <?= $filter !== ""
        ? "Showing " . quotationEscape(quotationStatusLabel($filter)) . " quotations."
        : "Showing quotations." ?>
</p>

<p>
    Showing <strong><?= $filteredQuotations === 0 ? 0 : $offset + 1 ?></strong>
    to <strong><?= min($offset + count($quotations), $filteredQuotations) ?></strong>
    of <strong><?= $filteredQuotations ?></strong> matching quotations.
</p>
                </div>

                <a href="enquiries.php" class="primary-button"
                   style="display:inline-block;text-decoration:none;">
                    Review Customer Enquiries
                </a>
            </div>

            <?php if (empty($quotations)): ?>

                <p>No quotations have been created yet.</p>
                <p>
                    To prepare the first quotation, open a customer enquiry
                    and begin the quotation process.
                </p>

            <?php else: ?>

                <div class="table-wrapper">
                    <table class="product-table">
                        <thead>
                            <tr>
                                <th>Quotation No.</th>
                                <th>Enquiry No.</th>
                                <th>Customer / Facility</th>
                                <th>Issue Date</th>
                                <th>Valid Until</th>
                                <th>Total (KES)</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($quotations as $quotation): ?>
                                <tr>
                                    <td>
                                        <strong>
                                            <?= quotationEscape($quotation["quotation_number"]) ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <?= quotationEscape($quotation["enquiry_number"]) ?>
                                    </td>

                                    <td>
                                        <?= quotationEscape(
                                            $quotation["facility_name"]
                                                ?: $quotation["contact_name"]
                                        ) ?>
                                        <br>
                                        <small>
                                            <?= quotationEscape($quotation["contact_name"]) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <?= quotationEscape(
                                            date("d M Y", strtotime($quotation["issue_date"]))
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= quotationEscape(
                                            date("d M Y", strtotime($quotation["valid_until"]))
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= quotationEscape($quotation["currency"]) ?>
                                        <?= number_format((float) $quotation["total_amount"], 2) ?>
                                    </td>

                                    <td>
                                        <span style="<?= quotationEscape(
                                            quotationStatusStyle($quotation["status"])
                                        ) ?>">
                                            <?= quotationEscape(
                                                quotationStatusLabel($quotation["status"])
                                            ) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <a href="quotation_view.php?id=<?= (int) $quotation["id"] ?>">
                                            View
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($totalPages > 1): ?>
                    <?php
                    $pageParams = [];

                    if ($filter !== "") {
                        $pageParams["status"] = $filter;
                    }

                    $pageUrl = "quotations.php?" . http_build_query($pageParams);
                    $startPage = max(1, $page - 2);
                    $endPage = min($totalPages, $page + 2);
                    ?>

                    <nav aria-label="Quotation pagination"
                         style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:20px 0;">

                        <?php if ($page > 1): ?>
                            <a class="secondary-button"
                               href="<?= quotationEscape($pageUrl . "&page=" . ($page - 1)) ?>">
                                Previous
                            </a>
                        <?php endif; ?>

                        <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                            <a href="<?= quotationEscape($pageUrl . "&page=" . $i) ?>"
                               <?= $i === $page
                                   ? 'style="font-weight:700;background:#183F27;color:#fff;padding:8px 12px;border-radius:5px;text-decoration:none;"'
                                   : 'style="padding:8px 12px;border:1px solid #ccc;border-radius:5px;text-decoration:none;"' ?>>
                                <?= $i ?>
                            </a>
                        <?php endfor; ?>

                        <?php if ($page < $totalPages): ?>
                            <a class="secondary-button"
                               href="<?= quotationEscape($pageUrl . "&page=" . ($page + 1)) ?>">
                                Next
                            </a>
                        <?php endif; ?>

                    </nav>
                <?php endif; ?>

            <?php endif; ?>

        </section>

    </main>
</div>

</body>
</html>
