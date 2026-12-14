
<?php

/**
 * Plugin Name: SefrelShop Speedaf Shipping
 * Description: Speedaf Shipping Integration for WooCommerce & Dokan
 * Version: 0.6.1
 * Author: Sefrel Technologies Ltd.
 */

if (!defined('ABSPATH')) {
    exit;
}

/*
|--------------------------------------------------------------------------
| Load Core Classes
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/includes/class-speedaf-config.php';
require_once __DIR__ . '/includes/class-speedaf-encryption.php';
require_once __DIR__ . '/includes/class-speedaf-api.php';

require_once __DIR__ . '/includes/logistics/class-speedaf-zone-resolver.php';
require_once __DIR__ . '/includes/logistics/class-pickup-location-resolver.php';
require_once __DIR__ . '/includes/logistics/class-shipment-splitter.php';

require_once __DIR__ . '/includes/helpers/class-order-builder.php';

require_once __DIR__ . '/includes/logistics/class-shipping-provider.php';
require_once __DIR__ . '/includes/logistics/class-speedaf-provider.php';
require_once __DIR__ . '/includes/logistics/class-logistics-manager.php';
require_once __DIR__ . '/includes/logistics/class-shipping-router.php';
require_once __DIR__ . '/includes/class-speedaf-tariff-manager.php';

require_once __DIR__ . '/includes/class-order-processor.php';
require_once __DIR__ . '/includes/class-speedaf-tracking-sync.php';
require_once __DIR__ . '/includes/class-speedaf-customer-tracking.php';
require_once __DIR__ . '/includes/class-speedaf-tracking-callback.php';
require_once __DIR__ . '/includes/class-speedaf-tracking-simulator.php';
require_once __DIR__ . '/includes/class-speedaf-delivery-confirmation.php';
require_once __DIR__ . '/includes/class-speedaf-customer-emails.php';
require_once __DIR__ . '/includes/class-sefrelshop-dokan-vendor-review.php';
require_once __DIR__ . '/includes/class-plugin.php';

/*
|--------------------------------------------------------------------------
| Register Speedaf WooCommerce Shipping Method
|--------------------------------------------------------------------------
|
| Load the shipping classes only after WooCommerce initializes shipping.
| This prevents the shipping method from extending WC_Shipping_Method
| before WooCommerce has loaded that parent class.
|
*/

add_action(
    'woocommerce_shipping_init',
    function () {
        require_once __DIR__ . '/includes/logistics/class-rate-calculator.php';
        require_once __DIR__ . '/includes/logistics/class-speedaf-zone-resolver.php';
        require_once __DIR__ . '/includes/logistics/class-pickup-location-resolver.php';
        require_once __DIR__ . '/includes/logistics/class-shipping-package-label.php';

$shipping_package_label = new SefrelShop_Shipping_Package_Label();
$shipping_package_label->register();
        require_once __DIR__ . '/includes/logistics/class-shipment-splitter.php';
        require_once __DIR__ . '/includes/logistics/class-shipment-pricing.php';
        require_once __DIR__ . '/includes/logistics/class-shipment-item-builder.php';
        require_once __DIR__ . '/includes/logistics/class-sefrelshop-speedaf-shipping-method.php';
    }
);

add_filter(
    'woocommerce_shipping_methods',
    function ($methods) {
        $methods['sefrelshop_speedaf'] =
            'SefrelShop_Speedaf_Shipping_Method';

        return $methods;
    }
);

/*
|--------------------------------------------------------------------------
| Speedaf Shipment Grouping
|--------------------------------------------------------------------------
|
| Grouping is handled internally by the shipment splitter.
| Products from different vendors may share a pickup location.
|
*/

/*
|--------------------------------------------------------------------------
| Speedaf Tracking Callback
|--------------------------------------------------------------------------
*/

add_action(
    'rest_api_init',
    function () {
        $callback = new SpeedafTrackingCallback();
        $callback->registerRoutes();
    }
);

/*
|--------------------------------------------------------------------------
| Main Plugin Instance
|--------------------------------------------------------------------------
*/

$sefrelshop_plugin = new SefrelShopPlugin();

