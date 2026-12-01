<?php
// Shared storefront footer. Included by public/*.php entry points,
// so all links are relative to the public/ directory.
//
// Official business contact details — approved for public display.
$footerAccountHref = !empty($_SESSION['customer_id'])
    ? 'account/index.php'
    : 'account/login.php';
?>

<footer class="site-footer">
    <div class="footer-grid">

        <div class="footer-col footer-brand">
            <a href="index.php" class="logo footer-logo">
                KALKE<span>JERSEY</span>
            </a>
            <p>
                Your football. Your passion. Your jersey.<br>
                Official football jersey store based in Accra, Ghana.
            </p>
        </div>

        <div class="footer-col">
            <h4>Contact Us</h4>
            <p class="footer-owner">Illiassou Kalke Abdoul-Moutalabi</p>
            <ul class="footer-contact-list">
                <li>
                    <span class="footer-contact-label">Ghana</span>
                    <a href="tel:+233256798518">+233 256 798 518</a>
                </li>
                <li>
                    <span class="footer-contact-label">Niger</span>
                    <a href="tel:+22792721736">+227 92 72 17 36</a>
                </li>
                <li>
                    <a href="mailto:abdoulmoutalabi12@gmail.com">
                        abdoulmoutalabi12@gmail.com
                    </a>
                </li>
                <li>Accra, Ghana</li>
            </ul>
        </div>

        <div class="footer-col">
            <h4>Quick Links</h4>
            <ul class="footer-links">
                <li><a href="index.php">Home</a></li>
                <li><a href="shop.php">Shop</a></li>
                <li><a href="about.php">About Us</a></li>
                <li><a href="shipping-policy.php">Shipping &amp; Delivery</a></li>
                <li><a href="returns-policy.php">Returns &amp; Refunds</a></li>
                <li><a href="privacy-policy.php">Privacy Policy</a></li>
                <li><a href="terms.php">Terms &amp; Conditions</a></li>
                <li><a href="<?= htmlspecialchars($footerAccountHref) ?>">My Account</a></li>
                <li><a href="contact.php">Contact</a></li>
            </ul>
        </div>

    </div>

    <p class="copyright">
        &copy; <?= date('Y') ?> KalkeJersey. All rights reserved.
    </p>
</footer>
