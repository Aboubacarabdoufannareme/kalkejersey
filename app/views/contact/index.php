<section class="contact-section section-container">

    <div class="section-heading">
        <span class="section-label">GET IN TOUCH</span>
        <h2>Contact KalkeJersey</h2>
        <p>
            Have a question about an order, a product, or anything else?
            Reach out to us using any of the details below — we would be
            happy to help.
        </p>
    </div>

    <?php foreach ($flashMessages as $flash): ?>
        <div class="flash-message flash-<?= htmlspecialchars($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endforeach; ?>

    <div class="contact-methods">

        <div class="contact-card">
            <h3>Call Us</h3>
            <p class="contact-card-label">Ghana</p>
            <p>
                <a href="tel:+233256798518" class="contact-link">
                    +233 256 798 518
                </a>
            </p>
            <p class="contact-card-label">Niger</p>
            <p>
                <a href="tel:+22792721736" class="contact-link">
                    +227 92 72 17 36
                </a>
            </p>
        </div>

        <div class="contact-card">
            <h3>Email Us</h3>
            <p>
                <a
                    href="mailto:abdoulmoutalabi12@gmail.com"
                    class="contact-link">
                    abdoulmoutalabi12@gmail.com
                </a>
            </p>
            <p class="contact-card-note">
                We do not currently offer a contact form — please use
                phone or email and we will get back to you.
            </p>
        </div>

        <div class="contact-card">
            <h3>Visit Us</h3>
            <p class="contact-location">Accra, Ghana</p>
            <p class="contact-card-note">
                KalkeJersey is operated by
                Illiassou Kalke Abdoul-Moutalabi.
            </p>
        </div>

    </div>

</section>
