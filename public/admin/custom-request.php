<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminAudit.php';
require_once __DIR__ . '/../../app/models/CustomRequest.php';
require_once __DIR__ . '/../../app/models/Notification.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();
$admin = $auth->user();
$adminId = (int) $admin['id'];

$requestModel = new CustomRequest($connection);
$notificationModel = new Notification($connection);
$auditModel = new AdminAudit($connection);

// Validate the request id before touching the database.
$requestId = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

$request = $requestId !== false
    ? $requestModel->getRequest($requestId)
    : null;

$notFound = ($requestId === false || $request === null);

// Preserve submitted values when validation/update fails.
$formOld = [
    'status' => $request['status'] ?? 'new',
    'admin_notes' => $request['admin_notes'] ?? '',
];

// Each form posts exactly one action marker. Quote and conversion
// submissions must never reach the status-update handler, which would
// otherwise overwrite admin_notes and skip the intended action.
$isStatusUpdate = (($_POST['action'] ?? '') === 'update_request');
$isSendQuote = isset($_POST['send_quote']);
$isConvertOrder = isset($_POST['convert_order']);
$isGuestLink = isset($_POST['guest_link']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$notFound) {
    $markerCount = (int) $isStatusUpdate + (int) $isSendQuote
        + (int) $isConvertOrder + (int) $isGuestLink;
    if ($markerCount !== 1) {
        flash_message('error', 'Invalid request.');
        header('Location: custom-request.php?id=' . $requestId);
        exit;
    }

    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: custom-request.php?id=' . $requestId);
        exit;
    }

    // Status is whitelisted inside the model; notes are trimmed
    // and capped. The request id comes only from GET, never POST.
    if ($isStatusUpdate) {
        $status = trim((string) ($_POST['status'] ?? ''));
        $status = isset(CustomRequest::STATUSES[$status]) ? $status : null;

        $adminNotes = trim((string) ($_POST['admin_notes'] ?? ''));
        if (mb_strlen($adminNotes) > 5000) {
            $adminNotes = mb_substr($adminNotes, 0, 5000);
        }

        $result = $requestModel->updateRequest(
            $requestId,
            $status,
            $adminNotes
        );

        if ($result['success']) {
            flash_message('success', $result['message']);
            header('Location: custom-request.php?id=' . $requestId);
            exit;
        }

        flash_message('error', $result['message']);
        $formOld['status'] = $status ?? $formOld['status'];
        $formOld['admin_notes'] = $adminNotes;
        $request = $requestModel->getRequest($requestId);
    }
}

// ---------- POST: send quotation ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$notFound
    && isset($_POST['send_quote']) && csrf_verify()) {
    $price = filter_var($_POST['quoted_price'] ?? null, FILTER_VALIDATE_FLOAT);
    $desc = mb_substr(trim((string) ($_POST['quoted_description'] ?? '')), 0, 5000);

    if ($price === false || $price <= 0 || $price > 999999.99) {
        flash_message('error', 'Enter a valid quotation amount greater than zero.');
    } else {
        [$ok, $msg, $quoteId] = $requestModel->sendQuote(
            $requestId, round($price, 2), $desc, $adminId
        );
        if ($ok) {
            $auditModel->log($adminId, 'quote.sent', 'custom_request', $requestId);
            // Notify the customer in-app when the request has an account.
            $fresh = $requestModel->getRequest($requestId);
            if ($fresh !== null && $fresh['user_id'] !== null) {
                try {
                    $notificationModel->notifyCustomer(
                        (int) $fresh['user_id'],
                        $fresh['customer_email'],
                        'Quotation for ' . $fresh['request_number'],
                        'A quotation of GHS ' . number_format($price, 2)
                            . ' is ready for your custom jersey request '
                            . $fresh['request_number'] . '.',
                        null
                    );
                } catch (Throwable $e) {
                    error_log('Quote-sent notification failed: ' . $e->getMessage());
                }
            } elseif ($fresh !== null) {
                // Guest request: issue a single-use response link. There
                // is no email transport, so the admin shares it manually.
                $guestToken = $requestModel->issueGuestResponseToken($requestId);
                if ($guestToken !== null) {
                    $msg .= ' Guest response link (share manually, shown once): '
                        . '../quote-response.php?token=' . $guestToken;
                } else {
                    $msg .= ' Note: no guest response link could be generated.';
                }
            }
            flash_message('success', $msg);
        } else {
            flash_message('error', $msg);
        }
    }
    header('Location: custom-request.php?id=' . $requestId);
    exit;
}

// ---------- POST: (re)generate guest response link ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$notFound
    && isset($_POST['guest_link'])) {
    // CSRF already verified above for every recognized POST action.
    $token = $requestModel->issueGuestResponseToken($requestId);
    if ($token !== null) {
        flash_message('success',
            'New guest response link generated (previous links revoked, '
            . 'shown once — share it with the customer manually): '
            . '../quote-response.php?token=' . $token);
    } else {
        flash_message('error',
            'No guest response link could be generated. It is only available '
            . 'for guest requests with a pending quotation.');
    }
    header('Location: custom-request.php?id=' . $requestId);
    exit;
}

// ---------- POST: convert accepted quote to order ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$notFound
    && isset($_POST['convert_order']) && csrf_verify()) {
    $delivery = [
        'customer_phone' => mb_substr(trim((string) ($_POST['delivery_phone'] ?? '')), 0, 30),
        'country' => mb_substr(trim((string) ($_POST['delivery_country'] ?? 'Ghana')), 0, 100),
        'region' => mb_substr(trim((string) ($_POST['delivery_region'] ?? '')), 0, 100),
        'city' => mb_substr(trim((string) ($_POST['delivery_city'] ?? '')), 0, 100),
        'address' => mb_substr(trim((string) ($_POST['delivery_address'] ?? '')), 0, 500),
        'notes' => mb_substr(trim((string) ($_POST['delivery_notes'] ?? '')), 0, 1000),
        'shipping_fee' => filter_var($_POST['shipping_fee'] ?? '0', FILTER_VALIDATE_FLOAT) ?: 0.0,
    ];

    if ($delivery['address'] === '' || $delivery['city'] === '') {
        flash_message('error', 'Delivery city and address are required to create the order.');
    } else {
        [$ok, $msg, $orderId] = $requestModel->convertToOrder($requestId, $delivery, $adminId);
        if ($ok) {
            $auditModel->log($adminId, 'quote.converted', 'custom_request', $requestId,
                'order_id=' . $orderId);
            $fresh = $requestModel->getRequest($requestId);
            if ($fresh !== null && $fresh['user_id'] !== null) {
                try {
                    $notificationModel->notifyCustomer(
                        (int) $fresh['user_id'],
                        $fresh['customer_email'],
                        'Order created for ' . $fresh['request_number'],
                        'Your custom jersey order has been created. Check your account for details.',
                        $orderId
                    );
                } catch (Throwable $e) {
                    error_log('Order-created notification failed: ' . $e->getMessage());
                }
            }
            flash_message('success', $msg . ' The order is now in Orders as unpaid/pending.');
        } else {
            flash_message('error', $msg);
        }
    }
    header('Location: custom-request.php?id=' . $requestId);
    exit;
}

$quotes = $notFound ? [] : $requestModel->getQuotes($requestId);

$flashMessages = get_flash_messages();

$pageTitle = $notFound
    ? 'Request Not Found | KalkeJersey Admin'
    : 'Request ' . ($request['request_number'] ?? '') . ' | KalkeJersey Admin';

$activeNav = 'custom-requests';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/custom-request.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
