
<?php
require_once __DIR__ . "/../includes/logout_form.php";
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

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// Retrieve enquiry messages.
$enquiryMessage = $_SESSION["enquiry_message"] ?? "";
$enquiryMessageType = $_SESSION["enquiry_message_type"] ?? "success";

unset(
    $_SESSION["enquiry_message"],
    $_SESSION["enquiry_message_type"]
);

require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../includes/notifications.php";

$unreadCount = unreadNotificationCount(
    $pdo,
    (int) $_SESSION["user_id"]
);

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

$basket = $_SESSION["enquiry_basket"] ?? [];
$items = [];
$error = false;

$enquiryCount = is_array($basket) ? count($basket) : 0;

if (is_array($basket) && !empty($basket)) {
    try {
        $ids = array_map("intval", array_keys($basket));
        $ids = array_filter($ids, fn($id) => $id > 0);

        if (!empty($ids)) {
            $placeholders = implode(
                ",",
                array_fill(0, count($ids), "?")
            );

            $stmt = $pdo->prepare("
                SELECT id, name, price, pricing_type, stock_quantity
                FROM products
                WHERE id IN ($placeholders)
                AND status = 'active'
            ");

            $stmt->execute(array_values($ids));

            $validIds = [];

            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $productId = (int) $row["id"];
                $quantity = (int) (
                    $basket[$productId]["quantity"] ?? 0
                );

                if ($quantity < 1 || $quantity > 100000) {
                    continue;
                }

                $validIds[] = $productId;

                $items[] = [
                    "id" => $productId,
                    "name" => $row["name"],
                    "price" => (float) $row["price"],
                    "pricing_type" => $row["pricing_type"],
                    "quantity" => $quantity,
                    "stock" => (int) $row["stock_quantity"]
                ];
            }

            // Remove products that are no longer active.
            foreach (array_keys($basket) as $basketId) {
                if (!in_array((int) $basketId, $validIds, true)) {
                    unset($_SESSION["enquiry_basket"][$basketId]);
                }
            }
        }
    } catch (PDOException $exception) {
        error_log(
            "HumanMatrix enquiry basket error: " .
            $exception->getMessage()
        );

        $error = true;
    }
}

$enquiryCount = count($items);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Enquiry Basket | HumanMatrix</title>

    <link rel="stylesheet" href="../assets/css/customer.css?v=20261223-3">
</head>

<body>

<header class="catalogue-header">

    <a class="catalogue-brand" href="../customer/dashboard.php" aria-label="HumanMatrix Customer Dashboard">
        <img src="../assets/images/humanmatrix-logo.png"
             alt="HumanMatrix Advanced Medical Devices"
             class="catalogue-logo">
    </a>

    <nav class="catalogue-nav">

        <a href="../customer/dashboard.php">Dashboard</a>

        <a href="../customer/product.php">Equipment</a>

        <a href="../cart/view.php">Cart</a>

        <a class="active" href="view.php">
            Enquiry Basket
            <?= $enquiryCount > 0 ? " (" . $enquiryCount . ")" : "" ?>
        </a>

        <a href="../customer/orders.php">My Orders</a>
        <a href="../customer/my_enquiries.php">My Enquiries</a>

        <a href="../customer/notifications.php">
            Notifications
            <?= $unreadCount > 0 ? " (" . $unreadCount . ")" : "" ?>
        </a>

        <a href="../customer/profile.php">Profile</a>

        <?php
        renderLogoutForm(
            "../auth/logout.php",
            "catalogue-logout",
            "Logout"
        );
        ?>

    </nav>

</header>

