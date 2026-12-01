<?php

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/helpers.php';
require_once __DIR__ . '/../../app/models/AdminAuth.php';
require_once __DIR__ . '/../../app/models/AdminAudit.php';
require_once __DIR__ . '/../../app/models/AdminShipping.php';

no_store_headers();

$database = new Database();
$connection = $database->connect();

$auth = new AdminAuth($connection);
$auth->requireAdmin();
$admin = $auth->user();

$shippingModel = new AdminShipping($connection);
$audit = new AdminAudit($connection);
$adminId = (int) $admin['id'];

$zoneForm = ['zone_name' => '', 'country' => '', 'country_code' => '', 'region' => '', 'city' => '', 'currency' => 'GHS', 'is_active' => 1];
$rateForm = ['zone_id' => 0, 'delivery_method' => 'standard', 'delivery_provider' => '', 'shipping_fee' => '', 'currency' => 'GHS', 'estimated_min_days' => '', 'estimated_max_days' => '', 'is_active' => 1];
$zoneErrors = [];
$rateErrors = [];
$editZoneId = 0;
$editRateId = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        flash_message('error', 'Your session expired. Please try again.');
        header('Location: shipping.php');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'toggle_zone') {
        $id = (int) ($_POST['zone_id'] ?? 0);
        $zone = $id > 0 ? $shippingModel->getZone($id) : null;
        if ($zone !== null) {
            $shippingModel->setZoneActive($id, (int) $zone['is_active'] !== 1);
            $audit->log($adminId, 'shipping.zone_toggled', 'shipping_zone', $id);
            flash_message('success', 'Zone updated.');
        }
        header('Location: shipping.php');
        exit;
    }

    if ($action === 'toggle_rate') {
        $id = (int) ($_POST['rate_id'] ?? 0);
        $rate = $id > 0 ? $shippingModel->getRate($id) : null;
        if ($rate !== null) {
            $shippingModel->setRateActive($id, (int) $rate['is_active'] !== 1);
            $audit->log($adminId, 'shipping.rate_toggled', 'shipping_rate', $id);
            flash_message('success', 'Rate updated.');
        }
        header('Location: shipping.php');
        exit;
    }

    if ($action === 'save_zone') {
        [$clean, $zoneErrors] = AdminShipping::validateZone($_POST);
        if ($zoneErrors === []) {
            $dupe = $shippingModel->findZoneDuplicate(
                $clean,
                (int) ($_POST['zone_id'] ?? 0)
            );
            if ($dupe !== null) {
                $zoneErrors[] = "A zone covering the same area already exists ({$dupe}). Edit it instead.";
            }
        }
        if ($zoneErrors === []) {
            try {
                $zoneId = (int) ($_POST['zone_id'] ?? 0);
                if ($zoneId > 0 && $shippingModel->getZone($zoneId) !== null) {
                    $shippingModel->updateZone($zoneId, $clean);
                    $audit->log($adminId, 'shipping.zone_updated', 'shipping_zone', $zoneId);
                    flash_message('success', 'Zone updated.');
                } else {
                    $zoneId = $shippingModel->createZone($clean);
                    $audit->log($adminId, 'shipping.zone_created', 'shipping_zone', $zoneId);
                    flash_message('success', 'Zone created.');
                }
                header('Location: shipping.php');
                exit;
            } catch (Throwable $e) {
                error_log('Zone save failed: ' . $e->getMessage());
                $zoneErrors[] = 'Could not save the zone. Please try again.';
            }
        }
        $zoneForm = [
            'zone_name' => (string) ($_POST['zone_name'] ?? ''),
            'country' => (string) ($_POST['country'] ?? ''),
            'country_code' => (string) ($_POST['country_code'] ?? ''),
            'region' => (string) ($_POST['region'] ?? ''),
            'city' => (string) ($_POST['city'] ?? ''),
            'currency' => (string) ($_POST['currency'] ?? 'GHS'),
            'is_active' => !empty($_POST['is_active']) ? 1 : 0,
        ];
        $editZoneId = (int) ($_POST['zone_id'] ?? 0);
    }

    if ($action === 'save_rate') {
        [$clean, $rateErrors] = AdminShipping::validateRate($_POST);
        if ($rateErrors === []) {
            try {
                $rateId = (int) ($_POST['rate_id'] ?? 0);
                if ($rateId > 0 && $shippingModel->getRate($rateId) !== null) {
                    $shippingModel->updateRate($rateId, $clean);
                    $audit->log($adminId, 'shipping.rate_updated', 'shipping_rate', $rateId);
                    flash_message('success', 'Shipping rate updated.');
                } else {
                    $rateId = $shippingModel->createRate($clean);
                    $audit->log($adminId, 'shipping.rate_created', 'shipping_rate', $rateId);
                    flash_message('success', 'Shipping rate created.');
                }
                header('Location: shipping.php');
                exit;
            } catch (Throwable $e) {
                error_log('Rate save failed: ' . $e->getMessage());
                $rateErrors[] = 'Could not save the rate. Please try again.';
            }
        }
        $rateForm = [
            'zone_id' => (int) ($_POST['zone_id'] ?? 0),
            'delivery_method' => (string) ($_POST['delivery_method'] ?? 'standard'),
            'delivery_provider' => (string) ($_POST['delivery_provider'] ?? ''),
            'shipping_fee' => (string) ($_POST['shipping_fee'] ?? ''),
            'currency' => (string) ($_POST['currency'] ?? 'GHS'),
            'estimated_min_days' => (string) ($_POST['estimated_min_days'] ?? ''),
            'estimated_max_days' => (string) ($_POST['estimated_max_days'] ?? ''),
            'is_active' => !empty($_POST['is_active']) ? 1 : 0,
        ];
        $editRateId = (int) ($_POST['rate_id'] ?? 0);
    }
} else {
    // Prefill forms for editing.
    $editZoneId = (int) ($_GET['edit_zone'] ?? 0);
    if ($editZoneId > 0) {
        $zone = $shippingModel->getZone($editZoneId);
        if ($zone !== null) {
            $zoneForm = [
                'zone_name' => $zone['zone_name'],
                'country' => $zone['country'],
                'country_code' => (string) ($zone['country_code'] ?? ''),
                'region' => (string) ($zone['region'] ?? ''),
                'city' => (string) ($zone['city'] ?? ''),
                'currency' => $zone['currency'],
                'is_active' => (int) $zone['is_active'],
            ];
        }
    }
    $editRateId = (int) ($_GET['edit_rate'] ?? 0);
    if ($editRateId > 0) {
        $rate = $shippingModel->getRate($editRateId);
        if ($rate !== null) {
            $rateForm = [
                'zone_id' => (int) $rate['zone_id'],
                'delivery_method' => $rate['delivery_method'],
                'delivery_provider' => (string) ($rate['delivery_provider'] ?? ''),
                'shipping_fee' => (string) $rate['shipping_fee'],
                'currency' => $rate['currency'],
                'estimated_min_days' => $rate['estimated_min_days'] !== null ? (string) $rate['estimated_min_days'] : '',
                'estimated_max_days' => $rate['estimated_max_days'] !== null ? (string) $rate['estimated_max_days'] : '',
                'is_active' => (int) $rate['is_active'],
            ];
        }
    }
}

$zones = $shippingModel->listZones();
$rates = $shippingModel->listRates();
$flashMessages = get_flash_messages();

$pageTitle = 'Shipping | KalkeJersey Admin';
$activeNav = 'shipping';

require __DIR__ . '/../../app/views/admin/partials/header.php';
require __DIR__ . '/../../app/views/admin/shipping.php';
require __DIR__ . '/../../app/views/admin/partials/footer.php';
