<?php
require_once __DIR__ . "/includes/session.php";
require_once __DIR__ . "/config/database.php";
require_once __DIR__ . "/includes/logout_form.php";

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

function productImage($image)
{
    $image = trim((string) $image);

    if (
        $image === "" ||
        !str_starts_with($image, "assets/images/products/") ||
        str_contains($image, "..") ||
        str_contains($image, "\\")
    ) {
        return "";
    }

    $filename = substr($image, strlen("assets/images/products/"));

    if ($filename === "" || !is_file(__DIR__ . "/" . $image)) {
        return "";
    }

    return "assets/images/products/" . rawurlencode($filename);
}

$isLoggedIn = isset($_SESSION["user_id"]);
$isAdmin = $isLoggedIn && (($_SESSION["role"] ?? "") === "admin");

$dashboardLink = $isAdmin
    ? "admin/dashboard.php"
    : "customer/dashboard.php";

$catalogueLink = $isLoggedIn && !$isAdmin
    ? "customer/product.php"
    : ($isAdmin ? "admin/dashboard.php" : "auth/login.php");

$cartCount = (!empty($_SESSION["cart"]) && is_array($_SESSION["cart"]))
    ? count($_SESSION["cart"])
    : 0;

$categories = [];
$featuredProducts = [];
$categoryCards = [];
$loadError = false;

