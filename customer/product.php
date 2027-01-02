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

// Create a security token for cart forms.
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// Retrieve any cart message from the previous request.
$cartMessage = $_SESSION["cart_message"] ?? "";
$cartMessageType = $_SESSION["cart_message_type"] ?? "success";

unset($_SESSION["cart_message"], $_SESSION["cart_message_type"]);

require_once "../includes/logout_form.php";
require_once __DIR__ . "/../config/database.php";


require_once "../includes/notifications.php";

$unreadCount = unreadNotificationCount($pdo, (int) ($_SESSION["user_id"] ?? 0));
$cartCount = (!empty($_SESSION["cart"]) && is_array($_SESSION["cart"]))
    ? count($_SESSION["cart"])
    : 0;

    $enquiryCount = (!empty($_SESSION["enquiry_basket"]) && is_array($_SESSION["enquiry_basket"]))
    ? count($_SESSION["enquiry_basket"])
    : 0;

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}


$products = [];
$categories = [];
$error = false;

// Get the selected category from the URL.
$selectedCategory = filter_input(
    INPUT_GET,
    "category",
    FILTER_VALIDATE_INT
);

if ($selectedCategory === false || $selectedCategory === null || $selectedCategory < 1) {
    $selectedCategory = 0;
}

// Get and clean the customer's search term.
$searchTerm = trim($_GET["search"] ?? "");

// Limit search length.
$searchTerm = substr($searchTerm, 0, 100);

