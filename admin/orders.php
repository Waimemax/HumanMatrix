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

require_once "../config/database.php";

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

function statusBadgeStyle(string $status): string
{
    $colors = [
        "pending"   => "#b45309",
        "confirmed" => "#1d4ed8",
        "processing" => "#0e7490",
        "dispatched" => "#7c3aed",
        "in_transit" => "#6d28d9",
        "delivered" => "#15803d",
        "cancelled" => "#b91c1c",
    ];

    $color = $colors[$status] ?? "#475569";

    return "display:inline-block; padding:2px 10px; border-radius:12px; "
         . "font-size:0.85em; font-weight:600; color:#fff; background:" . $color . ";";
}

function statusLabel(string $status): string
{
    return ucfirst(str_replace("_", " ", $status));
}

$statuses = ["pending", "confirmed", "processing", "dispatched", "in_transit", "delivered", "cancelled"];

// Status and search filters.
$filter = $_GET["status"] ?? "";
if (!is_string($filter) || !in_array($filter, $statuses, true)) {
    $filter = "";
}

$search = trim((string) ($_GET["search"] ?? ""));
if (mb_strlen($search) > 100) {
    $search = mb_substr($search, 0, 100);
}

$orders = [];
$counts = array_fill_keys($statuses, 0);
$error = "";

$perPage = 20;
$page = filter_input(INPUT_GET, "page", FILTER_VALIDATE_INT);

if ($page === false || $page === null || $page < 1) {
    $page = 1;
}

$offset = ($page - 1) * $perPage;
$totalOrders = 0;
$totalPages = 1;

try {
    // Count all orders by status for the dashboard summary.
    $countStmt = $pdo->query("
        SELECT status, COUNT(*) AS total
        FROM orders
        GROUP BY status
    ");

    foreach ($countStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($counts[$row["status"]])) {
            $counts[$row["status"]] = (int) $row["total"];
        }
    }

        $fromSql = "
        FROM orders o
        INNER JOIN users u ON u.id = o.user_id
        LEFT JOIN quotations q ON q.id = o.quotation_id
    ";

    $conditions = [];
    $params = [];

    if ($filter !== "") {
        $conditions[] = "o.status = :status";
        $params[":status"] = $filter;
    }

    if ($search !== "") {
        $conditions[] = "(
            o.order_number LIKE :search_order
            OR u.full_name LIKE :search_name
            OR o.contact_phone LIKE :search_phone
        )";

        $searchTerm = "%" . $search . "%";
        $params[":search_order"] = $searchTerm;
        $params[":search_name"] = $searchTerm;
        $params[":search_phone"] = $searchTerm;
    }

    $whereSql = "";

    if (!empty($conditions)) {
        $whereSql = " WHERE " . implode(" AND ", $conditions);
    }

    // Count all records matching the selected filters.
    $countStmt = $pdo->prepare(
        "SELECT COUNT(*) " . $fromSql . $whereSql
    );

    $countStmt->execute($params);
    $totalOrders = (int) $countStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($totalOrders / $perPage));

    // Keep the requested page within the available range.
    if ($page > $totalPages) {
        $page = $totalPages;
    }

    $offset = ($page - 1) * $perPage;

    // Retrieve only the records required for the current page.
    $sql = "
        SELECT
            o.id,
            o.order_number,
            o.facility_name,
            o.contact_phone,
            o.total_amount,
            o.payment_method,
            o.payment_status,
            o.status,
            o.created_at,
            u.full_name AS customer_name,
            u.account_type,
            q.quotation_number,
            (
                SELECT COUNT(*)
                FROM order_items i
                WHERE i.order_id = o.id
            ) AS item_count
        " . $fromSql . $whereSql . "
        ORDER BY o.id DESC
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $pdo->prepare($sql);

    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, PDO::PARAM_STR);
    }

    $stmt->bindValue(":limit", $perPage, PDO::PARAM_INT);
    $stmt->bindValue(":offset", $offset, PDO::PARAM_INT);

    $stmt->execute();
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log("Admin orders list error: " . $exception->getMessage());
    $error = "The orders could not be loaded. Please try again.";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Orders Management - Human Matrix</title>
    <link rel="stylesheet" href="../assets/css/admin.css">
</head>
<body>

