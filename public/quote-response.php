<?php

require_once __DIR__ . '/../app/config/database.php';
require_once __DIR__ . '/../app/helpers.php';
require_once __DIR__ . '/../app/models/CustomRequest.php';
require_once __DIR__ . '/../app/models/Notification.php';

no_store_headers();
// The guest token travels in the URL query string; never leak it to
// third parties via the Referer header.
header('Referrer-Policy: no-referrer');

$database = new Database();
$connection = $database->connect();

$requestModel = new CustomRequest($connection);
$notificationModel = new Notification($connection);

$token = trim((string) ($_REQUEST['token'] ?? ''));

// ---------- POST: accept or reject the quotation ----------
// The token is re-validated inside respondToGuestQuote() under row
// locks; CSRF protects the form itself.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: quote-response.php?token=' . urlencode((string) ($_POST['token'] ?? '')));
        exit;
    }

    $postToken = trim((string) ($_POST['token'] ?? ''));
    $response = (string) ($_POST['response'] ?? '');

    if (!in_array($response, ['accepted', 'rejected'], true)) {
        flash_message('error', 'Invalid response.');
        header('Location: quote-response.php?token=' . urlencode($postToken));
        exit;
    }

    [$ok, $msg] = $requestModel->respondToGuestQuote($postToken, $response);

    if ($ok) {
        // Notify admins of the guest's decision (same as account flow).
        $state = $requestModel->getGuestQuoteState($postToken);
        if ($state['request'] !== null) {
            $req = $state['request'];
            try {
                $notificationModel->notifyAdmins(
                    'Quotation ' . $response . ': ' . $req['request_number'],
                    $req['customer_name'] . ' (guest) ' . $response
                        . ' the quotation for request ' . $req['request_number'] . '.',
                    null
                );
            } catch (Throwable $e) {
                error_log('Guest quote admin notification failed: ' . $e->getMessage());
            }
        }
        flash_message('success', $msg);
    } else {
        flash_message('error', $msg);
    }
    header('Location: quote-response.php?token=' . urlencode($postToken));
    exit;
}

$state = $requestModel->getGuestQuoteState($token);
$flashMessages = get_flash_messages();

$pageTitle = 'Quotation Response | KalkeJersey';
$activeNav = 'custom';

require __DIR__ . '/../app/views/quote-response.php';
