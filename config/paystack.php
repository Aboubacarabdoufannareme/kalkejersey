<?php

// Non-secret Paystack endpoint URLs. This file contains NO keys or
// credentials and is safe to commit.
//
// LOCAL DEVELOPMENT (XAMPP): the values below match
// http://localhost/kalkejersey/public/.
//
// PRODUCTION: replace both URLs with the public HTTPS addresses of
// this application before going live, e.g.
//   https://yourdomain.com/paystack/callback.php
//   https://yourdomain.com/paystack/webhook.php
// Paystack\Paystack::callbackUrl() resolves PAYSTACK_CALLBACK_URL
// from the environment first, then this file, then APP_BASE_URL.

if (!defined('PAYSTACK_CALLBACK_URL')) {
    define(
        'PAYSTACK_CALLBACK_URL',
        'http://localhost/kalkejersey/public/paystack/callback.php'
    );
}

if (!defined('PAYSTACK_WEBHOOK_URL')) {
    define(
        'PAYSTACK_WEBHOOK_URL',
        'http://localhost/kalkejersey/public/paystack/webhook.php'
    );
}