<main class="catalogue-main">

    <section class="catalogue-section">

        <div class="catalogue-section-heading">

            <div>
                <h2>Your Enquiry Basket</h2>

                <p>
                    Review the medical equipment you wish to enquire about
                    before submitting your request for pricing and availability.
                </p>
            </div>

        </div>

        <?php if ($enquiryMessage !== ""): ?>

            <div class="catalogue-message" role="status">
                <?= e($enquiryMessage) ?>
            </div>

        <?php endif; ?>

        <?php if ($error): ?>

            <div class="catalogue-message">
                We couldn't load your enquiry basket.
                Please try again later.
            </div>

        <?php elseif (empty($items)): ?>

            <div class="catalogue-message">

                <h3>Your enquiry basket is empty</h3>

                <p>
                    Browse our medical equipment catalogue and add
                    products you would like to enquire about.
                </p>

                <p>
                    <a href="../customer/product.php">
                        Browse Equipment
                    </a>
                </p>

            </div>

        <?php else: ?>

            <div style="overflow-x:auto;">

                <table style="width:100%;border-collapse:collapse;">

                    <thead>

                        <tr style="text-align:left;border-bottom:1px solid #ccc;">

                            <th style="padding:10px;">Product</th>

                            <th style="padding:10px;">Pricing</th>

                            <th style="padding:10px;">Quantity</th>

                            <th style="padding:10px;">Availability</th>

                            <th style="padding:10px;">Remove</th>

                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($items as $item): ?>

                            <tr style="border-bottom:1px solid #eee;">

                                <td style="padding:10px;">
                                    <?= e($item["name"]) ?>
                                </td>

                                <td style="padding:10px;">

                                    <?php if ($item["pricing_type"] === "quotation"): ?>

                                        Contact for Price

                                    <?php else: ?>

                                        KSh
                                        <?= number_format($item["price"], 2) ?>

                                    <?php endif; ?>

                                </td>

                                <td style="padding:10px;">

                                    <form
                                        action="update.php"
                                        method="POST"
                                        style="display:flex;gap:6px;align-items:center;"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($_SESSION["csrf_token"]) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="update"
                                        >

                                        <input
                                            type="hidden"
                                            name="product_id"
                                            value="<?= $item["id"] ?>"
                                        >

                                        <label
                                            for="enquiry-qty-<?= $item["id"] ?>"
                                            style="position:absolute;left:-9999px;"
                                        >
                                            Quantity for <?= e($item["name"]) ?>
                                        </label>

                                        <input
                                            type="number"
                                            id="enquiry-qty-<?= $item["id"] ?>"
                                            name="quantity"
                                            value="<?= $item["quantity"] ?>"
                                            min="1"
                                            max="100000"
                                            required
                                            style="width:75px;"
                                        >

                                        <button type="submit">
                                            Update
                                        </button>

                                    </form>

                                </td>

                                <td style="padding:10px;">

                                   <?= $item["stock"] > 0
    ? "Available"
    : "Out of Stock – availability to be confirmed" ?>

                                </td>

                                <td style="padding:10px;">

                                    <form action="update.php" method="POST">

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($_SESSION["csrf_token"]) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="remove"
                                        >

                                        <input
                                            type="hidden"
                                            name="product_id"
                                            value="<?= $item["id"] ?>"
                                        >

                                        <button type="submit">
                                            Remove
                                        </button>

                                    </form>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

            <div style="margin-top:20px;display:flex;gap:12px;flex-wrap:wrap;">

                <form action="update.php" method="POST"
                      onsubmit="return confirm('Clear all items from your enquiry basket?');">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($_SESSION["csrf_token"]) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="clear"
                    >

                    <button type="submit">
                        Clear Enquiry Basket
                    </button>

                </form>

                <a href="../customer/product.php">
                    Continue Browsing
                </a>

            </div>

            <div style="margin-top:25px;">

                <p>
                    <strong>Ready to submit your enquiry?</strong>
                </p>

                <p>
                    HumanMatrix will review your requested equipment
                    and respond with pricing and availability.
                </p>

                <form action="submit.php" method="POST">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($_SESSION["csrf_token"]) ?>"
                    >

                    <button type="submit">
                        Submit Enquiry
                    </button>

                </form>

            </div>

        <?php endif; ?>

    </section>

</main>

<footer class="catalogue-footer">

    <p>
        &copy; <?= date("Y") ?> HumanMatrix.
        Medical equipment made accessible.
    </p>

</footer>

</body>
</html>
