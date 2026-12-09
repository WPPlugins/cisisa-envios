<?php
/**
 * Plugin Name:       CISISA Envíos
 * Plugin URI:        https://ship.cisisa.com.mx
 * Description:       Live carrier rates at checkout and shipping labels from each order, with your CISISA account (Mexico and the USA).
 * Version:           1.2.0
 * Author:            CISISA
 * Author URI:        https://cisisa.com.mx
 * Text Domain:       cisisa-envios
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 * WC tested up to:   11.1
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) exit;

define('CISISA_ENVIOS_VERSION', '1.2.0');
define('CISISA_ENVIOS_FILE', __FILE__);
define('CISISA_ENVIOS_DIR', plugin_dir_path(__FILE__));
define('CISISA_ENVIOS_URL', plugin_dir_url(__FILE__));
if (!defined('CISISA_ENVIOS_SHIP')) define('CISISA_ENVIOS_SHIP', 'https://ship.cisisa.com.mx');
if (!defined('CISISA_ENVIOS_API')) define('CISISA_ENVIOS_API', CISISA_ENVIOS_SHIP . '/api/v1/');

// Compatible with High-Performance Order Storage (HPOS) and the block-based checkout.
add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

add_action('init', function () {
    // Bundled Spanish translations (WordPress.org language packs take priority when available).
    load_plugin_textdomain('cisisa-envios', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-error"><p>' . esc_html__('CISISA Envíos requires WooCommerce to be active.', 'cisisa-envios') . '</p></div>';
        });
        return;
    }
    require_once CISISA_ENVIOS_DIR . 'includes/class-cisisa-api.php';
    require_once CISISA_ENVIOS_DIR . 'includes/class-cisisa-settings.php';
    require_once CISISA_ENVIOS_DIR . 'includes/class-cisisa-orders.php';
    Cisisa_Settings::init();
    Cisisa_Orders::init();

    add_action('woocommerce_shipping_init', function () {
        require_once CISISA_ENVIOS_DIR . 'includes/class-cisisa-shipping-method.php';
    });
    add_filter('woocommerce_shipping_methods', function ($methods) {
        $methods['cisisa'] = 'Cisisa_Shipping_Method';
        return $methods;
    });
});

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=cisisa-envios')) . '">' . esc_html__('Settings', 'cisisa-envios') . '</a>');
    return $links;
});
