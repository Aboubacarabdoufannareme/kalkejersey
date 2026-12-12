<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/models/Cart.php';
require_once __DIR__ . '/../app/models/Order.php';
require_once __DIR__ . '/../app/models/CustomerAuth.php';
require_once __DIR__ . '/../app/models/CustomerAddress.php';

$database = new Database();
$connection = $database->connect();

$cartModel = new Cart($connection);
$orderModel = new Order($connection);
$customerAuth = new CustomerAuth($connection);

// Order ownership comes only from the validated customer session —
// guests check out with user_id NULL exactly as before.
$customerId = $customerAuth->check()
    ? (int) $customerAuth->user()['id']
    : null;

// Saved addresses for logged-in customers (empty for guests).
$addressModel = new CustomerAddress($connection);
$savedAddresses = $customerId !== null
    ? $addressModel->getAddresses($customerId)
    : [];
$savedAddressId = null;

$sessionId = session_id();

// Checkout requires an existing cart with at least one valid item.
// Never create a cart here — visitors must add items first.
$cartId = $cartModel->findCartId($sessionId);
$cartItems = $cartId !== null ? $cartModel->getCartItems($cartId) : [];

if (empty($cartItems)) {
    flash_message('error', 'Your cart is empty. Add items before checking out.');
    header('Location: cart.php');
    exit;
}

// Order summary is always computed from current database values.
$cartCount = $cartModel->getCartCount($cartId);
$cartSubtotal = 0.0;

foreach ($cartItems as $item) {
    $cartSubtotal += (float) $item['price'] * (int) $item['quantity'];
}

// Display hint only: whether any active rate exists at all.
// The authoritative per-address fee is resolved inside
// Order::placeOrder() when the order is submitted.
$shippingConfigured = $orderModel->hasActiveShippingRates();

$paymentMethods = [
    'cash_on_delivery' => 'Cash on Delivery',
    'momo' => 'Mobile Money (manual verification)',
    'bank_transfer' => 'Bank Transfer (manual verification)',
];

// Paystack is offered only when credentials are configured and valid
// (test keys during this phase). The service constructor performs
// that validation — no secrets are touched here.
$paystackAvailable = false;
try {
    require_once __DIR__ . '/../app/services/Paystack.php';
    require_once __DIR__ . '/../app/models/PaystackSettlement.php';
    new Paystack();
    $paystackAvailable = true;
} catch (Throwable $e) {
    $paystackAvailable = false;
}

if ($paystackAvailable) {
    $paymentMethods['paystack'] = 'Paystack (Card & Mobile Money)';
}

$errors = [];

// Single-use token that protects the checkout form against duplicate
// submissions. PHP's session lock serializes concurrent requests for
// the same session, so a second POST sees the cleared token.
if (empty($_SESSION['checkout_token'])) {
    $_SESSION['checkout_token'] = bin2hex(random_bytes(32));
}
$checkoutToken = $_SESSION['checkout_token'];