<div class="admin-layout">

    <?php require_once "../includes/admin_nav.php"; ?>

    <main class="admin-main">

        <header class="admin-header">
            <h1>Orders Management</h1>
            <p>Review customer orders and update their status.</p>
        </header>

        <?php if ($error !== ""): ?>
            <p class="notice error"><?= e($error) ?></p>
        <?php endif; ?>

        <section class="product-list-section">

            <h2>Order Overview</h2>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(135px,1fr));gap:12px;margin:18px 0;">
                <a href="orders.php" style="text-decoration:none;color:inherit;">
                    <div style="padding:16px;border-radius:10px;background:#183F27;color:#fff;">
                        <small>Total Orders</small>
                        <h2 style="margin:8px 0 0;"><?= array_sum($counts) ?></h2>
                    </div>
                </a>

                <?php foreach ($statuses as $status): ?>
                    <a href="orders.php?status=<?= e($status) ?>" style="text-decoration:none;color:inherit;">
                        <div style="padding:16px;border-radius:10px;background:#f4f0e8;border:1px solid #ddd;">
                            <small><?= e(statusLabel($status)) ?></small>
                            <h2 style="margin:8px 0 0;color:#183F27;"><?= $counts[$status] ?></h2>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>

            <form method="GET" action="orders.php"
                  style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:20px 0;">
                <?php if ($filter !== ""): ?>
                    <input type="hidden" name="status" value="<?= e($filter) ?>">
                <?php endif; ?>

                <input type="search" name="search"
                       value="<?= e($search) ?>"
                       maxlength="100"
                       placeholder="Search order number, customer or phone"
                       style="flex:1;min-width:220px;padding:11px;border:1px solid #ccc;border-radius:6px;">

                <button type="submit" class="primary-button">Search Orders</button>

                <?php if ($search !== ""): ?>
                    <a href="orders.php<?= $filter !== "" ? "?status=" . urlencode($filter) : "" ?>">
                        Clear Search
                    </a>
                <?php endif; ?>
            </form>

            <p style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;">
                <a href="orders.php<?= $search !== "" ? "?search=" . urlencode($search) : "" ?>"
                   <?= $filter === "" ? 'style="font-weight:700;"' : "" ?>>
                    All Orders
                </a>

                <?php foreach ($statuses as $status): ?>
                    <a href="orders.php?status=<?= e($status) ?><?= $search !== "" ? "&search=" . urlencode($search) : "" ?>"
                       <?= $filter === $status ? 'style="font-weight:700;"' : "" ?>>
                        <?= e(statusLabel($status)) ?>
                    </a>
                <?php endforeach; ?>
            </p>

           <p>
    Showing <strong><?= $totalOrders === 0 ? 0 : $offset + 1 ?></strong>
    to <strong><?= min($offset + count($orders), $totalOrders) ?></strong>
    of <strong><?= $totalOrders ?></strong> matching order(s)
</p>

            <?php if (count($orders) === 0): ?>
                <p>No orders found.</p>
            <?php else: ?>

            <div class="table-wrapper">
                <table class="product-table">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Customer</th>
                            <th>Facility</th>
                            <th>Quotation</th>
                            <th>Phone</th>
                            <th>Items</th>
                            <th>Total</th>
                            <th>Payment</th>
                            <th>Status</th>
                            <th>Placed</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($orders as $order): ?>
                        <tr>
                            <td>
                                <strong><?= e($order["order_number"]) ?></strong>
                            </td>
                            <td>
                                <?= e($order["customer_name"]) ?><br>
                                <small><?= e(ucfirst($order["account_type"])) ?></small>
                            </td>
                            <td>
                                <?= e($order["facility_name"] ?: "Individual customer") ?>
                            </td>
                            <td>
                                <?= e($order["quotation_number"] ?: "—") ?>
                            </td>
                            <td><?= e($order["contact_phone"]) ?></td>
                            <td><?= (int) $order["item_count"] ?></td>
                            <td>KES <?= number_format((float) $order["total_amount"], 2) ?></td>
                            <td>
                                <?= $order["payment_method"] === "before_delivery" ? "Before delivery" : "On delivery" ?><br>
                                <small><strong><?= $order["payment_status"] === "paid" ? "Paid" : "Unpaid" ?></strong></small>
                            </td>
                            <td>
                                <span style="<?= e(statusBadgeStyle($order["status"])) ?>">
                                    <?= e(statusLabel($order["status"])) ?>
                                </span>
                            </td>
                            <td><?= e(date("d M Y, H:i", strtotime($order["created_at"]))) ?></td>
                            <td>
                                <a class="secondary-button"
                                   href="order_view.php?id=<?= (int) $order["id"] ?>">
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

                if ($search !== "") {
                    $pageParams["search"] = $search;
                }

                $pageUrl = "orders.php?" . http_build_query($pageParams);
                $startPage = max(1, $page - 2);
                $endPage = min($totalPages, $page + 2);
                ?>

                <nav aria-label="Orders pagination"
                     style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:20px 0;">

                    <?php if ($page > 1): ?>
                        <a class="secondary-button"
                           href="<?= e($pageUrl . "&page=" . ($page - 1)) ?>">
                            Previous
                        </a>
                    <?php endif; ?>

                    <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                        <a href="<?= e($pageUrl . "&page=" . $i) ?>"
                           <?= $i === $page
                               ? 'style="font-weight:700;background:#183F27;color:#fff;padding:8px 12px;border-radius:5px;text-decoration:none;"'
                               : 'style="padding:8px 12px;border:1px solid #ccc;border-radius:5px;text-decoration:none;"' ?>>
                            <?= $i ?>
                        </a>
                    <?php endfor; ?>

                    <?php if ($page < $totalPages): ?>
                        <a class="secondary-button"
                           href="<?= e($pageUrl . "&page=" . ($page + 1)) ?>">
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