$sefrelshop_tariff_manager = new SpeedafTariffManager();
$sefrelshop_tariff_manager->registerHooks();

/*
|--------------------------------------------------------------------------
| Customer Emails
|--------------------------------------------------------------------------
*/

add_action('init', 'sefrelshop_register_customer_emails');

function sefrelshop_register_customer_emails(): void
{
    $emails = new SpeedafCustomerEmails();
    $emails->registerHooks();
}

/*
|--------------------------------------------------------------------------
| Dokan Vendor Review
|--------------------------------------------------------------------------
*/

add_action('init', 'sefrelshop_register_dokan_vendor_review');

function sefrelshop_register_dokan_vendor_review(): void
{
    $vendor_review = new SefrelShop_Dokan_Vendor_Review();
    $vendor_review->register_hooks();
}

/*
|--------------------------------------------------------------------------
| WooCommerce Order Hook
|--------------------------------------------------------------------------
*/

add_action(
    'woocommerce_order_status_processing',
    'sefrelshop_process_order',
    10,
    1
);

if (!function_exists('sefrelshop_process_order')) {
    function sefrelshop_process_order($order_id)
    {
        update_option('step_1', 'Hook Fired');

        $order = wc_get_order($order_id);

        if (!$order) {
            update_option('step_2', 'Order NOT loaded');
            return;
        }

        update_option(
            'step_2',
            'Order Loaded: #' . $order->get_id()
        );

        $plugin = new SefrelShopPlugin();

        update_option('step_3', 'Plugin Created');

        $result = $plugin->processOrder($order);

        update_option('step_4', wp_json_encode($result));
    }
}

/*
|--------------------------------------------------------------------------
| WooCommerce Billing Phone
|--------------------------------------------------------------------------
*/

add_filter(
    'woocommerce_billing_fields',
    'sefrelshop_make_billing_phone_required',
    20
);

function sefrelshop_make_billing_phone_required(array $fields): array
{
    if (isset($fields['billing_phone'])) {
        $fields['billing_phone']['required'] = true;
    }

    return $fields;
}

/*
|--------------------------------------------------------------------------
| Customer-Facing Speedaf Tracking
|--------------------------------------------------------------------------
*/

add_action('init', 'sefrelshop_register_customer_tracking');

function sefrelshop_register_customer_tracking(): void
{
    $tracking = new SpeedafCustomerTracking();
    $tracking->registerHooks();
}

/*
|--------------------------------------------------------------------------
| Temporary Speedaf Tracking Test
|--------------------------------------------------------------------------
|
| Usage:
| /wp-admin/?sefrelshop_test_tracking=27538
|
*/

add_action('admin_init', 'sefrelshop_test_tracking');

function sefrelshop_test_tracking(): void
{
    if (!current_user_can('manage_woocommerce')) {
        return;
    }

    if (empty($_GET['sefrelshop_test_tracking'])) {
        return;
    }

    $order_id = absint($_GET['sefrelshop_test_tracking']);

    if (!$order_id) {
        wp_die('Invalid WooCommerce order ID.');
    }

    $order = wc_get_order($order_id);

    if (!$order) {
        wp_die('WooCommerce order not found.');
    }

    $plugin = new SefrelShopPlugin();
    $result = $plugin->syncTracking($order);

    echo '<pre>';
    echo esc_html(
        wp_json_encode(
            $result,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
        )
    );
    echo '</pre>';

    exit;
}

/*
|--------------------------------------------------------------------------
| Delivery Confirmation
|--------------------------------------------------------------------------
*/

add_action('init', 'sefrelshop_register_delivery_confirmation');

function sefrelshop_register_delivery_confirmation(): void
{
    $confirmation = new SpeedafDeliveryConfirmation();
    $confirmation->registerHooks();
}

/*
|--------------------------------------------------------------------------
| Speedaf Tracking Simulator
|--------------------------------------------------------------------------
*/

add_action('init', 'sefrelshop_register_tracking_simulator');

function sefrelshop_register_tracking_simulator(): void
{
    $simulator = new SpeedafTrackingSimulator();
    $simulator->registerHooks();
}