// Preserve submitted values when validation fails.
$old = [
    'full_name' => '',
    'email' => '',
    'phone' => '',
    'country' => '',
    'region' => '',
    'city' => '',
    'delivery_address' => '',
    'delivery_notes' => '',
    'payment_method' => 'cash_on_delivery',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: checkout.php');
        exit;
    }

    // The checkout form may only be submitted once per token.
    $submittedToken = (string) ($_POST['checkout_token'] ?? '');

    if ($submittedToken === ''
        || !hash_equals((string) $_SESSION['checkout_token'], $submittedToken)) {
        flash_message('error', 'This checkout form has expired. Please review your order and try again.');
        header('Location: checkout.php');
        exit;
    }

    foreach (array_keys($old) as $field) {
        $old[$field] = trim((string) ($_POST[$field] ?? ''));
    }

    // A saved address may replace the manually entered delivery
    // details — but only after ownership is verified server-side.
    // Guest submissions and foreign/invalid ids are ignored, and
    // shipping-zone validation still runs on the resolved values.
    if ($customerId !== null) {
        $candidateId = filter_var(
            $_POST['saved_address_id'] ?? '',
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($candidateId !== false) {
            $saved = $addressModel->getAddress($customerId, $candidateId);

            if ($saved !== null) {
                $savedAddressId = $candidateId;
                $old['full_name'] = (string) $saved['full_name'];
                $old['phone'] = (string) $saved['phone'];
                $old['country'] = (string) $saved['country'];
                $old['region'] = (string) ($saved['region'] ?? '');
                $old['city'] = (string) $saved['city'];
                $old['delivery_address'] = (string) $saved['address_line'];
                $old['delivery_notes'] = (string) ($saved['delivery_notes'] ?? '');
            }
        }
    }

    // Required customer and delivery fields.
    if ($old['full_name'] === '' || mb_strlen($old['full_name']) > 150) {
        $errors['full_name'] = 'Full name is required (max 150 characters).';
    }

    if ($old['email'] === ''
        || mb_strlen($old['email']) > 150
        || !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'A valid email address is required.';
    }

    if ($old['phone'] === '' || mb_strlen($old['phone']) > 30) {
        $errors['phone'] = 'Phone number is required (max 30 characters).';
    }

    if ($old['country'] === '' || mb_strlen($old['country']) > 100) {
        $errors['country'] = 'Country is required.';
    }

    if (mb_strlen($old['region']) > 100) {
        $errors['region'] = 'Region is too long (max 100 characters).';
    }

    if ($old['city'] === '' || mb_strlen($old['city']) > 100) {
        $errors['city'] = 'City is required.';
    }

    if ($old['delivery_address'] === '') {
        $errors['delivery_address'] = 'Delivery address is required.';
    }

    // Payment method must be one of the supported values.
    if (!isset($paymentMethods[$old['payment_method']])) {
        $errors['payment_method'] = 'Please choose a valid payment method.';
        $old['payment_method'] = 'cash_on_delivery';
    }

    if (empty($errors)) {
        $result = $orderModel->placeOrder($cartId, $old, $customerId, $savedAddressId);

        if ($result['success']) {
            // Consume the single-use token only after the order has
            // been committed. Failed attempts keep the token valid
            // so the customer can retry without losing the form.
            unset($_SESSION['checkout_token']);

            // Store only the order id in the session — the confirmation
            // page never trusts a client-supplied order identifier.
            $_SESSION['confirmed_order_id'] = $result['order_id'];

            // The converted cart keeps its session_id (UNIQUE), which
            // would block any future cart for this session. Rotating
            // the session id frees the shopper to start a new cart
            // while preserving the converted cart row and all session
            // data (customer keys, confirmed order id).
            session_regenerate_id(true);

            // Paystack orders continue to hosted checkout: create the
            // payment attempt and initialize the transaction
            // server-side, then send the customer to the authorization
            // URL returned by Paystack — never a constructed one.
            if ($old['payment_method'] === 'paystack' && $paystackAvailable) {
                $settlement = new PaystackSettlement(
                    $connection,
                    new Paystack()
                );
                $start = $settlement->startAttempt($result['order_id']);

                if ($start['success']) {
                    header('Location: ' . $start['authorization_url']);
                    exit;
                }

                // The order exists and stays pending/unpaid; the
                // customer can retry from the payment page.
                flash_message(
                    'error',
                    'Your order was placed, but online payment could not '
                    . 'be started. You can retry payment from your order '
                    . 'page.'
                );
                header('Location: pay.php?id=' . (int) $result['order_id']);
                exit;
            }

            header('Location: order.php');
            exit;
        }

        flash_message('error', $result['message']);

        if (($result['code'] ?? '') !== 'shipping_unavailable') {
            header('Location: checkout.php');
            exit;
        }

        // No shipping rate for this address: fall through and
        // re-render with the submitted values and the still-valid
        // token so the customer can retry once fees are configured.
    }
}

$flashMessages = get_flash_messages();

$pageTitle = 'Checkout | KalkeJersey';
$activeNav = 'cart';
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= htmlspecialchars($pageTitle) ?></title>

    <link rel="stylesheet" href="assets/css/style.css">
</head>

<body>

    <a class="skip-link" href="#main-content">Skip to main content</a>

    <!-- HEADER -->
    <header class="site-header">
        <div class="header-container">

            <a href="index.php" class="logo">
                KALKE<span>JERSEY</span>
            </a>

            <nav class="main-nav">
                <a href="index.php"<?= $activeNav === 'home' ? ' aria-current="page"' : '' ?>>Home</a>
                <a href="index.php#categories">Categories</a>
                <a href="shop.php" class="nav-shop"<?= $activeNav === 'shop' ? ' aria-current="page"' : '' ?>>Shop</a>
                <a href="custom-jersey.php"<?= $activeNav === 'custom' ? ' aria-current="page"' : '' ?>>Custom Jerseys</a>
                <a href="about.php"<?= $activeNav === 'about' ? ' aria-current="page"' : '' ?>>About Us</a>
                <a href="contact.php"<?= $activeNav === 'contact' ? ' aria-current="page"' : '' ?>>Contact</a>
            </nav>

            <div class="header-actions">
                <a href="<?= !empty($_SESSION['customer_id'])
                    ? (file_exists(__DIR__ . '/account/index.php') ? 'account/index.php' : 'account/login.php')
                    : 'account/login.php' ?>" class="account-link">
                    <?= !empty($_SESSION['customer_id']) ? 'My Account' : 'Account' ?>
                </a>
                <a href="cart.php" class="cart-link"<?= $activeNav === 'cart' ? ' aria-current="page"' : '' ?>>Cart (<?= $cartCount ?>)</a>
            </div>

        </div>
    </header>

    <!-- CHECKOUT CONTENT -->
    <main id="main-content">
        <?php require __DIR__ . '/../app/views/checkout/index.php'; ?>
    </main>

    <!-- FOOTER -->
    <?php require __DIR__ . '/../app/views/layouts/footer.php'; ?>

</body>

</html>