try {
    $categoryStmt = $pdo->query("
        SELECT id, name
        FROM categories
        ORDER BY name ASC
    ");
    $categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);

    $productStmt = $pdo->query("
        SELECT p.id, p.name, p.description, p.price,
               p.stock_quantity, p.image, c.name AS category_name
        FROM products p
        INNER JOIN categories c ON c.id = p.category_id
        WHERE p.status = 'active'
        ORDER BY p.created_at DESC, p.id DESC
        LIMIT 6
    ");
    $featuredProducts = $productStmt->fetchAll(PDO::FETCH_ASSOC);

    $featuredCategoryNames = [
        "Hospital Beds",
        "Wheel Chairs",
        "Diagnostic Equipment",
        "Patient Monitoring Equipment"
    ];

    $categoryProductStmt = $pdo->prepare("
        SELECT p.id, p.name, p.image, c.id AS category_id, c.name AS category_name
        FROM categories c
        INNER JOIN products p ON p.category_id = c.id
        WHERE c.name = :category_name
          AND p.status = 'active'
        ORDER BY p.created_at DESC, p.id DESC
        LIMIT 1
    ");

    foreach ($featuredCategoryNames as $categoryName) {
        $categoryProductStmt->execute([":category_name" => $categoryName]);
        $categoryProduct = $categoryProductStmt->fetch(PDO::FETCH_ASSOC);

        if ($categoryProduct) {
            $categoryCards[] = $categoryProduct;
        }
    }

} catch (PDOException $exception) {
    error_log("HumanMatrix homepage error: " . $exception->getMessage());
    $loadError = true;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HumanMatrix | Advanced Medical Devices</title>
    <meta name="description" content="Explore medical equipment, hospital beds, diagnostic devices and healthcare supplies from HumanMatrix.">
    <link rel="stylesheet" href="assets/css/storefront.css">
</head>
<body>

<!-- TOP ANNOUNCEMENT BAR -->
<div class="hm-topbar">
    <div class="hm-topbar-inner">
        <span>✚ Medical Equipment & Healthcare Solutions</span>
        <span class="topbar-middle">Reliable equipment for healthcare facilities</span>

        <div class="topbar-account">
            <?php if ($isLoggedIn): ?>
                <a href="<?= e($dashboardLink) ?>">My Account</a>
            <?php else: ?>
                <a href="auth/login.php">Login</a>
                <span>|</span>
                <a href="auth/register.php">Register</a>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- MAIN BRAND AND SEARCH ROW -->
<header class="hm-main-header">
    <div class="hm-main-header-inner">

        <a class="hm-logo-link" href="index.php">
            <img src="assets/images/humanmatrix-logo.png"
                 alt="HumanMatrix Advanced Medical Devices"
                 class="hm-logo">
        </a>

        <form class="hm-search" action="customer/product.php" method="GET">
            <input type="search"
                   name="search"
                   placeholder="Search for medical equipment..."
                   aria-label="Search medical equipment">
            <button type="submit" aria-label="Search">⌕</button>
        </form>

        <div class="hm-header-actions">
            <?php if ($isLoggedIn && !$isAdmin): ?>
                <a class="hm-header-action" href="cart/view.php">
                    <span class="action-icon">🛒</span>
                    <span>Cart</span>
                    <?php if ($cartCount > 0): ?>
                        <span class="cart-count"><?= $cartCount ?></span>
                    <?php endif; ?>
                </a>
            <?php elseif (!$isLoggedIn): ?>
                <a class="hm-header-action" href="auth/login.php">
                    <span class="action-icon">👤</span>
                    <span>Login</span>
                </a>
            <?php else: ?>
                <a class="hm-header-action" href="admin/dashboard.php">
                    <span class="action-icon">▦</span>
                    <span>Admin</span>
                </a>
            <?php endif; ?>
        </div>

    </div>
</header>

<!-- NAVIGATION -->
<nav class="hm-navigation" aria-label="Main navigation">
    <div class="hm-navigation-inner">
        <a class="hm-home-link" href="index.php">⌂ &nbsp; Home</a>
        <a href="<?= e($catalogueLink) ?>">Products <span>⌄</span></a>
        <a href="#solutions">Solutions <span>⌄</span></a>
        <a href="#about">About Us</a>
        <a href="#contact">Contact</a>
    </div>
</nav>

<main>

    <!-- HERO BANNER -->
    <section class="hm-hero">
        <div class="hm-hero-copy">
            <span class="hm-hero-tag">YOUR HEALTHCARE PARTNER</span>

            <h1>
                Quality Medical Equipment
                <span>for Better Healthcare</span>
            </h1>

            <p>
                Explore medical equipment and healthcare solutions
                for hospitals, clinics, laboratories and individuals.
            </p>

            <div class="hm-hero-buttons">
                <a class="hm-button hm-button-red" href="<?= e($catalogueLink) ?>">
                    🛒 &nbsp; Shop Now <span>→</span>
                </a>

                <a class="hm-button hm-button-green-outline" href="#bulk-enquiry">
                    ✉ &nbsp; Request a Quote
                </a>
            </div>
        </div>

        <div class="hm-hero-image">
            <img src="assets/images/products/8738a23742581193f55b46a1359a0fb9.jpg"
                 alt="Medical hospital bed">
            <div class="hm-hero-image-shade"></div>
            <div class="hm-hero-swoosh"></div>
        </div>
    </section>

    <!-- SHOP BY CATEGORY -->
    <section class="hm-category-section" id="categories">
        <div class="hm-section-title">
            <span></span>
            <h2>Shop by Category</h2>
            <span></span>
        </div>

        <?php if ($loadError): ?>
            <div class="hm-notice">Categories are temporarily unavailable.</div>
        <?php elseif (empty($categoryCards)): ?>
            <div class="hm-notice">Product categories will appear here when products are available.</div>
        <?php else: ?>
            <div class="hm-category-grid">
                <?php foreach ($categoryCards as $category): ?>
                    <?php $categoryImage = productImage($category["image"]); ?>

                    <a class="hm-category-card"
                       href="<?= e($isLoggedIn && !$isAdmin
                           ? "customer/product.php?category=" . (int) $category["category_id"]
                           : $catalogueLink) ?>">

                        <div class="hm-category-image">
                            <?php if ($categoryImage !== ""): ?>
                                <img src="<?= e($categoryImage) ?>"
                                     alt="<?= e($category["category_name"]) ?>"
                                     loading="lazy">
                            <?php else: ?>
                                <span>Medical Equipment</span>
                            <?php endif; ?>
                        </div>

                        <h3><?= e($category["category_name"]) ?></h3>
                        <span class="hm-category-shop">Shop Now →</span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- BENEFITS STRIP -->
    <section class="hm-benefits">
        <div class="hm-benefit">
            <span class="benefit-icon">✓</span>
            <strong>Quality Medical<br>Equipment</strong>
        </div>

        <div class="hm-benefit">
            <span class="benefit-icon">☎</span>
            <strong>Customer<br>Support</strong>
        </div>

        <div class="hm-benefit">
            <span class="benefit-icon">➜</span>
            <strong>Order and Delivery<br>Support</strong>
        </div>

        <div class="hm-benefit">
            <span class="benefit-icon">▦</span>
            <strong>Solutions for<br>Institutions</strong>
        </div>
    </section>

    <!-- PROMOTIONAL BANNERS -->
    <section class="hm-promo-section" id="bulk-enquiry">

        <div class="hm-promo hm-promo-red">
            <div class="promo-symbol">♧</div>
            <div class="promo-copy">
                <h2>Need Bulk Medical Equipment?</h2>
                <p>Contact HumanMatrix for your healthcare equipment requirements.</p>
            </div>
            <a href="#contact" class="promo-button">Request Quote →</a>
        </div>

        <div class="hm-promo hm-promo-green" id="solutions">
            <div class="promo-symbol">✚</div>
            <div class="promo-copy">
                <h2>Complete Healthcare Solutions</h2>
                <p>Explore equipment for hospitals, clinics and patient care.</p>
            </div>
            <a href="<?= e($catalogueLink) ?>" class="promo-button">Explore Products →</a>
        </div>

    </section>

    <!-- FEATURED PRODUCTS -->
    <section class="hm-featured-section">
        <div class="hm-featured-heading">
            <div>
                <span class="hm-small-label">EXPLORE OUR RANGE</span>
                <h2>Featured Medical Equipment</h2>
            </div>
            <a href="<?= e($catalogueLink) ?>">View All Products →</a>
        </div>

        <?php if ($loadError): ?>
            <div class="hm-notice">Products are temporarily unavailable.</div>
        <?php elseif (empty($featuredProducts)): ?>
            <div class="hm-notice">Products added by the administrator will appear here.</div>
        <?php else: ?>
            <div class="hm-product-grid">
                <?php foreach ($featuredProducts as $product): ?>
                    <?php $productImage = productImage($product["image"]); ?>
                    <article class="hm-product-card">
                        <a class="hm-product-photo" href="<?= e($catalogueLink) ?>">
                            <?php if ($productImage !== ""): ?>
                                <img src="<?= e($productImage) ?>"
                                     alt="<?= e($product["name"]) ?>"
                                     loading="lazy">
                            <?php else: ?>
                                <span>Medical Equipment</span>
                            <?php endif; ?>
                        </a>

                        <div class="hm-product-details">
                            <span><?= e($product["category_name"]) ?></span>
                            <h3><?= e($product["name"]) ?></h3>
                            <strong>KSh <?= number_format((float) $product["price"], 2) ?></strong>
                            <a href="<?= e($catalogueLink) ?>">View product →</a>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- ABOUT -->
    <section class="hm-about" id="about">
        <div>
            <span class="hm-small-label">ABOUT HUMANMATRIX</span>
            <h2>Supporting Better Healthcare Through Medical Equipment</h2>
            <p>
                HumanMatrix provides a convenient platform for exploring
                medical equipment, reviewing product information and
                placing orders for healthcare supplies.
            </p>
        </div>
        <a class="hm-button hm-button-red" href="<?= e($catalogueLink) ?>">
            Explore Products →
        </a>
    </section>

</main>

<!-- FOOTER -->
<footer class="hm-footer" id="contact">
    <div class="hm-footer-main">

        <div class="hm-footer-brand">
            <img src="assets/images/humanmatrix-logo.png"
                 alt="HumanMatrix logo">
            <p>Advanced Medical Devices and Healthcare Solutions.</p>
        </div>

        <div class="hm-footer-links">
            <h3>Explore</h3>
            <a href="index.php">Home</a>
            <a href="<?= e($catalogueLink) ?>">Products</a>
            <a href="#solutions">Solutions</a>
        </div>

        <div class="hm-footer-links">
            <h3>Customer Account</h3>
            <a href="auth/login.php">Login</a>
            <a href="auth/register.php">Register</a>
            <?php if ($isLoggedIn): ?>
                <a href="<?= e($dashboardLink) ?>">Dashboard</a>
            <?php endif; ?>
        </div>

        <div class="hm-footer-links">
            <h3>Contact</h3>
            <p>For product enquiries and ordering assistance, use your HumanMatrix account or contact the business directly.</p>
        </div>

    </div>

    <div class="hm-footer-bottom">
        <span>&copy; <?= date("Y") ?> HumanMatrix. All rights reserved.</span>
        <span>Advanced Medical Devices</span>
    </div>
</footer>

</body>
</html>