try {
    // Load categories dynamically from the database.
    $categoryStmt = $pdo->query("
        SELECT id, name
        FROM categories
        ORDER BY name ASC
    ");

    $categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);

    
    // Display 20 products per page.
    $perPage = 20;
    $pageValue = $_GET["page"] ?? 1;
    $currentPage = (
        is_scalar($pageValue) &&
        filter_var((string) $pageValue, FILTER_VALIDATE_INT) !== false
    ) ? max(1, (int) $pageValue) : 1;

    // Build the filters once so the count and product queries match.
    $whereSql = "
        FROM products p
        INNER JOIN categories c ON p.category_id = c.id
        WHERE p.status = 'active'
    ";
    $params = [];

    if ($selectedCategory > 0) {
        $whereSql .= " AND p.category_id = :category_id";
        $params[":category_id"] = $selectedCategory;
    }

    if ($searchTerm !== "") {
        $whereSql .= "
            AND (
                p.name LIKE :search_name
                OR p.description LIKE :search_description
                OR c.name LIKE :search_category
            )
        ";
        $searchValue = "%" . $searchTerm . "%";
        $params[":search_name"] = $searchValue;
        $params[":search_description"] = $searchValue;
        $params[":search_category"] = $searchValue;
    }

    // Count all matching products before applying pagination.
    $countStmt = $pdo->prepare("SELECT COUNT(*) " . $whereSql);
    foreach ($params as $key => $value) {
        $countStmt->bindValue($key, $value);
    }
    $countStmt->execute();
    $totalProducts = (int) $countStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($totalProducts / $perPage));
    $currentPage = min($currentPage, $totalPages);
    $offset = ($currentPage - 1) * $perPage;

    // Retrieve only the products for the selected page.
    $sql = "
        SELECT
            p.id,
            p.name,
            p.description,
            p.price,
            p.pricing_type,
            p.stock_quantity,
            p.image,
            c.name AS category_name
        " . $whereSql . "
        ORDER BY p.created_at DESC, p.id DESC
        LIMIT :limit OFFSET :offset
    ";
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(":limit", $perPage, PDO::PARAM_INT);
    $stmt->bindValue(":offset", $offset, PDO::PARAM_INT);
    $stmt->execute();
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Preserve the active filters when navigating between pages.
    $paginationParams = [];
    if ($selectedCategory > 0) {
        $paginationParams["category"] = $selectedCategory;
    }
    if ($searchTerm !== "") {
        $paginationParams["search"] = $searchTerm;
    }
} catch (PDOException $exception) {
    error_log("HumanMatrix catalogue error: " . $exception->getMessage());
    $error = true;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Medical Equipment | HumanMatrix</title>
    <link rel="stylesheet" href="../assets/css/customer.css?v=20261223-2">
    <style>
        .catalogue-pagination-info { margin: 24px 0 12px; text-align: center; color: #52615a; font-size: 0.95rem; }
        .catalogue-pagination { display: flex; flex-wrap: wrap; justify-content: center; align-items: center; gap: 8px; margin: 0 auto 28px; }
        .catalogue-pagination a { display: inline-flex; min-width: 40px; min-height: 40px; padding: 8px 12px; justify-content: center; align-items: center; border: 1px solid #d7e0d9; border-radius: 8px; color: #2B723A; background: #fff; text-decoration: none; font-weight: 600; }
        .catalogue-pagination a:hover, .catalogue-pagination a.active { color: #fff; background: #2B723A; border-color: #2B723A; }
    </style>
</head>
<body>
<header class="catalogue-header">
    <a class="catalogue-brand" href="dashboard.php" aria-label="HumanMatrix Customer Dashboard">
        <img src="../assets/images/humanmatrix-logo.png"
             alt="HumanMatrix Advanced Medical Devices"
             class="catalogue-logo">
    </a>

    <nav class="catalogue-nav">
        <a href="dashboard.php">Dashboard</a>
        <a class="active" href="product.php">Equipment</a>
        <a href="../cart/view.php">Cart<?= $cartCount > 0 ? " (" . $cartCount . ")" : "" ?></a>
        <a href="../enquiry/view.php">Enquiry Basket<?= $enquiryCount > 0 ? " (" . $enquiryCount . ")" : "" ?></a>
        <a href="orders.php">My Orders</a>
        <a href="my_enquiries.php">My Enquiries</a>
        <a href="notifications.php">Notifications<?= $unreadCount > 0 ? " (" . $unreadCount . ")" : "" ?></a>
        <a href="profile.php">Profile</a>
        <?php renderLogoutForm("../auth/logout.php", "catalogue-logout"); ?>
    </nav>
</header>

<main class="catalogue-main">

    <section class="catalogue-hero">
        <p class="catalogue-eyebrow">HUMAN MATRIX MEDICAL SUPPLIES</p>
        <h1>Medical Equipment Catalogue</h1>
        <p>
            Explore medical equipment and supplies for your healthcare facility.
            View product details, prices and current stock availability.
        </p>
    </section>

    <section class="catalogue-section">

    <?php if ($cartMessage !== ""): ?>
    <div class="catalogue-message" role="status">
        <?= e($cartMessage) ?>
    </div>
<?php endif; ?>

<div class="catalogue-search">
    <form method="GET" action="product.php">
        <label for="product-search">Search medical equipment</label>

        <div class="catalogue-search-controls">
            <input
                type="search"
                id="product-search"
                name="search"
                placeholder="e.g. hospital bed, wheelchair..."
                value="<?= e($searchTerm) ?>"
                maxlength="100"
            >

            <?php if ($selectedCategory > 0): ?>
                <input
                    type="hidden"
                    name="category"
                    value="<?= (int) $selectedCategory ?>"
                >
            <?php endif; ?>

            <button type="submit">Search</button>

            <?php if ($searchTerm !== ""): ?>
                <a href="product.php<?= $selectedCategory > 0 ? "?category=" . (int) $selectedCategory : "" ?>">
                    Clear search
                </a>
            <?php endif; ?>
        </div>
    </form>
</div>


<div class="catalogue-filter">
    <form method="GET" action="product.php">
        <label for="category">Filter by category</label>

        <select
            name="category"
            id="category"
            onchange="this.form.submit()"
        >
            <option value="0">All Categories</option>

            <?php foreach ($categories as $category): ?>
                <option
                    value="<?= (int) $category["id"] ?>"
                    <?= $selectedCategory === (int) $category["id"] ? "selected" : "" ?>
                >
                    <?= e($category["name"]) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <noscript>
            <button type="submit">Apply Filter</button>
        </noscript>
    </form>
</div>

        <div class="catalogue-section-heading">
            <div>
                <h2>Available Equipment</h2>
                <p>Browse our currently active products.</p>
            </div>

            <span class="catalogue-count">
                <?= $totalProducts ?>
                <?= $totalProducts === 1 ? "product" : "products" ?>
            </span>
        </div>

        <?php if ($error): ?>

            <div class="catalogue-message">
                We couldn't load the equipment catalogue. Please try again later.
            </div>

        <?php elseif (empty($products)): ?>

            <div class="catalogue-message">
                <h3>No products available yet</h3>
                <p>
                    Products added by the HumanMatrix administrator
                    will appear here.
                </p>
            </div>

        <?php else: ?>

            <div class="catalogue-grid">

                <?php foreach ($products as $product): ?>
                    <?php
                    $imagePath = trim((string) ($product["image"] ?? ""));
                    $imageUrl = "";

                    if (
                        $imagePath !== "" &&
                        !str_contains($imagePath, "..") &&
                        !str_contains($imagePath, "\\") &&
                        preg_match(
                            '#\Aassets/images/products/[a-zA-Z0-9._-]+\z#',
                            $imagePath
                        )
                    ) {
                        $candidate = __DIR__ . "/../" . $imagePath;

                        if (is_file($candidate)) {
                            $imageUrl = "../" . $imagePath;
                        }
                    }

                    $inStock = (int) $product["stock_quantity"] > 0;
                    ?>

                    <article class="catalogue-card">

                        <div class="catalogue-image-wrap">
                            <?php if ($imageUrl !== ""): ?>
                                <img
                                    class="catalogue-image"
                                    src="<?= e($imageUrl) ?>"
                                    alt="<?= e($product["name"]) ?>"
                                    loading="lazy"
                                >
                            <?php else: ?>
                                <div class="catalogue-image-placeholder">
                                    <span>Medical Equipment</span>
                                </div>
                            <?php endif; ?>

                            <span class="stock-badge <?= $inStock ? "in-stock" : "out-stock" ?>">
                                <?= $inStock ? "Available" : "Out of Stock" ?>
                            </span>
                        </div>

                        <div class="catalogue-card-body">
                            <p class="catalogue-category">
                                <?= e($product["category_name"]) ?>
                            </p>

                            <h3>
                                <a href="product_details.php?id=<?= (int) $product["id"] ?>"
                                   style="color:inherit; text-decoration:none;"><?= e($product["name"]) ?></a>
                            </h3>

                            <p class="catalogue-description">
                                <?php
                                $description = trim(
                                    (string) ($product["description"] ?? "")
                                );

                                echo $description !== ""
                                    ? e($description)
                                    : "Contact HumanMatrix for more information about this product.";
                                ?>
                            </p>

                            <p style="margin:0 0 10px;">
                                <a href="product_details.php?id=<?= (int) $product["id"] ?>">View details &amp; specifications</a>
                            </p>

                            <div class="catalogue-card-footer">
                                <div>
                                    <span class="price-label">Price</span>
                                    <p class="catalogue-price">
                                        <?php if (($product["pricing_type"] ?? "fixed") === "quotation"): ?>
                                            Contact for Price
                                        <?php else: ?>
                                            KSh <?= number_format((float) $product["price"], 2) ?>
                                        <?php endif; ?>
                                    </p>
                                </div>
                            </div>

                            <?php if (($product["pricing_type"] ?? "fixed") === "fixed"): ?>
                                <form action="../cart/add.php" method="POST" class="cart-add-form">
                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e($_SESSION["csrf_token"]) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="product_id"
                                        value="<?= (int) $product["id"] ?>"
                                    >

                                    <label for="quantity-<?= (int) $product["id"] ?>">
                                        Quantity
                                    </label>

                                    <input
                                        type="number"
                                        id="quantity-<?= (int) $product["id"] ?>"
                                        name="quantity"
                                        value="1"
                                        min="1"
                                        max="<?= (int) $product["stock_quantity"] ?>"
                                        required
                                        <?= !$inStock ? "disabled" : "" ?>
                                    >

                                    <button type="submit" class="add-to-cart-button" <?= !$inStock ? "disabled" : "" ?>>
                                        <?= $inStock ? "Add to Cart" : "Out of Stock" ?>
                                    </button>
                                </form>
                            <?php else: ?>
                                <p>
                                    <strong>Quotation required.</strong>
                                    Contact HumanMatrix for pricing and availability.
                                </p>
                            <?php endif; ?>

                            <form action="../enquiry/add.php" method="POST" class="cart-add-form">
                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= e($_SESSION["csrf_token"]) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="product_id"
                                    value="<?= (int) $product["id"] ?>"
                                >

                                <label for="enquiry-quantity-<?= (int) $product["id"] ?>">
                                    Enquiry Quantity
                                </label>

                                <input
                                    type="number"
                                    id="enquiry-quantity-<?= (int) $product["id"] ?>"
                                    name="quantity"
                                    value="1"
                                    min="1"
                                    max="100000"
                                    required
                                >

                               <button type="submit" class="add-to-enquiry-button">
    Add to Enquiry Basket
</button>
                            </form>

                        </div><!-- End catalogue-card-body -->
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if ($totalProducts > 0): ?>
                <div class="catalogue-pagination-info">
                    Showing <?= $offset + 1 ?>–<?= $offset + count($products) ?>
                    of <?= $totalProducts ?> products
                </div>

                <?php if ($totalPages > 1): ?>
                    <nav class="catalogue-pagination" aria-label="Product pages">
                        <?php if ($currentPage > 1): ?>
                            <?php $previousParams = $paginationParams; $previousParams["page"] = $currentPage - 1; ?>
                            <a href="product.php?<?= e(http_build_query($previousParams)) ?>">Previous</a>
                        <?php endif; ?>

                        <?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?>
                            <?php $pageParams = $paginationParams; $pageParams["page"] = $pageNumber; ?>
                            <a
                                href="product.php?<?= e(http_build_query($pageParams)) ?>"
                                class="<?= $pageNumber === $currentPage ? 'active' : '' ?>"
                                <?= $pageNumber === $currentPage ? 'aria-current="page"' : '' ?>
                            ><?= $pageNumber ?></a>
                        <?php endfor; ?>

                        <?php if ($currentPage < $totalPages): ?>
                            <?php $nextParams = $paginationParams; $nextParams["page"] = $currentPage + 1; ?>
                            <a href="product.php?<?= e(http_build_query($nextParams)) ?>">Next</a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>

        <?php endif; ?>
    </section>

</main>

<footer class="catalogue-footer">
    <p>&copy; <?= date("Y") ?> HumanMatrix. Medical equipment made accessible.</p>
</footer>

</body>
</html>